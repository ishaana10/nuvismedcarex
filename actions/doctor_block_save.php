<?php
/**
 * Calendar > Unavailable times: add or remove a block (lunch, leave) for a clinician.
 * action = add | delete. Booking, editing and repeat bookings refuse times inside a block.
 */
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/security.php';

requireAuth();
validateCsrfRequest();

use ClinicFlow\Services\AuditService;
use ClinicFlow\Services\AppointmentService;
use ClinicFlow\Services\DoctorBlockService;
use ClinicFlow\Shared\TenantContext;

$back = '../appointment.php?view=day';
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    header('Location: ' . $back);
    exit;
}
$date = (string) ($_POST['return_date'] ?? '');
if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
    $back .= '&date=' . $date;
}

try {
    $pdo = getDB();
    $tenantId = TenantContext::getTenantId();
    $svc = new DoctorBlockService($pdo);
    $audit = new AuditService($pdo);
    if (($_POST['action'] ?? 'add') === 'delete') {
        $id = (string) ($_POST['block_id'] ?? '');
        if ($id !== '' && $svc->remove($tenantId, $id)) {
            $audit->log('DELETE_DOCTOR_BLOCK', "Unavailable block $id removed", null, null, null, $tenantId);
            setToast('Removed', 'That time can be booked again.');
        } else {
            setToast('Not found', 'That block was already removed.', 'error');
        }
    } else {
        $doctor = (string) ($_POST['doctor_id'] ?? '');
        $from = (string) ($_POST['date_from'] ?? '');
        $to = trim((string) ($_POST['date_to'] ?? '')) ?: $from;
        $start = (string) ($_POST['start_time'] ?? '');
        $end = (string) ($_POST['end_time'] ?? '');
        $id = $svc->add($tenantId, $doctor, $from, $to, $start, $end, (string) ($_POST['reason'] ?? ''));
        $audit->log('CREATE_DOCTOR_BLOCK', "Unavailable block $id added for $doctor, $from to $to", null, null, null, $tenantId);
        $startMin = trim($start . $end) === '' ? 0 : AppointmentService::minutesOf((string) AppointmentService::normalizeTime($start));
        $endMin = trim($start . $end) === '' ? 1440 : AppointmentService::minutesOf((string) AppointmentService::normalizeTime($end));
        $already = $svc->bookingsInside($tenantId, $doctor, $from, $to, $startMin, $endMin);
        setToast('Time blocked', $already > 0
            ? "Saved. {$already} appointment" . ($already === 1 ? ' is' : 's are') . ' already booked in that time and were not moved. Move or cancel them.'
            : 'Saved. That time cannot be booked.', $already > 0 ? 'info' : 'success');
    }
} catch (\InvalidArgumentException $e) {
    setToast('Not saved', $e->getMessage(), 'error');
} catch (\Throwable $e) {
    error_log('[doctor_block_save] ' . $e->getMessage());
    setToast('Error', 'Could not save that change.', 'error');
}

header('Location: ' . $back);
exit;
