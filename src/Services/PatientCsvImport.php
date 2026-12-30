<?php
declare(strict_types=1);

namespace ClinicFlow\Services;

use ClinicFlow\Domain\Patient\Patient;
use ClinicFlow\Domain\ValueObjects\MRN;
use ClinicFlow\Repositories\PatientRepository;
use ClinicFlow\Shared\TenantContext;
use ClinicFlow\Utils\Uuid;
use PDO;
use Throwable;

/**
 * Moves patients in from another system's CSV export (Cliniko and similar).
 *
 * Nothing here writes raw SQL for patients: new charts go through PatientRepository::save with a
 * patient number from DocumentNumbers::issue, exactly like the registration screen, and changes to
 * existing charts go through PatientRepository::update.
 *
 * Rules that keep a clinic's data safe:
 *  - Only this clinic's patients are looked at when checking for duplicates.
 *  - A patient already on file is matched by ID number / MRN, or by name + date of birth.
 *  - "Skip" leaves a matching patient alone. "Update" only fills in details that are blank on the
 *    chart; a value that is already there is kept and reported, never replaced.
 *  - A row is imported whole or not at all, and every skipped row is recorded with its reason.
 */
final class PatientCsvImport
{
    public const MAX_ROWS = 5000;
    public const CHUNK = 200;
    public const PREVIEW_ROWS = 20;
    public const MODE_SKIP = 'skip';
    public const MODE_UPDATE = 'update';

    /** field key => label shown in the mapping screen */
    public const FIELDS = [
        'first_name'              => 'First name',
        'last_name'               => 'Last name',
        'dob'                     => 'Date of birth',
        'gender'                  => 'Gender',
        'mobile'                  => 'Mobile',
        'phone'                   => 'Phone',
        'email'                   => 'Email',
        'address'                 => 'Address',
        'city'                    => 'City',
        'state'                   => 'State / province',
        'postcode'                => 'Postcode',
        'notes'                   => 'Notes',
        'id_number'               => 'ID number (Medicare, social welfare, ...)',
        'mrn'                     => 'Patient number in the old system',
        'emergency_contact_name'  => 'Emergency contact',
        'emergency_contact_phone' => 'Emergency contact phone',
        'insurance_provider'      => 'Insurance provider',
        'insurance_policy_number' => 'Insurance policy number',
    ];

    public const REQUIRED = ['first_name', 'last_name', 'dob'];

    /** Labels for the fields an update can fill in on an existing chart. */
    public const UPDATABLE = [
        'gender' => 'Gender', 'phone' => 'Phone', 'email' => 'Email', 'address' => 'Address',
        'emergency_contact_name' => 'Emergency contact', 'emergency_contact_phone' => 'Emergency contact phone',
        'insurance_provider' => 'Insurance provider', 'insurance_policy_number' => 'Insurance policy number',
        'clinical_notes' => 'Notes',
    ];

