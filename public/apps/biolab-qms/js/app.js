/**
 * Biolab QMS — kabuk (index.html)
 * Üst bar + sol menü + ekranların açıldığı çerçeve.
 * Giriş ve menü QMS API'sinden gelir (api/qms-auth.php): kullanıcılar ve yetkiler Biolab_QMS veritabanındadır,
 * oturum portaldan ayrıdır. Kullanıcı yalnızca rolünün erişebildiği ekranları görür.
 * Oturum yoksa giriş ekranına döner.
 *
 * Anlık bildirim (api/qms-notify.php): menü yüklenince başlar. 15 sn'de bir yoklanır (sekme gizliyken 60 sn; görünür
 * olunca hemen sorulur). Yeni bildirim rozeti günceller, sağ altta toast açar (sekme gizliyse ve kullanıcı zil
 * menüsünden açtıysa masaüstü bildirimi). Bildirime tıklayınca okundu sayılır ve LINK_FORM ekranı (menüdeki formCode →
 * url) çerçevede LINK_PARAMS ile açılır; kullanıcının o ekrana yetkisi yoksa (menüde yoksa) yalnızca okundu sayılır.
 */
(function ($) {
    'use strict';

    var API_AUTH = '../../api/qms-auth.php';
    var API_NOTIFY = '../../api/qms-notify.php';
    var LOGIN_PAGE = './login.html';
    var APP_CODE = 'biolab-qms';   // mng_menu kök kaydının MENU_CODE'u

    var csrf = null;
    var menu = null;
    var formUrls = {};   // mng_form.FORM_CODE → çerçeve url'si (yalnızca kullanıcının menüsündeki ekranlar)

    // Menü ağacından ekran kodu → url haritası
    var HOME_FORM = 'QMS_DASHBOARD';   // uygulama açılınca gelen özet ekran

    function collectFormUrls(items) {
        (items || []).forEach(function (n) {
            if (n.formCode && n.url) { formUrls[n.formCode] = n.url; }
            collectFormUrls(n.children);
        });
    }

    /* ── Anlık bildirim ─────────────────────────────────────────────────────────────────────────── */
    var Notify = (function () {
        var POLL_VISIBLE = 15000;
        var POLL_HIDDEN = 60000;
        var TOAST_MAX = 3;                         // bir yoklamada en fazla bu kadar toast; fazlası tek özet
        var DESKTOP_KEY = 'qms.notify.desktop';    // kullanıcı masaüstü bildirimini zil menüsünden açtı mı
        var ICONS = {
            SIGN_PENDING: 'fa-signature', SIGN_REJECTED: 'fa-times-circle', DOC_EFFECTIVE: 'fa-check-circle',
            DOC_PUBLISHED: 'fa-file-alt', DOC_READ_ACK: 'fa-book-reader', FORM_RECORD: 'fa-clipboard-list',
            ACK_REMINDER: 'fa-hourglass-half', ACK_OVERDUE: 'fa-hourglass-end', ACK_OVERDUE_DIGEST: 'fa-hourglass-end',
            NC_REPORTED: 'fa-exclamation-triangle', NC_ASSIGNED: 'fa-user-check', NC_REJECTED: 'fa-ban', NC_ACTION: 'fa-tasks', NC_VERIFY: 'fa-clipboard-check', NC_MONITOR: 'fa-binoculars', NC_NO_EVIDENCE: 'fa-exclamation-circle', NC_ACTION_CHANGED: 'fa-edit',
            NC_REOPENED: 'fa-undo-alt', NC_RETURNED: 'fa-reply', NC_RESUBMITTED: 'fa-paper-plane', NC_CLOSED: 'fa-check-double', NC_ACTION_REMINDER: 'fa-hourglass-half', NC_ACTION_OVERDUE: 'fa-hourglass-end', NC_OVERDUE: 'fa-hourglass-end', NC_STOP: 'fa-pause-circle', NC_OWNER_CHANGED: 'fa-user-edit', NC_RESTORED: 'fa-undo-alt'
        };

        var lastId = null;      // null: ilk istek henüz yapılmadı
        var timer = null;
        var busy = false;
        var stopped = false;
        var items = [];         // açılır listedeki son bildirimler

        var $btn, $panel, $badge, $list, $foot, $desktop, $toasts;

        function storeGet(k) { try { return window.localStorage.getItem(k); } catch (e) { return null; } }
        function storeSet(k, v) { try { window.localStorage.setItem(k, v); } catch (e) { /* özel pencere */ } }

        function setBadge(n) {
            n = n | 0;
            $badge.text(n > 99 ? '99+' : String(n)).prop('hidden', n === 0);
            $btn.attr('title', n ? n + ' okunmamış bildirim' : 'Bildirimler');
        }

        function iconOf(item) {
            return ICONS[item.event] || (item.severity === 'WARNING' ? 'fa-exclamation-triangle' : 'fa-info-circle');
        }

        function schedule() {
            window.clearTimeout(timer);
            if (stopped) { return; }
            timer = window.setTimeout(poll, document.hidden ? POLL_HIDDEN : POLL_VISIBLE);
        }

        function poll() {
            if (busy || stopped) { return; }
            busy = true;
            $.ajax({ url: API_NOTIFY, data: lastId === null ? {} : { since: lastId }, dataType: 'json', cache: false })
                .done(function (res) {
                    if (!res || !res.ok) { return; }
                    setBadge(res.unread);
                    var fresh = (res.items || []).filter(function (i) { return !i.read && i.id > (lastId || 0); });
                    if (lastId !== null && fresh.length) {
                        announce(fresh);
                        if (!$panel.prop('hidden')) { loadList(); }
                    }
                    lastId = Math.max(lastId || 0, res.lastId | 0);
                })
                .fail(function (xhr) {
                    // Oturum kapandı (çıkış ya da 20 dk işlemsizlik): yoklama durur, kullanıcı girişe yönlendirilir
                    if (xhr.status === 401) { stopped = true; setBadge(0); toLogin(); }   // süre dolunca ekranlar beklenmeden girişe döner
                })
                .always(function () { busy = false; schedule(); });
        }

        // Yeni bildirimler: toast (sekme görünürse) ya da masaüstü bildirimi (gizliyse ve izin verildiyse)
        function announce(fresh) {
            var desktop = document.hidden && desktopEnabled();
            if (fresh.length > TOAST_MAX) {
                var summary = { id: 0, title: fresh.length + ' yeni bildirim', body: fresh[0].title, severity: 'INFO', event: '' };
                if (desktop) { showDesktop(summary, openPanel); } else { showToast(summary, openPanel); }
                return;
            }
            fresh.slice().reverse().forEach(function (item) {   // eskiden yeniye
                if (desktop) { showDesktop(item); } else { showToast(item); }
            });
        }

        function showToast(item, onClick) {
            var $t = $('<div class="hb-toast" role="status">').addClass('sev-' + item.severity).append(
                $('<i class="fas hb-notify-icon" aria-hidden="true">').addClass(iconOf(item)),
                $('<div class="hb-notify-text">').append(
                    $('<span class="hb-notify-title">').text(item.title),
                    item.body ? $('<span class="hb-notify-body">').text(item.body) : null),
                $('<button type="button" class="hb-toast-close" aria-label="Kapat">').html('&times;'));
            var close = function () { $t.remove(); };
            $t.on('click', function (e) {
                close();
                if ($(e.target).closest('.hb-toast-close').length) { return; }
                if (onClick) { onClick(); } else if (item.id) { openItem(item); }
            });
            $toasts.append($t);
            window.setTimeout(close, item.severity === 'INFO' ? 8000 : 12000);
        }

        function desktopSupported() { return 'Notification' in window; }
        function desktopEnabled() {
            return desktopSupported() && window.Notification.permission === 'granted' && storeGet(DESKTOP_KEY) === '1';
        }

        function showDesktop(item, onClick) {
            try {
                var n = new window.Notification(item.title, { body: item.body || '', tag: 'qms-' + item.id, icon: '../../lib/app/images/brand/biolab-mark.png' });
                n.onclick = function () {
                    window.focus();
                    n.close();
                    if (onClick) { onClick(); } else if (item.id) { openItem(item); }
                };
            } catch (e) {
                showToast(item, onClick);   // ör. masaüstü bildirimi yalnızca service worker ile açılabilen tarayıcı
            }
        }

        function renderDesktopButton() {
            if (!desktopSupported() || window.Notification.permission === 'denied') {
                $desktop.prop('hidden', true);
                $foot.prop('hidden', true);
                return;
            }
            $desktop.prop('hidden', false).text(desktopEnabled() ? 'Masaüstü bildirimlerini kapat' : 'Masaüstü bildirimlerini aç');
            $foot.prop('hidden', false);
        }

        function toggleDesktop() {
            if (desktopEnabled()) {
                storeSet(DESKTOP_KEY, '0');
                renderDesktopButton();
                return;
            }
            var done = function (perm) {
                storeSet(DESKTOP_KEY, perm === 'granted' ? '1' : '0');
                renderDesktopButton();
            };
            var p = window.Notification.requestPermission(done);   // eski tarayıcılar geri çağırma ile döner
            if (p && typeof p.then === 'function') { p.then(done); }
        }

        function renderList() {
            $list.empty();
            if (!items.length) {
                $list.append($('<li class="hb-notify-empty">').text('Bildirim yok.'));
                return;
            }
            items.forEach(function (item) {
                $list.append($('<li class="hb-notify-item" tabindex="0" role="button">')
                    .addClass('sev-' + item.severity).toggleClass('is-unread', !item.read)
                    .append(
                        $('<i class="fas hb-notify-icon" aria-hidden="true">').addClass(iconOf(item)),
                        $('<div class="hb-notify-text">').append(
                            $('<span class="hb-notify-title">').text(item.title),
                            item.body ? $('<span class="hb-notify-body">').text(item.body) : null,
                            $('<span class="hb-notify-at">').text(item.at)))
                    .on('click keydown', function (e) {
                        if (e.type === 'keydown' && e.key !== 'Enter' && e.key !== ' ') { return; }
                        e.preventDefault();
                        closePanel();
                        openItem(item);
                    }));
            });
        }

        function loadList() {
            $.ajax({ url: API_NOTIFY, data: { list: 1 }, dataType: 'json', cache: false }).done(function (res) {
                if (!res || !res.ok) { return; }
                items = res.items || [];
                setBadge(res.unread);
                lastId = Math.max(lastId || 0, res.lastId | 0);
                renderList();
            });
        }

        function openPanel() {
            $panel.prop('hidden', false);
            $btn.attr('aria-expanded', 'true');
            if (!items.length) { $list.html('<li class="hb-notify-empty">Yükleniyor…</li>'); }
            renderDesktopButton();
            loadList();
        }

        function closePanel() {
            $panel.prop('hidden', true);
            $btn.attr('aria-expanded', 'false');
        }

        function markRead(id) {
            return $.ajax({ url: API_NOTIFY, method: 'POST', data: id ? { action: 'read', id: id, csrf: csrf } : { action: 'read', all: 1, csrf: csrf }, dataType: 'json' })
                .done(function (res) { if (res && res.ok) { setBadge(res.unread); } });
        }

        // Bildirim açıldı: okundu say, yetkisi olduğu ekranı çerçevede aç
        function openItem(item) {
            if (!item.read) {
                item.read = true;
                markRead(item.id);
            }
            var url = item.linkForm ? formUrls[item.linkForm] : null;
            if (!url) {
                if (item.linkForm) {
                    showToast({ id: 0, title: 'Bu ekranı açma yetkiniz yok', body: 'Bildirim okundu sayıldı.', severity: 'INFO' }, function () {});
                }
                return;
            }
            var query = item.params && !$.isEmptyObject(item.params) ? '?' + $.param(item.params) : '';
            if (menu) { menu.open(url + query); } else { openPage(url + query); }
        }

        function start() {
            $btn = $('#notifyBtn');
            $panel = $('#notifyPanel');
            $badge = $('#notifyBadge');
            $list = $('#notifyList');
            $foot = $('#notifyFoot');
            $desktop = $('#notifyDesktop');
            $toasts = $('#notifyToasts');

            $btn.on('click', function (e) {
                e.stopPropagation();
                if ($panel.prop('hidden')) { openPanel(); } else { closePanel(); }
            });
            $panel.on('click', function (e) { e.stopPropagation(); });
            $(document).on('click', closePanel);
            $(document).on('keydown', function (e) { if (e.key === 'Escape') { closePanel(); } });
            $(window).on('blur', closePanel);   // çerçevedeki ekrana tıklanınca (tıklama üst belgeye gelmez)
            $('#notifyReadAll').on('click', function () {
                markRead(null).done(function () {
                    items.forEach(function (i) { i.read = true; });
                    renderList();
                });
            });
            $desktop.on('click', toggleDesktop);

            document.addEventListener('visibilitychange', function () {
                if (stopped) { return; }
                if (document.hidden) { schedule(); } else { window.clearTimeout(timer); poll(); }   // görünür olunca hemen sor
            });
            poll();
        }

        return { start: start };
    })();

    function toLogin() {
        location.replace(LOGIN_PAGE);
    }

    function renderUser(user) {
        $('.js-user-fullname').text(user.fullName);
        $('.js-user-company').text(user.companyName ? '· ' + user.companyName : '');
        document.body.hidden = false;
    }

    // Çerçevede bir ekran açar; başka bir ekrandan açıldıysa menüde de o ekran işaretlenir
    function openPage(url) {
        $('#mainContentFrame').attr('src', url);
        if (menu) { menu.setActive(url); }
    }
    window.hbOpenPage = openPage;

    // withActions: "Çıkış yap" düğmesi (başka kullanıcıyla girmek için)
    function showPanel(title, text, withActions) {
        document.body.hidden = false;
        $('#mainContentFrame').remove();
        var $panel = $('<div class="pm-empty">').append($('<h2>').text(title), $('<p>').text(text));
        if (withActions) {
            $panel.append($('<div class="pm-empty-actions">').append(
                $('<button type="button" class="btn btn-outline-secondary">').html('<i class="fas fa-sign-out-alt"></i> Çıkış yap').on('click', logout)));
        }
        $('.pm-content').append($panel);
    }

    function showServerError() {
        showPanel('Sunucuya ulaşılamadı', 'Lütfen sayfayı yenileyin (Ctrl+F5); sorun sürerse sistem yöneticisine başvurun.');
    }

    function logout() {
        $('#logoutBtn').prop('disabled', true);
        $.ajax({
            url: API_AUTH + '?action=logout',
            method: 'POST',
            data: { csrf: csrf },
            dataType: 'json'
        }).always(toLogin);
    }

    function startMenu() {
        // Ortak menü dosyası yüklenmediyse (ör. sunucuya kopyalanmamış → 404) anlaşılır mesaj göster
        if (!window.PortalMenu) {
            showPanel('Menü yüklenemedi',
                'lib/app/js/portal-menu.js dosyası bulunamadı. Sunucuya kopyalandığını kontrol edin (Ctrl+F5 ile yenileyin).');
            return;
        }
        menu = window.PortalMenu.create({
            app: APP_CODE,
            api: API_AUTH,
            layout: document.getElementById('appLayout'),
            nav: document.getElementById('appMenu'),
            crumbs: document.getElementById('appCrumbs'),
            toggle: document.getElementById('menuToggle'),
            backdrop: document.getElementById('menuBackdrop'),
            collapseBtn: document.getElementById('menuCollapse'),
            onOpen: function (url) { $('#mainContentFrame').attr('src', url); }
        });

        menu.load().then(function (res) {
            if (!res.ok) {
                if (res.status === 401) { toLogin(); } else { showServerError(); }
                return;
            }
            if (!res.allowed) {
                showPanel('Bu uygulama için yetkiniz bulunmamaktadır',
                    'Kullanıcınıza QMS için tanımlı bir rol yok. Yetki için QMS sistem yöneticisine başvurun.', true);
                return;
            }
            if (!res.first) {
                showPanel('Açabileceğiniz ekran yok',
                    'QMS rolünüz var ama rolünüze bağlı bir ekran tanımlı değil. QMS sistem yöneticisine başvurun.', true);
                return;
            }
            collectFormUrls(res.items);
            // Açılışta özet ekran (Kalite Paneli); rolünde panel yoksa son açılan / menüdeki ilk ekran
            openPage(formUrls[HOME_FORM] || res.first);
            Notify.start();
        }).catch(showServerError);
    }

    $(function () {
        $('#logoutBtn').on('click', logout);

        $.ajax({ url: API_AUTH + '?action=me', dataType: 'json', cache: false })
            .done(function (res) {
                csrf = res && res.csrf;
                if (res && res.ok) { renderUser(res.user); startMenu(); } else { toLogin(); }
            })
            // Sunucuya ulaşılamadıysa giriş ekranına atma: giriş ekranı "oturum açık" deyip geri yollar, döngü olur
            .fail(showServerError);
    });

})(jQuery);
