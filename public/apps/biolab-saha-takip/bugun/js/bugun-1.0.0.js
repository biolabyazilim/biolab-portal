/**
 * Saha Takip — "Bugün" özet ekranı (yalnız okur)
 *
 * Yöneticinin ilk açtığı ekran: günün sayıları, personel × saat akışı (plan saati, durum, gecikme, mesai bandı,
 * "şimdi" çizgisi), haftanın günleri ve dikkat listesi. Gün oklarla / takvimle değişir; bugün açıkken dakikada bir yenilenir.
 * Kişiye ya da göreve tıklayınca canlı harita o personele odaklanır; talepler ve ziyaret planı kendi ekranlarında açılır.
 * Sunucu: php/bugun-1.0.0.php · core/Sht/DayOverview
 */
const modulePath = 'app=../../../apps/biolab-saha-takip/bugun/php/bugun-1.0.0@';
const langFiles = ['general.json', 'sht_bugun/bugun-1.0.0.json'];

$(document).ready(function () {
    $.DLNFrame.init();
    if (workInFrame) {
        $.DLN.LangManager.loadLanguageResource(langFiles);
    } else {
        $.DLN.loginManager.checkLoginTimer($.DLN.loginManager, function () {
            $.DLN.LangManager.loadLanguageResource(langFiles);
        });
    }
});