    /** normalised header => field */
    private const SYNONYMS = [
        'firstname' => 'first_name', 'first' => 'first_name', 'givenname' => 'first_name', 'givennames' => 'first_name', 'forename' => 'first_name',
        'lastname' => 'last_name', 'surname' => 'last_name', 'last' => 'last_name', 'familyname' => 'last_name',
        'dateofbirth' => 'dob', 'dob' => 'dob', 'birthdate' => 'dob', 'birthday' => 'dob', 'born' => 'dob',
        'gender' => 'gender', 'sex' => 'gender',
        'mobile' => 'mobile', 'mobilephone' => 'mobile', 'mobilenumber' => 'mobile', 'cell' => 'mobile', 'cellphone' => 'mobile',
        'phone' => 'phone', 'telephone' => 'phone', 'phonenumber' => 'phone', 'homephone' => 'phone', 'workphone' => 'phone', 'contactnumber' => 'phone',
        'email' => 'email', 'emailaddress' => 'email',
        'address' => 'address', 'address1' => 'address', 'address2' => 'address', 'address3' => 'address', 'addressline1' => 'address',
        'addressline2' => 'address', 'streetaddress' => 'address', 'street' => 'address',
        'city' => 'city', 'suburb' => 'city', 'town' => 'city',
        'state' => 'state', 'province' => 'state', 'division' => 'state',
        'postcode' => 'postcode', 'postalcode' => 'postcode', 'zip' => 'postcode', 'zipcode' => 'postcode',
        'notes' => 'notes', 'note' => 'notes', 'patientnotes' => 'notes', 'comments' => 'notes', 'importantnotes' => 'notes',
        'medicare' => 'id_number', 'medicareid' => 'id_number', 'medicarenumber' => 'id_number', 'idnumber' => 'id_number',
        'nationalid' => 'id_number', 'governmentid' => 'id_number', 'socialwelfareid' => 'id_number', 'nhn' => 'id_number',
        'mrn' => 'mrn', 'patientid' => 'mrn', 'patientnumber' => 'mrn', 'patientno' => 'mrn', 'chartnumber' => 'mrn',
        'id' => 'mrn', 'medicalrecordnumber' => 'mrn',
        'emergencycontact' => 'emergency_contact_name', 'emergencycontactname' => 'emergency_contact_name', 'emergencyname' => 'emergency_contact_name',
        'nextofkin' => 'emergency_contact_name',
        'emergencycontactphone' => 'emergency_contact_phone', 'emergencycontactnumber' => 'emergency_contact_phone',
        'emergencyphone' => 'emergency_contact_phone', 'nextofkinphone' => 'emergency_contact_phone',
        'insurance' => 'insurance_provider', 'insuranceprovider' => 'insurance_provider', 'insurer' => 'insurance_provider', 'healthfund' => 'insurance_provider',
        'insurancepolicynumber' => 'insurance_policy_number', 'insurancenumber' => 'insurance_policy_number', 'policynumber' => 'insurance_policy_number',
        'memberid' => 'insurance_policy_number',
    ];

    private const MONTHS = [
        'jan' => 1, 'january' => 1, 'feb' => 2, 'february' => 2, 'mar' => 3, 'march' => 3, 'apr' => 4, 'april' => 4,
        'may' => 5, 'jun' => 6, 'june' => 6, 'jul' => 7, 'july' => 7, 'aug' => 8, 'august' => 8,
        'sep' => 9, 'sept' => 9, 'september' => 9, 'oct' => 10, 'october' => 10, 'nov' => 11, 'november' => 11, 'dec' => 12, 'december' => 12,
    ];

    private PatientRepository $repo;

    public function __construct(private PDO $pdo, private string $tenantId)
    {
        // The repository reads the clinic from the signed-in session, so refuse to run for any other.
        if (TenantContext::getTenantId() !== $tenantId) {
            throw new \LogicException('The import must run for the clinic that is signed in.');
        }
        $this->repo = new PatientRepository($pdo);
    }

    // ---- reading the file ---------------------------------------------------

    /** @return array{headers:list<string>,rows:list<list<string>>} */
    public static function parseFile(string $path): array
    {
        $text = @file_get_contents($path);
        if ($text === false) {
            throw new \RuntimeException('The uploaded file could not be read.');
        }
        return self::parseString($text);
    }

