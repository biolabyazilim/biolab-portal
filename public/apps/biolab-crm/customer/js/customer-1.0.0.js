/**
 * Bio CRM — Müşteriler
 *
 * - Liste jqGrid'dir (getGridList): sayfalama, sıralama ve filtreler sunucuda.
 * - Satıra tıklayınca kayıt getSelectedId ile alınır; hekim / kişiler aynı pencerede, her satır hemen kaydedilir.
 * - Temsilci ataması ve silme yalnız satış müdüründe (isManager; kural sunucuda da uygulanır).
 */
const modulePath = 'app=../../../apps/biolab-crm/customer/php/customer-1.0.0@';

$(document).ready(function () {
    $.DLNFrame.init();
    const files = ['general.json', 'crm_customer/customer-1.0.0.json'];
    if (workInFrame) {
        $.DLN.LangManager.loadLanguageResource(files);
    } else {
        $.DLN.loginManager.checkLoginTimer($.DLN.loginManager, function () {
            $.DLN.LangManager.loadLanguageResource(files);
        });
    }
});

$.DLNFrame = {
    data: {
        isManager: false,
        contacts: [],
        searchTimer: null
    },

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

        $('#F_CUSTOMER_TYPE, #F_ARRIVAL_TYPE, #F_REP_USER_ID').on('change', function () { $t.reloadGrid(true); });
        $('#SEARCH').on('input', function () {
            clearTimeout($d.searchTimer);
            $d.searchTimer = setTimeout(function () { $t.reloadGrid(true); }, 300);
        });

        $('#btnNewCustomer').on('click', function () { $t.openCustomer(null); });
        $('#btnCustomerSave').on('click', $t.saveCustomer);
        $('#btnCustomerDelete').on('click', $t.deleteCustomer);
        $('#btnContactSave').on('click', $t.saveContact);
        $('#btnExport').on('click', $t.exportList);
        $(window).on('resize', function () { $('#jqGrid').jqGrid('setGridWidth', $('#gbox_jqGrid').parent().width(), false); });
        $('#btnImport').on('click', function () {
            $('#IMPORT_FILE').val('');
            $('#importPreview').empty();
            $('#btnImportRun').prop('disabled', true);
            $('#modalImport').modal('show');
        });
        $('#IMPORT_FILE').on('change', function () { $t.sendImport(false); });
        $('#btnImportRun').on('click', function () { $t.sendImport(true); });
        $('#contactRows').on('click', '.btnContactEdit', function () { $t.fillContact($(this).data('id')); });
        $('#contactRows').on('click', '.btnContactDelete', function () { $t.deleteContact($(this).data('id')); });
        $('#modalCustomer').on('hidden.bs.modal', function () { $('#jqGrid').jqGrid('resetSelection'); });
    },

    start: function () {
        const $t = $.DLNFrame;
        $t.initSelect('#F_CUSTOMER_TYPE', 'getCUSTOMER_TYPE', 'customerType', 'customerTypeName', 'Tüm türler', true);
        $t.initSelect('#F_ARRIVAL_TYPE', 'getARRIVAL_TYPE', 'arrivalType', 'arrivalType', 'Tüm geliş tipleri', true);
        $t.initSelect('#F_REP_USER_ID', 'getREP_USER_ID', 'userId', 'fullName', 'Tüm temsilciler', true);
        $t.initSelect('#CUSTOMER_TYPE', 'getCUSTOMER_TYPE', 'customerType', 'customerTypeName', 'Seçin', false);
        $t.initSelect('#REP_USER_ID', 'getREP_USER_ID', 'userId', 'fullName', 'Atanmamış', true);
        $t.initSelect('.js-flag', 'getFLAG', 'flag', 'flagName', 'Seçin', true);
        $('#TARIFF_NAME').slb({
            field: { value: 'tariffName', text: 'tariffName', disabledFL: 'activeFl' },
            select2: { placeholder: 'Seçin', allowClear: true, dropdownParent: $('#modalCustomer') },
            ajax: { url: proxyPath + modulePath + 'getTARIFF_NAME' }
        });
        $t.initGridList();
    },

    initSelect: function (selector, query, value, text, placeholder, allowClear) {
        $(selector).slb({
            field: { value: value, text: text, disabledFL: 'activeFl' },
            select2: { placeholder: placeholder, allowClear: allowClear },
            ajax: { url: proxyPath + modulePath + query }
        });
    },

    initGridList: function () {
        const $t = $.DLNFrame;
        const esc = function (v) { return $('<span>').text(v === null || v === undefined ? '' : v).html(); };

        $('#jqGrid').jqg({
            url: proxyPath + modulePath + 'getGridList',
            datatype: 'json',
            sortname: 'c.customerName',
            sortorder: 'asc',
            colModel: [
                { label: 'ID', name: 'c_customerId', index: 'c.customerId', key: true, hidden: true },
                { label: 'Firma No', name: 'c_customerCode', index: 'c.customerCode', width: 100, formatter: esc },
                { label: 'Müşteri', name: 'c_customerName', index: 'c.customerName', width: 260, formatter: function (v, o, row) {
                    const sub = row['c_activeFl'] === 'N' ? 'Pasif' : '';
                    return esc(v) + (sub ? '<div class="crm-sub">' + sub + '</div>' : '');
                } },
                { label: 'Resmi unvan', name: 'c_officialTitle', index: 'c.officialTitle', width: 260, formatter: esc },
                { label: 'Tür', name: 'c_customerTypeName', index: 'c.customerType', width: 130, formatter: function (v) {
                    return v ? '<span class="crm-badge">' + esc(v) + '</span>' : '';
                } },
                { label: 'Branş', name: 'c_branch', index: 'c.branch', width: 130, formatter: esc },
                { label: 'Grup', name: 'c_customerGroup', index: 'c.customerGroup', width: 90, formatter: esc },
                { label: 'Ülke', name: 'c_country', index: 'c.country', width: 100, formatter: esc },
                { label: 'Şehir', name: 'c_city', index: 'c.city', width: 110, formatter: esc },
                { label: 'İlçe', name: 'c_district', index: 'c.district', width: 110, formatter: esc },
                { label: 'Adres', name: 'c_address', index: 'c.address', width: 280, formatter: esc },
                { label: 'Telefon', name: 'c_phone', index: 'c.phone', width: 130, formatter: esc },
                { label: 'GSM', name: 'c_mobilePhone', index: 'c.mobilePhone', width: 130, formatter: esc },
                { label: 'E-posta', name: 'c_email', index: 'c.email', width: 190, formatter: esc },
                { label: 'Sosyal medya', name: 'c_socialMedia', index: 'c.socialMedia', width: 120, formatter: esc },
                { label: 'Yetkili adı', name: 'c_authorizedName', index: 'c.authorizedName', width: 140, formatter: esc },
                { label: 'Hekim / kişi', name: 'contactCount', index: 'contactCount', width: 90, align: 'center', sortable: false },
                { label: 'Vergi no', name: 'c_taxNo', index: 'c.taxNo', width: 100, formatter: esc },
                { label: 'Vergi dairesi', name: 'c_taxOffice', index: 'c.taxOffice', width: 130, formatter: esc },
                { label: 'Tarife', name: 'c_tariffName', index: 'c.tariffName', width: 130, formatter: function (v, o, row) {
                    return esc(v && row['c_tariffFactor'] ? v + '*' + Number(row['c_tariffFactor']) : v);
                } },
                { label: 'İskonto %', name: 'c_discountRate', index: 'c.discountRate', width: 90, formatter: esc },
                { label: 'Borç limiti', name: 'c_creditLimit', index: 'c.creditLimit', width: 100, formatter: esc },
                { label: 'Geliş tipi', name: 'c_arrivalType', index: 'c.arrivalType', width: 100, formatter: esc },
                { label: 'Personel var', name: 'c_hasStaff', index: 'c.hasStaff', width: 95, formatter: esc },
                { label: 'Teklif verildi', name: 'c_hasOffer', index: 'c.hasOffer', width: 100, formatter: esc },
                { label: 'Satış yapıldı', name: 'c_hasSale', index: 'c.hasSale', width: 100, formatter: esc },
                { label: 'Sözleşme', name: 'c_hasContract', index: 'c.hasContract', width: 90, formatter: esc },
                { label: 'Ürün', name: 'c_hasProduct', index: 'c.hasProduct', width: 80, formatter: esc },
                { label: 'Kara liste', name: 'c_blacklisted', index: 'c.blacklisted', width: 90, formatter: esc },
                { label: 'Temsilci', name: 'u_fullName', index: 'u.fullName', width: 160, formatter: esc },
                { label: 'Kayıt tarihi', name: 'c_registerDate', index: 'c.registerDate', width: 100, formatter: esc },
                { label: 'Kaydı açan', name: 'c_registeredBy', index: 'c.registeredBy', width: 150, formatter: esc },
                { label: 'Son görüşme', name: 'c_lastVisitDate', index: 'c.lastVisitDate', width: 100, formatter: esc },
                { label: 'Not', name: 'c_note', index: 'c.note', width: 240, formatter: esc }
            ],
            pager: '#jqGridPager',
            fluidHeight: false,
            height: 'auto',
            // Sütun çok: ekrana sıkıştırılmaz, yatay kaydırılır
            autowidth: true,
            shrinkToFit: false,
            fluidWidth: false,
            rowNum: 25,
            rowList: [25, 50, 100],
            onSelectRow: function (rowid) { $t.getSelectedId(rowid); },
            loadComplete: function (data) {
                if (!data || data['resCode'] === undefined) { return; }
                if (Number(data['resCode']) !== 0) { $t.error(data['resMsg'] || 'Liste alınamadı.'); return; }
                $t.data.isManager = !!(data['resObject'] && data['resObject']['isManager']);
                $('#btnImport, #btnExport').prop('hidden', !$t.data.isManager);
            },
            loadError: function () { $t.error('Sunucuya ulaşılamadı. Sayfayı yenileyin.'); }
        });
    },

    reloadGrid: function (resetPage) {
        const param = {
            postData: {
                CUSTOMER_TYPE: $('#F_CUSTOMER_TYPE').val() || '',
                ARRIVAL_TYPE: $('#F_ARRIVAL_TYPE').val() || '',
                REP_USER_ID: $('#F_REP_USER_ID').val() || '',
                Q: $.trim($('#SEARCH').val())
            }
        };
        if (resetPage) { param.page = 1; }
        $('#jqGrid').jqGrid('setGridParam', param).trigger('reloadGrid');
    },

    error: function (text) {
        $.fn.ntyi({ type: 'error', layout: 'topRight', text: text });
    },

    info: function (text) {
        $.fn.ntyi({ type: 'information', layout: 'topRight', text: text });
    },

    // Ortak POST: hata mesajı noty ile; başarılıysa done(result)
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

    getSelectedId: function (customerId) {
        const $t = $.DLNFrame;
        $t.post('getSelectedId', { CUSTOMER_ID: customerId }, function (result) { $t.openCustomer(result['records']); });
    },

    openCustomer: function (c) {
        if (crmDraft.busy('#modalCustomer', function () { $.DLNFrame.openCustomer(c); })) { return; }
        const $t = $.DLNFrame;
        const isManager = $t.data.isManager;
        const v = c || {};
        $('#modalCustomerTitle').text(c ? c.customerName : 'Yeni müşteri');
        $('#CUSTOMER_ID').val(v.customerId || '');
        $('#CUSTOMER_NAME').val(v.customerName || '');
        $('#CUSTOMER_CODE').val(v.customerCode || '');
        $('#CUSTOMER_TYPE').val(v.customerType || '').trigger('change');
        $('#REP_USER_ID').val(v.repUserId || '').trigger('change').prop('disabled', !isManager);
        $('#BRANCH_NAME').val(v.branch || '');
        // Listede olmayan eski yazım kaybolmasın diye seçeneğe eklenir
        const $tariff = $('#TARIFF_NAME');
        if (v.tariffName && !$tariff.find('option').filter(function () { return this.value === v.tariffName; }).length) {
            $tariff.append(new Option(v.tariffName, v.tariffName));
        }
        $tariff.val(v.tariffName || '').trigger('change');
        $('#TARIFF_FACTOR').val(v.tariffFactor || '');
        $('#SOCIAL_MEDIA').val(v.socialMedia || '');
        $('#TAX_NO').val(v.taxNo || '');
        $('#TAX_OFFICE').val(v.taxOffice || '');
        $('#AUTHORIZED_NAME').val(v.authorizedName || '');
        $('#CREDIT_LIMIT').val(v.creditLimit || '');
        $('#DISCOUNT_RATE').val(v.discountRate || '');
        $('#CUSTOMER_GROUP').val(v.customerGroup || '');
        $('#HAS_STAFF').val(v.hasStaff || '').trigger('change');
        $('#HAS_SALE').val(v.hasSale || '').trigger('change');
        $('#HAS_OFFER').val(v.hasOffer || '').trigger('change');
        $('#HAS_CONTRACT').val(v.hasContract || '').trigger('change');
        $('#HAS_PRODUCT').val(v.hasProduct || '').trigger('change');
        $('#BLACKLISTED').val(v.blacklisted || '').trigger('change');
        $('#OFFICIAL_TITLE').val(v.officialTitle || '');
        $('#MOBILE_PHONE').val(v.mobilePhone || '');
        $('#COUNTRY').val(v.country || '');
        $('#ARRIVAL_TYPE').val(v.arrivalType || '');
        $('#ritmaInfo').text([['Kayıt tarihi', v.registerDate], ['Kaydı açan', v.registeredBy], ['Son görüşme', v.lastVisitDate]]
            .filter(function (x) { return x[1]; }).map(function (x) { return x[0] + ': ' + x[1]; }).join(' · '));
        $('#CITY').val(v.city || '');
        $('#DISTRICT').val(v.district || '');
        $('#PHONE').val(v.phone || '');
        $('#EMAIL').val(v.email || '');
        $('#ADDRESS').val(v.address || '');
        $('#NOTE').val(v.note || '');
        $('#ACTIVE_FL').prop('checked', v.activeFl !== 'N');
        $('#btnCustomerDelete').prop('hidden', !c || !isManager);
        $('#contactSection').prop('hidden', !c);
        $t.renderContacts(v.contacts || []);
        $('#modalCustomer').modal('show');
    },

    saveCustomer: function () {
        const $t = $.DLNFrame;
        if (!$.trim($('#CUSTOMER_NAME').val())) { $t.error('Müşteri adını girin.'); return; }
        if (!$('#CUSTOMER_TYPE').val()) { $t.error('Tür seçin.'); return; }
        const data = { ACTIVE_FL: $('#ACTIVE_FL').prop('checked') ? 'Y' : 'N' };
        ['CUSTOMER_ID', 'CUSTOMER_NAME', 'CUSTOMER_CODE', 'CUSTOMER_TYPE', 'REP_USER_ID', 'BRANCH_NAME', 'TARIFF_NAME', 'TARIFF_FACTOR', 'OFFICIAL_TITLE', 'MOBILE_PHONE', 'SOCIAL_MEDIA', 'TAX_NO', 'TAX_OFFICE', 'AUTHORIZED_NAME', 'CREDIT_LIMIT', 'DISCOUNT_RATE', 'CUSTOMER_GROUP', 'HAS_STAFF', 'HAS_SALE', 'HAS_OFFER', 'HAS_CONTRACT', 'HAS_PRODUCT', 'BLACKLISTED', 'COUNTRY', 'ARRIVAL_TYPE', 'CITY', 'DISTRICT',
            'PHONE', 'EMAIL', 'ADDRESS', 'NOTE'].forEach(function (id) { data[id] = $('#' + id).val() || ''; });
        const isNew = !data.CUSTOMER_ID;

        $t.post('setCustomer', data, function (result) {
            $t.info(result['resMsg']);
            $t.reloadGrid(false);
            // Yeni müşteride pencere açık kalır: hekim / kişiler hemen girilebilsin
            if (isNew) { $t.getSelectedId(result['resObject']['customerId']); }
            else { $('#modalCustomer').modal('hide'); }
        });
    },

    deleteCustomer: function () {
        const $t = $.DLNFrame;
        const id = $('#CUSTOMER_ID').val();
        $t.confirm('"' + $('#CUSTOMER_NAME').val() + '" silinsin mi?', function () {
            $t.post('setCustomerDelete', { CUSTOMER_ID: id }, function (result) {
                $('#modalCustomer').modal('hide');
                $t.info(result['resMsg']);
                $t.reloadGrid(false);
            });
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

    /* ---------- Excel'e aktarma ---------- */

    exportList: function () {
        const $t = $.DLNFrame;
        const $btn = $('#btnExport');
        $.ajaxq('frame', {
            url: proxyPath + modulePath + 'getExcelList',
            type: 'POST',
            dataType: 'json',
            data: {
                Q: $.trim($('#SEARCH').val()),
                CUSTOMER_TYPE: $('#F_CUSTOMER_TYPE').val() || '',
                ARRIVAL_TYPE: $('#F_ARRIVAL_TYPE').val() || '',
                REP_USER_ID: $('#F_REP_USER_ID').val() || ''
            },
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
    },

    /* ---------- Hekim ve kişiler ---------- */

    renderContacts: function (list) {
        const $t = $.DLNFrame;
        $t.data.contacts = list;
        const $body = $('#contactRows').empty();
        list.forEach(function (k) {
            const $tr = $('<tr>');
            [k.contactName, k.gender, k.jobTitle, k.branch, k.phone, k.country, k.arrivalType, k.registerDate, k.activeFl === 'N' ? 'Pasif' : 'Aktif'].forEach(function (v) { $('<td>').text(v || '').appendTo($tr); });
            $('<td class="text-right">').append(
                $('<button type="button" class="btn btn-link btnContactEdit" title="Düzenle"><i class="fas fa-pen"></i></button>').attr('data-id', k.contactId),
                $('<button type="button" class="btn btn-link text-danger btnContactDelete" title="Sil"><i class="fas fa-times"></i></button>').attr('data-id', k.contactId)
            ).appendTo($tr);
            $body.append($tr);
        });
        $t.fillContact(null);
    },

    fillContact: function (contactId) {
        const k = $.DLNFrame.data.contacts.filter(function (x) { return String(x.contactId) === String(contactId); })[0] || {};
        $('#CONTACT_ID').val(k.contactId || '');
        $('#CONTACT_NAME').val(k.contactName || '');
        $('#CONTACT_COUNTRY').val(k.country || '');
        $('#CONTACT_ARRIVAL_TYPE').val(k.arrivalType || '');
        $('#GENDER').val(k.gender || '');
        $('#JOB_TITLE').val(k.jobTitle || '');
        $('#BRANCH').val(k.branch || '');
        $('#CONTACT_PHONE').val(k.phone || '');
    },

    saveContact: function () {
        const $t = $.DLNFrame;
        if (!$.trim($('#CONTACT_NAME').val())) { $t.error('Hekim / kişi adını girin.'); return; }
        const data = {};
        ['CUSTOMER_ID', 'CONTACT_ID', 'CONTACT_NAME', 'GENDER', 'JOB_TITLE', 'CONTACT_COUNTRY', 'CONTACT_ARRIVAL_TYPE', 'BRANCH', 'CONTACT_PHONE']
            .forEach(function (id) { data[id] = $('#' + id).val() || ''; });
        $t.post('setContact', data, function (result) {
            $t.renderContacts(result['resObject']['contacts']);
            $t.reloadGrid(false);
        });
    },

    deleteContact: function (contactId) {
        const $t = $.DLNFrame;
        $t.confirm('Kişi silinsin mi?', function () {
            $t.post('setContactDelete', { CUSTOMER_ID: $('#CUSTOMER_ID').val(), CONTACT_ID: contactId }, function (result) {
                $t.renderContacts(result['resObject']['contacts']);
                $t.reloadGrid(false);
            });
        });
    }
};
