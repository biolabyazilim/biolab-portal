/**
 * Bio CRM — Ziyaret planı (takvim)
 *
 * - Boş güne / saate dokunmak yeni plan açar; plana dokunmak ayrıntıyı açar; planlanan kayıt sürüklenerek taşınır.
 * - Telefonda liste, geniş ekranda hafta görünümüyle açılır.
 * - "Yeni müşteri" açıkken müşteri de oluşturulur ve kayıt sorumlusuna mail gider (kurallar sunucuda).
 */
const modulePath = 'app=../../../apps/biolab-crm/plan/php/plan-1.0.0@';
const PLAN_FIELDS = ['VISIT_ID', 'CUSTOMER_ID', 'NEW_NAME', 'NEW_TYPE', 'NEW_CITY', 'NEW_DISTRICT', 'NEW_ADDRESS', 'VISIT_DATE', 'VISIT_TYPE', 'CONTACT_NAME', 'CONTACT_PHONE', 'REP_USER_ID', 'NOTE'];

$(document).ready(function () {
    $.DLNFrame.init();
    const files = ['general.json', 'crm_plan/plan-1.0.0.json'];
    if (workInFrame) {
        $.DLN.LangManager.loadLanguageResource(files);
    } else {
        $.DLN.loginManager.checkLoginTimer($.DLN.loginManager, function () {
            $.DLN.LangManager.loadLanguageResource(files);
        });
    }
});

