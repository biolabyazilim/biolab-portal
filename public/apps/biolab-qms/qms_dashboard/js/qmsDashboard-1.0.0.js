/**
 * Biolab QMS — Kalite Paneli
 *
 * - "Bana düşenler" (her rol): imzamı bekleyenler, okuma onayımı bekleyenler, son doldurduğum formlar (getMine).
 *   Satıra tıklamak ilgili ekranı kabukta açar (window.parent.hbOpenPage; kabuk yoksa aynı pencerede). Kullanıcının
 *   rolünde olmayan ekran bağlantı olmaz (sunucu erişilebilir ekranları "screens" ile bildirir).
 * - Şirket geneli (yalnızca kalite / denetçi / sistem yöneticisi; sunucu diğer rollere veri vermez): KPI kartları,
 *   Chart.js 3 grafikleri ve tablolar tek getDashboard isteğinden (aynı anın verisi). Departman / lokasyon süzgeci.
 * - Anlık takip: 30 sn'de bir sessizce yenilenir (ekran kilitlenmez, hata penceresi açılmaz; durum göstergesi kırmızıya
 *   döner). Sekme gizliyken zamanlayıcı durur, görünür olunca süresi dolmuşsa hemen yenilenir. Son güncelleme saati
 *   sunucu saatidir. Değişen KPI kartı kısa süre sarı vurgulanır ve farkı (+/-) gösterilir. Grafikler yeniden
 *   kurulmaz, verisi güncellenir (titreme olmaz). Aynı anda iki yenileme çalışmaz.
 * Sunucu tarafı: php/qmsDashboard-1.0.0.php (metrikler core/Qms/DashboardMetrics.php)
 */
// Proxy klasörüne (public/lib/php/proxy) göre ekran PHP'sinin yolu. proxyPath lib.js'te site kökünden tanımlı.
const modulePath = 'app=../../../apps/biolab-qms/qms_dashboard/php/qmsDashboard-1.0.0@';

$(document).ready(function () {
    $.DLNFrame.init();
    if(workInFrame){
        $.DLN.LangManager.loadLanguageResource(['general.json','qms_dashboard/qmsDashboard-1.0.0.json']);
    }else {
        $.DLN.loginManager.checkLoginTimer($.DLN.loginManager, function () {
            $.DLN.LangManager.loadLanguageResource(['general.json','qms_dashboard/qmsDashboard-1.0.0.json']);
        });
    }
});

