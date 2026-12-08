/**
 * Biolab QMS — Uygunsuzluk ve düzeltici faaliyet (DÖF / CAPA)
 *
 * Herkes uygunsuzluk bildirir; kalite değerlendirir (kabul + sorumlu + termin ya da geçersiz); sorumlu kök nedeni yazıp
 * faaliyet planını kurar; faaliyet sorumluları tamamlar; son faaliyet bitince kayıt etkinlik doğrulamaya geçer ve kalite
 * etkiliyse kapatır, değilse yeni turla analize döndürür. Akış, yetki ve hesaplar sunucuda (php/qmsNc-1.0.0.php,
 * core/Qms/Nonconformities.php); ekran sunucunun söylediği "can" bayraklarına göre düğme gösterir.
 * Bildirimden gelen bağlantı ?ncId= ile ilgili kaydı açar.
 */
// Proxy klasörüne (public/lib/php/proxy) göre ekran PHP'sinin yolu. proxyPath lib.js'te site kökünden tanımlı.
const modulePath = 'app=../../../apps/biolab-qms/qms_nc/php/qmsNc-1.0.0@';

$(document).ready(function () {
    $.DLNFrame.init();
    if(workInFrame){
        $.DLN.LangManager.loadLanguageResource(['general.json','qms_nc/qmsNc-1.0.0.json']);
    }else {
        $.DLN.loginManager.checkLoginTimer($.DLN.loginManager, function () {
            $.DLN.LangManager.loadLanguageResource(['general.json','qms_nc/qmsNc-1.0.0.json']);
        });
    }
});

