/**
 * Stok Kontrol — Sipariş öncesi kontrol
 *
 * - Açılışta jqGrid (getGridList): tüm ARUNA malzemelerinin durumu; sayfalama, sıralama ve süzme sunucuda.
 *   Durum kutuları (acil / sipariş / fazla / hareketsiz / tamam) LEVEL süzgecidir, sayıları resObject.counts'tan gelir.
 *   Satıra tıklayınca kart açılır, "Liste" / Esc ile dönülür.
 * - Arama kutusuna yazdıkça (en az 2 harf) searchMaterial; sonuçtan seçince getCheck ile kart dolar.
 * - Kart: hüküm bandı, özet kutuları (elde, yolda, aylık tüketim, ne kadar yeter), açık siparişler, tedarikçiler (jqGrid, yerel veri),
 *   12 aylık tüketim, lotlar, hesap açıklaması.
 * - Miktarlar 2. birim (kit / paket) varsa onunla gösterilir; Netsis'teki 1. birim (test / adet) alt satırda.
 * - Adres çubuğunda ?STOCK_CODE=S27 verilirse o malzeme açılır. Durum süzgeci saklanmaz (her açılışta tümü); Excel düğmesi süzgeçli listenin tamamını indirir.
 */
// Proxy klasörüne (public/lib/php/proxy) göre ekran PHP'sinin yolu. proxyPath lib.js'te site kökünden tanımlı.
const modulePath = 'app=../../../apps/biolab-inventory-management/order_check/php/orderCheck-1.0.0@';

$(document).ready(function () {
    $.DLNFrame.init();
    if(workInFrame){
        $.DLN.LangManager.loadLanguageResource(['general.json','inv_order_check/orderCheck-1.0.0.json']);
    }else {
        $.DLN.loginManager.checkLoginTimer($.DLN.loginManager, function () {
            $.DLN.LangManager.loadLanguageResource(['general.json','inv_order_check/orderCheck-1.0.0.json']);
        });
    }
});

