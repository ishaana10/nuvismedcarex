<?php
/**
 * "Arrived": put today's booked patient on the waiting list.
 * Booked for a later day? They join the list when they turn up, not before.
 */
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/security.php';

requireAuth();
validateCsrfRequest();

use ClinicFlow\Shared\Container;
use ClinicFlow\Shared\TenantContext;
use ClinicFlow\Services\AppointmentService;

$back = '../index.php';
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    header('Location: ' . $back);
    exit;
}

$id = trim((string) ($_POST['appointment_id'] ?? ''));
$svc = Container::getInstance()->get(AppointmentService::class);
$appt = $id !== '' ? $svc->getAppointmentById($id, TenantContext::getTenantId()) : null;

if (!$appt) {
    setToast('Appointment not found', 'It may have been cancelled. Reload the page.', 'error');
} elseif (($appt['appointment_date'] ?? '') !== date('Y-m-d')) {
    setToast('Not today', 'This appointment is on another day, so the patient cannot arrive yet.', 'error');
} elseif (in_array($appt['status'] ?? '', ['Cancelled', 'Completed'], true)) {
    setToast('Already closed', 'This appointment is ' . strtolower((string) $appt['status']) . '.', 'error');
} else {
    $added = $svc->addToQueue(
        TenantContext::getTenantId(), (string) $appt['patient_id'], (string) $appt['patient_name'],
        (string) ($appt['patient_mrn'] ?? ''), (string) ($appt['time'] ?? ''), (string) ($appt['doctor_name'] ?? '')
    );
    setToast($added ? 'Arrived' : 'Already waiting', $appt['patient_name'] . ($added ? ' is on the waiting list.' : ' is already on the waiting list.'), $added ? 'success' : 'info');
}

header('Location: ' . $back);
exit;
