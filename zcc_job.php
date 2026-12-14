<?php
$page_title = 'ZCC — Job';
$content_class = 'content premium-content';
require_once 'includes/header.php';
requirePrivilege('zcc');
require_once 'includes/zcc_helpers.php';
$is_admin = ($_SESSION['user_role'] ?? '') === 'admin';

$job_id = sanitizeInt($_GET['id'] ?? $_POST['id'] ?? 0);

function zccLoadJob($conn, $id) {
  $stmt = $conn->prepare("SELECT * FROM zcc_jobs WHERE id = ?");
  $stmt->bind_param('i', $id);
  $stmt->execute();
  return $stmt->get_result()->fetch_assoc();
}

$job = zccLoadJob($conn, $job_id);
if (!$job) {
  echo zccBackLink() . zccMsg('error', 'Job not found. <a href="zcc_jobs.php">See all jobs</a>');
  require_once 'includes/footer.php';
  exit;
}

// ---------- Actions ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  requireCsrfToken();
  $action = $_POST['action'] ?? '';
  $inv = $job['invoice_number'];
  $msg = '';
  $redirect_extra = '';

  if ($action === 'set_status') {
    $new = $_POST['status'] ?? '';
    if ($job['status'] === 'cancelled') {
      $msg = zccMsg('error', 'This job is cancelled.');
    } elseif (in_array($new, ['scheduled', 'in_progress', 'completed'], true)) {
      $stmt = $conn->prepare("UPDATE zcc_jobs SET status = ? WHERE id = ?");
      $stmt->bind_param('si', $new, $job_id);
      $stmt->execute();
      logActivity($conn, "ZCC job $inv marked " . ZCC_JOB_STATUSES[$new][0], 'system');
      $msg = zccMsg('success', 'Job marked <strong>' . ZCC_JOB_STATUSES[$new][0] . '</strong>.');
    }
  }

  if ($action === 'cancel') {
    if ((float)$job['amount_paid'] > 0) {
      $msg = zccMsg('error', 'This job has payments recorded. Void the payments first (admin), then cancel.');
    } else {
      $conn->begin_transaction();
      try {
        // Put back any supplies that were recorded against this job.
        $stmt = $conn->prepare("SELECT supply_id, qty FROM zcc_supply_movements WHERE job_id = ? AND type = 'usage'");
        $stmt->bind_param('i', $job_id);
        $stmt->execute();
        $used = $stmt->get_result()->fetch_all(MYSQLI_ASSOC); // read before the next query
        $restock = $conn->prepare("UPDATE zcc_supplies SET stock = stock + ? WHERE id = ?");
        foreach ($used as $m) {
          $restock->bind_param('di', $m['qty'], $m['supply_id']);
          $restock->execute();
        }
        $stmt = $conn->prepare("DELETE FROM zcc_supply_movements WHERE job_id = ? AND type = 'usage'");
        $stmt->bind_param('i', $job_id);
        $stmt->execute();
        $stmt = $conn->prepare("UPDATE zcc_jobs SET status = 'cancelled' WHERE id = ?");
        $stmt->bind_param('i', $job_id);
        $stmt->execute();
        $conn->commit();
        logActivity($conn, "ZCC job cancelled: $inv — " . $job['client_name'], 'system');
        $msg = zccMsg('warning', 'Job cancelled. Any supplies recorded on it were put back in stock.');
      } catch (Throwable $e) {
        $conn->rollback();
        $msg = zccMsg('error', 'Could not cancel the job. Please try again.');
      }
    }
  }

  if ($action === 'reopen' && $job['status'] === 'cancelled') {
    $stmt = $conn->prepare("UPDATE zcc_jobs SET status = 'scheduled' WHERE id = ?");
    $stmt->bind_param('i', $job_id);
    $stmt->execute();
    logActivity($conn, "ZCC job reopened: $inv", 'system');
    $msg = zccMsg('success', 'Job reopened as Scheduled.');
  }

  if ($action === 'add_payment') {
    $amount = round(sanitizeFloat($_POST['amount'] ?? 0), 2);
    $method = in_array($_POST['payment_method'] ?? '', ['cash', 'lipa', 'bank'], true) ? $_POST['payment_method'] : 'cash';
    $reference = sanitizeString($_POST['reference'] ?? '', 100);
    $balance = round((float)$job['total'] - (float)$job['amount_paid'], 2);
    if ($job['status'] === 'cancelled') {
      $msg = zccMsg('error', 'This job is cancelled.');
    } elseif ($amount <= 0) {
      $msg = zccMsg('error', 'Enter an amount greater than zero.');
    } elseif ($amount > $balance) {
      $msg = zccMsg('error', 'That is more than the balance due (' . tzs($balance) . ').');
    } else {
      $conn->begin_transaction();
      try {
        $uid = $_SESSION['user_id'];
        $stmt = $conn->prepare("INSERT INTO zcc_payments (job_id, amount, payment_method, reference, received_by) VALUES (?,?,?,?,?)");
        $stmt->bind_param('idssi', $job_id, $amount, $method, $reference, $uid);
        $stmt->execute();
        $pay_id = $conn->insert_id;
        $receipt = 'ZCC-RCT-' . str_pad((string)$pay_id, 6, '0', STR_PAD_LEFT);
        $stmt = $conn->prepare("UPDATE zcc_payments SET receipt_number = ? WHERE id = ?");
        $stmt->bind_param('si', $receipt, $pay_id);
        $stmt->execute();
        zccSyncAmountPaid($conn, $job_id);
        $conn->commit();
        logActivity($conn, "ZCC payment $receipt for $inv — " . number_format($amount) . " TZS ($method)", 'sale');
        $redirect_extra = '&receipt=' . $pay_id;
        $msg = zccMsg('success', 'Payment of <strong>' . tzs($amount) . "</strong> recorded — receipt <strong>$receipt</strong>.");
      } catch (Throwable $e) {
        $conn->rollback();
        $msg = zccMsg('error', 'Could not record the payment. Please try again.');
      }
    }
  }

  if ($action === 'void_payment') {
    if (!$is_admin) {
      $msg = zccMsg('error', 'Only an admin can void a payment.');
    } else {
      $pid = sanitizeInt($_POST['payment_id'] ?? 0);
      $stmt = $conn->prepare("SELECT receipt_number, amount FROM zcc_payments WHERE id = ? AND job_id = ?");
      $stmt->bind_param('ii', $pid, $job_id);
      $stmt->execute();
      $p = $stmt->get_result()->fetch_assoc();
      if ($p) {
        $stmt = $conn->prepare("DELETE FROM zcc_payments WHERE id = ?");
        $stmt->bind_param('i', $pid);
        $stmt->execute();
        zccSyncAmountPaid($conn, $job_id);
        logActivity($conn, "ZCC payment voided: {$p['receipt_number']} on $inv — " . number_format($p['amount']) . ' TZS', 'sale');
        $msg = zccMsg('warning', "Payment {$p['receipt_number']} voided.");
      }
    }
  }

  if ($action === 'add_supply') {
    $sid = sanitizeInt($_POST['supply_id'] ?? 0);
    $qty = round(sanitizeFloat($_POST['qty'] ?? 0), 2);
    if ($job['status'] === 'cancelled') {
      $msg = zccMsg('error', 'This job is cancelled.');
    } elseif ($qty <= 0) {
      $msg = zccMsg('error', 'Enter how much was used.');
    } else {
      $conn->begin_transaction();
      try {
        $stmt = $conn->prepare("SELECT name, unit, stock, cost_price FROM zcc_supplies WHERE id = ? AND status='active' FOR UPDATE");
        $stmt->bind_param('i', $sid);
        $stmt->execute();
        $s = $stmt->get_result()->fetch_assoc();
        if (!$s) throw new RuntimeException('Pick a supply from the list.');
        if ((float)$s['stock'] < $qty) throw new RuntimeException('Only ' . rtrim(rtrim(number_format($s['stock'], 2), '0'), '.') . ' ' . unitLabel($s['unit']) . ' of ' . $s['name'] . ' left in stock. Restock it first on the Supplies page.');
        $uid = $_SESSION['user_id'];
        $stmt = $conn->prepare("INSERT INTO zcc_supply_movements (supply_id, job_id, type, qty, unit_cost, recorded_by) VALUES (?,?,'usage',?,?,?)");
        $stmt->bind_param('iiddi', $sid, $job_id, $qty, $s['cost_price'], $uid);
        $stmt->execute();
        $stmt = $conn->prepare("UPDATE zcc_supplies SET stock = stock - ? WHERE id = ?");
        $stmt->bind_param('di', $qty, $sid);
        $stmt->execute();
        $conn->commit();
        logActivity($conn, "ZCC supply used on $inv: {$s['name']} x$qty", 'system');
        $msg = zccMsg('success', htmlspecialchars($s['name']) . ' recorded and deducted from stock.');
      } catch (RuntimeException $e) {
        $conn->rollback();
        $msg = zccMsg('error', htmlspecialchars($e->getMessage()));
      } catch (Throwable $e) {
        $conn->rollback();
        $msg = zccMsg('error', 'Could not record the supply. Please try again.');
      }
    }
  }

  if ($action === 'remove_supply') {
    $mid = sanitizeInt($_POST['movement_id'] ?? 0);
    $stmt = $conn->prepare("SELECT m.supply_id, m.qty, s.name FROM zcc_supply_movements m JOIN zcc_supplies s ON s.id = m.supply_id WHERE m.id = ? AND m.job_id = ? AND m.type = 'usage'");
    $stmt->bind_param('ii', $mid, $job_id);
    $stmt->execute();
    $m = $stmt->get_result()->fetch_assoc();
    if ($m) {
      $conn->begin_transaction();
      $stmt = $conn->prepare("UPDATE zcc_supplies SET stock = stock + ? WHERE id = ?");
      $stmt->bind_param('di', $m['qty'], $m['supply_id']);
      $stmt->execute();
      $stmt = $conn->prepare("DELETE FROM zcc_supply_movements WHERE id = ?");
      $stmt->bind_param('i', $mid);
      $stmt->execute();
      $conn->commit();
      logActivity($conn, "ZCC supply removed from $inv: {$m['name']} x{$m['qty']}", 'system');
      $msg = zccMsg('success', htmlspecialchars($m['name']) . ' removed and put back in stock.');
    }
  }

  if ($action === 'delete_job') {
    if (!$is_admin) {
      $msg = zccMsg('error', 'Only an admin can delete a job.');
    } elseif ((float)$job['amount_paid'] > 0) {
      $msg = zccMsg('error', 'This job has payments. Void them first, then delete.');
    } else {
      $conn->begin_transaction();
      $stmt = $conn->prepare("SELECT supply_id, qty FROM zcc_supply_movements WHERE job_id = ? AND type = 'usage'");
      $stmt->bind_param('i', $job_id);
      $stmt->execute();
      $used = $stmt->get_result()->fetch_all(MYSQLI_ASSOC); // read before the next query
      $restock = $conn->prepare("UPDATE zcc_supplies SET stock = stock + ? WHERE id = ?");
      foreach ($used as $m) {
        $restock->bind_param('di', $m['qty'], $m['supply_id']);
        $restock->execute();
      }
      $stmt = $conn->prepare("DELETE FROM zcc_supply_movements WHERE job_id = ?");
      $stmt->bind_param('i', $job_id);
      $stmt->execute();
      $stmt = $conn->prepare("DELETE FROM zcc_jobs WHERE id = ?");
      $stmt->bind_param('i', $job_id);
      $stmt->execute();
      $conn->commit();
      logActivity($conn, "ZCC job deleted: $inv — " . $job['client_name'], 'system');
      $_SESSION['zcc_jobs_flash'] = zccMsg('warning', "Job $inv deleted.");
      header('Location: zcc_jobs.php');
      exit;
    }
  }

  $_SESSION['zcc_job_flash'] = $msg;
  header('Location: zcc_job.php?id=' . $job_id . $redirect_extra);
  exit;
}

