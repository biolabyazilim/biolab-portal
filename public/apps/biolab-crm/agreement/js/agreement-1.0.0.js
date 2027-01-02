/**
 * Bio CRM — Anlaşmalar ve müşteri analizi
 *
 * - Anlaşma süresizdir; vazgeçen müşteri "Kaybedildi" yapılır.
 * - Liste (getGridList) her anlaşmanın sağlık durumunu aylık hacimden hesaplanmış getirir; sayaçlar aynı yanıttadır.
 * - Satıra tıklayınca anlaşma, son 12 ayın hacmi ve son görüşmeler açılır.
 * - Malzeme talebi: müşterinin branşına uyan malzemeler işaretli gelir, pencereden birimlere mail atılır (uzman da gönderir).
 * - Kayıt, silme ve Excel işlemleri yalnız satış müdüründe (kural sunucuda da uygulanır).
 */
const modulePath = 'app=../../../apps/biolab-crm/agreement/php/agreement-1.0.0@';
const FILTERS = '#F_HEALTH, #F_STATUS, #F_REP_USER_ID, #THRESHOLD, #VISIT_DAYS';
const FIELDS = ['AGREEMENT_ID', 'CUSTOMER_ID', 'TARIFF_NAME', 'TARIFF_FACTOR', 'DISCOUNT_RATE', 'PAYER', 'START_DATE', 'STATUS', 'LOST_DATE', 'LOST_REASON', 'COMPETITOR', 'NOTE', 'EMAIL', 'TAX_NO', 'TAX_OFFICE'];

