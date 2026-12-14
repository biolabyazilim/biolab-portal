/**
 * Stok Kontrol — Sayım raporu
 *
 * - Sayım seçimi select2 ($.fn.slb, getCOUNT_DATE): Netsis'teki sayım günleri, en yeni önce; açılışta son sayım.
 * - jqGrid (getGridList): seçili sayımda malzeme × depo; önceki sayım, aradaki giriş / çıkış, sistemde, sayılan, fark, olağan fark.
 *   Sayfalama, sıralama, süzme sunucuda.
 * - Durum kutuları (büyük fark / eksik / fazla / fark yok / fişte yok) LEVEL süzgecidir; sayıları resObject.counts'tan.
 * - Depo ve tedarikçi süzgeci (select2, aramalı; seçili sayımdaki depolar / tedarikçiler). Excel düğmesi aynı süzgeçlerle listenin tamamını indirir.
 * - Miktarlar 2. birim (kit / paket) varsa onunla gösterilir. Sayım, depo ve durum süzgeci saklanır.
 */
// Proxy klasörüne (public/lib/php/proxy) göre ekran PHP'sinin yolu. proxyPath lib.js'te site kökünden tanımlı.
const modulePath = 'app=../../../apps/biolab-inventory-management/count_report/php/countReport-1.0.0@';

$(document).ready(function () {
    $.DLNFrame.init();
    if(workInFrame){
        $.DLN.LangManager.loadLanguageResource(['general.json','inv_count_report/countReport-1.0.0.json']);
    }else {
        $.DLN.loginManager.checkLoginTimer($.DLN.loginManager, function () {
            $.DLN.LangManager.loadLanguageResource(['general.json','inv_count_report/countReport-1.0.0.json']);
        });
    }
});

