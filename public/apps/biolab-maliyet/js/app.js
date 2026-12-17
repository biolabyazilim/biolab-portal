/**
 * Maliyet — kabuk (index.html)
 * Üst bar + sol menü + ekranların açıldığı çerçeve.
 * Menü rol bazlıdır (api/auth.php?action=menu): kullanıcı yalnızca yetkili olduğu ekranları görür.
 * Girişten sonra son açılan ekran (hâlâ yetkiliyse) ya da menüdeki ilk ekran açılır.
 * Oturum yoksa giriş ekranına döner.
 */
(function ($) {
    'use strict';

    var API_AUTH = '../../api/auth.php';
    var LOGIN_PAGE = './login.html';
    var APP_CODE = 'biolab-maliyet';   // mng_menu kök kaydının MENU_CODE'u

    var csrf = null;
    var menu = null;

    function toLogin() {
        location.replace(LOGIN_PAGE);
    }

    function renderUser(user) {
        $('.js-user-fullname').text(user.fullName);
        $('.js-user-username').text(user.username);
        document.body.hidden = false;
    }

    // Çerçevede bir ekran açar; başka bir ekrandan açıldıysa menüde de o ekran işaretlenir
    function openPage(url) {
        $('#mainContentFrame').attr('src', url);
        if (menu) { menu.setActive(url); }
    }
    window.hbOpenPage = openPage;

    // withActions: "Portala dön" ve "Çıkış yap" düğmeleri (başka kullanıcıyla girmek için)
    function showPanel(title, text, withActions) {
        document.body.hidden = false;
        $('#mainContentFrame').remove();
        const $panel = $('<div class="pm-empty">').append($('<h2>').text(title), $('<p>').text(text));
        if (withActions) {
            $panel.append($('<div class="pm-empty-actions">').append(
                $('<a class="btn btn-primary" href="../../">').html('<i class="fas fa-th-large"></i> Portala dön'),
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
            onOpen: function (url) { $('#mainContentFrame').attr('src', url); },
            titleBase: 'Maliyet · Biolab'   // sekme başlığı: "Maliyet · Biolab - Test maliyetleri"
        });

        menu.load().then(function (res) {
            if (!res.ok) {
                if (res.status === 401) { toLogin(); } else { showServerError(); }
                return;
            }
            if (!res.allowed) {
                showPanel('Bu uygulama için yetkiniz bulunmamaktadır',
                    'Kullanıcınıza maliyet uygulaması için tanımlı bir rol yok. Yetki için sistem yöneticisine başvurun.', true);
                return;
            }
            if (!res.first) {
                showPanel('Açabileceğiniz ekran yok',
                    'Maliyet rolünüz var ama rolünüze bağlı bir ekran tanımlı değil. Sistem yöneticisine başvurun.', true);
                return;
            }
            // Başka ekrandan yeni sekmede açıldıysa (index.html#page=./test_cost/testCost-1.0.0.html?TEST_ID=12) o ekran açılır.
            // Yalnız kullanıcının menüsündeki (yetkili) ekranlar; adres çubuğundan başka bir sayfa çerçeveye yüklenemez.
            // Önizleme: index.html#kutlama → kutlama animasyonu (kayıt tutmaz, her seferinde gösterir)
            if (/[#&]kutlama\b/.test(window.location.hash)) {
                window.setTimeout(function () { celebrate({ study: 'Önizleme', tests: null }); }, 600);
            }
            const m = /[#&]page=([^&]+)/.exec(window.location.hash);
            const wanted = m ? decodeURIComponent(m[1]) : null;
            if (m && window.history && window.history.replaceState) {
                window.history.replaceState(null, '', window.location.pathname + window.location.search);   // yenileyince son ekran
            }
            openPage(wanted && /^\.\/[\w\-\/.]+\.html(\?[\w=&]*)?$/.test(wanted) && menu.has(wanted) ? wanted : res.first);
        }).catch(showServerError);
    }

    /* ---------- Üst barda seçili maliyet çalışması ----------
     * Ekranların kendi "Maliyet çalışması" seçim kutusu var (#STUDY_ID: Özet, Malzemeler, Test maliyetleri, Aylık takip).
     * Kabuk, çerçevedeki kutuyu kısa aralıkla okur (seçim ekranda nasıl değişirse değişsin yakalanır) ve rozette gösterir.
     * Seçim kutusu olmayan ekranda son görülen çalışma sönük gösterilir. Son görülen yalnız bu tarayıcıda saklanır. */
    const STUDY_STORE = 'mlyt.shell.study';
    const STUDY_STATUS = { 'Taslak': 'is-draft', 'İncelemede': 'is-review', 'Onaylandı': 'is-approved', 'Arşiv': 'is-archived' };
    let studyShown = null;

    function studyStore(v) {
        try {
            if (v === undefined) { return window.localStorage.getItem(STUDY_STORE); }
            window.localStorage.setItem(STUDY_STORE, v);
        } catch (e) { /* gizli pencere */ }
        return null;
    }

    function studySelect() {
        try {
            const doc = document.getElementById('mainContentFrame').contentDocument;
            return doc ? doc.getElementById('STUDY_ID') : null;
        } catch (e) { return null; }
    }

    function renderStudy() {
        const sel = studySelect();
        const opt = sel && sel.selectedIndex >= 0 ? sel.options[sel.selectedIndex] : null;
        const live = !!(opt && opt.value);
        let text = live ? $.trim(opt.text) : studyStore();
        if (live) { studyStore(text); }
        const key = (live ? 'L|' : 'S|') + (text || '');
        if (key === studyShown) { return; }
        studyShown = key;

        const $b = $('#studyBadge');
        if (!text) { $b.prop('hidden', true); return; }
        // Seçenek metni "2026 maliyet · Taslak": son parça durum
        const i = text.lastIndexOf(' · ');
        const status = i > 0 && STUDY_STATUS[text.slice(i + 3)] ? text.slice(i + 3) : '';
        const name = status ? text.slice(0, i) : text;
        $b.find('.js-study-name').text(name);
        $b.find('.js-study-status').text(status);
        $b.removeClass('is-draft is-review is-approved is-archived is-stale')
          .addClass(STUDY_STATUS[status] || 'is-draft')
          .toggleClass('is-stale', !live)
          .attr('title', live ? 'Bu ekrandaki maliyet çalışması: ' + text + ' (değiştirmek için tıklayın)'
                              : 'Bu ekranda çalışma seçimi yok; son seçilen: ' + text)
          .prop('hidden', false);
    }

    // Rozete tıklayınca ekrandaki seçim kutusu açılır (select2 ise listesi)
    function openStudySelect() {
        const sel = studySelect();
        if (!sel) { return; }
        try {
            const w = document.getElementById('mainContentFrame').contentWindow;
            const $s = w.jQuery ? w.jQuery(sel) : null;
            if ($s && $s.data('select2')) { $s.select2('open'); return; }
        } catch (e) { /* select2 yok */ }
        sel.focus();
    }

    /* ---------- Kutlama: çalışma %100 tamamlandı ----------
     * Özet ekranı (dashboard) seçili çalışmanın bütün testleri hesaplandığında window.parent.hbCelebrate({...}) çağırır.
     * Balonlar yükselir, kalpler ve konfeti uçuşur, ortada tebrik kartı. Çalışma başına bu tarayıcıda bir kez gösterilir
     * (once: true). Önizleme: adres çubuğuna index.html#kutlama yazıp Enter. */
    const CELEBRATE_STORE = 'mlyt.celebrated.';
    const CELEBRATE_COLORS = ['#ff5d8f', '#ffb84d', '#5ec2ff', '#7be0a5', '#b08cff', '#ff7a59'];
    // Balonlar: tatlı pastel tonlar (pembe, lila, nane, şeftali, bebek mavisi, limon, pudra)
    const BALLOON_COLORS = ['#ff9ec7', '#ffb3d9', '#c9a7ff', '#b5e8d5', '#ffc8a2', '#a8d8ff', '#fff1a8', '#f7a6c9', '#d8b4fe'];
    const HEART_COLORS = ['#ff6fa5', '#ff8fb8', '#f472b6', '#e879f9', '#ff9ec7', '#fb7185'];

    function celebrate(opt) {
        opt = opt || {};
        if (opt.once && opt.key) {
            try {
                if (window.localStorage.getItem(CELEBRATE_STORE + opt.key)) { return; }
                window.localStorage.setItem(CELEBRATE_STORE + opt.key, new Date().toISOString());
            } catch (e) { /* gizli pencere: yine de göster */ }
        }
        if (document.querySelector('.hb-celebrate')) { return; }

        const name = $.trim($('.js-user-fullname').first().text());
        const reduced = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
        const $root = $('<div class="hb-celebrate" role="dialog" aria-modal="true" aria-labelledby="hbCelebrateTitle">');
        const $sky = $('<div class="hb-celebrate-sky" aria-hidden="true">');
        const rnd = function (a, b) { return a + Math.random() * (b - a); };
        const pick = function (list) { return list[Math.floor(Math.random() * list.length)]; };
        const color = function () { return pick(CELEBRATE_COLORS); };
        // jQuery 3.1 .css() CSS değişkeni (--c) atamaz: hepsi style.setProperty ile
        const piece = function (cls, styles) {
            const el = document.createElement('span');
            el.className = cls;
            Object.keys(styles).forEach(function (k) { el.style.setProperty(k, String(styles[k])); });
            return el;
        };

        if (!reduced) {
            for (let i = 0; i < 16; i++) {   // balonlar: aşağıdan yukarı, hafif salınarak
                $sky.append(piece('hb-balloon', {
                    left: rnd(2, 94) + '%', '--c': pick(BALLOON_COLORS), '--s': rnd(.8, 1.3).toFixed(2),
                    'animation-duration': rnd(6.5, 10).toFixed(2) + 's, ' + rnd(2.2, 3.4).toFixed(2) + 's',
                    'animation-delay': rnd(0, 2.5).toFixed(2) + 's, 0s'
                }));
            }
            for (let i = 0; i < 34; i++) {   // minik kalpler
                const h = piece('hb-heart', {
                    left: rnd(0, 98) + '%', color: pick(HEART_COLORS), 'font-size': rnd(12, 26).toFixed(0) + 'px', '--dx': rnd(-60, 60).toFixed(0) + 'px',
                    'animation-duration': rnd(4.5, 8).toFixed(2) + 's', 'animation-delay': rnd(0, 4).toFixed(2) + 's'
                });
                h.textContent = '♥';
                $sky.append(h);
            }
            for (let i = 0; i < 70; i++) {   // konfeti: yukarıdan aşağı
                $sky.append(piece('hb-confetti', {
                    left: rnd(0, 100) + '%', background: color(), '--r': rnd(360, 1080).toFixed(0) + 'deg', '--dx': rnd(-80, 80).toFixed(0) + 'px',
                    'animation-duration': rnd(3.5, 6.5).toFixed(2) + 's', 'animation-delay': rnd(0, 2.5).toFixed(2) + 's'
                }));
            }
        }

        const $card = $('<div class="hb-celebrate-card">').append(
            $('<div class="hb-celebrate-badge" aria-hidden="true">').text('100%'),
            $('<h2 id="hbCelebrateTitle">').text('Tebrikler' + (name ? ', ' + name : '') + '!'),
            $('<p class="hb-celebrate-lead">').text('Maliyet hesaplama çalışmanızı %100 tamamladınız.'),
            opt.study ? $('<p class="hb-celebrate-study">').text(opt.study + (opt.tests ? ' · ' + opt.tests + ' testin tamamı hesaplandı' : '')) : null,
            $('<p class="hb-celebrate-thanks">').text('Emeğiniz ve titizliğiniz için teşekkür ederiz. ♥'),
            $('<button type="button" class="btn btn-primary hb-celebrate-close">').text('Teşekkürler')
        );
        $root.append($sky, $card).appendTo(document.body);

        const close = function () {
            $root.addClass('is-leaving');
            window.setTimeout(function () { $root.remove(); }, 450);
            $(document).off('keydown.hbCelebrate');
        };
        $root.on('click', function (e) { if (e.target === this || $(e.target).is('.hb-celebrate-close')) { close(); } });
        $(document).on('keydown.hbCelebrate', function (e) { if (e.key === 'Escape') { close(); } });
        $card.find('.hb-celebrate-close').trigger('focus');
        window.setTimeout(function () { if (document.body.contains($root[0])) { $root.addClass('is-calm'); } }, 11000);   // animasyon durulur, kart kalır
    }
    window.hbCelebrate = celebrate;

    $(function () {
        $('#logoutBtn').on('click', logout);
        $('#studyBadge').on('click', openStudySelect);
        renderStudy();
        window.setInterval(renderStudy, 800);

        $.ajax({ url: API_AUTH + '?action=me', dataType: 'json', cache: false })
            .done(function (res) {
                csrf = res && res.csrf;
                if (res && res.ok) { renderUser(res.user); startMenu(); } else { toLogin(); }
            })
            // Sunucuya ulaşılamadıysa giriş ekranına atma: giriş ekranı "oturum açık" deyip geri yollar, döngü olur
            .fail(showServerError);
    });

})(jQuery);
