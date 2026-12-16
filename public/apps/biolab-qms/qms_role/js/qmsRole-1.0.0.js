/**
 * Biolab QMS — Yetki yönetimi (yalnızca QMS_SYSTEM)
 *
 * İki sekme: "Kullanıcıya göre" (kullanıcı seç → ekranlarını işaretle; rolden gelenler 'rolden' etiketli, fark ek/çıkarım olarak saklanır)
 * ve "Role göre" (rol bilgisi ve rolün ekranları).
 * Role sekmesi: solda roller; seçilince sağda rol bilgisi (ad, etkin) ve rolün görebildiği ekranlar menü gruplarıyla onay kutusu olarak gelir.
 * Kurallar ve korumalar sunucudadır (core/Qms/Auth/QmsRoleAdmin.php): bu ekran yalnızca sunucunun söylediğini gösterir.
 */
// Proxy klasörüne (public/lib/php/proxy) göre ekran PHP'sinin yolu. proxyPath lib.js'te site kökünden tanımlı.
const modulePath = 'app=../../../apps/biolab-qms/qms_role/php/qmsRole-1.0.0@';

$(document).ready(function () {
    $.DLNFrame.init();
    if(workInFrame){
        $.DLN.LangManager.loadLanguageResource(['general.json','qms_role/qmsRole-1.0.0.json']);
    }else {
        $.DLN.loginManager.checkLoginTimer($.DLN.loginManager, function () {
            $.DLN.LangManager.loadLanguageResource(['general.json','qms_role/qmsRole-1.0.0.json']);
        });
    }
});