$.DLNFrame = {
    opt:{
        interval: 30000,   // anlık takip: yenileme aralığı (ms)
        idleMs: 300000,    // bu süre fare/klavye hareketi olmazsa yenileme durur; QMS oturumu işlemsizlikte kapanabilsin
        flashMs: 2400,     // değişen KPI vurgusu
        color:{ blue:'#2e90fa', navy:'#1d4ed8', green:'#17b26a', orange:'#f79009', red:'#d92d20', gray:'#98a2b3',
                grid:'rgba(16,24,40,.06)', ink:'#344054' }
    },
    data:{
        lang:null,
        canCompany:false,
        screens:{},        // erişilebilen ekranlar: anahtar → yol (getMine)
        filtersReady:false, // süzgeç select2'leri bir kez kurulur (yalnızca şirket geneli görenlerde)
        kpi:null,          // önceki KPI değerleri (değişeni vurgulamak için)
        charts:{},
        rows:{},           // grafiklerin satırları (ipuçları güncel veriyi buradan okur; grafik yeniden kurulmaz)
        timer:null,
        busy:false,
        lastAt:0,          // son başarılı yenileme (istemci saati, ms)
        lastInput:Date.now(), // son kullanıcı etkileşimi (ms)
        state:'on'         // on | paused | idle | error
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
            $t.chartDefaults();
            $t.setLive('on');
            $t.refresh(true);
        });

        $('#btnRefresh').click(function () { $t.refresh(true); });
        $('#btnAckExcel').click(function () { $t.ackExcel(); });
        $('#DEPARTMENT_ID, #LOCATION_ID').on('change', function () {
            $d.kpi = null;   // süzgeç değişince fark vurgusu anlamsız
            $t.refresh(true);
        });

        // Satır / kart tıklaması: ilgili ekran
        $(document).on('click', '[data-screen]', function () {
            $t.openScreen($(this).data('screen'));
        });

        // Kullanıcı etkileşimi: boşta kalınca durmuş yenileme hemen kaldığı yerden devam eder
        $(document).on('mousemove keydown mousedown wheel touchstart', function () {
            $d.lastInput = Date.now();
            if ($d.state === 'idle' && !document.hidden) { $t.refresh(false); }
        });

        // Sekme gizliyken yenileme durur; görünür olunca süresi dolmuşsa hemen yenilenir
        document.addEventListener('visibilitychange', function () {
            if (document.hidden) {
                clearTimeout($d.timer);
                $d.timer = null;
                $t.setLive('paused');
            } else if (($d.lastInput = Date.now()) && Date.now() - $d.lastAt >= $t.opt.interval) {
                $t.refresh(false);
            } else {
                $t.setLive($d.state === 'paused' ? 'on' : $d.state);
                $t.schedule($t.opt.interval - (Date.now() - $d.lastAt));
            }
        });
    },

    /* ---------------- Yenileme döngüsü ---------------- */

    schedule: function (ms) {
        const $t = $.DLNFrame;
        clearTimeout($t.data.timer);
        $t.data.timer = document.hidden ? null : setTimeout(function () {
            if (Date.now() - $t.data.lastInput >= $t.opt.idleMs) {
                $t.data.timer = null;
                $t.setLive('idle');   // istek atılmaz: oturum zaman aşımı çalışır
                return;
            }
            $t.refresh(false);
        }, ms);
    },

    // loud: ilk açılış, Yenile düğmesi, süzgeç (ekran kilitlenir, hata penceresi açılır); değilse sessiz
    refresh: function (loud) {
        const $t = $.DLNFrame;
        const $d = $t.data;
        if ($d.busy) { return; }
        $d.busy = true;
        clearTimeout($d.timer);
        if (loud) { $('.frame-block').blk(); }

        const done = function (ok, msg, serverTime) {
            $d.busy = false;
            if (loud) { $('.frame-block').ublk(); }
            if (ok) {
                $d.lastAt = Date.now();
                $t.setLive(document.hidden ? 'paused' : 'on', serverTime);
            } else {
                $t.setLive('error');
                if (loud) { $t.showError(msg); }
            }
            $t.schedule($t.opt.interval);
        };

        $t.request('getMine', {}, function (mine) {
            const o = mine['resObject'] || {};
            $d.canCompany = !!o.canCompany;
            $d.screens = o.screens || {};
            $t.renderMine(o);
            $('#companyPanel, #filterBox, #filterBoxLoc').prop('hidden', !$d.canCompany);
            $('#mineOnlyInfo').prop('hidden', $d.canCompany);
            if (!$d.canCompany) {
                done(true, null, o.serverTime);
                return;
            }
            if (!$d.filtersReady) {
                $d.filtersReady = true;
                $t.initDEPARTMENT_ID();
                $t.initLOCATION_ID();
            }
            $t.request('getDashboard', {
                DEPARTMENT_ID: $('#DEPARTMENT_ID').val() || '',
                LOCATION_ID: $('#LOCATION_ID').val() || ''
            }, function (dash) {
                const r = dash['resObject'] || {};
                $t.renderKpis(r.kpi, r.limits || {});
                $t.renderCharts(r.charts, r.limits || {});
                $t.renderTables(r.tables);
                done(true, null, r.serverTime);
            }, function (msg) { done(false, msg); });
        }, function (msg) { done(false, msg); });
    },

    setLive: function (state, serverTime) {
        const $d = $.DLNFrame.data;
        const L = $d.lang;
        $d.state = state;
        const $live = $('#liveState').toggleClass('is-paused', state === 'paused' || state === 'idle').toggleClass('is-error', state === 'error');
        let text = L[{ paused:'LIVE_PAUSED', idle:'LIVE_IDLE', error:'LIVE_ERROR' }[state] || 'LIVE_ON'];
        if (serverTime) { $live.data('time', serverTime); }
        if ($live.data('time')) { text += ' · ' + $.DLNFrame.fmt(L['LAST_UPDATE'], $live.data('time')); }
        $live.find('.js-live-text').text(text);
    },

    /* ---------------- Bana düşenler ---------------- */

    renderMine: function (o) {
        const $t = $.DLNFrame;
        const L = $t.data.lang;
        const R = function (role) { return L['ROLE_' + role] || role; };

        $t.mineList('#mineSign', '#mineSignCount', o.signatures || [], o.signCount || 0, L['MINE_SIGN_EMPTY'], 'sign', function (s) {
            return [$t.docText(s, s.revisionNo), R(s.signRole) + ' · ' + (s.days > 0 ? $t.fmt(L['DAYS'], s.days) : L['TODAY']), s.days >= 3 ? 'warn' : null];
        });
        $t.mineList('#mineAck', '#mineAckCount', o.acks || [], o.ackCount || 0, L['MINE_ACK_EMPTY'], 'myDocs', function (a) {
            return [$t.docText(a, a.revisionNo), (a.docTypeName || '') + ' · ' + (a.effectiveDate || ''), a.days >= 7 ? 'warn' : null];
        });
        $t.mineList('#mineNc', '#mineNcCount', o.ncs || [], o.ncCount || 0, L['MINE_NC_EMPTY'], 'nc', function (n) {
            return [n.ncNo + ' · ' + n.title, L[n.kind === 'ACTION' ? 'MINE_NC_ACTION' : 'MINE_NC_OWNER'] + (n.dueDate ? ' · ' + L['MINE_NC_DUE'] + ': ' + n.dueDate.split('-').reverse().join('.') : ''), n.late ? 'warn' : null];
        });
        const recs = o.records || [];
        $t.mineList('#mineRec', '#mineRecCount', recs, recs.length, L['MINE_RECORDS_EMPTY'], 'record', function (f) {
            return [$t.docText(f, f.revisionNo), f.filledAt + ' · ' + L[f.fillMethod === 'UPLOAD' ? 'SER_UPLOAD' : 'SER_SCREEN']
                + (f.recordTitle ? ' · ' + f.recordTitle : ''), null];
        }, true);
    },

    // rowFn → [başlık, alt satır, vurgu]; total: listeden fazlası varsa "+n tane daha"; plainCount: sayaç vurgulanmaz
    mineList: function (listSel, countSel, rows, total, emptyText, screen, rowFn, plainCount) {
        const $t = $.DLNFrame;
        const L = $t.data.lang;
        const url = $t.data.screens[screen];
        $(countSel).text(total).toggleClass('is-hot', !plainCount && total > 0);
        const $ul = $(listSel).empty();
        if (!rows.length) {
            $ul.append($('<li class="qd-more">').text(emptyText));
            return;
        }
        rows.forEach(function (row) {
            const p = rowFn(row);
            const $li = $('<li>').append($('<span class="qd-mine-main">').append($('<b>').text(p[0]), $('<span class="sub">').text(p[1])));
            if (p[2]) { $li.append($('<span class="qd-badge qd-badge-warn">').html('<i class="fas fa-clock"></i>')); }
            if (url) {
                $li.addClass('is-link').attr({ 'data-screen': screen, title: L['MINE_OPEN'] })
                    .append($('<i class="fas fa-chevron-right text-muted">'));
            }
            $ul.append($li);
        });
        if (total > rows.length) {
            $ul.append($('<li class="qd-more">').text($t.fmt(L['MINE_MORE'], total - rows.length)));
        }
    },

    /* ---------------- Süzgeçler ---------------- */

    // Departman süzgeci; boş: bütün departmanlar
    initDEPARTMENT_ID: function () {
        const $t = $.DLNFrame;
        $('#DEPARTMENT_ID').slb({
            field:{
                value:'departmentId',
                text:'departmentName',
                disabledFL:'activeFl'
            },
            select2:{
                placeholder:$t.data.lang['FILTER_ALL_DEPARTMENTS'],
                minimumResultsForSearch:0,
                width:'100%'
            },
            ajax:{
                url:proxyPath + modulePath + 'getDEPARTMENT_ID'
            }
        });
    },

    // Lokasyon süzgeci; boş: bütün lokasyonlar
    initLOCATION_ID: function () {
        const $t = $.DLNFrame;
        $('#LOCATION_ID').slb({
            field:{
                value:'locationId',
                text:'locationName',
                disabledFL:'activeFl'
            },
            select2:{
                placeholder:$t.data.lang['FILTER_ALL_LOCATIONS'],
                minimumResultsForSearch:0,
                width:'100%'
            },
            ajax:{
                url:proxyPath + modulePath + 'getLOCATION_ID'
            }
        });
    },

    /* ---------------- KPI kartları ---------------- */

    renderKpis: function (k, limits) {
        const $t = $.DLNFrame;
        const $d = $t.data;
        const L = $d.lang;
        const rate = k.ackRate === null || k.ackRate === undefined ? null : Math.round(k.ackRate * 1000) / 10;
        const cards = [
            { key: 'effective', icon: 'fa-file-alt', label: L['KPI_EFFECTIVE'], value: k.effective, note: L['KPI_EFFECTIVE_NOTE'],
              tone: 'info', screen: 'masterList' },
            { key: 'signing', icon: 'fa-signature', label: L['KPI_SIGNING'], value: k.signing,
              note: k.signing ? $t.fmt(L['KPI_SIGNING_NOTE'], k.signMaxDays) : L['KPI_SIGNING_NONE'],
              tone: !k.signing ? 'ok' : (k.signMaxDays >= 7 ? 'bad' : (k.signMaxDays >= 3 ? 'warn' : 'info')), screen: 'masterList' },
            { key: 'rejected', icon: 'fa-undo-alt', label: L['KPI_REJECTED'], value: k.rejected.recent,
              note: $t.fmt(L['KPI_REJECTED_NOTE'], k.rejected.windowDays, k.rejected.awaitingFix),
              tone: k.rejected.awaitingFix ? 'warn' : (k.rejected.recent ? 'info' : 'ok'), screen: 'masterList' },
            { key: 'overdue', icon: 'fa-calendar-times', label: L['KPI_REVIEW'], value: k.overdue,
              note: $t.fmt(L['KPI_REVIEW_NOTE'], k.soon, limits.reviewSoonDays || 30),
              tone: k.overdue ? 'bad' : (k.soon ? 'warn' : 'ok'), screen: 'masterList' },
            { key: 'ackRate', icon: 'fa-book-reader', label: L['KPI_ACK'], value: rate, suffix: rate === null ? '' : '%',
              note: k.ackRequired ? $t.fmt(L['KPI_ACK_NOTE'], k.ackDone, k.ackRequired) : L['KPI_ACK_NONE'],
              tone: rate === null || rate >= 90 ? 'ok' : (rate >= 60 ? 'warn' : 'bad'), meter: rate, screen: 'myDocs' },
            { key: 'ackOverdue', icon: 'fa-hourglass-end', label: L['KPI_ACK_OVERDUE'], value: k.ackOverdue,
              note: k.ackOverdue ? $t.fmt(L['KPI_ACK_OVERDUE_NOTE'], k.ackOverduePeople, k.ackOverdueMaxDays, k.ackPending - k.ackOverdue)
                                 : $t.fmt(L['KPI_ACK_OVERDUE_NONE'], k.ackPending),
              tone: k.ackOverdue ? 'bad' : 'ok', screen: 'myDocs' },
            { key: 'ncOpen', icon: 'fa-exclamation-triangle', label: L['KPI_NC'], value: k.ncOpen,
              note: k.ncOpen ? $t.fmt(L['KPI_NC_NOTE'], k.ncOverdue, k.ncVerify) + (k.ncStopped ? $t.fmt(L['KPI_NC_STOPPED'], k.ncStopped) : '') : L['KPI_NC_NONE'],
              tone: (k.ncOverdue || k.ncStopped) ? 'bad' : (k.ncOpen ? 'warn' : 'ok'), screen: 'nc' },
            { key: 'recToday', icon: 'fa-pen-nib', label: L['KPI_RECORDS'], value: k.recToday, note: $t.fmt(L['KPI_RECORDS_NOTE'], k.recMonth),
              tone: 'info', screen: 'record' }
        ];
        const prev = $d.kpi;
        $d.kpi = {};
        const $box = $('#kpis').empty();
        cards.forEach(function (c) {
            $d.kpi[c.key] = c.value;
            const $value = $('<div class="qd-kpi-value">').text(c.value === null || c.value === undefined ? '—' : $t.num(c.value) + (c.suffix || ''));
            const $card = $('<div class="qd-card qd-kpi">').addClass('tone-' + c.tone).append(
                $('<div class="qd-kpi-label">').append($('<i class="fas">').addClass(c.icon), $('<span>').text(c.label)),
                $value,
                $('<div class="qd-kpi-note">').text(c.note));
            if (c.meter !== undefined && c.meter !== null) {
                $card.append($('<div class="qd-meter">').append($('<i>').css('width', Math.max(0, Math.min(100, c.meter)) + '%')));
            }
            if (c.screen && $d.screens[c.screen]) { $card.addClass('is-clickable').attr('data-screen', c.screen); }
            // Önceki yenilemeye göre değiştiyse: kısa vurgu ve fark
            if (prev && prev[c.key] !== undefined && prev[c.key] !== c.value && c.value !== null && prev[c.key] !== null) {
                const diff = Math.round((c.value - prev[c.key]) * 10) / 10;
                $value.append($('<span class="qd-kpi-delta">').addClass(diff > 0 ? 'up' : 'down').text((diff > 0 ? '+' : '') + $t.num(diff)));
                $card.addClass('is-changed');
                setTimeout(function () { $card.removeClass('is-changed').find('.qd-kpi-delta').fadeOut(400); }, $t.opt.flashMs);
            }
            $box.append($card);
        });
    },

    /* ---------------- Grafikler ---------------- */

    renderCharts: function (ch, limits) {
        const $t = $.DLNFrame;
        const L = $t.data.lang;
        const C = $t.opt.color;

        // Doküman tipine göre yürürlükteki (yatay bar)
        $t.chart('chByType', 'bar', ch.byType.map(function (x) { return x.name; }),
            [{ label: L['SER_DOCS'], data: ch.byType.map(function (x) { return x.total; }), backgroundColor: $t.alpha(C.blue, .75),
               hoverBackgroundColor: C.blue, borderRadius: 4, barThickness: 14 }],
            { indexAxis: 'y', scales: { x: { beginAtZero: true, ticks: { precision: 0 }, grid: { color: C.grid } }, y: { grid: { display: false } } } });

        // Gözden geçirme: zamanında / yaklaşan / gecikmiş (pasta)
        const rs = ch.reviewState;
        $t.chart('chReview', 'doughnut', [L['SER_ON_TIME'], L['SER_SOON'], L['SER_OVERDUE']],
            [{ data: [rs.onTime, rs.soon, rs.overdue], backgroundColor: [C.green, C.orange, C.red], borderWidth: 2, borderColor: '#fff' }],
            { cutout: '62%', plugins: { legend: { display: true, position: 'bottom', labels: { boxWidth: 10 } } } },
            rs.onTime + rs.soon + rs.overdue === 0);

        // Aylara göre form kaydı: ekranda / tarama (yığılmış bar)
        const months = (L['MONTHS'] || '').split(',');
        $('.js-months-sub').text($t.fmt(L['CH_RECORD_MONTHS_SUB'], limits.recordMonths || ch.recordMonths.length));
        $t.chart('chRecords', 'bar', ch.recordMonths.map(function (x) { const p = x.ym.split('-'); return (months[Number(p[1]) - 1] || p[1]) + ' ' + p[0].slice(2); }),
            [{ label: L['SER_SCREEN'], data: ch.recordMonths.map(function (x) { return x.screen; }), backgroundColor: $t.alpha(C.blue, .8), borderRadius: 3, stack: 's' },
             { label: L['SER_UPLOAD'], data: ch.recordMonths.map(function (x) { return x.upload; }), backgroundColor: $t.alpha(C.orange, .8), borderRadius: 3, stack: 's' }],
            { scales: { x: { stacked: true, grid: { display: false } }, y: { stacked: true, beginAtZero: true, ticks: { precision: 0 }, grid: { color: C.grid } } },
              plugins: { legend: { display: true, position: 'bottom', labels: { boxWidth: 10 } } }, interaction: { mode: 'index', intersect: false } });

        // Departman bazında okuma onayı oranı (%)
        const dept = ch.ackByDept;
        $t.data.rows.chAckDept = dept;
        $t.chart('chAckDept', 'bar', dept.map(function (x) { return x.name || L['NO_DEPARTMENT']; }),
            [{ label: L['SER_RATE'], data: dept.map(function (x) { return x.rate === null ? 0 : Math.round(x.rate * 1000) / 10; }),
               backgroundColor: dept.map(function (x) { const r = x.rate || 0; return $t.alpha(r >= .9 ? C.green : (r >= .6 ? C.orange : C.red), .8); }),
               borderRadius: 4, maxBarThickness: 46, qdSuffix: '%' }],
            { scales: { y: { beginAtZero: true, max: 100, ticks: { callback: function (v) { return v + '%'; } }, grid: { color: C.grid } }, x: { grid: { display: false } } },
              plugins: { tooltip: { callbacks: { label: function (c) { const x = $.DLNFrame.data.rows.chAckDept[c.dataIndex]; return c.raw + '% · ' + $t.fmt(L['TIP_ACK'], x.acked, x.required); } } } } },
            !dept.length);

        // İmza bekleyenler kimde (pasta)
        const su = ch.signByUser;
        $t.data.rows.chSignUser = su;
        const palette = [C.blue, C.orange, C.green, '#7a5af8', '#ee46bc', '#06aed4', C.red, C.gray];
        $t.chart('chSignUser', 'doughnut', su.map(function (x) { return x.name; }),
            [{ data: su.map(function (x) { return x.count; }), backgroundColor: su.map(function (x, i) { return palette[i % palette.length]; }), borderWidth: 2, borderColor: '#fff' }],
            { cutout: '58%', plugins: { legend: { display: true, position: 'right', labels: { boxWidth: 10 } },
              tooltip: { callbacks: { label: function (c) { const x = $.DLNFrame.data.rows.chSignUser[c.dataIndex]; return x.name + ': ' + $t.fmt(L['TIP_SIGN'], x.count, x.maxDays); } } } } },
            !su.length);
    },

    chartDefaults: function () {
        if (!window.Chart) { return; }
        Chart.defaults.font.family = getComputedStyle(document.body).fontFamily;
        Chart.defaults.font.size = 11;
        Chart.defaults.color = $.DLNFrame.opt.color.ink;
        Chart.defaults.maintainAspectRatio = false;
        Chart.defaults.plugins.legend.display = false;
        Chart.defaults.plugins.tooltip.backgroundColor = 'rgba(16,24,40,.88)';
        Chart.defaults.plugins.tooltip.padding = 8;
        // Bar uçlarına değer yazar (chartjs-plugin-datalabels 0.7 Chart.js 2 içindir; 3 ile çalışmaz)
        Chart.register({
            id: 'qdValueLabels',
            afterDatasetsDraw: function (chart) {
                if (chart.config.type !== 'bar') { return; }
                const ctx = chart.ctx;
                const horizontal = chart.options.indexAxis === 'y';
                const stacked = chart.data.datasets.length > 1;
                ctx.save();
                ctx.font = '600 10.5px ' + Chart.defaults.font.family;
                ctx.fillStyle = $.DLNFrame.opt.color.ink;
                chart.data.datasets.forEach(function (ds, di) {
                    const meta = chart.getDatasetMeta(di);
                    if (meta.hidden || (stacked && di !== chart.data.datasets.length - 1)) { return; }
                    meta.data.forEach(function (bar, i) {
                        const v = stacked ? chart.data.datasets.reduce(function (s, d) { return s + (Number(d.data[i]) || 0); }, 0) : ds.data[i];
                        if (!v) { return; }
                        ctx.textAlign = horizontal ? 'left' : 'center';
                        ctx.textBaseline = horizontal ? 'middle' : 'bottom';
                        ctx.fillText(v + (ds.qdSuffix || ''), horizontal ? bar.x + 4 : bar.x, horizontal ? bar.y : bar.y - 3);
                    });
                });
                ctx.restore();
            }
        });
    },

    // İlk çağrıda grafik kurulur; sonrakilerde yalnızca veri güncellenir (anlık takipte titreme olmaz)
    chart: function (id, type, labels, datasets, options, empty) {
        const $t = $.DLNFrame;
        const $canvas = $('#' + id);
        $canvas.parent().next('.qd-empty').remove();
        if (empty) {
            if ($t.data.charts[id]) { $t.data.charts[id].destroy(); delete $t.data.charts[id]; }
            $canvas.hide().parent().after($('<div class="qd-empty">').text($t.data.lang['CH_EMPTY']));
            return;
        }
        $canvas.show();
        const existing = $t.data.charts[id];
        if (existing && existing.data.datasets.length === datasets.length) {
            existing.data.labels = labels;
            datasets.forEach(function (ds, i) { $.extend(existing.data.datasets[i], ds); });
            existing.update();
            return;
        }
        if (existing) { existing.destroy(); }
        options = $.extend(true, { responsive: true, maintainAspectRatio: false, animation: { duration: 500 } }, options);
        // Kalan alan: üst sınırdaki değer yazısı taşmasın
        if (type === 'bar') { options.layout = { padding: options.indexAxis === 'y' ? { right: 28 } : { top: 16 } }; }
        $t.data.charts[id] = new Chart(document.getElementById(id), { type: type, data: { labels: labels, datasets: datasets }, options: options });
    },

    alpha: function (hex, a) {
        const n = parseInt(hex.slice(1), 16);
        return 'rgba(' + (n >> 16) + ',' + ((n >> 8) & 255) + ',' + (n & 255) + ',' + a + ')';
    },

    /* ---------------- Tablolar ---------------- */

    renderTables: function (tb) {
        const $t = $.DLNFrame;
        const L = $t.data.lang;
        const masterLink = $t.data.screens['masterList'] ? 'masterList' : null;

        $t.table('#tbSigning', '#tbSigningCount', tb.signing, 4, masterLink, function (s) {
            return [$t.docCell(s, s.revisionNo),
                    $('<td>').text($t.fmt(L['STEP_LABEL'], s.stepOrder, L['ROLE_' + s.signRole] || s.signRole)),
                    $('<td>').text(s.userName),
                    $('<td class="num">').append($t.badge(s.days > 0 ? $t.fmt(L['DAYS'], s.days) : L['TODAY'], s.days >= 7 ? 'bad' : (s.days >= 3 ? 'warn' : null)))];
        });
        $t.table('#tbReview', '#tbReviewCount', tb.reviewDue, 4, masterLink, function (r) {
            return [$t.docCell(r, r.revisionNo),
                    $('<td>').text(r.departmentName),
                    $('<td>').text(r.nextReviewDate),
                    $('<td class="num">').append(r.days < 0
                        ? $t.badge($t.fmt(L['DAYS_LATE'], -r.days), 'bad')
                        : $t.badge(r.days === 0 ? L['TODAY'] : $t.fmt(L['DAYS_LEFT'], r.days), 'warn'))];
        });
        $t.table('#tbAck', '#tbAckCount', tb.ackMissing, 3, $t.data.screens['myDocs'] ? 'myDocs' : null, function (a) {
            return [$t.docCell(a, a.revisionNo),
                    $('<td class="num">').text(a.acked + ' / ' + a.required),
                    $('<td class="num">').append($t.badge(a.missing, 'warn'))];
        });
        $t.table('#tbAckOverdue', '#tbAckOverdueCount', tb.ackOverdue, 4, $t.data.screens['myDocs'] ? 'myDocs' : null, function (p) {
            return [$('<td>').text(p.name),
                    $('<td>').text(p.departments || L['NO_DEPARTMENT']),
                    $('<td class="num">').append($t.badge(p.overdue + ' / ' + p.pending, 'bad')),
                    $('<td class="num">').text($t.fmt(L['DAYS'], p.maxDays))];
        });
        $t.table('#tbActivity', null, tb.activity, 2, $t.data.screens['auditLog'] ? 'auditLog' : null, function (a) {
            return [$('<td class="qd-act-time">').text(a.createdAt),
                    $('<td>').append($('<b>').text(a.userName || L['SYSTEM_USER']), ' ', document.createTextNode($t.activityText(a)),
                        a.subject ? $('<span class="qd-doc"><span class="sub"></span></span>').find('.sub').text(a.subject).end() : null)];
        });
    },

    table: function (bodySel, countSel, rows, cols, screen, rowFn) {
        const $t = $.DLNFrame;
        if (countSel) { $(countSel).text(rows.length).toggleClass('is-hot', rows.length > 0); }
        const $body = $(bodySel).empty();
        if (!rows.length) {
            $body.append($('<tr>').append($('<td class="qd-empty">').attr('colspan', cols).text($t.data.lang['TB_EMPTY'])));
            return;
        }
        rows.forEach(function (row) {
            const $tr = $('<tr>').append(rowFn(row));
            if (screen) { $tr.addClass('is-link').attr('data-screen', screen); }
            $body.append($tr);
        });
    },

    // Okuma onayı raporu (Excel): ekrandaki departman / lokasyon süzgeçleriyle
    ackExcel: function () {
        const $t = $.DLNFrame;
        const L = $t.data.lang;
        const $btn = $('#btnAckExcel');
        $btn.prop('disabled', true).find('i').attr('class', 'fas fa-circle-notch fa-spin');
        $t.request('getAckExcel', { DEPARTMENT_ID: $('#DEPARTMENT_ID').val() || '', LOCATION_ID: $('#LOCATION_ID').val() || '' }, function (result) {
            const o = result['resObject'];
            const bytes = Uint8Array.from(atob(o.base64), function (c) { return c.charCodeAt(0); });
            const url = URL.createObjectURL(new Blob([bytes], { type: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' }));
            const a = document.createElement('a');
            a.href = url;
            a.download = o.fileName;
            document.body.appendChild(a);
            a.click();
            a.remove();
            setTimeout(function () { URL.revokeObjectURL(url); }, 10000);
            $btn.prop('disabled', false).find('i').attr('class', 'fas fa-file-excel');
            $.fn.ntyi({ type: 'information', layout: 'topRight', text: $t.fmt(L['ACK_EXCEL_OK'], o.count) });
        }, function (msg) {
            $btn.prop('disabled', false).find('i').attr('class', 'fas fa-file-excel');
            $.fn.ntyi({ type: 'error', layout: 'topRight', text: msg || L['ACK_EXCEL_ERROR'] });
        });
    },

    // Denetim kaydının okunur metni: "imzaladı", "Onaylayan olarak imzaladı", "kullanıcı oluşturdu" …
    activityText: function (a) {
        const $t = $.DLNFrame;
        const L = $t.data.lang;
        const ent = L['ENT_' + a.entityName] || a.entityName;
        if (a.action === 'SIGN' && a.signRole && L['ROLE_' + a.signRole]) {
            return $t.fmt(L['ACT_SIGN_ROLE'], L['ROLE_' + a.signRole]);
        }
        const special = L['ACT_' + a.action + '_' + a.entityName];
        if (special) { return special; }
        const generic = L['ACT_' + a.action];
        if (generic) { return generic.indexOf('%s') >= 0 ? $t.fmt(generic, ent) : generic; }
        return $t.fmt(L['ACT_OTHER'], a.action, ent);
    },

    /* ---------------- Ortak ---------------- */

    openScreen: function (key) {
        const url = $.DLNFrame.data.screens[key];
        if (!url) { return; }
        if (window.parent && window.parent !== window && typeof window.parent.hbOpenPage === 'function') {
            window.parent.hbOpenPage(url);
        } else {
            location.href = '../' + url.replace(/^\.\//, '');   // kabuk dışında açıldıysa aynı pencerede
        }
    },

    request: function (query, data, onSuccess, onFail) {
        $.ajax({
            url: proxyPath + modulePath + query,
            type: 'POST',
            dataType: 'json',
            data: data,
            success: function (result) {
                if (result != null && result['resCode'] === 0) {
                    onSuccess(result);
                } else {
                    onFail(result ? result['resMsg'] : '');
                }
            },
            error: function (xhr) { onFail(xhr && xhr.status ? xhr.status + ' ' + (xhr.statusText || '') : ''); }
        });
    },

    showError: function (text) {
        const $d = $.DLNFrame.data;
        $.fn.ntyp({
            type: 'error',
            text: $('<span>').text(text || $d.lang['LIVE_ERROR']).html(),
            modal: true,
            buttons: [{ addClass: 'btn btn-sm btn-danger', text: $d.lang['BTN_OK_TEXT'] }]
        });
    },

    docText: function (d, revisionNo) {
        return [d.docCode, d.variantName].filter(Boolean).join(' · ') + (d.docCode ? ' · ' : '') + d.docTitle
            + (revisionNo !== undefined && revisionNo !== null ? ' (Rev ' + String(revisionNo).padStart(2, '0') + ')' : '');
    },

    docCell: function (d, revisionNo) {
        const code = [d.docCode, d.variantName].filter(Boolean).join(' · ');
        return $('<td class="qd-doc">').append(
            $('<b>').text((code || d.docTitle) + ' · Rev ' + String(revisionNo).padStart(2, '0')),
            $('<span class="sub">').text(code ? d.docTitle : (d.docTypeName || '')));
    },

    badge: function (text, tone) {
        return $('<span class="qd-badge">').addClass(tone ? 'qd-badge-' + tone : '').text(text);
    },

    // "%d / %d" ve "%s" yer tutucularını sırayla doldurur
    fmt: function (pattern) {
        const args = Array.prototype.slice.call(arguments, 1);
        let i = 0;
        return String(pattern || '').replace(/%[ds]/g, function () { const v = args[i++]; return v === undefined || v === null ? '' : v; });
    },

    num: function (v) {
        return Number(v || 0).toLocaleString('tr-TR', { maximumFractionDigits: 1 });
    }
};
