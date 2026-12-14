<?php
$content_class = 'content premium-content';
$edit_id = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
$page_title = $edit_id ? 'ZCC — Edit Job' : 'ZCC — New Job';
require_once 'includes/header.php';
requirePrivilege('zcc');
require_once 'includes/zcc_helpers.php';

$errors = [];

// ---------- Lookups ----------
$services = $conn->query("SELECT id, name, default_price, price_unit FROM zcc_services WHERE status='active' ORDER BY name")->fetch_all(MYSQLI_ASSOC);
$service_ids = array_map('intval', array_column($services, 'id'));
$customers = $conn->query("SELECT id, name, phone, location FROM zcc_customers WHERE status='active' ORDER BY name")->fetch_all(MYSQLI_ASSOC);
$cleaners = $conn->query("SELECT id, name, phone, status FROM zcc_employees ORDER BY status='active' DESC, name")->fetch_all(MYSQLI_ASSOC);

// ---------- Existing job (edit) ----------
$job = null;
if ($edit_id) {
  $stmt = $conn->prepare("SELECT * FROM zcc_jobs WHERE id = ?");
  $stmt->bind_param('i', $edit_id);
  $stmt->execute();
  $job = $stmt->get_result()->fetch_assoc();
  if (!$job) {
    echo zccBackLink() . zccMsg('error', 'Job not found.');
    require_once 'includes/footer.php';
    exit;
  }
  if ($job['status'] === 'cancelled') {
    echo zccBackLink() . zccMsg('error', 'This job was cancelled and can no longer be edited. <a href="zcc_job.php?id=' . (int)$edit_id . '">Back to the job</a>');
    require_once 'includes/footer.php';
    exit;
  }
}

