<?php
// Printable payment receipt (thermal / small-paper style) for one ZCC payment.
require_once 'config.php';
requireLogin();
requirePrivilege('zcc');
require_once 'includes/zcc_helpers.php';

$id = sanitizeInt($_GET['id'] ?? 0);
$stmt = $conn->prepare("SELECT p.*, j.invoice_number, j.client_name, j.client_phone, j.location, j.job_date, j.total, j.amount_paid, j.id AS job_id, u.name AS received_by_name
    FROM zcc_payments p JOIN zcc_jobs j ON j.id = p.job_id LEFT JOIN users u ON u.id = p.received_by WHERE p.id = ?");
$stmt->bind_param('i', $id);
$stmt->execute();
$p = $stmt->get_result()->fetch_assoc();
if (!$p) { http_response_code(404); die('Receipt not found.'); }

// Balance as it stood right after this payment (later payments excluded).
$stmt = $conn->prepare("SELECT COALESCE(SUM(amount),0) AS paid FROM zcc_payments WHERE job_id = ? AND (created_at < ? OR (created_at = ? AND id <= ?))");
$stmt->bind_param('issi', $p['job_id'], $p['created_at'], $p['created_at'], $id);
$stmt->execute();
$paid_to_date = (float)$stmt->get_result()->fetch_assoc()['paid'];
$balance_after = max(0, (float)$p['total'] - $paid_to_date);

$stmt = $conn->prepare("SELECT description, total FROM zcc_job_items WHERE job_id = ? ORDER BY id");
$stmt->bind_param('i', $p['job_id']);
$stmt->execute();
$items = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8"/>
<meta name="viewport" content="width=device-width, initial-scale=1.0"/>
<title>Receipt <?=htmlspecialchars($p['receipt_number'])?> — <?=ZCC_COMPANY_SHORT?></title>
<style>
  :root{color-scheme:light}
  *{box-sizing:border-box}
  body{margin:0;padding:24px;background:#f3f4f6;color:#111827;font-family:Arial,Helvetica,sans-serif}
  .toolbar{max-width:340px;margin:0 auto 12px;display:flex;gap:8px;justify-content:space-between}
  .toolbar a,.toolbar button{background:#7C3AED;color:#fff;border:none;border-radius:8px;padding:8px 14px;font-size:12px;cursor:pointer;text-decoration:none}
  .toolbar .ghost{background:#fff;color:#111;border:1px solid #e5e7eb}
  .receipt-box{background:#fff;color:#111;padding:22px;max-width:340px;margin:0 auto;font-size:12px;border-radius:12px;border:1px solid #e5e7eb;box-shadow:0 10px 30px rgba(0,0,0,0.08)}
  .receipt-header{text-align:center;margin-bottom:12px;padding-bottom:12px;border-bottom:1px dashed #d1d5db}
  .receipt-company{font-size:15px;font-weight:700;margin-bottom:3px}
  .receipt-sub{font-size:10px;color:#6b7280}
  .receipt-title{display:inline-block;margin-top:8px;font-size:11px;font-weight:700;letter-spacing:.2em;border:1px solid #111;padding:3px 10px;border-radius:4px}
  .receipt-divider{border:none;border-top:1px dashed #d1d5db;margin:8px 0}
  .receipt-row{display:flex;justify-content:space-between;gap:12px;margin-bottom:4px}
  .receipt-row span:last-child{text-align:right}
  .receipt-total{font-weight:700;font-size:15px;border-top:2px solid #111;padding-top:8px;margin-top:8px}
  .receipt-footer{text-align:center;margin-top:14px;font-size:10px;color:#6b7280}
  .paid-in-full{text-align:center;margin-top:10px;font-weight:700;color:#047857;letter-spacing:.1em}
  @media print{body{background:#fff;padding:0}.toolbar{display:none}.receipt-box{border:none;box-shadow:none;margin:0}@page{margin:6mm}}
</style>
</head>
<body>
<div class="toolbar">
  <a class="ghost" href="zcc_job.php?id=<?=(int)$p['job_id']?>">&larr; Back</a>
  <button onclick="window.print()">🖨 Print</button>
</div>
<div class="receipt-box">
  <div class="receipt-header">
    <div class="receipt-company"><?=strtoupper(ZCC_COMPANY_NAME)?></div>
    <div class="receipt-sub">(<?=ZCC_COMPANY_SHORT?>) · <?=ZCC_COMPANY_PHONE?></div>
    <div class="receipt-title">PAYMENT RECEIPT</div>
  </div>
  <div class="receipt-row"><span>Receipt:</span><span><?=htmlspecialchars($p['receipt_number'])?></span></div>
  <div class="receipt-row"><span>Date:</span><span><?=date('d M Y H:i', strtotime($p['created_at']))?></span></div>
  <div class="receipt-row"><span>Invoice:</span><span><?=htmlspecialchars($p['invoice_number'])?></span></div>
  <div class="receipt-row"><span>Client:</span><span><?=htmlspecialchars($p['client_name'])?></span></div>
  <div class="receipt-row"><span>Service date:</span><span><?=date('d M Y', strtotime($p['job_date']))?></span></div>
  <hr class="receipt-divider"/>
  <?php foreach ($items as $it): ?>
    <div class="receipt-row"><span><?=htmlspecialchars($it['description'])?></span><span><?=number_format($it['total'])?></span></div>
  <?php endforeach; ?>
  <hr class="receipt-divider"/>
  <div class="receipt-row"><span>Invoice total:</span><span>TZS <?=number_format($p['total'])?></span></div>
  <div class="receipt-row"><span>Paid by:</span><span><?=strtoupper($p['payment_method'])?><?=$p['reference'] ? ' · ' . htmlspecialchars($p['reference']) : ''?></span></div>
  <div class="receipt-row receipt-total"><span>AMOUNT PAID:</span><span>TZS <?=number_format($p['amount'])?></span></div>
  <div class="receipt-row" style="margin-top:6px"><span>Balance remaining:</span><span>TZS <?=number_format($balance_after)?></span></div>
  <?php if ($balance_after <= 0): ?><div class="paid-in-full">✓ PAID IN FULL</div><?php endif; ?>
  <div class="receipt-footer">
    <?php if ($p['received_by_name']): ?><div>Received by: <?=htmlspecialchars($p['received_by_name'])?></div><?php endif; ?>
    <div style="margin-top:6px">Thank you for choosing <?=ZCC_COMPANY_SHORT?>!</div>
  </div>
</div>
<script>window.addEventListener('load', function(){ setTimeout(function(){ window.print(); }, 300); });</script>
</body>
</html>
