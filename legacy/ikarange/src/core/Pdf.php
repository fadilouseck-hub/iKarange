<?php

/**
 * Minimal PDF writer (no Composer on this site): A4 pages, Helvetica / Helvetica-Bold in WinAnsi encoding,
 * automatic line wrapping and page breaks, simple tables, page numbers.
 *
 *   $pdf = new Pdf('Conditions particulières');
 *   $pdf->heading('Bénéficiaires')->text('Un long paragraphe…')->keyValue('Contrat', 'ASP-2026-000007')
 *       ->table(['Nom', 'Prime'], [['Awa Diop', '234 000 FCFA']], [300, 199], ['left', 'right']);
 *   $bytes = $pdf->output();
 *
 * Text is UTF-8; characters outside Windows-1252 are transliterated.
 */
final class Pdf
{
    private const PAGE_W = 595;
    private const PAGE_H = 842;
    private const MARGIN = 48;
    private const BOTTOM = 56;

    /** Helvetica glyph widths (1/1000 em) for ASCII 32–126; other bytes use 556. */
    private const WIDTHS = [278, 278, 355, 556, 556, 889, 667, 191, 333, 333, 389, 584, 278, 333, 278, 278,
        556, 556, 556, 556, 556, 556, 556, 556, 556, 556, 278, 278, 584, 584, 584, 556, 1015, 667, 667, 722, 722, 667,
        611, 778, 722, 278, 500, 667, 556, 833, 722, 778, 667, 778, 722, 667, 611, 722, 667, 944, 667, 667, 611, 278,
        278, 278, 469, 556, 333, 556, 556, 500, 556, 556, 278, 556, 556, 222, 222, 500, 222, 833, 556, 556, 556, 556,
        333, 500, 278, 556, 500, 722, 500, 500, 500, 334, 260, 334, 584];

    /** @var list<string> content stream of each page */
    private array $pages = [];
    private string $stream = '';
    private float $y = 0;

    public function __construct(private string $title = '', private string $footer = '')
    {
        $this->newPage();
    }

    /** Simple document: a title and plain lines (each wrapped). Used by the mobile API's mPdf(). */
    public static function simple(string $title, array $lines): string
    {
        $pdf = new self($title);
        foreach ($lines as $line) {
            $line = (string)$line;
            if ($line === '') $pdf->space(6);
            else $pdf->text($line);
        }
        return $pdf->output();
    }

    public function heading(string $text, int $size = 12): self
    {
        $this->space(6);
        $this->ensure($size + 8);
        $this->write($text, $size, true);
        $this->rule();
        return $this;
    }

    /** A wrapped paragraph. */
    public function text(string $text, int $size = 10, bool $bold = false, int $indent = 0): self
    {
        foreach (preg_split('/\R/u', $text) ?: [''] as $paragraph) {
            foreach ($this->wrap($paragraph, $size, $bold, self::PAGE_W - 2 * self::MARGIN - $indent) as $line) {
                $this->ensure($size + 4);
                $this->write($line, $size, $bold, $indent);
            }
        }
        return $this;
    }

    /** "Label : value" with the label in bold and the value wrapped after it. */
    public function keyValue(string $label, string $value, int $size = 10): self
    {
        $labelText = $label . ' : ';
        $labelWidth = $this->width($labelText, $size, true);
        $lines = $this->wrap($value, $size, false, self::PAGE_W - 2 * self::MARGIN - (int)$labelWidth);
        foreach ($lines as $index => $line) {
            $this->ensure($size + 4);
            $this->y -= $size + 4;
            if ($index === 0) $this->stream .= $this->textOp($labelText, self::MARGIN, $this->y, $size, true);
            $this->stream .= $this->textOp($line, self::MARGIN + $labelWidth, $this->y, $size, false);
        }
        return $this;
    }

