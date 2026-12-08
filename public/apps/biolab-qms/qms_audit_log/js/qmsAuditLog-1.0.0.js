/**
 * Biolab QMS — Denetim kaydı (salt okunur)
 *
 * - Üstte süzgeç paneli: tarih aralığı, kullanıcı, tablo / kayıt türü, işlem, kayıt no, serbest arama.
 *   Kullanıcı, tablo ve işlem listeleri kayıtlarda geçen değerlerden gelir (getFilters).
 * - Altta sunucu taraflı sayfalı liste (jqGrid), en yeni önce. Satıra tıklanınca ayrıntı penceresi açılır:
 *   kaydın alanları, hash'leri ve ayrıntısı (güncellemede alan alan eski / yeni değer; değişenler işaretli) + ham JSON.
 * - "İmza zincirini doğrula": imza zinciri (qms_signature) ve denetim kaydı zinciri baştan yeniden hesaplanır,
 *   sonuç (sağlam / ilk kırılan kayıt) listenin üstünde gösterilir. Doğrulama hiçbir kaydı değiştirmez.
 * - Excel: ekrandaki süzgeçlerle; sunucu dosyayı hazırlar (base64), tarayıcı adıyla indirir.
 * Bu ekranda kayıt ekleme, değiştirme ya da silme yoktur.
 * Sunucu tarafı: php/qmsAuditLog-1.0.0.php
 */
// Proxy klasörüne (public/lib/php/proxy) göre ekran PHP'sinin yolu. proxyPath lib.js'te site kökünden tanımlı.
const modulePath = 'app=../../../apps/biolab-qms/qms_audit_log/php/qmsAuditLog-1.0.0@';

$(document).ready(function () {
    $.DLNFrame.init();
    if(workInFrame){
        $.DLN.LangManager.loadLanguageResource(['general.json','qms_audit_log/qmsAuditLog-1.0.0.json']);
    }else {
        $.DLN.loginManager.checkLoginTimer($.DLN.loginManager, function () {
            $.DLN.LangManager.loadLanguageResource(['general.json','qms_audit_log/qmsAuditLog-1.0.0.json']);
        });
    }
});

