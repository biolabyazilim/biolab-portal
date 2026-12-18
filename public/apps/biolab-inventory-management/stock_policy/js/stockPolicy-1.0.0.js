/**
 * Stok Kontrol — Min-max ayarları
 *
 * - Malzemeler (jqGrid getMaterialList): uygulanan kural (min-max / periyotlu / varsayılan), min ve max (elle girilen düz, öneri italik).
 *   Kutular MODE süzgecidir; tedarikçi süzgeci select2 (aramalı, $.fn.slb). Satıra tıklayınca malzeme ayarı penceresi açılır.
 * - Tedarikçiler (jqGrid getSupplierList): sözleşmeli mi, elle periyot, geçmişten önerilen periyot. Satıra tıklayınca tedarikçi ayarı açılır.
 * - Kayıt setSupplierPolicy / setMaterialPolicy; sunucu kontrol ekranlarının önbelleğini siler, liste yeniden yüklenir.
 * - Min / max ekranda 2. birimle (kit / paket) girilir; sunucu 1. birime çevirip saklar.
 */
// Proxy klasörüne (public/lib/php/proxy) göre ekran PHP'sinin yolu. proxyPath lib.js'te site kökünden tanımlı.
const modulePath = 'app=../../../apps/biolab-inventory-management/stock_policy/php/stockPolicy-1.0.0@';

$(document).ready(function () {
    $.DLNFrame.init();
    if(workInFrame){
        $.DLN.LangManager.loadLanguageResource(['general.json','inv_stock_policy/stockPolicy-1.0.0.json']);
    }else {
        $.DLN.loginManager.checkLoginTimer($.DLN.loginManager, function () {
            $.DLN.LangManager.loadLanguageResource(['general.json','inv_stock_policy/stockPolicy-1.0.0.json']);
        });
    }
});

