<?php

/** Marks that the clinic has been emailed about a newly issued invoice (so it is sent once). */
return new class {
    public function up(PDO $pdo): void {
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
        if (!in_array('issued_notice_sent_at', $have, true)) {
            try { $pdo->exec("ALTER TABLE tenant_invoices ADD COLUMN issued_notice_sent_at DATETIME NULL"); } catch (Throwable $e) {}
        }
    }
};
