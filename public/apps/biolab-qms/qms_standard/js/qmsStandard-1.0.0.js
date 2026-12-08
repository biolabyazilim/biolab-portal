/**
 * Biolab QMS — Standart kapsamı (standart etiketi ve madde kapsama matrisi)
 *
 * Standart sekmesi seçilir; her madde için bağlı dokümanlar ve durum (karşılandı / taslak / eksik / kapsam dışı) görünür.
 * Kalite ve sistem yöneticisi maddeye doküman bağlar, maddeyi gerekçeyle kapsam dışı bırakır, madde ekler / düzenler;
 * denetçi yalnızca görür. Yetki ve hesaplar sunucuda (php/qmsStandard-1.0.0.php, core/Qms/StandardCoverage.php).
 */
// Proxy klasörüne (public/lib/php/proxy) göre ekran PHP'sinin yolu. proxyPath lib.js'te site kökünden tanımlı.
const modulePath = 'app=../../../apps/biolab-qms/qms_standard/php/qmsStandard-1.0.0@';

$(document).ready(function () {
    $.DLNFrame.init();
    if(workInFrame){
        $.DLN.LangManager.loadLanguageResource(['general.json','qms_standard/qmsStandard-1.0.0.json']);
    }else {
        $.DLN.loginManager.checkLoginTimer($.DLN.loginManager, function () {
            $.DLN.LangManager.loadLanguageResource(['general.json','qms_standard/qmsStandard-1.0.0.json']);
        });
    }
});

