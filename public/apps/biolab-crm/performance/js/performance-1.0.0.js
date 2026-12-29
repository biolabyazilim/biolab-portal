/**
 * Bio CRM — Performans
 *
 * Üç sekme: Ekip özeti (getTeam), Temsilci karnesi (getCard), Müşteri performansı (getGridList).
 * Puanlar sunucuda hesaplanır; hedefi yalnız satış müdürü girer (kural sunucuda da uygulanır).
 */
const modulePath = 'app=../../../apps/biolab-crm/performance/php/performance-1.0.0@';

$(document).ready(function () {
    $.DLNFrame.init();
    const files = ['general.json', 'crm_performance/performance-1.0.0.json'];
    if (workInFrame) {
        $.DLN.LangManager.loadLanguageResource(files);
    } else {
        $.DLN.loginManager.checkLoginTimer($.DLN.loginManager, function () {
            $.DLN.LangManager.loadLanguageResource(files);
        });
    }
});

$.DLNFrame = {
    data: { tab: 'team', chart: null, gridReady: false, searchTimer: null, repKey: '' },

    init: function () {
        const $t = $.DLNFrame;
        const $d = $t.data;
        const body = $('body');
        body.off('langLoaded.lang');
        body.on('langLoaded.lang', function () {
            $.DLN.LangManager.setLanguageTemplate($(document));
            $t.start();
        });

        $('.crm-tabs button').on('click', function () {
            $d.tab = $(this).data('tab');
            $('.crm-tabs button').removeClass('active');
            $(this).addClass('active');
            $('.crm-tab').prop('hidden', true);
            $('#tab-' + $d.tab).prop('hidden', false);
            $t.load();
        });
        $('#F_MONTH').on('change', function () { $t.load(); });
        $('#F_REP').on('change', function () { $d.repKey = $(this).val() || ''; $t.load(); });
        $('#F_CLASS').on('change', function () { $t.reloadGrid(); });
        $('#SEARCH').on('input', function () {
            clearTimeout($d.searchTimer);
            $d.searchTimer = setTimeout(function () { $t.reloadGrid(); }, 300);
        });
        $(window).on('resize', function () {
            if ($d.gridReady && $d.tab === 'customers') { $('#jqGrid').jqGrid('setGridWidth', $('#gbox_jqGrid').parent().width(), false); }
        });
        $('#btnExport').on('click', $t.exportList);
        $('#btnTarget').on('click', $t.saveTarget);
        $('#teamRows').on('click', 'tr[data-key]', function () {
            $d.repKey = $(this).data('key');
            $('.crm-tabs button[data-tab="card"]').trigger('click');
        });
    },

    start: function () {
        const $t = $.DLNFrame;
        $('#F_MONTH').slb({
            field: { value: 'code', text: 'name', disabledFL: 'activeFl' },
            select2: { placeholder: 'Ay (son yüklenen)', allowClear: true },
            ajax: { url: proxyPath + modulePath + 'getMONTH' }
        });
        $('#F_CLASS').slb({
            field: { value: 'code', text: 'name', disabledFL: 'activeFl' },
            select2: { placeholder: 'Tüm sınıflar', allowClear: true },
            ajax: { url: proxyPath + modulePath + 'getCLASS' }
        });
        $('#F_REP').select2({ placeholder: 'Temsilci' });
        $t.load();
    },

    load: function () {
        const $t = $.DLNFrame;
        const tab = $t.data.tab;
        if (tab === 'customers') {
            if ($t.data.gridReady) { $t.reloadGrid(); $(window).trigger('resize'); } else { $t.initGridList(); }
            return;
        }
        const data = { MONTH: $('#F_MONTH').val() || '', REP_KEY: $t.data.repKey };
        $t.post(tab === 'team' ? 'getTeam' : 'getCard', data, function (result) {
            const o = result['resObject'];
            $('#monthInfo').text('Gösterilen ay: ' + o.month.substr(5) + '.' + o.month.substr(0, 4)
                + (o.lastVolume ? '' : ' · henüz hacim yüklenmedi'));
            if (tab === 'team') { $t.renderTeam(o); } else { $t.renderCard(o); }
        });
    },

    num: function (v, suffix) {
        return v === null || v === undefined || v === '' ? '–' : Number(v).toLocaleString('tr-TR', { maximumFractionDigits: 1 }) + (suffix || '');
    },

    // Gerçekleşen / hedef; hedef yoksa yalnız gerçekleşen
    ratio: function (value, target) {
        const $t = $.DLNFrame;
        return $t.num(value) + (target ? ' / ' + $t.num(target) + ' (%' + Math.round((value || 0) / target * 100) + ')' : '');
    },

    row: function (cells) {
        return $('<tr>').append(cells.map(function (c, i) { return $('<td>').toggleClass('text-right', i > 0).text(c); }));
    },

    signed: function (v) { return v === null || v === undefined ? '–' : (v > 0 ? '+' : '') + v + '%'; },

    renderTeam: function (o) {
        const $t = $.DLNFrame;
        const s = o.total;
        $('#tRevenue').text($t.ratio(s.revenue, s.revenueTarget));
        $('#tTests').text($t.ratio(s.tests, s.testTarget));
        $('#tVisits').text($t.ratio(s.visits, s.visitTarget));

        const $rows = $('#teamRows').empty();
        o.reps.forEach(function (r) {
            $t.row([r.name, $t.num(r.score), r.portfolio, $t.ratio(r.revenue, r.revenueTarget), $t.ratio(r.tests, r.testTarget),
                $t.ratio(r.visits, r.visitTarget), r.portfolio ? '%' + Math.round(r.covered / r.portfolio * 100) : '–', r.falling, r.lost])
                .attr('data-key', r.key).appendTo($rows);
        });
        $('#teamEmpty').prop('hidden', o.reps.length > 0);

        [['#upRows', o.up], ['#downRows', o.down]].forEach(function (x) {
            const $b = $(x[0]).empty();
            x[1].forEach(function (m) { $t.row([m.name, $t.num(m.last), $t.num(m.average), $t.signed(m.change)]).appendTo($b); });
            if (!x[1].length) { $('<tr>').append($('<td colspan="4" class="crm-sub">').text('Karşılaştıracak hacim verisi yok.')).appendTo($b); }
        });

        const e = o.effect;
        const part = function (label, x) { return x ? label + ': ortalama ' + $t.signed(x.change) + ' (' + x.count + ' müşteri)' : label + ': veri yok'; };
        $('#effect').text(part('Bu ay ziyaret edilen', e.visited) + ' · ' + part('Ziyaret edilmeyen', e.other));
    },

    renderCard: function (o) {
        const $t = $.DLNFrame;
        const r = o.rep;
        $('#cardBody').prop('hidden', !r);
        $('#cardEmpty').prop('hidden', !!r);
        if (!r) { return; }
        $t.data.repKey = r.key;
        const $rep = $('#F_REP').empty();
        o.reps.forEach(function (x) { $rep.append(new Option(x.name, x.key)); });
        $rep.val(r.key).trigger('change.select2');

        $('#cScore').text($t.num(r.score));
        $('#cTeam').text('Ekip ortalaması: ' + $t.num(o.teamScore));
        [['result', '#cResult'], ['field', '#cField'], ['follow', '#cFollow']].forEach(function (x) {
            const v = r[x[0]];
            $(x[1]).find('.crm-bar i').css('width', (v || 0) + '%');
            $(x[1]).find('.crm-val').text(v === null ? 'veri yok' : '%' + v);
        });
        $('#cVisits').text($t.ratio(r.visits, r.visitTarget) + ' · ekip ortalaması ' + o.teamVisits);

        const useRevenue = o.series.some(function (x) { return x.revenue !== null || x.revenueTarget !== null; });
        $('#chartTitle').text(useRevenue ? 'Aylık ciro ve hedef' : 'Aylık tetkik ve hedef');
        if ($t.data.chart) { $t.data.chart.destroy(); }
        $t.data.chart = new Chart(document.getElementById('cChart'), {
            type: 'bar',
            data: {
                labels: o.series.map(function (x) { return x.month; }),
                datasets: [
                    { type: 'line', label: 'Hedef', data: o.series.map(function (x) { return useRevenue ? x.revenueTarget : x.testTarget; }), borderColor: '#d98200', fill: false },
                    { label: 'Gerçekleşen', data: o.series.map(function (x) { return useRevenue ? x.revenue : x.tests; }), backgroundColor: '#1f4e79' }
                ]
            },
            options: { maintainAspectRatio: false, scales: { yAxes: [{ ticks: { beginAtZero: true } }] } }
        });

        const $states = $('#cStates').empty();
        o.portfolio.forEach(function (x) { $('<span class="crm-badge mr-1">').addClass('h-' + x.code).text(x.name + ': ' + x.count).appendTo($states); });
        if (!o.portfolio.length) { $states.append($('<span class="crm-sub">').text('Bu temsilciye atanmış müşteri yok.')); }

        const $focus = $('#cFocus').empty();
        o.focus.forEach(function (f) {
            $('<li>').append($('<strong>').text(f.name), document.createTextNode(' · ' + f.state + (f.change === null ? '' : ' ' + $t.signed(f.change))
                + ' · ' + (f.days === null ? 'hiç görüşülmedi' : f.days + ' gündür görüşülmedi'))).appendTo($focus);
        });
        o.reminders.forEach(function (m) {
            $('<li>').append($('<strong>').text(m.name), document.createTextNode(' · hatırlatma ' + m.date + (m.step ? ' · ' + m.step : ''))).appendTo($focus);
        });
        if (!o.focus.length && !o.reminders.length) { $focus.append($('<li class="crm-sub">').text('Bekleyen konu yok.')); }

        const target = o.series[o.series.length - 1];
        $('#REVENUE_TARGET').val(target.revenueTarget === null ? '' : target.revenueTarget);
        $('#TEST_TARGET').val(target.testTarget === null ? '' : target.testTarget);
        $('#VISIT_TARGET').val(r.visitTarget === null ? '' : r.visitTarget);
        $('#targetPanel').prop('hidden', !o.isManager || r.key.indexOf('u:') !== 0).data('month', o.month);
    },

    saveTarget: function () {
        const $t = $.DLNFrame;
        $t.post('setTarget', {
            REP_KEY: $t.data.repKey, MONTH: $('#targetPanel').data('month'), REVENUE_TARGET: $('#REVENUE_TARGET').val(),
            TEST_TARGET: $('#TEST_TARGET').val(), VISIT_TARGET: $('#VISIT_TARGET').val()
        }, function (result) {
            $t.info(result['resMsg']);
            $t.load();
        });
    },

    filterData: function () {
        return { MONTH: $('#F_MONTH').val() || '', Q: $.trim($('#SEARCH').val()), CLASS: $('#F_CLASS').val() || '' };
    },

    initGridList: function () {
        const $t = $.DLNFrame;
        const esc = function (v) { return $('<span>').text(v === null || v === undefined ? '' : v).html(); };
        const money = function (v) { return v === null || v === undefined || v === '' ? '' : esc(Number(v).toLocaleString('tr-TR')); };
        const badge = function (v, o, row) { return '<span class="crm-badge h-' + esc(row['class']) + '">' + esc(v) + '</span>'; };
        $t.data.gridReady = true;
        $('#jqGrid').jqg({
            url: proxyPath + modulePath + 'getGridList',
            datatype: 'json',
            postData: $t.filterData(),
            sortname: 'potential',
            sortorder: 'desc',
            colModel: [
                { label: 'ID', name: 'customerId', key: true, hidden: true },
                { label: 'Firma No', name: 'code', width: 75, sortable: false, formatter: esc },
                { label: 'Müşteri', name: 'name', width: 260, formatter: esc },
                { label: 'Sınıf', name: 'className', width: 110, formatter: badge },
                { label: 'Puan', name: 'score', width: 60, align: 'right', formatter: esc },
                { label: 'Potansiyel tetkik', name: 'potential', width: 115, align: 'right', formatter: esc },
                { label: 'Ay tetkik', name: 'last', width: 80, align: 'right', formatter: esc },
                { label: 'Ortalama', name: 'average', width: 80, align: 'right', formatter: esc },
                { label: 'Değişim %', name: 'change', width: 80, align: 'right', formatter: esc },
                { label: 'Ay ciro', name: 'revenue', width: 100, align: 'right', formatter: money },
                { label: '12 ay ciro', name: 'yearRevenue', width: 110, align: 'right', formatter: money },
                { label: 'Temsilci', name: 'rep', width: 140, formatter: esc },
                { label: 'Son görüşme', name: 'lastVisit', width: 100, sortable: false, formatter: esc }
            ],
            pager: '#jqGridPager',
            fluidHeight: false,
            height: 'auto',
            autowidth: true,
            shrinkToFit: false,
            fluidWidth: false,
            rowNum: 25,
            rowList: [25, 50, 100],
            loadComplete: function (data) {
                if (data && data['resCode'] !== undefined && Number(data['resCode']) !== 0) { $t.error(data['resMsg'] || 'Liste alınamadı.'); }
            },
            loadError: function () { $t.error('Sunucuya ulaşılamadı. Sayfayı yenileyin.'); }
        });
    },

    reloadGrid: function () {
        if (!$.DLNFrame.data.gridReady) { return; }
        $('#jqGrid').jqGrid('setGridParam', { postData: $.DLNFrame.filterData(), page: 1 }).trigger('reloadGrid');
    },

    post: function (query, data, done) {
        const $t = $.DLNFrame;
        $.ajaxq('frame', {
            url: proxyPath + modulePath + query,
            type: 'POST',
            dataType: 'json',
            data: data,
            success: function (result) {
                if (result && Number(result['resCode']) === 0) { done(result); }
                else { $t.error((result && result['resMsg']) || 'İşlem yapılamadı.'); }
            },
            error: function () { $t.error('Sunucuya ulaşılamadı.'); }
        });
    },

    exportList: function () {
        $.DLNFrame.post('getExcelList', $.DLNFrame.filterData(), function (result) {
            window.location.href = result['resObject']['url'];   // ek olarak gelir; sayfa değişmez
        });
    },

    error: function (text) {
        $.fn.ntyi({ type: 'error', layout: 'topRight', text: text });
    },

    info: function (text) {
        $.fn.ntyi({ type: 'information', layout: 'topRight', text: text });
    }
};
