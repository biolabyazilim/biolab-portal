/**
 * Saha Takip — Planlama → Öneriler (A7). YALNIZ ÖNERİ: hiçbir kayıt değişmez.
 *
 * Yeni firma: tehlike sınıfı + çalışan + konum → rol başına gereken süre, adaylar (uygun: sınıf + boş kapasite; firmaya en yakın
 * firması olan önce, önerilen gün o firmanın günü), kimseye sığmıyorsa devir önerisi. "Öneriyi kabul et (deneme)": bu oturumda
 * seçilen kişinin boş kapasitesinden düşülür → sıradaki yeni firma (ör. C1 sonra C2) bunu hesaba katar. Sayfa yenilenince sıfırlanır.
 * Sınıfa göre verim: dolu A uzmanların firmaları (A'da kalmalı / B'ye devredilebilir), devir sırası (uzak bölge önce), alıcı.
 * Bekleyen öneriler (ilk sekme): sistemin kendiliğinden açtığı öneriler (core/Sht/SuggestScan) — görevlisi olmayan firma, sınıfı
 * uymayan görev, dolu personel. Karar: Uygun (kabul; kayda geçirme sonraki adım) · Ertele (7 gün) · Reddet (gerekçe; bir daha açılmaz).
 * Sunucu: php/planOneri-1.0.0.php · core/Sht/Suggest, core/Sht/SuggestScan
 */
const modulePath = 'app=../../../apps/biolab-saha-takip/plan_oneri/php/planOneri-1.0.0@';
const langFiles = ['general.json', 'sht_plan_oneri/planOneri-1.0.0.json'];

$(document).ready(function () {
    $.DLNFrame.init();
    if (workInFrame) {
        $.DLN.LangManager.loadLanguageResource(langFiles);
    } else {
        $.DLN.loginManager.checkLoginTimer($.DLN.loginManager, function () {
            $.DLN.LangManager.loadLanguageResource(langFiles);
        });
    }
});