    /** @return array{headers:list<string>,rows:list<list<string>>} */
    public static function parseString(string $text): array
    {
        if (str_starts_with($text, "\xEF\xBB\xBF")) {
            $text = substr($text, 3);
        }
        if (!mb_check_encoding($text, 'UTF-8')) {
            $text = mb_convert_encoding($text, 'UTF-8', 'Windows-1252');
        }
        $firstLine = strtok($text, "\n") ?: '';
        $best = ',';
        $bestN = -1;
        foreach ([',', ';', "\t"] as $d) {
            $n = substr_count($firstLine, $d);
            if ($n > $bestN) { $best = $d; $bestN = $n; }
        }

        $h = fopen('php://temp', 'w+');
        fwrite($h, $text);
        rewind($h);
        $headers = null;
        $rows = [];
        while (($r = fgetcsv($h, 0, $best, '"', '')) !== false) {
            if ($r === [null]) continue; // blank line
            $r = array_map(static fn($c) => CsvSafe::unguard(trim((string) $c)), $r);
            if (implode('', $r) === '') continue;
            if ($headers === null) {
                $headers = $r;
                continue;
            }
            $n = count($headers);
            $r = array_slice(array_pad($r, $n, ''), 0, $n);
            $rows[] = $r;
            if (count($rows) > self::MAX_ROWS) {
                fclose($h);
                throw new \RuntimeException('This file has more than ' . self::MAX_ROWS . ' patients. Split it into smaller files and import them one at a time.');
            }
        }
        fclose($h);
        if ($headers === null || count(array_filter($headers, static fn($x) => $x !== '')) === 0) {
            throw new \RuntimeException('The first row of the file must be the column names.');
        }
        if ($rows === []) {
            throw new \RuntimeException('The file has column names but no patients.');
        }
        return ['headers' => $headers, 'rows' => $rows];
    }

    // ---- column mapping -----------------------------------------------------

    /** @return array<int,string> column index => field key, or '' when not recognised */
    public static function autoMap(array $headers): array
    {
        $map = [];
        $used = [];
        foreach (array_values($headers) as $i => $h) {
            $key = preg_replace('/[^a-z0-9]+/', '', mb_strtolower((string) $h)) ?? '';
            $field = self::SYNONYMS[$key] ?? '';
            // "Medicare/ID" style headers: look at each half
            if ($field === '' && str_contains((string) $h, '/')) {
                foreach (explode('/', (string) $h) as $part) {
                    $k = preg_replace('/[^a-z0-9]+/', '', mb_strtolower($part)) ?? '';
                    if (isset(self::SYNONYMS[$k]) && self::SYNONYMS[$k] === 'id_number') { $field = 'id_number'; break; }
                }
            }
            if ($field !== '' && $field !== 'address' && isset($used[$field])) {
                $field = ''; // the first column for a field wins; the rest can be set by hand
            }
            if ($field !== '') $used[$field] = true;
            $map[$i] = $field;
        }
        return $map;
    }

    /** Clean a posted mapping: only known fields, indexes inside the file. */
    public static function cleanMapping(array $posted, int $columns): array
    {
        $map = [];
        for ($i = 0; $i < $columns; $i++) {
            $f = (string) ($posted[$i] ?? '');
            $map[$i] = isset(self::FIELDS[$f]) ? $f : '';
        }
        return $map;
    }

    /** @return list<string> required fields no column is mapped to */
    public static function missingRequired(array $mapping): array
    {
        return array_values(array_filter(self::REQUIRED, static fn($f) => !in_array($f, $mapping, true)));
    }

    // ---- dates --------------------------------------------------------------

    /** Understand a date of birth in the usual layouts. Day comes first when it is ambiguous. */
    public static function parseDate(string $raw): ?string
    {
        $s = trim($raw);
        $s = preg_replace('/[T\s]\d{1,2}:\d{2}(:\d{2})?(\.\d+)?\s*(Z|[+-]\d{2}:?\d{2})?$/i', '', $s) ?? $s;
        $s = trim($s);
        if ($s === '') return null;
        $ymd = static fn(int $y, int $m, int $d): ?string =>
            ($y >= 1000 && checkdate($m, $d, $y)) ? sprintf('%04d-%02d-%02d', $y, $m, $d) : null;

        if (preg_match('/^(\d{4})[-\/.](\d{1,2})[-\/.](\d{1,2})$/', $s, $m)) {
            return $ymd((int) $m[1], (int) $m[2], (int) $m[3]);
        }
        if (preg_match('/^(\d{1,2})[-\/.](\d{1,2})[-\/.](\d{4})$/', $s, $m)) {
            return $ymd((int) $m[3], (int) $m[2], (int) $m[1]) ?? $ymd((int) $m[3], (int) $m[1], (int) $m[2]);
        }
        if (preg_match('/^(\d{1,2})(?:st|nd|rd|th)?[\s\-\/]+([A-Za-z]+)\.?,?[\s\-\/]+(\d{4})$/', $s, $m)) {
            $mo = self::MONTHS[strtolower($m[2])] ?? null;
            return $mo ? $ymd((int) $m[3], $mo, (int) $m[1]) : null;
        }
        if (preg_match('/^([A-Za-z]+)\.?\s+(\d{1,2})(?:st|nd|rd|th)?,?\s+(\d{4})$/', $s, $m)) {
            $mo = self::MONTHS[strtolower($m[1])] ?? null;
            return $mo ? $ymd((int) $m[3], $mo, (int) $m[2]) : null;
        }
        return null;
    }