// ---------- Load everything for display ----------
$msg = zccTakeFlash('zcc_job_flash');

$stmt = $conn->prepare("SELECT * FROM zcc_job_items WHERE job_id = ? ORDER BY id");
$stmt->bind_param('i', $job_id);
$stmt->execute();
$items = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);

$stmt = $conn->prepare("SELECT e.id, e.name, e.phone FROM zcc_job_cleaners jc JOIN zcc_employees e ON e.id = jc.employee_id WHERE jc.job_id = ? ORDER BY e.name");
$stmt->bind_param('i', $job_id);
$stmt->execute();
$job_cleaners = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);

$stmt = $conn->prepare("SELECT p.*, u.name AS received_by_name FROM zcc_payments p LEFT JOIN users u ON u.id = p.received_by WHERE p.job_id = ? ORDER BY p.created_at, p.id");
$stmt->bind_param('i', $job_id);
$stmt->execute();
$payments = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);

$stmt = $conn->prepare("SELECT m.*, s.name, s.unit, s.source FROM zcc_supply_movements m JOIN zcc_supplies s ON s.id = m.supply_id WHERE m.job_id = ? AND m.type = 'usage' ORDER BY m.id");
$stmt->bind_param('i', $job_id);
$stmt->execute();
$supplies_used = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$supplies_cost = 0;
foreach ($supplies_used as $su) $supplies_cost += $su['qty'] * $su['unit_cost'];

