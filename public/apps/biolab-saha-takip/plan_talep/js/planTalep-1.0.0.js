/**
 * Saha Takip — Değişiklik talepleri (A6)
 *
 * Personel telefondaki Program sekmesinden bir ziyaret için talep açar: başka güne al (yeni gün / saat) ya da yapılamaz.
 * Burada planlama talebi görür (eski ve istenen gün, gerekçe, istenen günün yükü) ve onaylar / reddeder (isteğe bağlı not).
 * Onay: görev yeni güne taşınır ya da iptal edilir; her iki kararda personele bildirim gider.
 * Sunucu: php/planTalep-1.0.0.php · core/Sht/ChangeRequestService
 */
const modulePath = 'app=../../../apps/biolab-saha-takip/plan_talep/php/planTalep-1.0.0@';
const langFiles = ['general.json', 'sht_plan_talep/planTalep-1.0.0.json'];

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
    data: { lang: null, status: 'PENDING', rows: [], counts: {} },
    STATUSES: ['PENDING', 'APPROVED', 'REJECTED', 'WITHDRAWN', 'ALL'],

    init: function () {
        const $t = $.DLNFrame;
        $('body').off('langLoaded.lang').on('langLoaded.lang', function () {
            $t.data.lang = getLangDatas();
            $.DLN.LangManager.setLanguageTemplate($(document));
            $.DLN.plugin.init();
            $t.load();
        });
        $('#btnRefresh').on('click', function () { $t.load(); });
        $('#btnNew').on('click', function () { $t.openNew(); });
        $('#btnNewCancel').on('click', function () { $('#newForm').prop('hidden', true); });
        $('#nStaff').on('change', function () { $t.loadTasks(); });
        $('#nType').on('change', function () { $t.toggleType(); });
        $('#btnCreate').on('click', function () { $t.create(); });
        $('#tabs').on('click', '.rq-tab', function () { $t.data.status = $(this).data('s'); $t.load(); });
        $('#tabs').on('input', '#search', function () { $t.renderList(); });
        $('#list').on('click', '.btn-approve', function () { $t.decide($(this).closest('.rq-card'), 'setApprove'); });
        $('#list').on('click', '.btn-reject', function () { $t.decide($(this).closest('.rq-card'), 'setReject'); });
        // Liste açıkken yeni talep gelsin diye 1 dk'da bir (yalnız bekleyenler sekmesinde, yazı yazılmıyorsa)
        setInterval(function () {
            if ($t.data.status === 'PENDING' && !$('#list input:focus').length) { $t.load(true); }
        }, 60000);
    },

    esc: function (s) { return $('<div>').text(s == null ? '' : String(s)).html(); },
    tr: function (key) {
        let s = ($.DLNFrame.data.lang || {})[key] || key;
        for (let i = 1; i < arguments.length; i++) { s = s.replace('%s', arguments[i]); }
        return s;
    },
    fold: function (s) {
        return String(s || '').toLocaleUpperCase('tr-TR')
            .replace(/İ/g, 'I').replace(/Ş/g, 'S').replace(/Ğ/g, 'G').replace(/Ü/g, 'U').replace(/Ö/g, 'O').replace(/Ç/g, 'C');
    },
    /** ISO → "Per 03.12 10:00" */
    when: function (iso, endIso) {
        if (!iso) { return ''; }
        const d = new Date(iso);
        const two = function (n) { return String(n).padStart(2, '0'); };
        const days = ['Paz', 'Pzt', 'Sal', 'Çar', 'Per', 'Cum', 'Cmt'];
        let s = days[d.getDay()] + ' ' + two(d.getDate()) + '.' + two(d.getMonth() + 1) + ' ' + two(d.getHours()) + ':' + two(d.getMinutes());
        if (endIso) { const e = new Date(endIso); s += '–' + two(e.getHours()) + ':' + two(e.getMinutes()); }
        return s;
    },
    ago: function (iso) {
        if (!iso) { return ''; }
        const d = new Date(iso);
        const two = function (n) { return String(n).padStart(2, '0'); };
        return two(d.getDate()) + '.' + two(d.getMonth() + 1) + ' ' + two(d.getHours()) + ':' + two(d.getMinutes());
    },

    load: function (silent) {
        const $t = $.DLNFrame;
        $.ajaxq('frame', {
            url: proxyPath + modulePath + 'getList',
            type: 'POST',
            dataType: 'json',
            data: { STATUS: $t.data.status },
            beforeSend: function () { if (!silent) { $('.frame-block').blk(); } },
            success: function (result) {
                if (!result || result['resCode'] !== 0) { if (!silent) { $.SHT.error('Hata: #' + (result && result['resCode']) + ' : ' + (result && result['resMsg'])); } return; }
                $t.data.rows = result['resObject'].rows;
                $t.data.counts = result['resObject'].counts || {};
                $t.renderTabs();
                $t.renderList();
            },
            complete: function () { $('.frame-block').ublk(); },
            error: function (xhr) { $('.frame-block').ublk(); if (!silent) { $.SHT.error(xhr); } }
        });
    },

    renderTabs: function () {
        const $t = $.DLNFrame;
        const q = $('#search').val() || '';
        const c = $t.data.counts;
        let h = '';
        $t.STATUSES.forEach(function (s) {
            const n = s === 'ALL' ? Object.keys(c).reduce(function (a, k) { return a + parseInt(c[k], 10); }, 0) : parseInt(c[s] || 0, 10);
            h += '<span class="rq-tab' + (s === $t.data.status ? ' active' : '') + '" data-s="' + s + '">' + $t.esc($t.tr('TAB_' + s)) + '<b>' + n + '</b></span>';
        });
        h += '<input type="search" class="form-control form-control-sm" id="search" placeholder="' + $t.esc($t.tr('PH_SEARCH')) + '">';
        $('#tabs').html(h);
        $('#search').val(q);
    },

    renderList: function () {
        const $t = $.DLNFrame;
        const q = $t.fold($('#search').val()).trim();
        const rows = $t.data.rows.filter(function (r) { return !q || $t.fold(r.personel + ' ' + r.firm + ' ' + (r.district || '')).indexOf(q) >= 0; });
        if (!rows.length) { $('#list').html('<div class="rq-empty">' + $t.esc($t.tr(q ? 'EMPTY_SEARCH' : 'EMPTY_' + $t.data.status)) + '</div>'); return; }
        $('#list').html(rows.map(function (r) { return $t.card(r); }).join(''));
    },

    card: function (r) {
        const $t = $.DLNFrame;
        let h = '<div class="rq-card ' + r.status + '" data-id="' + r.requestId + '">'
            + '<div class="rq-head"><span class="nm">' + $t.esc(r.personel) + '</span><span class="rq-st ' + r.status + '">' + $t.esc($t.tr('ST_' + r.status)) + '</span>'
            + (r.makeup ? '<span class="rq-mk" title="' + $t.esc($t.tr('MAKEUP_TIP')) + '">' + $t.esc($t.tr('MAKEUP')) + '</span>' : '')
            + '<span class="tm">' + $t.esc($t.tr('CREATED', $t.ago(r.createdAt))) + '</span></div>'
            + '<div class="rq-firm">' + $t.esc(r.firm) + (r.district ? ' <small>· ' + $t.esc(String(r.district).trim()) + '</small>' : '')
            + ' <small>· ' + $t.esc(r.title) + '</small></div>';
        if (r.type === 'MOVE') {
            h += '<div class="rq-move"><span class="rq-old">' + $t.esc($t.when(r.oldStart, r.oldEnd)) + '</span><i class="fas fa-arrow-right text-muted"></i>'
                + '<span class="rq-new">' + $t.esc($t.when(r.newStart, r.newEnd)) + '</span></div>';
            if (r.dayLoad) {
                const hi = r.dayLoad.lastEnd && r.dayLoad.lastEnd > '17:00';
                h += '<div class="rq-load' + (hi ? ' hi' : '') + '">' + $t.esc(r.dayLoad.tasks
                    ? $t.tr('DAY_LOAD', r.dayLoad.tasks, r.dayLoad.minutes, r.dayLoad.lastEnd || '–') : $t.tr('DAY_FREE')) + '</div>';
            }
        } else {
            h += '<div class="rq-move"><span class="rq-skip"><i class="fas fa-ban"></i> ' + $t.esc($t.tr('SKIP')) + '</span>'
                + '<span>' + $t.esc($t.when(r.oldStart, r.oldEnd)) + '</span></div>';
        }
        h += '<div class="rq-reason"><i class="fas fa-comment-alt text-muted"></i> ' + $t.esc(r.reason) + '</div>';
        if (r.status === 'PENDING') {
            const closed = r.taskStatus !== 'ASSIGNED' && !r.makeup;   // telafi: asıl görev Yapılmadı kalır, yeni görev açılır
            if (closed) { h += '<div class="rq-load hi">' + $t.esc($t.tr('TASK_CLOSED', $t.tr('TS_' + r.taskStatus))) + '</div>'; }
            h += '<div class="rq-actions"><input type="text" class="form-control form-control-sm rq-note" maxlength="500" placeholder="' + $t.esc($t.tr('PH_NOTE')) + '">'
                + '<button type="button" class="btn btn-sm btn-success btn-approve"' + (closed ? ' disabled' : '') + '><i class="fas fa-check"></i> ' + $t.esc($t.tr('BTN_APPROVE')) + '</button>'
                + '<button type="button" class="btn btn-sm btn-default btn-reject"><i class="fas fa-times"></i> ' + $t.esc($t.tr('BTN_REJECT')) + '</button></div>';
        } else if (r.status !== 'WITHDRAWN') {
            h += '<div class="rq-decision">' + $t.esc($t.tr('DECIDED', r.decidedBy || '', $t.ago(r.decidedAt))) + (r.decisionNote ? ' · ' + $t.esc(r.decisionNote) : '') + '</div>';
        }
        return h + '</div>';
    },

    // ---------- Koordinatör: personel adına talep ----------

    openNew: function () {
        const $t = $.DLNFrame;
        $('#newForm').prop('hidden', false);
        $('#nReason, #nDate, #nTime').val('');
        $('#nApprove').prop('checked', false);
        $('#nType').val('MOVE');
        $('#nDate').attr('min', moment().format('YYYY-MM-DD'));
        $t.toggleType();
        $.SHT.post(modulePath, 'getStaff', {}, function (result) {
            const staff = result['resObject'].staff;
            $('#nStaff').html('<option value="">' + $t.esc($t.tr('NEW_PICK_STAFF')) + '</option>' + staff.map(function (p) {
                return '<option value="' + p.personelId + '">' + $t.esc(p.name) + '</option>';
            }).join(''));
            $('#nTask').html('<option value="">' + $t.esc($t.tr('NEW_PICK_STAFF_FIRST')) + '</option>');
        });
    },

    toggleType: function () {
        $('.n-move').toggle($('#nType').val() === 'MOVE');
    },

    loadTasks: function () {
        const $t = $.DLNFrame;
        const pid = $('#nStaff').val();
        if (!pid) { $('#nTask').html('<option value="">' + $t.esc($t.tr('NEW_PICK_STAFF_FIRST')) + '</option>'); return; }
        $.SHT.post(modulePath, 'getTasks', { PERSONEL_ID: pid }, function (result) {
            const tasks = result['resObject'].tasks;
            if (!tasks.length) { $('#nTask').html('<option value="">' + $t.esc($t.tr('NEW_NO_TASKS')) + '</option>'); return; }
            $('#nTask').html('<option value="">' + $t.esc($t.tr('NEW_PICK_TASK')) + '</option>' + tasks.map(function (k) {
                const label = $t.when(k.plannedAt.replace(' ', 'T'), null) + ' · ' + k.firm + ' · ' + k.title
                    + (k.status === 'MISSED' ? ' · ' + $t.tr('MAKEUP') : '') + (k.pending ? ' · ' + $t.tr('NEW_HAS_PENDING') : '');
                return '<option value="' + k.taskId + '"' + (k.pending ? ' disabled' : '') + '>' + $t.esc(label) + '</option>';
            }).join(''));
        });
    },

    create: function () {
        const $t = $.DLNFrame;
        const type = $('#nType').val();
        const data = {
            TASK_ID: $('#nTask').val(), TYPE: type, DATE: $('#nDate').val(), TIME: $('#nTime').val(),
            REASON: $('#nReason').val(), APPROVE: $('#nApprove').prop('checked') ? '1' : '0'
        };
        if (!data.TASK_ID) { $.SHT.error($t.tr('NEW_PICK_TASK')); return; }
        if (type === 'MOVE' && !data.DATE) { $.SHT.error($t.tr('NEW_NEED_DATE')); return; }
        const text = $t.tr(data.APPROVE === '1' ? 'NEW_CONFIRM_APPROVE' : 'NEW_CONFIRM', $('#nStaff option:selected').text());
        $.SHT.confirm('warning', text, function () {
            $.SHT.post(modulePath, 'setCreate', data, function (result) {
                $.fn.ntyi({ type: 'information', layout: 'topRight', timeout: 5000, text: result['resMsg'] });
                $('#newForm').prop('hidden', true);
                $t.data.status = data.APPROVE === '1' ? 'APPROVED' : 'PENDING';
                $t.load();
            });
        });
    },

    decide: function ($card, action) {
        const $t = $.DLNFrame;
        const id = $card.data('id');
        const note = $card.find('.rq-note').val();
        const r = $t.data.rows.find(function (x) { return x.requestId === id; });
        const text = action === 'setApprove'
            ? $t.tr(r.makeup ? 'CONFIRM_APPROVE_MAKEUP' : r.type === 'MOVE' ? 'CONFIRM_APPROVE_MOVE' : 'CONFIRM_APPROVE_SKIP', r.personel, r.firm)
            : $t.tr('CONFIRM_REJECT', r.personel, r.firm);
        $.SHT.confirm('warning', text, function () {
            $.SHT.post(modulePath, action, { REQUEST_ID: id, NOTE: note }, function (result) {
                $.fn.ntyi({ type: 'information', layout: 'topRight', timeout: 5000, text: result['resMsg'] });
                $t.load();
            });
        });
    }
};
