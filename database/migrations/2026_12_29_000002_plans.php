<?php

/**
 * Subscription plans: the price, limits and features a clinic gets. Edited by the
 * platform owner under Developer > Plans. Seeded with three plans at price 0 that
 * are not offered to the public, so nothing is billed or restricted until they are set up.
 */
return new class {
    public function up(PDO $pdo): void {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS plans (
                code VARCHAR(40) PRIMARY KEY,
                name VARCHAR(100) NOT NULL,
                description VARCHAR(255) NULL,
                price_monthly DECIMAL(10,2) NOT NULL DEFAULT 0.00,
                price_yearly DECIMAL(10,2) NOT NULL DEFAULT 0.00,
                currency VARCHAR(10) NOT NULL DEFAULT 'FJD',
                max_users INT NOT NULL DEFAULT 0,
                storage_limit_mb INT NOT NULL DEFAULT 500,
                modules TEXT NULL,
                highlights TEXT NULL,
                sort_order INT NOT NULL DEFAULT 0,
                active TINYINT NOT NULL DEFAULT 1,
                is_public TINYINT NOT NULL DEFAULT 0,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
            )
        ");
        $has = (int) $pdo->query("SELECT COUNT(*) FROM plans")->fetchColumn();
        if ($has === 0) {
            $ins = $pdo->prepare("INSERT INTO plans (code, name, description, storage_limit_mb, sort_order) VALUES (?, ?, ?, ?, ?)");
            foreach ([['starter', 'Starter', 'For a small clinic getting started', 500, 1],
                      ['standard', 'Standard', 'For a growing clinic', 2048, 2],
                      ['enterprise', 'Enterprise', 'For larger clinics and groups', 10240, 3]] as $p) {
                try { $ins->execute($p); } catch (\Throwable $e) {}
            }
        }
    }
};