// ---------- Save ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  requireCsrfToken();

  $customer_id  = sanitizeInt($_POST['customer_id'] ?? 0);
  $client_name  = sanitizeString($_POST['client_name'] ?? '', 150);
  $client_phone = sanitizeString($_POST['client_phone'] ?? '', 30);
  $location     = sanitizeString($_POST['location'] ?? '', 255);
  $job_date     = (string)($_POST['job_date'] ?? '');
  $start_time   = (string)($_POST['start_time'] ?? '');
  $end_time     = (string)($_POST['end_time'] ?? '');
  $due_date     = (string)($_POST['due_date'] ?? '');
  $notes        = sanitizeString($_POST['notes'] ?? '', 2000);
  $discount     = max(0, sanitizeFloat($_POST['discount'] ?? 0));

  if ($client_name === '') $errors[] = 'Client name is required.';
  if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $job_date) || !strtotime($job_date)) $errors[] = 'Pick a valid job date.';
  $start_time = preg_match('/^\d{2}:\d{2}$/', $start_time) ? $start_time : null;
  $end_time   = preg_match('/^\d{2}:\d{2}$/', $end_time) ? $end_time : null;
  if ($start_time && $end_time && $end_time <= $start_time) $errors[] = 'End time must be after the start time.';
  $due_date = preg_match('/^\d{4}-\d{2}-\d{2}$/', $due_date) ? $due_date : null;

  // Service lines
  $items = [];
  $descs  = (array)($_POST['item_desc'] ?? []);
  $sids   = (array)($_POST['item_service'] ?? []);
  $qtys   = (array)($_POST['item_qty'] ?? []);
  $prices = (array)($_POST['item_price'] ?? []);
  foreach ($descs as $i => $d) {
    $d = sanitizeString($d, 255);
    $q = sanitizeFloat($qtys[$i] ?? 0);
    $p = sanitizeFloat($prices[$i] ?? 0);
    $sid = sanitizeInt($sids[$i] ?? 0);
    if ($d === '' && $p == 0) continue; // blank row
    if ($d === '') { $errors[] = 'Every service line needs a description.'; break; }
    if ($q <= 0) { $errors[] = "Quantity for \"$d\" must be more than zero."; break; }
    if ($p < 0) { $errors[] = "Price for \"$d\" can't be negative."; break; }
    $items[] = ['service_id' => in_array($sid, $service_ids, true) ? $sid : null, 'description' => $d, 'qty' => $q, 'unit_price' => $p, 'total' => round($q * $p, 2)];
  }
  if (!$items) $errors[] = 'Add at least one service to the job.';

  $subtotal = array_sum(array_column($items, 'total'));
  if ($discount > $subtotal) $discount = $subtotal;
  $total = $subtotal - $discount;
  if ($job && $total < (float)$job['amount_paid']) {
    $errors[] = 'The new total (' . tzs($total) . ') is less than what the client has already paid (' . tzs($job['amount_paid']) . '). Void a payment first on the job page.';
  }

  // Cleaners
  $valid_cleaner_ids = array_map('intval', array_column($cleaners, 'id'));
  $chosen_cleaners = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['cleaners'] ?? [])), function ($c) use ($valid_cleaner_ids) {
    return in_array($c, $valid_cleaner_ids, true);
  })));

  if (!$errors) {
    $conn->begin_transaction();
    try {
      // Resolve the client: picked from the list, an existing name, or a new one.
      if ($customer_id) {
        $stmt = $conn->prepare("SELECT id FROM zcc_customers WHERE id = ?");
        $stmt->bind_param('i', $customer_id);
        $stmt->execute();
        if (!$stmt->get_result()->fetch_assoc()) $customer_id = 0;
      }
      if (!$customer_id) {
        $stmt = $conn->prepare("SELECT id FROM zcc_customers WHERE LOWER(name) = LOWER(?) LIMIT 1");
        $stmt->bind_param('s', $client_name);
        $stmt->execute();
        $found = $stmt->get_result()->fetch_assoc();
        if ($found) {
          $customer_id = (int)$found['id'];
        } else {
          $stmt = $conn->prepare("INSERT INTO zcc_customers (name, phone, location) VALUES (?,?,?)");
          $stmt->bind_param('sss', $client_name, $client_phone, $location);
          $stmt->execute();
          $customer_id = $conn->insert_id;
          logActivity($conn, "ZCC client added: $client_name", 'system');
        }
      }

      $uid = $_SESSION['user_id'];
      if ($job) {
        $stmt = $conn->prepare("UPDATE zcc_jobs SET customer_id=?, client_name=?, client_phone=?, location=?, job_date=?, start_time=?, end_time=?, subtotal=?, discount=?, total=?, due_date=?, notes=? WHERE id=?");
        $stmt->bind_param('issssssdddssi', $customer_id, $client_name, $client_phone, $location, $job_date, $start_time, $end_time, $subtotal, $discount, $total, $due_date, $notes, $edit_id);
        $stmt->execute();
        $job_id = $edit_id;
        $stmt = $conn->prepare("DELETE FROM zcc_job_items WHERE job_id = ?");
        $stmt->bind_param('i', $job_id);
        $stmt->execute();
        $stmt = $conn->prepare("DELETE FROM zcc_job_cleaners WHERE job_id = ?");
        $stmt->bind_param('i', $job_id);
        $stmt->execute();
        $invoice_number = $job['invoice_number'];
      } else {
        $stmt = $conn->prepare("INSERT INTO zcc_jobs (customer_id, client_name, client_phone, location, job_date, start_time, end_time, subtotal, discount, total, due_date, notes, created_by) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)");
        $stmt->bind_param('issssssdddssi', $customer_id, $client_name, $client_phone, $location, $job_date, $start_time, $end_time, $subtotal, $discount, $total, $due_date, $notes, $uid);
        $stmt->execute();
        $job_id = $conn->insert_id;
        $invoice_number = 'ZCC-INV-' . str_pad((string)$job_id, 6, '0', STR_PAD_LEFT);
        $stmt = $conn->prepare("UPDATE zcc_jobs SET invoice_number = ? WHERE id = ?");
        $stmt->bind_param('si', $invoice_number, $job_id);
        $stmt->execute();
      }

      $stmt = $conn->prepare("INSERT INTO zcc_job_items (job_id, service_id, description, qty, unit_price, total) VALUES (?,?,?,?,?,?)");
      foreach ($items as $it) {
        $stmt->bind_param('iisddd', $job_id, $it['service_id'], $it['description'], $it['qty'], $it['unit_price'], $it['total']);
        $stmt->execute();
      }
      $stmt = $conn->prepare("INSERT INTO zcc_job_cleaners (job_id, employee_id) VALUES (?,?)");
      foreach ($chosen_cleaners as $cid) {
        $stmt->bind_param('ii', $job_id, $cid);
        $stmt->execute();
      }

      $conn->commit();
      logActivity($conn, ($job ? 'ZCC job updated: ' : 'ZCC job booked: ') . "$invoice_number — $client_name — " . number_format($total) . ' TZS', 'sale');
      $_SESSION['zcc_job_flash'] = zccMsg('success', ($job ? 'Job updated.' : "Job booked! Invoice <strong>$invoice_number</strong> is ready to print."));
      header('Location: zcc_job.php?id=' . $job_id);
      exit;
    } catch (Throwable $e) {
      $conn->rollback();
      error_log('ZCC job save failed: ' . $e->getMessage());
      $errors[] = 'Could not save the job. Please try again.';
    }
  }
}

