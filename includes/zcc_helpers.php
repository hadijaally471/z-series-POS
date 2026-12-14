<?php
// Shared helpers for the Z Series Cleaning Company (ZCC) module (zcc_*.php).

const ZCC_COMPANY_NAME  = 'Z Series Cleaning Company';
const ZCC_COMPANY_SHORT = 'ZCC';
const ZCC_COMPANY_PHONE = '+255 755 059 387';

const ZCC_PRICE_UNITS = [
    'job'   => 'per job',
    'sqm'   => 'per m²',
    'hour'  => 'per hour',
    'visit' => 'per visit',
    'room'  => 'per room',
    'item'  => 'per item',
];

const ZCC_JOB_STATUSES = [
    'scheduled'   => ['Scheduled',   'info'],
    'in_progress' => ['In Progress', 'warning'],
    'completed'   => ['Completed',   'success'],
    'cancelled'   => ['Cancelled',   'danger'],
];

// One colour per cleaner, so they're easy to tell apart on the calendar.
const ZCC_CLEANER_COLORS = ['#7C3AED', '#10B981', '#F59E0B', '#3B82F6', '#EF4444', '#EC4899', '#14B8A6', '#F97316', '#8B5CF6', '#84CC16'];

function zccCleanerColor($employeeId) {
    return ZCC_CLEANER_COLORS[((int)$employeeId) % count(ZCC_CLEANER_COLORS)];
}

function zccPriceUnitLabel($unit) {
    return ZCC_PRICE_UNITS[$unit] ?? $unit;
}

function zccStatusBadge($status) {
    [$label, $kind] = ZCC_JOB_STATUSES[$status] ?? [ucfirst((string)$status), 'purple'];
    return '<span class="badge badge-' . $kind . '">' . htmlspecialchars($label) . '</span>';
}

// 'paid' | 'partial' | 'unpaid' — derived from a job row's total/amount_paid.
function zccPayState($job) {
    $total = (float)$job['total'];
    $paid  = (float)$job['amount_paid'];
    if ($total > 0 && $paid >= $total) return 'paid';
    if ($paid > 0) return 'partial';
    return 'unpaid';
}

function zccPayBadge($job) {
    $state = zccPayState($job);
    $map = ['paid' => ['Paid', 'success'], 'partial' => ['Partly Paid', 'warning'], 'unpaid' => ['Unpaid', 'danger']];
    if ($state === 'unpaid' && (float)$job['total'] <= 0) return '<span class="badge badge-purple">No charge</span>';
    return '<span class="badge badge-' . $map[$state][1] . '">' . $map[$state][0] . '</span>';
}

function zccMsg($type, $text) {
    $styles = [
        'success' => 'color:var(--success);background:rgba(16,185,129,0.1)',
        'error'   => 'color:var(--danger);background:rgba(239,68,68,0.1)',
        'warning' => 'color:var(--warning);background:rgba(245,158,11,0.1)',
    ];
    return '<div style="' . ($styles[$type] ?? $styles['success']) . ';padding:10px 14px;border-radius:8px;margin-bottom:14px">' . $text . '</div>';
}

function zccTime($t) {
    return $t ? date('H:i', strtotime($t)) : '';
}

function zccTimeRange($start, $end) {
    if (!$start) return 'Any time';
    return zccTime($start) . ($end ? '–' . zccTime($end) : '');
}

function zccBackLink() {
    return '<div class="no-print" style="margin-bottom:16px"><a href="zcc.php" class="btn btn-outline btn-sm">&larr; ZCC</a></div>';
}

// Read and clear a one-time flash message stored under $key.
function zccTakeFlash($key) {
    $msg = $_SESSION[$key] ?? '';
    unset($_SESSION[$key]);
    return $msg;
}

// Recompute a job's amount_paid from its payments (source of truth).
function zccSyncAmountPaid($conn, $jobId) {
    $stmt = $conn->prepare("UPDATE zcc_jobs SET amount_paid = (SELECT COALESCE(SUM(amount),0) FROM zcc_payments WHERE job_id = ?) WHERE id = ?");
    $stmt->bind_param('ii', $jobId, $jobId);
    $stmt->execute();
}
