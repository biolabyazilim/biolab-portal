/**
 * Bio CRM — Malzeme tanımları (yalnız satış müdürü): birimler, malzemeler ve gönderilen talepler.
 * Talep, anlaşma penceresinden gönderilir.
 */
const modulePath = 'app=../../../apps/biolab-crm/request/php/request-1.0.0@';

$(document).ready(function () {
    $.DLNFrame.init();
    const files = ['general.json', 'crm_request/request-1.0.0.json'];
    if (workInFrame) {
        $.DLN.LangManager.loadLanguageResource(files);
    } else {
        $.DLN.loginManager.checkLoginTimer($.DLN.loginManager, function () {
            $.DLN.LangManager.loadLanguageResource(files);
        });
    }
});

$.DLNFrame = {
    data: { tab: 'catalog', catalog: null },

    init: function () {
        const $t = $.DLNFrame;
        const $d = $t.data;
        const body = $('body');
        body.off('langLoaded.lang');
        body.on('langLoaded.lang', function () {
            $.DLN.LangManager.setLanguageTemplate($(document));
            $t.start();
        });

        $('.crm-tabs button').on('click', function () {
            $d.tab = $(this).data('tab');
            $('.crm-tabs button').removeClass('active');
            $(this).addClass('active');
            $('.crm-tab').prop('hidden', true);
            $('#tab-' + $d.tab).prop('hidden', false);
            if ($d.tab === 'sent') { $t.loadSent(); }
            if ($d.tab === 'catalog') { $t.loadCatalog(); }
        });
        $('#btnUnitSave').on('click', $t.saveUnit);
        $('#btnMaterialSave').on('click', $t.saveMaterial);
        $('#btnUnitClear').on('click', function () { $t.fillUnit(null); });
        $('#btnMaterialClear').on('click', function () { $t.fillMaterial(null); });
        $('#unitRows').on('click', '[data-edit]', function () { $t.fillUnit($d.catalog.units[$(this).data('edit')]); });
        $('#materialRows').on('click', '[data-edit]', function () { $t.fillMaterial($d.catalog.materials[$(this).data('edit')]); });
        $('#unitRows').on('click', '[data-delete]', function () { $t.remove('setUnitDelete', $(this).data('delete')); });
        $('#materialRows').on('click', '[data-delete]', function () { $t.remove('setMaterialDelete', $(this).data('delete')); });
    },

    start: function () {
        const slb = function (selector, query, value, text, placeholder) {
            $(selector).slb({
                field: { value: value, text: text, disabledFL: 'activeFl' },
                select2: { placeholder: placeholder, allowClear: true },
                ajax: { url: proxyPath + modulePath + query }
            });
        };
        slb('#BRANCHES', 'getBRANCHES', 'branch', 'branch', 'Her branş');
        $.DLNFrame.loadCatalog();
    },

    loadSent: function () {
        $.DLNFrame.post('getSent', {}, function (result) {
            const rows = result['resObject'].rows;
            const $b = $('#sentRows').empty();
            rows.forEach(function (r) {
                $('<tr>').append([r.date, r.customer, r.lines, r.result, r.sender].map(function (v) { return $('<td>').text(v || ''); })).appendTo($b);
            });
            $('#sentEmpty').prop('hidden', rows.length > 0);
        });
    },

    loadCatalog: function () {
        const $t = $.DLNFrame;
        $t.post('getCatalog', {}, function (result) {
            const o = result['resObject'];
            if (!o) { return; }   // oturum düşmüşse yanıt boş gelir
            $t.data.catalog = o;
            $('.crm-manager').prop('hidden', !o.isManager);
            const buttons = function (i, id) {
                return $('<td class="text-right">').append(
                    $('<button type="button" class="btn btn-link" title="Düzenle"><i class="fas fa-pen"></i></button>').attr('data-edit', i),
                    $('<button type="button" class="btn btn-link text-danger" title="Sil"><i class="fas fa-trash"></i></button>').attr('data-delete', id));
            };
            const $units = $('#unitRows').empty();
            o.units.forEach(function (u, i) { $('<tr>').append($('<td>').text(u.name), $('<td>').text(u.email), buttons(i, u.id)).appendTo($units); });
            const $materials = $('#materialRows').empty();
            o.materials.forEach(function (m, i) {
                $('<tr>').append($('<td>').text(m.name), $('<td>').text(m.qty + ' ' + (m.measure || '')), $('<td>').text(m.unit),
                    $('<td>').text(m.branches.length ? m.branches.join(', ') : 'Her branş'), buttons(i, m.id)).appendTo($materials);
            });
            const $select = $('#SUPPLY_UNIT_ID');
            const current = $select.val();
            $select.empty().append(new Option('Birim seçin', ''));
            o.units.forEach(function (u) { $select.append(new Option(u.name, u.id)); });
            $select.val(current);
        });
    },

    fillUnit: function (u) {
        $('#UNIT_ID').val(u ? u.id : '');
        $('#UNIT_NAME').val(u ? u.name : '');
        $('#EMAIL').val(u ? u.email : '');
    },

    fillMaterial: function (m) {
        $('#MATERIAL_ID').val(m ? m.id : '');
        $('#MATERIAL_NAME').val(m ? m.name : '');
        $('#MEASURE').val(m ? m.measure : '');
        $('#DEFAULT_QTY').val(m ? m.qty : 1);
        $('#SUPPLY_UNIT_ID').val(m ? m.unitId : '');
        $('#BRANCHES').val(m ? m.branches : []).trigger('change');
    },

    saveUnit: function () {
        const $t = $.DLNFrame;
        $t.post('setUnit', { SUPPLY_UNIT_ID: $('#UNIT_ID').val(), UNIT_NAME: $('#UNIT_NAME').val(), EMAIL: $('#EMAIL').val() }, function (result) {
            $t.info(result['resMsg']);
            $t.fillUnit(null);
            $t.loadCatalog();
        });
    },

    saveMaterial: function () {
        const $t = $.DLNFrame;
        $t.post('setMaterial', {
            MATERIAL_ID: $('#MATERIAL_ID').val(), MATERIAL_NAME: $('#MATERIAL_NAME').val(), MEASURE: $('#MEASURE').val(),
            DEFAULT_QTY: $('#DEFAULT_QTY').val(), SUPPLY_UNIT_ID: $('#SUPPLY_UNIT_ID').val(), BRANCHES: $('#BRANCHES').val() || []
        }, function (result) {
            $t.info(result['resMsg']);
            $t.fillMaterial(null);
            $t.loadCatalog();
        });
    },

    remove: function (query, id) {
        const $t = $.DLNFrame;
        $t.confirm('Kayıt silinsin mi?', 'Evet, sil', function () {
            $t.post(query, { ID: id }, function (result) {
                $t.info(result['resMsg']);
                $t.loadCatalog();
            });
        });
    },

    post: function (query, data, done, fail) {
        const $t = $.DLNFrame;
        $.ajaxq('frame', {
            url: proxyPath + modulePath + query,
            type: 'POST',
            dataType: 'json',
            data: data,
            success: function (result) {
                if (result && Number(result['resCode']) === 0) { done(result); return; }
                $t.error((result && result['resMsg']) || 'İşlem yapılamadı.');
                if (fail) { fail(); }
            },
            error: function () {
                $t.error('Sunucuya ulaşılamadı.');
                if (fail) { fail(); }
            }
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
    }
};