// ---------- Values shown in the form ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  // Re-show exactly what the user typed, so nothing is lost on a validation error.
  $form = [
    'customer_id' => sanitizeInt($_POST['customer_id'] ?? 0),
    'client_name' => $_POST['client_name'] ?? '', 'client_phone' => $_POST['client_phone'] ?? '',
    'location' => $_POST['location'] ?? '', 'job_date' => $_POST['job_date'] ?? '',
    'start_time' => $_POST['start_time'] ?? '', 'end_time' => $_POST['end_time'] ?? '',
    'due_date' => $_POST['due_date'] ?? '', 'notes' => $_POST['notes'] ?? '',
    'discount' => $_POST['discount'] ?? 0,
  ];
  $form_items = [];
  foreach ((array)($_POST['item_desc'] ?? []) as $i => $d) {
    $form_items[] = ['service_id' => (int)($_POST['item_service'][$i] ?? 0), 'description' => $d, 'qty' => $_POST['item_qty'][$i] ?? 1, 'unit_price' => $_POST['item_price'][$i] ?? 0];
  }
  $form_cleaners = array_map('intval', (array)($_POST['cleaners'] ?? []));
} elseif ($job) {
  $form = $job;
  $form['start_time'] = zccTime($job['start_time']);
  $form['end_time'] = zccTime($job['end_time']);
  $stmt = $conn->prepare("SELECT service_id, description, qty, unit_price FROM zcc_job_items WHERE job_id = ? ORDER BY id");
  $stmt->bind_param('i', $edit_id);
  $stmt->execute();
  $form_items = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
  $stmt = $conn->prepare("SELECT employee_id FROM zcc_job_cleaners WHERE job_id = ?");
  $stmt->bind_param('i', $edit_id);
  $stmt->execute();
  $form_cleaners = array_map('intval', array_column($stmt->get_result()->fetch_all(MYSQLI_ASSOC), 'employee_id'));
} else {
  $prefill_date = $_GET['date'] ?? '';
  $form = [
    'customer_id' => 0, 'client_name' => '', 'client_phone' => '', 'location' => '',
    'job_date' => preg_match('/^\d{4}-\d{2}-\d{2}$/', $prefill_date) ? $prefill_date : date('Y-m-d'),
    'start_time' => '08:00', 'end_time' => '', 'due_date' => '', 'notes' => '', 'discount' => 0,
  ];
  $form_items = [];
  $form_cleaners = [];
  // Booking straight from a client's page pre-selects that client.
  $pre_client = sanitizeInt($_GET['client'] ?? 0);
  foreach ($customers as $c) {
    if ((int)$c['id'] === $pre_client) {
      $form['customer_id'] = (int)$c['id'];
      $form['client_name'] = $c['name'];
      $form['client_phone'] = $c['phone'] ?? '';
      $form['location'] = $c['location'] ?? '';
    }
  }
}

