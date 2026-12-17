/*
 * Sesli not (dikte): metin alanlarının yanına mikrofon düğmesi ekler; konuşulan Türkçe metne çevrilip imlecin olduğu yere yazılır.
 *
 * Motor: tarayıcının konuşma tanıma özelliği (Web Speech API; Chrome / Edge). Desteklenmeyen tarayıcıda düğme eklenmez. HTTP adreste tarayıcı izin vermezse Google'da ayar yönergesi aratmayı önerir.
 * Ses, tarayıcı üreticisinin sunucusunda metne çevrilir; hasta kimliği söylenmemelidir (düğme ipucunda yazar).
 * Motor tek bir yerde (Engine) toplandığı için ileride sunucu tarafı bir çeviriciye (Azure / Whisper) geçmek yalnızca bu dosyayı etkiler.
 *
 * Kullanım: sayfaya bu dosyayı ekleyin; <textarea> ve <input type="text"> alanları (açılan pencerelerdekiler ve sonradan JS ile
 * oluşturulanlar dahil) otomatik düğme alır. Dışarıda bırakmak için alana data-nodictate verin.
 * Sesli komutlar: "nokta", "virgül", "soru işareti", "ünlem", "iki nokta", "yeni satır" (yalnızca çok satırlı alanda).
 * Metinler (isteğe bağlı): $.DLNFrame.data.lang içindeki DICT_TITLE / DICT_STOP / DICT_NO_SPEECH / DICT_NETWORK / DICT_ERROR.
 */