$.DLNFrame = {
    data: { lang: {}, state: null, extra: {}, accepted: [], last: null, effLoaded: false },
    DAYS: ['', 'Pazartesi', 'Salı', 'Çarşamba', 'Perşembe', 'Cuma', 'Cumartesi', 'Pazar'],

    init: function () {
        const $t = $.DLNFrame;
        $('body').off('langLoaded.lang').on('langLoaded.lang', function () {
            $t.data.lang = getLangDatas() || {};
            $.DLN.LangManager.setLanguageTemplate($(document));
            $.SHT.post(modulePath, 'getState', {}, function (r) {
                $t.data.state = r['resObject'];
                $('#off').prop('hidden', $t.data.state.on);
                $('#on').prop('hidden', !$t.data.state.on);
                if ($t.data.state.on) { $t.loadInbox(false); }
            });
        });
        $('.so-tab').on('click', function () {
            const tab = $(this).data('tab');
            $('.so-tab').removeClass('on'); $(this).addClass('on');
            $('#tabNew').prop('hidden', tab !== 'new');
            $('#tabInbox').prop('hidden', tab !== 'inbox');
            $('#tabEff').prop('hidden', tab !== 'eff');
            if (tab === 'eff' && !$t.data.effLoaded) { $t.loadEff(); }
        });
        $('#btnSuggest').on('click', function () { $t.suggest(); });
        $('#btnRescan').on('click', function () { $t.loadInbox(true); });
        $('#inbox').on('click', '[data-dec]', function () { $t.decide($(this).closest('.so-sug'), $(this).data('dec')); });
        $('#inbox').on('click', '[data-act="assign"]', function () { $t.openAssign($(this).closest('.so-sug')); });
        $('#inbox').on('click', '[data-act="transfer"]', function () { $t.openTransfer($(this).closest('.so-sug')); });
        $('#inbox').on('change', '.so-dv input, .so-dv select', function () { $(this).closest('.so-dv').find('[data-dv="ok"]').prop('disabled', true).end().find('.so-dv-pv').empty(); });
        $('#inbox').on('click', '.so-dv [data-dv="preview"]', function () { $t.transferSend($(this).closest('.so-sug'), false); });
        $('#inbox').on('click', '.so-dv [data-dv="ok"]', function () { $t.transferSend($(this).closest('.so-sug'), true); });
        $('#inbox').on('click', '.so-assign [data-a="close"]', function () { $(this).closest('.so-assign').prop('hidden', true).empty(); });
        $('#inbox').on('click', '.so-assign [data-a="ok"]', function () { $t.sendAssign($(this).closest('.so-sug')); });
        $('#inbox').on('change', '.so-assign select[name="staff"]', function () { $t.candInfo($(this).closest('.so-sug')); });
        $('#pending').on('click', '[data-p]', function () { $t.pendingAct($(this).closest('.so-pend-row'), $(this).data('p')); });
        $('#fEmp, #fLoc, #fName').on('keydown', function (e) { if (e.key === 'Enter') { $t.suggest(); } });
        $('#result').on('click', '.so-accept', function () { $t.accept($(this).data('role')); });
        $('#session').on('click', '.so-reset', function () { $t.data.extra = {}; $t.data.accepted = []; $t.renderSession(); });
    },

    esc: function (s) { return $('<div>').text(s == null ? '' : String(s)).html(); },
    tr: function (k) { let s = $.DLNFrame.data.lang[k] || k; for (let i = 1; i < arguments.length; i++) { s = s.replace('%s', arguments[i]); } return s; },
    num: function (n) { return Number(n || 0).toLocaleString('tr-TR'); },
    hz: function (h) { return $.DLNFrame.tr('HZ_' + h); },

    suggest: function () {
        const $t = $.DLNFrame;
        const m = String($('#fLoc').val() || '').match(/(-?\d+(?:[.,]\d+)?)\s*[,; ]\s*(-?\d+(?:[.,]\d+)?)/);
        const data = { HAZARD: $('#fHazard').val(), EMPLOYEES: $('#fEmp').val(), EXTRA: JSON.stringify($t.data.extra) };
        if (m) { data.LAT = m[1].replace(',', '.'); data.LON = m[2].replace(',', '.'); }
        $.SHT.post(modulePath, 'getNewFirm', data, function (r) {
            $t.data.last = { res: r['resObject'], name: $('#fName').val() || $t.tr('UNNAMED'), hasLoc: !!m };
            $t.renderNew();
        });
    },

    renderNew: function () {
        const $t = this, L = $t.data.last, R = L.res;
        const st = $t.data.state.settings;
        $('#need').html(
            '<span>' + $t.esc($t.hz(R.hazard)) + ' · ' + $t.num(R.employees) + ' ' + $t.esc($t.tr('EMP')) + '</span>'
            + '<span>' + $t.esc($t.tr('NEED_UZMAN', $t.num(R.roles.UZMAN.needMin), st.law.UZMAN[R.hazard])) + '</span>'
            + '<span>' + $t.esc($t.tr('NEED_HEKIM', $t.num(R.roles.HEKIM.needMin), st.law.HEKIM[R.hazard])) + '</span>'
            + (L.hasLoc ? '' : '<span style="background:#fef3c7;color:#92400e">' + $t.esc($t.tr('NO_LOC')) + '</span>'));
        let h = '';
        ['UZMAN', 'HEKIM'].forEach(function (role) {
            const X = R.roles[role];
            h += '<div class="so-card so-role"><h3><i class="fas ' + (role === 'HEKIM' ? 'fa-user-md' : 'fa-hard-hat') + '"></i>'
                + $t.esc($t.tr('ROLE_' + role)) + '</h3>'
                + '<div class="so-sub">' + $t.esc($t.tr('ROLE_SUB', $t.num(X.needMin), X.visit.label, X.visit.visitMin))
                + (X.classes ? ' · ' + $t.esc($t.tr('CLASS_OK', X.classes.join(' / '))) : '') + '</div>';
            X.candidates.forEach(function (c, i) {
                const pct = Math.max(0, Math.min(100, Math.round(c.freeMin * 100 / st.capMin)));
                const why = c.ok ? $t.tr('WHY_OK') : (c.reason === 'CLASS' ? $t.tr('WHY_CLASS', c.uzmanClass || '-') : $t.tr('WHY_CAP', $t.num(c.freeMin), $t.num(X.needMin)));
                h += '<div class="so-cand ' + (c.ok ? 'ok' : 'no') + (c.ok && X.pick && X.pick.staffId === c.staffId ? ' first' : '') + '">'
                    + '<span class="so-rank">' + (i + 1) + '</span>'
                    + '<div><div class="so-name">' + $t.esc(c.name) + (c.uzmanClass ? ' <small>(' + $t.esc(c.uzmanClass) + ')</small>' : '') + '</div>'
                    + '<div class="so-meta">' + $t.esc($t.tr('FREE', $t.num(c.freeMin)))
                    + (c.nearestKm != null ? ' · ' + $t.esc($t.tr('NEAR', String(c.nearestKm).replace('.', ','), c.nearestDistrict || '')) : '')
                    + (c.day ? ' · ' + $t.esc($t.tr('DAY', $t.DAYS[c.day])) : '') + '</div>'
                    + '<div class="so-cap"><span class="' + (c.capOk ? '' : 'short') + '" style="width:' + pct + '%"></span></div></div>'
                    + '<span class="so-why ' + (c.ok ? 'ok' : 'no') + '">' + $t.esc(why) + '</span></div>';
            });
            if (X.pick) {
                h += '<button type="button" class="btn btn-sm btn-outline-success so-accept" data-role="' + role + '"><i class="fas fa-check"></i> '
                    + $t.esc($t.tr('ACCEPT', X.pick.name)) + '</button>';
            }
            if (X.transfer) {
                const T = X.transfer;
                h += '<div class="so-transfer"><b><i class="fas fa-exchange-alt"></i> ' + $t.esc($t.tr('TR_TITLE')) + '</b><div>'
                    + $t.esc($t.tr('TR_TEXT', T.from.name, $t.num(T.shortMin), $t.num(T.sumMin))) + '</div><ul>';
                T.firms.forEach(function (f) {
                    h += '<li>' + $t.esc(f.name) + ' · ' + $t.esc(f.district || '') + ' · <span class="so-hz ' + f.hazard + '">' + $t.esc($t.hz(f.hazard)) + '</span> · '
                        + $t.num(f.monthly) + ' dk → <b>' + $t.esc(f.receiver.name) + '</b></li>';
                });
                h += '</ul>' + (T.enough ? '<div style="margin-top:6px">' + $t.esc($t.tr('TR_THEN', T.from.name)) + '</div>' : '<div style="color:#b91c1c">' + $t.esc($t.tr('TR_NOT_ENOUGH')) + '</div>')
                    + (T.enough ? '<button type="button" class="btn btn-sm btn-outline-warning so-accept" data-role="' + role + '"><i class="fas fa-check"></i> ' + $t.esc($t.tr('ACCEPT_TR')) + '</button>' : '')
                    + '</div>';
            }
            h += '</div>';
        });
        $('#result').html(h);
        $t.renderSession();
    },

    /** Deneme kabulü: seçilen kişinin boş kapasitesinden düşülür (yalnız bu sayfada) */
    accept: function (role) {
        const $t = this, L = $t.data.last, X = L.res.roles[role], e = $t.data.extra;
        if (X.pick) {
            e[X.pick.staffId] = (e[X.pick.staffId] || 0) + X.needMin;
            $t.data.accepted.push(L.name + ' · ' + $t.tr('ROLE_' + role) + ' → ' + X.pick.name);
        } else if (X.transfer && X.transfer.enough) {
            X.transfer.firms.forEach(function (f) { e[f.receiver.staffId] = (e[f.receiver.staffId] || 0) + f.monthly; });
            e[X.transfer.from.staffId] = (e[X.transfer.from.staffId] || 0) - X.transfer.sumMin + X.needMin;
            $t.data.accepted.push(L.name + ' · ' + $t.tr('ROLE_' + role) + ' → ' + X.transfer.from.name + ' (' + $t.tr('WITH_TR') + ')');
        }
        $('#result .so-accept[data-role="' + role + '"]').prop('disabled', true).text($t.tr('ACCEPTED'));
        $t.renderSession();
    },

    renderSession: function () {
        const $t = this;
        if (!$t.data.accepted.length) { $('#session').html('<i class="fas fa-info-circle"></i> ' + $t.esc($t.tr('SESSION_HINT'))); return; }
        $('#session').html('<b>' + $t.esc($t.tr('SESSION')) + '</b> ' + $t.data.accepted.map($t.esc).join(' · ')
            + ' <button type="button" class="btn btn-sm btn-light so-reset">' + $t.esc($t.tr('RESET')) + '</button>');
    },

    // ---------- Bekleyen öneriler ----------

    loadInbox: function (force) {
        const $t = $.DLNFrame;
        $.SHT.post(modulePath, 'getInbox', { FORCE: force ? 'Y' : 'N' }, function (r) {
            const o = r['resObject'] || {};
            $t.data.inbox = o;
            $('#inboxCount').text((o.open || []).length || '');
            $t.renderInbox();
            if (force) { $.fn.ntyi({ type: 'success', layout: 'topRight', text: $t.tr('RESCANNED') }); }
        });
    },

    renderInbox: function () {
        const $t = this, o = $t.data.inbox || {}, open = o.open || [];
        const ic = { NEED: 'fa-building', CLASS: 'fa-user-shield', OVERLOAD: 'fa-balance-scale-right' };
        if (!open.length) {
            $('#inbox').html('<div class="so-card so-off"><i class="fas fa-check-circle"></i>' + $t.esc($t.tr('INBOX_EMPTY')) + '</div>');
        } else {
            $('#inbox').html(open.map(function (s) {
                const p = s.PAYLOAD || {};
                let d = '';
                if (s.SUG_TYPE === 'NEED' || s.SUG_TYPE === 'CLASS') {
                    const R = p.r || {};
                    if (s.SUG_TYPE === 'CLASS') { d += $t.esc($t.tr('SUG_CLASS_NOW', p.current.name, p.current.uzmanClass || '-', (R.classes || []).join('/'))) + '<br>'; }
                    d += $t.esc($t.tr('SUG_NEED', $t.num(s.SUG_TYPE === 'CLASS' ? p.monthly : R.needMin), R.visit ? R.visit.label : '')) + '<ol>';
                    (R.candidates || []).slice(0, 3).forEach(function (c) {
                        d += '<li><b>' + $t.esc(c.name) + '</b>' + (c.uzmanClass ? ' (' + $t.esc(c.uzmanClass) + ')' : '') + ' · ' + $t.esc($t.tr('FREE', $t.num(c.freeMin)))
                            + (c.nearestKm != null ? ' · ' + $t.esc($t.tr('NEAR', String(c.nearestKm).replace('.', ','), c.nearestDistrict || '')) : '')
                            + (c.day ? ' · ' + $t.esc($t.tr('DAY', $t.DAYS[c.day])) : '')
                            + ' · <span class="so-why ' + (c.ok ? 'ok' : 'no') + '">' + $t.esc(c.ok ? $t.tr('WHY_OK') : (c.reason === 'CLASS' ? $t.tr('WHY_CLASS', c.uzmanClass || '-') : $t.tr('WHY_CAP', $t.num(c.freeMin), $t.num(R.needMin)))) + '</span></li>';
                    });
                    d += '</ol>';
                    if (R.transfer) {
                        d += '<div class="so-transfer"><b>' + $t.esc($t.tr('TR_TITLE')) + '</b><div>' + $t.esc($t.tr('TR_TEXT', R.transfer.from.name, $t.num(R.transfer.shortMin), $t.num(R.transfer.sumMin))) + '</div><ul>'
                            + R.transfer.firms.map(function (f) { return '<li>' + $t.esc(f.name) + ' · ' + $t.esc(f.district || '') + ' · ' + $t.num(f.monthly) + ' dk → <b>' + $t.esc(f.receiver.name) + '</b></li>'; }).join('')
                            + '</ul>' + (p.transferApplied
                                ? '<div class="so-why ok"><i class="fas fa-check"></i> ' + $t.esc(p.transferApplied.message) + '</div>'
                                : '<button type="button" class="btn btn-sm btn-primary" data-act="transfer"><i class="fas fa-exchange-alt"></i> ' + $t.esc($t.tr('DV_OPEN')) + '</button>')
                            + '</div>';
                    }
                } else if (s.SUG_TYPE === 'OVERLOAD') {
                    d += '<ol>' + (p.firms || []).map(function (f) {
                        return '<li><b>' + $t.esc(f.name) + '</b> · ' + $t.esc(f.district || '') + ' · <span class="so-hz ' + f.hazard + '">' + $t.esc($t.hz(f.hazard)) + '</span> · '
                            + $t.num(f.monthly) + ' dk · ' + $t.esc($t.tr('AFTER', f.loadAfter)) + (f.receiver ? ' → <b>' + $t.esc(f.receiver.name) + '</b>' : '') + '</li>';
                    }).join('') + '</ol>';
                }
                return '<div class="so-card so-sug" data-id="' + s.SUGGESTION_ID + '">'
                    + '<span class="so-sug-ic ' + s.SUG_TYPE + '"><i class="fas ' + ic[s.SUG_TYPE] + '"></i></span>'
                    + '<div><div class="so-sug-t">' + $t.esc(s.TITLE) + '</div><div class="so-sug-b">' + $t.esc(s.BODY || '') + '</div>'
                    + '<div class="so-sug-d">' + d + '</div>'
                    + '<div class="so-sug-meta">' + $t.esc($t.tr('SUG_SINCE', String(s.CREATED_AT).substr(0, 16))) + (s.UPDATED_AT ? ' · ' + $t.esc($t.tr('SUG_UPDATED', String(s.UPDATED_AT).substr(11, 5))) : '') + '</div></div>'
                    + '<div class="so-sug-act"><textarea maxlength="500" placeholder="' + $t.esc($t.tr('PH_NOTE')) + '"></textarea>'
                    + (s.SUG_TYPE === 'NEED'
                        ? '<button type="button" class="btn btn-sm btn-success" data-act="assign"><i class="fas fa-user-check"></i> ' + $t.esc($t.tr('D_ASSIGN')) + '</button>'
                        : '<button type="button" class="btn btn-sm btn-success" data-act="transfer"><i class="fas fa-exchange-alt"></i> ' + $t.esc($t.tr('DV_OPEN')) + '</button>')
                    + '<button type="button" class="btn btn-sm btn-light" data-dec="SNOOZED"><i class="far fa-clock"></i> ' + $t.esc($t.tr('D_SNOOZED')) + '</button>'
                    + '<button type="button" class="btn btn-sm btn-outline-danger" data-dec="REJECTED"><i class="fas fa-times"></i> ' + $t.esc($t.tr('D_REJECTED')) + '</button></div>'
                    + '<div class="so-assign" hidden></div></div>';
            }).join(''));
        }
        $t.renderPending();
        const pend = {};
        (o.pending || []).forEach(function (p) { pend[p.id] = true; });
        const other = (o.other || []).filter(function (s) { return !pend[s.SUGGESTION_ID]; });
        $('#inboxOther').html(other.length ? '<div class="so-other"><h3>' + $t.esc($t.tr('OTHER_TITLE')) + '</h3><ul>' + other.map(function (s) {
            return '<li><span class="so-st ' + s.STATUS + '">' + $t.esc($t.tr('ST_' + s.STATUS)) + '</span> ' + $t.esc(s.TITLE)
                + (s.DECISION_NOTE ? ' · “' + $t.esc(s.DECISION_NOTE) + '”' : '') + (s.SNOOZE_UNTIL ? ' · ' + $t.esc($t.tr('SNOOZE_UNTIL', String(s.SNOOZE_UNTIL).substr(0, 10))) : '') + '</li>';
        }).join('') + '</ul></div>' : '');
    },

    // ---------- Devir önerisi → devir (core/Sht/SuggestTransfer): firmalar + alıcı + tarih → önizle → devret ----------

    openTransfer: function ($card) {
        const $t = this;
        $.SHT.post(modulePath, 'getTransferDraft', { SUGGESTION_ID: $card.data('id') }, function (r) {
            const d = r['resObject'];
            const opts = function (sel) {
                return '<option value=""></option>' + d.receivers.map(function (c) {
                    return '<option value="' + c.staffId + '"' + (c.staffId === sel ? ' selected' : '') + '>' + $t.esc(c.name + (c.uzmanClass ? ' (' + c.uzmanClass + ')' : '')
                        + ' · ' + c.firms + ' firma') + '</option>';
                }).join('');
            };
            const rows = d.items.map(function (x) {
                return '<tr data-a="' + (x.assignId || '') + '"><td><input type="checkbox"' + (x.missing ? ' disabled' : (x.toStaffId ? ' checked' : '')) + '></td>'
                    + '<td><b>' + $t.esc(x.firm || '') + '</b><br><small>' + $t.esc(x.district || '') + ' · ' + $t.esc($t.hz(x.hazard)) + ' · ' + $t.num(x.monthly) + ' dk'
                    + (x.missing ? ' · <span class="so-why no">' + $t.esc($t.tr('DV_MISSING')) + '</span>' : '') + '</small></td>'
                    + '<td><select' + (x.missing ? ' disabled' : '') + '>' + opts(x.toStaffId) + '</select></td></tr>';
            }).join('');
            $card.find('.so-assign').html('<div class="so-dv">'
                + '<div class="so-cand-info" style="margin:0 0 8px">' + $t.esc($t.tr('DV_HELP', d.from.name)) + '</div>'
                + '<table class="so-dv-t"><thead><tr><th></th><th>' + $t.esc($t.tr('DV_FIRM')) + '</th><th>' + $t.esc($t.tr('DV_TO')) + '</th></tr></thead><tbody>' + rows + '</tbody></table>'
                + '<div class="row2" style="margin-top:8px"><div><label>' + $t.esc($t.tr('DV_NOTE')) + '</label><textarea name="note" rows="1" maxlength="500"></textarea></div>'
                + '<div><label>' + $t.esc($t.tr('DV_DATE')) + '</label><input type="date" name="date" value="' + $t.esc(d.date) + '"></div><div></div></div>'
                + '<div class="so-dv-pv"></div>'
                + '<div class="so-assign-act"><button type="button" class="btn btn-sm btn-light" data-dv="preview"><i class="fas fa-eye"></i> ' + $t.esc($t.tr('DV_PREVIEW')) + '</button>'
                + '<button type="button" class="btn btn-sm btn-success" data-dv="ok" disabled><i class="fas fa-exchange-alt"></i> ' + $t.esc($t.tr('DV_OK')) + '</button>'
                + '<button type="button" class="btn btn-sm btn-light" data-a="close">' + $t.esc($t.tr('A_CLOSE')) + '</button><small>' + $t.esc($t.tr('DV_HINT')) + '</small></div></div>')
                .prop('hidden', false);
        });
    },

    transferSend: function ($card, apply) {
        const $t = this, $dv = $card.find('.so-dv');
        const items = [];
        $dv.find('tbody tr').each(function () {
            const $r = $(this);
            if ($r.find('input[type=checkbox]').prop('checked') && $r.data('a') && $r.find('select').val()) {
                items.push({ assignId: Number($r.data('a')), toStaffId: Number($r.find('select').val()) });
            }
        });
        if (!items.length) { $.SHT.error($t.tr('DV_ERR_ITEMS')); return; }
        const data = { SUGGESTION_ID: $card.data('id'), ITEMS: JSON.stringify(items), DATE: $dv.find('input[name="date"]').val(), NOTE: $dv.find('textarea[name="note"]').val() };
        if (!apply) {
            $.SHT.post(modulePath, 'getTransferPreview', data, function (r) {
                const o = r['resObject'];
                $dv.find('.so-dv-pv').html('<div class="so-cand-info">' + $t.esc($t.tr('DV_PV', o.ok, o.visits, o.tasks, o.date.split('-').reverse().join('.'))) + '</div>'
                    + (o.since !== o.date ? '<div class="so-why no">' + $t.esc($t.tr('DV_PAST')) + '</div>' : '')
                    + '<ul>' + o.rows.map(function (x) {
                        return '<li>' + $t.esc(x.firm) + ' → <b>' + $t.esc(x.to) + '</b> · ' + $t.esc($t.tr('DV_ROW', x.visits, x.tasks))
                            + (x.error ? ' · <span class="so-why no">' + $t.esc(x.error) + '</span>' : '')
                            + (x.warn ? ' · <span class="so-why no">' + $t.esc(x.warn) + '</span>' : '')
                            + (x.started ? ' · ' + $t.esc($t.tr('DV_STARTED', x.started)) : '') + '</li>';
                    }).join('') + '</ul>');
                $dv.find('[data-dv="ok"]').prop('disabled', !o.ok);
            });
            return;
        }
        $.SHT.confirm('warning', $t.esc($t.tr('DV_CONFIRM', items.length, data.DATE.split('-').reverse().join('.'))), function () {
            $.SHT.post(modulePath, 'setTransferApply', data, function (r) {
                const o = r['resObject'];
                let msg = r['resMsg'];
                if (o.retimed) { msg += ' ' + $t.tr('DV_RETIMED', o.retimed); }
                if (o.skipped.length) { msg += ' ' + $t.tr('DV_SKIPPED', o.skipped.map(function (x) { return x.firm + ': ' + x.reason; }).join(' · ')); }
                $.fn.ntyi({ type: o.skipped.length ? 'warning' : 'success', layout: 'topRight', timeout: 12000, text: msg });
                $t.loadInbox(false);
            });
        });
    },

    // ---------- Firma önerisini ata (kişi + gün + başlangıç) → KATİP'te yapılacaklar ----------

    openAssign: function ($card) {
        const $t = this;
        $.SHT.post(modulePath, 'getDetail', { SUGGESTION_ID: $card.data('id') }, function (r) {
            const d = r['resObject'];
            $card.data('detail', d);
            const opt = function (c) {
                const tag = c.ok ? $t.tr('A_FIT') : (c.reason === 'CLASS' ? $t.tr('A_CLASS') : (c.reason === 'MORE' ? $t.tr('A_MORE') : $t.tr('A_CAP')));
                return '<option value="' + c.staffId + '">' + $t.esc(c.name + (c.uzmanClass ? ' (' + c.uzmanClass + ')' : '') + ' · ' + tag
                    + (c.nearestKm != null ? ' · ' + String(c.nearestKm).replace('.', ',') + ' km' : '')) + '</option>';
            };
            const days = (d.workDays || []).map(function (n) { return '<option value="' + n + '">' + $t.esc($t.DAYS[n]) + '</option>'; }).join('');
            const today = new Date(); const iso = today.getFullYear() + '-' + String(today.getMonth() + 1).padStart(2, '0') + '-' + String(today.getDate()).padStart(2, '0');
            const $a = $card.find('.so-assign').html(
                '<div class="so-cand-info" style="margin:0 0 8px">' + $t.esc($t.tr('A_NEED', $t.num(d.needMin), d.visit ? d.visit.label : '')) + '</div>'
                + (d.firm && !d.firm.sgk ? '<div class="so-why no" style="display:inline-block;margin-bottom:8px">' + $t.esc($t.tr('A_NOSGK')) + '</div>' : '')
                + '<div class="row2"><div><label>' + $t.esc($t.tr('A_STAFF')) + '</label><select name="staff">' + (d.candidates || []).map(opt).join('') + '</select></div>'
                + '<div><label>' + $t.esc($t.tr('A_DAY')) + '</label><select name="day">' + days + '</select></div>'
                + '<div><label>' + $t.esc($t.tr('A_START')) + '</label><input type="date" name="start" min="' + iso + '" value="' + $t.esc(d['default'].startDate) + '"></div></div>'
                + '<div class="so-cand-info"></div>'
                + '<div style="margin-top:8px"><label>' + $t.esc($t.tr('A_NOTE')) + '</label><textarea name="note" rows="1" maxlength="500"></textarea></div>'
                + '<div class="so-assign-act"><button type="button" class="btn btn-sm btn-success" data-a="ok"><i class="fas fa-check"></i> ' + $t.esc($t.tr('A_OK')) + '</button>'
                + '<button type="button" class="btn btn-sm btn-light" data-a="close">' + $t.esc($t.tr('A_CLOSE')) + '</button><small>' + $t.esc($t.tr('A_HINT')) + '</small></div>');
            if (d['default'].staffId) { $a.find('select[name="staff"]').val(String(d['default'].staffId)); }
            $t.candInfo($card, true);
            if (d['default'].day) { $a.find('select[name="day"]').val(String(d['default'].day)); }
            $a.prop('hidden', false);
        });
    },

    candInfo: function ($card, keepDay) {
        const $t = this, d = $card.data('detail') || {};
        const sid = Number($card.find('select[name="staff"]').val());
        const c = (d.candidates || []).find(function (x) { return x.staffId === sid; });
        if (!c) { return; }
        let txt = $t.tr('A_INFO', c.name, $t.num(c.freeMin), c.load != null ? '%' + c.load : '–');
        if (c.nearestKm != null) { txt += ' · ' + $t.tr('A_NEAR', String(c.nearestKm).replace('.', ','), c.nearestFirm || '', c.day ? $t.DAYS[c.day] : '–'); }
        if (d.visit && d.visit.daysPerWeek > 1) { txt += ' · ' + $t.tr('A_MULTI', d.visit.daysPerWeek); }
        $card.find('.so-assign .so-cand-info').last().text(txt);
        if (!keepDay && c.day) { $card.find('select[name="day"]').val(String(c.day)); }
    },

    sendAssign: function ($card) {
        const $t = this, $a = $card.find('.so-assign');
        $.SHT.post(modulePath, 'setAccept', {
            SUGGESTION_ID: $card.data('id'), STAFF_ID: $a.find('select[name="staff"]').val(), PLAN_DAY: $a.find('select[name="day"]').val(),
            START_DATE: $a.find('input[name="start"]').val(), NOTE: $a.find('textarea[name="note"]').val()
        }, function (r) {
            $.fn.ntyi({ type: 'success', layout: 'topRight', timeout: 8000, text: r['resMsg'] });
            $t.loadInbox(false);
        });
    },

    renderPending: function () {
        const $t = this, list = ($t.data.inbox || {}).pending || [];
        if (!list.length) { $('#pending').empty(); return; }
        const role = function (r) { return $t.tr('ROLE_' + r); };
        $('#pending').html('<div class="so-card so-pend"><h2><i class="fas fa-clipboard-check"></i> ' + $t.esc($t.tr('P_TITLE')) + ' <b class="so-count">' + list.length + '</b></h2>'
            + '<div class="so-sub">' + $t.esc($t.tr('P_SUB')) + '</div>'
            + list.map(function (p) {
                const start = p.startDate ? p.startDate.split('-').reverse().join('.') : '–';
                let h = '<div class="so-pend-row" data-id="' + p.id + '" data-firm="' + $t.esc(p.firm || p.title) + '" data-staff="' + $t.esc(p.staff) + '"><div>';
                if (p.transfer) {
                    h += '<div class="t"><i class="fas fa-exchange-alt"></i> ' + $t.esc(p.title) + '</div>'
                        + '<div class="ok"><i class="fas fa-calendar-check"></i> ' + $t.esc((p.applied && p.applied.message) || '') + ' · ' + $t.esc($t.tr('DV_WAIT')) + '</div>';
                } else {
                    h += '<div class="t">' + $t.esc(p.firm) + (p.sgk ? ' <small class="so-meta">SGK ' + $t.esc(p.sgk) + '</small>' : '') + '</div>'
                        + '<div class="m">' + $t.esc($t.tr('P_ROW', p.staff || '–', role(p.role), p.dayName || '–', start, $t.num(p.needMin))) + '</div>';
                }
                if (p.status === 'APPLIED' && !p.transfer) {
                    h += '<div class="ok"><i class="fas fa-calendar-check"></i> ' + $t.esc((p.applied && p.applied.message) || $t.tr('P_WAIT')) + ' · ' + $t.esc($t.tr('P_WAIT')) + '</div>';
                }
                if (p.katipNote) { h += '<div class="w"><i class="fas fa-exclamation-triangle"></i> ' + $t.esc(p.katipNote) + '</div>'; }
                h += '</div><div class="a">';
                if (p.status === 'ACCEPTED') {
                    h += '<button type="button" class="btn btn-sm btn-primary" data-p="done"><i class="fas fa-check-double"></i> ' + $t.esc($t.tr('P_DONE')) + '</button>'
                       + '<button type="button" class="btn btn-sm btn-light" data-p="reopen">' + $t.esc($t.tr('P_REOPEN')) + '</button>';
                } else {
                    h += '<button type="button" class="btn btn-sm btn-outline-danger" data-p="withdraw"><i class="fas fa-undo"></i> ' + $t.esc($t.tr('P_WITHDRAW')) + '</button>';
                }
                return h + '</div></div>';
            }).join('') + '</div>');
    },

    pendingAct: function ($row, act) {
        const $t = this, id = $row.data('id');
        const done = function (r) { $.fn.ntyi({ type: 'success', layout: 'topRight', timeout: 10000, text: r['resMsg'] }); $t.loadInbox(false); };
        if (act === 'done') {
            $.SHT.confirm('information', $t.esc($t.tr('P_CONFIRM_DONE', $row.data('firm'), $row.data('staff'))).replace(/\n/g, '<br>'), function () {
                $.SHT.post(modulePath, 'setKatipDone', { SUGGESTION_ID: id }, done);
            });
        } else if (act === 'reopen') {
            $.SHT.post(modulePath, 'setReopen', { SUGGESTION_ID: id }, done);
        } else {
            $.SHT.confirm('warning', $t.esc($t.tr('P_CONFIRM_WITHDRAW')), function () {
                const note = window.prompt($t.tr('P_WITHDRAW_NOTE'), '') || '';
                $.SHT.post(modulePath, 'setWithdraw', { SUGGESTION_ID: id, NOTE: note }, done);
            });
        }
    },

    decide: function ($card, dec) {
        const $t = this;
        const note = $card.find('textarea').val();
        if (dec === 'REJECTED' && String(note || '').trim().length < 3) {
            $.fn.ntyi({ type: 'warning', layout: 'topRight', text: $t.tr('ERR_NOTE') });
            $card.find('textarea').trigger('focus');
            return;
        }
        $.SHT.post(modulePath, 'setDecision', { SUGGESTION_ID: $card.data('id'), DECISION: dec, NOTE: note }, function (r) {
            $.fn.ntyi({ type: 'success', layout: 'topRight', text: r['resMsg'] });
            $t.loadInbox(false);
        });
    },

    loadEff: function () {
        const $t = $.DLNFrame;
        $.SHT.post(modulePath, 'getEfficiency', {}, function (r) {
            $t.data.effLoaded = true;
            const rows = (r['resObject'] || {}).rows || [];
            if (!rows.length) { $('#eff').html('<div class="so-card so-off"><i class="fas fa-check-circle"></i>' + $t.esc($t.tr('EFF_NONE')) + '</div>'); return; }
            $('#eff').html(rows.map(function (e) {
                const col = e.overloaded ? '#dc2626' : (e.load >= 85 ? '#f59e0b' : '#16a34a');
                let h = '<div class="so-card" style="margin-bottom:14px"><div class="so-eff-head"><h2 style="margin:0"><i class="fas fa-hard-hat"></i> '
                    + $t.esc(e.name) + ' <small>(A)</small></h2>'
                    + '<div class="so-load"><span style="width:' + Math.min(100, e.load || 0) + '%;background:' + col + '"></span></div>'
                    + '<span>' + $t.esc($t.tr('EFF_LOAD', e.load, $t.num(e.freeMin))) + '</span>'
                    + (e.overloaded ? '<span class="so-why no">' + $t.esc($t.tr('EFF_FULL')) + '</span>' : '') + '</div>'
                    + '<div class="so-sub" style="color:#64748b;margin-bottom:8px">' + $t.esc($t.tr('EFF_SUB')) + '</div>'
                    + '<table class="so-tbl"><thead><tr><th>#</th><th>' + $t.esc($t.tr('T_FIRM')) + '</th><th>' + $t.esc($t.tr('T_DISTRICT')) + '</th><th>'
                    + $t.esc($t.tr('T_HAZARD')) + '</th><th class="n">' + $t.esc($t.tr('T_MIN')) + '</th><th class="n">' + $t.esc($t.tr('T_FAR')) + '</th><th class="n">'
                    + $t.esc($t.tr('T_CUM')) + '</th><th class="n">' + $t.esc($t.tr('T_AFTER')) + '</th><th>' + $t.esc($t.tr('T_VERDICT')) + '</th><th>'
                    + $t.esc($t.tr('T_RECEIVER')) + '</th></tr></thead><tbody>';
                const order = e.transferable.concat(e.firms.filter(function (f) { return f.verdict !== 'TO_B'; }));
                order.forEach(function (f, i) {
                    const to = f.verdict === 'TO_B';
                    h += '<tr><td>' + (to ? i + 1 : '') + '</td><td>' + $t.esc(f.name) + '</td><td>' + $t.esc(f.district || '') + '</td>'
                        + '<td><span class="so-hz ' + f.hazard + '">' + $t.esc($t.hz(f.hazard)) + '</span></td>'
                        + '<td class="n">' + $t.num(f.monthly) + '</td><td class="n">' + (f.fromCenterKm != null ? String(f.fromCenterKm).replace('.', ',') : '–') + '</td>'
                        + '<td class="n">' + (to ? $t.num(f.cumMin) : '') + '</td><td class="n">' + (to && f.loadAfter != null ? '%' + f.loadAfter : '') + '</td>'
                        + '<td><span class="so-chip ' + f.verdict + '">' + $t.esc($t.tr('V_' + f.verdict)) + '</span></td>'
                        + '<td>' + (to && f.receiver ? $t.esc(f.receiver.name) + ' <small class="so-meta">(' + $t.esc(f.receiver.uzmanClass || '') + ', ' + $t.esc($t.tr('FREE', $t.num(f.receiver.freeMin))) + ')</small>' : '') + '</td></tr>';
                });
                return h + '</tbody></table></div>';
            }).join(''));
        });
    }
};
