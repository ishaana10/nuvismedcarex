<?php

/** A record of each data import (who, when, counts) and the rows that were skipped, for the skipped-rows download. */
return new class {
    public function up(PDO $pdo): void {
        $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $big = $driver === 'sqlite' ? 'TEXT' : 'MEDIUMTEXT';
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS import_batches (
                id VARCHAR(50) PRIMARY KEY,
                tenant_id VARCHAR(50) NOT NULL,
                kind VARCHAR(30) NOT NULL DEFAULT 'patients',
                filename VARCHAR(255) NULL,
                user_id VARCHAR(50) NULL,
                user_name VARCHAR(100) NULL,
                mode VARCHAR(10) NOT NULL DEFAULT 'skip',
                total_rows INT NOT NULL DEFAULT 0,
                created_count INT NOT NULL DEFAULT 0,
                updated_count INT NOT NULL DEFAULT 0,
                skipped_count INT NOT NULL DEFAULT 0,
                skipped_rows {$big} NULL,
                headers TEXT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
            )
        ");
        try { $pdo->exec('CREATE INDEX idx_import_batches_tenant ON import_batches(tenant_id, created_at)'); } catch (Throwable $e) {}
    }
};
