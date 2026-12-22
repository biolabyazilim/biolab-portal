/**
 * Çalışma sayfası formül motoru (tarayıcıda; Handsontable'dan bağımsız).
 *
 *   SheetFormula.create({ raw(r, c), lookup(kind, key) }) → { value(r, c), clear() }
 *     raw:    hücrenin girilen hali ("=A1*B1", "9,50", "$144,38", "HEMOKÜLTÜR")
 *     lookup: sistem değeri: kind = 'test' | 'testName' | 'material' | 'rate'; bilinmiyorsa undefined döner
 *             (motor bunu "yükleniyor" sayar ve pending'e ekler; ekran değerleri getirip yeniden hesaplatır)
 *
 * Formül: Excel gibi "=" ile başlar. Bağımsız değişken ayırıcı ";" (Türkçe Excel) ya da ",". Formülde ";" varsa
 * ya da parantez dışındaysa "0,5" ondalık sayılır. Hücre: A1, $A$1; aralık: A1:C10.
 * İşleçler: + - * / ^ & % ve karşılaştırma = <> < > <= >=
 * İşlevler (Türkçe / İngilizce): TOPLA SUM, ORTALAMA AVERAGE, MİN MIN, MAK MAX, YUVARLA ROUND, YUKARIYUVARLA ROUNDUP,
 *   AŞAĞIYUVARLA ROUNDDOWN, EĞER IF, EĞERHATA IFERROR, MUTLAK ABS, BAĞ_DEĞ_SAY COUNT, BAĞ_DEĞ_DOLU_SAY COUNTA,
 *   ÇARPIM PRODUCT, TOPLA.ÇARPIM SUMPRODUCT, ETOPLA SUMIF, VE AND, YADA OR, BİRLEŞTİR CONCAT,
 *   MLYT(kod) test maliyeti, TESTADI(kod), MALZEME(ad ya da kısa kod) birim maliyet, KUR(USD / EUR / GBP / TRY)
 *
 * Yardımcılar: parseNumber ("1.124.800,00" → 1124800), colName / colIndex, shiftRefs (satır / sütun ekleme-silme ve
 * sürükleyerek doldurmada başvuruları kaydırır).
 */