$.DLNFrame = {
    data:{
        lang:null,
        roles:[],
        forms:[],
        selId:null,
        users:[], uSel:null, uScr:null, uchecked:{},
        checked:{}      // seçili rol için işaretli ekran kimlikleri (kaydedilmemiş değişiklik dahil)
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
            $t.load();
        });

        $('#btnRefresh').click(function () { $t.load(); });
        $('#rlTabs').on('click', 'a', function (e) { e.preventDefault(); $t.tab($(this).data('pane')); });
        $('#U_SEARCH').on('input', function () { $t.renderUsers(); });
        $('#userList').on('click', '.rl-item', function () { $t.selectUser($(this).data('id')); });
        $('#uforms')
            .on('change', 'input[type=checkbox]', function () {
                const id = $(this).data('id');
                if (this.checked) { $d.uchecked[id] = true; } else { delete $d.uchecked[id]; }
                $t.renderUserState();
            })
            .on('click', '.js-grp-all', function () { $t.toggleUserGroup($(this).data('grp'), true); })
            .on('click', '.js-grp-none', function () { $t.toggleUserGroup($(this).data('grp'), false); });
        $('#btnSaveUser').click(function () { $t.saveUser(false); });
        $('#btnResetUser').click(function () { $t.saveUser(true); });
        $('#btnNewRole').click(function () { $t.openNew(); });
        $('#btnNewSave').click(function () { $t.saveNew(); });
        $('#btnSaveRole').click(function () { $t.saveRole(); });
        $('#btnSaveForms').click(function () { $t.saveForms(); });
        $('#N_CODE').on('input', function () { this.value = this.value.toUpperCase().replace(/[^A-Z0-9_]/g, ''); });
        $('#roleList').on('click', '.rl-item', function () { $t.select($(this).data('id')); });
        $('#forms')
            .on('change', 'input[type=checkbox]', function () {
                const id = $(this).data('id');
                if (this.checked) { $d.checked[id] = true; } else { delete $d.checked[id]; }
                $t.renderFormState();
            })
            .on('click', '.js-grp-all', function () { $t.toggleGroup($(this).data('grp'), true); })
            .on('click', '.js-grp-none', function () { $t.toggleGroup($(this).data('grp'), false); });
    },

    /* ---------------- Yükleme ---------------- */

    load: function (done) {
        const $t = $.DLNFrame;
        $t.request('getOverview', {}, function (result) {
            const o = result['resObject'];
            $t.data.roles = o.roles;
            $t.data.forms = o.forms;
            $t.loadUsers();
            if ($t.data.selId && !$t.role($t.data.selId)) { $t.data.selId = null; }
            $t.renderList();
            $t.data.selId ? $t.renderDetail() : $t.showEmpty();
            if (typeof done === 'function') { done(); }
        });
    },

    /* ---------------- Sekmeler ---------------- */

    tab: function (pane) {
        $('#rlTabs a').removeClass('active').filter('[data-pane=' + pane + ']').addClass('active');
        $('#paneUser').prop('hidden', pane !== 'User');
        $('#paneRole').prop('hidden', pane !== 'Role');
        $('#btnNewRole').prop('hidden', pane !== 'Role');
    },

    /* ---------------- Kullanıcıya göre ---------------- */

    loadUsers: function () {
        const $t = $.DLNFrame;
        $t.request('getUsers', {}, function (result) {
            $t.data.users = result['resObject'];
            if ($t.data.uSel && !$t.user($t.data.uSel)) { $t.data.uSel = null; }
            $t.renderUsers();
            if ($t.data.uSel) { $t.loadUserScreens(); }
        }, true);
    },

    user: function (id) {
        return $.DLNFrame.data.users.filter(function (u) { return u.id === id; })[0] || null;
    },

    renderUsers: function () {
        const $t = $.DLNFrame;
        const $d = $t.data;
        const L = $d.lang;
        const q = $.trim($('#U_SEARCH').val()).toLocaleLowerCase('tr');
        const $box = $('#userList').empty();
        $d.users.filter(function (u) { return !q || (u.fullName + ' ' + u.username).toLocaleLowerCase('tr').indexOf(q) >= 0; }).forEach(function (u) {
            const $meta = $('<div class="meta">').append($('<span>').text(u.roles.length ? u.roles.join(', ') : L['NO_ROLE']));
            if (u.overrides) { $meta.append($('<span class="ov">').append($('<i class="fas fa-sliders-h mr-1">'), document.createTextNode(u.overrides + ' ' + L['CUSTOM']))); }
            $box.append($('<div class="rl-item">').attr('data-id', u.id).toggleClass('is-current', u.id === $d.uSel).toggleClass('is-off', !u.active).append(
                $('<div class="nm">').text(u.fullName), $('<div class="cd">').text(u.username), $meta));
        });
        if (!$box.children().length) { $box.append($('<div class="rl-empty">').text(L['NO_USER'])); }
    },

    selectUser: function (id) {
        const $t = $.DLNFrame;
        if ($t.data.uSel === id) { return; }
        if ($t.userDirty() && !window.confirm($t.data.lang['CONFIRM_DISCARD'])) { return; }
        $t.data.uSel = id;
        $t.renderUsers();
        $t.loadUserScreens();
        const el = document.getElementById('userCol');
        if (el && el.getBoundingClientRect().top > window.innerHeight * 0.6) { el.scrollIntoView({ behavior: 'smooth', block: 'start' }); }
    },

    loadUserScreens: function () {
        const $t = $.DLNFrame;
        $t.request('getUserScreens', { USER_ID: $t.data.uSel }, function (result) {
            $t.data.uScr = result['resObject'];
            $t.renderUserDetail();
        });
    },

    renderUserDetail: function () {
        const $t = $.DLNFrame;
        const $d = $t.data;
        const L = $d.lang;
        const u = $t.user($d.uSel);
        const scr = $d.uScr;
        $('#uEmpty').prop('hidden', true);
        $('#uDetail').prop('hidden', false);
        $('#uTitle').text(u.fullName + ' (' + u.username + ')');
        const $roles = $('#uRoles').empty();
        if (!scr.roles.length) { $roles.append($('<div class="rl-hint">').text(L['NO_ROLE'])); }
        scr.roles.forEach(function (c) {
            const r = $d.roles.filter(function (x) { return x.code === c; })[0];
            $roles.append($('<span class="m">').append(document.createTextNode(r ? $t.roleName(r) : c), $('<small>').text(c)));
        });

        $d.uchecked = {};
        scr.effective.forEach(function (id) { $d.uchecked[id] = true; });

        const groups = [];
        const byGroup = {};
        $d.forms.forEach(function (f) {
            const g = (($t.en() && f.groupEn) ? f.groupEn : f.group) || L['GROUP_ROOT'];
            if (!byGroup[g]) { byGroup[g] = []; groups.push(g); }
            byGroup[g].push(f);
        });
        const $forms = $('#uforms').empty();
        groups.forEach(function (g, i) {
            const $body = $('<div class="gb">');
            byGroup[g].forEach(function (f) {
                const id = 'UFRM_' + f.id;
                $body.append($('<div class="custom-control custom-checkbox">').append(
                    $('<input type="checkbox" class="custom-control-input">').attr({ id: id }).data('id', f.id).prop('checked', !!$d.uchecked[f.id]),
                    $('<label class="custom-control-label">').attr('for', id).append(document.createTextNode(($t.en() && f.nameEn) ? f.nameEn : f.name), $('<span class="tg">'))));
            });
            $forms.append($('<div class="rl-grp">').attr('data-grp', i).append(
                $('<div class="gh">').append($('<span>').text(g), $('<span>').append(
                    $('<a class="js-grp-all">').data('grp', i).text(L['SELECT_ALL']), document.createTextNode(' · '), $('<a class="js-grp-none">').data('grp', i).text(L['SELECT_NONE']))),
                $body));
        });
        $t.renderUserState();
    },

    toggleUserGroup: function (grp, on) {
        const $d = $.DLNFrame.data;
        $('#uforms .rl-grp[data-grp=' + grp + '] input[type=checkbox]').each(function () {
            this.checked = on;
            const id = $(this).data('id');
            if (on) { $d.uchecked[id] = true; } else { delete $d.uchecked[id]; }
        });
        $.DLNFrame.renderUserState();
    },

    userDirty: function () {
        const $d = $.DLNFrame.data;
        if (!$d.uScr || !$d.uSel) { return false; }
        const now = Object.keys($d.uchecked).map(Number).sort(function (a, b) { return a - b; }).join(',');
        const was = $d.uScr.effective.slice().sort(function (a, b) { return a - b; }).join(',');
        return now !== was;
    },

    // Her ekranın yanına rolden mi geldiği, ek mi, çıkarım mı etiketi (işaret durumuna göre anlık)
    renderUserState: function () {
        const $t = $.DLNFrame;
        const $d = $t.data;
        const L = $d.lang;
        const fromRole = {};
        $d.uScr.fromRoles.forEach(function (id) { fromRole[id] = true; });
        $('#uforms input[type=checkbox]').each(function () {
            const id = $(this).data('id');
            const on = !!$d.uchecked[id];
            const $tg = $(this).siblings('label').find('.tg').empty();
            if (on && fromRole[id]) { $tg.append($('<span class="rl-tag role">').text(L['TAG_ROLE'])); }
            else if (on) { $tg.append($('<span class="rl-tag add">').text(L['TAG_ADD'])); }
            else if (fromRole[id]) { $tg.append($('<span class="rl-tag del">').text(L['TAG_DENY'])); }
        });
        $('#uCount').text(Object.keys($d.uchecked).length + ' / ' + $d.forms.length + ' ' + L['SCREENS']);
        $('#uDirty').prop('hidden', !$t.userDirty());
    },

    saveUser: function (reset) {
        const $t = $.DLNFrame;
        const L = $t.data.lang;
        if (reset && !window.confirm(L['CONFIRM_RESET'])) { return; }
        if (!reset && !$t.userDirty()) { $t.warn(L['NO_CHANGE']); return; }
        $t.request('setUserForms', { USER_ID: $t.data.uSel, RESET: reset ? 'Y' : 'N', FORMS: Object.keys($t.data.uchecked).map(Number) }, function (result) {
            const o = result['resObject'];
            $t.ok(result['resMsg'] + ' (+' + o.added.length + ' / −' + o.removed.length + ')');
            $t.data.uScr = o.screens;
            $t.renderUserDetail();
            $t.loadUsers();
        });
    },

    role: function (id) {
        return $.DLNFrame.data.roles.filter(function (r) { return r.id === id; })[0] || null;
    },

    en: function () { return $.DLNFrame.data.lang['LANG_CODE'] === 'en'; },

    roleName: function (r) { return ($.DLNFrame.en() && r.nameEn) ? r.nameEn : r.name; },

    /* ---------------- Liste ---------------- */

    renderList: function () {
        const $t = $.DLNFrame;
        const $d = $t.data;
        const L = $d.lang;
        const $box = $('#roleList').empty();
        $d.roles.forEach(function (r) {
            const $badges = $('<div>');
            if (r.protected) { $badges.append($('<span class="rl-badge sys">').attr('title', L['PROTECTED_HINT']).text(L['SYSTEM'])); }
            if (!r.active) { $badges.append(' ', $('<span class="rl-badge off">').text(L['PASSIVE'])); }
            $box.append($('<div class="rl-item">').attr('data-id', r.id).toggleClass('is-current', r.id === $d.selId).toggleClass('is-off', !r.active).append(
                $('<div class="d-flex justify-content-between align-items-start">').append($('<div>').append($('<div class="nm">').text($t.roleName(r)), $('<div class="cd">').text(r.code)), $badges),
                $('<div class="meta">').append(
                    $('<span>').append($('<i class="fas fa-users mr-1">'), document.createTextNode(r.users + ' ' + L['USERS'])),
                    $('<span>').append($('<i class="fas fa-th-list mr-1">'), document.createTextNode(r.formIds.length + ' ' + L['SCREENS'])))));
        });
    },

    showEmpty: function () {
        $('#detail').prop('hidden', true);
        $('#detailEmpty').prop('hidden', false);
    },

    select: function (id) {
        const $t = $.DLNFrame;
        if ($t.data.selId === id) { return; }
        if ($t.dirty() && !window.confirm($t.data.lang['CONFIRM_DISCARD'])) { return; }
        $t.data.selId = id;
        $t.renderList();
        $t.renderDetail();
        // Dar pencerede detay listenin altına iner: seçince oraya kaydır
        const el = document.getElementById('detailCol');
        if (el && el.getBoundingClientRect().top > window.innerHeight * 0.6) { el.scrollIntoView({ behavior: 'smooth', block: 'start' }); }
    },

    /* ---------------- Ayrıntı ---------------- */

    renderDetail: function () {
        const $t = $.DLNFrame;
        const $d = $t.data;
        const L = $d.lang;
        const r = $t.role($d.selId);
        $('#detailEmpty').prop('hidden', true);
        $('#detail').prop('hidden', false);

        $('#R_NAME').val(r.name);
        $('#R_NAME_EN').val(r.nameEn || '');
        $('#R_CODE').val(r.code);
        $('#R_ACTIVE').prop('checked', r.active).prop('disabled', r.protected);
        $('#roleHint').text(r.protected ? L['PROTECTED_HINT'] : '');

        const $mem = $('#members').empty();
        if (!r.members.length) {
            $mem.append($('<div class="rl-hint">').text(L['MEMBERS_NONE']));
        } else {
            const $row = $('<div class="rl-mem">').appendTo($mem);
            r.members.forEach(function (m) {
                $row.append($('<span class="m">').toggleClass('off', !m.active).attr('title', m.active ? '' : L['PASSIVE']).append(document.createTextNode(m.fullName), $('<small>').text(m.username)));
            });
        }

        $d.checked = {};
        r.formIds.forEach(function (id) { $d.checked[id] = true; });

        // Ekranlar menü gruplarına göre
        const groups = [];
        const byGroup = {};
        $d.forms.forEach(function (f) {
            const g = (($t.en() && f.groupEn) ? f.groupEn : f.group) || L['GROUP_ROOT'];
            if (!byGroup[g]) { byGroup[g] = []; groups.push(g); }
            byGroup[g].push(f);
        });
        const $forms = $('#forms').empty();
        groups.forEach(function (g, i) {
            const $body = $('<div class="gb">');
            byGroup[g].forEach(function (f) {
                const id = 'FRM_' + f.id;
                $body.append($('<div class="custom-control custom-checkbox">').append(
                    $('<input type="checkbox" class="custom-control-input">').attr({ id: id }).data('id', f.id).data('grp', i).prop('checked', !!$d.checked[f.id]),
                    $('<label class="custom-control-label">').attr('for', id).append(document.createTextNode(($t.en() && f.nameEn) ? f.nameEn : f.name), $('<span class="cd">').text(f.code))));
            });
            $forms.append($('<div class="rl-grp">').attr('data-grp', i).append(
                $('<div class="gh">').append($('<span>').text(g), $('<span>').append(
                    $('<a class="js-grp-all">').data('grp', i).text(L['SELECT_ALL']), document.createTextNode(' · '), $('<a class="js-grp-none">').data('grp', i).text(L['SELECT_NONE']))),
                $body));
        });
        $t.renderFormState();
    },

    toggleGroup: function (grp, on) {
        const $d = $.DLNFrame.data;
        $('#forms .rl-grp[data-grp=' + grp + '] input[type=checkbox]').each(function () {
            this.checked = on;
            const id = $(this).data('id');
            if (on) { $d.checked[id] = true; } else { delete $d.checked[id]; }
        });
        $.DLNFrame.renderFormState();
    },

    // Kaydedilmemiş ekran değişikliği var mı
    dirty: function () {
        const $d = $.DLNFrame.data;
        const r = $.DLNFrame.role($d.selId);
        if (!r) { return false; }
        const now = Object.keys($d.checked).map(Number).sort(function (a, b) { return a - b; }).join(',');
        const was = r.formIds.slice().sort(function (a, b) { return a - b; }).join(',');
        return now !== was;
    },

    renderFormState: function () {
        const $t = $.DLNFrame;
        $('#formCount').text(Object.keys($t.data.checked).length + ' / ' + $t.data.forms.length + ' ' + $t.data.lang['SCREENS']);
        $('#formDirty').prop('hidden', !$t.dirty());
    },

    /* ---------------- Yazma ---------------- */

    saveRole: function () {
        const $t = $.DLNFrame;
        const r = $t.role($t.data.selId);
        if (!$.trim($('#R_NAME').val())) { $t.warn($t.data.lang['ERR_ROLE_NAME']); return; }
        $t.request('setRole', { ROLE_ID: r.id, NAME: $.trim($('#R_NAME').val()), NAME_EN: $.trim($('#R_NAME_EN').val()), ACTIVE: $('#R_ACTIVE').is(':checked') ? 'Y' : 'N' }, function (result) {
            $t.ok(result['resMsg']);
            $t.load();
        });
    },

    saveForms: function () {
        const $t = $.DLNFrame;
        const L = $t.data.lang;
        const r = $t.role($t.data.selId);
        if (!$t.dirty()) { $t.warn(L['NO_CHANGE']); return; }
        $t.request('setRoleForms', { ROLE_ID: r.id, FORMS: Object.keys($t.data.checked).map(Number) }, function (result) {
            const o = result['resObject'];
            $t.ok(result['resMsg'] + ' (+' + o.added.length + ' / −' + o.removed.length + ')');
            $t.load();
        });
    },

    openNew: function () {
        $('#N_CODE, #N_NAME, #N_NAME_EN').val('');
        $('#N_CODE').val('QMS_');
        $('#modalNewRole').modal('show');
    },

    saveNew: function () {
        const $t = $.DLNFrame;
        $t.request('setRole', { CODE: $('#N_CODE').val(), NAME: $.trim($('#N_NAME').val()), NAME_EN: $.trim($('#N_NAME_EN').val()), ACTIVE: 'Y' }, function (result) {
            $('#modalNewRole').modal('hide');
            $t.ok(result['resMsg']);
            $t.data.selId = result['resObject']['roleId'];
            $t.load();
        });
    },

    /* ---------------- Ortak ---------------- */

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
                    $t.showError(result ? result['resMsg'] : '');
                }
            },
            complete: function () { if (!quiet) { $('.frame-block').ublk(); } },
            error: function (xhr) { $t.showError(xhr && xhr.status ? xhr.status + ' ' + (xhr.statusText || '') : ''); }
        });
    },

    showError: function (text) {
        const L = $.DLNFrame.data.lang;
        $.fn.ntyp({
            type: 'error',
            text: $('<span>').text(text || (L ? L['ERR_GENERIC'] : '')).html(),
            modal: true,
            buttons: [{ addClass: 'btn btn-sm btn-danger', text: L ? L['BTN_OK_TEXT'] : 'OK' }]
        });
    },

    warn: function (text) { $.fn.ntyi({ type: 'warning', layout: 'topRight', text: text }); },

    ok: function (text) { $.fn.ntyi({ type: 'success', layout: 'topRight', text: text }); }
};