$.DLNFrame = {
    data: {
        lang: null,
        mode: '',                 // malzeme kural süzgeci ('' = tümü)
        only: '',                 // tedarikçi: '' tümü, SET ayarlı olanlar
        matReady: false,
        supReady: false,
        refresh: false,
        timer: null,
        rows: {},                 // grid satırları (pencereyi doldurmak için): 'M:<kod>' / 'S:<kod>'
        defaultSafety: 14
    },
    opt: {
        storeKey: 'inv.stockPolicy.',
        unitNames: { AD: 'adet', KT: 'kit', PK: 'paket', KU: 'kutu', KL: 'koli', LT: 'lt', ML: 'ml', GR: 'gr', KG: 'kg', TK: 'takım', SE: 'set', RL: 'rulo' },
        modeBadge: { MINMAX: ['sp-badge-info', 'Min-max'], CYCLE: ['sp-badge-teal', 'Periyotlu'], DEFAULT: ['sp-badge-wait', 'Varsayılan'] },
        reasonText: { MANUAL: 'elle', CONTRACT: 'sözleşmeli', REGULAR: 'düzenli kullanım', OFF: 'kapalı' },
        modeTitle: { MINMAX: 'Min-max ile izlenenler', CYCLE: 'Periyotlu', DEFAULT: 'Varsayılan kural', MANUAL: 'Elle ayarlı malzemeler' },
        cycleSource: { MANUAL: 'girilen', HISTORY: 'geçmişten', DEFAULT: 'varsayılan' }
    },

    init: function () {
        $.DLNFrame.setEvent();
    },

    setEvent: function () {
        const $t = $.DLNFrame;
        const $d = $t.data;

        const body = $('body');
        body.off('langLoaded.lang');
        body.on('langLoaded.lang', function () {
            $d.lang = getLangDatas() || {};
            $.DLN.LangManager.setLanguageTemplate($(document));
            $t.start();
        });

        // Sabit üst bölüm (süzgeç + kutular): sayfa kayınca alt çizgi ve hafif gölge
        $(window).off('scroll.sticky').on('scroll.sticky', function () {
            $('.js-sticky').toggleClass('is-stuck', (window.pageYOffset || document.documentElement.scrollTop) > 4);
        });

        $('#tabs').on('click', 'button', function () { $t.showTab($(this).data('tab')); });

        $('#tiles').on('click', '.sp-tile', function () {
            const mode = $(this).data('mode');
            $d.mode = $d.mode === mode ? '' : mode;
            $t.reloadMat(true);
        });
        $('#F_Q').on('input search', function () {
            clearTimeout($d.timer);
            $d.timer = setTimeout(function () { $t.reloadMat(true); }, 300);
        });
        $('#S_Q').on('input search', function () {
            clearTimeout($d.timer);
            $d.timer = setTimeout(function () { $t.reloadSup(true); }, 300);
        });
        $('#supOnly').on('click', 'button', function () {
            $d.only = $(this).data('only');
            $('#supOnly button').removeClass('active');
            $(this).addClass('active');
            $t.reloadSup(true);
        });
        $('#btnRefresh').on('click', function () { $d.refresh = true; $t.reloadMat(false); });

        $('#gridMat').on('click', 'tr.jqgrow', function () { $t.openMat($(this).attr('id')); });
        $('#gridSup').on('click', 'tr.jqgrow', function () { $t.openSup($(this).attr('id')); });
        $('#btnSupSave').on('click', function () { $t.saveSup(); });
        $('#btnMatSave').on('click', function () { $t.saveMat(false); });
        $('#btnMatReset').on('click', function () { $t.saveMat(true); });
    },

    start: function () {
        const $t = $.DLNFrame;
        $t.initF_SUPPLIER();
        $t.initMat();
        $t.showTab($t.storeGet('tab') || 'MAT');
    },

    showTab: function (tab) {
        const $t = $.DLNFrame;
        $('#tabs button').removeClass('active').filter('[data-tab="' + tab + '"]').addClass('active');
        $('#paneMAT').prop('hidden', tab !== 'MAT');
        $('#paneSUP').prop('hidden', tab !== 'SUP');
        $t.storeSet('tab', tab);
        if (tab === 'SUP' && !$t.data.supReady) { $t.initSup(); }
        $(window).trigger('resize');   // gizliyken kurulan grid genişliğini alsın
    },

    // Tedarikçi süzgeci (select2, aramalı): malzeme listesinde son tedarikçi olarak geçenler; boş = tümü
    initF_SUPPLIER: function () {
        const $t = $.DLNFrame;
        $('#F_SUPPLIER').off('change.sup').slb({
            field:{ value:'supplierCode', text:'supplierText', disabledFL:'activeFl' },
            select2:{ placeholder:'Tüm tedarikçiler', allowClear:true, minimumResultsForSearch:0, width:'100%' },
            ajax:{ url:proxyPath + modulePath + 'getSUPPLIER_CODE' },
            event:{ afterLoad:function (el) {
                $(el).find('option[value=""]').after(new Option('— Tedarikçisi bilinmeyenler —', '-'));
                $(el).on('change.sup', function () { $t.reloadMat(true); });
            } }
        });
    },

    /* ---------- Malzemeler ---------- */

    initMat: function () {
        const $t = $.DLNFrame;
        const $d = $t.data;
        $t.renderTiles(null);
        $('#gridMat').jqg({
            url: proxyPath + modulePath + 'getMaterialList',
            datatype: 'json',
            postData: $t.matPost(),
            sortname: 'stockName',
            sortorder: 'asc',
            colModel: $t.matColumns(),
            pager: '#gridMatPager',
            fluidHeight: false,
            height: 'auto',
            rowNum: 50,
            rowList: [50, 100, 200, 500],
            jsonReader: { id: 'stockCode' },
            beforeSelectRow: function () { return false; },
            loadComplete: function (data) {
                $d.refresh = false;
                $('#btnRefresh').removeClass('is-busy').prop('disabled', false);
                if (!data) { return; }
                const obj = data['resObject'] || {};
                let msg = '';
                if (data['resCode'] !== 0 && data['resCode'] !== '0') {
                    msg = data['resMsg'] || 'Liste alınamadı.';
                    $.fn.ntyi({ type: 'error', layout: 'topRight', text: msg });
                } else if (!Number(data['records'])) {
                    msg = 'Bu süzgeçte malzeme yok.';
                }
                $('#gridMatMsg').text(msg).prop('hidden', !msg);
                (data['rows'] || []).forEach(function (r) { $d.rows['M:' + r.stockCode] = r; });
                if (obj['defaultSafety']) { $d.defaultSafety = obj['defaultSafety']; }
                if (obj['counts']) { $t.renderTiles(obj['counts']); }
                $('#matTitle').text($d.mode ? $t.opt.modeTitle[$d.mode] : 'Tüm malzemeler');
                $('#matSub').text(obj['readAt'] ? $t.num(Number(data['records']) || 0, 0) + ' malzeme · Netsis ' + obj['database'] + ' · ' + obj['readAt'] : '');
            },
            loadError: function () {
                $('#btnRefresh').removeClass('is-busy').prop('disabled', false);
                $.fn.ntyi({ type: 'error', layout: 'topRight', text: 'Sunucuya ulaşılamadı. Sayfayı yenileyin.' });
            }
        });
        $d.matReady = true;
    },

    matPost: function () {
        const $d = $.DLNFrame.data;
        return { MODE: $d.mode || '', SUPPLIER: $('#F_SUPPLIER').val() || '', Q: $.trim($('#F_Q').val()), REFRESH: $d.refresh ? 'Y' : 'N' };
    },

    reloadMat: function (resetPage) {
        const $t = $.DLNFrame;
        if (!$t.data.matReady) { return; }
        if ($t.data.refresh) { $('#btnRefresh').addClass('is-busy').prop('disabled', true); }
        $t.renderTiles(null, true);
        const param = { datatype: 'json', postData: $t.matPost() };
        if (resetPage) { param.page = 1; }
        $('#gridMat').jqGrid('setGridParam', param).trigger('reloadGrid');
    },

    renderTiles: function (counts, keepCounts) {
        const $t = $.DLNFrame;
        $('#tiles .sp-tile').each(function () {
            const mode = $(this).data('mode');
            $(this).toggleClass('is-active', $t.data.mode === mode).attr('aria-pressed', $t.data.mode === mode);
            if (counts) { $(this).find('b').text($t.num(counts[mode] || 0, 0)); }
            else if (!keepCounts) { $(this).find('b').text('—'); }
        });
    },

    matColumns: function () {
        const $t = $.DLNFrame;
        const esc = $t.esc;
        const dash = '<span class="sp-sub">—</span>';

        function mode(v, o, r) {
            const b = $t.opt.modeBadge[v] || ['sp-badge-wait', v];
            const why = r.reason && $t.opt.reasonText[r.reason] ? ' <span class="sp-sub">' + $t.opt.reasonText[r.reason] + '</span>' : '';
            return '<span class="sp-badge ' + b[0] + '">' + b[1] + '</span>' + why;
        }
        function name(v, o, r) {
            return '<div class="sp-name"><div>' + esc(v) + '</div><div class="sp-sub sp-mono">' + esc(r.stockCode)
                + (r.category ? ' · ' + esc(r.category) : '') + (r.note ? ' · <i class="fas fa-sticky-note" title="' + esc(r.note) + '"></i>' : '') + '</div></div>';
        }
        function supplier(v, o, r) {
            const s = v || r.supplierCode;
            return s ? '<span class="sp-sub" title="' + esc(s) + '">' + (r.contract ? '<i class="fas fa-file-signature sp-check" title="Sözleşmeli"></i> ' : '') + esc(s) + '</span>' : dash;
        }
        function monthly(v, o, r) { return Number(v) > 0 ? $t.qtyMain(v, r) : dash; }
        function lead(v, o, r) {
            if (!r.leadAssumed) { return Math.round(v) + ' gün'; }
            const m = r.leadMeasured;
            const tip = (m !== null && m !== undefined) ? 'Ölçülen ' + m + ' gün: sipariş mal gelince girilmiş olabilir; hesapta ' + Math.round(v) + ' gün kullanıldı' : 'Geçmiş teslim yok: varsayılan';
            return '<span title="' + tip + '">' + Math.round(v) + ' gün <span class="sp-sub">' + ((m !== null && m !== undefined) ? '(' + m + ')' : '~') + '</span></span>';
        }
        function cycle(v, o, r) {
            return Math.round(v) + ' gün <span class="sp-sub">' + ($t.opt.cycleSource[r.cycleSource] || '') + '</span>';
        }
        function safety(v) { return Math.round(v) + ' gün'; }
        // Min / max: elle girilen düz, öneri italik; min-max dışında yalnız öneri soluk gösterilir
        function minmax(field) {
            return function (v, o, r) {
                const manual = r[field + 'Manual'];
                const val = manual !== null && manual !== undefined ? manual : r[field + 'Suggested'];
                if (!(Number(val) > 0)) { return dash; }
                const txt = $t.qtyMain(val, r);
                if (r.mode !== 'MINMAX') { return '<span class="sp-sub">' + txt + '</span>'; }
                return manual !== null && manual !== undefined ? '<b>' + txt + '</b>' : '<span class="sp-sugg" title="Öneri">' + txt + '</span>';
            };
        }

        const C = function (label, name, width, formatter, extra) {
            return $.extend({ label: label, name: name, index: name, width: width, formatter: formatter }, extra || {});
        };
        const R = { align: 'right' };
        return [
            C('Kural', 'mode', 120, mode),
            C('Malzeme', 'stockName', 220, name),
            C('Son tedarikçi', 'supplierName', 190, supplier),
            C('Aylık', 'monthly', 85, monthly, R),
            C('Tedarik süresi', 'lead', 80, lead, R),
            C('Periyot', 'cycle', 105, cycle, R),
            C('Emniyet günü', 'safety', 80, safety, R),
            C('Min', 'min', 85, minmax('min'), R),
            C('Max', 'max', 85, minmax('max'), R)
        ];
    },

    openMat: function (code) {
        const $t = $.DLNFrame;
        const r = $t.data.rows['M:' + code];
        if (!r) { return; }
        const unit = $t.unitName(r.perUnit2 ? r.unit2 : r.unit1);
        $('#STOCK_CODE').val(r.stockCode);
        $('#modalMatTitle').text(r.stockName + ' · ' + r.stockCode);
        $('#matFacts').html(
            $t.fact('Aylık tüketim', Number(r.monthly) > 0 ? $t.qtyMain(r.monthly, r) : '—')
            + $t.fact('Tedarik süresi', Math.round(r.lead) + ' gün')
            + $t.fact('Periyot', Math.round(r.cycle) + ' gün (' + ($t.opt.cycleSource[r.cycleSource] || '') + ')')
            + $t.fact('Elde + yolda', $t.qtyMain(Number(r.onHand) + Number(r.onWay), r))
            + $t.fact('Önerilen min', Number(r.minSuggested) > 0 ? $t.qtyMain(r.minSuggested, r) : '—')
            + $t.fact('Önerilen max', Number(r.maxSuggested) > 0 ? $t.qtyMain(r.maxSuggested, r) : '—'));
        $('#MINMAX_FL').val(r.own === null || r.own === undefined ? '' : r.own);
        $('#autoHint').text(r.contract ? 'Son tedarikçi sözleşmeli: otomatikte min-max.' : 'Son tedarikçi sözleşmeli değil: otomatikte min-max kapalı.');
        $('#SAFETY_DAYS').val(r.own !== null && r.own !== undefined && Number(r.safety) !== Number($t.data.defaultSafety) ? Math.round(r.safety) : '')
            .attr('placeholder', $t.data.defaultSafety + ' (varsayılan)');
        $('.js-unit').text('(' + unit + ')');
        $('#MIN_QTY').val(r.minManual !== null ? $t.plain($t.toMain(r.minManual, r)) : '').attr('placeholder', $t.plain($t.toMain(r.minSuggested, r)) + ' (öneri)');
        $('#MAX_QTY').val(r.maxManual !== null ? $t.plain($t.toMain(r.maxManual, r)) : '').attr('placeholder', $t.plain($t.toMain(r.maxSuggested, r)) + ' (öneri)');
        $('#MAT_NOTE').val(r.note || '');
        $('#btnMatReset').prop('hidden', r.own === null || r.own === undefined);
        $('#modalMat').modal('show');
    },

    saveMat: function (reset) {
        const $t = $.DLNFrame;
        const data = reset
            ? { STOCK_CODE: $('#STOCK_CODE').val(), MINMAX_FL: '', MIN_QTY: '', MAX_QTY: '', SAFETY_DAYS: '', NOTE: '' }
            : { STOCK_CODE: $('#STOCK_CODE').val(), MINMAX_FL: $('#MINMAX_FL').val(), MIN_QTY: $.trim($('#MIN_QTY').val()),
                MAX_QTY: $.trim($('#MAX_QTY').val()), SAFETY_DAYS: $.trim($('#SAFETY_DAYS').val()), NOTE: $.trim($('#MAT_NOTE').val()) };
        $t.post('setMaterialPolicy', data, '#btnMatSave, #btnMatReset', function () {
            $('#modalMat').modal('hide');
            $t.reloadMat(false);
            if ($t.data.supReady) { $t.reloadSup(false); }
        });
    },

    /* ---------- Tedarikçiler ---------- */

    initSup: function () {
        const $t = $.DLNFrame;
        const $d = $t.data;
        $('#gridSup').jqg({
            url: proxyPath + modulePath + 'getSupplierList',
            datatype: 'json',
            postData: $t.supPost(),
            sortname: 'materials',
            sortorder: 'desc',
            colModel: $t.supColumns(),
            pager: '#gridSupPager',
            fluidHeight: false,
            height: 'auto',
            rowNum: 50,
            rowList: [50, 100, 200],
            jsonReader: { id: 'supplierCode' },
            beforeSelectRow: function () { return false; },
            loadComplete: function (data) {
                if (!data) { return; }
                let msg = '';
                if (data['resCode'] !== 0 && data['resCode'] !== '0') {
                    msg = data['resMsg'] || 'Liste alınamadı.';
                    $.fn.ntyi({ type: 'error', layout: 'topRight', text: msg });
                } else if (!Number(data['records'])) {
                    msg = 'Bu süzgeçte tedarikçi yok.';
                }
                $('#gridSupMsg').text(msg).prop('hidden', !msg);
                (data['rows'] || []).forEach(function (r) { $d.rows['S:' + r.supplierCode] = r; });
                const obj = data['resObject'] || {};
                $('#supSub').text($t.num(Number(data['records']) || 0, 0) + ' tedarikçi' + (obj['readAt'] ? ' · sipariş geçmişi ' + obj['readAt'] : ''));
            },
            loadError: function () {
                $.fn.ntyi({ type: 'error', layout: 'topRight', text: 'Sunucuya ulaşılamadı. Sayfayı yenileyin.' });
            }
        });
        $d.supReady = true;
    },

    supPost: function () {
        return { Q: $.trim($('#S_Q').val()), ONLY: $.DLNFrame.data.only || '' };
    },

    reloadSup: function (resetPage) {
        const $t = $.DLNFrame;
        if (!$t.data.supReady) { return; }
        const param = { datatype: 'json', postData: $t.supPost() };
        if (resetPage) { param.page = 1; }
        $('#gridSup').jqGrid('setGridParam', param).trigger('reloadGrid');
    },

    supColumns: function () {
        const $t = $.DLNFrame;
        const esc = $t.esc;
        const dash = '<span class="sp-sub">—</span>';
        const C = function (label, name, width, formatter, extra) {
            return $.extend({ label: label, name: name, index: name, width: width, formatter: formatter }, extra || {});
        };
        const R = { align: 'right' };
        return [
            C('Tedarikçi', 'supplierName', 280, function (v, o, r) {
                return '<div class="sp-name"><div>' + esc(v || r.supplierCode) + '</div><div class="sp-sub sp-mono">' + esc(r.supplierCode)
                    + (r.note ? ' · <i class="fas fa-sticky-note" title="' + esc(r.note) + '"></i>' : '') + '</div></div>';
            }),
            C('Sözleşmeli', 'contract', 85, function (v) { return v ? '<span class="sp-badge sp-badge-info"><i class="fas fa-file-signature"></i> Evet</span>' : dash; }),
            C('Malzeme', 'materials', 70, function (v) { return Number(v) > 0 ? $t.num(Number(v), 0) : dash; }, R),
            C('Min-max', 'minmax', 70, function (v) { return Number(v) > 0 ? $t.num(Number(v), 0) : dash; }, R),
            C('Sipariş günü (12 ay)', 'orderDays', 90, function (v) { return Number(v) > 0 ? $t.num(Number(v), 0) : dash; }, R),
            C('Aralık ortancası', 'medianGap', 90, function (v) { return v === null || v === undefined ? dash : Math.round(v) + ' gün'; }, R),
            C('Önerilen periyot', 'suggestedCycle', 90, function (v) { return v ? '<span class="sp-sugg">' + v + ' gün</span>' : dash; }, R),
            C('Girilen periyot', 'cycleDays', 90, function (v) { return v ? '<b>' + v + ' gün</b>' : dash; }, R)
        ];
    },

    openSup: function (code) {
        const $t = $.DLNFrame;
        const r = $t.data.rows['S:' + code];
        if (!r) { return; }
        $('#SUPPLIER_CODE').val(r.supplierCode);
        $('#modalSupTitle').text((r.supplierName || r.supplierCode) + ' · ' + r.supplierCode);
        $('#supFacts').html(
            $t.fact('Malzeme', $t.num(Number(r.materials) || 0, 0))
            + $t.fact('Sipariş günü (12 ay)', $t.num(Number(r.orderDays) || 0, 0))
            + $t.fact('Önerilen periyot', r.suggestedCycle ? r.suggestedCycle + ' gün' : '—'));
        $('#CONTRACT_FL').prop('checked', !!r.contract);
        $('#CYCLE_DAYS').val(r.cycleDays ? String(r.cycleDays) : '');
        if (r.cycleDays && !$('#CYCLE_DAYS').val()) {   // listede olmayan gün sayısı
            $('#CYCLE_DAYS').append(new Option(r.cycleDays + ' gün', r.cycleDays, true, true));
        }
        $('#cycleHint').text(r.medianGap !== null && r.medianGap !== undefined
            ? 'Son 12 ayda siparişler arası aralığın ortancası ' + Math.round(r.medianGap) + ' gün.' : 'Son 12 ayda yeterli sipariş yok.');
        $('#SUP_NOTE').val(r.note || '');
        $('#modalSup').modal('show');
    },

    saveSup: function () {
        const $t = $.DLNFrame;
        $t.post('setSupplierPolicy', {
            SUPPLIER_CODE: $('#SUPPLIER_CODE').val(),
            CONTRACT_FL: $('#CONTRACT_FL').is(':checked') ? 'Y' : 'N',
            CYCLE_DAYS: $('#CYCLE_DAYS').val() || '',
            NOTE: $.trim($('#SUP_NOTE').val())
        }, '#btnSupSave', function () {
            $('#modalSup').modal('hide');
            $t.reloadSup(false);
            $t.reloadMat(false);
        });
    },

    /* ---------- Ortak ---------- */

    post: function (query, data, buttons, done) {
        $.ajaxq('frame', {
            url: proxyPath + modulePath + query,
            type: 'POST',
            dataType: 'json',
            data: data,
            beforeSend: function () { $(buttons).prop('disabled', true); },
            success: function (result) {
                if (result && result['resCode'] === 0) {
                    $.fn.ntyi({ type: 'information', layout: 'topRight', text: result['resMsg'] });
                    done(result);
                } else {
                    $.fn.ntyi({ type: 'error', layout: 'topRight', text: (result && result['resMsg']) || 'Kaydedilemedi.' });
                }
            },
            error: function () { $.fn.ntyi({ type: 'error', layout: 'topRight', text: 'Sunucuya ulaşılamadı.' }); },
            complete: function () { $(buttons).prop('disabled', false); }
        });
    },

    fact: function (label, value) { return '<div><span>' + label + '</span><b>' + value + '</b></div>'; },
    toMain: function (q, r) { return r.perUnit2 ? Number(q) / r.perUnit2 : Number(q); },
    qtyMain: function (q, r) {
        const $t = $.DLNFrame;
        const v = $t.toMain(Number(q) || 0, r);
        const shown = Math.abs(v) < 10 && !Number.isInteger(v) ? Math.round(v * 10) / 10 : Math.round(v);
        return $t.num(shown, 1) + ' ' + $t.esc($t.unitName(r.perUnit2 ? r.unit2 : r.unit1));
    },
    // Girdi kutusu için: en çok 2 ondalık, Türkçe virgül, binlik ayırıcı yok
    plain: function (v) { return isFinite(v) ? String(Math.round(Number(v) * 100) / 100).replace('.', ',') : ''; },
    unitName: function (u) { return $.DLNFrame.opt.unitNames[u] || (u || '').toLowerCase(); },
    num: function (n, digits) { return isFinite(n) ? n.toLocaleString('tr-TR', { minimumFractionDigits: 0, maximumFractionDigits: digits }) : ''; },
    esc: function (v) { return $('<span>').text(v === null || v === undefined ? '' : v).html(); },

    storeGet: function (key) {
        try { return window.localStorage.getItem($.DLNFrame.opt.storeKey + key); } catch (e) { return null; }
    },
    storeSet: function (key, value) {
        try { window.localStorage.setItem($.DLNFrame.opt.storeKey + key, value); } catch (e) { /* gizli pencere */ }
    }
};