$supply_options = $conn->query("SELECT id, name, unit, stock, source FROM zcc_supplies WHERE status='active' ORDER BY source='z_series' DESC, name")->fetch_all(MYSQLI_ASSOC);

$balance = max(0, (float)$job['total'] - (float)$job['amount_paid']);
$cancelled = $job['status'] === 'cancelled';
$new_receipt_id = sanitizeInt($_GET['receipt'] ?? 0);
$overdue = !$cancelled && $balance > 0 && $job['due_date'] && $job['due_date'] < date('Y-m-d');

// WhatsApp link with an invoice summary (Tanzanian numbers: 07xx → 2557xx).
$wa_phone = preg_replace('/\D+/', '', (string)$job['client_phone']);
if (strlen($wa_phone) === 10 && $wa_phone[0] === '0') $wa_phone = '255' . substr($wa_phone, 1);
$wa_text = "Hello {$job['client_name']},\n\n" . ZCC_COMPANY_NAME . " — Invoice {$job['invoice_number']}\n"
  . 'Date: ' . date('d M Y', strtotime($job['job_date'])) . "\n";
foreach ($items as $it) $wa_text .= '• ' . $it['description'] . ' — TZS ' . number_format($it['total']) . "\n";
$wa_text .= 'Total: TZS ' . number_format($job['total']) . "\n";
if ((float)$job['amount_paid'] > 0) $wa_text .= 'Paid: TZS ' . number_format($job['amount_paid']) . "\n";
$wa_text .= $balance > 0 ? 'Balance due: TZS ' . number_format($balance) . "\n" : "Fully paid — thank you!\n";
$wa_text .= "\nThank you for choosing " . ZCC_COMPANY_SHORT . '. ' . ZCC_COMPANY_PHONE;
$wa_link = 'https://wa.me/' . ($wa_phone ?: '') . '?text=' . rawurlencode($wa_text);

