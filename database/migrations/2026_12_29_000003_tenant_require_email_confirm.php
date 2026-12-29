<?php

/**
 * Clinics that register themselves must confirm their email before anyone from the clinic can sign in.
 * Clinics a developer adds, and every existing clinic, are not held back (the flag defaults to 0).
 */
return new class {
    public function up(PDO $pdo): void {
        $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $cols = [];
        try {
            if ($driver === 'sqlite') {
                foreach ($pdo->query("PRAGMA table_info(tenants)") as $r) { $cols[] = $r['name']; }
            } else {
                foreach ($pdo->query("SHOW COLUMNS FROM tenants") as $r) { $cols[] = $r['Field']; }
            }
        } catch (Throwable $e) {
            return;
        }
        if (!in_array('email_verification_required', $cols, true)) {
            try { $pdo->exec("ALTER TABLE tenants ADD COLUMN email_verification_required TINYINT NOT NULL DEFAULT 0"); } catch (Throwable $e) {}
        }
    }
};