$.DLNFrame = {
    data: {
        lang: null,
        level: '',                            // durum süzgeci ('' = tümü)
        gridReady: false,
        refresh: false,                       // bir sonraki istekte Netsis'ten yeniden oku
        timer: null
    },
    opt: {
        storeKey: 'inv.countReport.',
        unitNames: { AD: 'adet', KT: 'kit', PK: 'paket', KU: 'kutu', KL: 'koli', LT: 'lt', ML: 'ml', GR: 'gr', KG: 'kg', TK: 'takım', SE: 'set', RL: 'rulo' },
        levelBadge: {
            BIG: ['cr-badge-danger', 'Büyük fark'], SHORT: ['cr-badge-warn', 'Eksik'], OVER: ['cr-badge-excess', 'Fazla'],
            ZERO: ['cr-badge-ok', 'Fark yok'], NOT_COUNTED: ['cr-badge-wait', 'Fişte yok']
        },
        levelTitle: { BIG: 'Büyük fark', SHORT: 'Eksik çıkanlar', OVER: 'Fazla çıkanlar', ZERO: 'Fark yok', NOT_COUNTED: 'Fişte yok' }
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

        $('#F_Q').on('input search', function () {
            clearTimeout($d.timer);
            $d.timer = setTimeout(function () { $t.reloadGrid(true); }, 300);
        });
        $('#tiles').on('click', '.cr-tile', function () {
            const level = $(this).data('level');
            $d.level = $d.level === level ? '' : level;   // etkin kutuya yeniden tıklayınca süzgeç kalkar
            $t.storeSet('level', $d.level);
            $t.reloadGrid(true);
        });
        $('#btnRefresh').on('click', function () { $d.refresh = true; $t.reloadGrid(false); });
        $('#btnExcel').on('click', $t.exportExcel);
    },

    start: function () {
        const $t = $.DLNFrame;
        const $d = $t.data;
        $d.level = $t.storeGet('level') || '';
        $t.renderTiles(null);
        $t.initF_COUNT_DATE();
    },

    // Sayım seçimi (select2): sayım günleri, en yeni önce. Liste ilk kez, seçenekler gelince kurulur (son sayım ya da saklanan).
    initF_COUNT_DATE: function () {
        const $t = $.DLNFrame;
        const keep = $t.storeGet('countDate') || '';
        $('#F_COUNT_DATE').off('change.cnt').slb({
            field:{ value:'countDate', text:'countText', disabledFL:'activeFl' },
            select2:{ placeholder:'Sayım seçin', allowClear:false, minimumResultsForSearch:0, width:'100%' },
            ajax:{ url:proxyPath + modulePath + 'getCOUNT_DATE', postData:{} },
            event:{ afterLoad:function (el) {
                const $el = $(el);
                const first = $el.find('option[value!=""]').first().val() || '';
                const pick = keep && $el.find('option[value="' + keep + '"]').length ? keep : first;
                if (!pick) {
                    $('#gridMsg').text('Netsis\'te sayım fişi bulunamadı (son 400 gün).').prop('hidden', false);
                    return;
                }
                $el.val(pick).trigger('change.select2');
                $el.on('change.cnt', function () {
                    $t.storeSet('countDate', $(this).val() || '');
                    $t.loadFilters(function () { $t.reloadGrid(true); });
                });
                $t.loadFilters(function () { if ($t.data.gridReady) { $t.reloadGrid(true); } else { $t.initGrid(); } });
            } }
        });
    },

    // Sayım değişince depo ve tedarikçi listeleri yeniden gelir; liste ikisi de hazır olunca bir kez yüklenir
    // (seçili depo / tedarikçi yeni sayımda yoksa süzgeç boşalır; ayrı ayrı yenilemek eski isteğin sonradan dönmesine yol açıyordu)
    loadFilters: function (done) {
        let wait = 2;
        const one = function () { if (--wait === 0) { done(); } };
        $.DLNFrame.initF_DEPOT(one);
        $.DLNFrame.initF_SUPPLIER(one);
    },

    // Depo süzgeci (select2, aramalı): seçili sayımdaki depolar, malzeme ve büyük fark sayısıyla; boş = tümü
    initF_DEPOT: function (done) {
        const $t = $.DLNFrame;
        const keep = $('#F_DEPOT').val() || $t.storeGet('depot') || '';
        if (keep && !$('#F_DEPOT').val()) { $('#F_DEPOT').append(new Option('Depo ' + keep, keep, true, true)); }
        $('#F_DEPOT').off('change.dep').slb({
            field:{ value:'depot', text:'depotText', disabledFL:'activeFl' },
            select2:{ placeholder:'Tüm depolar', allowClear:true, minimumResultsForSearch:0, width:'100%' },
            ajax:{ url:proxyPath + modulePath + 'getDEPOT', postData:{ COUNT_DATE: $('#F_COUNT_DATE').val() || '' } },
            event:{ afterLoad:function (el) {
                const had = $(el).find('option[value="' + keep + '"]').length > 0;
                if (keep && had) { $(el).val(keep).trigger('change.select2'); }
                if (keep && !had) { $(el).val(null).trigger('change.select2'); $t.storeSet('depot', ''); }
                $(el).on('change.dep', function () { $t.storeSet('depot', $(this).val() || ''); $t.reloadGrid(true); });
                done();
            } }
        });
    },

    // Tedarikçi süzgeci (select2, aramalı): seçili sayımda geçen tedarikçiler; boş = tümü
    initF_SUPPLIER: function (done) {
        const $t = $.DLNFrame;
        const keep = $('#F_SUPPLIER').val() || $t.storeGet('supplier') || '';
        if (keep && !$('#F_SUPPLIER').val()) { $('#F_SUPPLIER').append(new Option(keep, keep, true, true)); }
        $('#F_SUPPLIER').off('change.sup').slb({
            field:{ value:'supplierCode', text:'supplierText', disabledFL:'activeFl' },
            select2:{ placeholder:'Tüm tedarikçiler', allowClear:true, minimumResultsForSearch:0, width:'100%' },
            ajax:{ url:proxyPath + modulePath + 'getSUPPLIER_CODE', postData:{ COUNT_DATE: $('#F_COUNT_DATE').val() || '' } },
            event:{ afterLoad:function (el) {
                const had = $(el).find('option[value="' + keep + '"]').length > 0;
                if (keep && had) { $(el).val(keep).trigger('change.select2'); }
                if (keep && !had) { $(el).val(null).trigger('change.select2'); $t.storeSet('supplier', ''); }
                $(el).on('change.sup', function () { $t.storeSet('supplier', $(this).val() || ''); $t.reloadGrid(true); });
                done();
            } }
        });
    },

    /* ---------- Liste ---------- */

    initGrid: function () {
        const $t = $.DLNFrame;
        const $d = $t.data;
        $('#jqGrid').jqg({
            url: proxyPath + modulePath + 'getGridList',
            datatype: 'json',
            postData: $t.postData(),
            sortname: 'level',
            sortorder: 'asc',
            colModel: $t.columns(),
            pager: '#jqGridPager',
            fluidHeight: false,
            height: 'auto',
            rowNum: 50,
            rowList: [50, 100, 200, 500],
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
                    msg = 'Bu sayımda ve süzgeçte malzeme yok.';
                }
                $('#gridMsg').text(msg).prop('hidden', !msg);
                if (obj['counts']) { $t.renderTiles(obj['counts']); }
                $('#listTitle').text($d.level ? $t.opt.levelTitle[$d.level] : 'Tüm malzemeler');
                $('#listSub').text(obj['session'] ? $t.num(Number(data['records']) || 0, 0) + ' satır · ' + obj['session']['text']
                    + ' · Netsis ' + obj['database'] + ' · ' + obj['readAt'] : '');
                if (obj['rules']) { $t.renderFoot(obj['rules']); }
            },
            loadError: function () {
                $('#btnRefresh').removeClass('is-busy').prop('disabled', false);
                $.fn.ntyi({ type: 'error', layout: 'topRight', text: 'Sunucuya ulaşılamadı. Sayfayı yenileyin.' });
            }
        });
        $d.gridReady = true;
    },

    postData: function () {
        const $d = $.DLNFrame.data;
        return {
            COUNT_DATE: $('#F_COUNT_DATE').val() || '',
            DEPOT: $('#F_DEPOT').val() || '',
            LEVEL: $d.level || '',
            SUPPLIER: $('#F_SUPPLIER').val() || '',
            Q: $.trim($('#F_Q').val()),
            REFRESH: $d.refresh ? 'Y' : 'N'
        };
    },

    // Süzgeç değişti: 1. sayfaya dön
    reloadGrid: function (resetPage) {
        const $t = $.DLNFrame;
        if (!$t.data.gridReady) { return; }
        if ($t.data.refresh) { $('#btnRefresh').addClass('is-busy').prop('disabled', true); }
        $t.renderTiles(null, true);
        const param = { datatype: 'json', postData: $t.postData() };
        if (resetPage) { param.page = 1; }
        $('#jqGrid').jqGrid('setGridParam', param).trigger('reloadGrid');
    },

    // counts null ise sayılar olduğu gibi kalır (keepCounts) ya da "—" olur
    renderTiles: function (counts, keepCounts) {
        const $t = $.DLNFrame;
        $('#tiles .cr-tile').each(function () {
            const level = $(this).data('level');
            $(this).toggleClass('is-active', $t.data.level === level).attr('aria-pressed', $t.data.level === level);
            if (counts) { $(this).find('b').text($t.num(counts[level] || 0, 0)); }
            else if (!keepCounts) { $(this).find('b').text('—'); }
        });
    },

    renderFoot: function (r) {
        $('#listFoot').text('Sayılan = sayım günü sonundaki Netsis bakiyesi; fark = sayım fişinin net etkisi (fazla çıkan giriş, eksik çıkan çıkış); '
            + 'sistemde = sayılan − fark. Önceki sayım ve aradaki giriş / çıkış aynı depodaki bir önceki sayım gününden bu yana. '
            + 'Çıkış türleri: depolara = merkez, şube ya da birim deposuna transfer; müşteriye = müşteri deposuna (5000 ve üstü) transfer; '
            + 'fatura = irsaliye / fatura ile satış; diğer = iade, devir ve açıklamasız transfer. Kullanım için ayrı çıkış fişi kesilmiyorsa kullanım sayımda eksik olarak çıkar. '
            + 'Olağan fark = önceki ' + r.typicalSessions + ' sayımdaki farkların ortancası (merkezde ve şubelerde kullanılan sarf çoğunlukla sayımla düşüldüğü için her ay benzer bir eksik çıkar). '
            + 'Büyük fark: hem fark hem olağan farktan sapma, sistemdeki / sayılan miktarın %' + Math.round(r.bigRatio * 100) + '\'inden ve '
            + r.bigMinPacks + ' paketten büyük. Fişte yok: sayım günü stoğu var ama fişte satırı yok (sayılmamış ya da farkı olmadığı için yazılmamış olabilir).');
    },

    /* ---------- Excel ---------- */

    exportExcel: function () {
        const $t = $.DLNFrame;
        const $btn = $('#btnExcel');
        const grid = $('#jqGrid');
        $.ajaxq('frame', {
            url: proxyPath + modulePath + 'getExcel',
            type: 'POST',
            dataType: 'json',
            data: $.extend($t.postData(), { sidx: grid.jqGrid('getGridParam', 'sortname') || '', sord: grid.jqGrid('getGridParam', 'sortorder') || '' }),
            beforeSend: function () { $btn.prop('disabled', true).find('i').attr('class', 'fas fa-circle-notch fa-spin'); },
            success: function (result) {
                if (result && result['resCode'] === 0 && result['resObject'] && result['resObject']['url']) {
                    window.location.href = result['resObject']['url'];   // ek olarak gelir; sayfa değişmez
                } else {
                    $.fn.ntyi({ type: 'error', layout: 'topRight', text: (result && result['resMsg']) || 'Excel hazırlanamadı.' });
                }
            },
            error: function () { $.fn.ntyi({ type: 'error', layout: 'topRight', text: 'Sunucuya ulaşılamadı.' }); },
            complete: function () { $btn.prop('disabled', false).find('i').attr('class', 'fas fa-file-excel'); }
        });
    },

    /* ---------- Kolonlar ---------- */

    columns: function () {
        const $t = $.DLNFrame;
        const esc = $t.esc;
        const dash = '<span class="cr-sub">—</span>';

        function level(v) {
            const b = $t.opt.levelBadge[v] || ['cr-badge-wait', v];
            return '<span class="cr-badge ' + b[0] + '">' + b[1] + '</span>';
        }
        function name(v, o, r) {
            const link = '../order_check/orderCheck-1.0.0.html?STOCK_CODE=' + encodeURIComponent(r['stockCode']);
            return '<div class="cr-name"><div>' + esc(v) + '</div><div class="cr-sub cr-mono">' + esc(r['stockCode'])
                + (r['category'] ? ' · ' + esc(r['category']) : '')
                + '<a href="' + link + '" target="_blank" rel="noopener" title="Bugünkü durumu aç (Sipariş öncesi kontrol)"><i class="fas fa-external-link-alt"></i></a>'
                + '</div></div>';
        }
        function depot(v, o, r) {
            return '<div class="cr-name"><div class="cr-mono">' + esc(v) + '</div>' + (r['depotName'] ? '<div class="cr-sub">' + esc(r['depotName']) + '</div>' : '') + '</div>';
        }
        function supplier(v, o, r) {
            const s = v || r['supplierCode'];
            return s ? '<span class="cr-sub" title="' + esc(s) + '">' + esc(s) + '</span>' : dash;
        }
        function qty(v, o, r) { return v === null || v === undefined ? dash : (Number(v) === 0 ? '<span class="cr-sub">0</span>' : $t.qtyMain(v, r)); }
        // Arası çıkışın türlere ayrımı: küçük ve soluk; sıfırsa boş
        function part(v, o, r) { return !v || Math.abs(Number(v)) < 0.0001 ? '' : '<span class="cr-sub">' + $t.qtyMain(v, r) + '</span>'; }
        function counted(v, o, r) { return v === null || v === undefined ? dash : '<b>' + $t.qtyMain(v, r) + '</b>'; }
        function diff(v, o, r) {
            if (v === null || v === undefined) { return dash; }
            if (Math.abs(Number(v)) < 0.0001) { return '<span class="cr-sub">0</span>'; }
            return '<span class="' + (Number(v) < 0 ? 'cr-diff-minus' : 'cr-diff-plus') + '">' + (Number(v) > 0 ? '+' : '') + $t.qtyMain(v, r) + '</span>';
        }
        function pct(v) {
            if (v === null || v === undefined) { return dash; }
            return (Number(v) > 0 ? '+' : '') + $t.num(Math.round(Number(v)), 0) + '%';
        }
        function typical(v, o, r) {
            if (v === null || v === undefined) { return '<span class="cr-sub" title="Önceki sayımlarda bu malzeme yok">—</span>'; }
            return '<span class="cr-sub">' + (Number(v) > 0 ? '+' : '') + $t.qtyMain(v, r) + '</span>';
        }

        const C = function (label, name, width, formatter, extra) {
            return $.extend({ label: label, name: name, index: name, width: width, formatter: formatter }, extra || {});
        };
        const R = { align: 'right' };
        return [
            C('Durum', 'level', 95, level),
            C('Malzeme', 'stockName', 240, name),
            C('Depo', 'depot', 110, depot),
            C('Son tedarikçi', 'supplierName', 170, supplier),
            C('Önceki sayım', 'prevCounted', 90, qty, R),
            C('Arası giriş', 'inQty', 85, qty, R),
            C('Arası çıkış', 'outQty', 85, qty, R),
            C('Çıkış: depolara', 'outDepot', 80, part, R),
            C('Çıkış: müşteriye', 'outCustomer', 80, part, R),
            C('Çıkış: fatura', 'outInvoice', 70, part, R),
            C('Çıkış: diğer', 'outOther', 70, part, R),
            C('Sistemde', 'system', 90, qty, R),
            C('Sayılan', 'counted', 90, counted, R),
            C('Fark', 'diff', 90, diff, R),
            C('Fark %', 'diffPct', 65, pct, R),
            C('Olağan fark', 'typical', 90, typical, R)
        ];
    },

    /* ---------- Birim ve biçim ---------- */

    toMain: function (q, r) { return r.perUnit2 ? q / r.perUnit2 : q; },
    qtyMain: function (q, r) {
        const $t = $.DLNFrame;
        const v = $t.toMain(Number(q) || 0, r);
        const shown = Math.abs(v) < 10 && !Number.isInteger(v) ? Math.round(v * 10) / 10 : Math.round(v);
        return $t.num(shown, 1) + ' ' + $t.esc($t.unitName(r.perUnit2 ? r.unit2 : r.unit1));
    },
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
