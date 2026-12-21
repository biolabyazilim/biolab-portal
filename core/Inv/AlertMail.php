<?php
declare(strict_types=1);

namespace Biolab\Core\Inv;

/**
 * Stok Kontrol: sabah / akşam uyarı maili (inv-alert-mail.php gönderir).
 *
 * İçerik (Sipariş öncesi kontrol ve Talepler ekranlarıyla aynı hesap):
 *   1. Acil: yeni stok gelmeden bitecekler (min-max'ta min'in altı ve tedarik süresine yetmiyor)
 *   2. Gecikmiş: yoldaki sipariş beklenen tarihi geçti
 *   3. Sipariş zamanı: elde + yolda min'e (ya da hedefe) indi
 *   4. Talepler: son 7 günde eksik kalan ve şimdi çıkış deposunda bulunan kalemi olan talepler (depoya: gönderilebilir)
 * Miktarlar 2. birim (kit / paket) varsa onunla, ondalıksız. Hasta carileri (ARV-) hiçbir yerde yok (yalnız T- tedarikçi adı).
 */
final class AlertMail
{
    public const LIST_SIZE = 40;
    private const UNITS = array('AD' => 'adet', 'KT' => 'kit', 'PK' => 'paket', 'KU' => 'kutu', 'KL' => 'koli', 'LT' => 'lt', 'ML' => 'ml',
                                'GR' => 'gr', 'KG' => 'kg', 'TK' => 'takım', 'SE' => 'set', 'RL' => 'rulo');

    public function __construct(private array $overview, private array $requests, private string $portalUrl = '') {}

    /** @return array subject, html, counts (URGENT, LATE, ORDER, READY) */
    public function build(string $slot): array
    {
        $rows = $this->overview['rows'];
        $pick = function (string $level) use ($rows): array {
            $r = array_values(array_filter($rows, fn($x) => $x['level'] === $level));
            usort($r, fn($a, $b) => [$a['coverDays'] ?? INF, $a['stockName']] <=> [$b['coverDays'] ?? INF, $b['stockName']]);
            return $r;
        };
        $urgent = $pick('URGENT');
        $late = $pick('LATE');
        $order = $pick('ORDER');
        $ready = array_values(array_filter($this->requests, fn($r) => $r['level'] === 'READY'));
        usort($ready, fn($a, $b) => strcmp((string) $b['date'], (string) $a['date']));
        $counts = array('URGENT' => count($urgent), 'LATE' => count($late), 'ORDER' => count($order), 'READY' => count($ready));

        $when = ($slot === 'aksam' ? 'Akşam' : 'Sabah') . ' · ' . date('d.m.Y H:i');
        $subject = 'Stok uyarısı · ' . $when . ' · ' . $counts['URGENT'] . ' acil, ' . $counts['LATE'] . ' gecikmiş, ' . $counts['ORDER'] . ' sipariş zamanı';

        $h = '<div style="font-family:Segoe UI,Arial,sans-serif;font-size:13px;color:#1b2430;max-width:980px">'
           . '<h2 style="margin:0 0 4px;font-size:17px">Stok uyarısı · ' . self::e($when) . '</h2>'
           . '<p style="margin:0 0 12px;color:#6b7686">Netsis ' . self::e($this->overview['database']) . ', okunma ' . self::e($this->overview['readAt'])
           . '. Merkez depolar (1 ve 11). Min-max olan malzemede sipariş noktası min, olmayanda tedarik süresi + 60 günlük tüketim.</p>'
           . '<table cellpadding="0" cellspacing="8" style="margin:0 -8px 8px"><tr>'
           . self::tile('Acil', $counts['URGENT'], '#d63a2a', 'yeni stok gelmeden bitiyor')
           . self::tile('Gecikmiş', $counts['LATE'], '#b4531a', 'yoldaki sipariş gelmedi')
           . self::tile('Sipariş zamanı', $counts['ORDER'], '#d98a0b', 'min seviyesine indi')
           . self::tile('Eksik kalan talep', $counts['READY'], '#3178c6', 'stokta var, gönderilebilir')
           . '</tr></table>';

        $h .= $this->materialTable('Acil: yeni stok gelmeden bitebilir', $urgent, true);
        $h .= $this->materialTable('Gecikmiş sipariş: tedarikçiyi arayın', $late, false);
        $h .= $this->materialTable('Sipariş zamanı', $order, true);
        $h .= $this->requestTable($ready);

        $links = $this->portalUrl !== ''
            ? '<p style="margin:16px 0 0"><a href="' . self::e(rtrim($this->portalUrl, '/')) . '/apps/biolab-inventory-management/">Stok Kontrol\'ü aç</a> · ayrıntı Sipariş öncesi kontrol ve Talepler ekranlarında.</p>'
            : '';
        $h .= $links . '<p style="margin:12px 0 0;color:#6b7686;font-size:11px">Bu mail Biolab portalından otomatik gönderilir (sabah ve akşam). Netsis\'e hiçbir şey yazılmaz.</p></div>';
        return array('subject' => $subject, 'html' => $h, 'counts' => $counts);
    }

