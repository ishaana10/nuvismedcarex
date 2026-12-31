<?php
declare(strict_types=1);

namespace ClinicFlow\Services;

use PDO;

/**
 * CSV exports of a clinic's own records, so a clinic can take its data out or open it in a spreadsheet.
 *
 * Every query is limited to the one clinic. Clinical note text (visit notes, SOAP notes, vitals and the
 * free-text notes on a chart) is deliberately never exported here. Every cell goes through CsvSafe so
 * a name like =HYPERLINK(...) cannot run as a formula when the file is opened.
 */
final class DataExport
{
    public const TYPES = [
        'patients'     => ['label' => 'Patients',     'filter' => false],
        'invoices'     => ['label' => 'Invoices (one line per item)', 'filter' => true],
        'payments'     => ['label' => 'Payments',     'filter' => true],
        'appointments' => ['label' => 'Appointments', 'filter' => true],
    ];

    /** Real calendar date as Y-m-d, or null. */
    public static function cleanDate(?string $d): ?string
    {
        $d = trim((string) $d);
        $dt = \DateTimeImmutable::createFromFormat('!Y-m-d', $d);
        return ($dt && $dt->format('Y-m-d') === $d) ? $d : null;
    }

    /**
     * Write the CSV (with a header row) to $out and return how many records were written.
     * @param resource $out
     */
    public static function write(string $type, PDO $pdo, string $tenantId, $out, ?string $from = null, ?string $to = null): int
    {
        $from = self::cleanDate($from);
        $to = self::cleanDate($to);
        return match ($type) {
            'patients' => self::patients($pdo, $tenantId, $out),
            'invoices' => self::invoices($pdo, $tenantId, $out, $from, $to),
            'payments' => self::payments($pdo, $tenantId, $out, $from, $to),
            'appointments' => self::appointments($pdo, $tenantId, $out, $from, $to),
            default => throw new \InvalidArgumentException('Unknown export.'),
        };
    }

    /** A sample file in the layout the importer reads. @param resource $out */
    public static function writeTemplate($out): void
    {
        self::put($out, ['First name', 'Last name', 'Date of birth', 'Gender', 'Mobile', 'Phone', 'Email', 'Address', 'City', 'Postcode', 'Medicare/ID', 'Emergency contact', 'Emergency contact phone', 'Notes']);
        self::put($out, ['Mere', 'Tuilagi', '25/12/1980', 'Female', '+679 998 1234', '', 'mere@example.com', '12 Ra Street', 'Lautoka', '', 'MC-100234', 'Jone Tuilagi', '+679 998 5678', 'Prefers morning appointments']);
        self::put($out, ['Josefa', 'Naidu', '09/03/1975', 'Male', '', '665 1234', '', '5 Main Road', 'Nadi', '', '', '', '', '']);
    }

    // ---- exports ------------------------------------------------------------

    private static function patients(PDO $pdo, string $t, $out): int
    {
        self::put($out, ['MRN', 'First name', 'Last name', 'Date of birth', 'Age', 'Gender', 'Phone', 'Email', 'Address',
            'Emergency contact name', 'Emergency contact relationship', 'Emergency contact phone',
            'Insurance provider', 'Insurance policy number', 'Insurance group number',
            'Blood group', 'Known allergies', 'Chronic conditions', 'ID numbers', 'Registration date', 'Active']);

        $ids = [];
        if (PatientIdentifiers::available($pdo)) {
            $st = $pdo->prepare('SELECT patient_id, id_type, id_number FROM patient_identifiers WHERE tenant_id = ? ORDER BY created_at, id_number');
            $st->execute([$t]);
            while ($r = $st->fetch(PDO::FETCH_ASSOC)) {
                $ids[(string) $r['patient_id']][] = $r['id_type'] . ': ' . $r['id_number'];
            }
        }

        $st = $pdo->prepare(
            'SELECT id, mrn, first_name, last_name, dob, gender, phone, email, address,
                    emergency_contact_name, emergency_contact_relationship, emergency_contact_phone,
                    insurance_provider, insurance_policy_number, insurance_group_number,
                    blood_group, known_allergies, chronic_conditions, registration_date, is_active
               FROM patients WHERE tenant_id = ? ORDER BY mrn'
        );
        $st->execute([$t]);
        $n = 0;
        while ($p = $st->fetch(PDO::FETCH_ASSOC)) {
            self::put($out, [
                $p['mrn'], $p['first_name'], $p['last_name'], $p['dob'], PatientAge::years((string) $p['dob']), $p['gender'], $p['phone'], $p['email'], $p['address'],
                $p['emergency_contact_name'], $p['emergency_contact_relationship'], $p['emergency_contact_phone'],
                $p['insurance_provider'], $p['insurance_policy_number'], $p['insurance_group_number'],
                $p['blood_group'], $p['known_allergies'], $p['chronic_conditions'],
                implode('; ', $ids[(string) $p['id']] ?? []), $p['registration_date'], ((int) ($p['is_active'] ?? 1)) === 1 ? 'Yes' : 'No',
            ]);
            $n++;
        }
        return $n;
    }

