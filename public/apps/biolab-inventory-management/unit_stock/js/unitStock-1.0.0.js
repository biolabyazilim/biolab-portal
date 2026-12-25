/**
 * Stok Kontrol — Birim malzeme kullanım stok takibi
 *
 * - Birim deposu (select2 getDEPOT) ve dolap süzgeci (getCABINET) iki sekmede ortaktır.
 * - Malzemeler (jqGrid getGridList): Netsis bakiyesi, son sayım, kullanım, kalan, min-max, SKT. Kutular FLAG süzgecidir.
 *   Satıra dokununca malzeme penceresi açılır (getDetail): dolap kayıtları ve min-max (setItem / deleteItem), lotlar, hareketler, sayım geçmişi.
 * - Dolaplar penceresi (getCabinets / setCabinet / deleteCabinet): birimin dolap tanımları. Malzeme kaydında dolap bu listeden seçilir ya da yeni ad yazılır.
 * - Dolap sayımı (getSheet / setCounts): seçili dolabın çizelgesi; sayılan miktar girilir, yazdırılabilir.
 *   Kayıttan sonra beklenen ile sayılan gösterilir, farka açıklama yazılır (setCountNotes).
 * - Kullanım gir (getMaterial / setUsage): birimin kullandığı malzemeler toplu girilir; kayıtlar getUsageList, iptal cancelUsage.
 * - Netsis karşılaştırma (getPERIOD / getCompareList): girilen kullanımın Netsis sayımına oranı.
 * - Birim sorumluları (getUsers / setUsers) yalnız INV_MANAGER'a görünür.
 * - Miktarlar 2. birim (kit / paket) varsa onunla gösterilir ve girilir; sunucu 1. birime çevirip saklar.
 */
// Proxy klasörüne (public/lib/php/proxy) göre ekran PHP'sinin yolu. proxyPath lib.js'te site kökünden tanımlı.
const modulePath = 'app=../../../apps/biolab-inventory-management/unit_stock/php/unitStock-1.0.0@';

$(document).ready(function () {
    $.DLNFrame.init();
    if(workInFrame){
        $.DLN.LangManager.loadLanguageResource(['general.json','inv_unit_stock/unitStock-1.0.0.json']);
    }else {
        $.DLN.loginManager.checkLoginTimer($.DLN.loginManager, function () {
            $.DLN.LangManager.loadLanguageResource(['general.json','inv_unit_stock/unitStock-1.0.0.json']);
        });
    }
});

