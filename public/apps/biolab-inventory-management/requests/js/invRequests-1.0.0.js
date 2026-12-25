/**
 * Stok Kontrol — Talepler
 *
 * - jqGrid (getGridList): Aruna'daki malzeme talepleri; durum, talep eden, çıkış deposu, kaydeden, kalem özeti. Sayfalama, sıralama, süzme sunucuda.
 * - Dönem (7 / 30 / 90 gün) ve talep eden türü (şube / birim ya da müşteri) düğmeleri; depo süzgeci select2 (getDEPOT, aramalı).
 * - Durum kutuları (bekliyor / eksik · stokta var / eksik · stok yok / tamamlandı) LEVEL süzgecidir; sayıları resObject.counts'tan.
 * - Satıra dokununca talebin kalemleri (getLines) altta açılır: talep, gönderilen, kalan, transfer fişi, çıkış deposunun bakiyesi.
 * - Miktarlar 2. birim (kit / paket) varsa onunla, gereksiz ondalık olmadan. Hiçbir kayıt değiştirilmez.
 */
// Proxy klasörüne (public/lib/php/proxy) göre ekran PHP'sinin yolu. proxyPath lib.js'te site kökünden tanımlı.
const modulePath = 'app=../../../apps/biolab-inventory-management/requests/php/invRequests-1.0.0@';

$(document).ready(function () {
    $.DLNFrame.init();
    if(workInFrame){
        $.DLN.LangManager.loadLanguageResource(['general.json','inv_requests/invRequests-1.0.0.json']);
    }else {
        $.DLN.loginManager.checkLoginTimer($.DLN.loginManager, function () {
            $.DLN.LangManager.loadLanguageResource(['general.json','inv_requests/invRequests-1.0.0.json']);
        });
    }
});

