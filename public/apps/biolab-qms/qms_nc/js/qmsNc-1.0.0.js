/**
 * Biolab QMS — Uygunsuzluk ve düzeltici faaliyet (DÖF / CAPA)
 *
 * Herkes uygunsuzluk bildirir; kalite değerlendirir (kabul + sorumlu + termin ya da geçersiz); sorumlu kök nedeni yazıp
 * faaliyet planını kurar; faaliyet sorumluları tamamlar; son faaliyet bitince kayıt etkinlik doğrulamaya geçer ve kalite
 * etkiliyse kapatır, değilse yeni turla analize döndürür. Akış, yetki ve hesaplar sunucuda (php/qmsNc-1.0.0.php,
 * core/Qms/Nonconformities.php); ekran sunucunun söylediği "can" bayraklarına göre düğme gösterir.
 * Bildirimden gelen bağlantı ?ncId= ile ilgili kaydı açar.
 */
// Proxy klasörüne (public/lib/php/proxy) göre ekran PHP'sinin yolu. proxyPath lib.js'te site kökünden tanımlı.
const modulePath = 'app=../../../apps/biolab-qms/qms_nc/php/qmsNc-1.0.0@';

$(document).ready(function () {
    $.DLNFrame.init();
    if(workInFrame){
        $.DLN.LangManager.loadLanguageResource(['general.json','qms_nc/qmsNc-1.0.0.json']);
    }else {
        $.DLN.loginManager.checkLoginTimer($.DLN.loginManager, function () {
            $.DLN.LangManager.loadLanguageResource(['general.json','qms_nc/qmsNc-1.0.0.json']);
        });
    }
});

