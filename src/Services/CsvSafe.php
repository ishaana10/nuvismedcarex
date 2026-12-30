<?php
declare(strict_types=1);

namespace ClinicFlow\Services;

/**
 * Keeps spreadsheet programs from running a CSV cell as a formula.
 *
 * A cell that starts with = + - @ (or a tab or carriage return) can be executed by Excel and
 * Google Sheets when the file is opened, so a patient called =HYPERLINK(...) would turn an export
 * into an attack on whoever opens it. Such cells get a leading apostrophe, which spreadsheets show
 * as plain text. Ordinary numbers such as -5.00 are left alone so totals still work.
 * unguard() takes the apostrophe off again when one of our own exports is imported.
 */
final class CsvSafe
{
    private const TRIGGERS = ['=', '+', '-', '@', "\t", "\r", "\n"];

    public static function cell(mixed $value): string
    {
        if ($value === null) return '';
        if (is_int($value) || is_float($value)) return (string) $value;
        if (is_bool($value)) return $value ? '1' : '0';
        $s = (string) $value;
        $t = ltrim($s, ' ');
        if ($t === '' || !in_array($t[0], self::TRIGGERS, true)) return $s;
        if (preg_match('/^-?\d+(\.\d+)?$/', $s)) return $s;
        return "'" . $s;
    }

    /** @param array<int,mixed> $cells */
    public static function row(array $cells): array
    {
        return array_map([self::class, 'cell'], $cells);
    }

    /** Reverse of cell() for text that starts with the guard apostrophe. */
    public static function unguard(string $s): string
    {
        if (strlen($s) > 1 && $s[0] === "'") {
            $t = ltrim(substr($s, 1), ' ');
            if ($t !== '' && in_array($t[0], self::TRIGGERS, true)) return substr($s, 1);
        }
        return $s;
    }
}