$(document).ready(function () {
    $.DLNFrame.init();
    const files = ['general.json', 'crm_agreement/agreement-1.0.0.json'];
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

        $('#btnNew').on('click', function () { $t.openAgreement(null); });
        $('#btnSave').on('click', $t.save);
        $('#btnDelete').on('click', function () {
            $t.confirm('Anlaşma silinsin mi?', 'Evet, sil', function () {
                $t.post('setAgreementDelete', { AGREEMENT_ID: $('#AGREEMENT_ID').val() }, function (result) {
                    $('#modalAgreement').modal('hide');
                    $t.info(result['resMsg']);
                    $t.reloadGrid(false);
                });
            });
        });
        $('#btnFromTariff').on('click', function () {
            $t.confirm('Tarifesi olup anlaşma kaydı olmayan her müşteriye aktif anlaşma açılsın mı?', 'Evet, aç', function () {
                $t.post('setCreateFromTariff', {}, function (result) {
                    $t.info(result['resMsg']);
                    $t.reloadGrid(true);
                });
            });
        });
        // Yeni anlaşmada müşteri seçilince kayıtlı e-posta ve vergi bilgisi gelir
        $('#CUSTOMER_ID').on('select2:select select2:clear', function () {
            const id = $(this).val();
            $t.fillBilling({});
            $t.loadLines(id);
            if (id) { $t.post('getBilling', { CUSTOMER_ID: id }, function (result) { $t.fillBilling(result['resObject']); }); }
        });
        $('#lineRows').on('change', 'input', function () { $t.countLines(); });
        $('#btnSend').on('click', $t.send);
        $('#STATUS').on('change', function () { $('#lostPanel').prop('hidden', $(this).val() !== 'LOST'); });
        $('#modalAgreement').on('hidden.bs.modal', function () { $('#jqGrid').jqGrid('resetSelection'); });

        $('#btnExport').on('click', function () { $t.download('getExcelList', $(this)); });
        $('#btnTemplate').on('click', function () { $t.download('getVolumeTemplate', $(this)); });
        $('#btnImport').on('click', function () {
            $('#IMPORT_FILE').val('');
            $('#importPreview').empty();
            $('#btnImportRun').prop('disabled', true);
            $('#modalImport').modal('show');
        });
        $('#IMPORT_FILE').on('change', function () { $t.sendImport(false); });
        $('#btnImportRun').on('click', function () { $t.sendImport(true); });

        $('#btnPatients').on('click', function () {
            $('#PATIENT_FILE').val('');
            $('#patientPreview').empty();
            $('#matchPanel').prop('hidden', true);
            $('#btnPatientRun').prop('disabled', true);
            $('#modalPatients').modal('show');
        });
        $('#PATIENT_FILE').on('change', function () { $t.sendPatients(false); });
        $('#btnPatientRun').on('click', function () { $t.sendPatients(true); });
        $('#btnMap').on('click', function () { $t.mapName(false); });
        $('#btnMapIgnore').on('click', function () { $t.mapName(true); });
    },

    start: function () {
        const $t = $.DLNFrame;
        $t.initSelect('#F_HEALTH', 'getHEALTH', 'code', 'name', { placeholder: 'Tüm analiz durumları', allowClear: true });
        $t.initSelect('#F_STATUS', 'getSTATUS', 'code', 'name', { placeholder: 'Tüm kayıtlar', allowClear: true });
        $t.initSelect('#F_REP_USER_ID', 'getREP_USER_ID', 'userId', 'fullName', { placeholder: 'Tüm temsilciler', allowClear: true });
        $t.initModalSelect('#CUSTOMER_ID', 'getCUSTOMER_ID', 'customerId', 'customerName', 'Müşteri adı yazın', true);
        $t.initModalSelect('#PAYER', 'getPAYER', 'code', 'name', 'Seçin', true);
        $t.initModalSelect('#STATUS', 'getSTATUS', 'code', 'name', 'Seçin', false);
        $t.initModalSelect('#LOST_REASON', 'getLOST_REASON', 'code', 'name', 'Seçin', true);
        $t.initModalSelect('#TARIFF_NAME', 'getTARIFF_NAME', 'tariffName', 'tariffName', 'Seçin', true);
        $t.initSelect('#MAP_CUSTOMER_ID', 'getCUSTOMER_ID', 'customerId', 'customerName',
            { placeholder: 'Müşteri adı yazın', allowClear: true, dropdownParent: $('#modalPatients') });
        $('#MAP_NAME').select2({ placeholder: 'Ad seçin', width: '100%', dropdownParent: $('#modalPatients') });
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
            { placeholder: placeholder, allowClear: allowClear, dropdownParent: $('#modalAgreement') });
    },

    initGridList: function () {
        const $t = $.DLNFrame;
        const esc = function (v) { return $('<span>').text(v === null || v === undefined ? '' : v).html(); };
        const health = function (v, o, row) { return '<span class="crm-badge h-' + esc(row.health) + '">' + esc(v) + '</span>'; };
        const change = function (v) {
            if (v === null || v === undefined || v === '') { return ''; }
            return '<span class="' + (v < 0 ? 'crm-down' : 'crm-up') + '">' + (v > 0 ? '+' : '') + esc(v) + '%</span>';
        };
        const days = function (v, o, row) {
            return v === null || v === undefined ? '<span class="crm-sub">Hiç</span>' : esc(row.lastVisit) + ' <span class="crm-sub">(' + esc(v) + ' gün)</span>';
        };
        $('#jqGrid').jqg({
            url: proxyPath + modulePath + 'getGridList',
            datatype: 'json',
            postData: $t.filterData(),
            sortname: 'priority',
            sortorder: 'desc',
            colModel: [
                { label: 'ID', name: 'agreementId', key: true, hidden: true },
                { label: 'Firma No', name: 'code', width: 75, sortable: false, formatter: esc },
                { label: 'Müşteri', name: 'name', width: 260, formatter: esc },
                { label: 'Analiz', name: 'healthName', width: 130, formatter: health },
                { label: 'Son ay hasta', name: 'last', width: 95, align: 'right', formatter: esc },
                { label: 'Ortalama', name: 'average', width: 80, align: 'right', formatter: esc },
                { label: 'Değişim', name: 'change', width: 75, align: 'right', formatter: change },
                { label: 'Son görüşme', name: 'days', width: 140, formatter: days },
                { label: 'Temsilci', name: 'rep', width: 140, formatter: esc },
                { label: 'Tarife', name: 'tariff', width: 130, formatter: esc },
                { label: 'Şehir', name: 'city', width: 90, formatter: esc },
                { label: 'Kayıp nedeni', name: 'reason', width: 170, sortable: false, formatter: esc }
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
                // Eksi kimlik: anlaşması olmayan müşteri → o müşteri seçili yeni anlaşma
                if (Number(rowid) < 0) { $t.openForCustomer(-Number(rowid), $('#jqGrid').jqGrid('getCell', rowid, 'name')); return; }
                $t.post('getSelectedId', { AGREEMENT_ID: rowid }, function (result) { $t.openAgreement(result['records']); });
            },
            loadComplete: function (data) {
                $t.busy(false);
                if (!data || data['resCode'] === undefined) { return; }
                if (Number(data['resCode']) !== 0) { $t.error(data['resMsg'] || 'Liste alınamadı.'); return; }
                const o = data['resObject'] || {};
                $t.data.isManager = !!o.isManager;
                $('.crm-manager').prop('hidden', !$t.data.isManager);
                const s = o.stats || {};
                $('#statActive').text(s.active);
                $('#statAction').text(s.action);
                $('#statFalling').text(s.falling);
                $('#statNeglected').text(s.neglected);
                $('#statLost').text(s.lost);
                $('#lastMonth').text(o.lastMonth ? 'Hacim verisi: son ay ' + o.lastMonth
                    : 'Henüz hacim yüklenmedi. Düşen / uyuyan müşteriler hacim yüklenince hesaplanır.');
            },
            loadError: function () { $t.busy(false); $t.error('Sunucuya ulaşılamadı. Sayfayı yenileyin.'); }
        });
    },

    filterData: function () {
        return {
            Q: $.trim($('#SEARCH').val()),
            HEALTH: $('#F_HEALTH').val() || '',
            STATUS: $('#F_STATUS').val() || '',
            REP_USER_ID: $('#F_REP_USER_ID').val() || '',
            THRESHOLD: $('#THRESHOLD').val() || '',
            VISIT_DAYS: $('#VISIT_DAYS').val() || ''
        };
    },

    // Yükleme göstergesi: metin verilirse açılır, false ise kapanır
    busy: function (text) {
        $('#busyText').text(text || '');
        $('#busyOverlay').prop('hidden', !text);
    },

    reloadGrid: function (resetPage) {
        const param = { postData: $.DLNFrame.filterData() };
        if (resetPage) { param.page = 1; }
        $('#jqGrid').jqGrid('setGridParam', param).trigger('reloadGrid');
    },

    openForCustomer: function (id, name) {
        const $t = $.DLNFrame;
        $t.openAgreement(null);
        const $customer = $('#CUSTOMER_ID');
        if (!$customer.find('option[value="' + id + '"]').length) { $customer.append(new Option($('<span>').html(name).text(), id)); }
        $customer.val(id).trigger('change').trigger('select2:select');
    },

    openAgreement: function (a) {
        if (crmDraft.busy('#modalAgreement', function () { $.DLNFrame.openAgreement(a); })) { return; }
        const $t = $.DLNFrame;
        const x = a || {};
        const $customer = $('#CUSTOMER_ID');
        $('#modalAgreementTitle').text(a ? a.customerName : 'Yeni anlaşma');
        $('#AGREEMENT_ID').val(x.agreementId || '');
        if (x.customerId && !$customer.find('option[value="' + Number(x.customerId) + '"]').length) {
            $customer.append(new Option(x.customerName, x.customerId));
        }
        $customer.val(x.customerId || '').trigger('change').prop('disabled', !!a);
        if (x.tariffName && !$('#TARIFF_NAME option').filter(function () { return this.value === x.tariffName; }).length) {
            $('#TARIFF_NAME').append(new Option(x.tariffName, x.tariffName));
        }
        $('#TARIFF_NAME').val(x.tariffName || '').trigger('change');
        $('#TARIFF_FACTOR').val(x.tariffFactor || '');
        $('#DISCOUNT_RATE').val(x.discountRate || '');
        $('#PAYER').val(x.payer || '').trigger('change');
        $('#START_DATE').val(x.startDate || '');
        $('#STATUS').val(x.status || 'ACTIVE').trigger('change');
        $('#LOST_DATE').val(x.lostDate || '');
        $('#LOST_REASON').val(x.lostReason || '').trigger('change');
        $('#COMPETITOR').val(x.competitor || '');
        $('#NOTE').val(x.note || '');
        $t.fillBilling(x);
        // Uzman yeni anlaşma açabilir; var olanı yalnız müdür değiştirir. Durum ve kayıp bilgisi her zaman müdürde.
        const editable = $t.data.isManager || !a;
        $t.data.materialsSent = false;
        $('#EMAIL, #TAX_NO, #TAX_OFFICE').prop('disabled', !editable);
        $('#TARIFF_NAME, #TARIFF_FACTOR, #DISCOUNT_RATE, #PAYER, #START_DATE, #NOTE').prop('disabled', !editable);
        $('#STATUS, #LOST_DATE, #LOST_REASON, #COMPETITOR').prop('disabled', !$t.data.isManager);
        $('#btnSave').prop('hidden', !editable);
        $('#btnDelete').prop('hidden', !a || !$t.data.isManager);

        const $volumes = $('#volumeRows').empty();
        (x.volumes || []).forEach(function (v) {
            $('<tr>').append([v.month, v.patient]
                .map(function (c, i) { return $('<td>').toggleClass('text-right', i > 0).text(c); })).appendTo($volumes);
        });
        $('#volumePanel, #visitPanel').prop('hidden', !a);
        $('#volumeEmpty').prop('hidden', !!(x.volumes && x.volumes.length));
        const $visits = $('#visitRows').empty();
        (x.visits || []).forEach(function (v) {
            $('<li>').append($('<strong>').text((v.date || 'Tarihsiz') + (v.rep ? ' · ' + v.rep : '') + ' '), document.createTextNode(v.note || '')).appendTo($visits);
        });
        $('#visitEmpty').prop('hidden', !!(x.visits && x.visits.length));
        $('#MAT_NOTE').val('');
        $t.loadLines(x.customerId);
        $('#modalAgreement').modal('show');
    },

    // Müşterinin branşına uyan malzemeler işaretli gelir
    loadLines: function (customerId) {
        const $t = $.DLNFrame;
        const id = String(customerId || '');
        $t.data.lineCustomer = id;
        $('#materialPanel').prop('hidden', true);
        $('#lineRows, #sentRows').empty();
        $t.countLines();
        if (!id) { return; }
        $t.post('getLines', { CUSTOMER_ID: id }, function (result) {
            if ($t.data.lineCustomer !== id) { return; }   // bu arada başka müşteri açıldı
            const o = result['resObject'];
            o.lines.forEach(function (l) {
                const $check = $('<input type="checkbox">').prop('checked', l.checked).attr({ 'data-id': l.id, 'aria-label': l.name });
                const $qty = $('<input type="number" min="1" max="100000" class="form-control crm-qty">').val(l.qty).attr('aria-label', l.name + ' miktarı');
                $('<tr>').append($('<td>').append($check), $('<td>').text(l.name), $('<td>').append($qty), $('<td>').text(l.measure || ''), $('<td>').text(l.unit))
                    .appendTo('#lineRows');
            });
            o.sent.forEach(function (s) { $('<li>').text('Gönderildi: ' + s).appendTo('#sentRows'); });
            $('#lineEmpty').prop('hidden', o.lines.length > 0);
            $('#materialPanel').prop('hidden', false);
            $t.countLines();
        });
    },

    countLines: function () {
        const n = $('#lineRows input:checked').length;
        $('#lineCount').text(n + ' malzeme seçili');
        $('#btnSend').prop('disabled', n === 0);
    },

    send: function () {
        const $t = $.DLNFrame;
        const id = $t.data.lineCustomer;
        const qty = {};
        $('#lineRows tr').each(function () {
            const $c = $(this).find('input:checkbox');
            if ($c.prop('checked')) { qty[$c.data('id')] = $(this).find('.crm-qty').val(); }
        });
        $t.confirm(Object.keys(qty).length + ' malzeme ilgili birimlere mail ile gönderilsin mi?', 'Evet, gönder', function () {
            $('#btnSend').prop('disabled', true);
            const data = { CUSTOMER_ID: id, NOTE: $('#MAT_NOTE').val(), QTY: qty, EMAIL: $('#EMAIL').val(), TAX_NO: $('#TAX_NO').val(), TAX_OFFICE: $('#TAX_OFFICE').val() };
            $.ajaxq('frame', {
                url: proxyPath + modulePath + 'setSend',
                type: 'POST',
                dataType: 'json',
                data: data,
                success: function (result) {
                    if (!result || Number(result['resCode']) !== 0) {
                        $t.error((result && result['resMsg']) || 'Gönderilemedi.');
                        $t.countLines();
                        return;
                    }
                    if (result['resObject'].partial) { $t.error(result['resMsg']); } else { $t.info(result['resMsg']); }
                    $t.data.materialsSent = true;
                    $('#MAT_NOTE').val('');
                    $t.loadLines(id);
                },
                error: function () { $t.error('Sunucuya ulaşılamadı.'); $t.countLines(); }
            });
        });
    },

    fillBilling: function (x) {
        $('#EMAIL').val(x.email || '');
        $('#TAX_NO').val(x.taxNo || '');
        $('#TAX_OFFICE').val(x.taxOffice || '');
    },

    save: function () {
        const $t = $.DLNFrame;
        if (!$('#CUSTOMER_ID').val()) { $t.error('Müşteri seçin.'); return; }
        const data = {};
        FIELDS.forEach(function (id) { data[id] = $('#' + id).val() || ''; });
        // Yeni anlaşmada işaretli malzemeler gönderilmediyse kayıttan sonra sorulur
        const askSend = !data.AGREEMENT_ID && !$t.data.materialsSent && $t.data.lineCustomer === String(data.CUSTOMER_ID) && $('#lineRows input:checked').length > 0;
        $t.post('setAgreement', data, function (result) {
            $('#modalAgreement').modal('hide');
            $t.info(result['resMsg']);
            $t.reloadGrid(false);
            if (askSend) { $t.send(); }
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

    confirm: function (text, yes, onYes) {
        $.fn.nty({
            type: 'error',
            text: $('<span>').text(text).html(),
            buttons: [
                { text: yes, onClick: function ($noty) { $noty.close(); onYes(); } },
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

    download: function (query, $btn) {
        const $t = $.DLNFrame;
        $btn.prop('disabled', true);
        $.ajaxq('frame', {
            url: proxyPath + modulePath + query,
            type: 'POST',
            dataType: 'json',
            data: $t.filterData(),
            success: function (result) {
                if (result && Number(result['resCode']) === 0 && result['resObject'] && result['resObject']['url']) {
                    window.location.href = result['resObject']['url'];   // ek olarak gelir; sayfa değişmez
                } else {
                    $t.error((result && result['resMsg']) || 'Excel hazırlanamadı.');
                }
            },
            error: function () { $t.error('Sunucuya ulaşılamadı.'); },
            complete: function () { $btn.prop('disabled', false); }
        });
    },

    mapName: function (ignore) {
        const $t = $.DLNFrame;
        const name = $('#MAP_NAME').val();
        const customerId = $('#MAP_CUSTOMER_ID').val();
        if (!name) { $t.error('Eşleştirilecek adı seçin.'); return; }
        if (!ignore && !customerId) { $t.error('Müşteri seçin.'); return; }
        $t.post('setNameMap', { NAME: name, CUSTOMER_ID: ignore ? '' : customerId, IGNORE: ignore ? 'Y' : 'N' }, function (result) {
            $t.info(result['resMsg']);
            $('#MAP_CUSTOMER_ID').val(null).trigger('change');
            $t.sendPatients(false);
        });
    },

    // Ön izleme ve aktarım aynı dosyayı gönderir; sunucuda dosya saklanmaz
    sendPatients: function (commit) {
        const $t = $.DLNFrame;
        const file = $('#PATIENT_FILE')[0].files[0];
        $('#btnPatientRun').prop('disabled', true);
        if (!file) { $('#patientPreview').empty(); return; }
        const fd = new FormData();
        fd.append('FILE', file, file.name);
        fd.append('COMMIT', commit ? 'Y' : 'N');
        $('#patientPreview').html('<i class="fas fa-circle-notch fa-spin"></i> ' + (commit ? 'Aktarılıyor…' : 'Okunuyor…'));
        $t.busy(commit ? 'Aktarılıyor, liste hazırlanıyor…' : 'Dosya okunuyor…');
        $.ajaxq('frame', {
            url: proxyPath + modulePath + 'setPatientImport',
            type: 'POST',
            dataType: 'json',
            data: fd,
            processData: false,
            contentType: false,
            success: function (result) {
                // Aktarım başarılıysa gösterge liste gelene kadar kalır
                if (!commit || !result || Number(result['resCode']) !== 0) { $t.busy(false); }
                if (!result || Number(result['resCode']) !== 0) {
                    $('#patientPreview').empty();
                    $t.error((result && result['resMsg']) || 'Dosya okunamadı.');
                    return;
                }
                if (commit) {
                    $('#modalPatients').modal('hide');
                    $t.info(result['resMsg']);
                    $t.reloadGrid(true);
                    return;
                }
                $t.showPatients(result['resObject']);
            },
            error: function () { $t.busy(false); $('#patientPreview').empty(); $t.error('Sunucuya ulaşılamadı.'); }
        });
    },

    showPatients: function (p) {
        const num = function (v) { return Number(v).toLocaleString('tr-TR'); };
        const $box = $('#patientPreview').empty();
        $('<p class="mb-2">').append($('<strong>').text(p.from + ' – ' + p.to + ': '),
            document.createTextNode(num(p.patientCount) + ' hasta · ' + num(p.newCount) + ' yeni kayıt')).appendTo($box);
        const $body = $('<tbody>');
        p.reps.forEach(function (r) { $('<tr>').append($('<td>').text(r.name), $('<td class="text-right">').text(num(r.patients))).appendTo($body); });
        $('<table class="crm-contacts">').append('<thead><tr><th>Temsilci</th><th class="text-right">Hasta</th></tr></thead>', $body).appendTo($box);
        const notes = [];
        if (!p.newCount) { notes.push('Bu listedeki kayıtların hepsi daha önce aktarılmış; aktarılacak yeni kayıt yok.'); }
        if (p.noBarcodeRows) { notes.push(num(p.noBarcodeRows) + ' satır barkodu boş olduğu için sayılmadı.'); }
        if (p.ignoredRows) { notes.push(num(p.ignoredRows) + ' satır "Sayma" denen adlara ait.'); }
        if (p.badRows) { notes.push(num(p.badRows) + ' satırda tarih ya da hasta no okunamadı.'); }
        if (p.partial) { notes.push('Liste ayın tamamını kapsamıyor: eksik ay, analizde düşüş gibi görünebilir.'); }
        const $ul = $('<ul class="crm-sub mb-0 mt-2">').appendTo($box);
        notes.forEach(function (n) { $('<li>').text(n).appendTo($ul); });

        const $names = $('#MAP_NAME').empty().append(new Option('', ''));
        p.unmatched.forEach(function (u) { $names.append(new Option(u.name + ' · ' + num(u.patients) + ' hasta', u.name)); });
        $names.val('').trigger('change');
        $('#unmatchedInfo').text('(' + num(p.unmatchedCount) + ' ad)');
        $('#matchPanel').prop('hidden', !p.unmatchedCount);
        $('#btnPatientRun').prop('disabled', p.newCount === 0);
    },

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
        $t.busy(commit ? 'Aktarılıyor, liste hazırlanıyor…' : 'Dosya okunuyor…');
        $.ajaxq('frame', {
            url: proxyPath + modulePath + 'setImport',
            type: 'POST',
            dataType: 'json',
            data: fd,
            processData: false,
            contentType: false,
            success: function (result) {
                // Aktarım başarılıysa gösterge liste gelene kadar kalır
                if (!commit || !result || Number(result['resCode']) !== 0) { $t.busy(false); }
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
                const p = result['resObject'];
                const $box = $('#importPreview').empty();
                $('<p class="mb-2">').append($('<strong>').text(p.title + ': '),
                    document.createTextNode(p.rowCount + ' satır · ' + p.newCount + ' yeni · ' + p.updateCount + ' güncellenecek · ' + p.skipCount + ' atlanacak')).appendTo($box);
                const $ul = $('<ul class="crm-sub mb-0">').appendTo($box);
                p.notes.forEach(function (n) { $('<li>').text(n).appendTo($ul); });
                $('#btnImportRun').prop('disabled', p.newCount + p.updateCount === 0);
            },
            error: function () { $t.busy(false); $('#importPreview').empty(); $t.error('Sunucuya ulaşılamadı.'); }
        });
    }
};