    // ---- checking rows ------------------------------------------------------

    /**
     * Work out what would happen to every row, without saving anything.
     *
     * @return list<array<string,mixed>> one entry per row: row (line number in the file), action
     *         (create|update|skip|error), name, problems, warnings, reason, filled, kept, match, record
     */
    public function analyse(array $headers, array $rows, array $mapping, string $mode): array
    {
        $mode = $mode === self::MODE_UPDATE ? self::MODE_UPDATE : self::MODE_SKIP;
        [$existing, $byId, $byName] = $this->loadExisting();
        $seenName = [];
        $seenId = [];
        $seenPatient = [];
        $out = [];

        foreach (array_values($rows) as $n => $cells) {
            $rowNo = $n + 2; // line 1 is the column names
            $res = [
                'row' => $rowNo, 'action' => 'create', 'name' => '', 'problems' => [], 'warnings' => [],
                'reason' => '', 'filled' => [], 'kept' => [], 'match' => null, 'record' => [], 'cells' => array_values($cells),
            ];
            $rec = $this->record($headers, $cells, $mapping, $res['problems'], $res['warnings']);
            $res['record'] = $rec;
            $res['name'] = trim(($rec['first_name'] ?? '') . ' ' . ($rec['last_name'] ?? ''));
            if ($res['problems']) {
                $res['action'] = 'error';
                $res['reason'] = implode(' ', $res['problems']);
                $out[] = $res;
                continue;
            }

            $nameKey = self::nameKey($rec['first_name'], $rec['last_name'], $rec['dob']);
            $idKeys = array_map(static fn($i) => self::idKey($i['number']), $rec['ids']);

            // The same person twice in this file
            $dupRow = $seenName[$nameKey] ?? null;
            foreach ($idKeys as $k) { $dupRow ??= $seenId[$k] ?? null; }
            if ($dupRow !== null) {
                $res['action'] = 'skip';
                $res['reason'] = "Same patient as row {$dupRow} in this file.";
                $out[] = $res;
                continue;
            }

            // Already on file at this clinic?
            $matchId = null;
            $by = '';
            foreach ($idKeys as $k) {
                if (isset($byId[$k])) { $matchId = $byId[$k]; $by = 'ID number'; break; }
            }
            if ($matchId === null && isset($byName[$nameKey])) {
                $matchId = $byName[$nameKey];
                $by = 'name and date of birth';
            }

            if ($matchId !== null) {
                $p = $existing[$matchId];
                $label = $p['mrn'] . ' ' . trim($p['first_name'] . ' ' . $p['last_name']);
                $res['match'] = ['id' => $matchId, 'mrn' => $p['mrn'], 'name' => trim($p['first_name'] . ' ' . $p['last_name']), 'by' => $by];
                $sameDob = $p['dob'] === $rec['dob'];
                $sameName = self::nameKey($p['first_name'], $p['last_name'], '') === self::nameKey($rec['first_name'], $rec['last_name'], '');
                if ($by === 'ID number' && !$sameDob && !$sameName) {
                    $res['action'] = 'skip';
                    $res['reason'] = "The ID number matches {$label}, but the name and date of birth differ. Check the ID, then add this patient by hand if they are someone else.";
                } elseif (isset($seenPatient[$matchId])) {
                    $res['action'] = 'skip';
                    $res['reason'] = "Same patient as row {$seenPatient[$matchId]} in this file.";
                } elseif ($mode === self::MODE_SKIP) {
                    $res['action'] = 'skip';
                    $res['reason'] = "Already on file as {$label} (matched by {$by}).";
                    $seenPatient[$matchId] = $rowNo;
                } else {
                    $this->planUpdate($res, $p, $rec);
                    if ($res['filled'] === [] && $res['newIds'] === []) {
                        $res['action'] = 'skip';
                        $res['reason'] = "Already on file as {$label} (matched by {$by}); nothing new to add.";
                    }
                    $seenPatient[$matchId] = $rowNo;
                }
            }

            if ($res['action'] === 'create') {
                $seenName[$nameKey] = $rowNo;
                foreach ($idKeys as $k) { $seenId[$k] = $rowNo; }
            }
            $out[] = $res;
        }
        return $out;
    }