(function (root) {
    'use strict';

    function SheetError(code) { this.code = code; }
    SheetError.prototype.toString = function () { return this.code; };
    const ERR = {
        DIV0: new SheetError('#SAYI/0!'), VALUE: new SheetError('#DEĞER!'), REF: new SheetError('#BAŞV!'),
        NAME: new SheetError('#AD?'), NA: new SheetError('#YOK'), CYCLE: new SheetError('#DÖNGÜ!'), PARSE: new SheetError('#FORMÜL!'),
        LOADING: new SheetError('…')
    };
    const isErr = function (v) { return v instanceof SheetError; };

    /* ---------- Sayı ---------- */

    // Türkçe / Excel biçimli metni sayıya çevirir; sayı değilse null
    function parseNumber(v) {
        if (typeof v === 'number') { return isFinite(v) ? v : null; }
        if (v === null || v === undefined || typeof v === 'boolean') { return null; }
        let s = String(v).trim();
        if (s === '') { return null; }
        let pct = false;
        if (/^%/.test(s) || /%$/.test(s)) { pct = true; s = s.replace(/%/g, ''); }
        s = s.replace(/[\s\u00a0₺$€£]/g, '').replace(/(TL|TRY|USD|EUR|GBP)$/i, '').replace(/^(TL|TRY|USD|EUR|GBP)/i, '');
        let neg = false;
        if (/^\(.*\)$/.test(s)) { neg = true; s = s.slice(1, -1); }
        if (/^-/.test(s)) { neg = !neg; s = s.slice(1); } else if (/^\+/.test(s)) { s = s.slice(1); }
        if (!/^[\d.,]+$/.test(s) || !/\d/.test(s)) { return null; }
        const hasDot = s.indexOf('.') >= 0, hasComma = s.indexOf(',') >= 0;
        if (hasDot && hasComma) {
            // Son gelen ayırıcı ondalıktır: 1.234,56 (TR) ya da 1,234.56 (EN)
            if (s.lastIndexOf(',') > s.lastIndexOf('.')) { s = s.replace(/\./g, '').replace(',', '.'); }
            else { s = s.replace(/,/g, ''); }
        } else if (hasComma) {
            if ((s.match(/,/g) || []).length > 1) { s = s.replace(/,/g, ''); }   // 1,234,567
            else { s = s.replace(',', '.'); }
        } else if (hasDot) {
            if (/^\d{1,3}(\.\d{3})+$/.test(s)) { s = s.replace(/\./g, ''); }   // 1.124.800 binlik
        }
        if (!/^\d*\.?\d+$|^\d+\.$/.test(s)) { return null; }
        let n = parseFloat(s);
        if (!isFinite(n)) { return null; }
        if (neg) { n = -n; }
        return pct ? n / 100 : n;
    }

    /* ---------- Hücre adresi ---------- */

    function colName(c) {
        let s = '';
        c += 1;
        while (c > 0) { const m = (c - 1) % 26; s = String.fromCharCode(65 + m) + s; c = Math.floor((c - 1) / 26); }
        return s;
    }
    function colIndex(name) {
        let n = 0;
        for (let i = 0; i < name.length; i++) { n = n * 26 + (name.charCodeAt(i) - 64); }
        return n - 1;
    }

    /* ---------- İşlev adları ---------- */

    function normName(s) {
        return s.toLocaleUpperCase('tr-TR').replace(/İ/g, 'I').replace(/Ş/g, 'S').replace(/Ğ/g, 'G').replace(/Ü/g, 'U')
            .replace(/Ö/g, 'O').replace(/Ç/g, 'C').replace(/[._]/g, '');
    }
    const ALIAS = {
        TOPLA: 'SUM', SUM: 'SUM', ORTALAMA: 'AVERAGE', AVERAGE: 'AVERAGE', MIN: 'MIN', MAK: 'MAX', MAX: 'MAX',
        YUVARLA: 'ROUND', ROUND: 'ROUND', YUKARIYUVARLA: 'ROUNDUP', ROUNDUP: 'ROUNDUP', ASAGIYUVARLA: 'ROUNDDOWN', ROUNDDOWN: 'ROUNDDOWN',
        EGER: 'IF', IF: 'IF', EGERHATA: 'IFERROR', IFERROR: 'IFERROR', MUTLAK: 'ABS', ABS: 'ABS',
        BAGDEGSAY: 'COUNT', COUNT: 'COUNT', BAGDEGDOLUSAY: 'COUNTA', COUNTA: 'COUNTA', CARPIM: 'PRODUCT', PRODUCT: 'PRODUCT',
        TOPLACARPIM: 'SUMPRODUCT', SUMPRODUCT: 'SUMPRODUCT', ETOPLA: 'SUMIF', SUMIF: 'SUMIF', VE: 'AND', AND: 'AND', YADA: 'OR', OR: 'OR',
        BIRLESTIR: 'CONCAT', CONCAT: 'CONCAT', CONCATENATE: 'CONCAT', DOGRU: 'TRUE', TRUE: 'TRUE', YANLIS: 'FALSE', FALSE: 'FALSE',
        MLYT: 'MLYT', TESTADI: 'TESTADI', MALZEME: 'MALZEME', KUR: 'KUR'
    };

    /* ---------- Sözcükleyici ---------- */

    function tokenize(src) {
        const t = [];
        const semi = src.indexOf(';') >= 0;
        let i = 0, depth = 0;
        while (i < src.length) {
            const ch = src[i];
            if (/\s/.test(ch)) { i++; continue; }
            if (ch === '"') {
                let j = i + 1, s = '';
                while (j < src.length) {
                    if (src[j] === '"') { if (src[j + 1] === '"') { s += '"'; j += 2; continue; } break; }
                    s += src[j++];
                }
                if (j >= src.length) { throw ERR.PARSE; }
                t.push({ k: 'str', v: s }); i = j + 1; continue;
            }
            const ref = /^(\$?)([A-Za-z]{1,3})(\$?)(\d+)(?::(\$?)([A-Za-z]{1,3})(\$?)(\d+))?/.exec(src.slice(i));
            if (ref && !/^[A-Za-z(]/.test(src.slice(i + ref[0].length)) && !/[A-Za-zÇĞİÖŞÜçğıöşü_.]/.test(src[i - 1] || '')) {
                const a = { r: parseInt(ref[4], 10) - 1, c: colIndex(ref[2].toUpperCase()) };
                if (ref[5] !== undefined) {
                    const b = { r: parseInt(ref[8], 10) - 1, c: colIndex(ref[6].toUpperCase()) };
                    t.push({ k: 'range', a: a, b: b });
                } else {
                    t.push({ k: 'ref', a: a });
                }
                i += ref[0].length; continue;
            }
            if (/[0-9]/.test(ch) || (ch === '.' && /[0-9]/.test(src[i + 1] || ''))) {
                let j = i, s = '';
                while (j < src.length) {
                    if (/[0-9]/.test(src[j])) { s += src[j++]; continue; }
                    if (src[j] === '.' && s.indexOf('.') < 0 && /[0-9]/.test(src[j + 1] || '')) { s += '.'; j++; continue; }
                    if (src[j] === ',' && s.indexOf('.') < 0 && (semi || depth === 0) && /[0-9]/.test(src[j + 1] || '')) { s += '.'; j++; continue; }
                    break;
                }
                t.push({ k: 'num', v: parseFloat(s) }); i = j; continue;
            }
            const name = /^[A-Za-zÇĞİÖŞÜçğıöşü_][A-Za-zÇĞİÖŞÜçğıöşü_.0-9]*/.exec(src.slice(i));
            if (name) { t.push({ k: 'name', v: name[0] }); i += name[0].length; continue; }
            const two = src.substr(i, 2);
            if (two === '<=' || two === '>=' || two === '<>') { t.push({ k: 'op', v: two }); i += 2; continue; }
            if ('+-*/^&%=<>'.indexOf(ch) >= 0) { t.push({ k: 'op', v: ch }); i++; continue; }
            if (ch === '(') { depth++; t.push({ k: '(' }); i++; continue; }
            if (ch === ')') { depth--; t.push({ k: ')' }); i++; continue; }
            if (ch === ';' || ch === ',') { t.push({ k: 'sep' }); i++; continue; }
            throw ERR.PARSE;
        }
        return t;
    }

    /* ---------- Ayrıştırıcı (AST) ---------- */

    function parse(src) {
        const t = tokenize(src);
        let p = 0;
        const peek = function () { return t[p]; };
        const isOp = function (v) { return t[p] && t[p].k === 'op' && t[p].v === v; };
        function cmp() {
            let l = concat();
            while (t[p] && t[p].k === 'op' && ['=', '<>', '<', '>', '<=', '>='].indexOf(t[p].v) >= 0) {
                const op = t[p++].v; l = { k: 'bin', op: op, l: l, r: concat() };
            }
            return l;
        }
        function concat() {
            let l = add();
            while (isOp('&')) { p++; l = { k: 'bin', op: '&', l: l, r: add() }; }
            return l;
        }
        function add() {
            let l = mul();
            while (isOp('+') || isOp('-')) { const op = t[p++].v; l = { k: 'bin', op: op, l: l, r: mul() }; }
            return l;
        }
        function mul() {
            let l = pow();
            while (isOp('*') || isOp('/')) { const op = t[p++].v; l = { k: 'bin', op: op, l: l, r: pow() }; }
            return l;
        }
        function pow() {
            let l = unary();
            while (isOp('^')) { p++; l = { k: 'bin', op: '^', l: l, r: unary() }; }
            return l;
        }
        function unary() {
            if (isOp('-')) { p++; return { k: 'neg', e: unary() }; }
            if (isOp('+')) { p++; return unary(); }
            let e = primary();
            while (isOp('%')) { p++; e = { k: 'pct', e: e }; }
            return e;
        }
        function primary() {
            const tk = peek();
            if (!tk) { throw ERR.PARSE; }
            p++;
            if (tk.k === 'num') { return { k: 'num', v: tk.v }; }
            if (tk.k === 'str') { return { k: 'str', v: tk.v }; }
            if (tk.k === 'ref') { return { k: 'ref', a: tk.a }; }
            if (tk.k === 'range') { return { k: 'range', a: tk.a, b: tk.b }; }
            if (tk.k === '(') { const e = cmp(); if (!t[p] || t[p].k !== ')') { throw ERR.PARSE; } p++; return e; }
            if (tk.k === 'name') {
                const fn = ALIAS[normName(tk.v)];
                if (t[p] && t[p].k === '(') {
                    p++;
                    const args = [];
                    if (t[p] && t[p].k === ')') { p++; }
                    else {
                        for (;;) {
                            // Boş bağımsız değişken: EĞER(A1;;0)
                            if (t[p] && (t[p].k === 'sep' || t[p].k === ')')) { args.push({ k: 'empty' }); }
                            else { args.push(cmp()); }
                            if (t[p] && t[p].k === 'sep') { p++; continue; }
                            if (t[p] && t[p].k === ')') { p++; break; }
                            throw ERR.PARSE;
                        }
                    }
                    return { k: 'fn', fn: fn || null, name: tk.v, args: args };
                }
                if (fn === 'TRUE') { return { k: 'bool', v: true }; }
                if (fn === 'FALSE') { return { k: 'bool', v: false }; }
                return { k: 'bad', e: ERR.NAME };
            }
            throw ERR.PARSE;
        }
        const ast = cmp();
        if (p !== t.length) { throw ERR.PARSE; }
        return ast;
    }

    /* ---------- Değerlendirme ---------- */

    function create(opt) {
        const astCache = {};
        let memo = {};
        let visiting = {};
        const pending = { tests: {}, materials: {}, rates: {} };

        function astOf(src) {
            if (!(src in astCache)) {
                try { astCache[src] = parse(src); } catch (e) { astCache[src] = { k: 'bad', e: isErr(e) ? e : ERR.PARSE }; }
            }
            return astCache[src];
        }

        // Hücrenin değeri: sayı, metin, mantıksal, boş ('') ya da hata
        function value(r, c) {
            const key = r + ',' + c;
            if (key in memo) { return memo[key]; }
            const raw = opt.raw(r, c);
            let v;
            if (raw === null || raw === undefined || raw === '') { v = ''; }
            else if (typeof raw === 'number') { v = raw; }
            else if (typeof raw === 'string' && raw.charAt(0) === '=' && raw.length > 1) {
                if (visiting[key]) { return ERR.CYCLE; }
                visiting[key] = true;
                try { v = ev(astOf(raw.slice(1))); } catch (e) { v = isErr(e) ? e : ERR.VALUE; }
                delete visiting[key];
                if (typeof v === 'number' && !isFinite(v)) { v = ERR.DIV0; }
            } else {
                const n = parseNumber(raw);
                v = n !== null ? n : String(raw);
            }
            memo[key] = v;
            return v;
        }

        function cellsOf(node) {
            const a = node.a, b = node.b;
            const out = [];
            for (let r = Math.min(a.r, b.r); r <= Math.max(a.r, b.r); r++) {
                for (let c = Math.min(a.c, b.c); c <= Math.max(a.c, b.c); c++) { out.push(value(r, c)); }
            }
            return out;
        }
        function num(v) {
            if (isErr(v)) { throw v; }
            if (typeof v === 'number') { return v; }
            if (typeof v === 'boolean') { return v ? 1 : 0; }
            if (v === '') { return 0; }
            const n = parseNumber(v);
            if (n === null) { throw ERR.VALUE; }
            return n;
        }
        function str(v) {
            if (isErr(v)) { throw v; }
            if (typeof v === 'number') { return String(Math.round(v * 1e10) / 1e10).replace('.', ','); }
            if (typeof v === 'boolean') { return v ? 'DOĞRU' : 'YANLIŞ'; }
            return String(v);
        }
        function bool(v) {
            if (isErr(v)) { throw v; }
            if (typeof v === 'boolean') { return v; }
            if (typeof v === 'number') { return v !== 0; }
            if (v === '') { return false; }
            const u = normName(String(v));
            if (u === 'DOGRU' || u === 'TRUE') { return true; }
            if (u === 'YANLIS' || u === 'FALSE') { return false; }
            throw ERR.VALUE;
        }
        // Toplama işlevleri: aralıklardaki sayılar (metin / boş atlanır), doğrudan verilen değerler sayıya çevrilir
        function numbers(args) {
            const out = [];
            args.forEach(function (a) {
                if (a.k === 'range') {
                    cellsOf(a).forEach(function (v) { if (isErr(v)) { throw v; } if (typeof v === 'number') { out.push(v); } });
                } else if (a.k !== 'empty') {
                    out.push(num(ev(a)));
                }
            });
            return out;
        }
        function scalar(node) {
            if (node.k === 'range') {
                // Tek hücrelik aralık değeri; çok hücreli aralık tek değer yerinde kullanılamaz
                if (node.a.r === node.b.r && node.a.c === node.b.c) { return value(node.a.r, node.a.c); }
                throw ERR.VALUE;
            }
            return ev(node);
        }
        function roundTo(x, d, mode) {
            const f = Math.pow(10, d);
            const y = x * f;
            const r = mode === 'up' ? (y < 0 ? -Math.ceil(-y - 1e-9) : Math.ceil(y - 1e-9))
                : mode === 'down' ? (y < 0 ? -Math.floor(-y + 1e-9) : Math.floor(y + 1e-9))
                : (y < 0 ? -Math.round(-y + 1e-9) : Math.round(y + 1e-9));
            return r / f;
        }
        function criteria(c) {
            // ETOPLA ölçütü: ">100", "<>0", "M25", 5
            if (typeof c === 'number') { return function (v) { return v === c; }; }
            const m = /^(<=|>=|<>|<|>|=)?(.*)$/.exec(String(c));
            const op = m[1] || '=', rhs = m[2];
            const rn = parseNumber(rhs);
            return function (v) {
                if (rn !== null && typeof v === 'number') {
                    switch (op) { case '=': return v === rn; case '<>': return v !== rn; case '<': return v < rn; case '>': return v > rn; case '<=': return v <= rn; case '>=': return v >= rn; }
                }
                const a = normName(String(v)), b = normName(rhs);
                return op === '<>' ? a !== b : op === '=' ? a === b : false;
            };
        }
        function sys(kind, keyNode) {
            const k = str(scalar(keyNode)).trim();
            if (k === '') { throw ERR.NA; }
            const v = opt.lookup(kind, k);
            if (v === undefined) {
                pending[kind === 'testName' ? 'tests' : kind === 'test' ? 'tests' : kind === 'material' ? 'materials' : 'rates'][k] = true;
                return ERR.LOADING;
            }
            if (v === null) { return ERR.NA; }
            return v;
        }

        function ev(n) {
            switch (n.k) {
                case 'num': return n.v;
                case 'str': return n.v;
                case 'bool': return n.v;
                case 'empty': return '';
                case 'bad': return n.e;
                case 'ref': return value(n.a.r, n.a.c);
                case 'range': return scalar(n);
                case 'neg': return -num(ev(n.e));
                case 'pct': return num(ev(n.e)) / 100;
                case 'bin': {
                    const l = ev(n.l), r = ev(n.r);
                    switch (n.op) {
                        case '+': return num(l) + num(r);
                        case '-': return num(l) - num(r);
                        case '*': return num(l) * num(r);
                        case '/': { const d = num(r); if (d === 0) { return ERR.DIV0; } return num(l) / d; }
                        case '^': return Math.pow(num(l), num(r));
                        case '&': return str(l) + str(r);
                        default: {
                            if (isErr(l)) { return l; } if (isErr(r)) { return r; }
                            let a = l, b = r;
                            const na = typeof a === 'number' ? a : parseNumber(a), nb = typeof b === 'number' ? b : parseNumber(b);
                            if (na !== null && nb !== null && a !== '' && b !== '') { a = na; b = nb; }
                            else { a = normName(str(a)); b = normName(str(b)); }
                            switch (n.op) {
                                case '=': return a === b; case '<>': return a !== b; case '<': return a < b;
                                case '>': return a > b; case '<=': return a <= b; case '>=': return a >= b;
                            }
                        }
                    }
                    return ERR.VALUE;
                }
                case 'fn': return call(n);
            }
            return ERR.VALUE;
        }

        function call(n) {
            const a = n.args;
            switch (n.fn) {
                case 'SUM': return numbers(a).reduce(function (s, x) { return s + x; }, 0);
                case 'AVERAGE': { const x = numbers(a); if (!x.length) { return ERR.DIV0; } return x.reduce(function (s, y) { return s + y; }, 0) / x.length; }
                case 'MIN': { const x = numbers(a); return x.length ? Math.min.apply(null, x) : 0; }
                case 'MAX': { const x = numbers(a); return x.length ? Math.max.apply(null, x) : 0; }
                case 'PRODUCT': { const x = numbers(a); return x.length ? x.reduce(function (s, y) { return s * y; }, 1) : 0; }
                case 'COUNT': return numbers(a.filter(function (x) { return x.k === 'range'; })).length
                    + a.filter(function (x) { return x.k !== 'range' && x.k !== 'empty'; }).filter(function (x) { const v = ev(x); return typeof v === 'number' || parseNumber(v) !== null; }).length;
                case 'COUNTA': {
                    let k = 0;
                    a.forEach(function (x) {
                        if (x.k === 'range') { cellsOf(x).forEach(function (v) { if (v !== '') { k++; } }); }
                        else if (x.k !== 'empty' && ev(x) !== '') { k++; }
                    });
                    return k;
                }
                case 'ROUND': case 'ROUNDUP': case 'ROUNDDOWN': {
                    if (a.length < 1) { throw ERR.VALUE; }
                    const d = a.length > 1 && a[1].k !== 'empty' ? Math.trunc(num(ev(a[1]))) : 0;
                    return roundTo(num(scalar(a[0])), d, n.fn === 'ROUNDUP' ? 'up' : n.fn === 'ROUNDDOWN' ? 'down' : null);
                }
                case 'ABS': return Math.abs(num(scalar(a[0] || { k: 'empty' })));
                case 'IF': {
                    const c = bool(scalar(a[0] || { k: 'empty' }));
                    const pick = c ? a[1] : a[2];
                    if (!pick) { return c; }
                    return pick.k === 'empty' ? 0 : scalar(pick);
                }
                case 'IFERROR': {
                    let v;
                    try { v = scalar(a[0]); } catch (e) { v = isErr(e) ? e : ERR.VALUE; }
                    if (isErr(v) && v !== ERR.LOADING) { return a[1] ? scalar(a[1]) : ''; }
                    return v;
                }
                case 'AND': return a.every(function (x) { return x.k === 'range' ? cellsOf(x).every(function (v) { return v === '' || bool(v); }) : bool(ev(x)); });
                case 'OR': return a.some(function (x) { return x.k === 'range' ? cellsOf(x).some(function (v) { return v !== '' && bool(v); }) : bool(ev(x)); });
                case 'CONCAT': return a.map(function (x) { return x.k === 'range' ? cellsOf(x).map(str).join('') : str(ev(x)); }).join('');
                case 'SUMPRODUCT': {
                    const lists = a.map(function (x) { if (x.k !== 'range') { throw ERR.VALUE; } return cellsOf(x); });
                    if (!lists.length) { return 0; }
                    const len = lists[0].length;
                    if (lists.some(function (l) { return l.length !== len; })) { throw ERR.VALUE; }
                    let s = 0;
                    for (let i = 0; i < len; i++) {
                        let p = 1;
                        for (let j = 0; j < lists.length; j++) { const v = lists[j][i]; if (isErr(v)) { throw v; } p *= typeof v === 'number' ? v : 0; }
                        s += p;
                    }
                    return s;
                }
                case 'SUMIF': {
                    if (!a[0] || a[0].k !== 'range') { throw ERR.VALUE; }
                    const test = criteria(scalar(a[1]));
                    const vals = cellsOf(a[0]);
                    const sums = a[2] && a[2].k === 'range' ? cellsOf(a[2]) : vals;
                    let s = 0;
                    vals.forEach(function (v, i) { if (test(v)) { const x = sums[i]; if (isErr(x)) { throw x; } if (typeof x === 'number') { s += x; } } });
                    return s;
                }
                case 'MLYT': return sys('test', a[0] || { k: 'empty' });
                case 'TESTADI': return sys('testName', a[0] || { k: 'empty' });
                case 'MALZEME': return sys('material', a[0] || { k: 'empty' });
                case 'KUR': return sys('rate', a[0] || { k: 'empty' });
            }
            return ERR.NAME;
        }

        return {
            value: value,
            clear: function () { memo = {}; visiting = {}; },
            // Değerlendirme sırasında bulunamayan sistem değerleri (getLookup ile getirilecek); alınınca boşaltılır
            takePending: function () {
                const out = { tests: Object.keys(pending.tests), materials: Object.keys(pending.materials), rates: Object.keys(pending.rates) };
                pending.tests = {}; pending.materials = {}; pending.rates = {};
                return out;
            }
        };
    }

    /* ---------- Başvuru kaydırma ---------- */

    /**
     * Formüldeki hücre başvurularını değiştirir (tırnak içindeki metne dokunmaz).
     *   fn(ref) → yeni ref ya da null (#BAŞV!). ref: {r, c, absR, absC}; aralıkta ikinci uç için isEnd = true
     */
    function mapRefs(formula, fn) {
        if (typeof formula !== 'string' || formula.charAt(0) !== '=') { return formula; }
        let out = '', i = 0;
        const src = formula;
        while (i < src.length) {
            const ch = src[i];
            if (ch === '"') {
                let j = i + 1;
                while (j < src.length) { if (src[j] === '"') { if (src[j + 1] === '"') { j += 2; continue; } break; } j++; }
                out += src.slice(i, j + 1); i = j + 1; continue;
            }
            const m = /^(\$?)([A-Za-z]{1,3})(\$?)(\d+)(?::(\$?)([A-Za-z]{1,3})(\$?)(\d+))?/.exec(src.slice(i));
            if (m && !/^[A-Za-z(]/.test(src.slice(i + m[0].length)) && !/[A-Za-zÇĞİÖŞÜçğıöşü_.0-9]/.test(src[i - 1] || '')) {
                const a = { r: parseInt(m[4], 10) - 1, c: colIndex(m[2].toUpperCase()), absC: m[1] === '$', absR: m[3] === '$' };
                if (m[5] !== undefined) {
                    const b = { r: parseInt(m[8], 10) - 1, c: colIndex(m[6].toUpperCase()), absC: m[5] === '$', absR: m[7] === '$' };
                    const na = fn(a, false), nb = fn(b, true);
                    out += (na && nb && na.r <= nb.r && na.c <= nb.c) ? fmtRef(na) + ':' + fmtRef(nb) : '#BAŞV!';
                } else {
                    const na = fn(a);
                    out += na ? fmtRef(na) : '#BAŞV!';
                }
                i += m[0].length; continue;
            }
            // İşlev adı / sözcük: içindeki rakamları başvuru sanma (LOG10 vb.)
            const w = /^[A-Za-zÇĞİÖŞÜçğıöşü_][A-Za-zÇĞİÖŞÜçğıöşü_.0-9]*/.exec(src.slice(i));
            if (w) { out += w[0]; i += w[0].length; continue; }
            out += ch; i++;
        }
        return out;
    }
    function fmtRef(x) { return (x.absC ? '$' : '') + colName(x.c) + (x.absR ? '$' : '') + (x.r + 1); }

    /**
     * Satır / sütun eklendi ya da silindi: axis 'r' | 'c', index, amount (+ ekleme, − silme)
     */
    function shiftRefs(formula, axis, index, amount) {
        return mapRefs(formula, function (x, isEnd) {
            const y = { r: x.r, c: x.c, absR: x.absR, absC: x.absC };
            const k = axis === 'r' ? 'r' : 'c';
            if (amount > 0) {
                if (y[k] >= index) { y[k] += amount; }
            } else {
                const n = -amount;
                if (y[k] >= index + n) { y[k] -= n; }
                else if (y[k] >= index) {
                    // Silinen bölgedeki başvuru: aralık ucuysa daraltılır, tek hücreyse #BAŞV!
                    if (isEnd === true) { y[k] = index - 1; if (y[k] < 0) { return null; } }
                    else if (isEnd === false) { y[k] = index; }
                    else { return null; }
                }
            }
            return y;
        });
    }

    /** Göreli başvuruları dr satır, dc sütun kaydırır (sürükleyerek doldurma / kopyalama); $ olanlar sabit kalır */
    function moveRefs(formula, dr, dc) {
        return mapRefs(formula, function (x) {
            const y = { r: x.absR ? x.r : x.r + dr, c: x.absC ? x.c : x.c + dc, absR: x.absR, absC: x.absC };
            return (y.r < 0 || y.c < 0) ? null : y;
        });
    }

    const api = {
        create: create, parseNumber: parseNumber, colName: colName, colIndex: colIndex,
        shiftRefs: shiftRefs, moveRefs: moveRefs, isError: isErr, ERR: ERR
    };
    if (typeof module !== 'undefined' && module.exports) { module.exports = api; } else { root.SheetFormula = api; }
})(this);