$.DLNFrame = {
    data: {
        lang: null,
        timer: null,
        searchSeq: 0,
        results: [],
        active: -1,
        check: null,
        level: '',                            // durum süzgeci ('' = tümü)
        gridReady: false,
        refresh: false,                       // bir sonraki istekte Netsis'ten yeniden oku
        listTimer: null
    },
    opt: {
        storeKey: 'inv.orderCheck.',
        // Netsis birim kısaltmaları → okunur ad
        unitNames: { AD: 'adet', KT: 'kit', PK: 'paket', KU: 'kutu', KL: 'koli', LT: 'lt', ML: 'ml', GR: 'gr', KG: 'kg', TK: 'takım', SE: 'set', RL: 'rulo' },
        months: ['Oca', 'Şub', 'Mar', 'Nis', 'May', 'Haz', 'Tem', 'Ağu', 'Eyl', 'Eki', 'Kas', 'Ara'],
        verdictIcon: { OK: 'fa-check-circle', IDLE: 'fa-pause-circle', ORDER: 'fa-shopping-cart', URGENT: 'fa-exclamation-triangle', EXCESS: 'fa-layer-group', LATE: 'fa-hourglass-half' },
        levelBadge: {
            URGENT: ['oc-badge-danger', 'Acil'], LATE: ['oc-badge-late', 'Gecikmiş'], ORDER: ['oc-badge-warn', 'Sipariş'], EXCESS: ['oc-badge-excess', 'Fazla'],
            IDLE: ['oc-badge-wait', 'Hareketsiz'], OK: ['oc-badge-ok', 'Tamam']
        },
        levelTitle: { URGENT: 'Acil', LATE: 'Gecikmiş sipariş', ORDER: 'Sipariş gerekli', EXCESS: 'Fazla stok', IDLE: 'Hareketsiz', OK: 'Tamam' }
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

        $('#SEARCH').on('input', function () {
            clearTimeout($d.timer);
            const q = $.trim($(this).val());
            if (q.length < 2) { $t.closeResults(); return; }
            $d.timer = setTimeout(function () { $t.search(q); }, 250);
        }).on('keydown', function (e) {
            const n = $d.results.length;
            if (e.key === 'ArrowDown' && n) { e.preventDefault(); $t.setActive(($d.active + 1) % n); }
            else if (e.key === 'ArrowUp' && n) { e.preventDefault(); $t.setActive(($d.active - 1 + n) % n); }
            else if (e.key === 'Enter' && n) { e.preventDefault(); $t.pick($d.results[Math.max(0, $d.active)].stockCode); }
            else if (e.key === 'Escape') { $t.closeResults(); }
        });
        $('#results').on('mousedown', 'li[data-code]', function (e) {
            e.preventDefault();   // blur'dan önce seçilsin
            $t.pick($(this).data('code'));
        });
        $(document).on('click', function (e) {
            if (!$(e.target).closest('.oc-search').length) { $t.closeResults(); }
        });

        // Liste
        $('#tiles').on('click', '.oc-tile', function () {
            const level = $(this).data('level');
            $d.level = $d.level === level ? '' : level;   // etkin kutuya yeniden tıklayınca süzgeç kalkar
            $t.reloadGrid(true);
        });
        $('#btnExcel').on('click', $t.exportExcel);
        $('#LIST_Q').on('input search', function () {
            clearTimeout($d.listTimer);
            $d.listTimer = setTimeout(function () { $t.reloadGrid(true); }, 300);
        });
        $('#jqGrid').on('click', 'tr.jqgrow', function () {
            const code = $(this).find('[data-code]').data('code');
            if (code) { $t.load(String(code)); }
        });
        $('#btnRefresh').on('click', function () { $d.refresh = true; $t.reloadGrid(false); $t.initF_SUPPLIER(); });
        $('#btnBack').on('click', function () { $t.showList(); });
        $(document).on('keydown', function (e) {
            if (e.key === 'Escape' && !$('#card').prop('hidden') && !$(e.target).is('#SEARCH')) { $t.showList(); }
        });
    },

    start: function () {
        const $t = $.DLNFrame;
        const $d = $t.data;
        // Liste her açılışta "Tümü" ile gelir (acil olanlar zaten en üstte); durum süzgeci saklanmaz, yalnız bu oturumda geçerli
        $d.level = '';
        $t.storeSet('level', '');
        $t.initF_SUPPLIER();
        $t.initGrid();
        const m = /[?&]STOCK_CODE=([^&]+)/.exec(window.location.search);
        if (m) { $t.load(decodeURIComponent(m[1])); }
        $('#SEARCH').trigger('focus');
    },

    /* ---------- Açılış listesi ---------- */

    // Tedarikçi süzgeci (select2, aramalı): listede son çalışılan tedarikçi olarak geçenler; boş = tümü
    initF_SUPPLIER: function () {
        const $t = $.DLNFrame;
        const keep = $('#F_SUPPLIER').val() || $t.storeGet('supplier') || '';
        // Seçenekler gelene kadar kayıtlı değer kutuda dursun: ilk liste isteği de buna göre süzülür
        if (keep && !$('#F_SUPPLIER').val()) { $('#F_SUPPLIER').append(new Option(keep, keep, true, true)); }
        $('#F_SUPPLIER').off('change.sup').slb({
            field:{ value:'supplierCode', text:'supplierText', disabledFL:'activeFl' },
            select2:{ placeholder:'Tüm tedarikçiler', allowClear:true, minimumResultsForSearch:0, width:'100%' },
            ajax:{ url:proxyPath + modulePath + 'getSUPPLIER_CODE' },
            event:{ afterLoad:function (el) {
                $(el).find('option[value=""]').after(new Option('— Tedarikçisi bilinmeyenler —', '-'));
                const had = keep && $(el).find('option[value="' + keep + '"]').length > 0;
                if (had) { $(el).val(keep).trigger('change.select2'); }
                else if (keep) { $t.storeSet('supplier', ''); $t.reloadGrid(true); }
                $(el).on('change.sup', function () { $t.storeSet('supplier', $(this).val() || ''); $t.reloadGrid(true); });
            } }
        });
    },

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
                $('#gridMsg').text(msg).prop('hidden', !msg);
                if (obj['counts']) { $t.renderTiles(obj['counts']); }
                $('#listTitle').text($d.level ? $t.opt.levelTitle[$d.level] : 'Tüm malzemeler');
                $('#listSub').text(obj['readAt'] ? $t.num(Number(data['records']) || 0, 0) + ' malzeme · Netsis ' + obj['database'] + ' · ' + obj['readAt'] : '');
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
            LEVEL: $d.level || '',
            SUPPLIER: $('#F_SUPPLIER').val() || '',
            Q: $.trim($('#LIST_Q').val()),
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
        $('#tiles .oc-tile').each(function () {
            const level = $(this).data('level');
            $(this).toggleClass('is-active', $t.data.level === level).attr('aria-pressed', $t.data.level === level);
            if (counts) { $(this).find('b').text($t.num(counts[level] || 0, 0)); }
            else if (!keepCounts) { $(this).find('b').text('—'); }
        });
    },

    /* ---------- Excel ---------- */

    // Ekrandaki süzgeç ve sıralamayla listenin tamamı; sunucu dosyayı hazırlar, indirme adresine gidilir (sayfa değişmez)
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
                    window.location.href = result['resObject']['url'];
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
        const dash = '<span class="oc-sub">—</span>';

        function level(cellvalue, o, r) {
            const b = $t.opt.levelBadge[cellvalue] || ['oc-badge-wait', cellvalue];
            const mm = r['mode'] === 'MINMAX'
                ? ' <span class="oc-badge oc-badge-info" title="Min-max: min ' + $t.qtyMain(r['min'], r) + ', max ' + $t.qtyMain(r['max'], r) + '">mm</span>'
                : (r['mode'] === 'CYCLE' ? ' <span class="oc-badge oc-badge-info" title="Tedarikçinin sipariş periyoduyla">p</span>' : '');
            return '<span class="oc-badge ' + b[0] + '">' + b[1] + '</span>' + mm;
        }
        function name(cellvalue, o, r) {
            return '<div class="oc-name" data-code="' + esc(r['stockCode']) + '"><div>' + esc(cellvalue) + '</div>'
                + '<div class="oc-sub oc-mono">' + esc(r['stockCode']) + (r['category'] ? ' · ' + esc(r['category']) : '') + '</div></div>';
        }
        function qty(cellvalue, o, r) { return Number(cellvalue) > 0 ? $t.qtyMain(cellvalue, r) : dash; }
        function monthly(cellvalue, o, r) {
            if (!(Number(cellvalue) > 0)) { return dash; }
            const trend = r['trend'] === 'UP' ? ' <span class="oc-badge oc-badge-warn" title="Son 30 gün artıyor">↑</span>'
                        : (r['trend'] === 'DOWN' ? ' <span class="oc-badge oc-badge-info" title="Son 30 gün azalıyor">↓</span>' : '');
            return $t.qtyMain(cellvalue, r) + trend;
        }
        function cover(cellvalue, o, r) {
            if (cellvalue === null || cellvalue === undefined) { return dash; }
            const short = Number(cellvalue) < Number(r['lead']);
            return '<span' + (short ? ' style="color:var(--oc-danger)"' : '') + ' title="Tedarik süresi ' + r['lead'] + ' gün'
                + (r['leadAssumed'] ? ' (varsayım)' : '') + '">' + $t.daysText(Number(cellvalue)) + '</span>';
        }
        function suggest(cellvalue, o, r) { return Number(cellvalue) > 0 ? '<b>~' + $t.qtyMain(cellvalue, r, true) + '</b>' : dash; }
        function supplier(cellvalue, o, r) {
            const v = cellvalue || r['supplierCode'];
            return v ? '<span class="oc-sub" title="' + esc(v) + '">' + esc(v) + '</span>' : dash;
        }

        const C = function (label, name, width, formatter, extra) {
            return $.extend({ label: label, name: name, index: name, width: width, formatter: formatter }, extra || {});
        };
        const R = { align: 'right' };
        return [
            C('Durum', 'level', 80, level),
            C('Malzeme', 'stockName', 300, name),
            C('Elde', 'onHand', 95, qty, R),
            C('Yolda', 'onWay', 95, qty, R),
            C('Aylık', 'monthly', 105, monthly, R),
            C('Yeter', 'coverDays', 75, cover, R),
            C('Öneri', 'suggest', 95, suggest, R),
            C('Son tedarikçi', 'supplierName', 220, supplier)
        ];
    },

    showList: function () {
        $('#card').prop('hidden', true);
        $('#overview').prop('hidden', false);
        $(window).trigger('resize');   // jqGrid gizliyken genişliğini kaybetmesin
        window.scrollTo(0, 0);
    },

    /* ---------- Arama ---------- */

    search: function (q) {
        const $t = $.DLNFrame;
        const $d = $t.data;
        const seq = ++$d.searchSeq;
        $.ajax({
            url: proxyPath + modulePath + 'searchMaterial',
            type: 'POST',
            dataType: 'json',
            data: { Q: q },
            success: function (result) {
                if (seq !== $d.searchSeq) { return; }   // daha yeni bir arama yapıldı
                if (!result || result['resCode'] !== 0) {
                    $.fn.ntyi({ type: 'error', layout: 'topRight', text: (result && result['resMsg']) || 'Arama yapılamadı.' });
                    return;
                }
                $t.renderResults(result['resObject'] || []);
            }
        });
    },

    renderResults: function (rows) {
        const $t = $.DLNFrame;
        const $d = $t.data;
        const esc = $t.esc;
        $d.results = rows;
        $d.active = rows.length ? 0 : -1;
        const $ul = $('#results').empty();
        if (!rows.length) {
            $ul.append('<li class="oc-empty">ARUNA grubunda eşleşen malzeme yok.</li>');
        }
        $.each(rows, function (i, r) {
            const bal = Number(r['balance']) || 0;
            $ul.append('<li role="option" data-code="' + esc(r['stockCode']) + '"' + (i === 0 ? ' class="is-active"' : '') + '>'
                + '<span class="oc-mono">' + esc(r['stockCode']) + '</span>'
                + '<span>' + esc(r['stockName']) + (r['category'] ? ' <span class="oc-sub">· ' + esc(r['category']) + '</span>' : '') + '</span>'
                + (bal > 0 ? '<span class="oc-sub oc-num">' + $t.num(bal, 0) + ' ' + esc($t.unitName(r['unit1'])) + '</span>'
                           : '<span class="oc-badge oc-badge-wait">Stok yok</span>')
                + '</li>');
        });
        $ul.prop('hidden', false);
    },

    setActive: function (i) {
        const $d = $.DLNFrame.data;
        $d.active = i;
        $('#results li[data-code]').removeClass('is-active').eq(i).addClass('is-active')[0].scrollIntoView({ block: 'nearest' });
    },

    closeResults: function () {
        $.DLNFrame.data.results = [];
        $('#results').prop('hidden', true).empty();
    },

    pick: function (code) {
        const $t = $.DLNFrame;
        $t.closeResults();
        $('#SEARCH').val('');
        $t.load(code);
    },

    /* ---------- Kart ---------- */

    load: function (code) {
        const $t = $.DLNFrame;
        $('#card').addClass('oc-loading');
        $.ajaxq('frame', {
            url: proxyPath + modulePath + 'getCheck',
            type: 'POST',
            dataType: 'json',
            data: { STOCK_CODE: code },
            success: function (result) {
                if (!result || result['resCode'] !== 0) {
                    $.fn.ntyi({ type: 'error', layout: 'topRight', text: (result && result['resMsg']) || 'Malzeme okunamadı.' });
                    return;
                }
                $t.data.check = result['resObject'];
                $t.render();
            },
            error: function () { $.fn.ntyi({ type: 'error', layout: 'topRight', text: 'Sunucuya ulaşılamadı.' }); },
            complete: function () { $('#card').removeClass('oc-loading'); }
        });
    },

    render: function () {
        const $t = $.DLNFrame;
        const c = $t.data.check;
        const esc = $t.esc;
        const card = c.card;

        $('#overview').prop('hidden', true);
        window.scrollTo(0, 0);
        // Bölümler her yeni malzemede sırayla kayarak gelir (sınıf kaldırılıp yeniden eklenince animasyon baştan oynar)
        const $card = $('#card').prop('hidden', false).removeClass('oc-enter');
        void $card[0].offsetWidth;
        $card.addClass('oc-enter');

        $('#cName').text(card.stockName);
        const meta = [card.stockCode, card.category, card.makerCode ? 'Üretici kodu ' + card.makerCode : null,
                      card.perUnit2 ? '1 ' + $t.unitName(card.unit2) + ' = ' + $t.num(card.perUnit2, 3) + ' ' + $t.unitName(card.unit1) : null,
                      card.lotTracked === 'E' ? 'lot takipli' : null].filter(Boolean);
        $('#cMeta').text(meta.join(' · '));
        $('#cRead').text('Netsis ' + c.database + ' · ' + c.readAt);

        $t.renderVerdict(c);
        $t.renderKpis(c);
        $t.renderOpenOrders(c);
        $t.renderSuppliers(c);
        $t.renderBars(c);
        $t.renderLots(c);
        $t.renderHow(c);
    },

    renderVerdict: function (c) {
        const $t = $.DLNFrame;
        const v = c.verdict;
        const esc = $t.esc;
        let suggest = '';
        if (v.suggest > 0) {
            suggest = '<div class="oc-suggest">Önerilen sipariş<b>~' + $t.qtyMain(v.suggest, c.card, true) + '</b>'
                + '<span class="oc-sub" style="color:inherit">' + $t.qtySub(v.suggest, c.card) + '</span></div>';
        }
        $('#verdict').attr('class', 'oc-verdict is-' + v.level).html(
            '<i class="fas ' + ($t.opt.verdictIcon[v.level] || 'fa-info-circle') + '" aria-hidden="true"></i>'
            + '<div><h2>' + esc(v.title) + '</h2><p>' + esc(v.text) + '</p>' + $t.policyLine(c) + '</div>' + suggest);
    },

    renderKpis: function (c) {
        const $t = $.DLNFrame;
        const card = c.card;
        const use = c.use;
        const v = c.verdict;
        const stockNote = c.stock.map(function (s) { return 'Depo ' + s.depot + ': ' + $t.qtyMain(s.qty, card); }).join(' · ');
        const trend = use.trend === 'UP' ? ' <span class="oc-badge oc-badge-warn" title="Son 30 gün, 90 günlük ortalamanın %25 üstünde">↑ artıyor</span>'
                    : (use.trend === 'DOWN' ? ' <span class="oc-badge oc-badge-info" title="Son 30 gün, 90 günlük ortalamanın %25 altında">↓ azalıyor</span>' : '');
        const useNote = (use.sparse ? 'Az hareketli: son 180 güne göre' : 'Son 90 güne göre')
                      + (use.countBased ? ' · çoğu ay sonu sayımından' : '');
        const cover = v.coverDays === null ? '—' : $t.daysText(v.coverDays);
        const stockOnly = v.stockDays === null ? '' : 'Yalnız eldeki: ' + $t.daysText(v.stockDays);

        const kpi = function (label, value, note) {
            return '<div class="oc-kpi"><div class="oc-kpi-label">' + label + '</div><div class="oc-kpi-value">' + value + '</div>'
                + '<div class="oc-kpi-note">' + note + '</div></div>';
        };
        $('#kpis').html(
            kpi('Elde', $t.qtyBig(c.onHand, card), $t.esc(stockNote))
            + kpi('Yolda', $t.qtyBig(c.onWay, card), c.openOrders.length ? c.openOrders.length + ' açık sipariş (son ' + c.rules.orderDays + ' gün)' : 'Açık sipariş yok')
            + kpi('Aylık tüketim', $t.qtyBig(use.monthly, card) + trend, useNote)
            + kpi('Ne kadar yeter', cover, (stockOnly ? stockOnly + ' · ' : '') + 'tedarik süresi ' + c.lead.days + ' gün' + (c.lead.assumed ? ' (varsayım)' : ''))
        );
    },

    /* ---------- Kart tabloları (jqGrid, getCheck'ten gelen veriyle yerel) ---------- */

    // İlk seferde grid kurulur, sonraki malzemelerde yalnız verisi değişir. Satır yoksa grid gizlenir, mesaj gösterilir.
    cardGrid: function (id, rows, colModel, sortname, sortorder, emptyMsg) {
        const $grid = $('#' + id);
        if (!$grid[0].grid) {
            $grid.jqg({
                datatype: 'local',
                data: rows,
                colModel: colModel,
                sortname: sortname,
                sortorder: sortorder,
                pager: '#' + id + 'Pager',
                fluidHeight: false,
                height: 'auto',
                rowNum: 1000,
                rowList: [],
                pgbuttons: false,
                pginput: false,
                viewrecords: false,
                beforeSelectRow: function () { return false; }
            });
        } else {
            $grid.jqGrid('clearGridData').jqGrid('setGridParam', { data: rows, sortname: sortname, sortorder: sortorder }).trigger('reloadGrid');
            $(window).trigger('resize');
        }
        $('#gbox_' + id).toggle(rows.length > 0);
        $('#' + id + 'Msg').html(emptyMsg).prop('hidden', rows.length > 0);
    },

    renderOpenOrders: function (c) {
        const $t = $.DLNFrame;
        const esc = $t.esc;
        const names = {};
        $.each(c.suppliers, function (i, s) { names[s.code] = s.name; });
        $('#openSub').text(c.openOrders.length ? 'girişle karşılanmamış kalan' : '');

        const rows = c.openOrders.map(function (o) {
            return $.extend({}, o, { orderNoShort: o.orderNo.replace(/^0+/, ''), supplierName: names[o.supplierCode] || o.supplierCode });
        });
        $t.cardGrid('gridOrders', rows, [
            { label: 'Sipariş', name: 'orderNoShort', index: 'orderNoShort', width: 70, formatter: function (v) { return '<span class="oc-mono">' + esc(v) + '</span>'; } },
            { label: 'Tarih', name: 'orderDate', index: 'orderDate', width: 80, sorttype: 'date', formatter: function (v) { return $t.date(v); } },
            // Beklenen = en geç (termin, sipariş + tedarik süresi); beklenen tarih + lateGrace gün geçtiyse gecikmiş
            { label: 'Beklenen', name: 'expectedDate', index: 'expectedDate', width: 110, sorttype: 'date', formatter: function (v, o, r) {
                return '<span title="Netsis termini: ' + $t.date(r.dueDate) + '">' + $t.date(v) + '</span>'
                    + (r.late ? ' <span class="oc-badge oc-badge-late">gecikti</span>' : ''); } },
            { label: 'Tedarikçi', name: 'supplierName', index: 'supplierName', width: 180, formatter: function (v) { return '<span class="oc-wrap-cell">' + esc(v) + '</span>'; } },
            { label: 'Kalan', name: 'left', index: 'left', width: 90, align: 'right', sorttype: 'number', formatter: function (v, o, r) {
                return '<b>' + $t.qtyMain(v, c.card) + '</b>' + (r.left < r.qty ? '<div class="oc-sub">sipariş ' + $t.qtyMain(r.qty, c.card) + '</div>' : ''); } }
        ], 'orderDate', 'desc', 'Son ' + c.rules.orderDays + ' günde açık sipariş yok.');

        $('#oldOpenWarn').html(c.oldOpen.length
            ? '<div class="oc-warn"><i class="fas fa-info-circle"></i> ' + c.rules.orderDays + ' günden eski ' + c.oldOpen.length
                + ' sipariş Netsis\'te hâlâ açık görünüyor (' + c.oldOpen.map(function (o) { return esc(o.orderNo.replace(/^0+/, '')) + ' · ' + $t.date(o.orderDate); }).join(', ')
                + '). Yoldaya katılmadı; teslim alındıysa ya da iptal edildiyse Netsis\'te kapatılmalı.</div>'
            : '');
    },

    renderSuppliers: function (c) {
        const $t = $.DLNFrame;
        const esc = $t.esc;
        const rows = c.suppliers.map(function (s, i) { return $.extend({}, s, { rank: i }); });
        $t.cardGrid('gridSuppliers', rows, [
            { label: 'Tedarikçi', name: 'name', index: 'rank', width: 200, sorttype: 'int', formatter: function (v, o, r) {
                return '<span class="oc-wrap-cell">' + esc(v || r.code) + (r.rank === 0 ? ' <span class="oc-badge oc-badge-info">son çalışılan</span>' : '') + '</span>'
                    + '<div class="oc-sub oc-mono">' + esc(r.code) + '</div>'; } },
            { label: 'Sipariş', name: 'orders', index: 'orders', width: 60, align: 'right', sorttype: 'int' },
            { label: 'Son sipariş', name: 'lastOrder', index: 'lastOrder', width: 85, sorttype: 'date', formatter: function (v) { return $t.date(v); } },
            { label: 'Son giriş', name: 'lastReceipt', index: 'lastReceipt', width: 95, sorttype: 'date', formatter: function (v, o, r) {
                return $t.date(v) + (r.receivedQty ? '<div class="oc-sub">toplam ' + $t.qtyMain(r.receivedQty, c.card) + '</div>' : ''); } },
            { label: 'Ort. tedarik', name: 'leadDays', index: 'leadDays', width: 80, align: 'right', sorttype: 'int', formatter: function (v) {
                return v === null || v === undefined ? '<span class="oc-sub">—</span>' : v + ' gün'; } }
        ], 'rank', 'asc', 'Son 400 günde bu malzeme için tedarikçiden sipariş ya da giriş yok.');
    },

    renderBars: function (c) {
        const $t = $.DLNFrame;
        const series = c.use.series;
        const max = Math.max.apply(null, series.map(function (s) { return s.qty; }).concat([0]));
        $('#useSub').text('son 12 ay · ' + $t.unitName(c.card.perUnit2 ? c.card.unit2 : c.card.unit1));
        let html = '';
        $.each(series, function (i, s) {
            const h = max > 0 ? Math.max(2, Math.round(s.qty / max * 100)) : 2;
            const m = Number(s.ym.substr(5, 2)) - 1;
            html += '<div class="oc-bar" title="' + $t.opt.months[m] + ' ' + s.ym.substr(0, 4) + ': ' + $t.qtyMain(s.qty, c.card) + '">'
                + '<b>' + (s.qty > 0 ? $t.compact($t.toMain(s.qty, c.card)) : '') + '</b>'
                + '<i style="height:' + h + '%"></i><span>' + $t.opt.months[m] + '</span></div>';
        });
        $('#bars').html(html);
    },

    renderLots: function (c) {
        const $t = $.DLNFrame;
        const esc = $t.esc;
        const rows = c.lots.map(function (l) {
            return $.extend({}, l, { qty: Number(l.qty), daysLeft: l.daysLeft === null || l.daysLeft === undefined ? null : Number(l.daysLeft) });
        });
        $t.cardGrid('gridLots', rows, [
            { label: 'Depo', name: 'depot', index: 'depot', width: 50, align: 'center', sorttype: 'int', formatter: function (v) { return '<span class="oc-badge oc-badge-info">' + esc(v) + '</span>'; } },
            { label: 'Lot', name: 'lotNo', index: 'lotNo', width: 110, formatter: function (v) { return '<span class="oc-mono">' + esc(v) + '</span>'; } },
            { label: 'SKT', name: 'expiryDate', index: 'expiryDate', width: 85, sorttype: 'date', formatter: function (v) { return $t.date(v); } },
            { label: 'Kalan gün', name: 'daysLeft', index: 'daysLeft', width: 90, sorttype: 'int', formatter: function (v) {
                if (v === null || v === undefined) { return '<span class="oc-badge oc-badge-wait">SKT yok</span>'; }
                if (v < 0) { return '<span class="oc-badge oc-badge-danger">' + Math.abs(v) + ' gün geçti</span>'; }
                return '<span class="oc-badge ' + (v <= 30 ? 'oc-badge-danger' : (v <= 90 ? 'oc-badge-warn' : 'oc-badge-ok')) + '">' + v + ' gün</span>'; } },
            { label: 'Miktar', name: 'qty', index: 'qty', width: 80, align: 'right', sorttype: 'number', formatter: function (v) { return $t.qtyMain(v, c.card); } }
        ], 'expiryDate', 'asc', c.card.lotTracked === 'E' ? 'Bakiyesi olan lot yok.' : 'Bu malzeme Netsis\'te lot takipli değil.');
    },

    // Uygulanan kural (Min-max ayarları ekranından): min-max / periyotlu / varsayılan
    policyLine: function (c) {
        const $t = $.DLNFrame;
        const p = c.policy;
        if (!p) { return ''; }
        const src = { MANUAL: 'girilen', HISTORY: 'geçmişten', DEFAULT: 'varsayılan' }[p.cycleSource] || '';
        const why = { MANUAL: 'elle açıldı', CONTRACT: 'sözleşmeli tedarikçi', REGULAR: 'düzenli kullanılıyor, sistem hesapladı' }[p.reason];
        let txt;
        if (p.mode === 'MINMAX') {
            txt = 'Min-max' + (why ? ' (' + why + ')' : '') + ': min ' + $t.qtyMain(p.min, c.card, true) + (p.minManual === null ? ' (öneri)' : '')
                + ', max ' + $t.qtyMain(p.max, c.card, true) + (p.maxManual === null ? ' (öneri)' : '')
                + ' · periyot ' + p.cycle + ' gün (' + src + ') · emniyet ' + p.safety + ' gün';
        } else if (p.mode === 'CYCLE') {
            txt = 'Periyotlu: hedef = tedarik süresi + ' + p.cycle + ' gün periyot + ' + p.safety + ' gün emniyet';
        } else {
            txt = 'Varsayılan kural: tedarik süresi + ' + c.rules.targetDays + ' gün';
        }
        return '<p class="oc-sub" style="margin-top:4px"><i class="fas fa-sliders-h"></i> ' + $t.esc(txt)
            + ' · <a href="../stock_policy/stockPolicy-1.0.0.html" target="_blank" rel="noopener">ayarı değiştir</a></p>';
    },

    renderHow: function (c) {
        const $t = $.DLNFrame;
        const u = c.use;
        const items = [
            'Elde: Netsis depo bakiyesi (Depo 1 + Depo 11).',
            'Yolda: son ' + c.rules.orderDays + ' günün satın alma siparişlerinden henüz girişi yapılmamış miktar. Netsis\'te çoğu giriş siparişe bağlanmadığı için girişler tarih sırasıyla aynı tedarikçinin en eski açık siparişinden düşülür.',
            'Tüketim: iki depodan şubelere / birimlere transfer ve fatura çıkışları + ay sonu sayım farkı (Depo 1\'de kullanılan sarf sayımla düşülüyor). Depo 1 ↔ 11 arası iç transfer ve yılbaşı devri sayılmaz. '
                + (u.sparse ? 'Son 90 günde 3\'ten az günde çıkış olduğu için son 180 gün kullanıldı.' : 'Son 90 gün kullanıldı.'),
            'Tedarik süresi: siparişten ilk girişe kadar geçen gün, son ' + (c.lead.samples || 0) + ' siparişin ortalaması' + (c.lead.assumed ? ((c.lead.measured !== null && c.lead.measured !== undefined)
                ? ': ölçülen ' + c.lead.measured + ' gün; ' + c.lead.minLead + ' günün altı güvenilmez sayıldı (sipariş mal gelince girilmiş olabilir), hesapta ' + c.lead.days + ' gün kullanıldı'
                : ' (veri yok: ' + c.lead.days + ' gün varsayıldı)') : '') + '.',
            (c.policy && c.policy.mode === 'MINMAX'
                ? 'Hüküm (min-max): elde + yolda min seviyesine inince max seviyesine tamamlanacak miktar önerilir; max seviyesinin 1,2 katını aşarsa fazla stok. '
                : 'Hüküm: hedef = günlük tüketim × (tedarik süresi + ' + (c.policy && c.policy.mode === 'CYCLE' ? (c.policy.cycle + ' gün periyot + ' + c.policy.safety + ' gün emniyet') : c.rules.targetDays + ' gün') + '). Elde + yolda hedefin üstündeyse sipariş gerekmez. ')
                + 'Elde tedarik süresine yetmiyorsa yoldaki siparişe bakılır: stok bitmeden geliyorsa sipariş zamanı, beklenen tarihi '
                + (c.rules.lateGrace || 7) + ' günden fazla geçtiyse gecikmiş (tedarikçiyi arayın), hiç yoksa ya da geç geliyorsa acil. '
                + 'Az hareketli malzeme (son 90 günde 3 günden az çıkış) acil sayılmaz.',
            'Beklenen geliş: Netsis termini ile sipariş tarihi + tedarik süresinden geç olanı.'
        ];
        $('#how').html(items.map(function (s) { return '<li>' + $t.esc(s) + '</li>'; }).join(''));
    },

    /* ---------- Birim ve biçim ---------- */

    // 1. birimdeki miktarı ana gösterim birimine (varsa 2. birim) çevirir
    toMain: function (q, card) { return card.perUnit2 ? q / card.perUnit2 : q; },

    // "38 kit" (tamsayıya yuvarlanmış; roundUp: öneride yukarı)
    qtyMain: function (q, card, roundUp) {
        const $t = $.DLNFrame;
        const v = $t.toMain(Number(q) || 0, card);
        const shown = roundUp ? Math.ceil(v) : (Math.abs(v) < 10 && !Number.isInteger(v) ? Math.round(v * 10) / 10 : Math.round(v));
        return $t.num(shown, 1) + ' ' + $t.unitName(card.perUnit2 ? card.unit2 : card.unit1);
    },
    // Alt satır: "30.400 test" (2. birim varsa)
    qtySub: function (q, card) {
        const $t = $.DLNFrame;
        return card.perUnit2 ? $t.num(Math.round(Number(q) || 0), 0) + ' ' + $t.unitName(card.unit1) : '';
    },
    qtyBig: function (q, card) {
        const $t = $.DLNFrame;
        const v = $t.toMain(Number(q) || 0, card);
        const shown = Math.abs(v) < 10 && !Number.isInteger(v) ? Math.round(v * 10) / 10 : Math.round(v);
        return $t.num(shown, 1) + ' <small>' + $t.esc($t.unitName(card.perUnit2 ? card.unit2 : card.unit1)) + '</small>'
            + (card.perUnit2 ? '<div class="oc-kpi-note">' + $t.qtySub(q, card) + '</div>' : '');
    },
    unitName: function (u) { return $.DLNFrame.opt.unitNames[u] || (u || '').toLowerCase(); },
    daysText: function (d) {
        if (d >= 60) { return (Math.round(d / 30 * 10) / 10).toLocaleString('tr-TR') + ' ay'; }
        return Math.round(d) + ' gün';
    },
    compact: function (v) {
        if (v >= 1000000) { return (Math.round(v / 100000) / 10).toLocaleString('tr-TR') + ' Mn'; }
        if (v >= 10000) { return Math.round(v / 1000).toLocaleString('tr-TR') + ' B'; }
        return Math.round(v).toLocaleString('tr-TR');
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
