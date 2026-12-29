/**
 * Saha Takip — Haftalık çizelge
 *
 * Personelin kendi haftalık çalışma çizelgesi (gün sütunları, saat satırları, firma adları) Excel'den yüklenir.
 * Akış: dosya seç → sistem okur, firma adlarını eşleştirir → eşleşmeyenleri siz seçersiniz (hatırlanır) → geçerlilik tarihini seçip uygula.
 * Uygulayınca o tarihten itibaren personelin başlamamış planlı görevleri çizelgedekilerle değişir; çizelge yeni dosya yüklenene kadar her hafta geçerlidir.
 * Sunucu: php/planCizelge-1.0.0.php · core/Sht/WeeklyProgram
 */
const modulePath = 'app=../../../apps/biolab-saha-takip/plan_cizelge/php/planCizelge-1.0.0@';
const langFiles = ['general.json', 'sht_plan_cizelge/planCizelge-1.0.0.json'];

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
    data: { lang: null, staff: [], today: '', file: null, read: null, own: [], choice: {}, names: {}, search: {} },
    DAYS: ['Pazartesi', 'Salı', 'Çarşamba', 'Perşembe', 'Cuma', 'Cumartesi', 'Pazar'],

    init: function () {
        const $t = $.DLNFrame;
        $('body').off('langLoaded.lang').on('langLoaded.lang', function () {
            $t.data.lang = getLangDatas();
            $.DLN.LangManager.setLanguageTemplate($(document));
            $.DLN.plugin.init();
            $t.load();
        });
        $('#btnRefresh').on('click', function () { $t.load(); });
        $('#drop').on('click', function () { $('#file').trigger('click'); });
        $('#drop').on('dragover', function (e) { e.preventDefault(); $(this).addClass('over'); })
                  .on('dragleave drop', function () { $(this).removeClass('over'); })
                  .on('drop', function (e) { e.preventDefault(); const f = e.originalEvent.dataTransfer.files[0]; if (f) { $t.read(f, 0); } });
        $('#file').on('change', function () { const f = this.files[0]; this.value = ''; if (f) { $t.read(f, 0); } });
        $('#rvStaff').on('change', function () { if ($t.data.file) { $t.read($t.data.file, parseInt($(this).val(), 10) || 0); } });
        $('#btnApply').on('click', function () { $t.apply(); });
        $('#btnCancel').on('click', function () { $t.reset(); });
        $('#staffList').on('click', '.btn-upload', function () { $t.data.pickStaff = $(this).data('id'); $('#file').trigger('click'); });
        $('#staffList').on('click', '.btn-view', function () { $t.view($(this).data('id'), $(this).data('name')); });
        $('#rvTbl').on('change', 'select.pick', function () {
            $t.data.choice[$(this).data('k')] = $(this).val() === '' ? null : parseInt($(this).val(), 10);
            $t.renderReview(true);
        });
        $('#rvTbl').on('keydown', 'input.srch', function (e) { if (e.key === 'Enter') { e.preventDefault(); $t.search($(this).data('k'), $(this).val()); } });
        $('#rvTbl').on('click', '.btn-srch', function () { const k = $(this).data('k'); $t.search(k, $(this).siblings('input.srch').val()); });
    },

    esc: function (s) { return $('<div>').text(s == null ? '' : String(s)).html(); },
    tr: function (key) {
        let s = ($.DLNFrame.data.lang || {})[key] || key;
        for (let i = 1; i < arguments.length; i++) { s = s.replace('%s', arguments[i]); }
        return s;
    },
    hm: function (m) { return String(Math.floor(m / 60)).padStart(2, '0') + ':' + String(m % 60).padStart(2, '0'); },
    dmy: function (iso) { return iso ? iso.substr(8, 2) + '.' + iso.substr(5, 2) + '.' + iso.substr(0, 4) : ''; },

    load: function () {
        const $t = $.DLNFrame;
        $.SHT.post(modulePath, 'getState', {}, function (result) {
            $t.data.staff = result['resObject'].staff;
            $t.data.today = result['resObject'].today;
            $t.renderStaff();
        });
    },

    renderStaff: function () {
        const $t = $.DLNFrame;
        const html = $t.data.staff.map(function (s) {
            const p = s.program;
            const info = p ? '<div class="sub">' + $t.tr('ST_FROM', $t.dmy(p.from)) + ' · ' + $t.tr('ST_VISITS', p.visits) + '</div>'
                           : '<div class="none">' + $t.tr('ST_NONE') + '</div>';
            return '<div class="wk-st"><div class="nm">' + $t.esc(s.name) + '</div>' + info
                + '<div class="btns"><button type="button" class="btn btn-xs btn-primary btn-upload" data-id="' + s.id + '"><i class="fas fa-upload"></i> ' + $t.tr('ST_UPLOAD') + '</button>'
                + (p ? '<button type="button" class="btn btn-xs btn-default btn-view" data-id="' + s.id + '" data-name="' + $t.esc(s.name) + '"><i class="fas fa-eye"></i> ' + $t.tr('ST_VIEW') + '</button>' : '')
                + '</div></div>';
        }).join('');
        $('#staffList').html(html || '<div class="wk-empty">' + $t.tr('ST_EMPTY') + '</div>');
    },

    reset: function () {
        const $t = $.DLNFrame;
        $t.data.file = null; $t.data.read = null; $t.data.choice = {}; $t.data.pickStaff = 0;
        $('#review').prop('hidden', true);
        $('#drop').prop('hidden', false);
    },

    /** Dosyayı sunucuya okutur (kaydetmez) */
    read: function (file, staffId) {
        const $t = $.DLNFrame;
        if (!/\.xlsx$/i.test(file.name)) { $.SHT.error($t.tr(/\.xls[bm]?$/i.test(file.name) ? 'ERR_XLSB' : 'ERR_ONLY_XLSX')); return; }
        if (!staffId && $t.data.pickStaff) { staffId = $t.data.pickStaff; }
        const fd = new FormData();
        fd.append('FILE', file, file.name);
        fd.append('STAFF_ID', staffId || 0);
        $.ajaxq('frame', {
            url: proxyPath + modulePath + 'setRead',
            type: 'POST', dataType: 'json', data: fd, processData: false, contentType: false,
            beforeSend: function () { $('.frame-block').blk(); },
            success: function (result) {
                if (!result || (result['resCode'] !== 0)) { $.SHT.error((result && result['resMsg']) || $t.tr('ERR_READ')); return; }
                $t.data.file = file;
                $t.data.pickStaff = 0;
                $t.startReview(result['resObject'], result['resMsg']);
            },
            complete: function () { $('.frame-block').ublk(); },
            error: function (xhr) { $('.frame-block').ublk(); $.SHT.error(xhr); }
        });
    },

    startReview: function (r, msg) {
        const $t = $.DLNFrame;
        $t.data.read = r;
        $t.data.own = r.own || [];
        $t.data.names = {};
        $t.data.search = {};
        $t.data.own.forEach(function (c) { $t.data.names[c.id] = c; });
        $t.data.choice = {};
        (r.suggest || []).forEach(function (s) {
            s.candidates.forEach(function (c) { $t.data.names[c.id] = c; });
            $t.data.choice[s.key] = s.status === 'IGNORE' ? 0 : (s.customerId ? s.customerId : null);
        });
        // Personel seçimi
        const opts = ['<option value="">' + $t.tr('RV_PICK_STAFF') + '</option>'].concat($t.data.staff.map(function (s) {
            return '<option value="' + s.id + '"' + (s.id === r.staffId ? ' selected' : '') + '>' + $t.esc(s.name) + '</option>';
        }));
        $('#rvStaff').html(opts.join(''));
        // Geçerlilik: bugün (daha önce yüklenmiş çizelge varsa yine bugün; kullanıcı değiştirebilir)
        if (!$('#rvFrom').val()) { $('#rvFrom').val($t.data.today); }
        const w = [];
        if (!r.staffId) { w.push($t.tr('WARN_NO_STAFF', r.fileStaff || '')); }
        else if (r.fileStaff) {
            const sel = $t.data.staff.filter(function (s) { return s.id === r.staffId; })[0];
            if (sel && sel.name.toLocaleUpperCase('tr-TR') !== r.fileStaff.toLocaleUpperCase('tr-TR')) { w.push($t.tr('WARN_OTHER_STAFF', r.fileStaff, sel.name)); }
        }
        $('#rvWarn').html(w.join('<br>')).prop('hidden', w.length === 0);
        $('#review').prop('hidden', false);
        $t.renderReview(false);
    },

    optionsFor: function (s) {
        const $t = $.DLNFrame;
        const cur = $t.data.choice[s.key];
        const label = function (c) { return $t.esc(c.name) + (c.addr ? ' — ' + $t.esc(c.addr) : ''); };
        const seen = {};
        let html = '<option value=""' + (cur === null ? ' selected' : '') + '>' + $t.tr('PICK') + '</option>'
                 + '<option value="0"' + (cur === 0 ? ' selected' : '') + '>' + $t.tr('NOT_VISIT') + '</option>';
        const group = function (title, list) {
            const o = list.filter(function (c) { if (seen[c.id]) { return false; } seen[c.id] = 1; return true; }).map(function (c) {
                return '<option value="' + c.id + '"' + (cur === c.id ? ' selected' : '') + '>' + label(c) + '</option>';
            }).join('');
            return o ? '<optgroup label="' + $t.esc(title) + '">' + o + '</optgroup>' : '';
        };
        // Seçili firma her zaman listede olsun
        const sel = cur ? [$t.data.names[cur]].filter(Boolean) : [];
        html += group($t.tr('G_SELECTED'), sel) + group($t.tr('G_SUGGEST'), s.candidates) + group($t.tr('G_SEARCH'), $t.data.search[s.key] || []) + group($t.tr('G_OWN'), $t.data.own);
        return html;
    },

    renderReview: function (keepScroll) {
        const $t = $.DLNFrame;
        const r = $t.data.read;
        if (!r) { return; }
        const rows = (r.suggest || []).map(function (s) {
            const cur = $t.data.choice[s.key];
            const badge = cur === null ? 'CHOOSE' : (cur === 0 ? 'IGNORE' : (s.status === 'ALIAS' ? 'ALIAS' : (s.status === 'AUTO' ? 'AUTO' : 'ALIAS')));
            const bt = { CHOOSE: 'B_CHOOSE', IGNORE: 'B_IGNORE', ALIAS: 'B_OK', AUTO: 'B_AUTO' }[badge];
            return '<tr class="' + (cur === null ? 'need' : '') + '"><td>' + $t.esc(s.label) + (s.count > 1 ? ' <small class="text-muted">×' + s.count + '</small>' : '') + '</td>'
                + '<td><select class="form-control form-control-sm pick" data-k="' + $t.esc(s.key) + '">' + $t.optionsFor(s) + '</select>'
                + '<input type="text" class="form-control form-control-sm d-inline-block srch" data-k="' + $t.esc(s.key) + '" placeholder="' + $t.tr('SEARCH_PH') + '">'
                + '<button type="button" class="btn btn-xs btn-default btn-srch" data-k="' + $t.esc(s.key) + '"><i class="fas fa-search"></i></button></td>'
                + '<td><span class="wk-b ' + badge + '">' + $t.tr(bt) + '</span></td></tr>';
        }).join('');
        $('#rvTbl').html('<thead><tr><th>' + $t.tr('TH_LABEL') + '</th><th>' + $t.tr('TH_FIRM') + '</th><th></th></tr></thead><tbody>' + rows + '</tbody>');
        // Ziyaretleri haftalık ızgarada göster
        const slots = r.visits.map(function (v) {
            const c = $t.data.choice[v.k];
            return { d: v.d, s: v.s, e: v.e, label: v.l, state: c === null ? 'miss' : (c === 0 ? 'skip' : ''), firm: c ? ($t.data.names[c] || {}).name : '' };
        });
        $t.grid('#rvGrid', slots);
        const open = Object.keys($t.data.choice).filter(function (k) { return $t.data.choice[k] === null; }).length;
        const n = r.visits.filter(function (v) { return $t.data.choice[v.k] > 0; }).length;
        $('#rvInfo').text(open ? $t.tr('INFO_OPEN', open) : $t.tr('INFO_READY', n));
        $('#btnApply').prop('disabled', open > 0 || !$('#rvStaff').val());
    },

    grid: function (sel, slots) {
        const $t = $.DLNFrame;
        const max = slots.reduce(function (m, s) { return Math.max(m, s.d); }, 5);
        const days = Math.max(5, max);
        let html = '';
        for (let d = 1; d <= days; d++) {
            const list = slots.filter(function (s) { return s.d === d; }).sort(function (a, b) { return a.s - b.s; });
            html += '<div class="wk-day"><h6>' + $t.DAYS[d - 1] + '</h6>' + (list.map(function (s) {
                const name = s.firm || s.label;
                return '<div class="wk-v ' + (s.state || '') + '"><div class="tm">' + $t.hm(s.s) + '–' + $t.hm(s.e) + '</div>' + $t.esc(name)
                    + (s.firm && s.firm !== s.label ? '<div class="tm">' + $t.esc(s.label) + '</div>' : '') + '</div>';
            }).join('') || '<div class="wk-empty" style="padding:6px">—</div>') + '</div>';
        }
        $(sel).toggleClass('d7', days > 5).html(html);
    },

    search: function (key, q) {
        const $t = $.DLNFrame;
        if (String(q || '').trim().length < 2) { return; }
        $.SHT.post(modulePath, 'getCustomers', { STAFF_ID: $('#rvStaff').val() || 0, Q: q }, function (result) {
            const list = result['resObject'];
            list.forEach(function (c) { $t.data.names[c.id] = c; });
            $t.data.search[key] = list;
            if (!list.length) { $.SHT.error($t.tr('SEARCH_NONE')); }
            $t.renderReview(true);
        });
    },

    apply: function () {
        const $t = $.DLNFrame;
        const r = $t.data.read;
        const staffId = parseInt($('#rvStaff').val(), 10) || 0;
        const from = $('#rvFrom').val();
        if (!staffId) { $.SHT.error($t.tr('RV_PICK_STAFF')); return; }
        if (!from) { $.SHT.error($t.tr('ERR_FROM')); return; }
        const visits = r.visits.map(function (v) { return { d: v.d, s: v.s, e: v.e, l: v.l, c: $t.data.choice[v.k] || 0 }; });
        const name = ($t.data.staff.filter(function (s) { return s.id === staffId; })[0] || {}).name || '';
        $.SHT.confirm('warning', $t.tr('CONFIRM_APPLY', name, $t.dmy(from)), function () {
            $.SHT.post(modulePath, 'setApply', { STAFF_ID: staffId, VALID_FROM: from, FILE_NAME: r.fileName, VISITS: JSON.stringify(visits) }, function (result) {
                $.fn.ntyi({ type: 'success', layout: 'topRight', timeout: 9000, text: result['resMsg'] });
                $t.reset();
                $t.load();
            });
        });
    },

    view: function (staffId, name) {
        const $t = $.DLNFrame;
        $.SHT.post(modulePath, 'getProgram', { STAFF_ID: staffId }, function (result) {
            const o = result['resObject'];
            $('#viewTitle').text($t.tr('VIEW_TITLE', name, $t.dmy(o.from), o.file || ''));
            $t.grid('#viewGrid', o.slots.map(function (s) { return { d: s.d, s: s.s, e: s.e, label: s.label, firm: s.firm, state: '' }; }));
            $('#viewBox').prop('hidden', false);
            $('#viewBox')[0].scrollIntoView({ behavior: 'smooth', block: 'nearest' });
        });
    }
};
