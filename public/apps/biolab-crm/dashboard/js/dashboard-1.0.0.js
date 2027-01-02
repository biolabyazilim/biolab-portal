/** Bio CRM — Pano: tek istekle (getDashboard) gelen özet. Kartlar ve düğmeler ilgili menüyü açar. */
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
    data: { chart: null, weekChart: null, radar: [], radarMin: 0, radarPage: 0 },

    init: function () {
        const $t = $.DLNFrame;
        const body = $('body');
        body.off('langLoaded.lang');
        body.on('langLoaded.lang', function () {
            $.DLN.LangManager.setLanguageTemplate($(document));
            $t.load();
        });
        body.on('click', '[data-page]', function () { $t.go($(this).data('page')); });
        $('#btnRefresh').on('click', function () { $t.load(); });
        body.on('click', '#radarChips .btn', function () { $t.data.radarMin = $(this).data('days'); $t.data.radarPage = 0; $t.radar(); });
        $('#radarRep, #radarCity, #radarAgreement').on('change', function () { $t.data.radarPage = 0; $t.radar(); });
        $('#radarSearch').on('input', function () { $t.data.radarPage = 0; $t.radar(); });
        $('#radarPrev').on('click', function () { $t.data.radarPage--; $t.radar(); });
        $('#radarNext').on('click', function () { $t.data.radarPage++; $t.radar(); });
        // Takvim açılınca bu müşteri seçili yeni plan penceresi gelir
        body.on('click', '[data-plan]', function () {
            const x = $t.data.radar[$(this).data('plan')];
            sessionStorage.setItem('crmPlanCustomer', JSON.stringify({ id: x.id, name: x.name }));
            $t.go('plan');
        });
    },

    // Kabuktaki menü de açılan ekranı işaretlesin; pano tek başına açıldıysa sayfaya gidilir
    go: function (page) {
        const url = page + '/' + page + '-1.0.0.html';
        if (window.parent !== window && window.parent.hbOpenPage) { window.parent.hbOpenPage('./' + url); }
        else { window.location.href = '../' + url; }
    },

    load: function () {
        const $t = $.DLNFrame;
        const fail = function (text) { $.fn.ntyi({ type: 'error', layout: 'topRight', text: text }); };
        $.ajaxq('frame', {
            url: proxyPath + modulePath + 'getDashboard',
            type: 'POST',
            dataType: 'json',
            success: function (result) {
                if (result && Number(result['resCode']) === 0 && result['resObject']) { $t.render(result['resObject']); }
                else { fail((result && result['resMsg']) || 'Pano alınamadı.'); }
            },
            error: function () { fail('Sunucuya ulaşılamadı.'); }
        });
    },

    num: function (v) {
        return v === null || v === undefined ? '–' : Number(v).toLocaleString('tr-TR', { maximumFractionDigits: 0 });
    },

    signed: function (v) { return v === null || v === undefined ? '' : (v > 0 ? '+' : '') + v + '%'; },

    // Sayaç 0'dan değerine doğru artarak görünür
    count: function (selector, value) {
        const $el = $(selector);
        if (value === null || value === undefined || window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
            $el.text($.DLNFrame.num(value));
            return;
        }
        $({ n: 0 }).animate({ n: Number(value) }, {
            duration: 700,
            step: function () { $el.text($.DLNFrame.num(this.n)); },
            complete: function () { $el.text($.DLNFrame.num(value)); }
        });
    },

    bar: function (selector, value, target) {
        const $bar = $(selector).prop('hidden', !target);
        if (target) { setTimeout(function () { $bar.find('i').css('width', Math.min(100, Math.round((value || 0) / target * 100)) + '%'); }, 50); }
    },

    empty: function (selector, icon, text) {
        $(selector).append($('<div class="db-empty">').append($('<i class="fas">').addClass(icon), document.createTextNode(text)));
    },

    row: function (lead, title, sub, $end) {
        return $('<div class="db-row">').append(lead, $('<div class="db-main">').append($('<strong>').text(title), $('<span class="crm-sub">').text(sub)), $end);
    },

    initials: function (name) {
        return String(name || '?').split(/\s+/).filter(Boolean).map(function (w) { return w.charAt(0); }).filter(function (c, i, all) {
            return i === 0 || i === all.length - 1;
        }).join('').toLocaleUpperCase('tr-TR');
    },

    render: function (o) {
        const $t = $.DLNFrame;
        const c = o.cards;
        const hour = new Date().getHours();
        $('#hello').text((hour < 12 ? 'Günaydın' : hour < 18 ? 'İyi günler' : 'İyi akşamlar') + (o.userName ? ', ' + o.userName : ''));
        $('#today').text(new Date().toLocaleDateString('tr-TR', { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' }));

        $t.count('#sVisits', c.visits);
        $('#sVisitsSub').text('Bu ay ziyaret' + (c.visitTarget ? ' · hedef ' + $t.num(c.visitTarget) : ' · hedef girilmemiş'));
        $t.bar('#sVisitsBar', c.visits, c.visitTarget);
        $t.count('#sAgreements', c.agreements);
        $('#sAgreementsSub').text('Aktif anlaşma' + (c.lost ? ' · ' + c.lost + ' kaybedilen' : ''));
        $t.count('#sPatients', c.patients);
        $('#sPatientsSub').text(o.dataMonth + ' hasta sayısı' + (c.patientChange === null ? '' : ' · önceki aya göre ' + $t.signed(c.patientChange))
            + (c.patientTarget ? ' · hedef ' + $t.num(c.patientTarget) : ''));
        $t.bar('#sPatientsBar', c.patients, c.patientTarget);
        $t.count('#sRisk', c.risk);
        $('#sRiskSub').text('Riskli müşteri' + (c.reminders ? ' · ' + c.reminders + ' günü gelen hatırlatma' : ''));
        $('#kRisk').toggleClass('is-warn', c.risk > 0);

        const $w = $('#warnings').empty().prop('hidden', !o.warnings.length);
        o.warnings.forEach(function (x) { $('<div>').append('<i class="fas fa-exclamation-circle"></i> ', document.createTextNode(x)).appendTo($w); });

        // Konular: tek renk, uzunluk büyüklüğü gösterir
        const $subjects = $('#subjects').empty();
        const max = Math.max.apply(null, [1].concat(o.subjects.map(function (x) { return x.count; })));
        o.subjects.forEach(function (x) {
            $('<div class="mb-3">').append(
                $('<div class="d-flex justify-content-between small">').append($('<span>').text(x.name), $('<strong>').text(x.count)),
                $('<div class="db-bar">').append($('<i>').css('width', Math.round(x.count / max * 100) + '%'))).appendTo($subjects);
        });
        if (!o.subjects.length) { $t.empty('#subjects', 'fa-comments', 'Bu ay görüşme kaydı yok.'); }

        const $reps = $('#repRows').empty();
        o.reps.forEach(function (r) {
            const sub = $t.num(r.visits) + ' ziyaret' + (r.visitTarget ? ' / ' + $t.num(r.visitTarget) : '')
                + (r.patients === null ? '' : ' · ' + $t.num(r.patients) + (r.patientTarget ? ' / ' + $t.num(r.patientTarget) : '') + ' hasta');
            const score = r.score === null ? 0 : Math.round(r.score);
            const $score = $('<div class="db-score" title="Puan">').css('background', 'conic-gradient(#1f4e79 ' + score * 3.6 + 'deg, #e9eef5 0)')
                .append($('<em>').text(r.score === null ? '–' : score));
            $reps.append($t.row($('<div class="db-avatar">').text($t.initials(r.name)), r.name, sub, $score));
        });
        if (!o.reps.length) { $t.empty('#repRows', 'fa-users', 'Satış temsilcisi tanımlı değil.'); }

        const $appointments = $('#appointments').empty();
        o.appointments.forEach(function (x) {
            $appointments.append($t.row($('<div class="db-avatar">').text(x.time), x.name, [x.contact, x.rep].filter(Boolean).join(' · ')));
        });
        if (!o.appointments.length) { $t.empty('#appointments', 'fa-calendar-check', 'Bugün için planlanmış ziyaret yok.'); }

        $t.data.radar = o.radar;
        $t.data.radarMin = o.radarDays;
        $t.data.radarPage = 0;
        $t.radarOptions('#radarRep', 'rep', 'Tüm temsilciler', 'Temsilcisi yok');
        $t.radarOptions('#radarCity', 'city', 'Tüm şehirler', 'Şehir yok');
        $t.data.radarSteps = [o.radarDays, 90, 180].filter(function (d, i, all) { return all.indexOf(d) === i; });
        $('#radarNever').text(o.neverVisited ? 'Ayrıca ' + $t.num(o.neverVisited) + ' müşteriyle hiç görüşme kaydı yok.' : '');
        $t.radar();

        $('#riskPanel').prop('hidden', !o.risk.length);
        const $risk = $('#risk').empty();
        o.risk.forEach(function (x) {
            const sub = (x.days === null ? 'hiç görüşülmedi' : x.days + ' gündür görüşülmedi') + (x.rep ? ' · ' + x.rep : ' · temsilci yok');
            $risk.append($t.row($('<div class="db-avatar">').text($t.initials(x.name)), x.name, sub,
                $('<span class="db-tag">').text(x.state + (x.change === null ? '' : ' ' + $t.signed(x.change)))));
        });

        $t.weekChart(o.weeks);
        $t.salesChart(o.series);
    },

    // Seçenekler radardaki kayıtlardan üretilir; boş değer "-" ile süzülür
    radarOptions: function (selector, field, all, none) {
        const $select = $(selector).empty().append(new Option(all, ''));
        const values = {};
        $.DLNFrame.data.radar.forEach(function (x) { values[x[field] || '-'] = true; });
        Object.keys(values).sort(function (a, b) { return a.localeCompare(b, 'tr'); })
            .forEach(function (v) { $select.append(new Option(v === '-' ? none : v, v)); });
    },

    radar: function () {
        const $t = $.DLNFrame;
        const d = $t.data;
        const q = $.trim($('#radarSearch').val()).toLocaleLowerCase('tr-TR');
        const rep = $('#radarRep').val();
        const city = $('#radarCity').val();
        const agreement = $('#radarAgreement').prop('checked');
        // Gün düğmelerindeki sayılar öteki süzgeçlere uyar
        const filtered = d.radar.map(function (x, i) { return { x: x, i: i }; }).filter(function (r) {
            return (!q || r.x.name.toLocaleLowerCase('tr-TR').indexOf(q) >= 0) && (!rep || (r.x.rep || '-') === rep)
                && (!city || (r.x.city || '-') === city) && (!agreement || r.x.agreement);
        });
        const $chips = $('#radarChips').empty();
        d.radarSteps.forEach(function (days) {
            const n = filtered.filter(function (r) { return r.x.days >= days; }).length;
            $('<button type="button" class="btn">').toggleClass('active', days === d.radarMin).attr({ 'data-days': days, 'aria-pressed': days === d.radarMin })
                .text(days + '+ gün · ' + n).appendTo($chips);
        });

        const rows = filtered.filter(function (r) { return r.x.days >= d.radarMin; });
        const size = window.matchMedia('(max-width: 575px)').matches ? 5 : 12;
        const pages = Math.max(1, Math.ceil(rows.length / size));
        d.radarPage = Math.min(Math.max(0, d.radarPage), pages - 1);
        const $list = $('#radar').empty();
        rows.slice(d.radarPage * size, (d.radarPage + 1) * size).forEach(function (r) {
            const x = r.x;
            const sub = [x.city, x.rep || 'temsilci yok', x.agreement ? 'anlaşmalı' : null].filter(Boolean).join(' · ');
            const $row = $t.row($('<div class="db-days">').append(document.createTextNode(x.days), $('<small>').text('gün')), x.name, sub,
                $('<button type="button" class="btn btn-outline-primary btn-sm" title="Planla"><i class="fas fa-calendar-plus"></i></button>')
                    .attr({ 'data-plan': r.i, 'aria-label': x.name + ' için planla' }));
            $row.attr('title', x.name + ' · son görüşme ' + x.last).appendTo($list);
        });
        if (!rows.length) { $t.empty('#radar', 'fa-check-circle', 'Süzgece uyan müşteri yok.'); }
        $('#radarPage').text((d.radarPage + 1) + ' / ' + pages);
        $('#radarPrev').prop('disabled', d.radarPage === 0);
        $('#radarNext').prop('disabled', d.radarPage >= pages - 1);
    },

    options: function (legend) {
        return {
            maintainAspectRatio: false,
            legend: { display: legend },
            tooltips: { mode: 'index', intersect: false },
            scales: {
                xAxes: [{ gridLines: { display: false }, maxBarThickness: 28 }],
                yAxes: [{ ticks: { beginAtZero: true, precision: 0 }, gridLines: { color: '#eef1f5', drawBorder: false } }]
            }
        };
    },

    weekChart: function (weeks) {
        const $t = $.DLNFrame;
        if ($t.data.weekChart) { $t.data.weekChart.destroy(); }
        $t.data.weekChart = new Chart(document.getElementById('weekChart'), {
            type: 'bar',
            data: {
                labels: weeks.map(function (x) { return x.label; }),
                datasets: [{ label: 'Ziyaret', data: weeks.map(function (x) { return x.count; }), backgroundColor: '#1f4e79', hoverBackgroundColor: '#2b7a9e' }]
            },
            options: $t.options(false)
        });
    },

    // Hacim yüklenmediyse grafik hiç gösterilmez; nedeni uyarılarda yazar
    salesChart: function (series) {
        const $t = $.DLNFrame;
        const hasData = series.some(function (x) { return x.patients !== null || x.prevPatients !== null; });
        $('#salesPanel').prop('hidden', !hasData);
        $('#chartTitle').text('Aylık hasta: son 12 ay ve bir önceki yıl');
        if ($t.data.chart) { $t.data.chart.destroy(); $t.data.chart = null; }
        if (!hasData) { return; }
        $t.data.chart = new Chart(document.getElementById('chart'), {
            type: 'bar',
            data: {
                labels: series.map(function (x) { return x.month; }),
                datasets: [
                    { label: 'Bir önceki yıl', data: series.map(function (x) { return x.prevPatients; }), backgroundColor: '#c9d6e5' },
                    { label: 'Son 12 ay', data: series.map(function (x) { return x.patients; }), backgroundColor: '#1f4e79' }
                ]
            },
            options: $t.options(true)
        });
    }
};
