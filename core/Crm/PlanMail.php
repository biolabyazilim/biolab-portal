<?php
declare(strict_types=1);

namespace Biolab\Core\Crm;

/** Ziyaret planı bildirim mailleri. */
final class PlanMail
{
    /**
     * @param array<string,?string> $rows etiket => değer (boş olanlar yazılmaz)
     * @return array{subject:string, html:string}
     */
    public static function build(string $subject, string $intro, array $rows): array
    {
        $e = static fn ($s): string => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
        $html = '<div style="font-family:Segoe UI,Arial,sans-serif;font-size:13px;color:#1b2430"><p>' . $e($intro) . '</p><table style="border-collapse:collapse">';
        foreach ($rows as $label => $value) {
            if ((string) $value === '') { continue; }
            $html .= '<tr><td style="border:1px solid #e3e8ef;padding:6px 10px"><b>' . $e($label) . '</b></td>'
                . '<td style="border:1px solid #e3e8ef;padding:6px 10px">' . nl2br($e($value)) . '</td></tr>';
        }
        $html .= '</table><p style="color:#6b7686;font-size:11px">Bu mail Bio CRM\'den gönderilmiştir.</p></div>';
        return ['subject' => trim(preg_replace('/\s+/', ' ', $subject)), 'html' => $html];
    }
}