(function ($) {
    'use strict';

    const SR = window.SpeechRecognition || window.webkitSpeechRecognition;
    if (!SR) { return; }   // tarayıcı desteklemiyor (ör. Firefox): düğme eklenmez

    const FALLBACK = {
        DICT_TITLE: 'Sesli not: konuşarak yazın (Türkçe). Ses, tarayıcı üreticisinin sunucusunda metne çevrilir; hasta kimliği söylemeyin.',
        DICT_STOP: 'Dinleniyor — durdurmak için tıklayın',
        DICT_NO_SPEECH: 'Ses algılanmadı. Mikrofona daha yakın konuşup tekrar deneyin.',
        DICT_NETWORK: 'Ses metne çevrilemedi (ağ hatası). Bağlantınızı kontrol edin.',
        DICT_ERROR: 'Sesli not başlatılamadı.',
        DICT_HELP_TITLE: 'Sesli notu açmak için tarayıcı ayarı gerekli',
        DICT_HELP_HTTP: 'Bu sayfa güvenli (https) olmayan bir adresten açıldığı için tarayıcı mikrofona izin vermiyor. Aşağıdaki ayarı bir kez yapın:',
        DICT_HELP_PERM: "Tarayıcı bu site için mikrofona izin vermiyor. Aşağıdaki sayfa bu sitenin izinlerini doğrudan gösterir:",
        DICT_H1: '1. Yeni sekme açın, adres çubuğuna şu adresi yapıştırıp Enter\'a basın (bağlantı olarak açılamaz, kopyalayın):',
        DICT_H2: '2. Açılan sayfada kutuya şu adresi yazın:',
        DICT_H3: '3. Kutunun sağındaki listeden "Enabled" seçin.',
        DICT_H4: '4. Altta çıkan "Relaunch" düğmesiyle tarayıcıyı yeniden başlatın, sonra bu ekrana dönüp mikrofona izin verin.',
        DICT_P1: "1. Yeni sekme açın, adres çubuğuna şu adresi yapıştırıp Enter'a basın (bu sitenin ayar sayfası açılır):",
        DICT_P2: "2. Açılan sayfada \"Mikrofon\" satırını \"İzin ver\" yapın, sonra bu sayfayı Ctrl+F5 ile yenileyin.",
        DICT_HELP_SERVICE: "Mikrofon izni verilmiş görünüyor ama tarayıcının konuşma tanıma hizmeti başlatılamadı. Sırayla şunları deneyin:",
        DICT_SV1: "1. Sayfayı Ctrl+F5 ile yenileyip tekrar deneyin (izin sonradan verildiyse sayfa yenilenmeden geçerli olmayabilir).",
        DICT_SV2: "2. Windows Ayarları > Gizlilik > Mikrofon bölümünde mikrofon erişimi ve \"Masaüstü uygulamalarının mikrofona erişmesine izin ver\" açık olmalı:",
        DICT_WIN: "Windows mikrofon ayarlarını aç",
        DICT_SV3: "3. Konuşma tanıma Google sunucularına bağlanır; kurumsal ağ, güvenlik duvarı ya da VPN bu hizmeti engelliyor olabilir. Ağ yöneticinize sorun.",
        DICT_ERR_CODE: "Tarayıcının bildirdiği hata kodu:",
        DICT_HELP_NODEVICE: "Tarayıcı bu bilgisayarda kullanılabilir bir mikrofon bulamadı (izin tamam, sorun cihazda). Sırayla kontrol edin:",
        DICT_N1: "1. Bir mikrofon (mikrofonlu kulaklık, USB mikrofon ya da dahili mikrofon) takılı ve açık olmalı. Masaüstü bilgisayarlarda dahili mikrofon olmayabilir.",
        DICT_N2: "2. Windows Ayarları > Sistem > Ses > Giriş bölümünde bir mikrofon görünmeli ve seçili olmalı (devre dışıysa etkinleştirin):",
        DICT_WIN_SOUND: "Windows ses ayarlarını aç",
        DICT_N3: "3. Tarayıcının hangi mikrofonu kullanacağı şu sayfada seçilir (adresi kopyalayıp yeni sekmeye yapıştırın):",
        DICT_N4: "4. Mikrofonu başka bir uygulama (Teams, Zoom vb.) kullanıyor olabilir; onu kapatıp tekrar deneyin.",
        DICT_D_AUDIO: "Tarayıcı mikrofondan ses akışı alamıyor. Doğru mikrofonun seçili ve sessize alınmamış olduğunu kontrol edin (chrome://settings/content/microphone).",
        DICT_D_SOUND: "Dinleniyor ama hiç ses duyulmuyor: mikrofon sessizde ya da yanlış cihaz seçili olabilir. Windows Ayarları > Sistem > Ses > Giriş'te konuşurken ses çubuğu hareket etmeli.",
        DICT_D_NORESULT: "Ses algılandı ama metne çevrilemedi: tarayıcının konuşma hizmetine (Google) ulaşılamıyor olabilir. İnternet, VPN ve güvenlik duvarını kontrol edin.",
        DICT_NODEVICE: "Mikrofon bulunamadı. Bir mikrofon bağlı ve açık olmalı.",
        DICT_COPY: 'Kopyala',
        DICT_COPIED: 'Kopyalandı',
        DICT_CLOSE: 'Kapat'
    };
    const text = function (k) {
        const L = ($.DLNFrame && $.DLNFrame.data && $.DLNFrame.data.lang) || {};
        return L[k] || FALLBACK[k];
    };
    const warn = function (k) {
        if ($.DLNFrame && $.DLNFrame.warn) { $.DLNFrame.warn(text(k)); }
    };
    const lang = (document.documentElement.lang || 'tr').toLowerCase().indexOf('en') === 0 ? 'en-US' : 'tr-TR';

    // Sesli noktalama komutları (yalnızca tek başına söylenen sözcükler)
    const COMMANDS = [
        [/\s*\bsoru işareti\b/gi, '?'], [/\s*\bünlem\b/gi, '!'], [/\s*\biki nokta\b/gi, ':'], [/\s*\bvirgül\b/gi, ','], [/\s*\bnokta\b/gi, '.']
    ];

    const style = document.createElement('style');
    style.textContent =
        '.dict-wrap{position:relative;display:block}' +
        '.dict-wrap>.dict-field{padding-right:30px}' +
        '.dict-btn{position:absolute;right:4px;top:3px;width:24px;height:24px;border:0;border-radius:50%;background:transparent;color:#667085;' +
        'display:flex;align-items:center;justify-content:center;padding:0;cursor:pointer;line-height:1;z-index:3}' +
        '.dict-field[hidden]+.dict-btn,.dict-field[style*="display: none"]+.dict-btn{display:none}' +
        '.dict-btn:hover{background:#eef2f6;color:#175cd3}' +
        '.dict-help{position:fixed;inset:0;background:rgba(15,23,42,.45);z-index:20000;display:flex;align-items:center;justify-content:center}' +
        '.dict-help-box{background:#fff;border-radius:10px;max-width:560px;width:92%;padding:16px 18px;box-shadow:0 10px 30px rgba(0,0,0,.25);font-size:13px;color:#1f2d3d}' +
        '.dict-help-box h6{font-size:14px;font-weight:700;color:#175cd3;margin:0 0 8px}' +
        '.dict-help-t{margin:8px 0 3px}' +
        '.dict-help-row{display:flex;gap:6px}' +
        '.dict-help-in{flex:1;min-width:0;font-family:Consolas,monospace;font-size:12px;border:1px solid #d0d5dd;border-radius:6px;padding:4px 8px;background:#f8fafc}' +
        '.dict-help-copy,.dict-help-close{border:1px solid #175cd3;background:#175cd3;color:#fff;border-radius:6px;padding:4px 12px;font-size:12px;cursor:pointer}' +
        '.dict-help-close{background:#fff;color:#175cd3}' +
        '.dict-help-code{color:#667085;font-size:12px}' +
        '.dict-help-foot{text-align:right;margin-top:12px}' +
        '.dict-btn.on{background:#fee4e2;color:#d92d20;animation:dictPulse 1.2s infinite}' +
        '@keyframes dictPulse{0%{box-shadow:0 0 0 0 rgba(217,45,32,.45)}70%{box-shadow:0 0 0 7px rgba(217,45,32,0)}100%{box-shadow:0 0 0 0 rgba(217,45,32,0)}}';
    document.head.appendChild(style);

    /* ---- Ayar yardımı: tarayıcı bağlantısı (chrome://) sayfadan açılamaz; adres kopyalatılır ve adımlar yazılır ---- */
    const copy = function (value, $btn) {
        const done = function () { const old = $btn.text(); $btn.text(text('DICT_COPIED')); setTimeout(function () { $btn.text(old); }, 1500); };
        const fallback = function () {
            const t = document.createElement('textarea');
            t.value = value; t.style.position = 'fixed'; t.style.opacity = '0';
            document.body.appendChild(t); t.select();
            try { document.execCommand('copy'); done(); } catch (x) { /* kullanıcı kutudan elle kopyalar */ }
            document.body.removeChild(t);
        };
        if (navigator.clipboard && window.isSecureContext) { navigator.clipboard.writeText(value).then(done, fallback); } else { fallback(); }
    };

    // kind: 'insecure' (HTTP: mikrofon API'si yok), 'nodevice' (cihaz yok / kullanılamıyor), 'denied' (site için izin kapalı), 'service' (izin var ama konuşma tanıma hizmeti açılmadı)
    const showHelp = function (kind, code) {
        $('#dictHelp').remove();
        const scheme = /Edg\//.test(navigator.userAgent) ? 'edge' : 'chrome';
        const line = function (label, value) {
            const $in = $('<input type="text" readonly class="dict-help-in" data-nodictate>').val(value);
            const $cp = $('<button type="button" class="dict-help-copy"></button>').text(text('DICT_COPY'));
            $cp.on('click', function () { $in[0].select(); copy(value, $cp); });
            return $('<div class="dict-help-line">').append($('<div class="dict-help-t">').text(label), $('<div class="dict-help-row">').append($in, $cp));
        };
        const $body = $('<div class="dict-help-body">');
        if (kind === 'insecure') {
            $body.append($('<p>').text(text('DICT_HELP_HTTP')), line(text('DICT_H1'), scheme + '://flags/#unsafely-treat-insecure-origin-as-secure'), line(text('DICT_H2'), location.origin),
                $('<p>').text(text('DICT_H3')), $('<p>').text(text('DICT_H4')));
        } else if (kind === 'nodevice') {
            $body.append($('<p>').text(text('DICT_HELP_NODEVICE')), $('<p>').text(text('DICT_N1')), $('<p>').text(text('DICT_N2')),
                $('<p>').append($('<a href="ms-settings:sound" rel="noopener">').text(text('DICT_WIN_SOUND'))),
                line(text('DICT_N3'), scheme + '://settings/content/microphone'), $('<p>').text(text('DICT_N4')));
        } else if (kind === 'denied') {
            // Bu sitenin izin sayfası doğrudan açılır (tüm siteler listesi değil)
            $body.append($('<p>').text(text('DICT_HELP_PERM')), line(text('DICT_P1'), scheme + '://settings/content/siteDetails?site=' + encodeURIComponent(location.origin)), $('<p>').text(text('DICT_P2')));
        } else {
            $body.append($('<p>').text(text('DICT_HELP_SERVICE')), $('<p>').text(text('DICT_SV1')), $('<p>').text(text('DICT_SV2')),
                $('<p>').append($('<a href="ms-settings:privacy-microphone" rel="noopener">').text(text('DICT_WIN'))), $('<p>').text(text('DICT_SV3')),
                $('<p class="dict-help-code">').text(text('DICT_ERR_CODE') + ' ' + (code || '—')));
        }
        const close = function () { $('#dictHelp').remove(); $(document).off('keydown.dictHelp'); };
        const $box = $('<div class="dict-help-box">').append($('<h6>').text(text('DICT_HELP_TITLE')), $body,
            $('<div class="dict-help-foot">').append($('<button type="button" class="dict-help-close"></button>').text(text('DICT_CLOSE')).on('click', close)));
        $('<div id="dictHelp" class="dict-help">').append($box).on('mousedown', function (e) { if (e.target === this) { close(); } }).appendTo('body');
        $(document).on('keydown.dictHelp', function (e) { if (e.key === 'Escape') { close(); } });
    };

    /* ---- Motor: tek oturum, tek alan ---- */
    const Engine = {
        rec: null, $field: null, $btn: null, head: '', tail: '', final: '', wanted: false, silent: 0, diag: null, timers: [],

        start: function ($field, $btn) {
            this.stop();
            this.$field = $field; this.$btn = $btn; this.wanted = true;
            const el = $field[0];
            const pos = typeof el.selectionStart === 'number' ? el.selectionStart : el.value.length;
            this.head = el.value.slice(0, pos);
            this.tail = el.value.slice(pos);
            this.final = ''; this.silent = 0; this.diag = { audio: false, sound: false, speech: false, result: false };
            $btn.addClass('on').attr('title', text('DICT_STOP'));
            const self = this;
            // Önce mikrofon erişimi denenir: izin gerçekten var mı, yoksa sorun konuşma tanıma hizmetinde mi — ona göre doğru yönlendirme yapılır
            if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) { this.finish(); showHelp('insecure'); return; }
            navigator.mediaDevices.getUserMedia({ audio: true }).then(function (stream) {
                stream.getTracks().forEach(function (t) { t.stop(); });
                if (self.wanted && self.$btn && self.$btn[0] === $btn[0]) { self.listen(); self.watch(); }
            }, function (err) {
                if (!self.$btn || self.$btn[0] !== $btn[0]) { return; }
                self.finish();
                showHelp(err && (err.name === 'NotFoundError' || err.name === 'NotReadableError' || err.name === 'OverconstrainedError') ? 'nodevice' : 'denied');
            });
        },

        listen: function () {
            const self = this;
            const rec = new SR();
            rec.lang = lang; rec.continuous = true; rec.interimResults = true; rec.maxAlternatives = 1;
            const log = function (n) { if (window.console) { console.info('[dikte] ' + n); } };
            rec.onstart = function () { log('start'); };
            rec.onaudiostart = function () { self.diag.audio = true; log('audiostart'); };
            rec.onsoundstart = function () { self.diag.sound = true; log('soundstart'); };
            rec.onspeechstart = function () { self.diag.speech = true; log('speechstart'); };
            rec.onresult = function (e) {
                self.diag.result = true; log('result');
                self.silent = 0;
                let interim = '';
                for (let i = e.resultIndex; i < e.results.length; i++) {
                    const t = e.results[i][0].transcript;
                    if (e.results[i].isFinal) { self.final += (self.final !== '' ? ' ' : '') + t.trim(); } else { interim += t; }
                }
                self.render(interim);
            };
            rec.onerror = function (e) {
                if (window.console) { console.info('[dikte] error ' + e.error); }
                if (e.error === 'aborted') { return; }
                if (e.error === 'no-speech') {
                    if (++self.silent >= 3) { self.wanted = false; warn('DICT_NO_SPEECH'); }   // üç kez üst üste ses gelmediyse dinlemeyi bırak
                    return;
                }
                self.wanted = false;
                if (e.error === 'not-allowed' || e.error === 'service-not-allowed') { showHelp('service', e.error); return; }   // mikrofon erişimi alınabildi, sorun konuşma tanıma hizmetinde
                warn(e.error === 'network' ? 'DICT_NETWORK' : 'DICT_ERROR');
            };
            rec.onend = function () {
                if (self.wanted && self.rec === rec) {
                    try { self.listen(); return; } catch (x) { /* oturum yeniden açılamadı */ }
                }
                if (self.rec === rec) { self.finish(); }
            };
            this.rec = rec;
            try { rec.start(); } catch (x) { this.wanted = false; this.finish(); warn('DICT_ERROR'); }
        },

        // Tanılama: ses akışı / ses / konuşma / çeviri aşamalarından hangisinde takıldığını söyler (konuşma hizmeti sessizce sonuç vermeyebilir)
        watch: function () {
            const self = this;
            const d = this.diag;
            this.clearTimers();
            this.timers.push(setTimeout(function () { if (self.wanted && !d.audio) { warn('DICT_D_AUDIO'); } }, 4000));
            this.timers.push(setTimeout(function () {
                if (!self.wanted || d.result) { return; }
                if (!d.sound) { warn('DICT_D_SOUND'); } else if (d.speech) { warn('DICT_D_NORESULT'); }
            }, 12000));
        },

        clearTimers: function () { this.timers.forEach(clearTimeout); this.timers = []; },

        // Konuşulanı noktalama komutları ve büyük harf kuralıyla birleştirip alana yazar
        compose: function (spoken, multiline) {
            let s = spoken;
            COMMANDS.forEach(function (c) { s = s.replace(c[0], c[1]); });
            if (multiline) { s = s.replace(/\s*\b(yeni|alt) satır\b\s*/gi, '\n'); }
            s = s.replace(/\s+/g, function (m) { return m.indexOf('\n') >= 0 ? m : ' '; });
            const head = this.head;
            const needSpace = head !== '' && !/[\s\n]$/.test(head) && s !== '' && !/^[.,!?:]/.test(s);
            let out = (needSpace ? ' ' : '') + s.replace(/^[ \t]+/, '');
            const sentenceStart = head.trim() === '' || /[.!?]\s*$/.test(head) || /\n\s*$/.test(head);
            if (sentenceStart) { out = out.replace(/^(\s*)(\S)/, function (m, sp, ch) { return sp + ch.toLocaleUpperCase('tr-TR'); }); }
            return out.replace(/([.!?]\s+)(\S)/g, function (m, p, ch) { return p + ch.toLocaleUpperCase('tr-TR'); });
        },

        render: function (interim) {
            const el = this.$field[0];
            const multiline = el.tagName === 'TEXTAREA';
            const added = this.compose(this.final + (interim ? ' ' + interim : ''), multiline);
            let v = this.head + added + this.tail;
            const max = parseInt(el.getAttribute('maxlength'), 10);
            if (max > 0 && v.length > max) { v = v.slice(0, max); }
            if (el.value !== v) { el.value = v; }
            const caret = Math.min((this.head + added).length, v.length);
            try { el.setSelectionRange(caret, caret); } catch (x) { /* bazı alan türlerinde yok */ }
            if (multiline) { el.scrollTop = el.scrollHeight; }
        },

        finish: function () {
            this.clearTimers();
            if (this.$btn) { this.$btn.removeClass('on').attr('title', text('DICT_TITLE')); }
            if (this.$field) { this.$field.trigger('input').trigger('change'); }   // doğrulama / sayaç gibi dinleyiciler güncellensin
            this.rec = null; this.$field = null; this.$btn = null; this.wanted = false;
        },

        stop: function () {
            if (!this.rec && !this.$btn) { return; }
            this.wanted = false;
            const rec = this.rec;
            try { if (rec) { rec.stop(); } } catch (x) { /* zaten durmuş */ }
            this.finish();
        }
    };

    /* ---- Düğme ekleme ---- */
    const eligible = function (el) {
        if (el.dataset.dictation === '1' || 'nodictate' in el.dataset) { return false; }
        if (el.tagName === 'TEXTAREA') { return !el.readOnly && !el.disabled; }
        if (el.tagName !== 'INPUT' || (el.type || 'text') !== 'text') { return false; }
        if (el.readOnly || el.disabled || el.id === 'searchField') { return false; }
        return !$(el).closest('.select2-container, .select2-dropdown, .input-group, .dict-wrap').length;
    };

    const attach = function (el) {
        if (!eligible(el)) { return; }
        el.dataset.dictation = '1';
        const $f = $(el).addClass('dict-field');
        const $btn = $('<button type="button" class="dict-btn" tabindex="-1"><i class="fas fa-microphone"></i></button>').attr('title', text('DICT_TITLE'));
        $f.wrap('<div class="dict-wrap"></div>').after($btn);
        $btn.on('mousedown', function (e) { e.preventDefault(); })   // alanın odağı ve imleç yeri bozulmasın
            .on('click', function () {
                if (Engine.$btn && Engine.$btn[0] === $btn[0]) { Engine.stop(); return; }
                $f.trigger('focus');
                Engine.start($f, $btn);
            });
    };

    const scan = function (root) {
        if (root.nodeType !== 1) { return; }
        if (root.matches('textarea, input')) { attach(root); }
        $(root).find('textarea, input[type=text]').each(function () { attach(this); });
    };

    $(function () {
        scan(document.body);
        new MutationObserver(function (list) {
            list.forEach(function (m) { m.addedNodes.forEach(scan); });
        }).observe(document.body, { childList: true, subtree: true });
        // Pencere kapanınca dinleme durur
        $(document).on('hide.bs.modal', function () { Engine.stop(); });
        $(window).on('pagehide beforeunload', function () { Engine.stop(); });
    });
})(jQuery);