$steps = ['scheduled' => 'Scheduled', 'in_progress' => 'In Progress', 'completed' => 'Completed'];
$step_keys = array_keys($steps);
$current_step = array_search($job['status'], $step_keys, true);
?>
<div class="no-print" style="margin-bottom:16px;display:flex;gap:8px;flex-wrap:wrap">
  <a href="zcc.php" class="btn btn-outline btn-sm">&larr; ZCC</a>
  <a href="zcc_jobs.php" class="btn btn-outline btn-sm">All Jobs</a>
  <a href="zcc_calendar.php?month=<?=substr($job['job_date'], 0, 7)?>&day=<?=$job['job_date']?>" class="btn btn-outline btn-sm">📅 Calendar</a>
</div>

<?=$msg?>

<?php if ($new_receipt_id): ?>
<div class="zcc-banner">
  <div><strong>✓ Payment saved.</strong> Print the receipt for the client?</div>
  <a href="zcc_receipt.php?id=<?=$new_receipt_id?>" target="_blank" class="btn btn-primary btn-sm">🧾 Print Receipt</a>
</div>
<?php endif; ?>

<!-- HEADER -->
<div class="card" style="margin-bottom:16px">
  <div class="card-body">
    <div class="zcc-job-head">
      <div>
        <div class="zcc-inv-no"><?=htmlspecialchars($job['invoice_number'])?> <?=zccStatusBadge($job['status'])?> <?=$cancelled ? '' : zccPayBadge($job)?> <?=$overdue ? '<span class="badge badge-danger">Overdue</span>' : ''?></div>
        <div class="zcc-client">
          <?php if ($job['customer_id']): ?><a href="zcc_customers.php?client=<?=(int)$job['customer_id']?>"><?=htmlspecialchars($job['client_name'])?></a><?php else: ?><?=htmlspecialchars($job['client_name'])?><?php endif; ?>
        </div>
        <div class="zcc-meta">
          <span>📅 <?=date('D, d M Y', strtotime($job['job_date']))?> · <?=zccTimeRange($job['start_time'], $job['end_time'])?></span>
          <?php if ($job['location']): ?><span>📍 <a href="https://www.google.com/maps/search/?api=1&query=<?=rawurlencode($job['location'])?>" target="_blank" rel="noopener"><?=htmlspecialchars($job['location'])?></a></span><?php endif; ?>
          <?php if ($job['client_phone']): ?><span>📞 <a href="tel:<?=htmlspecialchars($job['client_phone'])?>"><?=htmlspecialchars($job['client_phone'])?></a></span><?php endif; ?>
        </div>
        <div class="zcc-crew">
          <?php foreach ($job_cleaners as $c): ?>
            <span class="zcc-crew-chip" style="--c:<?=zccCleanerColor($c['id'])?>"><span class="zcc-dot"></span><?=htmlspecialchars($c['name'])?></span>
          <?php endforeach; ?>
          <?php if (!$job_cleaners): ?><span class="text-muted" style="font-size:12px">⚠ No cleaners assigned yet — <a href="zcc_job_form.php?id=<?=$job_id?>">assign cleaners</a></span><?php endif; ?>
        </div>
      </div>
      <div class="zcc-money">
        <div class="zcc-money-row"><span>Total</span><strong><?=tzs($job['total'])?></strong></div>
        <div class="zcc-money-row"><span>Paid</span><strong style="color:var(--success)"><?=tzs($job['amount_paid'])?></strong></div>
        <div class="zcc-money-row big"><span>Balance</span><strong style="color:<?=$balance > 0 ? 'var(--danger)' : 'var(--success)'?>"><?=tzs($balance)?></strong></div>
        <?php if ($job['due_date']): ?><div style="font-size:11px;color:var(--text3);text-align:right">Due by <?=date('d M Y', strtotime($job['due_date']))?></div><?php endif; ?>
      </div>
    </div>

    <?php if (!$cancelled): ?>
    <div class="zcc-stepper">
      <?php foreach ($steps as $key => $label): $idx = array_search($key, $step_keys, true); ?>
        <div class="zcc-step <?=$idx < $current_step ? 'done' : ($idx === $current_step ? 'current' : '')?>"><span><?=$idx < $current_step ? '✓' : $idx + 1?></span><?=$label?></div>
        <?php if ($idx < count($steps) - 1): ?><div class="zcc-step-line <?=$idx < $current_step ? 'done' : ''?>"></div><?php endif; ?>
      <?php endforeach; ?>
    </div>
    <?php endif; ?>

    <div class="zcc-actions">
      <?php if (!$cancelled && $job['status'] === 'scheduled'): ?>
        <form method="POST" style="margin:0"><?=csrfInput()?><input type="hidden" name="action" value="set_status"><input type="hidden" name="status" value="in_progress"><button class="btn btn-warning">▶ Start Job</button></form>
      <?php endif; ?>
      <?php if (!$cancelled && $job['status'] !== 'completed'): ?>
        <form method="POST" style="margin:0"><?=csrfInput()?><input type="hidden" name="action" value="set_status"><input type="hidden" name="status" value="completed"><button class="btn btn-success">✓ Mark Completed</button></form>
      <?php endif; ?>
      <?php if (!$cancelled && $balance > 0): ?>
        <button type="button" class="btn btn-primary" onclick="openModal('zcc-pay-modal')">💵 Record Payment</button>
      <?php endif; ?>
      <a href="zcc_invoice.php?id=<?=$job_id?>" target="_blank" class="btn btn-outline">🖨 Print Invoice</a>
      <?php if ($job['client_phone']): ?><a href="<?=htmlspecialchars($wa_link)?>" target="_blank" rel="noopener" class="btn btn-outline">💬 Send on WhatsApp</a><?php endif; ?>
      <?php if (!$cancelled): ?><a href="zcc_job_form.php?id=<?=$job_id?>" class="btn btn-outline">✏️ Edit</a><?php endif; ?>
      <a href="zcc_job_form.php?client=<?=(int)$job['customer_id']?>" class="btn btn-outline" title="Book another job for this client">＋ Book Again</a>
      <span style="flex:1"></span>
      <?php if (!$cancelled && $job['status'] === 'completed'): ?>
        <form method="POST" style="margin:0"><?=csrfInput()?><input type="hidden" name="action" value="set_status"><input type="hidden" name="status" value="in_progress"><button class="btn btn-outline btn-sm" title="Undo completed">↺ Reopen</button></form>
      <?php endif; ?>
      <?php if (!$cancelled): ?>
        <form method="POST" style="margin:0" data-confirm-ok="Cancel Job" data-confirm="Cancel job <?=htmlspecialchars($job['invoice_number'], ENT_QUOTES)?>? Supplies recorded on it go back to stock."><?=csrfInput()?><input type="hidden" name="action" value="cancel"><button class="btn btn-outline btn-sm" style="color:var(--danger)">Cancel Job</button></form>
      <?php else: ?>
        <form method="POST" style="margin:0"><?=csrfInput()?><input type="hidden" name="action" value="reopen"><button class="btn btn-outline btn-sm">↺ Reopen Job</button></form>
      <?php endif; ?>
      <?php if ($is_admin && (float)$job['amount_paid'] <= 0): ?>
        <form method="POST" style="margin:0" data-confirm="Permanently delete job <?=htmlspecialchars($job['invoice_number'], ENT_QUOTES)?>? This cannot be undone."><?=csrfInput()?><input type="hidden" name="action" value="delete_job"><button class="btn btn-danger btn-sm">Delete</button></form>
      <?php endif; ?>
    </div>
  </div>