    private function materialTable(string $title, array $rows, bool $withSuggest): string
    {
        $h = '<h3 style="margin:18px 0 6px;font-size:14px">' . self::e($title) . ' <span style="color:#6b7686;font-weight:normal">(' . count($rows) . ')</span></h3>';
        if (!$rows) { return $h . '<p style="margin:0;color:#1f8a4c">Yok.</p>'; }
        $h .= '<table cellpadding="5" cellspacing="0" style="border-collapse:collapse;width:100%;font-size:12px">'
            . '<tr style="background:#f3f6fa;color:#6b7686;text-align:left">' . self::th('Malzeme') . self::th('Elde', true) . self::th('Yolda', true)
            . self::th('Aylık', true) . self::th('Yeter', true) . self::th('Min / max', true) . ($withSuggest ? self::th('Öneri', true) : '') . self::th('Son tedarikçi') . '</tr>';
        foreach (array_slice($rows, 0, self::LIST_SIZE) as $r) {
            $cover = $r['coverDays'] === null ? '—' : ($r['coverDays'] < 0 ? 'stok eksi' : (round($r['coverDays']) >= 60 ? round($r['coverDays'] / 30, 1) . ' ay' : (int) round($r['coverDays']) . ' gün'));
            $h .= '<tr style="border-bottom:1px solid #eef1f5">'
                . self::td('<b>' . self::e($r['stockName']) . '</b><br><span style="color:#6b7686;font-family:Consolas,monospace">' . self::e($r['stockCode']) . '</span>')
                . self::td(self::qty($r['onHand'], $r), true) . self::td(self::qty($r['onWay'], $r), true) . self::td(self::qty($r['monthly'], $r), true)
                . self::td('<span style="color:' . ($r['coverDays'] !== null && $r['coverDays'] < $r['lead'] ? '#c4321f' : '#1b2430') . '">' . $cover . '</span>', true)
                . self::td($r['min'] !== null ? self::qty($r['min'], $r) . ' / ' . self::qty($r['max'], $r) : '—', true)
                . ($withSuggest ? self::td($r['suggest'] > 0 ? '<b>~' . self::qty($r['suggest'], $r, true) . '</b>' : '—', true) : '')
                . self::td('<span style="color:#6b7686">' . self::e($r['supplierName'] ?: ($r['supplierCode'] ?: '—')) . '</span>')
                . '</tr>';
        }
        $h .= '</table>';
        if (count($rows) > self::LIST_SIZE) { $h .= '<p style="margin:4px 0 0;color:#6b7686">İlk ' . self::LIST_SIZE . ' gösterildi; tamamı ekranda.</p>'; }
        return $h;
    }

    private function requestTable(array $rows): string
    {
        $h = '<h3 style="margin:18px 0 6px;font-size:14px">Eksik kalan talepler, stokta var <span style="color:#6b7686;font-weight:normal">(son 7 gün, ' . count($rows) . ')</span></h3>';
        if (!$rows) { return $h . '<p style="margin:0;color:#1f8a4c">Yok.</p>'; }
        $h .= '<table cellpadding="5" cellspacing="0" style="border-collapse:collapse;width:100%;font-size:12px">'
            . '<tr style="background:#f3f6fa;color:#6b7686;text-align:left">' . self::th('Talep') . self::th('Talep eden') . self::th('Çıkış')
            . self::th('Eksik kalem', true) . self::th('Stokta olan', true) . '</tr>';
        foreach (array_slice($rows, 0, self::LIST_SIZE) as $r) {
            $h .= '<tr style="border-bottom:1px solid #eef1f5">'
                . self::td('<span style="font-family:Consolas,monospace">' . self::e($r['docNo']) . '</span><br><span style="color:#6b7686">' . date('d.m.Y', strtotime((string) $r['date'])) . '</span>')
                . self::td(self::e($r['toDepot'] . ' · ' . ($r['toName'] ?: '—')))
                . self::td(self::e($r['fromDepot'] . ($r['fromName'] ? ' · ' . $r['fromName'] : '')))
                . self::td('<b style="color:#c4321f">' . $r['missing'] . '</b>', true) . self::td((string) $r['ready'], true) . '</tr>';
        }
        return $h . '</table>';
    }

    /* ---------- Biçim ---------- */

    // Miktar: 2. birim varsa onunla; gereksiz ondalık yok (17.000 → 17)
    private static function qty($q, array $r, bool $ceil = false): string
    {
        $q = (float) $q;
        if ($q <= 0) { return '—'; }
        $per = $r['perUnit2'] ?? null;
        $v = $per ? $q / $per : $q;
        $v = $ceil ? ceil($v - 1e-9) : (abs($v) < 10 && floor($v) != $v ? round($v, 1) : round($v));
        $unit = $per ? $r['unit2'] : $r['unit1'];
        return number_format($v, floor($v) == $v ? 0 : 1, ',', '.') . ' ' . self::e(self::UNITS[$unit] ?? mb_strtolower((string) $unit));
    }
    private static function tile(string $label, int $n, string $color, string $sub): string
    {
        return '<td style="border:1px solid #e3e8ef;border-left:4px solid ' . $color . ';border-radius:6px;padding:8px 12px;min-width:150px">'
             . '<div style="color:#6b7686;font-size:11px;font-weight:600">' . self::e($label) . '</div>'
             . '<div style="font-size:20px;font-weight:700;color:' . ($n > 0 ? $color : '#1b2430') . '">' . $n . '</div>'
             . '<div style="color:#6b7686;font-size:11px">' . self::e($sub) . '</div></td>';
    }
    private static function th(string $s, bool $right = false): string { return '<th style="padding:5px 6px;font-size:11px' . ($right ? ';text-align:right' : '') . '">' . self::e($s) . '</th>'; }
    private static function td(string $html, bool $right = false): string { return '<td style="padding:5px 6px;vertical-align:top' . ($right ? ';text-align:right;white-space:nowrap' : '') . '">' . $html . '</td>'; }
    private static function e($s): string { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }
}
