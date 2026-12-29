/**
 * Bio CRM — konuşarak yazma. "js-speech" sınıflı her alanın içine (sağ alt köşe) mikrofon düğmesi ekler.
 *
 * Tarayıcının Web Speech API'si kullanılır (Chrome, Edge, Safari). Desteklemeyen tarayıcıda düğme çıkmaz.
 * Ses, tanıma için tarayıcının sağlayıcısına (Chrome: Google, Edge: Microsoft) gider; mikrofon yalnız
 * https ya da localhost adresinde açılır. Söylenenler alanın sonuna eklenir, alanın karakter sınırı aşılmaz.
 */
$(function () {
    const Recognition = window.SpeechRecognition || window.webkitSpeechRecognition;
    if (!Recognition) { return; }
    let active = null;   // { recognition, button }

    const ERRORS = {
        'not-allowed': 'Mikrofon izni verilmedi.',
        'service-not-allowed': 'Bu tarayıcıda konuşma tanıma kapalı.',
        'audio-capture': 'Mikrofon bulunamadı.',
        'network': 'Konuşma tanıma servisine ulaşılamadı.'
    };
    const error = function (text) { $.fn.ntyi({ type: 'error', layout: 'topRight', text: text }); };
    const idle = function ($button) {
        $button.removeClass('btn-danger').addClass('btn-light').attr({ 'aria-pressed': 'false', title: 'Konuşarak yaz' })
            .find('i').attr('class', 'fas fa-microphone');
    };
    const stop = function () {
        if (!active) { return; }
        const current = active;
        active = null;
        idle(current.button);
        current.recognition.stop();
    };

    // Düğme kutunun içinde, sağ alt köşededir; yazı altında kalmasın diye alana sağdan boşluk bırakılır
    $('<style>').text('.crm-speech{position:relative}.crm-speech .js-speech{padding-right:46px}'
        + '.crm-page .btn.crm-mic{position:absolute;right:6px;bottom:6px;height:24px;line-height:1;padding:0 9px;font-size:12px;border-radius:999px}'
        + '.crm-page .crm-speech textarea~.btn.crm-mic{right:18px;bottom:10px}').appendTo('head');   // textarea'nın boyutlandırma köşesi açık kalır

    $('.js-speech').each(function () {
        const field = this;
        const $button = $('<button type="button" class="btn btn-light crm-mic"><i class="fas fa-microphone"></i></button>');
        idle($button);
        $button.attr('aria-label', 'Konuşarak yaz: ' + $('label[for="' + field.id + '"]').text().trim());
        $(field).wrap('<div class="crm-speech"></div>').after($button);

        $button.on('click', function () {
            const same = active && active.button[0] === $button[0];
            stop();
            if (same || field.disabled || field.readOnly) { return; }
            const recognition = new Recognition();
            recognition.lang = 'tr-TR';
            recognition.continuous = true;
            recognition.interimResults = false;
            recognition.onresult = function (e) {
                for (let i = e.resultIndex; i < e.results.length; i++) {
                    if (!e.results[i].isFinal) { continue; }
                    const text = e.results[i][0].transcript.trim();
                    if (!text) { continue; }
                    let value = field.value.replace(/\s+$/, '');
                    value = value ? value + ' ' + text : text.charAt(0).toLocaleUpperCase('tr-TR') + text.slice(1);
                    if (field.maxLength > 0 && value.length > field.maxLength) {
                        value = value.slice(0, field.maxLength);
                        error('Alan doldu.');
                        stop();
                    }
                    field.value = value;
                    $(field).trigger('input');
                }
            };
            recognition.onerror = function (e) { if (ERRORS[e.error]) { error(ERRORS[e.error]); } };
            // Sessizlikte tarayıcı kendisi durdurur
            recognition.onend = function () {
                if (active && active.recognition === recognition) { active = null; idle($button); }
            };
            active = { recognition: recognition, button: $button };
            $button.removeClass('btn-light').addClass('btn-danger').attr({ 'aria-pressed': 'true', title: 'Durdur' }).find('i').attr('class', 'fas fa-stop');
            recognition.start();
        });
    });

    // Pencere kapanınca ya da kayıt gönderilince dinleme durur
    $(document).on('hidden.bs.modal', stop);
    $(document).on('click', '.modal-footer .btn, #btnSend', stop);
});
