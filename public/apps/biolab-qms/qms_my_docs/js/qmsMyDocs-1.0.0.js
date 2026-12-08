/**
 * Biolab QMS — Dokümanlarım
 *
 * - Kullanıcının dağıtımındaki yürürlükteki dokümanlar dosya listesi olarak (qms_record düzeni), klasör başlıklarıyla.
 *   Okuma onayı gereken ve henüz onaylanmamış dokümanlar sarı rozetle en üstte ("Onay bekleyenler").
 * - Arama ve "yalnızca onay bekleyenler" süzgeci istemcide çalışır (liste bir kez gelir).
 * - Satıra ya da büyütece tıklamak belgeyi PDF penceresinde açar (api/qms-file.php?revision=…&kind=current).
 * - "Okudum, anladım": belge bu sayfada açılmadan düğme etkinleşmez (sunucu okuyucu için "görüntülendi" kaydı tutmaz;
 *   bkz. php docblock). Onay PDF penceresinin altından ya da satırdan verilir, geri alınamaz; onay zamanı satırda görünür.
 * - Kalite / denetçi rolünde satırda okuma özeti (onaylayan / dağıtımdaki kişi) ve kişi listesi (getAckStatus) açılır.
 * Sunucu tarafı: php/qmsMyDocs-1.0.0.php
 */
// Proxy klasörüne (public/lib/php/proxy) göre ekran PHP'sinin yolu. proxyPath lib.js'te site kökünden tanımlı.
const modulePath = 'app=../../../apps/biolab-qms/qms_my_docs/php/qmsMyDocs-1.0.0@';
// Belge dosyası (web kökü dışındaki depodan, yetki kontrolüyle)
const fileApi = '../../../api/qms-file.php';

$(document).ready(function () {
    $.DLNFrame.init();
    if(workInFrame){
        $.DLN.LangManager.loadLanguageResource(['general.json','qms_my_docs/qmsMyDocs-1.0.0.json']);
    }else {
        $.DLN.loginManager.checkLoginTimer($.DLN.loginManager, function () {
            $.DLN.LangManager.loadLanguageResource(['general.json','qms_my_docs/qmsMyDocs-1.0.0.json']);
        });
    }
});

