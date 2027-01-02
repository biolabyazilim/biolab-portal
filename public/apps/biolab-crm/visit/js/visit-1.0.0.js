/**
 * Bio CRM — Saha ve ziyaret
 *
 * - Liste jqGrid'dir (getGridList); üstteki sayaçlar aynı yanıtla gelir.
 * - Satıra tıklayınca getSelectedId ile form açılır. Görüşülen kişi, seçilen müşterinin hekim / kişilerinden
 *   seçilir ya da elle yazılır.
 * - Excel yükleme / indirme ve silme yalnız satış müdüründe (kural sunucuda da uygulanır).
 */
const modulePath = 'app=../../../apps/biolab-crm/visit/php/visit-1.0.0@';
const FILTERS = '#DATE_FROM, #DATE_TO, #F_REP_USER_ID, #F_SUBJECT, #F_STATUS, #F_FEEDBACK_TYPE';

$(document).ready(function () {
    $.DLNFrame.init();
    const files = ['general.json', 'crm_visit/visit-1.0.0.json'];
    if (workInFrame) {
        $.DLN.LangManager.loadLanguageResource(files);
    } else {
        $.DLN.loginManager.checkLoginTimer($.DLN.loginManager, function () {
            $.DLN.LangManager.loadLanguageResource(files);
        });
    }
});

