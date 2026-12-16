<?php
/**
 * Saha Takip ekran PHP'leri için: ölümcül PHP hatası (Fatal, bellek, eksik sınıf...) boş 500 yerine
 * ekranın tanıdığı JSON cevabı olarak döner; hata metni, dosya ve satır kırmızı mesaj kutusunda görünür.
 * Her ekran PHP'sinin en başında: require __DIR__ . '/../../common/sht-fatal.php';
 */
register_shutdown_function(static function (): void {
    $e = error_get_last();
    if ($e === null || !in_array($e['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_RECOVERABLE_ERROR], true)) {
        return;
    }
    while (ob_get_level() > 0) { @ob_end_clean(); }
    if (!headers_sent()) {
        http_response_code(200);
        header('Content-Type: application/json; charset=utf-8');
    }
    $root = dirname(__DIR__, 4);   // biolab-portal kökü: cevapta yol kısalsın
    $file = str_replace([$root, '\\'], ['', '/'], (string) $e['file']);
    echo json_encode([
        'resCode'   => 500,
        'resMsg'    => 'PHP hatası: ' . strtok((string) $e['message'], "\n") . ' (' . $file . ':' . $e['line'] . ')',
        'resObject' => null,
    ], JSON_UNESCAPED_UNICODE);
});
