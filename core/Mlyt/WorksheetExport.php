<?php
declare(strict_types=1);

namespace Biolab\Core\Mlyt;

/**
 * Çalışma sayfasının Excel çıktısı. Ekran hesaplanmış değerleri ve biçimleri gönderir; burada xlsx'e yazılır
 * (formüller değil sonuçlar: MLYT() / MALZEME() Excel'de yoktur).
 *
 *   cells:  [[{v: sayı | metin | null, m?: {b, i, bg, fg, al, nf, wrap, bd}}, …], …]
 *   merges: [{row, col, rowspan, colspan}]   widths: [piksel, …]
 *
 * Her farklı biçim birleşimi için styles.xml'e bir xf yazılır (yazı tipi, dolgu, kenarlık, sayı biçimi, hizalama).
 */
final class WorksheetExport
{
    private const NUMFMT = [   // ekrandaki biçim → Excel biçim kodu (Türkçe Excel ayırıcıları kendisi gösterir)
        'n0' => '#,##0', 'n2' => '#,##0.00', 'n4' => '#,##0.0000', 'try' => '#,##0.00 "₺"',
        'usd' => '"$"#,##0.00', 'eur' => '"€"#,##0.00', 'pct' => '0%', 'auto' => '#,##0.####',
    ];
    private const MAX_ROWS = 5000;
    private const MAX_COLS = 200;

    /** @var array<string,int> */ private array $fonts = [];
    /** @var array<string,int> */ private array $fills = [];
    /** @var array<string,int> */ private array $numFmts = [];
    /** @var array<string,int> */ private array $xfs = [];
    /** @var list<string> */ private array $fontXml = [];
    /** @var list<string> */ private array $fillXml = [];
    /** @var list<string> */ private array $xfXml = [];

    public function __construct(private string $title, private array $cells, private array $merges, private array $widths) {}

    public function fileName(): string
    {
        $t = trim(preg_replace('/[\\\\\/:*?"<>|]+/u', ' ', $this->title)) ?: 'Çalışma sayfası';
        return mb_substr($t, 0, 80) . ' - ' . date('d.m.Y') . '.xlsx';
    }

    public function bytes(): string
    {
        // 0: varsayılan yazı tipi / dolgu / xf
        $this->fontKey(false, false, null);
        $this->fillXml = ['<fill><patternFill patternType="none"/></fill>', '<fill><patternFill patternType="gray125"/></fill>'];
        $this->xfKey([], null);

        $w = new XlsxWriter();
        $widths = [];
        foreach (array_slice($this->widths, 0, self::MAX_COLS) as $px) {
            $widths[] = max(4, round(((float) $px) / 7, 1));   // piksel → karakter
        }
        $s = $w->sheet(mb_substr($this->title, 0, 31) ?: 'Sayfa', $widths);

        foreach (array_slice($this->cells, 0, self::MAX_ROWS) as $row) {
            $out = [];
            foreach (array_slice(is_array($row) ? $row : [], 0, self::MAX_COLS) as $cell) {
                $cell = is_array($cell) ? $cell : ['v' => $cell];
                $v = $cell['v'] ?? null;
                $m = is_array($cell['m'] ?? null) ? $cell['m'] : [];
                if (is_bool($v)) { $v = $v ? 'DOĞRU' : 'YANLIŞ'; }
                if (is_float($v) || is_int($v)) {
                    $nf = $m['nf'] ?? null;
                    if ($nf === null || $nf === '' || !isset(self::NUMFMT[$nf])) { $nf = (floor($v) == $v) ? null : 'auto'; }
                } else {
                    $v = $v === null ? null : (string) $v;
                    $nf = null;
                }
                $style = $this->xfKey($m, $nf);
                $out[] = ['v' => $v, 's' => $style ?: null];
            }
            $s->row($out);
        }
        foreach ($this->merges as $mg) {
            $r = (int) ($mg['row'] ?? -1); $c = (int) ($mg['col'] ?? -1);
            $rs = (int) ($mg['rowspan'] ?? 1); $cs = (int) ($mg['colspan'] ?? 1);
            if ($r < 0 || $c < 0 || ($rs < 2 && $cs < 2)) { continue; }
            $s->merge(XlsxWriter::col($c + 1) . ($r + 1) . ':' . XlsxWriter::col($c + $cs) . ($r + $rs));
        }
        $w->setStylesXml($this->stylesXml());
        return $w->bytes();
    }