    public function bullet(string $text, int $size = 10): self
    {
        $lines = $this->wrap($text, $size, false, self::PAGE_W - 2 * self::MARGIN - 14);
        foreach ($lines as $index => $line) {
            $this->ensure($size + 4);
            $this->y -= $size + 4;
            if ($index === 0) $this->stream .= $this->textOp('-', self::MARGIN + 2, $this->y, $size, false);
            $this->stream .= $this->textOp($line, self::MARGIN + 14, $this->y, $size, false);
        }
        return $this;
    }

    /**
     * A table with a bold header row. Cells wrap inside their column; a row never splits across pages.
     * @param list<string> $headers
     * @param list<list<string>> $rows
     * @param list<int> $widths column widths in points (sum ≤ 499)
     * @param list<string> $align 'left' | 'right' per column
     */
    public function table(array $headers, array $rows, array $widths, array $align = [], int $size = 9): self
    {
        $draw = function (array $cells, bool $bold) use ($widths, $align, $size): void {
            $wrapped = [];
            $height = 1;
            foreach ($widths as $i => $w) {
                $wrapped[$i] = $this->wrap((string)($cells[$i] ?? ''), $size, $bold, $w - 6);
                $height = max($height, count($wrapped[$i]));
            }
            $rowHeight = $height * ($size + 3) + 4;
            $this->ensure($rowHeight);
            $top = $this->y;
            $x = self::MARGIN;
            foreach ($widths as $i => $w) {
                $lineY = $top - 2;
                foreach ($wrapped[$i] as $line) {
                    $lineY -= $size + 3;
                    $tx = ($align[$i] ?? 'left') === 'right' ? $x + $w - 3 - $this->width($line, $size, $bold) : $x + 3;
                    $this->stream .= $this->textOp($line, $tx, $lineY, $size, $bold);
                }
                $x += $w;
            }
            $this->y = $top - $rowHeight;
            $this->stream .= sprintf("0.85 G 0.5 w %d %.2f m %d %.2f l S 0 G\n", self::MARGIN, $this->y, self::MARGIN + array_sum($widths), $this->y);
        };
        $draw($headers, true);
        foreach ($rows as $row) $draw($row, false);
        return $this;
    }

    public function space(int $points = 8): self
    {
        $this->y -= $points;
        if ($this->y < self::BOTTOM) $this->newPage();
        return $this;
    }

    public function rule(): self
    {
        $this->y -= 4;
        $this->stream .= sprintf("0.7 G 0.6 w %d %.2f m %d %.2f l S 0 G\n", self::MARGIN, $this->y, self::PAGE_W - self::MARGIN, $this->y);
        $this->y -= 2;
        return $this;
    }

    public function output(): string
    {
        $this->pages[] = $this->stream;
        $this->stream = '';
        $count = count($this->pages);
        $objects = [
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            3 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>',
            4 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>',
        ];
        $kids = [];
        $next = 5;
        foreach ($this->pages as $index => $content) {
            $footer = trim($this->footer . '   ' . ($index + 1) . ' / ' . $count);
            $content .= $this->textOp($footer, self::MARGIN, 28, 8, false);
            $contentId = $next++;
            $pageId = $next++;
            $objects[$contentId] = '<< /Length ' . strlen($content) . " >>\nstream\n" . $content . 'endstream';
            $objects[$pageId] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 ' . self::PAGE_W . ' ' . self::PAGE_H . "] /Contents $contentId 0 R"
                . ' /Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> >>';
            $kids[] = "$pageId 0 R";
        }
        $objects[2] = '<< /Type /Pages /Kids [' . implode(' ', $kids) . '] /Count ' . $count . ' >>';
        $objects[$next] = '<< /Producer (' . $this->escape(function_exists('brand') ? (string)brand('name') : 'Assur Plus') . ') /Title (' . $this->escape($this->title) . ') >>';
        ksort($objects);
        $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [];
        foreach ($objects as $id => $body) {
            $offsets[$id] = strlen($pdf);
            $pdf .= "$id 0 obj\n$body\nendobj\n";
        }
        $xref = strlen($pdf);
        $pdf .= "xref\n0 " . (count($objects) + 1) . "\n0000000000 65535 f \n";
        foreach ($offsets as $offset) $pdf .= sprintf("%010d 00000 n \n", $offset);
        $pdf .= 'trailer << /Size ' . (count($objects) + 1) . " /Root 1 0 R /Info $next 0 R >>\nstartxref\n$xref\n%%EOF\n";
        // Restore the last page so output() can be called again.
        $this->stream = array_pop($this->pages);
        return $pdf;
    }