    /**
     * What the preview screen shows: the first rows in full, and totals for the whole file.
     * @return array{rows:list<array>,total:int,counts:array<string,int>,shown:int}
     */
    public function preview(array $headers, array $rows, array $mapping, string $mode): array
    {
        $all = $this->analyse($headers, $rows, $mapping, $mode);
        $counts = ['create' => 0, 'update' => 0, 'skip' => 0, 'error' => 0];
        foreach ($all as $r) { $counts[$r['action']]++; }
        $shown = array_slice($all, 0, self::PREVIEW_ROWS);
        foreach ($shown as &$r) { unset($r['cells']); }
        unset($r);
        return ['rows' => $shown, 'total' => count($all), 'counts' => $counts, 'shown' => count($shown)];
    }

    // ---- importing ----------------------------------------------------------

    /**
     * Save the patients, a chunk of rows at a time, and record the batch.
     *
     * @return array{id:string,total:int,created:int,updated:int,skipped:int,skipped_rows:list<array{row:int,reason:string,cells:list<string>}>}
     */
    public function run(array $headers, array $rows, array $mapping, string $mode, string $filename): array
    {
        if (count($rows) > self::MAX_ROWS) {
            throw new \RuntimeException('This file has more than ' . self::MAX_ROWS . ' patients.');
        }
        $analysis = $this->analyse($headers, $rows, $mapping, $mode);
        $created = 0;
        $updated = 0;
        $skipped = [];
        $todo = [];
        foreach ($analysis as $r) {
            if (in_array($r['action'], ['create', 'update'], true)) {
                $todo[] = $r;
            } else {
                $skipped[] = ['row' => $r['row'], 'reason' => $r['reason'], 'cells' => $r['cells']];
            }
        }

        foreach (array_chunk($todo, self::CHUNK) as $chunk) {
            $c = 0;
            $u = 0;
            $own = !$this->pdo->inTransaction();
            try {
                if ($own) $this->pdo->beginTransaction();
                foreach ($chunk as $r) {
                    if ($r['action'] === 'create') { $this->create($r['record']); $c++; }
                    else { $this->applyUpdate($r); $u++; }
                }
                if ($own) $this->pdo->commit();
                $created += $c;
                $updated += $u;
            } catch (Throwable $e) {
                if ($own && $this->pdo->inTransaction()) $this->pdo->rollBack();
                error_log('[patient import] ' . $e->getMessage());
                foreach ($chunk as $r) {
                    $skipped[] = ['row' => $r['row'], 'reason' => 'This group of rows could not be saved, so none of it was imported. Try this file again.', 'cells' => $r['cells']];
                }
            }
        }
        usort($skipped, static fn($a, $b) => $a['row'] <=> $b['row']);

        $id = 'imp-' . Uuid::uuidv7();
        $this->pdo->prepare(
            'INSERT INTO import_batches (id, tenant_id, kind, filename, user_id, user_name, mode, total_rows, created_count, updated_count, skipped_count, skipped_rows, headers)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $id, $this->tenantId, 'patients', mb_substr($filename, 0, 255),
            (string) ($_SESSION['user_id'] ?? ''), mb_substr((string) ($_SESSION['user_name'] ?? ''), 0, 100),
            $mode === self::MODE_UPDATE ? self::MODE_UPDATE : self::MODE_SKIP, count($analysis), $created, $updated, count($skipped),
            json_encode($skipped, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), json_encode(array_values($headers), JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
        ]);

        try {
            (new AuditService($this->pdo))->log(
                'IMPORT_PATIENTS',
                "Imported patients from {$filename}: {$created} added, {$updated} updated, " . count($skipped) . " skipped (batch {$id})",
                null, null, null, $this->tenantId
            );
        } catch (Throwable $e) {
            error_log('[patient import] audit: ' . $e->getMessage());
        }

        return ['id' => $id, 'total' => count($analysis), 'created' => $created, 'updated' => $updated, 'skipped' => count($skipped), 'skipped_rows' => $skipped];
    }

