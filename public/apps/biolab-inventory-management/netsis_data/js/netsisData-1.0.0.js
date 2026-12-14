/**
 * Stok Kontrol — Netsis verileri
 *
 * - Netsis'ten canlı okunan veri setleri: depo stokları, stok kartları, lot / SKT, hareketler, satın alma siparişleri ve
 *   tarih kontrolü (yanlış yıl / dönem dışı / ileri tarihli hareketler).
 * - Veri seti değişince jqGrid o setin kolonlarıyla yeniden kurulur (GridUnload); süzgeçler postData ile gider.
 * - Miktarlar Netsis'in 1. biriminde (AD = test / adet); depo stoklarında 2. birim (kit / paket) karşılığı da gösterilir.
 * - Hiçbir kayıt değiştirilmez.
 */
// Proxy klasörüne (public/lib/php/proxy) göre ekran PHP'sinin yolu. proxyPath lib.js'te site kökünden tanımlı.
const modulePath = 'app=../../../apps/biolab-inventory-management/netsis_data/php/netsisData-1.0.0@';

$(document).ready(function () {
    $.DLNFrame.init();
    if(workInFrame){
        $.DLN.LangManager.loadLanguageResource(['general.json','inv_netsis_data/netsisData-1.0.0.json']);
    }else {
        $.DLN.loginManager.checkLoginTimer($.DLN.loginManager, function () {
            $.DLN.LangManager.loadLanguageResource(['general.json','inv_netsis_data/netsisData-1.0.0.json']);
        });
    }
});