$.DLNFrame = {
    data:{
        lang:null,
        standards:[],
        standardId:null,
        matrix:null,        // getMatrix yanıtı
        canEdit:false,
        filter:'ALL',       // ALL | MISSING | DRAFT | COVERED | EXCLUDED
        search:'',
        docs:null,          // bağlanabilir dokümanlar (getDocuments), bir kez okunur
        clauseId:null,      // açık pencerenin maddesi
        editClauseId:null   // madde penceresi: düzenlenen madde (boşsa yeni)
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
            $t.renderChips();
            $t.loadStandards();
        });

        $('#btnRefresh').click(function () { $t.loadMatrix(); });
        $('#btnExcel').click(function () { $t.excel(); });
        $('#btnAddClause').click(function () { $t.openClause(null); });
        $('#searchField').on('input', function () { $d.search = $.trim($(this).val()).toLowerCase(); $t.renderMatrix(); });

        $('#stdTabs').on('click', '.qc-tab', function () {
            $d.standardId = $(this).data('id');
            $d.filter = 'ALL';
            $t.renderTabs();
            $t.loadMatrix();
        });
        $('#stateChips').on('click', '.qc-chip', function () { $d.filter = $(this).data('filter'); $t.renderChips(); $t.renderMatrix(); });
        $('#kpis').on('click', '[data-filter]', function () { $d.filter = $(this).data('filter'); $t.renderChips(); $t.renderMatrix(); });
        $('#kpis').on('click', '[data-unmapped]', function () { $t.openUnmapped(); });

        // Satır işlemleri (yalnızca yazma yetkisi olanlara görünür; sunucu yine denetler)
        $('#matrix').on('click', '.js-assign', function () { $t.openAssign($(this).closest('tr').data('id')); });
        $('#matrix').on('click', '.js-exclude', function () { $t.openExclude($(this).closest('tr').data('id')); });
        $('#matrix').on('click', '.js-include', function () { $t.clickInclude($(this).closest('tr').data('id')); });
        $('#matrix').on('click', '.js-edit', function () { $t.openClause($(this).closest('tr').data('id')); });
        $('#matrix').on('click', '.qc-doc .x', function () { $t.clickUnassign($(this).data('link')); });

        $('#btnAssignSave').click(function () { $t.saveAssign(); });
        $('#btnExcludeSave').click(function () { $t.saveExclude(); });
        $('#btnClauseSave').click(function () { $t.saveClause(); });
        $('#btnClauseDelete').click(function () { $t.deleteClause(); });
        $('#unmappedRows').on('click', '.js-quick', function () { $t.quickAssign($(this).closest('tr')); });
    },

    /* ---------------- Yükleme ---------------- */

    loadStandards: function () {
        const $t = $.DLNFrame;
        const $d = $t.data;
        $t.request('getStandards', {}, function (result) {
            $d.standards = result['records'] || [];
            if (!$d.standardId && $d.standards.length) { $d.standardId = $d.standards[0].standardId; }
            $t.renderTabs();
            $t.loadMatrix();
        });
    },

    loadMatrix: function () {
        const $t = $.DLNFrame;
        const $d = $t.data;
        if (!$d.standardId) { return; }
        $t.request('getMatrix', { STANDARD_ID: $d.standardId }, function (result) {
            $d.matrix = result['resObject'];
            $d.canEdit = !!$d.matrix.CAN_EDIT;
            $('#btnAddClause').prop('hidden', !$d.canEdit);
            $t.renderKpis();
            $t.renderChips();
            $t.renderMatrix();
        });
    },

    /* ---------------- Çizim ---------------- */

    renderTabs: function () {
        const $t = $.DLNFrame;
        const $d = $t.data;
        const $box = $('#stdTabs').empty();
        $d.standards.forEach(function (s) {
            $box.append($('<button type="button" class="qc-tab">').toggleClass('active', s.standardId === $d.standardId).attr('data-id', s.standardId)
                .attr('title', s.name).text(s.shortName));
        });
    },

    renderKpis: function () {
        const $t = $.DLNFrame;
        const L = $t.data.lang;
        const m = $t.data.matrix;
        const k = m.kpi;
        const rate = k.rate === null ? null : Math.round(k.rate * 1000) / 10;
        const cards = [
            { label: L['KPI_RATE'], value: rate === null ? '—' : rate + '%', note: $t.fmt(L['KPI_RATE_NOTE'], k.covered, k.applicable),
              tone: rate === null ? 'gray' : (rate >= 90 ? 'ok' : (rate >= 60 ? 'warn' : 'bad')), meter: rate },
            { label: L['KPI_MISSING'], value: k.missing, note: L['KPI_MISSING_NOTE'], tone: k.missing ? 'bad' : 'ok', filter: 'MISSING' },
            { label: L['KPI_DRAFT'], value: k.draft, note: L['KPI_DRAFT_NOTE'], tone: k.draft ? 'warn' : 'ok', filter: 'DRAFT' },
            { label: L['KPI_EXCLUDED'], value: k.excluded, note: L['KPI_EXCLUDED_NOTE'], tone: 'gray', filter: 'EXCLUDED' },
            { label: L['KPI_UNMAPPED'], value: m.unmappedTotal, note: L['KPI_UNMAPPED_NOTE'], tone: m.unmappedTotal ? 'info' : 'ok', unmapped: true }
        ];
        const $box = $('#kpis').empty();
        cards.forEach(function (c) {
            const $card = $('<div class="qc-kpi">').addClass('tone-' + c.tone).append(
                $('<div class="qc-kpi-label">').text(c.label),
                $('<div class="qc-kpi-value">').text(c.value),
                $('<div class="qc-kpi-note">').text(c.note));
            if (c.meter !== undefined && c.meter !== null) {
                $card.append($('<div class="qc-meter">').append($('<i>').css('width', Math.max(0, Math.min(100, c.meter)) + '%')));
            }
            if (c.filter) { $card.addClass('is-click').attr('data-filter', c.filter); }
            if (c.unmapped && m.unmappedTotal) { $card.addClass('is-click').attr('data-unmapped', '1'); }
            $box.append($card);
        });
    },

    renderChips: function () {
        const $t = $.DLNFrame;
        const $d = $t.data;
        if (!$d.lang) { return; }
        const k = $d.matrix ? $d.matrix.kpi : null;
        const items = [['ALL', k ? k.leaves : null], ['MISSING', k ? k.missing : null], ['DRAFT', k ? k.draft : null],
                       ['COVERED', k ? k.covered : null], ['EXCLUDED', k ? k.excluded : null]];
        const $box = $('#stateChips').empty();
        items.forEach(function (it) {
            $box.append($('<button type="button" class="qc-chip">').toggleClass('active', $d.filter === it[0]).attr('data-filter', it[0])
                .append(document.createTextNode($d.lang['FILTER_' + it[0]]), it[1] === null ? null : $('<span class="n">').text(it[1])));
        });
    },

    // Satır görünür mü: süzgeç (durum) ve arama (madde no, başlık, doküman kodu / adı)
    matches: function (c) {
        const $d = $.DLNFrame.data;
        if ($d.filter !== 'ALL' && c.state !== $d.filter) { return false; }
        if (!$d.search) { return true; }
        const hay = [c.clauseNo, c.title].concat(c.docs.map(function (x) { return (x.docCode || '') + ' ' + x.docTitle; })).join(' ').toLowerCase();
        return hay.indexOf($d.search) >= 0;
    },

    renderMatrix: function () {
        const $t = $.DLNFrame;
        const $d = $t.data;
        const L = $d.lang;
        const m = $d.matrix;
        const $body = $('#matrix').empty();
        if (!m) { return; }
        const clauses = m.clauses;
        // Başlık satırı: altında görünen yaprak varsa gösterilir
        const visibleLeaf = clauses.map(function (c) { return !c.group && $t.matches(c); });
        const showGroup = function (i) {
            const g = clauses[i];
            const prefix = g.clauseNo + '.';
            return clauses.some(function (c, j) { return visibleLeaf[j] && c.clauseNo.indexOf(prefix) === 0; });
        };
        let shown = 0;
        clauses.forEach(function (c, i) {
            if (c.group) {
                if (!showGroup(i)) { return; }
                const s = c.summary;
                $body.append($('<tr class="qc-group">').addClass('lv' + Math.min(c.level, 2)).append(
                    $('<td>').text(c.clauseNo),
                    $('<td colspan="4">').append(document.createTextNode(c.title),
                        s && s.applicable ? $('<span class="pill">').text(s.covered + ' / ' + s.applicable) : null)));
                return;
            }
            if (!visibleLeaf[i]) { return; }
            shown++;
            $body.append($t.leafRow(c));
        });
        if (!shown) {
            $body.append($('<tr>').append($('<td colspan="5">').append($('<div class="qc-empty">').append($('<i class="fas fa-search">'), $('<div>').text(L['EMPTY'])))));
        }
    },

    leafRow: function (c) {
        const $t = $.DLNFrame;
        const L = $t.data.lang;
        const edit = $t.data.canEdit;
        const $docs = $('<div class="qc-docs">');
        c.docs.forEach(function (d) {
            const code = [d.docCode, d.variantName].filter(Boolean).join(' · ');
            const label = (code || d.docTitle) + (d.revisionNo !== null ? ' · Rev ' + String(d.revisionNo).padStart(2, '0') : '');
            const tip = d.docTitle + ' (' + d.docTypeName + ')' + (d.effective ? '' : ' — ' + L['NOT_EFFECTIVE']) + (d.note ? ' — ' + d.note : '');
            const $chip = $('<span class="qc-doc">').toggleClass('off', !d.effective).attr('title', tip).append($('<span class="nm">').text(label));
            if (edit) { $chip.append($('<span class="x">').attr({ 'data-link': d.documentClauseId, title: L['BTN_UNASSIGN'] }).html('&times;')); }
            $docs.append($chip);
        });
        if (c.state === 'EXCLUDED') {
            $docs.append($('<span class="qc-reason">').text(c.reason));
        }
        const $act = $('<td class="qc-act">');
        if (edit) {
            if (c.state !== 'EXCLUDED') {
                $act.append($('<button type="button" class="btn btn-sm btn-outline-primary js-assign">').append($('<i class="fas fa-link">'), document.createTextNode(' ' + L['BTN_ADD_DOC'])), ' ',
                            $('<button type="button" class="btn btn-sm btn-outline-secondary js-exclude">').attr('title', L['BTN_EXCLUDE']).append($('<i class="fas fa-ban">')), ' ');
            } else {
                $act.append($('<button type="button" class="btn btn-sm btn-outline-secondary js-include">').append($('<i class="fas fa-undo">'), document.createTextNode(' ' + L['BTN_INCLUDE'])), ' ');
            }
            $act.append($('<button type="button" class="btn btn-sm btn-outline-secondary js-edit">').attr('title', L['BTN_EDIT_CLAUSE']).append($('<i class="fas fa-pen">')));
        }
        return $('<tr class="qc-leaf">').attr('data-id', c.clauseId).append(
            $('<td class="no">').text(c.clauseNo),
            $('<td class="ttl">').toggleClass('l3', c.level >= 3).text(c.title),
            $('<td>').append($('<span class="qc-state">').addClass(c.state).text(L['STATE_' + c.state])),
            $('<td>').append($docs),
            $act);
    },

    clauseById: function (id) {
        const m = $.DLNFrame.data.matrix;
        return m ? m.clauses.filter(function (c) { return String(c.clauseId) === String(id); })[0] : null;
    },

    clauseLabel: function (c) {
        return c.clauseNo + ' · ' + c.title;
    },

    /* ---------------- Doküman bağla ---------------- */

    loadDocs: function (done) {
        const $t = $.DLNFrame;
        const $d = $t.data;
        if ($d.docs) { done(); return; }
        $t.request('getDocuments', {}, function (result) {
            $d.docs = result['records'] || [];
            done();
        });
    },

    docText: function (x) {
        const code = [x.docCode, x.variantName].filter(Boolean).join(' · ');
        return (code ? code + ' · ' : '') + x.docTitle + (x.effective ? '' : ' (' + $.DLNFrame.data.lang['NOT_EFFECTIVE'] + ')');
    },

    openAssign: function (clauseId) {
        const $t = $.DLNFrame;
        const $d = $t.data;
        const c = $t.clauseById(clauseId);
        if (!c) { return; }
        $d.clauseId = c.clauseId;
        $t.loadDocs(function () {
            const linked = {};
            c.docs.forEach(function (x) { linked[x.documentId] = true; });
            const $sel = $('#ASSIGN_DOCS');
            if ($sel.data('select2')) { $sel.select2('destroy'); }
            $sel.empty();
            $d.docs.forEach(function (x) { if (!linked[x.documentId]) { $sel.append(new Option($t.docText(x), x.documentId, false, false)); } });
            $sel.select2({ width: '100%', allowClear: true, placeholder: $d.lang['ASSIGN_PH'], minimumResultsForSearch: 0, dropdownParent: $('#modalAssign') });
            $('#assignClause').text($t.clauseLabel(c));
            $('#ASSIGN_NOTE').val('');
            $('#modalAssign').modal('show');
        });
    },

    saveAssign: function () {
        const $t = $.DLNFrame;
        const $d = $t.data;
        const ids = $('#ASSIGN_DOCS').val() || [];
        if (!ids.length) {
            $.fn.ntyi({ type: 'warning', layout: 'topRight', text: $d.lang['ERR_NO_DOCUMENT'] });
            return;
        }
        $t.request('setAssign', { CLAUSE_ID: $d.clauseId, DOCUMENT_ID: ids, NOTE: $.trim($('#ASSIGN_NOTE').val()) }, function (result) {
            $('#modalAssign').modal('hide');
            $.fn.ntyi({ type: 'information', layout: 'topRight', text: result['resMsg'] });
            $t.loadMatrix();
        });
    },

    clickUnassign: function (linkId) {
        const $t = $.DLNFrame;
        const L = $t.data.lang;
        $.fn.nty({
            type: 'information',
            text: L['CONFIRM_UNASSIGN'],
            buttons: [
                { text: L['BTN_YES_TEXT'], onClick: function ($noty) {
                    $noty.close();
                    $t.request('deleteAssign', { DOCUMENT_CLAUSE_ID: linkId }, function (result) {
                        $.fn.ntyi({ type: 'information', layout: 'topRight', text: result['resMsg'] });
                        $t.loadMatrix();
                    });
                } },
                { text: L['BTN_NO_TEXT'] }
            ]
        });
    },

    /* ---------------- Kapsam dışı ---------------- */

    openExclude: function (clauseId) {
        const $t = $.DLNFrame;
        const c = $t.clauseById(clauseId);
        if (!c) { return; }
        $t.data.clauseId = c.clauseId;
        $('#excludeClause').text($t.clauseLabel(c));
        $('#EXCLUDE_REASON').val('');
        $('#modalExclude').modal('show');
    },

    saveExclude: function () {
        const $t = $.DLNFrame;
        const reason = $.trim($('#EXCLUDE_REASON').val());
        if (!reason) {
            $.fn.ntyi({ type: 'warning', layout: 'topRight', text: $t.data.lang['ERR_REASON_REQUIRED'] });
            return;
        }
        $t.request('setExclude', { CLAUSE_ID: $t.data.clauseId, REASON: reason }, function (result) {
            $('#modalExclude').modal('hide');
            $.fn.ntyi({ type: 'information', layout: 'topRight', text: result['resMsg'] });
            $t.loadMatrix();
        });
    },

    clickInclude: function (clauseId) {
        const $t = $.DLNFrame;
        const L = $t.data.lang;
        $.fn.nty({
            type: 'information',
            text: L['CONFIRM_INCLUDE'],
            buttons: [
                { text: L['BTN_YES_TEXT'], onClick: function ($noty) {
                    $noty.close();
                    $t.request('deleteExclude', { CLAUSE_ID: clauseId }, function (result) {
                        $.fn.ntyi({ type: 'information', layout: 'topRight', text: result['resMsg'] });
                        $t.loadMatrix();
                    });
                } },
                { text: L['BTN_NO_TEXT'] }
            ]
        });
    },

    /* ---------------- Madde ekle / düzenle ---------------- */

    openClause: function (clauseId) {
        const $t = $.DLNFrame;
        const $d = $t.data;
        const c = clauseId ? $t.clauseById(clauseId) : null;
        $d.editClauseId = c ? c.clauseId : null;
        $('#modalClauseLabel').text(c ? $d.lang['CLAUSE_EDIT_TITLE'] : $d.lang['CLAUSE_ADD_TITLE']);
        $('#CLAUSE_NO').val(c ? c.clauseNo : '').prop('disabled', !!c);   // madde numarası değişmez
        $('#CLAUSE_TITLE').val(c ? c.title : '');
        $('#btnClauseDelete').prop('hidden', !c);
        $('#modalClause').modal('show');
    },

    saveClause: function () {
        const $t = $.DLNFrame;
        const $d = $t.data;
        const no = $.trim($('#CLAUSE_NO').val());
        const title = $.trim($('#CLAUSE_TITLE').val());
        if ((!$d.editClauseId && !no) || !title) {
            $.fn.ntyi({ type: 'warning', layout: 'topRight', text: $d.lang['ERR_CLAUSE_INPUT'] });
            return;
        }
        $t.request('setClause', { STANDARD_ID: $d.standardId, CLAUSE_ID: $d.editClauseId || '', CLAUSE_NO: no, CLAUSE_TITLE: title }, function (result) {
            $('#modalClause').modal('hide');
            $.fn.ntyi({ type: 'information', layout: 'topRight', text: result['resMsg'] });
            $t.loadMatrix();
        });
    },

    deleteClause: function () {
        const $t = $.DLNFrame;
        const L = $t.data.lang;
        const id = $t.data.editClauseId;
        $.fn.nty({
            type: 'information',
            text: L['CONFIRM_CLAUSE_DELETE'],
            buttons: [
                { text: L['BTN_YES_TEXT'], onClick: function ($noty) {
                    $noty.close();
                    $t.request('deleteClause', { CLAUSE_ID: id }, function (result) {
                        $('#modalClause').modal('hide');
                        $.fn.ntyi({ type: 'information', layout: 'topRight', text: result['resMsg'] });
                        $t.loadMatrix();
                    });
                } },
                { text: L['BTN_NO_TEXT'] }
            ]
        });
    },

    /* ---------------- Standarda bağlı olmayan dokümanlar ---------------- */

    openUnmapped: function () {
        const $t = $.DLNFrame;
        const $d = $t.data;
        const m = $d.matrix;
        const $body = $('#unmappedRows').empty();
        const leaves = m.clauses.filter(function (c) { return !c.group; });
        $('#unmappedInfo').text($t.fmt($d.lang['UNMAPPED_INFO'], m.unmapped.length, m.unmappedTotal));
        m.unmapped.forEach(function (x) {
            const code = [x.docCode, x.variantName].filter(Boolean).join(' · ');
            const $sel = $('<select class="form-control form-control-sm qc-quick-clause">').append(new Option('', '', true, true));
            leaves.forEach(function (c) { $sel.append(new Option($t.clauseLabel(c), c.clauseId, false, false)); });
            $body.append($('<tr>').attr('data-doc', x.documentId).append(
                $('<td>').append($('<b>').text((code || x.docTitle) + ' · Rev ' + String(x.revisionNo).padStart(2, '0')), $('<div class="small text-muted">').text(code ? x.docTitle : '')),
                $('<td>').text(x.docTypeName),
                $('<td>').append($d.canEdit ? $sel : null),
                $('<td class="qc-act">').append($d.canEdit ? $('<button type="button" class="btn btn-sm btn-outline-primary js-quick">').append($('<i class="fas fa-link">'), document.createTextNode(' ' + $d.lang['BTN_ASSIGN'])) : null)));
        });
        $body.find('.qc-quick-clause').select2({ width: '100%', allowClear: true, placeholder: $d.lang['QUICK_PH'], minimumResultsForSearch: 0, dropdownParent: $('#modalUnmapped') });
        $('#modalUnmapped').modal('show');
    },

    quickAssign: function ($tr) {
        const $t = $.DLNFrame;
        const clauseId = $tr.find('.qc-quick-clause').val();
        if (!clauseId) {
            $.fn.ntyi({ type: 'warning', layout: 'topRight', text: $t.data.lang['ERR_QUICK_PICK'] });
            return;
        }
        $t.request('setAssign', { CLAUSE_ID: clauseId, DOCUMENT_ID: [$tr.data('doc')], NOTE: '' }, function (result) {
            $('#modalUnmapped').modal('hide');
            $.fn.ntyi({ type: 'information', layout: 'topRight', text: result['resMsg'] });
            $t.loadMatrix();
        });
    },

    /* ---------------- Excel ---------------- */

    excel: function () {
        const $t = $.DLNFrame;
        const L = $t.data.lang;
        const $btn = $('#btnExcel');
        $btn.prop('disabled', true).find('i').attr('class', 'fas fa-circle-notch fa-spin');
        $.ajax({
            url: proxyPath + modulePath + 'getExcel', type: 'POST', dataType: 'json', data: { STANDARD_ID: $t.data.standardId },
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

    request: function (query, data, onSuccess) {
        const $t = $.DLNFrame;
        $.ajax({
            url: proxyPath + modulePath + query,
            type: 'POST',
            dataType: 'json',
            data: data,
            beforeSend: function () { $('.frame-block').blk(); },
            success: function (result) {
                if (result != null && result['resCode'] === 0) {
                    onSuccess(result);
                } else {
                    $t.showError(result ? result['resMsg'] : '');
                }
            },
            complete: function () { $('.frame-block').ublk(); },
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

    // "%d / %d" ve "%s" yer tutucularını sırayla doldurur
    fmt: function (pattern) {
        const args = Array.prototype.slice.call(arguments, 1);
        let i = 0;
        return String(pattern || '').replace(/%[ds]/g, function () { const v = args[i++]; return v === undefined || v === null ? '' : v; });
    }
};
