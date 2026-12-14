/**
 * Saha Takip — Ziyaret planı (A5)
 *
 * Üstte: "Excel'den yükle" (planlama Excel'inin ZİYARET PLANI sayfası olduğu gibi taslak olur; aktarım raporu) ya da
 *        başlangıç + hafta → "Taslak üret" (sistem kendisi üretir); planlar (taslak / onaylı / arşiv); seçili planın özeti ve aylara göre dağılım.
 * Altta: personel listesi (aylık ziyaret + yol / mesai, taşan ziyaret) ve seçilen personelin haftalık programı
 *        (gün sütunları, sıra, saat, yol, bayraklar: taşma / kaydırıldı / tatil / sabit gün).
 * Sunucu: php/planZiyaret-1.0.0.php · core/Sht/PlanBuilder, PlanService · docs/planlama.md §3, A5
 */
const modulePath = 'app=../../../apps/biolab-saha-takip/plan_ziyaret/php/planZiyaret-1.0.0@';
const langFiles = ['general.json', 'sht_plan_ziyaret/planZiyaret-1.0.0.json'];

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
    data: { lang: null, res: null, planId: null, staffId: null, week: 1 },

    init: function () {
        const $t = $.DLNFrame;
        $('body').off('langLoaded.lang').on('langLoaded.lang', function () {
            $t.data.lang = getLangDatas();
            $.DLN.LangManager.setLanguageTemplate($(document));
            $.DLN.plugin.init();
            $t.load();
        });
        $('#btnRefresh').on('click', function () { $t.load($t.data.planId); });
        $('#btnGenerate').on('click', function () { $t.generate(); });
        $('#btnApprove').on('click', function () { $t.approve(); });
        $('#btnFix').on('click', function () { $t.fix(); });
        $('#btnDelete').on('click', function () { $t.remove(); });
        $('#plans').on('click', '.pz-plan', function () { $t.load($(this).data('id')); });
        $('#months').on('click', '.btn-publish', function () { $t.publish(String($(this).data('m'))); });
        $('#staff').on('click', '.pz-p', function () {
            $t.data.staffId = $(this).data('id');
            $t.renderStaff();
            $t.loadWeek();
        });
        $('#weekSel').on('change', function () { $t.data.week = parseInt($(this).val(), 10); $t.loadWeek(); });
        $('#btnPrev').on('click', function () { $t.stepWeek(-1); });
        $('#btnNext').on('click', function () { $t.stepWeek(1); });
    },

    esc: function (s) { return $('<div>').text(s == null ? '' : String(s)).html(); },
    fmt: function (n) { return n == null ? '–' : Number(n).toLocaleString('tr-TR'); },
    tr: function (key) {
        let s = ($.DLNFrame.data.lang || {})[key] || key;
        for (let i = 1; i < arguments.length; i++) { s = s.replace('%s', arguments[i]); }
        return s;
    },
    hm: function (min) { return String(Math.floor(min / 60)).padStart(2, '0') + ':' + String(min % 60).padStart(2, '0'); },
    date: function (iso) { const p = String(iso).split('-'); return p[2] + '.' + p[1] + '.' + p[0]; },
    short: function (iso) { const p = String(iso).split('-'); return p[2] + '.' + p[1]; },
    addDays: function (iso, n) {
        const d = new Date(iso + 'T12:00:00');
        d.setDate(d.getDate() + n);
        return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
    },
    monday: function (iso) {
        const d = new Date(iso + 'T12:00:00');
        return $.DLNFrame.addDays(iso, -((d.getDay() + 6) % 7));
    },

    load: function (planId) {
        const $t = $.DLNFrame;
        $.SHT.post(modulePath, 'getPlans', planId ? { PLAN_ID: planId } : {}, function (result) {
            const res = result['resObject'];
            $t.data.res = res;
            if (!$('#startDate').val()) { $('#startDate').val(res.defaults.start); }
            if (!$('#weeks').val()) { $('#weeks').val(res.defaults.weeks); }
            const sel = res.selected;
            if (!sel || sel.planId !== $t.data.planId) { $t.data.week = 1; }
            $t.data.planId = sel ? sel.planId : null;
            $t.renderPlans();
            $t.renderSteps(sel);
            $t.renderSummary();
            $t.renderWeekOptions();
            $t.renderStaff();
            if ($t.data.staffId) { $t.loadWeek(); } else { $('#week').html('<div class="pz-empty">' + $t.esc($t.tr('PICK_STAFF')) + '</div>'); $('#regions').empty(); }
        });
    },

    /** Üstte iş akışı: Üret → İncele → Onayla → Ay ay yayınla; o anki adım ve bir cümlelik yönlendirme */
    renderSteps: function (sel) {
        const $t = $.DLNFrame;
        let now = 1;   // 1 üret, 2 incele, 3 onayla, 4 yayınla, 5 hepsi tamam
        let hint = $t.tr('STEP_HINT_NONE');
        if (sel && sel.status === 'DRAFT') { now = 2; hint = $t.tr('STEP_HINT_DRAFT'); }
        else if (sel && sel.status === 'APPROVED') {
            const months = [];
            for (let d = new Date(sel.start.substr(0, 7) + '-01T12:00:00'), e = new Date(sel.end + 'T12:00:00'); d <= e; d.setMonth(d.getMonth() + 1)) {
                months.push(d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0'));
            }
            const pub = ((sel.summary || {}).published) || {};
            const done = months.filter(function (m) { return pub[m]; }).length;
            now = done >= months.length ? 5 : 4;
            hint = $t.tr(now === 5 ? 'STEP_HINT_DONE' : 'STEP_HINT_APPROVED', done, months.length);
        } else if (sel) { $('#steps').empty(); return; }   // arşiv
        const names = ['STEP_1', 'STEP_2', 'STEP_3', 'STEP_4'];
        let h = '<ol>';
        names.forEach(function (k, i) {
            const n = i + 1;
            const cls = n < now ? 'done' : (n === now || (now === 2 && n === 3) ? 'now' : '');
            h += '<li class="' + cls + '"><b>' + (cls === 'done' ? '&#10003;' : n) + '</b>' + $t.esc($t.tr(k)) + '</li>';
        });
        $('#steps').html(h + '</ol><div class="pz-step-hint">' + $t.esc(hint) + '</div>');
    },

    generate: function () {
        const $t = $.DLNFrame;
        const start = $('#startDate').val();
        const weeks = $('#weeks').val();
        if (!start) { $.SHT.error($t.tr('ERR_START')); return; }
        $.SHT.confirm('warning', $t.tr('CONFIRM_GENERATE', $t.date(start), weeks), function () {
            $.SHT.post(modulePath, 'setGenerate', { START_DATE: start, WEEKS: weeks }, function (result) {
                $t.load(result['resObject'].planId);
            });
        });

    },

    fix: function () {
        const $t = $.DLNFrame;
        $.SHT.confirm('warning', $t.tr('CONFIRM_FIX'), function () {
            $.SHT.post(modulePath, 'setFix', { PLAN_ID: $t.data.planId }, function (result) { $t.load(result['resObject'].planId); });
        });
    },

    /** Onaylı planın bir ayını personelin görevlerine çevirir (A6) */
    publish: function (month) {
        const $t = $.DLNFrame;
        const sel = $t.data.res.selected;
        const done = ((sel.summary || {}).published || {})[month];
        $.SHT.confirm('warning', $t.tr(done ? 'CONFIRM_REPUBLISH' : 'CONFIRM_PUBLISH', $t.monthName(month)), function () {
            $.SHT.post(modulePath, 'setPublish', { PLAN_ID: sel.planId, MONTH: month }, function (result) {
                $.fn.ntyi({ type: 'information', layout: 'topRight', timeout: 8000, text: result['resMsg'] });
                $t.load(sel.planId);
            });
        });
    },

    monthName: function (k) {
        const names = ['Ocak', 'Şubat', 'Mart', 'Nisan', 'Mayıs', 'Haziran', 'Temmuz', 'Ağustos', 'Eylül', 'Ekim', 'Kasım', 'Aralık'];
        const p = String(k).split('-');
        return names[parseInt(p[1], 10) - 1] + ' ' + p[0];
    },

    approve: function () {
        const $t = $.DLNFrame;
        $.SHT.confirm('warning', $t.tr('CONFIRM_APPROVE'), function () {
            $.SHT.post(modulePath, 'setApprove', { PLAN_ID: $t.data.planId }, function () { $t.load($t.data.planId); });
        });
    },

    remove: function () {
        const $t = $.DLNFrame;
        $.SHT.confirm('warning', $t.tr('CONFIRM_DELETE'), function () {
            $.SHT.post(modulePath, 'setDelete', { PLAN_ID: $t.data.planId }, function () { $t.data.planId = null; $t.load(); });
        });
    },

    renderPlans: function () {
        const $t = $.DLNFrame;
        const res = $t.data.res;
        const $p = $('#plans').empty();
        res.plans.forEach(function (p) {
            $p.append($('<span class="pz-plan">').toggleClass('active', p.planId === $t.data.planId).attr('data-id', p.planId).html(
                '<span class="pz-st ' + p.status + '">' + $t.esc($t.tr('ST_' + p.status)) + '</span>'
                + $t.esc($t.date(p.start) + ' – ' + $t.date(p.end))
                + (p.source === 'EXCEL' || p.source === 'EXCEL_FIXED' ? '<span class="pz-src">' + $t.esc($t.tr('SRC_' + p.source)) + '</span>' : '')));
        });
        const sel = res.selected;
        $('#btnApprove, #btnDelete').prop('hidden', !sel || sel.status !== 'DRAFT');
        $('#btnFix').prop('hidden', !sel || sel.status !== 'DRAFT' || sel.source !== 'EXCEL');
        if (!sel) {
            $('#planInfo').text($t.tr('NO_PLAN'));
            return;
        }
        $('#planInfo').text($t.tr('PLAN_INFO', $t.date(sel.start), $t.date(sel.end), sel.weeks, sel.createdAt || '', sel.createdBy || '')
            + (sel.approvedAt ? ' ' + $t.tr('PLAN_APPROVED_AT', sel.approvedAt) : ''));
    },

    renderSummary: function () {
        const $t = $.DLNFrame;
        const sel = $t.data.res.selected;
        $('#detail').prop('hidden', !sel);
        if (!sel) { $('#tiles, #months, #report').empty(); return; }
        const s = sel.summary;
        $t.renderReport(s);
        const tile = function (n, label, warn, tip) {
            return $('<div class="pz-tile">').toggleClass('warn', !!warn).attr('title', tip || null)
                .append($('<div class="n">').text($t.fmt(n)), $('<div class="l">').text(label));
        };
        $('#tiles').empty().append(
            tile(s.visits, $t.tr('T_VISITS')),
            tile(s.staff, $t.tr('T_STAFF')),
            tile(s.overVisits, $t.tr('T_OVER', $t.fmt(s.overDays)), s.overVisits > 0, $t.tr('T_OVER_TIP')),
            s.source === 'EXCEL' ? tile(s.onHoliday, $t.tr('T_ON_HOLIDAY'), s.onHoliday > 0, $t.tr('T_ON_HOLIDAY_TIP')) : tile(s.moved, $t.tr('T_MOVED')),
            s.source === 'EXCEL' ? null : tile(s.holidayMoved, $t.tr('T_HOLIDAY')),
            s.source === 'EXCEL' ? null : tile(s.holidaySkipped, $t.tr('T_SKIPPED'), s.holidaySkipped > 0, $t.tr('T_SKIPPED_TIP')),
            tile(s.travelMinMonth, $t.tr('T_TRAVEL')),
            tile(s.travelKmMonth, $t.tr('T_KM')),
            tile(s.noLoc, $t.tr('T_NOLOC'), s.noLoc > 0, $t.tr('T_NOLOC_TIP'))
        );
        const $m = $('#months').empty().append($('<span>').text($t.tr('MONTHS_TITLE') + ':'));
        const names = ['Oca', 'Şub', 'Mar', 'Nis', 'May', 'Haz', 'Tem', 'Ağu', 'Eyl', 'Eki', 'Kas', 'Ara'];
        const approved = sel.status === 'APPROVED';
        const now = new Date();
        const thisMonth = now.getFullYear() + '-' + String(now.getMonth() + 1).padStart(2, '0');
        Object.keys(s.months || {}).forEach(function (k) {
            const x = s.months[k];
            const p = k.split('-');
            const pub = (s.published || {})[k];
            let h = '<b>' + names[parseInt(p[1], 10) - 1] + ' ' + p[0] + '</b> · '
                + $t.esc($t.tr('M_VISITS', $t.fmt(x.visits))) + (x.over ? ' · <span class="o">' + $t.esc($t.tr('M_OVER', $t.fmt(x.over))) + '</span>' : '');
            if (pub) {
                h += ' · <span class="pub" title="' + $t.esc($t.tr('M_PUB_TIP', pub.at, $t.fmt(pub.tasks), $t.fmt(pub.unassigned))) + '">✓ '
                    + $t.esc($t.tr('M_PUBLISHED', $t.fmt(pub.tasks))) + '</span>'
                    + (pub.unassigned ? ' · <span class="o">' + $t.esc($t.tr('M_UNASSIGNED', $t.fmt(pub.unassigned))) + '</span>' : '');
            }
            if (approved && k >= thisMonth) {
                h += '<button type="button" class="btn btn-xs ' + (pub ? 'btn-default' : 'btn-success') + ' btn-publish" data-m="' + k + '">'
                    + $t.esc($t.tr(pub ? 'BTN_REPUBLISH' : 'BTN_PUBLISH')) + '</button>';
            }
            $m.append($('<span class="pz-month">').html(h));
        });
        if (approved) { $m.append($('<div class="pz-pubnote w-100">').text($t.tr('PUB_NOTE'))); }
        else if (sel.status === 'DRAFT') { $m.append($('<div class="pz-pubnote w-100">').text($t.tr('PUB_DRAFT_NOTE'))); }
    },

    /** Excel'den alınan planın aktarım raporu: alınan / alınmayan, planda olmayan yeni görevler, süresi değişenler, tatil */
    renderReport: function (s) {
        const $t = $.DLNFrame;
        const r = s.report;
        if ((s.source !== 'EXCEL' && s.source !== 'EXCEL_FIXED') || !r) { $('#report').empty(); return; }
        const sk = r.skip.noFirm + r.skip.noStaff + r.skip.noAssign + r.skip.badRow;
        const list = function (rows, cols) {
            if (!rows || !rows.length) { return ''; }
            return '<details><summary>' + $t.esc($t.tr('R_SHOW')) + '</summary><table>' + rows.map(function (x) {
                return '<tr>' + cols.map(function (c) { return '<td>' + $t.esc(typeof c === 'function' ? c(x) : x[c]) + '</td>'; }).join('') + '</tr>';
            }).join('') + '</table></details>';
        };
        let h = '<h5><i class="fas fa-file-excel text-success"></i> ' + $t.esc($t.tr('R_TITLE', s.fileName || '')) + '</h5><ul>'
            + '<li>' + $t.esc($t.tr('R_IMPORTED', $t.fmt(r.imported), $t.fmt(r.rows), $t.date(s.start))) + '</li>';
        if (sk) {
            h += '<li>' + $t.esc($t.tr('R_SKIPPED', $t.fmt(sk))) + list(r.skipList, ['firm', 'staff', function (x) { return $t.tr('R_WHY_' + x.why); }]) + '</li>';
        }
        const fixed = s.source === 'EXCEL_FIXED';   // düzeltildiyse Excel uyarıları aşağıdaki "Düzeltme"de
        if (r.missing && !fixed) {
            h += '<li class="w">' + $t.esc($t.tr('R_MISSING', $t.fmt(r.missing)))
                + list(r.missingList, ['firm', 'staff', function (x) { return x.label + ' · ' + x.visitMin + ' dk'; }]) + '</li>';
        }
        if (r.changed && !fixed) {
            h += '<li class="w">' + $t.esc($t.tr('R_CHANGED', $t.fmt(r.changed)))
                + list(r.changedList, ['firm', 'staff', function (x) { return $t.tr('R_EXCEL') + ': ' + x.excel; }, function (x) { return $t.tr('R_NOW') + ': ' + x.now; }]) + '</li>';
        }
        if (r.onHoliday && !fixed) { h += '<li class="w">' + $t.esc($t.tr('R_HOLIDAY', $t.fmt(r.onHoliday))) + '</li>'; }
        h += '</ul>';
        if (s.source === 'EXCEL_FIXED' && s.fix) {
            const f = s.fix;
            h += '<h5 class="mt-2"><i class="fas fa-magic text-warning"></i> ' + $t.esc($t.tr('FX_TITLE')) + '</h5><ul>'
                + '<li>' + $t.esc($t.tr('FX_CHANGED', $t.fmt(f.changedTasks))) + '</li>'
                + '<li>' + $t.esc($t.tr('FX_NEW', $t.fmt(f.newTasks))) + '</li>'
                + '<li>' + $t.esc($t.tr('FX_HOLIDAY', $t.fmt(f.holidayMoved), $t.fmt(f.holidaySkipped))) + '</li>'
                + '<li>' + $t.esc($t.tr('FX_LUNCH', (s.settings_lunch || ''))) + '</li>'
                + '<li>' + $t.esc($t.tr('FX_MOVED', $t.fmt(f.moved))) + '</li>'
                + (f.rebuiltStaff ? '<li>' + $t.esc($t.tr('FX_REBUILT', f.rebuiltStaff)) + '</li>' : '')
                + '<li class="w">' + $t.esc($t.tr('FX_OVER', $t.fmt(s.overVisits), $t.fmt(s.overDays))) + '</li>'
                + '</ul><div class="text-muted mt-1">' + $t.esc($t.tr('FX_NEXT')) + '</div>';
        } else {
            h += '<div class="text-muted mt-1">' + $t.esc($t.tr('R_NEXT')) + '</div>';
        }
        $('#report').html(h);
    },

    /** Aylık mesai (dk): çalışma günü × (bitiş − başlangıç − öğle) × 52 / 12 */
    workMin: function (p) {
        const set = ($.DLNFrame.data.res.selected || {}).settings || {};
        const days = Object.keys(p.regions || {}).length;
        return Math.round(days * Math.max(0, p.dayEnd - p.dayStart - parseInt(set.LUNCH_MIN || 0, 10)) * 52 / 12);
    },

    renderStaff: function () {
        const $t = $.DLNFrame;
        const sel = $t.data.res && $t.data.res.selected;
        const $s = $('#staff').empty();
        if (!sel) { return; }
        sel.summary.staffList.forEach(function (p) {
            const work = $t.workMin(p);
            const load = work > 0 ? Math.round((p.visitMinMonth + p.travelMinMonth) * 100 / work) : null;
            const cls = load == null ? '' : (load > 100 ? 'hi' : (load >= 90 ? 'mid' : ''));
            const txt = load == null ? '' : (load > 100 ? 'ld-hi' : (load >= 90 ? 'ld-mid' : 'ld-ok'));
            $s.append($('<div class="pz-p">').toggleClass('active', p.staffId === $t.data.staffId).attr('data-id', p.staffId).html(
                '<div class="nm">' + $t.esc(p.name) + (p.overVisits ? ' <span class="pz-ov">' + $t.esc($t.tr('STAFF_OVER', p.overVisits)) + '</span>' : '')
                + '<span class="ld ' + txt + '" title="' + $t.esc($t.tr('STAFF_LOAD_TIP')) + '">' + (load == null ? '–' : '%' + load) + '</span></div>'
                + '<div class="pz-lbar"><i class="' + cls + '" style="width:' + Math.min(100, load || 0) + '%"></i></div>'
                + '<div class="sub">' + $t.esc($t.tr('ROLE_' + p.role)) + ' · '
                + $t.esc($t.tr('STAFF_SUB', p.firms, $t.hm(p.avgDayMin), $t.fmt(p.travelMinMonth))) + '</div>'));
        });
    },

    renderWeekOptions: function () {
        const $t = $.DLNFrame;
        const sel = $t.data.res.selected;
        const $w = $('#weekSel').empty();
        if (!sel) { return; }
        const mon = $t.monday(sel.start);
        for (let i = 1; i <= sel.weeks; i++) {
            const a = $t.addDays(mon, (i - 1) * 7);
            $w.append($('<option>').val(i).text($t.tr('WEEK_LABEL', i, $t.short(a), $t.date($t.addDays(a, 4)))));
        }
        $w.val($t.data.week);
    },

    stepWeek: function (d) {
        const $t = $.DLNFrame;
        const sel = $t.data.res && $t.data.res.selected;
        if (!sel) { return; }
        const w = Math.min(sel.weeks, Math.max(1, $t.data.week + d));
        if (w === $t.data.week) { return; }
        $t.data.week = w;
        $('#weekSel').val(w);
        $t.loadWeek();
    },

    staff: function () {
        const $t = $.DLNFrame;
        const sel = $t.data.res && $t.data.res.selected;
        return sel ? sel.summary.staffList.find(function (p) { return p.staffId === $t.data.staffId; }) : null;
    },

    loadWeek: function () {
        const $t = $.DLNFrame;
        const p = $t.staff();
        if (!p || !$t.data.planId) { return; }
        $('#weekTitle').text($t.tr('WEEK_TITLE', p.name));
        $('#regions').html('<b>' + $t.esc($t.tr('REGIONS')) + ':</b> ' + Object.keys(p.regions).map(function (d) {
            const r = p.regions[d];
            return '<span>' + $t.esc($t.tr('DS' + d)) + ' ' + $t.esc($t.tr('REGION_ITEM', r.firms, $t.fmt(r.weekMin))) + '</span>';
        }).join(''));
        $.SHT.post(modulePath, 'getWeek', { PLAN_ID: $t.data.planId, STAFF_ID: p.staffId, WEEK: $t.data.week }, function (result) {
            $t.renderWeek(result['resObject'], p);
        });
    },

    renderWeek: function (res, p) {
        const $t = $.DLNFrame;
        const byDate = {};
        res.visits.forEach(function (v) { (byDate[v.date] = byDate[v.date] || []).push(v); });
        const $g = $('<div class="pz-week">');
        res.days.forEach(function (d) {
            const vs = byDate[d.date] || [];
            const $d = $('<div class="pz-day">').addClass(d.state);
            let tag = '';
            if (d.state === 'HOLIDAY') { tag = $t.tr('DAY_HOLIDAY'); }
            else if (d.state === 'HALF') { tag = $t.tr('DAY_HALF', res.halfEnd); }
            else if (d.state === 'OUT') { tag = $t.tr('DAY_OUT'); }
            $d.append($('<div class="pz-dh">').html($t.esc($t.tr('D' + d.day)) + '<small>' + $t.esc($t.date(d.date))
                + (tag ? ' · <span class="tag">' + $t.esc(tag) + '</span>' : '') + '</small>'));
            let vm = 0, tm = 0, end = 0, over = false;
            vs.forEach(function (v) {
                const flags = v.flags ? v.flags.split(',') : [];
                vm += v.visitMin; tm += v.travelMin; end = Math.max(end, v.endMin);
                if (flags.indexOf('OVER') >= 0) { over = true; }
                if (v.seq > 1 || v.travelMin > 0) {
                    $d.append($('<div class="pz-tr">').text('↓ ' + $t.tr('V_TRAVEL', v.travelMin, String(v.travelKm).replace('.', ','))));
                }
                const $v = $('<div class="pz-v">').toggleClass('OVER', flags.indexOf('OVER') >= 0);
                $v.append($('<div class="tm">').text(v.seq + '. ' + $t.hm(v.startMin) + '–' + $t.hm(v.endMin)));
                $v.append($('<div class="fm">').attr('title', v.firm).text(v.firm));
                $v.append($('<div class="mt">').text((v.district ? v.district.trim() + ' · ' : '') + v.visitMin + ' dk'));
                flags.forEach(function (f) {
                    const tip = (f === 'MOVED' || f === 'HOLIDAY') ? $t.tr('F_' + f + '_TIP', $t.tr('D' + v.region)) : $t.tr('F_' + f + '_TIP');
                    $v.append($('<span class="pz-f">').addClass(f).attr('title', tip).text($t.tr('F_' + f)));
                });
                $d.append($v);
            });
            if (!vs.length && !tag) { $d.append($('<div class="pz-empty">').text($t.tr('DAY_EMPTY'))); }
            if (vs.length) {
                $d.append($('<div class="pz-dt">').toggleClass('over', over).text($t.tr('DAY_TOTAL', $t.fmt(vm), $t.fmt(tm), $t.hm(end))));
            }
            $g.append($d);
        });
        $('#week').empty().append($g);
    }
};
