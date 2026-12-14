<?php
// Printable A4 invoice for a ZCC job. Opens the print dialog automatically;
// "Save as PDF" in that dialog gives a PDF to send to the client.
require_once 'config.php';
requireLogin();
requirePrivilege('zcc');
require_once 'includes/zcc_helpers.php';

$id = sanitizeInt($_GET['id'] ?? 0);
$stmt = $conn->prepare("SELECT j.*, c.location AS client_location FROM zcc_jobs j LEFT JOIN zcc_customers c ON c.id = j.customer_id WHERE j.id = ?");
$stmt->bind_param('i', $id);
$stmt->execute();
$job = $stmt->get_result()->fetch_assoc();
if (!$job) { http_response_code(404); die('Invoice not found.'); }

$stmt = $conn->prepare("SELECT * FROM zcc_job_items WHERE job_id = ? ORDER BY id");
$stmt->bind_param('i', $id);
$stmt->execute();
$items = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);

$stmt = $conn->prepare("SELECT receipt_number, amount, payment_method, created_at FROM zcc_payments WHERE job_id = ? ORDER BY created_at, id");
$stmt->bind_param('i', $id);
$stmt->execute();
$payments = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);

$balance = max(0, (float)$job['total'] - (float)$job['amount_paid']);
$state = $job['status'] === 'cancelled' ? 'cancelled' : zccPayState($job);
$stamp = ['paid' => 'PAID', 'partial' => 'PART PAID', 'unpaid' => 'UNPAID', 'cancelled' => 'CANCELLED'][$state];
$logo = appPath('uploads/z series logo.png');
$qty = function ($q) { return rtrim(rtrim(number_format($q, 2), '0'), '.'); };
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8"/>
<meta name="viewport" content="width=device-width, initial-scale=1.0"/>
<title>Invoice <?=htmlspecialchars($job['invoice_number'])?> — <?=ZCC_COMPANY_SHORT?></title>
<style>
  :root{color-scheme:light;--ink:#111827;--muted:#6b7280;--line:#e5e7eb;--brand:#5B21B6;--brand2:#7C3AED}
  *{box-sizing:border-box}
  body{margin:0;background:#eef0f4;color:var(--ink);font-family:Arial,Helvetica,sans-serif;font-size:13px}
  .toolbar{max-width:820px;margin:18px auto 0;display:flex;gap:8px;justify-content:flex-end}
  .toolbar button,.toolbar a{background:var(--brand2);color:#fff;border:none;border-radius:8px;padding:9px 16px;font-size:13px;cursor:pointer;text-decoration:none}
  .toolbar .ghost{background:#fff;color:var(--ink);border:1px solid var(--line)}
  .page{max-width:820px;margin:14px auto 30px;background:#fff;padding:44px 48px;border-radius:10px;box-shadow:0 10px 30px rgba(0,0,0,0.08);position:relative;overflow:hidden}
  .top{display:flex;justify-content:space-between;align-items:flex-start;gap:20px;border-bottom:3px solid var(--brand);padding-bottom:18px}
  .brand{display:flex;gap:14px;align-items:center}
  .brand img{width:58px;height:58px;object-fit:cover;border-radius:12px}
  .brand-name{font-size:20px;font-weight:800;color:var(--brand)}
  .brand-sub{color:var(--muted);font-size:12px;margin-top:3px}
  .doc{text-align:right}
  .doc-title{font-size:28px;font-weight:800;letter-spacing:.12em;color:var(--ink)}
  .doc-no{font-size:13px;color:var(--muted);margin-top:4px}
  .grid{display:flex;justify-content:space-between;gap:24px;margin:24px 0}
  .box h4{margin:0 0 6px;font-size:10px;letter-spacing:.14em;text-transform:uppercase;color:var(--muted)}
  .box div{line-height:1.6}
  .box strong{font-size:15px}
  .meta td{padding:2px 0 2px 16px;text-align:right}
  .meta td:first-child{color:var(--muted);padding-left:0;text-align:left}
  table.items{width:100%;border-collapse:collapse;margin-top:6px}
  table.items th{background:#f5f3ff;color:var(--brand);text-align:left;font-size:11px;text-transform:uppercase;letter-spacing:.08em;padding:10px 12px}
  table.items td{padding:11px 12px;border-bottom:1px solid var(--line)}
  table.items .r{text-align:right}
  .totals{margin-left:auto;width:300px;margin-top:14px}
  .totals div{display:flex;justify-content:space-between;padding:6px 12px}
  .totals .grand{background:var(--brand);color:#fff;border-radius:8px;font-size:16px;font-weight:800;margin:6px 0}
  .totals .due{font-weight:800;font-size:15px;color:<?=$balance > 0 ? '#b91c1c' : '#047857'?>}
  .stamp{position:absolute;top:150px;right:-6px;transform:rotate(12deg);border:4px solid;border-radius:10px;padding:6px 18px;font-size:26px;font-weight:900;letter-spacing:.15em;opacity:.18}
  .stamp.paid{color:#047857}.stamp.partial{color:#b45309}.stamp.unpaid{color:#b91c1c}.stamp.cancelled{color:#6b7280}
  .section{margin-top:26px}
  .section h4{margin:0 0 8px;font-size:10px;letter-spacing:.14em;text-transform:uppercase;color:var(--muted)}
  .pay-table{width:100%;border-collapse:collapse;font-size:12px}
  .pay-table td{padding:6px 0;border-bottom:1px dashed var(--line)}
  .notes{background:#f9fafb;border:1px solid var(--line);border-radius:8px;padding:12px 14px;line-height:1.6}
  .foot{margin-top:34px;padding-top:14px;border-top:1px solid var(--line);display:flex;justify-content:space-between;color:var(--muted);font-size:11px}
  .sign{margin-top:40px;display:flex;justify-content:space-between;gap:40px}
  .sign div{flex:1;border-top:1px solid var(--ink);padding-top:6px;font-size:11px;color:var(--muted)}
  @media print{body{background:#fff}.toolbar{display:none}.page{box-shadow:none;margin:0;max-width:none;border-radius:0;padding:10mm 4mm}@page{size:A4;margin:12mm}}
</style>
</head>
<body>
<div class="toolbar">
  <a class="ghost" href="zcc_job.php?id=<?=$id?>">&larr; Back to job</a>
  <button onclick="window.print()">🖨 Print / Save as PDF</button>
</div>
<div class="page">
  <div class="stamp <?=$state?>"><?=$stamp?></div>
  <div class="top">
    <div class="brand">
      <img src="<?=htmlspecialchars($logo)?>" alt="" onerror="this.style.display='none'"/>
      <div>
        <div class="brand-name"><?=ZCC_COMPANY_NAME?> (<?=ZCC_COMPANY_SHORT?>)</div>
        <div class="brand-sub">Professional cleaning services · <?=ZCC_COMPANY_PHONE?></div>
      </div>
    </div>
    <div class="doc">
      <div class="doc-title">INVOICE</div>
      <div class="doc-no"><?=htmlspecialchars($job['invoice_number'])?></div>
    </div>
  </div>

  <div class="grid">
    <div class="box">
      <h4>Bill To</h4>
      <div><strong><?=htmlspecialchars($job['client_name'])?></strong></div>
      <?php if ($job['client_phone']): ?><div><?=htmlspecialchars($job['client_phone'])?></div><?php endif; ?>
      <?php if ($job['location']): ?><div><?=htmlspecialchars($job['location'])?></div><?php endif; ?>
    </div>
    <div class="box">
      <table class="meta">
        <tr><td>Invoice date</td><td><?=date('d M Y', strtotime($job['created_at']))?></td></tr>
        <tr><td>Service date</td><td><?=date('d M Y', strtotime($job['job_date']))?><?=$job['start_time'] ? ', ' . zccTimeRange($job['start_time'], $job['end_time']) : ''?></td></tr>
        <?php if ($job['due_date']): ?><tr><td>Payment due</td><td><?=date('d M Y', strtotime($job['due_date']))?></td></tr><?php endif; ?>
        <tr><td>Status</td><td><?=$stamp?></td></tr>
      </table>
    </div>
  </div>

  <table class="items">
    <thead><tr><th style="width:44px">#</th><th>Description</th><th class="r">Qty</th><th class="r">Unit Price</th><th class="r">Amount</th></tr></thead>
    <tbody>
    <?php foreach ($items as $i => $it): ?>
      <tr><td><?=$i + 1?></td><td><?=htmlspecialchars($it['description'])?></td><td class="r"><?=$qty($it['qty'])?></td><td class="r"><?=number_format($it['unit_price'])?></td><td class="r"><?=number_format($it['total'])?></td></tr>
    <?php endforeach; ?>
    </tbody>
  </table>

  <div class="totals">
    <div><span>Subtotal</span><span>TZS <?=number_format($job['subtotal'])?></span></div>
    <?php if ((float)$job['discount'] > 0): ?><div><span>Discount</span><span>− TZS <?=number_format($job['discount'])?></span></div><?php endif; ?>
    <div class="grand"><span>TOTAL</span><span>TZS <?=number_format($job['total'])?></span></div>
    <?php if ((float)$job['amount_paid'] > 0): ?><div><span>Amount paid</span><span>TZS <?=number_format($job['amount_paid'])?></span></div><?php endif; ?>
    <div class="due"><span>Balance due</span><span>TZS <?=number_format($balance)?></span></div>
  </div>

  <?php if ($payments): ?>
  <div class="section">
    <h4>Payments received</h4>
    <table class="pay-table">
      <?php foreach ($payments as $p): ?>
      <tr><td><?=htmlspecialchars($p['receipt_number'])?></td><td><?=date('d M Y', strtotime($p['created_at']))?></td><td><?=strtoupper($p['payment_method'])?></td><td style="text-align:right">TZS <?=number_format($p['amount'])?></td></tr>
      <?php endforeach; ?>
    </table>
  </div>
  <?php endif; ?>

  <?php if ($job['notes']): ?>
  <div class="section"><h4>Notes</h4><div class="notes"><?=nl2br(htmlspecialchars($job['notes']))?></div></div>
  <?php endif; ?>

  <div class="sign"><div>Received by (client)</div><div>For <?=ZCC_COMPANY_SHORT?></div></div>

  <div class="foot">
    <span>Thank you for choosing <?=ZCC_COMPANY_NAME?>!</span>
    <span><?=ZCC_COMPANY_PHONE?></span>
  </div>
</div>
<script>
  // Open the print dialog straight away (the toolbar button reprints).
  window.addEventListener('load', function(){ setTimeout(function(){ window.print(); }, 300); });
</script>
</body>
</html>
