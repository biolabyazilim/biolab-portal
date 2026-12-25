/**
 * Maliyet — Tekrar analizi (Aşama 1)
 *
 * Ay seçilir (getMonths). "Log yükle" → setUpload (FormData). Özet ve tablolar getSummary, liste jqGrid → getRetestList.
 * Satır seçilip Tekrar / Dilüsyon / Tekrar değil → setDecision (aynı çalışmanın satırları birlikte kaydedilir).
 */
const modulePath = 'app=../../../apps/biolab-maliyet/retest/php/retest-1.0.0@';

$(document).ready(function () {
    $.DLNFrame.init();
    if(workInFrame){
        $.DLN.LangManager.loadLanguageResource(['general.json','retest/retest-1.0.0.json']);
    }else {
        $.DLN.loginManager.checkLoginTimer($.DLN.loginManager, function () {
            $.DLN.LangManager.loadLanguageResource(['general.json','retest/retest-1.0.0.json']);
        });
    }
});

$.DLNFrame = {
    data: { month: null, tab: 'REPEATS', gridReady: false, timer: null },
    opt: {
        verdicts: { TEKRAR: 'Tekrar', DILUSYON: 'Dilüsyon tekrarı', SUPHELI: 'Şüpheli', DEGIL: 'Tekrar değil', SAYILDI: 'Tekrarda sayıldı' }
    },

    init: function () {
        $.DLNFrame.setEvent();
    },

    setEvent: function () {
        const $t = $.DLNFrame;
        const $d = $t.data;
        $('body').off('langLoaded.lang').on('langLoaded.lang', function () {
            $.DLN.LangManager.setLanguageTemplate($(document));
            $t.loadMonths(null);
        });
        $('#MONTH').on('change', function () { $d.month = $(this).val(); $t.load(); });
        $('#btnUpload').on('click', function () { $('#FILE').trigger('click'); });
        $('#FILE').on('change', function () {
            if (this.files && this.files[0]) { $t.upload(this.files[0]); }
            this.value = '';
        });
        $('#tabs').on('click', '.mt-tab', function () {
            $d.tab = $(this).data('tab');
            $('#tabs .mt-tab').removeClass('active');
            $(this).addClass('active');
            $t.reload(true);
        });
        $('#Q').on('input', function () {
            clearTimeout($d.timer);
            $d.timer = setTimeout(function () { $t.reload(true); }, 300);
        });
        $('.js-decide').on('click', function () { $t.decide(String($(this).data('decision'))); });
    },

    loadMonths: function (selected) {
        const $t = $.DLNFrame;
        $.ajaxq('frame', {
            url: proxyPath + modulePath + 'getMonths',
            type: 'POST',
            dataType: 'json',
            success: function (result) {
                if (!result || result['resCode'] !== 0) {
                    $.fn.ntyi({ type: 'error', layout: 'topRight', text: (result && result['resMsg']) || 'Liste alınamadı.' });
                    return;
                }
                const months = result['resObject']['months'];
                $('#emptyArea').prop('hidden', !!months.length);
                $('#dataArea').prop('hidden', !months.length);
                $('#MONTH').html(months.map(function (m) {
                    return '<option value="' + m + '">' + new Date(m + '-01T00:00:00').toLocaleDateString('tr-TR', { month: 'long', year: 'numeric' }) + '</option>';
                }).join(''));
                if (!months.length) { return; }
                $t.data.month = months.indexOf(selected) >= 0 ? selected : months[0];
                $('#MONTH').val($t.data.month);
                $t.load();
            }
        });
    },

    load: function () {
        const $t = $.DLNFrame;
        if (!$t.data.gridReady) { $t.initGrid(); $t.data.gridReady = true; }
        $t.loadSummary();
        $t.reload(true);
    },

    loadSummary: function () {
        const $t = $.DLNFrame;
        $.ajaxq('frame', {
            url: proxyPath + modulePath + 'getSummary',
            type: 'POST',
            dataType: 'json',
            data: { MONTH: $t.data.month },
            success: function (result) {
                if (!result || result['resCode'] !== 0) {
                    $.fn.ntyi({ type: 'error', layout: 'topRight', text: (result && result['resMsg']) || 'Özet alınamadı.' });
                    return;
                }
                const o = result['resObject'];
                const c = o['counts'];
                $('#tabs [data-count]').each(function () { $(this).text(c[$(this).data('count')] || 0); });
                const kpi = function (cls, label, value, note) {
                    return '<div class="mt-kpi ' + cls + '"><div class="mt-kpi-label">' + label + '</div><div class="mt-kpi-value">' + Number(value) + '</div>'
                        + '<div class="mt-kpi-note">' + note + '</div></div>';
                };
                const t = o['total'];
                $('#kpis').html(
                    kpi('is-main', 'Tekrarlanan test', t['tests'], 'numune + test')
                    + kpi('is-main', 'Fazla çalışma (harcanan test)', t['extra'], 'ilk çalışma dışındakiler')
                    + kpi('', 'Bunun dilüsyonu', t['dilution'], 'fazla çalışma')
                    + kpi(t['suspect'] ? 'is-warn' : '', 'Şüpheli satır', t['suspect'], 'uzman bakmalı'));
                $t.renderTable('#tblTest', o['byTest'], 'Test');
                $t.renderTable('#tblUser', o['byUser'], 'Kullanıcı');
            }
        });
    },

    renderTable: function (sel, rows, label) {
        const esc = $.DLNFrame.esc;
        $(sel).html('<thead><tr><th>' + label + '</th><th class="num">Tekrarlanan</th><th class="num">Fazla çalışma</th></tr></thead><tbody>'
            + rows.map(function (r) {
                return '<tr><td>' + esc(r.name) + '</td><td class="num">' + Number(r.tests) + '</td><td class="num">' + Number(r.extra) + '</td></tr>';
            }).join('') + '</tbody>');
    },

    initGrid: function () {
        const $t = $.DLNFrame;
        const esc = $t.esc;
        $('#grid').jqg({
            url: proxyPath + modulePath + 'getRetestList',
            datatype: 'local',
            sortname: 'eventAt',
            sortorder: 'asc',
            multiselect: true,
            colModel: [
                { label: 'ID',        name: 'retestId', index: 'retestId', key: true, hidden: true },
                { label: 'ids',       name: 'ids',      index: 'ids',      hidden: true },
                { label: 'Zaman',     name: 'eventAt',  index: 'eventAt',  width: 105 },
                { label: 'Örnek',     name: 'sampleNo', index: 'sampleNo', width: 85, formatter: function (v) { return '<span class="mt-mono">' + esc(v) + '</span>'; } },
                { label: 'Test',      name: 'testCode', index: 'testCode', width: 95, formatter: function (v) { return '<strong>' + esc(v) + '</strong>'; } },
                { label: 'Toplam çalışma', name: 'runs', index: 'runs',    width: 80, align: 'center', formatter: function (v) { return v ? '<strong>' + Number(v) + '</strong>' : '—'; } },
                { label: 'Değerler',  name: 'values',   index: 'values',   width: 150, sortable: false, formatter: function (v) { return esc(v); } },
                { label: 'Yeni sonuç nereden', name: 'source', index: 'source', width: 115, formatter: function (v) {
                    return v === 'Cihaz' ? '<strong>Cihazdan</strong><div class="mt-file-meta">silinmiş, elle giriş yok</div>' : esc(v); } },
                { label: 'Karar',     name: 'verdict',  index: 'verdict',  width: 130, formatter: function (v, o, r) {
                    return '<strong>' + esc($t.opt.verdicts[v] || v) + '</strong><div class="mt-file-meta">' + esc(r.confidence || 'Sistem')
                        + (r.decidedName ? ' · ' + esc(r.decidedName) : '') + '</div>'; } },
                { label: 'Neden',     name: 'reason',   index: 'reason',   width: 260, sortable: false, formatter: function (v) { return esc(v); } },
                { label: 'Kullanıcı', name: 'logUser',  index: 'logUser',  width: 90, formatter: function (v) { return esc(v); } }
            ],
            pager: '#gridPager',
            fluidHeight: false,
            height: 'auto',
            rowNum: 100,
            rowList: [50, 100, 200, 500],
            onSelectRow: function () { $t.selection(); },
            onSelectAll: function () { $t.selection(); },
            loadComplete: function (data) {
                if (!data || data['resObject'] === undefined && data['records'] === undefined) { return; }
                $('#gridMsg').text(Number(data['records']) ? '' : 'Bu sekmede satır yok.').prop('hidden', !!Number(data['records']));
                $t.selection();
            }
        });
    },

    selected: function () { return $('#grid').jqGrid('getGridParam', 'selarrrow') || []; },

    selection: function () {
        const n = $.DLNFrame.selected().length;
        $('#selInfo').text(n ? n + ' satır seçili' : 'Satır seçin');
        $('.js-decide').prop('disabled', !n);
    },

    reload: function (resetPage) {
        const $t = $.DLNFrame;
        if (!$t.data.gridReady) { return; }
        const param = { datatype: 'json', postData: { MONTH: $t.data.month, TAB: $t.data.tab, Q: $.trim($('#Q').val()) } };
        if (resetPage) { param.page = 1; }
        $('#grid').jqGrid('setGridParam', param).trigger('reloadGrid');
    },

    decide: function (decision) {
        const $t = $.DLNFrame;
        // Bir satır birden çok log satırını temsil edebilir (aynı testin art arda tekrarı)
        const ids = $t.selected().map(function (id) { return $('#grid').jqGrid('getCell', id, 'ids'); });
        if (!ids.length) { return; }
        $('.js-decide').prop('disabled', true);
        $.ajaxq('frame', {
            url: proxyPath + modulePath + 'setDecision',
            type: 'POST',
            dataType: 'json',
            data: { IDS: ids.join(','), DECISION: decision },
            success: function (result) {
                const ok = result && result['resCode'] === 0;
                $.fn.ntyi({ type: ok ? 'information' : 'error', layout: 'topRight', text: (result && result['resMsg']) || 'Kaydedilemedi.' });
                if (ok) { $t.loadSummary(); $t.reload(false); } else { $t.selection(); }
            },
            error: function () { $.fn.ntyi({ type: 'error', layout: 'topRight', text: 'Sunucuya ulaşılamadı.' }); $t.selection(); }
        });
    },

    upload: function (file) {
        const $t = $.DLNFrame;
        const fd = new FormData();
        fd.append('FILE', file, file.name);
        const $btn = $('#btnUpload').prop('disabled', true);
        $.ajaxq('frame', {
            url: proxyPath + modulePath + 'setUpload',
            type: 'POST',
            dataType: 'json',
            data: fd,
            processData: false,
            contentType: false,
            success: function (result) {
                const ok = result && result['resCode'] === 0;
                $.fn.ntyi({ type: ok ? 'information' : 'error', layout: 'topRight', timeout: 8000, text: (result && result['resMsg']) || 'Dosya yüklenemedi.' });
                if (ok) { $t.loadMonths(result['resObject']['month']); }
            },
            error: function () { $.fn.ntyi({ type: 'error', layout: 'topRight', text: 'Sunucuya ulaşılamadı.' }); },
            complete: function () { $btn.prop('disabled', false); }
        });
    },

    esc: function (v) { return $('<span>').text(v === null || v === undefined ? '' : v).html(); }
};
