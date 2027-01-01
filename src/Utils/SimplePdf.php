<?php
declare(strict_types=1);

namespace ClinicFlow\Utils;

/**
 * A small PDF writer for clinic documents: A4 pages, Helvetica text with wrapping, rules, filled boxes
 * and JPEG pictures. It needs no library and no program on the server, so it works on any hosting.
 *
 * Positions are measured in points from the TOP-left of the page, the way a person reads it.
 */
final class SimplePdf
{
    public const W = 595.28;
    public const H = 841.89;

    /** Helvetica widths (1000 units per em) for characters 32..126 */
    private const REG = [278,278,355,556,556,889,667,191,333,333,389,584,278,333,278,278,556,556,556,556,556,556,556,556,556,556,278,278,584,584,584,556,1015,667,667,722,722,667,611,778,722,278,500,667,556,833,722,778,667,778,722,667,611,722,667,944,667,667,611,278,278,278,469,556,333,556,556,500,556,556,278,556,556,222,222,500,222,833,556,556,556,556,333,500,278,556,500,722,500,500,500,334,260,334,584];
    private const BOLD = [278,333,474,556,556,889,722,238,333,333,389,584,278,333,278,278,556,556,556,556,556,556,556,556,556,556,333,333,584,584,584,611,975,722,722,722,722,667,611,778,722,278,556,722,611,833,722,778,667,778,722,667,611,722,667,944,667,667,611,333,278,333,584,556,333,556,611,556,611,556,333,611,611,278,278,556,278,889,611,611,611,611,389,556,333,611,556,778,556,556,500,389,280,389,584];

    /** @var list<string> page content streams */
    private array $pages = [];
    private string $cur = '';
    private float $y = 50.0;
    private float $margin = 50.0;
    /** @var list<array{data:string,w:int,h:int}> */
    private array $images = [];
    /** @var array<int,list<int>> page index => image indexes used */
    private array $pageImages = [];
    private string $footer = '';

    public function __construct(private string $title = 'Document')
    {
        $this->newPage();
    }

    public function y(): float { return $this->y; }
    public function moveTo(float $y): void { $this->y = $y; }
    public function skip(float $pts): void { $this->y += $pts; }
    public function left(): float { return $this->margin; }
    public function width(): float { return self::W - 2 * $this->margin; }
    public function footerText(string $t): void { $this->footer = $t; }

    public function newPage(): void
    {
        if ($this->cur !== '') { $this->closePage(); }
        $this->cur = '';
        $this->pageImages[count($this->pages)] = [];
        $this->y = $this->margin;
    }

    private function closePage(): void
    {
        if ($this->footer !== '') {
            $saved = $this->cur;
            $this->cur = '';
            $this->drawText($this->margin, self::H - 30, $this->footer, 8, false, [0.45, 0.5, 0.56]);
            $saved .= $this->cur;
            $this->cur = $saved;
        }
        $this->pages[] = $this->cur;
    }

    /** Make room for $need points; starts a new page when the rest of this one is too small. */
    public function ensure(float $need): void
    {
        if ($this->y + $need > self::H - 60) {
            $page = count($this->pages);
            $this->closePage();
            $this->cur = '';
            $this->pageImages[$page + 1] = [];
            $this->y = $this->margin;
        }
    }

    public function textWidth(string $s, float $size, bool|string $bold = false): float
    {
        $t = ($bold === true || $bold === 'bold') ? self::BOLD : self::REG;
        $w = 0;
        foreach (str_split($this->enc($s)) as $ch) {
            $o = ord($ch);
            $w += ($o >= 32 && $o <= 126) ? $t[$o - 32] : 556;
        }
        return $w * $size / 1000;
    }

    /** Wrap $s into lines no wider than $maxW. */
    public function wrap(string $s, float $size, float $maxW, bool|string $bold = false): array
    {
        $out = [];
        foreach (preg_split('/\R/', $s) ?: [''] as $para) {
            $line = '';
            foreach (preg_split('/\s+/', trim($para)) ?: [] as $word) {
                if ($word === '') continue;
                $try = $line === '' ? $word : $line . ' ' . $word;
                if ($this->textWidth($try, $size, $bold) <= $maxW) { $line = $try; continue; }
                if ($line !== '') { $out[] = $line; }
                // a single very long word is broken by characters
                while ($this->textWidth($word, $size, $bold) > $maxW && mb_strlen($word) > 1) {
                    $cut = mb_strlen($word);
                    while ($cut > 1 && $this->textWidth(mb_substr($word, 0, $cut), $size, $bold) > $maxW) $cut--;
                    $out[] = mb_substr($word, 0, $cut);
                    $word = mb_substr($word, $cut);
                }
                $line = $word;
            }
            $out[] = $line;
        }
        return $out;
    }

    /** A paragraph at the current position; moves down. Returns the height used. */
    public function paragraph(string $s, float $size = 10, bool $bold = false, array $rgb = [0.1, 0.13, 0.18], ?float $x = null, ?float $maxW = null, float $lead = 1.35): float
    {
        $x ??= $this->margin;
        $maxW ??= $this->width();
        $start = $this->y;
        foreach ($this->wrap($s, $size, $maxW - ($x - $this->margin), $bold) as $line) {
            $this->ensure($size * $lead);
            $this->drawText($x, $this->y + $size, $line, $size, $bold, $rgb);
            $this->y += $size * $lead;
        }
        return $this->y - $start;
    }