$.DLNFrame = {
    data: {
        lang: null,
        dataset: 'stock',
        gridReady: false,
        timer: null
    },
    opt: {
        storeKey: 'inv.netsisData.',
        hints: {
            stock:    'Depo bazında giriş − çıkış (TBLSTOKPH)',
            material: 'Stok kartı ve Depo 1 / 11 bakiyesi (TBLSTSABIT)',
            lot:      'Lot × depo bakiyesi ve SKT (TBLSERITRA)',
            move:     'Stok hareketleri (TBLSTHAR)',
            order:    'Sipariş satırı ve bağlı girişler (TBLSIPATRA)',
            datecheck:'Tarihi şüpheli hareketler: tarih aralığıyla alınan raporlarda görünmez, bakiyeyi eksi gösterebilir. Netsis\'te fiş tarihi düzeltilmeli.'
        },
        reasons: {
            DOC_YEAR:      ['nd-badge-danger', 'Yıl yanlış', 'Fiş numarasındaki yıl, hareket tarihinin yılından büyük: tarih girilirken yıl yanlış seçilmiş olabilir'],
            OUT_OF_PERIOD: ['nd-badge-warn', 'Dönem dışı', 'Tarih, şirket veritabanının yılı dışında: bu yılın tarih aralığıyla alınan raporlarda görünmez'],
            FUTURE:        ['nd-badge-warn', 'İleri tarih', 'Tarih bugünden ileri']
        },
        onlyBalanceText: { stock: 'Yalnız bakiyesi olanlar', material: 'Yalnız bakiyesi olanlar', lot: 'Yalnız bakiyesi olanlar', order: 'Yalnız açık siparişler' },
        defaultSort: { stock: ['stockName', 'asc'], material: ['stockName', 'asc'], lot: ['expiryDate', 'asc'], move: ['moveDate', 'desc'], order: ['orderDate', 'desc'], datecheck: ['reason', 'asc'] }
    },

    init: function () {
        const $t = $.DLNFrame;
        $t.setEvent();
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

        $('#ndSets').on('click', '.nd-set', function () {
            const set = $(this).data('set');
            if (set === $d.dataset) { return; }
            $t.storeSet('dataset', set);
            $t.showDataset(set);
        });
        $('#DATABASE').on('change', function () { $t.storeSet('database', $(this).val() || ''); $t.reloadGrid(true); });
        $('#F_DEPOT, #F_HTUR, #F_GCKOD, #F_EXPIRY_DAYS, #F_DATE_FROM, #F_DATE_TO, #F_ONLY_BALANCE, #F_ARUNA')
            .on('change', function () { $t.reloadGrid(true); });
        $('#F_Q').on('input', function () {
            clearTimeout($d.timer);
            $d.timer = setTimeout(function () { $t.reloadGrid(true); }, 350);
        });
        $(window).on('resize', function () {
            if ($d.gridReady) { $('#jqGrid').jqGrid('setGridWidth', $('#gridBox').width()); }
        });
    },

    start: function () {
        const $t = $.DLNFrame;
        // Hareket / sipariş için varsayılan tarih aralığı: son 30 gün
        $('#F_DATE_FROM').val(moment().subtract(30, 'days').format('YYYY-MM-DD'));
        $('#F_DATE_TO').val(moment().format('YYYY-MM-DD'));
        $t.data.dataset = $t.storeGet('dataset') || 'stock';
        $t.initDATABASE();
    },



    initDATABASE: function () {
        const $t = $.DLNFrame;
        $('#DATABASE').slb({
            field:{ value:'database', text:'databaseText', disabledFL:'activeFl' },
            select2:{ placeholder:'Şirket yok', allowClear:false, minimumResultsForSearch:-1, width:'100%' },
            ajax:{ url:proxyPath + modulePath + 'getDATABASE' },
            event:{ afterLoad:function (el) {
                const saved = $t.storeGet('database');
                const $el = $(el);
                if (saved && $el.find('option[value="' + saved + '"]').length) {
                    $el.val(saved);
                } else if (!$el.val()) {
                    $el.val($el.find('option[value!=""]').first().val());
                }
                $el.trigger('change.select2');
                $t.showDataset($t.data.dataset);
            } }
        });
    },

    /* ---------- Veri seti ---------- */

    showDataset: function (set) {
        const $t = $.DLNFrame;
        const $d = $t.data;
        if (!$t.columns()[set]) { set = 'stock'; }
        $d.dataset = set;

        $('#ndSets .nd-set').removeClass('active').filter('[data-set="' + set + '"]').addClass('active');
        $('#setHint').text($t.opt.hints[set]);
        $('[data-sets]').each(function () {
            $(this).prop('hidden', String($(this).data('sets')).split(' ').indexOf(set) < 0);
        });
        $('#onlyBalanceText').text($t.opt.onlyBalanceText[set] || '');

        if ($d.gridReady) { $('#jqGrid').jqGrid('GridUnload'); }
        // Veri seti değişince liste hafifçe yeniden belirir (CSS: nd-in)
        const box = document.getElementById('gridBox');
        box.style.animation = 'none'; void box.offsetWidth; box.style.animation = '';
        $t.initGrid(set);
    },

    initGrid: function (set) {
        const $t = $.DLNFrame;
        const $d = $t.data;
        const sort = $t.opt.defaultSort[set];

        $('#gridMsg').prop('hidden', true);
        $('#jqGrid').jqg({
            url: proxyPath + modulePath + 'getGridList',
            datatype: 'json',
            postData: $t.postData(),
            sortname: sort[0],
            sortorder: sort[1],
            colModel: $t.columns()[set],
            pager: '#jqGridPager',
            fluidHeight: false,
            height: 'auto',
            rowNum: 50,
            rowList: [50, 100, 200, 500],
            rowattr: function (rd, cur) {
                if (set !== 'lot' || !cur || cur['daysLeft'] === null || cur['daysLeft'] === undefined) { return {}; }
                const days = Number(cur['daysLeft']);
                return days < 0 ? { 'class': 'nd-row-expired' } : (days <= 90 ? { 'class': 'nd-row-soon' } : {});
            },
            loadComplete: function (data) {
                if (!data) { return; }
                const obj = data['resObject'] || {};
                if (obj['readAt']) { $('#readAt').text('Son okuma: ' + obj['readAt'] + ' · ' + (obj['database'] || '')); }
                let msg = '';
                if (data['resCode'] !== 0 && data['resCode'] !== '0') {
                    msg = data['resMsg'] || 'Liste alınamadı.';
                    $.fn.ntyi({ type: 'error', layout: 'topRight', text: msg });
                } else if (!Number(data['records'])) {
                    msg = 'Bu süzgeçlerle kayıt yok.';
                }
                $('#gridMsg').text(msg).prop('hidden', !msg);
            },
            loadError: function () {
                $.fn.ntyi({ type: 'error', layout: 'topRight', text: 'Sunucuya ulaşılamadı. Sayfayı yenileyin.' });
            }
        });
        $d.gridReady = true;
    },

    postData: function () {
        const $t = $.DLNFrame;
        return {
            DATASET: $t.data.dataset,
            DATABASE: $('#DATABASE').val() || '',
            DEPOT: $('#F_DEPOT').val() || '1,11',
            ARUNA: $('#F_ARUNA').is(':checked') ? 'Y' : 'N',
            Q: $.trim($('#F_Q').val()),
            DATE_FROM: $('#F_DATE_FROM').val() || '',
            DATE_TO: $('#F_DATE_TO').val() || '',
            HTUR: $('#F_HTUR').val() || '',
            GCKOD: $('#F_GCKOD').val() || '',
            ONLY_BALANCE: $('#F_ONLY_BALANCE').is(':checked') ? 'Y' : 'N',
            EXPIRY_DAYS: $('#F_EXPIRY_DAYS').val() || '0'
        };
    },

    // Süzgeç değişti: 1. sayfaya dön
    reloadGrid: function (resetPage) {
        const $t = $.DLNFrame;
        if (!$t.data.gridReady) { return; }
        const param = { datatype: 'json', postData: $t.postData() };
        if (resetPage) { param.page = 1; }
        $('#jqGrid').jqGrid('setGridParam', param).trigger('reloadGrid');
    },

    /* ---------- Kolonlar ---------- */

    columns: function () {
        const $t = $.DLNFrame;
        const esc = function (v) { return $('<span>').text(v === null || v === undefined ? '' : v).html(); };
        const dash = '<span class="nd-sub">—</span>';

        function text(cellvalue) { return cellvalue === null || cellvalue === undefined || cellvalue === '' ? dash : esc(cellvalue); }
        function code(cellvalue) { return '<span class="nd-mono">' + esc(cellvalue) + '</span>'; }
        function depot(cellvalue) { return '<span class="nd-badge nd-badge-info">' + esc(cellvalue) + '</span>'; }
        function name(cellvalue, o, r) {
            return esc(cellvalue) + (r['category'] ? ' <span class="nd-sub">· ' + esc(r['category']) + '</span>' : '');
        }
        function qty(cellvalue, o, r) {
            if (cellvalue === null || cellvalue === undefined || cellvalue === '') { return dash; }
            const n = Number(cellvalue);
            return '<span class="nd-mono' + (n < 0 ? ' nd-neg' : '') + '">' + $t.num(n, 3) + '</span>'
                + (r['unit1'] ? ' <span class="nd-sub">' + esc(r['unit1']) + '</span>' : '');
        }
        function num0(cellvalue) { return cellvalue === null || cellvalue === undefined || cellvalue === '' ? dash : '<span class="nd-mono">' + $t.num(Number(cellvalue), 3) + '</span>'; }
        function price(cellvalue) { return Number(cellvalue) ? '<span class="nd-mono">' + $t.num(Number(cellvalue), 2) + '</span>' : dash; }
        function date(cellvalue) { return cellvalue ? moment(cellvalue, 'YYYY-MM-DD HH:mm:ss').format('DD.MM.YYYY') : dash; }
        // 2. birim karşılığı: "20 KT"
        function qty2(cellvalue, o, r) {
            if (!r['unit2'] || r['unit2'] === r['unit1'] || cellvalue === null || cellvalue === undefined) { return dash; }
            return '<span class="nd-mono">' + $t.num(Number(cellvalue), 2) + '</span> <span class="nd-sub">' + esc(r['unit2']) + '</span>';
        }
        function perUnit2(cellvalue, o, r) {
            if (!r['unit2'] || r['unit2'] === r['unit1']) { return dash; }
            return '1 ' + esc(r['unit2']) + ' = <span class="nd-mono">' + $t.num(Number(cellvalue), 3) + '</span> ' + esc(r['unit1']);
        }
        function yesNo(cellvalue) { return cellvalue === 'E' ? '<span class="nd-badge nd-badge-ok">Evet</span>' : '<span class="nd-badge nd-badge-wait">Hayır</span>'; }
        function daysLeft(cellvalue) {
            if (cellvalue === null || cellvalue === undefined) { return '<span class="nd-badge nd-badge-wait" title="Netsis\'te bu lot için SKT girilmemiş">SKT yok</span>'; }
            const d = Number(cellvalue);
            if (d < 0) { return '<span class="nd-badge nd-badge-danger">' + Math.abs(d) + ' gün geçti</span>'; }
            return '<span class="nd-badge ' + (d <= 30 ? 'nd-badge-danger' : (d <= 90 ? 'nd-badge-warn' : 'nd-badge-ok')) + '">' + d + ' gün</span>';
        }
        function moveType(cellvalue, o, r) { return '<span class="nd-badge nd-badge-info" title="' + esc(r['moveTypeName']) + '">' + esc(cellvalue) + '</span> ' + esc(r['moveTypeName']); }
        function inOut(cellvalue) { return cellvalue === 'G' ? '<span class="nd-badge nd-badge-ok">Giriş</span>' : '<span class="nd-badge nd-badge-warn">Çıkış</span>'; }
        function reason(cellvalue) {
            const b = $t.opt.reasons[cellvalue] || ['nd-badge-wait', cellvalue, ''];
            return '<span class="nd-badge ' + b[0] + '" title="' + esc(b[2]) + '">' + esc(b[1]) + '</span>';
        }
        function edited(cellvalue) { return cellvalue ? moment(cellvalue, 'YYYY-MM-DD HH:mm:ss').format('DD.MM.YYYY HH:mm') : dash; }
        function lead(cellvalue) { return cellvalue === null || cellvalue === undefined ? dash : '<span class="nd-mono">' + cellvalue + '</span> gün'; }

        const C = function (label, name, width, formatter, extra) {
            return $.extend({ label: label, name: name, index: name, width: width, formatter: formatter }, extra || {});
        };
        const R = { align: 'right' };
        const NS = { sortable: false };

        return {
            stock: [
                C('Depo', 'depot', 60, depot, { align: 'center' }),
                C('Stok kodu', 'stockCode', 100, code),
                C('Malzeme', 'stockName', 300, name),
                C('Toplam giriş', 'inQty', 120, qty, R),
                C('Toplam çıkış', 'outQty', 120, qty, R),
                C('Bakiye', 'balance', 120, qty, R),
                C('Bakiye (2. birim)', 'balance2', 120, qty2, $.extend({}, R, NS)),
                C('Yolda', 'onWay', 90, num0, $.extend({}, R, NS)),
                C('Sipariş toplamı', 'orderedQty', 110, num0, R),
                C('Teslim toplamı', 'deliveredQty', 110, num0, $.extend({}, R, NS)),
                C('Son giriş fiyatı', 'lastPrice', 110, price, $.extend({}, R, NS))
            ],
            material: [
                C('Stok kodu', 'stockCode', 100, code),
                C('Malzeme', 'stockName', 280, text),
                C('Kategori', 'category', 90, text),
                C('Grup', 'groupCode', 80, text),
                C('Var. depo', 'depot', 70, depot, { align: 'center' }),
                C('Birim', 'unit1', 60, text, NS),
                C('2. birim', 'perUnit2', 140, perUnit2, NS),
                C('Lot takipli', 'lotTracked', 80, yesNo, $.extend({ align: 'center' }, NS)),
                C('Üretici kodu', 'makerCode', 110, text, NS),
                C('Tedarikçi', 'supplierCode', 90, text, NS),
                C('Depo 1 bakiye', 'balance1', 110, qty, R),
                C('Depo 11 bakiye', 'balance11', 110, qty, R)
            ],
            lot: [
                C('Depo', 'depot', 60, depot, { align: 'center' }),
                C('Stok kodu', 'stockCode', 90, code),
                C('Malzeme', 'stockName', 260, name),
                C('Lot', 'lotNo', 130, code),
                C('SKT', 'expiryDate', 95, date),
                C('Kalan', 'daysLeft', 100, daysLeft, { align: 'center' }),
                C('Giriş', 'inQty', 100, qty, $.extend({}, R, NS)),
                C('Çıkış', 'outQty', 100, qty, $.extend({}, R, NS)),
                C('Bakiye', 'balance', 110, qty, R),
                C('İlk hareket', 'firstDate', 95, date),
                C('Son hareket', 'lastDate', 95, date, NS)
            ],
            move: [
                C('Tarih', 'moveDate', 90, date),
                C('Fiş no', 'docNo', 130, code),
                C('Depo', 'depot', 60, depot, { align: 'center' }),
                C('Stok kodu', 'stockCode', 90, code),
                C('Malzeme', 'stockName', 240, text),
                C('Tür', 'moveType', 140, moveType),
                C('G/Ç', 'inOut', 70, inOut, $.extend({ align: 'center' }, NS)),
                C('Miktar', 'qty', 110, qty, R),
                C('Net fiyat', 'netPrice', 100, price, $.extend({}, R, NS)),
                C('Cari', 'accountCode', 110, text),
                C('Açıklama', 'note', 140, text, NS),
                C('Sipariş no', 'orderNo', 130, text, NS)
            ],
            order: [
                C('Sipariş no', 'orderNo', 130, code),
                C('Sıra', 'line', 50, text, $.extend({ align: 'center' }, NS)),
                C('Tarih', 'orderDate', 90, date),
                C('Termin', 'dueDate', 90, date),
                C('Depo', 'depot', 60, depot, { align: 'center' }),
                C('Stok kodu', 'stockCode', 90, code),
                C('Malzeme', 'stockName', 240, text),
                C('Sipariş', 'qty', 100, qty, R),
                C('Teslim alınan', 'receivedQty', 110, qty, $.extend({}, R, NS)),
                C('Kalan', 'openQty', 100, qty, R),
                C('İlk teslim', 'firstReceipt', 90, date, NS),
                C('Tedarik süresi', 'leadDays', 100, lead, R),
                C('Tedarikçi', 'supplierCode', 100, text)
            ],
            datecheck: [
                C('Sorun', 'reason', 95, reason),
                C('Tarih', 'moveDate', 90, date),
                C('Fiş no', 'docNo', 140, code),
                C('Depo', 'depot', 60, depot, { align: 'center' }),
                C('Stok kodu', 'stockCode', 90, code),
                C('Malzeme', 'stockName', 240, text),
                C('Tür', 'moveType', 130, moveType, NS),
                C('G/Ç', 'inOut', 70, inOut, $.extend({ align: 'center' }, NS)),
                C('Miktar', 'qty', 110, qty, R),
                C('Cari', 'accountCode', 100, text, NS),
                C('Açıklama', 'note', 120, text, NS),
                C('Son düzeltme', 'editedAt', 120, edited)
            ]
        };
    },

    /* ---------- Yardımcılar ---------- */

    // Türkçe sayı biçimi; ondalık en fazla 'digits' hane, gereksiz sıfırlar atılır
    num: function (n, digits) {
        if (!isFinite(n)) { return ''; }
        return n.toLocaleString('tr-TR', { minimumFractionDigits: 0, maximumFractionDigits: digits });
    },

    storeGet: function (key) {
        try { return window.localStorage.getItem($.DLNFrame.opt.storeKey + key); } catch (e) { return null; }
    },
    storeSet: function (key, value) {
        try { window.localStorage.setItem($.DLNFrame.opt.storeKey + key, value); } catch (e) { /* gizli pencere */ }
    }
};
