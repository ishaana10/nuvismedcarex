<?php
declare(strict_types=1);

namespace ClinicFlow\Services;

/**
 * Holds an uploaded import file between the upload, mapping, preview and import steps.
 * Files live under the clinic's own folder inside uploads/ (which the web server refuses to serve),
 * are named by a random token, and are removed after the import, on cancel, or after a day.
 */
final class ImportStaging
{
    private const MAX_AGE = 86400;

    public function __construct(private string $uploadBase, private string $tenantId) {}

    private function dir(): string
    {
        return rtrim($this->uploadBase, '/') . '/tenants/' . preg_replace('/[^a-zA-Z0-9_\-]/', '', $this->tenantId) . '/imports';
    }

    /** Copy the uploaded file in and return its token. */
    public function stage(string $tmpPath): string
    {
        $dir = $this->dir();
        if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new \RuntimeException('Could not prepare a place to hold the file.');
        }
        $this->purgeOld();
        $token = bin2hex(random_bytes(16));
        $dest = $dir . '/' . $token . '.csv';
        if (!@move_uploaded_file($tmpPath, $dest) && !@copy($tmpPath, $dest)) {
            throw new \RuntimeException('Could not store the uploaded file.');
        }
        @chmod($dest, 0640);
        return $token;
    }

    /** Path of a staged file, or null when the token is not valid or the file is gone. */
    public function path(string $token): ?string
    {
        if (!preg_match('/^[a-f0-9]{32}$/', $token)) return null;
        $p = $this->dir() . '/' . $token . '.csv';
        return is_file($p) ? $p : null;
    }

    public function delete(string $token): void
    {
        $p = $this->path($token);
        if ($p !== null) @unlink($p);
    }

    private function purgeOld(): void
    {
        foreach (glob($this->dir() . '/*.csv') ?: [] as $f) {
            if (@filemtime($f) < time() - self::MAX_AGE) @unlink($f);
        }
    }
}
