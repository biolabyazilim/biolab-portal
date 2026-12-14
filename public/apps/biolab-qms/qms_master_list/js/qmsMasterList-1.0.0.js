/**
 * Biolab QMS — Doküman ana listesi (kontrollü doküman listesi; SoftExpert "Belge" ekranı düzeninde)
 *
 * - Solda daraltılabilir "Arama filtreleri": serbest arama, kayıtlı aramalar (kullanıcıya özel; kaydet, uygula, varsayılan
 *   yap, sil), klasör ağacı ("Alt seviyeler dahil"), Tür (doküman tipleri) ve gelişmiş filtreler (durum, sahip departman,
 *   sonraki gözden geçirme tarih aralığı, gizlilik, yalnızca favorilerim, iptal edilenler). Süzgeç ve sayfalama sunucuda
 *   (getDocs); varsayılan kayıtlı arama ekran açılınca uygulanır.
 * - Sağda araç çubuğu (Görüntüle, Yazdır, Excel, Görünüm: Detaylı / Özet) ve liste: seçim kutusu, F (favori yıldızı),
 *   SD (durum ikonu), EF (dosya), Kategori, ID / Kod, Başlık, Tür, Revizyon, Durum, Tarih (yürürlük), Geçerlilik (sonraki
 *   gözden geçirme; geçmişse kırmızı), Sahip. Özet görünüm yalnızca temel kolonları gösterir. Görüntülenme verisi
 *   tutulmadığından Hit kolonu yoktur.
 * - Doküman seçilince altta "Görüntüle: Önizleme | İş akışı | Dağıtım | İlişkiler":
 *     Önizleme  PDF (mühürlü hali, onay sayfasıyla) ve revizyon geçmişi; her revizyonun imza adımları (imza anındaki ad,
 *               unvan, pozisyon, zaman, kayıt hash'i; reddedilmişse gerekçe). Revizyona tıklanınca o revizyonun PDF'i ve
 *               iş akışı açılır.
 *     İş akışı  seçili revizyonun imza akışı diyagramı (getWorkflow; inline SVG, kütüphane yok): Taslak → İnceleme →
 *               Onay → Yayınlama kulvarları, BAŞLA → Taslak oluştur → İçeriği incele → Onay → Yayınla → Bildirim → Bitiş.
 *               Tamamlanan yeşil, sırası gelen kesik kenarlı mavi, reddedilen kırmızı (taslağa geri ok), bekleyen gri.
 *               Düğüm üzerinde durum, başlangıç, yürütücü ve imza zamanı. Reddedilmiş tur varsa tur seçici.
 *               E-imzasız tipte ya da ıslak imzalı revizyonda yalnızca "Yüklendi → Yayınlandı".
 *     Dağıtım   yürürlükteki revizyonu kimlerin gördüğü (getDistribution): hedef bazında sonuç ve kayıtlar. Kalite
 *               (CAN_EDIT) yayın sonrası hedef ekler, çıkarır ya da yeniden ekler (setDistribution), yayın sonrası kaydı
 *               geri alır (undoDistribution); her işlemde gerekçe sorulur. Denetçi salt okur.
 *     İlişkiler doküman ağacındaki yeri ve atıflar (getLinks; salt okunur). İlişkili dokümana tıklanınca o açılır.
 * Sunucu tarafı: php/qmsMasterList-1.0.0.php · dosyalar: api/qms-file.php
 */
// Proxy klasörüne (public/lib/php/proxy) göre ekran PHP'sinin yolu. proxyPath lib.js'te site kökünden tanımlı.
const modulePath = 'app=../../../apps/biolab-qms/qms_master_list/php/qmsMasterList-1.0.0@';
// Doküman dosyaları (web kökü dışındaki depodan, yetki kontrolüyle)
const fileApi = '../../../api/qms-file.php';
// Tarayıcıda hatırlanan görünüm tercihleri (kolaylık; asıl kayıt kayıtlı aramadadır)
const prefKey = 'qmsMasterList.prefs';

$(document).ready(function () {
    $.DLNFrame.init();
    if(workInFrame){
        $.DLN.LangManager.loadLanguageResource(['general.json','qms_master_list/qmsMasterList-1.0.0.json']);
    }else {
        $.DLN.loginManager.checkLoginTimer($.DLN.loginManager, function () {
            $.DLN.LangManager.loadLanguageResource(['general.json','qms_master_list/qmsMasterList-1.0.0.json']);
        });
    }
});