$js_data = [
  'services' => array_map(function ($s) { return ['id' => (int)$s['id'], 'name' => $s['name'], 'price' => (float)$s['default_price'], 'unit' => zccPriceUnitLabel($s['price_unit'])]; }, $services),
  'customers' => array_map(function ($c) { return ['id' => (int)$c['id'], 'name' => $c['name'], 'phone' => $c['phone'] ?? '', 'location' => $c['location'] ?? '']; }, $customers),
  'items' => array_map(function ($it) { return ['service_id' => (int)($it['service_id'] ?? 0), 'description' => (string)$it['description'], 'qty' => (float)$it['qty'], 'unit_price' => (float)$it['unit_price']]; }, $form_items),
  'jobId' => $edit_id,
];
?>
<div class="no-print" style="margin-bottom:16px;display:flex;gap:8px;flex-wrap:wrap">
  <a href="zcc.php" class="btn btn-outline btn-sm">&larr; ZCC</a>
  <?php if ($job): ?><a href="zcc_job.php?id=<?=$edit_id?>" class="btn btn-outline btn-sm">Back to <?=htmlspecialchars($job['invoice_number'])?></a><?php endif; ?>
</div>

<?php if ($errors): ?>
  <?=zccMsg('error', '<strong>Please fix this:</strong><br>' . implode('<br>', array_map('htmlspecialchars', $errors)))?>
<?php endif; ?>

<form method="POST" id="zcc-job-form" autocomplete="off">
<?=csrfInput()?>
<input type="hidden" name="id" value="<?=$edit_id?>">
<input type="hidden" name="customer_id" id="zcc-customer-id" value="<?=(int)$form['customer_id']?>">

