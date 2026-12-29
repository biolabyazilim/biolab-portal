/**
 * HbRapor — hemogram ve demir değerleri formu (numune kabul, iş listesi, uzman onay ekranı ortak kullanır)
 *
 *   HbLab.render($box)        → boş alanları çizer (form alanı adları LAB_*)
 *   HbLab.fill($box, lab)     → sunucudan gelen değerleri yazar (Biolab\Core\Hb\HbLabValues::toArray)
 *   HbLab.data($box)          → istekle gidecek form alanları
 *   HbLab.viewHtml(lab)       → salt okunur tablo (onaylı rapor)
 *
 * TSAT girilmez, demir / TDBK × 100 olarak gösterilir. Sınırlar sunucudan gelir; asıl denetim de sunucudadır.
 */
window.HbLab = (function ($) {
    'use strict';

    const FIELDS = [
        { code: 'HB', label: 'Hb', unit: 'g/dL', group: 'HEMOGRAM' },
        { code: 'RBC', label: 'RBC', unit: '10⁶/µL', group: 'HEMOGRAM' },
        { code: 'MCV', label: 'MCV', unit: 'fL', group: 'HEMOGRAM' },
        { code: 'MCH', label: 'MCH', unit: 'pg', group: 'HEMOGRAM' },
        { code: 'IRON', label: 'Serum demir', unit: 'µg/dL', group: 'IRON' },
        { code: 'TIBC', label: 'TDBK', unit: 'µg/dL', group: 'IRON' },
        { code: 'FERRITIN', label: 'Ferritin', unit: 'ng/mL', group: 'IRON' }
    ];
    const GROUPS = [{ code: 'HEMOGRAM', label: 'Hemogram' }, { code: 'IRON', label: 'Demir' }];
    const TSAT = { code: 'TSAT', label: 'TSAT', unit: '%' };

    function num(v) {
        const s = $.trim(v == null ? '' : String(v)).replace(',', '.');
        return /^\d+(\.\d+)?$/.test(s) ? Number(s) : null;
    }
    function esc(v) { return $('<span>').text(v == null ? '' : v).html(); }

    // Sınıra göre işaret: sınır yoksa (1 yaş altı, RBC) boş
    function mark(v, limit) {
        if (v === null || !limit) { return null; }
        if (limit.lt != null && v < limit.lt) { return { text: '▼ düşük', title: 'Sınır: ' + limit.lt + ' altı düşük' }; }
        if (limit.gt != null && v > limit.gt) { return { text: '▲ yüksek', title: 'Sınır: ' + limit.gt + ' üstü yüksek' }; }
        return null;
    }

    function tsat(iron, tibc) {
        return iron !== null && tibc ? Math.round(iron / tibc * 1000) / 10 : null;
    }

    function render($box) {
        let html = '<input type="hidden" name="LAB_STAMP" value="">';
        GROUPS.forEach(function (g) {
            html += '<div class="hb-lab-group"><div class="hb-lab-head"><span class="hb-lab-title">' + g.label + '</span>' +
                    '<label for="LAB_' + g.code + '_DATE">Tarih</label>' +
                    '<input type="text" class="form-control form-control-sm hb-lab-date" id="LAB_' + g.code + '_DATE" name="LAB_' + g.code + '_DATE" inputmode="numeric" maxlength="10" placeholder="gg.aa.yyyy" autocomplete="off">' +
                    '</div><div class="hb-lab-grid">';
            FIELDS.filter(function (f) { return f.group === g.code; }).forEach(function (f) {
                html += '<div><label for="LAB_' + f.code + '">' + f.label + ' <span class="hb-lab-unit">' + f.unit + '</span></label>' +
                        '<div class="hb-lab-cell"><input type="text" class="form-control form-control-sm" id="LAB_' + f.code + '" name="LAB_' + f.code + '" inputmode="decimal" maxlength="10" autocomplete="off">' +
                        '<span class="hb-lab-flag" data-flag="' + f.code + '"></span></div></div>';
            });
            if (g.code === 'IRON') {
                html += '<div><label>TSAT <span class="hb-lab-unit">%</span></label>' +
                        '<div class="hb-lab-cell"><div class="hb-lab-calc" data-tsat title="Serum demir / TDBK × 100, kendiliğinden hesaplanır">—</div><span class="hb-lab-flag" data-flag="TSAT"></span></div></div>';
            }
            html += '</div></div>';
        });
        $box.addClass('hb-lab').html(html);
        $box.off('.hbLab')
            .on('input.hbLab', 'input[name^="LAB_"]', function () {
                if ($(this).hasClass('hb-lab-date')) {
                    const d = this.value.replace(/\D+/g, '').slice(0, 8);   // "25112026" → "25.11.2026"
                    if (this.value.length > ($(this).data('len') || 0) && /^\d+$/.test(this.value.replace(/\./g, ''))) {
                        this.value = [d.slice(0, 2), d.slice(2, 4), d.slice(4)].filter(Boolean).join('.');
                    }
                    $(this).data('len', this.value.length);
                }
                refresh($box);
            });
        fill($box, null);
    }

    function field($box, name) { return $box.find('[name="LAB_' + name + '"]'); }

    function refresh($box) {
        const limits = $box.data('limits') || {};
        const vals = {};
        FIELDS.forEach(function (f) { vals[f.code] = num(field($box, f.code).val()); });
        vals.TSAT = tsat(vals.IRON, vals.TIBC);
        $box.find('[data-tsat]').text(vals.TSAT === null ? '—' : vals.TSAT.toFixed(1));
        $box.find('[data-flag]').each(function () {
            const code = $(this).data('flag');
            const m = mark(vals[code], limits[code]);
            $(this).text(m ? m.text : '').attr('title', m ? m.title : '').closest('.hb-lab-cell').toggleClass('is-flagged', !!m);
        });
    }

    function fill($box, lab) {
        const v = (lab && lab.values) || {};
        FIELDS.forEach(function (f) { field($box, f.code).val(v[f.code] == null ? '' : v[f.code]); });
        field($box, 'HEMOGRAM_DATE').val((lab && lab.hemogramDate) || '');
        field($box, 'IRON_DATE').val((lab && lab.ironDate) || '');
        field($box, 'STAMP').val((lab && lab.stamp) || '');
        $box.data('limits', (lab && lab.limits) || {});
        refresh($box);
    }

    function enable($box, on) { $box.find('input[type="text"]').prop('disabled', !on); }

    function data($box) {
        const out = {};
        $box.find('input[name^="LAB_"]').each(function () { out[this.name] = $.trim(this.value); });
        return out;
    }

    function hasAny(lab) { return !!(lab && (lab.hasHemogram || lab.hasIron)); }

    function viewHtml(lab) {
        if (!hasAny(lab)) { return ''; }
        let html = '<table class="w-100 hb-lab-view">';
        GROUPS.forEach(function (g) {
            const rows = FIELDS.filter(function (f) { return f.group === g.code && lab.values[f.code] != null; })
                .map(function (f) { return { f: f, v: lab.values[f.code] }; });
            if (g.code === 'IRON' && lab.tsat != null) { rows.push({ f: TSAT, v: lab.tsat }); }
            if (!rows.length) { return; }
            const date = g.code === 'HEMOGRAM' ? lab.hemogramDate : lab.ironDate;
            html += '<tr><th colspan="3">' + g.label + (date ? ' · ' + esc(date) : '') + '</th></tr>';
            rows.forEach(function (r) {
                const m = mark(num(r.v), (lab.limits || {})[r.f.code]);
                html += '<tr><td>' + r.f.label + '</td><td><b>' + esc(r.v) + '</b> ' + r.f.unit + '</td>' +
                        '<td class="hb-lab-flag">' + (m ? '<span title="' + esc(m.title) + '">' + m.text + '</span>' : '') + '</td></tr>';
            });
        });
        return html + '</table>';
    }

    return { render: render, fill: fill, data: data, enable: enable, hasAny: hasAny, viewHtml: viewHtml };
})(jQuery);