    /** @return array<string,mixed>|null */
    public function batch(string $id): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM import_batches WHERE id = ? AND tenant_id = ? LIMIT 1');
        $st->execute([$id, $this->tenantId]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        return $r ?: null;
    }

    /** @return list<array<string,mixed>> */
    public function recentBatches(int $limit = 10): array
    {
        $st = $this->pdo->prepare('SELECT id, kind, filename, user_name, mode, total_rows, created_count, updated_count, skipped_count, created_at FROM import_batches WHERE tenant_id = ? ORDER BY created_at DESC, id DESC LIMIT ' . max(1, min(50, $limit)));
        $st->execute([$this->tenantId]);
        return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    // ---- internals ----------------------------------------------------------

    /** Build the clean values for one row, collecting problems (row is refused) and warnings (value dropped). */
    private function record(array $headers, array $cells, array $mapping, array &$problems, array &$warnings): array
    {
        $vals = [];
        $addressParts = [];
        $labelFor = [];
        foreach ($mapping as $i => $field) {
            if ($field === '') continue;
            $v = self::tidy((string) ($cells[$i] ?? ''), $field === 'notes' ? 5000 : 255);
            if ($v === '') continue;
            if ($field === 'address') { $addressParts[] = $v; continue; }
            if (!isset($vals[$field])) {
                $vals[$field] = $v;
                $labelFor[$field] = (string) ($headers[$i] ?? '');
            }
        }

        $first = mb_substr($vals['first_name'] ?? '', 0, 100);
        $last = mb_substr($vals['last_name'] ?? '', 0, 100);
        if ($first === '') $problems[] = 'First name is missing.';
        if ($last === '') $problems[] = 'Last name is missing.';

        $dobRaw = $vals['dob'] ?? '';
        $dob = '';
        if ($dobRaw === '') {
            $problems[] = 'Date of birth is missing.';
        } else {
            $parsed = self::parseDate($dobRaw);
            if ($parsed === null) {
                $problems[] = "Date of birth \"{$dobRaw}\" is not a date I can read. Use day/month/year, for example 25/12/1980.";
            } elseif (($p = PatientIntake::dobProblem($parsed)) !== null) {
                $problems[] = $p;
            } else {
                $dob = $parsed;
            }
        }

        // Phone: mobile first, then the other number; unusable values are dropped with a warning
        $phone = '';
        $badPhone = '';
        foreach (['mobile', 'phone'] as $f) {
            $v = $vals[$f] ?? '';
            if ($v === '') continue;
            if (PatientIntake::phoneProblem($v, false) === null) { $phone = $v; break; }
            $badPhone = $badPhone ?: $v;
        }
        if ($phone === '' && $badPhone !== '') $warnings[] = "Phone number \"{$badPhone}\" was left out because it does not look like a phone number.";

        $email = $vals['email'] ?? '';
        if ($email !== '' && PatientIntake::emailProblem($email) !== null) {
            $warnings[] = "Email \"{$email}\" was left out because it is not a valid address.";
            $email = '';
        }
        $ePhone = $vals['emergency_contact_phone'] ?? '';
        if ($ePhone !== '' && PatientIntake::phoneProblem($ePhone, false) !== null) {
            $warnings[] = "Emergency contact phone \"{$ePhone}\" was left out because it does not look like a phone number.";
            $ePhone = '';
        }

        $gRaw = $vals['gender'] ?? '';
        $g = strtolower($gRaw);
        $gender = in_array($g, ['m', 'male', 'man', 'boy'], true) ? 'Male'
            : (in_array($g, ['f', 'female', 'woman', 'girl'], true) ? 'Female' : 'Other');
        if ($gRaw !== '' && $gender === 'Other' && !in_array($g, ['o', 'other', 'x', 'nonbinary', 'non-binary', 'unknown', 'u'], true)) {
            $warnings[] = "Gender \"{$gRaw}\" was recorded as Other.";
        }

        $address = implode(', ', array_filter(array_merge(
            $addressParts,
            [$vals['city'] ?? '', $vals['state'] ?? '', $vals['postcode'] ?? '']
        ), static fn($x) => $x !== ''));

        $ids = [];
        if (($vals['id_number'] ?? '') !== '') {
            $label = self::tidy($labelFor['id_number'] ?? '', 60);
            $ids[] = ['type' => $label !== '' ? $label : 'ID number', 'number' => mb_substr($vals['id_number'], 0, 60)];
        }
        if (($vals['mrn'] ?? '') !== '') {
            $ids[] = ['type' => 'Previous system ID', 'number' => mb_substr($vals['mrn'], 0, 60)];
        }

        return [
            'first_name' => $first, 'last_name' => $last, 'dob' => $dob, 'gender' => $gender,
            'phone' => $phone, 'email' => $email, 'address' => $address,
            'emergency_contact_name' => mb_substr($vals['emergency_contact_name'] ?? '', 0, 255), 'emergency_contact_phone' => $ePhone,
            'insurance_provider' => mb_substr($vals['insurance_provider'] ?? '', 0, 255),
            'insurance_policy_number' => mb_substr($vals['insurance_policy_number'] ?? '', 0, 100),
            'clinical_notes' => $vals['notes'] ?? '', 'ids' => $ids,
        ];
    }

    /** Decide which blank details an existing chart gets, and which differing ones are kept. */
    private function planUpdate(array &$res, array $existing, array $rec): void
    {
        $res['action'] = 'update';
        $res['filled'] = [];
        $res['kept'] = [];
        foreach (array_keys(self::UPDATABLE) as $f) {
            $new = (string) ($rec[$f] ?? '');
            if ($new === '' || ($f === 'gender' && ($rec['gender'] ?? '') === 'Other')) continue;
            $old = trim((string) ($existing[$f] ?? ''));
            if ($old === '') {
                $res['filled'][] = $f;
            } elseif (mb_strtolower($old) !== mb_strtolower($new)) {
                $res['kept'][] = $f;
            }
        }
        $have = array_map(static fn($i) => self::idKey($i['number']), PatientIdentifiers::forPatient($this->pdo, $this->tenantId, (string) $existing['id']));
        $res['newIds'] = array_values(array_filter($rec['ids'], static fn($i) => !in_array(self::idKey($i['number']), $have, true)));
    }

    private function create(array $rec): void
    {
        $id = Uuid::uuidv7();
        [$mrn] = DocumentNumbers::issue($this->pdo, $this->tenantId, 'patients', 'mrn', '#', 5, function (string $mrn) use ($rec, $id): void {
            // Allergies and blood group are left blank: another system's export says nothing about them,
            // and "None" or a default group on a chart would be a claim nobody made.
            $this->repo->save(Patient::create(
                tenantId: $this->tenantId,
                firstName: $rec['first_name'],
                lastName: $rec['last_name'],
                dob: new \DateTimeImmutable($rec['dob']),
                gender: $rec['gender'],
                phone: $rec['phone'] ?: null,
                email: $rec['email'] ?: null,
                address: $rec['address'] ?: null,
                emergencyContactName: $rec['emergency_contact_name'] ?: null,
                emergencyContactPhone: $rec['emergency_contact_phone'] ?: null,
                insuranceProvider: $rec['insurance_provider'] ?: null,
                insurancePolicyNumber: $rec['insurance_policy_number'] ?: null,
                knownAllergies: '',
                bloodGroup: '',
                mrn: MRN::fromString($mrn),
                id: $id
            ));
        }, 10001);

        if ($rec['clinical_notes'] !== '') {
            $this->repo->update($id, ['clinical_notes' => $rec['clinical_notes']]);
        }
        if ($rec['ids'] !== [] && !PatientIdentifiers::save($this->pdo, $this->tenantId, $id, PatientIdentifiers::clean(
            array_column($rec['ids'], 'type'), [], array_column($rec['ids'], 'number')
        ))) {
            throw new \RuntimeException('ID numbers could not be saved.');
        }
    }

    private function applyUpdate(array $r): void
    {
        $id = (string) $r['match']['id'];
        $data = [];
        foreach ($r['filled'] as $f) { $data[$f] = $r['record'][$f]; }
        if ($data !== []) $this->repo->update($id, $data);
        if ($r['newIds'] !== []) {
            $merged = array_merge(PatientIdentifiers::forPatient($this->pdo, $this->tenantId, $id), $r['newIds']);
            if (!PatientIdentifiers::save($this->pdo, $this->tenantId, $id, PatientIdentifiers::clean(
                array_column($merged, 'type'), [], array_column($merged, 'number')
            ))) {
                throw new \RuntimeException('ID numbers could not be saved.');
            }
        }
    }

    /** @return array{0:array<string,array>,1:array<string,string>,2:array<string,string>} */
    private function loadExisting(): array
    {
        $existing = [];
        $byId = [];
        $byName = [];
        $st = $this->pdo->prepare(
            'SELECT id, mrn, first_name, last_name, dob, gender, phone, email, address, emergency_contact_name, emergency_contact_phone,
                    insurance_provider, insurance_policy_number, clinical_notes
               FROM patients WHERE tenant_id = ?'
        );
        $st->execute([$this->tenantId]);
        while ($p = $st->fetch(PDO::FETCH_ASSOC)) {
            $id = (string) $p['id'];
            $existing[$id] = $p;
            $byId[self::idKey((string) $p['mrn'])] = $id;
            $byName[self::nameKey((string) $p['first_name'], (string) $p['last_name'], (string) $p['dob'])] ??= $id;
        }
        if (PatientIdentifiers::available($this->pdo)) {
            $st = $this->pdo->prepare('SELECT patient_id, id_number FROM patient_identifiers WHERE tenant_id = ?');
            $st->execute([$this->tenantId]);
            while ($r = $st->fetch(PDO::FETCH_ASSOC)) {
                if (isset($existing[(string) $r['patient_id']])) {
                    $byId[self::idKey((string) $r['id_number'])] ??= (string) $r['patient_id'];
                }
            }
        }
        return [$existing, $byId, $byName];
    }

    private static function nameKey(string $first, string $last, string $dob): string
    {
        $n = static fn(string $s) => mb_strtolower(trim(preg_replace('/\s+/u', ' ', $s) ?? $s));
        return $n($first) . '|' . $n($last) . '|' . $dob;
    }

    /** "#10001", "10001" and " 10001 " are the same number. */
    private static function idKey(string $id): string
    {
        return ltrim(mb_strtolower(trim($id)), '#');
    }

    private static function tidy(string $v, int $max): string
    {
        $v = trim(preg_replace('/[ \t]+/u', ' ', strip_tags($v)) ?? '');
        return mb_substr($v, 0, $max);
    }
}