$.DLNFrame = {
    data:{
        lang:null,
        filters:{}    // son "Süz"de gönderilen süzgeçler (Excel de bunlarla alınır)
    },
    opt:{
        filterForm:'#filterForm'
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
            $t.fillFilterSelects({ USER: [], TABLE: [], ACTION: [] });
            $t.initGridList();
            $t.loadFilters();
        });

        $($t.opt.filterForm).on('submit', function (e) { e.preventDefault(); $t.clickFilter(); });
        $('#btnClear').click($t.clickClear);
        $('#btnExcel').click($t.clickExcel);
        $('#btnVerify').click($t.clickVerify);
        $('#USER_ID, #ENTITY_NAME, #ACTION').on('change', $t.clickFilter);
        $('#ENTITY_ID').on('input', function () { this.value = this.value.replace(/\D+/g, ''); });
    },

    /* ---------- Süzgeçler ---------- */

    // Kullanıcı / tablo / işlem listeleri bir kez alınır
    loadFilters: function () {
        const $t = $.DLNFrame;
        $.ajaxq('frame', {
            url: proxyPath + modulePath + 'getFilters',
            type: 'POST',
            dataType: 'json',
            success: function (result) {
                if (result && result['resCode'] === 0) {
                    $t.fillFilterSelects(result['resObject']);
                } else {
                    $t.showError(result ? result['resMsg'] : '');
                }
            },
            error: function (xhr) { $t.showError(xhr); }
        });
    },

    fillFilterSelects: function (o) {
        const $t = $.DLNFrame;
        const L = $t.data.lang;
        $t.fillSelect($('#USER_ID'), (o.USER || []).map(function (u) {
            return { id: u.id, text: u.name + (u.username ? ' (' + u.username + ')' : '') };
        }), L['FILTER_ALL_USERS']);
        $t.fillSelect($('#ENTITY_NAME'), (o.TABLE || []).map(function (n) {
            return { id: n, text: $t.entityLabel(n) + (L['ENT_' + n] ? ' · ' + n : '') };
        }), L['FILTER_ALL_TABLES']);
        $t.fillSelect($('#ACTION'), (o.ACTION || []).map(function (a) {
            return { id: a, text: $t.actionLabel(a) + (L['ACT_' + a] ? ' · ' + a : '') };
        }), L['FILTER_ALL_ACTIONS']);
    },

    fillSelect: function ($sel, items, emptyText) {
        const keep = $sel.val() || '';
        if ($sel.data('select2')) { $sel.select2('destroy'); }
        // base düzeni: boş seçenek metinsiz, "Bütün …" placeholder olarak görünür, X ile temizlenir
        $sel.empty().append(new Option('', '', false, keep === ''));
        items.forEach(function (i) {
            $sel.append(new Option(i.text, String(i.id), false, String(i.id) === keep));
        });
        $sel.select2({ width: '100%', allowClear: true, placeholder: emptyText, minimumResultsForSearch: 0 });
    },

    // Formdaki süzgeçler (boşlar gönderilmez)
    readFilters: function () {
        const f = {};
        ['DATE_FROM', 'DATE_TO', 'USER_ID', 'ENTITY_NAME', 'ACTION', 'ENTITY_ID', 'Q'].forEach(function (k) {
            const v = $.trim($('#' + k).val() || '');
            f[k] = v;
        });
        return f;
    },

    clickFilter: function () {
        const $t = $.DLNFrame;
        $t.data.filters = $t.readFilters();
        $('#jqGrid').jqGrid('setGridParam', { page: 1, datatype: 'json', postData: $t.data.filters }).trigger('reloadGrid');
    },

    clickClear: function () {
        const $t = $.DLNFrame;
        $('#DATE_FROM, #DATE_TO, #ENTITY_ID, #Q').val('');
        $('#USER_ID, #ENTITY_NAME, #ACTION').val('').trigger('change.select2');
        $t.clickFilter();
    },

    /* ---------- Liste ---------- */

    initGridList: function () {
        const $t = $.DLNFrame;
        const $d = $t.data;
        const esc = function (s) { return $('<span>').text(s === null || s === undefined ? '' : String(s)).html(); };

        function userFormatter(cellvalue, options, rowObject) {
            return cellvalue ? esc(cellvalue) : '<span class="qm-muted">' + esc($d.lang['SYSTEM_USER']) + '</span>';
        }
        function entityFormatter(cellvalue) {
            return '<span title="' + esc(cellvalue) + '">' + esc($t.entityLabel(cellvalue)) + '</span>';
        }
        function actionFormatter(cellvalue) {
            return '<span class="qm-badge qm-act-' + esc(cellvalue) + '" title="' + esc(cellvalue) + '">' + esc($t.actionLabel(cellvalue)) + '</span>';
        }
        function summaryFormatter(cellvalue) {
            return '<span class="qm-summary">' + esc(cellvalue) + '</span>';
        }

        $('#jqGrid').jqg({
            url: proxyPath + modulePath + 'getList',
            sortname:'l.LOG_ID',
            sortorder:'desc',
            colModel: [
                { label: $d.lang['COL_LOG_ID'],      name: 'logId',      index: 'l.LOG_ID',  key: true, width: 60, align: 'right' },
                { label: $d.lang['COL_CREATED_AT'],  name: 'createdAt',  index: 'createdAt',  width: 120, sortable: false },
                { label: $d.lang['COL_USER'],        name: 'userName',   index: 'userName',   width: 140, sortable: false, formatter: userFormatter },
                { label: $d.lang['COL_ENTITY_NAME'], name: 'entityName', index: 'entityName', width: 110, sortable: false, formatter: entityFormatter },
                { label: $d.lang['COL_ENTITY_ID'],   name: 'entityId',   index: 'entityId',   width: 65,  sortable: false, align: 'right' },
                { label: $d.lang['COL_ACTION'],      name: 'action',     index: 'action',     width: 100, sortable: false, formatter: actionFormatter },
                { label: $d.lang['COL_DETAIL'],      name: 'summary',    index: 'summary',    width: 330, sortable: false, formatter: summaryFormatter },
                { label: $d.lang['COL_IP_ADDRESS'],  name: 'ipAddress',  index: 'ipAddress',  width: 90,  sortable: false },
            ],
            pager: '#jqGridPager',
            fluidHeight:false,
            height:'520',
            rowNum: 50,
            rowList: [25, 50, 100, 200],
            onSelectRow: function (rowid) {
                $(this).jqGrid('resetSelection');   // aynı satıra yeniden tıklanınca da açılsın
                $t.getDetail(rowid);
            }
        });
    },

    /* ---------- Ayrıntı ---------- */

    getDetail: function (logId) {
        const $t = $.DLNFrame;
        $.ajaxq('frame', {
            url: proxyPath + modulePath + 'getDetail',
            type: 'POST',
            dataType: 'json',
            data: { LOG_ID: logId },
            beforeSend: function () { $('.frame-block').blk(); },
            success: function (result) {
                if (result && result['resCode'] === 0) {
                    $t.showDetail(result['resObject']);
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

    showDetail: function (o) {
        const $t = $.DLNFrame;
        const L = $t.data.lang;
        $('#modalDetailLabel').text($t.fmt(L['DETAIL_TITLE'], o.logId));

        const $meta = $('#detailMeta').empty();
        const meta = function (label, $value) { $meta.append($('<tr>').append($('<th>').text(label), $('<td>').append($value))); };
        meta(L['COL_CREATED_AT'], document.createTextNode(o.createdAt));
        meta(L['COL_USER'], document.createTextNode(o.userName ? o.userName + ' (' + o.username + ')' : L['SYSTEM_USER']));
        meta(L['DETAIL_COMPANY'], document.createTextNode(o.companyName || '—'));
        meta(L['COL_ENTITY_NAME'], document.createTextNode($t.entityLabel(o.entityName) + ' · ' + o.entityName));
        meta(L['COL_ENTITY_ID'], document.createTextNode(o.entityId === null ? '—' : o.entityId));
        meta(L['COL_ACTION'], $('<span class="qm-badge">').addClass('qm-act-' + o.action).text($t.actionLabel(o.action) + ' · ' + o.action));
        meta(L['COL_IP_ADDRESS'], document.createTextNode(o.ipAddress || '—'));
        meta(L['DETAIL_PREV_HASH'], $('<span class="qm-hash">').text(o.prevHash || '—'));
        meta(L['DETAIL_RECORD_HASH'], $('<span class="qm-hash">').text(o.recordHash));

        const $body = $('#detailBody').empty();
        if (o.detailKind === 'change') {
            $body.append($('<h6>').text(L['DETAIL_CHANGES']));
            const $tb = $('<tbody>');
            o.changes.forEach(function (c) {
                $tb.append($('<tr>').toggleClass('qm-changed', c.changed).append(
                    $('<td class="qm-field">').text(c.field),
                    $t.valueCell(c.before).addClass('qm-before'),
                    $t.valueCell(c.after).addClass('qm-after')));
            });
            $body.append($('<table class="qm-detail">').append(
                $('<thead>').append($('<tr>').append($('<th>').text(L['DETAIL_FIELD']), $('<th>').text(L['DETAIL_BEFORE']), $('<th>').text(L['DETAIL_AFTER']))),
                $tb));
            if (o.fields && o.fields.length) {
                $body.append($('<h6 class="mt-3">').text(L['DETAIL_EXTRA']), $t.fieldTable(o.fields));
            }
        } else if (o.detailKind === 'fields') {
            $body.append($('<h6>').text(L['DETAIL_FIELDS']), $t.fieldTable(o.fields));
        } else if (o.detailKind === 'none') {
            $body.append($('<div class="qm-muted">').text(L['DETAIL_NONE']));
        }
        $('#detailRaw, #detailRawTitle').prop('hidden', !o.detailPretty);
        $('#detailRaw').text(o.detailPretty || '');
        $('#modalDetail').modal('show');
    },

    fieldTable: function (fields) {
        const $t = $.DLNFrame;
        const L = $t.data.lang;
        const $tb = $('<tbody>');
        fields.forEach(function (f) {
            $tb.append($('<tr>').append($('<td class="qm-field">').text(f.field), $t.valueCell(f.value)));
        });
        return $('<table class="qm-detail">').append(
            $('<thead>').append($('<tr>').append($('<th>').text(L['DETAIL_FIELD']), $('<th>').text(L['DETAIL_VALUE']))), $tb);
    },

    // Boş değer "(boş)" olarak soluk yazılır; dizi / nesne sunucudan girintili JSON gelir (pre-wrap)
    valueCell: function (value) {
        return value === null || value === undefined
            ? $('<td>').append($('<span class="qm-muted">').text($.DLNFrame.data.lang['DETAIL_EMPTY_VALUE']))
            : $('<td>').text(value);
    },

    /* ---------- Zincir doğrulama ---------- */

    clickVerify: function () {
        const $t = $.DLNFrame;
        const L = $t.data.lang;
        const $btn = $('#btnVerify');
        $('#verifyCard').prop('hidden', false);
        $('#verifyBody').empty().append($('<div class="alert alert-secondary">').append(
            $('<i class="fas fa-circle-notch fa-spin"></i>'), document.createTextNode(' ' + L['VERIFY_RUNNING'])));
        $.ajaxq('frame', {
            url: proxyPath + modulePath + 'verifyChain',
            type: 'POST',
            dataType: 'json',
            beforeSend: function () { $btn.prop('disabled', true).find('i').attr('class', 'fas fa-circle-notch fa-spin'); },
            success: function (result) {
                if (result && result['resCode'] === 0) {
                    $t.showVerify(result['resObject']);
                } else {
                    $('#verifyCard').prop('hidden', true);
                    $t.showError(result ? result['resMsg'] : '');
                }
            },
            error: function (xhr) {
                $('#verifyCard').prop('hidden', true);
                $t.showError(xhr);
            },
            complete: function () { $btn.prop('disabled', false).find('i').attr('class', 'fas fa-link'); }
        });
    },

    showVerify: function (o) {
        const $t = $.DLNFrame;
        const L = $t.data.lang;
        const line = function (title, r, extra) {
            let cls, text;
            if (r.total === 0) {
                cls = 'alert-secondary';
                text = L['VERIFY_EMPTY'];
            } else if (r.brokenAt === null) {
                cls = 'alert-success';
                text = $t.fmt(L['VERIFY_OK'], r.checked, r.total);
            } else {
                cls = 'alert-danger';
                text = $t.fmt(L['VERIFY_BROKEN'], r.checked, r.brokenAt, r.brokenTime || '') + (extra ? ' ' + extra : '');
            }
            return $('<div class="alert">').addClass(cls).append(
                $('<i class="fas">').addClass(r.brokenAt === null ? 'fa-check-circle' : 'fa-exclamation-triangle'),
                ' ', $('<strong>').text(title + ': '), document.createTextNode(text));
        };
        const s = o.signature;
        let sigExtra = '';
        if (s.brokenAt !== null) {
            sigExtra = '— ' + (L['VERIFY_REASON_' + s.brokenReason] || s.brokenReason) + '. ' + $t.fmt(L['VERIFY_REVISION'], s.brokenRevisionId);
        }
        $('#verifyBody').empty().append(
            line(L['VERIFY_SIGNATURE'], s, sigExtra),
            line(L['VERIFY_AUDIT'], o.audit, ''),
            $('<div class="qm-info">').text($t.fmt(L['VERIFY_AT'], o.verifiedAt)));
    },

    /* ---------- Excel ---------- */

    // Ekrandaki süzgeçlerle (liste de aynı süzgeçle yenilenir); sunucu xlsx'i base64 döndürür, tarayıcı adıyla indirir
    clickExcel: function () {
        const $t = $.DLNFrame;
        $t.clickFilter();
        const L = $t.data.lang;
        const $btn = $('#btnExcel');
        $.ajaxq('frame', {
            url: proxyPath + modulePath + 'getExcel',
            type: 'POST',
            dataType: 'json',
            data: $t.data.filters,
            beforeSend: function () { $btn.prop('disabled', true).find('i').attr('class', 'fas fa-circle-notch fa-spin'); },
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
                const limited = o.total > o.count;
                $.fn.ntyi({ type: limited ? 'warning' : 'information', layout: 'topRight',
                    text: limited ? result['resMsg'] : $t.fmt(L['EXCEL_OK'], o.count) });
            },
            error: function () { $.fn.ntyi({ type: 'error', layout: 'topRight', text: L['EXCEL_ERROR'] }); },
            complete: function () { $btn.prop('disabled', false).find('i').attr('class', 'fas fa-file-excel'); }
        });
    },

    /* ---------- Yardımcılar ---------- */

    // Tablo ve işlem adlarının dil dosyasındaki karşılığı (yoksa adın kendisi)
    entityLabel: function (name) {
        return $.DLNFrame.data.lang['ENT_' + name] || name || '';
    },

    actionLabel: function (action) {
        return $.DLNFrame.data.lang['ACT_' + action] || action || '';
    },

    // "%d kaydın %d'i" → sırayla değiştirir (%s ve %d)
    fmt: function (text) {
        const args = Array.prototype.slice.call(arguments, 1);
        let i = 0;
        return String(text || '').replace(/%[sd]/g, function () { const v = args[i++]; return v === undefined || v === null ? '' : String(v); });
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
    }
};