</div>

<div class="zcc-two-col">
  <div>
    <!-- SERVICES -->
    <div class="card" style="margin-bottom:16px">
      <div class="card-header"><span class="card-title">Services</span></div>
      <div class="table-wrap"><table>
        <thead><tr><th>Description</th><th>Qty</th><th>Price</th><th style="text-align:right">Amount</th></tr></thead>
        <tbody>
          <?php foreach ($items as $it): ?>
          <tr><td class="td-bold"><?=htmlspecialchars($it['description'])?></td><td><?=rtrim(rtrim(number_format($it['qty'], 2), '0'), '.')?></td><td><?=tzs($it['unit_price'])?></td><td style="text-align:right"><?=tzs($it['total'])?></td></tr>
          <?php endforeach; ?>
          <tr><td colspan="3" style="text-align:right;color:var(--text3)">Subtotal</td><td style="text-align:right"><?=tzs($job['subtotal'])?></td></tr>
          <?php if ((float)$job['discount'] > 0): ?><tr><td colspan="3" style="text-align:right;color:var(--text3)">Discount</td><td style="text-align:right">−<?=tzs($job['discount'])?></td></tr><?php endif; ?>
          <tr><td colspan="3" style="text-align:right" class="td-bold">Total</td><td style="text-align:right" class="td-bold"><?=tzs($job['total'])?></td></tr>
        </tbody>
      </table></div>
      <?php if ($job['notes']): ?><div class="card-body" style="border-top:1px solid var(--border2);font-size:13px;color:var(--text2)"><strong style="color:var(--text)">Notes:</strong> <?=nl2br(htmlspecialchars($job['notes']))?></div><?php endif; ?>
    </div>

    <!-- PAYMENTS -->
    <div class="card">
      <div class="card-header"><span class="card-title">Payments &amp; Receipts</span>
        <?php if (!$cancelled && $balance > 0): ?><button type="button" class="btn btn-primary btn-sm" onclick="openModal('zcc-pay-modal')">+ Record Payment</button><?php endif; ?>
      </div>
      <div class="table-wrap"><table>
        <thead><tr><th>Receipt</th><th>Date</th><th>Method</th><th>Amount</th><th>By</th><th></th></tr></thead>
        <tbody>
          <?php foreach ($payments as $p): ?>
          <tr<?=(int)$p['id'] === $new_receipt_id ? ' class="zcc-flash-row"' : ''?>>
            <td class="td-bold"><?=htmlspecialchars($p['receipt_number'])?></td>
            <td class="text-muted"><?=date('d M Y H:i', strtotime($p['created_at']))?></td>
            <td><span class="badge badge-purple"><?=strtoupper($p['payment_method'])?></span><?php if ($p['reference']): ?><div style="font-size:11px;color:var(--text3)"><?=htmlspecialchars($p['reference'])?></div><?php endif; ?></td>
            <td class="text-success"><?=tzs($p['amount'])?></td>
            <td class="text-muted"><?=htmlspecialchars($p['received_by_name'] ?? '—')?></td>
            <td style="white-space:nowrap">
              <a href="zcc_receipt.php?id=<?=$p['id']?>" target="_blank" class="btn btn-outline btn-sm">🧾 Receipt</a>
              <?php if ($is_admin): ?>
              <form method="POST" style="display:inline;margin:0" data-confirm-ok="Void Payment" data-confirm="Void payment <?=htmlspecialchars($p['receipt_number'], ENT_QUOTES)?> of <?=tzs($p['amount'])?>?"><?=csrfInput()?><input type="hidden" name="action" value="void_payment"><input type="hidden" name="payment_id" value="<?=$p['id']?>"><button class="btn btn-danger btn-sm">Void</button></form>
              <?php endif; ?>
            </td>
          </tr>
          <?php endforeach; ?>
          <?php if (!$payments): ?><tr><td colspan="6" style="text-align:center;padding:20px;color:var(--text3)">No payments yet<?=$cancelled ? '' : ' — tap “Record Payment” when the client pays (full or part).'?></td></tr><?php endif; ?>
        </tbody>
      </table></div>
    </div>
  </div>

  <div>
    <!-- SUPPLIES USED -->
    <div class="card" style="margin-bottom:16px">
      <div class="card-header"><span class="card-title">Supplies Used</span><a href="zcc_supplies.php" class="btn btn-outline btn-sm">Stock</a></div>
      <div class="card-body">
        <?php if (!$cancelled): ?>
          <?php if ($supply_options): ?>
          <form method="POST" class="zcc-supply-form"><?=csrfInput()?><input type="hidden" name="action" value="add_supply">
            <select name="supply_id" class="form-control" required>
              <option value="">Pick a product…</option>
              <?php $grp = null; foreach ($supply_options as $so):
                $g = $so['source'] === 'z_series' ? 'Z Series products' : 'Other products';
                if ($g !== $grp) { if ($grp !== null) echo '</optgroup>'; echo '<optgroup label="' . $g . '">'; $grp = $g; } ?>
                <option value="<?=$so['id']?>" <?=(float)$so['stock'] <= 0 ? 'disabled' : ''?>><?=htmlspecialchars($so['name'])?> (<?=rtrim(rtrim(number_format($so['stock'], 2), '0'), '.') . ' ' . htmlspecialchars(unitLabel($so['unit']))?> left)</option>
              <?php endforeach; if ($grp !== null) echo '</optgroup>'; ?>
            </select>
            <input type="number" name="qty" class="form-control" placeholder="Qty" min="0.01" step="any" required style="width:90px"/>
            <button class="btn btn-primary">Add</button>
          </form>
          <?php else: ?>
            <div class="zcc-empty-line">No supplies in stock yet. <a href="zcc_supplies.php">Add your cleaning products</a> to track what each job uses.</div>
          <?php endif; ?>
        <?php endif; ?>
        <?php foreach ($supplies_used as $su): ?>
          <div class="zcc-supply-row">
            <div><span class="td-bold"><?=htmlspecialchars($su['name'])?></span> <?=$su['source'] === 'z_series' ? '<span class="badge badge-purple">Z Series</span>' : ''?><div style="font-size:11px;color:var(--text3)"><?=rtrim(rtrim(number_format($su['qty'], 2), '0'), '.') . ' ' . htmlspecialchars(unitLabel($su['unit']))?><?=$is_admin ? ' · cost ' . tzs($su['qty'] * $su['unit_cost']) : ''?></div></div>
            <?php if (!$cancelled): ?>
            <form method="POST" style="margin:0" data-confirm-ok="Remove" data-confirm="Remove <?=htmlspecialchars($su['name'], ENT_QUOTES)?> from this job? It goes back into stock."><?=csrfInput()?><input type="hidden" name="action" value="remove_supply"><input type="hidden" name="movement_id" value="<?=$su['id']?>"><button class="zcc-x" title="Remove">✕</button></form>
            <?php endif; ?>
          </div>
        <?php endforeach; ?>
        <?php if (!$supplies_used && $supply_options): ?><div style="font-size:12px;color:var(--text3);margin-top:10px">Nothing recorded yet.</div><?php endif; ?>
      </div>
    </div>

    <?php if ($is_admin && !$cancelled): ?>
    <div class="card">
      <div class="card-header"><span class="card-title">Job Profit (admin)</span></div>
      <div class="card-body">
        <div class="zcc-money-row"><span>Job total</span><strong><?=tzs($job['total'])?></strong></div>
        <div class="zcc-money-row"><span>Supplies cost</span><strong style="color:var(--danger)">−<?=tzs($supplies_cost)?></strong></div>
        <div class="zcc-money-row big"><span>Gross profit</span><strong style="color:var(--success)"><?=tzs($job['total'] - $supplies_cost)?></strong></div>
        <div style="font-size:11px;color:var(--text3);margin-top:6px">Before wages, transport and other expenses — see Reports for the full picture.</div>
      </div>
    </div>
    <?php endif; ?>
  </div>