$.DLNFrame = {
    opt:{
        sources:    ['PROCESS', 'INTERNAL_AUDIT', 'EXTERNAL_AUDIT', 'COMPLAINT', 'EMPLOYEE', 'QC', 'EQA', 'DOCUMENTATION', 'TRAINING', 'OHS',
                     'INCIDENT', 'NEAR_MISS', 'SUPPLIER', 'OTHER'],
        severities: ['MINOR', 'MAJOR', 'CRITICAL'],
        steps:      ['REPORTED', 'ANALYSIS', 'ACTION', 'VERIFY', 'CLOSED'],
        chips:      ['ALL', 'OPEN', 'OVERDUE', 'STOPPED', 'REPORTED', 'ANALYSIS', 'ACTION', 'VERIFY', 'CLOSED', 'REJECTED'],
        verifyDays: 30
    },
    data:{
        lang:null,
        o:null,            // getOptions: users, departments, quality, viewAll, userId
        list:null,         // getList: rows, counts
        filter:'ALL',
        mine:false,
        search:'',
        currentId:null,
        d:null,            // açık kaydın ayrıntısı
        deepLinkId:null,
        docs:null,         // bağlanabilir dokümanlar (getDocuments), bir kez okunur
        actionId:null,     // faaliyet penceresi: düzenlenen faaliyet (boşsa yeni)
        completeId:null,
        evalMode:'accept',
        verifyMode:'Y'
    },

    init: function () {
        $.DLNFrame.setEvent();
    },

    setEvent: function () {
        const $t = $.DLNFrame;
        const $d = $t.data;
        const body = $('body');
        body.off('.lang');
        body.off('langLoaded.lang');
        body.on('langLoaded.lang', function () {
            $d.lang = getLangDatas();
            $.DLN.LangManager.setLanguageTemplate($(document));
            const id = parseInt(new URLSearchParams(window.location.search).get('ncId'), 10);
            $d.deepLinkId = id > 0 ? id : null;
            $t.loadOptions();
        });

        $('#btnRefresh').click(function () { $t.loadList(); if ($d.currentId) { $t.openDetail($d.currentId); } });
        $('#btnExcel').click(function () { $t.excel(); });
        $('#btnNew').click(function () { $t.openNew(); });
        $('#searchField').on('input', function () { $d.search = $.trim($(this).val()); clearTimeout($t.searchTimer); $t.searchTimer = setTimeout($t.loadList, 250); });
        $('#onlyMine').on('change', function () { $d.mine = this.checked; $t.loadList(); });
        $('#chips').on('click', '.nc-chip', function () { $d.filter = $(this).data('filter'); $t.loadList(); });
        $('#list').on('click', '.nc-item', function () { $t.openDetail($(this).data('id')); });

        // Ayrıntıdaki düğmeler (içerik yeniden çizildiği için belge düzeyinde)
        const $det = $('#detail');
        $det.on('click', '.js-evaluate', function () { $t.openEvaluate(); });
        $det.on('click', '.js-reassign', function () { $t.openOwner(); });
        $det.on('click', '.js-reopen', function () { $t.openReopen(); });
        $det.on('click', '.js-save-analysis', function () { $t.saveAnalysis(); });
        $det.on('click', '.js-add-action', function () { $t.openAction(null); });
        $det.on('click', '.js-edit-action', function () { $t.openAction($(this).data('id')); });
        $det.on('click', '.js-del-action', function () { $t.deleteAction($(this).data('id')); });
        $det.on('click', '.js-start', function () { $t.startPlan(); });
        $det.on('click', '.js-complete', function () { $t.openComplete($(this).data('id')); });
        $det.on('click', '.js-verify', function () { $t.openVerify(); });
        $det.on('click', '.js-save-assessment', function () { $t.saveAssessment(); });
        $det.on('click', '.js-add-doc', function () { $t.openDoc(); });
        $det.on('click', '.js-del-doc', function () { $t.deleteDoc($(this).data('id')); });
        // Seçenek düğmeleri (yeniden tıklayınca seçim kalkar = belirtilmedi); bağlı alanlar aç / kapanır
        $(document).on('click', '.nc-seg button', function () {
            const $b = $(this);
            const $seg = $b.closest('.nc-seg');
            const was = $b.hasClass('active');
            $seg.find('button').removeClass('active');
            if (!was && !$seg.is('#VF_RECUR')) { $b.addClass('active'); }
            if ($seg.is('#VF_RECUR')) { $b.addClass('active'); }
            $t.syncAssessment($seg.closest('.nc-assess'));
        });
        $('#btnDocSave').click(function () { $t.saveDoc(); });

        $('#btnNewSave').click(function () { $t.saveNew(); });
        $('#btnEvalSave').click(function () { $t.saveEvaluate(); });
        $('#btnOwnerSave').click(function () { $t.saveOwner(); });
        $('#btnReopenSave').click(function () { $t.saveReopen(); });
        $('#btnActionSave').click(function () { $t.saveAction(); });
        $('#btnCompleteSave').click(function () { $t.saveComplete(); });
        $('#btnVerifySave').click(function () { $t.saveVerify(); });
        $('#evalMode').on('click', '.btn', function () { $t.setEvalMode($(this).data('mode')); });
        $('#verifyMode').on('click', '.btn', function () { $t.setVerifyMode($(this).data('mode')); });
    },

    /* ---------------- Yükleme ---------------- */

    loadOptions: function () {
        const $t = $.DLNFrame;
        $t.request('getOptions', {}, function (result) {
            $t.data.o = result['resObject'];
            $('#mineWrap').prop('hidden', !$t.data.o.viewAll);   // yalnızca her şeyi görenler için "Bana ait" anlamlı
            $t.loadList(function () {
                if ($t.data.deepLinkId) { $t.openDetail($t.data.deepLinkId); $t.data.deepLinkId = null; }
            });
        });
    },

    loadList: function (done) {
        const $t = $.DLNFrame;
        const $d = $t.data;
        $t.request('getList', { STATUS: $d.filter === 'ALL' ? '' : $d.filter, MINE: $d.mine ? 'Y' : '', Q: $d.search }, function (result) {
            $d.list = result['resObject'];
            $t.renderChips();
            $t.renderList();
            if (typeof done === 'function') { done(); }
        }, true);
    },

    openDetail: function (id) {
        const $t = $.DLNFrame;
        $t.request('getDetail', { NC_ID: id }, function (result) {
            $t.data.currentId = id;
            $t.data.d = result['resObject'];
            $t.renderList();
            $t.renderDetail();
        });
    },

    // Yazma sonrası: liste ve açık kayıt yenilenir
    reload: function (id) {
        const $t = $.DLNFrame;
        $t.loadList();
        $t.openDetail(id || $t.data.currentId);
    },

    /* ---------------- Liste ---------------- */

    renderChips: function () {
        const $t = $.DLNFrame;
        const $d = $t.data;
        const L = $d.lang;
        const c = ($d.list || {}).counts || {};
        const $box = $('#chips').empty();
        $t.opt.chips.forEach(function (k) {
            const n = c[k];
            $box.append($('<button type="button" class="nc-chip">').toggleClass('active', $d.filter === k).toggleClass('is-bad', (k === 'OVERDUE' || k === 'STOPPED') && n > 0).attr('data-filter', k)
                .append(document.createTextNode(L['CHIP_' + k]), n === undefined ? null : $('<span class="n">').text(n)));
        });
    },

    renderList: function () {
        const $t = $.DLNFrame;
        const $d = $t.data;
        const L = $d.lang;
        const rows = ($d.list || {}).rows || [];
        const $box = $('#list').empty();
        if (!rows.length) {
            $box.append($('<div class="nc-empty">').append($('<i class="fas fa-check-double">'), $('<div>').text(L['LIST_EMPTY'])));
            return;
        }
        rows.forEach(function (r) {
            const $item = $('<div class="nc-item">').attr('data-id', r.ncId).toggleClass('is-current', r.ncId === $d.currentId).toggleClass('is-late', r.overdue && r.status !== 'CLOSED' && r.status !== 'REJECTED');
            const $badges = $('<div>').append($('<span class="nc-badge">').addClass('st-' + r.status).text(L['ST_' + r.status]), ' ',
                $('<span class="nc-badge">').addClass('sev-' + r.severity).text(L['SEV_' + r.severity]));
            if (r.overdue && r.status !== 'CLOSED' && r.status !== 'REJECTED') {
                $badges.append(' ', $('<span class="nc-badge nc-late">').text(L['OVERDUE']));
            }
            if (r.stopped) {
                $badges.append(' ', $('<span class="nc-badge nc-late">').append($('<i class="fas fa-pause-circle mr-1">'), document.createTextNode(L['STOPPED'])));
            }
            const $meta = $('<div class="meta">').append(
                $('<span>').append($('<i class="fas fa-building mr-1">'), document.createTextNode(r.departmentName)),
                $('<span>').append($('<i class="fas fa-user mr-1">'), document.createTextNode(r.ownerName || ('— ' + L['NO_OWNER']))),
                r.dueDate ? $('<span>').append($('<i class="far fa-calendar mr-1">'), document.createTextNode($t.fmtDate(r.dueDate))) : null);
            $item.append($('<div class="d-flex justify-content-between align-items-center">').append($('<span class="no">').text(r.ncNo), $badges),
                $('<div class="ttl">').text(r.title), $meta);
            if (r.actions) {
                $item.append($('<div class="nc-progress">').append($('<i>').css('width', Math.round(r.actionsDone * 100 / r.actions) + '%')));
            }
            $box.append($item);
        });
    },

    /* ---------------- Ayrıntı ---------------- */

    renderDetail: function () {
        const $t = $.DLNFrame;
        const $d = $t.data;
        const L = $d.lang;
        const d = $d.d;
        const can = d.can;
        const $c = $('#detail').empty();
        $('#detailEmpty').prop('hidden', true);
        $c.prop('hidden', false);

        // Başlık
        const $head = $('<div>').append($('<div class="d-flex flex-wrap align-items-center" style="gap:6px">').append(
            $('<span class="nc-title">').text(d.ncNo),
            $('<span class="nc-badge">').addClass('st-' + d.status).text(L['ST_' + d.status]),
            $('<span class="nc-badge">').addClass('sev-' + d.severity).text(L['SEV_' + d.severity]),
            d.overdue ? $('<span class="nc-badge nc-late">').text(L['OVERDUE']) : null,
            d.round > 1 ? $('<span class="nc-badge st-ANALYSIS">').text($t.fmt(L['ROUND'], d.round)) : null),
            $('<div class="nc-title mt-1" style="font-weight:600">').text(d.title));
        $c.append($head);
        if (d.serviceStopped) {
            $c.append($('<div class="nc-banner">').append($('<b>').append($('<i class="fas fa-pause-circle mr-1">'), document.createTextNode(L['STOP_BANNER'])),
                document.createTextNode(d.stopReason || '')));
        }

        // Aşamalar
        const steps = $t.opt.steps;
        const $steps = $('<div class="nc-steps">');
        if (d.status === 'REJECTED') {
            $steps.append($('<div class="nc-step bad">').text(L['ST_REJECTED']));
        } else {
            const cur = steps.indexOf(d.status);
            steps.forEach(function (s, i) {
                $steps.append($('<div class="nc-step">').toggleClass('done', i < cur || d.status === 'CLOSED').toggleClass('now', i === cur && d.status !== 'CLOSED').text(L['ST_' + s]));
            });
        }
        $c.append($steps);

        // Alanlar
        const field = function (label, value) { return $('<div class="nc-field">').append($('<label>').text(label), $('<div>').text(value || '—')); };
        $c.append($('<div class="nc-grid">').append(
            field(L['F_SOURCE'], L['SRC_' + d.source]), field(L['F_DEPARTMENT'], d.departmentName), field(L['F_DETECTED'], $t.fmtDate(d.detectedDate)),
            field(L['F_REPORTER'], d.reporterName), field(L['F_OWNER'], d.ownerName), field(L['F_DUE'], $t.fmtDate(d.dueDate)),
            d.verifyDueDate ? field(L['F_VERIFY_DUE'], $t.fmtDate(d.verifyDueDate)) : null));

        // Tanım
        $c.append($t.block('fa-align-left', L['F_DESCRIPTION'], $('<div class="nc-text">').text(d.description)));
        if (d.status === 'REJECTED') {
            $c.append($t.block('fa-ban', L['F_REJECT_REASON'], $('<div class="nc-text">').text(d.rejectReason || '—')));
        }

        // Risk ve etki (FR18): yetkilide düzenlenebilir
        $c.append($t.renderAssessment(d));

        // Düzeltme ve kök neden: yetkilide düzenlenebilir
        if (can.analyze) {
            const $corr = $('<textarea class="form-control form-control-sm js-correction" rows="2" maxlength="2000">').val(d.correction || '');
            const $root = $('<textarea class="form-control form-control-sm js-root" rows="4" maxlength="2000">').val(d.rootCause || '');
            $c.append($t.block('fa-first-aid', L['F_CORRECTION'], $corr),
                $t.block('fa-search', L['F_ROOT_CAUSE'], $root, $('<div class="nc-hint mb-1">').text(L['F_ROOT_CAUSE_HINT'])),
                $('<div class="mt-2">').append($('<button type="button" class="btn btn-sm btn-default js-save-analysis">').append($('<i class="fas fa-save">'), document.createTextNode(' ' + L['BTN_SAVE_ANALYSIS']))));
        } else {
            $c.append($t.block('fa-first-aid', L['F_CORRECTION'], $('<div class="nc-text">').toggleClass('muted', !d.correction).text(d.correction || L['NONE'])));
            if (d.status !== 'REPORTED' && d.status !== 'REJECTED') {
                $c.append($t.block('fa-search', L['F_ROOT_CAUSE'], $('<div class="nc-text">').toggleClass('muted', !d.rootCause).text(d.rootCause || L['NONE'])));
            }
        }

        // Faaliyetler
        if (d.status !== 'REPORTED' && d.status !== 'REJECTED') {
            $c.append($t.renderActions(d));
        }

        // Revize edilecek / yeni hazırlanacak dokümanlar
        if (d.status !== 'REPORTED' && d.status !== 'REJECTED') {
            $c.append($t.renderDocuments(d));
        }

        // Etkinlik doğrulama
        if (d.status === 'VERIFY' || d.effective) {
            const $v = $('<div class="nc-verify">');
            if (d.effective) {
                $v.append($('<b>').text(d.effective === 'Y' ? L['VERIFY_DONE_Y'] : L['VERIFY_DONE_N']),
                    $('<div>').text(L['F_RECURRED'] + ' ' + (d.recurred === 'Y' ? L['YES'] : L['NO'])), $('<div>').text(d.verifyNote || ''));
            } else {
                $v.append($('<b>').text(L['VERIFY_WAITING']), $('<div class="nc-hint">').text($t.fmt(L['VERIFY_WAITING_NOTE'], $t.fmtDate(d.verifyDueDate))));
            }
            $c.append($t.block('fa-clipboard-check', L['VERIFY_TITLE'], $v));
        }

        // Kapanış
        if (d.closedAt) {
            $c.append($('<div class="nc-hint mt-2">').text($t.fmt(L['CLOSED_AT'], d.closedAt)));
        }

        // Aşamaya göre ana düğme
        const $bar = $('<div class="nc-bar">');
        if (can.evaluate) {
            $bar.append($('<button type="button" class="btn btn-sm btn-primary js-evaluate">').append($('<i class="fas fa-clipboard-check">'), document.createTextNode(' ' + L['BTN_EVALUATE'])));
        }
        if (can.reassign) {
            $bar.append($('<button type="button" class="btn btn-sm btn-default js-reassign">').append($('<i class="fas fa-user-edit">'), document.createTextNode(' ' + L['BTN_REASSIGN'])));
        }
        if (can.reopen) {
            $bar.append($('<button type="button" class="btn btn-sm btn-primary js-reopen">').append($('<i class="fas fa-undo-alt">'), document.createTextNode(' ' + L['BTN_REOPEN'])));
        }
        if (can.verify) {
            $bar.append($('<button type="button" class="btn btn-sm btn-primary js-verify">').append($('<i class="fas fa-check-double">'), document.createTextNode(' ' + L['BTN_VERIFY'])));
        }
        if ($bar.children().length) { $c.append($bar); }

        // Zaman çizelgesi
        const $tl = $('<ul class="nc-timeline">');
        d.log.forEach(function (l) {
            $tl.append($('<li>').append($('<b>').text(L['EV_' + l.event] || l.event), l.note ? document.createTextNode(' · ' + l.note) : null,
                $('<div class="t">').text(l.at + (l.userName ? ' · ' + l.userName : ''))));
        });
        $c.append($t.block('fa-history', L['TIMELINE'], $tl));
    },

    block: function (icon, title) {
        const $b = $('<div class="nc-block">').append($('<h6>').append($('<i class="fas">').addClass(icon).css('color', '#98a2b3'), document.createTextNode(title)));
        for (let i = 2; i < arguments.length; i++) { $b.append(arguments[i]); }
        return $b;
    },

    renderActions: function (d) {
        const $t = $.DLNFrame;
        const $dd = $t.data;
        const L = $dd.lang;
        const can = d.can;
        const quality = $dd.o.quality;
        const owner = d.ownerId === $dd.o.userId;
        const $wrap = $('<div class="nc-block">').append($('<h6>').append($('<i class="fas fa-tasks">').css('color', '#98a2b3'), document.createTextNode(L['ACTIONS_TITLE'])));
        if (!d.actions.length) {
            $wrap.append($('<div class="nc-text muted">').text(L['NO_ACTIONS']));
        } else {
            const $tb = $('<tbody>');
            let lastRound = null;
            d.actions.forEach(function (a) {
                if (d.round > 1 && a.round !== lastRound) {
                    lastRound = a.round;
                    $tb.append($('<tr class="round-sep">').append($('<td colspan="5">').text($t.fmt(L['ROUND'], a.round) + (a.round < d.round ? ' · ' + L['ROUND_PREVIOUS'] : ''))));
                }
                const current = a.round === d.round;
                const $st = a.status === 'DONE'
                    ? $('<span class="nc-badge st-CLOSED">').text(L['ACT_DONE'])
                    : $('<span class="nc-badge">').addClass(a.overdue ? 'nc-late' : 'st-ANALYSIS').text(a.overdue ? L['OVERDUE'] : L['ACT_OPEN']);
                const $btns = $('<td class="text-right text-nowrap">');
                if (a.status === 'OPEN' && current) {
                    if (can.complete && (a.mine || quality || owner)) {
                        $btns.append($('<button type="button" class="btn btn-sm btn-success js-complete">').attr('data-id', a.actionId).append($('<i class="fas fa-check">'), document.createTextNode(' ' + L['BTN_COMPLETE'])), ' ');
                    }
                    if (can.plan) {
                        $btns.append($('<button type="button" class="btn btn-sm btn-outline-secondary js-edit-action">').attr({ 'data-id': a.actionId, title: L['BTN_EDIT'] }).append($('<i class="fas fa-pen">')), ' ',
                            $('<button type="button" class="btn btn-sm btn-outline-danger js-del-action">').attr({ 'data-id': a.actionId, title: L['BTN_DELETE'] }).append($('<i class="fas fa-trash-alt">')));
                    }
                }
                $tb.append($('<tr>').append(
                    $('<td>').append($('<span class="nc-type">').addClass(a.type).text(L['TYPE_' + a.type])),
                    $('<td>').append(document.createTextNode(a.description),
                        a.resourceNeed ? $('<div class="nc-done-note">').text(L['F_RESOURCE'] + ': ' + a.resourceNeed) : null,
                        a.status === 'DONE' ? $('<div class="nc-done-note">').text(a.doneAt + ' · ' + (a.doneByName || '') + ' · ' + a.doneNote) : null),
                    $('<td class="text-nowrap">').text(a.responsibleName),
                    $('<td class="text-nowrap">').append(document.createTextNode($t.fmtDate(a.dueDate)), '<br>', $st),
                    $btns));
            });
            $wrap.append($('<div class="table-responsive">').append($('<table class="nc-actions">').append(
                $('<thead>').append($('<tr>').append($('<th>').text(L['COL_TYPE']), $('<th>').text(L['COL_ACTION']), $('<th>').text(L['COL_RESPONSIBLE']), $('<th>').text(L['COL_DUE']), $('<th>'))), $tb)));
        }
        const $bar = $('<div class="nc-bar">');
        if (can.plan) {
            $bar.append($('<button type="button" class="btn btn-sm btn-default js-add-action">').append($('<i class="fas fa-plus">'), document.createTextNode(' ' + L['BTN_ADD_ACTION'])));
        }
        if (d.status === 'ANALYSIS' && can.plan) {
            $bar.append($('<button type="button" class="btn btn-sm btn-primary js-start">').prop('disabled', !can.start)
                .attr('title', can.start ? '' : L['START_HINT']).append($('<i class="fas fa-play">'), document.createTextNode(' ' + L['BTN_START'])));
            if (!can.start) { $bar.append($('<span class="nc-hint align-self-center">').text(L['START_HINT'])); }
        }
        $wrap.append($bar);
        return $wrap;
    },

    /* ---------------- Yeni bildirim ---------------- */

    openNew: function () {
        const $t = $.DLNFrame;
        const $d = $t.data;
        const L = $d.lang;
        $('#NC_TITLE, #NC_DESCRIPTION, #NC_CORRECTION').val('');
        $('#NC_DETECTED').val($t.today());
        $t.fillSelect($('#NC_SOURCE'), $t.opt.sources.map(function (s) { return { id: s, text: L['SRC_' + s] }; }), $('#modalNew'), 'PROCESS');
        $t.fillSelect($('#NC_SEVERITY'), $t.opt.severities.map(function (s) { return { id: s, text: L['SEV_' + s] }; }), $('#modalNew'), 'MINOR');
        $t.fillSelect($('#NC_DEPARTMENT'), $d.o.departments, $('#modalNew'), null, true);
        $('#newAssessment').empty().append($t.buildAssessment({}, false));
        $('#modalNew').modal('show');
    },

    saveNew: function () {
        const $t = $.DLNFrame;
        const L = $t.data.lang;
        const data = {
            TITLE: $.trim($('#NC_TITLE').val()), DESCRIPTION: $.trim($('#NC_DESCRIPTION').val()), SOURCE: $('#NC_SOURCE').val(), SEVERITY: $('#NC_SEVERITY').val(),
            DEPARTMENT_ID: $('#NC_DEPARTMENT').val(), DETECTED_DATE: $('#NC_DETECTED').val(), CORRECTION: $.trim($('#NC_CORRECTION').val())
        };
        $.extend(data, $t.readAssessment($('#newAssessment .nc-assess')));
        if (data.STOP_ANALYSIS === 'Y' && !data.STOP_REASON) { $t.warn(L['ERR_STOP_REASON_REQUIRED']); return; }
        if (data.PATIENT_INFORMED === 'Y' && !data.PATIENT_INFORMER) { $t.warn(L['ERR_INFORMER_REQUIRED']); return; }
        if (!data.TITLE || !data.DESCRIPTION || !data.DEPARTMENT_ID || !data.DETECTED_DATE) {
            $t.warn(L['ERR_NEW_INPUT']);
            return;
        }
        $t.request('setNc', data, function (result) {
            $('#modalNew').modal('hide');
            $.fn.ntyi({ type: 'information', layout: 'topRight', text: result['resMsg'] });
            $t.data.filter = 'ALL';
            $t.reload(result['resObject']['NC_ID']);
        });
    },

    /* ---------------- Değerlendirme ---------------- */

    openEvaluate: function () {
        const $t = $.DLNFrame;
        const $d = $t.data;
        $t.fillSelect($('#EV_OWNER'), $d.o.users, $('#modalEvaluate'), null, true);
        const due = new Date(); due.setDate(due.getDate() + 30);
        $('#EV_DUE').val($t.isoDate(due));
        $('#EV_REASON').val('');
        $t.setEvalMode('accept');
        $('#modalEvaluate').modal('show');
    },

    setEvalMode: function (mode) {
        $.DLNFrame.data.evalMode = mode;
        $('#evalMode .btn').removeClass('active').filter('[data-mode="' + mode + '"]').addClass('active');
        $('#evalAccept').prop('hidden', mode !== 'accept');
        $('#evalReject').prop('hidden', mode !== 'reject');
    },

    saveEvaluate: function () {
        const $t = $.DLNFrame;
        const L = $t.data.lang;
        const accept = $t.data.evalMode === 'accept';
        const data = { NC_ID: $t.data.currentId, ACCEPT: accept ? 'Y' : 'N', OWNER_ID: $('#EV_OWNER').val(), DUE_DATE: $('#EV_DUE').val(), REASON: $.trim($('#EV_REASON').val()) };
        if (accept && (!data.OWNER_ID || !data.DUE_DATE)) { $t.warn(L['ERR_EVAL_INPUT']); return; }
        if (!accept && !data.REASON) { $t.warn(L['ERR_REJECT_REASON']); return; }
        $t.request('setEvaluate', data, function (result) {
            $('#modalEvaluate').modal('hide');
            $.fn.ntyi({ type: 'information', layout: 'topRight', text: result['resMsg'] });
            $t.reload();
        });
    },

    /* ---------------- Sorumluyu değiştir / geçersizi yeniden aç ---------------- */

    openOwner: function () {
        const $t = $.DLNFrame;
        const $d = $t.data;
        const cur = $d.d;
        $('#ownerCurrent').text($t.fmt($d.lang['REASSIGN_CURRENT'], cur.ownerName || '—', $t.fmtDate(cur.dueDate) || '—'));
        // Mevcut sorumlu listede yok: aynı kişi seçilemez
        $t.fillSelect($('#OW_OWNER'), $d.o.users.filter(function (u) { return u.id !== cur.ownerId; }), $('#modalOwner'), null, true);
        $('#OW_DUE').val('');
        $('#OW_REASON').val('');
        $('#modalOwner').modal('show');
    },

    saveOwner: function () {
        const $t = $.DLNFrame;
        const L = $t.data.lang;
        const data = { NC_ID: $t.data.currentId, OWNER_ID: $('#OW_OWNER').val(), DUE_DATE: $('#OW_DUE').val(), REASON: $.trim($('#OW_REASON').val()) };
        if (!data.OWNER_ID) { $t.warn(L['ERR_EVAL_INPUT']); return; }
        if (!data.REASON) { $t.warn(L['ERR_CHANGE_REASON']); return; }
        $t.request('setOwner', data, function (result) {
            $('#modalOwner').modal('hide');
            $.fn.ntyi({ type: 'information', layout: 'topRight', text: result['resMsg'] });
            $t.reload();
        });
    },

    openReopen: function () {
        const $t = $.DLNFrame;
        const $d = $t.data;
        $('#reopenPrevious').text($d.lang['F_REJECT_REASON'] + ': ' + ($d.d.rejectReason || '—'));
        $('#RO_REASON').val('');
        $('#modalReopen').modal('show');
    },

    saveReopen: function () {
        const $t = $.DLNFrame;
        const reason = $.trim($('#RO_REASON').val());
        if (!reason) { $t.warn($t.data.lang['ERR_CHANGE_REASON']); return; }
        $t.request('setReopen', { NC_ID: $t.data.currentId, REASON: reason }, function (result) {
            $('#modalReopen').modal('hide');
            $.fn.ntyi({ type: 'information', layout: 'topRight', text: result['resMsg'] });
            $t.data.filter = 'ALL';
            $t.reload();
        });
    },

    /* ---------------- Analiz ve plan ---------------- */

    saveAnalysis: function () {
        const $t = $.DLNFrame;
        $t.request('setAnalysis', { NC_ID: $t.data.currentId, ROOT_CAUSE: $.trim($('#detail .js-root').val()), CORRECTION: $.trim($('#detail .js-correction').val()) }, function (result) {
            $.fn.ntyi({ type: 'information', layout: 'topRight', text: result['resMsg'] });
            $t.reload();
        });
    },

    openAction: function (actionId) {
        const $t = $.DLNFrame;
        const $d = $t.data;
        const L = $d.lang;
        const a = actionId ? $d.d.actions.filter(function (x) { return x.actionId === actionId; })[0] : null;
        $d.actionId = a ? a.actionId : null;
        $('#modalActionLabel').text(a ? L['ACTION_EDIT_TITLE'] : L['ACTION_ADD_TITLE']);
        $t.fillSelect($('#AC_TYPE'), ['CORRECTIVE', 'PREVENTIVE'].map(function (s) { return { id: s, text: L['TYPE_' + s] }; }), $('#modalAction'), a ? a.type : 'CORRECTIVE');
        $t.fillSelect($('#AC_RESPONSIBLE'), $d.o.users, $('#modalAction'), a ? a.responsibleId : null, true);
        $('#AC_DESCRIPTION').val(a ? a.description : '');
        $('#AC_RESOURCE').val(a ? (a.resourceNeed || '') : '');
        const due = new Date(); due.setDate(due.getDate() + 14);
        $('#AC_DUE').val(a ? a.dueDate : $t.isoDate(due));
        $('#modalAction').modal('show');
    },

    saveAction: function () {
        const $t = $.DLNFrame;
        const $d = $t.data;
        const data = { NC_ID: $d.currentId, ACTION_ID: $d.actionId || '', ACTION_TYPE: $('#AC_TYPE').val(), DESCRIPTION: $.trim($('#AC_DESCRIPTION').val()),
                       RESPONSIBLE_ID: $('#AC_RESPONSIBLE').val(), DUE_DATE: $('#AC_DUE').val(), RESOURCE_NEED: $.trim($('#AC_RESOURCE').val()) };
        if (!data.DESCRIPTION || !data.RESPONSIBLE_ID || !data.DUE_DATE) { $t.warn($d.lang['ERR_ACTION_INPUT']); return; }
        $t.request('setAction', data, function (result) {
            $('#modalAction').modal('hide');
            $.fn.ntyi({ type: 'information', layout: 'topRight', text: result['resMsg'] });
            $t.reload();
        });
    },

    deleteAction: function (id) {
        const $t = $.DLNFrame;
        const L = $t.data.lang;
        $.fn.nty({
            type: 'information', text: L['CONFIRM_DELETE_ACTION'],
            buttons: [
                { text: L['BTN_YES_TEXT'], onClick: function ($noty) {
                    $noty.close();
                    $t.request('deleteAction', { ACTION_ID: id }, function (result) {
                        $.fn.ntyi({ type: 'information', layout: 'topRight', text: result['resMsg'] });
                        $t.reload();
                    });
                } },
                { text: L['BTN_NO_TEXT'] }
            ]
        });
    },

    startPlan: function () {
        const $t = $.DLNFrame;
        const L = $t.data.lang;
        $.fn.nty({
            type: 'information', text: L['CONFIRM_START'],
            buttons: [
                { text: L['BTN_YES_TEXT'], onClick: function ($noty) {
                    $noty.close();
                    $t.request('setStart', { NC_ID: $t.data.currentId }, function (result) {
                        $.fn.ntyi({ type: 'information', layout: 'topRight', text: result['resMsg'] });
                        $t.reload();
                    });
                } },
                { text: L['BTN_NO_TEXT'] }
            ]
        });
    },

    /* ---------------- Faaliyet tamamlama ve doğrulama ---------------- */

    openComplete: function (id) {
        const $t = $.DLNFrame;
        const $d = $t.data;
        const a = $d.d.actions.filter(function (x) { return x.actionId === id; })[0];
        $d.completeId = id;
        $('#completeAction').text(a ? a.description : '');
        $('#CP_NOTE').val('');
        $('#modalComplete').modal('show');
    },

    saveComplete: function () {
        const $t = $.DLNFrame;
        const note = $.trim($('#CP_NOTE').val());
        if (!note) { $t.warn($t.data.lang['ERR_DONE_NOTE']); return; }
        $t.request('setComplete', { ACTION_ID: $t.data.completeId, NOTE: note }, function (result) {
            $('#modalComplete').modal('hide');
            $.fn.ntyi({ type: 'information', layout: 'topRight', text: result['resMsg'] });
            $t.reload();
        });
    },

    openVerify: function () {
        const $t = $.DLNFrame;
        $('#VF_NOTE').val('');
        $('#VF_RECUR button').removeClass('active').filter('[data-value="N"]').addClass('active');
        $t.setVerifyMode('Y');
        $('#modalVerify').modal('show');
    },

    setVerifyMode: function (mode) {
        const L = $.DLNFrame.data.lang;
        $.DLNFrame.data.verifyMode = mode;
        $('#verifyMode .btn').removeClass('active').filter('[data-mode="' + mode + '"]').addClass('active');
        $('#verifyHint').text(mode === 'Y' ? L['VERIFY_HINT_Y'] : L['VERIFY_HINT_N']);
    },

    saveVerify: function () {
        const $t = $.DLNFrame;
        const $d = $t.data;
        const note = $.trim($('#VF_NOTE').val());
        if ($d.verifyMode === 'N' && !note) { $t.warn($d.lang['ERR_VERIFY_NOTE']); return; }
        const recur = $('#VF_RECUR button.active').data('value') || 'N';
        if ($d.verifyMode === 'Y' && recur === 'Y') { $t.warn($d.lang['ERR_EFFECTIVE_RECURRED']); return; }
        $t.request('setVerify', { NC_ID: $d.currentId, EFFECTIVE: $d.verifyMode, RECURRED: recur, NOTE: note }, function (result) {
            $('#modalVerify').modal('hide');
            $.fn.ntyi({ type: 'information', layout: 'topRight', text: result['resMsg'] });
            $t.reload();
        });
    },

    /* ---------------- Risk ve etki (FR18) ---------------- */

    // Seçenek düğmeleri: values [[değer, etiket, sınıf]], seçili değer
    seg: function (name, values, current) {
        const $s = $('<div class="nc-seg">').attr('data-name', name);
        values.forEach(function (v) {
            $s.append($('<button type="button">').addClass(v[2] || '').toggleClass('active', current === v[0]).attr('data-value', v[0]).text(v[1]));
        });
        return $s;
    },

    // Risk ve etki formu (yeni bildirimde ve kayıtta aynı): v = kayıt alanları, restart = yeniden başlatma alanı gösterilsin mi
    buildAssessment: function (v, restart) {
        const $t = $.DLNFrame;
        const L = $t.data.lang;
        const lv = function (k) { return [k, L['LV_' + k], k === 'HIGH' ? 'is-warn' : (k === 'LOW' ? 'is-ok' : '')]; };
        const yes = [['Y', L['YES'], 'is-warn'], ['N', L['NO'], 'is-ok']];
        const field = function (label, $el, cls) { return $('<div>').addClass(cls || '').append($('<label>').text(label), $el); };
        const $f = $('<div class="nc-assess">').attr('data-restart', restart ? '1' : '');
        $f.append(
            field(L['F_RISK_HARM'], $t.seg('harm', [lv('HIGH'), lv('LOW')], v.riskHarm)),
            field(L['F_RISK_RECURRENCE'], $t.seg('recurrence', [lv('HIGH'), lv('LOW')], v.riskRecurrence)),
            field(L['F_RISK_IMPACT'], $t.seg('impact', [lv('HIGH'), lv('LIMITED'), lv('LOW')], v.riskImpact)),
            field(L['F_PROCESSES'], $('<input type="text" class="form-control form-control-sm" data-name="processes" maxlength="500" autocomplete="off">').val(v.processes || ''), 'wide'),
            field(L['F_MEASURES'], $('<textarea class="form-control form-control-sm" data-name="measures" rows="2" maxlength="2000">').val(v.measures || ''), 'wide'),
            field(L['F_STOP'], $t.seg('stop', yes, v.stop)),
            field(L['F_STOP_REASON'], $('<textarea class="form-control form-control-sm" data-name="stopReason" rows="2" maxlength="1000">').val(v.stopReason || ''), 'wide js-stop'),
            field(L['F_RESTART_AT'], $('<input type="datetime-local" class="form-control form-control-sm" data-name="restartAt">').val(v.restartAt || ''), 'js-stop js-restart'),
            field(L['F_PATIENT'], $t.seg('patientInformed', [['N', L['NO'], 'is-warn'], ['Y', L['YES'], 'is-ok']], v.patientInformed)),
            field(L['F_INFORMER'], $('<input type="text" class="form-control form-control-sm" data-name="patientInformer" maxlength="150" autocomplete="off">').val(v.patientInformer || ''), 'js-informer'));
        $t.syncAssessment($f);
        return $f;
    },

    // Bağlı alanlar: gerekçe ve yeniden başlatma yalnızca "durduruldu"da, bilgilendiren yalnızca "bilgilendirildi"de görünür
    syncAssessment: function ($f) {
        if (!$f || !$f.length) { return; }
        const stop = $f.find('[data-name="stop"] button.active').data('value') === 'Y';
        const informed = $f.find('[data-name="patientInformed"] button.active').data('value') === 'Y';
        $f.find('.js-stop').prop('hidden', !stop);
        $f.find('.js-restart').prop('hidden', !stop || !$f.attr('data-restart'));
        $f.find('.js-informer').prop('hidden', !informed);
    },

    // Formdan POST alanları
    readAssessment: function ($f) {
        const seg = function (n) { return $f.find('[data-name="' + n + '"] button.active').data('value') || ''; };
        const val = function (n) { return $.trim($f.find('[data-name="' + n + '"]').val() || ''); };
        const stop = seg('stop');
        const informed = seg('patientInformed');
        return {
            RISK_HARM: seg('harm'), RISK_RECURRENCE: seg('recurrence'), RISK_IMPACT: seg('impact'),
            PROCESSES: val('processes'), MEASURES: val('measures'),
            STOP_ANALYSIS: stop, STOP_REASON: stop === 'Y' ? val('stopReason') : '', RESTART_AT: stop === 'Y' ? val('restartAt') : '',
            PATIENT_INFORMED: informed, PATIENT_INFORMER: informed === 'Y' ? val('patientInformer') : ''
        };
    },

    // Kayıttaki risk ve etki bölümü: yetkiliye düzenlenebilir, diğerlerine salt okunur özet
    renderAssessment: function (d) {
        const $t = $.DLNFrame;
        const L = $t.data.lang;
        if (d.can.assess) {
            const $f = $t.buildAssessment(d, true);
            return $t.block('fa-shield-alt', L['RISK_TITLE'], $f,
                $('<div class="mt-2">').append($('<button type="button" class="btn btn-sm btn-default js-save-assessment">').append($('<i class="fas fa-save">'), document.createTextNode(' ' + L['BTN_SAVE_ASSESSMENT']))));
        }
        const lvl = function (k) { return k ? L['LV_' + k] : L['NOT_STATED']; };
        const yn = function (k) { return k === 'Y' ? L['YES'] : (k === 'N' ? L['NO'] : L['NOT_STATED']); };
        const field = function (label, value) { return $('<div class="nc-field">').append($('<label>').text(label), $('<div>').text(value || '—')); };
        return $t.block('fa-shield-alt', L['RISK_TITLE'], $('<div class="nc-grid">').append(
            field(L['F_RISK_HARM'], lvl(d.riskHarm)), field(L['F_RISK_RECURRENCE'], lvl(d.riskRecurrence)), field(L['F_RISK_IMPACT'], lvl(d.riskImpact)),
            field(L['F_PROCESSES'], d.processes), field(L['F_MEASURES'], d.measures),
            field(L['F_STOP'], yn(d.stop)), d.stop === 'Y' ? field(L['F_STOP_REASON'], d.stopReason) : null,
            d.stop === 'Y' ? field(L['F_RESTART_AT'], d.restartText || L['NOT_RESTARTED']) : null,
            field(L['F_PATIENT'], yn(d.patientInformed)), d.patientInformed === 'Y' ? field(L['F_INFORMER'], d.patientInformer) : null));
    },

    saveAssessment: function () {
        const $t = $.DLNFrame;
        const L = $t.data.lang;
        const data = $.extend({ NC_ID: $t.data.currentId }, $t.readAssessment($('#detail .nc-assess')));
        if (data.STOP_ANALYSIS === 'Y' && !data.STOP_REASON) { $t.warn(L['ERR_STOP_REASON_REQUIRED']); return; }
        if (data.PATIENT_INFORMED === 'Y' && !data.PATIENT_INFORMER) { $t.warn(L['ERR_INFORMER_REQUIRED']); return; }
        $t.request('setAssessment', data, function (result) {
            $.fn.ntyi({ type: 'information', layout: 'topRight', text: result['resMsg'] });
            $t.reload();
        });
    },

    /* ---------------- Revize edilecek / yeni hazırlanacak dokümanlar ---------------- */

    renderDocuments: function (d) {
        const $t = $.DLNFrame;
        const L = $t.data.lang;
        const $wrap = $('<div class="nc-block">').append($('<h6>').append($('<i class="fas fa-file-alt">').css('color', '#98a2b3'), document.createTextNode(L['DOCS_TITLE'])));
        if (!d.documents.length) {
            $wrap.append($('<div class="nc-text muted">').text(L['NO_DOCS']));
        } else {
            const $ul = $('<ul class="nc-docs">');
            d.documents.forEach(function (x) {
                const $li = $('<li>').append($('<div class="grow">').append(
                    $('<b>').text(x.isNew ? x.title : ((x.code ? x.code + ' · ' : '') + x.title)),
                    x.isNew ? $('<span class="nc-badge nc-new ml-1">').text(L['DOC_NEW_BADGE']) : (x.revisionNo !== null ? $('<span class="nc-hint ml-1">').text('Rev ' + String(x.revisionNo).padStart(2, '0')) : null),
                    x.changeNote ? $('<div class="sub">').text(x.changeNote) : null));
                if (d.can.documents) {
                    $li.append($('<button type="button" class="btn btn-sm btn-outline-danger js-del-doc">').attr({ 'data-id': x.ncDocumentId, title: L['BTN_DELETE'] }).append($('<i class="fas fa-trash-alt">')));
                }
                $ul.append($li);
            });
            $wrap.append($ul);
        }
        if (d.can.documents) {
            $wrap.append($('<div class="nc-bar">').append($('<button type="button" class="btn btn-sm btn-default js-add-doc">').append($('<i class="fas fa-plus">'), document.createTextNode(' ' + L['BTN_ADD_DOC']))));
        }
        return $wrap;
    },

    openDoc: function () {
        const $t = $.DLNFrame;
        const $d = $t.data;
        const open = function () {
            const linked = {};
            $d.d.documents.forEach(function (x) { if (x.documentId) { linked[x.documentId] = true; } });
            const items = $d.docs.filter(function (x) { return !linked[x.documentId]; }).map(function (x) {
                const code = [x.docCode, x.variantName].filter(Boolean).join(' · ');
                return { id: x.documentId, text: (code ? code + ' · ' : '') + x.docTitle };
            });
            $t.fillSelect($('#DC_DOCUMENT'), items, $('#modalDoc'), null, true);
            $('#DC_NAME, #DC_NOTE').val('');
            $('#modalDoc').modal('show');
        };
        if ($d.docs) { open(); return; }
        $t.request('getDocuments', {}, function (result) { $d.docs = result['records'] || []; open(); });
    },

    saveDoc: function () {
        const $t = $.DLNFrame;
        const $d = $t.data;
        const docId = $('#DC_DOCUMENT').val();
        const name = $.trim($('#DC_NAME').val());
        if (!docId && !name) { $t.warn($d.lang['ERR_DOC_REQUIRED']); return; }
        $t.request('setDocument', { NC_ID: $d.currentId, DOCUMENT_ID: docId || '', DOC_NAME: docId ? '' : name, CHANGE_NOTE: $.trim($('#DC_NOTE').val()) }, function (result) {
            $('#modalDoc').modal('hide');
            $.fn.ntyi({ type: 'information', layout: 'topRight', text: result['resMsg'] });
            $t.reload();
        });
    },

    deleteDoc: function (id) {
        const $t = $.DLNFrame;
        const L = $t.data.lang;
        $.fn.nty({
            type: 'information', text: L['CONFIRM_DELETE_DOC'],
            buttons: [
                { text: L['BTN_YES_TEXT'], onClick: function ($noty) {
                    $noty.close();
                    $t.request('deleteDocument', { NC_DOCUMENT_ID: id }, function (result) {
                        $.fn.ntyi({ type: 'information', layout: 'topRight', text: result['resMsg'] });
                        $t.reload();
                    });
                } },
                { text: L['BTN_NO_TEXT'] }
            ]
        });
    },

    /* ---------------- Excel ---------------- */

    excel: function () {
        const $t = $.DLNFrame;
        const $d = $t.data;
        const L = $d.lang;
        const $btn = $('#btnExcel');
        $btn.prop('disabled', true).find('i').attr('class', 'fas fa-circle-notch fa-spin');
        $.ajax({
            url: proxyPath + modulePath + 'getExcel', type: 'POST', dataType: 'json',
            data: { STATUS: $d.filter === 'ALL' ? '' : $d.filter, MINE: $d.mine ? 'Y' : '', Q: $d.search },
            success: function (result) {
                if (!result || result['resCode'] !== 0 || !result['resObject']) {
                    $.fn.ntyi({ type: 'error', layout: 'topRight', text: (result && result['resMsg']) || L['EXCEL_ERROR'] });
                    return;
                }
                const o = result['resObject'];
                const bytes = Uint8Array.from(atob(o.base64), function (c) { return c.charCodeAt(0); });
                const url = URL.createObjectURL(new Blob([bytes], { type: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' }));
                const a = document.createElement('a');
                a.href = url;
                a.download = o.fileName;
                document.body.appendChild(a);
                a.click();
                a.remove();
                setTimeout(function () { URL.revokeObjectURL(url); }, 10000);
            },
            error: function () { $.fn.ntyi({ type: 'error', layout: 'topRight', text: L['EXCEL_ERROR'] }); },
            complete: function () { $btn.prop('disabled', false).find('i').attr('class', 'fas fa-file-excel'); }
        });
    },

    /* ---------------- Ortak ---------------- */

    // Seçici: boş seçenek metinsiz, select2 (kullanıcı listeleri aramalı); selected verilirse seçili gelir
    fillSelect: function ($sel, items, $modal, selected, allowEmpty) {
        const $d = $.DLNFrame.data;
        if ($sel.data('select2')) { $sel.select2('destroy'); }
        $sel.empty();
        if (allowEmpty) { $sel.append(new Option('', '', true, selected === null || selected === undefined)); }
        items.forEach(function (x) { $sel.append(new Option(x.text !== undefined ? x.text : x.name, x.id, false, String(x.id) === String(selected))); });
        $sel.select2({ width: '100%', allowClear: !!allowEmpty, placeholder: '', minimumResultsForSearch: 0, dropdownParent: $modal });
    },

    request: function (query, data, onSuccess, quiet) {
        const $t = $.DLNFrame;
        $.ajax({
            url: proxyPath + modulePath + query,
            type: 'POST',
            dataType: 'json',
            data: data,
            beforeSend: function () { if (!quiet) { $('.frame-block').blk(); } },
            success: function (result) {
                if (result != null && result['resCode'] === 0) {
                    onSuccess(result);
                } else {
                    $t.showError(result ? result['resMsg'] : '');
                }
            },
            complete: function () { if (!quiet) { $('.frame-block').ublk(); } },
            error: function (xhr) { $t.showError(xhr && xhr.status ? xhr.status + ' ' + (xhr.statusText || '') : ''); }
        });
    },

    showError: function (text) {
        const $d = $.DLNFrame.data;
        $.fn.ntyp({
            type: 'error',
            text: $('<span>').text(text || ($d.lang ? $d.lang['ERR_GENERIC'] : '')).html(),
            modal: true,
            buttons: [{ addClass: 'btn btn-sm btn-danger', text: $d.lang ? $d.lang['BTN_OK_TEXT'] : 'OK' }]
        });
    },

    warn: function (text) {
        $.fn.ntyi({ type: 'warning', layout: 'topRight', text: text });
    },

    isoDate: function (d) {
        return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
    },

    today: function () {
        return $.DLNFrame.isoDate(new Date());
    },

    // 2026-12-01 → 01.12.2026
    fmtDate: function (iso) {
        if (!iso) { return ''; }
        const p = String(iso).split('-');
        return p.length === 3 ? p[2] + '.' + p[1] + '.' + p[0] : iso;
    },

    // "%d" ve "%s" yer tutucularını sırayla doldurur
    fmt: function (pattern) {
        const args = Array.prototype.slice.call(arguments, 1);
        let i = 0;
        return String(pattern || '').replace(/%[ds]/g, function () { const v = args[i++]; return v === undefined || v === null ? '' : v; });
    }
};
