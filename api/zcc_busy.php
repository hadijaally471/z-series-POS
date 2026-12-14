<?php
// Which ZCC cleaners already have jobs on a given date — used by the job
// form to warn about double-booking before the job is saved.
require_once __DIR__ . '/../config.php';
requireLogin();
header('Content-Type: application/json');
requirePrivilege('zcc');

$date = $_GET['date'] ?? '';
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
    echo json_encode(['success' => false, 'message' => 'Invalid date']);
    exit();
}
$exclude = sanitizeInt($_GET['exclude'] ?? 0);

$stmt = $conn->prepare("SELECT jc.employee_id, j.id, j.invoice_number, j.client_name, j.location, j.start_time, j.end_time, j.status
    FROM zcc_job_cleaners jc JOIN zcc_jobs j ON j.id = jc.job_id
    WHERE j.job_date = ? AND j.status <> 'cancelled' AND j.id <> ?
    ORDER BY j.start_time IS NULL, j.start_time");
$stmt->bind_param('si', $date, $exclude);
$stmt->execute();
$res = $stmt->get_result();

$busy = [];
while ($r = $res->fetch_assoc()) {
    $busy[$r['employee_id']][] = [
        'id' => (int)$r['id'],
        'invoice' => $r['invoice_number'],
        'client' => $r['client_name'],
        'location' => $r['location'],
        'start' => $r['start_time'] ? substr($r['start_time'], 0, 5) : '',
        'end' => $r['end_time'] ? substr($r['end_time'], 0, 5) : '',
    ];
}
echo json_encode(['success' => true, 'busy' => (object)$busy]);
