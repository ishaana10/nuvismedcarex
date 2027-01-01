<?php
/**
 * Access control helpers + request guard.
 *
 *   nxCan('billing')              → may the signed-in user view billing?
 *   nxCan('billing', 'edit')      → may they create/change billing records?
 *   nxCan('inventory', 'full')    → may they delete inventory?
 *   requireAccess('users', 'full') → stop the request with a friendly message if not
 *
 * nxGuardRequest() runs on every request (from core/SessionBootstrap.php) and
 * checks action endpoints and print pages against NX_SCRIPT_ACCESS below, so
 * permissions hold even when someone posts to an endpoint directly.
 * Pages rendered through includes/header.php are checked by page id.
 */

use ClinicFlow\Services\AccessControl;

if (!function_exists('nxAccess')) {

    /** Page id ($activePage) → [module, level] */
    define('NX_PAGE_ACCESS', [
        'patients'         => ['patients', 'view'],
        'patient-chart'    => ['charts', 'view'],
        'register-patient' => ['patients', 'edit'],
        'calendar'         => ['appointments', 'view'],
        'clinical-visit'   => ['encounters', 'view'],
        'billing'          => ['billing', 'view'],
        'reports'          => ['billing', 'view'],   // Reports page: closest module is billing
        'inventory'        => ['inventory', 'view'],
        'uploads'          => ['documents', 'view'],
        'settings'         => null,  // everyone may open their own settings
        'admin'            => ['users', 'view'],
        'access'           => ['users', 'view'],
        'receipts'         => ['settings', 'view'],
        'data'             => ['users', 'full'],   // import and export: clinic administrators only
        'developer'        => ['developer', 'view'],
        'contacts'         => ['patients', 'view'],
        'referral-sources' => ['patients', 'view'],
    ]);

    /**
     * Script (relative to the app root) → [module, level], or
     * [module, level, [sub-action => level, ...]] where the sub-action is read
     * from the 'action' request parameter.
     */
    define('NX_SCRIPT_ACCESS', [
        // Patients
        'actions/patient_add.php'         => ['patients', 'edit'],
        'actions/patient_update.php'      => ['patients', 'edit'],
        // Appointments & queue
        'actions/appointment_add.php'     => ['appointments', 'edit'],
        'actions/appointment_edit.php'    => ['appointments', 'edit'],
        'actions/appointment_cancel.php'  => ['appointments', 'edit'],
        'actions/appointment_delete.php'  => ['appointments', 'full'],
        'actions/patient_lookup.php'      => ['patients', 'view'],
        'actions/queue_update.php'        => ['appointments', 'edit'],
        'actions/appointment_arrive.php'  => ['appointments', 'edit'],
        'actions/appointment_call.php'    => ['appointments', 'edit'],
        'actions/doctor_block_save.php'   => ['appointments', 'edit'],
        'actions/appointment_type_save.php' => ['settings', 'edit'],
        // Clinical
        'actions/encounter_save.php'      => ['encounters', 'edit', ['delete_rx' => 'full', 'create_invoice' => 'edit']],
        'actions/medical_certificate_save.php' => ['encounters', 'edit'],
        'actions/lab_order_save.php'      => ['encounters', 'edit'],
        'actions/visit_addendum_save.php' => ['encounters', 'edit'],
        'print_prescription.php'          => ['encounters', 'view'],
        'print_medical_certificate.php'   => ['encounters', 'view'],
        'print_lab_order.php'             => ['encounters', 'view'],
        'actions/send_email.php'          => ['encounters', 'view'],
        'actions/document_pdf.php'        => ['encounters', 'view'],
        // Letters, contacts and referral sources
        'actions/letter_save.php'         => ['encounters', 'edit'],
        'actions/letter_email.php'        => ['encounters', 'edit'],
        'print_letter.php'                => ['encounters', 'view'],
        'actions/contact_save.php'        => ['patients', 'edit'],
        'actions/referral_report_export.php' => ['patients', 'view'],
        'actions/referral_source_save.php' => ['settings', 'edit'],
        'actions/letter_template_save.php' => ['settings', 'edit'],
        // Billing
        'actions/billing_pay.php'         => ['billing', 'edit'],
        'actions/create_invoice.php'      => ['billing', 'edit'],
        'actions/cancel_invoice.php'      => ['developer', 'full'], // invoices are corrected with a refund and a new invoice; cancelling is Developer-only
        'actions/insurance_claim_save.php' => ['billing', 'edit', ['delete_claim' => 'full']],
        'actions/insurance_report_save.php'   => ['billing', 'edit'],
        'actions/insurance_report_export.php' => ['billing', 'view'],
        'actions/zreport_export.php'      => ['billing', 'view'],
        'actions/report_export.php'        => ['billing', 'view'],
        'print_insurance_report.php'      => ['billing', 'view'],
        'actions/send_receipt_email.php'  => ['billing', 'view'],
        'print_invoice.php'               => ['billing', 'view'],
        'print_receipt.php'               => ['billing', 'view'],
        'print_zreport.php'               => ['billing', 'view'],
        // Inventory
        'actions/inventory_add.php'       => ['inventory', 'edit'],
        'actions/inventory_edit.php'      => ['inventory', 'edit'],
        'actions/inventory_restock.php'   => ['inventory', 'edit'],
        'actions/inventory_delete.php'    => ['inventory', 'full'],
        'actions/inventory_report_export.php' => ['inventory', 'view'],
        // Documents
        'actions/upload_file.php'         => ['documents', 'edit'],
        'actions/view_file.php'           => ['documents', 'view'],
        'actions/legacy_records_upload.php' => ['legacy_records', 'edit'],
        'actions/delete_uploaded_file.php' => ['documents', 'full'],
        // Clinic settings
        'actions/admin_save_settings.php' => ['settings', 'edit'],
        'actions/receipt_settings_save.php' => ['settings', 'edit'],
        'actions/appearance_save.php' => ['settings', 'edit'],
        'actions/insurance_providers_save.php' => ['settings', 'edit'],
        'actions/consent_form_save.php'   => ['settings', 'edit'],
        'actions/note_template_save.php'  => ['settings', 'edit'],
        'actions/consent_record_save.php' => ['encounters', 'edit', ['withdraw' => 'full']],
        'print_consent.php'               => ['encounters', 'view'],
        'actions/tax_save_settings.php'   => ['developer', 'full'],
        // Drive credentials moved to Developer → Document storage
        'actions/cloud_storage_settings.php' => ['developer', 'full'],
        'actions/cloud_oauth.php'         => ['developer', 'full'],
        'actions/email_actions.php'       => ['settings', 'view', ['resend_email' => 'edit']],
        'actions/test_email.php'          => ['settings', 'edit'],
        // Staff & access
        'actions/doctor_actions.php'      => ['users', 'edit', ['delete' => 'full']],
        // Your own profile and preferences need no special access
        'actions/admin_save_doctor.php'   => ['users', 'edit'],
        'actions/access_save.php'         => ['users', 'full'],
        // Developer
        'actions/git_actions.php'         => ['developer', 'full'],
        'actions/redis_actions.php'       => ['developer', 'full'],
        'actions/run_migrations.php'      => ['developer', 'full'],
        'actions/integration_actions.php' => ['developer', 'full'],
        'actions/encryption_actions.php'  => ['developer', 'full'],
        'actions/plan_actions.php'        => ['developer', 'full'],
        'actions/payment_review.php'      => ['developer', 'full'],
        'actions/payment_claim.php'       => ['settings', 'edit'],
        // Data import and export: clinic administrators only
        'actions/data_import.php'         => ['users', 'full'],
        'actions/data_import_skipped.php' => ['users', 'full'],
        'actions/data_export.php'         => ['users', 'full'],
    ]);

    define('NX_LEVELS', ['view' => AccessControl::VIEW, 'edit' => AccessControl::EDIT, 'full' => AccessControl::FULL]);

    function nxAccess(): AccessControl
    {
        static $ac = null, $forTenant = null;
        $tenant = \ClinicFlow\Shared\TenantContext::getTenantId();
        if ($ac === null || $forTenant !== $tenant) {
            $ac = new AccessControl(getDB(), $tenant);
            $forTenant = $tenant;
        }
        return $ac;
    }

    function nxCurrentRole(): string
    {
        return AccessControl::normaliseRole((string) ($_SESSION['user_role'] ?? $_SESSION['role'] ?? 'Staff'));
    }

    function nxCan(string $module, string $level = 'view'): bool
    {
        if (empty($_SESSION['authenticated'])) return false;
        try {
            return nxAccess()->can(nxCurrentRole(), $module, NX_LEVELS[$level] ?? AccessControl::VIEW);
        } catch (\Throwable $e) {
            error_log('[access] ' . $e->getMessage());
            return false;
        }
    }

    /**
     * The clinic's clinical staff, for anywhere a patient is assigned to
     * someone: the attending physician on an appointment, the acting clinician
     * in the header. The `doctors` table holds every member of staff, so
     * without this the front desk appears in the list of physicians.
     *
     * If a clinic has nobody clinical configured yet, every member of staff is
     * returned rather than an empty picker that cannot be submitted.
     *
     * @return array<int, array<string, mixed>>
     */
    /**
     * The clinician a document should be issued under, ALWAYS from the active
     * clinic. Prefers the acting doctor chosen in the header, then the signed-in
     * user. Returns null rather than guessing: earlier code used
     * "WHERE id = ? OR role = 'Doctor'" with no clinic filter, which could put
     * another clinic's doctor name, registration number and e-signature on a
     * prescription.
     */
    function nxAttendingDoctor(PDO $pdo, ?string $preferredId = null): ?array
    {
        $tenantId = \ClinicFlow\Shared\TenantContext::getTenantId();
        $candidates = array_values(array_unique(array_filter([
            $preferredId,
            $_SESSION['current_doctor_id'] ?? null,
            $_SESSION['user_id'] ?? null,
        ])));
        foreach ($candidates as $id) {
            $st = $pdo->prepare("SELECT * FROM doctors WHERE id = ? AND tenant_id = ? LIMIT 1");
            $st->execute([(string) $id, $tenantId]);
            if ($row = $st->fetch(PDO::FETCH_ASSOC)) {
                return $row;
            }
        }
        return null;
    }

    /** Find a clinician in the active clinic by (part of) their name. */
    function nxFindDoctorByName(PDO $pdo, string $name): ?array
    {
        $name = trim($name);
        if ($name === '') {
            return null;
        }
        $tenantId = \ClinicFlow\Shared\TenantContext::getTenantId();
        $st = $pdo->prepare("SELECT * FROM doctors WHERE tenant_id = ? AND name = ? LIMIT 1");
        $st->execute([$tenantId, $name]);
        if ($row = $st->fetch(PDO::FETCH_ASSOC)) {
            return $row;
        }
        $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $name) . '%';
        $st = $pdo->prepare("SELECT * FROM doctors WHERE tenant_id = ? AND name LIKE ? ORDER BY name LIMIT 1");
        $st->execute([$tenantId, $like]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    function nxClinicians(PDO $pdo): array
    {
        static $cache = [];
        $tenantId = \ClinicFlow\Shared\TenantContext::getTenantId();
        if (isset($cache[$tenantId])) {
            return $cache[$tenantId];
        }
        try {
            $stmt = $pdo->prepare(
                "SELECT * FROM doctors
                  WHERE tenant_id = ? AND COALESCE(is_active, 1) = 1
               ORDER BY name ASC"
            );
            $stmt->execute([$tenantId]);
            $staff = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (\Throwable $e) {
            error_log('[access] clinicians: ' . $e->getMessage());
            return $cache[$tenantId] = [];
        }
        $clinical = nxAccess()->clinicalStaff($staff);
        return $cache[$tenantId] = ($clinical !== [] ? $clinical : $staff);
    }

    /**
     * May the signed-in user do clinical work — call a patient into a room,
     * start a visit, chart an encounter? Front-desk roles may not.
     */
    function nxIsClinician(): bool
    {
        if (empty($_SESSION['authenticated'])) return false;
        try {
            return nxAccess()->isClinical(nxCurrentRole());
        } catch (\Throwable $e) {
            error_log('[access] clinician: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Stop the request unless the user may do clinical work. Worded for the
     * thing being attempted, e.g. nxRequireClinician('start a visit').
     */
    function nxRequireClinician(string $what = 'do this'): void
    {
        if (nxIsClinician()) return;

        $role = nxCurrentRole();
        $message = "Only clinical staff can {$what}. Your role ({$role}) covers the front desk, not the consulting room.";

        $wantsJson = (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest')
            || str_contains((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json');
        if ($wantsJson) {
            http_response_code(403);
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'error' => $message, 'message' => $message]);
            exit;
        }

        setToast('Not your role', $message, 'error');
        $ref = (string) ($_SERVER['HTTP_REFERER'] ?? '');
        $self = (string) ($_SERVER['REQUEST_URI'] ?? '');
        $back = nxAppBasePath() . 'index.php';
        if ($ref !== '' && parse_url($ref, PHP_URL_HOST) === parse_url('//' . ($_SERVER['HTTP_HOST'] ?? ''), PHP_URL_HOST)
            && parse_url($ref, PHP_URL_PATH) !== parse_url($self, PHP_URL_PATH)) {
            $back = $ref;
        }
        header('Location: ' . $back);
        exit;
    }

    /** May the signed-in user open patient charts (history, visits, results, notes)? */
    function nxCanViewCharts(): bool
    {
        return nxCan('charts', 'view');
    }

    /** Opening tag for a link to a patient's chart; plain text for staff who may not open charts. */
    function nxChartLink(string $patientId, string $class = ''): string
    {
        $c = htmlspecialchars($class, ENT_QUOTES);
        if (nxCanViewCharts()) {
            return '<a href="patient_detail.php?id=' . urlencode($patientId) . '" class="' . $c . '">';
        }
        return '<span class="' . $c . '">';
    }

    function nxChartLinkEnd(): string
    {
        return nxCanViewCharts() ? '</a>' : '</span>';
    }

    /** Where to send someone after saving a patient: their chart if they may open it, else the list. */
    function nxPatientLanding(string $patientId, string $prefix = ''): string
    {
        return nxCanViewCharts() ? $prefix . 'patient_detail.php?id=' . urlencode($patientId) : $prefix . 'patients.php';
    }

    /** Stop the request with a clear message when the user lacks access. */
    function requireAccess(string $module, string $level = 'view'): void
    {
        if (nxCan($module, $level)) return;

        $label = AccessControl::MODULES[$module]['label'] ?? $module;
        $verb = ['view' => 'open', 'edit' => 'make changes in', 'full' => 'delete records in'][$level] ?? 'use';
        $role = nxCurrentRole();
        $message = "Your role ({$role}) can't {$verb} {$label}. Ask a clinic administrator if you need this.";
        try {
            if (nxCurrentRole() !== 'Developer' && nxAccess()->planLeavesOut($module)) {
                $message = "{$label} is not part of your clinic's plan. It is included in higher plans, so ask us about upgrading.";
            }
        } catch (\Throwable $e) {
            // keep the role message
        }

        $wantsJson = (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest')
            || str_contains((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json');
        if ($wantsJson) {
            http_response_code(403);
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'error' => $message, 'message' => $message]);
            exit;
        }

        setToast('No access', $message, 'error');
        $root = nxAppBasePath();
        $back = $root . 'index.php';
        $ref = (string) ($_SERVER['HTTP_REFERER'] ?? '');
        $self = (string) ($_SERVER['REQUEST_URI'] ?? '');
        if ($ref !== '' && parse_url($ref, PHP_URL_HOST) === parse_url('//' . ($_SERVER['HTTP_HOST'] ?? ''), PHP_URL_HOST)
            && parse_url($ref, PHP_URL_PATH) !== parse_url($self, PHP_URL_PATH)) {
            $back = $ref;
        }
        header('Location: ' . $back);
        exit;
    }

    /** URL path of the app root (works when installed in a sub-folder). */
    function nxAppBasePath(): string
    {
        $script = (string) ($_SERVER['SCRIPT_NAME'] ?? '/');
        $rel = nxScriptRelativePath();
        if ($rel !== null && str_ends_with($script, $rel)) {
            return substr($script, 0, -strlen($rel));
        }
        return rtrim(dirname($script), '/') . '/';
    }

    function nxScriptRelativePath(): ?string
    {
        $file = realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? ''));
        $root = realpath(dirname(__DIR__));
        if (!$file || !$root || !str_starts_with($file, $root . DIRECTORY_SEPARATOR)) return null;
        return str_replace(DIRECTORY_SEPARATOR, '/', substr($file, strlen($root) + 1));
    }

    /**
     * Re-read the signed-in user's role and status once per request, so role
     * changes apply on the next page load and deactivated accounts are signed
     * out straight away instead of keeping access until they log out.
     */
    function nxRefreshSessionUser(): void
    {
        if (PHP_SAPI === 'cli' || empty($_SESSION['authenticated']) || empty($_SESSION['user_id'])) return;
        try {
            $st = getDB()->prepare("SELECT role, is_active FROM doctors WHERE id = ? LIMIT 1");
            $st->execute([$_SESSION['user_id']]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
        } catch (\Throwable $e) {
            error_log('[access] refresh user: ' . $e->getMessage());
            return; // never lock everyone out because of a transient DB error
        }
        if (!$row || (int) ($row['is_active'] ?? 1) !== 1) {
            $_SESSION = [];
            session_regenerate_id(true);
            setToast('Signed out', 'Your account has been deactivated. Contact a clinic administrator.', 'error');
            $wantsJson = (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest')
                || str_contains((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json');
            if ($wantsJson) {
                http_response_code(401);
                header('Content-Type: application/json');
                echo json_encode(['error' => 'Account deactivated']);
                exit;
            }
            if (!str_contains((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'text/event-stream')) {
                header('Location: ' . nxAppBasePath() . 'login.php');
            }
            exit;
        }
        $_SESSION['user_role'] = (string) $row['role'];
    }

    /** Check the current script against NX_SCRIPT_ACCESS (signed-in users only). */
    function nxGuardRequest(): void
    {
        if (PHP_SAPI === 'cli' || empty($_SESSION['authenticated'])) return;
        $rel = nxScriptRelativePath();
        if ($rel === null || !isset(NX_SCRIPT_ACCESS[$rel])) return;

        $rule = NX_SCRIPT_ACCESS[$rel];
        [$module, $level] = $rule;
        $sub = (string) ($_POST['action'] ?? $_GET['action'] ?? '');
        if ($sub !== '' && isset($rule[2][$sub])) {
            $level = $rule[2][$sub];
        }
        requireAccess($module, $level);
    }
    /**
     * An unpaid clinic is limited (see SubscriptionAccessService): "past_due" can look but not change
     * anything, "suspended" can only reach Subscription and sign out. Developers are never limited.
     */
    function nxEnforceSubscription(): void
    {
        if (PHP_SAPI === 'cli' || empty($_SESSION['authenticated']) || nxCurrentRole() === 'Developer') return;
        $tenant = \ClinicFlow\Shared\TenantContext::getTenantId();
        $c = $_SESSION['sub_state'] ?? null;
        if (!is_array($c) || ($c['t'] ?? '') !== $tenant || (time() - (int) ($c['at'] ?? 0)) > 20) {
            $state = 'active';
            try {
                $st = getDB()->prepare("SELECT COALESCE(subscription_status, 'active') FROM tenants WHERE id = ? LIMIT 1");
                $st->execute([$tenant]);
                $state = (string) ($st->fetchColumn() ?: 'active');
            } catch (\Throwable $e) {
                return; // never lock a clinic out because of a transient database error
            }
            $c = $_SESSION['sub_state'] = ['t' => $tenant, 's' => $state, 'at' => time()];
        }
        if (!in_array($c['s'], ['past_due', 'suspended'], true)) return;

        $rel = nxScriptRelativePath();
        if (in_array($rel, ['actions/logout.php', 'actions/change_password.php', 'actions/payment_claim.php', 'subscription_suspended.php', 'api/auth.php'], true)) return;
        $wantsJson = (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest')
            || str_contains((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json');
        $root = nxAppBasePath();

        if ($c['s'] === 'suspended') {
            if ($rel === 'admin.php' && ($_GET['tab'] ?? '') === 'subscription') return;
            if ($wantsJson) {
                http_response_code(402);
                header('Content-Type: application/json');
                echo json_encode(['success' => false, 'error' => 'This clinic is suspended until its invoice is paid.']);
                exit;
            }
            header('Location: ' . $root . 'subscription_suspended.php');
            exit;
        }

        // past_due: read-only
        $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        if (in_array($method, ['GET', 'HEAD', 'OPTIONS'], true)) {
            if (empty($_SESSION['sub_warned']) && !$wantsJson && $method === 'GET') {
                $_SESSION['sub_warned'] = true;
                setToast('Payment overdue', 'Your subscription invoice is overdue, so this clinic is read-only until it is paid. Open Administration > Subscription to pay.', 'error');
            }
            return;
        }
        if ($wantsJson) {
            http_response_code(402);
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'error' => 'Your subscription invoice is overdue, so this clinic is read-only until it is paid.']);
            exit;
        }
        setToast('Read-only until paid', 'Your subscription invoice is overdue, so changes are paused. Open Administration > Subscription to pay.', 'error');
        $ref = (string) ($_SERVER['HTTP_REFERER'] ?? '');
        header('Location: ' . ($ref !== '' && parse_url($ref, PHP_URL_HOST) === parse_url('//' . ($_SERVER['HTTP_HOST'] ?? ''), PHP_URL_HOST) ? $ref : $root . 'index.php'));
        exit;
    }
}