<div class="zcc-form-grid">
  <div>
    <!-- CLIENT & SCHEDULE -->
    <div class="card" style="margin-bottom:16px">
      <div class="card-header"><span class="card-title">1 · Client &amp; Schedule</span></div>
      <div class="card-body">
        <div class="form-group" style="position:relative">
          <label class="form-label">Client *</label>
          <input type="text" name="client_name" id="zcc-client-name" class="form-control" value="<?=htmlspecialchars($form['client_name'])?>" placeholder="Start typing a client name, or type a new one" required/>
          <div id="zcc-client-results" class="zcc-dropdown"></div>
          <div id="zcc-client-hint" class="zcc-hint"></div>
        </div>
        <div class="form-row">
          <div class="form-group"><label class="form-label">Phone</label><input type="text" name="client_phone" id="zcc-client-phone" class="form-control" value="<?=htmlspecialchars($form['client_phone'] ?? '')?>" placeholder="+255 7xx xxx xxx"/></div>
          <div class="form-group"><label class="form-label">Location / Address</label><input type="text" name="location" id="zcc-location" class="form-control" value="<?=htmlspecialchars($form['location'] ?? '')?>" placeholder="e.g. Mikocheni, Plot 12"/></div>
        </div>
        <div class="form-row">
          <div class="form-group"><label class="form-label">Job Date *</label><input type="date" name="job_date" id="zcc-job-date" class="form-control" value="<?=htmlspecialchars($form['job_date'])?>" required/></div>
          <div class="form-group"><label class="form-label">Start</label><input type="time" name="start_time" id="zcc-start" class="form-control" value="<?=htmlspecialchars($form['start_time'] ?? '')?>"/></div>
          <div class="form-group"><label class="form-label">End</label><input type="time" name="end_time" id="zcc-end" class="form-control" value="<?=htmlspecialchars($form['end_time'] ?? '')?>"/></div>
        </div>
      </div>
    </div>

    <!-- SERVICES -->
    <div class="card" style="margin-bottom:16px">
      <div class="card-header"><span class="card-title">2 · Services &amp; Price</span></div>
      <div class="card-body">
        <div style="font-size:12px;color:var(--text2);margin-bottom:8px">Tap a service to add it — then type the price you agreed with the client.</div>
        <div class="zcc-chip-row" id="zcc-service-chips">
          <?php foreach ($services as $s): ?>
            <button type="button" class="zcc-chip" data-service="<?=$s['id']?>">+ <?=htmlspecialchars($s['name'])?></button>
          <?php endforeach; ?>
          <button type="button" class="zcc-chip zcc-chip-ghost" id="zcc-add-custom">+ Other (type it)</button>
        </div>
        <div class="zcc-lines-head"><span>Service / description</span><span>Qty</span><span>Price (TZS)</span><span>Amount</span><span></span></div>
        <div id="zcc-lines"></div>
        <div id="zcc-lines-empty" class="zcc-empty-line">No services yet — tap one above.</div>
      </div>
    </div>

    <div class="card">
      <div class="card-header"><span class="card-title">Notes</span></div>
      <div class="card-body">
        <textarea name="notes" class="form-control" rows="3" placeholder="Gate code, contact person, special instructions… (shown on the invoice)"><?=htmlspecialchars($form['notes'] ?? '')?></textarea>
      </div>
    </div>
  </div>

  <div>
    <!-- CLEANERS -->
    <div class="card" style="margin-bottom:16px">
      <div class="card-header"><span class="card-title">3 · Cleaners</span><a href="zcc_employees.php" class="btn btn-outline btn-sm">Manage</a></div>
      <div class="card-body">
        <?php if (!$cleaners): ?>
          <div class="zcc-empty-line" style="display:block">No cleaners yet. <a href="zcc_employees.php">Add cleaners</a> to assign them to jobs.</div>
        <?php endif; ?>
        <div id="zcc-cleaners">
          <?php foreach ($cleaners as $c):
            $checked = in_array((int)$c['id'], $form_cleaners, true);
            if ($c['status'] !== 'active' && !$checked) continue; ?>
          <label class="zcc-cleaner<?=$checked?' on':''?>" style="--c:<?=zccCleanerColor($c['id'])?>">
            <input type="checkbox" name="cleaners[]" value="<?=$c['id']?>" <?=$checked?'checked':''?>/>
            <span class="zcc-dot"></span>
            <span class="zcc-cleaner-name"><?=htmlspecialchars($c['name'])?></span>
            <span class="zcc-cleaner-busy" data-busy-for="<?=$c['id']?>"></span>
          </label>
          <?php endforeach; ?>
        </div>
      </div>
    </div>

    <!-- TOTALS -->
    <div class="card zcc-sticky">
      <div class="card-header"><span class="card-title">4 · Invoice Total</span></div>
      <div class="card-body">
        <div class="pos-totals">
          <div class="pos-total-row"><span>Subtotal</span><span id="zcc-subtotal">TZS 0</span></div>
          <div class="pos-total-row"><span>Discount (TZS)</span><input type="number" name="discount" id="zcc-discount" class="discount-input" value="<?=htmlspecialchars((string)$form['discount'])?>" min="0" step="any"/></div>
          <div class="pos-total-row grand"><span>TOTAL</span><span id="zcc-total">TZS 0</span></div>
        </div>
        <?php if ($job && (float)$job['amount_paid'] > 0): ?>
          <div style="font-size:12px;color:var(--text2);margin-top:8px">Already paid: <strong style="color:var(--success)"><?=tzs($job['amount_paid'])?></strong></div>
        <?php endif; ?>
        <div class="form-group" style="margin-top:12px"><label class="form-label">Payment due by (optional)</label><input type="date" name="due_date" class="form-control" value="<?=htmlspecialchars($form['due_date'] ?? '')?>"/></div>
        <button type="submit" class="pay-btn" style="width:100%;margin-top:6px"><?=$job ? 'Save Changes' : 'Book Job &amp; Create Invoice'?></button>
        <div style="font-size:11px;color:var(--text3);margin-top:8px;text-align:center">You can take payment and print the invoice / receipt on the next screen.</div>
      </div>
    </div>
  </div>
