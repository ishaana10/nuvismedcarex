<?php

/**
 * Weight is entered in kilograms to a tenth (72.5), but the column held whole numbers.
 */
return new class {
    public function up(PDO $pdo): void {
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql') {
            return; // SQLite stores whatever number it is given.
        }
        try {
            $pdo->exec("ALTER TABLE vitals MODIFY COLUMN weight DECIMAL(5,1) NULL DEFAULT NULL");
            $pdo->exec("ALTER TABLE vitals MODIFY COLUMN height DECIMAL(5,1) NULL DEFAULT NULL");
        } catch (Throwable $e) {
            // Table or column missing on this install: nothing to widen.
        }
    }
};
