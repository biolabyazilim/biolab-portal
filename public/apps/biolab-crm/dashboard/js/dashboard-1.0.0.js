/** Bio CRM — Pano: tek istekle (getDashboard) gelen özet. */
const modulePath = 'app=../../../apps/biolab-crm/dashboard/php/dashboard-1.0.0@';

$(document).ready(function () {
    $.DLNFrame.init();
    const files = ['general.json', 'crm_dashboard/dashboard-1.0.0.json'];
    if (workInFrame) {
        $.DLN.LangManager.loadLanguageResource(files);
    } else {
        $.DLN.loginManager.checkLoginTimer($.DLN.loginManager, function () {
            $.DLN.LangManager.loadLanguageResource(files);
        });
    }
});

$.DLNFrame = {
    data: { chart: null },

    init: function () {
        const body = $('body');
        body.off('langLoaded.lang');
        body.on('langLoaded.lang', function () {
            $.DLN.LangManager.setLanguageTemplate($(document));
            $.DLNFrame.load();
        });
    },

    load: function () {
        const $t = $.DLNFrame;
        const fail = function (text) { $.fn.ntyi({ type: 'error', layout: 'topRight', text: text }); };
        $.ajaxq('frame', {
            url: proxyPath + modulePath + 'getDashboard',
            type: 'POST',
            dataType: 'json',
            success: function (result) {
                if (result && Number(result['resCode']) === 0) { $t.render(result['resObject']); }
                else { fail((result && result['resMsg']) || 'Pano alınamadı.'); }
            },
            error: function () { fail('Sunucuya ulaşılamadı.'); }
        });
    },

    num: function (v) {
        return v === null || v === undefined ? '–' : Number(v).toLocaleString('tr-TR', { maximumFractionDigits: 0 });
    },

    ratio: function (value, target) {
        const $t = $.DLNFrame;
        return $t.num(value) + (target ? ' / ' + $t.num(target) : '');
    },

    signed: function (v) { return v === null || v === undefined ? '' : (v > 0 ? '+' : '') + v + '%'; },

    // Liste satırı: kalın ad + açıklama; boşsa tek satırlık bilgi
    list: function (selector, items, empty, format) {
        const $list = $(selector).empty();
        items.forEach(function (x) {
            const f = format(x);
            $('<li>').append($('<strong>').text(f[0]), document.createTextNode(f[1] ? ' · ' + f[1] : '')).appendTo($list);
        });
        if (!items.length) { $list.append($('<li class="crm-sub">').text(empty)); }
    },

    render: function (o) {
        const $t = $.DLNFrame;
        const c = o.cards;
        $('#sRevenue').text($t.ratio(c.revenue, c.revenueTarget));
        $('#sRevenueSub').text(o.dataMonth + ' cirosu' + (c.revenueChange === null ? '' : ' · önceki aya göre ' + $t.signed(c.revenueChange)));
        $('#sAgreements').text($t.num(c.agreements));
        $('#sAgreementsSub').text('Aktif anlaşma' + (c.lost ? ' · ' + c.lost + ' kaybedilen' : ''));
        $('#sVisits').text($t.ratio(c.visits, c.visitTarget));
        $('#sRisk').text($t.num(c.risk));
        $('#sRemindersSub').text('Riskli müşteri' + (c.reminders ? ' · ' + c.reminders + ' günü gelen hatırlatma' : ''));

        const $w = $('#warnings').empty().prop('hidden', !o.warnings.length);
        o.warnings.forEach(function (x) { $('<div>').append('<i class="fas fa-exclamation-circle"></i> ', document.createTextNode(x)).appendTo($w); });

        $t.list('#risk', o.risk, 'Düşen ya da uyuyan müşteri yok.', function (x) {
            return [x.name, x.state + (x.change === null ? '' : ' ' + $t.signed(x.change)) + ' · '
                + (x.days === null ? 'hiç görüşülmedi' : x.days + ' gündür görüşülmedi') + (x.rep ? ' · ' + x.rep : ' · temsilci yok')];
        });
        $t.list('#appointments', o.appointments, 'Bugün için planlanmış ziyaret yok.', function (x) {
            return [x.time + ' ' + x.name, [x.contact, x.rep].filter(Boolean).join(' · ')];
        });
        const $reps = $('#repRows').empty();
        o.reps.forEach(function (r) {
            $('<tr>').append([r.name, $t.ratio(r.visits, r.visitTarget), $t.ratio(r.revenue, r.revenueTarget), $t.num(r.score)]
                .map(function (v, i) { return $('<td>').toggleClass('text-right', i > 0).text(v); })).appendTo($reps);
        });

        const useRevenue = o.series.some(function (x) { return x.revenue !== null || x.prevRevenue !== null; });
        const hasData = o.series.some(function (x) { return x.tests !== null || x.prevTests !== null; });
        $('#chartTitle').text(useRevenue ? 'Aylık ciro: son 12 ay ve bir önceki yıl' : 'Aylık tetkik: son 12 ay ve bir önceki yıl');
        $('#chartEmpty').prop('hidden', hasData);
        $('.crm-chart').prop('hidden', !hasData);
        if ($t.data.chart) { $t.data.chart.destroy(); }
        if (!hasData) { return; }
        $t.data.chart = new Chart(document.getElementById('chart'), {
            type: 'bar',
            data: {
                labels: o.series.map(function (x) { return x.month; }),
                datasets: [
                    { label: 'Bir önceki yıl', data: o.series.map(function (x) { return useRevenue ? x.prevRevenue : x.prevTests; }), backgroundColor: '#c9d6e5' },
                    { label: 'Son 12 ay', data: o.series.map(function (x) { return useRevenue ? x.revenue : x.tests; }), backgroundColor: '#1f4e79' }
                ]
            },
            options: { maintainAspectRatio: false, scales: { yAxes: [{ ticks: { beginAtZero: true } }] } }
        });
    }
};
