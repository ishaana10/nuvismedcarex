<?php
/**
 * Old prescription links. Until now a verification link made while building a PDF or an email pointed at
 * /actions/verify_prescription.php, which did not exist. Those links (and QR codes) are already out
 * with patients, so send them to the real public page. No session is needed.
 */
$token = trim((string) ($_GET['token'] ?? ''));
$token = preg_match('/^[A-Za-z0-9_-]{1,64}$/', $token) ? $token : '';
header('Location: ../verify_prescription.php' . ($token !== '' ? '?token=' . rawurlencode($token) : ''), true, 302);
exit;
