<?php
declare(strict_types=1);

namespace ClinicFlow\Services;

use PDO;

/**
 * Read-only management reports for the Reports page and its CSV downloads.
 *
 * Every query names tenant_id. Invoices and appointments can also be narrowed
 * to one clinic location (their location_id column); patient lists are not
 * location based because patients belong to the whole clinic.
 *
 * Money rules (kept in line with the Z-Report):
 *  - Only Sale and Refund invoices count; cancelled invoices and Proforma,
 *    Copy and Training documents never count.
 *  - Raised = the invoice amount. Paid by the patient = amount less what the
 *    insurer covers and what is still owed.
 *  - Money by payment method follows the payment lines on the invoice, and a
 *    refund takes money back out.
 */
class ReportsService
{
    /** Statuses that mean the patient did not come. */
    public const MISSED_STATUSES = ['No Show', 'No-Show', 'Missed'];
    /** Statuses that are still open: if their date has passed, nobody closed them. */
    public const OPEN_STATUSES = ['Scheduled', 'Confirmed', 'Waiting', 'Arrived'];

    private PDO $db;

    public function __construct(PDO $db)
    {
        $this->db = $db;
    }

    /** Make a value safe to open in a spreadsheet: text that starts = + - @ is made plain text. */
    public static function csvCell($value)
    {
        if (is_int($value) || is_float($value) || $value === null) {
            return $value ?? '';
        }
        $text = (string) $value;
        if ($text !== '' && strpbrk($text[0], "=+-@\t\r") !== false) {
            return "'" . $text;
        }
        return $text;
    }

    /** 1. Revenue by month: raised against paid, with refunds and what is still owed. */
    public function revenueByMonth(string $tenantId, string $from, string $to, ?string $locationId = null): array
    {
        $months = [];
        foreach ($this->invoices($tenantId, $from, $to, $locationId) as $inv) {
            $m = substr((string) $inv['service_date'], 0, 7);
            $months[$m] ??= ['month' => $m, 'invoices' => 0, 'raised' => 0.0, 'insurance' => 0.0, 'paid' => 0.0, 'outstanding' => 0.0, 'refunds' => 0.0];
            if ($inv['transaction_type'] === 'Refund') {
                $months[$m]['refunds'] += (float) $inv['amount'];
                continue;
            }
            $amount = (float) $inv['amount'];
            $ins = min(max(0.0, (float) $inv['insurance_covered']), $amount);
            $owed = max(0.0, (float) $inv['patient_owed']);
            $months[$m]['invoices']++;
            $months[$m]['raised'] += $amount;
            $months[$m]['insurance'] += $ins;
            $months[$m]['paid'] += max(0.0, $amount - $ins - $owed);
            $months[$m]['outstanding'] += $owed;
        }
        ksort($months);
        foreach ($months as &$row) {
            $row['net'] = $row['paid'] - $row['refunds'];
        }
        return array_values($months);
    }

