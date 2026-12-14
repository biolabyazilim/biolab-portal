/**
 * Stok Kontrol — Sipariş sonrası kontrol
 *
 * - jqGrid (getGridList): seçilen dönemde Netsis'e girilmiş ARUNA satın alma siparişleri; her satırda sipariş günündeki elde / yolda /
 *   aylık tüketim, kaç gün yetiyordu, kaç gün daha beklenebilirdi ve sipariş sonrası fazla miktar. Sayfalama, sıralama, süzme sunucuda.
 * - Durum kutuları (gerekmiyordu / fazla miktar / erken / tüketim yoktu / uygun) LEVEL süzgecidir; sayıları resObject.counts'tan.
 * - Tedarikçi süzgeci select2 (aramalı, $.fn.slb): seçenekler o dönemin siparişlerindeki tedarikçiler; dönem değişince yenilenir.
 * - Malzeme adının yanındaki simge, malzemenin bugünkü kartını (Sipariş öncesi kontrol) yeni sekmede açar.
 * - Miktarlar 2. birim (kit / paket) varsa onunla gösterilir. Dönem ve durum süzgeci saklanır.
 */
// Proxy klasörüne (public/lib/php/proxy) göre ekran PHP'sinin yolu. proxyPath lib.js'te site kökünden tanımlı.
const modulePath = 'app=../../../apps/biolab-inventory-management/order_review/php/orderReview-1.0.0@';