    private function fontKey(bool $b, bool $i, ?string $fg): int
    {
        $k = ($b ? 'b' : '') . ($i ? 'i' : '') . '|' . ($fg ?? '');
        if (!isset($this->fonts[$k])) {
            $this->fonts[$k] = count($this->fontXml);
            $this->fontXml[] = '<font>' . ($b ? '<b/>' : '') . ($i ? '<i/>' : '') . '<sz val="10"/>'
                . ($fg ? '<color rgb="FF' . $fg . '"/>' : '') . '<name val="Calibri"/></font>';
        }
        return $this->fonts[$k];
    }

    private function fillKey(?string $bg): int
    {
        if ($bg === null) { return 0; }
        if (!isset($this->fills[$bg])) {
            $this->fills[$bg] = count($this->fillXml);
            $this->fillXml[] = '<fill><patternFill patternType="solid"><fgColor rgb="FF' . $bg . '"/><bgColor indexed="64"/></patternFill></fill>';
        }
        return $this->fills[$bg];
    }

    private function numFmtKey(?string $nf): int
    {
        if ($nf === null) { return 0; }
        if (!isset($this->numFmts[$nf])) { $this->numFmts[$nf] = 164 + count($this->numFmts); }
        return $this->numFmts[$nf];
    }

    private function xfKey(array $m, ?string $nf): int
    {
        $b = !empty($m['b']); $i = !empty($m['i']); $wrap = !empty($m['wrap']); $bd = !empty($m['bd']);
        $fg = self::color($m['fg'] ?? null); $bg = self::color($m['bg'] ?? null);
        $al = in_array($m['al'] ?? '', ['l', 'c', 'r'], true) ? $m['al'] : null;
        $k = implode('|', [(int) $b, (int) $i, (int) $wrap, (int) $bd, $fg, $bg, $al, $nf]);
        if (isset($this->xfs[$k])) { return $this->xfs[$k]; }
        $font = $this->fontKey($b, $i, $fg);
        $fill = $this->fillKey($bg);
        $num = $this->numFmtKey($nf);
        $align = ($al || $wrap) ? '<alignment' . ($al ? ' horizontal="' . ['l' => 'left', 'c' => 'center', 'r' => 'right'][$al] . '"' : '')
            . ' vertical="center"' . ($wrap ? ' wrapText="1"' : '') . '/>' : '';
        $this->xfs[$k] = count($this->xfXml);
        $this->xfXml[] = '<xf numFmtId="' . $num . '" fontId="' . $font . '" fillId="' . $fill . '" borderId="' . ($bd ? 1 : 0) . '" xfId="0"'
            . ($num ? ' applyNumberFormat="1"' : '') . ($font ? ' applyFont="1"' : '') . ($fill ? ' applyFill="1"' : '') . ($bd ? ' applyBorder="1"' : '')
            . ($align ? ' applyAlignment="1">' . $align . '</xf>' : '/>');
        return $this->xfs[$k];
    }

    /** "#fff59d" → "FFF59D"; geçersizse null */
    private static function color(?string $c): ?string
    {
        return ($c !== null && preg_match('/^#([0-9a-fA-F]{6})$/', $c, $m)) ? strtoupper($m[1]) : null;
    }

    private function stylesXml(): string
    {
        $nf = '';
        foreach ($this->numFmts as $code => $id) {
            $nf .= '<numFmt numFmtId="' . $id . '" formatCode="' . XlsxWriter::x(self::NUMFMT[$code]) . '"/>';
        }
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . ($nf ? '<numFmts count="' . count($this->numFmts) . '">' . $nf . '</numFmts>' : '')
            . '<fonts count="' . count($this->fontXml) . '">' . implode('', $this->fontXml) . '</fonts>'
            . '<fills count="' . count($this->fillXml) . '">' . implode('', $this->fillXml) . '</fills>'
            . '<borders count="2"><border><left/><right/><top/><bottom/><diagonal/></border>'
            . '<border><left style="thin"><color rgb="FF000000"/></left><right style="thin"><color rgb="FF000000"/></right>'
            . '<top style="thin"><color rgb="FF000000"/></top><bottom style="thin"><color rgb="FF000000"/></bottom><diagonal/></border></borders>'
            . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            . '<cellXfs count="' . count($this->xfXml) . '">' . implode('', $this->xfXml) . '</cellXfs>'
            . '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
            . '</styleSheet>';
    }
}
