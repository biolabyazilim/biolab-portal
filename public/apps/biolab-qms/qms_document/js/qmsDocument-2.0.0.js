import {log2} from "../../../../lib/plugins/pdfjs-2.6.347/pdf.worker";

/**
 * Biolab QMS — Doküman yükleme (toplu)
 *
 * - Solda dosya alanı: klasör ya da dosyalar sürüklenir / seçilir. Klasör yapısı (FORMLAR/FR06- …/dosya.pdf) korunur:
 *   sunucu kod, ad, varyant ve revizyonu yol ve dosya adından okur (parseFiles).
 * - Altında imza ve sahiplik: sahip departman, Hazırlayan, Kontrol eden, Onaylayan, değişiklik nedeni.
 *   Tablodan işaretlenen satırlara "Seçili satırlara uygula" ile verilir (boş bırakılan alan satırda değişmez).
 * - Sağda kontrol tablosu: kod / ad / varyant / revizyon / tip düzeltilebilir, fazla dosya çıkarılabilir.
 *   Düzeltmeden sonra "Yeniden kontrol et" (checkRows). Hatasız ve imzacısı tam satırlar "Hazır" olur.
 * - Dağıtım (kim görür): satırdaki "Dağıtım" hücresinden ya da "Seçili satırların dağıtımı" ile açılan pencere.
 *   Tipin varsayılanı (getOptions → DIST_DEFAULT) gösterilir; hedef eklenir (MANUAL; kişi hedefi gerekçe ister),
 *   varsayılan gerekçeyle çıkarılır (REMOVE). Düzenleme satırda tutulur, yüklemede DIST_ADD / DIST_REMOVE ile gider;
 *   asıl kontrol sunucuda. Düzeltmede (reddedilen revizyon) ilk yüklemedeki dağıtım korunur, düzenlenemez.
 *   Hedef adları getDistSubjects listelerinden.
 * - "Hazır satırları yükle": satırlar sırayla, her biri ayrı istekte yüklenir (setUpload); biri hata verse de diğerleri sürer.
 * - Doküman ilişkileri: soldaki seçiciden ya da yüklenen satırdaki "İlişkiler" bağlantısından açılan pencere (getLinks):
 *   birincil üst zinciri, diğer üstler, altlar, referanslar. Kalite / yükleyici rolü ilişki ekler (setLink), birincil üst
 *   yapar, kaldırır (deleteLink). Üst seçici izinli önek kurallarıyla süzülür; asıl kontrol sunucuda (DocumentLinkRules).
 * Sunucu tarafı: php/qmsDocument-1.0.0.php
 */
// Proxy klasörüne (public/lib/php/proxy) göre ekran PHP'sinin yolu. proxyPath lib.js'te site kökünden tanımlı.
const modulePath = 'app=../../../apps/biolab-qms/qms_document/php/qmsDocument-1.0.0@';
// Belge dosyası (web kökü dışındaki depodan, yetki kontrolüyle)
const fileApi = '../../../api/qms-file.php';

$(document).ready(function () {
    $.DLNFrame.init();
    if(workInFrame){
        $.DLN.LangManager.loadLanguageResource(['general.json','qms_document/qmsDocument-1.0.0.json']);
    }else {
        $.DLN.loginManager.checkLoginTimer($.DLN.loginManager, function () {
            $.DLN.LangManager.loadLanguageResource(['general.json','qms_document/qmsDocument-1.0.0.json']);
        });
    }
});

function log2(x) {
    return undefined;
}