    // ── Internals ───────────────────────────────────────

    private function newPage(): void
    {
        if ($this->stream !== '' || $this->pages) $this->pages[] = $this->stream;
        $this->stream = '';
        $this->y = self::PAGE_H - self::MARGIN;
        if ($this->title !== '') {
            $this->y -= 16;
            $this->stream .= $this->textOp($this->title, self::MARGIN, $this->y, 16, true);
            $this->y -= 14;
        }
    }

    /** Starts a new page when fewer than $height points are left. */
    private function ensure(float $height): void
    {
        if ($this->y - $height < self::BOTTOM) $this->newPage();
    }

    private function write(string $line, int $size, bool $bold, int $indent = 0): void
    {
        $this->y -= $size + 4;
        $this->stream .= $this->textOp($line, self::MARGIN + $indent, $this->y, $size, $bold);
    }

    private function textOp(string $text, float $x, float $y, int $size, bool $bold): string
    {
        return sprintf("BT /%s %d Tf %.2f %.2f Td (%s) Tj ET\n", $bold ? 'F2' : 'F1', $size, $x, $y, $this->escape($text));
    }

    private function encode(string $text): string
    {
        $converted = @iconv('UTF-8', 'Windows-1252//TRANSLIT', $text);
        if ($converted === false) $converted = @iconv('UTF-8', 'Windows-1252//IGNORE', $text);
        return $converted === false ? preg_replace('/[^\x20-\x7E]/', '?', $text) : $converted;
    }

    private function escape(string $text): string
    {
        return str_replace(['\\', '(', ')', "\r", "\n"], ['\\\\', '\\(', '\\)', '', ' '], $this->encode($text));
    }

    private function width(string $text, int $size, bool $bold): float
    {
        $units = 0;
        $bytes = $this->encode($text);
        for ($i = 0, $n = strlen($bytes); $i < $n; $i++) {
            $code = ord($bytes[$i]);
            $units += ($code >= 32 && $code <= 126) ? self::WIDTHS[$code - 32] : 556;
        }
        return $units * $size / 1000 * ($bold ? 1.06 : 1.0);
    }

    /** @return list<string> lines that fit in $maxWidth points (long words are cut). */
    private function wrap(string $text, int $size, bool $bold, float $maxWidth): array
    {
        $text = trim(preg_replace('/[ \t]+/u', ' ', $text) ?? '');
        if ($text === '') return [''];
        $lines = [];
        $current = '';
        foreach (explode(' ', $text) as $word) {
            $candidate = $current === '' ? $word : $current . ' ' . $word;
            if ($this->width($candidate, $size, $bold) <= $maxWidth) {
                $current = $candidate;
                continue;
            }
            if ($current !== '') $lines[] = $current;
            // A single word wider than the line: cut it.
            while ($this->width($word, $size, $bold) > $maxWidth && mb_strlen($word) > 1) {
                $cut = mb_strlen($word);
                while ($cut > 1 && $this->width(mb_substr($word, 0, $cut), $size, $bold) > $maxWidth) $cut--;
                $lines[] = mb_substr($word, 0, $cut);
                $word = mb_substr($word, $cut);
            }
            $current = $word;
        }
        if ($current !== '') $lines[] = $current;
        return $lines;
    }
}
