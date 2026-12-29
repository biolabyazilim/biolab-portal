/**
 * Saha Takip — yönetici bildirimleri (üst bardaki zil). Kabuk (index.html) yükler, app.js menü açılınca başlatır.
 *
 *   Zil + kırmızı sayı: okunmamış bildirimler. Tıklayınca liste açılır ve hepsi okundu sayılır.
 *   Köşe uyarısı: panel açıkken yeni bildirim gelince sağ altta birkaç saniye görünür; tıklayınca ilgili ekran açılır.
 *   Masaüstü bildirimi: sekme arkadayken Windows bildirimi (tarayıcı izni gerekir; yalnız HTTPS ya da localhost'ta).
 *   Sekme başlığı: "(3) Saha Takip" — her durumda çalışır.
 *   Ayarlar (dişli): hangi türleri görmek istediğim + masaüstü bildirimi izni.
 *
 * Sunucu: api/sht-alert.php (30 sn'de bir sorulur) · core/Sht/AlertService.
 */
(function ($) {
    'use strict';

    var API = '../../api/sht-alert.php';
    var EVERY_MS = 30000;
    var TOAST_MS = 9000;
    var TYPES = {
        REQUEST: { label: 'Değişiklik talepleri', icon: 'fa-exchange-alt', cls: 'req' },
        LATE:    { label: 'Geç kalma',            icon: 'fa-clock',        cls: 'late' },
        NOLOC:   { label: 'Konum gelmiyor',       icon: 'fa-map-marker-alt', cls: 'noloc' },
        OFFSITE: { label: 'Konum dışı varış',     icon: 'fa-map-marked',   cls: 'offs' },
        UNPLANNED: { label: 'Plan dışı ziyaret',  icon: 'fa-calendar-plus', cls: 'offs' },
        SUGGEST: { label: 'Öneriler',             icon: 'fa-magic',        cls: 'sug' },
        PLAN:    { label: 'Plan onayı / yayını',  icon: 'fa-calendar-check', cls: 'req' },
        EARLY:   { label: 'Erken / kısa ziyaret', icon: 'fa-hourglass-half', cls: 'early' },
        AUTOCLOSE: { label: 'Otomatik kapanan',   icon: 'fa-door-closed',  cls: 'auto' },
        MISSED:  { label: 'Yapılmayan görev',     icon: 'fa-calendar-times', cls: 'miss' },
        WAY:     { label: 'Yola çıktı',           icon: 'fa-car-side',     cls: 'info' },
        ARRIVE:  { label: 'Vardı',                icon: 'fa-map-pin',      cls: 'info' },
        FINISH:  { label: 'Tamamladı',            icon: 'fa-check',        cls: 'info' },
        SHIFT:   { label: 'Mesai başladı / bitti', icon: 'fa-user-clock',  cls: 'info' },
        SHIFTFAR: { label: 'Mesai bitiş konumu (uzak)', icon: 'fa-route', cls: 'late' },
        HOMEAWAY: { label: 'Mesai konumu (ev dışı)', icon: 'fa-home',       cls: 'late' }
    };
    var PAGES = {
        REQUEST: './plan_talep/planTalep-1.0.0.html',
        TODAY:   './bugun/bugun-1.0.0.html',
        SUGGEST: './plan_oneri/planOneri-1.0.0.html',
        PLAN:    './plan_ziyaret/planZiyaret-1.0.0.html',
        MAP:     './harita/harita-1.0.0.html',
        TASKS:   './gorev/gorev-1.0.0.html'
    };

    var st = { csrf: null, items: [], unread: 0, lastReadId: 0, muted: [], seenMax: null, timer: null, open: false, readBefore: 0 };
    var baseTitle = document.title;
    var $bell, $count, $panel, $list, $toasts;

    function esc(s) { return $('<div>').text(s == null ? '' : String(s)).html(); }
    function two(n) { return String(n).padStart(2, '0'); }

    /** "14:05" (bugün) · "Dün 14:05" · "23.11 14:05" + "· 3 dk önce" (son 1 saat) */
    function when(at) {
        var d = new Date(String(at).replace(' ', 'T'));
        if (isNaN(d)) { return ''; }
        var now = new Date();
        var today = new Date(now.getFullYear(), now.getMonth(), now.getDate());
        var day = new Date(d.getFullYear(), d.getMonth(), d.getDate());
        var diffDays = Math.round((today - day) / 86400000);
        var hm = two(d.getHours()) + ':' + two(d.getMinutes());
        var s = diffDays === 0 ? hm : (diffDays === 1 ? 'Dün ' + hm : two(d.getDate()) + '.' + two(d.getMonth() + 1) + ' ' + hm);
        var mins = Math.floor((now - d) / 60000);
        if (mins >= 0 && mins < 60) { s += ' · ' + (mins < 1 ? 'şimdi' : mins + ' dk önce'); }
        return s;
    }

    function targetOf(it) {
        if (it.type === 'REQUEST') { return PAGES.REQUEST; }
        if (it.type === 'OFFSITE' || it.type === 'UNPLANNED') { return PAGES.TODAY; }   // onay Bugün ekranında
        if (it.type === 'SUGGEST') { return PAGES.SUGGEST; }
        if (it.type === 'PLAN') { return PAGES.PLAN; }
        if (it.type === 'EARLY' || it.type === 'AUTOCLOSE' || it.type === 'MISSED' || it.type === 'FINISH') { return PAGES.TASKS; }   // görev listesi (telafi de orada)
        return PAGES.MAP + (it.personelId ? '?focus=' + it.personelId : '');
    }

    function canOpen(url) { return typeof window.hbMenuHas === 'function' ? window.hbMenuHas(url) : true; }

    function go(it) {
        var url = targetOf(it);
        if (canOpen(url) && typeof window.hbOpenPage === 'function') { window.hbOpenPage(url); }
        closePanel();
    }

    // ---------------------------------------------------------------- sunucu

    function poll() {
        clearTimeout(st.timer);
        $.ajax({ url: API + '?action=poll', dataType: 'json', cache: false })
            .done(function (res) {
                if (!res || !res.ok) { return; }
                apply(res);
            })
            .fail(function (xhr) {
                if (xhr.status === 401 || xhr.status === 403) { st.stopped = true; $bell.hide(); }
            })
            .always(function () { if (!st.stopped) { st.timer = setTimeout(poll, EVERY_MS); } });
    }

    function post(action, data, done) {
        $.ajax({ url: API + '?action=' + action, method: 'POST', dataType: 'json', data: $.extend({ csrf: st.csrf }, data) })
            .done(function (res) { if (res && res.csrf) { st.csrf = res.csrf; } if (res && res.ok && done) { done(res); } });
    }

    function apply(res) {
        st.csrf = res.csrf || st.csrf;
        st.items = res.items || [];
        st.unread = res.unread || 0;
        st.lastReadId = res.lastReadId || 0;
        st.muted = res.muted || [];
        var max = st.items.reduce(function (m, i) { return Math.max(m, i.id); }, 0);
        if (st.seenMax === null) {
            st.seenMax = max;   // ilk açılış: eskiler için uyarı çıkmaz (sayı zilde görünür)
        } else {
            var fresh = st.items.filter(function (i) { return i.id > st.seenMax && i.id > st.lastReadId; }).reverse();
            st.seenMax = Math.max(st.seenMax, max);
            fresh.slice(-4).forEach(notify);
            if (st.open && fresh.length) { markAllRead(); }
        }
        renderBell();
        if (st.open) { renderList(); }
    }

    function markAllRead() {
        var max = st.items.reduce(function (m, i) { return Math.max(m, i.id); }, 0);
        if (max > st.lastReadId) {
            st.lastReadId = max;
            st.unread = 0;
            renderBell();
            post('read', { upTo: max });
        }
    }

    // ---------------------------------------------------------------- görünüm

    function renderBell() {
        $count.text(st.unread > 99 ? '99+' : st.unread).toggle(st.unread > 0);
        $bell.toggleClass('has-unread', st.unread > 0)
             .attr('title', st.unread ? st.unread + ' okunmamış bildirim' : 'Bildirimler');
        // Başlığın kendisi o anki başlıktan (kabuk sonradan "[TEST] " ekleyebilir): yalnız "(n) " öneki değişir
        document.title = (st.unread ? '(' + st.unread + ') ' : '') + document.title.replace(/^\(\d+\) /, '');
    }

    function itemHtml(it, unread) {
        var t = TYPES[it.type] || { icon: 'fa-bell', cls: '' };
        var done = it.resolved ? ' resolved' : '';
        return '<button type="button" class="sa-item ' + t.cls + done + (unread ? ' unread' : '') + '" data-id="' + it.id + '">'
            + '<i class="fas ' + (it.resolved ? 'fa-check-circle' : t.icon) + ' sa-ico"></i>'
            + '<span class="sa-txt"><b>' + esc(it.title) + (it.resolved ? ' · giderildi' : '') + '</b><span>' + esc(it.body) + '</span><small>' + esc(when(it.at)) + '</small></span>'
            + '</button>';
    }

    function renderList() {
        if (!st.items.length) {
            $list.html('<div class="sa-empty"><i class="far fa-bell-slash"></i><br>Son 3 günde bildirim yok.'
                + (st.muted.length ? '<br><small>Bazı türler kapalı (dişli simgesi).</small>' : '') + '</div>');
            return;
        }
        $list.html(st.items.map(function (it) { return itemHtml(it, it.id > st.readBefore); }).join(''));
    }

    function renderSettings() {
        var h = '<div class="sa-set-cap">Görmek istediğim bildirimler</div>';
        Object.keys(TYPES).forEach(function (k) {
            h += '<label class="sa-chk"><input type="checkbox" data-type="' + k + '"' + (st.muted.indexOf(k) < 0 ? ' checked' : '') + '> '
               + '<i class="fas ' + TYPES[k].icon + ' ' + TYPES[k].cls + '"></i> ' + esc(TYPES[k].label) + '</label>';
        });
        h += '<div class="sa-set-cap">Masaüstü bildirimi</div><div class="sa-desk">' + deskHtml() + '</div>'
           + '<div class="sa-set-note">Süreler: Planlama → Ayarlar → Yönetici bildirimleri.</div>';
        $panel.find('.sa-settings').html(h);
    }

    function deskHtml() {
        if (!window.isSecureContext || !('Notification' in window)) {
            return '<small>Bu adreste kullanılamıyor: tarayıcılar masaüstü bildirimine yalnız HTTPS adreslerinde izin verir. '
                 + 'Panel açıkken sağ alttaki uyarılar ve sekme başlığındaki sayı çalışır.</small>';
        }
        if (Notification.permission === 'granted') { return '<small><i class="fas fa-check text-success"></i> Açık: sekme arkadayken Windows bildirimi gelir.</small>'; }
        if (Notification.permission === 'denied') { return '<small>Tarayıcıda engellenmiş. Adres çubuğundaki kilit simgesinden izin verebilirsiniz.</small>'; }
        return '<button type="button" class="btn btn-sm btn-outline-primary sa-desk-btn"><i class="fas fa-desktop"></i> Masaüstü bildirimlerini aç</button>';
    }

    function openPanel() {
        st.open = true;
        st.readBefore = st.lastReadId;   // açıkken yeni olanlar vurgulu kalsın
        $panel.find('.sa-settings').hide();
        renderList();
        $panel.prop('hidden', false);
        $bell.attr('aria-expanded', 'true');
        markAllRead();
    }

    function closePanel() {
        st.open = false;
        $panel.prop('hidden', true);
        $bell.attr('aria-expanded', 'false');
    }

    // ---------------------------------------------------------------- uyarı

    function notify(it) {
        var t = TYPES[it.type] || { icon: 'fa-bell', cls: '' };
        if (document.hidden && window.isSecureContext && 'Notification' in window && Notification.permission === 'granted') {
            try {
                var n = new Notification(it.title, { body: it.body, tag: 'sht-' + it.id, icon: '../../lib/app/images/brand/biolab-mark.png' });
                n.onclick = function () { window.focus(); go(it); n.close(); };
                return;
            } catch (e) { /* masaüstü olmadıysa köşe uyarısı */ }
        }
        var $t = $('<div class="sa-toast ' + t.cls + '" role="status">')
            .html('<i class="fas ' + t.icon + ' sa-ico"></i><span class="sa-txt"><b>' + esc(it.title) + '</b><span>' + esc(it.body) + '</span></span>'
                + '<button type="button" class="sa-x" title="Kapat">&times;</button>')
            .appendTo($toasts);
        $t.on('click', function (e) {
            if (!$(e.target).hasClass('sa-x')) { go(it); }
            $t.remove();
        });
        var timer = setTimeout(function () { $t.addClass('out'); setTimeout(function () { $t.remove(); }, 300); }, TOAST_MS);
        $t.on('mouseenter', function () { clearTimeout(timer); });
    }

    // ---------------------------------------------------------------- başlat

    function build() {
        $bell = $('<button type="button" class="sa-bell" aria-haspopup="true" aria-expanded="false" title="Bildirimler">'
            + '<i class="fas fa-bell"></i><span class="sa-count" hidden></span></button>');
        $count = $bell.find('.sa-count').removeAttr('hidden').hide();
        $panel = $('<div class="sa-panel" hidden>'
            + '<div class="sa-head"><b>Bildirimler</b><button type="button" class="sa-gear" title="Bildirim ayarları"><i class="fas fa-cog"></i></button></div>'
            + '<div class="sa-settings" style="display:none"></div>'
            + '<div class="sa-list"></div></div>');
        $list = $panel.find('.sa-list');
        $toasts = $('<div class="sa-toasts" aria-live="polite">').appendTo('body');
        $('<div class="sa-wrap">').append($bell, $panel).prependTo('.hb-user');

        $bell.on('click', function (e) { e.stopPropagation(); if (st.open) { closePanel(); } else { openPanel(); } });
        $panel.on('click', function (e) { e.stopPropagation(); });
        $(document).on('click', function () { if (st.open) { closePanel(); } });
        $(document).on('keydown', function (e) { if (e.key === 'Escape' && st.open) { closePanel(); } });
        // Çerçevedeki ekrana tıklanınca da kapansın (çerçeve tıklaması üst belgeye gelmez)
        $(window).on('blur', function () { setTimeout(function () { if (document.activeElement && document.activeElement.tagName === 'IFRAME') { closePanel(); } }, 0); });

        $list.on('click', '.sa-item', function () {
            var id = $(this).data('id');
            var it = st.items.filter(function (x) { return x.id === id; })[0];
            if (it) { go(it); }
        });
        $panel.on('click', '.sa-gear', function () {
            var $s = $panel.find('.sa-settings');
            if ($s.is(':visible')) { $s.hide(); } else { renderSettings(); $s.show(); }
        });
        $panel.on('change', '.sa-chk input', function () {
            var muted = [];
            $panel.find('.sa-chk input').each(function () { if (!this.checked) { muted.push($(this).data('type')); } });
            post('prefs', { muted: muted.join(',') }, function (res) { st.seenMax = null; apply(res); renderSettings(); });
        });
        $panel.on('click', '.sa-desk-btn', function () {
            Notification.requestPermission().then(function () { renderSettings(); });
        });
        // Sekmeye dönünce beklemeden yenile
        document.addEventListener('visibilitychange', function () { if (!document.hidden && !st.stopped) { poll(); } });
    }

    window.ShtAlerts = {
        start: function () {
            if ($bell) { return; }
            build();
            poll();
        }
    };

})(jQuery);