$.DLNFrame = {
    data:{
        lang:null,
        docs:[],           // dağıtımımdaki yürürlükteki dokümanlar (getList; onay bekleyenler önce)
        canReport:false,   // kalite / denetçi: okuma durumu görülebilir
        opened:{},         // bu sayfada açılan revizyonlar: {revisionId: true} ("önce belgeyi aç")
        current:null,      // PDF penceresinde açık doküman
        ack:null,          // okuma durumu penceresindeki veri (getAckStatus)
        ackFilter:'ALL',
        searchTimer:null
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
            $.DLN.plugin.init();
            $t.loadList();
        });

        $('#btnRefresh').click($t.loadList);
        $('#searchField').on('keyup', function () {
            clearTimeout($d.searchTimer);
            $d.searchTimer = setTimeout($t.renderList, 200);
        });
        $('#onlyPending').on('change', $t.renderList);
        // Satıra ya da büyütece tıklamak belgeyi açar; onay ve okuma durumu düğmeleri kendi işini yapar
        $('#docRows').on('click', 'li[data-rev]', function (e) {
            const doc = $t.find($(this).data('rev'));
            const act = $(e.target).closest('[data-act]').data('act');
            if (!doc) { return; }
            if (act === 'ack') {
                $t.clickAck(doc);
                return;
            }
            if (act === 'status') {
                $t.openAckStatus(doc);
                return;
            }
            if (act === 'view' || $(e.target).closest('.qm-row-main').length) {
                $t.showPdf(doc);
            }
        });
        $('#modalShowPDF').on('hidden.bs.modal', function () {
            $('#PDFViewerFrame').attr('src', 'about:blank');
            $d.current = null;
            $t.renderList();
        });
        $('#btnAckModal').click(function () {
            if ($d.current) { $t.clickAck($d.current); }
        });
        $('#ackTabs').on('click', '.btn', function () {
            $('#ackTabs .btn').removeClass('active');
            $(this).addClass('active');
            $d.ackFilter = $(this).data('filter');
            $t.renderAckStatus();
        });
    },

    /* ---------------- Liste ---------------- */

    loadList: function () {
        const $t = $.DLNFrame;
        $t.request('getList', {}, function (result) {
            $t.data.docs = result['records'] || [];
            $t.data.canReport = !!(result['resObject'] && result['resObject']['canReport']);
            $t.renderList();
        });
    },

    isPending: function (doc) {
        return doc.ackRequired === 'Y' && !doc.ackedAt;
    },

    // Arama: kod, varyant, başlık, tip ve klasör adında (Türkçe küçük harfle)
    matches: function (doc, q) {
        if (!q) { return true; }
        return [doc.docCode, doc.variantName, doc.docTitle, doc.docTypeName, doc.categoryName]
            .join(' ').toLocaleLowerCase('tr').indexOf(q) >= 0;
    },

    renderList: function () {
        const $t = $.DLNFrame;
        const $d = $t.data;
        const L = $d.lang;
        if (!L) { return; }
        const q = $.trim($('#searchField').val()).toLocaleLowerCase('tr');
        const onlyPending = $('#onlyPending').prop('checked');
        const pendingAll = $d.docs.filter($t.isPending).length;
        $('#docCount').text($d.docs.length ? '(' + $d.docs.length + ')' : '');
        $('#pendingCount').prop('hidden', !pendingAll).text(L['PENDING_COUNT'].replace('%d', pendingAll));

        const docs = $d.docs.filter(function (doc) { return $t.matches(doc, q) && (!onlyPending || $t.isPending(doc)); });
        const $body = $('#docRows').empty();
        if (!docs.length) {
            $body.append($('<li class="list-group-item qm-empty">')
                .text(L[$d.docs.length ? (onlyPending && !q ? 'PENDING_EMPTY' : 'SEARCH_EMPTY') : 'LIST_EMPTY']));
            return;
        }
        const head = function (text, pending, count) {
            const $li = $('<li class="list-group-item qm-group">').toggleClass('is-pending', !!pending);
            if (!pending) {
                return $li.append($('<i class="far fa-folder mr-1">'), document.createTextNode(text));
            }
            // Onay bekleyenler: dikkat çeken başlık (simge, kalın yazı, sayı, açıklama)
            return $li.append(
                $('<span class="qm-group-icon">').append($('<i class="fas fa-bell">')),
                $('<span class="qm-group-text">').append($('<b>').text(text), $('<small>').text(L['PENDING_HINT'] || '')),
                $('<span class="qm-group-count">').text(count));
        };
        // Sunucu sırası: onay bekleyenler önce, kalanlar klasör sırasıyla
        const pending = docs.filter($t.isPending);
        if (pending.length) {
            $body.append(head(L['PENDING_TITLE'], true, pending.length));
            pending.forEach(function (doc) { $body.append($t.row(doc)); });
        }
        let group = null;
        docs.forEach(function (doc) {
            if ($t.isPending(doc)) { return; }
            if (doc.categoryName !== group) {
                group = doc.categoryName;
                $body.append(head(group, false));
            }
            $body.append($t.row(doc));
        });
    },

    // Satır: renk şeridi (onay bekliyor sarı, onaylandı yeşil, onay gerekmez gri) · PDF ikonu · kod/rev ve rozetler,
    // başlık, tip ve yürürlük · düğmeler (görüntüle, okuma durumu, Okudum anladım)
    row: function (doc) {
        const $t = $.DLNFrame;
        const $d = $t.data;
        const L = $d.lang;
        const pending = $t.isPending(doc);
        const opened = !!$d.opened[doc.revisionId];

        const badges = [];
        if (pending) {
            // Termin geçtiyse kırmızı "Gecikti", değilse sarı "Bekliyor" (ikisinde de termin tarihi)
            badges.push(doc.overdue === 'Y'
                ? $('<span class="qm-badge qm-badge-late">').text(L['BADGE_OVERDUE'].replace('%s', doc.ackDue))
                : $('<span class="qm-badge qm-badge-wait">').text(doc.ackDue ? L['BADGE_PENDING_DUE'].replace('%s', doc.ackDue) : L['BADGE_PENDING']));
        } else if (doc.ackedAt) {
            badges.push($('<span class="qm-badge qm-badge-ok">').text(L['BADGE_ACKED'].replace('%s', doc.ackedAt)));
        } else if (doc.signer === 'Y' && doc.ackType === 'Y') {
            badges.push($('<span class="qm-badge qm-badge-ok">').attr('title', L['SIGNER_INFO']).text(L['BADGE_SIGNER']));
        }
        if (doc.inDistribution === 'N') {
            badges.push($('<span class="qm-badge ml-1">').attr('title', L['NOT_DISTRIBUTED_INFO']).text(L['BADGE_NOT_DISTRIBUTED']));
        }
        if (doc.ackSummary) {
            badges.push($('<span class="qm-badge qm-badge-info ml-1">').attr('title', L['SUMMARY_INFO'])
                .text(L['BADGE_SUMMARY'].replace('%a', doc.ackSummary.acked).replace('%r', doc.ackSummary.required)));
        }
        const sub = [doc.docTypeName, doc.effectiveDate ? L['EFFECTIVE'] + ': ' + doc.effectiveDate : null].filter(Boolean).join(' · ');
        // Onay bekleyen revizyonda okuyan neyin değiştiğini görür
        const change = pending && doc.changeReason ? doc.changeReason : null;

        const $actions = $('<div class="qm-actions">').append($t.iconButton('view', 'fa-search', 'btn-outline-cyan', L['BTN_VIEW']));
        if ($d.canReport && doc.ackType === 'Y') {
            $actions.append($t.iconButton('status', 'fa-users', 'btn-outline-primary', L['BTN_ACK_STATUS']));
        }
        if (pending) {
            // Belge bu sayfada açılmadan onay verilemez
            // Açılmadıysa kilitli (gri, kilit simgesi); açıldıysa hazır (yeşil, dolu)
            $actions.append($('<button type="button" class="btn btn-sm btn-ack ml-1">').addClass(opened ? 'is-ready' : 'is-locked')
                .attr({ 'data-act': 'ack', title: opened ? L['BTN_ACK'] : L['ERR_OPEN_FIRST'] }).prop('disabled', !opened)
                .append($('<i class="fas">').addClass(opened ? 'fa-check' : 'fa-lock'), document.createTextNode(' ' + L['BTN_ACK'])));
        }
        const code = $t.code(doc);
        return $('<li class="list-group-item qm-row">').attr('data-rev', doc.revisionId).toggleClass('is-pending', pending)
            .toggleClass('is-current', !!$d.current && $d.current.revisionId === doc.revisionId).append(
            $('<div class="list-indicator">').addClass(pending ? (doc.overdue === 'Y' ? 'bg-danger' : 'bg-warning') : (doc.ackedAt ? 'bg-success' : 'bg-secondary')),
            $('<div class="widget-content d-flex">').append(
                $('<div class="widget-content-wrapper flex-fill d-flex flex-row">').append(
                    $('<div class="qm-icon qm-row-main">').append($('<i class="fas fa-file-pdf">')),
                    $('<div class="widget-content-left flex-fill qm-row-main">').append(
                        $('<div class="widget-heading">').append(
                            document.createTextNode((code ? code + ' · ' : '') + L['REVISION'] + ' ' + $t.pad(doc.revisionNo) + ' '), badges),
                        $('<div class="widget-title">').text(doc.docTitle).attr('title', doc.docTitle),
                        sub ? $('<div class="widget-subheading">').text(sub).attr('title', sub) : null,
                        change ? $('<div class="qm-change">').attr('title', change).append(
                            $('<span class="qm-chg-tag">').text(L['CHANGE_TAG'] || ''), document.createTextNode(change)) : null),
                    $actions)));
    },

    /* ---------------- Belge ve okuma onayı ---------------- */

    // PDF penceresi (qms_record showPdf kalıbı). Açılan revizyon "açıldı" sayılır; onay bekliyorsa altta onay düğmesi.
    showPdf: function (doc) {
        const $t = $.DLNFrame;
        const $d = $t.data;
        $d.current = doc;
        $d.opened[doc.revisionId] = true;
        $('#modalShowPDFLabel').text(($t.code(doc) ? $t.code(doc) + ' ' : '') + doc.docTitle + ' · ' + $d.lang['REVISION'] + ' ' + $t.pad(doc.revisionNo));
        $('#PDFViewerFrame').attr('src', fileApi + '?revision=' + doc.revisionId + '&kind=current');
        $t.renderAckBar();
        $('#modalShowPDF').modal('show');
        $t.renderList();
    },

    renderAckBar: function () {
        const $t = $.DLNFrame;
        const doc = $t.data.current;
        const L = $t.data.lang;
        const pending = !!doc && $t.isPending(doc);
        const acked = !!doc && doc.ackRequired === 'Y' && !!doc.ackedAt;
        $('#pdfAckBar').prop('hidden', !pending && !acked);
        const info = pending
            ? [L['ACK_BAR_INFO'], doc.ackDue ? L[doc.overdue === 'Y' ? 'BADGE_OVERDUE' : 'BADGE_PENDING_DUE'].replace('%s', doc.ackDue) : null,
               doc.changeReason ? L['CHANGE_REASON'].replace('%s', doc.changeReason) : null].filter(Boolean).join(' · ')
            : (acked ? L['BADGE_ACKED'].replace('%s', doc.ackedAt) : '');
        $('#pdfAckText').text(info);
        $('#btnAckModal').prop('hidden', !pending);
    },

    clickAck: function (doc) {
        const $t = $.DLNFrame;
        const L = $t.data.lang;
        if (!$t.isPending(doc)) { return; }
        if (!$t.data.opened[doc.revisionId]) {
            $t.warn(L['ERR_OPEN_FIRST']);
            return;
        }
        const name = ($t.code(doc) ? $t.code(doc) + ' ' : '') + doc.docTitle + ' (' + L['REVISION'] + ' ' + $t.pad(doc.revisionNo) + ')';
        $t.confirm(L['ACK_CONFIRM'].replace('%s', $('<span>').text(name).html()), function () {
            $t.request('setReadAck', { REVISION_ID: doc.revisionId }, function (result) {
                $.fn.ntyi({ type: 'success', layout: 'topRight', text: result['resMsg'] });
                doc.ackedAt = result['resObject']['ACKED_AT'];
                if ($t.data.current && $t.data.current.revisionId === doc.revisionId) { $t.renderAckBar(); }
                $t.loadList();   // sıra (onay bekleyenler üstte) ve okuma özeti yenilenir
            });
        });
    },

    /* ---------------- Okuma durumu (kalite / denetçi) ---------------- */

    openAckStatus: function (doc) {
        const $t = $.DLNFrame;
        $t.request('getAckStatus', { REVISION_ID: doc.revisionId }, function (result) {
            $t.data.ack = { info: result['resObject'], rows: result['records'] || [] };
            $t.data.ackFilter = 'ALL';
            $('#ackTabs .btn').removeClass('active').filter('[data-filter="ALL"]').addClass('active');
            $t.renderAckStatus();
            $('#modalAck').modal('show');
        });
    },

    renderAckStatus: function () {
        const $t = $.DLNFrame;
        const $d = $t.data;
        const L = $d.lang;
        const a = $d.ack;
        if (!a) { return; }
        const i = a.info;
        const code = $t.code(i);
        const missing = i.required - i.acked;
        $('#ackHead').empty().append(
            $('<div>').append($('<b>').text((code ? code + ' ' : '') + i.docTitle), document.createTextNode(' · ' + L['REVISION'] + ' ' + $t.pad(i.revisionNo))),
            $('<div class="meta">').text([i.effectiveDate ? L['EFFECTIVE'] + ': ' + i.effectiveDate : null,
                i.ackDue ? L['ACK_DUE'].replace('%s', i.ackDue) : null,
                L['ACK_SUMMARY'].replace('%a', i.acked).replace('%r', i.required).replace('%m', missing),
                i.overdue ? L['ACK_SUMMARY_LATE'].replace('%d', i.overdue) : null].filter(Boolean).join(' · ')),
            i.changeReason ? $('<div class="meta">').text(L['CHANGE_REASON'].replace('%s', i.changeReason)) : null);

        // İmzacı onay vermiş sayılır (imzadan önce inceledi); "Onaylamayanlar" süzgecinde çıkmaz
        const rows = a.rows.filter(function (r) { return $d.ackFilter === 'ALL' || (r.acked || r.signer ? 'YES' : 'NO') === $d.ackFilter; });
        const $body = $('#ackRows').empty();
        if (!rows.length) {
            $body.append($('<tr>').append($('<td colspan="4" class="text-muted">').text(L[a.rows.length ? 'ACK_FILTER_EMPTY' : 'ACK_NO_RECIPIENTS'])));
        }
        rows.forEach(function (r) {
            const $status = r.acked
                ? $('<span class="qm-badge qm-badge-ok">').text(L['STATUS_ACKED'])
                : r.signer
                    ? $('<span class="qm-badge qm-badge-ok">').attr('title', L['SIGNER_INFO']).text(L['STATUS_SIGNER'])
                    : r.overdue
                        ? $('<span class="qm-badge qm-badge-late">').text(L['STATUS_OVERDUE'])
                        : $('<span class="qm-badge qm-badge-wait">').text(L['STATUS_PENDING']);
            $body.append($('<tr>').append(
                $('<td>').text(r.name),
                $('<td>').text(r.units || '—'),
                $('<td>').append($status,
                    // Sonradan dağıtıma girenin kendi termini (genel terminden farklıysa)
                    r.ackDue && !r.acked && !r.signer ? $('<div class="text-muted small mt-1">').text(L['ACK_DUE'].replace('%s', r.ackDue)) : null,
                    r.canAck ? null : $('<div class="text-danger small mt-1">').text(L['NO_SCREEN'])),
                $('<td>').text(r.ackedAt || '—')));
        });

        // Onay vermiş ama bugün dağıtımda olmayanlar (görevi değişmiş ya da dağıtımdan çıkarılmış)
        const $out = $('#ackOutside').empty();
        if ((i.outside || []).length) {
            $out.append($('<h6>').text(L['ACK_OUTSIDE_TITLE']),
                $('<table class="qm-ack-table">').append($('<tbody>').append(i.outside.map(function (o) {
                    return $('<tr>').append($('<td>').text(o.name), $('<td>').text(o.units || '—'), $('<td>').text(o.ackedAt));
                }))));
        }
    },

    /* ---------------- Ortak ---------------- */

    find: function (revisionId) {
        const id = parseInt(revisionId, 10);
        return $.DLNFrame.data.docs.filter(function (doc) { return doc.revisionId === id; })[0] || null;
    },

    confirm: function (text, onYes) {
        const L = $.DLNFrame.data.lang;
        $.fn.nty({
            type: 'information',
            text: text,
            buttons: [
                { text: L['BTN_YES_TEXT'], onClick: function ($noty) { $noty.close(); onYes(); } },
                { text: L['BTN_NO_TEXT'] }
            ]
        });
    },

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

    warn: function (text) {
        $.fn.ntyi({ type: 'warning', layout: 'topRight', timeout: 6000, text: $('<span>').text(text).html() });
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

    // Liste satırı düğmesi
    iconButton: function (act, icon, style, title) {
        return $('<button type="button">').addClass('border-0 btn-transition btn btn-sm ' + style).attr({ 'data-act': act, title: title })
            .append($('<i class="fas">').addClass(icon));
    },

    code: function (f) {
        return (f.docCode || '') + (f.variantName ? ' · ' + f.variantName : '');
    },

    pad: function (n) {
        return n === null || n === undefined ? '—' : String(n).padStart(2, '0');
    }
};
