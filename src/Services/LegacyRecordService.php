<?php
declare(strict_types=1);

namespace ClinicFlow\Services;

use ClinicFlow\Shared\TenantContext;
use PDO;
use RuntimeException;

/**
 * Old paper or scanned patient records added to a chart.
 *
 * Each file is made smaller first (UploadCompressor), then goes through the normal upload path, which
 * checks the clinic's storage allowance, keeps a copy on this server and copies it to the clinic's
 * assigned cloud location when one is connected.
 */
final class LegacyRecordService
{
    public const CATEGORY = 'Legacy record';

    public function __construct(
        private PDO $db,
        private FileUploadService $files,
        private UploadCompressor $compressor
    ) {
    }

    /**
     * @param array $fileArray one entry of $_FILES
     * @return array{file:array, original_bytes:int, final_bytes:int, method:string, cloud:string, cloud_error:string}
     * @throws RuntimeException when the patient is not this clinic's, or the file is not acceptable
     */
    public function upload(array $fileArray, string $patientId, string $uploadedBy): array
    {
        $tenantId = TenantContext::getTenantId();
        $st = $this->db->prepare("SELECT id FROM patients WHERE id = ? AND tenant_id = ? LIMIT 1");
        $st->execute([$patientId, $tenantId]);
        if (!$st->fetchColumn()) {
            throw new RuntimeException('That patient was not found in this clinic.');
        }

        $ext = $this->files->validateUpload($fileArray);
        $c = $this->compressor->compress((string) $fileArray['tmp_name'], $ext);
        try {
            $base = pathinfo(basename((string) $fileArray['name']), PATHINFO_FILENAME);
            $stored = [
                'name' => $base . '.' . $c['extension'],
                'type' => '',
                'tmp_name' => $c['path'],
                'error' => UPLOAD_ERR_OK,
                'size' => $c['final'],
            ];
            $file = $this->files->uploadToServer($stored, $patientId, self::CATEGORY, $uploadedBy);
        } finally {
            if ($c['temporary']) {
                @unlink($c['path']);
            }
        }

        $remote = (string) ($file['remote_status'] ?? '');
        return [
            'file' => $file,
            'original_bytes' => $c['original'],
            'final_bytes' => $c['final'],
            'method' => $c['method'],
            'cloud' => in_array($remote, ['synced', 'failed'], true) ? $remote : 'none',
            'cloud_error' => (string) ($file['remote_error'] ?? ''),
        ];
    }

    /** An ini size such as "8M" in bytes. */
    public static function iniBytes(string $v): int
    {
        $v = trim($v);
        $n = (int) $v;
        return match (strtolower(substr($v, -1))) { 'g' => $n * 1073741824, 'm' => $n * 1048576, 'k' => $n * 1024, default => $n };
    }

    /** What this server accepts, in words: "2 MB per file and 8 MB in total". */
    public static function limitsText(?string $perFile = null, ?string $total = null): string
    {
        $one = self::iniBytes($perFile ?? (string) ini_get('upload_max_filesize'));
        $all = self::iniBytes($total ?? (string) ini_get('post_max_size'));
        $fmt = static fn(int $b): string => $b >= 1048576 ? round($b / 1048576) . ' MB' : round($b / 1024) . ' KB';
        return min($one, 25 * 1048576) > 0
            ? $fmt(min($one, 25 * 1048576)) . ' per file and ' . $fmt($all) . ' in total'
            : $fmt($all) . ' in total';
    }

    /** A file's own upload error in plain words, or null when it arrived fine. */
    public static function uploadErrorText(int $code, string $name): ?string
    {
        return match ($code) {
            UPLOAD_ERR_OK => null,
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => "{$name} is bigger than this server accepts (" . self::limitsText() . ').',
            UPLOAD_ERR_PARTIAL => "{$name} was only partly received. Try it again.",
            default => "{$name} could not be received.",
        };
    }

    /** @return list<array> this patient's legacy records, newest first */
    public function forPatient(string $patientId): array
    {
        return array_values($this->files->listFiles($patientId, null, self::CATEGORY));
    }
}
