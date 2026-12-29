<?php

/**
 * A new clinic's contact email is confirmed by a link sent to it. The link's
 * code is stored only as a hash, with an expiry, and cleared once used.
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
            return; // no tenants table on this install yet
        }
        $add = [
            'email_verified_at'    => 'DATETIME NULL',
            'email_verify_hash'    => 'VARCHAR(64) NULL',
            'email_verify_expires' => 'DATETIME NULL',
        ];
        foreach ($add as $name => $type) {
            if (!in_array($name, $cols, true)) {
                try { $pdo->exec("ALTER TABLE tenants ADD COLUMN $name $type"); } catch (Throwable $e) {}
            }
        }
    }
};