$.DLNFrame = {
    data: { lang: {}, date: null, res: null, filter: 'all', loading: false, timer: null },
    MAP: './harita/harita-1.0.0.html',
    AVA: ['#1F4E79', '#3C8DC5', '#0F766E', '#7C3AED', '#B45309', '#BE185D', '#4338CA', '#15803D', '#9333EA', '#0369A1'],

    init: function () {
        const $t = $.DLNFrame;
        $('body').off('langLoaded.lang').on('langLoaded.lang', function () {
            $t.data.lang = getLangDatas() || {};
            $.DLN.LangManager.setLanguageTemplate($(document));
            $t.skeleton();
            $t.load();
        });
        $('#btnPrev').on('click', function () { $t.shift(-1); });
        $('#btnNext').on('click', function () { $t.shift(1); });
        $('#btnToday').on('click', function () { $t.data.date = null; $t.load(); });
        $('#btnRefresh').on('click', function () { $t.load(); });
        $('#pickDate').on('change', function () { if (this.value) { $t.data.date = this.value; $t.load(); } });
        $('#search').on('input', function () { $t.renderFlow(); });
        $('#filters').on('click', '.db-chip', function () { $t.data.filter = $(this).data('f'); $t.renderFlow(); });
        $('#week').on('click', '.db-day', function () { $t.data.date = $(this).data('d'); $t.load(); });
        $('#kpis').on('click', '.db-kpi[data-f]', function () { $t.data.filter = $(this).data('f'); $t.renderFlow(); $('.db-flow')[0].scrollIntoView({ behavior: 'smooth', block: 'start' }); });
        $('#timeline').on('click', '[data-pid]', function () { $t.openMap($(this).data('pid')); });
        $('#attn').on('click', 'li[data-open]', function () { $t.open($(this).data('open')); });
        $('#attn').on('click', 'li[data-pid]', function () { $t.openMap($(this).data('pid')); });
        $('#offsList').on('click', '.db-offs-top', function () { const $a = $(this).siblings('.db-offs-act'); $a.prop('hidden', !$a.prop('hidden')); });
        $('#offsList').on('click', '[data-dec]', function () { $t.decideOffsite($(this).closest('li'), $(this).data('dec')); });
        $('#unplList').on('click', '.db-offs-top', function () { const $a = $(this).siblings('.db-offs-act'); $a.prop('hidden', !$a.prop('hidden')); });
        $('#unplList').on('click', '[data-dec]', function () { $t.decideUnplanned($(this).closest('li'), $(this).data('dec')); });
        $('#unplList').on('click', '.db-offs-map', function () { $t.openMap($(this).closest('li').data('pid')); });
        $('#offsList').on('click', '.db-offs-map', function () { $t.openMap($(this).closest('li').data('pid')); });
        $('.db-link[data-open]').on('click', function (e) { e.preventDefault(); $t.open($(this).data('open')); });
        $('#timeline').on('mouseenter', '.db-blk', function () { $t.showTip(this); })
                      .on('mousemove', '.db-blk', function (e) { $t.moveTip(e); })
                      .on('mouseleave', '.db-blk', function () { $('#tip').prop('hidden', true); });
        $(document).on('keydown', function (e) {
            if ($(e.target).is('input')) { return; }
            if (e.key === 'ArrowLeft') { $t.shift(-1); } else if (e.key === 'ArrowRight') { $t.shift(1); }
        });
        // Bugün açıkken dakikada bir (sekme görünürken)
        $t.data.timer = setInterval(function () {
            const r = $t.data.res;
            if (!document.hidden && r && r.date === r.today && !$t.data.loading) { $t.load(true); }
        }, 60000);
    },

    /* ---------- Yardımcılar ---------- */
    esc: function (s) { return $('<div>').text(s == null ? '' : String(s)).html(); },
    tr: function (key) {
        let s = $.DLNFrame.data.lang[key] || key;
        for (let i = 1; i < arguments.length; i++) { s = s.replace('%s', arguments[i]); }
        return s;
    },
    list: function (key) { return String($.DLNFrame.data.lang[key] || '').split(','); },
    two: function (n) { return String(n).padStart(2, '0'); },
    d: function (iso) { const p = iso.split('-'); return new Date(+p[0], +p[1] - 1, +p[2]); },
    ymd: function (d) { const t = $.DLNFrame.two; return d.getFullYear() + '-' + t(d.getMonth() + 1) + '-' + t(d.getDate()); },
    /** "2026-11-25T08:30:00" → dakika (gün başından) */
    min: function (iso) { if (!iso) { return null; } return (+iso.substr(11, 2)) * 60 + (+iso.substr(14, 2)); },
    hm: function (iso) { return iso ? iso.substr(11, 5) : ''; },
    isoWeek: function (d) {
        const x = new Date(Date.UTC(d.getFullYear(), d.getMonth(), d.getDate()));
        x.setUTCDate(x.getUTCDate() + 4 - (x.getUTCDay() || 7));
        return Math.ceil((((x - Date.UTC(x.getUTCFullYear(), 0, 1)) / 86400000) + 1) / 7);
    },
    initials: function (name) {
        const p = String(name || '?').trim().split(/\s+/);
        return ((p[0] || '?')[0] + (p.length > 1 ? p[p.length - 1][0] : '')).toLocaleUpperCase('tr-TR');
    },
    fold: function (s) {
        return String(s || '').toLocaleUpperCase('tr-TR')
            .replace(/İ/g, 'I').replace(/Ş/g, 'S').replace(/Ğ/g, 'G').replace(/Ü/g, 'U').replace(/Ö/g, 'O').replace(/Ç/g, 'C');
    },
    open: function (url) {
        const p = window.parent;
        if (p && p !== window && typeof p.hbOpenPage === 'function' && (typeof p.hbMenuHas !== 'function' || p.hbMenuHas(url.split('?')[0]))) {
            p.hbOpenPage(url);
        }
    },
    openMap: function (pid) {
        pid = parseInt(pid, 10);
        this.open(pid > 0 ? this.MAP + '?focus=' + pid : this.MAP);
    },
    shift: function (n) {
        const r = this.data.res;
        const base = this.d(this.data.date || (r && r.date) || this.ymd(new Date()));
        base.setDate(base.getDate() + n);
        this.data.date = this.ymd(base);
        this.load();
    },

    /* ---------- Sunucu ---------- */
    load: function (silent) {
        const $t = $.DLNFrame;
        $t.data.loading = true;
        $('#btnRefresh').addClass('is-spin');
        $.ajaxq('frame', {
            url: proxyPath + modulePath + 'getDay',
            type: 'POST',
            dataType: 'json',
            data: { DATE: $t.data.date || '' },
            success: function (result) {
                if (result != null && result['resCode'] === 0) {
                    $t.data.res = result['resObject'];
                    $t.data.date = $t.data.res.date;
                    $t.render();
                } else if (!silent) {
                    $.SHT.error(($t.data.lang['INF_ERROR'] || 'Hata') + ': #' + (result && result['resCode']) + ' : ' + (result && result['resMsg']));
                }
            },
            complete: function () { $t.data.loading = false; $('#btnRefresh').removeClass('is-spin'); },
            error: function (xhr) { $t.data.loading = false; $('#btnRefresh').removeClass('is-spin'); if (!silent) { $.SHT.error(xhr); } }
        });
    },

    skeleton: function () {
        let k = '';
        for (let i = 0; i < 5; i++) { k += '<div class="db-kpi"><div class="db-skel" style="height:14px;width:60%"></div><div class="db-skel" style="height:30px;width:40%;margin-top:12px"></div><div class="db-skel" style="height:5px;margin-top:12px"></div></div>'; }
        $('#kpis').html(k);
        let r = '';
        for (let i = 0; i < 6; i++) { r += '<div class="db-skel" style="height:34px;margin:10px 0"></div>'; }
        $('#timeline').html(r);
    },

    /* ---------- Çizim ---------- */
    render: function () {
        this.renderOffsite();
        this.renderUnplanned();
        this.renderHero();
        this.renderKpis();
        this.renderFlow();
        this.renderWeek();
        this.renderAttn();
    },

    mode: function () {
        const r = this.data.res;
        return r.date === r.today ? 'today' : (r.date < r.today ? 'past' : 'future');
    },

    renderHero: function () {
        const $t = this, r = $t.data.res, d = $t.d(r.date);
        const months = $t.list('MONTHS'), daysLong = $t.list('DAYS_LONG');
        $('#heroMon').text((months[d.getMonth()] || '').substr(0, 3));
        $('#heroDay').text(d.getDate());
        $('#heroTitle').text(daysLong[d.getDay()] + ', ' + d.getDate() + ' ' + months[d.getMonth()] + ' ' + d.getFullYear());
        $('#heroWeek').text($t.tr('WEEK_NO', $t.isoWeek(d)));
        $('#heroRefresh').text($t.tr('LAST_REFRESH', $t.hm(r.now)));
        $('#pickDate').val(r.date);
        $('#btnToday').toggleClass('is-on', r.date === r.today);
    },

    renderKpis: function () {
        const $t = this, r = $t.data.res, k = r.kpi, m = $t.mode();
        const pct = k.planned ? Math.round(k.done * 100 / k.planned) : 0;
        const lateKey = m === 'past' ? 'K_MISSED' : 'K_LATE';
        const card = function (cls, icon, label, val, hint, bar, barColor, filter) {
            return '<div class="db-kpi ' + cls + (filter ? ' is-click' : '') + '"' + (filter ? ' data-f="' + filter + '"' : '') + '>'
                + '<div class="db-kpi-top"><span class="db-kpi-label">' + $t.esc(label) + '</span><span class="db-kpi-ic"><i class="' + icon + '"></i></span></div>'
                + '<div class="db-kpi-val">' + val + '</div>'
                + '<div class="db-kpi-hint">' + $t.esc(hint) + '</div>'
                + (bar != null ? '<div class="db-kpi-bar"><span style="width:' + bar + '%;background:' + barColor + '"></span></div>' : '')
                + '</div>';
        };
        const shiftPct = k.staff ? Math.min(100, Math.round(k.onShift * 100 / k.staff)) : 0;
        $('#kpis').html(
            card('t-plan', 'fas fa-calendar-check', $t.tr('K_PLANNED'), k.planned,
                 k.cancelled ? $t.tr('K_CANCELLED', k.cancelled) : $t.tr('K_OPEN') + ': ' + k.open, null, null, 'all')
            + card('t-done', 'fas fa-check-circle', $t.tr('K_DONE'), k.done + ' <small>/ ' + k.planned + '</small>',
                   $t.tr('K_DONE_PCT', pct), pct, 'var(--db-done)', null)
            + card('t-act', 'fas fa-route', $t.tr('K_ACTIVE'), k.active, $t.tr('K_ACTIVE_HINT'), null, null, m === 'today' ? 'active' : null)
            + card('t-late' + (k.late ? ' has' : ''), 'fas fa-clock', $t.tr(lateKey), k.late,
                   m === 'past' ? $t.tr('K_MISSED_HINT') : $t.tr('K_LATE_HINT', r.lateMin), null, null, k.late ? 'late' : null)
            + card('t-shift', 'fas fa-user-clock', $t.tr('K_SHIFT'), k.onShift + ' <small>/ ' + k.staff + '</small>',
                   $t.tr('K_SHIFT_HINT', k.staff), shiftPct, 'var(--db-way)', m === 'today' ? 'noshift' : null)
        );
    },

    /** Süzgeç ve aramaya uyan personel */
    people: function () {
        const $t = this, r = $t.data.res, f = $t.data.filter, q = $t.fold($('#search').val()).trim();
        return r.people.filter(function (p) {
            if (f === 'late' && !p.late) { return false; }
            if (f === 'active' && !p.tasks.some(function (x) { return x.status === 'ON_THE_WAY' || x.status === 'ON_SITE'; })) { return false; }
            if (f === 'noshift' && (p.shiftStart || p.id === 0 || !p.total)) { return false; }
            if (q) {
                const hay = $t.fold(p.name + ' ' + p.code + ' ' + p.tasks.map(function (x) { return x.customer; }).join(' '));
                if (hay.indexOf(q) < 0) { return false; }
            }
            return true;
        });
    },

    renderFlow: function () {
        const $t = this, r = $t.data.res, m = $t.mode();
        if (!r) { return; }
        // Süzgeç düğmeleri (sayılarıyla)
        const cnt = {
            all: r.people.length,
            late: r.people.filter(function (p) { return p.late > 0; }).length,
            active: r.people.filter(function (p) { return p.tasks.some(function (x) { return x.status === 'ON_THE_WAY' || x.status === 'ON_SITE'; }); }).length,
            noshift: r.people.filter(function (p) { return p.id > 0 && p.total > 0 && !p.shiftStart; }).length
        };
        const chips = [['all', 'F_ALL'], ['late', m === 'past' ? 'K_MISSED' : 'F_LATE']];
        if (m === 'today') { chips.push(['active', 'F_ACTIVE'], ['noshift', 'F_NOSHIFT']); }
        if (!chips.some(function (c) { return c[0] === $t.data.filter; })) { $t.data.filter = 'all'; }
        $('#filters').html(chips.map(function (c) {
            return '<button type="button" class="db-chip c-' + c[0] + (c[0] === $t.data.filter ? ' is-on' : '') + '" data-f="' + c[0] + '">'
                + $t.esc($t.tr(c[1])) + '<b>' + cnt[c[0]] + '</b></button>';
        }).join(''));

        $('#legend').html([['ASSIGNED', 'ST_ASSIGNED'], ['ON_THE_WAY', 'ST_ON_THE_WAY'], ['ON_SITE', 'ST_ON_SITE'], ['DONE', 'ST_DONE'], ['late', 'LATE']]
            .map(function (s) {
                const c = { ASSIGNED: 'var(--db-wait)', ON_THE_WAY: 'var(--db-way)', ON_SITE: 'var(--db-site)', DONE: 'var(--db-done)', late: 'var(--db-late)' }[s[0]];
                return '<span><i style="background:' + c + '"></i>' + $t.esc($t.tr(s[1])) + '</span>';
            }).join(''));

        if (!r.people.length) {
            $('#timeline').html('<div class="db-empty"><i class="far fa-calendar"></i>' + $t.esc($t.tr('EMPTY_DAY')) + '</div>');
            return;
        }

        // Saat aralığı: en az 08–18, görev ve mesaiye göre genişler
        let lo = 8 * 60, hi = 18 * 60;
        r.people.forEach(function (p) {
            [p.shiftStart, p.shiftEnd].forEach(function (x) { const v = $t.min(x); if (v != null) { lo = Math.min(lo, v); hi = Math.max(hi, v); } });
            p.tasks.forEach(function (x) {
                const s = $t.min(x.start), e = $t.min(x.end) || (s + 30);
                lo = Math.min(lo, s); hi = Math.max(hi, e, $t.min(x.doneAt) || 0);
            });
        });
        lo = Math.max(0, Math.floor(lo / 60) * 60);
        hi = Math.min(24 * 60, Math.ceil(hi / 60) * 60);
        const span = hi - lo;
        const pos = function (mm) { return ((Math.max(lo, Math.min(hi, mm)) - lo) * 100 / span); };

        let axis = '<div class="db-tl-axis"><div></div><div class="db-tl-hours">';
        let grid = '';
        for (let h = lo; h <= hi; h += 60) {
            const x = pos(h);
            if (h > lo && h < hi) { axis += '<span style="left:' + x + '%">' + $t.two(h / 60) + ':00</span>'; }
            grid += '<div class="db-grid-line" style="left:' + x + '%"></div>';
        }
        axis += '</div></div>';

        const list = $t.people();
        let rows = '';
        list.forEach(function (p) {
            const color = p.id === 0 ? '#D97706' : ShtColors.of(p.id);   // haritadaki iğne / rota ile aynı renk
            let meta, warn = false;
            if (p.id === 0) { meta = p.total + ' ' + $t.tr('ST_NEW').toLocaleLowerCase('tr-TR'); }
            else if (p.shiftStart) { meta = p.shiftEnd ? $t.tr('SHIFT_RANGE', $t.hm(p.shiftStart), $t.hm(p.shiftEnd)) : $t.tr('SHIFT_FROM', $t.hm(p.shiftStart)); }
            else { meta = m === 'future' ? '' : $t.tr('NO_SHIFT'); warn = m === 'today' && p.total > 0; }
            const prog = p.total ? Math.round(p.done * 100 / p.total) : 0;
            rows += '<div class="db-tl-row">'
                + '<div class="db-who" data-pid="' + p.id + '" title="' + $t.esc($t.tr('OPEN_MAP')) + '">'
                + '<span class="db-ava' + (p.shiftStart && !p.shiftEnd ? ' on' : '') + '" style="background:' + color + '">' + (p.id === 0 ? '<i class="fas fa-inbox"></i>' : '<i class="fas ' + (p.tasks.some(function (x) { return x.status === 'ON_THE_WAY'; }) ? ShtColors.ICON_WAY : ShtColors.roleIcon(p.job)) + '"></i>') + '</span>'
                + '<span class="db-who-txt"><div class="db-who-name">' + $t.esc(p.id === 0 ? $t.tr('UNASSIGNED') : p.name) + '</div>'
                + '<div class="db-who-meta' + (warn ? ' warn' : '') + '">' + p.done + '/' + p.total + (meta ? ' · ' + $t.esc(meta) : '') + '</div>'
                + '<div class="db-who-prog"><span style="width:' + prog + '%"></span></div></span>'
                + '</div><div class="db-track">' + grid;
            if (p.shiftStart) {
                const s = pos($t.min(p.shiftStart));
                const e = p.shiftEnd ? pos($t.min(p.shiftEnd)) : (m === 'today' ? pos($t.min(r.now)) : 100);
                if (e > s) { rows += '<div class="db-shift" style="left:' + s + '%;width:' + (e - s) + '%"></div>'; }
            }
            p.tasks.forEach(function (x, i) {
                const s = $t.min(x.start), e = Math.max($t.min(x.end) || (s + 30), s + 10);
                const left = pos(s), w = Math.max(pos(e) - left, 1.2);
                rows += '<div class="db-blk s-' + x.status + (x.late ? ' is-late' : '') + (x.offsite === 'PENDING' ? ' is-offsite' : '') + '" data-pid="' + p.id + '" data-i="' + i + '"'
                    + ' style="left:calc(' + left + '% + 1px);width:calc(' + w + '% - 2px)">' + $t.esc(x.customer) + '</div>';
            });
            rows += '</div></div>';
        });
        if (!list.length) { rows = '<div class="db-empty"><i class="fas fa-filter"></i>' + $t.esc($t.tr('EMPTY_FILTER')) + '</div>'; }

        let now = '';
        if (m === 'today') {
            const nm = $t.min(r.now);
            if (nm >= lo && nm <= hi) {
                now = '<div class="db-now" data-t="' + $t.hm(r.now) + '" style="left:calc(var(--db-name-w) + (100% - var(--db-name-w)) * ' + (pos(nm) / 100) + ')"></div>';
            }
        }
        $('#timeline').html(axis + rows + now);
    },

    showTip: function (el) {
        const $t = this, $el = $(el);
        const p = $t.data.res.people.find(function (x) { return x.id === +$el.data('pid'); });
        const x = p && p.tasks[+$el.data('i')];
        if (!x) { return; }
        let h = '<b>' + $t.esc(x.customer) + '</b>';
        if (x.title && x.title !== x.customer) { h += '<div class="muted">' + $t.esc(x.title) + '</div>'; }
        h += '<div>' + $t.esc($t.tr('TIP_PLAN', $t.hm(x.start) + (x.end ? '–' + $t.hm(x.end) : ''))) + '</div>';
        if (x.arrived) { h += '<div>' + $t.esc($t.tr('TIP_ARRIVED', $t.hm(x.arrived))) + '</div>'; }
        if (x.doneAt) { h += '<div>' + $t.esc($t.tr('TIP_DONE', $t.hm(x.doneAt))) + '</div>'; }
        if (x.offsite) {
            h += '<div>' + $t.esc($t.tr('OFFS_' + x.offsite)) + (x.distanceM != null ? ' · ' + $t.esc($t.km(x.distanceM)) : '') + '</div>';
        }
        h += '<span class="pill">' + $t.esc($t.tr('ST_' + x.status)) + (x.late ? ' · ' + $t.esc($t.tr('LATE')) : '') + '</span>';
        $('#tip').html(h).prop('hidden', false);
    },
    moveTip: function (e) {
        const $tip = $('#tip'), w = $tip.outerWidth(), h = $tip.outerHeight();
        let x = e.clientX + 14, y = e.clientY + 14;
        if (x + w > window.innerWidth - 8) { x = e.clientX - w - 14; }
        if (y + h > window.innerHeight - 8) { y = e.clientY - h - 14; }
        $tip.css({ left: x, top: y });
    },

    renderWeek: function () {
        const $t = this, r = $t.data.res, days = $t.list('DAYS');
        const max = Math.max(1, Math.max.apply(null, r.week.map(function (w) { return w.total; })));
        $('#week').html(r.week.map(function (w) {
            const d = $t.d(w.date);
            const tot = Math.round(w.total * 100 / max), done = w.total ? Math.round(w.done * tot / w.total) : 0;
            return '<div class="db-day' + (w.date === r.date ? ' is-sel' : '') + (w.date === r.today ? ' is-today' : '') + (!w.total ? ' is-off' : '') + '"'
                + ' data-d="' + w.date + '" title="' + $t.esc(w.total ? $t.tr('WEEK_VISITS', w.total) + ' · ' + $t.tr('K_DONE') + ' ' + w.done : $t.tr('WEEK_EMPTY')) + '">'
                + '<div class="db-day-w">' + $t.esc(days[d.getDay()]) + '</div>'
                + '<div class="db-day-n">' + d.getDate() + '</div>'
                + '<div class="db-day-bar"><em style="height:' + tot + '%"></em><span style="height:' + done + '%"></span></div>'
                + '<div class="db-day-c">' + (w.total || '–') + '</div>'
                + '</div>';
        }).join(''));
    },

    km: function (m) { return m < 1000 ? m + ' m' : String(Math.round(m / 100) / 10).replace('.', ',') + ' km'; },

    /** Konum dışı "Vardım" onay kartı: kişi · firma · ne kadar uzak · personelin notu; tıklayınca karar alanı açılır */
    renderOffsite: function () {
        const $t = this, list = $t.data.res.offsite || [];
        $('#offsCard').prop('hidden', !list.length);
        $('#offsCount').text(list.length);
        const open = {};
        $('#offsList > li').each(function () { if (!$(this).find('.db-offs-act').prop('hidden')) { open[$(this).data('id')] = true; } });
        $('#offsList').html(list.map(function (o) {
            let when = '';
            if (o.arrivedAt) {
                const d = $t.d(o.arrivedAt.substr(0, 10));
                when = (o.arrivedAt.substr(0, 10) === $t.data.res.today ? '' : d.getDate() + '.' + $t.two(d.getMonth() + 1) + ' ') + $t.hm(o.arrivedAt);
            }
            const why = o.noFirmLocation ? $t.tr('OFFS_NOLOC') : (o.distanceM != null ? $t.tr('OFFS_FAR', $t.km(o.distanceM)) : '');
            return '<li data-id="' + o.taskId + '" data-pid="' + (o.personelId || 0) + '">'
                + '<div class="db-offs-top"><span class="db-attn-ic"><i class="fas fa-map-marked"></i></span><div>'
                + '<div class="db-attn-t">' + $t.esc(o.personel) + ' · ' + $t.esc(o.customer) + '</div>'
                + '<div class="db-attn-s">' + $t.esc(when) + '</div>'
                + (why ? '<span class="db-offs-why">' + $t.esc(why) + '</span>' : '')
                + (o.note ? '<div class="db-offs-note">“' + $t.esc(o.note) + '”</div>' : '')
                + '</div></div>'
                + '<div class="db-offs-act"' + (open[o.taskId] ? '' : ' hidden') + '>'
                + '<textarea maxlength="500" placeholder="' + $t.esc($t.tr('OFFS_PH_NOTE')) + '"></textarea>'
                + (o.hasPosition ? '<label><input type="checkbox" class="db-offs-loc"' + (o.noFirmLocation ? ' checked' : '') + '> '
                    + $t.esc($t.tr(o.noFirmLocation ? 'OFFS_SET_LOC' : 'OFFS_UPDATE_LOC')) + '</label>' : '')
                + '<div class="db-offs-btns">'
                + '<button type="button" class="db-btn ok" data-dec="APPROVE"><i class="fas fa-check"></i> ' + $t.esc($t.tr('OFFS_APPROVE')) + '</button>'
                + '<button type="button" class="db-btn no" data-dec="REJECT"><i class="fas fa-times"></i> ' + $t.esc($t.tr('OFFS_REJECT')) + '</button>'
                + (o.personelId ? '<button type="button" class="db-btn ghost db-offs-map"><i class="fas fa-map-marker-alt"></i> ' + $t.esc($t.tr('OPEN_MAP')) + '</button>' : '')
                + '</div></div></li>';
        }).join(''));
    },

    /** Plan dışı ziyaret onay kartı: kişi · firma · saat · durum · gerekçe; tıklayınca karar alanı */
    renderUnplanned: function () {
        const $t = this, list = $t.data.res.unplanned || [];
        $('#unplCard').prop('hidden', !list.length);
        $('#unplCount').text(list.length);
        const open = {};
        $('#unplList > li').each(function () { if (!$(this).find('.db-offs-act').prop('hidden')) { open[$(this).data('id')] = true; } });
        $('#unplList').html(list.map(function (o) {
            let when = '';
            if (o.start) {
                const d = $t.d(o.start.substr(0, 10));
                when = (o.start.substr(0, 10) === $t.data.res.today ? '' : d.getDate() + '.' + $t.two(d.getMonth() + 1) + ' ')
                    + $t.hm(o.start) + (o.end ? '–' + $t.hm(o.end) : '');
            }
            const st = $t.tr('UNPL_ST_' + o.status) || o.status;
            return '<li data-id="' + o.taskId + '" data-pid="' + (o.personelId || 0) + '">'
                + '<div class="db-offs-top"><span class="db-attn-ic"><i class="fas fa-calendar-plus"></i></span><div>'
                + '<div class="db-attn-t">' + $t.esc(o.personel) + ' · ' + $t.esc(o.customer) + '</div>'
                + '<div class="db-attn-s">' + $t.esc(when + ' · ' + st) + '</div>'
                + (o.ownFirm ? '' : '<span class="db-offs-why">' + $t.esc($t.tr('UNPL_NOT_OWN')) + '</span>')
                + (o.reason ? '<div class="db-offs-note">“' + $t.esc(o.reason) + '”</div>' : '')
                + '</div></div>'
                + '<div class="db-offs-act"' + (open[o.taskId] ? '' : ' hidden') + '>'
                + '<textarea maxlength="500" placeholder="' + $t.esc($t.tr('OFFS_PH_NOTE')) + '"></textarea>'
                + '<div class="db-offs-btns">'
                + '<button type="button" class="db-btn ok" data-dec="APPROVE"><i class="fas fa-check"></i> ' + $t.esc($t.tr('OFFS_APPROVE')) + '</button>'
                + '<button type="button" class="db-btn no" data-dec="REJECT"><i class="fas fa-times"></i> ' + $t.esc($t.tr('OFFS_REJECT')) + '</button>'
                + (o.personelId ? '<button type="button" class="db-btn ghost db-offs-map"><i class="fas fa-map-marker-alt"></i> ' + $t.esc($t.tr('OPEN_MAP')) + '</button>' : '')
                + '</div></div></li>';
        }).join(''));
    },

    decideUnplanned: function ($li, dec) {
        const $t = this;
        const data = { TASK_ID: $li.data('id'), DECISION: dec, NOTE: $li.find('textarea').val() };
        const name = $li.find('.db-attn-t').text();
        $.SHT.confirm(dec === 'APPROVE' ? 'information' : 'warning', $t.tr(dec === 'APPROVE' ? 'UNPL_CONFIRM_OK' : 'UNPL_CONFIRM_NO', name), function () {
            $.SHT.post(modulePath, 'setUnplanned', data, function (r) {
                $.fn.ntyi({ type: 'success', layout: 'topRight', text: r['resMsg'] });
                $t.load(true);
            });
        });
    },

    decideOffsite: function ($li, dec) {
        const $t = this;
        const data = { TASK_ID: $li.data('id'), DECISION: dec, NOTE: $li.find('textarea').val(),
                       UPDATE_LOC: dec === 'APPROVE' && $li.find('.db-offs-loc').is(':checked') ? 'Y' : 'N' };
        const name = $li.find('.db-attn-t').text();
        $.SHT.confirm(dec === 'APPROVE' ? 'information' : 'warning',
            $t.tr(dec === 'APPROVE' ? (data.UPDATE_LOC === 'Y' ? 'OFFS_CONFIRM_OK_LOC' : 'OFFS_CONFIRM_OK') : 'OFFS_CONFIRM_NO', name),
            function () {
                $.SHT.post(modulePath, 'setOffsite', data, function (r) {
                    $.fn.ntyi({ type: 'success', layout: 'topRight', text: r['resMsg'] });
                    $t.load(true);
                });
            });
    },

    renderAttn: function () {
        const $t = this, r = $t.data.res, m = $t.mode(), k = r.kpi;
        const item = function (cls, icon, title, sub, attr) {
            return '<li' + (attr ? ' class="is-click" ' + attr : '') + '><span class="db-attn-ic ' + cls + '"><i class="' + icon + '"></i></span>'
                + '<div><div class="db-attn-t">' + $t.esc(title) + '</div>' + (sub ? '<div class="db-attn-s">' + $t.esc(sub) + '</div>' : '') + '</div></li>';
        };
        let h = '';
        if (r.pending) { h += item('req', 'fas fa-exchange-alt', $t.tr('ATTN_PENDING', r.pending), $t.tr('OPEN_REQUESTS'), 'data-open="./plan_talep/planTalep-1.0.0.html"'); }
        if (r.suggestions) { h += item('sug', 'fas fa-magic', $t.tr('ATTN_SUGGEST', r.suggestions), $t.tr('OPEN_SUGGEST'), 'data-open="./plan_oneri/planOneri-1.0.0.html"'); }
        if (m !== 'future' && k.late) { h += item('late', 'fas fa-clock', m === 'past' ? $t.tr('K_MISSED') + ': ' + k.late : $t.tr('ATTN_LATE', k.late), $t.tr('K_LATE_HINT', r.lateMin), null); }
        if (m === 'today') {
            const ns = r.people.filter(function (p) { return p.id > 0 && p.total > 0 && !p.shiftStart; }).length;
            if (ns) { h += item('noshift', 'fas fa-user-clock', $t.tr('ATTN_NOSHIFT', ns), null, null); }
        }
        r.alerts.forEach(function (a) {
            const icon = { LATE: 'fas fa-clock', NOLOC: 'fas fa-map-marker-alt', REQUEST: 'fas fa-exchange-alt',
                           EARLY: 'fas fa-hourglass-half', AUTOCLOSE: 'fas fa-door-closed', MISSED: 'fas fa-calendar-times' }[a.type] || 'fas fa-bell';
            const attr = a.type === 'REQUEST' ? 'data-open="./plan_talep/planTalep-1.0.0.html"' : (a.personelId ? 'data-pid="' + a.personelId + '"' : null);
            h += item(a.type, icon, a.title, $t.hm(a.at) + (a.body ? ' · ' + a.body : ''), attr);
        });
        if (!h) { h = item('ok', 'fas fa-check', $t.tr('ATTN_EMPTY'), null, null); }
        $('#attn').html(h);
    }
};
