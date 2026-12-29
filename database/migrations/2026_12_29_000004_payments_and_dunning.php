<?php

/**
 * Bank / M-PAiSA payments a clinic reports against an invoice (confirmed by the platform owner),
 * and the markers that stop overdue reminders being sent twice.
 */
return new class {
    public function up(PDO $pdo): void {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS tenant_payment_claims (
                id VARCHAR(50) PRIMARY KEY,
                tenant_id VARCHAR(50) NOT NULL,
                invoice_id VARCHAR(50) NOT NULL,
                method VARCHAR(20) NOT NULL,
                reference VARCHAR(80) NOT NULL,
                amount DECIMAL(10,2) NOT NULL DEFAULT 0.00,
                paid_date DATE NULL,
                note VARCHAR(255) NULL,
                status VARCHAR(20) NOT NULL DEFAULT 'pending',
                receipt_no VARCHAR(40) NULL,
                decision_note VARCHAR(255) NULL,
                submitted_by VARCHAR(120) NULL,
                submitted_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                decided_by VARCHAR(120) NULL,
                decided_at DATETIME NULL
            )
        ");
        foreach ([['idx_tpc_tenant', '(tenant_id)'], ['idx_tpc_status', '(status)']] as [$idx, $cols]) {
            try { $pdo->exec("CREATE INDEX {$idx} ON tenant_payment_claims {$cols}"); } catch (Throwable $e) {}
        }
        $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $have = [];
        try {
            if ($driver === 'sqlite') {
                foreach ($pdo->query("PRAGMA table_info(tenant_invoices)") as $r) { $have[] = $r['name']; }
            } else {
                foreach ($pdo->query("SHOW COLUMNS FROM tenant_invoices") as $r) { $have[] = $r['Field']; }
            }
        } catch (Throwable $e) {
            return;
        }
        foreach (['reminder_sent_at', 'overdue_notice_sent_at', 'suspended_notice_sent_at'] as $col) {
            if (!in_array($col, $have, true)) {
                try { $pdo->exec("ALTER TABLE tenant_invoices ADD COLUMN {$col} DATETIME NULL"); } catch (Throwable $e) {}
            }
        }
    }
};