</div>
</form>

<script>window.ZCC_FORM = <?=json_encode($js_data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)?>;</script>

<?php
$extra_js = <<<'JS'
<style>
.zcc-form-grid{display:grid;grid-template-columns:minmax(0,1.7fr) minmax(280px,1fr);gap:16px;align-items:start}
@media(max-width:960px){.zcc-form-grid{grid-template-columns:1fr}}
.zcc-sticky{position:sticky;top:84px}
.zcc-dropdown{display:none;position:absolute;z-index:30;top:100%;left:0;right:0;max-height:240px;overflow-y:auto;background:var(--card-bg);border:1px solid var(--border);border-radius:10px;margin-top:4px;box-shadow:0 10px 24px rgba(0,0,0,0.4)}
.zcc-dropdown div{padding:9px 12px;cursor:pointer;font-size:13px;border-bottom:1px solid var(--border2)}
.zcc-dropdown div:hover,.zcc-dropdown div.active{background:var(--purple-light)}
.zcc-dropdown small{color:var(--text3);margin-left:6px}
.zcc-hint{font-size:11px;margin-top:5px;color:var(--text3);min-height:14px}
.zcc-hint.new{color:var(--warning)}
.zcc-hint.known{color:var(--success)}
.zcc-chip-row{display:flex;flex-wrap:wrap;gap:8px;margin-bottom:14px}
.zcc-chip{background:var(--bg3);border:1px solid var(--border);color:var(--text);border-radius:999px;padding:7px 13px;font-size:12px;cursor:pointer;transition:all .15s}
.zcc-chip:hover{border-color:var(--purple);background:var(--purple-light);transform:translateY(-1px)}
.zcc-chip-ghost{border-style:dashed;color:var(--text2)}
.zcc-lines-head,.zcc-line{display:grid;grid-template-columns:minmax(0,1fr) 70px 120px 110px 32px;gap:8px;align-items:center}
.zcc-lines-head{font-size:10px;text-transform:uppercase;letter-spacing:.08em;color:var(--text3);font-weight:700;padding:0 2px 6px}
.zcc-line{margin-bottom:8px;animation:zccIn .2s ease}
.zcc-line .form-control{padding:8px 10px}
.zcc-line-amount{font-weight:600;color:var(--text);font-size:13px;text-align:right}
.zcc-line-remove{background:none;border:none;color:var(--text3);font-size:16px;cursor:pointer;border-radius:6px;height:32px}
.zcc-line-remove:hover{color:var(--danger);background:rgba(239,68,68,0.1)}
.zcc-empty-line{font-size:12px;color:var(--text3);padding:14px;text-align:center;border:1px dashed var(--border);border-radius:10px}
@media(max-width:600px){.zcc-lines-head{display:none}.zcc-line{grid-template-columns:1fr 1fr;}.zcc-line input[name="item_desc[]"]{grid-column:1/-1}}
.zcc-cleaner{display:grid;grid-template-columns:auto auto 1fr;align-items:center;gap:10px;padding:10px 12px;border:1px solid var(--border2);border-radius:10px;margin-bottom:8px;cursor:pointer;transition:all .15s;background:var(--bg3)}
.zcc-cleaner input{width:16px;height:16px;accent-color:var(--c)}
.zcc-cleaner:hover{border-color:var(--c)}
.zcc-cleaner.on{border-color:var(--c);box-shadow:inset 3px 0 0 var(--c)}
.zcc-dot{width:10px;height:10px;border-radius:50%;background:var(--c)}
.zcc-cleaner-name{font-size:13px;font-weight:600;color:var(--text)}
.zcc-cleaner-busy{grid-column:1/-1;font-size:11px;color:var(--text3);display:none}
.zcc-cleaner-busy.show{display:block}
.zcc-cleaner-busy.clash{color:var(--danger)}
@keyframes zccIn{from{opacity:0;transform:translateY(-4px)}to{opacity:1;transform:none}}
</style>
<script>
(function(){
  const D = window.ZCC_FORM;
  const fmt = n => 'TZS ' + Math.round(+n || 0).toLocaleString();
  const esc = s => (s+'').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
  const linesEl = document.getElementById('zcc-lines');
  const emptyEl = document.getElementById('zcc-lines-empty');

  // ---------- Service lines ----------
  function addLine(it, focusPrice){
    const row = document.createElement('div');
    row.className = 'zcc-line';
    row.innerHTML = `
      <input type="hidden" name="item_service[]" value="${it.service_id||0}">
      <input type="text" name="item_desc[]" class="form-control" value="${esc(it.description||'')}" placeholder="What will be done" maxlength="255" required>
      <input type="number" name="item_qty[]" class="form-control" value="${it.qty||1}" min="0.01" step="any" required>
      <input type="number" name="item_price[]" class="form-control" value="${it.unit_price||''}" min="0" step="any" placeholder="0" required>
      <div class="zcc-line-amount">TZS 0</div>
      <button type="button" class="zcc-line-remove" title="Remove">✕</button>`;
    row.querySelector('.zcc-line-remove').onclick = () => { row.remove(); recalc(); };
    row.querySelectorAll('input').forEach(i => i.addEventListener('input', recalc));
    linesEl.appendChild(row);
    recalc();
    const target = focusPrice ? row.querySelector('input[name="item_price[]"]') : row.querySelector('input[name="item_desc[]"]');
    if (focusPrice !== null) target.focus();
    if (focusPrice) target.select();
  }

  function recalc(){
    let sub = 0;
    linesEl.querySelectorAll('.zcc-line').forEach(r => {
      const q = +r.querySelector('input[name="item_qty[]"]').value || 0;
      const p = +r.querySelector('input[name="item_price[]"]').value || 0;
      r.querySelector('.zcc-line-amount').textContent = fmt(q*p);
      sub += q*p;
    });
    const discEl = document.getElementById('zcc-discount');
    let disc = Math.max(0, +discEl.value || 0);
    if (disc > sub) disc = sub;
    document.getElementById('zcc-subtotal').textContent = fmt(sub);
    document.getElementById('zcc-total').textContent = fmt(sub - disc);
    emptyEl.style.display = linesEl.children.length ? 'none' : 'block';
  }
  document.getElementById('zcc-discount').addEventListener('input', recalc);

  document.querySelectorAll('#zcc-service-chips [data-service]').forEach(btn => {
    btn.addEventListener('click', () => {
      const s = D.services.find(x => x.id === +btn.dataset.service);
      if (!s) return;
      addLine({service_id: s.id, description: s.name, qty: 1, unit_price: s.price || ''}, true);
      showToast(s.name + ' added — type the price', 'info');
    });
  });
  document.getElementById('zcc-add-custom').addEventListener('click', () => addLine({service_id:0, description:'', qty:1, unit_price:''}, false));

  if (D.items.length) D.items.forEach(it => addLine(it, null)); else recalc();

  // ---------- Client search ----------
  const nameEl = document.getElementById('zcc-client-name');
  const idEl = document.getElementById('zcc-customer-id');
  const phoneEl = document.getElementById('zcc-client-phone');
  const locEl = document.getElementById('zcc-location');
  const resEl = document.getElementById('zcc-client-results');
  const hintEl = document.getElementById('zcc-client-hint');

  function updateHint(){
    const v = nameEl.value.trim();
    if (!v) { hintEl.textContent = ''; hintEl.className = 'zcc-hint'; return; }
    if (+idEl.value) { hintEl.textContent = '✓ Existing client'; hintEl.className = 'zcc-hint known'; return; }
    const exact = D.customers.find(c => c.name.toLowerCase() === v.toLowerCase());
    if (exact) { hintEl.textContent = '✓ Existing client'; hintEl.className = 'zcc-hint known'; return; }
    hintEl.textContent = '★ New client — will be saved to your Clients list automatically';
    hintEl.className = 'zcc-hint new';
  }

  function pick(c){
    idEl.value = c.id;
    nameEl.value = c.name;
    if (c.phone) phoneEl.value = c.phone;
    if (c.location) locEl.value = c.location;
    resEl.style.display = 'none';
    updateHint();
  }

  function showResults(){
    const q = nameEl.value.trim().toLowerCase();
    const list = (q ? D.customers.filter(c => c.name.toLowerCase().includes(q) || (c.phone||'').includes(q)) : D.customers).slice(0, 40);
    if (!list.length) { resEl.style.display = 'none'; return; }
    resEl.innerHTML = list.map(c => `<div data-id="${c.id}">${esc(c.name)}<small>${esc([c.phone, c.location].filter(Boolean).join(' · '))}</small></div>`).join('');
    resEl.querySelectorAll('div').forEach(d => d.addEventListener('mousedown', e => { e.preventDefault(); pick(D.customers.find(c => c.id === +d.dataset.id)); }));
    resEl.style.display = 'block';
  }

  nameEl.addEventListener('input', () => { idEl.value = 0; showResults(); updateHint(); });
  nameEl.addEventListener('focus', showResults);
  nameEl.addEventListener('blur', () => setTimeout(() => resEl.style.display = 'none', 120));
  updateHint();

  // ---------- Cleaner availability ----------
  const dateEl = document.getElementById('zcc-job-date');
  const startEl = document.getElementById('zcc-start');
  const endEl = document.getElementById('zcc-end');
  let busy = {};

  document.querySelectorAll('.zcc-cleaner input').forEach(cb => cb.addEventListener('change', () => {
    cb.closest('.zcc-cleaner').classList.toggle('on', cb.checked);
    renderBusy();
  }));

  function overlaps(a1, a2, b1, b2){
    // No times = could be any time of day, so treat as a possible clash.
    if (!a1 || !b1) return true;
    const ae = a2 || '23:59', be = b2 || '23:59';
    return a1 < be && b1 < ae;
  }

  function renderBusy(){
    document.querySelectorAll('[data-busy-for]').forEach(el => {
      const jobs = busy[el.dataset.busyFor] || [];
      if (!jobs.length) { el.className = 'zcc-cleaner-busy'; el.textContent = ''; return; }
      const clash = jobs.some(j => overlaps(startEl.value, endEl.value, j.start, j.end));
      const checked = el.closest('.zcc-cleaner').querySelector('input').checked;
      el.innerHTML = (clash && checked ? '⚠ Double-booked: ' : 'Also booked: ') + jobs.map(j => `${j.start ? j.start + (j.end ? '–' + j.end : '') : 'any time'} @ ${esc(j.client)}`).join(', ');
      el.className = 'zcc-cleaner-busy show' + (clash && checked ? ' clash' : '');
    });
  }

  function loadBusy(){
    if (!dateEl.value) return;
    fetch(appUrl('api/zcc_busy.php') + '?date=' + encodeURIComponent(dateEl.value) + '&exclude=' + (D.jobId || 0))
      .then(r => r.json()).then(d => { busy = d.success ? d.busy : {}; renderBusy(); })
      .catch(() => {});
  }
  dateEl.addEventListener('change', loadBusy);
  startEl.addEventListener('change', renderBusy);
  endEl.addEventListener('change', renderBusy);
  loadBusy();

  // ---------- Submit guard ----------
  // Registered before main.js's DOMContentLoaded handler, so stopping here
  // also stops it from greying out the button when we block the submit.
  const formEl = document.getElementById('zcc-job-form');
  formEl.addEventListener('submit', e => {
    const block = () => { e.preventDefault(); e.stopImmediatePropagation(); };
    if (!linesEl.children.length) { block(); showToast('Add at least one service', 'error'); return; }
    if (document.querySelector('.zcc-cleaner-busy.clash') && !confirm('One or more cleaners are already booked at this time. Save anyway?')) { block(); }
  });
})();
</script>
JS;
require_once 'includes/footer.php';
?>