$.DLNFrame = {
    data: { calendar: null, isManager: false, canPlan: false, saving: false },

    init: function () {
        const $t = $.DLNFrame;
        const body = $('body');
        body.off('langLoaded.lang');
        body.on('langLoaded.lang', function () {
            $.DLN.LangManager.setLanguageTemplate($(document));
            $t.start();
        });

        $('.crm-tabs button').on('click', function () {
            const tab = $(this).data('tab');
            $('.crm-tabs button').removeClass('active');
            $(this).addClass('active');
            $('.crm-tab').prop('hidden', true);
            $('#tab-' + tab).prop('hidden', false);
            if (tab === 'calendar' && $t.data.calendar) { $t.data.calendar.updateSize(); $t.data.calendar.refetchEvents(); }
            if (tab === 'pending') { $t.loadPending(); }
            if (tab === 'settings') { $t.loadSettings(); }
        });
        $('#btnNew, #btnFab').on('click', function () { $t.openPlan(null); });
        $('#NEW').on('change', function () { $t.toggleNew(); });
        $('#CUSTOMER_ID').on('select2:select', function () { $('#lnkCall, #lnkMap').prop('hidden', true); });
        $('#F_REP_USER_ID').on('change', function () { if ($t.data.calendar) { $t.data.calendar.refetchEvents(); } });
        $('#btnSave').on('click', $t.save);
        $('#btnDone').on('click', function () { $t.setStatus('DONE', 'Ziyaret yapıldı olarak işaretlensin mi?', 'Evet, yapıldı'); });
        $('#btnCancelPlan').on('click', function () { $t.setStatus('CANCELLED', 'Plan iptal edilsin mi?', 'Evet, iptal et'); });
        $('#btnSettings').on('click', function () {
            $t.post('setSettings', { MANAGEMENT_EMAIL: $('#MANAGEMENT_EMAIL').val(), REGISTRAR_EMAIL: $('#REGISTRAR_EMAIL').val() }, function (result) {
                $t.info(result['resMsg']);
                $t.loadSettings();
            });
        });
        $('#pendingRows').on('click', '[data-register]', function () {
            const id = $(this).data('register');
            const code = $(this).closest('section').find('input').val();
            $t.confirm('Müşteri tanımlandı olarak işaretlensin mi? Temsilciye mail gider.', 'Evet, tanımlandı', function () {
                $t.post('setRegistered', { CUSTOMER_ID: id, CUSTOMER_CODE: code }, function (result) {
                    $t.done(result);
                    $t.loadPending();
                });
            });
        });
    },

    start: function () {
        const $t = $.DLNFrame;
        const slb = function (selector, query, value, text, select2) {
            $(selector).slb({
                field: { value: value, text: text, disabledFL: 'activeFl' },
                select2: select2,
                ajax: { url: proxyPath + modulePath + query }
            });
        };
        const modal = $('#modalPlan');
        slb('#CUSTOMER_ID', 'getCUSTOMER_ID', 'customerId', 'customerName', { placeholder: 'Müşteri adı yazın', allowClear: true, dropdownParent: modal });
        slb('#NEW_TYPE', 'getCUSTOMER_TYPE', 'code', 'name', { placeholder: 'Seçin', allowClear: true, dropdownParent: modal });
        slb('#REP_USER_ID', 'getREP_USER_ID', 'userId', 'fullName', { placeholder: 'Ben', allowClear: true, dropdownParent: modal });
        slb('#F_REP_USER_ID', 'getREP_USER_ID', 'userId', 'fullName', { placeholder: 'Tüm temsilciler', allowClear: true });
        // Önce yetki öğrenilir: kayıt sorumlusu takvimi görmez
        $t.loadPending(function (o) {
            $t.data.isManager = o.isManager;
            $t.data.canPlan = o.canPlan;
            $('.crm-manager').prop('hidden', !o.isManager);
            $('.crm-plan').prop('hidden', !o.canPlan);
            if (o.canPlan) { $t.initCalendar(); $t.openFromRadar(); return; }
            $('.crm-tabs button[data-tab="calendar"]').prop('hidden', true);
            $('.crm-tabs button[data-tab="pending"]').trigger('click');
        });
    },

    initCalendar: function () {
        const $t = $.DLNFrame;
        const phone = window.matchMedia('(max-width: 767px)').matches;
        const views = 'dayGridMonth,timeGridWeek,timeGridDay,listWeek';
        $t.data.calendar = new FullCalendar.Calendar($('#calendar')[0], {
            locale: 'tr',
            firstDay: 1,
            initialView: phone ? 'listWeek' : 'timeGridWeek',
            headerToolbar: phone ? { left: 'prev,next', center: 'title', right: 'today' } : { left: 'prev,next today', center: 'title', right: views },
            footerToolbar: phone ? { center: views } : false,
            buttonText: { today: 'Bugün', month: 'Ay', week: 'Hafta', day: 'Gün', list: 'Liste' },
            height: 'auto',
            nowIndicator: true,
            allDaySlot: false,
            slotMinTime: '07:00:00',
            slotMaxTime: '22:00:00',
            defaultTimedEventDuration: '01:00',
            dayMaxEvents: 3,
            editable: true,
            eventDurationEditable: false,
            longPressDelay: 350,
            noEventsContent: 'Bu hafta plan yok. Eklemek için + düğmesine basın.',
            events: function (range, success, failure) {
                $t.post('getEvents', { START: range.startStr.slice(0, 10), END: range.endStr.slice(0, 10), REP_USER_ID: $('#F_REP_USER_ID').val() || '' }, function (result) {
                    success(result['resObject'].events.map(function (e) {
                        const planned = e.status === 'PLANNED';
                        return { id: e.id, title: e.title, start: e.start, startEditable: planned, className: 'ev-' + (planned && e.isNew ? 'NEW' : e.status) };
                    }));
                }, failure);
            },
            dateClick: function (info) {
                $t.openPlan(null, info.dateStr.length === 10 ? info.dateStr + 'T09:00' : info.dateStr.slice(0, 16));
            },
            eventClick: function (info) {
                $t.post('getPlan', { VISIT_ID: info.event.id }, function (result) { $t.openPlan(result['resObject']); });
            },
            eventDrop: function (info) {
                const to = moment(info.event.start);
                $t.confirm(info.event.title + ' → ' + to.format('DD.MM.YYYY HH:mm') + ' tarihine taşınsın mı?', 'Evet, taşı', function () {
                    $t.post('setPlanMove', { VISIT_ID: info.event.id, VISIT_DATE: to.format('YYYY-MM-DDTHH:mm') }, function (result) {
                        $t.done(result);
                        $t.data.calendar.refetchEvents();
                    }, info.revert);
                }, info.revert);
            }
        });
        $t.data.calendar.render();
    },

    // Panodaki "Planla": müşteri listesi yüklenince o müşteri seçili yeni plan açılır
    openFromRadar: function (tries) {
        const $t = $.DLNFrame;
        const raw = sessionStorage.getItem('crmPlanCustomer');
        if (!raw) { return; }
        if ($('#CUSTOMER_ID option').length < 2 && (tries || 0) < 50) {
            setTimeout(function () { $t.openFromRadar((tries || 0) + 1); }, 200);
            return;
        }
        sessionStorage.removeItem('crmPlanCustomer');
        const x = JSON.parse(raw);
        $t.openPlan(null);
        if (!$('#CUSTOMER_ID option[value="' + Number(x.id) + '"]').length) { $('#CUSTOMER_ID').append(new Option(x.name, x.id)); }
        $('#CUSTOMER_ID').val(x.id).trigger('change');
    },

    toggleNew: function () {
        const isNew = $('#NEW').prop('checked');
        $('#newBox').prop('hidden', !isNew);
        $('#existingBox').prop('hidden', isNew);
    },

    openPlan: function (p, at) {
        if (crmDraft.busy('#modalPlan', function () { $.DLNFrame.openPlan(p, at); })) { return; }
        const $t = $.DLNFrame;
        if (!$t.data.canPlan) { return; }
        const x = p || {};
        const editable = !p || p.status === 'PLANNED';
        const $customer = $('#CUSTOMER_ID');
        $('#modalPlanTitle').text(p ? p.customerName : 'Yeni plan');
        $('#VISIT_ID').val(x.visitId || '');
        $('#NEW').prop('checked', false);
        $('#newSwitch').prop('hidden', !!p);
        $t.toggleNew();
        if (x.customerId && !$customer.find('option[value="' + Number(x.customerId) + '"]').length) {
            $customer.append(new Option(x.customerName, x.customerId));
        }
        $customer.val(x.customerId || '').trigger('change').prop('disabled', !!p);
        $('#NEW_NAME, #NEW_CITY, #NEW_DISTRICT, #NEW_ADDRESS').val('');
        $('#NEW_TYPE').val('').trigger('change');
        // Varsayılan: seçilen güne, yoksa bir sonraki tam saate
        $('#VISIT_DATE').val(x.visitDate || at || moment().add(1, 'hour').startOf('hour').format('YYYY-MM-DDTHH:mm'));
        $('#VISIT_TYPE').val(x.visitType || 'Yüzyüze');
        $('#CONTACT_NAME').val(x.contactName || '');
        $('#CONTACT_PHONE').val(x.contactPhone || '');
        $('#REP_USER_ID').val(x.repUserId || '').trigger('change');
        $('#NOTE').val(x.note || '');
        $('#VISIT_DATE, #VISIT_TYPE, #CONTACT_NAME, #CONTACT_PHONE, #REP_USER_ID, #NOTE').prop('disabled', !editable);
        const tel = String(x.contactPhone || '').replace(/[^\d+]/g, '');
        $('#lnkCall').prop('hidden', !tel).attr('href', 'tel:' + tel);
        $('#lnkMap').prop('hidden', !x.address).attr('href', 'https://www.google.com/maps/search/?api=1&query=' + encodeURIComponent(x.address || ''));
        $('#btnSave').prop('hidden', !editable);
        $('#btnDone, #btnCancelPlan').prop('hidden', !p || !editable);
        $('#modalPlan').modal('show');
    },

    save: function () {
        const $t = $.DLNFrame;
        if ($t.data.saving) { return; }
        const data = { NEW: $('#NEW').prop('checked') ? 'Y' : 'N' };
        PLAN_FIELDS.forEach(function (id) { data[id] = $('#' + id).val() || ''; });
        if (data.NEW === 'Y' ? !data.NEW_NAME.trim() : !data.CUSTOMER_ID) { $t.error(data.NEW === 'Y' ? 'Yeni müşterinin adını yazın.' : 'Müşteri seçin ya da yeni müşteri tanımlayın.'); return; }
        if (!data.VISIT_DATE) { $t.error('Tarih ve saat seçin.'); return; }
        // Mail gönderimi sürerken ikinci kez basılmasın
        $t.data.saving = true;
        $('#btnSave').prop('disabled', true);
        const release = function () { $t.data.saving = false; $('#btnSave').prop('disabled', false); };
        $t.post('setPlan', data, function (result) {
            release();
            $('#modalPlan').modal('hide');
            $t.done(result);
            $t.data.calendar.refetchEvents();
            if (data.NEW === 'Y') {
                $('#CUSTOMER_ID').slb({ field: { value: 'customerId', text: 'customerName', disabledFL: 'activeFl' },
                    select2: { placeholder: 'Müşteri adı yazın', allowClear: true, dropdownParent: $('#modalPlan') },
                    ajax: { url: proxyPath + modulePath + 'getCUSTOMER_ID' } });
                $t.loadPending();
            }
        }, release);
    },

    setStatus: function (status, question, yes) {
        const $t = $.DLNFrame;
        $t.confirm(question, yes, function () {
            $t.post('setPlanStatus', { VISIT_ID: $('#VISIT_ID').val(), STATUS: status, NOTE: $('#NOTE').val() }, function (result) {
                $('#modalPlan').modal('hide');
                $t.done(result);
                $t.data.calendar.refetchEvents();
            });
        });
    },

    loadPending: function (then) {
        const $t = $.DLNFrame;
        $t.post('getPending', {}, function (result) {
            const o = result['resObject'];
            $('#pendingCount').text(o.rows.length).prop('hidden', !o.rows.length);
            $('#pendingEmpty').prop('hidden', o.rows.length > 0);
            const $box = $('#pendingRows').empty();
            o.rows.forEach(function (r) {
                const $s = $('<section class="crm-panel">');
                $('<h6 class="crm-panel-title">').text(r.name).appendTo($s);
                $('<p class="mb-2">').text([r.type, r.contact, r.phone, r.place].filter(Boolean).join(' · ')).appendTo($s);
                $('<p class="crm-sub">').text('Temsilci: ' + (r.rep || '-')).appendTo($s);
                if (o.canRegister) {
                    $('<div class="input-group mb-3">').append(
                        $('<input type="text" class="form-control" maxlength="20" placeholder="Firma no (varsa)" aria-label="Firma no">'),
                        $('<div class="input-group-append">').append($('<button type="button" class="btn btn-success"><i class="fas fa-check"></i> Tanımlandı</button>').attr('data-register', r.id))
                    ).appendTo($s);
                }
                $box.append($s);
            });
            if (then) { then(o); }
        });
    },

    loadSettings: function () {
        $.DLNFrame.post('getSettings', {}, function (result) {
            $('#MANAGEMENT_EMAIL').val(result['resObject'].management);
            $('#REGISTRAR_EMAIL').val(result['resObject'].registrar);
        });
    },

    // Kayıt yapıldı; mail gidemediyse ayrıca uyarı gösterilir
    done: function (result) {
        $.DLNFrame.info(result['resMsg']);
        const warning = result['resObject'] && result['resObject'].warning;
        if (warning) { $.DLNFrame.error(warning); }
    },

    post: function (query, data, done, fail) {
        const $t = $.DLNFrame;
        $.ajaxq('frame', {
            url: proxyPath + modulePath + query,
            type: 'POST',
            dataType: 'json',
            data: data,
            success: function (result) {
                if (result && Number(result['resCode']) === 0 && result['resObject']) { done(result); return; }
                $t.error((result && result['resMsg']) || 'İşlem yapılamadı.');
                if (fail) { fail(); }
            },
            error: function () {
                $t.error('Sunucuya ulaşılamadı.');
                if (fail) { fail(); }
            }
        });
    },

    confirm: function (text, yes, onYes, onNo) {
        $.fn.nty({
            type: 'error',
            text: $('<span>').text(text).html(),
            buttons: [
                { text: yes, onClick: function ($noty) { $noty.close(); onYes(); } },
                { text: 'Vazgeç', onClick: function ($noty) { $noty.close(); if (onNo) { onNo(); } } }
            ]
        });
    },

    error: function (text) {
        $.fn.ntyi({ type: 'error', layout: 'topRight', text: text });
    },

    info: function (text) {
        $.fn.ntyi({ type: 'information', layout: 'topRight', text: text });
    }
};
