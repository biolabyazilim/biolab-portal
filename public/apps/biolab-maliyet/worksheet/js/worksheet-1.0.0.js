/**
 * Maliyet — Çalışma sayfaları
 *
 * - Solda kayıtlı sayfalar (getList); seçilen sayfa sağdaki tabloda açılır (getSelectedId).
 * - Tablo Handsontable 0.31 (MIT): yazma, Excel'den yapıştırma, sürükleyerek doldurma, satır / sütun ekleme (sağ tık),
 *   birleştirme, sütun genişliği. Formüller SheetFormula (sheet-formula-1.0.0.js) ile tarayıcıda hesaplanır.
 * - Hücre biçimi (kalın, renk, hizalama, sayı biçimi, kenarlık) data.meta'da tutulur: {"satır,sütun": {b, i, bg, fg, al, nf, wrap, bd}}.
 *   Satır / sütun eklenip silinince biçimler ve formül başvuruları kaydırılır.
 * - Sistem değerleri (MLYT, TESTADI, MALZEME, KUR) seçili maliyet çalışmasından getLookup ile gelir; önbellekte tutulur.
 * - Kayıt setWorksheet: içerik JSON {v:1, data, meta, merges, colWidths}. Sürüm no ile çakışma denetimi (sunucuda);
 *   her kayıttan önceki hal geçmişe yazılır (getRevList / getRev → "Bu hali geri yükle").
 * - Kaydedilmemiş değişiklik varken sayfa değiştirilirse / kapatılırsa sorulur.
 * - Hazır şablonlar (worksheet-forms-1.0.0.js: kit fiyat listesi, ek maliyet dağıtma, cihaz / kit senaryoları) formül
 *   gerektirmez; içerikte "type" alanı vardır ({v:2, type, …}). Type yoksa serbest tablodur (yukarıdaki Excel benzeri ekran).
 */
// Proxy klasörüne (public/lib/php/proxy) göre ekran PHP'sinin yolu. proxyPath lib.js'te site kökünden tanımlı.
const modulePath = 'app=../../../apps/biolab-maliyet/worksheet/php/worksheet-1.0.0@';

$(document).ready(function () {
    $.DLNFrame.init();
    if (workInFrame) {
        $.DLN.LangManager.loadLanguageResource(['general.json', 'worksheet/worksheet-1.0.0.json']);
    } else {
        $.DLN.loginManager.checkLoginTimer($.DLN.loginManager, function () {
            $.DLN.LangManager.loadLanguageResource(['general.json', 'worksheet/worksheet-1.0.0.json']);
        });
    }
});