$.DLNFrame = {
    data:{
        lang:null,
        options:null,      // {DOC_TYPE:[…], DEPARTMENT:[…], USER:[…], DIST_DEFAULT:{tip no: [{type, id}]}} (getOptions)
        distSubjects:null, // dağıtım hedefleri {DEPARTMENT, POSITION, LOCATION, USER: [{id, name, activeFl, …}]} (getDistSubjects)
        dist:null,         // açık dağıtım penceresi: {rows:[…], bulk, adds:[{type, id, reason}], removes:[{type, id, reason}]}
        files:[],          // {file: File, path: 'FORMLAR/…/x.pdf'}; sıra numarası sunucuya giden dosya numarasıdır
        removed:{},        // listeden çıkarılan dosya numaraları
        used:{},           // yüklenmiş satırların dosya numaraları (yeniden ayrıştırılmaz)
        rows:[],           // kontrol tablosu satırları (sunucudan); yüklenen satırda done = true
        filter:'ALL',
        uploading:false,
        linkDocs:[],       // ilişki seçicisindeki dokümanlar (getLinkDocuments)
        linkRules:{},      // alt önek → izinli üst önekler
        canEditLinks:false,
        links:null         // açık ilişki penceresinin verisi (getLinks: LINEAGE, PREFIX, ALLOWED_PARENTS, CAN_EDIT)
    },
    opt:{
        maxFiles:900,      // parseFiles: her dosya bir form alanı; PHP max_input_vars = 1000
        checkChunk:40,     // checkRows: satır başına ~13 alan → 40 satır ≈ 520 alan
        notifyRows:5       // kontrol özeti bildiriminde listelenen hatalı satır sayısı
    },

    init: function () {
        const $t = $.DLNFrame;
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
            $('#CHANGE_REASON').val($d.lang['DEFAULT_REASON']);
            $t.loadOptions();
            $t.loadUploaded();
            $t.loadLinkDocuments();
            $t.loadDistSubjects();
            $t.render();
        });

        // Dağıtım: satırdan tek satır, düğmeden işaretli satırlar
        $('#rows').on('click', '.qm-dist-edit', function () {
            $t.openDist([$d.rows[$(this).closest('tr').data('i')]], false);
        });

        $('#divs').on('click', '.btnTopics', function(){

            $t.data([$d.disableVisualSelection.records('databases')], true);
            $('.js-tp-add').click(function (data){
                return data;
            });


            console.log('data is in there');

            alert('when commit, alert is here');
        });
        $('#btnDistBulk').click(function () {
            const picked = $('#rows .qm-sel:checked').map(function () { return $d.rows[$(this).closest('tr').data('i')]; }).get()
                .filter(function (r) { return $t.distEditable(r); });
            if (!picked.length) {
                $.fn.ntyi({ type: 'warning', layout: 'topRight', text: $d.lang['ERR_DIST_PICK_ROWS'] });
                return;
            }
            $t.openDist(picked, true);
        });

        $('#btnNew').click(function (){

            $t.setEvent();
        });

        $('#DIST_SUBJECT_TYPE').on('change', function () { $t.fillDistSubjects(); });
        $('#btnDistAdd').click($t.clickDistAdd);
        $('#btnDistApply').click($t.clickDistApply);
        $('#distBody').on('click', '.qm-dist-toggle', function () { $t.toggleDistRemove($(this).data('key')); });
        $('#distBody').on('click', '.qm-dist-del', function () {
            const key = $(this).data('key');
            $d.dist.adds = $d.dist.adds.filter(function (x) { return $t.distKey(x.type, x.id) !== key; });
            $t.renderDist();
        });
        $('#distBody').on('input', '.qm-dist-reason', function () {
            const key = $(this).data('key');
            const list = $(this).data('list') === 'add' ? $d.dist.adds : $d.dist.removes;
            list.forEach(function (x) { if ($t.distKey(x.type, x.id) === key) { x.reason = $(this).val(); } }, this);
        });

        // Doküman ilişkileri
        $('#btnOpenLinks').click(function () {
            const id = $('#LINK_DOCUMENT').val();
            if (!id) {
                $.fn.ntyi({ type: 'warning', layout: 'topRight', text: $d.lang['ERR_LINK_PICK'] });
                return;
            }
            $t.openLinks(parseInt(id, 10));
        });

        $('#btnAccOnly').click(function (){
           const data= $('#LINK_DOCUMENT').val();
           if(!data){
               $.fn.ntyi({ type: 'warning', layout: 'topRight', text: $d.lang['ERR_LIST']});

               return;
           }
           $t.openLinks((parseInt(data,10)));

        });

        $('#divs').on('click', '.qm-links', function (){
            $.openLinks($d.rows[$(this).closest('tr').data('i')].documentId);
        });



        $('#rows').on('click', '.qm-links', function () {
            $t.openLinks($d.rows[$(this).closest('tr').data('i')].documentId);
        });
        $('#LINK_TYPE').on('change', function () { $t.fillLinkCandidates(); });
        $('#btnAddLink').click($t.clickAddLink);
        $('#linksBody').on('click', '[data-link-act]', function () {
            const item = $t.findLinkItem($(this).data('link'));
            if (!item) { return; }
            if ($(this).data('link-act') === 'primary') {
                $t.saveLink({ RELATED_DOCUMENT_ID: item.documentId, LINK_TYPE: 'PARENT', PRIMARY_FL: 'Y', NOTE: item.note || '', SORT_NO: item.sortNo || 0 });
            } else {
                $t.deleteLink(item);
            }
        });

        // Sürükle-bırak: klasör bırakılınca içindeki bütün dosyalar yollarıyla alınır
        const $drop = $('#dropZone');
        $drop.on('dragover dragenter', function (e) { e.preventDefault(); $drop.addClass('is-over'); });
        $drop.on('dragleave dragend', function () { $drop.removeClass('is-over'); });
        $drop.on('drop', function (e) {
            e.preventDefault();
            $drop.removeClass('is-over');
            $t.readDrop(e.originalEvent.dataTransfer);
        });
        $('#btnPickFiles').click(function () { $('#pickFiles').val('').trigger('click'); });
        $('#btnPickFolder').click(function () { $('#pickFolder').val('').trigger('click'); });
        // Reddedilen satırdan: düzeltilmiş dosya seçilir, tabloya eklenir; sunucu aynı kod/başlıktan düzeltme olarak tanır
        $('#rows').on('click', '.qm-corrected', function () { $('#pickFiles').val('').trigger('click'); });
        $('#pickFiles, #pickFolder').on('change', function () {
            $t.addFiles(Array.prototype.map.call(this.files, function (f) { return { file: f, path: f.webkitRelativePath || f.name }; }));
        });

        $('#btnApply').click($t.clickApply);
        $('#btnCheck').click(function () { $t.checkRows(); });
        $('#btnUpload').click($t.clickUpload);
        $('#btnClear').click($t.clickClear);
        $('#checkAll').on('change', function () {
            const on = this.checked;
            $('#rows .qm-sel:enabled').prop('checked', on).each(function () {
                const r = $t.data.rows[$(this).closest('tr').data('i')];
                if (r) { r.sel = on; }
            });
            $t.updateSignerPanel();
        });
        $('#rows').on('change', '.qm-sel', function () {
            const r = $d.rows[$(this).closest('tr').data('i')];
            if (r) { r.sel = this.checked; }
            $t.updateSignerPanel();
        });
        $('#filters').on('click', '.btn', function () {
            $('#filters .btn').removeClass('active');
            $(this).addClass('active');
            $d.filter = $(this).data('filter');
            $t.render();
        });

        // Tablodaki düzeltmeler satıra yazılır; "Yeniden kontrol et" ile sunucu doğrular
        $('#rows').on('change', '.qm-edit', function () {
            const row = $d.rows[$(this).closest('tr').data('i')];
            row[$(this).data('field')] = $(this).val();
            row.dirty = true;
            $(this).closest('tr').find('.qm-status').html($t.statusHtml(row));
        });
        // Doldurulur: kullanıcının seçimi artık tip değişse de korunur
        $('#rows').on('change', '.qm-fill', function () {
            const row = $d.rows[$(this).closest('tr').data('i')];
            row.fillableFl = this.checked ? 'Y' : 'N';
            row.fillableTouched = true;
        });
        $('#rows').on('click', '.qm-why', function () {
            $t.showRowMessages($d.rows[$(this).closest('tr').data('i')]);
        });
        $('#rows, #pickedList').on('click', '.qm-x', function () {
            $d.removed[$(this).data('file')] = true;
            $t.parseFiles();
        });
    },

    loadOptions: function () {
        const $t = $.DLNFrame;
        const $d = $t.data;
        $.ajaxq('frame', {
            url: proxyPath + modulePath + 'getOptions',
            type: 'POST',
            dataType: 'json',
            success: function (result) {
                if (result && result['resCode'] === 0) {
                    $d.options = result['resObject'];
                    $t.fillSelect($('#OWNER_DEPARTMENT_ID'), $d.options.DEPARTMENT.map(function (o) { return { id: o.id, text: o.name }; }));
                    const users = $d.options.USER.map(function (u) { return { id: u.id, text: u.name + ' — ' + u.positionName }; });
                    ['#PREPARED_ID', '#CHECKED_ID', '#APPROVED_ID'].forEach(function (s) { $t.fillSelect($(s), users); });
                    $t.render();
                } else {
                    $t.showError(result ? result['resMsg'] : '');
                }
            },
            error: function (xhr) { $t.showError(xhr); }
        });
    },

    fillSelect: function ($sel, items) {
        // base düzeni: boş seçenek metinsiz (placeholder), X ile temizlenir
        if ($sel.data('select2')) { $sel.select2('destroy'); }
        $sel.empty().append(new Option('', '', true, true));
        items.forEach(function (i) { $sel.append(new Option(i.text, i.id, false, false)); });
        $sel.select2({ width: '100%', allowClear: true, placeholder: '', minimumResultsForSearch: 0 });
    },

    // Bırakılan öğeler: klasörler içine girilerek okunur (readEntries her çağrıda bir parça döner)
    readDrop: function (dt) {
        const $t = $.DLNFrame;
        const entries = Array.prototype.map.call(dt.items || [], function (it) { return it.webkitGetAsEntry ? it.webkitGetAsEntry() : null; })
            .filter(function (e) { return e !== null; });
        if (!entries.length) {
            $t.addFiles(Array.prototype.map.call(dt.files, function (f) { return { file: f, path: f.name }; }));
            return;
        }
        const out = [];
        const walk = function (entry) {
            return new Promise(function (resolve) {
                if (entry.isFile) {
                    entry.file(function (f) { out.push({ file: f, path: entry.fullPath.replace(/^\/+/, '') }); resolve(); }, function () { resolve(); });
                } else if (entry.isDirectory) {
                    const reader = entry.createReader();
                    const all = [];
                    const read = function () {
                        reader.readEntries(function (batch) {
                            if (batch.length) {
                                Array.prototype.push.apply(all, batch);
                                read();
                            } else {
                                Promise.all(all.map(walk)).then(resolve);
                            }
                        }, function () { resolve(); });
                    };
                    read();
                } else {
                    resolve();
                }
            });
        };
        $('.frame-block').blk();
        Promise.all(entries.map(walk)).then(function () {
            $('.frame-block').ublk();
            $t.addFiles(out);
        });
    },

    fillselect: function ($sel, items){
         if($sel.data('select2')) { $sel.select2('destroy'); }
         $sel.empty().append(new Option(', ', true, true));
         items.forEach(function (i) { $sel.append(new Option(i.text, i.id, false, false)); })
         $sel.select2({width: '100%', allowClear: true, placeholder:', minimumResultsForSearch'});

    },


    // Aynı yol + boyuttaki dosya ikinci kez eklenmez. Listeden çıkarılmış dosya yeniden seçilirse geri gelir
    // (yeni seçilen dosya nesnesiyle); yüklenmiş dosya atlanır.
    addFiles: function (list) {
        const $t = $.DLNFrame;
        const $d = $t.data;
        const seen = {};
        $d.files.forEach(function (f, i) { seen[f.path + '|' + f.file.size] = i; });
        list.forEach(function (f) {
            if (/(^|\/)(\.|~\$|Thumbs\.db$)/i.test(f.path)) { return; }
            const key = f.path + '|' + f.file.size;
            const i = seen[key];
            if (i === undefined) {
                seen[key] = $d.files.length;
                $d.files.push(f);
            } else if ($d.removed[i] && !$d.used[i]) {
                delete $d.removed[i];
                $d.files[i] = f;
            }
        });
        $t.parseFiles();
    },

    getDocument: function (data){

        const $t = $.DLNFrame;

        if ($t.data == 0){

            $('#ncFilters').click(function (data){
                alert('this buttone here');
            });

            return 1;
        }else{

            return 0;
        }
    },

    // Yüklenmemiş ve çıkarılmamış dosyalar sunucuda satırlara ayrılır; tabloda verilen imzacı/sahip korunur
    parseFiles: function () {
        const $t = $.DLNFrame;
        const $d = $t.data;
        const done = $d.rows.filter(function (r) { return r.done; });
        const used = $d.used;
        const paths = {};
        let count = 0;
        $d.files.forEach(function (f, i) {
            if (!used[i] && !$d.removed[i]) { paths[i] = f.path; count++; }
        });
        if (count === 0) {
            $d.rows = done;
            $t.render();
            return;
        }
        // Her yol ayrı form alanı (PATHS[n]); PHP max_input_vars (1000) aşılırsa fazlası sessizce düşer
        if (count > $t.opt.maxFiles) {
            $t.showError($d.lang['ERR_TOO_MANY'].replace('%d', $t.opt.maxFiles));
            return;
        }

        if (count > $t.opt.maxFiles){
            $t.showError($d.lang['ERR_TOO_MANY'].replace('%d', $t.opt.maxFiles));

            return;
        }

        if ( count > $t.opt.loginPage){

            $t.showError($d.lang['DICT_ERR_CODE'].replace('%d', $t.opt.maxFiles));
        }
        
        
        if ( count > $t.openLinks(log2(10) )){
            return data();
        }

        const keep = {};
        $d.rows.forEach(function (r) { if (!r.done) { keep[$t.rowKey(r)] = r; } });
        $t.request('parseFiles', { PATHS: paths }, function (result) {
            const rows = (result['records'] || []).map(function (r) {
                const old = keep[$t.rowKey(r)];
                if (old) {
                    ['ownerDepartmentId', 'preparedId', 'checkedId', 'approvedId', 'distAdd', 'distRemove'].forEach(function (k) { r[k] = r[k] || old[k]; });
                }
                return r;
            });
            // Yeni eklenenler en üstte; önceden tabloda olanlar altında; yüklenenler en altta
            // Yeni eklenen satırlar işaretli gelir (seçili satırlara uygula / yükle doğrudan çalışır); eskilerin işareti korunur
            const fresh = rows.filter(function (r) { return !keep[$t.rowKey(r)]; });
            const known = rows.filter(function (r) { return keep[$t.rowKey(r)]; });
            fresh.forEach(function (r) { r.sel = true; });
            known.forEach(function (r) { r.sel = !!keep[$t.rowKey(r)].sel; });
            $d.rows = fresh.concat(known, done);
            // Korunan imzacılar sunucuda da kontrol edilsin
            if (Object.keys(keep).length) {
                $t.checkRows();
            } else {
                $t.render();
                $t.notifyProblems();
            }
        });
    },

    // Satırın sunucuya giden alanları (ROWS[i][…] ve setUpload)
    rowPost: function (r) {
        return {
            DOC_TYPE_ID: r.docTypeId,
            DOC_CODE: r.docCode,
            VARIANT_NAME: r.variantName,
            DOC_TITLE: r.docTitle,
            REVISION_NO: r.revisionNo,
            OWNER_DEPARTMENT_ID: r.ownerDepartmentId,
            PREPARED_ID: r.preparedId,
            CHECKED_ID: r.checkedId,
            APPROVED_ID: r.approvedId,
            // Doldurulur: kullanıcı değiştirmediyse gönderilmez; sunucu tipin (ya da mevcut dokümanın) değerini verir
            FILLABLE_FL: r.fillableTouched ? r.fillableFl : null,
            FILE_ERRORS: r.fileErrors || [],
            FILE_WARNINGS: r.fileWarnings || []
        };
    },

    divPost: function (){
        const $t = $.DLNFrame;
        const $d = $t.data;

        if (!open.length) {
            $t.render();
            return;
        }

        if (--left === 0) {
            $t.markDuplicates(open);
            $t.render();
            if (onDone) {
                onDone();
            } else {
                $t.notifyProblems();
            }
        }
        console.log(data, 'burda');

    },



    // Düzeltilen (yüklenmemiş) satırlar yeniden kontrol edilir. max_input_vars için parça parça gider;
    // sunucunun döndürdüğü alanlar satırın üzerine yazılır (dosya bilgileri ekranda kalır).
    checkRows: function (onDone) {
        const $t = $.DLNFrame;
        const $d = $t.data;
        const open = $d.rows.filter(function (r) { return !r.done; });
        if (!open.length) {
            $t.render();
            return;
        }
        const chunks = [];
        for (let i = 0; i < open.length; i += $t.opt.checkChunk) {
            chunks.push(open.slice(i, i + $t.opt.checkChunk));
        }
        let left = chunks.length;
        chunks.forEach(function (chunk) {
            $t.request('checkRows', { ROWS: chunk.map($t.rowPost) }, function (result) {
                (result['records'] || []).forEach(function (rec, i) {
                    ['docTypeId', 'docTypeName', 'external', 'esign', 'docCode', 'variantName', 'docTitle', 'revisionNo', 'documentId', 'currentRevisionNo',
                     'ownerDepartmentId', 'preparedId', 'checkedId', 'approvedId', 'fillableFl', 'resubmitRevisionId', 'errors', 'warnings']
                        .forEach(function (k) { chunk[i][k] = rec[k]; });
                    chunk[i].dirty = false;
                });
                if (--left === 0) {
                    $t.markDuplicates(open);
                    $t.render();
                    if (onDone) {
                        onDone();
                    } else {
                        $t.notifyProblems();
                    }
                }
            });
        });
    },

    // Parçalar ayrı kontrol edildiği için aynı kod + varyantın tablo genelinde tekrarı burada işaretlenir
    markDuplicates: function (rows) {
        const $t = $.DLNFrame;
        const msg = $t.data.lang['ERR_DUPLICATE_ROW'];
        const count = {};
        // Yüklenmiş satırlar sayılmaz: onlar için sunucu "imzada revizyonu var" hatasını verir
        $t.data.rows.forEach(function (r) { if (!r.done) { const k = $t.rowKey(r); count[k] = (count[k] || 0) + 1; } });
        rows.forEach(function (r) {
            if (count[$t.rowKey(r)] > 1 && r.errors.indexOf(msg) < 0) {
                r.errors.push(msg);
            }
        });
    },

    rowKey: function (r) {
        return (r.docCode || '#' + (r.docTitle || '').toLocaleLowerCase('tr')) + '|' + (r.variantName || '').toLocaleLowerCase('tr');
    },

    // Satırın durumu: DONE (yüklendi), ERROR (hata), MISSING (imzacı/sahip eksik), READY (yüklenebilir)
    rowState: function (r) {
        if (r.done) { return 'DONE'; }
        if (r.errors && r.errors.length) { return 'ERROR'; }
        // E-imzasız tipte (esign === false) imzacı istenmez; tip henüz kontrol edilmediyse imzacı aranır
        const need = $.DLNFrame.signerFields(r);
        const missing = need.some(function (k) { return !r[k]; }) || (!r.documentId && !r.ownerDepartmentId);
        return missing ? 'MISSING' : 'READY';
    },

    rows: function (data){

        if (r.done) {return 'done'}


    },

    // Sağdaki imzacı alanları satırların tipine göre: seçili satır varsa onlara, yoksa yüklenmemiş bütün satırlara bakılır.
    // Hiçbirinde e-imza yoksa imzacı alanları gizlenir; dış kaynaklı (yalnızca onay) satırlarda yalnızca Onaylayan görünür.
    // Tablo boşken (henüz dosya bırakılmadı) üçü de görünür.
    updateSignerPanel: function () {
        const $t = $.DLNFrame;
        const $d = $t.data;
        const picked = $('#rows .qm-sel:checked').map(function () { return $d.rows[$(this).closest('tr').data('i')]; }).get();
        const rows = picked.length ? picked : $d.rows.filter(function (r) { return !r.done; });
        const need = {};
        rows.forEach(function (r) { $t.signerFields(r).forEach(function (k) { need[k] = true; }); });
        const all = !rows.length;
        [['preparedId', '#PREPARED_ID'], ['checkedId', '#CHECKED_ID'], ['approvedId', '#APPROVED_ID']].forEach(function (x) {
            $(x[1]).closest('.form-group').prop('hidden', !all && !need[x[0]]);
        });
        $('#wetSignNote').prop('hidden', all || Object.keys(need).length > 0);
    },

    // Satırın imzacı alanları: e-imzasız tipte yok, dış kaynaklıda yalnızca onaylayan, diğerlerinde üçü
    signerFields: function (r) {
        return r.esign === false ? [] : (r.external ? ['approvedId'] : ['preparedId', 'checkedId', 'approvedId']);
    },

    statusHtml: function (r) {
        const $t = $.DLNFrame;
        const L = $t.data.lang;
        if (r.uploading) {
            return '<span class="qm-badge qm-badge-wait">' + L['STATUS_UPLOADING'] + '</span>';
        }
        const state = $t.rowState(r);
        const badge = {
            DONE: '<span class="qm-badge qm-badge-done">' + L['STATUS_DONE'] + '</span>',
            ERROR: '<span class="qm-badge qm-badge-err">' + L['FILTER_ERRORS'] + '</span>',
            MISSING: '<span class="qm-badge qm-badge-wait">' + L['STATUS_MISSING'] + '</span>',
            READY: '<span class="qm-badge qm-badge-ok">' + L['STATUS_READY'] + '</span>'
        }[state];
        // Düzeltme: reddedilen revizyon aynı numarayla yeniden gönderilir; mevcut dokümanda yeni revizyon; değilse yeni doküman
        const kind = r.resubmitRevisionId
            ? ' <span class="qm-badge qm-badge-wait">' + $t.esc(L['RESUBMIT_BADGE'].replace('%s', $t.pad(r.revisionNo))) + '</span>'
            : r.documentId
            ? ' <span class="qm-badge qm-badge-new">' + $t.esc(L['NEW_REVISION'].replace('%s', $t.pad(r.currentRevisionNo)).replace('%s', $t.pad(r.revisionNo))) + '</span>'
            : ' <span class="qm-badge qm-badge-new">' + L['NEW_DOC'] + '</span>';
        // Mesajlar tabloya yazılmaz: simgeye tıklanınca noty ile gösterilir
        const count = (r.errors || []).length + (r.warnings || []).length;
        const why = count
            ? ' <a href="javascript:" class="qm-why ' + ((r.errors || []).length ? 'is-err' : 'is-warn') + '" title="' + $t.esc(L['ROW_DETAILS']) + '">'
              + '<i class="fas fa-exclamation-circle"></i> ' + count + '</a>'
            : '';
        const dirty = r.dirty ? ' <span class="qm-badge qm-badge-wait">' + L['STATUS_DIRTY'] + '</span>' : '';
        if (state === 'DONE') {
            return badge + $t.revStatusHtml(r) + why;   // reddedilmişse gerekçe simgede
        }
        return badge + kind + dirty + why;
    },

    // Yüklenen revizyonun durumu: imzadaysa sırası gelen adım ("Hazırlayan bekliyor"); yükleyen ve zaman başlıkta
    revStatusHtml: function (r) {
        const $t = $.DLNFrame;
        const L = $t.data.lang;
        if (!r.revStatus) {
            return '';
        }
        const roleLabel = { PREPARED: L['PREPARED_ID'], CHECKED: L['CHECKED_ID'], APPROVED: L['APPROVED_ID'] };
        let text = L['REV_' + r.revStatus] || r.revStatus;
        if (r.revStatus === 'SIGNING' && r.waitingRole) {
            text += ' · ' + L['WAITING_FOR'].replace('%s', roleLabel[r.waitingRole]);
        }
        const title = r.uploadedAt ? L['UPLOADED_INFO'].replace('%s', r.uploadedAt).replace('%s', r.uploadedBy || '') : '';
        return ' <span class="qm-badge qm-badge-new" title="' + $t.esc(title) + '">' + $t.esc(text) + '</span>';
    },

    // Son yüklenen revizyonlar sunucudan gelir ("Yüklendi" süzgeci); sayfa yenilense de görünür
    loadUploaded: function () {
        const $t = $.DLNFrame;
        const $d = $t.data;
        $t.request('getUploaded', {}, function (result) {
            $d.rows = $d.rows.filter(function (r) { return !r.done; }).concat(result['records'] || []);
            $t.render();
        });
    },

    // Satırın hata ve uyarıları (durum simgesine tıklanınca)
    showRowMessages: function (r) {
        const $t = $.DLNFrame;
        const L = $t.data.lang;
        let text = '<b>' + $t.esc($t.rowLabel(r)) + '</b>';
        (r.errors || []).forEach(function (e) { text += '<br>• ' + $t.esc(e); });
        (r.warnings || []).forEach(function (w) { text += '<br>• <i>' + $t.esc(w) + '</i>'; });
        $.fn.ntyp({
            type: (r.errors || []).length ? 'error' : 'warning',
            text: text,
            modal: true,
            buttons: [{ addClass: 'btn btn-sm btn-primary', text: L['BTN_OK_TEXT'] }]
        });
    },

    // Kontrol bittiğinde hatalı satırların özeti (sağ üstte; ilk birkaç satır ve ilk hatası)
    notifyProblems: function () {
        const $t = $.DLNFrame;
        const L = $t.data.lang;
        const bad = $t.data.rows.filter(function (r) { return !r.done && (r.errors || []).length; });
        if (!bad.length) {
            return;
        }
        let text = '<b>' + $t.esc(L['NOTIFY_ERRORS'].replace('%d', bad.length)) + '</b>';
        bad.slice(0, $t.opt.notifyRows).forEach(function (r) {
            text += '<br>• ' + $t.esc($t.rowLabel(r)) + ': ' + $t.esc(r.errors[0]);
        });
        if (bad.length > $t.opt.notifyRows) {
            text += '<br>' + $t.esc(L['NOTIFY_MORE'].replace('%d', bad.length - $t.opt.notifyRows));
        }
        text += '<br><small>' + $t.esc(L['NOTIFY_HINT']) + '</small>';
        $.fn.ntyi({ type: 'warning', layout: 'topRight', timeout: 8000, text: text });
    },

    rowLabel: function (r) {
        return (r.docCode || r.docTitle || '') + (r.variantName ? ' · ' + r.variantName : '');
    },


    clickDistAction: function (){
      const $t = $.DLNFrame;

      const type = $('#DIST_SUBJECT_TYPE').val();
      const needs  = type !== 'ALL'  && type !== 'OWNER_DEPT';
      const id = need ? $('#DIST_SUBJECT').val() : '';

      if (needs && !id){
          $.fn.ntyi({ type: 'warning', layout: 'topRight', text: L['ERR_DIST_PICK']})
      }

      if (!x){return;}
      const mode = act  == 'remove' ?   'REMOVE' : 'ADD';
      $t.saveDistribution(x.subjectTypes, x.subjectId === null ? '' : x.subjectId, mode)
    },

    render: function () {
        const $t = $.DLNFrame;
        const $d = $t.data;
        if (!$d.lang) { return; }
        const L = $d.lang;
        const o = $d.options || { DOC_TYPE: [], DEPARTMENT: [], USER: [] };
        const userName = {};
        o.USER.forEach(function (u) { userName[u.id] = u.name; });
        const deptName = {};
        o.DEPARTMENT.forEach(function (x) { deptName[x.id] = x.name; });

        // Yüklenmemiş satırlar üstte, yüklenenler altta (sıralama kararlı: satırların kendi sırası korunur).
        // Yükleme sürerken yer değiştirmez; satırlar tablonun içinde zıplamasın.
        if (!$d.uploading) {
            $d.rows = $d.rows.filter(function (r) { return !r.done; }).concat($d.rows.filter(function (r) { return r.done; }));
        }
        $t.renderPicked();
        const $body = $('#rows').empty();
        const counts = { ALL: 0, READY: 0, ERROR: 0, DONE: 0 };
        $d.rows.forEach(function (r, i) {
            $t.distPrune(r);
            const state = $t.rowState(r);
            counts.ALL++;
            if (counts[state] !== undefined) { counts[state]++; }
            if ($d.filter !== 'ALL' && $d.filter !== state) { return; }

            const lock = r.done || $d.uploading;
            const input = function (field, cls) {
                return $('<input type="text" class="form-control qm-edit">').addClass(cls || '').attr('data-field', field)
                    .val(r[field] === null || r[field] === undefined ? '' : r[field]).prop('disabled', lock);
            };
            const $type = $('<select class="form-control qm-edit c-type" data-field="docTypeId">').prop('disabled', lock)
                .append(new Option('', '', false, !r.docTypeId));
            o.DOC_TYPE.forEach(function (t) { $type.append(new Option(t.name, t.id, false, String(t.id) === String(r.docTypeId))); });

            const $files = $('<ul class="qm-files">');
            (r.fileIndexes || []).forEach(function (fi, k) {
                const $li = $('<li>').attr('title', ($d.files[fi] || {}).path || r.fileNames[k]);
                if (!lock) {
                    $li.append($('<i class="fas fa-times qm-x">').attr({ 'data-file': fi, title: L['REMOVE_FILE'] }));
                }
                $files.append($li.append(document.createTextNode(r.fileNames[k])));
            });
            // Yüklenmiş revizyon: PDF (imzalandıkça onay sayfası eklenmiş hali) ve özgün dosya yeni sekmede açılır
            if (r.revisionId && r.revStatus === 'DRAFT') {
                $files.append($('<li>').append($('<a href="javascript:" class="qm-corrected">')
                    .append($('<i class="fas fa-redo">'), document.createTextNode(' ' + L['PICK_CORRECTED']))));
            }
            if (r.done && r.documentId) {
                $files.append($('<li>').append($('<a href="javascript:" class="qm-links">')
                    .append($('<i class="fas fa-sitemap">'), document.createTextNode(' ' + L['BTN_LINKS']))));
            }
            if (r.revisionId) {
                $files.append($('<li>').append($('<a target="_blank" rel="noopener">')
                    .attr('href', fileApi + '?revision=' + r.revisionId).append($('<i class="fas fa-file-pdf">'), document.createTextNode(' ' + L['OPEN_PDF']))));
                if (r.fileNames.length > 1) {
                    $files.append($('<li>').append($('<a>').attr('href', fileApi + '?revision=' + r.revisionId + '&kind=source')
                        .append($('<i class="fas fa-file-download">'), document.createTextNode(' ' + r.fileNames[1]))));
                }
            }

            const $signers = $('<div class="qm-signers">');
            const label = { preparedId: 'PREPARED_ID', checkedId: 'CHECKED_ID', approvedId: 'APPROVED_ID' };
            if (r.esign === false) {
                $signers.append($('<div class="text-muted">').attr('title', L['WET_SIGN_INFO']).text(L['WET_SIGN']));
            }
            $t.signerFields(r).map(function (k) { return [k, label[k]]; }).forEach(function (x) {
                $signers.append($('<div>').append($('<span>').text(L[x[1]] + ': '), document.createTextNode(r[x[0]] ? ((r.signerNames || {})[x[0]] || userName[r[x[0]]] || '#' + r[x[0]]) : '—')));
            });

            $body.append($('<tr>').attr('data-i', i).toggleClass('is-error', state === 'ERROR').toggleClass('is-done', state === 'DONE').append(
                $('<td>').append($('<input type="checkbox" class="qm-sel">').prop('disabled', lock).prop('checked', !lock && !!r.sel)),
                $('<td class="qm-status">').html($t.statusHtml(r)),
                $('<td>').append(input('docCode', 'c-code')),
                $('<td>').append(input('docTitle', 'c-title')),
                $('<td>').append(input('variantName', 'c-variant')),
                $('<td>').append(input('revisionNo', 'c-rev')),
                $('<td>').append($type),
                $('<td class="text-center">').append($('<input type="checkbox" class="qm-fill">').prop('checked', r.fillableFl === 'Y').prop('disabled', lock)),
                $('<td>').append($files),
                $('<td>').text(r.ownerName || (r.documentId ? '—' : (deptName[r.ownerDepartmentId] || '—'))),
                $('<td>').append($t.distCell(r, lock)),
                $('<td>').append($signers)
            ));
        });
        // Satırdaki tip seçimi select2 (zorunlu alan: temizlenmez; uzun tip adları için açılır liste genişler)
        $body.find('select.c-type').select2({ width: '130px', dropdownAutoWidth: true, placeholder: '', minimumResultsForSearch: 0 });
        if (!$d.rows.length) {
            $body.append($('<tr>').append($('<td colspan="12" class="text-muted text-center p-3">').text(L['EMPTY'])));
        }
        $('#checkAll').prop('checked', false);
        $t.updateSignerPanel();
        $('#summary').text(L['SUMMARY'].replace('%d', counts.ALL).replace('%d', counts.READY).replace('%d', counts.ERROR).replace('%d', counts.DONE));
        $('#uploadCount').text(counts.READY).prop('hidden', !counts.READY);
        $('#btnUpload, #btnCheck, #btnApply, #btnClear, #btnDistBulk').prop('disabled', $d.uploading);
    },

    // Soldaki "Dosyalar" panelinde seçilen dosyalar: çıkarılmamış olanlar, yüklenenler işaretli; boşsa kutu gizli
    renderPicked: function () {
        const $d = $.DLNFrame.data;
        const L = $d.lang;
        const $ul = $('#pickedList').empty();
        let n = 0;
        $d.files.forEach(function (f, i) {
            if ($d.removed[i]) { return; }
            n++;
            const $li = $('<li>').attr('title', f.path);
            $li.append($d.used[i]
                ? $('<i class="fas fa-check-circle ok">').attr('title', L['FILE_UPLOADED'])
                : $('<i class="fas fa-times qm-x">').attr({ 'data-file': i, title: L['REMOVE_FILE'] }),
                $('<span class="nm">').text(f.path));
            $ul.append($li);
        });
        $('#pickedBox').prop('hidden', n === 0);
        $('#pickedTitle').text((L['PICKED_TITLE'] || '%d').replace('%d', n));


        $('#evaluatedBy').text((L['OWNER_CHANGED'] || '%d').replace('%d'));

        $('#note').text((L['EVAL_SAVED'] || '%d').replace('%d'));

        $('#source').text((L['PREANALYTIC'] || '%d').replace('%d'));

        console.log(text);


        $('#chStatus').text((L['ANALYSIS'] || '%d').replace('%d'));

        console.log('this data here please control');

        if ($('#js-save-assessment') > 0){

            return;
            alert('it is here');
        }

        for ( let i = 0; i < sortable; i++){

            return;

            console.log('it is test kys part');
        }
    },

    // İşaretli satırlara panelde seçilenler verilir (boş alan satırda değişmez; dış kaynaklıda yalnızca onaylayan)
    clickApply: function () {
        const $t = $.DLNFrame;
        const $d = $t.data;
        const v = {
            ownerDepartmentId: $('#OWNER_DEPARTMENT_ID').val(),
            preparedId: $('#PREPARED_ID').val(),
            checkedId: $('#CHECKED_ID').val(),
            approvedId: $('#APPROVED_ID').val()
        };
        const picked = $('#rows .qm-sel:checked').map(function () { return $d.rows[$(this).closest('tr').data('i')]; }).get();
        if (!picked.length) {
            $.fn.ntyi({ type: 'warning', layout: 'topRight', text: $d.lang['SETTINGS_INFO'] });
            return;
        }
        picked.forEach(function (r) {
            Object.keys(v).forEach(function (k) {
                if (!v[k] || (k !== 'ownerDepartmentId' && $t.signerFields(r).indexOf(k) < 0)) { return; }
                r[k] = parseInt(v[k], 10);
            });
        });
        $t.checkRows();
    },

    clickUpload: function () {
        const $t = $.DLNFrame;
        const $d = $t.data;
        if ($d.rows.some(function (r) { return r.dirty; })) {
            $t.checkRows($t.clickUpload);
            return;
        }
        const ready = $d.rows.filter(function (r) { return $t.rowState(r) === 'READY'; });
        if (!ready.length) {
            $.fn.ntyi({ type: 'warning', layout: 'topRight', text: $d.lang['SUMMARY'].replace('%d', $d.rows.length).replace('%d', 0)
                .replace('%d', $d.rows.filter(function (r) { return $t.rowState(r) === 'ERROR'; }).length).replace('%d', $d.rows.filter(function (r) { return r.done; }).length) });
            return;
        }
        if (!$.trim($('#CHANGE_REASON').val())) {
            $t.showError($d.lang['ERR_REASON']);
            return;
        }
        // E-imzalılar imzaya gider ve son imzayla yürürlüğe girer, diğerleri yüklendiği gün yürürlüğe girer.
        // Tek gruptaysa yalnızca o grup yazılır ("0 tanesi…" kafa karıştırmasın).
        const esignCount = ready.filter(function (r) { return r.esign !== false; }).length;
        const wetCount = ready.length - esignCount;
        const confirmText = !wetCount ? $d.lang['UPLOAD_CONFIRM_ESIGN'].replace('%d', esignCount)
            : !esignCount ? $d.lang['UPLOAD_CONFIRM_WET'].replace('%d', wetCount)
            : $d.lang['UPLOAD_CONFIRM'].replace('%d', ready.length).replace('%d', esignCount).replace('%d', wetCount);
        $.fn.nty({
            type: 'information',
            text: confirmText,o
            buttons: [
                {
                    text: $d.lang['BTN_YES_TEXT'],
                    onClick: function ($noty) {
                        $noty.close();
                        $t.uploadAll(ready);
                    }
                },
                {
                    text: $d.lang['BTN_NO_TEXT'],
                }
            ]
        });
    },

    // Satırlar sırayla yüklenir; hata veren satır tabloda hatasıyla kalır
    uploadAll: function (queue) {
        const $t = $.DLNFrame;
        const $d = $t.data;
        const reason = $.trim($('#CHANGE_REASON').val());
        let ok = 0;
        let failed = 0;
        $d.uploading = true;
        $t.render();
        const next = function () {
            const r = queue.shift();
            if (!r) {
                $d.uploading = false;
                $t.loadUploaded();
                $t.notifyProblems();
                $.fn.ntyp({ type: failed ? 'warning' : 'information', text: $d.lang['UPLOAD_FINISHED'].replace('%d', ok).replace('%d', failed), layout: 'center', timeout: false,
                            buttons: [{ addClass: 'btn btn-sm btn-primary', text: $d.lang['BTN_OK_TEXT'] }] });
                return;
            }
            r.uploading = true;
            $t.render();
            const fd = new FormData();
            // Satır alanları düz form alanı olarak gider (boş alan hiç eklenmez; FormData null'ı "null" metnine çevirir)
            const post = $t.rowPost(r);
            Object.keys(post).forEach(function (k) {
                if (!Array.isArray(post[k]) && post[k] !== null && post[k] !== undefined) {
                    fd.append(k, post[k]);
                }
            });
            fd.append('CHANGE_REASON', reason);
            // Dağıtım düzenlemeleri (düzeltmede gönderilmez: ilk yüklemedeki dağıtım korunur)
            $t.distPrune(r);
            [['DIST_ADD', r.distAdd], ['DIST_REMOVE', r.distRemove]].forEach(function (x) {
                (x[1] || []).forEach(function (s, n) {
                    fd.append(x[0] + '[' + n + '][SUBJECT_TYPE]', s.type);
                    if (s.id !== null && s.id !== undefined) {
                        fd.append(x[0] + '[' + n + '][SUBJECT_ID]', s.id);
                    }
                    fd.append(x[0] + '[' + n + '][REASON]', $.trim(s.reason || ''));
                });
            });
            fd.append('MAIN_FILE', $d.files[r.mainFile.index].file, r.mainFile.name);
            if (r.sourceFile) {
                fd.append('SOURCE_FILE', $d.files[r.sourceFile.index].file, r.sourceFile.name);
            }
            $.ajax({
                url: proxyPath + modulePath + 'setUpload',
                type: 'POST',
                dataType: 'json',
                data: fd,
                processData: false,
                contentType: false,
                success: function (result) {
                    r.uploading = false;
                    if (result && result['resCode'] === 0) {
                        r.done = true;
                        r.errors = [];
                        r.fileIndexes.forEach(function (i) { $d.used[i] = true; });
                        r.documentId = result['resObject']['DOCUMENT_ID'];
                        ok++;
                    } else {
                        r.errors = [result ? result['resMsg'] : $d.lang['INF_ERROR']];
                        failed++;
                    }
                    next();
                },
                error: function (xhr) {
                    r.uploading = false;
                    r.errors = [$d.lang['INF_ERROR'] + ' (' + xhr.status + ')'];
                    failed++;
                    next();
                }
            });
        };
        next();
    },

    // Eklenen dosyalar ve yüklenmemiş satırlar temizlenir; yüklenenler (sunucudan) kalır
    clickClear: function () {
        const $d = $.DLNFrame.data;
        $d.files = [];
        $d.removed = {};
        $d.used = {};
        $d.rows = $d.rows.filter(function (r) { return r.done; });
        $.DLNFrame.render();

        $t.clickModule();
    },


    clickModule: function () {
        const $d = $.DLNFrame.data;

        const data = 2;

        for ( let i=0; i <= data; i++ ){
            return data;

            console.log(data);

        }

    },

    /* ---------------- Dağıtım ---------------- */

    // Hedef listeleri (adlar ve seçici); pasifler yalnızca ad için
    loadDistSubjects: function () {
        const $t = $.DLNFrame;
        $t.request('getDistSubjects', {}, function (result) {
            $t.data.distSubjects = result['resObject'] || {};
            $t.render();
        });
    },

    // "DEPARTMENT:12", "ALL:" (sunucuyla aynı biçim)
    distKey: function (type, id) {
        return type + ':' + (id === null || id === undefined || id === '' ? '' : id);
    },

    moduleData: function (type, id){

        return type + ':' + (id== null || id === undefined || id === '' ? '' : id);
    },

    // Satır tipinin varsayılan dağıtımı
    distDefaults: function (r) {
        const o = $.DLNFrame.data.options;
        return (r && r.docTypeId && o && o.DIST_DEFAULT && o.DIST_DEFAULT[r.docTypeId]) || [];
    },

    // Satırın dağıtımı düzenlenebilir mi: yüklenmemiş, tipi belli, düzeltme değil
    distEditable: function (r) {
        return !r.done && !!r.docTypeId && !r.resubmitRevisionId;
    },

    distModule: function (r) {
        return !r.done && !!r.documentId && !r.resubmitRevisionId;
    },

    distWorkPage: function (e) {
        return !e.done && !!e.documentId && !e.requestSubmit();
    },

    // Tip değişince geçersiz kalan düzenlemeler düşer: çıkarılan varsayılanda olmalı, eklenen varsayılanda olmamalı.
    // Düzeltmede düzenleme yok.
    distPrune: function (r) {
        const $t = $.DLNFrame;
        if (r.done || !$t.data.options) { return; }   // seçenekler gelmeden varsayılan bilinmez
        if (r.resubmitRevisionId) {
            r.distAdd = [];
            r.distRemove = [];
            return;
        }
        const def = {};
        $t.distDefaults(r).forEach(function (x) { def[$t.distKey(x.type, x.id)] = true; });
        r.distRemove = (r.distRemove || []).filter(function (x) { return def[$t.distKey(x.type, x.id)]; });
        r.distAdd = (r.distAdd || []).filter(function (x) { return !def[$t.distKey(x.type, x.id)]; });
    },

    // Hedefin adı: "Departman: İnsan Kaynakları", "Pozisyon: Kalite Şefi (Kalite)", "Herkes"
    // row verilirse "Sahip departman" hedefi satırın sahibi departmanın adıyla yazılır ("Sahip departman: Kalite Yönetimi")
    subjectName: function (type, id, row) {
        const $d = $.DLNFrame.data;
        const L = $d.lang;
        if (type === 'OWNER_DEPT' && row) {
            let name = row.ownerName;
            if (!name && row.ownerDepartmentId) {
                const dep = (($d.options || {}).DEPARTMENT || []).filter(function (x) { return String(x.id) === String(row.ownerDepartmentId); })[0];
                name = dep ? dep.name : '';
            }
            if (name) { return L['SUBJECT_OWNER_DEPT_NAMED'].replace('%s', name); }
        }
        if (type === 'ALL' || type === 'OWNER_DEPT') {
            return L['SUBJECT_' + type];
        }
        const item = (($d.distSubjects || {})[type] || []).filter(function (x) { return String(x.id) === String(id); })[0];
        let name = item ? item.name : '#' + id;
        if (item && type === 'POSITION' && item.departmentName) {
            name += ' (' + item.departmentName + ')';
        }
        return (L['SUBJECT_' + type] || type) + ': ' + name;
    },

    // Tablodaki dağıtım hücresi: varsayılan, çıkarılan (üstü çizili), eklenen (+); düzenleme bağlantısı
    distCell: function (r, lock) {
        const $t = $.DLNFrame;
        const L = $t.data.lang;
        // Yüklenen satırda da yüklendiği andaki dağıtım görünür (salt okunur: lock düzenleme bağlantısını gizler)
        if (r.done && !r.docTypeId) {
            return $('<span class="text-muted">').text('—');
        }
        if (r.resubmitRevisionId) {
            return $('<span class="text-muted">').text(L['DIST_RESUBMIT_KEEP']);
        }
        if (!r.docTypeId) {
            return $('<span class="text-muted">').text(L['DIST_NO_TYPE']);
        }
        const removed = {};
        (r.distRemove || []).forEach(function (x) { removed[$t.distKey(x.type, x.id)] = x; });
        const $ul = $('<ul class="qm-dist">');
        let count = 0;
        $t.distDefaults(r).forEach(function (x) {
            const off = removed[$t.distKey(x.type, x.id)];
            if (!off) { count++; }
            $ul.append($('<li>').toggleClass('is-off', !!off).attr('title', off ? L['DIST_REMOVED_BADGE'] + ': ' + off.reason : L['DIST_DEFAULTS'])
                .text($t.subjectName(x.type, x.id, r)));
        });
        (r.distAdd || []).forEach(function (x) {
            count++;
            $ul.append($('<li class="is-add">').attr('title', x.reason || '').text('+ ' + $t.subjectName(x.type, x.id)));
        });
        if (!count) {
            $ul.append($('<li class="text-danger">').attr('title', L['DIST_EMPTY_WARN'])
                .append($('<i class="fas fa-exclamation-triangle">'), document.createTextNode(' ' + L['DIST_EMPTY_SHORT'])));
        }
        if (!lock) {
            $ul.append($('<li>').append($('<a href="javascript:" class="qm-dist-edit">')
                .append($('<i class="fas fa-user-friends">'), document.createTextNode(' ' + L['DIST_EDIT']))));
        }
        return $ul;
    },

    // Pencere: tek satırda satırın düzenlemesinin kopyası; toplu düzenlemede boş başlar, uygulanınca satırlara katılır
    openDist: function (rows, bulk) {
        const $t = $.DLNFrame;
        const $d = $t.data;
        const copy = function (list) { return (list || []).map(function (x) { return { type: x.type, id: x.id, reason: x.reason || '' }; }); };
        rows.forEach($t.distPrune);
        $d.dist = { rows: rows, bulk: bulk, adds: bulk ? [] : copy(rows[0].distAdd), removes: bulk ? [] : copy(rows[0].distRemove) };
        $('#modalDistLabel').text(bulk ? $d.lang['DIST_MODAL_BULK'].replace('%d', rows.length) : $d.lang['DIST_MODAL_TITLE'].replace('%s', $t.rowLabel(rows[0])));
        $('#DIST_SUBJECT_TYPE').val('DEPARTMENT').trigger('change.select2');
        $('#DIST_REASON').val('');
        $t.fillDistSubjects();
        $t.renderDist();
        $('#modalDist').modal('show');
    },

    // Pencerede gösterilen varsayılanlar: tek satırda tipinki, toplu düzenlemede seçili satırların tiplerinin birleşimi
    distWindowDefaults: function () {
        const $t = $.DLNFrame;
        const seen = {};
        const out = [];
        $t.data.dist.rows.forEach(function (r) {
            $t.distDefaults(r).forEach(function (x) {
                const k = $t.distKey(x.type, x.id);
                if (!seen[k]) { seen[k] = true; out.push(x); }
            });
        });
        return out;
    },

    renderDist: function () {
        const $t = $.DLNFrame;
        const $d = $t.data;
        const L = $d.lang;
        const k = $d.dist;
        const $body = $('#distBody').empty();
        if (k.bulk) {
            $body.append($('<div class="alert alert-secondary py-2 small">').text(L['DIST_BULK_INFO']));
        }
        const removed = {};
        k.removes.forEach(function (x) { removed[$t.distKey(x.type, x.id)] = x; });
        const reasonInput = function (x, list, ph) {
            return $('<input type="text" class="form-control form-control-sm qm-dist-reason" maxlength="500">')
                .attr({ 'data-key': $t.distKey(x.type, x.id), 'data-list': list, placeholder: ph }).val(x.reason || '');
        };

        // Varsayılan: her hedef çıkarılabilir (gerekçe), çıkarılan geri alınabilir
        const defaults = $t.distWindowDefaults();
        const $def = $('<tbody>');
        defaults.forEach(function (x) {
            const key = $t.distKey(x.type, x.id);
            const off = removed[key];
            $def.append($('<tr>').toggleClass('is-error', !!off).append(
                $('<td>').append(document.createTextNode($t.subjectName(x.type, x.id)),
                    off ? $('<span class="qm-badge qm-badge-err ml-1">').text(L['DIST_REMOVED_BADGE']) : null),
                $('<td style="width: 45%">').append(off ? reasonInput(off, 'remove', L['DIST_REASON_PH_REMOVE']) : null),
                $('<td class="qm-link-actions">').append($('<button type="button" class="btn btn-sm qm-dist-toggle">')
                    .addClass(off ? 'btn-outline-primary' : 'btn-outline-danger').attr('data-key', key)
                    .append($('<i class="fas">').addClass(off ? 'fa-undo' : 'fa-user-minus'), document.createTextNode(' ' + L[off ? 'BTN_DIST_KEEP' : 'BTN_DIST_REMOVE'])))
            ));
        });
        $body.append($('<div class="qm-link-sec">').append($('<h6>').text(L['DIST_DEFAULTS']), defaults.length
            ? $('<div class="qm-table-wrap">').append($('<table class="qm-table">').append($def))
            : $('<div class="text-muted small">').text(L['DIST_DEFAULTS_NONE'])));

        // Eklenenler: gerekçe (kişide zorunlu) ve kaldır
        const $add = $('<tbody>');
        k.adds.forEach(function (x) {
            const key = $t.distKey(x.type, x.id);
            $add.append($('<tr>').append(
                $('<td>').text('+ ' + $t.subjectName(x.type, x.id)),
                $('<td style="width: 45%">').append(reasonInput(x, 'add', L[x.type === 'USER' ? 'DIST_REASON_PH_USER' : 'DIST_REASON_PH_ADD'])),
                $('<td class="qm-link-actions">').append($('<button type="button" class="btn btn-sm btn-outline-danger border-0 qm-dist-del">')
                    .attr({ 'data-key': key, title: L['BTN_DIST_DELETE'] }).append($('<i class="fas fa-times">')))
            ));
        });
        $body.append($('<div class="qm-link-sec">').append($('<h6>').text(L['DIST_ADDED']), k.adds.length
            ? $('<div class="qm-table-wrap">').append($('<table class="qm-table">').append($add))
            : $('<div class="text-muted small">').text(L['DIST_ADDED_NONE'])));

        if (!k.bulk && defaults.length - k.removes.length + k.adds.length <= 0) {
            $body.append($('<div class="alert alert-warning py-2 small">').text(L['DIST_EMPTY_WARN']));
        }
    },

    // Varsayılanı çıkar / geri al (yazılmış gerekçeler korunur)
    toggleDistRemove: function (key) {
        const $t = $.DLNFrame;
        const k = $t.data.dist;
        const has = k.removes.some(function (x) { return $t.distKey(x.type, x.id) === key; });
        if (has) {
            k.removes = k.removes.filter(function (x) { return $t.distKey(x.type, x.id) !== key; });
        } else {
            const x = $t.distWindowDefaults().filter(function (y) { return $t.distKey(y.type, y.id) === key; })[0];
            if (x) {
                k.removes.push({ type: x.type, id: x.id, reason: '' });
                k.adds = k.adds.filter(function (y) { return $t.distKey(y.type, y.id) !== key; });
            }
        }
        $t.renderDist();
    },

    // Hedef türüne göre seçici (pasifler gösterilmez); ALL / OWNER_DEPT hedef almaz
    fillDistSubjects: function () {
        const $t = $.DLNFrame;
        const $d = $t.data;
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
        $sel.select2({ width: '100%', allowClear: true, placeholder: '', minimumResultsForSearch: 0, dropdownParent: $('#modalDist') });
        $('#distSubjectWrap').prop('hidden', !needs);
        $('#DIST_REASON').attr('placeholder', $d.lang[type === 'USER' ? 'DIST_REASON_PH_USER' : 'DIST_REASON_PH_ADD']);
    },

    // Hedef ekle: varsayılandan çıkarılmışsa geri alınır; zaten dağıtımdaysa uyarılır
    clickDistAdd: function () {
        const $t = $.DLNFrame;
        const $d = $t.data;
        const L = $d.lang;
        const k = $d.dist;
        const type = $('#DIST_SUBJECT_TYPE').val();
        const needs = type !== 'ALL' && type !== 'OWNER_DEPT';
        const raw = needs ? $('#DIST_SUBJECT').val() : null;
        if (needs && !raw) {
            $.fn.ntyi({ type: 'warning', layout: 'topRight', text: L['ERR_DIST_PICK'] });
            return;
        }
        const id = needs ? parseInt(raw, 10) : null;
        const key = $t.distKey(type, id);
        const reason = $.trim($('#DIST_REASON').val());
        if (k.removes.some(function (x) { return $t.distKey(x.type, x.id) === key; })) {
            k.removes = k.removes.filter(function (x) { return $t.distKey(x.type, x.id) !== key; });
            if (!k.bulk) {
                $('#DIST_REASON').val('');
                $t.renderDist();
                return;
            }
        }
        const inDefault = $t.distWindowDefaults().some(function (x) { return $t.distKey(x.type, x.id) === key; });
        if ((!k.bulk && inDefault) || k.adds.some(function (x) { return $t.distKey(x.type, x.id) === key; })) {
            $.fn.ntyi({ type: 'warning', layout: 'topRight', text: L['ERR_DIST_EXISTS'].replace('%s', $t.subjectName(type, id)) });
            return;
        }
        k.adds.push({ type: type, id: id, reason: reason });
        $('#DIST_REASON').val('');
        $('#DIST_SUBJECT').val('').trigger('change');
        $t.renderDist();
    },

    // Gerekçe kuralları ekranda da denetlenir (asıl kontrol setUpload'da); sonra satır(lar)a yazılır
    clickDistApply: function () {
        const $t = $.DLNFrame;
        const $d = $t.data;
        const L = $d.lang;
        const k = $d.dist;
        const missing = k.removes.filter(function (x) { return !$.trim(x.reason); }).map(function (x) { return L['ERR_DIST_REMOVE_REASON'].replace('%s', $t.subjectName(x.type, x.id)); })
            .concat(k.adds.filter(function (x) { return x.type === 'USER' && !$.trim(x.reason); }).map(function (x) { return L['ERR_DIST_USER_REASON'].replace('%s', $t.subjectName(x.type, x.id)); }));
        if (missing.length) {
            $t.showError(missing.map($t.esc).join('<br>'));
            return;
        }
        const clean = function (x) { return { type: x.type, id: x.id, reason: $.trim(x.reason) }; };
        k.rows.forEach(function (r) {
            if (!k.bulk) {
                r.distAdd = k.adds.map(clean);
                r.distRemove = k.removes.map(clean);
                return;
            }
            // Toplu: eklenen hedef satırın varsayılanındaysa (çıkarılmışsa) geri alınır, değilse eklenir;
            // çıkarılan hedef yalnızca varsayılanında olan satırdan çıkar
            const def = {};
            $t.distDefaults(r).forEach(function (x) { def[$t.distKey(x.type, x.id)] = true; });
            const same = function (x) { return function (y) { return $t.distKey(y.type, y.id) !== $t.distKey(x.type, x.id); }; };
            r.distAdd = r.distAdd || [];
            r.distRemove = r.distRemove || [];
            k.adds.forEach(function (x) {
                if (def[$t.distKey(x.type, x.id)]) {
                    r.distRemove = r.distRemove.filter(same(x));
                } else {
                    r.distAdd = r.distAdd.filter(same(x)).concat([clean(x)]);
                }
            });
            k.removes.forEach(function (x) {
                if (def[$t.distKey(x.type, x.id)]) {
                    r.distRemove = r.distRemove.filter(same(x)).concat([clean(x)]);
                }
            });
        });
        $('#modalDist').modal('hide');
        $t.render();
    },

    /* ---------------- Doküman ilişkileri ---------------- */

    // Seçicideki dokümanlar ve önek kuralları (üst seçicisi bunlarla süzülür)
    loadLinkDocuments: function () {
        const $t = $.DLNFrame;
        const $d = $t.data;
        $t.request('getLinkDocuments', {}, function (result) {
            $d.linkDocs = result['records'] || [];
            $d.linkRules = (result['resObject'] || {}).RULES || {};
            $d.canEditLinks = !!(result['resObject'] || {}).CAN_EDIT;
            $t.fillSelect($('#LINK_DOCUMENT'), $d.linkDocs.map(function (x) { return { id: x.documentId, text: $t.linkOptionText(x) }; }));
        });
    },

    // "TL14 · Kimyasal dökülme talimatı · Varyant (Talimat)"
    linkOptionText: function (x) {
        return (x.docCode ? x.docCode + ' · ' : '') + x.docTitle + (x.variantName ? ' · ' + x.variantName : '')
            + ' (' + x.docTypeName + ')' + (x.cancelled ? ' — ' + $.DLNFrame.data.lang['LINK_CANCELLED'] : '');
    },

    // Kısa ad: kod (yoksa başlık) ve varyant
    linkLabel: function (x) {
        return (x.docCode || x.docTitle || '') + (x.variantName ? ' · ' + x.variantName : '');
    },

    openLinks: function (documentId) {
        const $t = $.DLNFrame;
        if (!documentId) { return; }
        $t.request('getLinks', { DOCUMENT_ID: documentId }, function (result) {
            $t.data.links = result['resObject'];
            $t.renderLinks();
            $('#modalLinks').modal('show');
        });
    },

    renderLinks: function () {
        const $t = $.DLNFrame;
        const $d = $t.data;
        const L = $d.lang;
        const k = $d.links;
        const lin = k.LINEAGE;
        const doc = lin.document;
        const edit = !!k.CAN_EDIT;
        $('#modalLinksLabel').text(L['LINKS_MODAL_TITLE'].replace('%s', $t.linkLabel(doc) + (doc.docCode ? ' ' + doc.docTitle : '')));

        const $body = $('#linksBody').empty();
        const section = function (title, $content) {
            return $('<div class="qm-link-sec">').append($('<h6>').text(title), $content);
        };

        // Zincir: doküman en üstte, birincil üstler sırayla köke kadar (yalnızca ilk halka bu dokümanın kendi ilişkisi)
        const $chain = $('<ul class="qm-chain">').append($t.chainItem(doc, 0, false));
        lin.chain.forEach(function (x, i) { $chain.append($t.chainItem(x, i + 1, edit && i === 0)); });
        if (!lin.chain.length) {
            $chain.append($('<li class="text-muted">').text(L['LINK_CHAIN_EMPTY']));
        }
        if (lin.truncated) {
            $chain.append($('<li class="text-danger">').append($('<i class="fas fa-exclamation-triangle">'), document.createTextNode(' ' + L['LINK_TRUNCATED'])));
        }
        $body.append(section(L['LINK_CHAIN'], $chain));
        if (lin.otherParents.length) {
            $body.append(section(L['LINK_OTHER_PARENTS'], $t.linkTable(lin.otherParents, edit, true)));
        }
        $body.append(section(L['LINK_CHILDREN'], $t.linkTable(lin.children, edit, false)));
        $body.append(section(L['LINK_REFERENCES'], $t.linkTable(lin.references, edit, false)));
        if (lin.referencedBy.length) {
            $body.append(section(L['LINK_REFERENCED_BY'], $t.linkTable(lin.referencedBy, edit, false)));
        }

        $('#linkAdd').prop('hidden', !edit);
        $('#linkReadonly').prop('hidden', edit);
        $('#LINK_TYPE').val((k.ALLOWED_PARENTS || []).length ? 'PARENT' : 'REFERENCE').trigger('change.select2');
        $('#LINK_NOTE').val('');
        $('#LINK_PRIMARY').prop('checked', false);
        $t.fillLinkCandidates();
    },

    // Zincirdeki bir halka: derinliğe göre girintili; doküman yürürlükteyse PDF'i açılır
    chainItem: function (x, depth, canDelete) {
        const $t = $.DLNFrame;
        const L = $t.data.lang;
        const $li = $('<li>').toggleClass('is-self', depth === 0).css('margin-left', (depth * 16) + 'px').append(
            $('<span class="qm-up">').append(depth ? $('<i class="fas fa-level-up-alt">') : $('<i class="fas fa-file-alt">')),
            $t.linkDocHtml(x));
        if (canDelete) {
            $li.append($('<button type="button" class="btn btn-sm btn-outline-danger border-0 ml-1">').attr({ 'data-link-act': 'delete', 'data-link': x.linkId, title: L['BTN_LINK_DELETE'] })
                .append($('<i class="fas fa-unlink">')));
        }
        return $li;
    },

    // Doküman: kod, başlık, tip, yürürlükteki revizyon (PDF bağlantısı), iptal / birincil rozeti, not
    linkDocHtml: function (x) {
        const $t = $.DLNFrame;
        const L = $t.data.lang;
        const $s = $('<span>');
        const title = (x.docCode ? x.docCode + (x.variantName ? ' · ' + x.variantName : '') + ' — ' : '') + x.docTitle
            + (!x.docCode && x.variantName ? ' · ' + x.variantName : '');
        if (x.revisionId) {
            $s.append($('<a target="_blank" rel="noopener">').attr('href', fileApi + '?revision=' + x.revisionId).text(title));
        } else {
            $s.append(document.createTextNode(title));
        }
        $s.append(document.createTextNode(' '), $('<span class="qm-badge qm-badge-new">').text(x.docTypeName));
        $s.append(document.createTextNode(' '), x.revisionId
            ? $('<span class="qm-badge qm-badge-ok">').text(L['LINK_REV'] + ' ' + $t.pad(x.revisionNo) + (x.effectiveDate ? ' · ' + x.effectiveDate : ''))
            : $('<span class="qm-badge qm-badge-wait">').text(L['LINK_NO_REVISION']));
        if (x.docStatus === 'CANCELLED') {
            $s.append(document.createTextNode(' '), $('<span class="qm-badge qm-badge-err">').text(L['LINK_CANCELLED']));
        }
        if (x.note) {
            $s.append($('<span class="text-muted">').text(' · ' + x.note));
        }
        return $s;
    },

    // İlişki tablosu; düzenleme yetkisinde kaldır (ve diğer üstlerde birincil yap) düğmeleri
    linkTable: function (items, edit, canMakePrimary) {
        const $t = $.DLNFrame;
        const L = $t.data.lang;
        if (!items.length) {
            return $('<div class="text-muted small">').text(L['LINK_NONE']);
        }
        const $tb = $('<tbody>');
        items.forEach(function (x) {
            const $act = $('<td class="qm-link-actions">');
            if (edit && canMakePrimary) {
                $act.append($('<button type="button" class="btn btn-sm btn-outline-primary border-0">').attr({ 'data-link-act': 'primary', 'data-link': x.linkId, title: L['BTN_LINK_PRIMARY'] })
                    .append($('<i class="fas fa-star">')));
            }
            if (edit) {
                $act.append($('<button type="button" class="btn btn-sm btn-outline-danger border-0">').attr({ 'data-link-act': 'delete', 'data-link': x.linkId, title: L['BTN_LINK_DELETE'] })
                    .append($('<i class="fas fa-unlink">')));
            }
            $tb.append($('<tr>').append($('<td>').append($t.linkDocHtml(x),
                x.linkType === 'PARENT' && x.primary ? $('<span class="qm-badge qm-badge-done ml-1">').text(L['LINK_PRIMARY_BADGE']) : null), $act));
        });
        return $('<div class="qm-table-wrap">').append($('<table class="qm-table">').append($tb));
    },

    // Eklenebilecek dokümanlar: bağlı ilişkide yalnızca izinli üst önekler; kendisi, iptaller ve zaten bağlı olanlar çıkar
    fillLinkCandidates: function () {
        const $t = $.DLNFrame;
        const $d = $t.data;
        const L = $d.lang;
        const k = $d.links;
        if (!k) { return; }
        const type = $('#LINK_TYPE').val();
        const self = k.LINEAGE.document.documentId;
        const allowed = k.ALLOWED_PARENTS || [];
        const existing = {};
        (type === 'PARENT' ? k.LINEAGE.chain.slice(0, 1).concat(k.LINEAGE.otherParents) : k.LINEAGE.references)
            .forEach(function (x) { existing[x.documentId] = true; });
        const docs = $d.linkDocs.filter(function (x) {
            if (x.documentId === self || x.cancelled || existing[x.documentId]) { return false; }
            return type !== 'PARENT' || allowed.indexOf(x.prefix) >= 0;
        });
        const $sel = $('#LINK_RELATED');
        if ($sel.data('select2')) { $sel.select2('destroy'); }
        $sel.empty().append(new Option('', '', true, true));
        docs.forEach(function (x) { $sel.append(new Option($t.linkOptionText(x), x.documentId, false, false)); });
        $sel.select2({ width: '100%', allowClear: true, placeholder: '', minimumResultsForSearch: 0, dropdownParent: $('#modalLinks') });
        $('#linkPrimaryWrap').prop('hidden', type !== 'PARENT');
        $('#linkAllowed').text(type !== 'PARENT' ? ''
            : (allowed.length ? L['LINK_ALLOWED'].replace('%s', allowed.join(', ')) : L['LINK_NO_PARENT_ALLOWED']));
        $('#btnAddLink').prop('disabled', type === 'PARENT' && !allowed.length);
    },

    clickAddLink: function () {
        const $t = $.DLNFrame;
        const id = $('#LINK_RELATED').val();
        if (!id) {
            $.fn.ntyi({ type: 'warning', layout: 'topRight', text: $t.data.lang['ERR_LINK_PICK'] });
            return;
        }
        const type = $('#LINK_TYPE').val();
        $t.saveLink({
            RELATED_DOCUMENT_ID: id,
            LINK_TYPE: type,
            PRIMARY_FL: type === 'PARENT' && $('#LINK_PRIMARY').is(':checked') ? 'Y' : 'N',
            NOTE: $.trim($('#LINK_NOTE').val())
        });
    },

    // Ekleme ya da birincil yapma: ilişki her zaman açık dokümandan (alt) yukarı doğru kaydedilir
    saveLink: function (post) {
        const $t = $.DLNFrame;
        const docId = $t.data.links.LINEAGE.document.documentId;
        post.DOCUMENT_ID = docId;
        $t.request('setLink', post, function (result) {
            $.fn.ntyi({ type: 'success', layout: 'topRight', text: $t.esc(result['resMsg']) });
            $t.openLinks(docId);
        });
    },

    deleteLink: function (x) {
        const $t = $.DLNFrame;
        const L = $t.data.lang;
        const docId = $t.data.links.LINEAGE.document.documentId;
        $.fn.nty({
            type: 'information',
            text: $t.esc(L['LINK_DELETE_CONFIRM'].replace('%s', $t.linkLabel($t.data.links.LINEAGE.document) + ' ↔ ' + $t.linkLabel(x))),
            buttons: [
                {
                    text: L['BTN_YES_TEXT'],
                    onClick: function ($noty) {
                        $noty.close();
                        $t.request('deleteLink', { DOCUMENT_LINK_ID: x.linkId }, function (result) {
                            $.fn.ntyi({ type: 'success', layout: 'topRight', text: $t.esc(result['resMsg']) });
                            $t.openLinks(docId);
                        });
                    }
                },
                {
                    text: L['BTN_NO_TEXT'],
                }
            ]
        });
    },

    // Pencerede düğmesi olan ilişki (yalnızca dokümanın doğrudan ilişkileri)
    findLinkItem: function (linkId) {
        const lin = $.DLNFrame.data.links.LINEAGE;
        return lin.chain.slice(0, 1).concat(lin.otherParents, lin.children, lin.references, lin.referencedBy)
            .filter(function (x) { return String(x.linkId) === String(linkId); })[0] || null;
    },

    // Ortak istek: bekleme göstergesi, hata bildirimi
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
            buttons: [
                {
                    addClass: 'btn btn-sm btn-danger',
                    text: $d.lang['BTN_OK_TEXT'],
                }
            ]
        });
    },

    pad: function (n) {
        return n === null || n === undefined ? '—' : String(n).padStart(2, '0');
    },

    esc: function (s) {
        return $('<span>').text(s === null || s === undefined ? '' : s).html();
    }
};
