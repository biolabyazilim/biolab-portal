/**
 * Stok Kontrol — Özet
 *
 * - Altı blok ayrı isteklerle paralel gelir (getOrders, getNegatives, getDateIssues, getCounts, getExpiry); biri yavaşsa diğerleri beklemez.
 * - Üst kutular blok sayılarını gösterir; tıklayınca ilgili bloğa iner. Ayrıntı için her bloktan ilgili ekran açılır.
 * - Miktarlar 2. birim (kit / paket) varsa onunla gösterilir. Hiçbir kayıt değiştirilmez.
 */
// Proxy klasörüne (public/lib/php/proxy) göre ekran PHP'sinin yolu. proxyPath lib.js'te site kökünden tanımlı.
const modulePath = 'app=../../../apps/biolab-inventory-management/dashboard/php/invDashboard-1.0.0@';

$(document).ready(function () {
    $.DLNFrame.init();
    if(workInFrame){
        $.DLN.LangManager.loadLanguageResource(['general.json','inv_dashboard/invDashboard-1.0.0.json']);
    }else {
        $.DLN.loginManager.checkLoginTimer($.DLN.loginManager, function () {
            $.DLN.LangManager.loadLanguageResource(['general.json','inv_dashboard/invDashboard-1.0.0.json']);
        });
    }
});

