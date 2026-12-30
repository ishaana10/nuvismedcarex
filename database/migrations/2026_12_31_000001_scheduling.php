<?php

/**
 * Scheduling for a walk-in / phone-booking clinic:
 *  - appointment_types: the clinic's own visit types (name, length, colour, on/off)
 *  - doctor_blocks: times a clinician cannot be booked (lunch, leave)
 *  - appointments: length, repeat-series id and the front desk's phone-call state
 * The six visit types the app always had are seeded for every existing clinic, so nothing changes until a clinic edits them.
 */
return new class {
    public const DEFAULT_TYPES = [
        ['Consultation', 30, '#2563eb'],
        ['Follow-up', 30, '#0d9488'],
        ['Routine Check', 30, '#7c3aed'],
        ['Urgent Care', 30, '#dc2626'],
        ['Lab Results', 30, '#d97706'],
        ['Physical Exam', 30, '#4f46e5'],
    ];

    private function columns(PDO $pdo, string $table): array {
        $have = [];
        try {
            if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
                foreach ($pdo->query("PRAGMA table_info({$table})") as $r) { $have[] = $r['name']; }
            } else {
                foreach ($pdo->query("SHOW COLUMNS FROM {$table}") as $r) { $have[] = $r['Field']; }
            }
        } catch (Throwable $e) {
        }
        return $have;
    }

    public function up(PDO $pdo): void {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS appointment_types (
                id VARCHAR(50) PRIMARY KEY,
                tenant_id VARCHAR(50) NOT NULL,
                name VARCHAR(100) NOT NULL,
                duration_minutes INT NOT NULL DEFAULT 30,
                color VARCHAR(20) NOT NULL DEFAULT '#2563eb',
                is_active TINYINT NOT NULL DEFAULT 1,
                sort_order INT NOT NULL DEFAULT 0,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
            )
        ");
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS doctor_blocks (
                id VARCHAR(50) PRIMARY KEY,
                tenant_id VARCHAR(50) NOT NULL,
                doctor_id VARCHAR(50) NOT NULL,
                date_from DATE NOT NULL,
                date_to DATE NOT NULL,
                start_minute INT NOT NULL DEFAULT 0,
                end_minute INT NOT NULL DEFAULT 1440,
                reason VARCHAR(150) NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
            )
        ");
        foreach (["CREATE INDEX idx_appointment_types_tenant ON appointment_types(tenant_id)",
                  "CREATE INDEX idx_doctor_blocks_tenant ON doctor_blocks(tenant_id, doctor_id, date_from)"] as $ix) {
            try { $pdo->exec($ix); } catch (Throwable $e) {}
        }

        $have = $this->columns($pdo, 'appointments');
        if (!$have) {
            // No appointments table yet (fresh database): fail so this runs again once the schema exists.
            throw new RuntimeException('appointments table not found');
        }
        $add = [
            'duration_minutes' => 'INT NULL',
            'series_id' => 'VARCHAR(50) NULL',
            'call_status' => 'VARCHAR(20) NULL',
            'call_note' => 'VARCHAR(255) NULL',
            'call_updated_at' => 'DATETIME NULL',
        ];
        foreach ($add as $col => $def) {
            if (!in_array($col, $have, true)) {
                try { $pdo->exec("ALTER TABLE appointments ADD COLUMN {$col} {$def}"); } catch (Throwable $e) {}
            }
        }
        try { $pdo->exec("CREATE INDEX idx_appointments_series ON appointments(tenant_id, series_id)"); } catch (Throwable $e) {}

        // Seed the original six types for every clinic that exists now.
        try {
            $tenants = $pdo->query("SELECT id FROM tenants")->fetchAll(PDO::FETCH_COLUMN) ?: [];
            $chk = $pdo->prepare("SELECT COUNT(*) FROM appointment_types WHERE tenant_id = ?");
            $ins = $pdo->prepare("INSERT INTO appointment_types (id, tenant_id, name, duration_minutes, color, is_active, sort_order) VALUES (?, ?, ?, ?, ?, 1, ?)");
            foreach ($tenants as $tid) {
                $chk->execute([$tid]);
                if ((int) $chk->fetchColumn() > 0) { continue; }
                foreach (self::DEFAULT_TYPES as $i => [$name, $mins, $color]) {
                    $ins->execute(['atype-' . bin2hex(random_bytes(6)), $tid, $name, $mins, $color, $i + 1]);
                }
            }
        } catch (Throwable $e) {
        }
    }
};
