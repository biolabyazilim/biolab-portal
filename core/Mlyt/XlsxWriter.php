<?php
declare(strict_types=1);

namespace Biolab\Core\Mlyt;

/**
 * Bağımlılıksız xlsx yazıcı (PhpSpreadsheet yok; xlsx bir zip + XML'dir). Maliyet Excel çıktıları için yeterli kadar:
 * metin, sayı, formül (Excel açılışta yeniden hesaplar), birkaç sabit stil, kolon genişliği, başlık satırını dondurma, filtre.
 *
 *   $w = new XlsxWriter();
 *   $s = $w->sheet('PATOLOJİ', [10, 40, 14]);                  // kolon genişlikleri (karakter)
 *   $s->row(['Kod', 'Adı', 'Toplam'], XlsxWriter::HEADER);      // tüm satıra tek stil
 *   $s->row(['PAT09', 'ABORTUS', ['f' => 'SUM(G2:Q2)', 'v' => 9.3, 's' => XlsxWriter::MONEY_TOTAL]]);
 *   $bytes = $w->bytes();
 *
 * Hücre: skaler (null = boş) ya da ['v' => değer, 'f' => formül ("=" olmadan), 's' => stil].
 */
final class XlsxWriter
{
    public const TEXT        = 2;   // ince kenarlıklı metin
    public const HEADER      = 1;   // kalın, yeşil zemin, ortalı, satır kaydırmalı
    public const MONEY       = 3;   // #,##0.00
    public const MONEY_TOTAL = 4;   // #,##0.00 kalın, mavi zemin
    public const UNIT_COST   = 5;   // #,##0.0000
    public const WARN        = 6;   // sarı zeminli metin
    public const NUMBER      = 7;   // genel sayı
    public const TITLE       = 8;   // kalın, kenarlıksız
    public const BOX_LABEL   = 9;   // siyah ince kenarlıklı, kalın, dikey ortalı (antet kutusu etiketi)
    public const BOX_VALUE   = 10;  // siyah ince kenarlıklı, dikey ortalı (antet kutusu değeri)
    public const BOX_TITLE   = 11;  // siyah ince kenarlıklı, kalın 12 pt, yatay + dikey ortalı (antet başlığı)
    public const WRAP        = 12;  // ince kenarlıklı, satır kaydırmalı, üste hizalı (uzun metinli veri satırı)
    public const NOTE        = 13;  // kenarlıksız, 8 pt, satır kaydırmalı (dipnot)

    /** @var list<XlsxSheet> */
    private array $sheets = [];

    /** Özel stil tablosu (styles.xml); verilmezse sabit STYLES kullanılır (çalışma sayfası çıktısı kendi stillerini üretir) */
    private ?string $stylesXml = null;

    public function setStylesXml(string $xml): self
    {
        $this->stylesXml = $xml;
        return $this;
    }

    public function sheet(string $name, array $widths = []): XlsxSheet
    {
        // Excel sayfa adı: en çok 31 karakter, [ ] : * ? / \ yok
        $name = mb_substr(preg_replace('/[\[\]:*?\/\\\\]/u', ' ', $name), 0, 31);
        return $this->sheets[] = new XlsxSheet($name, $widths);
    }

