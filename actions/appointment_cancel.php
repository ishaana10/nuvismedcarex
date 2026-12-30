<?php
/**
 * Cancel an appointment (keeps the record; status becomes Cancelled).
 * Removing an appointment altogether is a separate, more restricted action.
 */
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/security.php';

requireAuth();
validateCsrfRequest();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ../appointment.php');
    exit;
}

$id = (string) ($_POST['appointment_id'] ?? '');
if ($id === '') {
    setToast('Error', 'Invalid appointment ID.', 'error');
    header('Location: ../appointment.php');
    exit;
}

try {
    $tenantId = \ClinicFlow\Shared\TenantContext::getTenantId();
    $svc = \ClinicFlow\Shared\Container::getInstance()->get(\ClinicFlow\Services\AppointmentService::class);
    // scope "rest": this appointment and the later ones in its repeat series
    $scope = ($_POST['scope'] ?? 'one') === 'rest' ? 'rest' : 'one';
    $n = $svc->cancelAppointment($id, $scope, $tenantId);
    if ($n > 1) {
        setToast('Appointments Cancelled', "{$n} appointments in the series were cancelled and are kept in the record.");
    } elseif ($n === 1) {
        setToast('Appointment Cancelled', 'The appointment was cancelled and is kept in the record.');
    } else {
        setToast('Nothing to cancel', 'That appointment is already completed or cancelled.', 'error');
    }
} catch (\Throwable $e) {
    error_log('[appointment_cancel] ' . $e->getMessage());
    setToast('Error', 'Could not cancel the appointment.', 'error');
}

header('Location: ../appointment.php');
exit;
