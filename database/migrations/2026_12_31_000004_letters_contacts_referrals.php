<?php

/**
 * Contacts directory, referral sources, letter templates and patient letters,
 * plus "referred by" on the patient. Idempotent.
 */
return new class {
    public function up(PDO $pdo): void {
        $sqlite = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';

        $tables = [
            'contacts' => "CREATE TABLE IF NOT EXISTS contacts (
                id VARCHAR(50) PRIMARY KEY,
                tenant_id VARCHAR(50) NOT NULL,
                name VARCHAR(255) NOT NULL,
                type VARCHAR(40) NOT NULL DEFAULT 'Other',
                organisation VARCHAR(255) NULL,
                phone VARCHAR(60) NULL,
                email VARCHAR(255) NULL,
                address TEXT NULL,
                notes TEXT NULL,
                is_archived TINYINT(1) NOT NULL DEFAULT 0,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
            )",
            'referral_sources' => "CREATE TABLE IF NOT EXISTS referral_sources (
                id VARCHAR(50) PRIMARY KEY,
                tenant_id VARCHAR(50) NOT NULL,
                name VARCHAR(120) NOT NULL,
                sort_order INT NOT NULL DEFAULT 0,
                is_active TINYINT(1) NOT NULL DEFAULT 1,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
            )",
            'letter_templates' => "CREATE TABLE IF NOT EXISTS letter_templates (
                id VARCHAR(50) PRIMARY KEY,
                tenant_id VARCHAR(50) NOT NULL,
                name VARCHAR(160) NOT NULL,
                subject VARCHAR(255) NULL,
                body TEXT NOT NULL,
                sort_order INT NOT NULL DEFAULT 0,
                is_active TINYINT(1) NOT NULL DEFAULT 1,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
            )",
            'letters' => "CREATE TABLE IF NOT EXISTS letters (
                id VARCHAR(50) PRIMARY KEY,
                tenant_id VARCHAR(50) NOT NULL,
                patient_id VARCHAR(50) NOT NULL,
                template_id VARCHAR(50) NULL,
                contact_id VARCHAR(50) NULL,
                subject VARCHAR(255) NULL,
                body TEXT NOT NULL,
                doctor_id VARCHAR(50) NULL,
                doctor_name VARCHAR(255) NULL,
                emailed_at DATETIME NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
            )",
        ];
        foreach ($tables as $name => $ddl) {
            try { $pdo->exec($ddl); } catch (Throwable $e) { error_log("[migration] {$name}: " . $e->getMessage()); }
        }
        $indexes = [
            ['idx_contacts_tenant', 'contacts', '(tenant_id, is_archived, name)'],
            ['idx_refsrc_tenant', 'referral_sources', '(tenant_id, sort_order)'],
            ['idx_lettpl_tenant', 'letter_templates', '(tenant_id, sort_order)'],
            ['idx_letters_tenant_patient', 'letters', '(tenant_id, patient_id)'],
        ];
        foreach ($indexes as [$idx, $table, $cols]) {
            try { $pdo->exec('CREATE INDEX ' . ($sqlite ? 'IF NOT EXISTS ' : '') . "{$idx} ON {$table} {$cols}"); } catch (Throwable $e) {}
        }

        $have = [];
        try {
            if ($sqlite) {
                foreach ($pdo->query('PRAGMA table_info(patients)') as $r) { $have[] = $r['name']; }
            } else {
                foreach ($pdo->query('SHOW COLUMNS FROM patients') as $r) { $have[] = $r['Field']; }
            }
        } catch (Throwable $e) {
            return;
        }
        foreach (['referral_source_id', 'referral_contact_id'] as $col) {
            if (!in_array($col, $have, true)) {
                try { $pdo->exec("ALTER TABLE patients ADD COLUMN {$col} VARCHAR(50) NULL"); } catch (Throwable $e) {
                    error_log("[migration] patients.{$col}: " . $e->getMessage());
                }
            }
        }
    }
};
