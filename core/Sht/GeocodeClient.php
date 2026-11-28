<?php
declare(strict_types=1);

namespace Biolab\Core\Sht;

/**
 * Ters adres (koordinat → okunur adres) istemcisi — OpenStreetMap Nominatim (https://nominatim.org).
 * Kullanım: haritada kişinin son konumu ("Son konum: 14:32 · Ansızca Mh., Kemalpaşa / İzmir") ve "konum gelmiyor" bildirimi.
 *
 * Adres config.php'de (yoksa herkese açık Nominatim):
 *   'geocoding' => ['url' => 'https://nominatim.openstreetmap.org'],
 * Servise yalnız koordinat gider (isim / kişi bilgisi gitmez). Herkese açık sunucunun kuralı: saniyede en çok 1 istek,
 * sonuç önbelleğe alınmalı. Bu yüzden:
 *   - ~20 m'lik ızgaraya yuvarlanan nokta dosya önbelleğinde 30 gün tutulur (aynı yer ikinci kez sorulmaz),
 *   - istekler arası en az 1,1 sn (kilit dosyası),
 *   - ulaşılamazsa null: çağıran adressiz devam eder.
 * Yoğun kullanımda (çok personel) kendi Nominatim sunucumuz kurulup adres değiştirilmeli.
 */
final class GeocodeClient
{
    private const DEFAULT_URL = 'https://nominatim.openstreetmap.org';
    private const TIMEOUT_SECONDS = 4;
    private const CACHE_DAYS = 30;
    private const GRID = 5000;   // 1/5000 derece ≈ 22 m

    public function __construct(private string $baseUrl) {}

    public static function fromConfig(): self
    {
        static $settings = null;
        $settings ??= require dirname(__DIR__, 2) . '/config.php';
        $url = trim((string) ($settings['geocoding']['url'] ?? ''));
        return new self(rtrim($url !== '' ? $url : self::DEFAULT_URL, '/'));
    }

    /** Okunur kısa adres ("Cadde No, Mahalle, İlçe / İl"); bulunamazsa / ulaşılamazsa null. $cacheOnly: servise gitmez */
    public function address(float $lat, float $lon, bool $cacheOnly = false): ?string
    {
        if (abs($lat) > 90 || abs($lon) > 180) { return null; }
        $rl = round($lat * self::GRID) / self::GRID;
        $ro = round($lon * self::GRID) / self::GRID;
        $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'sht_geocode';
        $file = $dir . DIRECTORY_SEPARATOR . sprintf('%.4f_%.4f.txt', $rl, $ro);
        if (is_file($file) && filemtime($file) > time() - self::CACHE_DAYS * 86400) {
            $v = (string) file_get_contents($file);
            return $v !== '' ? $v : null;   // boş = daha önce bulunamadı
        }
        if ($cacheOnly) { return null; }
        $addr = $this->fetch($rl, $ro, $dir);
        if ($addr !== false) {
            if (!is_dir($dir)) { @mkdir($dir, 0775, true); }
            @file_put_contents($file, (string) $addr);
        }
        return $addr === false ? null : $addr;
    }

    /** @return string|null|false  false = ulaşılamadı (önbelleğe yazılmaz, sonra yeniden denenir) */
    private function fetch(float $lat, float $lon, string $dir): string|null|false
    {
        if (!is_dir($dir)) { @mkdir($dir, 0775, true); }
        $lock = @fopen($dir . DIRECTORY_SEPARATOR . '.rate', 'c+');
        if ($lock === false) { return false; }
        try {
            if (!flock($lock, LOCK_EX)) { return false; }
            $last = (float) trim((string) stream_get_contents($lock));
            $wait = 1.1 - (microtime(true) - $last);
            if ($wait > 0) { usleep((int) ($wait * 1e6)); }
            $url = sprintf('%s/reverse?format=jsonv2&lat=%.5f&lon=%.5f&zoom=18&addressdetails=1&accept-language=tr', $this->baseUrl, $lat, $lon);
            $body = @file_get_contents($url, false, stream_context_create(['http' => [
                'method'        => 'GET',
                'header'        => "Accept: application/json\r\nUser-Agent: BiolabSahaTakip/1.0\r\n",
                'timeout'       => self::TIMEOUT_SECONDS,
                'ignore_errors' => true,
            ]]));
            ftruncate($lock, 0); rewind($lock); fwrite($lock, (string) microtime(true)); fflush($lock);
            if ($body === false) { return false; }
            $data = json_decode((string) $body, true);
            if (!is_array($data)) { return false; }
            if (isset($data['error'])) { return null; }
            return self::format((array) ($data['address'] ?? [])) ?? (isset($data['display_name']) ? mb_substr((string) $data['display_name'], 0, 120) : null);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** Nominatim adres parçaları → "Atatürk Cd. 12, Ansızca Mh., Kemalpaşa / İzmir" */
    public static function format(array $a): ?string
    {
        $road = $a['road'] ?? $a['pedestrian'] ?? $a['footway'] ?? $a['path'] ?? null;
        $street = $road !== null ? trim($road . (isset($a['house_number']) ? ' ' . $a['house_number'] : '')) : ($a['amenity'] ?? $a['industrial'] ?? null);
        $hood = $a['neighbourhood'] ?? $a['suburb'] ?? $a['quarter'] ?? $a['village'] ?? $a['hamlet'] ?? null;
        $district = $a['town'] ?? $a['county'] ?? $a['city_district'] ?? $a['district'] ?? null;
        $province = $a['province'] ?? $a['state'] ?? $a['city'] ?? null;
        if ($district !== null && $province !== null && mb_strtolower($district) === mb_strtolower($province)) { $district = null; }
        $place = implode(' / ', array_filter([$district, $province]));
        $parts = array_values(array_unique(array_filter([$street, $hood, $place !== '' ? $place : null])));
        return $parts ? implode(', ', $parts) : null;
    }
}