$(document).ready(function () {
    $.DLNFrame.init();
    if(workInFrame){
        $.DLN.LangManager.loadLanguageResource(['general.json','inv_order_review/orderReview-1.0.0.json']);
    }else {
        $.DLN.loginManager.checkLoginTimer($.DLN.loginManager, function () {
            $.DLN.LangManager.loadLanguageResource(['general.json','inv_order_review/orderReview-1.0.0.json']);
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
        storeKey: 'inv.orderReview.',
        unitNames: { AD: 'adet', KT: 'kit', PK: 'paket', KU: 'kutu', KL: 'koli', LT: 'lt', ML: 'ml', GR: 'gr', KG: 'kg', TK: 'takım', SE: 'set', RL: 'rulo' },
        levelBadge: {
            NOT_NEEDED: ['or-badge-danger', 'Gerekmiyordu'], TOO_MUCH: ['or-badge-excess', 'Fazla miktar'], EARLY: ['or-badge-warn', 'Erken'],
            NO_USE: ['or-badge-wait', 'Tüketim yoktu'], OK: ['or-badge-ok', 'Uygun']
        },
        levelTitle: { NOT_NEEDED: 'Gerekmiyordu', TOO_MUCH: 'Fazla miktar', EARLY: 'Erken verilenler', NO_USE: 'Tüketim yoktu', OK: 'Uygun', INTERIM: 'Ara siparişler' }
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

        $('#quick').on('click', 'button', function () {
            const days = Number($(this).data('days'));
            $('#F_DATE_TO').val(moment().format('YYYY-MM-DD'));
            $('#F_DATE_FROM').val(moment().subtract(days, 'days').format('YYYY-MM-DD'));
            $t.onPeriod();
        });
        $('#F_DATE_FROM, #F_DATE_TO').on('change', function () { $t.onPeriod(); });
        $('#F_Q').on('input search', function () {
            clearTimeout($d.timer);
            $d.timer = setTimeout(function () { $t.reloadGrid(true); }, 300);
        });
        $('#tiles').on('click', '.or-tile', function () {
            const level = $(this).data('level');
            $d.level = $d.level === level ? '' : level;   // etkin kutuya yeniden tıklayınca süzgeç kalkar
            $t.storeSet('level', $d.level);
            $t.reloadGrid(true);
        });
        $('#btnRefresh').on('click', function () { $d.refresh = true; $t.reloadGrid(false); });
    },

    start: function () {
        const $t = $.DLNFrame;
        const $d = $t.data;
        $d.level = $t.storeGet('level') || '';
        const days = Number($t.storeGet('days') || 30);
        $('#F_DATE_TO').val(moment().format('YYYY-MM-DD'));
        $('#F_DATE_FROM').val(moment().subtract(days, 'days').format('YYYY-MM-DD'));
        $t.markQuick();
        $t.initF_SUPPLIER();
        $t.initGrid();
    },

    // Dönem değişti: hazır düğmeyi işaretle, gün sayısını sakla, listeyi baştan yükle
    onPeriod: function () {
        const $t = $.DLNFrame;
        const days = $t.markQuick();
        if (days) { $t.storeSet('days', days); }
        $t.reloadGrid(true);
        $t.initF_SUPPLIER();   // seçenekler dönemin siparişlerinden
    },

    markQuick: function () {
        const from = $('#F_DATE_FROM').val(), to = $('#F_DATE_TO').val();
        const days = to === moment().format('YYYY-MM-DD') && from ? moment(to).diff(moment(from), 'days') : 0;
        $('#quick button').removeClass('active').filter('[data-days="' + days + '"]').addClass('active');
        return days;
    },

    // Tedarikçi süzgeci (select2, aramalı): seçili dönemin siparişlerindeki tedarikçiler; boş = tümü
    initF_SUPPLIER: function () {
        const $t = $.DLNFrame;
        const keep = $('#F_SUPPLIER').val() || $t.storeGet('supplier') || '';
        // Seçenekler gelene kadar kayıtlı değer kutuda dursun: ilk liste isteği de buna göre süzülür
        if (keep && !$('#F_SUPPLIER').val()) { $('#F_SUPPLIER').append(new Option(keep, keep, true, true)); }
        $('#F_SUPPLIER').off('change.sup').slb({
            field:{ value:'supplierCode', text:'supplierText', disabledFL:'activeFl' },
            select2:{ placeholder:'Tüm tedarikçiler', allowClear:true, minimumResultsForSearch:0, width:'100%' },
            ajax:{ url:proxyPath + modulePath + 'getSUPPLIER_CODE', postData:{ DATE_FROM: $('#F_DATE_FROM').val() || '', DATE_TO: $('#F_DATE_TO').val() || '' } },
            event:{ afterLoad:function (el) {
                const had = $(el).find('option[value="' + keep + '"]').length > 0;
                if (keep && had) { $(el).val(keep).trigger('change.select2'); }
                // Seçili tedarikçinin bu dönemde siparişi yoksa süzgeç kalkar
                if (keep && !had) { $t.storeSet('supplier', ''); $t.reloadGrid(true); }
                $(el).on('change.sup', function () { $t.storeSet('supplier', $(this).val() || ''); $t.reloadGrid(true); });
            } }
        });
    },

    /* ---------- Liste ---------- */

    initGrid: function () {
        const $t = $.DLNFrame;
        const $d = $t.data;
        $t.renderTiles(null);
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
                    msg = 'Bu dönemde ve süzgeçte sipariş satırı yok.';
                }
                $('#gridMsg').text(msg).prop('hidden', !msg);
                if (obj['counts']) { $t.renderTiles(obj['counts']); }
                $('#listTitle').text($d.level ? $t.opt.levelTitle[$d.level] : 'Tüm sipariş satırları');
                $('#listSub').text(obj['readAt'] ? $t.num(Number(data['records']) || 0, 0) + ' satır · ' + $t.date(obj['from']) + ' – ' + $t.date(obj['to'])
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
            DATE_FROM: $('#F_DATE_FROM').val() || '',
            DATE_TO: $('#F_DATE_TO').val() || '',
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
        $('#tiles .or-tile').each(function () {
            const level = $(this).data('level');
            $(this).toggleClass('is-active', $t.data.level === level).attr('aria-pressed', $t.data.level === level);
            if (counts) { $(this).find('b').text($t.num(counts[level] || 0, 0)); }
            else if (!keepCounts) { $(this).find('b').text('—'); }
        });
    },

    renderFoot: function (r) {
        $('#listFoot').text('Sipariş günündeki durum: elde = bugünkü bakiyeden o günden sonraki hareketler geri alınarak; yolda = daha önce verilmiş, '
            + 'o güne kadar girişi yapılmamış siparişler; tüketim = önceki 90 gün (az hareketliyse 180). Hedef = günlük tüketim × (tedarik süresi + '
            + r.targetDays + ' gün). Elde + yolda hedefi karşılıyorsa sipariş gerekmiyordu (' + r.earlyDays + ' günden az erkense "erken"); '
            + 'sipariş sonrası hedefin ' + r.excessRatio + ' katını ve ' + Math.round(r.excessMinDays / 30) + ' ayı aştıysa fazla miktar. '
            + 'Min-max ile izlenen malzemede (mm) elde + yolda min seviyesinin üstündeyse sipariş gerekmiyordu; sipariş sonrası max seviyesinin 1,2 katı aşıldıysa fazla miktar. '
            + 'Ara sipariş: periyodu girilmiş tedarikçiye, önceki siparişten periyodun yarısından kısa süre sonra verilen sipariş. Kurallar bugünkü Min-max ayarlarına göredir. '
            + 'Girişlerin çoğu Netsis\'te siparişe bağlanmadığı için "yolda" tahminidir: işaretli satırları inceleyin.');
    },

    /* ---------- Kolonlar ---------- */

    columns: function () {
        const $t = $.DLNFrame;
        const esc = $t.esc;
        const dash = '<span class="or-sub">—</span>';

        // Durum + işaretler: ara sipariş (periyot dışında), min-max kuralı
        function level(v, o, r) {
            const b = $t.opt.levelBadge[v] || ['or-badge-wait', v];
            let html = '<span class="or-badge ' + b[0] + '">' + b[1] + '</span>';
            if (r['interim']) {
                html += ' <span class="or-badge or-badge-teal" title="Bu tedarikçiye önceki sipariş ' + $t.date(r['prevOrder']) + '; periyot ' + r['cycle'] + ' gün">ara</span>';
            }
            if (r['mode'] === 'MINMAX') {
                html += ' <span class="or-badge or-badge-info" title="Min-max: min ' + $t.qtyMain(r['min'], r) + ', max ' + $t.qtyMain(r['max'], r) + '">mm</span>';
            }
            return html;
        }
        // Tarih + sipariş no · depo (tek sütun, dar ekranda yer kazanmak için)
        function order(v, o, r) {
            return $t.date(v) + '<div class="or-sub"><span class="or-mono">#' + esc(r['orderNo']) + '</span> · Depo ' + esc(r['depot']) + '</div>';
        }
        function name(v, o, r) {
            const link = '../order_check/orderCheck-1.0.0.html?STOCK_CODE=' + encodeURIComponent(r['stockCode']);
            return '<div class="or-name"><div>' + esc(v) + '</div><div class="or-sub or-mono">' + esc(r['stockCode'])
                + (r['category'] ? ' · ' + esc(r['category']) : '')
                + '<a href="' + link + '" target="_blank" rel="noopener" title="Bugünkü durumu aç (Sipariş öncesi kontrol)"><i class="fas fa-external-link-alt"></i></a>'
                + '</div></div>';
        }
        function supplier(v, o, r) {
            const s = v || r['supplierCode'];
            return s ? '<span class="or-sub" title="' + esc(s) + '">' + esc(s) + '</span>' : dash;
        }
        function qty(v, o, r) { return Number(v) > 0 ? $t.qtyMain(v, r) : dash; }
        function ordered(v, o, r) { return '<b>' + $t.qtyMain(v, r) + '</b>'; }
        function monthly(v, o, r) {
            if (!(Number(v) > 0)) { return dash; }
            return $t.qtyMain(v, r) + (r['countBased'] ? ' <span class="or-badge or-badge-wait" title="Tüketimin çoğu ay sonu sayımından">sayım</span>' : '');
        }
        function days(v) { return v === null || v === undefined ? dash : $t.daysText(Number(v)); }
        function wait(v) {
            if (v === null || v === undefined || Number(v) < 1) { return dash; }
            return '<span style="color:#c4321f">' + $t.daysText(Number(v)) + '</span>';
        }
        function excess(v, o, r) { return Number(v) > 0 && r['level'] !== 'OK' ? '<b style="color:#c4321f">' + $t.qtyMain(v, r) + '</b>' : dash; }

        const C = function (label, name, width, formatter, extra) {
            return $.extend({ label: label, name: name, index: name, width: width, formatter: formatter }, extra || {});
        };
        const R = { align: 'right' };
        return [
            C('Durum', 'level', 130, level),
            C('Sipariş tarihi', 'orderDate', 95, order),
            C('Malzeme', 'stockName', 230, name),
            C('Tedarikçi', 'supplierName', 170, supplier),
            C('Miktar', 'qty', 80, ordered, R),
            C('O an elde', 'onHand', 80, qty, R),
            C('O an yolda', 'onWay', 80, qty, R),
            C('Aylık', 'monthly', 85, monthly, R),
            C('Önce yeter', 'coverBefore', 75, days, R),
            C('Bekleme payı', 'waitDays', 85, wait, R),
            C('Sonra yeter', 'coverAfter', 80, days, R),
            C('Fazla', 'excess', 80, excess, R)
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
    daysText: function (d) {
        if (d >= 60) { return (Math.round(d / 30 * 10) / 10).toLocaleString('tr-TR') + ' ay'; }
        return Math.round(d) + ' gün';
    },
    num: function (n, digits) { return isFinite(n) ? n.toLocaleString('tr-TR', { minimumFractionDigits: 0, maximumFractionDigits: digits }) : ''; },
    date: function (v) { return v ? moment(String(v).substr(0, 10), 'YYYY-MM-DD').format('DD.MM.YYYY') : '—'; },
    esc: function (v) { return $('<span>').text(v === null || v === undefined ? '' : v).html(); },

    storeGet: function (key) {
        try { return window.localStorage.getItem($.DLNFrame.opt.storeKey + key); } catch (e) { return null; }
    },
    storeSet: function (key, value) {
        try { window.localStorage.setItem($.DLNFrame.opt.storeKey + key, value); } catch (e) { /* gizli pencere */ }
    }
};
