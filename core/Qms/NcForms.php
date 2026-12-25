<?php
declare(strict_types=1);

namespace Biolab\Core\Qms;

use Dompdf\Dompdf;
use Dompdf\Options;

/**
 * Uygunsuzluk kaydının basılı formu (PDF). FR73 çizelgesi PDF değil, liste ekranının Excel çıktısıdır (bkz. qmsNc getExcel):
 *   - FR20 "Uygunsuzluk Tespit ve Bildirim Formu" (rev.02): tek kayıt, 2 sayfa dikey
 * Veritabanına dokunmaz; Nonconformities::get() dizisini ve satır dizilerini alır, HTML üretip Dompdf ile PDF'e çevirir
 * (DejaVu Sans: Türkçe karakterler ve onay kutusu simgeleri).
 */
final class NcForms
{
    private const STAGES = ['COMPLAINT' => 'Şikâyet', 'PREANALYTIC' => 'Preanalitik', 'ANALYTIC' => 'Analitik', 'POSTANALYTIC' => 'Postanalitik', 'SUPPORT' => 'Destek', 'QMS' => 'Kalite sistemi'];
    private const PROCESS = ['KA' => 'Kan alma', 'NK' => 'Numune kabul / ret', 'KY' => 'Kurye / taşıma', 'AN' => 'Analitik', 'QC' => 'Kalite kontrol', 'RP' => 'Raporlama / kritik değer',
        'DN' => 'Danışma / hasta kayıt', 'DP' => 'Depo / satın alma', 'BS' => 'Bilgi sistemleri', 'DG' => 'Diğer destek'];
    private const SCOPE = ['SINGLE' => 'Tek numune / hasta', 'MULTI' => 'Birden fazla numune / hasta', 'UNIT' => 'Birim geneli', 'BRANCH' => 'Şube geneli', 'WIDE' => 'Birden fazla şube / kurum geneli'];
    private const SEV = ['MINOR' => 'A', 'MAJOR' => 'B', 'CRITICAL' => 'C'];

