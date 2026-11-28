/**
 * Saha Takip — Planlama ayarları
 *
 * - Ayar kutuları sunucudaki tanımlardan çizilir (core/Sht/PlanSettings::DEFS): grup, tür, varsayılan, sınır, birim.
 *   Etiket ve açıklama dil dosyasında: S_<ANAHTAR>, H_<ANAHTAR>.
 * - Varsayılandan farklı değerler turuncu çerçeveyle işaretlenir. "Varsayılanlara dön" yalnız formu doldurur; Kaydet gerekir.
 * - Sağdaki deneme, formdaki KAYDEDİLMEMİŞ değerlerle ziyaret sıklığını / süresini hesaplar (getPreview).
 * Sunucu tarafı: php/planAyar-1.0.0.php · docs/planlama.md
 */
const modulePath = 'app=../../../apps/biolab-saha-takip/plan_ayar/php/planAyar-1.0.0@';
const langFiles = ['general.json', 'sht_plan_ayar/planAyar-1.0.0.json'];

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
    data: { lang: null, defs: [], defaults: {}, previewTimer: null },
    form: '#editFormAyar',

    init: function () {
        const $t = $.DLNFrame;
        $('body').off('langLoaded.lang').on('langLoaded.lang', function () {
            $t.data.lang = getLangDatas();
            $.DLN.LangManager.setLanguageTemplate($(document));
            $.DLN.plugin.init();
            $t.load();
        });
        $('#btnSave').click($t.save);
        $('#btnDefaults').click($t.fillDefaults);
        $('#P_ROLE, #P_HAZARD, #P_STAFF, #P_MONTHLY').on('input change', $t.schedulePreview);
        // Ayar değişince: varsayılandan farkı işaretle + denemeyi yenile
        $(document).on('input change', $t.form + ' input', function () {
            $t.markChanged();
            $t.schedulePreview();
        });
    },

    // ---------- Yükleme ve çizim ----------

    load: function () {
        const $t = $.DLNFrame;
        $.SHT.post(modulePath, 'getSettings', {}, function (result) {
            const o = result['resObject'];
            $t.data.defs = o.defs;
            o.defs.forEach(function (d) { $t.data.defaults[d.key] = d.default; });
            $t.render(o.groups, o.defs);
            $t.setValues(o.values);
            $t.showLast(o.last);
            $t.preview();
        });
    },

    showLast: function (last) {
        const L_ = $.DLNFrame.data.lang;
        $('#lastChange').text(last && last.at ? L_['LAST_CHANGE'].replace('%s', last.at).replace('%s', last.by || '–') : L_['NEVER_CHANGED']);
    },

    render: function (groups, defs) {
        const $t = $.DLNFrame;
        const L_ = $t.data.lang;
        const $root = $('#groups').empty();
        groups.forEach(function (g) {
            const $card = $('<div class="card pa-group">').append(
                $('<div class="card-header">').append($('<h3 class="card-title">').text(L_['G_' + g] || g)));
            const $body = $('<div class="card-body">').appendTo($card);
            if (g === 'LAW') {
                $body.append($t.lawTable());
            } else {
                const $row = $('<div class="row">').appendTo($body);
                defs.filter(function (d) { return d.group === g; }).forEach(function (d) {
                    $('<div class="col-md-6">').append($t.field(d)).appendTo($row);
                });
            }
            $root.append($card);
        });
    },

    /** Tek ayar kutusu: etiket, giriş, birim, varsayılan, açıklama, hata */
    field: function (d) {
        const $t = $.DLNFrame;
        const L_ = $t.data.lang;
        const $f = $('<div class="pa-field">').attr('data-key', d.key);
        $f.append($('<label>').attr('for', d.key).text(L_['S_' + d.key] || d.key));
        let $input;
        if (d.type === 'days') {
            $input = $('<div class="pa-chips">').attr('id', d.key);
            for (let i = 1; i <= 7; i++) {
                $input.append($('<label>').append($('<input type="checkbox">').attr({ name: d.key, value: i }), $('<span>').text(L_['D' + i])));
            }
        } else if (d.type === 'classes') {
            $input = $('<div class="pa-chips">').attr('id', d.key);
            ['A', 'B', 'C'].forEach(function (c) {
                $input.append($('<label>').append($('<input type="checkbox">').attr({ name: d.key, value: c }), $('<span>').text(c)));
            });
        } else if (d.type === 'dates') {
            // Tarih listesi (resmî tatil vb.): geniş, çok satırlı
            $f.addClass('pa-wide');
            $input = $('<textarea rows="2">').attr({ id: d.key, name: d.key, class: 'form-control form-control-sm' });
        } else {
            const attrs = { id: d.key, name: d.key, class: 'form-control form-control-sm' };
            if (d.type === 'time') { attrs.type = 'time'; }
            else if (d.type === 'int') { $.extend(attrs, { type: 'number', min: d.min, max: d.max, step: 1 }); }
            else if (d.type === 'decimal') { $.extend(attrs, { type: 'number', min: d.min, max: d.max, step: 0.1 }); }
            else { attrs.type = 'text'; }
            $input = $('<input>').attr(attrs);
            if (d.unit) {
                $input = $('<div class="input-group input-group-sm">').append($input,
                    $('<div class="input-group-append">').append($('<span class="input-group-text pa-unit">').text(d.unit)));
            }
        }
        $f.append($input);
        $f.append($('<div class="pa-def">').attr('data-changed', L_['CHANGED']).text(L_['DEFAULT'].replace('%s', $t.pretty(d, d.default))));
        if (L_['H_' + d.key]) { $f.append($('<div class="pa-help">').text(L_['H_' + d.key])); }
        $f.append($('<div class="pa-err" hidden>'));
        return $f;
    },

    /** Mevzuat süreleri: rol × tehlike sınıfı tablosu */
    lawTable: function () {
        const L_ = $.DLNFrame.data.lang;
        const $tb = $('<table class="table table-sm pa-law mb-0">');
        $tb.append($('<tr>').append($('<th>').text(L_['LAW_ROLE']),
            ['AZ', 'T', 'CT'].map(function (h) { return $('<th>').text(L_['LAW_' + h]); })));
        ['UZMAN', 'HEKIM'].forEach(function (r) {
            const $tr = $('<tr>').append($('<td>').text(L_['LAW_' + r]));
            ['AZ', 'T', 'CT'].forEach(function (h) {
                const key = 'LAW_' + r + '_' + h;
                const $f = $('<div class="pa-field mb-0">').attr('data-key', key)
                    .append($('<input type="number" min="0" max="600" step="1" class="form-control form-control-sm">').attr({ id: key, name: key }))
                    .append($('<div class="pa-def">').attr('data-changed', L_['CHANGED'])
                        .text(L_['DEFAULT'].replace('%s', $.DLNFrame.data.defaults[key] + ' dk')))
                    .append($('<div class="pa-err" hidden>'));
                $tr.append($('<td>').append($f));
            });
            $tb.append($tr);
        });
        return $tb;
    },

    /** Varsayılanı okunur yaz: "1,2,3,4,5" → "Pzt, Sal, …" */
    pretty: function (d, v) {
        const L_ = $.DLNFrame.data.lang;
        if (d.type === 'days') { return String(v).split(',').map(function (i) { return L_['D' + i]; }).join(', '); }
        if (d.type === 'weeks' || d.type === 'classes') { return String(v).split(',').join(', '); }
        return v + (d.unit ? ' ' + d.unit : '');
    },

    // ---------- Değerler ----------

    setValues: function (values) {
        const $t = $.DLNFrame;
        $t.data.defs.forEach(function (d) {
            const v = values[d.key];
            if (d.type === 'days' || d.type === 'classes') {
                const set = String(v).split(',');
                $('input[name="' + d.key + '"]').each(function () { this.checked = set.indexOf(this.value) >= 0; });
            } else {
                $('#' + d.key).val(d.type === 'weeks' ? String(v).split(',').join(', ') : v);
            }
        });
        $t.markChanged();
        $t.clearErrors();
    },

    /** Formdaki değerler (sunucunun beklediği biçimde) */
    values: function () {
        const out = {};
        $.DLNFrame.data.defs.forEach(function (d) {
            if (d.type === 'days' || d.type === 'classes') {
                out[d.key] = $('input[name="' + d.key + '"]:checked').map(function () { return this.value; }).get().join(',');
            } else {
                out[d.key] = $('#' + d.key).val();
            }
        });
        return out;
    },

    /** Varsayılandan farklı kutular turuncu */
    markChanged: function () {
        const $t = $.DLNFrame;
        const vals = $t.values();
        $t.data.defs.forEach(function (d) {
            const norm = function (s) { return String(s).replace(/\s+/g, '').replace(',', d.type === 'decimal' ? '.' : ','); };
            const changed = norm(vals[d.key]) !== norm(d.default) && !(d.type === 'decimal' && parseFloat(norm(vals[d.key])) === parseFloat(d.default));
            $('.pa-field[data-key="' + d.key + '"]').toggleClass('pa-changed', changed);
        });
    },

    clearErrors: function () {
        $('.pa-field').removeClass('pa-has-err').find('.pa-err').prop('hidden', true).text('');
    },

    showErrors: function (errors) {
        const $t = $.DLNFrame;
        $t.clearErrors();
        let first = null;
        Object.keys(errors).forEach(function (k) {
            const $f = $('.pa-field[data-key="' + k + '"]').addClass('pa-has-err');
            $f.find('.pa-err').prop('hidden', false).text(errors[k]);
            first = first || $f;
        });
        if (first && first.length) { first[0].scrollIntoView({ behavior: 'smooth', block: 'center' }); }
    },

    fillDefaults: function () {
        const $t = $.DLNFrame;
        $t.setValues($t.data.defaults);
        $t.preview();
        $.fn.ntyi({ type: 'information', layout: 'topRight', text: $t.data.lang['INF_DEFAULTS'] });
    },

    save: function () {
        const $t = $.DLNFrame;
        $.SHT.confirm('information', $t.data.lang['INF_SAVE_WARNING'], function () {
            $.SHT.post(modulePath, 'setSave', $t.values(), function (result) {
                const errs = result['resObject'] && result['resObject']['errors'];
                if (errs) {
                    $t.showErrors(errs);
                    $.fn.ntyi({ type: 'error', layout: 'topRight', text: result['resMsg'] });
                    return;
                }
                $.fn.ntyi({ type: 'information', layout: 'topRight', text: result['resMsg'] });
                $t.load();
            });
        });
    },

    // ---------- Deneme ----------

    schedulePreview: function () {
        const $t = $.DLNFrame;
        clearTimeout($t.data.previewTimer);
        $t.data.previewTimer = setTimeout($t.preview, 350);
    },

    preview: function () {
        const $t = $.DLNFrame;
        const L_ = $t.data.lang;
        const data = $.extend($t.values(), {
            P_ROLE: $('#P_ROLE').val(), P_HAZARD: $('#P_HAZARD').val(),
            P_STAFF: $('#P_STAFF').val(), P_MONTHLY: $('#P_MONTHLY').val()
        });
        // Deneme sessizce çalışır (genel engelleme / hata penceresi yok)
        $.ajax({ url: proxyPath + modulePath + 'getPreview', type: 'POST', dataType: 'json', data: data })
            .done(function (result) {
                const o = result && result['resObject'];
                if (!o || o.errors) { return; }
                const $res = $('#previewResult').empty();
                if (!o.calc) { $res.append($('<div class="pa-intro">').text(L_['P_EMPTY'])); }
                else {
                    const c = o.calc;
                    const need = $('#P_MONTHLY').val() ? o.monthly + ' ' + L_['MIN']
                        : o.monthly + ' ' + L_['MIN'] + ' (' + L_['P_NEED_CALC'].replace('%s', $('#P_STAFF').val()).replace('%s', o.perHead) + ')';
                    const $dl = $('<dl>');
                    const row = function (k, v, cls) { $dl.append($('<dt>').text(L_[k]), $('<dd>').addClass(cls || '').text(v)); };
                    row('P_NEED', need);
                    row('P_FREQ', c.label);
                    row('P_VISIT', c.visitMin + ' ' + L_['MIN']);
                    row('P_PER_YEAR', String(c.perYear).replace('.', ','));
                    row('P_YEARLY', c.yearlyMin + ' / ' + c.yearlyRequired + ' ' + L_['MIN'] + (c.short ? ' · ' + L_['P_SHORT'] : ''), c.short ? 'pa-short' : '');
                    if (o.classes) { row('P_CLASSES', o.classes.split(',').join(', ')); }
                    $res.append($dl);
                }
                const $tb = $('#samples').empty().append($('<tr>').append(
                    ['P_COL_MONTHLY', 'P_COL_FREQ', 'P_COL_VISIT', 'P_COL_YEAR'].map(function (k) { return $('<th>').text(L_[k]); })));
                o.samples.forEach(function (s) {
                    $tb.append($('<tr>').append($('<td>').text(s.monthly), $('<td>').text(s.label), $('<td>').text(s.visitMin),
                        $('<td>').text(String(s.perYear).replace('.', ','))));
                });
            });
    }
};
