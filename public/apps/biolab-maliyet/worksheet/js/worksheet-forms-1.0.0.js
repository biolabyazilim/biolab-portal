/**
 * Maliyet — Çalışma sayfaları: hazır şablonlar (formül yazılmaz; hesapları sistem yapar)
 *
 *   kit      Kit / malzeme birim fiyat listesi: ad, kutu test, kutu fiyatı (+ para birimi) girilir →
 *            kur, kutu TL, birim fiyat TL, karşılaştırma fiyatıyla fark hesaplanır; bizimki pahalıysa sarı.
 *   spread   Ek maliyeti testlere dağıt (ör. LabAsistan): test kodu + yıllık sayı girilir; test adı ve sistemdeki maliyet
 *            gelir; "test başı fiyat × kur × sayının %X'i" toplamı tüm testlere bölünür → yeni maliyet; rakip fiyatlarıyla kıyas.
 *   scenario Cihaz / kit maliyet hesabı: her senaryo için kalemler (miktar × birim fiyat × kur) → toplam TL ÷ test sayısı
 *            + test başı ek maliyet = birim maliyet; Özet sekmesi senaryoları, sistemdeki maliyeti ve rakipleri sıralar.
 *
 * İçerik JSON: {v:2, type, rates:{USD: elle kur}, …şablona özgü}. Kur boşsa seçili maliyet çalışmasının kuru kullanılır.
 * create(type, content, ctx) → {content(), excel(), refresh(), setReadOnly(b), resize(), destroy()}
 * ctx: {test(code) → {cost,name,status} | undefined (yükleniyor), rate(cur) → sayı | null | undefined, dirty(), testUrl}
 */