$.DLNFrame = {
    data: {
        lang: null,
        list: [],           // getList
        sheet: null,        // açık sayfa: {worksheetId (null = yeni), versionNo, title, note, studyId}
        hot: null,          // Handsontable
        rows: [],           // tablo verisi (Handsontable bu diziyi doğrudan değiştirir)
        meta: {},           // biçimler
        engine: null,       // SheetFormula
        lk: { studyId: null, tests: {}, materials: {}, rates: {} },   // sistem değerleri önbelleği
        lkBusy: false,
        dirty: false,
        loading: false,     // loadData sırasında değişiklik sayılmaz
        preview: null,      // geçmişten açılan hal: {revId, savedAt, content, title}
        fillSrc: null,      // sürükleyerek doldurmanın kaynak aralığı
        clip: null,         // tablodan kopyalanan aralık (yapıştırınca formül başvuruları kaydırılır)
        studyText: {}
    },
    contextMenu: null,      // sağ tık menüsü (salt okunur görünümde kapatılır)
    opt: {
        storeKey: 'mlyt.material.studyId',   // diğer ekranlarla aynı: son seçilen çalışma
        minRows: 60,
        minCols: 16,
        defaultColWidth: 100
    },

    init: function () {
        const $t = $.DLNFrame;
        $t.setEvent();
    },

    setEvent: function () {
        const $t = $.DLNFrame;
        const $d = $t.data;

        const body = $('body');
        body.off('langLoaded.lang');
        body.on('langLoaded.lang', function () {
            $d.lang = getLangDatas() || {};
            $.DLN.LangManager.setLanguageTemplate($(document));
            $t.start();
        });

        $('#btnNew').on('click', function () { $t.confirmLeave(function () { $('#modalNew').modal('show'); }); });
        $('#modalNew').on('click', '.js-new-type', function () { $('#modalNew').modal('hide'); $t.openNew($(this).data('type')); });
        $('#LIST_SEARCH').on('input', $t.renderList);
        $('#wsList').on('click', '.ws-item', function () {
            const id = Number($(this).data('id'));
            if ($d.sheet && $d.sheet.worksheetId === id && !$d.preview) { return; }
            $t.confirmLeave(function () { $t.openSheet(id); });
        });

        $('#TITLE, #NOTE').on('input', function () { $t.setDirty(true); });
        $('#STUDY_ID').on('change', function () {
            const id = Number($(this).val()) || null;
            if (id && !$d.loading) { $t.storeSet(id); }
            if ($d.sheet && !$d.loading) { $t.setDirty(true); }
            $t.resetLookup();
        });

        $('#btnSave').on('click', function () { $t.save(false); });
        $('#btnSaveCopy').on('click', function () { $t.save(true); });
        $('#btnDelete').on('click', $t.remove);
        $('#btnHistory').on('click', $t.openHistory);
        $('.js-rev-body').on('click', '.ws-rev', function () { $t.previewRev(Number($(this).data('id'))); });
        $('#btnPreviewCancel').on('click', function () { $t.openSheet($d.sheet.worksheetId); });
        $('#btnPreviewRestore').on('click', $t.restorePreview);

        $('.js-fmt').on('click', function () { $t.toggleFmt($(this).data('fmt')); });
        $('.js-al').on('click', function () { $t.setFmt('al', $(this).data('al')); });
        $('.js-bg').on('click', function () { $t.setFmt('bg', $(this).data('c') || null); });
        $('.js-fg').on('click', function () { $t.setFmt('fg', $(this).data('c') || null); });
        $('#NUM_FMT').on('change', function () { $t.setFmt('nf', $(this).val() || null); });
        $('#btnMerge').on('click', $t.toggleMerge);

        $('#FX').on('keydown', function (e) {
            if (e.key === 'Enter') { e.preventDefault(); $t.applyFx(true); }
            if (e.key === 'Escape') { $t.showSelection(); $d.hot && $d.hot.listen(); }
        });
        $('#FX').on('blur', function () { $t.applyFx(false); });

        $('#btnSys').on('click', $t.openSys);
        $('#btnSysInsert').on('click', $t.insertSys);
        $('#btnExcel').on('click', $t.exportExcel);
        $('#btnHelp').on('click', function () { $('.js-help').prop('hidden', !$('.js-help').prop('hidden')); $t.resize(); });

        // Ctrl+S: kaydet (tablo odaktayken de)
        $(document).on('keydown', function (e) {
            if ((e.ctrlKey || e.metaKey) && (e.key === 's' || e.key === 'S')) { e.preventDefault(); $t.save(false); }
        });
        // Kaydedilmemiş değişiklik varken sekme / pencere kapanırsa tarayıcı sorar
        window.addEventListener('beforeunload', function (e) {
            if ($d.dirty) { e.preventDefault(); e.returnValue = ''; return ''; }
        });
        $(window).on('resize', function () { $t.resize(); });
    },

    start: function () {
        const $t = $.DLNFrame;
        $t.initGrid();
        $t.initSTUDY_ID();
        $t.initSysSelects();
        $t.loadList(function () {
            // ?id=123 ile gelindiyse o sayfa; yoksa son açılan; o da yoksa boş ekran
            const m = /[?&]id=(\d+)/.exec(window.location.search);
            let id = m ? Number(m[1]) : Number($t.lastGet());
            if (id && $t.data.list.some(function (w) { return w.worksheetId === id; })) { $t.openSheet(id); }
            else { $t.showBlank(true); }
        });
    },

    /* ---------- Seçim kutuları ---------- */

    initSTUDY_ID: function () {
        const $t = $.DLNFrame;
        $('#STUDY_ID').slb({
            field: { value: 'studyId', text: 'studyText', disabledFL: 'activeFl' },
            select2: { placeholder: 'Maliyet çalışması', allowClear: false, minimumResultsForSearch: -1 },
            ajax: { url: proxyPath + modulePath + 'getSTUDY_ID' },
            event: {
                afterLoad: function (el) {
                    const $el = $(el);
                    $el.find('option').each(function () { $t.data.studyText[$(this).val()] = $(this).text(); });
                    if (!$el.val()) {
                        let id = $t.storeGet();
                        if (!id || !$el.find('option[value="' + id + '"]').length) { id = $el.find('option[value!=""]').first().val() || ''; }
                        $t.data.loading = true;
                        $el.val(id).trigger('change');
                        $t.data.loading = false;
                    }
                }
            }
        });
    },

    initSysSelects: function () {
        $('#SYS_TEST').slb({
            field: { value: 'testCode', text: 'testText', disabledFL: 'activeFl' },
            select2: { placeholder: 'Test seçin (kod ya da ad yazın)', allowClear: true, dropdownParent: $('#modalSys') },
            ajax: { url: proxyPath + modulePath + 'getTEST_ID' }
        });
        $('#SYS_MAT').slb({
            field: { value: 'materialName', text: 'materialName', disabledFL: 'activeFl' },
            select2: { placeholder: 'Malzeme seçin', allowClear: true, dropdownParent: $('#modalSys') },
            ajax: { url: proxyPath + modulePath + 'getMATERIAL_ID' }
        });
    },

    /* ---------- Liste ---------- */

    loadList: function (done) {
        const $t = $.DLNFrame;
        $.ajaxq('frame', {
            url: proxyPath + modulePath + 'getList',
            type: 'POST',
            dataType: 'json',
            data: {},
            success: function (result) {
                if (result && result['resCode'] === 0) {
                    $t.data.list = result['records'] || result['dtResponse'] || [];
                    $t.renderList();
                    if (done) { done(); }
                } else {
                    $('#wsList').html('<div class="ws-empty">' + $t.esc((result && result['resMsg']) || 'Liste alınamadı.') + '</div>');
                }
            },
            error: function () { $('#wsList').html('<div class="ws-empty">Sunucuya ulaşılamadı.</div>'); }
        });
    },

    renderList: function () {
        const $t = $.DLNFrame;
        const $d = $t.data;
        const q = $.trim($('#LIST_SEARCH').val()).toLocaleLowerCase('tr-TR');
        const rows = $d.list.filter(function (w) {
            return !q || (w.title + ' ' + (w.note || '') + ' ' + (w.studyName || '')).toLocaleLowerCase('tr-TR').indexOf(q) >= 0;
        });
        if (!rows.length) {
            $('#wsList').html('<div class="ws-empty">' + ($d.list.length ? 'Aramaya uyan sayfa yok.' : 'Henüz çalışma sayfası yok. <b>Yeni çalışma sayfası</b> ile başlayın.') + '</div>');
            return;
        }
        const activeId = $d.sheet ? $d.sheet.worksheetId : null;
        $('#wsList').html(rows.map(function (w) {
            return '<div class="ws-item' + (w.worksheetId === activeId ? ' active' : '') + '" data-id="' + w.worksheetId + '">'
                + '<div class="ws-item-title">' + $t.esc(w.title) + '</div>'
                + '<div class="ws-item-meta">' + $t.esc(w.savedAt || '') + (w.savedBy ? ' · ' + $t.esc(w.savedBy) : '') + '</div>'
                + (w.note ? '<div class="ws-item-meta">' + $t.esc(w.note) + '</div>' : '')
                + '</div>';
        }).join(''));
    },

    /* ---------- Tablo ---------- */

    initGrid: function () {
        const $t = $.DLNFrame;
        const $d = $t.data;
        const F = window.SheetFormula;

        $d.rows = $t.blankRows($t.opt.minRows, $t.opt.minCols);
        $d.engine = F.create({
            raw: function (r, c) { const row = $d.rows[r]; return row ? row[c] : null; },
            lookup: $t.lookupValue
        });

        $d.hot = new Handsontable(document.getElementById('grid'), {
            data: $d.rows,
            rowHeaders: true,
            colHeaders: function (c) { return F.colName(c); },
            colWidths: $t.opt.defaultColWidth,
            manualColumnResize: true,
            mergeCells: [],
            outsideClickDeselects: false,
            fillHandle: true,
            undo: true,
            copyPaste: true,
            wordWrap: false,
            renderAllRows: false,
            stretchH: 'none',
            minSpareRows: 0,
            renderer: $t.cellRenderer,
            contextMenu: $t.contextMenu = {
                items: {
                    row_above: { name: 'Üste satır ekle' },
                    row_below: { name: 'Alta satır ekle' },
                    col_left: { name: 'Sola sütun ekle' },
                    col_right: { name: 'Sağa sütun ekle' },
                    hsep1: '---------',
                    remove_row: { name: 'Satırı sil' },
                    remove_col: { name: 'Sütunu sil' },
                    hsep2: '---------',
                    mergeCells: {},
                    hsep3: '---------',
                    undo: { name: 'Geri al' },
                    redo: { name: 'Yinele' }
                }
            },
            afterSelection: function () { $t.showSelection(); },
            afterSelectionEnd: function () { $t.showSelection(); },
            afterChange: function (changes, source) {
                if (source === 'loadData' || !changes) { return; }
                if (source === 'Autofill.fill' && $d.fillSrc) { $t.adjustFill(changes); }
                $t.changed();
            },
            beforeAutofill: function () {
                const s = $d.hot.getSelected();
                $d.fillSrc = s ? { r1: Math.min(s[0], s[2]), c1: Math.min(s[1], s[3]), r2: Math.max(s[0], s[2]), c2: Math.max(s[1], s[3]) } : null;
            },
            beforeCopy: function (data, ranges) {
                // Tablodan kopyalanan formüller yapıştırılınca Excel gibi göreli başvurular kayar
                $d.clip = ranges && ranges[0] ? { r: ranges[0].startRow, c: ranges[0].startCol, text: JSON.stringify(data) } : null;
            },
            beforeCut: function (data, ranges) {
                $d.clip = ranges && ranges[0] ? { r: ranges[0].startRow, c: ranges[0].startCol, text: JSON.stringify(data), cut: true } : null;
            },
            beforePaste: function (data, ranges) {
                if (!$d.clip || !ranges || !ranges[0] || JSON.stringify(data) !== $d.clip.text || $d.clip.cut) { return; }
                const dr = ranges[0].startRow - $d.clip.r, dc = ranges[0].startCol - $d.clip.c;
                for (let i = 0; i < data.length; i++) {
                    for (let j = 0; j < data[i].length; j++) {
                        if (typeof data[i][j] === 'string' && data[i][j].charAt(0) === '=') { data[i][j] = F.moveRefs(data[i][j], dr, dc); }
                    }
                }
            },
            afterCreateRow: function (index, amount) { $t.shiftAll('r', index, amount); },
            afterRemoveRow: function (index, amount) { $t.shiftAll('r', index, -amount); },
            afterCreateCol: function (index, amount) { $t.shiftAll('c', index, amount); },
            afterRemoveCol: function (index, amount) { $t.shiftAll('c', index, -amount); },
            afterColumnResize: function () { if (!$d.loading) { $t.setDirty(true); } }
        });
        $t.setEditable(false);
        $t.resize();
    },

    blankRows: function (rows, cols) {
        const out = [];
        for (let r = 0; r < rows; r++) { const row = []; for (let c = 0; c < cols; c++) { row.push(null); } out.push(row); }
        return out;
    },

    resize: function () {
        const $t = $.DLNFrame;
        const top = $('#grid').offset() ? $('#grid').offset().top : 280;
        const h = Math.max(360, $(window).height() - top - 18);
        $('#grid').css('height', h + 'px');
        if ($t.data.hot) { $t.data.hot.updateSettings({ height: h }); $t.data.hot.render(); }
        if ($t.data.form) { $t.data.form.resize(); }
    },

    // Hücre görünümü: formülün sonucu + biçimler
    cellRenderer: function (instance, td, row, col, prop, value, cellProperties) {
        const $t = $.DLNFrame;
        const $d = $t.data;
        Handsontable.renderers.TextRenderer.apply(this, arguments);
        const m = $d.meta[row + ',' + col] || {};
        let text = '', cls = [], numeric = false;
        if (typeof value === 'string' && value.charAt(0) === '=' && value.length > 1) {
            const v = $d.engine.value(row, col);
            if (window.SheetFormula.isError(v)) {
                text = v.code;
                cls.push(v === window.SheetFormula.ERR.LOADING ? 'ws-loading' : 'ws-err');
            } else if (typeof v === 'number') {
                text = $t.fmtNum(v, m.nf); numeric = true;
            } else if (typeof v === 'boolean') {
                text = v ? 'DOĞRU' : 'YANLIŞ';
            } else {
                text = String(v);
            }
            if (/\b(MLYT|TESTADI|MALZEME|KUR)\s*\(/i.test(value)) { cls.push('ws-sys'); }
        } else if (value !== null && value !== undefined && value !== '') {
            const n = m.nf === 'txt' ? null : window.SheetFormula.parseNumber(value);
            if (n !== null) {
                numeric = true;
                text = m.nf ? $t.fmtNum(n, m.nf) : String(value);
            } else {
                text = String(value);
            }
        }
        td.textContent = text;
        if (numeric) { cls.push('ws-num'); }
        if (m.b) { cls.push('ws-b'); }
        if (m.i) { cls.push('ws-i'); }
        if (m.wrap) { cls.push('ws-wrap'); } else { cls.push('ws-nowrap'); }
        if (m.bd) { cls.push('ws-bd'); }
        if (m.al) { cls.push('ws-al-' + m.al); }
        cls.push('ws-va');
        td.className = (td.className ? td.className + ' ' : '') + cls.join(' ');
        td.style.backgroundColor = m.bg || '';
        td.style.color = m.fg || '';
        return td;
    },

    fmtNum: function (n, nf) {
        const f = function (x, min, max) { return x.toLocaleString('tr-TR', { minimumFractionDigits: min, maximumFractionDigits: max }); };
        switch (nf) {
            case 'n0': return f(n, 0, 0);
            case 'n2': return f(n, 2, 2);
            case 'n4': return f(n, 4, 4);
            case 'try': return f(n, 2, 2) + ' ₺';
            case 'usd': return '$' + f(n, 2, 2);
            case 'eur': return '€' + f(n, 2, 2);
            case 'pct': return '%' + f(n * 100, 0, 2);
            default: return f(n, 0, Math.abs(n) >= 100 ? 2 : 4);
        }
    },

    // Bir değişiklikten sonra: yeniden hesap + çizim; eksik sistem değerleri getirilir
    changed: function () {
        const $t = $.DLNFrame;
        if ($t.data.loading) { return; }
        $t.setDirty(true);
        $t.recalc();
    },

    recalc: function () {
        const $t = $.DLNFrame;
        const $d = $t.data;
        $d.engine.clear();
        $d.hot.render();
        $t.showSelection();
        setTimeout($t.fetchPending, 0);
    },

    /* ---------- Sistem değerleri ---------- */

    lookupValue: function (kind, key) {
        const lk = $.DLNFrame.data.lk;
        if (kind === 'rate') {
            const k = String(key).toUpperCase();
            return Object.prototype.hasOwnProperty.call(lk.rates, k) ? lk.rates[k] : undefined;
        }
        const e = (kind === 'material' ? lk.materials : lk.tests)[key];
        if (e === undefined) { return undefined; }
        if (kind === 'testName') { return e.name; }
        return e.cost;
    },

    resetLookup: function () {
        const $t = $.DLNFrame;
        const $d = $t.data;
        $d.lk = { studyId: Number($('#STUDY_ID').val()) || null, tests: {}, materials: {}, rates: {}, inflight: {} };
        if ($d.form) { $d.form.refresh(); return; }   // şablon gereken anahtarları kendisi ister (formCtx)
        if ($d.hot && $d.sheet) { $t.prefetch(); }
    },

    // Şablonların sistem değerlerine erişimi: önbellekte yoksa undefined döner ve anahtar toplu isteğe eklenir
    formCtx: function () {
        const $t = $.DLNFrame;
        const $d = $t.data;
        const has = function (o, k) { return Object.prototype.hasOwnProperty.call(o, k); };
        const queue = function (kind, k) {
            const lk = $d.lk;
            if (lk.inflight[kind + ':' + k]) { return; }
            lk.inflight[kind + ':' + k] = true;
            $d.queue = $d.queue || { tests: {}, materials: {}, rates: {} };
            $d.queue[kind][k] = true;
            if (!$d.queueTimer) {
                $d.queueTimer = setTimeout(function () {
                    const q = $d.queue;
                    $d.queue = null; $d.queueTimer = null;
                    $t.fetchLookup({ tests: Object.keys(q.tests), materials: Object.keys(q.materials), rates: Object.keys(q.rates) });
                }, 40);
            }
        };
        return {
            test: function (code) {
                if (has($d.lk.tests, code)) { return $d.lk.tests[code]; }
                queue('tests', code); return undefined;
            },
            rate: function (cur) {
                const k = String(cur || '').toUpperCase();
                if (k === 'TRY') { return 1; }
                if (has($d.lk.rates, k)) { return $d.lk.rates[k]; }
                queue('rates', k); return undefined;
            },
            dirty: function () { if (!$d.loading) { $t.setDirty(true); } }
        };
    },

    // Açılışta formüllerdeki sabit anahtarlar ("M25") toplu getirilir; değişkenli olanlar (MLYT(A2)) hesapta bulunur
    prefetch: function () {
        const $t = $.DLNFrame;
        const $d = $t.data;
        const want = { tests: {}, materials: {}, rates: {} };
        const re = /\b(MLYT|TESTADI|MALZEME|KUR)\s*\(\s*"((?:[^"]|"")*)"/gi;
        $d.rows.forEach(function (row) {
            row.forEach(function (v) {
                if (typeof v !== 'string' || v.charAt(0) !== '=') { return; }
                let m;
                re.lastIndex = 0;
                while ((m = re.exec(v)) !== null) {
                    const fn = m[1].toLocaleUpperCase('tr-TR'), key = m[2].replace(/""/g, '"').trim();
                    if (!key) { continue; }
                    if (fn === 'MALZEME') { want.materials[key] = true; }
                    else if (fn === 'KUR') { want.rates[key.toUpperCase()] = true; }
                    else { want.tests[key] = true; }
                }
            });
        });
        $t.fetchLookup({ tests: Object.keys(want.tests), materials: Object.keys(want.materials), rates: Object.keys(want.rates) });
    },

    fetchPending: function () {
        const $t = $.DLNFrame;
        const p = $t.data.engine.takePending();
        if (p.tests.length || p.materials.length || p.rates.length) { $t.fetchLookup(p); }
    },

    fetchLookup: function (keys) {
        const $t = $.DLNFrame;
        const $d = $t.data;
        const lk = $d.lk;
        keys.tests = keys.tests.filter(function (k) { return !(k in lk.tests); });
        keys.materials = keys.materials.filter(function (k) { return !(k in lk.materials); });
        keys.rates = keys.rates.map(function (k) { return String(k).toUpperCase(); }).filter(function (k) { return !(k in lk.rates); });
        if (!keys.tests.length && !keys.materials.length && !keys.rates.length) { $d.engine.clear(); $d.hot.render(); if ($d.form) { $d.form.refresh(); } return; }
        const studyId = lk.studyId;
        const done = function (result) {
                if ($d.lk !== lk) { return; }   // arada çalışma değişti
                const r = result && result['resCode'] === 0 ? (result['records'] || result['dtResponse'] || {}) : null;
                // Yanıt gelmediyse anahtarlar "bulunamadı" sayılır (döngüye girmesin)
                keys.tests.forEach(function (k) { lk.tests[k] = (r && r.tests && r.tests[k]) || { cost: null, name: null, status: 'ERROR' }; });
                keys.materials.forEach(function (k) { lk.materials[k] = (r && r.materials && r.materials[k]) || { cost: null, name: null, status: 'ERROR' }; });
                keys.rates.forEach(function (k) { lk.rates[k] = r && r.rates && r.rates[k] !== undefined ? r.rates[k] : null; });
                if ($d.form) { $d.form.refresh(); return; }
                $d.engine.clear();
                $d.hot.render();
                $t.showSelection();
                setTimeout($t.fetchPending, 0);   // değişkenli formüller yeni anahtar isteyebilir
        };
        $.ajax({
            url: proxyPath + modulePath + 'getLookup',
            type: 'POST',
            dataType: 'json',
            data: { STUDY_ID: studyId || '', KEYS: JSON.stringify(keys) },
            success: done,
            error: function () { done(null); }   // yanıt yoksa anahtarlar "bulunamadı" olur; sonsuz istek döngüsü olmaz
        });
    },

    /* ---------- Satır / sütun kaydırma ---------- */

    shiftAll: function (axis, index, amount) {
        const $t = $.DLNFrame;
        const $d = $t.data;
        const F = window.SheetFormula;
        if ($d.loading) { return; }
        // Formüller
        $d.rows.forEach(function (row) {
            for (let c = 0; c < row.length; c++) {
                if (typeof row[c] === 'string' && row[c].charAt(0) === '=') { row[c] = F.shiftRefs(row[c], axis, index, amount); }
            }
        });
        // Biçimler
        const meta = {};
        Object.keys($d.meta).forEach(function (k) {
            const p = k.split(',');
            let r = Number(p[0]), c = Number(p[1]);
            let v = axis === 'r' ? r : c;
            if (amount > 0) { if (v >= index) { v += amount; } }
            else if (v >= index - amount) { v += amount; }
            else if (v >= index) { return; }   // silinen satır / sütunun biçimi
            if (axis === 'r') { r = v; } else { c = v; }
            meta[r + ',' + c] = $d.meta[k];
        });
        $d.meta = meta;
        $t.changed();
    },

    // Sürükleyerek doldurma: kaynak hücredeki formülün göreli başvuruları hedefe göre kaydırılır (Excel gibi)
    adjustFill: function (changes) {
        const $t = $.DLNFrame;
        const $d = $t.data;
        const F = window.SheetFormula;
        const s = $d.fillSrc;
        $d.fillSrc = null;
        const h = s.r2 - s.r1 + 1, w = s.c2 - s.c1 + 1;
        const mod = function (a, n) { return ((a % n) + n) % n; };
        changes.forEach(function (ch) {
            const r = ch[0], c = ch[1], v = ch[3];
            if (typeof v !== 'string' || v.charAt(0) !== '=') { return; }
            const sr = s.r1 + mod(r - s.r1, h), sc = s.c1 + mod(c - s.c1, w);
            $d.rows[r][c] = F.moveRefs(v, r - sr, c - sc);
            // Biçim de kaynaktan gelir
            if ($d.meta[sr + ',' + sc]) { $d.meta[r + ',' + c] = $.extend({}, $d.meta[sr + ',' + sc]); }
        });
    },

    /* ---------- Biçim ---------- */

    selectedCells: function () {
        const hot = $.DLNFrame.data.hot;
        const s = hot && hot.getSelected();
        if (!s) { return []; }
        const out = [];
        for (let r = Math.min(s[0], s[2]); r <= Math.max(s[0], s[2]); r++) {
            for (let c = Math.min(s[1], s[3]); c <= Math.max(s[1], s[3]); c++) { out.push([r, c]); }
        }
        return out;
    },

    setFmt: function (key, value) {
        const $t = $.DLNFrame;
        const $d = $t.data;
        if (!$d.sheet) { return; }
        $t.selectedCells().forEach(function (rc) {
            const k = rc[0] + ',' + rc[1];
            const m = $.extend({}, $d.meta[k] || {});
            if (value === null || value === undefined || value === '') { delete m[key]; } else { m[key] = value; }
            if (Object.keys(m).length) { $d.meta[k] = m; } else { delete $d.meta[k]; }
        });
        $t.setDirty(true);
        $d.hot.render();
        $d.hot.listen();
    },

    // Kalın / italik / kaydır / kenarlık: seçimin ilk hücresi açıksa hepsini kapatır, değilse açar
    toggleFmt: function (key) {
        const $t = $.DLNFrame;
        const cells = $t.selectedCells();
        if (!cells.length) { return; }
        const first = $t.data.meta[cells[0][0] + ',' + cells[0][1]] || {};
        $t.setFmt(key, first[key] ? null : 1);
    },

    toggleMerge: function () {
        const $t = $.DLNFrame;
        const hot = $t.data.hot;
        if (!$t.data.sheet || !hot.getSelectedRange()) { return; }
        hot.mergeCells.mergeOrUnmergeSelection(hot.getSelectedRange());
        hot.render();
        $t.setDirty(true);
        hot.listen();
    },

    /* ---------- Formül çubuğu ---------- */

    showSelection: function () {
        const $t = $.DLNFrame;
        const $d = $t.data;
        const hot = $d.hot;
        const s = hot && hot.getSelected();
        if (!s || !$d.sheet) { $('.js-addr').text(''); $('#FX').val(''); $('.js-fx-val').text(''); return; }
        const r = s[0], c = s[1];
        const F = window.SheetFormula;
        const multi = s[0] !== s[2] || s[1] !== s[3];
        $('.js-addr').text(F.colName(c) + (r + 1));
        const raw = $d.rows[r] ? $d.rows[r][c] : null;
        if (document.activeElement !== $('#FX')[0]) { $('#FX').val(raw === null || raw === undefined ? '' : String(raw)); }
        $('#FX').data('cell', [r, c]);
        // Sağda: formülün sonucu ya da çoklu seçimde toplam
        let info = '';
        if (multi) {
            let sum = 0, cnt = 0;
            $t.selectedCells().forEach(function (rc) { const v = $d.engine.value(rc[0], rc[1]); if (typeof v === 'number') { sum += v; cnt++; } });
            info = cnt ? 'Toplam: ' + $t.fmtNum(sum, 'n2') + ' · ' + cnt + ' sayı' : '';
        } else if (typeof raw === 'string' && raw.charAt(0) === '=') {
            const v = $d.engine.value(r, c);
            info = '= ' + (F.isError(v) ? v.code + $t.errHint(v, raw) : typeof v === 'number' ? $t.fmtNum(v, 'n4') : String(v));
        }
        $('.js-fx-val').text(info);
        const m = $d.meta[r + ',' + c] || {};
        $('#NUM_FMT').val(m.nf || '');
    },

    errHint: function (v, raw) {
        const ERR = window.SheetFormula.ERR;
        if (v === ERR.NA && /MLYT|MALZEME|TESTADI/i.test(raw)) { return ' (bulunamadı ya da maliyeti hesaplanmamış)'; }
        if (v === ERR.NA && /KUR/i.test(raw)) { return ' (bu çalışmada kur yok)'; }
        if (v === ERR.LOADING) { return ' yükleniyor'; }
        return '';
    },

    applyFx: function (moveDown) {
        const $t = $.DLNFrame;
        const $d = $t.data;
        const cell = $('#FX').data('cell');
        if (!cell || !$d.sheet || $d.preview) { return; }
        const v = $('#FX').val();
        const old = $d.rows[cell[0]] ? $d.rows[cell[0]][cell[1]] : null;
        if ((old === null || old === undefined ? '' : String(old)) !== v) {
            $d.hot.setDataAtCell(cell[0], cell[1], v === '' ? null : v, 'fx');
        }
        if (moveDown) {
            $d.hot.selectCell(Math.min(cell[0] + 1, $d.hot.countRows() - 1), cell[1]);
            $d.hot.listen();
        }
    },

    /* ---------- Aç / yeni ---------- */

    openNew: function (type) {
        const $t = $.DLNFrame;
        const form = window.WSForms && window.WSForms.has(type);
        $t.loadContent({ worksheetId: null, versionNo: 0, title: '', note: '', studyId: Number($('#STUDY_ID').val()) || null },
            form ? JSON.stringify({ v: 2, type: type }) : null);
        $('#TITLE').val('').focus();
        $t.setDirty(false);
    },

    openSheet: function (id) {
        const $t = $.DLNFrame;
        $.ajaxq('frame', {
            url: proxyPath + modulePath + 'getSelectedId',
            type: 'POST',
            dataType: 'json',
            data: { WORKSHEET_ID: id },
            success: function (result) {
                if (result && result['resCode'] === 0) {
                    const w = result['records'] || result['dtResponse'];
                    $t.loadContent(w, w.content);
                    $t.lastSet(w.worksheetId);
                } else {
                    $.fn.ntyi({ type: 'error', layout: 'topRight', text: (result && result['resMsg']) || 'Sayfa açılamadı.' });
                }
            }
        });
    },

    loadContent: function (w, contentJson) {
        const $t = $.DLNFrame;
        const $d = $t.data;
        let c = null;
        try { c = contentJson ? JSON.parse(contentJson) : null; } catch (e) { c = null; }
        const cols = Math.max($t.opt.minCols, c && c.data && c.data[0] ? c.data.reduce(function (m, r) { return Math.max(m, r.length); }, 0) : 0);
        const rows = Math.max($t.opt.minRows, c && c.data ? c.data.length : 0);
        const data = $t.blankRows(rows, cols);
        if (c && c.data) {
            c.data.forEach(function (row, r) { row.forEach(function (v, k) { data[r][k] = v === '' ? null : v; }); });
        }
        $d.loading = true;
        $d.preview = null;
        $('.js-preview-bar').prop('hidden', true);
        $d.sheet = { worksheetId: w.worksheetId || null, versionNo: w.versionNo || 0, savedAt: w.savedAt || null, savedBy: w.savedBy || null };
        $d.rows = data;
        $d.meta = (c && c.meta) || {};
        $d.engine = window.SheetFormula.create({
            raw: function (r, k) { const row = $d.rows[r]; return row ? row[k] : null; },
            lookup: $t.lookupValue
        });
        const widths = [];
        for (let k = 0; k < cols; k++) { widths.push(c && c.colWidths && c.colWidths[k] ? c.colWidths[k] : $t.opt.defaultColWidth); }
        $d.hot.updateSettings({ colWidths: widths, mergeCells: (c && c.merges) || [] });
        $d.hot.loadData($d.rows);
        // Şablon mu, serbest tablo mu
        if ($d.form) { $d.form.destroy(); $d.form = null; }
        const type = c && c.type && window.WSForms && window.WSForms.has(c.type) ? c.type : null;
        $('.ws-main').toggleClass('is-form', !!type);
        $('.js-type-name').text(type ? window.WSForms.types[type].name : 'Serbest tablo');
        if (type) {
            $d.lk = { studyId: Number($('#STUDY_ID').val()) || null, tests: {}, materials: {}, rates: {}, inflight: {} };
            $d.form = window.WSForms.create(type, c, $t.formCtx(), $('#formBox'));
        }
        $('#TITLE').val(w.title || '');
        $('#NOTE').val(w.note || '');
        if (w.studyId && $('#STUDY_ID option[value="' + w.studyId + '"]').length) { $('#STUDY_ID').val(String(w.studyId)).trigger('change'); }
        $d.loading = false;
        $t.setEditable(true);
        $t.showBlank(false);
        $t.setDirty(false);
        $t.resetLookup();
        $d.engine.clear();
        $d.hot.render();
        if (!$d.form) { $d.hot.selectCell(0, 0); }
        $t.renderList();
        $t.resize();
    },

    showBlank: function (on) {
        $('.js-blank').prop('hidden', !on);
        $('#grid').css('visibility', on ? 'hidden' : 'visible');
        if (on && $.DLNFrame.data.form) { $.DLNFrame.data.form.destroy(); $.DLNFrame.data.form = null; $('.ws-main').removeClass('is-form'); }
        if (on) { $.DLNFrame.setEditable(false); $('.js-state').text(''); }
    },

    setEditable: function (on) {
        const $t = $.DLNFrame;
        $('#TITLE, #NOTE, #FX, #btnSave, #btnSaveCopy, .js-fmt, .js-al, .js-bg, .js-fg, #NUM_FMT, #btnMerge, #btnSys, #btnExcel').prop('disabled', !on);
        $('#btnHistory, #btnDelete').prop('disabled', !on || !($t.data.sheet && $t.data.sheet.worksheetId));
        if ($t.data.hot) { $t.data.hot.updateSettings({ readOnly: !on, contextMenu: on ? $t.contextMenu : false, fillHandle: on }); }
        if ($t.data.form) { $t.data.form.setReadOnly(!on); }
    },

    setDirty: function (on) {
        const $t = $.DLNFrame;
        const $d = $t.data;
        if ($d.loading) { return; }
        $d.dirty = !!on;
        const s = $d.sheet;
        $('.js-state').toggleClass('is-dirty', $d.dirty).text(
            !s ? '' : $d.dirty ? '● Kaydedilmedi' : s.worksheetId ? 'Kaydedildi' + (s.savedAt ? ' · ' + s.savedAt : '') + (s.savedBy ? ' · ' + s.savedBy : '') : 'Yeni sayfa');
    },

    // Kaydedilmemiş değişiklik varsa sorar
    confirmLeave: function (go) {
        const $t = $.DLNFrame;
        if (!$t.data.dirty) { go(); return; }
        $.fn.nty({
            type: 'warning',
            text: 'Açık sayfada kaydedilmemiş değişiklik var. Kaydetmeden devam edilsin mi?',
            buttons: [
                { addClass: 'btn btn-primary', text: 'Önce kaydet', onClick: function ($n) { $n.close(); $t.save(false, go); } },
                { addClass: 'btn btn-danger', text: 'Kaydetmeden devam', onClick: function ($n) { $n.close(); $t.data.dirty = false; go(); } },
                { addClass: 'btn btn-light', text: 'Vazgeç', onClick: function ($n) { $n.close(); } }
            ]
        });
    },

    /* ---------- Kaydet ---------- */

    // İçerik: sondaki boş satır / sütunlar atılır
    contentJson: function () {
        const $t = $.DLNFrame;
        const $d = $t.data;
        if ($d.form) { return JSON.stringify($d.form.content()); }
        const hot = $d.hot;
        let lastR = -1, lastC = -1;
        $d.rows.forEach(function (row, r) { row.forEach(function (v, c) { if (v !== null && v !== undefined && v !== '') { lastR = Math.max(lastR, r); lastC = Math.max(lastC, c); } }); });
        Object.keys($d.meta).forEach(function (k) { const p = k.split(','); lastR = Math.max(lastR, Number(p[0])); lastC = Math.max(lastC, Number(p[1])); });
        const merges = (hot.mergeCells && hot.mergeCells.mergedCellInfoCollection ? hot.mergeCells.mergedCellInfoCollection : [])
            .map(function (m) { return { row: m.row, col: m.col, rowspan: m.rowspan, colspan: m.colspan }; });
        merges.forEach(function (m) { lastR = Math.max(lastR, m.row + m.rowspan - 1); lastC = Math.max(lastC, m.col + m.colspan - 1); });
        const data = [];
        for (let r = 0; r <= lastR; r++) {
            const row = [];
            for (let c = 0; c <= lastC; c++) { const v = $d.rows[r] ? $d.rows[r][c] : null; row.push(v === undefined ? null : v); }
            data.push(row);
        }
        const colWidths = [];
        for (let c = 0; c < hot.countCols(); c++) { colWidths.push(hot.getColWidth(c)); }
        return JSON.stringify({ v: 1, data: data, meta: $d.meta, merges: merges, colWidths: colWidths });
    },

    save: function (asCopy, after) {
        const $t = $.DLNFrame;
        const $d = $t.data;
        if (!$d.sheet || $d.preview) { return; }
        [$d.hot, $d.form && $d.form.hot].forEach(function (h) {
            if (h && h.getActiveEditor() && h.getActiveEditor().isOpened()) { h.getActiveEditor().finishEditing(); }
        });
        if (!$d.form) { $t.applyFx(false); }
        let title = $.trim($('#TITLE').val());
        if (!title) { $.fn.ntyi({ type: 'error', layout: 'topRight', text: 'Sayfa adını girin.' }); $('#TITLE').focus(); return; }
        if (asCopy) { title = (title + ' (kopya)').slice(0, 150); }
        const $btn = $('#btnSave');
        $.ajaxq('frame', {
            url: proxyPath + modulePath + 'setWorksheet',
            type: 'POST',
            dataType: 'json',
            data: {
                WORKSHEET_ID: asCopy ? 0 : ($d.sheet.worksheetId || 0),
                VERSION_NO: asCopy ? 0 : $d.sheet.versionNo,
                TITLE: title,
                NOTE: $.trim($('#NOTE').val()),
                STUDY_ID: $('#STUDY_ID').val() || '',
                CONTENT: $t.contentJson()
            },
            beforeSend: function () { $btn.prop('disabled', true).find('i').attr('class', 'fas fa-circle-notch fa-spin'); },
            success: function (result) {
                if (result && result['resCode'] === 0) {
                    const w = result['resObject'];
                    $d.sheet = { worksheetId: w.worksheetId, versionNo: w.versionNo, savedAt: w.savedAt, savedBy: w.savedBy };
                    if (asCopy) { $('#TITLE').val(w.title); }
                    $t.setDirty(false);
                    $t.setEditable(true);
                    $t.lastSet(w.worksheetId);
                    $.fn.ntyi({ type: 'information', layout: 'topRight', text: asCopy ? 'Kopya olarak kaydedildi' : result['resMsg'] });
                    $t.loadList();
                    if (after) { after(); }
                } else {
                    // Çakışma (resCode 50) ya da doğrulama: kullanıcı ekrandaki değişikliklerini kaybetmez
                    // (nty tek düğmede varsayılan "No" düğmesini de ekliyor; uzun süreli bilgi kutusu kullanılır)
                    $.fn.ntyi({ type: 'error', layout: 'center', timeout: 15000, closeWith: ['click'], text: (result && result['resMsg']) || 'Kaydedilemedi.' });
                }
            },
            error: function () { $.fn.ntyi({ type: 'error', layout: 'topRight', text: 'Sunucuya ulaşılamadı; değişiklikleriniz ekranda duruyor, tekrar deneyin.' }); },
            complete: function () { $btn.prop('disabled', false).find('i').attr('class', 'fas fa-save'); }
        });
    },

    remove: function () {
        const $t = $.DLNFrame;
        const $d = $t.data;
        if (!$d.sheet || !$d.sheet.worksheetId) { return; }
        $.fn.nty({
            type: 'error',
            text: '"' + $t.esc($('#TITLE').val()) + '" silinsin mi? Sayfa listeden kalkar.',
            buttons: [
                {
                    text: 'Evet, sil',
                    onClick: function ($n) {
                        $n.close();
                        $.ajaxq('frame', {
                            url: proxyPath + modulePath + 'setWorksheetDelete',
                            type: 'POST',
                            dataType: 'json',
                            data: { WORKSHEET_ID: $d.sheet.worksheetId },
                            success: function (result) {
                                if (result && result['resCode'] === 0) {
                                    $.fn.ntyi({ type: 'information', layout: 'topRight', text: result['resMsg'] });
                                    $d.sheet = null; $d.dirty = false;
                                    $t.lastSet('');
                                    $t.showBlank(true);
                                    $t.loadList();
                                } else {
                                    $.fn.ntyi({ type: 'error', layout: 'topRight', text: (result && result['resMsg']) || 'Silinemedi.' });
                                }
                            }
                        });
                    }
                },
                { addClass: 'btn btn-danger', text: 'Vazgeç', onClick: function ($n) { $n.close(); } }
            ]
        });
    },

    /* ---------- Geçmiş ---------- */

    openHistory: function () {
        const $t = $.DLNFrame;
        const $d = $t.data;
        if (!$d.sheet || !$d.sheet.worksheetId) { return; }
        $('.js-rev-body').html('<tr><td colspan="3" class="pl-3 ws-sub">Yükleniyor…</td></tr>');
        $('#modalHistory').modal('show');
        $.ajaxq('frame', {
            url: proxyPath + modulePath + 'getRevList',
            type: 'POST',
            dataType: 'json',
            data: { WORKSHEET_ID: $d.sheet.worksheetId },
            success: function (result) {
                const rows = result && result['resCode'] === 0 ? (result['records'] || result['dtResponse'] || []) : [];
                $('.js-rev-body').html(rows.length ? rows.map(function (r) {
                    return '<tr class="ws-rev" data-id="' + r.revId + '"><td class="pl-3">' + $t.esc(r.savedAt) + '</td><td>' + $t.esc(r.savedBy || '') + '</td><td>' + r.versionNo + '</td></tr>';
                }).join('') : '<tr><td colspan="3" class="pl-3 ws-sub">Önceki kayıt yok (sayfa henüz bir kez kaydedilmiş).</td></tr>');
            }
        });
    },

    previewRev: function (revId) {
        const $t = $.DLNFrame;
        const $d = $t.data;
        $t.confirmLeave(function () {
            $.ajaxq('frame', {
                url: proxyPath + modulePath + 'getRev',
                type: 'POST',
                dataType: 'json',
                data: { WORKSHEET_ID: $d.sheet.worksheetId, REV_ID: revId },
                success: function (result) {
                    if (!(result && result['resCode'] === 0)) { $.fn.ntyi({ type: 'error', layout: 'topRight', text: (result && result['resMsg']) || 'Açılamadı.' }); return; }
                    const r = result['records'] || result['dtResponse'];
                    $('#modalHistory').modal('hide');
                    const keep = { worksheetId: $d.sheet.worksheetId, versionNo: $d.sheet.versionNo, title: r.title, note: $('#NOTE').val(), studyId: Number($('#STUDY_ID').val()) || null,
                                   savedAt: $d.sheet.savedAt, savedBy: $d.sheet.savedBy };
                    $t.loadContent(keep, r.content);
                    $d.preview = r;
                    $('.js-preview-text').text(r.savedAt + ' tarihli önceki hal gösteriliyor (salt okunur).');
                    $('.js-preview-bar').prop('hidden', false);
                    $t.setEditable(false);
                    $('#btnHistory').prop('disabled', false);
                    $t.resize();
                }
            });
        });
    },

    // Önceki hal güncel sayfanın yerine kaydedilir (güncel hal de geçmişe düşer; kayıp olmaz)
    restorePreview: function () {
        const $t = $.DLNFrame;
        const $d = $t.data;
        if (!$d.preview) { return; }
        $d.preview = null;
        $('.js-preview-bar').prop('hidden', true);
        $t.setEditable(true);
        $t.setDirty(true);
        $t.save(false);
    },

    /* ---------- Sistemden ekle ---------- */

    openSys: function () {
        const $t = $.DLNFrame;
        const s = $t.data.hot.getSelected();
        if (!s) { $t.data.hot.selectCell(0, 0); }
        const sel = $t.data.hot.getSelected();
        $('.js-sys-addr').text(window.SheetFormula.colName(sel[1]) + (sel[0] + 1));
        $('#SYS_TEST, #SYS_MAT').val(null).trigger('change');
        $('#modalSys').modal('show');
    },

    insertSys: function () {
        const $t = $.DLNFrame;
        const $d = $t.data;
        const F = window.SheetFormula;
        const sel = $d.hot.getSelected();
        const r0 = Math.min(sel[0], sel[2]), c0 = Math.min(sel[1], sel[3]);
        const tab = $('#modalSys .nav-link.active').attr('href');
        const q = function (s) { return '"' + String(s).replace(/"/g, '""') + '"'; };
        const changes = [];
        if (tab === '#sysTest') {
            const codes = $('#SYS_TEST').val() || [];
            if (!codes.length) { $.fn.ntyi({ type: 'error', layout: 'topRight', text: 'Test seçin.' }); return; }
            const row = $('input[name="SYS_TEST_MODE"]:checked').val() === 'row';
            codes.forEach(function (code, i) {
                const r = r0 + i;
                if (row) {
                    changes.push([r, c0, code]);
                    changes.push([r, c0 + 1, '=TESTADI(' + F.colName(c0) + (r + 1) + ')']);
                    changes.push([r, c0 + 2, '=MLYT(' + F.colName(c0) + (r + 1) + ')']);
                } else {
                    changes.push([r, c0, '=MLYT(' + q(code) + ')']);
                }
            });
        } else if (tab === '#sysMat') {
            const names = $('#SYS_MAT').val() || [];
            if (!names.length) { $.fn.ntyi({ type: 'error', layout: 'topRight', text: 'Malzeme seçin.' }); return; }
            const row = $('input[name="SYS_MAT_MODE"]:checked').val() === 'row';
            names.forEach(function (name, i) {
                const r = r0 + i;
                if (row) {
                    changes.push([r, c0, name]);
                    changes.push([r, c0 + 1, '=MALZEME(' + F.colName(c0) + (r + 1) + ')']);
                } else {
                    changes.push([r, c0, '=MALZEME(' + q(name) + ')']);
                }
            });
        } else {
            changes.push([r0, c0, '=KUR(' + q($('#SYS_RATE').val()) + ')']);
        }
        // Gerekirse satır / sütun eklenir
        const needR = Math.max.apply(null, changes.map(function (x) { return x[0]; })) + 1;
        const needC = Math.max.apply(null, changes.map(function (x) { return x[1]; })) + 1;
        if (needR > $d.hot.countRows()) { $d.hot.alter('insert_row', $d.hot.countRows(), needR - $d.hot.countRows()); }
        if (needC > $d.hot.countCols()) { $d.hot.alter('insert_col', $d.hot.countCols(), needC - $d.hot.countCols()); }
        $d.hot.setDataAtCell(changes, 'sys');
        // Maliyet hücreleri TL biçiminde
        changes.forEach(function (x) {
            if (/^=(MLYT|MALZEME)\(/.test(x[2])) {
                const k = x[0] + ',' + x[1];
                $d.meta[k] = $.extend({}, $d.meta[k] || {}, { nf: $d.meta[k] && $d.meta[k].nf ? $d.meta[k].nf : 'n2' });
            }
        });
        $('#modalSys').modal('hide');
        $t.recalc();
    },

    /* ---------- Excel ---------- */

    // Hesaplanmış değerler ve biçimlerle .xlsx (sunucu yazar); formüller değil sonuçlar gider
    exportExcel: function () {
        const $t = $.DLNFrame;
        const $d = $t.data;
        const F = window.SheetFormula;
        if (!$d.sheet) { return; }
        if ($d.form) {
            const x = $d.form.excel($.trim($('#TITLE').val()) || 'Çalışma sayfası');
            $t.sendExcel(x.cells, x.merges, x.widths);
            return;
        }
        const content = JSON.parse($t.contentJson());
        const cells = content.data.map(function (row, r) {
            return row.map(function (raw, c) {
                const m = $d.meta[r + ',' + c] || null;
                let v = null;
                if (typeof raw === 'string' && raw.charAt(0) === '=') {
                    const x = $d.engine.value(r, c);
                    v = F.isError(x) ? x.code : typeof x === 'boolean' ? (x ? 'DOĞRU' : 'YANLIŞ') : x;
                } else if (raw !== null && raw !== undefined && raw !== '') {
                    const n = m && m.nf === 'txt' ? null : F.parseNumber(raw);
                    v = n !== null ? n : String(raw);
                }
                return m ? { v: v, m: m } : { v: v };
            });
        });
        $t.sendExcel(cells, content.merges, content.colWidths);
    },

    sendExcel: function (cells, merges, widths) {
        const $btn = $('#btnExcel');
        $.ajaxq('frame', {
            url: proxyPath + modulePath + 'getExcel',
            type: 'POST',
            dataType: 'json',
            data: { TITLE: $.trim($('#TITLE').val()) || 'Çalışma sayfası', CELLS: JSON.stringify(cells),
                    MERGES: JSON.stringify(merges || []), WIDTHS: JSON.stringify(widths || []) },
            beforeSend: function () { $btn.prop('disabled', true).find('i').attr('class', 'fas fa-circle-notch fa-spin'); },
            success: function (result) {
                if (result && result['resCode'] === 0 && result['resObject'] && result['resObject']['url']) {
                    window.location.href = result['resObject']['url'];
                } else {
                    $.fn.ntyi({ type: 'error', layout: 'topRight', text: (result && result['resMsg']) || 'Excel hazırlanamadı.' });
                }
            },
            error: function () { $.fn.ntyi({ type: 'error', layout: 'topRight', text: 'Sunucuya ulaşılamadı.' }); },
            complete: function () { $btn.prop('disabled', false).find('i').attr('class', 'fas fa-file-excel'); }
        });
    },

    /* ---------- Yardımcılar ---------- */

    esc: function (s) {
        return String(s === null || s === undefined ? '' : s).replace(/[&<>"']/g, function (ch) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[ch];
        });
    },
    storeGet: function () { try { return localStorage.getItem($.DLNFrame.opt.storeKey); } catch (e) { return null; } },
    storeSet: function (v) { try { localStorage.setItem($.DLNFrame.opt.storeKey, String(v)); } catch (e) { /* gizli pencere */ } },
    lastGet: function () { try { return localStorage.getItem('mlyt.worksheet.last'); } catch (e) { return null; } },
    lastSet: function (v) { try { localStorage.setItem('mlyt.worksheet.last', String(v)); } catch (e) { /* gizli pencere */ } }
};