    public function bytes(): string
    {
        $tmp = tempnam(sys_get_temp_dir(), 'xlsx');
        $zip = new \ZipArchive();
        if ($zip->open($tmp, \ZipArchive::OVERWRITE) !== true) {
            throw new \RuntimeException('Excel dosyası oluşturulamadı.');
        }
        $n = count($this->sheets);
        $zip->addFromString('[Content_Types].xml', $this->contentTypes($n));
        $zip->addFromString('_rels/.rels',
            '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            . '</Relationships>');
        $zip->addFromString('xl/workbook.xml', $this->workbook());
        $zip->addFromString('xl/_rels/workbook.xml.rels', $this->workbookRels($n));
        $zip->addFromString('xl/styles.xml', $this->stylesXml ?? self::STYLES);
        $drawing = 0;
        foreach ($this->sheets as $i => $s) {
            $zip->addFromString('xl/worksheets/sheet' . ($i + 1) . '.xml', $s->xml());
            if ($s->image !== null) {   // sayfadaki görsel: çizim parçası + ilişkiler + medya
                $drawing++;
                $zip->addFromString('xl/worksheets/_rels/sheet' . ($i + 1) . '.xml.rels',
                    '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                    . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/drawing" Target="../drawings/drawing' . $drawing . '.xml"/></Relationships>');
                $zip->addFromString('xl/drawings/drawing' . $drawing . '.xml', $s->drawingXml());
                $zip->addFromString('xl/drawings/_rels/drawing' . $drawing . '.xml.rels',
                    '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                    . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/image" Target="../media/image' . $drawing . '.png"/></Relationships>');
                $zip->addFromString('xl/media/image' . $drawing . '.png', $s->image['png']);
            }
        }
        $zip->close();
        $bytes = (string) file_get_contents($tmp);
        @unlink($tmp);
        return $bytes;
    }

    public static function col(int $index): string
    {
        $s = '';
        for ($n = $index; $n > 0; $n = intdiv($n - 1, 26)) {
            $s = chr(65 + ($n - 1) % 26) . $s;
        }
        return $s;
    }

    /** Formülde sayfa adı: 'MALZEME FİYATLARI'!H7 */
    public static function ref(string $sheet, string $cell): string
    {
        return "'" . str_replace("'", "''", $sheet) . "'!" . $cell;
    }

    private function contentTypes(int $n): string
    {
        $sheets = '';
        for ($i = 1; $i <= $n; $i++) {
            $sheets .= '<Override PartName="/xl/worksheets/sheet' . $i . '.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
        }
        $d = 0;
        foreach ($this->sheets as $s) {
            if ($s->image !== null) {
                $d++;
                $sheets .= '<Override PartName="/xl/drawings/drawing' . $d . '.xml" ContentType="application/vnd.openxmlformats-officedocument.drawing+xml"/>';
            }
        }
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Default Extension="png" ContentType="image/png"/>'
            . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
            . $sheets . '</Types>';
    }

    private function workbook(): string
    {
        $sheets = '';
        foreach ($this->sheets as $i => $s) {
            $sheets .= '<sheet name="' . self::x($s->name) . '" sheetId="' . ($i + 1) . '" r:id="rId' . ($i + 1) . '"/>';
        }
        $names = '';
        foreach ($this->sheets as $i => $s) {
            if ($s->printTitleRow() !== null) {   // yazdırmada başlık satırı her sayfada yinelenir
                $names .= '<definedName name="_xlnm.Print_Titles" localSheetId="' . $i . '">' . self::x(self::ref($s->name, '$' . $s->printTitleRow() . ':$' . $s->printTitleRow())) . '</definedName>';
            }
            if ($s->filterRef !== null) {   // otomatik filtre için gizli ad (Excel bunu bekler)
                $names .= '<definedName name="_xlnm._FilterDatabase" localSheetId="' . $i . '" hidden="1">'
                    . self::x(self::ref($s->name, $s->absRef($s->filterRef))) . '</definedName>';
            }
        }
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<sheets>' . $sheets . '</sheets>'
            . ($names ? '<definedNames>' . $names . '</definedNames>' : '')
            . '<calcPr calcId="191029" fullCalcOnLoad="1"/>'   // açılışta formüller yeniden hesaplanır
            . '</workbook>';
    }

    private function workbookRels(int $n): string
    {
        $rels = '';
        for ($i = 1; $i <= $n; $i++) {
            $rels .= '<Relationship Id="rId' . $i . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet' . $i . '.xml"/>';
        }
        $rels .= '<Relationship Id="rId' . ($n + 1) . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>';
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">' . $rels . '</Relationships>';
    }

    public static function x(string $s): string
    {
        // XML'de geçersiz kontrol karakterleri atılır
        return htmlspecialchars(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $s), ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    private const STYLES = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
        . '<numFmts count="2"><numFmt numFmtId="164" formatCode="#,##0.00"/><numFmt numFmtId="165" formatCode="#,##0.0000"/></numFmts>'
        . '<fonts count="4"><font><sz val="10"/><name val="Calibri"/></font><font><b/><sz val="10"/><name val="Calibri"/></font><font><b/><sz val="12"/><name val="Calibri"/></font><font><sz val="8"/><name val="Calibri"/></font></fonts>'
        . '<fills count="5">'
        . '<fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill>'
        . '<fill><patternFill patternType="solid"><fgColor rgb="FFC6E0B4"/><bgColor indexed="64"/></patternFill></fill>'
        . '<fill><patternFill patternType="solid"><fgColor rgb="FFFFF2CC"/><bgColor indexed="64"/></patternFill></fill>'
        . '<fill><patternFill patternType="solid"><fgColor rgb="FFDDEBF7"/><bgColor indexed="64"/></patternFill></fill>'
        . '</fills>'
        . '<borders count="3"><border><left/><right/><top/><bottom/><diagonal/></border>'
        . '<border><left style="thin"><color rgb="FFBFBFBF"/></left><right style="thin"><color rgb="FFBFBFBF"/></right>'
        . '<top style="thin"><color rgb="FFBFBFBF"/></top><bottom style="thin"><color rgb="FFBFBFBF"/></bottom><diagonal/></border>'
        . '<border><left style="thin"><color rgb="FF000000"/></left><right style="thin"><color rgb="FF000000"/></right><top style="thin"><color rgb="FF000000"/></top><bottom style="thin"><color rgb="FF000000"/></bottom><diagonal/></border></borders>'
        . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
        . '<cellXfs count="14">'
        . '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'                                                                  // 0 varsayılan
        . '<xf numFmtId="0" fontId="1" fillId="2" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1">'
        .   '<alignment horizontal="center" vertical="center" wrapText="1"/></xf>'                                                        // 1 başlık
        . '<xf numFmtId="0" fontId="0" fillId="0" borderId="1" xfId="0" applyBorder="1"/>'                                                // 2 metin
        . '<xf numFmtId="164" fontId="0" fillId="0" borderId="1" xfId="0" applyNumberFormat="1" applyBorder="1"/>'                        // 3 TL
        . '<xf numFmtId="164" fontId="1" fillId="4" borderId="1" xfId="0" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1"/>' // 4 toplam
        . '<xf numFmtId="165" fontId="0" fillId="0" borderId="1" xfId="0" applyNumberFormat="1" applyBorder="1"/>'                        // 5 birim maliyet
        . '<xf numFmtId="0" fontId="0" fillId="3" borderId="1" xfId="0" applyFill="1" applyBorder="1"/>'                                  // 6 uyarı
        . '<xf numFmtId="0" fontId="0" fillId="0" borderId="1" xfId="0" applyBorder="1"/>'                                                // 7 sayı
        . '<xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/>'                                                  // 8 başlık yazısı
        . '<xf numFmtId="0" fontId="1" fillId="0" borderId="2" xfId="0" applyFont="1" applyBorder="1" applyAlignment="1"><alignment vertical="center" wrapText="1"/></xf>'                 // 9 antet etiketi
        . '<xf numFmtId="0" fontId="0" fillId="0" borderId="2" xfId="0" applyBorder="1" applyAlignment="1"><alignment vertical="center" wrapText="1"/></xf>'                            // 10 antet değeri
        . '<xf numFmtId="0" fontId="2" fillId="0" borderId="2" xfId="0" applyFont="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center" wrapText="1"/></xf>' // 11 antet başlığı
        . '<xf numFmtId="0" fontId="0" fillId="0" borderId="1" xfId="0" applyBorder="1" applyAlignment="1"><alignment vertical="top" wrapText="1"/></xf>'                               // 12 kaydırmalı veri
        . '<xf numFmtId="0" fontId="3" fillId="0" borderId="0" xfId="0" applyFont="1" applyAlignment="1"><alignment vertical="top" wrapText="1"/></xf>'                                  // 13 dipnot
        . '</cellXfs>'
        . '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
        . '</styleSheet>';
}

/** XlsxWriter'ın tek sayfası */
final class XlsxSheet
{
    /** @var list<string> */
    private array $rows = [];
    private int $maxCol = 0;
    private ?int $freezeRow = null;
    public ?string $filterRef = null;
    /** @var array{png:string, col:int, row:int, w:int, h:int, offX:int, offY:int}|null */
    public ?array $image = null;
    /** @var list<string> */
    private array $merges = [];
    /** @var array<int,float> satır no => yükseklik (pt) */
    private array $heights = [];
    private bool $landscape = false;
    private ?int $titleRow = null;

    public function __construct(public readonly string $name, private array $widths) {}

    /** Satır ekler, satır numarasını döndürür (1'den) */
    public function row(array $cells, ?int $style = null, ?float $height = null): int
    {
        $r = count($this->rows) + 1;
        if ($height !== null) {
            $this->heights[$r] = $height;
        }
        $xml = '';
        foreach (array_values($cells) as $i => $cell) {
            $ref = XlsxWriter::col($i + 1) . $r;
            $v = is_array($cell) ? ($cell['v'] ?? null) : $cell;
            $f = is_array($cell) ? ($cell['f'] ?? null) : null;
            $s = is_array($cell) && isset($cell['s']) ? $cell['s'] : $style;
            $sAttr = $s !== null ? ' s="' . $s . '"' : '';
            if ($f !== null) {
                $xml .= '<c r="' . $ref . '"' . $sAttr . (is_string($v) ? ' t="str"' : '') . '><f>' . XlsxWriter::x($f) . '</f>'
                    . ($v !== null && $v !== '' ? '<v>' . XlsxWriter::x(is_string($v) ? $v : self::num($v)) . '</v>' : '') . '</c>';
            } elseif ($v === null || $v === '') {
                if ($sAttr !== '') { $xml .= '<c r="' . $ref . '"' . $sAttr . '/>'; }
            } elseif (is_int($v) || is_float($v)) {
                $xml .= '<c r="' . $ref . '"' . $sAttr . '><v>' . self::num($v) . '</v></c>';
            } else {
                $xml .= '<c r="' . $ref . '"' . $sAttr . ' t="inlineStr"><is><t xml:space="preserve">' . XlsxWriter::x((string) $v) . '</t></is></c>';
            }
        }
        $this->maxCol = max($this->maxCol, count($cells));
        $this->rows[] = '<row r="' . $r . '"' . (isset($this->heights[$r]) ? ' ht="' . $this->heights[$r] . '" customHeight="1"' : '') . '>' . $xml . '</row>';
        return $r;
    }

    /** Bu satırın altını dondurur (başlık kaydırırken görünür kalır) */
    public function freeze(int $row): self
    {
        $this->freezeRow = $row;
        return $this;
    }

    /** Otomatik filtre: başlık satırından son satıra */
    public function autoFilter(int $headerRow, int $lastCol): self
    {
        $this->filterRef = 'A' . $headerRow . ':' . XlsxWriter::col($lastCol) . max($headerRow, count($this->rows));
        return $this;
    }

    /** Hücreleri birleştirir (örn. 'C1:N4'); kenarlık için aralıktaki her hücreye stil verilmelidir */
    public function merge(string $ref): self
    {
        $this->merges[] = $ref;
        return $this;
    }

    /** PNG görsel: sol üst hücre (1'den), piksel boyutu ve hücre içi kayma (piksel) */
    public function image(string $png, int $col, int $row, int $w, int $h, int $offX = 0, int $offY = 0): self
    {
        $this->image = ['png' => $png, 'col' => $col, 'row' => $row, 'w' => $w, 'h' => $h, 'offX' => $offX, 'offY' => $offY];
        return $this;
    }

    /** Yazdırma: A4 yatay, tüm sütunlar tek sayfa genişliğine sığar; $titleRow başlık satırı her sayfada yinelenir */
    public function printSetup(bool $landscape = true, ?int $titleRow = null): self
    {
        $this->landscape = $landscape;
        $this->titleRow = $titleRow;
        return $this;
    }

    public function printTitleRow(): ?int
    {
        return $this->titleRow;
    }

    public function drawingXml(): string
    {
        $i = $this->image;
        $emu = 9525;
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<xdr:wsDr xmlns:xdr="http://schemas.openxmlformats.org/drawingml/2006/spreadsheetDrawing" xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<xdr:oneCellAnchor><xdr:from><xdr:col>' . ($i['col'] - 1) . '</xdr:col><xdr:colOff>' . ($i['offX'] * $emu) . '</xdr:colOff><xdr:row>' . ($i['row'] - 1) . '</xdr:row><xdr:rowOff>' . ($i['offY'] * $emu) . '</xdr:rowOff></xdr:from>'
            . '<xdr:ext cx="' . ($i['w'] * $emu) . '" cy="' . ($i['h'] * $emu) . '"/>'
            . '<xdr:pic><xdr:nvPicPr><xdr:cNvPr id="2" name="Logo"/><xdr:cNvPicPr><a:picLocks noChangeAspect="1"/></xdr:cNvPicPr></xdr:nvPicPr>'
            . '<xdr:blipFill><a:blip r:embed="rId1"/><a:stretch><a:fillRect/></a:stretch></xdr:blipFill>'
            . '<xdr:spPr><a:xfrm><a:off x="0" y="0"/><a:ext cx="' . ($i['w'] * $emu) . '" cy="' . ($i['h'] * $emu) . '"/></a:xfrm><a:prstGeom prst="rect"><a:avLst/></a:prstGeom></xdr:spPr></xdr:pic>'
            . '<xdr:clientData/></xdr:oneCellAnchor></xdr:wsDr>';
    }

    public function absRef(string $ref): string
    {
        return preg_replace('/([A-Z]+)(\d+)/', '\$$1\$$2', $ref);
    }

    public function xml(): string
    {
        $view = '<sheetView workbookViewId="0">';
        if ($this->freezeRow) {
            $top = 'A' . ($this->freezeRow + 1);
            $view .= '<pane ySplit="' . $this->freezeRow . '" topLeftCell="' . $top . '" activePane="bottomLeft" state="frozen"/>'
                . '<selection pane="bottomLeft" activeCell="' . $top . '" sqref="' . $top . '"/>';
        }
        $view .= '</sheetView>';

        $cols = '';
        foreach ($this->widths as $i => $w) {
            $cols .= '<col min="' . ($i + 1) . '" max="' . ($i + 1) . '" width="' . $w . '" customWidth="1"/>';
        }
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . ($this->landscape ? '<sheetPr><pageSetUpPr fitToPage="1"/></sheetPr>' : '')
            . '<sheetViews>' . $view . '</sheetViews>'
            . '<sheetFormatPr defaultRowHeight="13.5"/>'
            . ($cols ? '<cols>' . $cols . '</cols>' : '')
            . '<sheetData>' . implode('', $this->rows) . '</sheetData>'
            . ($this->filterRef ? '<autoFilter ref="' . $this->filterRef . '"/>' : '')
            . ($this->merges ? '<mergeCells count="' . count($this->merges) . '">' . implode('', array_map(fn (string $m): string => '<mergeCell ref="' . $m . '"/>', $this->merges)) . '</mergeCells>' : '')
            . ($this->landscape ? '<pageMargins left="0.4" right="0.4" top="0.5" bottom="0.6" header="0.3" footer="0.3"/><pageSetup paperSize="9" orientation="landscape" fitToWidth="1" fitToHeight="0"/>'
                . '<headerFooter><oddFooter>&amp;L&amp;8FR73   YAYIN TR.: 01.07.2025   REV.NO: 01   REV.TR.: 09.11.2026&amp;C&amp;8BASILI HALİ KONTROLSÜZ KOPYADIR&amp;R&amp;8SAYFA &amp;P / &amp;N</oddFooter></headerFooter>' : '')
            . ($this->image ? '<drawing r:id="rId1"/>' : '')
            . '</worksheet>';
    }

    private static function num(int|float $v): string
    {
        // Ondalık ayırıcı nokta, bilimsel gösterim yok
        return is_int($v) ? (string) $v : rtrim(rtrim(number_format($v, 10, '.', ''), '0'), '.');
    }
}