$.DLNFrame = {
    data: {
        lang: null,
        tab: 'MAT',
        flag: '',
        gridReady: false,
        timer: null,
        rows: {},                 // grid satırları: stok kodu → satır
        cabs: {},                 // Dolaplar penceresi: CABINET_ID → dolap
        items: {},                // açık malzemenin dolap kayıtları: ITEM_ID → kayıt
        open: null,               // penceresi açık malzemenin satırı
        sheet: [],
        sheetCabinet: '',         // ekrandaki çizelgenin dolabı
        mats: {},                 // kullanım girilecek malzemeler: stok kodu → satır
        matsDepot: '',            // mats hangi birimin
        use: [],                  // kaydedilmemiş kullanım satırları: { code, qty, reason, note }
        pendingUse: null,         // malzeme penceresinden "Kullanım gir" ile gelen stok kodu
        useReady: false,
        cmpReady: false,
        cmpDepot: ''              // dönem listesi hangi birimin
    },
    opt: {
        storeKey: 'inv.unitStock.',
        defaultDepot: '31',       // MIKROBIYOLOJI
        unitNames: { AD: 'adet', KT: 'kit', PK: 'paket', KU: 'kutu', KL: 'koli', LT: 'lt', ML: 'ml', GR: 'gr', KG: 'kg', TK: 'takım', SE: 'set', RL: 'rulo' },
        levelBadge: { LOW: ['us-badge-danger', 'Min altında'], OVER: ['us-badge-excess', 'Max üstünde'], OK: ['us-badge-ok', 'Yeterli'], NONE: ['us-badge-wait', 'Min-max yok'] },
        modeBadge: { REAL: ['us-badge-ok', 'Kayıtlı'], MIXED: ['us-badge-info', 'Kısmen tahmini'], EST: ['us-badge-wait', 'Tahmini'] },
        cmpBadge: { MATCH: ['us-badge-ok', 'Tutuyor'], UNDER: ['us-badge-warn', 'Eksik girilmiş'], OVER: ['us-badge-excess', 'Fazla girilmiş'], NONE: ['us-badge-wait', 'Girilmemiş'], SURPLUS: ['us-badge-wait', 'Sayım fazlası'], OPEN: ['us-badge-info', 'Sayım bekliyor'] },
        reasons: { USE: 'Hasta / test', WASTE: 'Fire / bozuldu', EXPIRED: 'SKT geçti' },
        backDays: 7,              // sunucudaki US_BACK_DAYS
        flagTitle: { LOW: 'Min altındaki malzemeler', NOREQ: 'Min altında, açık talebi olmayan malzemeler', OVER: 'Max üstündeki malzemeler', EXPIRED: 'Son kullanma tarihi geçmiş', EXPIRING: 'Son kullanma tarihi yakın', OK: 'Yeterli malzemeler' }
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

        $(window).off('scroll.sticky').on('scroll.sticky', function () {
            $('.js-sticky').toggleClass('is-stuck', (window.pageYOffset || document.documentElement.scrollTop) > 4);
        });

        $('#tabs').on('click', 'button', function () { $t.showTab($(this).data('tab')); });
        $('#F_Q').on('input search', function () {
            clearTimeout($d.timer);
            $d.timer = setTimeout(function () {
                if ($d.tab === 'USE') { $t.loadUsage(true); } else if ($d.tab === 'CMP') { $t.loadCompare(true); } else { $t.reloadGrid(true); }
            }, 300);
        });
        $('#tiles').on('click', '.us-tile', function () {
            const flag = $(this).data('flag');
            $d.flag = $d.flag === flag ? '' : flag;
            $t.reloadGrid(true);
        });
        $('#btnRefresh').on('click', function () {
            if ($d.tab === 'CNT') { $t.guard(function () { $t.loadSheet(); }); }
            else if ($d.tab === 'USE') { $t.loadMaterials(true); $t.loadUsage(false); }
            else if ($d.tab === 'CMP') { $t.loadCompare(false); }
            else { $t.reloadGrid(false); }
        });

        $('#jqGrid').on('click', 'tr.jqgrow', function () { $t.openMat($(this).attr('id')); });
        $('#btnItemNew').on('click', function () { $t.editItem(null); });
        $('#btnItemCancel').on('click', function () { $('#itemForm').prop('hidden', true); });
        $('#itemForm').on('submit', function (e) { e.preventDefault(); $t.saveItem(); });
        $('#itemBody').on('click', '.js-edit', function () { $t.editItem($d.items[$(this).data('id')]); });
        $('#itemBody').on('click', '.js-del', function () { $t.deleteItem($d.items[$(this).data('id')]); });

        $('#sheetBody').on('input', '.us-count', $t.renderCountState);
        $('#sheetBody').on('keydown', '.us-count', function (e) {     // Enter: sonraki satır
            if (e.key !== 'Enter') { return; }
            e.preventDefault();
            const all = $('#sheetBody .us-count');
            all.eq(all.index(this) + 1).trigger('focus').trigger('select');
        });
        $('#btnCountSave').on('click', $t.saveCounts);
        $('#btnPrint').on('click', function () { window.print(); });

        $('#useBody').on('input change', '.js-f', function () {
            const line = $d.use[$(this).closest('tr').data('i')];
            line[$(this).data('f')] = $(this).val();
            $t.renderUseState();
        });
        $('#useBody').on('click', '.js-rem', function () { $d.use.splice($(this).closest('tr').data('i'), 1); $t.renderUse(); });
        $('#useBody').on('keydown', '.us-count', function (e) {
            if (e.key !== 'Enter') { return; }
            e.preventDefault();
            const all = $('#useBody .us-count');
            all.eq(all.index(this) + 1).trigger('focus').trigger('select');
        });
        $('#btnUseSave').on('click', $t.saveUse);
        $('#useGrid').on('click', '.js-cancel', function () { $t.cancelUse($(this).data('id')); });
        $('#btnMatUse').on('click', function () {
            $d.pendingUse = $d.open['stockCode'];
            $('#modalMat').modal('hide');
            $t.showTab('USE');
        });
        $('#btnDiffSave').on('click', $t.saveDiffNotes);
        $('#btnCabinets').on('click', function () { $t.guard($t.openCabinets); });
        $('#cabForm').on('submit', function (e) { e.preventDefault(); $t.saveCabinet(); });
        $('#btnCabCancel').on('click', function () { $t.editCabinet(null); });
        $('#cabBody').on('click', '.js-edit', function () { $t.editCabinet($d.cabs[$(this).data('id')]); });
        $('#cabBody').on('click', '.js-del', function () { $t.deleteCabinet($d.cabs[$(this).data('id')]); });
        $('#btnUsers').on('click', $t.openUsers);
        $('#btnUsersSave').on('click', $t.saveUsers);
        $(window).on('beforeunload', function (e) { if ($t.dirty() || $d.use.length) { e.preventDefault(); return ''; } });
    },

    start: function () {
        const $t = $.DLNFrame;
        $t.renderTiles(null);
        $('#USE_DATE').val(moment().format('YYYY-MM-DD')).attr({ max: moment().format('YYYY-MM-DD'), min: moment().subtract($t.opt.backDays, 'days').format('YYYY-MM-DD') });
        $t.renderUse();
        const tab = $t.storeGet('tab');
        $t.showTab(['USE', 'CNT', 'CMP'].indexOf(tab) >= 0 ? tab : 'MAT');
        $t.initF_DEPOT();
    },

    showTab: function (tab) {
        const $t = $.DLNFrame;
        $t.data.tab = tab;
        $t.storeSet('tab', tab);
        $('#tabs button').removeClass('active').filter('[data-tab="' + tab + '"]').addClass('active');
        $('#paneMAT, #tiles').prop('hidden', tab !== 'MAT');
        $('.us-search').prop('hidden', tab === 'CNT');
        $('.js-cabinet').prop('hidden', tab !== 'MAT' && tab !== 'CNT');
        $('.js-period').prop('hidden', tab !== 'CMP');
        $('#paneCNT').prop('hidden', tab !== 'CNT');
        $('#paneUSE').prop('hidden', tab !== 'USE');
        $('#paneCMP').prop('hidden', tab !== 'CMP');
        if (!$('#F_DEPOT').val()) { return; }
        if (tab === 'MAT') {
            if (!$t.data.gridReady) { $t.initGrid(); }
            $(window).trigger('resize');   // gizliyken kurulan grid genişliğini alsın
        } else if (tab === 'USE') {
            $t.loadMaterials(false);
            $t.loadUsage(true);
        } else if (tab === 'CMP') {
            if ($t.data.cmpDepot !== $('#F_DEPOT').val()) { $t.initF_PERIOD(); } else { $t.loadCompare(true); }
        } else if (!$t.dirty()) { $t.loadSheet(); }
    },

    /* ---------- Süzgeçler ---------- */

    initF_DEPOT: function () {
        const $t = $.DLNFrame;
        $('#F_DEPOT').off('change.dep').slb({
            field:{ value:'depot', text:'depotText', disabledFL:'activeFl' },
            select2:{ placeholder:'Birim seçin', allowClear:false, minimumResultsForSearch:0, width:'100%' },
            ajax:{ url:proxyPath + modulePath + 'getDEPOT' },
            event:{ afterLoad:function (el) {
                const has = function (v) { return v && $(el).find('option[value="' + v + '"]').length > 0; };
                const saved = $t.storeGet('depot');
                const first = $(el).find('option').filter(function () { return this.value !== ''; }).first().val();
                $(el).val(has(saved) ? saved : (has($t.opt.defaultDepot) ? $t.opt.defaultDepot : first)).trigger('change.select2');
                if (!$(el).val()) { $('#gridMsg').text('Size verilmiş birim yok ya da birimler okunamadı. Yetki için stok kontrol yöneticisine başvurun.').prop('hidden', false); return; }
                $(el).data('prev', $(el).val());
                $(el).off('change.dep').on('change.dep', function () {
                    $t.guard(function () {
                        $(el).data('prev', $(el).val());
                        $t.data.use = [];
                        $t.renderUse();
                        $t.storeSet('depot', $(el).val());
                        $t.initF_CABINET(false);
                    }, function () { $(el).val($(el).data('prev')).trigger('change.select2'); }, true);
                });
                $t.initF_CABINET(false);
            } }
        });
    },

    // keep: seçili dolap korunur (kayıttan sonra); birim değişince sıfırlanır. reload: liste / çizelge de yenilensin
    initF_CABINET: function (keep, reload) {
        const $t = $.DLNFrame;
        const old = keep ? $('#F_CABINET').val() || '' : '';
        $('#F_CABINET').off('change.cab').slb({
            field:{ value:'cabinet', text:'cabinetText', disabledFL:'activeFl' },
            select2:{ placeholder:'Tüm dolaplar', allowClear:true, minimumResultsForSearch:0, width:'100%' },
            ajax:{ url:proxyPath + modulePath + 'getCABINET', postData:{ DEPOT: $('#F_DEPOT').val() } },
            event:{ afterLoad:function (el) {
                $(el).val(old && $(el).find('option').filter(function () { return this.value === old; }).length ? old : null).trigger('change.select2');
                $(el).data('prev', $(el).val());
                $(el).off('change.cab').on('change.cab', function () {
                    $t.guard(function () { $(el).data('prev', $(el).val()); $t.reload(true); },
                        function () { $(el).val($(el).data('prev')).trigger('change.select2'); });
                });
                if (reload !== false) { $t.reload(!keep); }
            } }
        });
    },

    reload: function (resetPage) {
        const $t = $.DLNFrame;
        if (!$t.data.gridReady) { if ($t.data.tab === 'MAT') { $t.initGrid(); } } else { $t.reloadGrid(resetPage); }
        if ($t.data.tab === 'CNT') { $t.loadSheet(); } else { $t.clearSheet(); }
        if ($t.data.tab === 'USE') { $t.loadMaterials(false); $t.loadUsage(true); }
        if ($t.data.tab === 'CMP') { $t.initF_PERIOD(); }
    },

    /* ---------- Malzemeler ---------- */

    initGrid: function () {
        const $t = $.DLNFrame;
        const $d = $t.data;
        $d.gridReady = true;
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
            jsonReader: { id: 'stockCode' },
            beforeSelectRow: function () { return false; },
            loadComplete: function (data) {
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
                (data['rows'] || []).forEach(function (r) { $d.rows[r['stockCode']] = r; });
                if (obj['counts']) { $t.renderTiles(obj['counts']); $('#btnUsers').prop('hidden', !obj['canManage']); }
                $('#listTitle').text($d.flag ? $t.opt.flagTitle[$d.flag] : 'Tüm malzemeler');
                $('#listSub').text(obj['readAt'] ? $t.num(Number(data['records']) || 0, 0) + ' malzeme · Netsis\'te son sayım ' + $t.date(obj['lastCount']) + ' · okundu ' + obj['readAt'] : '');
            },
            loadError: function () {
                $('#btnRefresh').removeClass('is-busy').prop('disabled', false);
                $.fn.ntyi({ type: 'error', layout: 'topRight', text: 'Sunucuya ulaşılamadı. Sayfayı yenileyin.' });
            }
        });
    },

    postData: function () {
        return { DEPOT: $('#F_DEPOT').val() || '', CABINET: $('#F_CABINET').val() || '', FLAG: $.DLNFrame.data.flag || '', Q: $.trim($('#F_Q').val()) };
    },

    reloadGrid: function (resetPage) {
        const $t = $.DLNFrame;
        if (!$t.data.gridReady) { return; }
        $('#btnRefresh').addClass('is-busy').prop('disabled', true);
        $t.renderTiles(null, true);
        const param = { datatype: 'json', postData: $t.postData() };
        if (resetPage) { param.page = 1; }
        $('#jqGrid').jqGrid('setGridParam', param).trigger('reloadGrid');
    },

    renderTiles: function (counts, keepCounts) {
        const $t = $.DLNFrame;
        $('#tiles .us-tile').each(function () {
            const flag = $(this).data('flag');
            $(this).toggleClass('is-active', $t.data.flag === flag).attr('aria-pressed', $t.data.flag === flag);
            if (counts) { $(this).find('b').text($t.num(counts[flag] || 0, 0)); }
            else if (!keepCounts) { $(this).find('b').text('—'); }
        });
    },

    columns: function () {
        const $t = $.DLNFrame;
        const esc = $t.esc;
        const dash = '<span class="us-sub">—</span>';

        function level(v) {
            const b = $t.opt.levelBadge[v] || ['us-badge-wait', v];
            return '<span class="us-badge ' + b[0] + '">' + b[1] + '</span>';
        }
        function name(v, o, r) {
            return '<div class="us-name"><div title="' + esc(v) + '">' + esc(v) + '</div><div class="us-sub us-mono">' + esc(r['stockCode']) + '</div></div>';
        }
        function cabinet(v) { return v ? '<span title="' + esc(v) + '">' + esc(v) + '</span>' : '<span class="us-sub">girilmedi</span>'; }
        function limit(manual) {
            return function (v, o, r) {
                if (v === null || v === undefined || v === '') { return dash; }
                return r[manual] ? '<b>' + $t.qty(v, r) + '</b>' : '<span class="us-sugg" title="Öneri">' + $t.qty(v, r) + '</span>';
            };
        }
        function counted(v, o, r) {
            if (!r['source']) { return '<span class="us-sub">sayılmadı</span>'; }
            return $t.qty(v, r) + '<div class="us-sub">' + $t.date(r['countedAt']) + (r['source'] === 'PORTAL' ? ' · dolap' : '') + '</div>';
        }
        function used(v, o, r) { return Number(v) ? '−' + $t.qty(v, r) : dash; }
        function estimate(v, o, r) { return '<b class="' + (r['level'] === 'LOW' ? 'us-left' : '') + '">' + $t.qty(v, r) + '</b><div>' + $t.mode(r) + '</div>'; }
        function cover(v) { return v === null || v === undefined || v === '' ? dash : (Number(v) > 365 ? '1 yıldan çok' : $t.num(Math.floor(Number(v)), 0) + ' gün'); }

        const C = function (label, name, width, formatter, extra) {
            return $.extend({ label: label, name: name, index: name, width: width, formatter: formatter }, extra || {});
        };
        const R = { align: 'right' };
        return [
            C('Durum', 'level', 95, level),
            C('Malzeme', 'stockName', 220, name),
            C('Dolap', 'cabinets', 120, cabinet),
            C('Netsis\'te görünen', 'balance', 90, function (v, o, r) { return $t.qty(v, r); }, R),
            C('Son sayım', 'counted', 110, counted, R),
            C('Girilen kullanım', 'used', 85, used, R),
            C('Kalan', 'estimate', 100, estimate, R),
            C('Açık talep', 'requested', 110, function (v, o, r) { return $t.request(r); }, R),
            C('Min', 'min', 80, limit('minManual'), R),
            C('Max', 'max', 80, limit('maxManual'), R),
            C('Yeter', 'daysLeft', 75, cover, R),
            C('En yakın SKT', 'expiry', 95, function (v) { return v ? $t.expiry(v) : dash; })
        ];
    },

    /* ---------- Malzeme penceresi ---------- */

    openMat: function (code) {
        const $t = $.DLNFrame;
        const r = $t.data.rows[code];
        if (!r) { return; }
        $t.data.open = r;
        $('#modalMatTitle').text(r['stockName'] + ' · ' + r['stockCode']);
        $('.js-unit').text('(' + $t.unit(r) + ')');
        $('#itemForm').prop('hidden', true);
        $t.renderFacts(r);
        $('#itemBody, #lotBody, #moveBody, #histBody, #usageBody').html('<div class="us-msg">Yükleniyor…</div>');
        $('#modalMat').modal('show');
        $t.loadDetail();
    },

    renderFacts: function (r) {
        const $t = $.DLNFrame;
        const f = function (label, value) { return '<div><span>' + label + '</span><b>' + value + '</b></div>'; };
        $('#matFacts').html(
            f('Kalan', $t.qty(r['estimate'], r) + ' ' + $t.mode(r))
            + f('Son sayım', r['source'] ? $t.qty(r['counted'], r) + ' · ' + $t.date(r['countedAt']) : 'yok')
            + f('Netsis\'te görünen', $t.qty(r['balance'], r))
            + f('Sonradan gelen', Number(r['received']) ? $t.qty(r['received'], r) : '—')
            + f('Başka depoya giden', Number(r['sent']) ? $t.qty(r['sent'], r) : '—')
            + f('Girilen kullanım', Number(r['used']) ? $t.qty(r['used'], r) : '—')
            + (Number(r['assumed']) > 0 ? f('Tahmin edilen kullanım', $t.qty(r['assumed'], r)) : '')
            + f('Açık talep', r['request'] ? $t.qty(r['request']['left'], r) + ' · ' + $t.date(r['request']['date']) + ' <span class="us-hint">' + $t.esc(r['request']['docNo']) + (r['request']['sent'] > 0 ? ' · ' + $t.qty(r['request']['sent'], r) + ' gönderildi' : ' · bekliyor') + '</span>' : (r['level'] === 'LOW' ? '<span class="us-badge us-badge-danger">Talebi yok</span>' : '—'))
            + f('Haftalık kullanım', Number(r['daily']) > 0 ? $t.qty(r['daily'] * 7, r) : '—')
            + f('Önerilen min', r['minSuggested'] !== null ? $t.qty(r['minSuggested'], r) : '—')
            + f('Önerilen max', r['maxSuggested'] !== null ? $t.qty(r['maxSuggested'], r) : '—'));
    },

    loadDetail: function () {
        const $t = $.DLNFrame;
        const r = $t.data.open;
        $t.post('getDetail', { DEPOT: $('#F_DEPOT').val(), STOCK_CODE: r['stockCode'] }, '', function (res) {
            if ($t.data.open !== r) { return; }      // bu arada başka malzeme açıldı
            $t.renderDetail(res['resObject'] || {});
        }, function () { $('#itemBody, #lotBody, #moveBody, #histBody, #usageBody').html('<div class="us-msg">Alınamadı.</div>'); });
    },

    renderDetail: function (o) {
        const $t = $.DLNFrame;
        const r = $t.data.open;
        const esc = $t.esc;
        const dash = '<span class="us-sub">—</span>';
        const table = function (head, rows, empty) {
            return rows.length ? '<table class="us-table"><thead><tr>' + head + '</tr></thead><tbody>' + rows.join('') + '</tbody></table>' : '<div class="us-sub">' + empty + '</div>';
        };
        $t.data.items = {};
        $('#itemBody').html(table('<th>Dolap</th><th>Raf</th><th class="r">Min</th><th class="r">Max</th><th class="r">Son dolap sayımı</th><th>Kaydeden</th><th></th>',
            (o['items'] || []).map(function (i) {
                $t.data.items[i['itemId']] = i;
                return '<tr><td>' + (i['cabinet'] ? esc(i['cabinet']) : '<span class="us-sub">girilmedi</span>') + (i['note'] ? '<div class="us-sub">' + esc(i['note']) + '</div>' : '') + '</td>'
                    + '<td>' + (i['shelf'] ? esc(i['shelf']) : dash) + '</td>'
                    + '<td class="r">' + (i['minQty'] !== null ? $t.qty(i['minQty'], r) : dash) + '</td>'
                    + '<td class="r">' + (i['maxQty'] !== null ? $t.qty(i['maxQty'], r) : dash) + '</td>'
                    + '<td class="r">' + (i['last'] ? $t.qty(i['last']['qty'], r) + '<div class="us-sub">' + $t.dateTime(i['last']['at']) + '</div>' : dash) + '</td>'
                    + '<td>' + esc(i['savedBy'] || '—') + '<div class="us-sub">' + $t.dateTime(i['savedAt']) + '</div></td>'
                    + '<td class="r"><button type="button" class="us-link js-edit" data-id="' + i['itemId'] + '">Düzenle</button>'
                    + '<button type="button" class="us-link is-danger js-del" data-id="' + i['itemId'] + '">Sil</button></td></tr>';
            }), 'Dolap ve min-max girilmemiş; listede öneri kullanılıyor.'));
        $('#lotBody').html(table('<th>Lot</th><th class="r">Netsis bakiyesi</th><th>SKT</th>', (o['lots'] || []).map(function (l) {
            return '<tr><td class="us-mono">' + esc(l['lotNo']) + '</td><td class="r">' + $t.qty(l['qty'], r) + '</td><td>' + (l['expiry'] ? $t.expiry(l['expiry']) : dash) + '</td></tr>';
        }), 'Lot kaydı yok.'));
        $('#moveBody').html(table('<th>Tarih</th><th class="r">Miktar</th><th>Fiş</th>', (o['moves'] || []).map(function (m) {
            return '<tr><td>' + $t.date(m['date']) + '</td><td class="r">' + (m['net'] > 0 ? '+' : '−') + $t.qty(Math.abs(m['net']), r) + '</td>'
                + '<td><span class="us-mono">' + esc(m['docNo']) + '</span><div class="us-sub">' + esc(m['type']) + '</div></td></tr>';
        }), 'Hareket yok.'));
        $('#histBody').html(table('<th>Zaman</th><th>Dolap</th><th class="r">Beklenen</th><th class="r">Sayılan</th><th>Açıklama</th><th>Sayan</th>', (o['history'] || []).map(function (h) {
            return '<tr><td>' + $t.dateTime(h['at']) + '</td><td>' + (h['cabinet'] ? esc(h['cabinet']) : dash) + '</td><td class="r">' + (h['expected'] !== null ? $t.qty(h['expected'], r) : dash) + '</td><td class="r">' + $t.qty(h['qty'], r) + '</td><td>' + (h['note'] ? esc(h['note']) : dash) + '</td><td>' + esc(h['user'] || '—') + '</td></tr>';
        }), 'Bu malzeme portalda henüz sayılmadı.'));
        $('#usageBody').html(table('<th>Gün</th><th class="r">Miktar</th><th>Neden</th><th>Giren</th>', (o['usage'] || []).map(function (u) {
            return '<tr class="' + (u['cancelled'] ? 'us-off' : '') + '"><td>' + $t.date(u['useDate']) + '</td><td class="r">' + $t.qty(u['qty'], r) + '</td><td>' + esc($t.opt.reasons[u['reason']] || u['reason'])
                + (u['note'] ? '<div class="us-sub">' + esc(u['note']) + '</div>' : '') + '</td><td>' + esc(u['user'] || '—') + '<div class="us-sub">' + $t.dateTime(u['at']) + '</div></td></tr>';
        }), 'Bu malzeme için kullanım girilmedi.'));
    },

    // i: düzenlenen dolap kaydı; null = yeni
    editItem: function (i) {
        const $t = $.DLNFrame;
        const r = $t.data.open;
        const sugg = function (v) { return v !== null && v !== undefined ? $t.plain($t.toMain(v, r)) + ' (öneri)' : ''; };
        $('#ITEM_ID').val(i ? i['itemId'] : '');
        $t.initCABINET(i ? i['cabinet'] : '');
        $('#SHELF').val(i ? i['shelf'] || '' : '');
        $('#MIN_QTY').val(i && i['minQty'] !== null ? $t.plain($t.toMain(i['minQty'], r)) : '').attr('placeholder', sugg(r['minSuggested']));
        $('#MAX_QTY').val(i && i['maxQty'] !== null ? $t.plain($t.toMain(i['maxQty'], r)) : '').attr('placeholder', sugg(r['maxSuggested']));
        $('#ITEM_NOTE').val(i ? i['note'] || '' : '');
        $('#itemForm').prop('hidden', false);
        $('#CABINET').select2('focus');
    },

    // Malzeme kaydındaki dolap: birimin tanımlı dolapları (süzgeçteki liste); listede olmayan ad yazılırsa yeni dolap olur
    initCABINET: function (value) {
        const el = $('#CABINET');
        const names = $('#F_CABINET option').map(function () { return this.value; }).get().filter(function (v) { return v && v !== '-'; });
        if (value && names.indexOf(value) < 0) { names.push(value); }
        if (el.data('select2')) { el.select2('destroy'); }
        el.empty().append('<option></option>').append(names.map(function (n) { return $('<option>').attr('value', n).text(n); }));
        el.val(value || null).select2({
            placeholder: 'Dolap seçin ya da yeni ad yazın', allowClear: true, width: '100%', minimumResultsForSearch: 0, dropdownParent: $('#modalMat'), tags: true,
            createTag: function (p) {
                const name = $.trim(p.term).replace(/\s+/g, ' ');
                const has = names.some(function (n) { return n.toLocaleUpperCase('tr') === name.toLocaleUpperCase('tr'); });
                return name && name !== '-' && name.length <= 60 && !has ? { id: name, text: name, isNew: true } : null;
            },
            templateResult: function (o) { return o.isNew ? $('<span>').text('Yeni dolap: ' + o.text) : o.text; }
        });
    },

    saveItem: function () {
        const $t = $.DLNFrame;
        $t.post('setItem', {
            ITEM_ID: $('#ITEM_ID').val(), DEPOT: $('#F_DEPOT').val(), STOCK_CODE: $t.data.open['stockCode'],
            CABINET: $.trim($('#CABINET').val() || ''), SHELF: $.trim($('#SHELF').val()),
            MIN_QTY: $.trim($('#MIN_QTY').val()), MAX_QTY: $.trim($('#MAX_QTY').val()), NOTE: $.trim($('#ITEM_NOTE').val())
        }, '#btnItemSave', function (res) {
            $.fn.ntyi({ type: 'information', layout: 'topRight', text: res['resMsg'] });
            $('#itemForm').prop('hidden', true);
            $t.loadDetail();
            $t.initF_CABINET(true);
        });
    },

    deleteItem: function (i) {
        const $t = $.DLNFrame;
        if (!i) { return; }
        $t.ask((i['cabinet'] ? '"' + $t.esc(i['cabinet']) + '" dolabındaki' : 'Dolabı girilmemiş') + ' kayıt silinsin mi? Sayım geçmişi durur.', 'Sil', function () {
            $t.post('deleteItem', { ITEM_ID: i['itemId'] }, '.js-del', function (res) {
                $.fn.ntyi({ type: 'information', layout: 'topRight', text: res['resMsg'] });
                $('#itemForm').prop('hidden', true);
                $t.loadDetail();
                $t.initF_CABINET(true);
            });
        });
    },

    /* ---------- Dolap sayımı ---------- */

    clearSheet: function (msg) {
        const $d = $.DLNFrame.data;
        $d.sheet = [];
        $d.sheetCabinet = '';
        $('#sheetTitle').text('Dolap sayımı');
        $('#sheetSub').text('');
        $('#sheetBody').html($('<div class="us-msg">').text(msg || 'Çizelgeyi açmak için yukarıdan dolap seçin.'));
        $('#btnPrint, #btnCountSave').prop('disabled', true);
    },

    loadSheet: function () {
        const $t = $.DLNFrame;
        const cabinet = $('#F_CABINET').val() || '';
        if (!cabinet) {
            const any = $('#F_CABINET option').filter(function () { return this.value !== ''; }).length > 0;
            $t.clearSheet(any ? '' : 'Bu birimde henüz dolap yok. Yukarıdaki "Dolaplar" düğmesiyle tanımlayın, sonra Malzemeler sekmesinde satıra dokunup malzemeyi dolaba ekleyin.');
            return;
        }
        $t.clearSheet('Yükleniyor…');
        $t.post('getSheet', { DEPOT: $('#F_DEPOT').val(), CABINET: cabinet }, '#btnRefresh', function (res) {
            if (($('#F_CABINET').val() || '') !== cabinet) { return; }
            $t.data.sheet = res['resObject']['rows'] || [];
            $t.data.sheetCabinet = cabinet;
            $t.renderSheet();
        }, function () { $t.clearSheet('Çizelge alınamadı.'); });
    },

    renderSheet: function () {
        const $t = $.DLNFrame;
        const $d = $t.data;
        const esc = $t.esc;
        const dash = '<span class="us-sub">—</span>';
        const title = $d.sheetCabinet === '-' ? 'Dolabı girilmemiş' : $d.sheetCabinet;
        const limit = function (v, s, r) {
            if (v !== null) { return '<b>' + $t.qty(v, r) + '</b>'; }
            return s !== null ? '<span class="us-sugg" title="Öneri">' + $t.qty(s, r) + '</span>' : dash;
        };
        $('#sheetTitle').text(title);
        $('#printTitle').text(title + ' · malzeme ve min-max çizelgesi');
        $('#printSub').text($('#F_DEPOT option:selected').text() + ' · ' + moment().format('DD.MM.YYYY HH:mm'));
        if (!$d.sheet.length) { $t.clearSheet('Bu dolapta malzeme yok. Malzemeler sekmesinde satıra dokunup "Dolap ekle" ile bu dolabı seçin.'); return; }
        $('#sheetBody').html('<table class="us-table"><thead><tr><th>Raf</th><th>Malzeme</th><th class="r">Min</th><th class="r">Max</th><th class="r">Son dolap sayımı</th><th>Sayan</th>'
            + '<th>En yakın SKT</th><th class="r">Açık talep</th><th class="r">Sayılan</th><th>Birim</th></tr></thead><tbody>'
            + $d.sheet.map(function (r) {
                const min = r['min'] !== null ? r['min'] : r['minSuggested'];
                const low = r['last'] && min !== null && Number(r['last']['qty']) < Number(min);
                return '<tr><td>' + (r['shelf'] ? esc(r['shelf']) : dash) + '</td>'
                    + '<td><div>' + esc(r['stockName']) + '</div><div class="us-sub us-mono">' + esc(r['stockCode']) + '</div></td>'
                    + '<td class="r">' + limit(r['min'], r['minSuggested'], r) + '</td><td class="r">' + limit(r['max'], r['maxSuggested'], r) + '</td>'
                    + '<td class="r">' + (r['last'] ? '<span class="' + (low ? 'us-left' : '') + '">' + $t.qty(r['last']['qty'], r) + '</span><div class="us-sub">' + $t.dateTime(r['last']['at']) + '</div>' : dash) + '</td>'
                    + '<td>' + (r['last'] ? esc(r['last']['user'] || '—') : dash) + '</td>'
                    + '<td>' + (r['expiry'] ? $t.expiry(r['expiry']) : dash) + '</td>'
                    + '<td class="r">' + $t.request(r) + '</td>'
                    + '<td class="r"><input type="text" class="us-count" inputmode="decimal" data-id="' + r['itemId'] + '" aria-label="' + esc(r['stockName']) + ' sayılan"></td>'
                    + '<td class="us-sub">' + esc($t.unit(r)) + '</td></tr>';
            }).join('') + '</tbody></table>');
        $('#btnPrint').prop('disabled', false);
        $t.renderCountState();
    },

    filled: function () { return $('#sheetBody .us-count').filter(function () { return $.trim(this.value) !== ''; }); },
    dirty: function () { return $.DLNFrame.filled().length > 0; },

    renderCountState: function () {
        const $t = $.DLNFrame;
        const n = $t.filled().length;
        $('#btnCountSave').prop('disabled', !n);
        $('#sheetSub').text($t.data.sheet.length + ' malzeme' + (n ? ' · ' + n + ' sayıldı, kaydedilmedi' : ''));
    },

    saveCounts: function () {
        const $t = $.DLNFrame;
        const data = { DEPOT: $('#F_DEPOT').val() };
        $t.filled().each(function () { data['COUNTS[' + $(this).data('id') + ']'] = $.trim(this.value); });
        $t.post('setCounts', data, '#btnCountSave', function (res) {
            $.fn.ntyi({ type: 'information', layout: 'topRight', text: res['resMsg'] });
            $('#sheetBody .us-count').val('');
            $t.loadSheet();
            $t.reloadGrid(false);
            $t.data.matsDepot = '';
            $t.showDiffs((res['resObject'] || {})['diffs'] || []);
        });
    },

    showDiffs: function (diffs) {
        const $t = $.DLNFrame;
        if (!diffs.length) { return; }
        $('#diffBody').html('<table class="us-table"><thead><tr><th>Malzeme</th><th class="r">Beklenen</th><th class="r">Sayılan</th><th class="r">Fark</th><th>Açıklama</th></tr></thead><tbody>'
            + diffs.map(function (d) {
                const diff = d['counted'] - d['expected'];
                const same = Math.abs($t.toMain(diff, d)) < 0.05;
                return '<tr><td>' + $t.esc(d['stockName']) + '<div>' + $t.mode(d) + '</div></td><td class="r">' + $t.qty(d['expected'], d) + '</td><td class="r">' + $t.qty(d['counted'], d) + '</td>'
                    + '<td class="r">' + (same ? '<span class="us-badge us-badge-ok">Tutuyor</span>' : '<span class="' + (diff < 0 ? 'us-diff-minus' : 'us-diff-plus') + '">' + (diff < 0 ? '−' : '+') + $t.qty(Math.abs(diff), d) + '</span>') + '</td>'
                    + '<td>' + (same ? '' : '<input type="text" class="us-text" maxlength="200" data-id="' + d['countId'] + '" placeholder="ör. kullanım girilmemiş" aria-label="' + $t.esc(d['stockName']) + ' açıklama">') + '</td></tr>';
            }).join('') + '</tbody></table>');
        $('#btnDiffSave').prop('hidden', !$('#diffBody .us-text').length);
        $('#modalDiff').modal('show');
    },

    saveDiffNotes: function () {
        const $t = $.DLNFrame;
        const data = { DEPOT: $('#F_DEPOT').val() };
        let n = 0;
        $('#diffBody .us-text').each(function () { const v = $.trim(this.value); if (v) { data['NOTES[' + $(this).data('id') + ']'] = v; n++; } });
        if (!n) { $('#modalDiff').modal('hide'); return; }
        $t.post('setCountNotes', data, '#btnDiffSave', function (res) {
            $.fn.ntyi({ type: 'information', layout: 'topRight', text: res['resMsg'] });
            $('#modalDiff').modal('hide');
        });
    },

    /* ---------- Kullanım gir ---------- */

    loadMaterials: function (force) {
        const $t = $.DLNFrame;
        const $d = $t.data;
        const depot = $('#F_DEPOT').val();
        if (!force && $d.matsDepot === depot) { $t.takePending(); return; }
        $('#useSub').text('Malzemeler okunuyor…');
        $t.post('getMaterial', { DEPOT: depot }, '', function (res) {
            if ($('#F_DEPOT').val() !== depot) { return; }
            $d.mats = {};
            $d.matsDepot = depot;
            const el = $('#USE_MATERIAL');
            if (el.data('select2')) { el.select2('destroy'); }
            el.empty().append('<option></option>');
            (res['resObject']['rows'] || []).forEach(function (m) {
                $d.mats[m['stockCode']] = m;
                el.append($('<option>').val(m['stockCode']).text(m['stockName'] + ' · ' + m['stockCode']));
            });
            el.select2({ placeholder: 'Malzeme adı ya da stok kodu yazın', width: '100%', minimumResultsForSearch: 0 });
            el.off('select2:select.use').on('select2:select.use', function () {
                const code = el.val();
                el.val(null).trigger('change.select2');
                $t.addUse(code);
            });
            $t.renderUse();
            $t.takePending();
        }, function () { $('#useSub').text('Malzemeler okunamadı.'); });
    },

    takePending: function () {
        const $d = $.DLNFrame.data;
        const code = $d.pendingUse;
        $d.pendingUse = null;
        if (code) { $.DLNFrame.addUse(code); }
    },

    addUse: function (code) {
        const $t = $.DLNFrame;
        if (!$t.data.mats[code]) { return; }
        $t.data.use.push({ code: code, qty: '', reason: 'USE', note: '' });
        $t.renderUse();
        setTimeout(function () { $('#useBody .us-count').last().trigger('focus'); }, 0);   // select2 kapanınca odağı geri alıyor
    },

    renderUse: function () {
        const $t = $.DLNFrame;
        const $d = $t.data;
        const esc = $t.esc;
        if (!$d.use.length) { $('#useBody').html('<div class="us-msg">Yukarıdan malzeme seçin; istediğiniz kadar ekleyip bir kerede kaydedin.</div>'); $t.renderUseState(); return; }
        $('#useBody').html('<table class="us-table"><thead><tr><th>Malzeme</th><th class="r">Kalan</th><th class="r">Kullanılan</th><th>Birim</th><th class="r">Yeni kalan</th><th>Neden</th><th>Not</th><th></th></tr></thead><tbody>'
            + $d.use.map(function (u, i) {
                const m = $d.mats[u.code];
                return '<tr data-i="' + i + '"><td>' + esc(m['stockName']) + '<div class="us-sub us-mono">' + esc(u.code) + '</div></td>'
                    + '<td class="r">' + $t.qty(m['estimate'], m) + '<div>' + $t.mode(m) + '</div></td>'
                    + '<td class="r"><input type="text" class="us-count js-f" data-f="qty" inputmode="decimal" value="' + esc(u.qty) + '" aria-label="' + esc(m['stockName']) + ' kullanılan"></td>'
                    + '<td class="us-sub">' + esc($t.unit(m)) + '</td><td class="r js-after"></td>'
                    + '<td><select class="js-f" data-f="reason" aria-label="Neden">' + Object.keys($t.opt.reasons).map(function (k) { return '<option value="' + k + '"' + (k === u.reason ? ' selected' : '') + '>' + esc($t.opt.reasons[k]) + '</option>'; }).join('') + '</select></td>'
                    + '<td><input type="text" class="us-text js-f" data-f="note" maxlength="200" value="' + esc(u.note) + '" aria-label="Not"></td>'
                    + '<td class="r"><button type="button" class="us-link is-danger js-rem">Çıkar</button></td></tr>';
            }).join('') + '</tbody></table>');
        $t.renderUseState();
    },

    // Yeni kalan: aynı malzeme iki satırdaysa ikisi birlikte düşer
    renderUseState: function () {
        const $t = $.DLNFrame;
        const $d = $t.data;
        const total = {};
        $d.use.forEach(function (u) { total[u.code] = (total[u.code] || 0) + ($t.parse(u.qty) || 0); });
        $('#useBody tr[data-i]').each(function () {
            const u = $d.use[$(this).data('i')];
            const m = $d.mats[u.code];
            const left = $t.toMain(m['estimate'], m) - total[u.code];
            const over = left < -0.05;
            $(this).find('.js-after').html(!total[u.code] ? '' : (over ? '<span class="us-left" title="Girilen miktar portalın hesapladığı kalandan fazla. Miktar doğruysa kaydedebilirsiniz.">kalandan fazla</span>'
                : $t.num(Math.max(0, left), 1) + ' <span class="us-sub">' + $t.esc($t.unit(m)) + '</span>'));
        });
        const n = $d.use.length;
        $('#btnUseSave').prop('disabled', !n || !$d.use.every(function (u) { return $t.parse(u.qty) > 0; }));
        $('#useSub').text(n ? n + ' satır, kaydedilmedi' : '');
    },

    saveUse: function () {
        const $t = $.DLNFrame;
        const $d = $t.data;
        const pick = function (f) { return $d.use.map(function (u) { return $.trim(u[f]); }); };
        $t.post('setUsage', { DEPOT: $('#F_DEPOT').val(), USE_DATE: $('#USE_DATE').val(), CODE: pick('code'), QTY: pick('qty'), REASON: pick('reason'), NOTE: pick('note') }, '#btnUseSave', function (res) {
            $.fn.ntyi({ type: 'information', layout: 'topRight', text: res['resMsg'] });
            $d.use = [];
            $t.renderUse();
            $t.loadMaterials(true);
            $t.loadUsage(true);
            $t.reloadGrid(false);
        });
    },

    loadUsage: function (resetPage) {
        const $t = $.DLNFrame;
        const post = { DEPOT: $('#F_DEPOT').val(), Q: $.trim($('#F_Q').val()) };
        if (!$t.data.useReady) {
            $t.data.useReady = true;
            const esc = $t.esc;
            const off = function (r, html) { return r['cancelled'] ? '<span class="us-off">' + html + '</span>' : html; };
            const C = function (label, name, width, formatter, extra) { return $.extend({ label: label, name: name, index: name, width: width, sortable: false, formatter: formatter }, extra || {}); };
            $t.grid('#useGrid', 'getUsageList', post, 'usageId', [
                C('Gün', 'useDate', 80, function (v, o, r) { return off(r, $t.date(v)); }),
                C('Malzeme', 'stockName', 240, function (v, o, r) { return '<div class="us-name"><div title="' + esc(v) + '">' + off(r, esc(v)) + '</div><div class="us-sub us-mono">' + esc(r['stockCode']) + '</div></div>'; }),
                C('Miktar', 'qty', 80, function (v, o, r) { return off(r, $t.qty(v, r)); }, { align: 'right' }),
                C('Neden', 'reason', 150, function (v, o, r) { return off(r, esc($t.opt.reasons[v] || v)) + (r['note'] ? '<div class="us-sub">' + esc(r['note']) + '</div>' : ''); }),
                C('Giren', 'user', 140, function (v, o, r) { return esc(v || '—') + '<div class="us-sub">' + $t.dateTime(r['at']) + '</div>'; }),
                C('İşlem', 'usageId', 130, function (v, o, r) {
                    return r['cancelled'] ? '<span class="us-sub">İptal: ' + esc(r['cancelledBy'] || '—') + '<br>' + $t.dateTime(r['cancelledAt']) + '</span>' : '<button type="button" class="us-link is-danger js-cancel" data-id="' + v + '">İptal et</button>';
                })
            ], '#useMsg', 'Kullanım kaydı yok.', function (data) { $('#useListSub').text($t.num(Number(data['records']) || 0, 0) + ' kayıt'); });
        } else { $t.regrid('#useGrid', post, resetPage); }
    },

    cancelUse: function (id) {
        const $t = $.DLNFrame;
        $t.ask('Bu kullanım kaydı iptal edilsin mi? Miktar kalana geri eklenir.', 'İptal et', function () {
            $t.post('cancelUsage', { USAGE_ID: id }, '', function (res) {
                $.fn.ntyi({ type: 'information', layout: 'topRight', text: res['resMsg'] });
                $t.loadUsage(false);
                $t.loadMaterials(true);
                $t.reloadGrid(false);
            });
        });
    },

    /* ---------- Netsis karşılaştırma ---------- */

    initF_PERIOD: function () {
        const $t = $.DLNFrame;
        const depot = $('#F_DEPOT').val();
        $('#F_PERIOD').off('change.per').slb({
            field:{ value:'period', text:'periodText', disabledFL:'activeFl' },
            select2:{ placeholder:'Dönem seçin', allowClear:false, minimumResultsForSearch:-1, width:'100%' },
            ajax:{ url:proxyPath + modulePath + 'getPERIOD', postData:{ DEPOT: depot } },
            event:{ afterLoad:function (el) {
                $t.data.cmpDepot = depot;
                $(el).val($(el).find('option').filter(function () { return this.value !== ''; }).first().val()).trigger('change.select2');
                $(el).off('change.per').on('change.per', function () { $t.loadCompare(true); });
                if (!$(el).val()) { $('#cmpMsg').text('Bu birimde Netsis sayımı yok.').prop('hidden', false); return; }
                $t.loadCompare(true);
            } }
        });
    },

    loadCompare: function (resetPage) {
        const $t = $.DLNFrame;
        const post = { DEPOT: $('#F_DEPOT').val(), PERIOD: $('#F_PERIOD').val() || 'OPEN', Q: $.trim($('#F_Q').val()) };
        if ($t.data.cmpReady) { $t.regrid('#cmpGrid', post, resetPage); return; }
        $t.data.cmpReady = true;
        const esc = $t.esc;
        const dash = '<span class="us-sub">—</span>';
        const R = { align: 'right' };
        const qty = function (v, o, r) { return v === null || v === undefined || v === '' ? dash : (Number(v) < 0 ? '−' : '') + $t.qty(Math.abs(v), r); };
        const C = function (label, name, width, formatter, extra) { return $.extend({ label: label, name: name, index: name, width: width, formatter: formatter }, extra || {}); };
        $t.grid('#cmpGrid', 'getCompareList', post, 'stockCode', [
            C('Durum', 'status', 95, function (v) { const b = $t.opt.cmpBadge[v] || ['us-badge-wait', v]; return '<span class="us-badge ' + b[0] + '">' + b[1] + '</span>'; }),
            C('Malzeme', 'stockName', 220, function (v, o, r) { return '<div class="us-name"><div title="' + esc(v) + '">' + esc(v) + '</div><div class="us-sub us-mono">' + esc(r['stockCode']) + '</div></div>'; }),
            C('Dönem başı', 'opening', 85, qty, R),
            C('Gelen', 'received', 85, function (v, o, r) { return (Number(v) ? '+' + $t.qty(v, r) : (Number(r['sent']) ? '' : dash)) + (Number(r['sent']) ? '<div class="us-sub">−' + $t.qty(r['sent'], r) + ' gitti</div>' : ''); }, R),
            C('Girilen kullanım', 'entered', 90, function (v, o, r) { return Number(v) ? $t.qty(v, r) : dash; }, R),
            C('Netsis\'in düştüğü', 'netsisUsed', 90, qty, R),
            C('Oran', 'ratio', 75, function (v) { return v === null || v === undefined || v === '' ? dash : '<b>%' + $t.num(Math.round(Number(v) * 100), 0) + '</b>'; }, R),
            C('Yerel kalan', 'local', 90, qty, R),
            C('Netsis\'te kalan', 'netsis', 90, qty, R),
            C('Fark (Netsis − yerel)', 'diff', 90, function (v, o, r) { return Math.abs($t.toMain(v, r)) < 0.05 ? dash : '<span class="' + (v < 0 ? 'us-diff-minus' : 'us-diff-plus') + '">' + (v < 0 ? '−' : '+') + $t.qty(Math.abs(v), r) + '</span>'; }, R)
        ], '#cmpMsg', '', $t.renderCompare);
    },

    renderCompare: function (data) {
        const $t = $.DLNFrame;
        const o = data['resObject'] || {};
        const s = o['summary'];
        const pct = function (a, b) { return b ? ' (%' + $t.num(Math.round(a / b * 100), 0) + ')' : ''; };
        if (!Number(data['records'])) { $('#cmpMsg').text(o['open'] ? 'Bu dönemde henüz kullanım girilmedi.' : 'Bu dönemde gösterilecek malzeme yok.').prop('hidden', false); }
        $('#cmpGrid').jqGrid(o['open'] ? 'hideCol' : 'showCol', 'netsisUsed');
        $(window).trigger('resize');
        $('#cmpSub').text(!s ? '' : (o['open'] ? s['entered'] + ' malzemede kullanım girildi'
            : 'Kullanılan ' + s['materials'] + ' malzemenin ' + s['entered'] + ' tanesinde kullanım girilmiş' + pct(s['entered'], s['materials']) + ' · girilenlerin ' + s['match'] + ' tanesi Netsis ile tutuyor' + pct(s['match'], s['entered'])));
        $('#cmpFoot').text(o['open']
            ? 'Bu dönem henüz sayılmadı. Oran = yerel kalan ÷ Netsis\'te kalan: %70 ise Netsis\'te görünen stokun %30\'u kullanılmış demektir. Yerel kalan yalnız girilen kullanımla hesaplanır, tahmin içermez.'
            : 'Oran = girilen kullanım ÷ Netsis\'in ay sonu sayımında düştüğü miktar. %100 tam uyum; fark %10\'u geçmezse "Tutuyor". %100\'ün altı girilmemiş kullanım, üstü fazla ya da iki kez girilmiş kullanım demektir.');
    },

    /* ---------- Dolap tanımları ---------- */

    openCabinets: function () {
        const $t = $.DLNFrame;
        $('#modalCabTitle').text('Dolaplar · ' + $('#F_DEPOT option:selected').text());
        $('#cabBody').html('<div class="us-msg">Yükleniyor…</div>');
        $t.editCabinet(null);
        $('#modalCab').modal('show');
        $t.loadCabinets();
    },

    loadCabinets: function () {
        const $t = $.DLNFrame;
        $t.post('getCabinets', { DEPOT: $('#F_DEPOT').val() }, '', function (res) {
            const rows = res['resObject']['rows'] || [];
            $t.data.cabs = {};
            $('#cabBody').html(rows.length ? '<table class="us-table"><thead><tr><th>Dolap</th><th>Bulunduğu yer</th><th class="r">Malzeme</th><th></th></tr></thead><tbody>' + rows.map(function (c) {
                $t.data.cabs[c['cabinetId']] = c;
                return '<tr><td>' + $t.esc(c['name']) + '</td><td>' + (c['location'] ? $t.esc(c['location']) : '<span class="us-sub">—</span>') + '</td><td class="r">' + c['items'] + '</td>'
                    + '<td class="r"><button type="button" class="us-link js-edit" data-id="' + c['cabinetId'] + '">Düzenle</button>'
                    + '<button type="button" class="us-link is-danger js-del" data-id="' + c['cabinetId'] + '">Sil</button></td></tr>';
            }).join('') + '</tbody></table>' : '<div class="us-msg">Bu birimde henüz dolap yok. Yukarıdan ekleyin.</div>');
        }, function () { $('#cabBody').html('<div class="us-msg">Alınamadı.</div>'); });
    },

    // c: düzenlenen dolap; null = yeni
    editCabinet: function (c) {
        $('#CABINET_ID').val(c ? c['cabinetId'] : '');
        $('#CAB_NAME').val(c ? c['name'] : '');
        $('#CAB_LOCATION').val(c ? c['location'] || '' : '');
        $('#btnCabSave i').attr('class', c ? 'fas fa-save' : 'fas fa-plus');
        $('#btnCabSave span').text(c ? 'Kaydet' : 'Dolap ekle');
        $('#btnCabCancel').prop('hidden', !c);
        if (c) { $('#CAB_NAME').trigger('focus'); }
    },

    saveCabinet: function () {
        const $t = $.DLNFrame;
        const old = $t.data.cabs[$('#CABINET_ID').val()];
        const name = $.trim($('#CAB_NAME').val()).replace(/\s+/g, ' ');
        $t.post('setCabinet', { CABINET_ID: $('#CABINET_ID').val(), DEPOT: $('#F_DEPOT').val(), NAME: name, LOCATION: $.trim($('#CAB_LOCATION').val()) }, '#btnCabSave', function (res) {
            $.fn.ntyi({ type: 'information', layout: 'topRight', text: res['resMsg'] });
            if (old && $('#F_CABINET').val() === old['name']) { $('#F_CABINET option:selected').val(name); }   // süzgeçte seçili dolabın adı değişti: seçim korunsun
            $t.editCabinet(null);
            $('#CAB_NAME').trigger('focus');
            $t.loadCabinets();
            $t.initF_CABINET(true);
        });
    },

    deleteCabinet: function (c) {
        const $t = $.DLNFrame;
        if (!c) { return; }
        $t.ask('"' + $t.esc(c['name']) + '" dolabı silinsin mi?', 'Sil', function () {
            $t.post('deleteCabinet', { CABINET_ID: c['cabinetId'] }, '#cabBody .js-del', function (res) {
                $.fn.ntyi({ type: 'information', layout: 'topRight', text: res['resMsg'] });
                $t.editCabinet(null);
                $t.loadCabinets();
                $t.initF_CABINET(true);
            });
        });
    },

    /* ---------- Birim sorumluları ---------- */

    openUsers: function () {
        const $t = $.DLNFrame;
        $('#modalUsersTitle').text('Birim sorumluları · ' + $('#F_DEPOT option:selected').text());
        $('#usersBody').html('<div class="us-msg">Yükleniyor…</div>');
        $('#btnUsersSave').prop('disabled', true);
        $('#modalUsers').modal('show');
        $t.post('getUsers', { DEPOT: $('#F_DEPOT').val() }, '', function (res) {
            const rows = res['resObject']['rows'] || [];
            $('#usersBody').html(rows.length ? rows.map(function (u) {
                return '<label><input type="checkbox" value="' + u['userId'] + '"' + (u['assigned'] ? ' checked' : '') + '> ' + $t.esc(u['fullName']) + '</label>';
            }).join('') : '<div class="us-msg">"Birim stok sorumlusu" rolünde kullanıcı yok. Önce kullanıcıya bu rolü verin.</div>');
            $('#btnUsersSave').prop('disabled', !rows.length);
        }, function () { $('#usersBody').html('<div class="us-msg">Alınamadı.</div>'); });
    },

    saveUsers: function () {
        const ids = $('#usersBody input:checked').map(function () { return this.value; }).get();
        $.DLNFrame.post('setUsers', { DEPOT: $('#F_DEPOT').val(), USERS: ids }, '#btnUsersSave', function (res) {
            $.fn.ntyi({ type: 'information', layout: 'topRight', text: res['resMsg'] });
            $('#modalUsers').modal('hide');
        });
    },

    // Kaydedilmemiş sayım varken dolap / birim değişmeden önce sorar; all: kullanım satırları da silinecekse (birim değişince)
    guard: function (go, stay, all) {
        const $t = $.DLNFrame;
        const use = all && $t.data.use.length > 0;
        if (!$t.dirty() && !use) { go(); return; }
        $t.ask('Kaydedilmemiş ' + ($t.dirty() ? 'sayım' : 'kullanım') + ' var. Devam ederseniz girdiğiniz miktarlar silinir.', 'Devam et', function () { $('#sheetBody .us-count').val(''); go(); }, stay);
    },

    /* ---------- Ortak ---------- */

    // Kullanım ve karşılaştırma listeleri (jqGrid). after: yanıt başarılıysa
    grid: function (table, query, postData, id, columns, msgEl, empty, after) {
        $(table).jqg({
            url: proxyPath + modulePath + query,
            datatype: 'json',
            postData: postData,
            colModel: columns,
            pager: table + 'Pager',
            fluidHeight: false,
            height: 'auto',
            rowNum: 50,
            rowList: [50, 100, 200, 500],
            jsonReader: { id: id },
            beforeSelectRow: function () { return false; },
            loadComplete: function (data) {
                if (!data) { return; }
                const ok = Number(data['resCode']) === 0;
                const msg = ok ? (Number(data['records']) ? '' : empty) : (data['resMsg'] || 'Liste alınamadı.');
                if (!ok) { $.fn.ntyi({ type: 'error', layout: 'topRight', text: msg }); }
                $(msgEl).text(msg).prop('hidden', !msg);
                if (ok) { after(data); }
            },
            loadError: function () { $.fn.ntyi({ type: 'error', layout: 'topRight', text: 'Sunucuya ulaşılamadı. Sayfayı yenileyin.' }); }
        });
    },

    regrid: function (table, postData, resetPage) {
        const param = { datatype: 'json', postData: postData };
        if (resetPage) { param.page = 1; }
        $(table).jqGrid('setGridParam', param).trigger('reloadGrid');
        $(window).trigger('resize');
    },

    // Açık talep: gönderilmeyen miktar, talep günü; min altında ve talep yoksa uyarı
    request: function (r) {
        const $t = $.DLNFrame;
        const q = r['request'];
        if (!q) { return r['level'] === 'LOW' ? '<span class="us-badge us-badge-danger">Talebi yok</span>' : '<span class="us-sub">—</span>'; }
        return '<span title="' + $t.esc(q['docNo']) + (q['readyFl'] ? ' · çıkış deposunda var' : ' · çıkış deposunda yeterli stok yok') + '">' + $t.qty(q['left'], r) + '<div class="us-sub">' + $t.date(q['date']) + (q['sent'] > 0 ? ' · eksik' : ' · bekliyor') + '</div></span>';
    },
    mode: function (r) {
        const b = $.DLNFrame.opt.modeBadge[r['mode']] || ['us-badge-wait', ''];
        return r['overUsed'] ? '<span class="us-badge us-badge-danger" title="Girilen kullanım elde olması gerekenden fazla; dolabı sayın.">Stoktan fazla girilmiş</span>' : '<span class="us-badge ' + b[0] + '">' + b[1] + '</span>';
    },
    // Girdi: "1.234,5" ya da "1234.5" (sunucudaki usDecimal ile aynı)
    parse: function (v) {
        let s = $.trim(v);
        if (s.indexOf(',') >= 0) { s = s.replace(/\./g, '').replace(',', '.'); }
        return s === '' || isNaN(s) ? NaN : Number(s);
    },

    ask: function (text, okText, ok, cancel) {
        $.fn.nty({
            type: 'error',
            text: text,
            buttons: [
                { text: okText, onClick: function ($noty) { $noty.close(); ok(); } },
                { text: 'Vazgeç', onClick: function ($noty) { $noty.close(); if (cancel) { cancel(); } } }
            ]
        });
    },

    post: function (query, data, buttons, done, fail) {
        const bad = function (text) { $.fn.ntyi({ type: 'error', layout: 'topRight', text: text }); if (fail) { fail(); } };
        $.ajaxq('frame', {
            url: proxyPath + modulePath + query,
            type: 'POST',
            dataType: 'json',
            data: data,
            beforeSend: function () { if (buttons) { $(buttons).prop('disabled', true); } },
            success: function (result) {
                if (buttons) { $(buttons).prop('disabled', false); }
                if (result && result['resCode'] === 0) { done(result); } else { bad((result && result['resMsg']) || 'İşlem yapılamadı.'); }
            },
            error: function () {
                if (buttons) { $(buttons).prop('disabled', false); }
                bad('Sunucuya ulaşılamadı.');
            }
        });
    },

    toMain: function (q, r) { return r['perUnit2'] ? Number(q) / r['perUnit2'] : Number(q); },
    unit: function (r) {
        const u = r['perUnit2'] ? r['unit2'] : r['unit1'];
        return $.DLNFrame.opt.unitNames[u] || (u || '').toLowerCase();
    },
    // Miktar 2. birim varsa onunla; küçük miktarda bir ondalık
    qty: function (q, r) {
        const $t = $.DLNFrame;
        const v = $t.toMain(q, r) || 0;
        const shown = Math.abs(v) < 10 && !Number.isInteger(v) ? Math.round(v * 10) / 10 : Math.round(v);
        return $t.num(shown, 1) + ' <span class="us-sub">' + $t.esc($t.unit(r)) + '</span>';
    },
    // Girdi kutusu için: en çok 2 ondalık, Türkçe virgül, binlik ayırıcı yok
    plain: function (v) { return isFinite(v) ? String(Math.round(Number(v) * 100) / 100).replace('.', ',') : ''; },
    date: function (v) { return v ? moment(v, 'YYYY-MM-DD').format('DD.MM.YYYY') : '—'; },
    dateTime: function (v) { return v ? moment(v, 'YYYY-MM-DD HH:mm:ss').format('DD.MM.YYYY HH:mm') : '—'; },
    expiry: function (v) {
        const n = moment(v, 'YYYY-MM-DD').diff(moment().startOf('day'), 'days');
        const c = n < 0 ? 'us-badge-danger' : (n <= 60 ? 'us-badge-warn' : '');
        return '<span class="' + (c ? 'us-badge ' + c : '') + '" title="' + (n < 0 ? Math.abs(n) + ' gün geçti' : n + ' gün kaldı') + '">' + $.DLNFrame.date(v) + '</span>';
    },
    num: function (n, digits) { return isFinite(n) ? n.toLocaleString('tr-TR', { minimumFractionDigits: 0, maximumFractionDigits: digits }) : ''; },
    esc: function (v) { return $('<span>').text(v === null || v === undefined ? '' : v).html().replace(/"/g, '&quot;'); },

    storeGet: function (key) {
        try { return window.localStorage.getItem($.DLNFrame.opt.storeKey + key); } catch (e) { return null; }
    },
    storeSet: function (key, value) {
        try { window.localStorage.setItem($.DLNFrame.opt.storeKey + key, value); } catch (e) { /* gizli pencere */ }
    }
};