    /** FR20 PDF'i (bayt). $d = Nonconformities::get() çıktısı (+ createdAt). */
    public static function fr20(array $d): string
    {
        $yn = fn (?string $v, array $opts): string => implode(' &nbsp; ', array_map(fn (string $k) => self::box($v === $k) . ' ' . self::h($opts[$k]), array_keys($opts)));
        $impact = ['YES' => 'Evet', 'NO' => 'Hayır', 'PENDING' => 'Değerlendiriliyor'];
        $codes = (array) ($d['actionCodes'] ?? []);
        $has = fn (string ...$c): bool => (bool) array_intersect($codes, $c);
        $other = !in_array($d['source'] ?? '', array_keys(self::STAGES), true);
        $rel = (array) ($d['relatedTypes'] ?? []);
        $mode = $d['staffMode'] ?? null;
        $staff = $mode === 'NAMED' ? (string) ($d['staffName'] ?? '') : '';
        $date = fn (?string $iso): string => $iso ? date('d.m.Y', strtotime($iso)) : '';

        // Düzeltme / faaliyet planı: kayıttaki faaliyetler (en az iki satır)
        $rows = '';
        foreach ($d['actions'] ?? [] as $a) {
            $rows .= '<tr><td>' . self::h($a['description']) . '</td><td>' . self::h($a['responsibleName']) . '</td><td>'
                . $date($a['dueDate']) . ($a['doneAt'] ? ' / ' . self::h(substr($a['doneAt'], 0, 10)) : '') . '</td><td>' . self::h((string) $a['doneNote']) . '</td></tr>';
        }
        for ($i = count($d['actions'] ?? []); $i < 2; $i++) {
            $rows .= '<tr><td>&nbsp;</td><td></td><td></td><td></td></tr>';
        }

        $closeNote = '';
        foreach ($d['log'] ?? [] as $l) {                 // en yeni önce
            if (in_array($l['event'], ['CLOSED', 'CLOSED_NO_CAPA'], true)) {
                $closeNote = (string) $l['note'];
                break;
            }
        }
        // Olayın gerçekleştiği şube / birim; bildirenin şubesi / birimi farklıysa parantez içinde belirtilir
        $org = fn (?string $l, ?string $dp): string => trim(($l ?? '') . ' / ' . ($dp ?? ''), ' /');
        $reporterOrg = $org($d['locationName'] ?? null, $d['departmentName'] ?? null);
        $place = (($d['eventLocationName'] ?? null) || ($d['eventDepartmentName'] ?? null)) ? $org($d['eventLocationName'] ?? null, $d['eventDepartmentName'] ?? null) : $reporterOrg;
        $placeNote = $place !== $reporterOrg && $reporterOrg !== '' ? 'Bildiren: ' . $reporterOrg : '';
        $closed = ($d['status'] ?? '') === 'CLOSED';
        $evalLine = ($d['evaluatedBy'] ?? null) ? self::h($d['evaluatedBy']) . ' · ' . self::h((string) $d['evaluatedAt']) : '';
        $informed = ($d['patientInformed'] ?? null) === 'Y' ? 'Bilgilendirildi' . (($d['patientInformer'] ?? '') !== '' ? ' · ' . $d['patientInformer'] : '') : (($d['patientInformed'] ?? null) === 'N' ? 'Bilgilendirilmedi' : '');

        $p1 = '<table class="g">'
            . '<tr><td class="k">Uygunsuzluk No</td><td>' . self::h($d['ncNo']) . '</td><td class="k">Tarih</td><td>' . $date($d['detectedDate']) . (($d['detectedTime'] ?? null) ? ' ' . self::h($d['detectedTime']) : '') . '</td></tr>'
            . '<tr><td class="k">Şube/birim:</td><td colspan="3">' . self::h($place) . ($placeNote !== '' ? ' <i>(' . self::h($placeNote) . ')</i>' : '') . '</td></tr>'
            . '<tr><td class="k">Bildiren:</td><td>' . self::h($d['reporterName'] ?? $d['reporterOrg'] ?? '') . (($d['reporterTitle'] ?? '') !== '' ? ' (' . self::h($d['reporterTitle']) . ')' : '') . '</td><td class="k">Tespit süreci:</td><td>'
            . self::h(($d['processCode'] ?? '') !== '' ? ($d['processCode'] . ' — ' . (self::PROCESS[$d['processCode']] ?? '')) : (self::STAGES[$d['source'] ?? ''] ?? (string) ($d['source'] ?? ''))) . '</td></tr>'
            . (!empty($d['late']) ? '<tr><td class="k">Geç bildirim sebebi:</td><td colspan="3">' . self::h((($d['lateReason'] ?? '') !== '') ? (string) $d['lateReason'] : 'Geç bildirim (sebep yazılmadı)') . '</td></tr>' : '')
            . '<tr><td class="k">İlişkili personel / cihaz:</td><td colspan="3">'
            . self::box(in_array('STAFF', $rel, true)) . ' Personel &nbsp; ' . self::box(in_array('DEVICE', $rel, true)) . ' Cihaz/ekipman &nbsp; ' . self::box(in_array('REAGENT', $rel, true)) . ' Reaktif/sarf &nbsp; '
            . self::box(in_array('SYSTEM', $rel, true)) . ' Bilgi sistemi &nbsp; ' . self::box(in_array('OTHER', $rel, true)) . ' Diğer'
            . '<br>' . self::box($mode === 'UNKNOWN') . ' Belirlenemedi'
            . ($staff !== '' ? ' &nbsp; &nbsp; Ad / tanım: ' . self::h($staff) : '') . '</td></tr>'
            . '<tr><td class="k">Tespit Edilen Uygunsuzluk</td><td colspan="3">' . self::h((string) ($d['topicPath'] ?? '')) . (($d['topicNote'] ?? '') !== '' ? ' · ' . self::h($d['topicNote']) : '') . '</td></tr>'
            . '</table>'
            . '<div class="sec">BİLDİRİM VE ETKİ</div><div class="box">'
            . implode(' &nbsp; ', array_map(fn (string $k) => self::box(($d['source'] ?? '') === $k) . ' ' . self::STAGES[$k], array_keys(self::STAGES))) . ' &nbsp; ' . self::box($other) . ' Diğer</div>'
            . '<div class="sec">UYGUNSUZLUĞUN TANIMI</div><div class="box">'
            . '<div class="l">Ne oldu, nasıl fark edildi? Olay başlangıcı / fark edilme zamanı</div><div class="v">' . nl2br(self::h((string) $d['description']))
            . (($d['eventPlace'] ?? '') !== '' ? '<br><i>Olayın gerçekleştiği yer:</i> ' . self::h($d['eventPlace']) : '') . '<br><i>Fark edilme:</i> ' . $date($d['detectedDate']) . (($d['detectedTime'] ?? null) ? ' ' . self::h($d['detectedTime']) : '') . '</div>'
            . '<div class="l">Etkilenen faaliyet/birim/test/cihaz ve güvenli kayıt referansları</div><div class="v">' . self::h((string) ($d['affectedRef'] ?? '')) . '</div>'
            . '<div class="l">Hasta/numune/raporlanmış sonuca etki: &nbsp; ' . $yn(match ($d['impact'] ?? null) { 'NONE', 'NO' => 'NO', 'SAMPLE', 'FIXED', 'ONGOING', 'YES' => 'YES', default => ($d['impact'] ?? null) }, $impact) . '</div>'
            . '<div class="l">Gerçekleşen / olası etki ve kapsam; benzer olay/kayıtlar</div><div class="v">' . nl2br(self::h(trim(
                ($d['impactNote'] ?? '') . "\n" . (isset(self::SCOPE[$d['scope'] ?? '']) ? 'Kapsam: ' . self::SCOPE[$d['scope']] . (($d['scopeNote'] ?? '') !== '' ? ' — ' . $d['scopeNote'] : '') : '')
                . (($d['repeatNote'] ?? '') !== '' ? "\nBenzer olay/kayıtlar: " . $d['repeatNote'] : '')))) . '</div></div>'
            . '<div class="sec">İLK DEĞERLENDİRME VE ANLIK ÖNLEM</div><div class="box">'
            . self::box($has('AA04') || ($d['stop'] ?? '') === 'Y') . ' Analiz/raporlama durduruldu &nbsp; ' . self::box($has('AA07', 'AA08')) . ' Sonuçlar incelendi &nbsp; ' . self::box($has('AA05', 'AA06') || ($d['patientInformed'] ?? '') === 'Y') . ' Bildirim<br>'
            . self::box($has('AA07')) . ' Rapor düzeltme/geri çağırma &nbsp; ' . self::box($has('AA09')) . ' Diğer: ' . ($has('AA09') ? self::h((string) ($d['correction'] ?? '')) : '') . '</div>'
            . '<div class="sec">YETKİLİ KARAR / TARİH; VARSA YENİDEN BAŞLATMA KARARI VE KANITI</div><div class="box"><div class="v">'
            . nl2br(self::h(trim((($d['stopReason'] ?? '') !== '' ? 'Durdurma gerekçesi: ' . $d['stopReason'] : '') . (($d['restartText'] ?? '') ? "\nYeniden başlatma: " . $d['restartText'] : '')))) . '</div></div>'
            . '<div class="sec">DÜZELTME / FAALİYET PLANI:</div><table class="g t"><tr><th style="width:38%">Düzeltme / Faaliyet</th><th style="width:20%">Sorumlu</th><th style="width:20%">Hedef/Gerçekleşme Tarihi</th><th>Kanıt Ref.</th></tr>' . $rows . '</table>'
            . '<div class="sec">DEĞERLENDİRME VE BİLDİRİM</div><div class="box">'
            . '<div class="l">Gerektiğinde çalışan görüşü / adı / tarih</div><div class="v">&nbsp;</div>'
            . '<div class="l">Nihai hasta/sonuç etki değerlendirmesi, gerekçe, değerlendiren ve tarih</div><div class="v">' . nl2br(self::h((string) ($d['impactNote'] ?? ''))) . ($evalLine !== '' ? '<br>' . $evalLine : '') . '</div>'
            . '<div class="l">Bildirim alıcısı, tarih-saat, bildiren, yöntem, içerik / ulaşılamama takibi VEYA LBYS geri bildirim referansı</div><div class="v">' . self::h($informed) . '&nbsp;</div></div>';

        $p2 = '<div class="box top"><div class="sec2">DF KARARI VE İZLEM</div>'
            . '<div class="l">Düzeltme tamamlandı ve uygunluğu doğrulandı mı? &nbsp; ' . self::box(($d['correctionOk'] ?? null) === 'Y') . ' Evet &nbsp; ' . self::box(($d['correctionOk'] ?? null) === 'N') . ' Hayır</div>'
            . '<div class="l">Tekrar/sistematiklik riski: &nbsp; ' . $yn(match ($d['riskRecurrence'] ?? null) { 'HIGH' => 'YES', 'LOW' => 'NO', default => ($d['systemic'] ?? null) }, $impact) . '</div>'
            . '<div class="l">Karar: &nbsp; ' . self::box(($d['decision'] ?? null) === 'ENOUGH') . ' Düzeltme yeterli &nbsp; ' . self::box(($d['decision'] ?? null) === 'FOLLOWUP') . ' İzlem gerekli &nbsp; ' . self::box(($d['decision'] ?? null) === 'CAPA') . ' DF gerekli</div>'
            . '<div class="l">DF açılma/açılmama gerekçesi; karar veren / tarih</div><div class="v">' . nl2br(self::h((string) ($d['decisionNote'] ?? ''))) . ($evalLine !== '' ? '<br>' . $evalLine : '') . '&nbsp;</div>'
            . '<div class="l">FR18 takip no / açılma tarihi (varsa): ........................................</div>'
            . '<div class="l">İzlem: sorumlu, hedef tarih, ölçüt, sonuç ve kanıt</div><div class="v">'
            . self::h(trim((($d['ownerName'] ?? '') !== '' ? 'Sorumlu: ' . $d['ownerName'] : '') . (($d['monitorCriteria'] ?? '') !== '' ? ' · Ölçüt: ' . $d['monitorCriteria'] : '') . (($d['verifyDueDate'] ?? null) ? ' · Hedef: ' . $date($d['verifyDueDate']) : '')
                . ((($d['verifyNote'] ?? '') !== '' && trim((string) $d['verifyNote']) !== trim($closeNote) && !str_contains($closeNote, trim((string) $d['verifyNote']))) ? ' · Doğrulama: ' . $d['verifyNote'] : ''))) . '&nbsp;</div></div>'
            . '<div class="box"><div class="sec2">KAPANIŞ</div>'
            . '<div class="l">' . self::box(($d['correctionOk'] ?? null) === 'Y') . ' Düzeltme doğrulandı &nbsp; ' . self::box(in_array($d['impact'] ?? '', ['NONE', 'SAMPLE', 'FIXED'], true)) . ' Etki sonuçlandı &nbsp; '
            . self::box(in_array($d['patientInformed'] ?? '', ['Y', 'N'], true) || ($d['impact'] ?? '') === 'NONE') . ' Bildirim tamamlandı/uygulanamaz<br>' . self::box($closed) . ' FR20 izlemi tamamlandı</div>'
            . '<div class="l">Kapanış kararı/gerekçesi:</div><div class="v">' . nl2br(self::h($closeNote)) . '&nbsp;</div>'
            . '<div class="l">Tarih: ' . self::h($closed ? (string) ($d['closedAt'] ?? '') : '.........................') . ' &nbsp;&nbsp;&nbsp;&nbsp; Yetkili uzman/yönetici adı ve imza: ........................................................</div>'
            . '<div class="note">Açık etki veya tamamlanmamış FR20 izlemi varken kapatılmaz. FR20 kapanışı açılmış FR18’in kapanışı değildir. PR05/PR02/LS03 uygulanır.</div></div>'
            . '<div class="rev">REVİZYON DURUMU</div><table class="g t"><tr><th>REVİZYON NO</th><th>REVİZYON TARİHİ</th><th>AÇIKLAMA</th></tr>'
            . '<tr><td>01</td><td>01.08.2025</td><td>Uygunsuzluğun değerlendirilmesi bölümü eklendi</td></tr>'
            . '<tr><td>02</td><td>09.11.2026</td><td>Form yapısı güncellendi; bildirim, anlık önlem, hasta etki değerlendirmesi ve izlem süreçleri detaylandırıldı.</td></tr></table>';

        $head = self::header('UYGUNSUZLUK TESPİT VE BİLDİRİM FORMU');
        $notEvaluated = ($d['decision'] ?? null) === null && ($d['status'] ?? '') !== 'REJECTED';
        $warn = $notEvaluated ? '<div style="border:1.5px solid #b42318; background:#fef3f2; color:#b42318; font-weight:bold; text-align:center; padding:5px; margin:0 0 6px">Kayıt henüz değerlendirilmedi</div>' : '';
        $html = self::page($head . $warn . $p1 . '<div style="page-break-after:always"></div>' . $head . $p2, 'portrait');
        return self::pdf($html, 'portrait', 'FR20      YAYIN TR: 18.03.2024      REV.NO: 02      REV.TR: 09.11.2026', 'BASILI HALİ KONTROLSÜZ KOPYADIR');
    }

