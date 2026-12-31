<?php

/**
 * Clinical note templates, visit sign-off and addenda.
 *
 *  - note_templates: the clinic's own library of starting text for the
 *    Subjective, Objective and Plan boxes (not patient data, so not encrypted).
 *  - past_visits: who signed a finalised visit and when.
 *  - visit_addenda: dated, attributed additions to a signed visit. The text is
 *    encrypted like the rest of the clinical note, rows are only ever added.
 */
return new class {
    public function up(PDO $pdo): void
    {
        $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $updatedAt = $driver === 'sqlite'
            ? 'updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP'
            : 'updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP';

        $pdo->exec("CREATE TABLE IF NOT EXISTS note_templates (
            id VARCHAR(50) PRIMARY KEY,
            tenant_id VARCHAR(50) NOT NULL,
            name VARCHAR(160) NOT NULL,
            appointment_type VARCHAR(80) NULL,
            subjective TEXT NULL,
            objective TEXT NULL,
            plan TEXT NULL,
            assessment_hints TEXT NULL,
            is_active TINYINT(1) NOT NULL DEFAULT 1,
            sort_order INT NOT NULL DEFAULT 0,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            {$updatedAt}
        );");

        $pdo->exec("CREATE TABLE IF NOT EXISTS visit_addenda (
            id VARCHAR(50) PRIMARY KEY,
            tenant_id VARCHAR(50) NOT NULL,
            patient_id VARCHAR(50) NOT NULL,
            past_visit_id VARCHAR(50) NOT NULL,
            body TEXT NOT NULL,
            author_id VARCHAR(50) NULL,
            author_name VARCHAR(255) NOT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        );");

        $have = [];
        try {
            if ($driver === 'sqlite') {
                foreach ($pdo->query("PRAGMA table_info(past_visits)") as $r) { $have[] = $r['name']; }
            } else {
                foreach ($pdo->query("SHOW COLUMNS FROM past_visits") as $r) { $have[] = $r['Field']; }
            }
        } catch (Throwable $e) {
            $have = [];
        }
        foreach (['signed_by_id' => 'VARCHAR(50) NULL', 'signed_by_name' => 'VARCHAR(255) NULL', 'signed_at' => 'DATETIME NULL'] as $col => $def) {
            if ($have && !in_array($col, $have, true)) {
                try { $pdo->exec("ALTER TABLE past_visits ADD COLUMN {$col} {$def}"); } catch (Throwable $e) {}
            }
        }

        foreach ([
            "CREATE INDEX idx_note_templates_tenant ON note_templates (tenant_id, is_active)",
            "CREATE INDEX idx_visit_addenda_visit ON visit_addenda (tenant_id, past_visit_id)",
            "CREATE INDEX idx_past_visits_visit ON past_visits (tenant_id, patient_id, visit_id)",
        ] as $sql) {
            try {
                $pdo->exec($sql);
            } catch (\Throwable $e) {
                if (strpos($e->getMessage(), '1061') === false && stripos($e->getMessage(), 'Duplicate key name') === false && stripos($e->getMessage(), 'already exists') === false) {
                    error_log('[migration] note templates index: ' . $e->getMessage());
                }
            }
        }
    }
};
