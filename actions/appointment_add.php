<?php
/**
 * Book Appointment Form POST Handler (Refactored Thin Orchestration Layer)
 */
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/security.php';

requireAuth();
validateCsrfRequest();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header("Location: ../appointment.php");
    exit;
}

use ClinicFlow\Shared\Container;
use ClinicFlow\Services\AppointmentService;

try {
    $appointmentService = Container::getInstance()->get(AppointmentService::class);

    // Optional repeat: weekly / fortnightly / monthly for a number of visits, sharing one series id.
    $repeat = in_array($_POST['repeat'] ?? 'none', ['weekly', 'fortnightly', 'monthly'], true) ? $_POST['repeat'] : 'none';
    $count = $repeat === 'none' ? 1 : max(2, min(26, (int) ($_POST['repeat_count'] ?? 4)));
    $outcome = $appointmentService->scheduleSeries($_POST, $repeat, $count);
    $created = $outcome['created'];
    $result = $created[0];

    // Tag the new appointments with the active clinic location (best-effort; a
    // missing column or no configured location must never block a booking).
    try {
        $tid = \ClinicFlow\Shared\TenantContext::getTenantId();
        $locSvc = Container::getInstance()->get(\ClinicFlow\Services\LocationService::class);
        $locId = $_POST['location_id'] ?? $locSvc->getCurrentLocationId($tid);
        if (!empty($locId)) {
            $upd = getDB()->prepare("UPDATE appointments SET location_id = ? WHERE id = ? AND tenant_id = ?");
            foreach ($created as $c) {
                $upd->execute([$locId, $c['id'], $tid]);
            }
        }
    } catch (\Throwable $ignore) {
        // location tagging is optional
    }

    if (count($created) === 1 && !$outcome['skipped']) {
        setToast("Appointment Scheduled", "Appointment for {$result['patient_name']} on {$result['appointment_date']} at {$result['time']} booked.");
    } else {
        $msg = 'Booked ' . count($created) . ' of ' . (count($created) + count($outcome['skipped'])) . " for {$result['patient_name']} at {$result['time']}.";
        if ($outcome['skipped']) {
            $msg .= ' Not booked: ' . implode('; ', array_map(
                static fn(array $k): string => date('D j M', strtotime($k['date'])) . ' (' . rtrim($k['reason'], '. ') . ')',
                $outcome['skipped']
            )) . '.';
        }
        setToast($outcome['skipped'] ? 'Some repeats were skipped' : 'Repeat appointments booked', $msg, $outcome['skipped'] ? 'info' : 'success');
    }
    header("Location: ../appointment.php");
    exit;
} catch (\InvalidArgumentException $e) {
    setToast('Error', $e->getMessage(), 'error');
    header("Location: ../appointment.php?action=book");
    exit;
} catch (\Throwable $e) {
    setToast('Error', 'Failed to schedule appointment: ' . $e->getMessage(), 'error');
    header("Location: ../appointment.php?action=book");
    exit;
}