$.DLNFrame = {
    opt:{
        sources:    ['COMPLAINT', 'PREANALYTIC', 'ANALYTIC', 'POSTANALYTIC', 'SUPPORT', 'QMS', 'OTHER'],   // FR20 tespit süreci
        severities: ['MINOR', 'MAJOR', 'CRITICAL'],                                                        // kritiklik A / B / C
        processes:  ['KA', 'NK', 'KY', 'AN', 'QC', 'RP', 'DN', 'DP', 'BS', 'DG'],                         // FR73 süreç
        categories: ['H1', 'H2', 'H3', 'H4', 'H5', 'H6', 'H7', 'H8'],                                      // FR73 kategori
        staffModes: ['NAMED', 'UNKNOWN', 'NA'],
        relatedTypes: ['STAFF', 'DEVICE', 'REAGENT', 'SYSTEM', 'OTHER'],
        relatedNone: ['UNKNOWN'],
        actions:    ['AA01', 'AA02', 'AA03', 'AA04', 'AA05', 'AA06', 'AA07', 'AA08', 'AA09'],               // FR73 anlık aksiyon
        steps:      ['REPORTED', 'ANALYSIS', 'ACTION', 'VERIFY', 'CLOSED'],
        chips:      ['ALL', 'OPEN', 'URGENT', 'OVERDUE', 'STOPPED', 'CAPA', 'REPORTED', 'ANALYSIS', 'ACTION', 'VERIFY', 'CLOSED', 'REJECTED', 'RETURNED'],
        verifyDays: 30
    },
    data:{
        lang:null,
        o:null,            // getOptions: users, departments, quality, viewAll, userId
        list:null,         // getList: rows, counts
        filter:'ALL',
        mine:false,
        search:'',
        flt:   { from: '', to: '', loc: 0, dep: 0, root: 0 },
        currentId:null,
        d:null,            // açık kaydın ayrıntısı
        deepLinkId:null,
        docs:null,         // bağlanabilir dokümanlar (getDocuments), bir kez okunur
        actionId:null,     // faaliyet penceresi: düzenlenen faaliyet (boşsa yeni)
        completeId:null,
        evalMode:'accept',
        verifyMode:'Y'
    },

    init: function () {
        $.DLNFrame.setEvent();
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
            const id = parseInt(new URLSearchParams(window.location.search).get('ncId'), 10);
            $d.deepLinkId = id > 0 ? id : null;
            $t.loadOptions();
        });

        $('#btnRefresh').click(function () { $t.loadList(); if ($d.currentId) { $t.openDetail($d.currentId); } });
        $('#btnExcel').click(function () { $t.excel(); });
        $('#btnNew').click(function () { $t.openNew(); });
        $('#btnTopics').click(function () { $t.openTopics(); });
        $('#detail').on('click', '.js-open-nc', function (e) { e.preventDefault(); $t.openDetail($(this).data('id')); });
        $('#detail').on('click', '.js-add-att', function () { $('#ATT_ADD').val('').trigger('click'); });
        $('#ATT_ADD').on('change', function () { $t.uploadAttachments(this.files); });
        $('#detail').on('click', '.js-get-att', function (e) { e.preventDefault(); $t.downloadAttachment($(this).data('id')); });
        $('#detail').on('click', '.js-del-att', function () { $t.deleteAttachment($(this).data('id')); });
        $('#btnTopicSave').click(function () { $t.saveTopic(); });
        $('#modalTopic').on('hidden.bs.modal', function () { if ($('#modalTopics').hasClass('show')) { $('body').addClass('modal-open'); } });
        $('#modalTopics')
            .on('click', '.tp-item', function () {
                const lv = $(this).data('level');
                if (lv === 3) { return; }
                $t.data.tp['sel' + lv] = $(this).data('id');
                if (lv === 1) { $t.data.tp.sel2 = null; }
                $t.renderTopics();
            })
            .on('click', '.js-tp-add', function () { $t.openTopicEdit(0, $(this).data('level')); })
            .on('click', '.js-tp-edit', function (e) { e.stopPropagation(); $t.openTopicEdit($(this).closest('.tp-item').data('id')); })
            .on('click', '.js-tp-up', function (e) { e.stopPropagation(); $t.moveTopic($(this).closest('.tp-item').data('id'), -1); })
            .on('click', '.js-tp-down', function (e) { e.stopPropagation(); $t.moveTopic($(this).closest('.tp-item').data('id'), 1); })
            .on('click', '.js-tp-toggle', function (e) { e.stopPropagation(); $t.toggleTopic($(this).closest('.tp-item').data('id')); });
        $('#btnFilters').click(function () { $('#fltBox').prop('hidden', function (i, v) { return !v; }); });
        $('#FLT_FROM, #FLT_TO, #FLT_LOCATION, #FLT_DEPARTMENT, #FLT_ROOT').on('change', function () {
            $d.flt = { from: $('#FLT_FROM').val(), to: $('#FLT_TO').val(), loc: parseInt($('#FLT_LOCATION').val(), 10) || 0, dep: parseInt($('#FLT_DEPARTMENT').val(), 10) || 0, root: parseInt($('#FLT_ROOT').val(), 10) || 0 };
            // Ters ya da gelecekteki tarih aralığı: uyarı ver (liste yine de yüklenir, boş mesajı süzgeçleri gösterir)
            const today = new Date().toISOString().slice(0, 10);
            if ($d.flt.from && $d.flt.to && $d.flt.from > $d.flt.to) { $t.warn($d.lang['FLT_RANGE_REVERSED']); }
            else if (($d.flt.from && $d.flt.from > today) || ($d.flt.to && $d.flt.to > today)) { $t.warn($d.lang['FLT_RANGE_FUTURE']); }
            $t.loadList();
        });
        $('#btnFltClear').click(function () { $t.clearFilters(); });
        $('#list').on('click', '.js-clear-flt', function (e) { e.preventDefault(); $t.clearFilters(); });
        $('#searchField').on('input', function () { $d.search = $.trim($(this).val()); clearTimeout($t.searchTimer); $t.searchTimer = setTimeout($t.loadList, 250); });
        $('#onlyMine').on('change', function () { $d.mine = this.checked; $t.loadList(); });
        $('#chips').on('click', '.nc-chip', function () { $d.filter = $(this).data('filter'); $t.loadList(); });
        $('#list').on('click', '.nc-item', function () { $t.openDetail($(this).data('id')); });

        // Ayrıntıdaki düğmeler (içerik yeniden çizildiği için belge düzeyinde)
        const $det = $('#detail');
        $det.on('click', '.js-evaluate', function () { $t.openEvaluate(); });
        $det.on('click', '.js-start-monitor', function () { $t.openMonitor(); });
        $('#btnMonitorSave').click(function () { $t.saveMonitor(); });
        $det.on('click', '.js-reassign', function () { $t.openOwner(); });
        $det.on('click', '.js-reopen', function () { $t.openReopen(); });
        $det.on('click', '.js-reopen-closed', function () { $t.openReopen(true); });
        $det.on('click', '.js-fr20', function () { $t.downloadPdf('getFr20Pdf', { NC_ID: $t.data.currentId }, $(this)); });
        $det.on('click', '.js-return', function () { $t.openReason('RETURN'); });
        $det.on('click', '.js-close-nocapa', function () { $t.openReason('CLOSE'); });
        $det.on('click', '.js-resubmit', function () { $t.openResubmit(); });
        $det.on('click', '.js-save-analysis', function () { $t.saveAnalysis(); });
        $det.on('click', '.js-add-action', function () { $t.openAction(null); });
        $det.on('click', '.js-edit-action', function () { $t.openAction($(this).data('id')); });
        $det.on('click', '.js-del-action', function () { $t.deleteAction($(this).data('id')); });
        $det.on('click', '.js-start', function () { $t.startPlan(); });
        $det.on('click', '.js-approve-plan', function () { $t.decidePlan(true); });
        $det.on('click', '.js-return-plan', function () { $t.openReason('PLAN_RETURN'); });
        $det.on('click', '.js-add-link', function () { $t.openLink(); });
        $det.on('click', '.js-del-link', function (e) { e.stopPropagation(); $t.deleteLink($(this).data('id')); });
        $det.on('click', '.js-open-link', function () { $t.openDetail($(this).data('id')); });
        $('#btnLinkSave').click(function () { $t.saveLink(); });
        $(document).on('change', '#RO_TARGET', function () { $('#wrapReopenDue').prop('hidden', $(this).val() !== 'ANALYSIS'); });
        $('#EV_KIND').on('click', 'button', function () { $('#wrapDuplicate').prop('hidden', $(this).data('value') !== 'DUPLICATE'); });
        $('#btnSettings').click(function () { $t.openSettings(); });
        $('#btnSettingsSave').click(function () { $t.saveSettings(); });
        $det.on('click', '.js-complete', function () { $t.openComplete($(this).data('id')); });
        $det.on('click', '.js-verify', function () { $t.openVerify(); });
        $det.on('click', '.js-save-assessment', function () { $t.saveAssessment(); });
        $det.on('click', '.js-save-evaluation', function () { $t.saveEvaluation(); });
        $det.on('click', '.js-save-all', function () { $t.saveAll(); });
        $det.on('click', '.js-add-ref', function () { $t.openRef(0); });
        $det.on('click', '.js-edit-ref', function () { $t.openRef($(this).data('id')); });
        $det.on('click', '.js-del-ref', function () { $t.deleteRef($(this).data('id')); });
        $det.on('click', '.js-add-doc', function () { $t.openDoc(); });
        $det.on('click', '.js-del-doc', function () { $t.deleteDoc($(this).data('id')); });
        // Seçenek düğmeleri (yeniden tıklayınca seçim kalkar = belirtilmedi); bağlı alanlar aç / kapanır
        $(document).on('click', '.nc-seg button', function () {
            const $b = $(this);
            const $seg = $b.closest('.nc-seg');
            const was = $b.hasClass('active');
            $seg.find('button').removeClass('active');
            if (!was || $seg.is('#VF_RECUR, [data-keep]')) { $b.addClass('active'); }   // yeniden tıklayınca seçim kalkar (zorunlu seçimlerde kalkmaz)
            $t.syncAssessment($seg.closest('.nc-assess'));
        });
        $('#btnDocSave').click(function () { $t.saveDoc(); });
        $('#btnRefSave').click(function () { $t.saveRef(); });

        $('#btnNewSave').click(function () { $t.saveNew(); });
        $('#modalNew').on('change', '.js-rel, .js-rel-none', function () { $t.relatedChanged($(this)); });
        $('#modalNew').on('change input', '#NC_DETECTED, #NC_TIME, #NC_URGENT', function () { $t.lateCheck(); });
        // Başlık listesi kademeli: ana başlık → alt başlık → uygunsuzluk türü
        $('#NC_TOPIC1').on('change', function () { $t.fillTopic(2, $(this).val()); $t.fillTopic(3, null); $t.topicOther(); });
        $('#NC_TOPIC2').on('change', function () { $t.fillTopic(3, $(this).val()); $t.topicOther(); });
        $('#NC_TOPIC3').on('change', function () { $t.topicOther(); });
        $('#btnEvalSave').click(function () { $t.saveEvaluate(); });
        $('#btnOwnerSave').click(function () { $t.saveOwner(); });
        $('#btnReopenSave').click(function () { $t.saveReopen(); });
        $('#btnReasonSave').click(function () { $t.saveReason(); });
        $('#btnResubmitSave').click(function () { $t.saveResubmit(); });
        $('#btnActionSave').click(function () { $t.saveAction(); });
        $('#btnCompleteSave').click(function () { $t.saveComplete(); });
        $('#btnVerifySave').click(function () { $t.saveVerify(); });
        $('#evalMode').on('click', '.btn', function () { $t.setEvalMode($(this).data('mode')); });
        $('#verifyMode').on('click', '.btn', function () { $t.setVerifyMode($(this).data('mode')); });
    },

    /* ---------------- Yükleme ---------------- */

    loadOptions: function () {
        const $t = $.DLNFrame;
        $t.request('getOptions', {}, function (result) {
            $t.data.o = result['resObject'];
            $('#btnTopics, #btnSettings').prop('hidden', !$t.data.o.quality);
            $('#btnExcel').prop('hidden', !$t.data.o.viewAll);   // Excel yalnızca kalite / sistem yöneticisi / denetçi
            $t.fillFilters();
            $('#mineWrap').prop('hidden', !$t.data.o.viewAll);   // yalnızca her şeyi görenler için "Bana ait" anlamlı
            $t.loadList(function () {
                if ($t.data.deepLinkId) { $t.openDetail($t.data.deepLinkId); $t.data.deepLinkId = null; }
            });
        });
    },

    // Süzgeç seçimleri: şube, birim, ana başlık (kalite dışı kullanıcıya yalnızca görebildiği başlıklar gelir)
    fillFilters: function () {
        const $t = $.DLNFrame;
        const o = $t.data.o;
        const L = $t.data.lang;
        const fill = function (sel, items) {
            const $s = $(sel).empty().append($('<option value="0">').text(L['FLT_ALL']));
            items.forEach(function (x) { $s.append($('<option>').val(x.id).text(x.name)); });
        };
        fill('#FLT_LOCATION', o.locations || []);
        fill('#FLT_DEPARTMENT', o.departments || []);
        fill('#FLT_ROOT', (o.topics || []).filter(function (x) { return x.level === 1; }));
    },

    // Bütün süzgeçleri (çip, bana ait, arama, tarih, şube, birim, ana başlık) temizler
    clearFilters: function () {
        const $t = $.DLNFrame;
        const $d = $t.data;
        $('#FLT_FROM, #FLT_TO').val('');
        $('#FLT_LOCATION, #FLT_DEPARTMENT, #FLT_ROOT').val('0');
        $d.flt = { from: '', to: '', loc: 0, dep: 0, root: 0 };
        $d.filter = 'ALL';
        $d.mine = false;
        $d.search = '';
        $('#onlyMine').prop('checked', false);
        $('#searchField').val('');
        $t.loadList();
    },

    // Açık süzgeçlerin okunur listesi (boş liste mesajı için)
    activeFilters: function () {
        const $d = $.DLNFrame.data;
        const L = $d.lang;
        const out = [];
        const opt = function (sel) { return $.trim($(sel + ' option:selected').text()); };
        if ($d.filter && $d.filter !== 'ALL') { out.push(L['CHIP_' + $d.filter] || $d.filter); }
        if ($d.mine) { out.push(L['ONLY_MINE']); }
        if ($d.search) { out.push('"' + $d.search + '"'); }
        if ($d.flt.from) { out.push(L['FLT_FROM'] + ': ' + $.DLNFrame.fmtDate($d.flt.from)); }
        if ($d.flt.to) { out.push(L['FLT_TO'] + ': ' + $.DLNFrame.fmtDate($d.flt.to)); }
        if ($d.flt.loc) { out.push(L['FLT_LOCATION'] + ': ' + opt('#FLT_LOCATION')); }
        if ($d.flt.dep) { out.push(L['FLT_DEPARTMENT'] + ': ' + opt('#FLT_DEPARTMENT')); }
        if ($d.flt.root) { out.push(L['FLT_ROOT'] + ': ' + opt('#FLT_ROOT')); }
        return out;
    },

    fltParams: function () {
        const f = $.DLNFrame.data.flt;
        return { DATE_FROM: f.from, DATE_TO: f.to, LOCATION_ID: f.loc, DEPARTMENT_ID: f.dep, ROOT_ID: f.root };
    },

    loadList: function (done) {
        const $t = $.DLNFrame;
        const $d = $t.data;
        $t.request('getList', $.extend({ STATUS: $d.filter === 'ALL' ? '' : $d.filter, MINE: $d.mine ? 'Y' : '', Q: $d.search }, $t.fltParams()), function (result) {
            $d.list = result['resObject'];
            const n = Object.keys($d.flt).filter(function (k) { return $d.flt[k] && $d.flt[k] !== 0; }).length;
            $('#fltCount').text(n).prop('hidden', n === 0);
            $t.renderChips();
            $t.renderList();
            if (typeof done === 'function') { done(); }
        }, true);
    },

    openDetail: function (id) {
        const $t = $.DLNFrame;
        $t.request('getDetail', { NC_ID: id }, function (result) {
            $t.data.currentId = id;
            $t.data.d = result['resObject'];
            $t.renderList();
            $t.renderDetail();
        });
    },

    // Yazma sonrası: liste ve açık kayıt yenilenir
    reload: function (id) {
        const $t = $.DLNFrame;
        $t.loadList();
        $t.openDetail(id || $t.data.currentId);
    },

    /* ---------------- Liste ---------------- */

    renderChips: function () {
        const $t = $.DLNFrame;
        const $d = $t.data;
        const L = $d.lang;
        const c = ($d.list || {}).counts || {};
        const $box = $('#chips').empty();
        $t.opt.chips.forEach(function (k) {
            const n = c[k];
            $box.append($('<button type="button" class="nc-chip">').toggleClass('active', $d.filter === k).toggleClass('is-bad', (k === 'OVERDUE' || k === 'STOPPED') && n > 0).attr('data-filter', k)
                .append(document.createTextNode(L['CHIP_' + k]), n === undefined ? null : $('<span class="n">').text(n)));
        });
    },

    renderList: function () {
        const $t = $.DLNFrame;
        const $d = $t.data;
        const L = $d.lang;
        const rows = ($d.list || {}).rows || [];
        const $box = $('#list').empty();
        if (!rows.length) {
            const active = $t.activeFilters();
            const $e = $('<div class="nc-empty">').append($('<i class="fas fa-check-double">'), $('<div>').text(L['LIST_EMPTY']));
            if (active.length) {
                $e.append($('<div class="nc-hint mt-2">').text(L['LIST_EMPTY_FILTERS'] + ' ' + active.join(' · ')),
                    $('<a href="#" class="js-clear-flt d-inline-block mt-1">').text(L['FLT_CLEAR']));
            }
            $box.append($e);
            return;
        }
        rows.forEach(function (r) {
            const $item = $('<div class="nc-item">').attr('data-id', r.ncId).toggleClass('is-current', r.ncId === $d.currentId).toggleClass('is-late', r.overdue && r.status !== 'CLOSED' && r.status !== 'REJECTED');
            const $badges = $('<div>').append($('<span class="nc-badge">').addClass('st-' + r.status).text(L[(r.status === 'REJECTED' && r.rejectKind === 'DUPLICATE') ? 'ST_DUPLICATE' : (r.monitor ? 'ST_MONITOR' : 'ST_' + r.status)]));
            if (r.capa) {
                $badges.append(' ', $('<span class="nc-badge nc-capa">').text(L['CAPA_OPENED']));
            }
            if (r.status !== 'REPORTED' && r.status !== 'REJECTED' && r.severity) {   // kritiklik kalite değerlendirince belirlenir; yalnızca bildirene gösterilmez (sunucu boş gönderir)
                $badges.append(' ', $('<span class="nc-badge">').addClass('sev-' + r.severity).text(L['SEV_' + r.severity]));
            }
            if (r.urgent) {
                $badges.append(' ', $('<span class="nc-badge nc-late">').append($('<i class="fas fa-bolt mr-1">'), document.createTextNode(L['URGENT'])));
            }
            if (r.overdue && r.status !== 'CLOSED' && r.status !== 'REJECTED') {
                $badges.append(' ', $('<span class="nc-badge nc-late">').text(L['OVERDUE']));
            }
            if (r.stopped) {
                $badges.append(' ', $('<span class="nc-badge nc-late">').append($('<i class="fas fa-pause-circle mr-1">'), document.createTextNode(L['STOPPED'])));
            }
            const $meta = $('<div class="meta">').append(
                $('<span>').append($('<i class="fas fa-building mr-1">'), document.createTextNode(r.departmentName)),
                $('<span>').append($('<i class="fas fa-user mr-1">'), document.createTextNode(r.ownerName || ('— ' + L['NO_OWNER']))),
                r.dueDate ? $('<span>').append($('<i class="far fa-calendar mr-1">'), document.createTextNode($t.fmtDate(r.dueDate))) : null);
            $item.append($('<div class="d-flex justify-content-between align-items-center">').append($('<span class="no">').text(r.ncNo), $badges),
                $('<div class="ttl">').text(r.title),
                (r.locationName || r.rootName) ? $('<div class="org">').text([r.locationName, r.rootName].filter(Boolean).join(' · ')) : null, $meta);
            if (r.actions) {
                $item.append($('<div class="nc-progress">').append($('<i>').css('width', Math.round(r.actionsDone * 100 / r.actions) + '%')));
            }
            $box.append($item);
        });
    },

    /* ---------------- Ayrıntı ---------------- */

    renderDetail: function () {
        const $t = $.DLNFrame;
        const $d = $t.data;
        const L = $d.lang;
        const d = $d.d;
        const can = d.can;
        const $c = $('#detail').empty();
        $('#detailEmpty').prop('hidden', true);
        $c.prop('hidden', false);

        // Başlık
        const $head = $('<div>').append($('<div class="d-flex flex-wrap align-items-center" style="gap:6px">').append(
            $('<span class="nc-title">').text(d.ncNo),
            $('<span class="nc-badge">').addClass('st-' + d.status).text(L[(d.status === 'REJECTED' && d.rejectKind === 'DUPLICATE') ? 'ST_DUPLICATE' : (d.monitoring && d.status === 'VERIFY' ? 'ST_MONITOR' : 'ST_' + d.status)]),
            d.status !== 'REPORTED' && d.status !== 'REJECTED' && d.severity ? $('<span class="nc-badge">').addClass('sev-' + d.severity).text(L['SEV_' + d.severity]) : null,
            d.capaOpened ? $('<span class="nc-badge nc-capa">').text(L['CAPA_OPENED']) : null,
            d.urgent && d.status !== 'CLOSED' && d.status !== 'REJECTED' ? $('<span class="nc-badge nc-late">').append($('<i class="fas fa-bolt mr-1">'), document.createTextNode(L['URGENT'])) : null,
            d.late ? $('<span class="nc-badge nc-late">').append($('<i class="fas fa-clock mr-1">'), document.createTextNode(L['LATE_BADGE'])) : null,
            d.overdue ? $('<span class="nc-badge nc-late">').text(L['OVERDUE']) : null,
            d.round > 1 ? $('<span class="nc-badge st-ANALYSIS">').text($t.fmt(L['ROUND'], d.round)) : null),
            $('<div class="nc-title mt-1" style="font-weight:600">').text(d.title));
        $c.append($head);
        if (d.serviceStopped) {
            $c.append($('<div class="nc-banner">').append($('<b>').append($('<i class="fas fa-pause-circle mr-1">'), document.createTextNode(L['STOP_BANNER'])),
                document.createTextNode(d.stopReason || '')));
        }

        // Aşamalar
        const steps = $t.opt.steps;
        const $steps = $('<div class="nc-steps">');
        if (d.status === 'REJECTED') {
            $steps.append($('<div class="nc-step bad">').text(L[d.rejectKind === 'DUPLICATE' ? 'ST_DUPLICATE' : 'ST_REJECTED']));
        } else if (d.status === 'RETURNED') {
            $steps.append($('<div class="nc-step bad">').text(L['ST_RETURNED']));
        } else {
            // İzlem yolu (karar "İzlem gerekli"): Bildirildi → İzlem → Kapandı
            const flow = d.monitoring ? ['REPORTED', 'VERIFY', 'CLOSED'] : steps;
            const cur = flow.indexOf(d.status);
            flow.forEach(function (s, i) {
                $steps.append($('<div class="nc-step">').toggleClass('done', i < cur || d.status === 'CLOSED').toggleClass('now', i === cur && d.status !== 'CLOSED').text(L[(d.monitoring && s === 'VERIFY') ? 'ST_MONITOR' : 'ST_' + s]));
            });
        }
        $c.append($steps);

        // Alanlar
        const field = function (label, value) { return $('<div class="nc-field">').append($('<label>').text(label), $('<div>').text(value || '—')); };
        $c.append($('<div class="nc-grid">').append(
            field(L['F_EVENT_LOCATION'], d.eventLocationName || d.locationName), field(L['F_EVENT_DEPARTMENT'], d.eventDepartmentName || d.departmentName), field(L['F_SOURCE'], L['SRC_' + d.source] || d.source),
            d.eventPlace ? field(L['F_EVENT_PLACE'], d.eventPlace) : null,
            d.eventLocationName || d.eventDepartmentName ? field(L['F_REPORTER_ORG'], [d.locationName, d.departmentName].filter(Boolean).join(' / ')) : null,
            field(L['F_DETECTED'], $t.fmtDate(d.detectedDate) + (d.detectedTime ? ' ' + d.detectedTime : '')),
            d.reporterName ? field(L['F_REPORTER'], d.reporterName + (d.reporterCode ? ' (' + d.reporterCode + ')' : '')) : field(L['F_REPORTER_UNIT'], d.reporterOrg), d.reporterName ? field(L['F_REPORTER_TITLE'], d.reporterTitle) : null,
            d.processCode ? field(L['F_PROCESS_CODE'], L['PRC_' + d.processCode]) : null, d.categoryCode ? field(L['F_CATEGORY_CODE'], L['CAT_' + d.categoryCode]) : null,
            d.staffMode ? field(L['F_RELATED'], d.staffMode === 'NAMED' ? (d.relatedTypes || []).map(function (k) { return L['REL_' + k]; }).join(', ') + (d.staffName ? ': ' + d.staffName : '') : L['REL_' + d.staffMode]) : null,
            d.late && d.lateReason ? field(L['F_LATE_REASON_SHOWN'], d.lateReason) : null,
            field(L['F_OWNER'], d.ownerName), field(L['F_DUE'], $t.fmtDate(d.dueDate)),
            d.verifyDueDate ? field(L['F_VERIFY_DUE'], $t.fmtDate(d.verifyDueDate)) : null));
        $c.append($t.renderAttachments(d));
        if (d.topicPath) {
            $c.append($t.block('fa-sitemap', L['SEC_TOPIC'], $('<div class="nc-text">').text(d.topicPath + (d.topicNote ? ' — ' + d.topicNote : ''))));
        }
        if (d.affectedRef) {
            $c.append($t.block('fa-crosshairs', L['F_AFFECTED_REF'], $('<div class="nc-text">').text(d.affectedRef)));
        }
        if (d.actionCodes && d.actionCodes.length) {
            $c.append($t.block('fa-bolt', L['IMMEDIATE_TITLE'], $('<ul class="mb-0 pl-3">').append(d.actionCodes.map(function (k) { return $('<li>').text(L['AA_' + k]); }))));
        }

        // Tanım
        $c.append($t.block('fa-align-left', L['F_DESCRIPTION'], $('<div class="nc-text">').text(d.description)));
        if (d.status === 'RETURNED') {
            $c.append($t.block('fa-reply', L['F_RETURN_REASON'], $('<div class="nc-text">').text(d.rejectReason || '—')));
        }
        if (d.status === 'REJECTED') {
            $c.append($t.block('fa-ban', L['F_REJECT_REASON'], $('<div class="nc-text">').text(d.rejectReason || '—')));
        }

        // Risk ve etki (FR18): yetkilide düzenlenebilir
        if ($t.data.o.quality && d.status !== 'REJECTED') { $c.append($t.renderAssessment(d)); }   // risk ve etki / kalite değerlendirmesi yalnızca kalite yönetime görünür

        // Kalite değerlendirmesi (FR20): hasta/sonuç etkisi, düzeltme doğrulaması, tekrar riski, DÖF kararı
        if ($t.data.o.quality && d.status !== 'REJECTED') { $c.append($t.renderEvaluation(d)); }

        // İlgili prosedür / talimat (denetçi sorusu: hangi prosedür kapsamında, talimat uygulandı mı)
        if (d.status !== 'REJECTED') {
            $c.append($t.renderRefs(d));
        }

        // Düzeltme ve kök neden: yetkilide düzenlenebilir
        if (can.analyze) {
            const $corr = $('<textarea class="form-control form-control-sm js-correction" rows="2" maxlength="2000">').val(d.correction || '');
            const $root = $('<textarea class="form-control form-control-sm js-root" rows="4" maxlength="2000">').val(d.rootCause || '');
            $c.append($t.block('fa-first-aid', L['F_CORRECTION'], $corr),
                $t.block('fa-search', L['F_ROOT_CAUSE'], $root, $('<div class="nc-hint mb-1">').text(L[d.round > 1 && !d.rootCause ? 'F_ROOT_CAUSE_NEW' : 'F_ROOT_CAUSE_HINT'])),
                $('<div class="mt-2">').append($('<button type="button" class="btn btn-sm btn-default js-save-analysis">').append($('<i class="fas fa-save">'), document.createTextNode(' ' + L['BTN_SAVE_ANALYSIS']))));
        } else {
            $c.append($t.block('fa-first-aid', L['F_CORRECTION'], $('<div class="nc-text">').toggleClass('muted', !d.correction).text(d.correction || L['NONE'])));
            if (d.status !== 'REPORTED' && d.status !== 'REJECTED') {
                $c.append($t.block('fa-search', L['F_ROOT_CAUSE'], $('<div class="nc-text">').toggleClass('muted', !d.rootCause).text(d.rootCause || L['NONE'])));
            }
        }

        // İzlem ölçütü (karar "İzlem gerekli")
        if (d.monitoring && d.monitorCriteria) {
            $c.append($t.block('fa-binoculars', L['MONITOR_TITLE'], $('<div class="nc-text">').text(d.monitorCriteria), d.verifyDueDate ? $('<div class="nc-hint mt-1">').text(L['F_VERIFY_DUE'] + ': ' + $t.fmtDate(d.verifyDueDate)) : null));
        }

        // Önceki turların kök nedeni (etkisiz bulunan turlar arşivde kalır) ve yeni tur uyarısı
        if (d.rounds && d.rounds.length) {
            $c.append($t.renderRounds(d));
        }
        // İlişkili kayıtlar (aynı kök neden / mükerrer / ilişkili)
        if ((d.links && d.links.length) || can.link) {
            $c.append($t.renderLinks(d));
        }

        // Faaliyetler
        if (d.status !== 'REPORTED' && d.status !== 'REJECTED') {
            $c.append($t.renderActions(d));
        }

        // Revize edilecek / yeni hazırlanacak dokümanlar
        if (d.status !== 'REPORTED' && d.status !== 'REJECTED') {
            $c.append($t.renderDocuments(d));
        }

        // Etkinlik doğrulama
        if (d.status === 'VERIFY' || d.effective) {
            const $v = $('<div class="nc-verify">');
            if (d.effective) {
                $v.append($('<b>').text(d.effective === 'Y' ? L['VERIFY_DONE_Y'] : L['VERIFY_DONE_N']),
                    $('<div>').text(L['F_RECURRED'] + ' ' + (d.recurred === 'Y' ? L['YES'] : L['NO'])), $('<div>').text(d.verifyNote || ''));
            } else {
                $v.append($('<b>').text(L['VERIFY_WAITING']), $('<div class="nc-hint">').text($t.fmt(L[d.monitoring ? 'VERIFY_WAITING_NOTE_MONITOR' : 'VERIFY_WAITING_NOTE'], $t.fmtDate(d.verifyDueDate))));
            }
            $c.append($t.block('fa-clipboard-check', L['VERIFY_TITLE'], $v));
        }

        // Kapanış
        if (d.closedAt) {
            $c.append($('<div class="nc-hint mt-2">').text($t.fmt(L['CLOSED_AT'], d.closedAt)));
        }

        // Aşamaya göre ana düğme
        const $bar = $('<div class="nc-bar">');
        if (can.evaluate) {
            $bar.append($('<button type="button" class="btn btn-sm btn-primary js-evaluate">').append($('<i class="fas fa-clipboard-check">'), document.createTextNode(' ' + L['BTN_EVALUATE'])));
        }
        if (can.startMonitoring) {
            $bar.append($('<button type="button" class="btn btn-sm btn-primary js-start-monitor">').append($('<i class="fas fa-binoculars">'), document.createTextNode(' ' + L['BTN_START_MONITOR'])));
        }
        if (can.reassign) {
            $bar.append($('<button type="button" class="btn btn-sm btn-default js-reassign">').append($('<i class="fas fa-user-edit">'), document.createTextNode(' ' + L['BTN_REASSIGN'])));
        }
        if (can.closeNoCapa) {
            $bar.append($('<button type="button" class="btn btn-sm btn-primary js-close-nocapa">').append($('<i class="fas fa-check-circle">'), document.createTextNode(' ' + L['BTN_CLOSE_NO_CAPA'])));
        }
        if (can['return']) {
            $bar.append($('<button type="button" class="btn btn-sm btn-default js-return">').append($('<i class="fas fa-reply">'), document.createTextNode(' ' + L['BTN_RETURN'])));
        }
        if (can.resubmit) {
            $bar.append($('<button type="button" class="btn btn-sm btn-primary js-resubmit">').append($('<i class="fas fa-paper-plane">'), document.createTextNode(' ' + L['BTN_RESUBMIT'])));
        }
        if (can.reopenClosed) {
            $bar.append($('<button type="button" class="btn btn-sm btn-primary js-reopen-closed">').append($('<i class="fas fa-undo-alt">'), document.createTextNode(' ' + L['BTN_REOPEN_CLOSED'])));
        }
        if (can.reopen) {
            $bar.append($('<button type="button" class="btn btn-sm btn-primary js-reopen">').append($('<i class="fas fa-undo-alt">'), document.createTextNode(' ' + L['BTN_REOPEN'])));
        }
        if (can.verify) {
            $bar.append($('<button type="button" class="btn btn-sm btn-primary js-verify">').append($('<i class="fas fa-check-double">'), document.createTextNode(' ' + L['BTN_VERIFY'])));
        }
        $bar.append($('<button type="button" class="btn btn-sm btn-default js-fr20">').append($('<i class="fas fa-file-pdf">'), document.createTextNode(' ' + L['BTN_FR20'])));
        $c.append($bar);

        // Zaman çizelgesi
        const $tl = $('<ul class="nc-timeline">');
        d.log.forEach(function (l) {
            const note = (l.event === 'PLAN_STARTED' || l.event === 'PLAN_SUBMITTED') && /^\d+$/.test(l.note || '') ? $t.fmt(L['PLAN_STARTED_COUNT'], parseInt(l.note, 10)) : l.note;
            $tl.append($('<li>').append($('<b>').text(L['EV_' + l.event] || l.event), note ? document.createTextNode(' · ' + note) : null,
                $('<div class="t">').text(l.at + (l.userName ? ' · ' + l.userName : ''))));
        });
        $c.append($t.block('fa-history', L['TIMELINE'], $tl));
    },

    block: function (icon, title) {
        const $b = $('<div class="nc-block">').append($('<h6>').append($('<i class="fas">').addClass(icon).css('color', '#98a2b3'), document.createTextNode(title)));
        for (let i = 2; i < arguments.length; i++) { $b.append(arguments[i]); }
        return $b;
    },

    renderRounds: function (d) {
        const $t = $.DLNFrame;
        const L = $t.data.lang;
        const $b = $t.block('fa-history', L['ROUNDS_TITLE']);
        d.rounds.forEach(function (r) {
            $b.append($('<div class="nc-round">').append(
                $('<div class="nc-round-h">').text($t.fmt(L['ROUND'], r.round) + ' · ' + r.archivedAt + (r.archivedBy ? ' · ' + r.archivedBy : '')),
                $('<div class="nc-text">').toggleClass('muted', !r.rootCause).text(r.rootCause || L['NONE']),
                r.outcome ? $('<div class="nc-done-note">').text(L['F_ROUND_OUTCOME'] + ': ' + r.outcome) : null));
        });
        return $b;
    },

    renderLinks: function (d) {
        const $t = $.DLNFrame;
        const L = $t.data.lang;
        const $b = $t.block('fa-link', L['LINKS_TITLE']);
        if (!d.links.length) {
            $b.append($('<div class="nc-text muted">').text(L['NO_LINKS']));
        }
        d.links.forEach(function (x) {
            const kind = x.kind === 'DUPLICATE' ? L[x.original ? 'LK_DUPLICATE_OF' : 'LK_DUPLICATE_BY'] : L['LK_' + x.kind];
            $b.append($('<div class="nc-link-item">').append(
                $('<a href="#" class="js-open-link">').attr('data-id', x.ncId).text(x.ncNo), document.createTextNode(' · ' + x.title),
                $('<span class="nc-badge ml-2">').addClass('st-' + x.status).text(L['ST_' + x.status]), $('<span class="nc-link-kind ml-2">').text(kind),
                x.note ? $('<div class="nc-done-note">').text(x.note) : null,
                $t.data.o.quality ? $('<button type="button" class="btn btn-xs btn-outline-danger js-del-link float-right">').attr({ 'data-id': x.linkId, title: L['BTN_DELETE'] }).append($('<i class="fas fa-unlink">')) : null));
        });
        if (d.can.link) {
            $b.append($('<div class="mt-2">').append($('<button type="button" class="btn btn-sm btn-default js-add-link">').append($('<i class="fas fa-plus">'), document.createTextNode(' ' + L['BTN_ADD_LINK']))));
        }
        return $b;
    },

    openLink: function () {
        const $t = $.DLNFrame;
        const L = $t.data.lang;
        $('#LK_NO, #LK_NOTE').val('');
        $t.fillSelect($('#LK_KIND'), ['ROOT_CAUSE', 'DUPLICATE', 'RELATED'].map(function (k) { return { id: k, text: L['LK_OPT_' + k] }; }), $('#modalLink'), 'ROOT_CAUSE');
        $('#modalLink').modal('show');
    },

    saveLink: function () {
        const $t = $.DLNFrame;
        const no = $.trim($('#LK_NO').val());
        if (!no) { $t.warn($t.data.lang['ERR_LINK_TARGET']); return; }
        $t.request('setLink', { NC_ID: $t.data.currentId, TARGET_NO: no, KIND: $('#LK_KIND').val(), NOTE: $.trim($('#LK_NOTE').val()) }, function (result) {
            $('#modalLink').modal('hide');
            $.fn.ntyi({ type: 'information', layout: 'topRight', text: result['resMsg'] });
            $t.reload();
        });
    },

    deleteLink: function (id) {
        const $t = $.DLNFrame;
        const L = $t.data.lang;
        $.fn.nty({
            type: 'information', text: L['CONFIRM_DELETE_LINK'],
            buttons: [
                { text: L['BTN_YES_TEXT'], onClick: function ($noty) {
                    $noty.close();
                    $t.request('deleteLink', { LINK_ID: id }, function (result) {
                        $.fn.ntyi({ type: 'information', layout: 'topRight', text: result['resMsg'] });
                        $t.reload();
                    });
                } },
                { text: L['BTN_NO_TEXT'] }
            ]
        });
    },

    renderActions: function (d) {
        const $t = $.DLNFrame;
        const $dd = $t.data;
        const L = $dd.lang;
        const can = d.can;
        const quality = $dd.o.quality;
        const owner = d.ownerId === $dd.o.userId;
        const $wrap = $('<div class="nc-block">').append($('<h6>').append($('<i class="fas fa-tasks">').css('color', '#98a2b3'), document.createTextNode(L['ACTIONS_TITLE'])));
        if (d.status === 'ANALYSIS' && d.planApproval === 'PENDING') {
            const $bn = $('<div class="nc-banner" style="background:#eff6ff;border-color:#bfdbfe;color:#1e40af">').append($('<b>').append($('<i class="fas fa-hourglass-half mr-1">'), document.createTextNode(L['PLAN_PENDING_TITLE'])),
                document.createTextNode(L[quality ? 'PLAN_PENDING_Q' : 'PLAN_PENDING_O']));
            if (can.approvePlan) {
                $bn.append($('<div class="mt-2">').append(
                    $('<button type="button" class="btn btn-sm btn-success js-approve-plan">').append($('<i class="fas fa-check">'), document.createTextNode(' ' + L['BTN_PLAN_APPROVE'])), ' ',
                    $('<button type="button" class="btn btn-sm btn-outline-danger js-return-plan">').append($('<i class="fas fa-undo">'), document.createTextNode(' ' + L['BTN_PLAN_RETURN']))));
            }
            $wrap.append($bn);
        } else if (d.status === 'ANALYSIS' && d.planApproval === 'RETURNED') {
            $wrap.append($('<div class="nc-banner">').append($('<b>').append($('<i class="fas fa-undo mr-1">'), document.createTextNode(L['PLAN_RETURNED_TITLE'])), document.createTextNode(d.planApprovalNote || '')));
        } else if (d.planApproval === 'APPROVED') {
            $wrap.append($('<div class="nc-hint mb-2">').append($('<i class="fas fa-check-circle mr-1" style="color:#12b76a">'), document.createTextNode(L['PLAN_APPROVED_NOTE'])));
        }
        if (!d.actions.length) {
            $wrap.append($('<div class="nc-text muted">').text(L['NO_ACTIONS']));
        } else {
            const $tb = $('<tbody>');
            let lastRound = null;
            d.actions.forEach(function (a) {
                if (d.round > 1 && a.round !== lastRound) {
                    lastRound = a.round;
                    $tb.append($('<tr class="round-sep">').append($('<td colspan="5">').text($t.fmt(L['ROUND'], a.round) + (a.round < d.round ? ' · ' + L['ROUND_PREVIOUS'] : ''))));
                }
                const current = a.round === d.round;
                const $st = a.status === 'DONE'
                    ? $('<span class="nc-badge st-CLOSED">').text(L['ACT_DONE'])
                    : $('<span class="nc-badge">').addClass(a.overdue ? 'nc-late' : 'st-ANALYSIS').text(a.overdue ? L['OVERDUE'] : L['ACT_OPEN']);
                const $btns = $('<td class="text-right text-nowrap">');
                if (a.status === 'OPEN' && current) {
                    if (can.complete && (a.mine || quality)) {
                        $btns.append($('<button type="button" class="btn btn-sm btn-success js-complete">').attr('data-id', a.actionId).append($('<i class="fas fa-check">'), document.createTextNode(' ' + L['BTN_COMPLETE'])), ' ');
                    }
                    if (can.plan) {
                        $btns.append($('<button type="button" class="btn btn-sm btn-outline-secondary js-edit-action">').attr({ 'data-id': a.actionId, title: L['BTN_EDIT'] }).append($('<i class="fas fa-pen">')), ' ',
                            $('<button type="button" class="btn btn-sm btn-outline-danger js-del-action">').attr({ 'data-id': a.actionId, title: L['BTN_DELETE'] }).append($('<i class="fas fa-trash-alt">')));
                    }
                }
                $tb.append($('<tr>').append(
                    $('<td>').append($('<span class="nc-type">').addClass(a.type).text(L['TYPE_' + a.type])),
                    $('<td>').append(document.createTextNode(a.description),
                        a.resourceNeed ? $('<div class="nc-done-note">').text(L['F_RESOURCE'] + ': ' + a.resourceNeed) : null,
                        a.status === 'DONE' ? $('<div class="nc-done-note">').text(a.doneAt + ' · ' + (a.doneByName || '') + ' · ' + a.doneNote) : null),
                    $('<td class="text-nowrap">').text(a.responsibleName),
                    $('<td class="text-nowrap">').append(document.createTextNode($t.fmtDate(a.dueDate)), '<br>', $st),
                    $btns));
            });
            $wrap.append($('<div class="table-responsive">').append($('<table class="nc-actions">').append(
                $('<thead>').append($('<tr>').append($('<th>').text(L['COL_TYPE']), $('<th>').text(L['COL_ACTION']), $('<th>').text(L['COL_RESPONSIBLE']), $('<th>').text(L['COL_DUE']), $('<th>'))), $tb)));
        }
        const $bar = $('<div class="nc-bar">');
        if (can.plan) {
            $bar.append($('<button type="button" class="btn btn-sm btn-default js-add-action">').append($('<i class="fas fa-plus">'), document.createTextNode(' ' + L['BTN_ADD_ACTION'])));
        }
        if (d.status === 'ANALYSIS' && can.plan && d.planApproval !== 'PENDING') {
            const submit = d.planNeedsApproval && !quality;
            $bar.append($('<button type="button" class="btn btn-sm btn-primary js-start">').prop('disabled', !can.start)
                .attr('title', can.start ? '' : L['START_HINT']).append($('<i class="fas fa-play">'), document.createTextNode(' ' + L[submit ? 'BTN_SUBMIT_PLAN' : 'BTN_START'])));
            if (!can.start) { $bar.append($('<span class="nc-hint align-self-center">').text(L['START_HINT'])); }
            else if (submit) { $bar.append($('<span class="nc-hint align-self-center">').text(L['SUBMIT_HINT'])); }
        }
        if (d.status === 'ACTION' && can.plan) {
            $bar.append($('<span class="nc-hint align-self-center">').text(L['PLAN_CHANGE_NOTE']));
        }
        $wrap.append($bar);
        return $wrap;
    },

    /* ---------------- Yeni bildirim ---------------- */

    // Başlık listesi: seviye 1 hep dolu; 2. ve 3. seviye bir üst seçime göre dolar
    fillTopic: function (level, parentId) {
        const $t = $.DLNFrame;
        const items = $t.data.o.topics.filter(function (x) { return level === 1 ? x.level === 1 : (parentId && x.level === level && String(x.parentId) === String(parentId)); });
        $t.fillSelect($('#NC_TOPIC' + level), items, $('#modalNew'), null, true);
    },

    // "Diğer" türü seçilince açıklama alanı zorunlu olarak açılır
    topicOther: function () {
        const $t = $.DLNFrame;
        const id = $('#NC_TOPIC3').val();
        const t = id ? $t.data.o.topics.filter(function (x) { return String(x.id) === String(id); })[0] : null;
        const other = !!(t && t.other);
        $('#wrapTopicNote').prop('hidden', !other);
        if (!other) { $('#NC_TOPIC_NOTE').val(''); }
    },

    openNew: function () {
        const $t = $.DLNFrame;
        const $d = $t.data;
        const L = $d.lang;
        $('#NC_DESCRIPTION, #NC_CORRECTION, #NC_AFFECTED, #NC_TIME, #NC_TOPIC_NOTE').val('');
        $('#NC_DETECTED').val($t.today());
        $('#NC_URGENT').prop('checked', false);
        $('#NC_LATE_REASON').val('');
        $('#NC_DETECTED').attr('max', $t.today());
        $('#NC_FILES').val('');
        const $a = $('#newActions').empty();
        $t.opt.actions.forEach(function (k) {
            $a.append($('<div class="custom-control custom-checkbox">').append($('<input type="checkbox" class="custom-control-input">').attr({ id: 'NA_' + k, value: k }),
                $('<label class="custom-control-label">').attr('for', 'NA_' + k).text(L['AA_' + k])));
        });
        // İlişkili unsur: tür kutuları (çoklu) + ad/tanım; "Belirlenemedi" / "Uygulanamaz" bunlarla birlikte seçilemez
        const check = function (id, value, text, cls) {
            return $('<div class="custom-control custom-checkbox">').append($('<input type="checkbox" class="custom-control-input">').addClass(cls).attr({ id: id, value: value }),
                $('<label class="custom-control-label">').attr('for', id).text(text));
        };
        $('#newRelated').empty().append($t.opt.relatedTypes.map(function (k) { return check('NR_' + k, k, L['REL_' + k], 'js-rel'); }));
        $('#newRelatedNone').empty().append($t.opt.relatedNone.map(function (k) { return check('NN_' + k, k, L['REL_' + k], 'js-rel-none'); }));
        $('#NC_RELATED_NAME').val('');
        $('#wrapRelatedName').prop('hidden', true);
        $t.fillTopic(1, null); $t.fillTopic(2, null); $t.fillTopic(3, null); $t.topicOther();
        // Otomatik alanlar: bildiren, kullanıcı kodu, görev, şube, birim, bildirim tarihi / saati (sistem doldurur, değiştirilemez)
        const me = $d.o.me || {};
        const now = new Date();
        const auto = function (label, value) { return $('<div>').append($('<label>').text(label), $('<div>').text(value || '—')); };
        $('#newAuto').empty().append(auto(L['AUTO_NO'], L['AUTO_NO_VALUE']), auto(L['F_REPORTER'], me.name), auto(L['F_REPORTER_CODE'], me.code), auto(L['F_REPORTER_TITLE'], me.title),
            auto(L['F_LOCATION'], me.hasLocation ? me.location : null), auto(L['F_DEPARTMENT'], me.hasDepartment ? me.department : null),
            auto(L['AUTO_DATE'], $t.fmtDate($t.isoDate(now)) + ' ' + ('0' + now.getHours()).slice(-2) + ':' + ('0' + now.getMinutes()).slice(-2)), auto(L['AUTO_STATUS'], L['ST_REPORTED']));
        // Görev kaydı yoksa birim / şube seçimi açılır
        const needLoc = !me.hasLocation && ($d.o.locations || []).length > 0;
        const needDep = !me.hasDepartment;
        $('#newManualOrg').prop('hidden', !(needLoc || needDep));
        $('#wrapLocation').prop('hidden', !needLoc);
        $('#wrapDepartment').prop('hidden', !needDep);
        $t.fillSelect($('#NC_LOCATION'), $d.o.locations || [], $('#modalNew'), null, true);
        $t.fillSelect($('#NC_DEPARTMENT'), $d.o.departments, $('#modalNew'), null, true);
        // Olayın gerçekleştiği yer: önce şube, sonra birim seçilir (varsayılan bildirenin kendi şubesi / birimi; değiştirilebilir)
        $t.fillSelect($('#NC_EVENT_LOCATION'), $d.o.locations || [], $('#modalNew'), me.locationId || null, true);
        $t.fillEventDepartments(me.departmentId || null);
        $('#NC_EVENT_LOCATION').off('change.locdep').on('change.locdep', function () { $t.fillEventDepartments(null); });
        $t.lateCheck();
        $('#modalNew').modal('show');
    },

    // Olay birimi listesi: olay şubesinde işaretli birimler (şubede işaret yoksa bütün birimler). Seçili birim yeni listede yoksa temizlenir.
    fillEventDepartments: function (preferred) {
        const $t = $.DLNFrame;
        const $d = $t.data;
        const loc = parseInt($('#NC_EVENT_LOCATION').val(), 10) || 0;
        const allowed = ($d.o.locationDepartments || {})[loc];
        const items = allowed && allowed.length ? $d.o.departments.filter(function (x) { return allowed.indexOf(x.id) >= 0; }) : $d.o.departments;
        const current = preferred !== null && preferred !== undefined ? preferred : ($('#NC_EVENT_DEPARTMENT').val() || null);
        const keep = items.some(function (x) { return String(x.id) === String(current); }) ? current : null;
        $t.fillSelect($('#NC_EVENT_DEPARTMENT'), items, $('#modalNew'), keep, true);
        $('#NC_EVENT_DEPT_HINT').text(allowed && allowed.length ? $d.lang['EVENT_DEPT_FILTERED'] : '');
    },

    // Tespit zamanı ile şimdi arasındaki süre 24 saati (Acil ise 3 saati) aşıyorsa uyarı ve sebep alanı açılır; kaydı engellemez
    lateCheck: function () {
        const $t = $.DLNFrame;
        const L = $t.data.lang;
        const r = $t.data.o.rules || {};
        const d = $('#NC_DETECTED').val();
        const tm = $('#NC_TIME').val();
        let late = false;
        if (d) {
            const at = new Date(d + 'T' + (tm || '23:59') + ':00');
            const hours = (Date.now() - at.getTime()) / 3600000;
            const limit = $('#NC_URGENT').is(':checked') ? (r.lateHoursUrgent || 3) : (r.lateHours || 24);
            late = hours > limit;
            $('#lateWarn').text($t.fmt(L['LATE_WARN'], limit));
        }
        $('#wrapLate').prop('hidden', !late);
        if (!late) { $('#NC_LATE_REASON').val(''); }
    },

    // İlişkili unsur kutuları: tür seçilince ad alanı açılır; "Belirlenemedi"/"Uygulanamaz" seçilince türler temizlenir ve tersi
    relatedChanged: function ($input) {
        if ($input.hasClass('js-rel-none') && $input.is(':checked')) {
            $('.js-rel-none').not($input).prop('checked', false);
            $('.js-rel').prop('checked', false);
        } else if ($input.hasClass('js-rel') && $input.is(':checked')) {
            $('.js-rel-none').prop('checked', false);
        }
        const any = $('.js-rel:checked').length > 0;
        $('#wrapRelatedName').prop('hidden', !any);
        if (!any) { $('#NC_RELATED_NAME').val(''); }
    },

    saveNew: function () {
        const $t = $.DLNFrame;
        const L = $t.data.lang;
        const me = $t.data.o.me || {};
        const data = {
            TOPIC_ID: $('#NC_TOPIC3').val() || '', TOPIC_NOTE: $.trim($('#NC_TOPIC_NOTE').val()), EVENT_LOCATION_ID: $('#NC_EVENT_LOCATION').val() || '', EVENT_DEPARTMENT_ID: $('#NC_EVENT_DEPARTMENT').val() || '',
            DESCRIPTION: $.trim($('#NC_DESCRIPTION').val()), CORRECTION: $.trim($('#NC_CORRECTION').val()), AFFECTED_REF: $.trim($('#NC_AFFECTED').val()),
            RELATED_TYPES: $('.js-rel:checked').map(function () { return this.value; }).get().join(','), RELATED_NAME: $.trim($('#NC_RELATED_NAME').val()),
            RELATED_NONE: $('.js-rel-none:checked').val() || '',
            ACTIONS: $('#newActions input:checked').map(function () { return this.value; }).get().join(','),
            DETECTED_DATE: $('#NC_DETECTED').val(), DETECTED_TIME: $('#NC_TIME').val() || '', URGENT: $('#NC_URGENT').is(':checked') ? 'Y' : 'N', LATE_REASON: $.trim($('#NC_LATE_REASON').val()),
            LOCATION_ID: me.hasLocation ? '' : ($('#NC_LOCATION').val() || ''), DEPARTMENT_ID: me.hasDepartment ? '' : ($('#NC_DEPARTMENT').val() || '')
        };
        if (!data.TOPIC_ID) { $t.warn(L['ERR_TOPIC']); return; }
        if (data.RELATED_TYPES && !data.RELATED_NAME) { $t.warn(L['ERR_STAFF_REQUIRED']); return; }
        if (!$('#wrapTopicNote').prop('hidden') && !data.TOPIC_NOTE) { $t.warn(L['ERR_TOPIC_NOTE_REQUIRED']); return; }
        if (data.ACTIONS.split(',').indexOf('AA09') >= 0 && !data.CORRECTION) { $t.warn(L['ERR_ACTION_OTHER_REQUIRED']); return; }
        if (data.DETECTED_DATE && data.DETECTED_TIME && new Date(data.DETECTED_DATE + 'T' + data.DETECTED_TIME + ':00').getTime() > Date.now()) { $t.warn(L['ERR_DETECTED_TIME_FUTURE']); return; }
        if (!data.DESCRIPTION || !data.DETECTED_DATE || !data.DETECTED_TIME) { $t.warn(L['ERR_NEW_INPUT']); return; }
        if (data.DESCRIPTION.length < 10) { $t.warn(L['ERR_DESCRIPTION_SHORT']); return; }
        if (($t.data.o.locations || []).length > 0 && !data.EVENT_LOCATION_ID) { $t.warn(L['ERR_EVENT_LOCATION']); return; }
        if (!data.EVENT_DEPARTMENT_ID) { $t.warn(L['ERR_EVENT_DEPARTMENT']); return; }
        if (!me.hasDepartment && !data.DEPARTMENT_ID) { $t.warn(L['ERR_NEW_INPUT']); return; }
        if (!me.hasLocation && ($t.data.o.locations || []).length > 0 && !data.LOCATION_ID) { $t.warn(L['ERR_LOCATION']); return; }
        const files = $('#NC_FILES')[0].files;
        const bad = $t.checkFiles(files, 0);
        if (bad) { $t.warn(bad); return; }
        const send = function () {
            const done = function (result) {
                $('#modalNew').modal('hide');
                $.fn.ntyi({ type: 'information', layout: 'topRight', text: result['resMsg'] });
                $t.data.filter = 'ALL';
                $t.reload(result['resObject']['NC_ID']);
            };
            if (!files.length) { $t.request('setNc', data, done); return; }
            const fd = new FormData();
            Object.keys(data).forEach(function (k) { fd.append(k, data[k]); });
            Array.prototype.forEach.call(files, function (f) { fd.append('FILES[]', f, f.name); });
            $t.requestForm('setNc', fd, done);
        };
        // Yumuşak uyarı: aynı kişi, aynı tür, aynı şube, son 7 gün içinde kayıt açmış mı? Yine de açılabilir
        $t.request('getRecentOwn', { TOPIC_ID: data.TOPIC_ID, EVENT_LOCATION_ID: data.EVENT_LOCATION_ID }, function (res) {
            const rows = res['resObject'] || [];
            if (!rows.length) { send(); return; }
            const $m = $('<div>').append($('<div>').text(L['RECENT_OWN_TEXT']),
                $('<ul class="mt-2 mb-0 pl-3">').append(rows.map(function (r) { return $('<li>').text(r.no + ' · ' + r.date + ' · ' + L['ST_' + r.status]); })),
                $('<div class="mt-2">').text(L['RECENT_OWN_ASK']));
            $.fn.nty({ type: 'warning', text: $m.html(), buttons: [
                { text: L['BTN_RECENT_YES'], onClick: function ($noty) { $noty.close(); send(); } },
                { text: L['BTN_RECENT_NO'] }
            ] });
        });
    },

    /* ---------------- Ekler (belge / fotoğraf) ---------------- */

    fmtSize: function (n) { return n >= 1048576 ? (n / 1048576).toFixed(1) + ' MB' : Math.max(1, Math.round(n / 1024)) + ' KB'; },

    // Tarayıcı tarafı ön kontrol (sunucu aynı kuralları yeniden denetler): tür, boyut, kayıt başına sayı
    checkFiles: function (files, have) {
        const L = $.DLNFrame.data.lang;
        if (have + files.length > 10) { return L['ERR_ATTACH_COUNT']; }
        for (let i = 0; i < files.length; i++) {
            const ext = (files[i].name.split('.').pop() || '').toLowerCase();
            if (['pdf', 'jpg', 'jpeg', 'png', 'doc', 'docx', 'xls', 'xlsx'].indexOf(ext) < 0) { return L['ERR_ATTACH_TYPE'] + ' (' + files[i].name + ')'; }
            if (files[i].size > 10485760) { return L['ERR_ATTACH_SIZE'] + ' (' + files[i].name + ')'; }
            if (files[i].size <= 0) { return L['ERR_ATTACH_EMPTY'] + ' (' + files[i].name + ')'; }
        }
        return '';
    },

    renderAttachments: function (d) {
        const $t = $.DLNFrame;
        const L = $t.data.lang;
        const $ul = $('<ul class="list-unstyled mb-0">');
        d.attachments.forEach(function (a) {
            const icon = a.mime.indexOf('image/') === 0 ? 'fa-file-image' : (a.mime === 'application/pdf' ? 'fa-file-pdf' : (/sheet|excel/.test(a.mime) ? 'fa-file-excel' : 'fa-file-word'));
            $ul.append($('<li class="d-flex align-items-center mb-1">').append(
                $('<i class="fas mr-2">').addClass(icon).css('color', '#98a2b3'),
                $('<a href="#" class="js-get-att">').attr('data-id', a.id).text(a.name),
                a.actionText ? $('<span class="nc-badge ml-2">').attr('title', a.actionText).text(L['ATTACH_FOR_ACTION'] + ': ' + (a.actionText.length > 40 ? a.actionText.substr(0, 40) + '…' : a.actionText)) : null,
                $('<span class="nc-hint ml-2">').text($t.fmtSize(a.size) + (a.byName ? ' · ' + a.byName : '') + (a.at ? ' · ' + a.at : '')),
                a.canDelete ? $('<button type="button" class="btn btn-xs btn-link text-danger js-del-att ml-auto">').attr({ 'data-id': a.id, title: L['ATTACH_DELETE'] }).append('<i class="fas fa-trash">') : null));
        });
        if (!d.attachments.length) { $ul.append($('<li class="nc-hint">').text(L['ATTACH_NONE'])); }
        return $t.block('fa-paperclip', L['ATTACH_TITLE'], $ul,
            d.can.attach ? $('<div class="mt-2">').append($('<button type="button" class="btn btn-sm btn-default js-add-att">').append($('<i class="fas fa-plus">'), document.createTextNode(' ' + L['BTN_ATTACH']))) : null,
            $('<div class="nc-hint mt-1">').text(L['ATTACH_HINT']));
    },

    uploadAttachments: function (files) {
        const $t = $.DLNFrame;
        if (!files || !files.length) { return; }
        const bad = $t.checkFiles(files, $('#detail .js-get-att').length);
        if (bad) { $t.warn(bad); return; }
        const fd = new FormData();
        fd.append('NC_ID', $t.data.currentId);
        Array.prototype.forEach.call(files, function (f) { fd.append('FILES[]', f, f.name); });
        $t.requestForm('setAttachment', fd, function (result) {
            $.fn.ntyi({ type: 'information', layout: 'topRight', text: result['resMsg'] });
            $t.reload();
        });
    },

    // Dosya, yetki kontrolünden geçerek sunucudan gelir ve tarayıcıya indirilir
    downloadAttachment: function (id) {
        const $t = $.DLNFrame;
        $t.request('getAttachment', { ATTACHMENT_ID: id }, function (result) {
            const o = result['resObject'];
            const bytes = Uint8Array.from(atob(o.base64), function (c) { return c.charCodeAt(0); });
            const url = URL.createObjectURL(new Blob([bytes], { type: o.mime }));
            const a = document.createElement('a');
            a.href = url;
            a.download = o.fileName;
            document.body.appendChild(a);
            a.click();
            a.remove();
            setTimeout(function () { URL.revokeObjectURL(url); }, 10000);
        });
    },

    deleteAttachment: function (id) {
        const $t = $.DLNFrame;
        const L = $t.data.lang;
        if (['REPORTED', 'RETURNED'].indexOf($t.data.d.status) < 0) {   // kabulden sonra gerekçe istenir
            $t.data.pendingChange = { id: id };
            $t.openReason('ATT_DELETE');
            return;
        }
        $.fn.nty({
            type: 'information', text: L['CONFIRM_DELETE_ATTACH'],
            buttons: [
                { text: L['BTN_YES_TEXT'], onClick: function ($noty) {
                    $noty.close();
                    $t.request('deleteAttachment', { ATTACHMENT_ID: id }, function (result) {
                        $.fn.ntyi({ type: 'information', layout: 'topRight', text: result['resMsg'] });
                        $t.reload();
                    });
                } },
                { text: L['BTN_NO_TEXT'] }
            ]
        });
    },

    /* ---------------- Başlık listesi yönetimi (kalite) ---------------- */

    openTopics: function () {
        const $t = $.DLNFrame;
        $t.data.tp = { sel1: null, sel2: null };
        $t.loadTopics(function () { $('#modalTopics').modal('show'); });
    },

    loadTopics: function (done) {
        const $t = $.DLNFrame;
        $t.request('getTopics', {}, function (result) {
            $t.data.topicsAll = result['resObject'];
            $t.syncTopicOptions();
            $t.renderTopics();
            if (done) { done(); }
        });
    },

    // Bildirim formundaki kademeli listeyi (yalnızca etkin ve üstü etkin başlıklar) yönetim listesiyle eşler
    syncTopicOptions: function () {
        const $t = $.DLNFrame;
        const all = $t.data.topicsAll;
        const byId = {};
        all.forEach(function (x) { byId[x.id] = x; });
        const ok = function (x) { return x.active && (x.parentId === null || (byId[x.parentId] && ok(byId[x.parentId]))); };
        $t.data.o.topics = all.filter(ok).map(function (x) { return { id: x.id, parentId: x.parentId, level: x.level, name: x.name, other: x.other }; });
    },

    renderTopics: function () {
        const $t = $.DLNFrame;
        const L = $t.data.lang;
        const tp = $t.data.tp;
        const all = $t.data.topicsAll;
        [1, 2, 3].forEach(function (lv) {
            const $col = $('#tpCol' + lv).empty();
            const parent = lv === 1 ? true : (lv === 2 ? tp.sel1 : tp.sel2);
            $('.js-tp-add[data-level="' + lv + '"]').prop('disabled', !parent);
            if (!parent) { $col.append($('<div class="tp-empty">').text(L['TOPIC_SELECT_PARENT'])); return; }
            const items = all.filter(function (x) { return x.level === lv && (lv === 1 || x.parentId === parent); });
            if (!items.length) { $col.append($('<div class="tp-empty">').text(L['TOPIC_EMPTY'])); return; }
            items.forEach(function (x, i) {
                const $r = $('<div class="tp-item">').attr({ 'data-id': x.id, 'data-level': lv })
                    .toggleClass('sel', (lv === 1 && x.id === tp.sel1) || (lv === 2 && x.id === tp.sel2)).toggleClass('off', !x.active);
                $r.append($('<span class="tp-name">').text(x.name));
                if (lv === 1 && x.stage) { $r.append($('<span class="tp-tag">').text(L['SRC_' + x.stage] || x.stage)); }
                if (x.other) { $r.append($('<span class="tp-tag">').text(L['TOPIC_OTHER_TAG'])); }
                if (x.qualityOnly) { $r.append($('<span class="tp-tag" title="' + L['TOPIC_QUALITY_ONLY'] + '">').text(L['TOPIC_QUALITY_TAG'])); }
                if (!x.active) { $r.append($('<span class="tp-tag">').text(L['TOPIC_PASSIVE'])); }
                if (x.used) { $r.append($('<span class="tp-tag" title="' + L['TOPIC_USED'] + '">').text(x.used)); }
                $r.append($('<span class="tp-btns">').append(
                    $('<button type="button" class="js-tp-up">').prop('disabled', i === 0).append('<i class="fas fa-arrow-up">'),
                    $('<button type="button" class="js-tp-down">').prop('disabled', i === items.length - 1).append('<i class="fas fa-arrow-down">'),
                    $('<button type="button" class="js-tp-edit">').attr('title', L['TOPIC_EDIT']).append('<i class="fas fa-pen">'),
                    $('<button type="button" class="js-tp-toggle">').attr('title', x.active ? L['TOPIC_DEACTIVATE'] : L['TOPIC_ACTIVATE']).append($('<i class="fas">').addClass(x.active ? 'fa-eye-slash' : 'fa-eye'))));
                $col.append($r);
            });
        });
    },

    openTopicEdit: function (id, level) {
        const $t = $.DLNFrame;
        const L = $t.data.lang;
        const x = id ? $t.data.topicsAll.filter(function (y) { return y.id === id; })[0] : null;
        const lv = x ? x.level : level;
        $t.data.tp.edit = { id: id || 0, level: lv, parentId: lv === 1 ? 0 : (lv === 2 ? $t.data.tp.sel1 : $t.data.tp.sel2) };
        $('#TP_NAME').val(x ? x.name : '');
        $('#tpStageWrap').prop('hidden', lv !== 1);
        $('#tpOtherWrap').prop('hidden', lv !== 3);
        $('#tpQualityWrap').prop('hidden', lv === 1);
        $('#TP_QUALITY').prop('checked', !!(x && x.qualityOnly));
        $('#TP_OTHER').prop('checked', !!(x && x.other));
        const stages = ['PREANALYTIC', 'ANALYTIC', 'POSTANALYTIC', 'SUPPORT', 'COMPLAINT', 'QMS', 'OTHER'].map(function (s) { return { id: s, text: L['SRC_' + s] }; });
        $t.fillSelect($('#TP_STAGE'), stages, $('#modalTopic'), x && x.stage ? x.stage : null, true);
        $('#modalTopic').modal('show');
    },

    saveTopic: function () {
        const $t = $.DLNFrame;
        const L = $t.data.lang;
        const e = $t.data.tp.edit;
        const data = { TOPIC_ID: e.id, PARENT_ID: e.parentId, LEVEL: e.level, NAME: $.trim($('#TP_NAME').val()), STAGE: $('#TP_STAGE').val() || '', OTHER: $('#TP_OTHER').is(':checked') ? 'Y' : 'N', QUALITY_ONLY: $('#TP_QUALITY').is(':checked') ? 'Y' : 'N' };
        if (!data.NAME) { $t.warn(L['ERR_TOPIC_NAME']); return; }
        if (e.level === 1 && !data.STAGE) { $t.warn(L['ERR_TOPIC_STAGE']); return; }
        $t.request('setTopic', data, function (result) {
            $('#modalTopic').modal('hide');
            $.fn.ntyi({ type: 'information', layout: 'topRight', text: result['resMsg'] });
            $t.loadTopics();
        });
    },

    moveTopic: function (id, dir) {
        const $t = $.DLNFrame;
        $t.request('moveTopic', { TOPIC_ID: id, DIR: dir }, function () { $t.loadTopics(); }, true);
    },

    toggleTopic: function (id) {
        const $t = $.DLNFrame;
        const x = $t.data.topicsAll.filter(function (y) { return y.id === id; })[0];
        $t.request('setTopicActive', { TOPIC_ID: id, ACTIVE: x.active ? 'N' : 'Y' }, function () { $t.loadTopics(); }, true);
    },

    /* ---------------- Değerlendirme ---------------- */

    openEvaluate: function () {
        const $t = $.DLNFrame;
        const $d = $t.data;
        $t.fillSelect($('#EV_OWNER'), $d.o.users, $('#modalEvaluate'), null, true);
        // Kritiklik yalnızca risk bölümünde sorulur; burada salt okunur gösterilir ve termin önerisi ona (ve Acil işaretine) göre gelir
        const sev = $d.d.severity;
        const days = ($d.o.rules || {}).dueDays || {};
        const n = $d.d.urgent ? days.URGENT : days[sev];
        $('#EV_SEVERITY').attr('class', 'nc-badge sev-' + sev).text($d.d.riskHarm ? $d.lang['SEV_' + sev] : '—');
        $('#EV_URGENT').prop('hidden', !$d.d.urgent);
        const due = new Date(); due.setDate(due.getDate() + (n || 30));
        $('#EV_DUE').val($t.isoDate(due));
        $('#EV_DUE_HINT').text($t.fmt($d.lang['DUE_SUGGEST'], n || 30, $d.d.urgent ? $d.lang['URGENT'] : $d.lang['SEV_' + sev]));
        $('#EV_REASON, #EV_DUPLICATE').val('');
        $('#EV_KIND button').removeClass('active').filter('[data-value="INVALID"]').addClass('active');
        $('#wrapDuplicate').prop('hidden', true);
        $t.setEvalMode('accept');
        $('#modalEvaluate').modal('show');
    },

    setEvalMode: function (mode) {
        $.DLNFrame.data.evalMode = mode;
        $('#evalMode .btn').removeClass('active').filter('[data-mode="' + mode + '"]').addClass('active');
        $('#evalAccept').prop('hidden', mode !== 'accept');
        $('#evalReject').prop('hidden', mode !== 'reject');
    },

    saveEvaluate: function () {
        const $t = $.DLNFrame;
        const L = $t.data.lang;
        const accept = $t.data.evalMode === 'accept';
        const data = { NC_ID: $t.data.currentId, ACCEPT: accept ? 'Y' : 'N', OWNER_ID: $('#EV_OWNER').val(), DUE_DATE: $('#EV_DUE').val(), REASON: $.trim($('#EV_REASON').val()) };
        if (accept && !$t.data.d.decision) { $t.warn(L['ERR_EVAL_FIRST']); return; }
        if (accept && (!data.OWNER_ID || !data.DUE_DATE)) { $t.warn(L['ERR_EVAL_INPUT']); return; }
        if (!accept && data.REASON.length < 10) { $t.warn(L['ERR_REJECT_REASON']); return; }
        if (!accept) {
            data.REJECT_KIND = $('#EV_KIND button.active').data('value') || 'INVALID';
            data.DUPLICATE_NO = data.REJECT_KIND === 'DUPLICATE' ? $.trim($('#EV_DUPLICATE').val()) : '';
            if (data.REJECT_KIND === 'DUPLICATE' && !data.DUPLICATE_NO) { $t.warn(L['ERR_LINK_TARGET']); return; }
        }
        $t.request('setEvaluate', data, function (result) {
            $('#modalEvaluate').modal('hide');
            $.fn.ntyi({ type: 'information', layout: 'topRight', text: result['resMsg'] });
            $t.reload();
        });
    },

    /* ---------------- Sorumluyu değiştir / geçersizi yeniden aç ---------------- */

    openOwner: function () {
        const $t = $.DLNFrame;
        const $d = $t.data;
        const cur = $d.d;
        $('#ownerCurrent').text($t.fmt($d.lang['REASSIGN_CURRENT'], cur.ownerName || '—', $t.fmtDate(cur.dueDate) || '—'));
        // Mevcut sorumlu listede yok: aynı kişi seçilemez
        $t.fillSelect($('#OW_OWNER'), $d.o.users.filter(function (u) { return u.id !== cur.ownerId; }), $('#modalOwner'), null, true);
        $('#OW_DUE').val('');
        $('#OW_REASON').val('');
        $('#modalOwner').modal('show');
    },

    saveOwner: function () {
        const $t = $.DLNFrame;
        const L = $t.data.lang;
        const data = { NC_ID: $t.data.currentId, OWNER_ID: $('#OW_OWNER').val(), DUE_DATE: $('#OW_DUE').val(), REASON: $.trim($('#OW_REASON').val()) };
        if (!data.OWNER_ID) { $t.warn(L['ERR_EVAL_INPUT']); return; }
        if (!data.REASON) { $t.warn(L['ERR_CHANGE_REASON']); return; }
        $t.request('setOwner', data, function (result) {
            $('#modalOwner').modal('hide');
            $.fn.ntyi({ type: 'information', layout: 'topRight', text: result['resMsg'] });
            $t.reload();
        });

    },


    // closed = true: kapanmış kaydı yeniden aç (hedef aşama seçilir); değilse geçersiz sayılanı yeniden aç
    // İzleme al: sorumlu, hedef tarih (kritikliğe göre öneri), ölçüt
    openMonitor: function () {
        const $t = $.DLNFrame;
        const $d = $t.data;
        const L = $d.lang;
        const days = (($d.o.rules || {}).verifyDays || {})[$d.d.severity] || 30;
        const due = new Date();
        due.setDate(due.getDate() + days);
        $t.fillSelect($('#MN_OWNER'), $d.o.users, $('#modalMonitor'), null, true);
        $('#MN_DUE').val($t.isoDate(due));
        $('#MN_CRITERIA').val('');
        $('#MN_DUE_HINT').text($t.fmt(L['MONITOR_DUE_HINT'], days));
        $('#MN_CONTEXT').text((L['DEC_' + $d.d.decision] || '') + (($d.d.decisionNote) ? ' · ' + $d.d.decisionNote : ''));
        $('#modalMonitor').modal('show');
    },

    saveMonitor: function () {
        const $t = $.DLNFrame;
        const L = $t.data.lang;
        const data = { NC_ID: $t.data.currentId, OWNER_ID: $('#MN_OWNER').val() || '', DUE_DATE: $('#MN_DUE').val(), CRITERIA: $.trim($('#MN_CRITERIA').val()) };
        if (!data.OWNER_ID) { $t.warn(L['ERR_OWNER']); return; }
        if (!data.DUE_DATE || data.DUE_DATE < $t.isoDate(new Date())) { $t.warn(L['ERR_MONITOR_DUE_PAST']); return; }
        if (data.CRITERIA.length < 10) { $t.warn(L['ERR_MONITOR_CRITERIA']); return; }
        $t.request('setMonitor', data, function (result) {
            $('#modalMonitor').modal('hide');
            $.fn.ntyi({ type: 'information', layout: 'topRight', text: result['resMsg'] });
            $t.data.filter = 'ALL';
            $t.reload();
        });
    },

    openReopen: function (closed) {
        const $t = $.DLNFrame;
        const $d = $t.data;
        const L = $d.lang;
        $d.reopenClosed = !!closed;
        $('#modalReopenLabel').text(L[closed ? 'REOPEN_CLOSED_TITLE' : 'REOPEN_TITLE']);
        $('#reopenLabel').text(L[closed ? 'F_REOPEN_CLOSED_REASON' : 'F_REOPEN_REASON']);
        $('#reopenHint').text(L[closed ? 'REOPEN_CLOSED_HINT' : 'REOPEN_HINT']);
        $('#wrapReopenTarget').prop('hidden', !closed);
        if (closed) {
            const hasActions = ($d.d.actions || []).some(function (a) { return a.round === $d.d.round; });
            const targets = [['REPORTED', L['RT_REPORTED']]];
            if ($d.d.ownerId) { targets.push(['ANALYSIS', L['RT_ANALYSIS']]); }
            if (hasActions) { targets.push(['VERIFY', L['RT_VERIFY']]); }
            $t.fillSelect($('#RO_TARGET'), targets.map(function (x) { return { id: x[0], text: x[1] }; }), $('#modalReopen'), null, true);
            $('#reopenPrevious').text(L['F_CLOSED_AT'] + ': ' + ($d.d.closedAt || '—'));
        } else {
            $('#reopenPrevious').text(L['F_REJECT_REASON'] + ': ' + ($d.d.rejectReason || '—'));
        }
        $('#RO_REASON, #RO_DUE').val('');
        $('#wrapReopenDue').prop('hidden', true);
        $('#modalReopen').modal('show');
    },

    saveReopen: function () {
        const $t = $.DLNFrame;
        const reason = $.trim($('#RO_REASON').val());
        const closed = $t.data.reopenClosed;
        if (reason.length < 10) { $t.warn($t.data.lang['ERR_CHANGE_REASON']); return; }
        if (closed && !$('#RO_TARGET').val()) { $t.warn($t.data.lang['ERR_REOPEN_TARGET']); return; }
        const reDue = $('#RO_DUE').val();
        if (closed && $('#RO_TARGET').val() === 'ANALYSIS' && (!reDue || reDue <= $t.isoDate(new Date()))) { $t.warn($t.data.lang['ERR_NEW_DUE']); return; }
        $t.request(closed ? 'setReopenClosed' : 'setReopen', closed ? { NC_ID: $t.data.currentId, REASON: reason, TARGET: $('#RO_TARGET').val(), NEW_DUE_DATE: $('#RO_TARGET').val() === 'ANALYSIS' ? reDue : '' } : { NC_ID: $t.data.currentId, REASON: reason }, function (result) {
            $('#modalReopen').modal('hide');
            $.fn.ntyi({ type: 'information', layout: 'topRight', text: result['resMsg'] });
            $t.data.filter = 'ALL';
            $t.reload();
        });
    },

    // Gerekçeli işlem (kalite): RETURN = bildirene iade, CLOSE = DÖF açmadan kapat
    openReason: function (mode) {
        const $t = $.DLNFrame;
        const L = $t.data.lang;
        const d = $t.data.d;
        $t.data.reasonMode = mode;
        const re = mode === 'REASSESS' || mode === 'REEVAL';
        const texts = {
            CONTRA: ['CONTRA_TITLE', 'F_CONTRA_REASON', 'CONTRA_HINT', 'BTN_CONTRA_SAVE'],
            ATT_DELETE: ['ATT_DELETE_TITLE', 'F_CHANGE_REASON', 'ATT_DELETE_HINT', 'BTN_ATT_DELETE_SAVE'],
            PLAN_CHANGE: ['PLAN_CHANGE_TITLE', 'F_CHANGE_REASON', 'PLAN_CHANGE_HINT', 'BTN_REASSESS_SAVE'],
            PLAN_RETURN: ['PLAN_RETURN_TITLE', 'F_PLAN_RETURN_NOTE', 'PLAN_RETURN_HINT', 'BTN_PLAN_RETURN_SAVE']
        }[mode] || (re ? ['REASSESS_TITLE', 'F_CHANGE_REASON', 'REASSESS_HINT', 'BTN_REASSESS_SAVE']
                       : (mode === 'RETURN' ? ['RETURN_TITLE', 'F_RETURN_REASON', 'RETURN_HINT', 'BTN_RETURN_SAVE'] : ['CLOSE_NC_TITLE', 'F_CLOSE_NOTE', 'CLOSE_NC_HINT', 'BTN_CLOSE_SAVE']));
        $('#modalReasonLabel').text(L[texts[0]]);
        $('#reasonLabel').text(L[texts[1]]);
        $('#reasonHint').text(L[texts[2]]);
        $('#reasonBtn').text(L[texts[3]]);
        const $ctx = $('#reasonContext');
        if (mode === 'CONTRA') {
            const $ul = $('<ul class="mb-0 pl-3">');
            ($t.data.contradictions || []).forEach(function (x) { $ul.append($('<li>').text(x.text + (x.reason ? ' · ' + L['CONTRA_REQUIRED'] : ''))); });
            $ctx.prop('hidden', false).empty().append($ul);
        } else if (mode === 'CLOSE') {
            $ctx.prop('hidden', false).empty().append($('<div>').append($('<b>').text(L['F_DECISION'] + ': '), document.createTextNode(L['DEC_' + d.decision] || d.decision || '—')),
                $('<div>').text(d.decisionNote || ''));
        } else {
            $ctx.prop('hidden', true).empty();
        }
        $('#RS_REASON').val('');
        $('#modalReason').modal('show');
    },

    saveReason: function () {
        const $t = $.DLNFrame;
        const L = $t.data.lang;
        const mode = $t.data.reasonMode;
        const text = $.trim($('#RS_REASON').val());
        if (mode === 'CONTRA') {   // çelişkili cevaplar: gerekçe zorunlu olanlarda en az 10 karakter, yalnız uyarı olanlarda isteğe bağlı
            const must = ($t.data.contradictions || []).some(function (x) { return x.reason; });
            if (must && text.length < 10) { $t.warn(L['ERR_CONTRADICTION_REASON']); return; }
            if (text && text.length < 10) { $t.warn(L['ERR_CONTRADICTION_REASON']); return; }
            const payload = $.extend({}, $t.data.pendingChange, text ? { CONTRADICTION_REASON: text } : {});
            $('#modalReason').modal('hide');
            const toAssess = $t.data.contraTarget === 'ASSESS';
            $t.data.contraTarget = null;
            setTimeout(function () { toAssess ? $t.sendAssessment(payload) : $t.sendEvaluation(payload); }, 400);
            return;
        }
        if (mode === 'ATT_DELETE') {   // kabulden sonra ek silme: gerekçeli
            if (text.length < 10) { $t.warn(L['ERR_CHANGE_REASON']); return; }
            $t.request('deleteAttachment', { ATTACHMENT_ID: $t.data.pendingChange.id, REASON: text }, function (result) {
                $('#modalReason').modal('hide');
                $.fn.ntyi({ type: 'information', layout: 'topRight', text: result['resMsg'] });
                $t.reload();
            });
            return;
        }
        if (mode === 'PLAN_CHANGE') {   // plan başladıktan sonra faaliyet / kök neden değişikliği
            if (text.length < 10) { $t.warn(L['ERR_CHANGE_REASON']); return; }
            const pc = $t.data.pendingChange;
            $t.request(pc.cmd, $.extend({}, pc.data, { CHANGE_REASON: text }), function (result) {
                $('#modalReason').modal('hide');
                if (pc.modal) { $(pc.modal).modal('hide'); }
                $.fn.ntyi({ type: 'information', layout: 'topRight', text: result['resMsg'] });
                $t.reload();
            });
            return;
        }
        if (mode === 'PLAN_RETURN') {   // kalite: planı düzeltme isteğiyle sorumluya geri gönderir
            if (text.length < 10) { $t.warn(L['ERR_PLAN_RETURN_NOTE']); return; }
            $t.request('setPlanDecision', { NC_ID: $t.data.currentId, APPROVE: 'N', NOTE: text }, function (result) {
                $('#modalReason').modal('hide');
                $.fn.ntyi({ type: 'information', layout: 'topRight', text: result['resMsg'] });
                $t.reload();
            });
            return;
        }
        if (mode === 'REASSESS' || mode === 'REEVAL') {
            if (text.length < 10) { $t.warn(L['ERR_CHANGE_REASON']); return; }
            if (mode === 'REASSESS' && $t.data.chainEval) { $t.data.chainReason = text; }
            $t.request(mode === 'REASSESS' ? 'setAssessment' : 'setEvaluation', $.extend({}, $t.data.pendingChange, { CHANGE_REASON: text }), function (result) {
                $('#modalReason').modal('hide');
                $.fn.ntyi({ type: 'information', layout: 'topRight', text: result['resMsg'] });
                if (mode === 'REASSESS') { setTimeout(function () { $t.afterAssessment(); }, 400); } else { $t.reload(); }
            });
            return;
        }
        if (text.length < 10) { $t.warn(L[mode === 'RETURN' ? 'ERR_RETURN_REASON' : 'ERR_CLOSE_NOTE']); return; }
        const data = mode === 'RETURN' ? { NC_ID: $t.data.currentId, REASON: text } : { NC_ID: $t.data.currentId, NOTE: text };
        $t.request(mode === 'RETURN' ? 'setReturn' : 'setCloseNoCapa', data, function (result) {
            $('#modalReason').modal('hide');
            $.fn.ntyi({ type: 'information', layout: 'topRight', text: result['resMsg'] });
            $t.data.filter = 'ALL';
            $t.reload();
        });
    },

    // İade edilen kaydı bildiren düzeltip yeniden gönderir
    openResubmit: function () {
        const $t = $.DLNFrame;
        const d = $t.data.d;
        $('#rsReturnReason').text(d.rejectReason || '—');
        $('#RS_DESCRIPTION').val(d.description || '');
        $('#RS_CORRECTION').val(d.correction || '');
        $('#RS_NOTE').val('');
        $('#RS_FILES').val('');
        $('#modalResubmit').modal('show');
    },

    saveResubmit: function () {
        const $t = $.DLNFrame;
        const L = $t.data.lang;
        const data = { NC_ID: $t.data.currentId, DESCRIPTION: $.trim($('#RS_DESCRIPTION').val()), CORRECTION: $.trim($('#RS_CORRECTION').val()), NOTE: $.trim($('#RS_NOTE').val()) };
        if (!data.DESCRIPTION) { $t.warn(L['ERR_DESCRIPTION']); return; }
        if (data.NOTE.length < 10) { $t.warn(L['ERR_RESUBMIT_NOTE']); return; }
        const files = $('#RS_FILES')[0].files;
        const bad = $t.checkFiles(files, ($t.data.d.attachments || []).length);
        if (bad) { $t.warn(bad); return; }
        const fd = new FormData();
        Object.keys(data).forEach(function (k) { fd.append(k, data[k]); });
        Array.prototype.forEach.call(files, function (f) { fd.append('FILES[]', f, f.name); });
        $t.requestForm('setResubmit', fd, function (result) {
            $('#modalResubmit').modal('hide');
            $.fn.ntyi({ type: 'information', layout: 'topRight', text: result['resMsg'] });
            $t.data.filter = 'ALL';
            $t.reload();
        });
    },

    /* ---------------- Analiz ve plan ---------------- */

    saveAnalysis: function () {
        const $t = $.DLNFrame;
        const root = $.trim($('#detail .js-root').val());
        if (root && root.length < 10) { $t.warn($t.data.lang['ERR_ROOT_CAUSE_SHORT']); return; }
        const data = { NC_ID: $t.data.currentId, ROOT_CAUSE: root, CORRECTION: $.trim($('#detail .js-correction').val()) };
        if ($t.data.d.status === 'ACTION') {   // plan başladıktan sonra değişiklik gerekçelidir (değişmediyse işlem yok)
            if (data.ROOT_CAUSE === $.trim($t.data.d.rootCause || '') && data.CORRECTION === $.trim($t.data.d.correction || '')) { return; }
            $t.data.pendingChange = { cmd: 'setAnalysis', data: data };
            $t.openReason('PLAN_CHANGE');
            return;
        }
        $t.request('setAnalysis', data, function (result) {
            $.fn.ntyi({ type: 'information', layout: 'topRight', text: result['resMsg'] });
            $t.reload();
        });
    },

    openAction: function (actionId) {
        const $t = $.DLNFrame;
        const $d = $t.data;
        const L = $d.lang;
        const a = actionId ? $d.d.actions.filter(function (x) { return x.actionId === actionId; })[0] : null;
        $d.actionId = a ? a.actionId : null;
        $('#modalActionLabel').text(a ? L['ACTION_EDIT_TITLE'] : L['ACTION_ADD_TITLE']);
        $t.fillSelect($('#AC_TYPE'), ['CORRECTIVE', 'PREVENTIVE'].map(function (s) { return { id: s, text: L['TYPE_' + s] }; }), $('#modalAction'), a ? a.type : 'CORRECTIVE');
        $t.fillSelect($('#AC_RESPONSIBLE'), $d.o.users, $('#modalAction'), a ? a.responsibleId : null, true);
        $('#AC_DESCRIPTION').val(a ? a.description : '');
        $('#AC_RESOURCE').val(a ? (a.resourceNeed || '') : '');
        const due = new Date(); due.setDate(due.getDate() + 14);
        let dueIso = $t.isoDate(due);
        if ($d.d.dueDate && dueIso > $d.d.dueDate) { dueIso = $d.d.dueDate; }   // önerilen termin kaydın terminini aşmaz
        $('#AC_DUE').val(a ? a.dueDate : dueIso).attr('max', $d.d.dueDate || '');
        $('#acDueHint').text($d.d.dueDate ? $t.fmt(L['ACTION_DUE_HINT'], $t.fmtDate($d.d.dueDate)) : '');
        $('#modalAction').modal('show');
    },

    saveAction: function () {
        const $t = $.DLNFrame;
        const $d = $t.data;
        const data = { NC_ID: $d.currentId, ACTION_ID: $d.actionId || '', ACTION_TYPE: $('#AC_TYPE').val(), DESCRIPTION: $.trim($('#AC_DESCRIPTION').val()),
                       RESPONSIBLE_ID: $('#AC_RESPONSIBLE').val(), DUE_DATE: $('#AC_DUE').val(), RESOURCE_NEED: $.trim($('#AC_RESOURCE').val()) };
        if (!data.DESCRIPTION || !data.RESPONSIBLE_ID || !data.DUE_DATE) { $t.warn($d.lang['ERR_ACTION_INPUT']); return; }
        if ($d.d.dueDate && data.DUE_DATE > $d.d.dueDate) { $t.warn($d.lang['ERR_ACTION_DUE_AFTER_RECORD']); return; }
        if ($d.d.status === 'ACTION') {   // plan başladıktan sonra faaliyet ekleme / düzenleme gerekçelidir
            $d.pendingChange = { cmd: 'setAction', data: data, modal: '#modalAction' };
            $t.openReason('PLAN_CHANGE');
            return;
        }
        $t.request('setAction', data, function (result) {
            $('#modalAction').modal('hide');
            $.fn.ntyi({ type: 'information', layout: 'topRight', text: result['resMsg'] });
            $t.reload();
        });
    },

    deleteAction: function (id) {
        const $t = $.DLNFrame;
        const L = $t.data.lang;
        if ($t.data.d.status === 'ACTION') {   // plan başladıktan sonra kaldırma gerekçelidir (gerekçe penceresi onay yerine geçer)
            $t.data.pendingChange = { cmd: 'deleteAction', data: { ACTION_ID: id } };
            $t.openReason('PLAN_CHANGE');
            return;
        }
        $.fn.nty({
            type: 'information', text: L['CONFIRM_DELETE_ACTION'],
            buttons: [
                { text: L['BTN_YES_TEXT'], onClick: function ($noty) {
                    $noty.close();
                    $t.request('deleteAction', { ACTION_ID: id }, function (result) {
                        $.fn.ntyi({ type: 'information', layout: 'topRight', text: result['resMsg'] });
                        $t.reload();
                    });
                } },
                { text: L['BTN_NO_TEXT'] }
            ]
        });
    },

    startPlan: function () {
        const $t = $.DLNFrame;
        const L = $t.data.lang;
        const submit = $t.data.d.planNeedsApproval && !$t.data.o.quality;
        $.fn.nty({
            type: 'information', text: L[submit ? 'CONFIRM_SUBMIT_PLAN' : 'CONFIRM_START'],
            buttons: [
                { text: L['BTN_YES_TEXT'], onClick: function ($noty) {
                    $noty.close();
                    $t.request('setStart', { NC_ID: $t.data.currentId }, function (result) {
                        $.fn.ntyi({ type: 'information', layout: 'topRight', text: result['resMsg'] });
                        $t.reload();
                    });
                } },
                { text: L['BTN_NO_TEXT'] }
            ]
        });
    },

    // Kalite: onaya gönderilen planı onaylar (plan başlar); düzeltme isteği gerekçe penceresinden gider
    decidePlan: function (approve) {
        const $t = $.DLNFrame;
        const L = $t.data.lang;
        $.fn.nty({
            type: 'information', text: L['CONFIRM_APPROVE_PLAN'],
            buttons: [
                { text: L['BTN_YES_TEXT'], onClick: function ($noty) {
                    $noty.close();
                    $t.request('setPlanDecision', { NC_ID: $t.data.currentId, APPROVE: 'Y' }, function (result) {
                        $.fn.ntyi({ type: 'information', layout: 'topRight', text: result['resMsg'] });
                        $t.reload();
                    });
                } },
                { text: L['BTN_NO_TEXT'] }
            ]
        });
    },

    /* ---------------- Ayarlar (kalite) ---------------- */

    openSettings: function () {
        const $t = $.DLNFrame;
        const sel = $t.data.o.settings.planApprovalSeverities;
        $('#modalSettings .js-plan-sev').each(function () { $(this).prop('checked', sel.indexOf(this.value) >= 0); });
        $('#modalSettings').modal('show');
    },

    saveSettings: function () {
        const $t = $.DLNFrame;
        const sel = $('#modalSettings .js-plan-sev:checked').map(function () { return this.value; }).get();
        $t.request('setSettings', { PLAN_APPROVAL: sel.join(',') }, function (result) {
            $t.data.o.settings.planApprovalSeverities = sel;
            $('#modalSettings').modal('hide');
            $.fn.ntyi({ type: 'information', layout: 'topRight', text: result['resMsg'] });
            if ($t.data.currentId) { $t.reload(); }
        });
    },

    /* ---------------- Faaliyet tamamlama ve doğrulama ---------------- */

    openComplete: function (id) {
        const $t = $.DLNFrame;
        const $d = $t.data;
        const a = $d.d.actions.filter(function (x) { return x.actionId === id; })[0];
        $d.completeId = id;
        $('#completeAction').text(a ? a.description : '');
        $('#CP_NOTE').val('');
        $('#CP_FILES').val('');
        $('#CP_NOFILE').prop('checked', false);
        $('#modalComplete').modal('show');
    },

    saveComplete: function () {
        const $t = $.DLNFrame;
        const note = $.trim($('#CP_NOTE').val());
        if (note.length < 10) { $t.warn($t.data.lang['ERR_DONE_NOTE']); return; }
        const files = $('#CP_FILES')[0].files;
        const noFile = $('#CP_NOFILE').is(':checked');
        if (!files.length && !noFile) { $t.warn($t.data.lang['ERR_EVIDENCE_REQUIRED']); return; }
        if (files.length) {
            const bad = $t.checkFiles(files, ($t.data.d.attachments || []).length);
            if (bad) { $t.warn(bad); return; }
        }
        const L = $t.data.lang;
        if (!files.length && note.length < 20) { $t.warn(L['ERR_DONE_NOTE_NO_EVIDENCE']); return; }
        const send = function () { $t.sendComplete(note, files); };
        if (files.length) { send(); return; }
        const d = $t.data.d;
        const high = !!d.highRisk;
        $.fn.nty({ type: 'warning', text: L['CONFIRM_NO_EVIDENCE'] + (high ? ' ' + L['CONFIRM_NO_EVIDENCE_HIGH'] : ''), buttons: [
            { text: L['BTN_YES_TEXT'], onClick: function ($noty) { $noty.close(); send(); } },
            { text: L['BTN_NO_TEXT'] }
        ] });
    },

    sendComplete: function (note, files) {
        const $t = $.DLNFrame;
        const fd = new FormData();
        fd.append('ACTION_ID', $t.data.completeId);
        fd.append('NOTE', note);
        fd.append('NO_EVIDENCE', files.length ? 'N' : 'Y');
        Array.prototype.forEach.call(files, function (f) { fd.append('FILES[]', f, f.name); });
        $t.requestForm('setComplete', fd, function (result) {
            $('#modalComplete').modal('hide');
            $.fn.ntyi({ type: 'information', layout: 'topRight', text: result['resMsg'] });
            $t.reload();
        });
    },

    openVerify: function () {
        const $t = $.DLNFrame;
        $('#VF_NOTE').val('');
        $('#VF_RECUR button').removeClass('active');   // seçimler boş gelir: kalite bilinçli seçer
        $t.data.verifyMode = null;
        $('#verifyMode .btn').removeClass('active');
        $('#verifyHint').text('');
        // Doğrulama süresi dolmadan kapatmada gerekçe istenir
        const vd = $t.data.d.verifyDueDate;
        $t.data.verifyEarly = !!vd && vd > $t.isoDate(new Date());
        $('#VF_EARLY, #VF_NEWDUE').val('');
        $('#wrapNewDue').prop('hidden', true);
        $('#earlyHint').text($t.data.verifyEarly ? $t.fmt($t.data.lang['EARLY_HINT'], $t.fmtDate(vd)) : '');
        $('#wrapEarly').prop('hidden', !$t.data.verifyEarly);
        $('#modalVerify').modal('show');
    },

    setVerifyMode: function (mode) {
        const L = $.DLNFrame.data.lang;
        $.DLNFrame.data.verifyMode = mode;
        $('#wrapNewDue').prop('hidden', mode !== 'N');   // etkisiz: yeni tur için yeni termin zorunlu
        if (mode === 'N' && !$('#VF_NEWDUE').val()) {
            const due = new Date(); due.setDate(due.getDate() + 30);
            $('#VF_NEWDUE').val($.DLNFrame.isoDate(due));
            const old = $.DLNFrame.data.d.dueDate;
            $('#newDueHint').text(old ? $.DLNFrame.fmt(L['NEW_DUE_PREV'], $.DLNFrame.fmtDate(old)) : '');
        }
        $('#wrapEarly').prop('hidden', mode === 'N' || !$.DLNFrame.data.verifyEarly);   // süre dolmadan kapatma gerekçesi yalnızca "Etkili: kapat" için
        $('#verifyMode .btn').removeClass('active').filter('[data-mode="' + mode + '"]').addClass('active');
        $('#verifyHint').text(mode === 'Y' ? L['VERIFY_HINT_Y'] : L['VERIFY_HINT_N']);
    },

    saveVerify: function () {
        const $t = $.DLNFrame;
        const $d = $t.data;
        const note = $.trim($('#VF_NOTE').val());
        if (!$d.verifyMode) { $t.warn($d.lang['ERR_VERIFY_MODE']); return; }
        const recur = $('#VF_RECUR button.active').data('value') || '';
        if (!recur) { $t.warn($d.lang['ERR_RECURRED']); return; }
        if (note.length < 10) { $t.warn($d.lang['ERR_VERIFY_NOTE']); return; }
        if ($d.verifyMode === 'Y' && recur === 'Y') { $t.warn($d.lang['ERR_EFFECTIVE_RECURRED']); return; }
        const newDue = $('#VF_NEWDUE').val();
        if ($d.verifyMode === 'N' && (!newDue || newDue <= $t.isoDate(new Date()))) { $t.warn($d.lang['ERR_NEW_DUE']); return; }
        const early = $.trim($('#VF_EARLY').val());
        if ($d.verifyMode === 'Y' && $d.verifyEarly && early.length < 10) { $t.warn($d.lang['ERR_EARLY_REASON']); return; }
        $t.request('setVerify', { NC_ID: $d.currentId, EFFECTIVE: $d.verifyMode, RECURRED: recur, NOTE: note, EARLY_REASON: $d.verifyMode === 'Y' && $d.verifyEarly ? early : '', NEW_DUE_DATE: $d.verifyMode === 'N' ? newDue : '' }, function (result) {
            $('#modalVerify').modal('hide');
            $.fn.ntyi({ type: 'information', layout: 'topRight', text: result['resMsg'] });
            $t.reload();
        });
    },

    /* ---------------- Risk ve etki (FR18) ---------------- */

    // Seçenek düğmeleri: values [[değer, etiket, sınıf]], seçili değer
    seg: function (name, values, current) {
        const $s = $('<div class="nc-seg">').attr('data-name', name);
        values.forEach(function (v) {
            $s.append($('<button type="button">').addClass(v[2] || '').toggleClass('active', current === v[0]).attr('data-value', v[0]).text(v[1]));
        });
        return $s;
    },

    // Risk ve etki formu (yeni bildirimde ve kayıtta aynı): v = kayıt alanları, restart = yeniden başlatma alanı gösterilsin mi
    buildAssessment: function (v, restart) {
        const $t = $.DLNFrame;
        const L = $t.data.lang;
        const lv = function (k) { return [k, L['LV_' + k], k === 'HIGH' ? 'is-warn' : (k === 'LOW' ? 'is-ok' : '')]; };
        const yes = [['Y', L['YES'], 'is-warn'], ['N', L['NO'], 'is-ok']];
        const field = function (label, $el, cls) { return $('<div>').addClass(cls || '').append($('<label>').text(label), $el); };
        const $f = $('<div class="nc-assess">').attr('data-restart', restart ? '1' : '');
        if ($t.data.o && $t.data.o.quality) {
            $f.append(field(L['F_SEVERITY'], $t.seg('severity', [['MINOR', L['SEV_MINOR'], 'is-ok'], ['MAJOR', L['SEV_MAJOR'], ''], ['CRITICAL', L['SEV_CRITICAL'], 'is-warn']], v.riskHarm ? v.severity : null)));   // risk bölümü kaydedilmediyse kritiklik boş gelir
        }
        $f.append(
            field(L['F_RISK_HARM'], $t.seg('harm', [lv('HIGH'), lv('LOW')], v.riskHarm)),
            field(L['F_RISK_RECURRENCE'], $t.seg('recurrence', [lv('HIGH'), lv('LOW')], v.riskRecurrence)),
            field(L['F_PROCESSES'], $('<input type="text" class="form-control form-control-sm" data-name="processes" maxlength="500" autocomplete="off">').val(v.processes || ''), 'wide'),
            field(L['F_MEASURES'], $('<textarea class="form-control form-control-sm" data-name="measures" rows="2" maxlength="2000">').val(v.measures || ''), 'wide'),
            field(L['F_STOP'], $t.seg('stop', yes, v.stop)),
            field(L['F_STOP_REASON'], $('<textarea class="form-control form-control-sm" data-name="stopReason" rows="2" maxlength="1000">').val(v.stopReason || ''), 'wide js-stop'),
            field(L['F_STOPPED_AT'], $('<div>').append($('<input type="datetime-local" class="form-control form-control-sm" data-name="stoppedAt">').attr('max', $t.nowLocal()).val(v.stoppedAt || ''),
                $('<small class="nc-hint">').text(L['STOP_AT_HINT'])), 'js-stop'),
            field(L['F_RESTART_STATE'], $t.seg('restartMode', [['N', L['STOP_STILL'], 'is-warn'], ['Y', L['STOP_RESTARTED'], 'is-ok']], v.restartAt ? 'Y' : 'N').attr('data-keep', '1'), 'js-stop js-restartmode'),
            field(L['F_RESTART_AT'], $('<input type="datetime-local" class="form-control form-control-sm" data-name="restartAt">').attr('max', $t.nowLocal()).val(v.restartAt || ''), 'js-stop js-restart'),
            field(L['F_PATIENT'], $t.seg('patientInformed', [['Y', L['YES'], 'is-ok'], ['N', L['NO'], 'is-warn']], v.patientInformed)),
            field(L['F_INFORMER'], $t.informerSelect(v.patientInformer), 'js-informer'));
        $t.syncAssessment($f);
        return $f;
    },

    // Bağlı alanlar: gerekçe ve yeniden başlatma yalnızca "durduruldu"da, bilgilendiren yalnızca "bilgilendirildi"de görünür
    syncAssessment: function ($f) {
        if (!$f || !$f.length) { return; }
        const stop = $f.find('[data-name="stop"] button.active').data('value') === 'Y';
        const informed = $f.find('[data-name="patientInformed"] button.active').data('value') === 'Y';
        $f.find('.js-stop').prop('hidden', !stop);
        const hasRestart = !!$f.attr('data-restart');
        const restarted = $f.find('[data-name="restartMode"] button.active').data('value') === 'Y';
        $f.find('.js-restartmode').prop('hidden', !stop || !hasRestart);
        $f.find('.js-restart').prop('hidden', !stop || !hasRestart || !restarted);
        $f.find('.js-informer').prop('hidden', !informed);
    },

    // Yerel tarih-saat (datetime-local alanları için "şimdi": gelecek seçilemez)
    nowLocal: function () {
        const n = new Date();
        const p = function (x) { return (x < 10 ? '0' : '') + x; };
        return n.getFullYear() + '-' + p(n.getMonth() + 1) + '-' + p(n.getDate()) + 'T' + p(n.getHours()) + ':' + p(n.getMinutes());
    },

    // Dakikayı "2 gün 3 sa" / "5 sa 20 dk" biçimine çevirir
    fmtMinutes: function (m) {
        const $t = $.DLNFrame;
        const L = $t.data.lang;
        const days = Math.floor(m / 1440);
        const h = Math.floor((m % 1440) / 60);
        return days > 0 ? $t.fmt(L['DUR_DH'], days, h) : $t.fmt(L['DUR_HM'], h, m % 60);
    },

    // Hasta bilgilendiren: kullanıcı listesinden seçilir (eski serbest metin kayıtta varsa listeye eklenir)
    informerSelect: function (current) {
        const $t = $.DLNFrame;
        const names = ($t.data.o.users || []).map(function (u) { return u.name; });
        if (current && names.indexOf(current) < 0) { names.unshift(current); }
        const $s = $('<select class="form-control form-control-sm" data-name="patientInformer">').append($('<option value="">').text($t.data.lang['SELECT_PERSON']));
        names.forEach(function (n) { $s.append($('<option>').val(n).text(n)); });
        return $s.val(current || '');
    },

    // Formdan POST alanları
    readAssessment: function ($f) {
        const seg = function (n) { return $f.find('[data-name="' + n + '"] button.active').data('value') || ''; };
        const val = function (n) { return $.trim($f.find('[data-name="' + n + '"]').val() || ''); };
        const stop = seg('stop');
        const informed = seg('patientInformed');
        return {
            SEVERITY: seg('severity'), RISK_HARM: seg('harm'), RISK_RECURRENCE: seg('recurrence'),
            PROCESSES: val('processes'), MEASURES: val('measures'),
            STOP_ANALYSIS: stop, STOP_REASON: stop === 'Y' ? val('stopReason') : '', STOPPED_AT: stop === 'Y' ? val('stoppedAt') : '',
            RESTART_MODE: seg('restartMode'), RESTART_AT: stop === 'Y' && seg('restartMode') === 'Y' ? val('restartAt') : '',
            PATIENT_INFORMED: informed, PATIENT_INFORMER: informed === 'Y' ? val('patientInformer') : ''
        };
    },

    // Kayıttaki risk ve etki bölümü: yetkiliye düzenlenebilir, diğerlerine salt okunur özet
    renderAssessment: function (d) {
        const $t = $.DLNFrame;
        const L = $t.data.lang;
        if (d.can.assess) {
            const $f = $t.buildAssessment(d, true);
            if (d.can.evaluation) { return $t.block('fa-shield-alt', L['RISK_TITLE'], $f); }   // tek "Kaydet" düğmesi değerlendirme bölümünün altında
            return $t.block('fa-shield-alt', L['RISK_TITLE'], $f,
                $('<div class="mt-2">').append($('<button type="button" class="btn btn-sm btn-default js-save-assessment">').append($('<i class="fas fa-save">'), document.createTextNode(' ' + L['BTN_SAVE_ASSESSMENT']))));
        }
        const lvl = function (k) { return k ? L['LV_' + k] : L['NOT_STATED']; };
        const yn = function (k) { return k === 'Y' ? L['YES'] : (k === 'N' ? L['NO'] : L['NOT_STATED']); };
        const field = function (label, value) { return $('<div class="nc-field">').append($('<label>').text(label), $('<div>').text(value || '—')); };
        return $t.block('fa-shield-alt', L['RISK_TITLE'], $('<div class="nc-grid">').append(
            d.status !== 'REPORTED' ? field(L['F_SEVERITY'], L['SEV_' + d.severity]) : null,
            field(L['F_RISK_HARM'], lvl(d.riskHarm)), field(L['F_RISK_RECURRENCE'], lvl(d.riskRecurrence)),
            field(L['F_PROCESSES'], d.processes), field(L['F_MEASURES'], d.measures),
            field(L['F_STOP'], yn(d.stop)), d.stop === 'Y' ? field(L['F_STOP_REASON'], d.stopReason) : null,
            d.stop === 'Y' && d.stoppedText ? field(L['F_STOPPED_AT'], d.stoppedText) : null,
            d.stop === 'Y' ? field(L['F_RESTART_AT'], d.restartText || L['NOT_RESTARTED']) : null,
            d.stop === 'Y' && d.stopMinutes !== null && d.stopMinutes !== undefined ? field(L['F_STOP_DURATION'], $t.fmtMinutes(d.stopMinutes) + (d.restartText ? '' : ' · ' + L['STOP_ONGOING'])) : null,
            field(L['F_PATIENT'], yn(d.patientInformed)), d.patientInformed === 'Y' ? field(L['F_INFORMER'], d.patientInformer) : null));
    },

    saveAssessment: function () {
        const $t = $.DLNFrame;
        const L = $t.data.lang;
        const data = $.extend({ NC_ID: $t.data.currentId }, $t.readAssessment($('#detail .nc-assess')));
        if (!data.SEVERITY) { $t.warn(L['ERR_SEVERITY_REQUIRED']); return; }
        if (!data.RISK_HARM || !data.RISK_RECURRENCE) { $t.warn(L['ERR_RISK_REQUIRED']); return; }
        if (data.STOP_ANALYSIS === 'Y' && !data.STOP_REASON) { $t.warn(L['ERR_STOP_REASON_REQUIRED']); return; }
        if (data.PATIENT_INFORMED === 'Y' && !data.PATIENT_INFORMER) { $t.warn(L['ERR_INFORMER_REQUIRED']); return; }
        if (data.STOP_ANALYSIS === 'Y') {
            const now = $t.nowLocal();
            if (data.RESTART_MODE === 'Y' && !data.RESTART_AT) { $t.warn(L['ERR_RESTART_AT_REQUIRED']); return; }
            if (data.STOPPED_AT && data.STOPPED_AT > now) { $t.warn(L['ERR_STOPPED_FUTURE']); return; }
            if (data.RESTART_AT && data.RESTART_AT > now) { $t.warn(L['ERR_RESTART_FUTURE']); return; }
            if (data.RESTART_AT && data.STOPPED_AT && data.RESTART_AT < data.STOPPED_AT) { $t.warn(L['ERR_RESTART_BEFORE_STOP']); return; }
        }
        if ($t.data.d.status !== 'REPORTED') {   // kabulden sonra: değişiklik yoksa gerekçe / çelişki sorulmaz
            $t.request('setAssessment', $.extend({ DRY_RUN: 'Y' }, data), function (res) {
                if (res.resObject && res.resObject.changed) { $t.continueAssessment(data); return; }
                if (!$t.data.chainEval) { $.fn.ntyi({ type: 'information', layout: 'topRight', text: L['NO_CHANGE'] }); }
                $t.afterAssessment();
            });
            return;
        }
        $t.continueAssessment(data);
    },

    continueAssessment: function (data) {
        const $t = $.DLNFrame;
        const L = $t.data.lang;
        // Çelişki: hasta zararı ya da tekrar riski Yüksek iken kritiklik A (Düşük): gerekçe zorunlu
        if (data.SEVERITY === 'MINOR' && (data.RISK_HARM === 'HIGH' || data.RISK_RECURRENCE === 'HIGH') && !data.CONTRADICTION_REASON) {
            $t.data.pendingChange = data;
            $t.data.contraTarget = 'ASSESS';
            $t.data.contradictions = [{ text: L['CONTRA_SEVERITY_RISK'], reason: true }];
            $t.openReason('CONTRA');
            return;
        }
        $t.sendAssessment(data);
    },

    sendAssessment: function (data) {
        const $t = $.DLNFrame;
        if ($t.data.d.status !== 'REPORTED') { $t.data.pendingChange = data; $t.openReason('REASSESS'); return; }   // kabulden sonra gerekçeli yeniden değerlendirme
        $t.request('setAssessment', data, function (result) {
            $.fn.ntyi({ type: 'information', layout: 'topRight', text: result['resMsg'] });
            $t.afterAssessment();
        });
    },

    /* ---------------- Kalite değerlendirmesi (FR20) ---------------- */

    renderEvaluation: function (d) {
        const $t = $.DLNFrame;
        const L = $t.data.lang;
        const ynp = function (k) { return k ? L['YNP_' + k] : L['NOT_STATED']; };
        const imp = function (k) { return k ? (L['IMP_' + k] || L['YNP_' + k] || k) : L['NOT_STATED']; };
        if (!d.can.evaluation) {
            if (!d.impact && !d.decision && !d.correctionOk) {
                if (d.status === 'REJECTED') { return $(); }
                return $t.block('fa-user-md', L['EVAL_BLOCK_TITLE'], $('<div class="nc-text muted">').text(L['EVAL_PENDING']));
            }
            const field = function (label, value) { return $('<div class="nc-field">').append($('<label>').text(label), $('<div>').text(value || '—')); };
            const $g = $('<div class="nc-grid">').append(
                field(L['F_IMPACT'], imp(d.impact)), field(L['F_CORRECTION_OK'], d.correctionOk === 'Y' ? L['YES'] : (d.correctionOk === 'N' ? L['NO'] : L['NOT_STATED'])),
                field(L['F_REPEAT'], ynp(d.repeat)), field(L['F_SCOPE'], d.scope ? L['SCOPE_' + d.scope] : L['NOT_STATED']), field(L['F_DECISION'], d.decision ? L['DEC_' + d.decision] : L['NOT_STATED']));
            return $t.block('fa-user-md', L['EVAL_BLOCK_TITLE'], $g,
                d.repeatNote ? $('<div class="nc-text mt-2">').append($('<b>').text(L['F_REPEAT_NOTE'] + ': '), document.createTextNode(d.repeatNote)) : null,
                d.scopeNote ? $('<div class="nc-text mt-1">').append($('<b>').text(L['F_SCOPE_NOTE'] + ': '), document.createTextNode(d.scopeNote)) : null,
                d.impactNote ? $('<div class="nc-text mt-2">').append($('<b>').text(L['F_IMPACT_NOTE'] + ': '), document.createTextNode(d.impactNote)) : null,
                d.decisionNote ? $('<div class="nc-text mt-1">').append($('<b>').text(L['F_DECISION_NOTE'] + ': '), document.createTextNode(d.decisionNote)) : null,
                d.qualityNote ? $('<div class="nc-text mt-1">').append($('<b>').text(L['F_QUALITY_NOTE'] + ': '), document.createTextNode(d.qualityNote)) : null,
                d.evaluatedBy ? $('<div class="nc-hint mt-1">').text(d.evaluatedBy + ' · ' + d.evaluatedAt) : null);
        }
        const impOpts = [['NONE', L['IMP_NONE'], 'is-ok'], ['SAMPLE', L['IMP_SAMPLE'], ''], ['FIXED', L['IMP_FIXED'], 'is-warn'], ['ONGOING', L['IMP_ONGOING'], 'is-warn']];
        const field = function (label, $el, cls) { return $('<div>').addClass(cls || '').append($('<label>').text(label), $el); };
        const $f = $('<div class="nc-eval">').append(
            field(L['F_IMPACT'], $t.seg('impact', impOpts, d.impact), 'wide'),
            field(L['F_IMPACT_NOTE'], $('<textarea class="form-control form-control-sm" data-name="impactNote" rows="3" maxlength="2000">').val(d.impactNote || ''), 'wide'),
            field(L['F_CORRECTION_OK'], $t.seg('correctionOk', [['Y', L['YES'], 'is-ok'], ['N', L['NO'], 'is-warn']], d.correctionOk)),
            field(L['F_REPEAT_AUTO'], $t.renderSimilar(d), 'wide'),
            field(L['F_SCOPE'], $t.seg('scope', ['SINGLE', 'MULTI', 'UNIT', 'BRANCH', 'WIDE'].map(function (k) { return [k, L['SCOPE_' + k], '']; }), d.scope), 'wide'),
            field(L['F_SCOPE_NOTE'], $('<textarea class="form-control form-control-sm" data-name="scopeNote" rows="2" maxlength="1000">').val(d.scopeNote || ''), 'wide'),
            field(L['F_DECISION'], $t.seg('decision', [['ENOUGH', L['DEC_ENOUGH'], 'is-ok'], ['FOLLOWUP', L['DEC_FOLLOWUP'], ''], ['CAPA', L['DEC_CAPA'], 'is-warn']], d.decision), 'wide'),
            field(L['F_DECISION_NOTE'], $('<textarea class="form-control form-control-sm" data-name="decisionNote" rows="2" maxlength="1000">').val(d.decisionNote || ''), 'wide'),
            field(L['F_QUALITY_NOTE'], $('<textarea class="form-control form-control-sm" data-name="qualityNote" rows="2" maxlength="1000">').val(d.qualityNote || ''), 'wide'));
        return $t.block('fa-user-md', L['EVAL_BLOCK_TITLE'], $('<div class="nc-hint mb-2">').text(L['EVAL_HINT']), $f,
            $('<div class="mt-2">').append($('<button type="button" class="btn btn-sm btn-default js-save-all">').append($('<i class="fas fa-save">'), document.createTextNode(' ' + L['BTN_SAVE_ALL'])),
                d.evaluatedBy ? $('<span class="nc-hint ml-2">').text(d.evaluatedBy + ' · ' + d.evaluatedAt) : null));
    },

    // Aynı türde son 12 ayda açılmış kayıtlar: kalitenin "daha önce oldu mu?" kararına yardımcı bilgi
    renderSimilar: function (d) {
        const $t = $.DLNFrame;
        const L = $t.data.lang;
        const s = d.similar;
        const $b = $('<div class="wide nc-similar">');
        if (!s || !s.rows) { return $b.append($('<div class="nc-hint">').text(L['SIMILAR_NONE_TOPIC'])); }
        $b.append($('<div class="nc-hint">').text(s.total ? L['SIMILAR_TOTAL'].replace('{n}', s.total).replace('{m}', s.sameLocation) : L['SIMILAR_NONE']));
        s.rows.forEach(function (r) {
            $b.append($('<div class="nc-hint">').append($('<a href="#" class="js-open-nc">').attr('data-id', r.id).text(r.no), document.createTextNode(' · ' + r.date + (r.location ? ' · ' + r.location : '') + ' · ' + L['ST_' + r.status])));
        });
        return $b;
    },

    saveEvaluation: function () {
        const $t = $.DLNFrame;
        const L = $t.data.lang;
        const $f = $('#detail .nc-eval');
        const seg = function (n) { return $f.find('[data-name="' + n + '"] button.active').data('value') || ''; };
        const val = function (n) { return $.trim($f.find('[data-name="' + n + '"]').val() || ''); };
        const data = { NC_ID: $t.data.currentId, IMPACT: seg('impact'), IMPACT_NOTE: val('impactNote'), CORRECTION_OK: seg('correctionOk'),
            DECISION: seg('decision'), DECISION_NOTE: val('decisionNote'), QUALITY_NOTE: val('qualityNote'), SCOPE: seg('scope'), SCOPE_NOTE: val('scopeNote') };
        if (data.IMPACT && data.IMPACT !== 'NONE' && data.IMPACT_NOTE.length < 10) { $t.warn(L['ERR_IMPACT_NOTE_REQUIRED']); return; }
        if (data.DECISION && data.DECISION_NOTE.length < 10) { $t.warn(L['ERR_DECISION_NOTE_REQUIRED']); return; }
        if (!data.IMPACT || !data.CORRECTION_OK || !data.DECISION) { $t.warn(L['ERR_EVAL_INCOMPLETE']); return; }
        if (data.DECISION === 'ENOUGH' && data.CORRECTION_OK !== 'Y') { $t.warn(L['ERR_ENOUGH_NEEDS_VERIFIED']); return; }
        // Çelişkili cevap var mı? Varsa uyarı + gerekçe penceresi; yoksa doğrudan kaydet
        $t.request('getContradictions', data, function (res) {
            const list = res['resObject'] || [];
            if (list.length) { $t.data.pendingChange = data; $t.data.contraTarget = 'EVAL'; $t.data.contradictions = list; $t.openReason('CONTRA'); return; }
            $t.sendEvaluation(data);
        });
    },

    // Tek "Kaydet": önce risk ve etki, sonra (doldurulmuşsa) kalite değerlendirmesi
    saveAll: function () {
        const $t = $.DLNFrame;
        const $f = $('#detail .nc-eval');
        const filled = $f.find('button.active').length > 0 || $.trim($f.find('textarea').text() + $f.find('textarea').map(function () { return $(this).val(); }).get().join('')) !== '';
        $t.data.chainEval = filled;
        $t.data.chainReason = null;
        $t.saveAssessment();
    },

    afterAssessment: function () {
        const $t = $.DLNFrame;
        if ($t.data.chainEval) { $t.data.chainEval = false; $t.saveEvaluation(); return; }
        $t.reload();
    },

    // Değerlendirmeyi gönderir: kabulden sonraysa önce gerekçeli yeniden değerlendirme penceresi
    sendEvaluation: function (data) {
        const $t = $.DLNFrame;
        if ($t.data.d.status !== 'REPORTED' && $t.data.d.evaluatedBy && $t.data.chainReason) {   // tek Kaydet: risk için yazılan gerekçe değerlendirme için de geçerli
            data = $.extend({}, data, { CHANGE_REASON: $t.data.chainReason });
            $t.data.chainReason = null;
        } else if ($t.data.d.status !== 'REPORTED' && $t.data.d.evaluatedBy) { $t.data.pendingChange = data; $t.openReason('REEVAL'); return; }   // ilk değerlendirme gerekçesiz
        $t.request('setEvaluation', data, function (result) {
            $.fn.ntyi({ type: 'information', layout: 'topRight', text: result['resMsg'] });
            $t.reload();
        });
    },

    /* ---------------- İlgili prosedür / talimat ---------------- */

    renderRefs: function (d) {
        const $t = $.DLNFrame;
        const L = $t.data.lang;
        const $wrap = $('<div class="nc-block">').append($('<h6>').append($('<i class="fas fa-link">').css('color', '#98a2b3'), document.createTextNode(L['REFS_TITLE'])));
        if (!d.refs.length) {
            $wrap.append($('<div class="nc-text muted">').text(L['NO_REFS']));
        } else {
            const $ul = $('<ul class="nc-docs">');
            d.refs.forEach(function (x) {
                const $li = $('<li>').append($('<div class="grow">').append(
                    $('<b>').text((x.code ? x.code + ' · ' : '') + x.title),
                    $('<span class="nc-hint ml-1">').text(x.typeName + (x.revisionNo !== null ? ' · Rev ' + String(x.revisionNo).padStart(2, '0') : '')),
                    x.revisionChanged ? $('<span class="nc-hint ml-1">').attr('title', L['REF_REV_CHANGED_HINT']).text('→ Rev ' + String(x.currentRevisionNo).padStart(2, '0')) : null,
                    x.note ? $('<div class="sub">').text(x.note) : null),
                    $('<span class="nc-badge">').addClass('nc-ref-' + x.compliance).text(L['REF_' + x.compliance]));
                if (d.can.refs) {
                    $li.append($('<button type="button" class="btn btn-sm btn-outline-secondary js-edit-ref">').attr({ 'data-id': x.ncRefId, title: L['BTN_EDIT'] }).append($('<i class="fas fa-pen">')),
                        $('<button type="button" class="btn btn-sm btn-outline-danger js-del-ref">').attr({ 'data-id': x.ncRefId, title: L['BTN_DELETE'] }).append($('<i class="fas fa-trash-alt">')));
                }
                $ul.append($li);
            });
            $wrap.append($ul);
        }
        if (d.can.refs) {
            $wrap.append($('<div class="nc-bar">').append($('<button type="button" class="btn btn-sm btn-default js-add-ref">').append($('<i class="fas fa-plus">'), document.createTextNode(' ' + L['BTN_ADD_REF']))));
        }
        return $wrap;
    },

    // id = 0: yeni bağlantı; id > 0: o satırın uygulama durumunu düzenle
    openRef: function (id) {
        const $t = $.DLNFrame;
        const $d = $t.data;
        const L = $d.lang;
        const cur = id ? $d.d.refs.filter(function (x) { return x.ncRefId === id; })[0] : null;
        const open = function () {
            const linked = {};
            $d.d.refs.forEach(function (x) { linked[x.documentId] = true; });
            const items = $d.docs.filter(function (x) { return !linked[x.documentId] || (cur && cur.documentId === x.documentId); }).map(function (x) {
                const code = [x.docCode, x.variantName].filter(Boolean).join(' · ');
                return { id: x.documentId, text: (code ? code + ' · ' : '') + x.docTitle + ' (' + x.typeName + ')' };
            });
            $d.refId = id;
            $t.fillSelect($('#RF_DOCUMENT'), items, $('#modalRef'), cur ? cur.documentId : null, true);
            $('#RF_DOCUMENT').prop('disabled', !!cur);
            $t.fillSelect($('#RF_STATE'), ['PENDING', 'FOLLOWED', 'NOT_FOLLOWED', 'INADEQUATE'].map(function (s) { return { id: s, text: L['REF_' + s] }; }), $('#modalRef'), cur ? cur.compliance : 'PENDING');
            $('#RF_NOTE').val(cur ? (cur.note || '') : '');
            $('#modalRef').modal('show');
        };
        if ($d.docs) { open(); return; }
        $t.request('getDocuments', {}, function (result) { $d.docs = result['records'] || []; open(); });
    },

    saveRef: function () {
        const $t = $.DLNFrame;
        const $d = $t.data;
        const state = $('#RF_STATE').val();
        const note = $.trim($('#RF_NOTE').val());
        if (!$d.refId && !$('#RF_DOCUMENT').val()) { $t.warn($d.lang['ERR_REF_DOC_REQUIRED']); return; }
        if ((state === 'NOT_FOLLOWED' || state === 'INADEQUATE') && !note) { $t.warn($d.lang['ERR_REF_NOTE_REQUIRED']); return; }
        const done = function (result) {
            $('#modalRef').modal('hide');
            $.fn.ntyi({ type: 'information', layout: 'topRight', text: result['resMsg'] });
            $t.reload();
        };
        if ($d.refId) {
            $t.request('updateRef', { NC_REF_ID: $d.refId, COMPLIANCE: state, NOTE: note }, done);
        } else {
            $t.request('setRef', { NC_ID: $d.currentId, DOCUMENT_ID: $('#RF_DOCUMENT').val(), COMPLIANCE: state, NOTE: note }, done);
        }
    },

    deleteRef: function (id) {
        const $t = $.DLNFrame;
        const L = $t.data.lang;
        $.fn.nty({
            type: 'information', text: L['CONFIRM_DELETE_REF'],
            buttons: [
                { text: L['BTN_YES_TEXT'], onClick: function ($noty) {
                    $noty.close();
                    $t.request('deleteRef', { NC_REF_ID: id }, function (result) {
                        $.fn.ntyi({ type: 'information', layout: 'topRight', text: result['resMsg'] });
                        $t.reload();
                    });
                } },
                { text: L['BTN_NO_TEXT'] }
            ]
        });
    },

    /* ---------------- Revize edilecek / yeni hazırlanacak dokümanlar ---------------- */

    renderDocuments: function (d) {
        const $t = $.DLNFrame;
        const L = $t.data.lang;
        const $wrap = $('<div class="nc-block">').append($('<h6>').append($('<i class="fas fa-file-alt">').css('color', '#98a2b3'), document.createTextNode(L['DOCS_TITLE'])));
        if (!d.documents.length) {
            $wrap.append($('<div class="nc-text muted">').text(L['NO_DOCS']));
        } else {
            const $ul = $('<ul class="nc-docs">');
            d.documents.forEach(function (x) {
                const $li = $('<li>').append($('<div class="grow">').append(
                    $('<b>').text(x.isNew ? x.title : ((x.code ? x.code + ' · ' : '') + x.title)),
                    x.isNew ? $('<span class="nc-badge nc-new ml-1">').text(L['DOC_NEW_BADGE']) : (x.revisionNo !== null ? $('<span class="nc-hint ml-1">').text('Rev ' + String(x.revisionNo).padStart(2, '0')) : null),
                    x.changeNote ? $('<div class="sub">').text(x.changeNote) : null));
                if (d.can.documents) {
                    $li.append($('<button type="button" class="btn btn-sm btn-outline-danger js-del-doc">').attr({ 'data-id': x.ncDocumentId, title: L['BTN_DELETE'] }).append($('<i class="fas fa-trash-alt">')));
                }
                $ul.append($li);
            });
            $wrap.append($ul);
        }
        if (d.can.documents) {
            $wrap.append($('<div class="nc-bar">').append($('<button type="button" class="btn btn-sm btn-default js-add-doc">').append($('<i class="fas fa-plus">'), document.createTextNode(' ' + L['BTN_ADD_DOC']))));
        }
        return $wrap;
    },

    openDoc: function () {
        const $t = $.DLNFrame;
        const $d = $t.data;
        const open = function () {
            const linked = {};
            $d.d.documents.forEach(function (x) { if (x.documentId) { linked[x.documentId] = true; } });
            const items = $d.docs.filter(function (x) { return !linked[x.documentId]; }).map(function (x) {
                const code = [x.docCode, x.variantName].filter(Boolean).join(' · ');
                return { id: x.documentId, text: (code ? code + ' · ' : '') + x.docTitle };
            });
            $t.fillSelect($('#DC_DOCUMENT'), items, $('#modalDoc'), null, true);
            $('#DC_NAME, #DC_NOTE').val('');
            $('#modalDoc').modal('show');
        };
        if ($d.docs) { open(); return; }
        $t.request('getDocuments', {}, function (result) { $d.docs = result['records'] || []; open(); });
    },

    saveDoc: function () {
        const $t = $.DLNFrame;
        const $d = $t.data;
        const docId = $('#DC_DOCUMENT').val();
        const name = $.trim($('#DC_NAME').val());
        if (!docId && !name) { $t.warn($d.lang['ERR_DOC_REQUIRED']); return; }
        $t.request('setDocument', { NC_ID: $d.currentId, DOCUMENT_ID: docId || '', DOC_NAME: docId ? '' : name, CHANGE_NOTE: $.trim($('#DC_NOTE').val()) }, function (result) {
            $('#modalDoc').modal('hide');
            $.fn.ntyi({ type: 'information', layout: 'topRight', text: result['resMsg'] });
            $t.reload();
        });
    },

    deleteDoc: function (id) {
        const $t = $.DLNFrame;
        const L = $t.data.lang;
        $.fn.nty({
            type: 'information', text: L['CONFIRM_DELETE_DOC'],
            buttons: [
                { text: L['BTN_YES_TEXT'], onClick: function ($noty) {
                    $noty.close();
                    $t.request('deleteDocument', { NC_DOCUMENT_ID: id }, function (result) {
                        $.fn.ntyi({ type: 'information', layout: 'topRight', text: result['resMsg'] });
                        $t.reload();
                    });
                } },
                { text: L['BTN_NO_TEXT'] }
            ]
        });
    },

    /* ---------------- FR20 çıktısı (PDF) ---------------- */

    // PDF'i sunucudan base64 alıp indirir (Excel ile aynı yöntem)
    downloadPdf: function (query, data, $btn, done) {
        const $t = $.DLNFrame;
        const L = $t.data.lang;
        $btn.prop('disabled', true).find('i').attr('class', 'fas fa-circle-notch fa-spin');
        const icon = 'fas fa-file-pdf';
        $.ajax({
            url: proxyPath + modulePath + query, type: 'POST', dataType: 'json', data: data,
            success: function (result) {
                if (!result || result['resCode'] !== 0 || !result['resObject']) {
                    $.fn.ntyi({ type: 'error', layout: 'topRight', text: (result && result['resMsg']) || L['PDF_ERROR'] });
                    return;
                }
                const o = result['resObject'];
                const bytes = Uint8Array.from(atob(o.base64), function (c) { return c.charCodeAt(0); });
                const url = URL.createObjectURL(new Blob([bytes], { type: 'application/pdf' }));
                const a = document.createElement('a');
                a.href = url;
                a.download = o.fileName;
                document.body.appendChild(a);
                a.click();
                a.remove();
                setTimeout(function () { URL.revokeObjectURL(url); }, 10000);
                if (typeof done === 'function') { done(); }
            },
            error: function () { $.fn.ntyi({ type: 'error', layout: 'topRight', text: L['PDF_ERROR'] }); },
            complete: function () { $btn.prop('disabled', false).find('i').attr('class', icon); }
        });
    },

    /* ---------------- Excel ---------------- */

    excel: function () {
        const $t = $.DLNFrame;
        const $d = $t.data;
        const L = $d.lang;
        const $btn = $('#btnExcel');
        $btn.prop('disabled', true).find('i').attr('class', 'fas fa-circle-notch fa-spin');
        $.ajax({
            url: proxyPath + modulePath + 'getExcel', type: 'POST', dataType: 'json',
            data: $.extend({ STATUS: $d.filter === 'ALL' ? '' : $d.filter, MINE: $d.mine ? 'Y' : '', Q: $d.search }, $t.fltParams()),
            success: function (result) {
                if (!result || result['resCode'] !== 0 || !result['resObject']) {
                    $.fn.ntyi({ type: 'error', layout: 'topRight', text: (result && result['resMsg']) || L['EXCEL_ERROR'] });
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
            },
            error: function () { $.fn.ntyi({ type: 'error', layout: 'topRight', text: L['EXCEL_ERROR'] }); },
            complete: function () { $btn.prop('disabled', false).find('i').attr('class', 'fas fa-file-excel'); }
        });
    },

    /* ---------------- Ortak ---------------- */

    // Seçici: boş seçenek metinsiz, select2 (kullanıcı listeleri aramalı); selected verilirse seçili gelir
    fillSelect: function ($sel, items, $modal, selected, allowEmpty) {
        const $d = $.DLNFrame.data;
        if ($sel.data('select2')) { $sel.select2('destroy'); }
        $sel.empty();
        if (allowEmpty) { $sel.append(new Option('', '', true, selected === null || selected === undefined)); }
        items.forEach(function (x) { $sel.append(new Option(x.text !== undefined ? x.text : x.name, x.id, false, String(x.id) === String(selected))); });
        $sel.select2({ width: '100%', allowClear: !!allowEmpty, placeholder: '', minimumResultsForSearch: 0, dropdownParent: $modal });
    },

    // Dosya yükleyen istek (multipart): data bir FormData'dır
    requestForm: function (query, fd, onSuccess) {
        const $t = $.DLNFrame;
        $.ajax({
            url: proxyPath + modulePath + query, type: 'POST', dataType: 'json', data: fd, processData: false, contentType: false,
            beforeSend: function () { $('.frame-block').blk(); },
            success: function (result) {
                if (result != null && result['resCode'] === 0) { onSuccess(result); } else { $t.failed(result); }
            },
            error: function (xhr) { $t.showNetworkError(xhr); },
            complete: function () { $('.frame-block').ublk(); }
        });
    },

    request: function (query, data, onSuccess, quiet) {
        const $t = $.DLNFrame;
        $.ajax({
            url: proxyPath + modulePath + query,
            type: 'POST',
            dataType: 'json',
            data: data,
            beforeSend: function () { if (!quiet) { $('.frame-block').blk(); } },
            success: function (result) {
                if (result != null && result['resCode'] === 0) {
                    onSuccess(result);
                } else {
                    $t.failed(result);
                }
            },
            complete: function () { if (!quiet) { $('.frame-block').ublk(); } },
            error: function (xhr) { $t.showNetworkError(xhr); }
        });
    },

    // Sunucudan yanıt alınamadı (bağlantı koptu / 5xx): işlem kaydedilmiş olabilir; Tamam'da ekran yenilenip güncel hâli gösterilir
    showNetworkError: function (xhr) {
        const $t = $.DLNFrame;
        const L = ($t.data && $t.data.lang) || {};
        const code = xhr && xhr.status ? ' (HTTP ' + xhr.status + ')' : '';
        $.fn.ntyp({
            type: 'error', modal: true,
            text: $('<span>').text((L['ERR_NO_RESPONSE'] || 'Sunucudan yanıt alınamadı.') + code).html(),
            buttons: [{ addClass: 'btn btn-sm btn-danger', text: L['BTN_OK_TEXT'] || 'OK', onClick: function ($noty) { $noty.close(); if ($t.data && $t.data.currentId) { $t.reload(); } } }]
        });
    },

    // Başarısız yanıt: oturum süresi dolduysa (sTimeout) giriş sayfasına yönlendirir, değilse sunucu mesajını gösterir
    failed: function (result) {
        const $t = $.DLNFrame;
        const L = ($t.data && $t.data.lang) || {};
        if (result && result['s'] && result['s']['sTimeout'] === true && !result['resMsg']) {
            window.top.location.replace(new URL('../login.html', window.location.href).href);   // işlem yapılmaz, doğrudan çıkış
            return;
        }
        $t.showError(result ? result['resMsg'] : '');
    },

    showError: function (text) {
        const $d = $.DLNFrame.data;
        $.fn.ntyp({
            type: 'error',
            text: $('<span>').text(text || ($d.lang ? $d.lang['ERR_GENERIC'] : '')).html(),
            modal: true,
            buttons: [{ addClass: 'btn btn-sm btn-danger', text: $d.lang ? $d.lang['BTN_OK_TEXT'] : 'OK' }]
        });
    },

    warn: function (text) {
        $.fn.ntyi({ type: 'warning', layout: 'topRight', text: text });
    },

    isoDate: function (d) {
        return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
    },

    today: function () {
        return $.DLNFrame.isoDate(new Date());
    },

    // 2026-12-01 → 01.12.2026
    fmtDate: function (iso) {
        if (!iso) { return ''; }
        const p = String(iso).split('-');
        return p.length === 3 ? p[2] + '.' + p[1] + '.' + p[0] : iso;
    },

    // "%d" ve "%s" yer tutucularını sırayla doldurur
    fmt: function (pattern) {
        const args = Array.prototype.slice.call(arguments, 1);
        let i = 0;
        return String(pattern || '').replace(/%[ds]/g, function () { const v = args[i++]; return v === undefined || v === null ? '' : v; });
    }
};