$.DLNFrame = {
    data: {
        lang: null,
        days: 30,
        kind: '',
        level: '',
        gridReady: false,
        timer: null,
        open: ''                              // detayı açık talep
    },
    opt: {
        storeKey: 'inv.requests.',
        unitNames: { AD: 'adet', KT: 'kit', PK: 'paket', KU: 'kutu', KL: 'koli', LT: 'lt', ML: 'ml', GR: 'gr', KG: 'kg', TK: 'takım', SE: 'set', RL: 'rulo' },
        levelBadge: {
            WAIT: ['rq-badge-info', 'Bekliyor'], READY: ['rq-badge-warn', 'Eksik · stokta var'],
            MISSING: ['rq-badge-danger', 'Eksik · stok yok'], DONE: ['rq-badge-ok', 'Tamamlandı']
        },
        levelTitle: { WAIT: 'Bekleyen talepler', READY: 'Eksik kalan, stokta var', MISSING: 'Eksik kalan, stok yok', DONE: 'Tamamlanan talepler' }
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

        $('#F_Q').on('input search', function () {
            clearTimeout($d.timer);
            $d.timer = setTimeout(function () { $t.reloadGrid(); }, 300);
        });
        $('#F_DAYS').on('click', 'button', function () {
            $d.days = Number($(this).data('days'));
            $t.storeSet('days', $d.days);
            $t.renderQuick();
            $t.initF_DEPOT(function () { $t.reloadGrid(); });
        });
        $('#F_KIND').on('click', 'button', function () {
            $d.kind = String($(this).data('kind') || '');
            $t.storeSet('kind', $d.kind);
            $t.renderQuick();
            $('#F_DEPOT').val(null).trigger('change.select2');
            $t.initF_DEPOT(function () { $t.reloadGrid(); });
        });
        $('#tiles').on('click', '.rq-tile', function () {
            const level = $(this).data('level');
            $d.level = $d.level === level ? '' : level;
            $t.reloadGrid();
        });
        $('#btnRefresh').on('click', function () { $t.reloadGrid(); if ($d.open) { $t.openDetail($d.open); } });
        $('#btnClose').on('click', $t.closeDetail);
    },

    start: function () {
        const $t = $.DLNFrame;
        const $d = $t.data;
        const days = parseInt($t.storeGet('days'), 10);   // 0 = bugün; kayıt yoksa NaN
        $d.days = [0, 7, 30, 90].indexOf(days) >= 0 ? days : 30;
        $d.kind = $t.storeGet('kind') || '';
        $t.renderQuick();
        $t.renderTiles(null);
        $t.initF_DEPOT(function () { $t.initGrid(); });
    },

    renderQuick: function () {
        const $d = $.DLNFrame.data;
        $('#F_DAYS button').each(function () { $(this).toggleClass('active', Number($(this).data('days')) === $d.days); });
        $('#F_KIND button').each(function () { $(this).toggleClass('active', String($(this).data('kind') || '') === $d.kind); });
    },

    // Depo süzgeci (select2, aramalı): seçili dönem ve türde talep eden depolar; boş = tümü
    initF_DEPOT: function (done) {
        const $t = $.DLNFrame;
        const keep = $('#F_DEPOT').val() || '';
        $('#F_DEPOT').off('change.dep').slb({
            field:{ value:'depot', text:'depotText', disabledFL:'activeFl' },
            select2:{ placeholder:'Tüm depolar', allowClear:true, minimumResultsForSearch:0, width:'100%' },
            ajax:{ url:proxyPath + modulePath + 'getDEPOT', postData:{ DAYS: $t.data.days, KIND: $t.data.kind } },
            event:{ afterLoad:function (el) {
                const had = $(el).find('option[value="' + keep + '"]').length > 0;
                $(el).val(keep && had ? keep : null).trigger('change.select2');
                $(el).on('change.dep', function () { $t.reloadGrid(); });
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
            beforeSelectRow: function (rowId) { $t.openDetail(rowId); return false; },
            loadComplete: function (data) {
                $('#btnRefresh').removeClass('is-busy').prop('disabled', false);
                if (!data) { return; }
                const obj = data['resObject'] || {};
                let msg = '';
                if (data['resCode'] !== 0 && data['resCode'] !== '0') {
                    msg = data['resMsg'] || 'Liste alınamadı.';
                    $.fn.ntyi({ type: 'error', layout: 'topRight', text: msg });
                } else if (!Number(data['records'])) {
                    msg = 'Bu dönemde ve süzgeçte talep yok.';
                }
                $('#gridMsg').text(msg).prop('hidden', !msg);
                if (obj['counts']) { $t.renderTiles(obj['counts']); }
                $('#listTitle').text($d.level ? $t.opt.levelTitle[$d.level] : 'Tüm talepler');
                $('#listSub').text($t.num(Number(data['records']) || 0, 0) + ' talep · ' + ($d.days ? 'son ' + $d.days + ' gün' : 'bugün') + (obj['readAt'] ? ' · ' + obj['readAt'] : ''));
                if ($d.open) { $('#' + $.escapeSelector($d.open)).addClass('is-open'); }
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
        return { DAYS: $d.days, KIND: $d.kind, DEPOT: $('#F_DEPOT').val() || '', LEVEL: $d.level || '', Q: $.trim($('#F_Q').val()) };
    },

    reloadGrid: function () {
        const $t = $.DLNFrame;
        if (!$t.data.gridReady) { return; }
        $('#btnRefresh').addClass('is-busy').prop('disabled', true);
        $t.renderTiles(null, true);
        $('#jqGrid').jqGrid('setGridParam', { datatype: 'json', postData: $t.postData(), page: 1 }).trigger('reloadGrid');
    },

    renderTiles: function (counts, keepCounts) {
        const $t = $.DLNFrame;
        $('#tiles .rq-tile').each(function () {
            const level = $(this).data('level');
            $(this).toggleClass('is-active', $t.data.level === level).attr('aria-pressed', $t.data.level === level);
            if (counts) { $(this).find('b').text($t.num(counts[level] || 0, 0)); }
            else if (!keepCounts) { $(this).find('b').text('—'); }
        });
    },

    /* ---------- Detay ---------- */

    openDetail: function (docNo) {
        const $t = $.DLNFrame;
        $t.data.open = docNo;
        $('#jqGrid tr.jqgrow').removeClass('is-open');
        $('#' + $.escapeSelector(docNo)).addClass('is-open');
        $('#detail').prop('hidden', false);
        $('#detailTitle').text(docNo);
        $('#detailSub').text('');
        $('#detailInfo').empty();
        $('#detailBody').html('<div class="rq-msg">Yükleniyor…</div>');
        $('#detail')[0].scrollIntoView({ behavior: 'smooth', block: 'start' });
        $.ajaxq('frame', {
            url: proxyPath + modulePath + 'getLines',
            type: 'POST',
            dataType: 'json',
            data: { DOC_NO: docNo },
            success: function (result) {
                if (result && result['resCode'] === 0) {
                    $t.renderDetail(result['resObject']);
                } else {
                    $('#detailBody').html('<div class="rq-msg">Kalemler alınamadı.</div>');
                    $.fn.ntyi({ type: 'error', layout: 'topRight', text: (result && result['resMsg']) || 'Kalemler alınamadı.' });
                }
            },
            error: function () {
                $('#detailBody').html('<div class="rq-msg">Kalemler alınamadı.</div>');
                $.fn.ntyi({ type: 'error', layout: 'topRight', text: 'Sunucuya ulaşılamadı.' });
            }
        });
    },

    closeDetail: function () {
        $.DLNFrame.data.open = '';
        $('#jqGrid tr.jqgrow').removeClass('is-open');
        $('#detail').prop('hidden', true);
    },

    renderDetail: function (o) {
        const $t = $.DLNFrame;
        const esc = $t.esc;
        const lines = o['lines'] || [];
        const left = lines.filter(function (l) { return Number(l['left']) > 0.0001; }).length;
        $('#detailTitle').text(o['docNo'] + (o['requestNo'] ? ' · ' + o['requestNo'] : ''));
        $('#detailSub').text(lines.length + ' kalem' + (left ? ', ' + left + ' kalemde eksik var' : ', hepsi gönderildi'));
        $('#detailInfo').html(
            '<div><span>Tarih</span> ' + $t.date(o['date']) + '</div>'
            + '<div><span>Talep eden</span> ' + esc(o['toDepot']) + (o['toName'] ? ' · ' + esc(o['toName']) : '') + '</div>'
            + '<div><span>Çıkış deposu</span> ' + esc(o['fromDepot']) + (o['fromName'] ? ' · ' + esc(o['fromName']) : '') + '</div>'
            + '<div><span>Kaydeden</span> ' + esc(o['user'] || '—') + '</div>'
            + '<div><span>Aruna\'da durum</span> ' + esc(o['status'] || '—') + '</div>'
            + (o['note'] ? '<div><span>Not</span> ' + esc(o['note']) + '</div>' : ''));

        if (!lines.length) { $('#detailBody').html('<div class="rq-msg">Bu talepte kalem yok.</div>'); return; }
        let h = '<table class="rq-table"><thead><tr><th>Durum</th><th>Malzeme</th><th class="r">Talep</th><th class="r">Gönderilen</th><th class="r">Kalan</th>'
              + '<th>Transfer fişi</th><th class="r">Transfer sonrası</th><th class="r">Depoda bugün</th></tr></thead><tbody>';
        lines.forEach(function (l) {
            const isLeft = Number(l['left']) > 0.0001;
            const b = !isLeft ? ['rq-badge-ok', 'Gönderildi'] : (l['readyFl'] ? ['rq-badge-warn', 'Stokta var'] : ['rq-badge-danger', 'Stok yok']);
            h += '<tr><td><span class="rq-badge ' + b[0] + '">' + b[1] + '</span></td>'
               + '<td><div class="rq-name"><div>' + esc(l['stockName']) + '</div><div class="rq-sub rq-mono">' + esc(l['stockCode']) + '</div></div></td>'
               + '<td class="r">' + $t.qty(l['qty'], l) + '</td>'
               + '<td class="r">' + (Number(l['sent']) > 0 ? $t.qty(l['sent'], l) : '<span class="rq-sub">—</span>') + '</td>'
               + '<td class="r">' + (isLeft ? '<span class="rq-left">' + $t.qty(l['left'], l) + '</span>' : '<span class="rq-sub">0</span>') + '</td>'
               + '<td>' + (l['docs'] ? '<span class="rq-mono">' + esc(l['docs']) + '</span><div class="rq-sub">' + $t.date(l['lastDate']) + '</div>' : '<span class="rq-sub">—</span>') + '</td>'
               + '<td class="r">' + (l['sourceAfter'] === null || l['sourceAfter'] === undefined ? '<span class="rq-sub">—</span>' : $t.qty(l['sourceAfter'], l, true)) + '</td>'
               + '<td class="r">' + $t.qty(l['sourceNow'], l, true) + '</td></tr>';
        });
        $('#detailBody').html(h + '</tbody></table>');
    },

    /* ---------- Kolonlar ---------- */

    columns: function () {
        const $t = $.DLNFrame;
        const esc = $t.esc;

        function level(v) {
            const b = $t.opt.levelBadge[v] || ['rq-badge-wait', v];
            return '<span class="rq-badge ' + b[0] + '">' + b[1] + '</span>';
        }
        function doc(v, o, r) {
            return '<div class="rq-name"><div class="rq-mono">' + esc(r['docNo']) + '</div><div class="rq-sub">' + $t.date(r['date']) + $t.ago(r['date']) + '</div></div>';
        }
        function depot(v, o, r) {
            return '<div class="rq-name"><div>' + esc(r['toName'] || '—') + '</div><div class="rq-sub rq-mono">' + [v ? esc(v) : '', r['customerFl'] ? 'müşteri' : ''].filter(Boolean).join(' · ') + '</div></div>';
        }
        function from(v, o, r) {
            return '<span class="rq-mono">' + esc(v) + '</span>' + (r['fromName'] ? ' <span class="rq-sub">' + esc(r['fromName']) + '</span>' : '');
        }
        function lines(v, o, r) { return r['sentLines'] + ' / ' + v; }
        function missing(v, o, r) {
            if (!Number(v)) { return '<span class="rq-sub">—</span>'; }
            return '<span class="rq-left">' + v + '</span>' + (r['ready'] ? ' <span class="rq-sub">(' + r['ready'] + ' stokta)</span>' : '');
        }
        function note(v) { return v ? '<span class="rq-sub" title="' + esc(v) + '">' + esc(v) + '</span>' : ''; }

        const C = function (label, name, width, formatter, extra) {
            return $.extend({ label: label, name: name, index: name, width: width, formatter: formatter }, extra || {});
        };
        return [
            { name: 'docNo', key: true, hidden: true },
            C('Durum', 'level', 120, level),
            C('Talep', 'date', 135, doc),
            C('Talep eden', 'toDepot', 210, depot),
            C('Çıkış', 'fromDepot', 120, from),
            C('Kaydeden', 'user', 100, function (v) { return esc(v); }),
            C('Kalem', 'lines', 65, lines, { align: 'right' }),
            C('Eksik', 'missing', 100, missing, { align: 'right' }),
            C('Not', 'note', 200, note, { sortable: false })
        ];
    },

    /* ---------- Birim ve biçim ---------- */

    // Miktar 2. birim varsa onunla; gereksiz ondalık yok (17.000 → 17). signed: eksi bakiye de gösterilir
    qty: function (q, r, signed) {
        const $t = $.DLNFrame;
        let v = Number(q) || 0;
        if (!signed && v <= 0) { return '<span class="rq-sub">0</span>'; }
        if (r['perUnit2']) { v = v / r['perUnit2']; }
        const shown = Math.abs(v) < 10 && !Number.isInteger(v) ? Math.round(v * 10) / 10 : Math.round(v);
        const unit = r['perUnit2'] ? r['unit2'] : r['unit1'];
        return '<span class="' + (shown < 0 ? 'rq-left' : '') + '">' + $t.num(shown, 1) + '</span> <span class="rq-sub">' + $t.esc($t.opt.unitNames[unit] || (unit || '').toLowerCase()) + '</span>';
    },
    date: function (v) { return v ? moment(v, 'YYYY-MM-DD HH:mm:ss').format('DD.MM.YYYY') : '—'; },
    ago: function (v) {
        if (!v) { return ''; }
        const d = moment().startOf('day').diff(moment(v, 'YYYY-MM-DD').startOf('day'), 'days');
        return d <= 0 ? ' · bugün' : (d === 1 ? ' · dün' : ' · ' + d + ' gün önce');
    },
    num: function (n, digits) { return isFinite(n) ? n.toLocaleString('tr-TR', { minimumFractionDigits: 0, maximumFractionDigits: digits }) : ''; },
    esc: function (v) { return $('<span>').text(v === null || v === undefined ? '' : v).html(); },

    storeGet: function (key) {
        try { return window.localStorage.getItem($.DLNFrame.opt.storeKey + key); } catch (e) { return null; }
    },
    storeSet: function (key, value) {
        try { window.localStorage.setItem($.DLNFrame.opt.storeKey + key, value); } catch (e) { /* gizli pencere */ }
    }
};
