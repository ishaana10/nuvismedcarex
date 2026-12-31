<?php
declare(strict_types=1);

namespace ClinicFlow\Services;

/**
 * Makes an uploaded record smaller before it is stored.
 *
 *  - Photos and scans (JPG, PNG): scaled down to at most 2200 px on the long side and saved again
 *    at a reading-quality setting. A PNG with no see-through parts is saved as JPEG, which is far smaller for scans.
 *  - PDFs: run through Ghostscript when the server has it. Without it the PDF is stored as it is.
 *  - Everything else (Word, Excel, ZIP, text) is stored as it is.
 *
 * It never returns a bigger file than it was given, and a file it cannot read is passed through untouched.
 */
final class UploadCompressor
{
    public const MAX_SIDE = 2200;
    public const JPEG_QUALITY = 78;

    private ?string $gs;

    /** @param string|null $ghostscript path to the gs program; null looks for it on this server */
    public function __construct(?string $ghostscript = null)
    {
        $this->gs = $ghostscript;
    }

    /**
     * @return array{path:string, extension:string, original:int, final:int, method:string, temporary:bool}
     *         path is a new temporary file when temporary is true; the caller deletes it.
     */
    public function compress(string $path, string $extension): array
    {
        $extension = strtolower($extension);
        $original = (int) @filesize($path);
        $same = ['path' => $path, 'extension' => $extension, 'original' => $original, 'final' => $original, 'method' => 'none', 'temporary' => false];

        try {
            $out = match ($extension) {
                'jpg', 'jpeg', 'png' => $this->image($path, $extension),
                'pdf' => $this->pdf($path),
                default => null,
            };
        } catch (\Throwable $e) {
            error_log('[UploadCompressor] ' . $e->getMessage());
            $out = null;
        }
        if ($out === null) {
            return $same;
        }
        $final = (int) @filesize($out['path']);
        if ($final <= 0 || $final >= $original) {
            @unlink($out['path']);
            return $same;
        }
        return ['path' => $out['path'], 'extension' => $out['extension'], 'original' => $original, 'final' => $final, 'method' => $out['method'], 'temporary' => true];
    }

    /** @return array{path:string, extension:string, method:string}|null */
    private function image(string $path, string $ext): ?array
    {
        if (!function_exists('imagecreatetruecolor')) {
            return null;
        }
        $info = @getimagesize($path);
        if ($info === false || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG], true)) {
            return null;
        }
        $im = $info[2] === IMAGETYPE_JPEG ? @imagecreatefromjpeg($path) : @imagecreatefrompng($path);
        if (!$im) {
            return null;
        }
        if ($info[2] === IMAGETYPE_JPEG && function_exists('exif_read_data')) {
            $exif = @exif_read_data($path);
            $rot = [3 => 180, 6 => -90, 8 => 90][(int) ($exif['Orientation'] ?? 1)] ?? 0;
            if ($rot !== 0 && ($turned = imagerotate($im, $rot, 0))) {
                imagedestroy($im);
                $im = $turned;
            }
        }
        $w = imagesx($im);
        $h = imagesy($im);
        $scale = min(1.0, self::MAX_SIDE / max($w, $h));
        if ($scale < 1.0) {
            $scaled = imagescale($im, max(1, (int) round($w * $scale)), max(1, (int) round($h * $scale)));
            if ($scaled) {
                imagedestroy($im);
                $im = $scaled;
            }
        }

        $keepPng = $info[2] === IMAGETYPE_PNG && $this->hasTransparency($im);
        $tmp = tempnam(sys_get_temp_dir(), 'cmp_');
        if ($tmp === false) {
            imagedestroy($im);
            return null;
        }
        if ($keepPng) {
            imagesavealpha($im, true);
            $ok = imagepng($im, $tmp, 9);
            $outExt = 'png';
        } else {
            $flat = imagecreatetruecolor(imagesx($im), imagesy($im));
            imagefill($flat, 0, 0, imagecolorallocate($flat, 255, 255, 255));
            imagecopy($flat, $im, 0, 0, 0, 0, imagesx($im), imagesy($im));
            imageinterlace($flat, true);
            $ok = imagejpeg($flat, $tmp, self::JPEG_QUALITY);
            imagedestroy($flat);
            $outExt = 'jpg';
        }
        imagedestroy($im);
        if (!$ok) {
            @unlink($tmp);
            return null;
        }
        return ['path' => $tmp, 'extension' => $outExt, 'method' => 'image'];
    }

    private function hasTransparency($im): bool
    {
        $w = imagesx($im);
        $h = imagesy($im);
        $stepX = max(1, intdiv($w, 200));
        $stepY = max(1, intdiv($h, 200));
        for ($y = 0; $y < $h; $y += $stepY) {
            for ($x = 0; $x < $w; $x += $stepX) {
                if ((imagecolorat($im, $x, $y) >> 24) & 0x7F) {
                    return true;
                }
            }
        }
        return false;
    }

    /** @return array{path:string, extension:string, method:string}|null */
    private function pdf(string $path): ?array
    {
        $gs = $this->gs ?? $this->findGhostscript();
        if ($gs === null || !function_exists('exec') || !is_file($gs) || !is_executable($gs)) {
            return null;
        }
        $tmp = tempnam(sys_get_temp_dir(), 'cmp_');
        if ($tmp === false) {
            return null;
        }
        $cmd = escapeshellarg($gs) . ' -q -dNOPAUSE -dBATCH -dSAFER -sDEVICE=pdfwrite -dCompatibilityLevel=1.5 -dPDFSETTINGS=/ebook'
             . ' -sOutputFile=' . escapeshellarg($tmp) . ' ' . escapeshellarg($path) . ' 2>&1';
        @exec($cmd, $lines, $code);
        if ($code !== 0 || !is_file($tmp) || filesize($tmp) < 100) {
            @unlink($tmp);
            return null;
        }
        return ['path' => $tmp, 'extension' => 'pdf', 'method' => 'pdf'];
    }

    private function findGhostscript(): ?string
    {
        foreach (['/usr/bin/gs', '/usr/local/bin/gs', '/opt/bin/gs'] as $p) {
            if (is_file($p) && is_executable($p)) {
                return $p;
            }
        }
        return null;
    }
}