    /** "Label: value" on one line (value wraps under itself). */
    public function field(string $label, string $value, float $size = 10, float $labelW = 120): void
    {
        $lines = $this->wrap($value === '' ? '-' : $value, $size, $this->width() - $labelW);
        $this->ensure($size * 1.4 * max(1, count($lines)));
        $this->drawText($this->margin, $this->y + $size, $label, $size, true, [0.3, 0.35, 0.42]);
        foreach ($lines as $l) {
            $this->drawText($this->margin + $labelW, $this->y + $size, $l, $size, false, [0.1, 0.13, 0.18]);
            $this->y += $size * 1.4;
        }
    }

    public function rule(array $rgb = [0.8, 0.84, 0.88], float $thick = 0.8, ?float $x1 = null, ?float $x2 = null): void
    {
        $x1 ??= $this->margin; $x2 ??= self::W - $this->margin;
        $y = self::H - $this->y;
        $this->cur .= sprintf("%.3F %.3F %.3F RG %.2F w %.2F %.2F m %.2F %.2F l S\n", $rgb[0], $rgb[1], $rgb[2], $thick, $x1, $y, $x2, $y);
    }

    public function box(float $x, float $top, float $w, float $h, array $fill, ?array $stroke = null): void
    {
        $y = self::H - $top - $h;
        $op = 'f';
        $s = sprintf("%.3F %.3F %.3F rg ", $fill[0], $fill[1], $fill[2]);
        if ($stroke) { $s .= sprintf("%.3F %.3F %.3F RG 0.8 w ", $stroke[0], $stroke[1], $stroke[2]); $op = 'B'; }
        $this->cur .= $s . sprintf("%.2F %.2F %.2F %.2F re %s\n", $x, $y, $w, $h, $op);
    }

    public function drawText(float $x, float $baselineFromTop, string $s, float $size, bool|string $bold, array $rgb): void
    {
        $font = ($bold === true || $bold === 'bold') ? 'F2' : ($bold === 'italic' ? 'F3' : 'F1');
        $this->cur .= sprintf("BT %.3F %.3F %.3F rg /%s %.2F Tf %.2F %.2F Td (%s) Tj ET\n",
            $rgb[0], $rgb[1], $rgb[2], $font, $size, $x, self::H - $baselineFromTop, $this->esc($this->enc($s)));
    }

    /** Place a JPEG (raw bytes) with its top-left at ($x, $top), scaled to fit $w x $h. */
    public function jpeg(string $bytes, float $x, float $top, float $w, float $h): void
    {
        $info = @getimagesizefromstring($bytes);
        if ($info === false || $info[2] !== IMAGETYPE_JPEG) return;
        $scale = min($w / $info[0], $h / $info[1]);
        $dw = $info[0] * $scale; $dh = $info[1] * $scale;
        $idx = count($this->images);
        $this->images[] = ['data' => $bytes, 'w' => $info[0], 'h' => $info[1]];
        $page = count($this->pages);
        $this->pageImages[$page][] = $idx;
        $this->cur .= sprintf("q %.2F 0 0 %.2F %.2F %.2F cm /Im%d Do Q\n", $dw, $dh, $x, self::H - $top - $dh, $idx);
    }