    /**
     * 2. Debtors aging per patient. $asOf decides what is overdue; the date
     * filter does not apply because a debt is owed until it is paid.
     * Returns ['rows' => [...], 'totals' => [...]].
     */
    public function debtorsAging(string $tenantId, string $asOf, ?string $locationId = null): array
    {
        $sql = "SELECT i.patient_id, i.patient_name, i.patient_mrn, i.due_date, i.patient_owed, p.phone
                FROM invoices i
                LEFT JOIN patients p ON p.id = i.patient_id AND p.tenant_id = i.tenant_id
                WHERE i.tenant_id = ? AND i.transaction_type = 'Sale' AND i.patient_owed > 0
                  AND i.status NOT IN ('Paid','Cancelled') AND i.invoice_type NOT IN ('Proforma','Copy','Training')";
        $args = [$tenantId];
        if ($locationId !== null && $locationId !== '') {
            $sql .= " AND i.location_id = ?";
            $args[] = $locationId;
        }
        $stmt = $this->db->prepare($sql);
        $stmt->execute($args);

        $blank = ['current' => 0.0, 'd1_30' => 0.0, 'd31_60' => 0.0, 'over_60' => 0.0, 'total' => 0.0];
        $rows = [];
        $totals = $blank;
        $asOfTs = strtotime($asOf . ' 00:00:00 UTC');
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $key = (string) ($r['patient_id'] ?: $r['patient_mrn'] . '|' . $r['patient_name']);
            $rows[$key] ??= ['patient_id' => (string) $r['patient_id'], 'patient_name' => $r['patient_name'], 'mrn' => $r['patient_mrn'], 'phone' => (string) ($r['phone'] ?? ''), 'invoices' => 0] + $blank;
            $days = (int) floor(($asOfTs - strtotime(substr((string) $r['due_date'], 0, 10) . ' 00:00:00 UTC')) / 86400);
            $bucket = $days <= 0 ? 'current' : ($days <= 30 ? 'd1_30' : ($days <= 60 ? 'd31_60' : 'over_60'));
            $owed = (float) $r['patient_owed'];
            $rows[$key][$bucket] += $owed;
            $rows[$key]['total'] += $owed;
            $rows[$key]['invoices']++;
            $totals[$bucket] += $owed;
            $totals['total'] += $owed;
        }
        $rows = array_values($rows);
        usort($rows, static fn($a, $b) => $b['total'] <=> $a['total']);
        return ['rows' => $rows, 'totals' => $totals];
    }

    /** 3a. Appointments by month and status. */
    public function appointmentsByMonthStatus(string $tenantId, string $from, string $to, ?string $locationId = null): array
    {
        $out = [];
        foreach ($this->appointments($tenantId, $from, $to, $locationId) as $a) {
            $k = substr((string) $a['appointment_date'], 0, 7) . '|' . $a['status'];
            $out[$k] ??= ['month' => substr((string) $a['appointment_date'], 0, 7), 'status' => (string) $a['status'], 'count' => 0];
            $out[$k]['count']++;
        }
        ksort($out);
        return array_values($out);
    }

    /** 3b. Missed appointments: marked No Show, or still open although the day has passed. */
    public function missedAppointments(string $tenantId, string $from, string $to, ?string $locationId = null, ?string $today = null): array
    {
        $today ??= date('Y-m-d');
        $rows = [];
        foreach ($this->appointments($tenantId, $from, $to, $locationId, true) as $a) {
            $missed = in_array($a['status'], self::MISSED_STATUSES, true)
                || (in_array($a['status'], self::OPEN_STATUSES, true) && substr((string) $a['appointment_date'], 0, 10) < $today);
            if ($missed) {
                $rows[] = [
                    'id' => $a['id'], 'date' => substr((string) $a['appointment_date'], 0, 10), 'time' => (string) $a['time'],
                    'patient_name' => $a['patient_name'], 'mrn' => $a['patient_mrn'], 'phone' => (string) ($a['phone'] ?? ''),
                    'doctor_name' => $a['doctor_name'], 'status' => $a['status'],
                ];
            }
        }
        usort($rows, static fn($a, $b) => [$b['date'], $b['time']] <=> [$a['date'], $a['time']]);
        return $rows;
    }

    /** 3c. Completed appointments and finished visits with no invoice for that patient on that day. */
    public function uninvoicedVisits(string $tenantId, string $from, string $to, ?string $locationId = null): array
    {
        $invoiced = [];
        foreach ($this->invoices($tenantId, $from, $to, $locationId) as $inv) {
            if ($inv['transaction_type'] === 'Sale') {
                $invoiced[$inv['patient_id'] . '|' . substr((string) $inv['service_date'], 0, 10)] = true;
            }
        }
        $rows = [];
        foreach ($this->appointments($tenantId, $from, $to, $locationId, true) as $a) {
            $day = substr((string) $a['appointment_date'], 0, 10);
            $key = $a['patient_id'] . '|' . $day;
            if ($a['status'] === 'Completed' && !isset($invoiced[$key])) {
                $rows[$key] = ['id' => $a['id'], 'source' => 'Appointment', 'date' => $day, 'patient_id' => $a['patient_id'],
                    'patient_name' => $a['patient_name'], 'mrn' => $a['patient_mrn'], 'phone' => (string) ($a['phone'] ?? ''), 'doctor_name' => $a['doctor_name']];
            }
        }
        // Visits closed in the chart that never had an appointment (walk-ins)
        if ($locationId === null || $locationId === '') {
            $stmt = $this->db->prepare(
                "SELECT v.id, v.patient_id, v.doctor_name, SUBSTR(v.created_at, 1, 10) AS day, p.first_name, p.last_name, p.mrn, p.phone
                 FROM past_visits v
                 LEFT JOIN patients p ON p.id = v.patient_id AND p.tenant_id = v.tenant_id
                 WHERE v.tenant_id = ? AND SUBSTR(v.created_at, 1, 10) BETWEEN ? AND ?"
            );
            $stmt->execute([$tenantId, $from, $to]);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $v) {
                $key = $v['patient_id'] . '|' . $v['day'];
                if (isset($invoiced[$key]) || isset($rows[$key])) {
                    continue;
                }
                $rows[$key] = ['id' => $v['id'], 'source' => 'Visit', 'date' => $v['day'], 'patient_id' => $v['patient_id'],
                    'patient_name' => trim(($v['first_name'] ?? '') . ' ' . ($v['last_name'] ?? '')), 'mrn' => (string) ($v['mrn'] ?? ''),
                    'phone' => (string) ($v['phone'] ?? ''), 'doctor_name' => $v['doctor_name']];
            }
        }
        $rows = array_values($rows);
        usort($rows, static fn($a, $b) => $b['date'] <=> $a['date']);
        return $rows;
    }

    /** 4. Practitioner performance. Revenue is credited to the doctor of the completed appointment the invoice belongs to. */
    public function practitionerPerformance(string $tenantId, string $from, string $to, ?string $locationId = null): array
    {
        $docs = [];
        $doctorFor = [];
        foreach ($this->appointments($tenantId, $from, $to, $locationId) as $a) {
            $d = (string) $a['doctor_name'];
            $docs[$d] ??= ['doctor_name' => $d, 'appointments' => 0, 'completed' => 0, 'missed' => 0, 'patients' => [], 'revenue' => 0.0];
            $docs[$d]['appointments']++;
            if ($a['status'] === 'Completed') {
                $docs[$d]['completed']++;
                $docs[$d]['patients'][$a['patient_id']] = true;
                $doctorFor[$a['patient_id'] . '|' . substr((string) $a['appointment_date'], 0, 10)] ??= $d;
            } elseif (in_array($a['status'], self::MISSED_STATUSES, true)) {
                $docs[$d]['missed']++;
            }
        }
        foreach ($this->invoices($tenantId, $from, $to, $locationId) as $inv) {
            $d = $doctorFor[$inv['patient_id'] . '|' . substr((string) $inv['service_date'], 0, 10)] ?? null;
            if ($d !== null) {
                $docs[$d]['revenue'] += ($inv['transaction_type'] === 'Refund' ? -1 : 1) * (float) $inv['amount'];
            }
        }
        foreach ($docs as &$row) {
            $row['patients_seen'] = count($row['patients']);
            unset($row['patients']);
        }
        unset($row);
        $docs = array_values($docs);
        usort($docs, static fn($a, $b) => $b['revenue'] <=> $a['revenue']);
        return $docs;
    }

    /** 5. Active patients with no booking from $today onward, with their last visit. */
    public function patientsWithoutUpcoming(string $tenantId, string $today): array
    {
        $upcoming = $this->db->prepare("SELECT DISTINCT patient_id FROM appointments WHERE tenant_id = ? AND appointment_date >= ? AND status NOT IN ('Cancelled','Completed','No Show','No-Show','Missed')");
        $upcoming->execute([$tenantId, $today]);
        $has = array_flip($upcoming->fetchAll(PDO::FETCH_COLUMN));

        $last = $this->db->prepare("SELECT patient_id, MAX(appointment_date) AS d FROM appointments WHERE tenant_id = ? AND status = 'Completed' GROUP BY patient_id");
        $last->execute([$tenantId]);
        $lastVisit = array_column($last->fetchAll(PDO::FETCH_ASSOC), 'd', 'patient_id');

        $stmt = $this->db->prepare("SELECT id, mrn, first_name, last_name, phone FROM patients WHERE tenant_id = ? AND (is_active = 1 OR is_active IS NULL)");
        $stmt->execute([$tenantId]);
        $rows = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $p) {
            if (isset($has[$p['id']])) {
                continue;
            }
            $rows[] = ['id' => $p['id'], 'mrn' => $p['mrn'], 'patient_name' => trim($p['first_name'] . ' ' . $p['last_name']),
                'phone' => (string) ($p['phone'] ?? ''), 'last_visit' => isset($lastVisit[$p['id']]) ? substr((string) $lastVisit[$p['id']], 0, 10) : ''];
        }
        // Longest since last seen first; never seen last
        usort($rows, static fn($a, $b) => [$a['last_visit'] === '' ? 1 : 0, $a['last_visit']] <=> [$b['last_visit'] === '' ? 1 : 0, $b['last_visit']]);
        return $rows;
    }

    /** 6. New patients in each month of the range, and the running total of patients at month end. */
    public function patientsByMonth(string $tenantId, string $from, string $to): array
    {
        $stmt = $this->db->prepare("SELECT SUBSTR(registration_date, 1, 7) AS m, COUNT(*) AS c FROM patients WHERE tenant_id = ? GROUP BY SUBSTR(registration_date, 1, 7)");
        $stmt->execute([$tenantId]);
        $perMonth = array_column($stmt->fetchAll(PDO::FETCH_ASSOC), 'c', 'm');
        ksort($perMonth);

        $out = [];
        $cursor = strtotime(substr($from, 0, 7) . '-01');
        $end = substr($to, 0, 7);
        while (date('Y-m', $cursor) <= $end) {
            $m = date('Y-m', $cursor);
            $total = 0;
            foreach ($perMonth as $pm => $c) {
                if ($pm <= $m) {
                    $total += (int) $c;
                }
            }
            $out[] = ['month' => $m, 'new' => (int) ($perMonth[$m] ?? 0), 'total' => $total];
            $cursor = strtotime('+1 month', $cursor);
        }
        return $out;
    }

    /**
     * 7. Payments by method, in total and by day.
     * Returns ['by_method' => [method => amount], 'by_day' => [['date' => ..., method => amount, 'total' => ...]], 'total' => float].
     */
    public function paymentsSummary(string $tenantId, string $from, string $to, ?string $locationId = null): array
    {
        $byMethod = [];
        $byDay = [];
        foreach ($this->invoices($tenantId, $from, $to, $locationId) as $inv) {
            $sign = $inv['transaction_type'] === 'Refund' ? -1 : 1;
            $lines = json_decode((string) ($inv['payment_methods'] ?? ''), true);
            if (!is_array($lines) || $lines === []) {
                $share = max(0.0, (float) $inv['amount'] - (float) $inv['insurance_covered'] - max(0.0, (float) $inv['patient_owed']));
                $lines = $share > 0 ? [['type' => 'Cash', 'amount' => $share]] : [];
            }
            $day = substr((string) $inv['service_date'], 0, 10);
            foreach ($lines as $l) {
                $type = (string) ($l['type'] ?? 'Cash');
                $amt = $sign * (float) ($l['amount'] ?? 0);
                $byMethod[$type] = ($byMethod[$type] ?? 0.0) + $amt;
                $byDay[$day] ??= ['date' => $day, 'total' => 0.0];
                $byDay[$day][$type] = ($byDay[$day][$type] ?? 0.0) + $amt;
                $byDay[$day]['total'] += $amt;
            }
        }
        ksort($byMethod);
        ksort($byDay);
        return ['by_method' => $byMethod, 'by_day' => array_values($byDay), 'total' => array_sum($byMethod)];
    }


    // --- report catalogue (page and CSV download both read this) --------

    /**
     * Reports offered on the Reports page: key => [title, what it shows, needs a date range, can filter by location].
     */
    public static function catalogue(): array
    {
        return [
            'revenue'       => ['Revenue by month', 'Billed, collected and refunded each month.', true, true],
            'debtors'       => ['Outstanding invoices', 'Who owes money, grouped by how late it is. Shows what is owed today.', false, true],
            'appt_status'   => ['Appointments by month', 'How many appointments in each month, by status.', true, true],
            'missed'        => ['Missed appointments', 'Patients who did not come, with phone numbers to follow up.', true, true],
            'uninvoiced'    => ['Visits not invoiced', 'Completed visits with no invoice for that patient on that day.', true, true],
            'practitioners' => ['Practitioner performance', 'Appointments, patients seen and billing for each doctor.', true, true],
            'no_upcoming'   => ['Patients with no booking', 'Patients with nothing booked from today, longest away first.', false, false],
            'patients'      => ['Patients by month', 'New patients each month and the running total.', true, false],
            'payments'      => ['Payments by method', 'Money received each day, split by cash, card and so on.', true, true],
            // HOOK: referral source reports are built on their own page by another change. Add nothing here.
        ];
    }

    /**
     * One report as a plain table: ['title','note','columns' => [[key,label,type]],'rows' => [assoc],'totals' => assoc|null].
     * Column types: text, int, money, date, month.
     */
    public function build(string $key, string $tenantId, string $from, string $to, ?string $locationId = null, ?string $today = null): ?array
    {
        $today ??= date('Y-m-d');
        $cat = self::catalogue();
        if (!isset($cat[$key])) {
            return null;
        }
        $out = ['key' => $key, 'title' => $cat[$key][0], 'note' => $cat[$key][1], 'totals' => null];
        switch ($key) {
            case 'revenue':
                $rows = $this->revenueByMonth($tenantId, $from, $to, $locationId);
                $out['columns'] = [['month', 'Month', 'month'], ['invoices', 'Invoices', 'int'], ['raised', 'Billed', 'money'], ['insurance', 'Billed to insurers', 'money'],
                    ['paid', 'Collected', 'money'], ['outstanding', 'Still owed', 'money'], ['refunds', 'Refunds', 'money'], ['net', 'Collected less refunds', 'money']];
                $out['totals'] = $this->sum($rows, ['invoices', 'raised', 'insurance', 'paid', 'outstanding', 'refunds', 'net'], 'Total', 'month');
                break;
            case 'debtors':
                $r = $this->debtorsAging($tenantId, $today, $locationId);
                $rows = $r['rows'];
                $out['columns'] = [['patient_name', 'Patient', 'text'], ['mrn', 'MRN', 'text'], ['phone', 'Phone', 'text'], ['invoices', 'Invoices', 'int'],
                    ['current', 'Not yet due', 'money'], ['d1_30', '1-30 days late', 'money'], ['d31_60', '31-60 days late', 'money'], ['over_60', 'Over 60 days late', 'money'], ['total', 'Total owed', 'money']];
                $out['totals'] = ['patient_name' => 'Total'] + $r['totals'];
                $out['note'] .= ' As at ' . $today . '.';
                break;
            case 'appt_status':
                $rows = $this->appointmentsByMonthStatus($tenantId, $from, $to, $locationId);
                $out['columns'] = [['month', 'Month', 'month'], ['status', 'Status', 'text'], ['count', 'Appointments', 'int']];
                $out['totals'] = $this->sum($rows, ['count'], 'Total', 'month');
                break;
            case 'missed':
                $rows = $this->missedAppointments($tenantId, $from, $to, $locationId, $today);
                $out['columns'] = [['date', 'Date', 'date'], ['time', 'Time', 'text'], ['patient_name', 'Patient', 'text'], ['mrn', 'MRN', 'text'], ['phone', 'Phone', 'text'], ['doctor_name', 'Doctor', 'text'], ['status', 'Status', 'text']];
                break;
            case 'uninvoiced':
                $rows = $this->uninvoicedVisits($tenantId, $from, $to, $locationId);
                $out['columns'] = [['date', 'Date', 'date'], ['patient_name', 'Patient', 'text'], ['mrn', 'MRN', 'text'], ['phone', 'Phone', 'text'], ['doctor_name', 'Doctor', 'text'], ['source', 'Found in', 'text']];
                break;
            case 'practitioners':
                $rows = $this->practitionerPerformance($tenantId, $from, $to, $locationId);
                $out['columns'] = [['doctor_name', 'Doctor', 'text'], ['appointments', 'Appointments', 'int'], ['completed', 'Completed', 'int'], ['missed', 'Missed', 'int'], ['patients_seen', 'Patients seen', 'int'], ['revenue', 'Billed', 'money']];
                $out['totals'] = $this->sum($rows, ['appointments', 'completed', 'missed', 'revenue'], 'Total', 'doctor_name');
                break;
            case 'no_upcoming':
                $rows = $this->patientsWithoutUpcoming($tenantId, $today);
                $out['columns'] = [['patient_name', 'Patient', 'text'], ['mrn', 'MRN', 'text'], ['phone', 'Phone', 'text'], ['last_visit', 'Last visit', 'date']];
                break;
            case 'patients':
                $rows = $this->patientsByMonth($tenantId, $from, $to);
                $out['columns'] = [['month', 'Month', 'month'], ['new', 'New patients', 'int'], ['total', 'All patients at month end', 'int']];
                break;
            default: // payments
                $r = $this->paymentsSummary($tenantId, $from, $to, $locationId);
                $rows = $r['by_day'];
                $out['columns'] = [['date', 'Date', 'date']];
                foreach (array_keys($r['by_method']) as $method) {
                    $out['columns'][] = [$method, $method, 'money'];
                }
                $out['columns'][] = ['total', 'Total', 'money'];
                $out['totals'] = ['date' => 'Total'] + $r['by_method'] + ['total' => $r['total']];
        }
        $out['rows'] = $rows;
        return $out;
    }

    private function sum(array $rows, array $fields, string $label, string $labelField): ?array
    {
        if ($rows === []) {
            return null;
        }
        $t = [$labelField => $label];
        foreach ($fields as $f) {
            $t[$f] = array_sum(array_column($rows, $f));
        }
        return $t;
    }

    // --- shared queries -------------------------------------------------

    /** Countable invoices (Sale or Refund, not cancelled, not a proforma or copy) in the range. */
    private function invoices(string $tenantId, string $from, string $to, ?string $locationId): array
    {
        $sql = "SELECT id, patient_id, service_date, amount, insurance_covered, patient_owed, transaction_type, payment_methods
                FROM invoices
                WHERE tenant_id = ? AND service_date BETWEEN ? AND ?
                  AND status <> 'Cancelled' AND invoice_type NOT IN ('Proforma','Copy','Training')
                  AND transaction_type IN ('Sale','Refund')";
        $args = [$tenantId, $from, $to];
        if ($locationId !== null && $locationId !== '') {
            $sql .= " AND location_id = ?";
            $args[] = $locationId;
        }
        $stmt = $this->db->prepare($sql . " ORDER BY service_date ASC");
        $stmt->execute($args);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    private function appointments(string $tenantId, string $from, string $to, ?string $locationId, bool $withPhone = false): array
    {
        $sql = "SELECT a.id, a.patient_id, a.patient_name, a.patient_mrn, a.doctor_name, a.appointment_date, a.time, a.status"
            . ($withPhone ? ", p.phone" : "")
            . " FROM appointments a"
            . ($withPhone ? " LEFT JOIN patients p ON p.id = a.patient_id AND p.tenant_id = a.tenant_id" : "")
            . " WHERE a.tenant_id = ? AND a.appointment_date BETWEEN ? AND ?";
        $args = [$tenantId, $from, $to];
        if ($locationId !== null && $locationId !== '') {
            $sql .= " AND a.location_id = ?";
            $args[] = $locationId;
        }
        $stmt = $this->db->prepare($sql . " ORDER BY a.appointment_date ASC");
        $stmt->execute($args);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
}
