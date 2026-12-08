/**
 * Saha Takip — Ziyaret ihtiyacı (A4)
 *
 * Planlanan personelin her aktif KATİP ataması için sıklık ve ziyaret süresi (Ayarlar + özel kurallar ile hesaplanır).
 * Üstte özet kutuları, solda personel (aylık ziyaret yükü / mesai = doluluk), sağda atamalar (arama + süzgeç).
 * Salt okunur: değerler KATİP dökümü, Ayarlar ve Özel kurallar ekranlarından değişir.
 * Sunucu tarafı: php/planIhtiyac-1.0.0.php · core/Sht/VisitNeed · docs/planlama.md §3
 */
const modulePath = 'app=../../../apps/biolab-saha-takip/plan_ihtiyac/php/planIhtiyac-1.0.0@';
const langFiles = ['general.json', 'sht_plan_ihtiyac/planIhtiyac-1.0.0.json'];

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
    data: { lang: null, res: null, staffId: null, shown: 0 },
    PAGE: 300,   // tabloya bir seferde eklenen satır

    init: function () {
        const $t = $.DLNFrame;
        $('body').off('langLoaded.lang').on('langLoaded.lang', function () {
            $t.data.lang = getLangDatas();
            $.DLN.LangManager.setLanguageTemplate($(document));
            $.DLN.plugin.init();
            $t.load();
        });
        $('#btnRefresh').on('click', function () { $t.load(); });
        $('#staff').on('click', '.vn-p', function () {
            const id = $(this).data('id');
            $t.data.staffId = id === '' || id === $t.data.staffId ? null : id;
            $t.renderStaff();
            $t.renderTable();
        });
        let timer = null;
        $('#search').on('input', function () { clearTimeout(timer); timer = setTimeout($t.renderTable, 200); });
        $('#staffSearch').on('input', function () { $t.renderStaff(); });
        $('#warnFilter, #freqFilter').on('change', function () { $t.renderTable(); });
        $('#tiles').on('click', '.btn-like', function () { $('#warnFilter').val($(this).data('f')); $t.renderTable(); });
        $('#table').on('click', '#btnMore', function () { $t.renderTable(true); });
    },

    esc: function (s) { return $('<div>').text(s == null ? '' : String(s)).html(); },
    fmt: function (n) { return n == null ? '–' : Number(n).toLocaleString('tr-TR'); },
    tr: function (key) {
        let s = ($.DLNFrame.data.lang || {})[key] || key;
        for (let i = 1; i < arguments.length; i++) { s = s.replace('%s', arguments[i]); }
        return s;
    },
    fold: function (s) {
        return String(s || '').toLocaleUpperCase('tr-TR')
            .replace(/İ/g, 'I').replace(/Ş/g, 'S').replace(/Ğ/g, 'G').replace(/Ü/g, 'U').replace(/Ö/g, 'O').replace(/Ç/g, 'C');
    },

    load: function () {
        const $t = $.DLNFrame;
        $.ajaxq('frame', {
            url: proxyPath + modulePath + 'getNeed',
            type: 'POST',
            dataType: 'json',
            data: {},
            beforeSend: function () { $('.frame-block').blk(); },
            success: function (result) {
                if (!result || result['resCode'] !== 0) { $.SHT.error('Hata: #' + (result && result['resCode']) + ' : ' + (result && result['resMsg'])); return; }
                $t.data.res = result['resObject'];
                $t.renderTiles();
                $t.renderFreqOptions();
                $t.renderStaff();
                $t.renderTable();
            },
            complete: function () { $('.frame-block').ublk(); },
            error: function (xhr) { $('.frame-block').ublk(); $.SHT.error(xhr); }
        });
    },

    // ---------- özet ----------

    renderTiles: function () {
        const $t = $.DLNFrame;
        const r = $t.data.res;
        const firms = {};
        let katip = 0, ruled = 0, warned = 0, below = 0;
        r.rows.forEach(function (x) {
            firms[x.customerId] = 1;
            katip += x.monthlyMin;
            if (x.ruleIds.length) { ruled++; }
            if (x.warn.length) { warned++; }
            if (x.warn.indexOf('BELOW_LAW') >= 0) { below++; }
        });
        const visit = r.staff.reduce(function (a, p) { return a + p.visitMinMonth; }, 0);
        const over = r.staff.filter(function (p) { return p.load != null && p.load > 100; }).length;
        const tile = function (n, label, cls, f) {
            return '<div class="vn-tile' + (cls ? ' ' + cls : '') + (f != null ? ' btn-like" data-f="' + f : '') + '"><div class="n">' + $t.fmt(n)
                + '</div><div class="l">' + $t.esc($t.tr(label)) + '</div></div>';
        };
        $('#tiles').html(
            tile(r.rows.length, 'T_ASSIGN', '', '')
            + tile(Object.keys(firms).length, 'T_FIRMS')
            + tile(r.staff.length, 'T_STAFF')
            + tile(katip, 'T_KATIP')
            + tile(visit, 'T_VISIT')
            + tile(ruled, 'T_RULED', '', 'RULE')
            + tile(below, 'T_BELOW', below ? 'warn' : '', 'BELOW_LAW')
            + tile(over, 'T_OVER', over ? 'warn' : '')
            + tile(warned, 'T_WARNED', warned ? 'warn' : '', 'ANY'));
    },

    renderFreqOptions: function () {
        const $t = $.DLNFrame;
        const seen = {};
        $t.data.res.rows.forEach(function (x) { seen[x.label] = (seen[x.label] || 0) + 1; });
        const order = function (l) { const x = $t.data.res.rows.find(function (y) { return y.label === l; }); return x.weeks * 10 - x.daysPerWeek; };
        const $s = $('#freqFilter');
        const cur = $s.val();
        $s.find('option:not(:first)').remove();
        Object.keys(seen).sort(function (a, b) { return order(a) - order(b); }).forEach(function (l) {
            $s.append($('<option>').val(l).text(l + ' (' + seen[l] + ')'));
        });
        $s.val(cur && seen[cur] ? cur : '');
    },

    // ---------- personel ----------

    loadCls: function (load) { return load == null ? '' : (load > 100 ? 'hi' : (load > 90 ? 'mid' : '')); },

    renderStaff: function () {
        const $t = $.DLNFrame;
        const r = $t.data.res;
        const q = $t.fold($('#staffSearch').val()).trim();   // personel adına göre arama (Tüm personel satırı hep görünür)
        let h = '<div class="vn-p vn-all' + ($t.data.staffId == null ? ' active' : '') + '" data-id=""><div class="nm">'
            + $t.esc($t.tr('ALL_STAFF')) + '</div><div class="sub">' + $t.esc($t.tr('ALL_STAFF_SUB', r.staff.length, r.rows.length)) + '</div></div>';
        const list = r.staff.filter(function (p) { return !q || $t.fold(p.name).indexOf(q) >= 0; });
        if (!list.length) { h += '<div class="vn-none">' + $t.esc($t.tr('STAFF_NONE')) + '</div>'; }
        list.sort(function (a, b) { return (b.load || 0) - (a.load || 0); }).forEach(function (p) {
            const c = $t.loadCls(p.load);
            h += '<div class="vn-p' + (p.staffId === $t.data.staffId ? ' active' : '') + '" data-id="' + p.staffId + '">'
                + '<div class="nm">' + $t.esc(p.name) + ' <small class="text-muted">' + $t.esc($t.tr('ROLE_' + p.role) + (p.uzmanClass ? ' (' + p.uzmanClass + ')' : ''))
                + '</small><span class="ld-' + (c || 'ok') + '">%' + $t.fmt(p.load) + '</span></div>'
                + '<div class="vn-bar"><i class="' + c + '" style="width:' + Math.min(100, p.load || 0) + '%"></i></div>'
                + '<div class="sub">' + $t.esc($t.tr('STAFF_SUB', $t.fmt(p.firms), $t.fmt(p.katipMin), $t.fmt(p.visitMinMonth), $t.fmt(p.workMinMonth)))
                + ' · ' + $t.esc($t.tr(p.freeMin < 0 ? 'STAFF_OVER_CAP' : 'STAFF_FREE', $t.fmt(Math.abs(p.freeMin))))
                + (p.warn ? ' · <span class="ld-mid">' + $t.esc($t.tr('STAFF_WARN', p.warn)) + '</span>' : '') + '</div></div>';
        });
        $('#staff').html(h);
        const p = r.staff.find(function (x) { return x.staffId === $t.data.staffId; });
        $('#listTitle').text(p ? p.name : $t.tr('LIST_TITLE'));
    },

    // ---------- atamalar ----------

    filtered: function () {
        const $t = $.DLNFrame;
        const q = $t.fold($('#search').val()).trim();
        const w = $('#warnFilter').val();
        const f = $('#freqFilter').val();
        return $t.data.res.rows.filter(function (x) {
            if ($t.data.staffId != null && x.staffId !== $t.data.staffId) { return false; }
            if (f && x.label !== f) { return false; }
            if (w === 'ANY' && !x.warn.length) { return false; }
            if (w === 'RULE' && !x.ruleIds.length) { return false; }
            if (w === 'LOC' && x.warn.indexOf('NO_LOC') < 0 && x.warn.indexOf('CHECK_LOC') < 0) { return false; }
            if (w && ['ANY', 'RULE', 'LOC'].indexOf(w) < 0 && x.warn.indexOf(w) < 0) { return false; }
            if (q && $t.fold([x.firm, x.sgk, x.district, x.staff].join(' ')).indexOf(q) < 0) { return false; }
            return true;
        });
    },

    renderTable: function (more) {
        const $t = $.DLNFrame;
        const rows = $t.filtered();
        const one = $t.data.staffId != null;
        $t.data.shown = more ? $t.data.shown + $t.PAGE : $t.PAGE;
        const part = rows.slice(0, $t.data.shown);
        $('#count').text($t.tr('COUNT', $t.fmt(rows.length)));
        let h = '<thead><tr><th>' + $t.esc($t.tr('C_FIRM')) + '</th>' + (one ? '' : '<th>' + $t.esc($t.tr('C_STAFF')) + '</th>')
            + '<th>' + $t.esc($t.tr('C_HAZARD')) + '</th><th class="num">' + $t.esc($t.tr('C_KATIP')) + '</th><th>' + $t.esc($t.tr('C_FREQ'))
            + '</th><th class="num">' + $t.esc($t.tr('C_VISIT')) + '</th><th class="num">' + $t.esc($t.tr('C_YEAR')) + '</th><th>'
            + $t.esc($t.tr('C_WARN')) + '</th></tr></thead><tbody>';
        if (!rows.length) {
            h += '<tr><td colspan="8" class="text-center text-muted py-3">' + $t.esc($t.tr('EMPTY')) + '</td></tr>';
        }
        part.forEach(function (x) {
            h += '<tr><td>' + $t.esc(x.firm) + '<small>' + $t.esc((x.sgk || '') + (x.district ? ' · ' + x.district : '')) + '</small></td>'
                + (one ? '' : '<td>' + $t.esc(x.staff) + '<small>' + $t.esc($t.tr('ROLE_' + x.role) + (x.uzmanClass ? ' (' + x.uzmanClass + ')' : '')) + '</small></td>')
                + '<td>' + $t.esc(x.hazard ? $t.tr('HZ_' + x.hazard) : '–') + '<small>' + $t.esc($t.tr('EMPLOYEES', $t.fmt(x.employees))) + '</small></td>'
                + '<td class="num">' + $t.fmt(x.monthlyMin) + '</td>'
                + '<td><span class="vn-freq">' + $t.esc(x.label) + '</span>' + $t.ruleBadge(x) + '</td>'
                + '<td class="num">' + $t.fmt(x.visitMin)
                + (x.joint ? '<div class="small text-muted">' + $t.esc($t.tr('JOINT_TAG', x.joint.firms, $t.fmt(x.joint.totalMin))) + '</div>' : '') + '</td>'
                + '<td class="num">' + $t.fmt(x.perYear) + '<small>' + $t.esc($t.fmt(x.yearlyMin) + ' dk') + '</small></td>'
                + '<td>' + x.warn.map(function (w) { return '<span class="vn-w ' + w + '" title="' + $t.esc($t.warnTip(w, x)) + '">' + $t.esc($t.tr('W_' + w)) + '</span>'; }).join('') + '</td></tr>';
        });
        if (rows.length > part.length) {
            h += '<tr><td colspan="8" class="vn-more"><button type="button" class="btn btn-xs btn-default" id="btnMore">'
                + $t.esc($t.tr('MORE', $t.fmt(rows.length - part.length))) + '</button></td></tr>';
        }
        $('#table').html(h + '</tbody>');
        if (!more) { $('.vn-scroll').scrollTop(0); }
    },

    ruleBadge: function (x) {
        const $t = $.DLNFrame;
        if (!x.ruleIds.length) { return ''; }
        const tip = x.ruleIds.map(function (id) {
            const r = $t.data.res.rules[id];
            const val = r && r.type === 'FIRM_HOURS' ? String(r.value).replace('-', '–')
                : r && r.type === 'FIRM_JOINT' ? (x.joint ? x.joint.mainFirm : '#' + r.value)
                : r ? r.value + (r.type === 'FIRM_INTERVAL' ? ' hafta' : ' dk') : '';
            return r ? $t.tr('RT_' + r.type) + ': ' + val + ' · ' + r.source + (r.staff ? '' : ' · ' + $t.tr('RULE_ALL_STAFF')) : '';
        }).join('\n');
        return ' <span class="vn-rule" title="' + $t.esc(tip) + '"><i class="fas fa-thumbtack"></i> ' + $t.esc($t.tr('RULE_BADGE')) + '</span>';
    },

    warnTip: function (w, x) {
        const $t = $.DLNFrame;
        if (w === 'BELOW_LAW') { return $t.tr('WT_BELOW_LAW', $t.fmt(x.monthlyMin), $t.fmt(x.lawMin)); }
        if (w === 'SHORT') { return $t.tr('WT_SHORT', $t.fmt(x.yearlyMin), $t.fmt(x.monthlyMin * 12)); }
        return $t.tr('WT_' + w);
    }
};