    /** Any picture file or PNG/GIF/JPEG bytes as white-backed JPEG bytes (for jpeg()). */
    public static function toJpeg(string $bytes, int $maxSide = 900): ?string
    {
        $im = @imagecreatefromstring($bytes);
        if (!$im) return null;
        $w = imagesx($im); $h = imagesy($im);
        $s = min(1.0, $maxSide / max($w, $h));
        $nw = max(1, (int) round($w * $s)); $nh = max(1, (int) round($h * $s));
        $dst = imagecreatetruecolor($nw, $nh);
        imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255));
        imagecopyresampled($dst, $im, 0, 0, 0, 0, $nw, $nh, $w, $h);
        ob_start(); imagejpeg($dst, null, 88);
        return (string) ob_get_clean();
    }

    /** Horizontal rule at an absolute position (points from the top). */
    public function hline(float $x1, float $x2, float $top, array $rgb = [0.1, 0.13, 0.18], float $thick = 0.8): void
    {
        $y = self::H - $top;
        $this->cur .= sprintf("%.3F %.3F %.3F RG %.2F w %.2F %.2F m %.2F %.2F l S\n", $rgb[0], $rgb[1], $rgb[2], $thick, $x1, $y, $x2, $y);
    }

    /** Empty square with an optional tick, top-left at ($x, $top). */
    public function tickBox(float $x, float $top, float $size, bool $ticked, array $ink = [0.11, 0.23, 0.54]): void
    {
        $y = self::H - $top - $size;
        $this->cur .= sprintf("0.118 0.161 0.231 RG 1 w %.2F %.2F %.2F %.2F re S\n", $x, $y, $size, $size);
        if ($ticked) {
            $this->cur .= sprintf("%.3F %.3F %.3F RG 1.6 w %.2F %.2F m %.2F %.2F l %.2F %.2F l S\n", $ink[0], $ink[1], $ink[2],
                $x + $size * 0.2, $y + $size * 0.5, $x + $size * 0.42, $y + $size * 0.22, $x + $size * 0.82, $y + $size * 0.82);
        }
    }

    /** Small black square with an X inside (the lab form's boxes). */
    public function tickBoxPlain(float $x, float $top, float $size, bool $on): void
    {
        $y = self::H - $top - $size;
        $this->cur .= sprintf("0 0 0 RG 0.8 w %.2F %.2F %.2F %.2F re S\n", $x, $y, $size, $size);
        if ($on) {
            $this->cur .= sprintf("1.4 w %.2F %.2F m %.2F %.2F l S %.2F %.2F m %.2F %.2F l S\n", $x + 1.6, $y + 1.6, $x + $size - 1.6, $y + $size - 1.6, $x + 1.6, $y + $size - 1.6, $x + $size - 1.6, $y + 1.6);
        }
    }

    /** Outline rectangle, top-left at ($x, $top). */
    public function stroke(float $x, float $top, float $w, float $h, float $thick = 1.6): void
    {
        $this->cur .= sprintf("0 0 0 RG %.2F w %.2F %.2F %.2F %.2F re S\n", $thick, $x, self::H - $top - $h, $w, $h);
    }

    /** Text rotated about its start, for a faint watermark. */
    public function rotatedText(float $x, float $top, string $s, float $size, float $deg, array $rgb): void
    {
        $r = deg2rad($deg);
        $this->cur .= sprintf("BT %.3F %.3F %.3F rg /F2 %.2F Tf %.4F %.4F %.4F %.4F %.2F %.2F Tm (%s) Tj ET\n",
            $rgb[0], $rgb[1], $rgb[2], $size, cos($r), sin($r), -sin($r), cos($r), $x, self::H - $top, $this->esc($this->enc($s)));
    }

    public function output(): string
    {
        $this->closePage();
        $this->cur = '';
        $objs = [];           // 1-based object bodies
        $add = function (string $body) use (&$objs): int { $objs[] = $body; return count($objs); };
        $add('');             // 1 catalog (filled later)
        $add('');             // 2 pages (filled later)
        $f1 = $add('<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>');
        $f2 = $add('<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>');
        $f3 = $add('<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Oblique /Encoding /WinAnsiEncoding >>');
        $imgObj = [];
        foreach ($this->images as $i => $im) {
            $imgObj[$i] = $add(sprintf("<< /Type /XObject /Subtype /Image /Width %d /Height %d /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode /Length %d >>\nstream\n%s\nendstream", $im['w'], $im['h'], strlen($im['data']), $im['data']));
        }
        $kids = [];
        foreach ($this->pages as $p => $content) {
            $c = $add(sprintf("<< /Length %d >>\nstream\n%s\nendstream", strlen($content), $content));
            $xo = '';
            foreach (array_unique($this->pageImages[$p] ?? []) as $i) { $xo .= sprintf('/Im%d %d 0 R ', $i, $imgObj[$i]); }
            $kids[] = $add(sprintf('<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %.2F %.2F] /Resources << /Font << /F1 %d 0 R /F2 %d 0 R /F3 %d 0 R >> /XObject << %s>> >> /Contents %d 0 R >>', self::W, self::H, $f1, $f2, $f3, $xo, $c));
        }
        $objs[0] = '<< /Type /Catalog /Pages 2 0 R >>';
        $objs[1] = sprintf('<< /Type /Pages /Kids [%s] /Count %d >>', implode(' ', array_map(fn($k) => "$k 0 R", $kids)), count($kids));
        $info = $add(sprintf('<< /Title (%s) /Producer (Medix) /CreationDate (D:%s) >>', $this->esc($this->enc($this->title)), date('YmdHis')));

        $out = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [];
        foreach ($objs as $n => $body) {
            $offsets[$n + 1] = strlen($out);
            $out .= ($n + 1) . " 0 obj\n" . $body . "\nendobj\n";
        }
        $xref = strlen($out);
        $out .= "xref\n0 " . (count($objs) + 1) . "\n0000000000 65535 f \n";
        foreach ($offsets as $off) { $out .= sprintf("%010d 00000 n \n", $off); }
        $out .= sprintf("trailer\n<< /Size %d /Root 1 0 R /Info %d 0 R >>\nstartxref\n%d\n%%%%EOF", count($objs) + 1, $info, $xref);
        return $out;
    }

    private function enc(string $s): string
    {
        $c = @mb_convert_encoding($s, 'Windows-1252', 'UTF-8');
        return $c === false ? preg_replace('/[^\x20-\x7E]/', '?', $s) : $c;
    }

    private function esc(string $s): string
    {
        return str_replace(['\\', '(', ')', "\r"], ['\\\\', '\\(', '\\)', ''], $s);
    }
}
