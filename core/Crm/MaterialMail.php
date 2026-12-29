<?php
declare(strict_types=1);

namespace Biolab\Core\Crm;

/** Malzeme talebi maili: bir birime yalnız o birimin satırları gider. */
final class MaterialMail
{
    /**
     * @param array<string,?string> $customer etiket => değer (boş olanlar yazılmaz)
     * @param list<array{name:string,qty:int,measure:?string}> $lines
     * @return array{subject:string, html:string}
     */
    public static function build(string $unitName, string $customerName, array $customer, array $lines, ?string $note, string $sender): array
    {
        $e = static fn ($s): string => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
        $td = 'style="border:1px solid #e3e8ef;padding:6px 10px;text-align:left"';
        $html = '<div style="font-family:Segoe UI,Arial,sans-serif;font-size:13px;color:#1b2430">'
            . '<p>Merhaba ' . $e($unitName) . ',</p><p>Aşağıdaki müşteri için malzeme talebimizdir.</p><p>';
        foreach ($customer as $label => $value) {
            if ((string) $value !== '') { $html .= '<b>' . $e($label) . ':</b> ' . $e($value) . '<br>'; }
        }
        $html .= '</p><table style="border-collapse:collapse"><tr><th ' . $td . '>Malzeme</th><th ' . $td . '>Miktar</th><th ' . $td . '>Birim</th></tr>';
        foreach ($lines as $l) {
            $html .= '<tr><td ' . $td . '>' . $e($l['name']) . '</td><td ' . $td . '>' . $e($l['qty']) . '</td><td ' . $td . '>' . $e($l['measure']) . '</td></tr>';
        }
        $html .= '</table>' . ($note === null ? '' : '<p><b>Not:</b> ' . nl2br($e($note)) . '</p>')
            . '<p>Talep eden: ' . $e($sender) . '</p><p style="color:#6b7686;font-size:11px">Bu mail Bio CRM\'den gönderilmiştir.</p></div>';
        return ['subject' => 'Malzeme talebi · ' . $customerName, 'html' => $html];
    }
}