$.DLNFrame = {
    data: {
        lang: null,
        pending: 0
    },
    opt: {
        unitNames: { AD: 'adet', KT: 'kit', PK: 'paket', KU: 'kutu', KL: 'koli', LT: 'lt', ML: 'ml', GR: 'gr', KG: 'kg', TK: 'takım', SE: 'set', RL: 'rulo' },
        cause: {
            DATE:  ['db-badge-excess', 'Tarihi hatalı fiş', 'Aynı malzeme ve depoda tarihi hatalı fiş var (Tarih kontrolü)'],
            NO_IN: ['db-badge-danger', 'Giriş yok', 'Bu depoya giriş fişi kesilmeden çıkış yapılmış'],
            MORE:  ['db-badge-warn', 'Fazla çıkış', 'Giriş var ama çıkış fazla girilmiş ya da giriş eksik']
        },
        reason: {
            DOC_YEAR:      ['db-badge-danger', 'Yıl yanlış'],
            OUT_OF_PERIOD: ['db-badge-warn', 'Dönem dışı'],
            FUTURE:        ['db-badge-warn', 'İleri tarih']
        }
    },

    init: function () {
        $.DLNFrame.setEvent();
    },

    setEvent: function () {
        const $t = $.DLNFrame;
        $('body').off('langLoaded.lang').on('langLoaded.lang', function () {
            $t.data.lang = getLangDatas() || {};
            $.DLN.LangManager.setLanguageTemplate($(document));
            $t.loadAll();
        });
        $('#tiles').on('click', '.db-tile', function () {
            const box = $('#box-' + $(this).data('go'));
            $('html, body').stop().animate({ scrollTop: Math.max(0, box.offset().top - 12) }, 300);
            box.addClass('is-flash');
            setTimeout(function () { box.removeClass('is-flash'); }, 1200);
        });
        $('#btnRefresh').on('click', $t.loadAll);
    },

    /* ---------- Yükleme ---------- */

    loadAll: function () {
        const $t = $.DLNFrame;
        $('#btnRefresh').addClass('is-busy').prop('disabled', true);
        $('.db-body').html('<div class="db-msg">Yükleniyor…</div>');
        $('#tiles b').text('—');
        $('#tiles .db-tile').removeClass('is-hot');
        $t.data.pending = 5;
        $t.get('getOrders', $t.renderOrders, ['urgent', 'late']);
        $t.get('getNegatives', $t.renderNegatives, ['negative']);
        $t.get('getDateIssues', $t.renderDates, ['dates']);
        $t.get('getCounts', $t.renderCounts, ['counts']);
        $t.get('getExpiry', $t.renderExpiry, ['expiry']);
    },

    // Bir blok isteği; hata olursa yalnız o bloğa yazılır, mesaj noty ile
    get: function (query, render, boxes) {
        const $t = $.DLNFrame;
        $.ajax({
            url: proxyPath + modulePath + query,
            type: 'POST',
            dataType: 'json',
            success: function (result) {
                if (result && result['resCode'] === 0) {
                    render(result['resObject']);
                } else {
                    $t.failBoxes(boxes, (result && result['resMsg']) || 'Okunamadı.');
                }
            },
            error: function () { $t.failBoxes(boxes, 'Sunucuya ulaşılamadı.'); },
            complete: function () {
                if (--$t.data.pending <= 0) {
                    $('#btnRefresh').removeClass('is-busy').prop('disabled', false);
                    $('#readAt').text('Okunma ' + moment().format('DD.MM.YYYY HH:mm'));
                }
            }
        });
    },

    failBoxes: function (boxes, msg) {
        $.fn.ntyi({ type: 'error', layout: 'topRight', text: msg });
        boxes.forEach(function (b) { $('#box-' + b + ' .db-body').html('<div class="db-msg">' + $.DLNFrame.esc(msg) + '</div>'); });
    },

    tile: function (go, n, text) {
        const $tile = $('#tiles .db-tile[data-go="' + go + '"]');
        $tile.find('b').text(text !== undefined ? text : $.DLNFrame.num(n, 0));
        $tile.toggleClass('is-hot', n > 0);
    },

    // Basit tablo: başlıklar [etiket, sağa yaslı mı], satırlar hazır HTML hücreleri
    table: function (heads, rows) {
        let h = '<table class="db-table"><thead><tr>';
        heads.forEach(function (c) { h += '<th' + (c[1] ? ' class="r"' : '') + '>' + c[0] + '</th>'; });
        h += '</tr></thead><tbody>';
        rows.forEach(function (r) {
            h += '<tr>';
            r.forEach(function (cell, i) { h += '<td' + (heads[i][1] ? ' class="r"' : '') + '>' + cell + '</td>'; });
            h += '</tr>';
        });
        return h + '</tbody></table>';
    },

    msg: function (text, ok) { return '<div class="db-msg' + (ok ? ' is-ok' : '') + '">' + (ok ? '<i class="fas fa-check-circle"></i> ' : '') + text + '</div>'; },

    /* ---------- Bloklar ---------- */

    renderOrders: function (o) {
        const $t = $.DLNFrame;
        const c = o['counts'] || {};
        $t.tile('urgent', c['URGENT'] || 0);
        $t.tile('late', c['LATE'] || 0);

        const urgent = o['urgent'] || [];
        $('#box-urgent .db-body').html(!urgent.length ? $t.msg('Acil sipariş yok.', true)
            : $t.table([['Malzeme'], ['Elde', 1], ['Yolda', 1], ['Aylık', 1], ['Yeter', 1], ['Öneri', 1]], urgent.map(function (r) {
                return [$t.name(r), $t.qty(r['onHand'], r), $t.qty(r['onWay'], r), $t.qty(r['monthly'], r),
                        r['coverDays'] === null || r['coverDays'] === undefined ? '—' : '<span class="db-neg">' + Math.round(r['coverDays']) + ' gün</span>',
                        Number(r['suggest']) > 0 ? '<b>~' + $t.qty(r['suggest'], r, true) + '</b>' : '—'];
            })) + $t.more(c['URGENT'], urgent.length));

        const late = o['late'] || [];
        $('#box-late .db-body').html(!late.length ? $t.msg('Gecikmiş sipariş yok.', true)
            : $t.table([['Malzeme'], ['Elde', 1], ['Yolda', 1], ['Son tedarikçi']], late.map(function (r) {
                const sup = r['supplierName'] || r['supplierCode'] || '';
                return [$t.name(r), $t.qty(r['onHand'], r), $t.qty(r['onWay'], r),
                        '<span class="db-sub db-name" style="display:block;max-width:200px" title="' + $t.esc(sup) + '">' + ($t.esc(sup) || '—') + '</span>'];
            })) + $t.more(c['LATE'], late.length));
    },

    renderNegatives: function (rows) {
        const $t = $.DLNFrame;
        $t.tile('negative', rows.length);
        $('#box-negative .db-body').html(!rows.length ? $t.msg('Eksi bakiyeli malzeme yok.', true)
            : $t.table([['Depo'], ['Malzeme'], ['Bakiye', 1], ['Olası neden'], ['Son çıkış']], rows.map(function (r) {
                const c = $t.opt.cause[r['cause']] || ['db-badge-wait', r['cause'], ''];
                return [$t.depot(r), $t.name(r, true), '<span class="db-neg">' + $t.num(r['balance'], 3) + ' ' + $t.esc(r['unit1'] || '') + '</span>',
                        '<span class="db-badge ' + c[0] + '" title="' + $t.esc(c[2]) + '">' + c[1] + '</span>',
                        (r['lastOut'] ? $t.date(r['lastOut']) : '—') + (r['lastDoc'] ? '<div class="db-sub db-mono">' + $t.esc(r['lastDoc']) + '</div>' : (r['lastOut'] ? '<div class="db-sub">sayım fişi</div>' : ''))];
            })));
    },

    renderDates: function (rows) {
        const $t = $.DLNFrame;
        const docs = {};
        rows.forEach(function (r) { docs[r['docNo']] = true; });
        $t.tile('dates', Object.keys(docs).length);
        $('#box-dates .db-body').html(!rows.length ? $t.msg('Tarihi hatalı fiş yok.', true)
            : $t.table([['Fiş'], ['Sorun'], ['Depo'], ['Malzeme'], ['Miktar', 1], ['Netsis', 1], ['Raporda', 1]], rows.map(function (r) {
                const b = $t.opt.reason[r['reason']] || ['db-badge-wait', r['reason']];
                const rep = Number(r['reportBalance']);
                return ['<span class="db-mono">' + $t.esc(r['docNo']) + '</span><div class="db-sub">' + $t.date(r['moveDate']) + '</div>',
                        '<span class="db-badge ' + b[0] + '">' + b[1] + '</span>', $t.depot(r), $t.name(r, true),
                        (r['inOut'] === 'G' ? '+' : '−') + $t.num(r['qty'], 3), $t.num(r['balance'], 3),
                        '<span class="' + (rep < 0 ? 'db-neg' : 'db-sub') + '">' + $t.num(rep, 3) + '</span>'];
            })));
    },

    renderCounts: function (o) {
        const $t = $.DLNFrame;
        const depots = o['depots'] || [];
        const big = depots.reduce(function (s, d) { return s + d['BIG']; }, 0);
        $t.tile('counts', big);
        if (o['session']) { $('#countSub').text(o['session']['text']); }
        $('#box-counts .db-body').html(!depots.length ? $t.msg('Sayım bulunamadı.')
            : '<div class="db-why">' + $t.esc(o['session'] ? o['session']['text'] : '') + ' · büyük farkı çok olan depo önce</div>'
              + $t.table([['Depo'], ['Büyük fark', 1], ['Eksik', 1], ['Fazla', 1], ['Fark yok', 1], ['Fişte yok', 1]], depots.slice(0, 12).map(function (d) {
                  return [$t.depot(d), d['BIG'] ? '<span class="db-neg">' + d['BIG'] + '</span>' : '<span class="db-sub">0</span>',
                          d['SHORT'], d['OVER'], d['ZERO'], d['NOT_COUNTED']];
              })) + $t.more(depots.length, Math.min(12, depots.length), 'depo'));
    },

    renderExpiry: function (rows) {
        const $t = $.DLNFrame;
        const past = rows.filter(function (r) { return Number(r['daysLeft']) < 0; }).length;
        $t.tile('expiry', rows.length, past + ' / ' + (rows.length - past));
        $('#box-expiry .db-body').html(!rows.length ? $t.msg('30 gün içinde SKT\'si dolan lot yok.', true)
            : $t.table([['Malzeme'], ['Lot'], ['Depo'], ['SKT'], ['Kalan', 1], ['Bakiye', 1]], rows.slice(0, 15).map(function (r) {
                const d = Number(r['daysLeft']);
                return [$t.name(r, true), '<span class="db-mono">' + $t.esc(r['lotNo']) + '</span>', $t.depot(r), $t.date(r['expiryDate']),
                        '<span class="db-badge ' + (d < 0 ? 'db-badge-danger' : 'db-badge-warn') + '">' + (d < 0 ? Math.abs(d) + ' gün geçti' : d + ' gün') + '</span>',
                        $t.num(r['balance'], 3) + ' <span class="db-sub">' + $t.esc(r['unit1'] || '') + '</span>'];
            })) + $t.more(rows.length, Math.min(15, rows.length), 'lot'));
    },

    /* ---------- Biçim ---------- */

    // "Toplam n, ilk k gösteriliyor"
    more: function (total, shown, what) {
        return Number(total) > shown ? '<div class="db-why" style="border:0;border-top:1px solid var(--db-line)">Toplam ' + $.DLNFrame.num(Number(total), 0) + ' ' + (what || 'malzeme')
            + ', ilk ' + shown + ' gösteriliyor.</div>' : '';
    },
    name: function (r, plain) {
        const $t = $.DLNFrame;
        const link = '../order_check/orderCheck-1.0.0.html?STOCK_CODE=' + encodeURIComponent(r['stockCode']);
        return '<div class="db-name" title="' + $t.esc(r['stockName']) + '">' + (plain ? $t.esc(r['stockName'])
               : '<a href="' + link + '" target="_blank" rel="noopener">' + $t.esc(r['stockName']) + '</a>')
               + '</div><div class="db-sub db-mono">' + $t.esc(r['stockCode']) + '</div>';
    },
    depot: function (r) {
        return '<span class="db-mono">' + $.DLNFrame.esc(r['depot']) + '</span>' + (r['depotName'] ? '<div class="db-sub">' + $.DLNFrame.esc(r['depotName']) + '</div>' : '');
    },
    // Miktar 2. birim varsa onunla (ceil: öneri yukarı yuvarlanır)
    qty: function (q, r, ceil) {
        const $t = $.DLNFrame;
        if (!(Number(q) > 0)) { return '<span class="db-sub">—</span>'; }
        let v = r['perUnit2'] ? Number(q) / r['perUnit2'] : Number(q);
        v = ceil ? Math.ceil(v) : (Math.abs(v) < 10 && !Number.isInteger(v) ? Math.round(v * 10) / 10 : Math.round(v));
        return $t.num(v, 1) + ' ' + $t.esc($t.opt.unitNames[r['perUnit2'] ? r['unit2'] : r['unit1']] || (r['perUnit2'] ? r['unit2'] : r['unit1'] || '').toLowerCase());
    },
    date: function (v) { return v ? moment(v, 'YYYY-MM-DD HH:mm:ss').format('DD.MM.YYYY') : '—'; },
    num: function (n, digits) { n = Number(n); return isFinite(n) ? n.toLocaleString('tr-TR', { minimumFractionDigits: 0, maximumFractionDigits: digits }) : ''; },
    esc: function (v) { return $('<span>').text(v === null || v === undefined ? '' : v).html(); }
};