</div>

<?php if (!$cancelled && $balance > 0): ?>
<!-- Payment Modal -->
<div class="modal-overlay" id="zcc-pay-modal" data-dismiss="true"><div class="modal" style="width:420px"><div class="modal-header"><span class="modal-title">Record Payment</span><button class="modal-close" onclick="closeModal('zcc-pay-modal')">&#x2715;</button></div>
<form method="POST"><?=csrfInput()?><input type="hidden" name="action" value="add_payment"><div class="modal-body">
  <div style="margin-bottom:14px;padding:14px;background:var(--bg3);border-radius:10px;display:flex;justify-content:space-between">
    <span style="font-size:13px;color:var(--text2)"><?=htmlspecialchars($job['client_name'])?></span>
    <span style="font-size:13px;color:var(--text2)">Balance: <strong style="color:var(--danger)"><?=tzs($balance)?></strong></span>
  </div>
  <div class="form-group"><label class="form-label">Amount (TZS) *</label>
    <input type="number" name="amount" id="zcc-pay-amount" class="form-control" value="<?=htmlspecialchars((string)round($balance, 2))?>" min="1" max="<?=htmlspecialchars((string)round($balance, 2))?>" step="any" required style="font-size:18px;font-weight:700"/>
    <div style="display:flex;gap:6px;margin-top:8px;flex-wrap:wrap">
      <button type="button" class="zcc-chip" onclick="zccSetPay(<?=round($balance, 2)?>)">Full balance</button>
      <button type="button" class="zcc-chip" onclick="zccSetPay(<?=round($balance / 2, 2)?>)">Half</button>
    </div>
  </div>
  <div class="form-group"><label class="form-label">Paid by</label>
    <div class="pay-methods">
      <label class="pay-method active"><input type="radio" name="payment_method" value="cash" checked hidden>Cash</label>
      <label class="pay-method"><input type="radio" name="payment_method" value="lipa" hidden>Lipa</label>
      <label class="pay-method"><input type="radio" name="payment_method" value="bank" hidden>Bank</label>
    </div>
  </div>
  <div class="form-group"><label class="form-label">Reference (optional)</label><input type="text" name="reference" class="form-control" maxlength="100" placeholder="M-Pesa / bank transaction code"/></div>