$.DLNFrame = {
    data: { isManager: false, searchTimer: null },

    init: function () {
        $.DLNFrame.setEvent();
    },

    setEvent: function () {
        const $t = $.DLNFrame;
        const $d = $t.data;

        const body = $('body');
        body.off('langLoaded.lang');
        body.on('langLoaded.lang', function () {
            $.DLN.LangManager.setLanguageTemplate($(document));
            $t.start();
        });

        $(FILTERS).on('change', function () { $t.reloadGrid(true); });
        $('#SEARCH').on('input', function () {
            clearTimeout($d.searchTimer);
            $d.searchTimer = setTimeout(function () { $t.reloadGrid(true); }, 300);
        });
        $(window).on('resize', function () { $('#jqGrid').jqGrid('setGridWidth', $('#gbox_jqGrid').parent().width(), false); });

        $('#btnNewVisit').on('click', function () { $t.openVisit(null); });
        $('#btnVisitSave').on('click', $t.saveVisit);
        $('#btnVisitDelete').on('click', $t.deleteVisit);
        $('#CUSTOMER_ID').on('select2:select select2:clear', function () { $t.loadContacts(''); });
        $('#modalVisit').on('hidden.bs.modal', function () { $('#jqGrid').jqGrid('resetSelection'); });

        $('#btnExport').on('click', $t.exportList);
        $('#btnImport').on('click', function () {
            $('#IMPORT_FILE').val('');
            $('#importPreview').empty();
            $('#btnImportRun').prop('disabled', true);
            $('#modalImport').modal('show');
        });
        $('#IMPORT_FILE').on('change', function () { $t.sendImport(false); });
        $('#btnImportRun').on('click', function () { $t.sendImport(true); });
    },

    start: function () {
        const $t = $.DLNFrame;
        $t.initSelect('#F_REP_USER_ID', 'getREP_USER_ID', 'userId', 'fullName', { placeholder: 'Tüm temsilciler', allowClear: true });
        $t.initSelect('#F_SUBJECT', 'getSUBJECT', 'code', 'name', { placeholder: 'Tüm konular', allowClear: true });
        $t.initSelect('#F_STATUS', 'getSTATUS', 'code', 'name', { placeholder: 'Tüm durumlar', allowClear: true });
        $t.initSelect('#F_FEEDBACK_TYPE', 'getFEEDBACK_TYPE', 'code', 'name', { placeholder: 'Tüm geri dönüşler', allowClear: true });
        $t.initModalSelect('#CUSTOMER_ID', 'getCUSTOMER_ID', 'customerId', 'customerName', 'Müşteri adı yazın', true);
        $t.initModalSelect('#REP_USER_ID', 'getREP_USER_ID', 'userId', 'fullName', 'Atanmamış', true);
        $t.initModalSelect('#STATUS', 'getSTATUS', 'code', 'name', 'Seçin', false);
        $t.initModalSelect('#VISIT_TYPE', 'getVISIT_TYPE', 'code', 'name', 'Seçin', true);
        $t.initModalSelect('#SUBJECT', 'getSUBJECT', 'code', 'name', 'Seçin', true);
        $t.initModalSelect('#FEEDBACK_TYPE', 'getFEEDBACK_TYPE', 'code', 'name', 'Yok', true);
        $t.initModalSelect('#TARIFF_NAME', 'getTARIFF_NAME', 'tariffName', 'tariffName', 'Seçin', true);
        $t.initGridList();
    },

    initSelect: function (selector, query, value, text, select2) {
        $(selector).slb({
            field: { value: value, text: text, disabledFL: 'activeFl' },
            select2: select2,
            ajax: { url: proxyPath + modulePath + query }
        });
    },

    // Pencere içindeki select2: açılır liste pencereye bağlanmazsa arama kutusuna yazılamaz
    initModalSelect: function (selector, query, value, text, placeholder, allowClear) {
        $.DLNFrame.initSelect(selector, query, value, text,
            { placeholder: placeholder, allowClear: allowClear, dropdownParent: $('#modalVisit') });
    },

    // Kayıtlı ad hekim / kişi listesinde yoksa (ya da listede olmayan bir ad yazılırsa) seçenek olarak eklenir
    loadContacts: function (selected) {
        const select2 = { placeholder: 'Seçin ya da yazın', allowClear: true, tags: true, dropdownParent: $('#modalVisit') };
        $('#CONTACT_NAME').slb({
            field: { value: 'contactName', text: 'contactName', disabledFL: 'activeFl' },
            select2: select2,
            ajax: { url: proxyPath + modulePath + 'getCONTACT_NAME', postData: { CUSTOMER_ID: $('#CUSTOMER_ID').val() || 0 } },
            event: { afterLoad: function (el) { $.DLNFrame.pick($(el), selected, selected); } }
        });
    },

    // select2 değerini seçer; seçenek yoksa ekler
    pick: function ($select, value, text) {
        if (value && !$select.find('option').filter(function () { return this.value === String(value); }).length) {
            $select.append(new Option(text || value, value));
        }
        $select.val(value || '').trigger('change');
    },

    initGridList: function () {
        const $t = $.DLNFrame;
        const esc = function (v) { return $('<span>').text(v === null || v === undefined ? '' : v).html(); };
        const badge = function (v) { return v ? '<span class="crm-badge">' + esc(v) + '</span>' : ''; };
        $('#jqGrid').jqg({
            url: proxyPath + modulePath + 'getGridList',
            datatype: 'json',
            sortname: 'v.visitDate',
            sortorder: 'desc',
            colModel: [
                { label: 'ID', name: 'v_visitId', index: 'v.visitId', key: true, hidden: true },
                { label: 'Tarih', name: 'v_visitDate', index: 'v.visitDate', width: 125, formatter: esc },
                { label: 'Müşteri', name: 'c_customerName', index: 'c.customerName', width: 240, formatter: esc },
                { label: 'Şehir', name: 'c_city', index: 'c.city', width: 90, formatter: esc },
                { label: 'Görüşülen', name: 'v_contactName', index: 'v.contactName', width: 140, sortable: false, formatter: esc },
                { label: 'Ziyareti yapan', name: 'v_repName', index: 'v.repName', width: 150, formatter: esc },
                { label: 'Konu', name: 'v_subject', index: 'v.subject', width: 140, formatter: badge },
                { label: 'Şekil', name: 'v_visitType', index: 'v.visitType', width: 80, formatter: esc },
                { label: 'Durum', name: 'v_statusName', index: 'v.status', width: 100, formatter: esc },
                { label: 'Geri dönüş', name: 'v_feedbackName', index: 'v.feedbackType', width: 100, sortable: false, formatter: badge },
                { label: 'Açıklama', name: 'v_note', index: 'v.note', width: 340, sortable: false, formatter: esc },
                { label: 'Sonraki adım', name: 'v_nextStep', index: 'v.nextStep', width: 120, sortable: false, formatter: esc },
                { label: 'Hatırlatma', name: 'v_reminderDate', index: 'v.reminderDate', width: 100, formatter: esc }
            ],
            pager: '#jqGridPager',
            fluidHeight: false,
            height: 'auto',
            autowidth: true,
            shrinkToFit: false,
            fluidWidth: false,
            rowNum: 25,
            rowList: [25, 50, 100],
            onSelectRow: function (rowid) {
                $t.post('getSelectedId', { VISIT_ID: rowid }, function (result) { $t.openVisit(result['records']); });
            },
            loadComplete: function (data) {
                if (!data || data['resCode'] === undefined) { return; }
                if (Number(data['resCode']) !== 0) { $t.error(data['resMsg'] || 'Liste alınamadı.'); return; }
                const o = data['resObject'] || {};
                $t.data.isManager = !!o.isManager;
                $('#btnImport, #btnExport').prop('hidden', !$t.data.isManager);
                const s = o.stats || {};
                $('#statPlanned').text(s.planned);
                $('#statMonth').text(s.month);
                $('#statCovered').text(s.covered);
                $('#statReminder').text(s.reminder);
            },
            loadError: function () { $t.error('Sunucuya ulaşılamadı. Sayfayı yenileyin.'); }
        });
    },

    filterData: function () {
        return {
            Q: $.trim($('#SEARCH').val()),
            DATE_FROM: $('#DATE_FROM').val() || '',
            DATE_TO: $('#DATE_TO').val() || '',
            REP_USER_ID: $('#F_REP_USER_ID').val() || '',
            SUBJECT: $('#F_SUBJECT').val() || '',
            STATUS: $('#F_STATUS').val() || '',
            FEEDBACK_TYPE: $('#F_FEEDBACK_TYPE').val() || ''
        };
    },

    reloadGrid: function (resetPage) {
        const param = { postData: $.DLNFrame.filterData() };
        if (resetPage) { param.page = 1; }
        $('#jqGrid').jqGrid('setGridParam', param).trigger('reloadGrid');
    },

    openVisit: function (v) {
        if (crmDraft.busy('#modalVisit', function () { $.DLNFrame.openVisit(v); })) { return; }
        const $t = $.DLNFrame;
        const x = v || {};
        const now = new Date();
        now.setMinutes(now.getMinutes() - now.getTimezoneOffset());
        $('#modalVisitTitle').text(v ? v.customerName + (v.repName ? ' · ' + v.repName : '') : 'Yeni ziyaret');
        $('#VISIT_ID').val(x.visitId || '');
        $t.pick($('#CUSTOMER_ID'), x.customerId, x.customerName);
        $('#VISIT_DATE').val(v ? (x.visitDate || '') : now.toISOString().slice(0, 16));
        $('#STATUS').val(x.status || 'DONE').trigger('change');
        $('#VISIT_TYPE').val(v ? (x.visitType || '') : 'Yüzyüze').trigger('change');
        $('#SUBJECT').val(x.subject || '').trigger('change');
        $('#FEEDBACK_TYPE').val(x.feedbackType || '').trigger('change');
        $('#REP_USER_ID').val(x.repUserId || '').trigger('change').prop('disabled', !$t.data.isManager);
        $('#CONTACT_PHONE').val(x.contactPhone || '');
        $t.pick($('#TARIFF_NAME'), x.tariffName, x.tariffName);
        $('#NOTE').val(x.note || '');
        $('#THEIR_ATTENDEES').val(x.theirAttendees || '');
        $('#OUR_ATTENDEES').val(x.ourAttendees || '');
        $('#FEEDBACK_NOTE').val(x.feedbackNote || '');
        $('#NEXT_STEP').val(x.nextStep || '');
        $('#REMINDER_DATE').val(x.reminderDate || '');
        $t.loadContacts(x.contactName || '');
        $('#btnVisitDelete').prop('hidden', !v || !$t.data.isManager);
        $('#modalVisit').modal('show');
    },

    saveVisit: function () {
        const $t = $.DLNFrame;
        if (!$('#CUSTOMER_ID').val()) { $t.error('Müşteri seçin.'); return; }
        const data = {};
        ['VISIT_ID', 'CUSTOMER_ID', 'VISIT_DATE', 'STATUS', 'VISIT_TYPE', 'SUBJECT', 'CONTACT_NAME', 'CONTACT_PHONE', 'REP_USER_ID',
            'TARIFF_NAME', 'NOTE', 'THEIR_ATTENDEES', 'OUR_ATTENDEES', 'FEEDBACK_TYPE', 'FEEDBACK_NOTE', 'NEXT_STEP',
            'REMINDER_DATE'].forEach(function (id) { data[id] = $('#' + id).val() || ''; });
        $t.post('setVisit', data, function (result) {
            $('#modalVisit').modal('hide');
            $t.info(result['resMsg']);
            $t.reloadGrid(false);
        });
    },

    deleteVisit: function () {
        const $t = $.DLNFrame;
        $t.confirm('Ziyaret kaydı silinsin mi?', function () {
            $t.post('setVisitDelete', { VISIT_ID: $('#VISIT_ID').val() }, function (result) {
                $('#modalVisit').modal('hide');
                $t.info(result['resMsg']);
                $t.reloadGrid(false);
            });
        });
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

    confirm: function (text, onYes) {
        $.fn.nty({
            type: 'error',
            text: $('<span>').text(text).html(),
            buttons: [
                { text: 'Evet, sil', onClick: function ($noty) { $noty.close(); onYes(); } },
                { text: 'Vazgeç', onClick: function ($noty) { $noty.close(); } }
            ]
        });
    },

    error: function (text) {
        $.fn.ntyi({ type: 'error', layout: 'topRight', text: text });
    },

    info: function (text) {
        $.fn.ntyi({ type: 'information', layout: 'topRight', text: text });
    },

    /* ---------- Excel'e aktarma ---------- */

    exportList: function () {
        const $t = $.DLNFrame;
        const $btn = $('#btnExport');
        $.ajaxq('frame', {
            url: proxyPath + modulePath + 'getExcelList',
            type: 'POST',
            dataType: 'json',
            data: $t.filterData(),
            beforeSend: function () { $btn.prop('disabled', true).find('i').attr('class', 'fas fa-circle-notch fa-spin'); },
            success: function (result) {
                if (result && Number(result['resCode']) === 0 && result['resObject'] && result['resObject']['url']) {
                    window.location.href = result['resObject']['url'];   // ek olarak gelir; sayfa değişmez
                } else {
                    $t.error((result && result['resMsg']) || 'Excel hazırlanamadı.');
                }
            },
            error: function () { $t.error('Sunucuya ulaşılamadı.'); },
            complete: function () { $btn.prop('disabled', false).find('i').attr('class', 'fas fa-file-excel'); }
        });
    },

    /* ---------- Excel'den aktarma ---------- */

    // commit false: yalnız ön izleme. Dosya aktarırken yeniden gönderilir (sunucuda geçici kopya tutulmaz).
    sendImport: function (commit) {
        const $t = $.DLNFrame;
        const file = $('#IMPORT_FILE')[0].files[0];
        $('#btnImportRun').prop('disabled', true);
        if (!file) { $('#importPreview').empty(); return; }
        const fd = new FormData();
        fd.append('FILE', file, file.name);
        fd.append('COMMIT', commit ? 'Y' : 'N');
        $('#importPreview').html('<i class="fas fa-circle-notch fa-spin"></i> ' + (commit ? 'Aktarılıyor…' : 'Okunuyor…'));
        $.ajaxq('frame', {
            url: proxyPath + modulePath + 'setImport',
            type: 'POST',
            dataType: 'json',
            data: fd,
            processData: false,
            contentType: false,
            success: function (result) {
                if (!result || Number(result['resCode']) !== 0) {
                    $('#importPreview').empty();
                    $t.error((result && result['resMsg']) || 'Dosya okunamadı.');
                    return;
                }
                if (commit) {
                    $('#modalImport').modal('hide');
                    $t.info(result['resMsg']);
                    $t.reloadGrid(true);
                    return;
                }
                $t.renderPreview(result['resObject']);
            },
            error: function () { $('#importPreview').empty(); $t.error('Sunucuya ulaşılamadı.'); }
        });
    },

    renderPreview: function (p) {
        const $box = $('#importPreview').empty();
        $('<p class="mb-2">').append($('<strong>').text(p.title + ': '),
            document.createTextNode(p.rowCount + ' satır · ' + p.newCount + ' yeni · ' + p.updateCount + ' güncellenecek · ' + p.skipCount + ' atlanacak')).appendTo($box);
        const $ul = $('<ul class="crm-sub mb-0">').appendTo($box);
        p.notes.forEach(function (n) { $('<li>').text(n).appendTo($ul); });
        $('#btnImportRun').prop('disabled', p.newCount + p.updateCount === 0);
    }
};
