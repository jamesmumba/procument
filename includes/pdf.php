<?php
/**
 * Minimal PDF writer: A4 pages with Helvetica text and lines.
 * Measured from the top left, in points.
 */
class SimplePdf {
    const WIDTH = 595;
    const HEIGHT = 842;
    private $pages = [];

    public function addPage() {
        $this->pages[] = '';
    }

    public function text($x, $y, $text, $size = 10, $bold = false) {
        $encoded = @iconv('UTF-8', 'Windows-1252//TRANSLIT', (string)$text);
        $encoded = $encoded === false ? preg_replace('/[^\x20-\x7E]/', '?', (string)$text) : $encoded;
        $escaped = str_replace(['\\', '(', ')', "\r", "\n"], ['\\\\', '\\(', '\\)', ' ', ' '], $encoded);
        $this->pages[count($this->pages) - 1] .= sprintf("BT /F%d %.1F Tf %.2F %.2F Td (%s) Tj ET\n", $bold ? 2 : 1, $size, $x, self::HEIGHT - $y, $escaped);
    }

    public function line($x1, $y, $x2) {
        $this->pages[count($this->pages) - 1] .= sprintf("0.5 w %.2F %.2F m %.2F %.2F l S\n", $x1, self::HEIGHT - $y, $x2, self::HEIGHT - $y);
    }

    public function output() {
        $objects = [1 => '<< /Type /Catalog /Pages 2 0 R >>', 2 => ''];
        foreach ([3 => 'Helvetica', 4 => 'Helvetica-Bold'] as $number => $font) {
            $objects[$number] = "<< /Type /Font /Subtype /Type1 /BaseFont /$font /Encoding /WinAnsiEncoding >>";
        }
        $kids = [];
        foreach ($this->pages as $content) {
            $page = count($objects) + 1;
            $kids[] = "$page 0 R";
            $objects[$page] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 ' . self::WIDTH . ' ' . self::HEIGHT . ']'
                . ' /Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents ' . ($page + 1) . ' 0 R >>';
            $objects[$page + 1] = '<< /Length ' . strlen($content) . " >>\nstream\n" . $content . 'endstream';
        }
        $objects[2] = '<< /Type /Pages /Kids [' . implode(' ', $kids) . '] /Count ' . count($kids) . ' >>';

        $pdf = "%PDF-1.4\n";
        $offsets = [];
        foreach ($objects as $number => $body) {
            $offsets[] = strlen($pdf);
            $pdf .= "$number 0 obj\n$body\nendobj\n";
        }
        $start = strlen($pdf);
        $pdf .= 'xref' . "\n0 " . (count($objects) + 1) . "\n0000000000 65535 f \n";
        foreach ($offsets as $offset) {
            $pdf .= sprintf("%010d 00000 n \n", $offset);
        }
        return $pdf . 'trailer << /Size ' . (count($objects) + 1) . " /Root 1 0 R >>\nstartxref\n$start\n%%EOF";
    }
}