    private static function invoices(PDO $pdo, string $t, $out, ?string $from, ?string $to): int
    {
        self::put($out, ['Invoice number', 'Service date', 'Due date', 'Patient', 'MRN', 'Invoice type', 'Status', 'Invoice total', 'Tax',
            'Insurance covered', 'Patient owes', 'Cashier', 'Item', 'Item code', 'Quantity', 'Unit price', 'Line total', 'Tax rate', 'Line tax']);
        [$where, $args] = self::dateWhere('i.service_date', $t, $from, $to);
        $st = $pdo->prepare(
            "SELECT i.id, i.invoice_number, i.service_date, i.due_date, i.patient_name, i.patient_mrn, i.invoice_type, i.status,
                    i.amount, i.total_tax, i.insurance_covered, i.patient_owed, i.cashier,
                    it.name AS item_name, it.gtin, it.quantity, it.unit_price, it.total_price, it.tax_rate, it.tax_amount
               FROM invoices i
          LEFT JOIN invoice_items it ON it.invoice_id = i.id AND it.tenant_id = i.tenant_id
              WHERE i.tenant_id = ? $where
           ORDER BY i.service_date, i.invoice_number, it.created_at, it.id"
        );
        $st->execute($args);
        $seen = [];
        while ($r = $st->fetch(PDO::FETCH_ASSOC)) {
            $seen[$r['id']] = true;
            self::put($out, [
                $r['invoice_number'], $r['service_date'], $r['due_date'], $r['patient_name'], $r['patient_mrn'], $r['invoice_type'], $r['status'],
                self::money($r['amount']), self::money($r['total_tax']), self::money($r['insurance_covered']), self::money($r['patient_owed']), $r['cashier'],
                $r['item_name'], $r['gtin'], $r['quantity'] === null ? '' : self::num($r['quantity']), $r['unit_price'] === null ? '' : self::money($r['unit_price']),
                $r['total_price'] === null ? '' : self::money($r['total_price']), $r['tax_rate'] === null ? '' : self::num($r['tax_rate']),
                $r['tax_amount'] === null ? '' : self::money($r['tax_amount']),
            ]);
        }
        return count($seen);
    }

    /**
     * One line per payment method recorded on an invoice. A balance paid after the invoice was raised is
     * not stored with a method, so it shows as its own line rather than being lost.
     */
    private static function payments(PDO $pdo, string $t, $out, ?string $from, ?string $to): int
    {
        self::put($out, ['Invoice number', 'Service date', 'Patient', 'MRN', 'Method', 'Amount', 'Invoice total', 'Invoice status']);
        [$where, $args] = self::dateWhere('service_date', $t, $from, $to);
        $st = $pdo->prepare(
            "SELECT invoice_number, service_date, patient_name, patient_mrn, status, amount, insurance_covered, patient_owed, payment_methods
               FROM invoices WHERE tenant_id = ? $where ORDER BY service_date, invoice_number"
        );
        $st->execute($args);
        $n = 0;
        while ($r = $st->fetch(PDO::FETCH_ASSOC)) {
            $methods = json_decode((string) ($r['payment_methods'] ?? '[]'), true);
            $sum = 0.0;
            $base = [$r['invoice_number'], $r['service_date'], $r['patient_name'], $r['patient_mrn']];
            foreach (is_array($methods) ? $methods : [] as $m) {
                $amt = (float) ($m['amount'] ?? 0);
                if ($amt == 0.0) continue;
                $sum += $amt;
                self::put($out, array_merge($base, [(string) ($m['type'] ?? 'Cash'), self::money($amt), self::money($r['amount']), $r['status']]));
                $n++;
            }
            $paid = (float) $r['amount'] - (float) $r['insurance_covered'] - (float) $r['patient_owed'];
            if ($paid - $sum > 0.005) {
                self::put($out, array_merge($base, ['Paid after the invoice was raised', self::money($paid - $sum), self::money($r['amount']), $r['status']]));
                $n++;
            }
        }
        return $n;
    }

    private static function appointments(PDO $pdo, string $t, $out, ?string $from, ?string $to): int
    {
        self::put($out, ['Date', 'Time', 'End time', 'Patient', 'MRN', 'Doctor', 'Type', 'Status', 'Room', 'Urgent', 'Notes']);
        [$where, $args] = self::dateWhere('appointment_date', $t, $from, $to);
        $st = $pdo->prepare(
            "SELECT appointment_date, time, end_time, patient_name, patient_mrn, doctor_name, type, status, room, is_urgent, notes
               FROM appointments WHERE tenant_id = ? $where ORDER BY appointment_date, time"
        );
        $st->execute($args);
        $n = 0;
        while ($r = $st->fetch(PDO::FETCH_ASSOC)) {
            self::put($out, [$r['appointment_date'], $r['time'], $r['end_time'], $r['patient_name'], $r['patient_mrn'], $r['doctor_name'],
                $r['type'], $r['status'], $r['room'], ((int) $r['is_urgent']) === 1 ? 'Yes' : 'No', $r['notes']]);
            $n++;
        }
        return $n;
    }

    // ---- helpers ------------------------------------------------------------

    /** @return array{0:string,1:list<string>} */
    private static function dateWhere(string $col, string $tenantId, ?string $from, ?string $to): array
    {
        $where = '';
        $args = [$tenantId];
        if ($from !== null) { $where .= " AND $col >= ?"; $args[] = $from; }
        if ($to !== null) { $where .= " AND $col <= ?"; $args[] = $to; }
        return [$where, $args];
    }

    private static function money(mixed $v): string
    {
        return number_format((float) $v, 2, '.', '');
    }

    private static function num(mixed $v): string
    {
        $s = rtrim(rtrim(number_format((float) $v, 2, '.', ''), '0'), '.');
        return $s === '' ? '0' : $s;
    }

    /** @param resource $out */
    private static function put($out, array $cells): void
    {
        fputcsv($out, CsvSafe::row($cells), ',', '"', '');
    }
}
