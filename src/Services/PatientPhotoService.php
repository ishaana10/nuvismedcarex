<?php
declare(strict_types=1);

namespace ClinicFlow\Services;

/**
 * A patient's photo: checked to be a real picture, scaled down (which also drops camera location data),
 * saved as JPEG in uploads/patient_photos/ and recorded on patients.avatar.
 *
 * uploads/ is closed to direct web access; media.php hands the picture only to signed-in staff of the same clinic.
 */
final class PatientPhotoService
{
    public const DIR = 'uploads/patient_photos';
    public const MAX_BYTES = 8 * 1024 * 1024;
    public const MAX_SIDE = 640;
    public const QUALITY = 82;

    private string $root;

    public function __construct(private \PDO $pdo, ?string $root = null)
    {
        $this->root = rtrim($root ?? dirname(__DIR__, 2), '/');
    }

    /** Can the uploaded file be used? Returns a plain-words problem, or null when it is fine. */
    public static function problem(array $file): ?string
    {
        $err = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($err === UPLOAD_ERR_NO_FILE) return null; // nothing chosen is fine
        if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) return 'That photo is too large. Choose one under 8 MB.';
        if ($err !== UPLOAD_ERR_OK) return 'The photo did not upload. Please try again.';
        if ((int) ($file['size'] ?? 0) > self::MAX_BYTES) return 'That photo is too large. Choose one under 8 MB.';
        $info = @getimagesize((string) $file['tmp_name']);
        if ($info === false || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP, IMAGETYPE_GIF], true)) {
            return 'Choose a JPG, PNG or WebP picture.';
        }
        return null;
    }

    /** True when the file is a photo that was chosen (as opposed to an empty file box). */
    public static function chosen(array $file): bool
    {
        return (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;
    }

    /**
     * Save a photo for a patient of this clinic and return its stored path.
     * @param string $tmpPath the uploaded temporary file (already passed problem())
     */
    public function save(string $tmpPath, string $tenantId, string $patientId): string
    {
        $st = $this->pdo->prepare('SELECT avatar FROM patients WHERE id = ? AND tenant_id = ?');
        $st->execute([$patientId, $tenantId]);
        $row = $st->fetch(\PDO::FETCH_ASSOC);
        if ($row === false) throw new \RuntimeException('Patient not found.');

        $jpeg = $this->shrink($tmpPath);
        $dir = $this->root . '/' . self::DIR;
        if (!is_dir($dir)) @mkdir($dir, 0755, true);
        $name = 'p_' . substr(hash('sha256', $tenantId . '|' . $patientId), 0, 16) . '_' . bin2hex(random_bytes(4)) . '.jpg';
        if (file_put_contents($dir . '/' . $name, $jpeg) === false) throw new \RuntimeException('The photo could not be saved.');

        $rel = self::DIR . '/' . $name;
        $this->pdo->prepare('UPDATE patients SET avatar = ? WHERE id = ? AND tenant_id = ?')->execute([$rel, $patientId, $tenantId]);
        $this->deleteFile((string) ($row['avatar'] ?? ''));
        return $rel;
    }

    /** Remove a patient's photo. */
    public function remove(string $tenantId, string $patientId): void
    {
        $st = $this->pdo->prepare('SELECT avatar FROM patients WHERE id = ? AND tenant_id = ?');
        $st->execute([$patientId, $tenantId]);
        $old = (string) ($st->fetchColumn() ?: '');
        $this->pdo->prepare('UPDATE patients SET avatar = NULL WHERE id = ? AND tenant_id = ?')->execute([$patientId, $tenantId]);
        $this->deleteFile($old);
    }

    /** The address an <img> should use for a stored avatar value. */
    public static function url(?string $avatar): string
    {
        $avatar = (string) $avatar;
        if ($avatar === '') return '';
        // Only photos stored here are shown. An address on another site (old demo data) is never loaded:
        // this site's security policy blocks it, so it would only leave a broken picture.
        return str_starts_with($avatar, self::DIR . '/') ? 'media.php?p=' . rawurlencode($avatar) : '';
    }

    private function deleteFile(string $rel): void
    {
        if (!str_starts_with($rel, self::DIR . '/') || str_contains($rel, '..')) return;
        $f = $this->root . '/' . $rel;
        if (is_file($f)) @unlink($f);
    }

    /** Scaled-down JPEG bytes; the right way up (camera rotation applied); no location or camera data. */
    private function shrink(string $path): string
    {
        $info = getimagesize($path);
        $src = match ($info[2]) {
            IMAGETYPE_JPEG => @imagecreatefromjpeg($path),
            IMAGETYPE_PNG => @imagecreatefrompng($path),
            IMAGETYPE_WEBP => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($path) : false,
            IMAGETYPE_GIF => @imagecreatefromgif($path),
            default => false,
        };
        if (!$src) throw new \RuntimeException('That picture could not be read.');

        if ($info[2] === IMAGETYPE_JPEG && function_exists('exif_read_data')) {
            $exif = @exif_read_data($path);
            $rot = match ((int) ($exif['Orientation'] ?? 1)) { 3 => 180, 6 => -90, 8 => 90, default => 0 };
            if ($rot !== 0 && ($r = imagerotate($src, $rot, 0))) { $src = $r; }
        }

        $w = imagesx($src); $h = imagesy($src);
        $scale = min(1.0, self::MAX_SIDE / max($w, $h));
        $nw = max(1, (int) round($w * $scale)); $nh = max(1, (int) round($h * $scale));
        $dst = imagecreatetruecolor($nw, $nh);
        imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255)); // see-through areas become white
        imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);
        ob_start();
        imagejpeg($dst, null, self::QUALITY);
        return (string) ob_get_clean();
    }
}