$.DLNFrame = {
    data:{
        lang:null,
        tree:[],
        categoryId:0,      // 0: bütün klasörler
        docTypes:[],       // Tür süzgeci (getFilterData)
        departments:[],
        userTables:true,   // favori / kayıtlı arama tabloları kurulu mu
        saved:[],          // kayıtlı aramalar (getSavedSearches)
        savedId:null,      // uygulanan kayıtlı arama (süzgeç değişince boşalır)
        filters:{},        // uygulanan süzgeçler (getDocs'a gider)
        page:1,
        pages:1,
        total:0,
        sort:'',
        order:'ASC',
        view:'D',          // D: detaylı, S: özet
        docs:[],           // listedeki sayfa
        selected:{},       // seçim kutuları: doküman no → satır (sayfalar arası korunur)
        detail:null,       // seçili doküman (getDetail)
        revisionId:null,   // önizlemedeki / iş akışındaki revizyon
        pdfDirty:false,    // önizleme sekmesi kapalıyken seçim değişti: sekme açılınca çizilir
        workflow:null,     // getWorkflow
        wfRound:null,      // diyagramdaki imza turu
        links:null,        // getLinks
        dist:null,         // seçili dokümanın dağıtımı (getDistribution: REVISION, TARGETS, ROWS, CAN_EDIT, OWNER_NAME)
        distSubjects:null, // dağıtım hedefleri {DEPARTMENT, POSITION, LOCATION, USER} (getDistSubjects)
        renderToken:0,
        silent:false       // süzgeç alanları kodla doldurulurken arama tetiklenmez
    },
    opt:{
        workerSrc:'../../../lib/plugins/pdfjs-2.6.347/pdf.worker.js'
    },

    init: function () {
        const $t = $.DLNFrame;
        if (window.pdfjsLib) {
            pdfjsLib.GlobalWorkerOptions.workerSrc = $t.opt.workerSrc;
        }
        const pref = $t.readPrefs();
        $t.data.view = pref.view === 'S' ? 'S' : 'D';
        if (pref.rows) { $('#ROWS').val(String(pref.rows)); }
        $('#layout').toggleClass('is-collapsed', pref.collapsed === true);
        $t.setEvent();
    },

    setEvent: function () {
        const $t = $.DLNFrame;
        const $d = $t.data;

        const body = $('body');
        body.off('.lang');
        body.off('langLoaded.lang');
        body.on('langLoaded.lang', function () {
            $d.lang = getLangDatas();

            $.DLN.LangManager.setLanguageTemplate($(document));
            $.DLN.plugin.init();
            $t.renderViewMode();
            $t.start();
        });

        // Sol panel
        $('#btnSide').click(function () {
            $('#layout').toggleClass('is-collapsed');
            $t.writePrefs();
        });
        $('#filterForm').on('submit', function (e) { e.preventDefault(); $t.search(); });
        $('#filterForm').on('change', 'input:not(#Q), select', function () {
            if (!$d.silent) { $t.search(); }
        });
        $('#tree').on('click', 'li', function () {
            $d.categoryId = parseInt($(this).data('id'), 10) || 0;
            $t.renderTree();
            $t.search();
        });
        $('#btnTypesClear').click(function () {
            $('#typeList input').prop('checked', false);
            $t.search();
        });
        $('#btnClear').click(function () { $t.applyFilters({}); $t.search(); });
        $('#savedList').on('click', '[data-saved]', $t.clickSaved);
        $('#btnSaveSearch').click($t.openSaveSearch);
        $('#btnSaveSearchOk').click($t.saveSearch);
        $('#SEARCH_NAME').on('keydown', function (e) { if (e.which === 13) { e.preventDefault(); $t.saveSearch(); } });

        // Araç çubuğu, liste ve sayfalama
        $('#viewMode').on('click', '.btn', function () {
            $d.view = $(this).data('view') === 'S' ? 'S' : 'D';
            $t.renderViewMode();
            $t.renderDocs();
            $t.writePrefs();
        });
        $('#btnOpen').click($t.clickOpen);
        $('#btnPrint').click(function () { window.print(); });
        $('#btnExcel').click($t.clickExcel);
        $('#docHead').on('click', 'th[data-sort]', function () {
            const s = $(this).data('sort');
            $d.order = $d.sort === s && $d.order === 'ASC' ? 'DESC' : 'ASC';
            $d.sort = s;
            $t.loadDocs();
        });
        $('#docHead').on('change', '#chkAll', function () {
            const on = $(this).is(':checked');
            $d.docs.forEach(function (d) {
                if (on) { $d.selected[d.documentId] = d; } else { delete $d.selected[d.documentId]; }
            });
            $t.renderDocs();
        });
        $('#docRows').on('change', 'input[data-chk]', function () {
            const id = $(this).data('chk');
            const d = $d.docs.filter(function (x) { return String(x.documentId) === String(id); })[0];
            if ($(this).is(':checked') && d) { $d.selected[id] = d; } else { delete $d.selected[id]; }
            $t.renderDocs();
        });
        $('#docRows').on('click', '[data-fav]', function (e) {
            e.stopPropagation();
            $t.toggleFavorite(parseInt($(this).data('fav'), 10));
        });
        $('#docRows').on('click', 'tr[data-doc]', function (e) {
            if ($(e.target).closest('input, a, label, [data-fav]').length) { return; }
            $t.loadDetail(parseInt($(this).data('doc'), 10));
        });
        $('#selInfo').on('click', 'a', function () { $d.selected = {}; $t.renderDocs(); });
        $('#pager').on('click', '[data-page]', function () {
            const to = { first: 1, prev: $d.page - 1, next: $d.page + 1, last: $d.pages }[$(this).data('page')];
            if (to >= 1 && to <= $d.pages && to !== $d.page) {
                $d.page = to;
                $t.loadDocs();
            }
        });
        $('#ROWS').on('change', function () {
            $d.page = 1;
            $t.writePrefs();
            $t.loadDocs();
        });

        // Seçili doküman
        $('#detailHead').on('click', '[data-fav]', function () { $t.toggleFavorite(parseInt($(this).data('fav'), 10)); });
        $('#revisions').on('click', '.qm-rev', function (e) {
            if ($(e.target).closest('a').length) { return; }
            $d.revisionId = parseInt($(this).data('rev'), 10);
            $t.renderRevisions();
            $t.loadPdf();
            $t.loadWorkflow();
        });
        $('#viewTabs a[href="#tabPreview"]').on('shown.bs.tab', function () {
            if ($d.pdfDirty) { $t.loadPdf(); }
        });
        $('#wfRound').on('change', function () {
            $d.wfRound = parseInt($(this).val(), 10);
            $t.renderWorkflow();
        });
        $('#wfBox').on('mouseenter mousemove', '[data-node]', $t.showTip);
        $('#wfBox').on('mouseleave', '[data-node]', function () { $('#wfTip').prop('hidden', true); });
        $('#linksBox').on('click', '[data-open-doc]', function () { $t.loadDetail(parseInt($(this).data('open-doc'), 10)); });

        // Dağıtım
        $('#DIST_SUBJECT_TYPE').on('change', function () { $t.fillDistSubjects(); });
        $('#DIST_SHOW_PASSIVE').on('change', function () { $t.renderDistribution(); });
        $('#btnDistAdd').click($t.clickDistAdd);
        $('#distBody').on('click', '[data-dist-act]', $t.clickDistAction);
    },

    // Açılış: süzgeç listeleri → klasörler → kayıtlı aramalar (varsayılan uygulanır) → liste
    start: function () {
        const $t = $.DLNFrame;
        const $d = $t.data;
        $t.request('getFilterData', {}, function (result) {
            const o = result['resObject'] || {};
            $d.docTypes = o.DOC_TYPES || [];
            $d.departments = o.DEPARTMENTS || [];
            $d.userTables = o.USER_TABLES !== false;
            $t.renderFilterLists();
            $t.loadTree();
            $t.loadSavedSearches(true);
        });
        $t.loadDistSubjects();
    },

    /* ---------------- Tercihler ---------------- */

    readPrefs: function () {
        try {
            return JSON.parse(window.localStorage.getItem(prefKey) || '{}') || {};
        } catch (e) {
            return {};
        }
    },

    writePrefs: function () {
        try {
            window.localStorage.setItem(prefKey, JSON.stringify({
                view: $.DLNFrame.data.view,
                rows: parseInt($('#ROWS').val(), 10),
                collapsed: $('#layout').hasClass('is-collapsed')
            }));
        } catch (e) { /* tarayıcı saklamaya izin vermiyor: tercih hatırlanmaz */ }
    },

    /* ---------------- Süzgeçler ---------------- */

    // Tür listesi (pasif tipler de: eski dokümanları bulmak için) ve sahip departman seçicisi
    renderFilterLists: function () {
        const $t = $.DLNFrame;
        const $d = $t.data;
        const $types = $('#typeList').empty();
        $d.docTypes.forEach(function (x) {
            const id = 'TYPE_' + x.id;
            $types.append($('<div class="custom-control custom-checkbox">').append(
                $('<input type="checkbox" class="custom-control-input">').attr({ id: id, value: x.id }),
                $('<label class="custom-control-label">').attr('for', id).text(x.name + (x.activeFl === 'N' ? ' (' + $d.lang['PASSIVE'] + ')' : ''))));
        });
        const $sel = $('#OWNER_DEPT_ID');
        if ($sel.data('select2')) { $sel.select2('destroy'); }
        // base düzeni: boş seçenek metinsiz, "Hepsi" placeholder olarak görünür, X ile temizlenir
        $sel.empty().append(new Option('', '', true, true));
        $d.departments.forEach(function (x) {
            $sel.append(new Option(x.name + (x.activeFl === 'N' ? ' (' + $d.lang['PASSIVE'] + ')' : ''), x.id, false, false));
        });
        $sel.select2({ width: '100%', allowClear: true, placeholder: $d.lang['FILTER_ALL'], minimumResultsForSearch: 0 });
        $('#btnSaveSearch').prop('hidden', !$d.userTables);
        $('#FAVORITES').prop('disabled', !$d.userTables);
    },

    // Ekrandaki süzgeçler (kayıtlı aramaya da bu nesne yazılır)
    collectFilters: function () {
        const $d = $.DLNFrame.data;
        return {
            Q: $.trim($('#Q').val()),
            CATEGORY_ID: $d.categoryId || '',
            INCLUDE_SUB: $('#INCLUDE_SUB').is(':checked') ? 'Y' : 'N',
            DOC_TYPE_IDS: $('#typeList input:checked').map(function () { return this.value; }).get().join(','),
            STATUS: $('#STATUS').val() || '',
            OWNER_DEPT_ID: $('#OWNER_DEPT_ID').val() || '',
            REVIEW_FROM: $('#REVIEW_FROM').val() || '',
            REVIEW_TO: $('#REVIEW_TO').val() || '',
            CONFIDENTIALITY: $('#CONFIDENTIALITY').val() || '',
            SHOW_CANCELLED: $('#SHOW_CANCELLED').is(':checked') ? 'Y' : 'N',
            NC_FILTER: $('#NC_FILTER').val() || '',
            FAVORITES: $('#FAVORITES').is(':checked') ? 'Y' : 'N'
        };
    },

    // Süzgeç alanlarını doldurur (kayıtlı arama ya da Temizle); arama tetiklenmez
    applyFilters: function (f) {
        const $t = $.DLNFrame;
        const $d = $t.data;
        $d.silent = true;
        $('#Q').val(f.Q || '');
        $d.categoryId = parseInt(f.CATEGORY_ID, 10) || 0;
        $('#INCLUDE_SUB').prop('checked', f.INCLUDE_SUB !== 'N');
        const types = String(f.DOC_TYPE_IDS || '').split(',');
        $('#typeList input').each(function () { $(this).prop('checked', types.indexOf(this.value) >= 0); });
        $('#STATUS').val(f.STATUS || '').trigger('change.select2');
        $('#OWNER_DEPT_ID').val(f.OWNER_DEPT_ID || '').trigger('change');
        $('#REVIEW_FROM').val(f.REVIEW_FROM || '');
        $('#REVIEW_TO').val(f.REVIEW_TO || '');
        $('#CONFIDENTIALITY').val(f.CONFIDENTIALITY || '').trigger('change.select2');
        $('#SHOW_CANCELLED').prop('checked', f.SHOW_CANCELLED === 'Y');
        $('#NC_FILTER').val(f.NC_FILTER || '').trigger('change.select2');
        $('#FAVORITES').prop('checked', f.FAVORITES === 'Y');
        if (f.VIEW === 'D' || f.VIEW === 'S') {
            $d.view = f.VIEW;
            $t.renderViewMode();
        }
        if (f.ROWS && $('#ROWS option[value="' + parseInt(f.ROWS, 10) + '"]').length) {
            $('#ROWS').val(String(parseInt(f.ROWS, 10))).trigger('change.select2');
        }
        $d.silent = false;
        $t.renderTree();
    },

    // Süzgeçler uygulanır, ilk sayfadan listelenir; elle değişiklikte uygulanan kayıtlı arama işareti kalkar
    search: function (keepSaved) {
        const $t = $.DLNFrame;
        const $d = $t.data;
        $d.filters = $t.collectFilters();
        $d.page = 1;
        if (keepSaved !== true) {
            $d.savedId = null;
            $t.renderSaved();
        }
        $t.loadTree();
        $t.loadDocs();
    },

    /* ---------------- Klasörler ---------------- */

    loadTree: function () {
        const $t = $.DLNFrame;
        $t.request('getTree', { SHOW_CANCELLED: $t.data.filters.SHOW_CANCELLED || 'N' }, function (result) {
            $t.data.tree = result['records'] || [];
            $t.renderTree();
        });
    },

    // Ağaç derinliği sınırsız; "Alt seviyeler dahil" işaretliyse sayı alt klasörlerin toplamıdır
    renderTree: function () {
        const $t = $.DLNFrame;
        const $d = $t.data;
        const L = $d.lang;
        const $ul = $('#tree').empty();
        if (!L) { return; }
        const sub = $('#INCLUDE_SUB').is(':checked');
        const kids = {};
        $d.tree.forEach(function (c) { (kids[c.parentId || 0] = kids[c.parentId || 0] || []).push(c); });
        const total = function (c, seen) {
            if (seen[c.id]) { return 0; }
            seen[c.id] = true;
            return (kids[c.id] || []).reduce(function (n, k) { return n + total(k, seen); }, parseInt(c.docCount, 10) || 0);
        };
        const all = $d.tree.reduce(function (n, c) { return n + (parseInt(c.docCount, 10) || 0); }, 0);
        $ul.append($('<li>').attr('data-id', 0).toggleClass('is-current', $d.categoryId === 0)
            .append($('<span>').append($('<i class="fas fa-layer-group mr-1">'), document.createTextNode(L['TREE_ALL'])), $('<span class="count">').text(all)));
        const walk = function (parentId, depth, seen) {
            (kids[parentId] || []).forEach(function (c) {
                if (seen[c.id]) { return; }
                seen[c.id] = true;
                const n = sub ? total(c, {}) : parseInt(c.docCount, 10) || 0;
                $ul.append($('<li>').attr('data-id', c.id).css('padding-left', (6 + depth * 14) + 'px')
                    .toggleClass('is-current', $d.categoryId === parseInt(c.id, 10))
                    .append($('<span>').append($('<i class="fas mr-1">').addClass(kids[c.id] ? 'fa-folder-open' : 'fa-folder'), document.createTextNode(c.name)),
                        $('<span class="count">').text(n)));
                walk(c.id, depth + 1, seen);
            });
        };
        walk(0, 0, {});
    },

    /* ---------------- Kayıtlı aramalar ---------------- */

    loadSavedSearches: function (applyDefault) {
        const $t = $.DLNFrame;
        const $d = $t.data;
        $t.request('getSavedSearches', {}, function (result) {
            $d.saved = result['resObject'] || [];
            const def = applyDefault ? $d.saved.filter(function (s) { return s.isDefault; })[0] : null;
            if (def) {
                $t.applyFilters(def.filters || {});
                $d.savedId = def.id;
            }
            $t.renderSaved();
            if (applyDefault) { $t.search(true); }
        });
    },

    renderSaved: function () {
        const $t = $.DLNFrame;
        const $d = $t.data;
        const L = $d.lang;
        const $ul = $('#savedList').empty();
        if (!L) { return; }
        if (!$d.userTables) {
            $ul.append($('<li class="text-muted">').text(L['ERR_USER_TABLES']));
            return;
        }
        if (!$d.saved.length) {
            $ul.append($('<li class="text-muted">').text(L['SAVED_EMPTY']));
        }
        $d.saved.forEach(function (s) {
            $ul.append($('<li>').toggleClass('is-current', $d.savedId === s.id).append(
                $('<i class="fas fa-search text-muted">'),
                $('<span class="name">').attr({ 'data-saved': 'apply', 'data-id': s.id, title: s.name }).text(s.name),
                $('<button type="button" class="btn btn-sm btn-link">').toggleClass('is-default', !!s.isDefault)
                    .attr({ 'data-saved': 'default', 'data-id': s.id, title: L[s.isDefault ? 'SAVED_DEFAULT_TIP' : 'SAVED_MAKE_DEFAULT'] })
                    .append($('<i class="fa-star">').addClass(s.isDefault ? 'fas' : 'far')),
                $('<button type="button" class="btn btn-sm btn-link">').attr({ 'data-saved': 'delete', 'data-id': s.id, title: L['SAVED_DELETE'] })
                    .append($('<i class="fas fa-trash-alt">'))));
        });
        $('#savedNames').empty().append($d.saved.map(function (s) { return $('<option>').attr('value', s.name); }));
    },

    clickSaved: function () {
        const $t = $.DLNFrame;
        const $d = $t.data;
        const L = $d.lang;
        const id = parseInt($(this).data('id'), 10);
        const s = $d.saved.filter(function (x) { return x.id === id; })[0];
        if (!s) { return; }
        const act = $(this).data('saved');
        if (act === 'apply') {
            $t.applyFilters(s.filters || {});
            $d.savedId = s.id;
            $t.renderSaved();
            $t.search(true);
        } else if (act === 'default') {
            // Varsayılan aç / kapat: aynı süzgeçlerle yeniden kaydedilir
            $t.request('setSavedSearch', { NAME: s.name, FILTERS: JSON.stringify(s.filters || {}), DEFAULT_FL: s.isDefault ? 'N' : 'Y' }, function (result) {
                $.fn.ntyi({ type: 'success', layout: 'topRight', text: $t.esc(result['resMsg']) });
                $t.loadSavedSearches(false);
            });
        } else if (act === 'delete') {
            $.fn.nty({
                type: 'information',
                text: $t.esc(L['SAVED_DELETE_CONFIRM'].replace('%s', s.name)),
                buttons: [
                    {
                        text: L['BTN_YES_TEXT'],
                        onClick: function ($noty) {
                            $noty.close();
                            $t.request('deleteSavedSearch', { SAVED_SEARCH_ID: s.id }, function (result) {
                                $.fn.ntyi({ type: 'success', layout: 'topRight', text: $t.esc(result['resMsg']) });
                                if ($d.savedId === s.id) { $d.savedId = null; }
                                $t.loadSavedSearches(false);
                            });
                        }
                    },
                    {
                        text: L['BTN_NO_TEXT']
                    }
                ]
            });
        }
    },

    openSaveSearch: function () {
        const $d = $.DLNFrame.data;
        const cur = $d.saved.filter(function (s) { return s.id === $d.savedId; })[0];
        $('#SEARCH_NAME').val(cur ? cur.name : '');
        $('#SEARCH_DEFAULT').prop('checked', cur ? !!cur.isDefault : false);
        $('#modalSaveSearch').modal('show');
        setTimeout(function () { $('#SEARCH_NAME').trigger('focus'); }, 300);
    },

    // Ekrandaki süzgeçler + görünüm ve sayfa boyu kaydedilir; aynı adlı arama varsa üzerine yazılır
    saveSearch: function () {
        const $t = $.DLNFrame;
        const $d = $t.data;
        const name = $.trim($('#SEARCH_NAME').val());
        if (!name) {
            $.fn.ntyi({ type: 'warning', layout: 'topRight', text: $t.esc($d.lang['ERR_SEARCH_NAME'].replace('%d', 100)) });
            return;
        }
        const filters = $.extend($t.collectFilters(), { VIEW: $d.view, ROWS: $('#ROWS').val() });
        $t.request('setSavedSearch', { NAME: name, FILTERS: JSON.stringify(filters), DEFAULT_FL: $('#SEARCH_DEFAULT').is(':checked') ? 'Y' : 'N' }, function (result) {
            $('#modalSaveSearch').modal('hide');
            $.fn.ntyi({ type: 'success', layout: 'topRight', text: $t.esc(result['resMsg']) });
            $d.savedId = result['resObject'] ? result['resObject'].id : null;
            $t.loadSavedSearches(false);
        });
    },

    /* ---------------- Dokümanlar ---------------- */

    loadDocs: function () {
        const $t = $.DLNFrame;
        const $d = $t.data;
        $t.request('getDocs', $.extend({}, $d.filters, { PAGE: $d.page, ROWS: $('#ROWS').val(), SORT: $d.sort, ORDER: $d.order }), function (result) {
            const o = result['resObject'] || {};
            $d.docs = o.ROWS || [];
            $d.total = parseInt(o.TOTAL, 10) || 0;
            $d.page = parseInt(o.PAGE, 10) || 1;
            $d.pages = parseInt(o.PAGES, 10) || 1;
            $t.renderDocs();
        });
    },

    renderViewMode: function () {
        const $d = $.DLNFrame.data;
        $('#viewMode .btn').each(function () { $(this).toggleClass('active', $(this).data('view') === $d.view); });
    },

    // Kolonlar: [anahtar, dil anahtarı, sıralama, ipucu, yalnızca detaylıda]
    columns: function () {
        const all = [
            ['chk', null, null, null, false],
            ['fav', 'COL_FAV', null, 'COL_FAV_TIP', false],
            ['sd', 'COL_SD', null, 'COL_SD_TIP', false],
            ['ef', 'COL_EF', null, 'COL_EF_TIP', false],
            ['category', 'COL_CATEGORY', 'category', null, true],
            ['code', 'COL_CODE', 'code', null, false],
            ['title', 'COL_TITLE', 'title', null, false],
            ['type', 'COL_TYPE', null, null, true],
            ['rev', 'COL_REV', 'rev', null, false],
            ['status', 'COL_STATUS', null, null, true],
            ['nc', 'COL_NC', null, 'COL_NC_TIP', true],
            ['date', 'COL_DATE', 'effective', 'COL_DATE_TIP', true],
            ['validity', 'COL_VALIDITY', 'review', 'COL_VALIDITY_TIP', false],
            ['owner', 'COL_OWNER', null, null, true]
        ];
        const detailed = $.DLNFrame.data.view === 'D';
        return all.filter(function (c) { return detailed || !c[4]; });
    },

    renderHead: function () {
        const $t = $.DLNFrame;
        const $d = $t.data;
        const L = $d.lang;
        const allChecked = $d.docs.length > 0 && $d.docs.every(function (x) { return !!$d.selected[x.documentId]; });
        const $tr = $('<tr>');
        $t.columns().forEach(function (c) {
            const $th = $('<th>');
            if (c[0] === 'chk') {
                $th.addClass('ic ic-chk').append($('<input type="checkbox" id="chkAll">').prop('checked', allChecked).attr('title', L['SEL_ALL']));
            } else {
                $th.text(L[c[1]]);
                if (['fav', 'sd', 'ef'].indexOf(c[0]) >= 0) { $th.addClass('ic'); }
                if (c[3]) { $th.attr('title', L[c[3]]); }
                if (c[2]) {
                    $th.attr('data-sort', c[2]);
                    if ($d.sort === c[2]) {
                        $th.append(' ', $('<i class="fas">').addClass($d.order === 'DESC' ? 'fa-sort-down' : 'fa-sort-up'));
                    }
                }
            }
            $tr.append($th);
        });
        $('#docHead').empty().append($tr);
    },

    // Durum: iptal / yürürlükte (+ yeni revizyonu imzada) / imzada · sırası gelen adım / reddedildi
    statusHtml: function (d) {
        const $t = $.DLNFrame;
        const L = $t.data.lang;
        const badge = function (cls, text) { return $('<span class="qm-badge">').addClass(cls).text(text); };
        const waiting = d.waitingRole ? ' · ' + L['WAITING_FOR'].replace('%s', L['ROLE_' + d.waitingRole]) : '';
        const out = $('<span>');
        if (d.docStatus === 'CANCELLED') {
            return out.append(badge('qm-badge-err', L['ST_CANCELLED']));
        }
        if (d.currentRevisionId) {
            out.append(badge('qm-badge-ok', L['ST_EFFECTIVE']));
            if (d.pendingStatus) {
                out.append(' ', badge(d.pendingStatus === 'DRAFT' ? 'qm-badge-wait' : 'qm-badge-sign',
                    L['ST_NEW_REV'].replace('%s', $t.pad(d.pendingRevisionNo)) + (d.pendingStatus === 'DRAFT' ? ' · ' + L['ST_DRAFT'] : waiting)));
            }
        } else if (d.pendingStatus === 'DRAFT') {
            out.append(badge('qm-badge-wait', L['ST_DRAFT']));
        } else if (d.pendingStatus) {
            out.append(badge('qm-badge-sign', L['ST_SIGNING'] + waiting));
        }
        if (d.fillableFl === 'Y') {
            out.append(' ', badge('', L['FILLABLE'] + (parseInt(d.recordCount, 10) ? ' · ' + L['RECORDS'].replace('%d', d.recordCount) : '')));
        }
        return out;
    },

    // SD ikonu: iptal (gri yasak), reddedildi (kırmızı), imzada (dönen ok), yürürlükte (yeşil onay); ipucu durum metni
    sdIcon: function (d) {
        const $t = $.DLNFrame;
        let cls = 'fas fa-minus-circle qm-sd-off';
        if (d.docStatus === 'CANCELLED') {
            cls = 'fas fa-ban qm-sd-off';
        } else if (d.pendingStatus === 'DRAFT') {
            cls = 'fas fa-times-circle qm-sd-err';
        } else if (d.pendingStatus === 'SIGNING') {
            cls = 'fas fa-sync-alt qm-sd-sign';
        } else if (d.currentRevisionId) {
            cls = 'fas fa-check-circle qm-sd-ok';
        }
        const text = $t.statusHtml(d).text() + (d.waitingUser ? ' (' + d.waitingUser + ')' : '');
        return $('<i>').addClass(cls).attr('title', text);
    },

    renderDocs: function () {
        const $t = $.DLNFrame;
        const $d = $t.data;
        const L = $d.lang;
        $t.renderHead();
        const cols = $t.columns();
        const $body = $('#docRows').empty();
        $d.docs.forEach(function (d) {
            const rev = d.currentRevisionId ? d.currentRevisionNo : d.pendingRevisionNo;
            const fileRev = d.currentRevisionId || d.pendingRevisionId;
            const checked = !!$d.selected[d.documentId];
            const $tr = $('<tr>').attr('data-doc', d.documentId)
                .toggleClass('is-current', !!$d.detail && String($d.detail.documentId) === String(d.documentId))
                .toggleClass('is-checked', checked);
            cols.forEach(function (c) {
                const $td = $('<td>');
                switch (c[0]) {
                    case 'chk':
                        $td.addClass('ic ic-chk').append($('<input type="checkbox">').attr('data-chk', d.documentId).prop('checked', checked));
                        break;
                    case 'fav':
                        $td.addClass('ic').append($('<i class="fa-star qm-star">').addClass(d.favorite ? 'fas is-on' : 'far')
                            .attr({ 'data-fav': d.documentId, title: L[d.favorite ? 'FAV_REMOVE_TIP' : 'FAV_ADD_TIP'] }).toggle($d.userTables));
                        break;
                    case 'sd':
                        $td.addClass('ic').append($t.sdIcon(d));
                        break;
                    case 'ef':
                        $td.addClass('ic');
                        if (fileRev) {
                            $td.append($('<a target="_blank" rel="noopener" class="qm-ef">').attr({ href: fileApi + '?revision=' + fileRev, title: L['OPEN_PDF'] })
                                .append($('<i class="fas fa-file-pdf">')));
                        }
                        break;
                    case 'category':
                        $td.text(d.categoryName);
                        break;
                    case 'code':
                        $td.addClass('code').text((d.docCode || '—') + (d.variantName ? ' · ' + d.variantName : ''));
                        if (d.confidentiality === 'CONFIDENTIAL') {
                            $td.append(' ', $('<i class="fas fa-lock text-muted">').attr('title', L['CONFIDENTIAL_TIP']));
                        }
                        break;
                    case 'title':
                        $td.text(d.docTitle);
                        // Standart etiketleri: dokümanın bağlı olduğu standartlar (maddeleri üzerine gelince)
                        (d.standards || []).forEach(function (s) {
                            $td.append(' ', $('<span class="qm-std">').attr('title', s.shortName + ': ' + s.clauses.join(', ')).text(s.shortName));
                        });
                        break;
                    case 'type':
                        $td.text(d.docTypeName);
                        break;
                    case 'rev':
                        $td.addClass('nowrap').text($t.pad(rev));
                        break;
                    case 'status':
                        $td.append($t.statusHtml(d));
                        break;
                    case 'nc':
                        $td.addClass('nowrap');
                        if (d.ncTotal > 0) {
                            $td.append($('<span class="qm-nc">').toggleClass('is-bad', d.ncBad > 0).toggleClass('is-open', d.ncBad === 0 && d.ncOpen > 0)
                                .attr('title', L['NC_TIP'].replace('{0}', d.ncTotal).replace('{1}', d.ncOpen).replace('{2}', d.ncBad)).text(d.ncTotal));
                        } else {
                            $td.text('—');
                        }
                        break;
                    case 'date':
                        $td.addClass('nowrap').text(d.effectiveDate || '—');
                        break;
                    case 'validity':
                        $td.addClass('nowrap').toggleClass('overdue', d.reviewOverdue === 'Y').text(d.nextReviewDate || '—');
                        if (d.reviewOverdue === 'Y') { $td.attr('title', L['OVERDUE']); }
                        break;
                    case 'owner':
                        $td.text(d.ownerName);
                        break;
                }
                $tr.append($td);
            });
            $body.append($tr);
        });
        if (!$d.docs.length) {
            $body.append($('<tr>').append($('<td class="text-muted text-center p-3">').attr('colspan', cols.length).text(L['EMPTY'])));
        }
        $('#count').text(L['COUNT'].replace('%d', $d.total));
        $('#pageInfo').text(L['PAGE_INFO'].replace('%d', $d.page).replace('%d', $d.pages));
        $('#pager [data-page="first"], #pager [data-page="prev"]').prop('disabled', $d.page <= 1);
        $('#pager [data-page="next"], #pager [data-page="last"]').prop('disabled', $d.page >= $d.pages);
        const n = Object.keys($d.selected).length;
        $('#selInfo').empty();
        if (n) {
            $('#selInfo').append(document.createTextNode(L['SEL_INFO'].replace('%d', n) + ' · '), $('<a href="javascript:">').text(L['SEL_CLEAR']));
        }
    },

    toggleFavorite: function (documentId) {
        const $t = $.DLNFrame;
        const $d = $t.data;
        $t.request('toggleFavorite', { DOCUMENT_ID: documentId }, function (result) {
            const on = !!(result['resObject'] && result['resObject'].FAVORITE);
            $d.docs.forEach(function (x) { if (String(x.documentId) === String(documentId)) { x.favorite = on; } });
            if ($d.detail && String($d.detail.documentId) === String(documentId)) {
                $d.detail.favorite = on;
                $t.renderDetailHead();
            }
            $.fn.ntyi({ type: 'success', layout: 'topRight', text: $t.esc(result['resMsg']) });
            if ($d.filters.FAVORITES === 'Y') { $t.loadDocs(); } else { $t.renderDocs(); }
        });
    },

    // Görüntüle: seçili dokümanın (yoksa ilk işaretlinin) önizlemedeki revizyonu yeni sekmede
    clickOpen: function () {
        const $t = $.DLNFrame;
        const $d = $t.data;
        let rev = $d.detail ? $d.revisionId : null;
        if (!rev) {
            const first = Object.keys($d.selected).map(function (k) { return $d.selected[k]; })[0];
            rev = first ? (first.currentRevisionId || first.pendingRevisionId) : null;
        }
        if (!rev) {
            $.fn.ntyi({ type: 'warning', layout: 'topRight', text: $t.esc($d.lang['ERR_PICK_DOC']) });
            return;
        }
        window.open(fileApi + '?revision=' + rev, '_blank', 'noopener');
    },

    // Excel: ekrandaki süzgeç ve sıralamayla; işaretli doküman varsa yalnızca onlar. Sunucu xlsx'i base64 döndürür.
    clickExcel: function () {
        const $t = $.DLNFrame;
        const $d = $t.data;
        const L = $d.lang;
        const $btn = $('#btnExcel');
        $.ajaxq('frame', {
            url: proxyPath + modulePath + 'getExcel',
            type: 'POST',
            dataType: 'json',
            data: $.extend({}, $d.filters, { SORT: $d.sort, ORDER: $d.order, IDS: Object.keys($d.selected).join(',') }),
            beforeSend: function () { $btn.prop('disabled', true).find('i').attr('class', 'fas fa-circle-notch fa-spin'); },
            success: function (result) {
                if (!result || result['resCode'] !== 0 || !result['resObject']) {
                    $.fn.ntyi({ type: 'error', layout: 'topRight', text: $t.esc((result && result['resMsg']) || L['EXCEL_ERROR']) });
                    return;
                }
                const o = result['resObject'];
                const bytes = Uint8Array.from(atob(o.base64), function (c) { return c.charCodeAt(0); });
                const url = URL.createObjectURL(new Blob([bytes], { type: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' }));
                const a = document.createElement('a');
                a.href = url;
                a.download = o.fileName;
                document.body.appendChild(a);
                a.click();
                a.remove();
                setTimeout(function () { URL.revokeObjectURL(url); }, 10000);
                const limited = o.total > o.count;
                $.fn.ntyi({ type: limited ? 'warning' : 'information', layout: 'topRight',
                    text: $t.esc(limited ? result['resMsg'] : L['EXCEL_OK'].replace('%d', o.count)) });
            },
            error: function () { $.fn.ntyi({ type: 'error', layout: 'topRight', text: $t.esc(L['EXCEL_ERROR']) }); },
            complete: function () { $btn.prop('disabled', false).find('i').attr('class', 'fas fa-file-excel'); }
        });
    },

    /* ---------------- Ayrıntı ---------------- */

    loadDetail: function (documentId) {
        const $t = $.DLNFrame;
        const $d = $t.data;
        $t.request('getDetail', { DOCUMENT_ID: documentId }, function (result) {
            $d.detail = result['resObject'];
            const row = $d.docs.filter(function (x) { return String(x.documentId) === String(documentId); })[0];
            $d.detail.favorite = row ? !!row.favorite : false;
            const revs = $d.detail.revisions || [];
            const current = revs.filter(function (r) { return String(r.revisionId) === String($d.detail.currentRevisionId); })[0];
            $d.revisionId = current ? parseInt(current.revisionId, 10) : (revs[0] ? parseInt(revs[0].revisionId, 10) : null);
            $t.renderDetail();
            $t.renderDocs();
            $t.loadPdf();
            $t.loadWorkflow();
            $t.loadLinks(documentId);
            $t.loadNcs(documentId);
            $d.dist = null;
            $('#distBody').empty();
            $t.loadDistribution(documentId);
            $('#detailCard')[0].scrollIntoView({ behavior: 'smooth', block: 'start' });
        });
    },

    renderDetail: function () {
        const $t = $.DLNFrame;
        $t.renderDetailHead();
        $('#detailCard').prop('hidden', false);
        $t.renderRevisions();
    },

    renderDetailHead: function () {
        const $t = $.DLNFrame;
        const $d = $t.data;
        const doc = $d.detail;
        const L = $d.lang;
        const $title = $('<div>').append($('<b>').text((doc.docCode || '') + (doc.variantName ? ' · ' + doc.variantName : '')), document.createTextNode(' ' + doc.docTitle));
        if ($d.userTables) {
            $title.prepend($('<i class="fa-star qm-star mr-2" role="button">').addClass(doc.favorite ? 'fas is-on' : 'far')
                .attr({ 'data-fav': doc.documentId, title: L[doc.favorite ? 'FAV_REMOVE_TIP' : 'FAV_ADD_TIP'] }));
        }
        $('#detailHead').empty().append($title,
            $('<div class="meta">').text([L['TYPE'] + ': ' + doc.docTypeName, L['FOLDER'] + ': ' + doc.categoryName, L['OWNER'] + ': ' + doc.ownerName,
                L['FIRST_PUBLISH'] + ': ' + (doc.firstPublishDate || '—'), L['F_CONFIDENTIALITY'] + ': ' + (L['CONF_' + doc.confidentiality] || doc.confidentiality)].join(' · ')
                + (doc.fillableFl === 'Y' ? ' · ' + L['FILLABLE'] + ' · ' + L['RECORDS'].replace('%d', doc.recordCount) : '')));
    },

    // Revizyon kartları; her kartta imza adımları (son tur önce), dosya bağlantıları ve özetler
    renderRevisions: function () {
        const $t = $.DLNFrame;
        const $d = $t.data;
        const L = $d.lang;
        const $box = $('#revisions').empty();
        ($d.detail.revisions || []).forEach(function (r) {
            const cls = { EFFECTIVE: 'qm-badge-ok', SIGNING: 'qm-badge-sign', DRAFT: 'qm-badge-wait', CANCELLED: 'qm-badge-err' }[r.revStatus] || '';
            const $card = $('<div class="qm-rev">').attr('data-rev', r.revisionId).toggleClass('is-current', parseInt(r.revisionId, 10) === $d.revisionId);
            $card.append($('<div class="title">').append(document.createTextNode('Rev ' + $t.pad(r.revisionNo) + ' '),
                $('<span class="qm-badge">').addClass(cls).text(L['ST_' + r.revStatus] || r.revStatus)));
            $card.append($('<div class="meta">').text(L['UPLOADED'].replace('%s', r.uploadedAt).replace('%s', r.uploadedBy)));
            $card.append($('<div>').text(L['CHANGE_REASON'] + ': ' + r.changeReason));
            const dates = [];
            if (r.effectiveDate) { dates.push(L['COL_EFFECTIVE'] + ': ' + r.effectiveDate); }
            if (r.nextReviewDate && r.revStatus === 'EFFECTIVE') { dates.push(L['REVIEW_ON'].replace('%s', r.nextReviewDate)); }
            if (r.obsoleteDate) { dates.push(L['OBSOLETE_ON'].replace('%s', r.obsoleteDate)); }
            if (r.legacyFl === 'Y') { dates.push(L['LEGACY']); }
            if (dates.length) { $card.append($('<div class="meta">').text(dates.join(' · '))); }

            // İmza adımları: tur tur (reddedilip yeniden gönderilen revizyonda eski tur da görünür)
            let round = null;
            const $steps = $('<ul class="qm-steps">');
            (r.steps || []).forEach(function (s) {
                if (parseInt(r.signRound, 10) > 1 && s.signRound !== round) {
                    round = s.signRound;
                    $steps.append($('<li class="meta">').text(L['ROUND'].replace('%d', s.signRound)));
                }
                const $li = $('<li>').append($('<span class="role">').text(L['ROLE_' + s.signRole]));
                if (s.stepStatus === 'SIGNED') {
                    $li.append(document.createTextNode(((s.signerTitle ? s.signerTitle + ' ' : '') + s.signerName) + ' · ' + s.signerPosition),
                        $('<div class="meta">').text(L['STEP_SIGNED'] + ' ' + s.signedAt + ' · ' + (L['AUTH_' + s.authMethod] || s.authMethod)),
                        $('<div class="hash">').text(L['RECORD_HASH'] + ': ' + (s.recordHash || '')));
                } else {
                    $li.append(document.createTextNode(s.userName + ' · '), $('<span class="meta">').text(L['STEP_' + s.stepStatus] + (s.completedAt ? ' ' + s.completedAt : '')));
                    if (s.rejectNote) {
                        $li.append($('<div class="text-danger">').text(L['REJECTED_NOTE'].replace('%s', s.rejectNote)));
                    }
                }
                $steps.append($li);
            });
            $card.append($steps);

            const $links = $('<div class="mt-1">').append($('<a target="_blank" rel="noopener">').attr('href', fileApi + '?revision=' + r.revisionId)
                .append($('<i class="fas fa-external-link-alt">'), document.createTextNode(' ' + L['OPEN_PDF'])),
                document.createTextNode(' · '), $('<a download>').attr('href', fileApi + '?revision=' + r.revisionId + '&download=1')
                .append($('<i class="fas fa-download">'), document.createTextNode(' ' + L[r.signedHash ? 'DOWNLOAD_SIGNED' : 'DOWNLOAD_PDF'])));
            if (r.certOnly) {
                $links.append(document.createTextNode(' · '), $('<a download>').attr('href', fileApi + '?revision=' + r.revisionId + '&kind=cert&download=1')
                    .append($('<i class="fas fa-file-signature">'), document.createTextNode(' ' + L['DOWNLOAD_CERT'])));
            }
            if (r.hasSource) {
                $links.append(document.createTextNode(' · '), $('<a>').attr('href', fileApi + '?revision=' + r.revisionId + '&kind=source')
                    .append($('<i class="fas fa-file-download">'), document.createTextNode(' ' + L['DOWNLOAD_SOURCE'])));
            }
            $card.append($links);
            $card.append($('<div class="qm-hash mt-1">').text(L['PDF_HASH'] + ': ' + (r.pdfHash || '—')));
            if (r.signedHash) { $card.append($('<div class="qm-hash">').text(L['SIGNED_HASH'] + ': ' + r.signedHash)); }
            $box.append($card);
        });
    },

    // Seçili revizyonun PDF'i (mühürlüyse onay sayfasıyla; birleştirilemediyse onay sayfası ayrı) sayfa sayfa çizilir
    // Önizleme sekmesi kapalıysa sekme açılınca çizilir (gizli kutunun genişliği sıfırdır)
    loadPdf: function () {
        const $t = $.DLNFrame;
        const $d = $t.data;
        const L = $d.lang;
        $d.pdfDirty = !$('#tabPreview').hasClass('active');
        if ($d.pdfDirty) {
            ++$d.renderToken;
            $('#viewer').empty();
            return;
        }
        const rev = ($d.detail.revisions || []).filter(function (r) { return parseInt(r.revisionId, 10) === $d.revisionId; })[0];
        const token = ++$d.renderToken;
        const $viewer = $('#viewer').empty().scrollTop(0);
        if (!rev) { return; }
        $viewer.append($('<div class="qm-msg">').text(L['LOADING_PDF']));
        const urls = [fileApi + '?revision=' + rev.revisionId];
        if (rev.certOnly) { urls.push(fileApi + '?revision=' + rev.revisionId + '&kind=cert'); }
        const width = Math.max(300, $viewer.innerWidth() - 20);
        const renderDoc = function (url, label) {
            return pdfjsLib.getDocument({ url: url, withCredentials: true }).promise.then(function (pdf) {
                let chain = Promise.resolve();
                if (label) {
                    chain = chain.then(function () { if (token === $d.renderToken) { $viewer.append($('<div class="qm-sep">').text(label)); } });
                }
                for (let p = 1; p <= pdf.numPages; p++) {
                    chain = chain.then(function () {
                        if (token !== $d.renderToken) { return null; }
                        return pdf.getPage(p).then(function (page) {
                            const base = page.getViewport({ scale: 1 });
                            const ratio = window.devicePixelRatio || 1;
                            const vp = page.getViewport({ scale: width / base.width * ratio });
                            const canvas = document.createElement('canvas');
                            canvas.width = vp.width;
                            canvas.height = vp.height;
                            canvas.style.width = (vp.width / ratio) + 'px';
                            $viewer.append(canvas);
                            return page.render({ canvasContext: canvas.getContext('2d'), viewport: vp }).promise;
                        });
                    });
                }
                return chain;
            });
        };
        let chain = Promise.resolve().then(function () { $viewer.find('.qm-msg').remove(); });
        urls.forEach(function (u, i) { chain = chain.then(function () { return renderDoc(u, i > 0 ? L['CERT_SEPARATE'] : null); }); });
        chain.catch(function () {
            if (token === $d.renderToken) { $viewer.empty().append($('<div class="qm-msg">').text(L['PDF_ERROR'])); }
        });
    },

    /* ---------------- İş akışı diyagramı ---------------- */

    // Seçili revizyonun akışı (önizlemedeki revizyonla aynı)
    loadWorkflow: function () {
        const $t = $.DLNFrame;
        const $d = $t.data;
        if (!$d.detail) { return; }
        $t.request('getWorkflow', { DOCUMENT_ID: $d.detail.documentId, REVISION_ID: $d.revisionId || '' }, function (result) {
            $d.workflow = result['resObject'];
            const rounds = ($d.workflow.rounds || []).map(function (r) { return r.round; });
            $d.wfRound = rounds.length ? Math.max.apply(null, rounds) : null;
            $t.renderWorkflow();
        });
    },

    // Rolün düğüm durumu: devredilen (VOID) adım, aynı rolde başka adım varsa sayılmaz
    wfRoleState: function (steps) {
        if (!steps.length) { return 'skip'; }
        const live = steps.filter(function (s) { return s.stepStatus !== 'VOID'; });
        const use = live.length ? live : steps;
        const has = function (st) { return use.some(function (s) { return s.stepStatus === st; }); };
        if (has('REJECTED')) { return 'rejected'; }
        if (has('ACTIVE')) { return 'active'; }
        if (use.every(function (s) { return s.stepStatus === 'SIGNED'; })) { return 'done'; }
        if (use.every(function (s) { return s.stepStatus === 'VOID'; })) { return 'void'; }
        return 'waiting';
    },

    // Düğüm verisi: { id, lane, title, sub, state, tip } (tip: ipucu HTML'i, metinler kaçırılmış)
    wfNodes: function () {
        const $t = $.DLNFrame;
        const $d = $t.data;
        const L = $d.lang;
        const w = $d.workflow;
        const rev = w.revision;
        const round = (w.rounds || []).filter(function (r) { return r.round === $d.wfRound; })[0] || { round: $d.wfRound, steps: [] };
        const latest = $d.wfRound === Math.max.apply(null, (w.rounds || []).map(function (r) { return r.round; }));
        const steps = round.steps || [];
        const byRole = function (role) { return steps.filter(function (s) { return s.signRole === role; }); };
        const rejectedRound = steps.some(function (s) { return s.stepStatus === 'REJECTED'; });
        const published = !!w.published && latest;
        const allSigned = steps.length > 0 && steps.filter(function (s) { return s.stepStatus !== 'VOID'; }).every(function (s) { return s.stepStatus === 'SIGNED'; });
        const line = function (k, v) { return v ? '<div><span class="sub">' + $t.esc(L[k]) + ':</span> ' + $t.esc(v) + '</div>' : ''; };
        const stepTip = function (s) {
            return '<div><b>' + $t.esc(L['ROLE_' + s.signRole] || s.signRole) + '</b></div>'
                + line('T_STATUS', L['STEP_' + s.stepStatus] || s.stepStatus)
                + line('T_EXECUTOR', s.signerName || s.userName)
                + line('T_START', s.activatedAt)
                + line('T_SIGNED', s.signedAt)
                + (s.stepStatus !== 'SIGNED' ? line('T_COMPLETED', s.completedAt) : '')
                + line('T_REJECT', s.rejectNote)
                + line('T_REASSIGN', s.reassignReason);
        };
        const roleNode = function (id, lane, titleKey, role) {
            const list = byRole(role);
            const live = list.filter(function (s) { return s.stepStatus !== 'VOID'; });
            const names = (live.length ? live : list).map(function (s) { return s.signerName || s.userName; });
            const state = $t.wfRoleState(list);
            return {
                id: id, lane: lane, title: L[titleKey], state: state,
                sub: names.length ? names.join(', ') : L['ROLE_' + role],
                status: L['WF_S_' + state.toUpperCase()],
                tip: '<div><b>' + $t.esc(L[titleKey]) + '</b> <span class="sub">(' + $t.esc(L['ROLE_' + role]) + ')</span></div>'
                    + (list.length ? '<hr>' + list.map(stepTip).join('<hr>') : line('T_STATUS', L['WF_S_SKIP']))
            };
        };
        const start = round.startedAt ? { at: round.startedAt, by: round.startedBy } : { at: rev.uploadedAt, by: rev.uploadedBy };

        const draft = roleNode('draft', 0, 'WF_N_DRAFT', 'PREPARED');
        if (draft.state === 'skip') {
            // Hazırlayan adımı olmayan akış: taslağı yükleyen hazırlamış sayılır
            draft.state = 'done';
            draft.sub = rev.uploadedBy;
            draft.status = L['WF_S_DONE'];
            draft.tip = '<div><b>' + $t.esc(L['WF_N_DRAFT']) + '</b></div>' + line('T_EXECUTOR', rev.uploadedBy) + line('T_START', rev.uploadedAt);
        }
        if (rev.revStatus === 'DRAFT' && latest && rejectedRound) {
            // Reddedildi, taslağa döndü: düzeltme hazırlayanda bekliyor
            draft.state = 'active';
            draft.status = L['WF_S_REWORK'];
            draft.tip += '<hr><div>' + $t.esc(L['WF_S_REWORK']) + '</div>';
        }
        const review = roleNode('review', 1, 'WF_N_REVIEW', 'CHECKED');
        const approve = roleNode('approve', 2, 'WF_N_APPROVE', 'APPROVED');

        let pubState = 'waiting';
        if (published) {
            pubState = 'done';
        } else if (rejectedRound || rev.revStatus === 'CANCELLED' || !latest) {
            pubState = 'void';
        } else if (allSigned) {
            pubState = 'active';
        }
        const endState = pubState === 'done' ? 'done' : (pubState === 'void' ? 'void' : 'waiting');
        const pubTip = '<div><b>' + $t.esc(L['WF_N_PUBLISH']) + '</b></div>' + line('T_STATUS', L['WF_S_' + pubState.toUpperCase()])
            + (published ? line('T_PUBLISHED', w.published.at) + line('T_EXECUTOR', w.published.by) + line('COL_EFFECTIVE', rev.effectiveDate) : '');
        return {
            start: { id: 'start', lane: 0, title: L['WF_N_START'], state: 'done', tip: '<div><b>' + $t.esc(L['WF_N_START']) + '</b> <span class="sub">' + $t.esc(L['WF_ROUND_OPT'].replace('%d', round.round)) + '</span></div>'
                + line('T_START', start.at) + line('T_UPLOADED', start.by) },
            draft: draft,
            review: review,
            approve: approve,
            publish: { id: 'publish', lane: 3, title: L['WF_N_PUBLISH'], sub: published ? (w.published.by || '') : '', state: pubState,
                       status: L['WF_S_' + pubState.toUpperCase()], tip: pubTip },
            notify: { id: 'notify', lane: 3, title: L['WF_N_NOTIFY'], sub: published ? L['T_READ_ACKS'].replace('%d', w.readAcks) : '', state: pubState === 'active' ? 'waiting' : pubState,
                      status: L['WF_S_' + (pubState === 'active' ? 'WAITING' : pubState.toUpperCase())],
                      tip: '<div><b>' + $t.esc(L['WF_N_NOTIFY']) + '</b></div><div>' + $t.esc(L['T_NOTIFY_INFO']) + '</div>'
                          + (published ? line('T_PUBLISHED', w.published.at) + '<div>' + $t.esc(L['T_READ_ACKS'].replace('%d', w.readAcks)) + '</div>' : '') },
            end: { id: 'end', lane: 3, title: L['WF_N_END'], state: endState,
                   tip: '<div><b>' + $t.esc(L['WF_N_END']) + '</b></div>' + line('T_STATUS', L['ST_' + rev.revStatus] || rev.revStatus)
                       + line('COL_EFFECTIVE', rev.effectiveDate) + line('OBSOLETE_ON_LABEL', rev.obsoleteDate) },
            // Reddeden adımın düğümü (geri ok buradan taslağa çizilir)
            rejected: (steps.filter(function (s) { return s.stepStatus === 'REJECTED'; }).map(function (s) {
                return { PREPARED: 'draft', CHECKED: 'review', APPROVED: 'approve' }[s.signRole];
            })[0]) || null
        };
    },

    renderWorkflow: function () {
        const $t = $.DLNFrame;
        const $d = $t.data;
        const L = $d.lang;
        const w = $d.workflow;
        const $box = $('#wfBox').empty();
        $('#wfTip').prop('hidden', true);
        if (!w) { return; }
        const rev = w.revision;
        $('#wfTitle').text(L['WF_TITLE'].replace('%s', $t.pad(rev.revisionNo)) + ' · ' + (L['ST_' + rev.revStatus] || rev.revStatus));

        // Tur seçici: birden çok tur (reddedilip yeniden gönderilmiş) varsa
        const rounds = w.rounds || [];
        const $sel = $('#wfRound').empty();
        rounds.slice().reverse().forEach(function (r) {
            const rej = (r.steps || []).some(function (s) { return s.stepStatus === 'REJECTED'; });
            $sel.append(new Option(L[rej ? 'WF_ROUND_REJECTED' : 'WF_ROUND_OPT'].replace('%d', r.round), r.round, false, r.round === $d.wfRound));
        });
        $sel.trigger('change.select2');
        $('#wfRoundWrap').prop('hidden', rounds.length < 2);

        if (!w.esign) {
            $('#wfInfo').text(L[rev.legacy ? 'WF_INFO_LEGACY' : (w.typeESign ? 'WF_INFO_NO_STEPS' : 'WF_INFO_WET')]);
            $box.append($t.wfSimpleSvg(w));
        } else {
            $('#wfInfo').text(L['WF_INFO_ESIGN']);
            $box.append($t.wfSvg($t.wfNodes()));
        }
        $('#wfLegend').empty().append(['done', 'active', 'rejected', 'waiting', 'void'].map(function (s) {
            const st = $t.wfStyle(s);
            return $('<span>').append($('<i>').css({ background: st.fill, borderColor: st.stroke, borderStyle: st.dash ? 'dashed' : 'solid' }),
                document.createTextNode(L['WF_S_' + s.toUpperCase()]));
        }));
    },

    wfStyle: function (state) {
        return {
            done:     { fill: '#e3f4e9', stroke: '#1e8a4a', text: '#14532d', dash: null, width: 1.5 },
            active:   { fill: '#e0ecff', stroke: '#1d4ed8', text: '#1e3a8a', dash: '6 3', width: 2.5 },
            rejected: { fill: '#fde8e8', stroke: '#c81e1e', text: '#7f1d1d', dash: null, width: 2 },
            waiting:  { fill: '#f7f8fa', stroke: '#c4c9d2', text: '#475467', dash: null, width: 1.2 },
            void:     { fill: '#ffffff', stroke: '#d0d5dd', text: '#98a2b3', dash: '2 3', width: 1.2 },
            skip:     { fill: '#ffffff', stroke: '#e4e7ec', text: '#98a2b3', dash: '1 4', width: 1.2 }
        }[state] || { fill: '#fff', stroke: '#c4c9d2', text: '#475467', dash: null, width: 1 };
    },

    // SVG öğesi (metinler textContent ile: kaçırma gerekmez)
    svg: function (tag, attrs, text) {
        const el = document.createElementNS('http://www.w3.org/2000/svg', tag);
        Object.keys(attrs || {}).forEach(function (k) { if (attrs[k] !== null && attrs[k] !== undefined) { el.setAttribute(k, attrs[k]); } });
        if (text !== undefined) { el.textContent = text; }
        return el;
    },

    wfDefs: function (svg) {
        const $t = $.DLNFrame;
        const defs = $t.svg('defs');
        [['ok', '#1e8a4a'], ['off', '#98a2b3'], ['err', '#c81e1e']].forEach(function (m) {
            const marker = $t.svg('marker', { id: 'wfArrow-' + m[0], viewBox: '0 0 10 10', refX: 9, refY: 5, markerWidth: 7, markerHeight: 7, orient: 'auto-start-reverse' });
            marker.appendChild($t.svg('path', { d: 'M0,0 L10,5 L0,10 z', fill: m[1] }));
            defs.appendChild(marker);
        });
        svg.appendChild(defs);
    },

    wfArrow: function (svg, d, kind, dash) {
        const $t = $.DLNFrame;
        svg.appendChild($t.svg('path', { d: d, fill: 'none', stroke: { ok: '#1e8a4a', off: '#98a2b3', err: '#c81e1e' }[kind],
            'stroke-width': kind === 'off' ? 1.4 : 2, 'stroke-dasharray': dash || null, 'marker-end': 'url(#wfArrow-' + kind + ')' }));
    },

    // Kısaltılmış metin (kutuya sığsın; tamamı ipucunda)
    clip: function (s, n) {
        s = s === null || s === undefined ? '' : String(s);
        return s.length > n ? s.substr(0, n - 1) + '…' : s;
    },

    // Dikdörtgen düğüm: başlık, yürütücü, durum; tamamlananda onay, reddedilende çarpı işareti
    wfBox: function (svg, n, cx, cy, w, h) {
        const $t = $.DLNFrame;
        const st = $t.wfStyle(n.state);
        const g = $t.svg('g', { 'class': 'qm-wf-node', 'data-node': n.id });
        g.appendChild($t.svg('rect', { 'class': 'box', x: cx - w / 2, y: cy - h / 2, width: w, height: h, rx: 8, ry: 8, fill: st.fill, stroke: st.stroke,
            'stroke-width': st.width, 'stroke-dasharray': st.dash }));
        const lines = [[n.title, 600, 12.5], [n.sub ? $t.clip(n.sub, 26) : null, 400, 11], [n.status || null, 400, 10.5]].filter(function (l) { return l[0]; });
        const top = cy - (lines.length - 1) * 7.5;
        lines.forEach(function (l, i) {
            g.appendChild($t.svg('text', { x: cx, y: top + i * 15 + 4, 'text-anchor': 'middle', 'font-size': l[2], 'font-weight': l[1], fill: st.text }, l[0]));
        });
        if (n.state === 'done' || n.state === 'rejected') {
            g.appendChild($t.svg('circle', { cx: cx + w / 2 - 2, cy: cy - h / 2 + 2, r: 8, fill: st.stroke }));
            g.appendChild($t.svg('text', { x: cx + w / 2 - 2, y: cy - h / 2 + 6, 'text-anchor': 'middle', 'font-size': 10, 'font-weight': 700, fill: '#fff' },
                n.state === 'done' ? '✓' : '✕'));
        }
        svg.appendChild(g);
    },

    wfCircle: function (svg, n, cx, cy, end) {
        const $t = $.DLNFrame;
        const st = $t.wfStyle(n.state);
        const g = $t.svg('g', { 'class': 'qm-wf-node', 'data-node': n.id });
        g.appendChild($t.svg('circle', { 'class': 'box', cx: cx, cy: cy, r: 16, fill: n.state === 'done' ? st.stroke : st.fill, stroke: st.stroke,
            'stroke-width': end ? 4 : 2, 'stroke-dasharray': st.dash }));
        g.appendChild($t.svg('text', { x: cx + 24, y: cy + 4, 'font-size': 11.5, 'font-weight': 600, fill: '#344054' }, n.title));
        svg.appendChild(g);
    },

    // Kulvarlı diyagram: Taslak | İnceleme | Onay | Yayınlama
    wfSvg: function (nodes) {
        const $t = $.DLNFrame;
        const L = $t.data.lang;
        const W = 960, H = 350, lw = W / 4, bw = 176, bh = 58, nh = 52;
        const svg = $t.svg('svg', { viewBox: '0 0 ' + W + ' ' + H, role: 'img', 'aria-label': L['TAB_WORKFLOW'] });
        $t.wfDefs(svg);
        ['WF_LANE_DRAFT', 'WF_LANE_REVIEW', 'WF_LANE_APPROVE', 'WF_LANE_PUBLISH'].forEach(function (k, i) {
            svg.appendChild($t.svg('rect', { x: i * lw, y: 0, width: lw, height: H, fill: i % 2 ? '#fbfcfd' : '#ffffff' }));
            svg.appendChild($t.svg('rect', { x: i * lw, y: 0, width: lw, height: 30, fill: '#f2f4f7' }));
            svg.appendChild($t.svg('text', { x: i * lw + lw / 2, y: 20, 'text-anchor': 'middle', 'font-size': 12, 'font-weight': 600, fill: '#475467' }, L[k]));
            if (i) { svg.appendChild($t.svg('line', { x1: i * lw, y1: 0, x2: i * lw, y2: H, stroke: '#e4e7ec' })); }
        });
        const cx = function (lane) { return lane * lw + lw / 2; };
        const y = { start: 72, main: 165, notify: 255, end: 322 };
        const kind = function (n) { return n.state === 'done' ? 'ok' : 'off'; };

        // Oklar (düğümlerin altında kalsın diye önce)
        $t.wfArrow(svg, 'M' + cx(0) + ',' + (y.start + 16) + ' L' + cx(0) + ',' + (y.main - bh / 2 - 2), kind(nodes.start));
        $t.wfArrow(svg, 'M' + (cx(0) + bw / 2) + ',' + y.main + ' L' + (cx(1) - bw / 2 - 2) + ',' + y.main, kind(nodes.draft));
        $t.wfArrow(svg, 'M' + (cx(1) + bw / 2) + ',' + y.main + ' L' + (cx(2) - bw / 2 - 2) + ',' + y.main,
            nodes.review.state === 'skip' ? kind(nodes.draft) : kind(nodes.review));
        $t.wfArrow(svg, 'M' + (cx(2) + bw / 2) + ',' + y.main + ' L' + (cx(3) - bw / 2 - 2) + ',' + y.main, kind(nodes.approve));
        $t.wfArrow(svg, 'M' + cx(3) + ',' + (y.main + bh / 2) + ' L' + cx(3) + ',' + (y.notify - nh / 2 - 2), kind(nodes.publish));
        $t.wfArrow(svg, 'M' + cx(3) + ',' + (y.notify + nh / 2) + ' L' + cx(3) + ',' + (y.end - 16 - 2), kind(nodes.notify));

        // Red: reddeden düğümden taslağa geri ok (kırmızı, kesik)
        if (nodes.rejected) {
            const from = { draft: 0, review: 1, approve: 2 }[nodes.rejected];
            const top = y.main - bh / 2;
            const d = from === 0
                ? 'M' + (cx(0) + 40) + ',' + top + ' C' + (cx(0) + 40) + ',' + (top - 34) + ' ' + (cx(0) + 80) + ',' + (top - 34) + ' ' + (cx(0) + 70) + ',' + (top - 2)
                : 'M' + cx(from) + ',' + top + ' C' + cx(from) + ',' + (top - 48) + ' ' + (cx(0) + 40) + ',' + (top - 48) + ' ' + (cx(0) + 40) + ',' + (top - 2);
            $t.wfArrow(svg, d, 'err', '5 4');
            svg.appendChild($t.svg('text', { x: from === 0 ? cx(0) + 86 : (cx(from) + cx(0)) / 2 + 20, y: top - 40, 'text-anchor': 'middle', 'font-size': 11, 'font-weight': 600, fill: '#c81e1e' }, L['WF_BACK']));
        }

        $t.wfCircle(svg, nodes.start, cx(0), y.start, false);
        $t.wfBox(svg, nodes.draft, cx(0), y.main, bw, bh);
        $t.wfBox(svg, nodes.review, cx(1), y.main, bw, bh);
        $t.wfBox(svg, nodes.approve, cx(2), y.main, bw, bh);
        $t.wfBox(svg, nodes.publish, cx(3), y.main, bw, bh);
        $t.wfBox(svg, nodes.notify, cx(3), y.notify, bw, nh);
        $t.wfCircle(svg, nodes.end, cx(3), y.end, true);
        $t.data.wfTips = {};
        ['start', 'draft', 'review', 'approve', 'publish', 'notify', 'end'].forEach(function (k) { $t.data.wfTips[k] = nodes[k].tip; });
        return svg;
    },

    // E-imzasız tip ya da ıslak imzalı revizyon: Yüklendi → Yayınlandı
    wfSimpleSvg: function (w) {
        const $t = $.DLNFrame;
        const L = $t.data.lang;
        const rev = w.revision;
        const line = function (k, v) { return v ? '<div><span class="sub">' + $t.esc(L[k]) + ':</span> ' + $t.esc(v) + '</div>' : ''; };
        const pubState = w.published ? 'done' : (rev.revStatus === 'CANCELLED' ? 'void' : 'waiting');
        const up = { id: 'uploaded', title: L['WF_N_UPLOADED'], sub: rev.uploadedBy, status: rev.uploadedAt, state: 'done',
                     tip: '<div><b>' + $t.esc(L['WF_N_UPLOADED']) + '</b></div>' + line('T_UPLOADED', rev.uploadedBy) + line('T_START', rev.uploadedAt) };
        const pub = { id: 'published', title: L['WF_N_PUBLISHED'], sub: w.published ? (w.published.by || '') : '', status: w.published ? w.published.at : L['WF_S_' + pubState.toUpperCase()],
                      state: pubState, tip: '<div><b>' + $t.esc(L['WF_N_PUBLISHED']) + '</b></div>' + line('T_STATUS', L['ST_' + rev.revStatus] || rev.revStatus)
                          + (w.published ? line('T_PUBLISHED', w.published.at) + line('T_EXECUTOR', w.published.by) : '') + line('COL_EFFECTIVE', rev.effectiveDate)
                          + '<div>' + $t.esc(L['T_READ_ACKS'].replace('%d', w.readAcks)) + '</div>' };
        const svg = $t.svg('svg', { viewBox: '0 0 640 120', role: 'img', 'aria-label': L['TAB_WORKFLOW'], style: 'min-width: 480px; max-width: 760px' });
        $t.wfDefs(svg);
        $t.wfArrow(svg, 'M248,60 L390,60', 'ok');
        $t.wfBox(svg, up, 160, 60, 176, 62);
        $t.wfBox(svg, pub, 480, 60, 176, 62);
        $t.data.wfTips = { uploaded: up.tip, published: pub.tip };
        return svg;
    },

    // Düğüm ipucu: fareyi izler, kutunun içinde kalır
    showTip: function (e) {
        const $t = $.DLNFrame;
        const html = ($t.data.wfTips || {})[$(this).attr('data-node')];
        const $tip = $('#wfTip');
        if (!html) { $tip.prop('hidden', true); return; }
        if (e.type === 'mouseenter' || $tip.prop('hidden')) { $tip.html(html).prop('hidden', false); }
        const $wrap = $('#wfWrap');
        const off = $wrap.offset();
        let x = e.pageX - off.left + $wrap.scrollLeft() + 14;
        let y = e.pageY - off.top + 14;
        const maxX = $wrap.scrollLeft() + $wrap.innerWidth() - $tip.outerWidth() - 6;
        if (x > maxX) { x = Math.max(6, e.pageX - off.left + $wrap.scrollLeft() - $tip.outerWidth() - 14); }
        $tip.css({ left: x, top: y });
    },

    /* ---------------- İlişkiler ---------------- */

    loadLinks: function (documentId) {
        const $t = $.DLNFrame;
        $('#linksBox').empty();
        $t.request('getLinks', { DOCUMENT_ID: documentId }, function (result) {
            $t.data.links = result['resObject'];
            $t.renderLinks();
        });
    },

    /* ---------------- Bağlı uygunsuzluklar ---------------- */

    loadNcs: function (documentId) {
        const $t = $.DLNFrame;
        $('#ncsBox').empty();
        $('#ncsCount').hide();
        $t.request('getNcs', { DOCUMENT_ID: documentId }, function (result) {
            const L = $t.data.lang;
            const rows = result['records'] || [];
            const $box = $('#ncsBox').empty();
            $('#ncsCount').text(rows.length).toggle(rows.length > 0);
            if (!rows.length) { $box.append($('<div class="text-muted small">').text(L['NCS_EMPTY'])); return; }
            const bad = rows.filter(function (x) { return x.compliance === 'NOT_FOLLOWED' || x.compliance === 'INADEQUATE'; }).length;
            $box.append($('<div class="text-muted small mb-1">').text(L['NCS_SUMMARY'].replace('{0}', rows.length).replace('{1}', bad)));
            const $ul = $('<ul>');
            rows.forEach(function (x) {
                const cls = { FOLLOWED: 'qm-badge-ok', NOT_FOLLOWED: 'qm-badge-err', INADEQUATE: 'qm-badge-wait' }[x.compliance] || '';
                const rev = x.revisionNo !== null ? 'Rev ' + $t.pad(x.revisionNo) + (x.currentRevisionNo !== null && x.currentRevisionNo !== x.revisionNo ? ' → ' + $t.pad(x.currentRevisionNo) : '') : '';
                $ul.append($('<li>').append(
                    $('<b>').text(x.ncNo), document.createTextNode(' ' + x.title + ' '),
                    $('<span class="qm-badge">').addClass(cls).text(L['NCREF_' + x.compliance]), ' ',
                    $('<span class="text-muted">').text(' · ' + L['NCST_' + x.status] + ' · ' + x.department + ' · ' + x.detectedDate.split('-').reverse().join('.') + (rev ? ' · ' + rev : '')),
                    x.note ? $('<div class="text-muted small">').text(x.note) : null));
            });
            $box.append($ul);
        });
    },

    linkItem: function (x) {
        const $t = $.DLNFrame;
        const L = $t.data.lang;
        const $a = $('<a class="text-primary">').attr('data-open-doc', x.documentId)
            .text((x.docCode || '—') + (x.variantName ? ' · ' + x.variantName : '') + ' ' + x.docTitle);
        const $out = $('<span>').append($a, $('<span class="text-muted">').text(' · ' + x.docTypeName + ' · '
            + (x.revisionNo !== null ? 'Rev ' + $t.pad(x.revisionNo) : L['LINKS_NO_REV'])));
        if (x.docStatus === 'CANCELLED') { $out.append(' ', $('<span class="qm-badge qm-badge-err">').text(L['ST_CANCELLED'])); }
        if (x.confidential) { $out.append(' ', $('<i class="fas fa-lock text-muted">').attr('title', L['CONFIDENTIAL_TIP'])); }
        if (x.note) { $out.append($('<div class="text-muted small">').text(x.note)); }
        return $out;
    },

    renderLinks: function () {
        const $t = $.DLNFrame;
        const L = $t.data.lang;
        const k = $t.data.links;
        const $box = $('#linksBox').empty();
        if (!k) { return; }
        if (k.chain.length) {
            const $chain = $('<div class="chain">').append($('<b>').text((k.document.docCode || k.document.docTitle)));
            k.chain.forEach(function (x) { $chain.append($('<i class="fas fa-angle-right text-muted">'), $t.linkItem(x)); });
            $box.append($('<h6>').text(L['LINKS_CHAIN']), $chain);
            if (k.truncated) { $box.append($('<div class="text-warning small">').text(L['LINKS_TRUNCATED'])); }
        }
        [['otherParents', 'LINKS_OTHER_PARENTS'], ['children', 'LINKS_CHILDREN'], ['references', 'LINKS_REFERENCES'], ['referencedBy', 'LINKS_REFERENCED_BY']].forEach(function (g) {
            if (!k[g[0]].length) { return; }
            $box.append($('<h6>').text(L[g[1]] + ' (' + k[g[0]].length + ')'),
                $('<ul>').append(k[g[0]].map(function (x) { return $('<li>').append($t.linkItem(x)); })));
        });
        if (!$box.children().length) {
            $box.append($('<div class="text-muted small">').text(L['LINKS_EMPTY']));
        }
    },

    /* ---------------- Dağıtım ---------------- */

    // Hedef listeleri (ekleme seçicisi; pasifler gösterilmez)
    loadDistSubjects: function () {
        const $t = $.DLNFrame;
        $t.request('getDistSubjects', {}, function (result) {
            $t.data.distSubjects = result['resObject'] || {};
            $t.fillDistSubjects();
        });
    },

    loadDistribution: function (documentId) {
        const $t = $.DLNFrame;
        $t.request('getDistribution', { DOCUMENT_ID: documentId }, function (result) {
            $t.data.dist = result['resObject'];
            $t.renderDistribution();
        });
    },

    // Hedefin adı: "Departman: İnsan Kaynakları", "Dokümanın sahibi departman (Kalite)", "Herkes"
    subjectLabel: function (type, name) {
        const $d = $.DLNFrame.data;
        const L = $d.lang;
        if (type === 'OWNER_DEPT') {
            return L['SUBJECT_OWNER_DEPT'] + ($d.dist && $d.dist.OWNER_NAME ? ' (' + $d.dist.OWNER_NAME + ')' : '');
        }
        return (L['SUBJECT_' + type] || type) + (name ? ': ' + name : '');
    },

    // Hedef bazında sonuç ve kayıtlar; kalitede çıkar / yeniden ekle / geri al düğmeleri
    renderDistribution: function () {
        const $t = $.DLNFrame;
        const $d = $t.data;
        const L = $d.lang;
        const k = $d.dist;
        const $body = $('#distBody').empty();
        if (!k) { return; }
        const edit = !!k.CAN_EDIT;
        const passive = $('#DIST_SHOW_PASSIVE').is(':checked');
        $('#distTitle').text(k.REVISION ? L['DIST_TITLE'].replace('%s', $t.pad(k.REVISION.revisionNo)) : L['DIST_TITLE_NONE']);
        $('#distAdd').prop('hidden', !edit);
        $('#distReadonly').prop('hidden', edit || !k.REVISION);
        if (!k.REVISION) {
            $body.append($('<div class="text-muted small">').text(L['DIST_NO_REVISION']));
            return;
        }

        const badge = function (cls, text) { return $('<span class="qm-badge">').addClass(cls).text(text); };
        const $tb = $('<tbody>');
        k.TARGETS.forEach(function (x) {
            const rows = k.ROWS.filter(function (r) { return r.key === x.key && (passive || r.active); });
            if (!rows.length) { return; }
            const $records = $('<ul class="qm-dist-rec">');
            rows.forEach(function (r) {
                const $li = $('<li>').toggleClass('is-passive', !r.active).append(
                    badge(r.distMode === 'REMOVE' ? 'qm-badge-err' : 'qm-badge-ok', L['MODE_' + r.distMode] || r.distMode), ' ',
                    badge(r.distSource === 'AFTER_PUBLISH' ? 'qm-badge-sign' : '', L['SOURCE_' + r.distSource] || r.distSource));
                if (!r.active) {
                    $li.append(' ', badge('qm-badge-wait', L['DIST_PASSIVE']));
                }
                if (r.reason) {
                    $li.append($('<span>').text(' ' + r.reason));
                }
                if (edit && r.active && r.distSource === 'AFTER_PUBLISH') {
                    $li.append(' ', $('<button type="button" class="btn btn-sm btn-outline-secondary border-0 py-0">')
                        .attr({ 'data-dist-act': 'undo', 'data-id': r.id, title: L['BTN_DIST_UNDO'] })
                        .append($('<i class="fas fa-undo">'), document.createTextNode(' ' + L['BTN_DIST_UNDO'])));
                }
                $li.append($('<div class="meta">').text(L['DIST_ADDED_BY'].replace('%s', r.createdBy || '—').replace('%s', r.createdAt || '—')));
                // Kayıt yaratıldıktan sonra değiştiyse (pasif / yeniden etkin) son işlem ve gerekçesi
                if (r.last && r.last.action !== 'CREATE') {
                    $li.append($('<div class="meta">').text(L['DIST_LAST'].replace('%s', L['ACT_' + r.last.action] || r.last.action)
                        .replace('%s', (r.last.by || '—') + ' · ' + (r.last.at || '')) + (r.last.reason ? ' · ' + r.last.reason : '')));
                } else if (!r.active && r.updatedAt) {
                    $li.append($('<div class="meta">').text(L['DIST_LAST'].replace('%s', L['DIST_PASSIVE']).replace('%s', (r.updatedBy || '—') + ' · ' + r.updatedAt)));
                }
                $records.append($li);
            });
            const $act = $('<td class="text-right nowrap">');
            if (edit) {
                $act.append($('<button type="button" class="btn btn-sm">').addClass(x.included ? 'btn-outline-danger' : 'btn-outline-primary')
                    .attr({ 'data-dist-act': x.included ? 'remove' : 'add', 'data-key': x.key })
                    .append($('<i class="fas">').addClass(x.included ? 'fa-user-minus' : 'fa-user-plus'),
                        document.createTextNode(' ' + L[x.included ? 'BTN_DIST_REMOVE' : 'BTN_DIST_READD'])));
            }
            $tb.append($('<tr>').toggleClass('is-excluded', !x.included).append(
                $('<td>').text($t.subjectLabel(x.subjectType, x.subjectName)),
                $('<td class="nowrap">').append(x.included ? badge('qm-badge-ok', L['DIST_SEES']) : badge('qm-badge-err', L['DIST_NOT_SEES'])),
                $('<td>').append($records),
                $act
            ));
        });
        if (!$tb.children().length) {
            $body.append($('<div class="text-muted small">').text(L['DIST_EMPTY']));
            return;
        }
        $body.append($('<div class="qm-table-wrap qm-dist-wrap">').append($('<table class="qm-table qm-dist-table">').append(
            $('<thead>').append($('<tr>').append($('<th>').text(L['DIST_COL_SUBJECT']), $('<th>').text(L['DIST_COL_STATE']),
                $('<th>').text(L['DIST_COL_RECORDS']), $('<th>'))),
            $tb)));
        if (!k.TARGETS.some(function (x) { return x.included; })) {
            $body.append($('<div class="alert alert-warning py-2 small mt-2 mb-0">').text(L['DIST_EMPTY']));
        }
    },

    // Ekleme seçicisi: hedef türüne göre (ALL / OWNER_DEPT hedef almaz)
    fillDistSubjects: function () {
        const $t = $.DLNFrame;
        const $d = $t.data;
        if (!$d.lang) { return; }
        const type = $('#DIST_SUBJECT_TYPE').val();
        const needs = type !== 'ALL' && type !== 'OWNER_DEPT';
        const $sel = $('#DIST_SUBJECT');
        if ($sel.data('select2')) { $sel.select2('destroy'); }
        $sel.empty().append(new Option('', '', true, true));
        (needs ? (($d.distSubjects || {})[type] || []) : []).filter(function (x) { return x.activeFl !== 'N'; }).forEach(function (x) {
            const text = x.name + (type === 'POSITION' && x.departmentName ? ' (' + x.departmentName + ')' : '')
                + (type === 'USER' && x.positionName ? ' — ' + x.positionName : '');
            $sel.append(new Option(text, x.id, false, false));
        });
        $sel.select2({ width: '100%', allowClear: true, placeholder: '', minimumResultsForSearch: 0 });
        $('#distSubjectWrap').prop('hidden', !needs);
    },

    // Yeni hedef (form) ya da tablodaki hedef için çıkar / yeniden ekle: gerekçe sorulur, sonra kaydedilir
    clickDistAdd: function () {
        const $t = $.DLNFrame;
        const L = $t.data.lang;
        const type = $('#DIST_SUBJECT_TYPE').val();
        const needs = type !== 'ALL' && type !== 'OWNER_DEPT';
        const id = needs ? $('#DIST_SUBJECT').val() : '';
        if (needs && !id) {
            $.fn.ntyi({ type: 'warning', layout: 'topRight', text: L['ERR_DIST_PICK'] });
            return;
        }
        const name = needs ? $('#DIST_SUBJECT option:selected').text() : '';
        $t.saveDistribution(type, id, 'ADD', L['DIST_REASON_TITLE_ADD'].replace('%s', $t.subjectLabel(type, name)), $.trim($('#DIST_REASON').val()));
    },

    clickDistAction: function () {
        const $t = $.DLNFrame;
        const $d = $t.data;
        const L = $d.lang;
        const act = $(this).data('dist-act');
        if (act === 'undo') {
            const r = $d.dist.ROWS.filter(function (x) { return String(x.id) === String($(this).data('id')); }, this)[0];
            if (!r) { return; }
            $t.askReason(L['DIST_REASON_TITLE_UNDO'].replace('%s', $t.subjectLabel(r.subjectType, r.subjectName)), '', function (reason) {
                $t.request('undoDistribution', { REVISION_DISTRIBUTION_ID: r.id, REASON: reason }, function (result) {
                    $.fn.ntyi({ type: 'success', layout: 'topRight', text: result['resMsg'] });
                    $t.loadDistribution($d.dist.DOCUMENT_ID);
                });
            });
            return;
        }
        const x = $d.dist.TARGETS.filter(function (y) { return y.key === $(this).data('key'); }, this)[0];
        if (!x) { return; }
        const mode = act === 'remove' ? 'REMOVE' : 'ADD';
        $t.saveDistribution(x.subjectType, x.subjectId === null ? '' : x.subjectId, mode,
            L[mode === 'REMOVE' ? 'DIST_REASON_TITLE_REMOVE' : 'DIST_REASON_TITLE_ADD'].replace('%s', $t.subjectLabel(x.subjectType, x.subjectName)), '');
    },

    saveDistribution: function (type, id, mode, title, reason) {
        const $t = $.DLNFrame;
        const $d = $t.data;
        $t.askReason(title, reason, function (text) {
            $t.request('setDistribution', {
                REVISION_ID: $d.dist.REVISION.revisionId,
                SUBJECT_TYPE: type,
                SUBJECT_ID: id,
                DIST_MODE: mode,
                REASON: text
            }, function (result) {
                $.fn.ntyi({ type: 'success', layout: 'topRight', text: result['resMsg'] });
                $('#DIST_REASON').val('');
                $('#DIST_SUBJECT').val('').trigger('change');
                $t.loadDistribution($d.dist.DOCUMENT_ID);
            });
        });
    },

    // Gerekçe penceresi (zorunlu; denetim kaydına yazılır)
    askReason: function (title, reason, onOk) {
        const $t = $.DLNFrame;
        $('#modalDistReasonLabel').text(title);
        $('#DIST_REASON_TEXT').val(reason || '');
        $('#btnDistReasonOk').off('click').on('click', function () {
            const text = $.trim($('#DIST_REASON_TEXT').val());
            if (!text) {
                $.fn.ntyi({ type: 'warning', layout: 'topRight', text: $t.data.lang['ERR_DIST_REASON'] });
                return;
            }
            $('#modalDistReason').modal('hide');
            onOk(text);
        });
        $('#modalDistReason').modal('show');
    },

    /* ---------------- Ortak ---------------- */

    request: function (query, data, onSuccess) {
        const $t = $.DLNFrame;
        $.ajaxq('frame', {
            url: proxyPath + modulePath + query,
            type: 'POST',
            dataType: 'json',
            data: data,
            beforeSend: function () { $('.frame-block').blk(); },
            success: function (result) {
                if (result != null && result['resCode'] === 0) {
                    onSuccess(result);
                } else {
                    $t.showError(result ? result['resMsg'] : '');
                }
            },
            complete: function () { $('.frame-block').ublk(); },
            error: function (xhr) {
                $('.frame-block').ublk();
                $t.showError(xhr);
            }
        });
    },

    showError: function (text) {
        const $d = $.DLNFrame.data;
        $.fn.ntyp({
            type: 'error',
            text: text,
            modal: true,
            buttons: [{ addClass: 'btn btn-sm btn-danger', text: $d.lang['BTN_OK_TEXT'] }]
        });
    },

    pad: function (n) {
        return n === null || n === undefined ? '—' : String(n).padStart(2, '0');
    },

    esc: function (s) {
        return $('<span>').text(s === null || s === undefined ? '' : s).html();
    }
};
