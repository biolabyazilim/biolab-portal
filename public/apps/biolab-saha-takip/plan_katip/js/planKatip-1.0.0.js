/**
 * Saha Takip — İSG-KATİP dökümü aktarımı
 *
 * 1. Dosya bırakılır → setUpload. Satır hatası varsa liste gösterilir, hiçbir şey kaydedilmez.
 * 2. Hata yoksa önizleme: sayılar (kutular, tıklayınca liste), yeni personel kararları, uyarılar.
 *    Karar değişince önizleme kararlarla yeniden hesaplanır (getPreview + DECISIONS).
 * 3. "Onayla ve kaydet" → setApply. "Vazgeç" → setCancel.
 * Sağda: aktarılan dökümler (raporu yeniden açılır) ve KATİP personeli (planlama durumu değiştirilebilir).
 * Sunucu tarafı: php/planKatip-1.0.0.php · core/Sht/KatipImport · docs/planlama.md
 */
const modulePath = 'app=../../../apps/biolab-saha-takip/plan_katip/php/planKatip-1.0.0@';
const langFiles = ['general.json', 'sht_plan_katip/planKatip-1.0.0.json'];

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
    data: { lang: null, file: null, report: null, mode: null, decisions: {}, openList: null, staff: [], timer: null },

    // Kutuların sırası ve görünümü
    tiles: [
        { k: 'added',        cls: 'add' },
        { k: 'removed',      cls: 'rem' },
        { k: 'renewed',      cls: '' },
        { k: 'minutes',      cls: '' },
        { k: 'firm',         cls: '' },
        { k: 'newFirm',      cls: '' },
        { k: 'staffChanged', cls: '' },
        { k: 'autoOff',      cls: 'warn' },
        { k: 'belowLaw',     cls: 'warn' },
        { k: 'provConfirmed', cls: 'add' },    // öneriden: KATİP'te yapılmış, ön görevlendirme gerçek olur
        { k: 'provWaiting',   cls: 'warn' }    // öneriden: dökümde henüz yok (bitirilmez)
    ],

    init: function () {
        const $t = $.DLNFrame;
        $('body').off('langLoaded.lang').on('langLoaded.lang', function () {
            $t.data.lang = getLangDatas();
            $.DLN.LangManager.setLanguageTemplate($(document));
            $.DLN.plugin.init();
            $t.loadState();
            $t.loadStaff();
            $t.loadTransfers();
        });

        const $drop = $('#drop');
        $('#fileInput').on('change', function () {
            if (this.files && this.files[0]) { $t.upload(this.files[0]); }
            this.value = '';
        });
        $drop.on('dragover dragenter', function (e) { e.preventDefault(); $drop.addClass('is-over'); });
        $drop.on('dragleave drop', function (e) { e.preventDefault(); $drop.removeClass('is-over'); });
        $drop.on('drop', function (e) {
            const files = e.originalEvent.dataTransfer && e.originalEvent.dataTransfer.files;
            if (files && files[0]) { $t.upload(files[0]); }
        });

        const $body = $('#reportBody');
        $body.on('click', '.kt-tile:not(.is-zero)', function () {
            const k = $(this).data('k');
            $t.data.openList = $t.data.openList === k ? null : k;
            $t.renderList();
        });
        $body.on('change', '.kt-ns input[type=radio]', function () {
            $t.data.decisions[$(this).data('hash')] = this.value;
            $(this).closest('tr').removeClass('kt-undecided');
            $t.schedulePreview();
        });
        $body.on('click', '#btnAllPlan', function () {
            $t.data.report.lists.newStaff.forEach(function (p) {
                if (!p.auto && !$t.data.decisions[p.tcHash]) { $t.data.decisions[p.tcHash] = 'PLAN'; }
            });
            $t.refreshPreview();
        });
        $body.on('change', '#planExcelInput', function () {
            if (this.files && this.files[0]) { $t.suggestFromExcel(this.files[0]); }
            this.value = '';
        });
        $('#reportFoot').on('click', '#btnApply', $t.apply)
                        .on('click', '#btnCancel', $t.cancel)
                        .on('click', '#btnClose', function () { $t.closeReport(); $t.loadState(); });
        $('#history').on('click', '.btnReport', function () { $t.showReport($(this).data('id')); });
        $('#staffSearch').on('input', $t.renderStaff);
        // Planlama Excel'i: seç → önizleme → Uygula (dosya bellekte tutulur, uygularken yeniden gönderilir; sunucu saklamaz)
        $('#pxInput').on('change', function () {
            if (this.files && this.files[0]) { $t.planExcel(this.files[0], 'preview'); }
            this.value = '';
        });
        $('#pxStatus').on('click', '#pxUseKnown', function () { $t.planExcel($t.data.xlsFile, 'preview'); })
                      .on('click', '#pxOpenPlan', function () { $t.openPlanScreen(); });
        $('#pxPreview').on('click', '#pxOpenPlan2', function () { $t.openPlanScreen(); })
                       .on('click', '#pxApply', function () { $t.planExcel($t.data.pxFile, 'apply'); })
                       .on('click', '#pxCancel', function () { $t.data.pxFile = null; $('#pxPreview').empty(); $t.loadState(); });
        $('#staff').on('change', 'select', function () { $t.setStaffStatus($(this).data('id'), this.value); });
        $('#staff').on('click', '.kt-acc-open', function () { $t.openAccount($(this).data('id')); });
        $('#staff').on('click', '.kt-acc-reset', function () { $t.resetPassword($(this).data('id'), $(this).data('name')); });
        $('#btnOpenAll').on('click', function () { $t.openAccount(null); });
        $('#btnTransfer').on('click', function () { $t.openTransfer(null); });
        $('#btnTransferPrev').on('click', function () { $t.openPrevious(); });
        $('#staff').on('click', '.kt-tr-go', function () { $t.openTransfer($(this).data('id')); });
        $('#transfers').on('click', '.kt-tr-cancel', function () { $t.cancelTransfer($(this).data('id'), $(this).data('firm')); });
        $('body').on('click', '#accCopy', function () { $t.copyAccounts(); });
        $('body').on('click', '#accPrint', function () { $t.printAccounts(); });
    },

    // ---------- yardımcılar ----------

    esc: function (s) { return $('<div>').text(s == null ? '' : String(s)).html(); },
    fmt: function (n) { return n == null ? '–' : Number(n).toLocaleString('tr-TR'); },
    tr: function (key) {
        const L_ = $.DLNFrame.data.lang;
        let s = L_[key] || key;
        for (let i = 1; i < arguments.length; i++) { s = s.replace('%s', arguments[i]); }
        return s;
    },
    role: function (r, cls) { return $.DLNFrame.tr('ROLE_' + r) + (cls ? ' (' + cls + ')' : ''); },
    hazard: function (h) { return h ? $.DLNFrame.tr('HZ_' + h) : '–'; },

    /** Sunucu isteği: resCode 0 → onOk; 10–30 arası kullanıcı mesajı (düz metin); diğerleri ortak hata penceresi */
    post: function (action, data, onOk) {
        $.ajaxq('frame', {
            url: proxyPath + modulePath + action,
            type: 'POST',
            dataType: 'json',
            data: data,
            beforeSend: function () { $('.frame-block').blk(); },
            success: function (result) {
                if (result && result['resCode'] === 0) { onOk(result); return; }
                const code = result && result['resCode'];
                $.SHT.error(code >= 10 && code < 100 ? result['resMsg'] : 'Hata: #' + code + ' : ' + (result && result['resMsg']));
            },
            complete: function () { $('.frame-block').ublk(); },
            error: function (xhr) { $('.frame-block').ublk(); $.SHT.error(xhr); }
        });
    },

    // ---------- durum, geçmiş ----------

    loadState: function () {
        const $t = $.DLNFrame;
        $t.post('getState', {}, function (result) {
            const o = result['resObject'];
            $('#lastInfo').html(o.last
                ? $t.tr('LAST_TEXT', $t.esc(o.last.fileDate), $t.esc(o.last.at || ''), $t.esc(o.last.by || '–'))
                : $t.esc($t.tr('LAST_NONE')));
            $t.renderHistory(o.history);
            $t.renderPlanExcel(o);
            // Sayfa yenilendiyse bekleyen önizleme geri gelir
            if (o.pending && $t.data.mode !== 'preview') {
                $t.post('getPreview', { FILE_ID: o.pending.fileId }, function (r) { $t.showPreview(r['resObject']); });
            }
        });
    },

    renderHistory: function (rows) {
        const $t = $.DLNFrame;
        const $tb = $('#history').empty();
        if (!rows.length) { $tb.append('<tr><td class="text-muted">' + $t.esc($t.tr('H_NONE')) + '</td></tr>'); return; }
        $tb.append('<thead><tr><th>' + $t.tr('H_DATE') + '</th><th>' + $t.tr('H_SUMMARY') + '</th><th></th></tr></thead>');
        const $body = $('<tbody>').appendTo($tb);
        rows.forEach(function (f) {
            const c = f.counts || {};
            $body.append('<tr>'
                + '<td><b>' + $t.esc(f.fileDate) + '</b><small>' + $t.esc(f.at || '') + ' · ' + $t.esc(f.by || '') + '</small></td>'
                + '<td class="kt-sum">+<b>' + $t.fmt(c.added) + '</b> / −<b>' + $t.fmt(c.removed) + '</b> görev<br>'
                + '<b>' + $t.fmt(c.minutes) + '</b> süre · <b>' + $t.fmt(c.renewed) + '</b> yenileme</td>'
                + '<td class="text-right"><button type="button" class="btn btn-xs btn-default btnReport" data-id="' + f.fileId + '" title="'
                + $t.esc($t.tr('H_SHOW')) + '"><i class="fas fa-list-alt"></i></button></td></tr>');
        });
    },

    // ---------- yükleme ----------

    upload: function (file) {
        const $t = $.DLNFrame;
        if (!/\.xlsx$/i.test(file.name)) {
            $.SHT.error($t.tr(/\.xlsb?$/i.test(file.name) ? 'ERR_OLD_EXCEL' : 'ERR_ONLY_XLSX'));
            return;
        }
        const fd = new FormData();
        fd.append('FILE', file, file.name);
        const $drop = $('#drop');
        const label = $('#dropLabel').html();
        $.ajaxq('frame', {
            url: proxyPath + modulePath + 'setUpload',
            type: 'POST',
            dataType: 'json',
            data: fd,
            processData: false,
            contentType: false,
            beforeSend: function () {
                $drop.addClass('is-busy');
                $('#dropLabel').html('<i class="fas fa-circle-notch fa-spin"></i><b>' + $t.esc(file.name) + '</b><small>' + $t.tr('READING') + '</small>');
            },
            success: function (result) {
                $('#errorCard').addClass('d-none');
                if (!result || result['resCode'] !== 0) {
                    $.SHT.error((result && result['resMsg']) || 'Dosya yüklenemedi.');
                    return;
                }
                const o = result['resObject'] || {};
                if (o.rowErrors) { $t.closeReport(); $t.showRowErrors(o.rowErrors); return; }
                $t.data.decisions = {};
                $t.showPreview(o);
            },
            error: function () { $.SHT.error('Sunucuya ulaşılamadı.'); },
            complete: function () { $drop.removeClass('is-busy'); $('#dropLabel').html(label); }
        });
    },

    showRowErrors: function (errors) {
        const $t = $.DLNFrame;
        const $tb = $('#errorTable').empty().append('<thead><tr><th>' + $t.tr('ROW') + '</th><th></th></tr></thead>');
        errors.forEach(function (e) { $tb.append('<tr><td>' + e.row + '</td><td>' + $t.esc(e.text) + '</td></tr>'); });
        $('#errorCard').removeClass('d-none');
    },


    // ---------- önizleme / rapor ----------

    showPreview: function (o) {
        const $t = $.DLNFrame;
        $t.data.mode = 'preview';
        $t.data.file = o.file;
        $t.data.report = o.report;
        $('#reportTitle').text($t.tr('PV_TITLE') + ' · ' + o.file.fileDate);
        $t.renderReport();
        $t.renderFoot();
        $('#reportCard').removeClass('d-none');
        $('html, body').animate({ scrollTop: $('#reportCard').offset().top - 10 }, 200);
    },

    showReport: function (fileId) {
        const $t = $.DLNFrame;
        // Bekleyen önizleme veritabanında durur; rapor kapatılınca geri gelir (loadState)
        $t.post('getReport', { FILE_ID: fileId }, function (result) {
            const o = result['resObject'];
            $t.data.mode = 'report';
            $t.data.file = o.file;
            $t.data.report = o.report;
            $t.data.openList = null;
            $('#reportTitle').text($t.tr('REPORT_TITLE', o.file.fileDate));
            $t.renderReport();
            $t.renderFoot();
            $('#reportCard').removeClass('d-none');
        });
    },

    closeReport: function () {
        const $t = $.DLNFrame;
        $t.data.mode = null;
        $t.data.file = null;
        $t.data.report = null;
        $t.data.openList = null;
        $('#reportCard').addClass('d-none');
    },



    schedulePreview: function () {
        const $t = $.DLNFrame;
        clearTimeout($t.data.timer);
        $t.data.timer = setTimeout($t.refreshPreview, 400);
    },

    refreshPreview: function () {
        const $t = $.DLNFrame;
        if ($t.data.mode !== 'preview') { return; }
        $t.post('getPreview', { FILE_ID: $t.data.file.fileId, DECISIONS: JSON.stringify($t.data.decisions) }, function (r) {
            $t.data.report = r['resObject'].report;
            $t.renderReport();
            $t.renderFoot();
        });
    },

    renderReport: function () {
        const $t = $.DLNFrame;
        const r = $t.data.report;
        const f = $t.data.file;
        const c = r.counts;
        const $b = $('#reportBody').empty();

        $b.append('<div class="kt-head"><b>' + $t.esc(f.fileName) + '</b> · ' + $t.fmt(r.totals.rows) + ' satır · '
            + $t.fmt(r.totals.people) + ' kişi · ' + $t.fmt(r.totals.firms) + ' işyeri</div>');
        if (r.first && $t.data.mode === 'preview') { $b.append('<div class="kt-first">' + $t.esc($t.tr('PV_FIRST')) + '</div>'); }

        // Yeni personel kararları (önizlemede, karar verilebilir kişi varsa)
        if ($t.data.mode === 'preview' && r.lists.newStaff.length) { $b.append($t.newStaffBlock(r.lists.newStaff)); }

        $b.append('<div class="kt-note">' + $t.tr('PV_NOTE') + '</div>');
        const $tiles = $('<div class="kt-tiles">').appendTo($b);
        $t.tiles.forEach(function (x) {
            const n = c[x.k] || 0;
            let d = '';
            if (x.k === 'minutes' && n) { d = (c.minutesDiff > 0 ? '+' : '') + $t.fmt(c.minutesDiff) + ' dk/ay'; }
            $tiles.append('<div class="kt-tile ' + x.cls + (n ? '' : ' is-zero') + ($t.data.openList === x.k ? ' active' : '') + '" data-k="' + x.k
                + '" title="' + $t.esc($t.tr('H_' + x.k)) + '"><div class="n">' + $t.fmt(n) + '</div><div class="t">' + $t.esc($t.tr('C_' + x.k)) + '</div>'
                + (d ? '<div class="d">' + d + '</div>' : '') + '</div>');
        });
        $b.append('<div class="kt-list" id="ktList"></div>');
        $b.append('<div class="kt-note">' + $t.esc($t.tr('PV_MINUTES', $t.fmt(r.totals.minutesOld), $t.fmt(r.totals.minutesNew))) + '<br>'
            + $t.esc($t.tr('PV_OTHER', $t.fmt(r.other.added), $t.fmt(r.other.removed), $t.fmt(r.other.changed)))
            + (r.other.pending ? '<br>' + $t.esc($t.tr('PV_PENDING', $t.fmt(r.other.pending))) : '') + '</div>');
        $t.renderList();
    },

    newStaffBlock: function (list) {
        const $t = $.DLNFrame;
        const $w = $('<div class="kt-ns">');
        $w.append('<h4>' + $t.esc($t.tr('C_newStaff')) + ' (' + list.length + ')</h4><div class="kt-intro">' + $t.tr('NS_INTRO') + '</div>');
        // Sabit sütun genişlikleri: ad ile sayılar arasında geniş boşluk açılmasın, karar düğmeleri sayılardan ayrık dursun
        const $tb = $('<table class="table table-sm kt-table">').append('<thead><tr><th style="width:30%">' + $t.tr('COL_STAFF') + '</th><th style="width:14%">'
            + $t.tr('COL_ROLE') + '</th><th class="text-right" style="width:8%">' + $t.tr('COL_FIRMS') + '</th><th class="text-right" style="width:10%">'
            + $t.tr('COL_MIN') + '</th><th class="kt-dec">' + $t.tr('COL_DECISION') + '</th></tr></thead>');
        const $body = $('<tbody>').appendTo($tb);
        list.forEach(function (p) {
            const cur = p.auto ? 'OUT' : ($t.data.decisions[p.tcHash] || p.decision || '');
            let cell;
            if (p.auto) {
                cell = '<span class="kt-auto">' + $t.esc($t.tr('ST_AUTO_DSP')) + '</span>';
            } else {
                cell = '<span class="kt-chips">' + ['PLAN', 'FULL_TIME', 'OUT'].map(function (s) {
                    return '<label><input type="radio" name="ns_' + p.tcHash.substr(0, 16) + '" value="' + s + '" data-hash="' + p.tcHash + '"'
                        + (cur === s ? ' checked' : '') + '><span>' + $t.esc($t.tr('ST_' + s)) + '</span></label>';
                }).join('') + '</span>';
            }
            $body.append('<tr class="' + (!p.auto && !cur ? 'kt-undecided' : '') + '"><td>' + $t.esc(p.name) + '</td><td>' + $t.esc($t.role(p.role, p.class))
                + '</td><td class="text-right">' + $t.fmt(p.firms) + '</td><td class="text-right">' + $t.fmt(p.minutes) + '</td><td class="kt-dec">' + cell + '</td></tr>');
        });
        $w.append($('<div class="kt-scroll">').append($tb));
        // Kararlar planlama Excel'inde belli: PERSONEL sayfası → Planla, AÇIKLAMA'daki kapsam dışı → Kapsam dışı, diğerleri → Tam zamanlı
        if (list.some(function (p) { return !p.auto; })) {
            $w.append('<label class="btn btn-xs btn-primary mt-2 mb-0 mr-1" title="' + $t.esc($t.tr('NS_FROM_EXCEL_HINT')) + '">'
                + '<input type="file" accept=".xlsx" id="planExcelInput" style="display:none"><i class="fas fa-file-excel"></i> '
                + $t.esc($t.tr('NS_FROM_EXCEL')) + '</label>');
        }
        if (list.some(function (p) { return !p.auto && !($t.data.decisions[p.tcHash] || p.decision); })) {
            $w.append('<button type="button" class="btn btn-xs btn-default mt-2" id="btnAllPlan"><i class="fas fa-check-double"></i> ' + $t.esc($t.tr('NS_ALL_PLAN')) + '</button>');
        }
        return $w;
    },

    /** Planlama Excel'i → yeni personel kararları (sunucu yalnız okur; kaydetme yine "Onayla ve kaydet" ile) */
    suggestFromExcel: function (file) {
        const $t = $.DLNFrame;
        $t.data.xlsFile = file;   // Planlama Excel'i kartı aynı dosyayı yeniden sormadan kullanabilir
        const fd = new FormData();
        fd.append('FILE_ID', $t.data.file.fileId);
        fd.append('FILE', file, file.name);
        $.ajaxq('frame', {
            url: proxyPath + modulePath + 'setPlanSuggest',
            type: 'POST',
            dataType: 'json',
            data: fd,
            processData: false,
            contentType: false,
            beforeSend: function () { $('.frame-block').blk(); },
            success: function (result) {
                if (!result || result['resCode'] !== 0) { $.SHT.error((result && result['resMsg']) || 'Dosya okunamadı.'); return; }
                Object.assign($t.data.decisions, result['resObject'].decisions);
                $.fn.ntyi({ type: 'information', layout: 'topRight', timeout: 8000, text: result['resMsg'] });
                $t.refreshPreview();
            },
            complete: function () { $('.frame-block').ublk(); },
            error: function () { $('.frame-block').ublk(); $.SHT.error('Sunucuya ulaşılamadı.'); }
        });
    },

    renderList: function () {
        const $t = $.DLNFrame;
        const k = $t.data.openList;
        $('#reportBody .kt-tile').each(function () { $(this).toggleClass('active', $(this).data('k') === k); });
        const $l = $('#ktList').empty();
        if (!k) { return; }
        const list = $t.data.report.lists[k] || [];
        $l.append('<div class="kt-help"><b>' + $t.esc($t.tr('C_' + k)) + ':</b> ' + $t.esc($t.tr('H_' + k)) + '</div>');
        if (!list.length) { $l.append('<div class="text-muted small">' + $t.tr('NOTHING') + '</div>'); return; }

        const firm = function (x) { return $t.esc(x.firm) + '<small>SGK ' + $t.esc(x.sgk) + '</small>'; };
        const H = function (keys) { return '<thead><tr>' + keys.map(function (h) { return '<th' + (h[1] ? ' class="text-right"' : '') + '>' + $t.tr(h[0]) + '</th>'; }).join('') + '</tr></thead>'; };
        const R = function (cells) { return '<tr>' + cells.map(function (c) { return '<td' + (c[1] ? ' class="text-right"' : '') + '>' + c[0] + '</td>'; }).join('') + '</tr>'; };
        const changes = function (chg) {
            return chg.map(function (x) {
                const v = function (val) { return x.field === 'hazard' ? $t.hazard(val) : (val == null ? '–' : $t.esc(val)); };
                return $t.esc($t.tr('F_' + x.field)) + ': <span class="kt-old">' + v(x.old) + '</span><span class="kt-arrow">→</span>' + v(x.new);
            }).join('<br>');
        };
        let head, row;
        switch (k) {
            case 'renewed':
                head = [['COL_FIRM'], ['COL_STAFF'], ['COL_ROLE'], ['COL_CONTRACT']];
                row = function (x) { return [[firm(x)], [$t.esc(x.name)], [$t.role(x.role)], ['<span class="kt-old">' + $t.esc(x.oldContract) + '</span>' + $t.esc(x.contract)]]; };
                break;
            case 'minutes':
                head = [['COL_FIRM'], ['COL_STAFF'], ['COL_ROLE'], ['COL_OLD', 1], ['COL_NEW', 1]];
                row = function (x) { return [[firm(x)], [$t.esc(x.name)], [$t.role(x.role)], [$t.fmt(x.old), 1], ['<b>' + $t.fmt(x.new) + '</b>', 1]]; };
                break;
            case 'belowLaw':
                head = [['COL_FIRM'], ['COL_STAFF'], ['COL_ROLE'], ['COL_COUNT', 1], ['COL_MIN', 1], ['COL_REQUIRED', 1]];
                row = function (x) { return [[firm(x)], [$t.esc(x.name)], [$t.role(x.role)], [$t.fmt(x.staffCount), 1], [$t.fmt(x.minutes), 1], ['<b>' + $t.fmt(x.required) + '</b>', 1]]; };
                break;
            case 'firm':
                head = [['COL_FIRM'], ['COL_CHANGE']];
                row = function (x) { return [[firm(x)], [changes(x.changes)]]; };
                break;
            case 'newFirm':
                head = [['COL_FIRM'], ['COL_HAZARD'], ['COL_COUNT', 1]];
                row = function (x) { return [[firm(x)], [$t.hazard(x.hazard)], [$t.fmt(x.staffCount), 1]]; };
                break;
            case 'provConfirmed':
                head = [['COL_FIRM'], ['COL_STAFF'], ['COL_ROLE'], ['COL_OLD', 1], ['COL_NEW', 1]];
                row = function (x) { return [[firm(x)], [$t.esc(x.name)], [$t.role(x.role)], [$t.fmt(x.old), 1], ['<b>' + $t.fmt(x.minutes) + '</b>', 1]]; };
                break;
            case 'provWaiting':
                head = [['COL_FIRM'], ['COL_STAFF'], ['COL_ROLE'], ['COL_MIN', 1]];
                row = function (x) { return [[firm(x)], [$t.esc(x.name)], [$t.role(x.role)], [$t.fmt(x.minutes), 1]]; };
                break;
            case 'staffChanged':
                head = [['COL_STAFF'], ['COL_CHANGE']];
                row = function (x) { return [[$t.esc(x.name)], [changes(x.changes)]]; };
                break;
            default:   // added, removed, autoOff
                head = [['COL_FIRM'], ['COL_STAFF'], ['COL_ROLE'], ['COL_HAZARD'], ['COL_COUNT', 1], ['COL_MIN', 1]];
                row = function (x) { return [[firm(x)], [$t.esc(x.name)], [$t.role(x.role)], [$t.hazard(x.hazard)], [$t.fmt(x.staffCount), 1], [$t.fmt(x.minutes), 1]]; };
        }
        const html = [H(head), '<tbody>'];
        list.forEach(function (x) { html.push(R(row(x))); });
        html.push('</tbody>');
        $l.append($('<div class="kt-scroll">').append('<table class="table table-sm kt-table">' + html.join('') + '</table>'));
        const more = ($t.data.report.more || {})[k];
        if (more) { $l.append('<div class="text-muted small mt-1">' + $t.esc($t.tr('MORE', $t.fmt(more))) + '</div>'); }
    },

    renderFoot: function () {
        const $t = $.DLNFrame;
        const $f = $('#reportFoot').empty();
        if ($t.data.mode !== 'preview') {
            $f.append('<button type="button" class="btn btn-sm btn-default ml-auto" id="btnClose">' + $t.esc($t.tr('BTN_CLOSE')) + '</button>');
            return;
        }
        const und = $t.data.report.counts.undecided;
        $f.append('<span class="kt-need">' + (und ? '<i class="fas fa-exclamation-circle"></i> ' + $t.esc($t.tr('NEED_DECISION', und)) : '') + '</span>');
        $f.append('<button type="button" class="btn btn-sm btn-default" id="btnCancel"><i class="fas fa-times"></i> ' + $t.esc($t.tr('BTN_CANCEL')) + '</button>');
        $f.append('<button type="button" class="btn btn-sm btn-primary" id="btnApply"' + (und ? ' disabled' : '') + '><i class="fas fa-check"></i> '
            + $t.esc($t.tr('BTN_APPLY')) + '</button>');
    },

    apply: function () {
        const $t = $.DLNFrame;
        const f = $t.data.file;
        $.SHT.confirm('warning', $t.tr('CONFIRM_APPLY', f.fileDate), function () {
            $t.post('setApply', { FILE_ID: f.fileId, DECISIONS: JSON.stringify($t.data.decisions) }, function (result) {
                $.fn.ntyi({ type: 'information', layout: 'topRight', timeout: 8000, text: result['resMsg'] });
                const o = result['resObject'];
                $t.data.mode = 'report';
                $t.data.file = o.file;
                $t.data.report = o.report;
                $('#reportTitle').text($t.tr('REPORT_TITLE', o.file.fileDate));
                $t.renderReport();
                $t.renderFoot();
                $t.loadState();
                $t.loadStaff();
            });
        });
    },

    cancel: function () {
        const $t = $.DLNFrame;
        $.SHT.confirm('warning', $t.tr('CONFIRM_CANCEL'), function () {
            $t.post('setCancel', { FILE_ID: $t.data.file.fileId }, function (result) {
                $.fn.ntyi({ type: 'information', layout: 'topRight', text: result['resMsg'] });
                $t.closeReport();
            });
        });
    },

    // ---------- Planlama Excel'i (A3) ----------

    renderPlanExcel: function (o) {
        const $t = $.DLNFrame;
        const pl = o.plans || {};
        $t.data.hasDraft = !!pl.draft;
        $t.data.hasPlan = !!(pl.draft || pl.approved);
        const line = function (ok, text) { return '<div><i class="fas ' + (ok ? 'fa-check-circle text-success' : 'fa-circle text-muted') + '"></i> ' + $t.esc(text) + '</div>'; };
        let st = line(o.planExcel > 0, $t.tr(o.planExcel > 0 ? 'PX_DONE_SHORT' : (o.last ? 'PX_LINE_LOC_NO' : 'PX_NEED_KATIP'), $t.fmt(o.planExcel)))
            + line(pl.approved || pl.draft, $t.tr(pl.approved ? 'PX_LINE_PLAN_OK' : (pl.draft ? 'PX_LINE_PLAN_DRAFT' : 'PX_LINE_PLAN_NO')));
        if (pl.approved || pl.draft) { st += '<a href="#" id="pxOpenPlan" class="ml-3"><small>' + $t.esc($t.tr('PX_OPEN_PLAN')) + '</small></a>'; }
        if (o.last && $t.data.xlsFile) {
            st += '<button type="button" class="btn btn-xs btn-info mt-2" id="pxUseKnown"><i class="fas fa-file-excel"></i> '
                + $t.esc($t.tr('PX_USE_KNOWN', $t.data.xlsFile.name)) + '</button>';
        }
        $('#pxStatus').html(st);
        $('#pxPick').toggle(!!o.last);
        $t.renderCheck(o.checkList);
    },

    /** Konum kontrol listesi özeti (planlanan personelin firmaları) */
    renderCheck: function (c) {
        const $t = $.DLNFrame;
        const $c = $('#pxCheck').empty();
        if (!c) { return; }
        const todo = c.CHECK + c.WEAK + c.DISTRICT + c.none;
        const kv = function (label, n, warn) { return '<span>' + $t.esc($t.tr(label)) + '</span><span' + (warn && n ? ' class="warn"' : '') + '>' + $t.fmt(n) + '</span>'; };
        $c.append('<div class="kt-box"><h5>' + $t.esc($t.tr('CL_TITLE')) + '</h5><div class="kt-kv">'
            + kv('CL_READY', c.ready) + kv('CL_DISTRICT', c.DISTRICT, 1) + kv('CL_WEAK', c.WEAK, 1) + kv('CL_CHECK', c.CHECK, 1) + kv('CL_NONE', c.none, 1)
            + '</div><div class="kt-intro mb-0">' + $t.esc($t.tr(todo ? 'CL_HOW' : 'CL_ALL_OK')) + '</div></div>');
    },

    planExcel: function (file, mode) {
        const $t = $.DLNFrame;
        if (!file) { return; }
        if (!/\.xlsx$/i.test(file.name)) { $.SHT.error($t.tr('ERR_ONLY_XLSX')); return; }
        const send = function () {
            const fd = new FormData();
            fd.append('MODE', mode);
            fd.append('FILE', file, file.name);
            $.ajaxq('frame', {
                url: proxyPath + modulePath + 'setPlanExcel',
                type: 'POST',
                dataType: 'json',
                data: fd,
                processData: false,
                contentType: false,
                beforeSend: function () { $('.frame-block').blk(); },
                success: function (result) {
                    if (!result || result['resCode'] !== 0) { $.SHT.error((result && result['resMsg']) || 'Dosya okunamadı.'); return; }
                    if (mode === 'apply') {
                        const wantPlan = $t.data.pxWantPlan;
                        $t.data.pxWantPlan = false;
                        $t.data.pxFile = null;
                        $('#pxPreview').empty();
                        $.fn.ntyi({ type: 'information', layout: 'topRight', timeout: 8000, text: result['resMsg'] });
                        $t.loadState();
                        if (wantPlan) { $t.importPlan(file); }
                    } else {
                        $t.data.pxFile = file;
                        $t.renderPxPreview(result['resObject']);
                    }
                },
                complete: function () { $('.frame-block').ublk(); },
                error: function () { $('.frame-block').ublk(); $.SHT.error('Sunucuya ulaşılamadı.'); }
            });
        };
        if (mode === 'apply') {
            $t.data.pxWantPlan = $('#pxPlan').prop('checked');
            $.SHT.confirm('warning', $t.tr('PX_CONFIRM') + ($t.data.pxWantPlan ? '\n\n' + $t.tr('PX_CONFIRM_PLAN') : ''), send);
        } else { send(); }
    },

    /** Aynı Excel'deki ZİYARET PLANI sayfası taslak plan olur (Ziyaret planı ekranının eski "Excel'den yükle"si; rapor orada görünür) */
    importPlan: function (file) {
        const $t = $.DLNFrame;
        const fd = new FormData();
        fd.append('FILE', file, file.name);
        $.ajaxq('frame', {
            url: proxyPath + 'app=../../../apps/biolab-saha-takip/plan_ziyaret/php/planZiyaret-1.0.0@setImportExcel',
            type: 'POST',
            dataType: 'json',
            data: fd,
            processData: false,
            contentType: false,
            beforeSend: function () { $('.frame-block').blk(); },
            success: function (result) {
                if (!result || result['resCode'] !== 0) { $.SHT.error((result && result['resMsg']) || $t.tr('PX_PLAN_FAIL')); return; }
                $.fn.ntyi({ type: 'information', layout: 'topRight', timeout: 8000, text: $t.tr('PX_PLAN_DONE') });
                $('#pxPreview').html('<div class="kt-box"><div class="kt-intro mb-2">' + $t.esc($t.tr('PX_PLAN_DONE')) + '</div>'
                    + '<button type="button" class="btn btn-xs btn-primary" id="pxOpenPlan2"><i class="fas fa-arrow-right"></i> ' + $t.esc($t.tr('PX_OPEN_PLAN')) + '</button></div>');
                $t.loadState();
            },
            complete: function () { $('.frame-block').ublk(); },
            error: function () { $('.frame-block').ublk(); $.SHT.error($t.tr('PX_PLAN_FAIL')); }
        });
    },

    /** Ana çerçevenin menüsünden Planlama → Ziyaret planı'nı açar */
    openPlanScreen: function () {
        try { window.parent.document.querySelector('a[href*="plan_ziyaret/planZiyaret"]').click(); } catch (e) { /* menü bulunamazsa kullanıcı menüden gider */ }
    },

    renderPxPreview: function (r) {
        const $t = $.DLNFrame;
        const L = r.locations;
        const set = L.set;
        const rules = r.rules;
        const kv = function (label, n, warn) { return '<span>' + $t.esc($t.tr(label)) + '</span><span' + (warn && n ? ' class="warn"' : '') + '>' + $t.fmt(n) + '</span>'; };
        let h = '<div class="kt-box"><h5>' + $t.esc($t.tr('PX_PREVIEW')) + '</h5><div class="kt-kv">'
            + kv('PX_LOC_SET', set.STRONG + set.CHECK + set.WEAK + set.DISTRICT)
            + kv('PX_LOC_READY', set.STRONG)
            + kv('PX_TO_CHECK', set.CHECK + set.WEAK + set.DISTRICT, 1)
            + (L.same ? kv('PX_SAME', L.same) : '')
            + (L.keptConfirmed ? kv('PX_KEPT', L.keptConfirmed) : '')
            + (L.notInSystem ? kv('PX_NOT_IN', L.notInSystem) : '')
            + kv('PX_RULES', rules.added.length)
            + (rules.existing ? kv('PX_RULES_EXIST', rules.existing) : '')
            + '</div>';
        if (rules.added.length) {
            h += '<table class="table table-sm kt-table mt-1">' + rules.added.map(function (x) {
                return '<tr><td>' + $t.esc(x.firm || x.staff) + '<small>' + $t.esc($t.tr('RT_' + x.type)) + (x.value ? ': ' + $t.esc($t.ruleValue(x.type, x.value)) : '')
                    + ' · ' + $t.esc($t.tr(x.apply ? 'PX_APPLIED' : 'PX_SUGGESTED')) + '</small></td></tr>';
            }).join('') + '</table>';
        }
        if (rules.skipped.length) {
            h += '<div class="kt-note">' + rules.skipped.map(function (x) { return $t.esc($t.tr('ROW') + ' ' + x.row + ': ' + x.firm + ' — ' + x.why); }).join('<br>') + '</div>';
        }
        h += '<div class="kt-note"><i class="fas fa-sliders-h"></i> ' + $t.esc($t.tr('PX_PARAMS_NOTE')) + '</div>';
        h += '<div class="kt-note"><label class="mb-1"><input type="checkbox" id="pxPlan"' + ($t.data.hasPlan ? '' : ' checked') + '> <b>'
            + $t.esc($t.tr('PX_PLAN_CHECK')) + '</b></label><br>'
            + $t.esc($t.tr($t.data.hasDraft ? 'PX_PLAN_NOTE_DRAFT' : ($t.data.hasPlan ? 'PX_PLAN_NOTE_APPROVED' : 'PX_PLAN_NOTE_NONE'))) + '</div>';
        h += '<div class="kt-intro mb-1">' + $t.esc($t.tr('PX_AFTER')) + '</div>'
            + '<div class="d-flex justify-content-end" style="gap:6px"><button type="button" class="btn btn-xs btn-default" id="pxCancel">'
            + $t.esc($t.tr('BTN_CANCEL')) + '</button><button type="button" class="btn btn-xs btn-primary" id="pxApply"><i class="fas fa-check"></i> '
            + $t.esc($t.tr('PX_APPLY')) + '</button></div></div>';
        $('#pxPreview').html(h);
        $t.renderCheck(r.checkList);
    },

    ruleValue: function (type, v) {
        if (type === 'FIRM_FIXED_DAY' || type === 'STAFF_OFF_DAY') { return String(v).split(',').map(function (d) { return $.DLNFrame.tr('DAY_' + d); }).join(' – '); }
        if (type === 'FIRM_INTERVAL') { return v + ' hafta'; }
        if (type === 'FIRM_HOURS') { return String(v).replace('-', '–'); }
        if (type === 'FIRM_JOINT') { return 'ana firma #' + v; }
        if (type === 'FIRM_DURATION') { return v + ' dk'; }
        return v;
    },

    // ---------- KATİP personeli ----------

    loadStaff: function () {
        const $t = $.DLNFrame;
        $t.post('getStaff', {}, function (result) {
            $t.data.staff = result['resObject'].staff;
            $t.renderStaff();
        });
    },

    renderStaff: function () {
        const $t = $.DLNFrame;
        const q = ($('#staffSearch').val() || '').toLocaleLowerCase('tr-TR');
        const $tb = $('#staff').empty();
        const rows = $t.data.staff.filter(function (s) { return !q || s.fullName.toLocaleLowerCase('tr-TR').indexOf(q) >= 0; });
        if (!$t.data.staff.length) { $tb.append('<tr><td class="text-muted">' + $t.esc($t.tr('STAFF_NONE')) + '</td></tr>'); return; }
        $tb.append('<thead><tr><th>' + $t.tr('COL_STAFF') + '</th><th class="text-right">' + $t.tr('COL_FIRMS') + '</th><th>' + $t.tr('COL_STATUS')
            + '</th><th>' + $t.tr('COL_ACCOUNT') + '</th></tr></thead>');
        const $body = $('<tbody>').appendTo($tb);
        rows.forEach(function (s) {
            let st;
            if (s.role === 'DSP') {
                st = '<span class="kt-st">' + $t.esc($t.tr('ST_OUT')) + '</span>';
            } else {
                st = '<select class="form-control form-control-sm" data-id="' + s.staffId + '">' + ['PLAN', 'FULL_TIME', 'OUT'].map(function (v) {
                    return '<option value="' + v + '"' + (s.planStatus === v ? ' selected' : '') + '>' + $t.esc($t.tr('ST_' + v)) + '</option>';
                }).join('') + '</select>';
            }
            $body.append('<tr><td>' + $t.esc(s.fullName) + '<small>' + $t.esc($t.role(s.role, s.uzmanClass)) + ' · ' + $t.fmt(s.minutes) + ' dk/ay</small></td>'
                + '<td class="text-right">' + $t.fmt(s.firms) + (s.firms > 0 && s.role !== 'DSP' ? ' <button type="button" class="btn btn-link btn-xs kt-tr-go" data-id="'
                + s.staffId + '" title="' + $t.esc($t.tr('TR_GO_TIP')) + '"><i class="fas fa-exchange-alt"></i></button>' : '')
                + '</td><td>' + st + '</td><td>' + $t.accountCell(s) + '</td></tr>');
        });
        const missing = $t.data.staff.filter(function (s) { return (s.planStatus === 'PLAN' || s.planStatus === 'FULL_TIME') && !s.account; }).length;
        $('#accSummary').text($t.tr(missing ? 'ACC_MISSING' : 'ACC_ALL_OK', missing));
        $('#btnOpenAll').prop('hidden', !missing).find('span').text($t.tr('BTN_OPEN_ALL', missing));
    },

    // Uygulama hesabı hücresi: kod + durum, ya da "Hesap aç"
    accountCell: function (s) {
        const $t = $.DLNFrame;
        if (s.account) {
            const a = s.account;
            const st = !a.active ? 'ACC_PASSIVE' : (a.tempPw ? 'ACC_TEMP' : 'ACC_READY');
            const tip = $t.tr('ACC_TIP', a.username, a.lastLogin || '–');
            return '<span class="kt-acc ' + st + '" title="' + $t.esc(tip) + '">' + $t.esc(a.code) + ' · ' + $t.esc($t.tr(st)) + '</span>'
                + ' <i class="fas fa-satellite-dish kt-trc' + (a.traccar ? ' on' : '') + '" title="' + $t.esc($t.tr(a.traccar ? 'TRACCAR_OK_TIP' : 'TRACCAR_WAIT_TIP')) + '"></i>'
                + ' <button type="button" class="btn btn-link btn-xs p-0 kt-acc-reset" data-id="' + s.staffId + '" data-name="' + $t.esc(s.fullName)
                + '" title="' + $t.esc($t.tr('BTN_RESET_PW_TIP')) + '"><i class="fas fa-key"></i></button>';
        }
        if (s.role === 'DSP' || s.planStatus === 'OUT') { return '<span class="text-muted">–</span>'; }
        return '<button type="button" class="btn btn-xs btn-default kt-acc-open" data-id="' + s.staffId + '"><i class="fas fa-mobile-alt"></i> '
            + $t.esc($t.tr('BTN_OPEN_ACC')) + '</button>';
    },

    openAccount: function (id) {
        const $t = $.DLNFrame;
        const s = id ? $t.data.staff.find(function (x) { return x.staffId == id; }) : null;
        const text = id ? $t.tr('ACC_CONFIRM_ONE', s ? s.fullName : '') : $t.tr('ACC_CONFIRM_ALL', $('#btnOpenAll span').text().replace(/\D/g, ''));
        $.SHT.confirm('warning', text, function () {
            $t.post('setOpenAccount', id ? { STAFF_ID: id } : { ALL: '1' }, function (result) {
                $t.showAccounts(result['resObject'].accounts, result['resMsg']);
                $t.loadStaff();
            });
        });
    },

    resetPassword: function (id, name) {
        const $t = $.DLNFrame;
        $.SHT.confirm('warning', $t.tr('ACC_CONFIRM_RESET', name), function () {
            $t.post('setResetPassword', { STAFF_ID: id }, function (result) {
                $t.showAccounts(result['resObject'].accounts, result['resMsg']);
                $t.loadStaff();
            });
        });
    },

    // Geçici şifreler YALNIZ bu pencerede, bir kez görünür (sunucuda düz hali saklanmaz)
    showAccounts: function (list, msg) {
        const $t = $.DLNFrame;
        $t.data.accounts = list;
        $('#accModal').remove();
        const rows = list.map(function (a) {
            return '<tr><td>' + $t.esc(a.fullName) + '</td><td>' + $t.esc(a.personelCode) + '</td><td><code>' + $t.esc(a.username)
                + '</code></td><td><code class="kt-pw">' + $t.esc(a.password) + '</code></td></tr>';
        }).join('');
        $('body').append('<div class="modal fade" id="accModal" tabindex="-1" data-backdrop="static"><div class="modal-dialog modal-lg"><div class="modal-content">'
            + '<div class="modal-header"><h5 class="modal-title">' + $t.esc($t.tr('ACC_TITLE')) + '</h5></div>'
            + '<div class="modal-body"><div class="alert alert-warning py-2 small">' + $t.esc($t.tr('ACC_ONCE')) + '</div>'
            + '<div class="small mb-2">' + $t.esc(msg) + '</div>'
            + '<div class="kt-scroll"><table class="table table-sm kt-table"><thead><tr><th>' + $t.esc($t.tr('COL_STAFF')) + '</th><th>' + $t.esc($t.tr('ACC_CODE'))
            + '</th><th>' + $t.esc($t.tr('ACC_USER')) + '</th><th>' + $t.esc($t.tr('ACC_PW')) + '</th></tr></thead><tbody>' + rows + '</tbody></table></div>'
            + '<div class="small text-muted mt-2">' + $t.esc($t.tr('ACC_HOW')) + '</div></div>'
            + '<div class="modal-footer"><button type="button" class="btn btn-sm btn-default" id="accCopy"><i class="fas fa-copy"></i> ' + $t.esc($t.tr('BTN_COPY'))
            + '</button><button type="button" class="btn btn-sm btn-default" id="accPrint"><i class="fas fa-print"></i> ' + $t.esc($t.tr('BTN_PRINT'))
            + '</button><button type="button" class="btn btn-sm btn-primary" data-dismiss="modal">' + $t.esc($t.tr('BTN_CLOSE_SAVED')) + '</button></div>'
            + '</div></div></div>');
        $('#accModal').on('hidden.bs.modal', function () { $t.data.accounts = null; $(this).remove(); }).modal('show');
    },

    accountsText: function () {
        const $t = $.DLNFrame;
        return ($t.data.accounts || []).map(function (a) {
            return a.fullName + '\t' + a.personelCode + '\t' + $t.tr('ACC_USER') + ': ' + a.username + '\t' + $t.tr('ACC_PW') + ': ' + a.password;
        }).join('\n');
    },

    copyAccounts: function () {
        const $t = $.DLNFrame;
        const text = $t.accountsText();
        const done = function () { $.fn.ntyi({ type: 'information', layout: 'topRight', text: $t.tr('INF_COPIED') }); };
        if (navigator.clipboard && navigator.clipboard.writeText) { navigator.clipboard.writeText(text).then(done); return; }
        const $ta = $('<textarea>').val(text).appendTo('body').select();
        document.execCommand('copy'); $ta.remove(); done();
    },

    // Her kişi için ayrı kesilebilir kart (kişiye elden vermek için)
    printAccounts: function () {
        const $t = $.DLNFrame;
        const w = window.open('', '_blank');
        if (!w) { return; }
        const cards = ($t.data.accounts || []).map(function (a) {
            return '<div class="c"><b>' + $t.esc(a.fullName) + '</b> (' + $t.esc(a.personelCode) + ')<br>' + $t.esc($t.tr('ACC_USER')) + ': <code>' + $t.esc(a.username)
                + '</code><br>' + $t.esc($t.tr('ACC_PW')) + ': <code>' + $t.esc(a.password) + '</code><br><small>' + $t.esc($t.tr('ACC_CARD_NOTE')) + '</small></div>';
        }).join('');
        w.document.write('<!doctype html><meta charset="utf-8"><title>' + $t.esc($t.tr('ACC_TITLE')) + '</title><style>body{font:14px Arial,sans-serif}'
            + '.c{border:1px dashed #999;padding:10px 12px;margin:0 0 10px;page-break-inside:avoid}code{font-size:15px}small{color:#555}</style>' + cards);
        w.document.close();
        w.focus();
        w.print();
    },

    // ---------- tarihli devir (core/Sht/Transfer) ----------

    loadTransfers: function () {
        const $t = $.DLNFrame;
        $t.post('getTransfer', {}, function (result) {
            $t.data.trStaff = result['resObject'].staff;
            $t.renderTransfers(result['resObject'].history);
        });
    },

    trDate: function (iso) { return iso ? iso.substr(8, 2) + '.' + iso.substr(5, 2) + '.' + iso.substr(0, 4) : '–'; },

    renderTransfers: function (rows) {
        const $t = $.DLNFrame;
        const $tb = $('#transfers').empty();
        if (!rows.length) { $tb.append('<tr><td class="text-muted">' + $t.esc($t.tr('TR_NONE')) + '</td></tr>'); return; }
        $tb.append('<thead><tr><th>' + $t.tr('TR_COL_DATE') + '</th><th>' + $t.tr('TR_COL_FIRM') + '</th><th>' + $t.tr('TR_COL_WHO') + '</th><th></th></tr></thead>');
        const $body = $('<tbody>').appendTo($tb);
        rows.forEach(function (r) {
            const x = r.status === 'CANCELLED';
            $body.append('<tr' + (x ? ' class="text-muted"' : '') + '><td>' + $t.trDate(r.date) + '</td><td>' + $t.esc(r.firm)
                + '<small>' + $t.esc($t.role(r.role)) + (r.tasks ? ' · ' + $t.tr('TR_MOVED', r.tasks) : '') + (r.note ? ' · ' + $t.esc(r.note) : '') + '</small></td>'
                + '<td>' + $t.esc(r.from || '–') + (r.fromRecorded ? '' : ' <span class="kt-tr-x">' + $t.esc($t.tr('TR_NOT_IN_SYS')) + '</span>')
                + ' <i class="fas fa-long-arrow-alt-right kt-arrow"></i> ' + $t.esc(r.to)
                + (x ? ' <span class="kt-st">' + $t.esc($t.tr('TR_CANCELLED')) + '</span>' : '') + '</td><td>'
                + (r.canCancel ? '<button type="button" class="btn btn-link btn-xs p-0 kt-tr-cancel" data-id="' + r.id + '" data-firm="' + $t.esc(r.firm)
                   + '" title="' + $t.esc($t.tr('TR_CANCEL_TIP')) + '"><i class="fas fa-undo"></i></button>' : '') + '</td></tr>');
        });
    },

    /** Devir penceresi: devreden → firmalar → devralan (aynı rol, Planla) → tarih → önizle → devret */
    openTransfer: function (fromId) {
        const $t = $.DLNFrame;
        const staff = ($t.data.trStaff || []).filter(function (s) { return s.role === 'UZMAN' || s.role === 'HEKIM'; });
        const opt = function (s) { return '<option value="' + s.staffId + '">' + $t.esc(s.name) + ' · ' + $t.esc($t.role(s.role, s.uzmanClass)) + ' · ' + s.firms + ' firma</option>'; };
        $('#trModal').remove();
        $('body').append('<div class="modal fade" id="trModal" tabindex="-1" data-backdrop="static"><div class="modal-dialog modal-lg"><div class="modal-content">'
            + '<div class="modal-header"><h5 class="modal-title">' + $t.esc($t.tr('TR_NEW')) + '</h5></div><div class="modal-body">'
            + '<div class="kt-intro">' + $t.esc($t.tr('TR_HELP')) + '</div>'
            + '<div class="row"><div class="col-md-6"><label class="small mb-1">' + $t.esc($t.tr('TR_FROM')) + '</label>'
            + '<select class="form-control form-control-sm" id="trFrom"><option value=""></option>' + staff.filter(function (s) { return s.firms > 0; }).map(opt).join('') + '</select>'
            + '<div class="d-flex justify-content-between mt-2"><label class="small mb-1">' + $t.esc($t.tr('TR_FIRMS')) + '</label>'
            + '<span class="small"><a href="#" id="trAll">' + $t.esc($t.tr('TR_ALL')) + '</a> · <a href="#" id="trNone">' + $t.esc($t.tr('TR_CLEAR')) + '</a></span></div>'
            + '<input type="search" class="form-control form-control-sm mb-1" id="trFirmSearch" placeholder="' + $t.esc($t.tr('TR_FIRM_SEARCH')) + '">'
            + '<div class="kt-tr-firms" id="trFirms"><span class="text-muted small">' + $t.esc($t.tr('TR_PICK_FROM')) + '</span></div></div>'
            + '<div class="col-md-6"><label class="small mb-1">' + $t.esc($t.tr('TR_TO')) + '</label><select class="form-control form-control-sm" id="trTo"></select>'
            + '<label class="small mb-1 mt-2">' + $t.esc($t.tr('TR_DATE')) + '</label><input type="date" class="form-control form-control-sm" id="trDate">'
            + '<label class="small mb-1 mt-2">' + $t.esc($t.tr('TR_NOTE')) + '</label><input type="text" maxlength="500" class="form-control form-control-sm" id="trNote">'
            + '<div class="kt-note">' + $t.esc($t.tr('TR_KATIP_NOTE')) + '</div></div></div>'
            + '<div id="trPreview" class="mt-2"></div></div>'
            + '<div class="modal-footer"><button type="button" class="btn btn-sm btn-default" data-dismiss="modal">' + $t.esc($t.tr('BTN_CLOSE')) + '</button>'
            + '<button type="button" class="btn btn-sm btn-default" id="trPreviewBtn"><i class="fas fa-eye"></i> ' + $t.esc($t.tr('TR_PREVIEW')) + '</button>'
            + '<button type="button" class="btn btn-sm btn-primary" id="trApply" disabled><i class="fas fa-exchange-alt"></i> ' + $t.esc($t.tr('TR_APPLY')) + '</button></div>'
            + '</div></div></div>');
        const $m = $('#trModal');
        const fillTo = function () {
            const from = staff.find(function (s) { return s.staffId == $('#trFrom').val(); });
            $('#trTo').html('<option value=""></option>' + (from ? staff.filter(function (s) { return s.role === from.role && s.staffId !== from.staffId && s.planStatus === 'PLAN'; }).map(opt).join('') : ''));
        };
        const dirty = function () { $('#trApply').prop('disabled', true); $('#trPreview').empty(); };
        $m.on('change', '#trFrom', function () {
            fillTo(); dirty();
            const id = this.value;
            if (!id) { $('#trFirms').html(''); return; }
            $t.post('getTransferFirms', { STAFF_ID: id }, function (r) {
                const f = r['resObject'].firms;
                $('#trFirms').html(f.length ? f.map(function (x) {
                    return '<label><input type="checkbox" value="' + x.assignId + '"><span>' + $t.esc(x.firm) + ' <small>' + $t.esc(x.district || '') + ' · '
                        + $t.esc($t.hazard(x.hazard)) + (x.provisional ? ' · ' + $t.esc($t.tr('TR_PROV')) : '') + '</small></span></label>';
                }).join('') : '<span class="text-muted small">' + $t.esc($t.tr('TR_NO_FIRMS')) + '</span>');
            });
        });
        $m.on('change', '#trTo, #trDate, #trFirms input', dirty);
        $m.on('input', '#trFirmSearch', function () {
            const q = this.value.toLocaleLowerCase('tr-TR');
            $('#trFirms label').each(function () { $(this).toggle(!q || $(this).text().toLocaleLowerCase('tr-TR').indexOf(q) >= 0); });
        });
        $m.on('click', '#trAll, #trNone', function (e) {
            e.preventDefault();
            $('#trFirms label:visible input').prop('checked', this.id === 'trAll');
            dirty();
        });
        const params = function () {
            return { FROM: $('#trFrom').val(), TO: $('#trTo').val(), DATE: $('#trDate').val(), NOTE: $('#trNote').val(),
                     IDS: $('#trFirms input:checked').map(function () { return this.value; }).get().join(',') };
        };
        $m.on('click', '#trPreviewBtn', function () {
            const p = params();
            if (!p.IDS) { $.SHT.error($t.tr('TR_ERR_FIRMS')); return; }
            $t.post('getTransferPreview', p, function (r) { $t.renderTransferPreview(r['resObject']); });
        });
        $m.on('click', '#trApply', function () {
            const p = params();
            const o = $t.data.trPreview;
            $.SHT.confirm('warning', $t.tr('TR_CONFIRM', o.ok, o.from.name, o.to.name, $t.trDate(o.date)), function () {
                $t.post('setTransfer', p, function (r) {
                    const res = r['resObject'];
                    $m.modal('hide');
                    let msg = r['resMsg'];
                    if (res.retimed) { msg += ' ' + $t.tr('TR_RETIMED', res.retimed); }
                    if (res.skipped.length) { msg += ' ' + $t.tr('TR_SKIPPED', res.skipped.map(function (x) { return x.firm + ': ' + x.reason; }).join(' · ')); }
                    $.fn.ntyi({ type: res.skipped.length ? 'warning' : 'information', layout: 'topRight', text: msg, timeout: 12000 });
                    $t.loadTransfers();
                    $t.loadStaff();
                });
            });
        });
        $m.on('hidden.bs.modal', function () { $(this).remove(); });
        if (fromId) { $('#trFrom').val(String(fromId)).trigger('change'); }
        $m.modal('show');
    },

    renderTransferPreview: function (o) {
        const $t = $.DLNFrame;
        $t.data.trPreview = o;
        let h = '<div class="kt-head">' + $t.tr('TR_PV_HEAD', $t.esc(o.from.name), $t.esc(o.to.name), $t.trDate(o.date), o.ok, o.visits, o.tasks) + '</div>';
        if (o.since !== o.date) { h += '<div class="kt-note kt-tr-warn">' + $t.esc($t.tr('TR_PAST', $t.trDate(o.since))) + '</div>'; }
        h += '<div class="kt-scroll"><table class="table table-sm kt-table"><thead><tr><th>' + $t.tr('TR_COL_FIRM') + '</th><th class="text-right">'
            + $t.tr('TR_COL_VISITS') + '</th><th class="text-right">' + $t.tr('TR_COL_TASKS') + '</th><th></th></tr></thead><tbody>';
        o.rows.forEach(function (r) {
            h += '<tr><td>' + $t.esc(r.firm) + '<small>' + $t.esc(r.district || '') + ' · ' + $t.esc($t.hazard(r.hazard)) + '</small></td>'
                + '<td class="text-right">' + r.visits + '</td><td class="text-right">' + r.tasks + '</td><td>'
                + (r.error ? '<span class="kt-tr-err"><i class="fas fa-ban"></i> ' + $t.esc(r.error) + '</span>'
                   : (r.warn ? '<span class="kt-tr-warn">' + $t.esc(r.warn) + '</span>' : '<i class="fas fa-check text-success"></i>'))
                + (r.started ? ' <span class="kt-tr-warn">' + $t.esc($t.tr('TR_STARTED', r.started)) + '</span>' : '') + '</td></tr>';
        });
        h += '</tbody></table></div>';
        $('#trPreview').html(h);
        $('#trApply').prop('disabled', !o.ok);
    },

    /** Başlangıçta devir kaydı: önceki görevli sistemde yok; mevcut göreve tarih + önceki kişinin adı */
    openPrevious: function () {
        const $t = $.DLNFrame;
        const staff = ($t.data.trStaff || []).filter(function (s) { return (s.role === 'UZMAN' || s.role === 'HEKIM') && s.firms > 0; });
        $('#trpModal').remove();
        $('body').append('<div class="modal fade" id="trpModal" tabindex="-1" data-backdrop="static"><div class="modal-dialog"><div class="modal-content">'
            + '<div class="modal-header"><h5 class="modal-title">' + $t.esc($t.tr('TR_PREV')) + '</h5></div><div class="modal-body">'
            + '<div class="kt-intro">' + $t.esc($t.tr('TR_PREV_HELP')) + '</div>'
            + '<label class="small mb-1">' + $t.esc($t.tr('TR_CURRENT')) + '</label><select class="form-control form-control-sm" id="trpStaff"><option value=""></option>'
            + staff.map(function (s) { return '<option value="' + s.staffId + '">' + $t.esc(s.name) + ' · ' + $t.esc($t.role(s.role, s.uzmanClass)) + '</option>'; }).join('') + '</select>'
            + '<label class="small mb-1 mt-2">' + $t.esc($t.tr('TR_FIRM')) + '</label><select class="form-control form-control-sm" id="trpFirm"></select>'
            + '<label class="small mb-1 mt-2">' + $t.esc($t.tr('TR_PREV_NAME')) + '</label><input type="text" maxlength="200" class="form-control form-control-sm" id="trpName">'
            + '<label class="small mb-1 mt-2">' + $t.esc($t.tr('TR_DATE')) + '</label><input type="date" class="form-control form-control-sm" id="trpDate">'
            + '<label class="small mb-1 mt-2">' + $t.esc($t.tr('TR_NOTE')) + '</label><input type="text" maxlength="500" class="form-control form-control-sm" id="trpNote">'
            + '</div><div class="modal-footer"><button type="button" class="btn btn-sm btn-default" data-dismiss="modal">' + $t.esc($t.tr('BTN_CLOSE')) + '</button>'
            + '<button type="button" class="btn btn-sm btn-primary" id="trpSave"><i class="fas fa-save"></i> ' + $t.esc($t.tr('TR_SAVE')) + '</button></div>'
            + '</div></div></div>');
        const $m = $('#trpModal');
        $m.on('change', '#trpStaff', function () {
            if (!this.value) { $('#trpFirm').empty(); return; }
            $t.post('getTransferFirms', { STAFF_ID: this.value }, function (r) {
                $('#trpFirm').html(r['resObject'].firms.map(function (x) {
                    return '<option value="' + x.assignId + '">' + $t.esc(x.firm) + (x.district ? ' · ' + $t.esc(x.district) : '') + '</option>';
                }).join(''));
            });
        });
        $m.on('click', '#trpSave', function () {
            $t.post('setTransferPrevious', { ASSIGN_ID: $('#trpFirm').val(), NAME: $('#trpName').val(), DATE: $('#trpDate').val(), NOTE: $('#trpNote').val() }, function (r) {
                $m.modal('hide');
                $.fn.ntyi({ type: 'information', layout: 'topRight', text: r['resMsg'] });
                $t.loadTransfers();
            });
        });
        $m.on('hidden.bs.modal', function () { $(this).remove(); });
        $m.modal('show');
    },

    cancelTransfer: function (id, firm) {
        const $t = $.DLNFrame;
        $.SHT.confirm('warning', $t.tr('TR_CANCEL_CONFIRM', firm), function () {
            $t.post('setTransferCancel', { TRANSFER_ID: id }, function (r) {
                $.fn.ntyi({ type: 'information', layout: 'topRight', text: r['resMsg'] });
                $t.loadTransfers();
                $t.loadStaff();
            });
        });
    },

    setStaffStatus: function (id, status) {
        const $t = $.DLNFrame;
        $t.post('setStaffStatus', { STAFF_ID: id, STATUS: status }, function (result) {
            $.fn.ntyi({ type: 'information', layout: 'topRight', text: result['resMsg'] });
            $t.data.staff.forEach(function (s) { if (s.staffId == id) { s.planStatus = status; } });
        });
    }
};
