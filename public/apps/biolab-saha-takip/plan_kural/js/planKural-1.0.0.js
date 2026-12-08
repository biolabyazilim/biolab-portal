/**
 * Saha Takip — Planlama özel kuralları
 *
 * - Solda kural listesi (süzgeç: tür, durum [geçerli / başlamadı / bitti], uygula, arama).
 * - Sağda form. Kural türüne göre: personel / firma alanları ve değer kutusu (gün, saat aralığı, hafta, dk) değişir.
 *   Seçilen değer RULE_VALUE'ya yazılır (gün no, "09:00-17:00", hafta, dk).
 * - Doğrulama sunucuda (sınırlar planlama ayarlarından); çakışan uygulanan kural kaydedilmez.
 * Sunucu tarafı: php/planKural-1.0.0.php · tür tanımları: BIO\SHT\PlanRule · docs/planlama.md §3
 */
const modulePath = 'app=../../../apps/biolab-saha-takip/plan_kural/php/planKural-1.0.0@';
const langFiles = ['general.json', 'sht_plan_kural/planKural-1.0.0.json'];
const STAFF_TYPES = ['STAFF_OFF_DAY', 'STAFF_HOURS', 'STAFF_LEAVE'];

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
    data: { lang: null, selectedId: null },
    form: '#editFormKural',

    init: function () {
        const $t = $.DLNFrame;
        $('body').off('langLoaded.lang').on('langLoaded.lang', function () {
            $t.data.lang = getLangDatas();
            $.DLN.LangManager.setLanguageTemplate($(document));
            $.DLN.plugin.init();
            $t.initSelects();
            $t.initGridList();
            $t.clearForm();
        });
        $('#btnNew').click($t.clearForm);
        $('#btnSave').click($t.save);
        $('#btnDelete').click($t.remove);
        $('#btnGridSearch').click($t.reload);
        $('#gridSearchField').keyup($t.reload);
        $('#FILTER_TYPE, #FILTER_STATE, #FILTER_APPLY').change($t.reload);
        $('#RULE_TYPE').change(function () { $t.applyType(); if (!$('#RULE_ID').val()) { $t.writeValue($(this).val(), null); } });
    },

    initSelects: function () {
        $('#PERSONEL_ID').slb({
            field: { value: 'personelId', text: 'personelText', disabledFL: 'activeFl' },
            select2: { placeholder: '', allowClear: true, minimumResultsForSearch: 0 },
            ajax: { url: proxyPath + modulePath + 'getPERSONEL_ID' }
        });
        $('#CUSTOMER_ID').slb({
            field: { value: 'customerId', text: 'customerText', disabledFL: 'activeFl' },
            select2: { placeholder: '', allowClear: true, minimumResultsForSearch: 0 },
            ajax: { url: proxyPath + modulePath + 'getCUSTOMER_ID' }
        });
        // Ortak ziyaret: ana firma
        $('#V_FIRM').slb({
            field: { value: 'customerId', text: 'customerText', disabledFL: 'activeFl' },
            select2: { placeholder: '', allowClear: true, minimumResultsForSearch: 0, width: '100%' },
            ajax: { url: proxyPath + modulePath + 'getCUSTOMER_ID' }
        });
    },

    /** Kural türüne göre görünen alanlar, açıklama ve değer kutusu */
    applyType: function () {
        const L_ = $.DLNFrame.data.lang;
        const type = $('#RULE_TYPE').val();
        const staff = STAFF_TYPES.indexOf(type) >= 0;
        $('#typeHelp').text(L_['TH_' + type] || '');
        $('#grpCustomer').prop('hidden', staff);
        $('#lblPersonel').text(staff ? L_['PERSONEL_ID'] : L_['PERSONEL_OPTIONAL']);
        $('.pk-v').prop('hidden', true);
        $('#V_HINT').text('');
        if (type === 'STAFF_OFF_DAY') { $('#V_DAY').prop('hidden', false); }
        else if (type === 'FIRM_FIXED_DAY') { $('#V_DAYS').prop('hidden', false); $('#V_HINT').text(L_['FIXED_DAYS_HINT']); }
        else if (type === 'STAFF_HOURS' || type === 'FIRM_HOURS') { $('#V_HOURS').prop('hidden', false); }
        else if (type === 'FIRM_INTERVAL') { $('#V_NUM_GROUP').prop('hidden', false); $('#V_UNIT').text(L_['WEEK']); $('#V_HINT').text(L_['INTERVAL_HINT']); }
        else if (type === 'FIRM_DURATION') { $('#V_NUM_GROUP').prop('hidden', false); $('#V_UNIT').text(L_['MIN']); $('#V_HINT').text(L_['DURATION_HINT']); }
        else if (type === 'FIRM_JOINT') { $('#V_FIRM_GROUP').prop('hidden', false); $('#V_HINT').text(L_['JOINT_HINT']); }
        else { $('#V_NONE').prop('hidden', false); }
    },

    /** Değer kutusundan RULE_VALUE */
    readValue: function () {
        const type = $('#RULE_TYPE').val();
        if (type === 'STAFF_OFF_DAY') { return $('#V_DAY').val(); }
        if (type === 'FIRM_FIXED_DAY') { return $('.v-days:checked').map(function () { return this.value; }).get().join(','); }
        if (type === 'STAFF_HOURS' || type === 'FIRM_HOURS') { return ($('#V_FROM').val() || '') + '-' + ($('#V_TO').val() || ''); }
        if (type === 'FIRM_INTERVAL' || type === 'FIRM_DURATION') { return $('#V_NUM').val(); }
        if (type === 'FIRM_JOINT') { return $('#V_FIRM').val() || ''; }
        return '';
    },

    /** RULE_VALUE'dan değer kutusu */
    writeValue: function (type, v) {
        if (type === 'STAFF_OFF_DAY') { $('#V_DAY').val(v || '1'); }
        else if (type === 'FIRM_FIXED_DAY') { const on = String(v || '1').split(','); $('.v-days').each(function () { this.checked = on.indexOf(this.value) >= 0; }); }
        else if (type === 'STAFF_HOURS' || type === 'FIRM_HOURS') {
            const p = String(v || (type === 'FIRM_HOURS' ? '08:00-12:00' : '09:00-17:00')).split('-');
            $('#V_FROM').val(p[0]); $('#V_TO').val(p[1]);
        } else if (type === 'FIRM_INTERVAL' || type === 'FIRM_DURATION') { $('#V_NUM').val(v || ''); }
        else if (type === 'FIRM_JOINT') { $('#V_FIRM').val(v ? String(v) : null).trigger('change.select2'); }
    },

    // ---------- Liste ----------

    postData: function () {
        return {
            TYPE: $('#FILTER_TYPE').val() || '',
            STATE: $('#FILTER_STATE').val() || 'ACTIVE',
            APPLY: $('#FILTER_APPLY').val() || 'ALL',
            Q: $('#gridSearchField').val()
        };
    },

    initGridList: function () {
        const $t = $.DLNFrame;
        const $d = $t.data;
        const L_ = $d.lang;
        const esc = function (s) { return $('<div>').text(s == null ? '' : String(s)).html(); };
        $('#jqGrid').jqg({
            url: proxyPath + modulePath + 'getGridList',
            sortname: 'mt.startDate',
            sortorder: 'desc',
            postData: $t.postData(),
            colModel: [
                { label: 'ID', name: 'ruleId', index: 'mt.ruleId', key: true, hidden: true },
                { label: L_['COL_TYPE'], name: 'typeText', index: 'mt.ruleType', width: 130,
                    formatter: function (v, o, r) { return '<span class="pk-type pk-' + r.ruleType + '">' + esc(v) + '</span>' + (r.suggested === 'Y' ? '<span class="pk-sug">' + esc(L_['SUGGESTED']) + '</span>' : ''); } },
                { label: L_['COL_TARGET'], name: 'customer', index: 'c.customerName', width: 200,
                    formatter: function (v, o, r) {
                        const staff = STAFF_TYPES.indexOf(r.ruleType) >= 0;
                        return '<div class="pk-target">' + esc(staff ? r.personel : r.customer)
                            + (!staff ? '<small>' + esc(r.personel || L_['ALL_STAFF']) + '</small>' : '') + '</div>';
                    } },
                { label: L_['COL_VALUE'], name: 'valueText', index: 'valueText', width: 120, sortable: false },
                { label: L_['COL_PERIOD'], name: 'period', index: 'mt.startDate', width: 160,
                    formatter: function (v, o, r) { return esc(v) + '<span class="pk-state pk-state-' + r.state + '">' + esc(L_['STATE_' + r.state]) + '</span>'; } },
                { label: L_['COL_SOURCE'], name: 'source', index: 'mt.source', width: 150 },
                { label: L_['COL_APPLY'], name: 'applyFl', index: 'mt.applyFl', width: 60, align: 'center',
                    formatter: function (v) { return v === 'Y' ? '<i class="fas fa-check text-success"></i>' : '<span class="pk-apply-N">' + esc(L_['FL_NO_TEXT']) + '</span>'; } },
                { name: 'ruleType', hidden: true }, { name: 'personel', hidden: true }, { name: 'state', hidden: true }, { name: 'suggested', hidden: true }
            ],
            pager: '#jqGridPager',
            fluidHeight: false,
            height: '470',
            rowNum: 25,
            rowList: [25, 50, 100],
            onSelectRow: function (rowid) {
                $d.selectedId = $(this).getRowData(rowid)['ruleId'];
                $t.load();
            }
        });
    },

    reload: function () {
        $('#jqGrid').jqGrid('setGridParam', { page: 1, datatype: 'json', postData: $.DLNFrame.postData() }).trigger('reloadGrid');
    },

    // ---------- Form ----------

    load: function () {
        const $t = $.DLNFrame;
        const L_ = $t.data.lang;
        $.SHT.post(modulePath, 'getSelectedId', { SELECTED_ID: $t.data.selectedId }, function (result) {
            const r = (result['records'] || [])[0];
            if (!r) { return; }
            $('#RULE_ID').val(r.ruleId);
            $('#RULE_TYPE').val(r.ruleType);
            $t.applyType();
            $t.writeValue(r.ruleType, r.ruleValue);
            $('#PERSONEL_ID').val(r.personelId ? String(r.personelId) : null).trigger('change.select2');
            $('#CUSTOMER_ID').val(r.customerId ? String(r.customerId) : null).trigger('change.select2');
            $('#SOURCE').val(r.source);
            $('#START_DATE').val(r.startDate);
            $('#END_DATE').val(r.endDate || '');
            $('#APPLY_FL').val(r.applyFl);
            $('#NOTE').val(r.note);
            $('#suggestedInfo').prop('hidden', !(r.suggestedFl === 'Y' && r.applyFl === 'N'));
            $('#changedInfo').text(r.changedAt ? L_['CHANGED_INFO'].replace('%s', r.changedAt).replace('%s', r.changedBy || '–') : '');
            $('#btnDelete').prop('disabled', false);
        });
    },

    save: function () {
        const $t = $.DLNFrame;
        $('#RULE_VALUE').val($t.readValue());
        // Seçim kutuları gizliyken de gönderilir; sunucu türe göre gerekmeyeni temizler
        $.SHT.confirm('information', $t.data.lang['INF_SAVE_WARNING_MESSAGE'], function () {
            $.SHT.post(modulePath, 'setSave', $($t.form).serialize(), function (result) {
                $.fn.ntyi({ type: 'information', layout: 'topRight', text: result['resMsg'] });
                $t.reload();
                $t.data.selectedId = result['resObject']['RULE_ID'];
                $t.load();
            });
        });
    },

    remove: function () {
        const $t = $.DLNFrame;
        $.SHT.confirm('error', $t.data.lang['INF_DELETE_WARNING'], function () {
            $.SHT.post(modulePath, 'setDelete', { RULE_ID: $('#RULE_ID').val() }, function (result) {
                $.fn.ntyi({ type: 'information', layout: 'topRight', text: result['resMsg'] });
                $t.clearForm();
                $t.reload();
            });
        });
    },

    clearForm: function () {
        const $t = $.DLNFrame;
        $($t.form).trigger('reset');
        $('#RULE_ID, #RULE_VALUE').val('');
        $('#PERSONEL_ID, #CUSTOMER_ID').val(null).trigger('change.select2');
        $('#START_DATE').val(moment().format('YYYY-MM-DD'));
        $('#APPLY_FL').val('Y');
        $('#suggestedInfo').prop('hidden', true);
        $('#changedInfo').text('');
        $('#btnDelete').prop('disabled', true);
        $('#jqGrid').jqGrid('resetSelection');
        $t.data.selectedId = null;
        $t.applyType();
        $t.writeValue($('#RULE_TYPE').val(), null);
    }
};