(function ($) {
    'use strict';

    const F = window.SheetFormula;
    const CURS = ['USD', 'EUR', 'GBP', 'TRY'];
    const SYM = { USD: '$', EUR: '€', GBP: '£', TRY: '₺' };
    const HEAD = { b: 1, bg: '#b8cce4', bd: 1, al: 'c', wrap: 1 };
    const CELL = { bd: 1 };

    /* ---------- yardımcılar ---------- */

    const num = function (v) {
        if (v === null || v === undefined || v === '') { return null; }
        if (typeof v === 'number') { return isFinite(v) ? v : null; }
        const s = String(v).replace(/%/g, '').trim();
        return s === '' ? null : F.parseNumber(s);
    };
    const curOf = function (v) {
        const s = String(v || '').toUpperCase();
        if (/\$|USD|DOLAR/.test(s)) { return 'USD'; }
        if (/€|EUR|AVRO|EURO/.test(s)) { return 'EUR'; }
        if (/£|GBP|STERLİN|STERLIN/.test(s)) { return 'GBP'; }
        if (/₺|\bTL\b|TRY/.test(s)) { return 'TRY'; }
        return null;
    };
    const fmt = function (n, d) {
        if (n === null || n === undefined || !isFinite(n)) { return ''; }
        const dd = d === undefined ? 2 : d;
        return n.toLocaleString('tr-TR', { minimumFractionDigits: dd, maximumFractionDigits: dd });
    };
    const fmtAuto = function (n) {
        if (n === null || n === undefined || !isFinite(n)) { return ''; }
        return n.toLocaleString('tr-TR', { minimumFractionDigits: 0, maximumFractionDigits: 4 });
    };
    const tl = function (n) { return n === null || n === undefined || !isFinite(n) ? '—' : fmt(n) + ' ₺'; };
    const esc = function (s) {
        return String(s === null || s === undefined ? '' : s).replace(/[&<>"']/g, function (ch) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[ch];
        });
    };
    const isEmptyRow = function (row) {
        return !Object.keys(row).some(function (k) { return k.charAt(0) !== '_' && row[k] !== null && row[k] !== undefined && String(row[k]).trim() !== ''; });
    };
    // Kaydedilecek satırlar: hesaplanan (_) alanlar ve boş satırlar atılır
    const cleanRows = function (rows) {
        return rows.filter(function (r) { return r && !isEmptyRow(r); }).map(function (r) {
            const o = {};
            Object.keys(r).forEach(function (k) { if (k.charAt(0) !== '_' && r[k] !== null && r[k] !== undefined && r[k] !== '') { o[k] = r[k]; } });
            return o;
        });
    };
    const testKey = function (code) { return String(code || '').trim().toLocaleUpperCase('tr-TR'); };

    /* ---------- Excel hücre tablosu ---------- */

    function XBuilder() {
        this.rows = []; this.merges = []; this.widths = [];
    }
    XBuilder.prototype.row = function (cells) { this.rows.push(cells.map(function (c) { return c && typeof c === 'object' && 'v' in c ? c : { v: c === undefined ? null : c }; })); return this.rows.length - 1; };
    XBuilder.prototype.title = function (text, span) {
        const r = this.row([{ v: text, m: { b: 1, fg: '#e00000', al: 'c' } }]);
        if (span > 1) { this.merges.push({ row: r, col: 0, rowspan: 1, colspan: span }); }
    };
    XBuilder.prototype.blank = function () { this.row([]); };
    XBuilder.prototype.out = function () { return { cells: this.rows, merges: this.merges, widths: this.widths }; };
    const xv = function (v, m) { return m ? { v: v === undefined ? null : v, m: m } : { v: v === undefined ? null : v }; };
    const xn = function (n, nf, extra) {   // 1520.9999999 gibi kayan nokta artıkları yuvarlanır
        return xv(n === null || n === undefined || !isFinite(n) ? null : Math.round(n * 1e6) / 1e6, $.extend({ bd: 1, nf: nf || 'n2' }, extra || {}));
    };
    const xt = function (t, extra) { return xv(t === null || t === undefined || t === '' ? null : String(t), $.extend({ bd: 1 }, extra || {})); };

    /* ---------- ortak: Handsontable kurulumu ---------- */

    // specs: [{key, title, width, kind: 'text'|'num'|'cur'|'calc', show(row) → {text, bg, fg, cls, title}}]
    function makeGrid(el, specsIn, rows, onChange) {
        let specs = specsIn;
        const renderer = function (spec) {
            return function (instance, td, r, c, prop, value) {
                Handsontable.renderers.TextRenderer.apply(this, arguments);
                const row = instance.getSourceDataAtRow(r) || {};
                let o;
                if (spec.show) { o = spec.show(row) || {}; }
                else if (spec.kind === 'num') {
                    const n = num(value);
                    o = value === null || value === undefined || value === '' ? { text: '' }
                        : n === null ? { text: String(value), fg: '#c0392b', title: 'Sayı okunamadı' } : { text: fmtAuto(n) };
                } else { o = { text: value === null || value === undefined ? '' : String(value) }; }
                td.textContent = o.text === undefined ? '' : o.text;
                const cls = ['wf-cell'];
                if (spec.kind === 'num' || spec.kind === 'calc') { cls.push('wf-num'); }
                if (spec.kind === 'calc') { cls.push('wf-calc'); }
                if (spec.kind === 'cur') { cls.push('wf-cur'); }
                if (o.cls) { cls.push(o.cls); }
                td.className = (td.className ? td.className + ' ' : '') + cls.join(' ');
                td.style.backgroundColor = o.bg || '';
                td.style.color = o.fg || '';
                td.title = o.title || '';
                return td;
            };
        };
        const columns = function (sp) {
            return sp.map(function (s) {
                const col = { data: s.key, readOnly: s.kind === 'calc', renderer: renderer(s) };
                if (s.kind === 'cur') { col.type = 'dropdown'; col.source = CURS; col.strict = false; col.renderer = renderer(s); }
                return col;
            });
        };
        const hot = new Handsontable(el, {
            data: rows,
            dataSchema: function () { return {}; },
            columns: columns(specs),
            colHeaders: specs.map(function (s) { return s.title; }),
            colWidths: specs.map(function (s) { return s.width || 100; }),
            rowHeaders: true,
            minSpareRows: 1,
            manualColumnResize: true,
            outsideClickDeselects: false,
            fillHandle: true,
            undo: true,
            copyPaste: true,
            stretchH: 'last',
            contextMenu: {
                items: {
                    row_above: { name: 'Üste satır ekle' },
                    row_below: { name: 'Alta satır ekle' },
                    hsep1: '---------',
                    remove_row: { name: 'Satırı sil' },
                    hsep2: '---------',
                    undo: { name: 'Geri al' },
                    redo: { name: 'Yinele' }
                }
            },
            beforeChange: function (changes) {
                // Para birimi: "usd", "$", "tl" → USD / TRY. Fiyata "$144,38" yapıştırıldıysa para birimi de dolar olur.
                changes.forEach(function (ch) {
                    const spec = specs.filter(function (s) { return s.key === ch[1]; })[0];
                    if (!spec || ch[3] === null || ch[3] === undefined) { return; }
                    if (spec.kind === 'cur') { ch[3] = curOf(ch[3]) || String(ch[3]).toUpperCase().trim(); }
                    if (spec.kind === 'num' && spec.curKey && typeof ch[3] === 'string') {
                        const c = curOf(ch[3]);
                        if (c) { changes.push([ch[0], spec.curKey, null, c]); }
                    }
                });
            },
            afterChange: function (changes, source) { if (source !== 'loadData' && changes) { onChange(); } },
            afterCreateRow: function (i, n, source) { if (source !== 'auto') { onChange(); } },
            afterRemoveRow: function () { onChange(); }
        });
        // Sütunlar değişince (rakip ekle / çıkar, başlık adı) yeniden kurulur
        hot.wfSpecs = function (sp) {
            specs = sp;
            hot.updateSettings({ columns: columns(sp), colHeaders: sp.map(function (s) { return s.title; }), colWidths: sp.map(function (s) { return s.width || 100; }) });
        };
        return hot;
    }

    // Kur satırı: USD / EUR / GBP; boşsa çalışmanın kuru (placeholder'da görünür)
    function ratesBar(content, onChange) {
        const $el = $('<div class="wf-rates"><span class="wf-lbl">Kur</span></div>');
        ['USD', 'EUR', 'GBP'].forEach(function (c) {
            $el.append('<label class="wf-rate">' + c + ' <input type="text" class="form-control form-control-sm js-rate" data-cur="' + c + '" autocomplete="off"></label>');
        });
        $el.append('<span class="wf-hint">Boş bırakılırsa seçili maliyet çalışmasının kuru kullanılır; elle yazarsanız bu sayfada o kur geçerli olur.</span>');
        $el.find('.js-rate').each(function () {
            const c = $(this).data('cur');
            $(this).val(content.rates && content.rates[c] !== undefined ? fmtAuto(content.rates[c]) : '');
        }).on('input', function () {
            const c = $(this).data('cur'), n = num($(this).val());
            content.rates = content.rates || {};
            if (n !== null && n > 0) { content.rates[c] = n; } else { delete content.rates[c]; }
            $(this).toggleClass('is-invalid', $.trim($(this).val()) !== '' && !(n > 0));
            onChange();
        });
        return $el;
    }

    // Rakip / karşılaştırma sütunları: [Butemsa ×] [Mylab ×] [+ yeni ad] — withPrice: her rakibin tek fiyatı (senaryo şablonu)
    function firmsBar(content, withPrice, onChange, onStructure) {
        const $el = $('<div class="wf-firms"></div>');
        const draw = function () {
            $el.empty().append('<span class="wf-lbl">Rakip / karşılaştırma</span>');
            content.firms.forEach(function (f, i) {
                const $chip = $('<span class="wf-chip"></span>').append($('<span>').text(f.name));
                if (withPrice) {
                    $chip.append($('<input type="text" class="form-control form-control-sm js-firm-price" placeholder="fiyat ₺" autocomplete="off">')
                        .val(f.price !== null && f.price !== undefined ? fmtAuto(f.price) : '').data('i', i));
                }
                $chip.append('<button type="button" class="wf-x js-firm-del" data-i="' + i + '" title="Sütunu kaldır">&times;</button>');
                $el.append($chip);
            });
            $el.append('<span class="wf-add"><input type="text" class="form-control form-control-sm js-firm-name" maxlength="40" placeholder="Rakip adı (ör. Butemsa)" autocomplete="off">'
                + '<button type="button" class="btn btn-sm btn-light js-firm-add"><i class="fas fa-plus"></i></button></span>');
        };
        const add = function () {
            const name = $.trim($el.find('.js-firm-name').val());
            if (!name) { return; }
            if (content.firms.some(function (f) { return f.name.toLocaleUpperCase('tr-TR') === name.toLocaleUpperCase('tr-TR'); })) { return; }
            content.firms.push({ name: name, price: null });
            draw(); onStructure(); onChange();
            $el.find('.js-firm-name').focus();
        };
        $el.on('click', '.js-firm-add', add);
        $el.on('keydown', '.js-firm-name', function (e) { if (e.key === 'Enter') { e.preventDefault(); add(); } });
        $el.on('click', '.js-firm-del', function () {
            const i = Number($(this).data('i'));
            content.firms.splice(i, 1);
            onStructure(i); draw(); onChange();
        });
        $el.on('input', '.js-firm-price', function () {
            const n = num($(this).val());
            content.firms[Number($(this).data('i'))].price = n;
            onChange(true);
        });
        draw();
        return $el;
    }

    const card = function (label, value, cls, sub) {
        return '<div class="wf-card ' + (cls || '') + '"><div class="wf-card-l">' + esc(label) + '</div><div class="wf-card-v">' + value + '</div>'
            + (sub ? '<div class="wf-card-s">' + sub + '</div>' : '') + '</div>';
    };

    /* ---------- ortak iskelet ---------- */

    function base(type, content, ctx, $host) {
        const f = { type: type, c: content, ctx: ctx, $el: $('<div class="wf"></div>').appendTo($host.empty()), hot: null, ro: false };
        f.rate = function (cur) {
            const c = cur || 'USD';
            if (c === 'TRY') { return 1; }
            if (content.rates && content.rates[c] > 0) { return content.rates[c]; }
            return ctx.rate(c);
        };
        f.changed = function (soft) {
            ctx.dirty();
            f.refresh(soft);
        };
        f.updateRatePlaceholders = function () {
            f.$el.find('.js-rate').each(function () {
                const r = ctx.rate($(this).data('cur'));
                $(this).attr('placeholder', r === undefined ? '…' : r === null ? 'yok' : fmtAuto(r));
            });
        };
        f.resize = function () {
            if (!f.hot) { return; }
            const $g = $(f.hot.rootElement);
            const top = $g.offset() ? $g.offset().top : 300;
            const h = Math.max(260, $(window).height() - top - 18);
            f.hot.updateSettings({ height: h });
        };
        f.baseReadOnly = function (b) {
            f.ro = b;
            f.$el.find('input, select, button').prop('disabled', b);
            if (f.hot) { f.hot.updateSettings({ readOnly: b, contextMenu: !b && f.hot.getSettings().contextMenu, fillHandle: !b }); }
        };
        f.setReadOnly = f.baseReadOnly;
        f.destroy = function () { if (f.hot) { f.hot.destroy(); f.hot = null; } $host.empty(); };
        return f;
    }

    /* =====================================================================
       1) Kit / malzeme birim fiyat listesi
       ===================================================================== */
    function kit(content, ctx, $host) {
        const c = $.extend({ v: 2, type: 'kit', rows: [], cmpLabel: 'Tedarik', defCur: 'USD', rates: {} }, content);
        const f = base('kit', c, ctx, $host);
        const calc = function (row) {
            const tests = num(row.tests), price = num(row.price), cur = row.cur || c.defCur;
            const rate = price === null ? null : f.rate(cur);
            row._cur = cur;
            row._rate = rate;
            row._boxTl = price !== null && rate ? price * rate : null;
            row._unit = row._boxTl !== null && tests ? row._boxTl / tests : null;
            const cmp = num(row.cmp);
            row._diff = row._unit !== null && cmp !== null ? row._unit - cmp : null;
            if (row._diff !== null && Math.abs(row._diff) < 0.005) { row._diff = 0; }
            row._high = row._diff !== null && row._diff > 0.005;
        };
        const specs = function () {
            return [
                { key: 'name', title: 'Malzeme / kit adı', width: 250, kind: 'text' },
                { key: 'tests', title: 'Kutu test', width: 75, kind: 'num' },
                { key: 'price', title: 'Kutu fiyatı', width: 95, kind: 'num', curKey: 'cur',
                  show: function (r) { const n = num(r.price); return { text: n === null ? (r.price || '') : (SYM[r._cur] || '') + fmt(n), fg: r.price && n === null ? '#c0392b' : '' }; } },
                { key: 'cur', title: 'Para b.', width: 62, kind: 'cur', show: function (r) { return { text: r.cur || (num(r.price) !== null ? c.defCur : ''), fg: r.cur ? '' : '#98a2b3' }; } },
                { key: '_rate', title: 'Kur', width: 65, kind: 'calc', show: function (r) { return { text: r._rate === undefined && num(r.price) !== null ? '…' : r._rate === null && num(r.price) !== null ? 'kur yok' : fmt(r._rate) }; } },
                { key: '_boxTl', title: 'Kutu TL', width: 100, kind: 'calc', show: function (r) { return { text: fmt(r._boxTl) }; } },
                { key: '_unit', title: 'Birim fiyat TL', width: 105, kind: 'calc', show: function (r) { return { text: fmt(r._unit), bg: r._high ? '#fff59d' : '', cls: 'wf-strong' }; } },
                { key: 'cmp', title: c.cmpLabel || 'Karşılaştırma', width: 100, kind: 'num' },
                { key: '_diff', title: 'Fark (biz − ' + (c.cmpLabel || 'karş.') + ')', width: 120, kind: 'calc',
                  show: function (r) { return { text: r._diff === null ? '' : (r._diff > 0 ? '+' : '') + fmt(r._diff), fg: r._diff > 0.005 ? '#c0392b' : r._diff < -0.005 ? '#1e6b3a' : '' }; } },
                { key: 'note', title: 'Açıklama', width: 220, kind: 'text' }
            ];
        };

        f.$el.append('<div class="wf-params">'
            + '<label class="wf-field"><span>Fiyatlar çoğunlukla</span><select class="form-control form-control-sm js-defcur">'
            + CURS.map(function (x) { return '<option value="' + x + '">' + (x === 'TRY' ? 'TL' : x) + '</option>'; }).join('') + '</select></label>'
            + '<label class="wf-field"><span>Karşılaştırma sütunu adı</span><input type="text" class="form-control form-control-sm js-cmplabel" maxlength="30"></label>'
            + '</div>');
        f.$el.find('.wf-params').append(ratesBar(c, function () { f.changed(); }));
        f.$el.append('<div class="wf-tip">Ad, kutu test ve kutu fiyatını yazın ya da Excel\'den bu üç sütunu birlikte yapıştırın; kur, kutu TL, birim fiyat ve fark kendiliğinden hesaplanır. '
            + 'Birim fiyatımız karşılaştırma fiyatından yüksekse <span class="wf-yel">sarı</span> görünür.</div>');
        f.$el.append('<div class="wf-cards js-cards"></div><div class="wf-grid js-grid"></div>');
        f.$el.find('.js-defcur').val(c.defCur).on('change', function () { c.defCur = $(this).val(); f.changed(); });
        f.$el.find('.js-cmplabel').val(c.cmpLabel).on('input', function () {
            c.cmpLabel = $.trim($(this).val()) || 'Karşılaştırma';
            f.hot.wfSpecs(specs());
            ctx.dirty();
        });

        const rows = c.rows.map(function (r) { return $.extend({}, r); });
        f.hot = makeGrid(f.$el.find('.js-grid')[0], specs(), rows, function () { f.changed(); });

        f.refresh = function () {
            rows.forEach(calc);
            f.updateRatePlaceholders();
            const filled = rows.filter(function (r) { return !isEmptyRow(r); });
            const high = filled.filter(function (r) { return r._high; }).length;
            const cmpN = filled.filter(function (r) { return r._diff !== null; }).length;
            f.$el.find('.js-cards').html(
                card('Kalem', String(filled.length))
                + card('Birim fiyatı hesaplanan', String(filled.filter(function (r) { return r._unit !== null; }).length))
                + (cmpN ? card('Bizimki daha pahalı', String(high), high ? 'is-warn' : 'is-ok', cmpN + ' karşılaştırmadan') : ''));
            f.hot.render();
        };
        f.content = function () { return { v: 2, type: 'kit', rows: cleanRows(rows), cmpLabel: c.cmpLabel, defCur: c.defCur, rates: c.rates || {} }; };
        f.excel = function (title) {
            const x = new XBuilder();
            const sp = specs();
            x.widths = sp.map(function (s) { return s.width + 10; });
            x.title(title, sp.length);
            x.row(sp.map(function (s) { return xv(s.title, HEAD); }));
            rows.filter(function (r) { return !isEmptyRow(r); }).forEach(function (r) {
                x.row([xt(r.name), xn(num(r.tests), 'n0'), xn(num(r.price), { USD: 'usd', EUR: 'eur', TRY: 'try' }[r._cur] || 'n2'), xt(r._cur, { al: 'c' }),
                    xn(r._rate), xn(r._boxTl), xn(r._unit, 'n2', r._high ? { bg: '#fff59d', b: 1 } : { b: 1 }), xn(num(r.cmp)),
                    xn(r._diff, 'n2', r._diff > 0.005 ? { fg: '#c0392b' } : null), xt(r.note)]);
            });
            return x.out();
        };
        f.refresh();
        return f;
    }

    /* =====================================================================
       2) Ek maliyeti testlere dağıt (LabAsistan örneği)
       ===================================================================== */
    function spread(content, ctx, $host) {
        const c = $.extend({ v: 2, type: 'spread', rows: [], firms: [], extraName: '', price: null, cur: 'USD', pct: 100, rates: {} }, content);
        c.firms = (c.firms || []).map(function (x) { return typeof x === 'string' ? { name: x } : x; });
        const f = base('spread', c, ctx, $host);
        const tot = {};

        const calc = function (row) {
            const code = testKey(row.code);
            const t = code ? ctx.test(code) : null;
            row._t = t;
            row._cost = t && t.cost !== null && t.cost !== undefined ? Number(t.cost) : null;
            row._add = code ? tot.perTest : null;
            row._new = row._cost !== null && row._add !== null ? row._cost + row._add : null;
            let min = null;
            c.firms.forEach(function (fm, i) { const n = num(row['f' + i]); if (n !== null && (min === null || n < min)) { min = n; } });
            row._min = min;
            row._over = row._new !== null && min !== null && row._new > min;
        };
        const nameShow = function (r) {
            const t = r._t;
            if (!testKey(r.code)) { return { text: r.name || '' }; }
            if (t === undefined) { return { text: r.name || 'yükleniyor…', fg: '#98a2b3' }; }
            if (t && t.name) { return { text: t.name }; }
            return { text: (r.name ? r.name + ' — ' : '') + 'sistemde yok', fg: '#c0392b', title: 'Bu test kodu seçili maliyet çalışmasında bulunamadı' };
        };
        const costShow = function (r) {
            const t = r._t;
            if (!testKey(r.code)) { return { text: '' }; }
            if (t === undefined) { return { text: '…', fg: '#98a2b3' }; }
            if (r._cost === null) { return { text: '—', fg: '#98a2b3', title: t && t.status === 'NOT_FOUND' ? 'Test bulunamadı' : 'Maliyeti hesaplanmamış (reçete / fiyat eksik)' }; }
            return { text: fmt(r._cost), fg: '#c0392b', cls: 'wf-strong' };
        };
        const specs = function () {
            const s = [
                { key: 'code', title: 'Test kodu', width: 80, kind: 'text' },
                { key: 'name', title: 'Test adı', width: 240, kind: 'text', show: nameShow },
                { key: 'count', title: 'Yıllık sayı', width: 85, kind: 'num' },
                { key: '_cost', title: 'Sistemdeki maliyet', width: 105, kind: 'calc', show: costShow },
                { key: '_add', title: 'Eklenecek', width: 85, kind: 'calc', show: function (r) { return { text: fmt(r._add) }; } },
                { key: '_new', title: 'Yeni maliyet', width: 95, kind: 'calc', show: function (r) { return { text: fmt(r._new), cls: 'wf-strong', bg: r._over ? '#f8cbad' : '', title: r._over ? 'Rakip fiyatından yüksek' : '' }; } }
            ];
            c.firms.forEach(function (fm, i) { s.push({ key: 'f' + i, title: fm.name, width: 90, kind: 'num' }); });
            return s;
        };

        f.$el.append('<div class="wf-params">'
            + '<label class="wf-field"><span>Ek maliyet (ne?)</span><input type="text" class="form-control form-control-sm js-ename" maxlength="80" placeholder="ör. LabAsistan kiti"></label>'
            + '<label class="wf-field"><span>Test başı fiyat</span><span class="wf-inline"><input type="text" class="form-control form-control-sm js-price" style="width:90px" placeholder="9,50">'
            + '<select class="form-control form-control-sm js-cur" style="width:70px">' + CURS.map(function (x) { return '<option value="' + x + '">' + (x === 'TRY' ? 'TL' : x) + '</option>'; }).join('') + '</select></span></label>'
            + '<label class="wf-field"><span>Toplam sayının yüzde kaçına uygulanır</span><span class="wf-inline">% <input type="text" class="form-control form-control-sm js-pct" style="width:70px" placeholder="100"></span></label>'
            + '</div>');
        f.$el.find('.wf-params').append(ratesBar(c, function () { f.changed(); }));
        f.$el.append(firmsBar(c, false, function () { f.changed(); }, function (removed) {
            if (removed !== undefined) {   // silinen rakibin sütunu: sonrakiler bir sola kayar
                rows.forEach(function (r) {
                    for (let i = removed; i <= c.firms.length; i++) { r['f' + i] = r['f' + (i + 1)]; }
                    delete r['f' + (c.firms.length)];
                });
            }
            f.hot.wfSpecs(specs());
        }));
        f.$el.append('<div class="wf-tip">Test kodunu ve yıllık sayıyı yazın (Excel\'den kod · ad · sayı sütunlarını birlikte yapıştırabilirsiniz). Test adı ve sistemdeki maliyet seçili çalışmadan gelir; '
            + 'ek maliyet tüm testlere eşit bölünür. Yeni maliyet rakip fiyatından yüksekse <span class="wf-org">turuncu</span> görünür.</div>');
        f.$el.append('<div class="wf-cards js-cards"></div><div class="wf-grid js-grid"></div>');

        f.$el.find('.js-ename').val(c.extraName || '').on('input', function () { c.extraName = $.trim($(this).val()); ctx.dirty(); });
        f.$el.find('.js-price').val(c.price !== null ? fmtAuto(c.price) : '').on('input', function () { c.price = num($(this).val()); f.changed(); });
        f.$el.find('.js-cur').val(c.cur || 'USD').on('change', function () { c.cur = $(this).val(); f.changed(); });
        f.$el.find('.js-pct').val(c.pct !== null && c.pct !== undefined ? fmtAuto(c.pct) : '').on('input', function () { c.pct = num($(this).val()); f.changed(); });

        const rows = c.rows.map(function (r) { return $.extend({}, r); });
        f.hot = makeGrid(f.$el.find('.js-grid')[0], specs(), rows, function () { f.changed(); });

        f.refresh = function () {
            const filled = rows.filter(function (r) { return testKey(r.code); });
            tot.count = filled.reduce(function (s, r) { return s + (num(r.count) || 0); }, 0);
            const pct = c.pct === null || c.pct === undefined ? 100 : c.pct;
            tot.base = tot.count * pct / 100;
            const rate = c.price !== null ? f.rate(c.cur) : null;
            tot.rate = rate;
            tot.total = c.price !== null && rate ? tot.base * c.price * rate : null;
            tot.perTest = tot.total !== null && tot.count ? tot.total / tot.count : null;
            rows.forEach(calc);
            f.updateRatePlaceholders();
            const over = rows.filter(function (r) { return r._over; }).length;
            f.$el.find('.js-cards').html(
                card('Toplam yıllık sayı', fmt(tot.count, 0), '', filled.length + ' test')
                + card('Hesaba giren sayı', fmt(tot.base, 0), '', '%' + fmtAuto(pct))
                + card('Kur', rate === undefined ? '…' : rate === null ? (c.price === null ? '—' : 'kur yok') : fmt(rate), '', c.cur === 'TRY' ? 'TL' : c.cur)
                + card('Toplam tutar', tl(tot.total), '', c.price !== null ? fmt(tot.base, 0) + ' × ' + (SYM[c.cur] || '') + fmtAuto(c.price) + (c.cur !== 'TRY' ? ' × kur' : '') : 'test başı fiyatı yazın')
                + card('Test başı eklenecek', tl(tot.perTest), 'is-main', 'toplam tutar ÷ ' + fmt(tot.count, 0))
                + (c.firms.length ? card('Rakipten pahalı', String(over), over ? 'is-warn' : 'is-ok') : ''));
            f.hot.render();
        };
        f.content = function () {
            return { v: 2, type: 'spread', rows: cleanRows(rows), firms: c.firms.map(function (x) { return x.name; }), extraName: c.extraName || '',
                     price: c.price, cur: c.cur, pct: c.pct, rates: c.rates || {} };
        };
        f.excel = function (title) {
            const x = new XBuilder();
            const sp = specs();
            x.widths = sp.map(function (s) { return s.width + 10; });
            x.title(title, sp.length);
            x.row([xt('Ek maliyet', { b: 1 }), xt(c.extraName || ''), xt('Test başı fiyat', { b: 1 }), xn(c.price, { USD: 'usd', EUR: 'eur', TRY: 'try' }[c.cur] || 'n2'),
                   xt('Uygulanan oran', { b: 1 }), xn(c.pct === null || c.pct === undefined ? 1 : c.pct / 100, 'pct')]);
            x.row([xt('Toplam yıllık sayı', { b: 1 }), xn(tot.count, 'n0'), xt('Hesaba giren sayı', { b: 1 }), xn(tot.base, 'n0'), xt('Kur', { b: 1 }), xn(tot.rate)]);
            x.row([xt('Toplam tutar (TL)', { b: 1 }), xn(tot.total), xt('Test başı eklenecek (TL)', { b: 1 }), xn(tot.perTest, 'n2', { b: 1, fg: '#c0392b' })]);
            x.blank();
            x.row(sp.map(function (s) { return xv(s.title, HEAD); }));
            rows.filter(function (r) { return !isEmptyRow(r); }).forEach(function (r) {
                const cells = [xt(r.code), xt(nameShow(r).text), xn(num(r.count), 'n0'), xn(r._cost, 'n2', { fg: '#c0392b' }), xn(r._add), xn(r._new, 'n2', r._over ? { b: 1, bg: '#f8cbad' } : { b: 1 })];
                c.firms.forEach(function (fm, i) { cells.push(xn(num(r['f' + i]))); });
                x.row(cells);
            });
            x.row([xt(''), xt('TOPLAM YILLIK SAYI', { b: 1, bg: '#b8cce4' }), xn(tot.count, 'n0', { b: 1, bg: '#b8cce4' })]);
            return x.out();
        };
        f.refresh();
        return f;
    }

    /* =====================================================================
       3) Cihaz / kit maliyet hesabı — senaryolar + özet
       ===================================================================== */
    function scenario(content, ctx, $host) {
        const c = $.extend({ v: 2, type: 'scenario', testCode: '', firms: [], rates: {}, active: 0, scenarios: [] }, content);
        c.firms = (c.firms || []).map(function (x) { return typeof x === 'string' ? { name: x, price: null } : x; });
        if (!c.scenarios.length) { c.scenarios.push(newScenario('Senaryo 1')); }
        c.scenarios.forEach(function (s) { s.items = (s.items || []).map(function (r) { return $.extend({}, r); }); });
        let active = Math.min(Number(c.active) || 0, c.scenarios.length - 1);   // -1 = Özet
        const f = base('scenario', c, ctx, $host);

        function newScenario(name, from) {
            return { name: name, testCount: from ? from.testCount : null, extra: from ? from.extra : null, extraLabel: from ? from.extraLabel : '', items: [] };
        }
        const calcItem = function (r) {
            const qty = num(r.qty), price = num(r.price);
            r._cur = r.cur || 'USD';
            r._amount = qty !== null && price !== null ? qty * price : null;
            r._rate = r._amount !== null ? f.rate(r._cur) : null;
            r._tl = r._amount !== null && r._rate ? r._amount * r._rate : null;
        };
        const calcScenario = function (s) {
            s.items.forEach(calcItem);
            const filled = s.items.filter(function (r) { return !isEmptyRow(r); });
            const missing = filled.some(function (r) { return r._amount !== null && !r._rate; });
            s._total = filled.reduce(function (a, r) { return a + (r._tl || 0); }, 0);
            s._missingRate = missing;
            const n = num(s.testCount);
            s._perTest = n ? s._total / n : null;
            const extra = num(s.extra) || 0;
            s._unit = s._perTest !== null ? s._perTest + extra : null;
        };
        const sysTest = function () {
            const k = testKey(c.testCode);
            return k ? ctx.test(k) : null;
        };
        const sysCost = function () { const t = sysTest(); return t && t.cost !== null && t.cost !== undefined ? Number(t.cost) : null; };

        const specs = [
            { key: 'name', title: 'Kalem (cihaz, kit, sarf…)', width: 230, kind: 'text' },
            { key: 'pack', title: 'Ambalaj', width: 80, kind: 'text' },
            { key: 'qty', title: 'Miktar', width: 75, kind: 'num' },
            { key: 'price', title: 'Birim fiyat', width: 90, kind: 'num', curKey: 'cur',
              show: function (r) { const n = num(r.price); return { text: n === null ? (r.price || '') : (SYM[r._cur] || '') + fmtAuto(n), fg: r.price && n === null ? '#c0392b' : '' }; } },
            { key: 'cur', title: 'Para b.', width: 62, kind: 'cur', show: function (r) { return { text: r.cur || (num(r.price) !== null ? 'USD' : ''), fg: r.cur ? '' : '#98a2b3' }; } },
            { key: '_amount', title: 'Tutar (KDV hariç)', width: 115, kind: 'calc', show: function (r) { return { text: r._amount === null ? '' : (SYM[r._cur] || '') + fmt(r._amount) }; } },
            { key: '_rate', title: 'Kur', width: 65, kind: 'calc', show: function (r) { return { text: r._amount === null ? '' : r._rate === undefined ? '…' : r._rate === null ? 'kur yok' : fmt(r._rate), fg: r._amount !== null && r._rate === null ? '#c0392b' : '' }; } },
            { key: '_tl', title: 'TL maliyet', width: 115, kind: 'calc', show: function (r) { return { text: fmt(r._tl), cls: 'wf-strong' }; } }
        ];

        f.$el.append('<div class="wf-params">'
            + '<label class="wf-field"><span>Karşılaştırılan test (sistemdeki maliyet için)</span><span class="wf-inline">'
            + '<input type="text" class="form-control form-control-sm js-tcode" style="width:110px" placeholder="Test kodu" autocomplete="off"><span class="wf-tname js-tname"></span></span></label>'
            + '</div>');
        f.$el.find('.wf-params').append(ratesBar(c, function () { f.changed(); }));
        f.$el.append(firmsBar(c, true, function (soft) { f.changed(soft); }, function () { }));
        f.$el.append('<div class="wf-tabs js-tabs"></div>');
        f.$el.append('<div class="js-sc">'
            + '<div class="wf-params wf-sc-params">'
            + '<label class="wf-field"><span>Senaryo adı</span><input type="text" class="form-control form-control-sm js-sname" maxlength="80" style="width:260px"></label>'
            + '<label class="wf-field"><span>Bu kalemlerle çalışılacak test sayısı</span><input type="text" class="form-control form-control-sm js-scount" style="width:110px" placeholder="ör. 30.000"></label>'
            + '<label class="wf-field"><span>Test başı ek maliyet (TL)</span><input type="text" class="form-control form-control-sm js-sextra" style="width:90px" placeholder="ör. 8,10"></label>'
            + '<label class="wf-field"><span>Ek maliyet nedir?</span><input type="text" class="form-control form-control-sm js-slabel" maxlength="80" style="width:240px" placeholder="ör. St. idrar kabı + konik tüp"></label>'
            + '<span class="wf-sc-act"><button type="button" class="btn btn-sm btn-light js-scopy" title="Bu senaryoyu kopyala"><i class="far fa-copy"></i> Kopyala</button>'
            + '<button type="button" class="btn btn-sm btn-light text-danger js-sdel" title="Bu senaryoyu sil"><i class="far fa-trash-alt"></i></button></span>'
            + '</div>'
            + '<div class="wf-tip">Kalemleri yazın ya da Excel\'den kalem · ambalaj · miktar · birim fiyat sütunlarını yapıştırın ("$3.300,00" yazılırsa para birimi kendiliğinden USD olur). '
            + 'Tutar, kur, TL maliyet, test başı maliyet hesaplanır; senaryoları <b>Özet</b> sekmesinde karşılaştırabilirsiniz.</div>'
            + '<div class="wf-cards js-cards"></div><div class="wf-grid js-grid"></div></div>'
            + '<div class="js-sum" hidden></div>');

        let tcTimer = null;   // her harfte istek gitmesin
        f.$el.find('.js-tcode').val(c.testCode || '').on('input', function () {
            c.testCode = $.trim($(this).val()); ctx.dirty();
            clearTimeout(tcTimer); tcTimer = setTimeout(function () { f.refresh(); }, 350);
        });
        const cur = function () { return c.scenarios[active]; };
        f.$el.find('.js-sname').on('input', function () { cur().name = $(this).val(); drawTabs(); ctx.dirty(); });
        f.$el.find('.js-scount').on('input', function () { cur().testCount = num($(this).val()); f.changed(true); });
        f.$el.find('.js-sextra').on('input', function () { cur().extra = num($(this).val()); f.changed(true); });
        f.$el.find('.js-slabel').on('input', function () { cur().extraLabel = $(this).val(); ctx.dirty(); });
        f.$el.find('.js-scopy').on('click', function () {
            const s = cur();
            const n = newScenario(s.name + ' (kopya)', s);
            n.items = cleanRows(s.items).map(function (r) { return $.extend({}, r); });
            c.scenarios.splice(active + 1, 0, n);
            select(active + 1); f.changed();
        });
        f.$el.find('.js-sdel').on('click', function () {
            if (c.scenarios.length < 2) { return; }
            const go = function () { c.scenarios.splice(active, 1); select(Math.max(0, active - 1)); f.changed(); };
            if (!cleanRows(cur().items).length) { go(); return; }
            $.fn.nty({ type: 'warning', text: '"' + esc(cur().name) + '" senaryosu ve kalemleri sayfadan kaldırılsın mı? (Kaydetmeden önce geri almak için sayfayı kaydetmeden kapatabilirsiniz.)',
                buttons: [{ addClass: 'btn btn-danger', text: 'Kaldır', onClick: function ($n) { $n.close(); go(); } },
                          { addClass: 'btn btn-light', text: 'Vazgeç', onClick: function ($n) { $n.close(); } }] });
        });
        f.$el.on('click', '.js-tab', function () { select(Number($(this).data('i'))); });
        f.$el.on('click', '.js-tab-add', function () {
            c.scenarios.push(newScenario('Senaryo ' + (c.scenarios.length + 1), cur() || c.scenarios[c.scenarios.length - 1]));
            select(c.scenarios.length - 1); f.changed();
            f.$el.find('.js-sname').focus().select();
        });

        const drawTabs = function () {
            f.$el.find('.js-tabs').html(c.scenarios.map(function (s, i) {
                return '<button type="button" class="wf-tab js-tab' + (i === active ? ' active' : '') + '" data-i="' + i + '">' + esc(s.name || ('Senaryo ' + (i + 1))) + '</button>';
            }).join('') + '<button type="button" class="wf-tab wf-tab-add js-tab-add" title="Yeni senaryo"><i class="fas fa-plus"></i> Senaryo</button>'
                + '<button type="button" class="wf-tab wf-tab-sum js-tab' + (active === -1 ? ' active' : '') + '" data-i="-1"><i class="fas fa-trophy"></i> Özet</button>');
            if (f.ro) { f.$el.find('.js-tab-add').prop('disabled', true); }
        };
        const select = function (i) {
            active = i;
            c.active = i;
            drawTabs();
            const sum = i === -1;
            f.$el.find('.js-sc').prop('hidden', sum);
            f.$el.find('.js-sum').prop('hidden', !sum);
            if (!sum) {
                const s = cur();
                f.$el.find('.js-sname').val(s.name || '');
                f.$el.find('.js-scount').val(s.testCount !== null && s.testCount !== undefined ? fmtAuto(s.testCount) : '');
                f.$el.find('.js-sextra').val(s.extra !== null && s.extra !== undefined ? fmtAuto(s.extra) : '');
                f.$el.find('.js-slabel').val(s.extraLabel || '');
                f.$el.find('.js-sdel').prop('disabled', f.ro || c.scenarios.length < 2);
                f.hot.loadData(s.items);
                f.resize();
            }
            f.refresh();
        };

        f.hot = makeGrid(f.$el.find('.js-grid')[0], specs, c.scenarios[Math.max(0, active)].items, function () { f.changed(); });

        // Özet: senaryolar + sistemdeki maliyet + rakipler, birim maliyete göre sıralı
        const summaryRows = function () {
            const out = [];
            c.scenarios.forEach(function (s, i) { out.push({ kind: 'Senaryo', name: s.name || ('Senaryo ' + (i + 1)), unit: s._unit, s: s }); });
            const sc = sysCost();
            if (testKey(c.testCode)) { out.push({ kind: 'Sistem', name: 'Sistemdeki maliyet', unit: sc }); }
            c.firms.forEach(function (fm) { out.push({ kind: 'Rakip', name: fm.name, unit: fm.price }); });
            out.sort(function (a, b) {
                if (a.unit === null || a.unit === undefined) { return 1; }
                if (b.unit === null || b.unit === undefined) { return -1; }
                return a.unit - b.unit;
            });
            const best = out.filter(function (r) { return r.kind === 'Senaryo' && r.unit !== null && r.unit !== undefined; })[0];
            if (best) { best.best = true; }
            return out;
        };
        const drawSummary = function () {
            const sc = sysCost();
            const rows = summaryRows();
            const max = rows.reduce(function (m, r) { return Math.max(m, r.unit || 0); }, 0) || 1;
            f.$el.find('.js-sum').html(
                '<div class="wf-tip">Birim maliyete göre ucuzdan pahalıya. <span class="wf-grn">Yeşil</span>: en uygun senaryo. Fark sistemdeki maliyete göredir.</div>'
                + '<table class="table table-sm wf-sum"><thead><tr><th>Seçenek</th><th></th><th class="text-right">Toplam TL</th><th class="text-right">Test sayısı</th>'
                + '<th class="text-right">Test başı</th><th class="text-right">Ek</th><th class="text-right">Birim maliyet TL</th><th class="text-right">Sisteme göre</th><th style="width:22%"></th></tr></thead><tbody>'
                + rows.map(function (r) {
                    const s = r.s;
                    const diff = r.unit !== null && r.unit !== undefined && sc !== null && r.kind !== 'Sistem' ? r.unit - sc : null;
                    return '<tr class="' + (r.best ? 'is-best' : '') + ' wf-k-' + r.kind + '"><td><b>' + esc(r.name) + '</b></td><td><span class="wf-kind">' + r.kind + '</span></td>'
                        + '<td class="text-right">' + (s ? fmt(s._total) : '') + '</td>'
                        + '<td class="text-right">' + (s && s.testCount ? fmt(num(s.testCount), 0) : '') + '</td>'
                        + '<td class="text-right">' + (s ? fmt(s._perTest) : '') + '</td>'
                        + '<td class="text-right">' + (s && num(s.extra) ? fmt(num(s.extra)) : '') + '</td>'
                        + '<td class="text-right"><b>' + (r.unit === null || r.unit === undefined ? '—' : fmt(r.unit)) + '</b></td>'
                        + '<td class="text-right ' + (diff > 0.005 ? 'text-danger' : diff < -0.005 ? 'text-success' : '') + '">' + (diff === null ? '' : (diff > 0 ? '+' : '') + fmt(diff)) + '</td>'
                        + '<td><div class="wf-bar"><span style="width:' + (r.unit ? Math.max(2, Math.round(r.unit / max * 100)) : 0) + '%"></span></div></td></tr>';
                }).join('') + '</tbody></table>');
        };

        f.refresh = function (soft) {
            c.scenarios.forEach(calcScenario);
            f.updateRatePlaceholders();
            const t = sysTest();
            const k = testKey(c.testCode);
            f.$el.find('.js-tname').html(!k ? '<span class="wf-muted">Kod yazın (ör. M25)</span>'
                : t === undefined ? '<span class="wf-muted">yükleniyor…</span>'
                : t && t.name ? esc(t.name) + ' · sistemdeki maliyet <b class="text-danger">' + tl(sysCost()) + '</b>'
                : '<span class="text-danger">Bu kod seçili çalışmada bulunamadı</span>');
            if (active === -1) { drawSummary(); return; }
            const s = cur();
            const sc = sysCost();
            const firmMin = c.firms.reduce(function (m, fm) { return fm.price !== null && fm.price !== undefined && (m === null || fm.price < m.price) ? fm : m; }, null);
            const diff = s._unit !== null && sc !== null ? s._unit - sc : null;
            f.$el.find('.js-cards').html(
                card('Toplam TL maliyet', tl(s._total), s._missingRate ? 'is-warn' : '', s._missingRate ? 'bazı kalemlerde kur yok' : cleanRows(s.items).length + ' kalem')
                + card('Test başı', tl(s._perTest), '', num(s.testCount) ? 'toplam ÷ ' + fmt(num(s.testCount), 0) + ' test' : 'test sayısını yazın')
                + (num(s.extra) ? card('Ek maliyet', tl(num(s.extra)), '', esc(s.extraLabel || '')) : '')
                + card('Birim maliyet', tl(s._unit), 'is-main')
                + (sc !== null ? card('Sistemdeki maliyet', tl(sc), diff > 0.005 ? 'is-warn' : diff !== null ? 'is-ok' : '', diff === null ? '' : 'fark ' + (diff > 0 ? '+' : '') + fmt(diff) + ' ₺') : '')
                + (firmMin ? card('En düşük rakip', tl(firmMin.price), '', esc(firmMin.name)) : ''));
            f.hot.render();
        };
        f.setReadOnly = function (b) { f.baseReadOnly(b); drawTabs(); f.$el.find('.js-tab').prop('disabled', false); };
        f.content = function () {
            return { v: 2, type: 'scenario', testCode: c.testCode || '', rates: c.rates || {}, active: active,
                     firms: c.firms.map(function (x) { return { name: x.name, price: x.price === undefined ? null : x.price }; }),
                     scenarios: c.scenarios.map(function (s) { return { name: s.name || '', testCount: s.testCount, extra: s.extra, extraLabel: s.extraLabel || '', items: cleanRows(s.items) }; }) };
        };
        f.excel = function (title) {
            const x = new XBuilder();
            x.widths = specs.map(function (s) { return s.width + 10; });
            x.title(title, specs.length);
            const sc = sysCost();
            if (testKey(c.testCode)) {
                const t = sysTest();
                x.row([xt('Karşılaştırılan test', { b: 1 }), xt(c.testCode + (t && t.name ? ' · ' + t.name : '')), xt('Sistemdeki maliyet', { b: 1 }), xn(sc, 'n2', { fg: '#c0392b' })]);
            }
            c.scenarios.forEach(function (s) {
                x.blank();
                const r0 = x.row([xv(s.name || '', { b: 1, fg: '#e00000', al: 'c', bd: 1 })]);
                x.merges.push({ row: r0, col: 0, rowspan: 1, colspan: specs.length });
                x.row(specs.map(function (sp) { return xv(sp.title, HEAD); }));
                s.items.filter(function (r) { return !isEmptyRow(r); }).forEach(function (r) {
                    const nf = { USD: 'usd', EUR: 'eur', TRY: 'try' }[r._cur] || 'n2';
                    x.row([xt(r.name), xt(r.pack), xn(num(r.qty), 'n0'), xn(num(r.price), nf), xt(r._cur, { al: 'c' }), xn(r._amount, nf), xn(r._rate), xn(r._tl)]);
                });
                const tot = { b: 1, fg: '#c0392b' };
                x.row([xt('TOPLAM', { b: 1 }), xt(''), xt(''), xt(''), xt(''), xt(''), xt(''), xn(s._total, 'n2', tot)]);
                x.row([xt('Test sayısı', { b: 1 }), xn(num(s.testCount), 'n0'), xt('Test başı TL', { b: 1 }), xn(s._perTest), xt((s.extraLabel || 'Ek maliyet'), { b: 1 }), xn(num(s.extra)),
                       xt('Birim maliyet TL', { b: 1 }), xn(s._unit, 'n2', tot)]);
            });
            x.blank();
            const r1 = x.row([xv('ÖZET — birim maliyete göre', { b: 1, fg: '#e00000', al: 'c', bd: 1 })]);
            x.merges.push({ row: r1, col: 0, rowspan: 1, colspan: 4 });
            x.row([xv('Seçenek', HEAD), xv('Tür', HEAD), xv('Birim maliyet TL', HEAD), xv('Sisteme göre fark', HEAD)]);
            summaryRows().forEach(function (r) {
                const m = r.best ? { bg: '#9ccc65', b: 1 } : null;
                const diff = r.unit !== null && r.unit !== undefined && sc !== null && r.kind !== 'Sistem' ? r.unit - sc : null;
                x.row([xt(r.name, m), xt(r.kind, m), xn(r.unit, 'n2', m), xn(diff, 'n2', m)]);
            });
            return x.out();
        };
        drawTabs();
        select(active);
        return f;
    }

    const TYPES = {
        kit: { make: kit, name: 'Kit / malzeme birim fiyat listesi' },
        spread: { make: spread, name: 'Ek maliyeti testlere dağıt' },
        scenario: { make: scenario, name: 'Cihaz / kit maliyet hesabı' }
    };

    window.WSForms = {
        types: TYPES,
        has: function (type) { return !!TYPES[type]; },
        create: function (type, content, ctx, $host) { return TYPES[type].make(content || {}, ctx, $host); }
    };
})(jQuery);
