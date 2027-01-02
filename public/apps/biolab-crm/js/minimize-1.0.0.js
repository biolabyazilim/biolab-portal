/**
 * Bio CRM — pencereyi küçültme. Düzenleme pencerelerine "–" düğmesi ekler: pencere kapanmadan alta iner,
 * arkadaki ekrana bakılır, şeride dokununca yazılanlarla geri açılır. Yalnız aynı sayfada geçerlidir
 * (menü değişince sayfa yenilenir ve taslak kaybolur).
 *
 * Pencereyi dolduran fonksiyon önce crmDraft.busy() sorar; küçültülmüş taslağın üstüne sessizce yazılmaz.
 */
window.crmDraft = (function () {
    const drafts = {};   // '#modalPlan' -> şerit

    const drop = function (selector) {
        if (drafts[selector]) { drafts[selector].remove(); delete drafts[selector]; }
    };
    const restore = function (selector) {
        drop(selector);
        $(selector).modal('show');
    };
    const ask = function (onYes) {
        $.fn.nty({
            type: 'error',
            text: 'Küçültülmüş pencerede yazdıklarınız silinsin mi?',
            buttons: [
                { text: 'Evet, sil', onClick: function ($noty) { $noty.close(); onYes(); } },
                { text: 'Vazgeç', onClick: function ($noty) { $noty.close(); } }
            ]
        });
    };

    $(function () {
        $('<style>').text('.crm-minimize.close{margin-left:auto}.crm-minimize+.close{margin-left:0}'
            + '.crm-tray{position:fixed;left:16px;bottom:16px;z-index:1030;display:flex;flex-direction:column;gap:8px;max-width:calc(100% - 96px)}'
            + '.crm-draft{display:flex;align-items:center;background:#1f4e79;border-radius:999px;box-shadow:0 6px 18px rgba(16,24,40,.3)}'
            + '.crm-draft button{background:none;border:0;color:#fff;min-height:44px;padding:0 14px;font-weight:600}'
            + '.crm-draft button:first-child{overflow:hidden;white-space:nowrap;text-overflow:ellipsis}').appendTo('head');
        const $tray = $('<div class="crm-tray">').appendTo('body');

        $('#modalPlan, #modalVisit, #modalAgreement, #modalCustomer').each(function () {
            const $modal = $(this);
            const selector = '#' + this.id;
            $('<button type="button" class="close crm-minimize" aria-label="Küçült" title="Küçült">&ndash;</button>')
                .insertBefore($modal.find('.modal-header .close'))
                .on('click', function () {
                    drop(selector);
                    const title = $modal.find('.modal-title').text();
                    drafts[selector] = $('<div class="crm-draft">').append(
                        $('<button type="button" title="Geri aç">').append('<i class="fas fa-window-restore mr-2"></i>', document.createTextNode(title))
                            .on('click', function () { restore(selector); }),
                        $('<button type="button" aria-label="Taslağı sil" title="Taslağı sil">&times;</button>')
                            .on('click', function () { ask(function () { drop(selector); }); })
                    ).appendTo($tray);
                    $modal.modal('hide');
                });
        });
    });

    return {
        /** Küçültülmüş taslak varsa sorar, true döner; onaylanırsa again() çağrılır. */
        busy: function (selector, again) {
            if (!drafts[selector]) { return false; }
            ask(function () { drop(selector); again(); });
            return true;
        }
    };
})();
