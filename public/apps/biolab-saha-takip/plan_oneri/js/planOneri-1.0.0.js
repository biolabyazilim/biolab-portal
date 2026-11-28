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
                            + '</ul></div>';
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
                    + '<button type="button" class="btn btn-sm btn-success" data-dec="ACCEPTED"><i class="fas fa-check"></i> ' + $t.esc($t.tr('D_ACCEPTED')) + '</button>'
                    + '<button type="button" class="btn btn-sm btn-light" data-dec="SNOOZED"><i class="far fa-clock"></i> ' + $t.esc($t.tr('D_SNOOZED')) + '</button>'
                    + '<button type="button" class="btn btn-sm btn-outline-danger" data-dec="REJECTED"><i class="fas fa-times"></i> ' + $t.esc($t.tr('D_REJECTED')) + '</button></div></div>';
            }).join(''));
        }
        const other = o.other || [];
        $('#inboxOther').html(other.length ? '<div class="so-other"><h3>' + $t.esc($t.tr('OTHER_TITLE')) + '</h3><ul>' + other.map(function (s) {
            return '<li><span class="so-st ' + s.STATUS + '">' + $t.esc($t.tr('ST_' + s.STATUS)) + '</span> ' + $t.esc(s.TITLE)
                + (s.DECISION_NOTE ? ' · “' + $t.esc(s.DECISION_NOTE) + '”' : '') + (s.SNOOZE_UNTIL ? ' · ' + $t.esc($t.tr('SNOOZE_UNTIL', String(s.SNOOZE_UNTIL).substr(0, 10))) : '') + '</li>';
        }).join('') + '</ul></div>' : '');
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