</div><div class="modal-footer"><button type="button" class="btn btn-outline" onclick="closeModal('zcc-pay-modal')">Cancel</button><button type="submit" class="btn btn-primary">Save Payment</button></div></form></div></div>
<?php endif; ?>

<?php
$extra_js = <<<'JS'
<style>
.zcc-banner{display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;padding:14px 18px;margin-bottom:16px;border-radius:12px;background:linear-gradient(90deg,rgba(16,185,129,0.15),rgba(124,58,237,0.12));border:1px solid rgba(16,185,129,0.35);color:var(--text);animation:zccPulse 1.4s ease 2}
@keyframes zccPulse{50%{box-shadow:0 0 0 6px rgba(16,185,129,0.12)}}
.zcc-job-head{display:flex;justify-content:space-between;gap:20px;flex-wrap:wrap}
.zcc-inv-no{font-size:12px;color:var(--text3);font-weight:700;letter-spacing:.06em;display:flex;gap:6px;align-items:center;flex-wrap:wrap}
.zcc-client{font-family:'Syne',sans-serif;font-size:24px;font-weight:700;color:var(--text);margin:6px 0}
.zcc-client a{color:inherit;text-decoration:none}
.zcc-client a:hover{color:var(--purple2)}
.zcc-meta{display:flex;flex-wrap:wrap;gap:6px 18px;font-size:13px;color:var(--text2)}
.zcc-meta a{color:var(--text2)}
.zcc-crew{display:flex;flex-wrap:wrap;gap:6px;margin-top:12px}
.zcc-crew-chip{display:inline-flex;align-items:center;gap:6px;padding:4px 10px;border-radius:999px;font-size:12px;background:var(--bg3);border:1px solid var(--c);color:var(--text)}
.zcc-dot{width:8px;height:8px;border-radius:50%;background:var(--c);display:inline-block}
.zcc-money{min-width:220px;background:var(--bg3);border-radius:12px;padding:12px 16px;align-self:flex-start}
.zcc-money-row{display:flex;justify-content:space-between;gap:16px;font-size:13px;color:var(--text2);padding:3px 0}
.zcc-money-row.big{font-size:16px;border-top:1px solid var(--border2);margin-top:4px;padding-top:8px}
.zcc-stepper{display:flex;align-items:center;margin:20px 0 6px;max-width:560px}
.zcc-step{display:flex;align-items:center;gap:8px;font-size:12px;color:var(--text3);white-space:nowrap}
.zcc-step span{width:24px;height:24px;border-radius:50%;display:inline-flex;align-items:center;justify-content:center;border:1px solid var(--border);font-size:11px;font-weight:700}
.zcc-step.done{color:var(--success)}.zcc-step.done span{background:var(--success);border-color:var(--success);color:#fff}
.zcc-step.current{color:var(--text);font-weight:600}.zcc-step.current span{background:var(--purple);border-color:var(--purple);color:#fff;box-shadow:0 0 0 4px var(--purple-glow)}
.zcc-step-line{flex:1;height:2px;background:var(--border2);margin:0 10px;min-width:20px}
.zcc-step-line.done{background:var(--success)}
.zcc-actions{display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin-top:16px;padding-top:16px;border-top:1px solid var(--border2)}
.zcc-two-col{display:grid;grid-template-columns:minmax(0,1.6fr) minmax(280px,1fr);gap:16px;align-items:start}
@media(max-width:960px){.zcc-two-col{grid-template-columns:1fr}}
.zcc-supply-form{display:flex;gap:8px;margin-bottom:12px}
.zcc-supply-form select{flex:1;min-width:0}
.zcc-supply-row{display:flex;justify-content:space-between;align-items:center;padding:9px 0;border-bottom:1px solid var(--border2)}
.zcc-x{background:none;border:none;color:var(--text3);cursor:pointer;font-size:14px;padding:4px 8px;border-radius:6px}
.zcc-x:hover{color:var(--danger);background:rgba(239,68,68,0.1)}
.zcc-empty-line{font-size:12px;color:var(--text3);padding:14px;text-align:center;border:1px dashed var(--border);border-radius:10px}
.zcc-chip{background:var(--bg3);border:1px solid var(--border);color:var(--text);border-radius:999px;padding:5px 12px;font-size:12px;cursor:pointer}
.zcc-chip:hover{border-color:var(--purple)}
.zcc-flash-row td{background:rgba(16,185,129,0.08)}
.pay-methods label.pay-method{cursor:pointer;text-align:center}
</style>
<script>
function zccSetPay(v){ const el = document.getElementById('zcc-pay-amount'); el.value = v; el.focus(); }
document.querySelectorAll('.pay-methods label.pay-method input').forEach(r => r.addEventListener('change', () => {
  document.querySelectorAll('.pay-methods label.pay-method').forEach(l => l.classList.toggle('active', l.querySelector('input').checked));
}));
// Arriving from "Pay" on the Invoices page opens the payment box straight away.
if (new URLSearchParams(location.search).get('pay') === '1' && document.getElementById('zcc-pay-modal')) {
  openModal('zcc-pay-modal');
  setTimeout(() => document.getElementById('zcc-pay-amount').select(), 80);
}
</script>
JS;
require_once 'includes/footer.php';
?>