    // ── Ortak ────────────────────────────────────────────────────────────────────────────────────────

    private static function h(?string $s): string
    {
        return htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private static function box(bool $on): string
    {
        return $on ? '&#9746;' : '&#9744;';   // ☒ / ☐
    }

    private static function header(string $title): string
    {
        $logo = dirname(__DIR__, 2) . '/public/lib/app/images/brand/biolab-logo.png';
        $img = is_file($logo) ? '<img src="data:image/png;base64,' . base64_encode((string) file_get_contents($logo)) . '" style="height:46px">' : '';
        return '<table class="hd"><tr><td style="width:30%">' . $img . '</td><td class="ttl">' . self::h($title) . '</td></tr></table>';
    }

    private static function page(string $body, string $orientation): string
    {
        $fs = $orientation === 'landscape' ? '8pt' : '8.5pt';
        return '<!DOCTYPE html><html><head><meta charset="utf-8"><style>
            @page { margin: 22px 34px 54px 34px; }
            body { font-family: "DejaVu Sans", sans-serif; font-size: ' . $fs . '; color: #000; }
            .hd { width: 100%; border-collapse: collapse; margin-bottom: 6px; } .ttl { font-size: 11pt; font-weight: bold; text-align: center; }
            table.g { width: 100%; border-collapse: collapse; } table.g td, table.g th { border: 1px solid #000; padding: 3px 5px; vertical-align: top; }
            table.g th { text-align: left; background: #fff; } td.k { width: 17%; } table.t td, table.t th { font-size: ' . $fs . '; }
            table.w th { background: #f2f2f2; }
            .sec { border: 1px solid #000; border-bottom: 0; border-top: 0; padding: 3px 5px 0; font-weight: bold; font-size: 9pt; }
            .sec2 { font-weight: bold; font-size: 9pt; margin-bottom: 4px; }
            .box { border: 1px solid #000; border-top: 0; padding: 4px 6px 6px; } .box.top { border-top: 1px solid #000; }
            .l { margin-top: 5px; } .v { border-bottom: 1px dotted #555; min-height: 14px; padding: 2px 0; } .meta { margin: 4px 0 8px; }
            .note { margin: 6px 0; font-size: 7.5pt; } .rev { text-align: center; font-weight: bold; margin: 14px 0 4px; } i { color: #444; }
            </style></head><body>' . $body . '</body></html>';
    }

    private static function pdf(string $html, string $orientation, string $footerLeft, string $footerNote): string
    {
        $opt = new Options();
        $opt->set('defaultFont', 'DejaVu Sans');
        $opt->set('isRemoteEnabled', false);
        $opt->set('tempDir', sys_get_temp_dir());
        $opt->set('chroot', [dirname(__DIR__, 2)]);
        $pdf = new Dompdf($opt);
        $pdf->setPaper('A4', $orientation);
        $pdf->loadHtml($html, 'UTF-8');
        $pdf->render();
        $canvas = $pdf->getCanvas();
        $font = $pdf->getFontMetrics()->getFont('DejaVu Sans');
        $w = $canvas->get_width();
        $h = $canvas->get_height();
        $canvas->page_text(34, $h - 40, $footerLeft . '      SAYFA {PAGE_NUM} / {PAGE_COUNT}', $font, 7.5, [0, 0, 0]);
        $canvas->page_text($w / 2 - 70, $h - 28, $footerNote, $font, 7, [0, 0, 0]);
        return (string) $pdf->output();
    }
}
