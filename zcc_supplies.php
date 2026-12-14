<?php
$page_title = 'ZCC — Supplies';
$content_class = 'content premium-content';
require_once 'includes/header.php';
requirePrivilege('zcc');
require_once 'includes/zcc_helpers.php';
$is_admin = ($_SESSION['user_role'] ?? '') === 'admin';

$supply_units = ['pc' => 'Pieces (pc)', 'bottle' => 'Bottles', 'litre' => 'Litres', 'kg' => 'Kilograms (kg)', 'ctns' => 'Cartons (ctns)', 'pack' => 'Packs'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  requireCsrfToken();
  $action = $_POST['action'] ?? '';
  $msg = '';

  if ($action === 'add' || $action === 'edit') {
    if (!$is_admin) {
      $msg = zccMsg('error', 'Only an admin can add or edit supplies.');
    } else {
      $name = sanitizeString($_POST['name'] ?? '', 200);
      $source = ($_POST['source'] ?? '') === 'z_series' ? 'z_series' : 'other';
      $unit = array_key_exists($_POST['unit'] ?? '', $supply_units) ? $_POST['unit'] : 'pc';
      $cost = max(0, sanitizeFloat($_POST['cost_price'] ?? 0));
      $threshold = max(0, sanitizeFloat($_POST['low_stock_threshold'] ?? 0));
      if ($name === '') {
        $msg = zccMsg('error', 'Name is required.');
      } elseif ($action === 'add') {
        $stock = max(0, sanitizeFloat($_POST['stock'] ?? 0));
        $conn->begin_transaction();
        $stmt = $conn->prepare("INSERT INTO zcc_supplies (name, source, unit, cost_price, stock, low_stock_threshold) VALUES (?,?,?,?,?,?)");
        $stmt->bind_param('sssddd', $name, $source, $unit, $cost, $stock, $threshold);
        $stmt->execute();
        $sid = $conn->insert_id;
        if ($stock > 0) {
          $uid = $_SESSION['user_id'];
          $stmt = $conn->prepare("INSERT INTO zcc_supply_movements (supply_id, type, qty, unit_cost, note, recorded_by) VALUES (?, 'restock', ?, ?, 'Opening stock', ?)");
          $stmt->bind_param('iddi', $sid, $stock, $cost, $uid);
          $stmt->execute();
        }
        $conn->commit();
        logActivity($conn, "ZCC supply added: $name", 'system');
        $msg = zccMsg('success', 'Supply added!');
      } else {
        $id = sanitizeInt($_POST['id'] ?? 0);
        $status = ($_POST['status'] ?? '') === 'inactive' ? 'inactive' : 'active';
        $stmt = $conn->prepare("UPDATE zcc_supplies SET name=?, source=?, unit=?, cost_price=?, low_stock_threshold=?, status=? WHERE id=?");
        $stmt->bind_param('sssddsi', $name, $source, $unit, $cost, $threshold, $status, $id);
        $stmt->execute();
        logActivity($conn, "ZCC supply updated: $name", 'system');
        $msg = zccMsg('success', 'Supply updated!');
      }
    }
  }

  if ($action === 'restock') {
    $id = sanitizeInt($_POST['id'] ?? 0);
    $qty = round(sanitizeFloat($_POST['qty'] ?? 0), 2);
    $cost = sanitizeFloat($_POST['unit_cost'] ?? -1);
    $note = sanitizeString($_POST['note'] ?? '', 255);
    $stmt = $conn->prepare("SELECT name, cost_price FROM zcc_supplies WHERE id = ?");
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $s = $stmt->get_result()->fetch_assoc();
    if (!$s || $qty <= 0) {
      $msg = zccMsg('error', 'Enter a quantity greater than zero.');
    } else {
      if ($cost < 0) $cost = (float)$s['cost_price'];
      $uid = $_SESSION['user_id'];
      $conn->begin_transaction();
      $stmt = $conn->prepare("INSERT INTO zcc_supply_movements (supply_id, type, qty, unit_cost, note, recorded_by) VALUES (?, 'restock', ?, ?, ?, ?)");
      $stmt->bind_param('iddsi', $id, $qty, $cost, $note, $uid);
      $stmt->execute();
      // Latest purchase price becomes the cost used for future job usage.
      $stmt = $conn->prepare("UPDATE zcc_supplies SET stock = stock + ?, cost_price = ? WHERE id = ?");
      $stmt->bind_param('ddi', $qty, $cost, $id);
      $stmt->execute();
      $conn->commit();
      logActivity($conn, "ZCC supply restocked: {$s['name']} +$qty", 'system');
      $msg = zccMsg('success', htmlspecialchars($s['name']) . ' restocked (+' . rtrim(rtrim(number_format($qty, 2), '0'), '.') . ').');
    }
  }

  $_SESSION['zcc_supplies_flash'] = $msg;
  header('Location: zcc_supplies.php');
  exit;
}

$msg = zccTakeFlash('zcc_supplies_flash');
$supplies = $conn->query("SELECT s.*, (SELECT COALESCE(SUM(m.qty),0) FROM zcc_supply_movements m WHERE m.supply_id = s.id AND m.type='usage' AND m.created_at >= DATE_FORMAT(CURDATE(),'%Y-%m-01')) AS used_month FROM zcc_supplies s ORDER BY s.status='active' DESC, s.source='z_series' DESC, s.name")->fetch_all(MYSQLI_ASSOC);
$movements = $conn->query("SELECT m.*, s.name, s.unit, j.invoice_number, j.client_name, u.name AS by_name FROM zcc_supply_movements m JOIN zcc_supplies s ON s.id = m.supply_id LEFT JOIN zcc_jobs j ON j.id = m.job_id LEFT JOIN users u ON u.id = m.recorded_by ORDER BY m.created_at DESC, m.id DESC LIMIT 40")->fetch_all(MYSQLI_ASSOC);

$stock_value = 0; $low = 0;
foreach ($supplies as $s) {
  if ($s['status'] !== 'active') continue;
  $stock_value += $s['stock'] * $s['cost_price'];
  if ($s['stock'] <= $s['low_stock_threshold']) $low++;
}
$used_cost_month = (float)$conn->query("SELECT COALESCE(SUM(qty*unit_cost),0) AS v FROM zcc_supply_movements WHERE type='usage' AND created_at >= DATE_FORMAT(CURDATE(),'%Y-%m-01')")->fetch_assoc()['v'];
$n = function ($q) { return rtrim(rtrim(number_format($q, 2), '0'), '.'); };
?>
<?=zccBackLink()?>

<div class="stats-grid">
  <div class="stat-card purple"><div class="stat-label">Products in Stock</div><div class="stat-value"><?=count(array_filter($supplies, fn($s) => $s['status'] === 'active'))?></div></div>
  <div class="stat-card <?=$low ? 'red' : 'green'?>"><div class="stat-label">Running Low</div><div class="stat-value"><?=$low?></div><div class="stat-sub"><?=$low ? 'Restock soon' : 'All good'?></div></div>
  <?php if ($is_admin): ?>
  <div class="stat-card blue"><div class="stat-label">Stock Value</div><div class="stat-value"><?=tzs($stock_value)?></div></div>
  <div class="stat-card amber"><div class="stat-label">Used This Month</div><div class="stat-value"><?=tzs($used_cost_month)?></div><div class="stat-sub">Cost of supplies on jobs</div></div>
  <?php endif; ?>
</div>

<?=$msg?>

<div class="card" style="margin-bottom:16px">
  <div class="card-header">
    <span class="card-title">Cleaning Supplies</span>
    <?php if ($is_admin): ?><button type="button" class="btn btn-primary btn-sm" onclick="openModal('add-supply-modal')">+ Add Supply</button><?php endif; ?>
  </div>
  <div class="card-body" style="padding-bottom:0;font-size:12px;color:var(--text2)">Restock here when you buy products. Record what each job uses on the job's page — that's how each job's real cost is worked out.</div>
  <div class="table-wrap"><table>
    <thead><tr><th>Product</th><th>Type</th><th>In Stock</th><th>Used (month)</th><?php if ($is_admin): ?><th>Cost / unit</th><?php endif; ?><th></th></tr></thead>
    <tbody>
    <?php foreach ($supplies as $s):
      $is_low = $s['status'] === 'active' && $s['stock'] <= $s['low_stock_threshold']; ?>
      <tr<?=$s['status'] !== 'active' ? ' style="opacity:.55"' : ''?>>
        <td class="td-bold"><?=htmlspecialchars($s['name'])?><?=$s['status'] !== 'active' ? ' <span class="badge badge-danger">Inactive</span>' : ''?></td>
        <td><?=$s['source'] === 'z_series' ? '<span class="badge badge-purple">Z Series</span>' : '<span class="badge badge-info">Other</span>'?></td>
        <td><span style="color:<?=$is_low ? 'var(--danger)' : 'var(--text)'?>;font-weight:700"><?=$n($s['stock'])?></span> <span class="text-muted"><?=htmlspecialchars($supply_units[$s['unit']] ?? $s['unit'])?></span><?=$is_low ? ' <span class="badge badge-danger">Low</span>' : ''?></td>
        <td class="text-muted"><?=$n($s['used_month'])?></td>
        <?php if ($is_admin): ?><td><?=tzs($s['cost_price'])?></td><?php endif; ?>
        <td style="white-space:nowrap">
          <?php if ($s['status'] === 'active'): ?><button type="button" class="btn btn-success btn-sm" onclick='zccRestock(<?=json_encode(['id' => (int)$s['id'], 'name' => $s['name'], 'cost' => (float)$s['cost_price']], JSON_HEX_APOS | JSON_HEX_QUOT)?>)'>+ Restock</button><?php endif; ?>
          <?php if ($is_admin): ?><button type="button" class="btn btn-outline btn-sm" onclick='zccEditSupply(<?=json_encode($s, JSON_HEX_APOS | JSON_HEX_QUOT)?>)'>Edit</button><?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
    <?php if (!$supplies): ?><tr><td colspan="6"><div class="empty-state" style="padding:30px"><div class="empty-state-icon">🧴</div><div class="empty-state-title">No supplies yet</div><div class="empty-state-sub"><?=$is_admin ? 'Add the Z Series and other products the cleaners use.' : 'Ask an admin to add the cleaning products.'?></div></div></td></tr><?php endif; ?>
    </tbody>
  </table></div>
</div>

<div class="card">
  <div class="card-header"><span class="card-title">Recent Stock Movements</span></div>
  <div class="table-wrap"><table>
    <thead><tr><th>When</th><th>Product</th><th>Movement</th><th>Job</th><th>By</th></tr></thead>
    <tbody>
    <?php foreach ($movements as $m): ?>
      <tr>
        <td class="text-muted"><?=date('d M H:i', strtotime($m['created_at']))?></td>
        <td class="td-bold"><?=htmlspecialchars($m['name'])?></td>
        <td><?=$m['type'] === 'restock' ? '<span style="color:var(--success)">+' . $n($m['qty']) . '</span> restock' : '<span style="color:var(--danger)">−' . $n($m['qty']) . '</span> used'?><?=$m['note'] ? '<div style="font-size:11px;color:var(--text3)">' . htmlspecialchars($m['note']) . '</div>' : ''?></td>
        <td><?=$m['job_id'] ? '<a href="zcc_job.php?id=' . (int)$m['job_id'] . '">' . htmlspecialchars($m['invoice_number']) . '</a> <span class="text-muted">' . htmlspecialchars($m['client_name']) . '</span>' : '—'?></td>
        <td class="text-muted"><?=htmlspecialchars($m['by_name'] ?? '—')?></td>
      </tr>
    <?php endforeach; ?>
    <?php if (!$movements): ?><tr><td colspan="5" style="text-align:center;padding:20px;color:var(--text3)">No movements yet.</td></tr><?php endif; ?>
    </tbody>
  </table></div>
</div>

<!-- Restock Modal -->
<div class="modal-overlay" id="restock-modal" data-dismiss="true"><div class="modal" style="width:400px"><div class="modal-header"><span class="modal-title">Restock <span id="rs-name"></span></span><button class="modal-close" onclick="closeModal('restock-modal')">&#x2715;</button></div>
<form method="POST"><input type="hidden" name="action" value="restock"><input type="hidden" name="id" id="rs-id"><?=csrfInput()?><div class="modal-body">
<div class="form-row">
<div class="form-group"><label class="form-label">Quantity bought *</label><input type="number" name="qty" id="rs-qty" class="form-control" min="0.01" step="any" required/></div>
<div class="form-group"><label class="form-label">Cost per unit (TZS)</label><input type="number" name="unit_cost" id="rs-cost" class="form-control" min="0" step="any"/></div>
</div>
<div class="form-group"><label class="form-label">Note (optional)</label><input name="note" class="form-control" maxlength="255" placeholder="e.g. Bought from Z Series shop"/></div>
</div><div class="modal-footer"><button type="button" class="btn btn-outline" onclick="closeModal('restock-modal')">Cancel</button><button type="submit" class="btn btn-success">Add to Stock</button></div></form></div></div>

<?php if ($is_admin): ?>
<?php $unit_opts = ''; foreach ($supply_units as $k => $l) $unit_opts .= '<option value="' . $k . '">' . $l . '</option>'; ?>
<div class="modal-overlay" id="add-supply-modal" data-dismiss="true"><div class="modal"><div class="modal-header"><span class="modal-title">Add Supply</span><button class="modal-close" onclick="closeModal('add-supply-modal')">&#x2715;</button></div>
<form method="POST"><input type="hidden" name="action" value="add"><?=csrfInput()?><div class="modal-body">
<div class="form-group"><label class="form-label">Type</label>
  <div class="pay-methods">
    <label class="pay-method active"><input type="radio" name="source" value="z_series" checked hidden onchange="zccSourceChanged(this)">Z Series product</label>
    <label class="pay-method"><input type="radio" name="source" value="other" hidden onchange="zccSourceChanged(this)">Other product</label>
  </div>
</div>
<div class="form-group"><label class="form-label">Name *</label>
  <input name="name" id="as-name" class="form-control" list="zcc-zseries-list" placeholder="Pick or type a product" required/>
  <datalist id="zcc-zseries-list"><?php foreach (PRODUCT_CATALOG as $p): ?><option value="<?=htmlspecialchars($p)?>"><?php endforeach; ?></datalist>
</div>
<div class="form-row">
<div class="form-group"><label class="form-label">Unit</label><select name="unit" class="form-control"><?=$unit_opts?></select></div>
<div class="form-group"><label class="form-label">Opening Stock</label><input type="number" name="stock" class="form-control" value="0" min="0" step="any"/></div>
</div>
<div class="form-row">
<div class="form-group"><label class="form-label">Cost per unit (TZS)</label><input type="number" name="cost_price" class="form-control" value="0" min="0" step="any"/></div>
<div class="form-group"><label class="form-label">Warn me below</label><input type="number" name="low_stock_threshold" class="form-control" value="2" min="0" step="any"/></div>
</div>
</div><div class="modal-footer"><button type="button" class="btn btn-outline" onclick="closeModal('add-supply-modal')">Cancel</button><button type="submit" class="btn btn-primary">Add Supply</button></div></form></div></div>

<div class="modal-overlay" id="edit-supply-modal" data-dismiss="true"><div class="modal"><div class="modal-header"><span class="modal-title">Edit Supply</span><button class="modal-close" onclick="closeModal('edit-supply-modal')">&#x2715;</button></div>
<form method="POST"><input type="hidden" name="action" value="edit"><input type="hidden" name="id" id="ed-id"><?=csrfInput()?><div class="modal-body">
<div class="form-group"><label class="form-label">Name *</label><input name="name" id="ed-name" class="form-control" required/></div>
<div class="form-row">
<div class="form-group"><label class="form-label">Type</label><select name="source" id="ed-source" class="form-control"><option value="z_series">Z Series product</option><option value="other">Other product</option></select></div>
<div class="form-group"><label class="form-label">Unit</label><select name="unit" id="ed-unit" class="form-control"><?=$unit_opts?></select></div>
</div>
<div class="form-row">
<div class="form-group"><label class="form-label">Cost per unit (TZS)</label><input type="number" name="cost_price" id="ed-cost" class="form-control" min="0" step="any"/></div>
<div class="form-group"><label class="form-label">Warn me below</label><input type="number" name="low_stock_threshold" id="ed-thr" class="form-control" min="0" step="any"/></div>
</div>
<div class="form-group"><label class="form-label">Status</label><select name="status" id="ed-status" class="form-control"><option value="active">Active</option><option value="inactive">Inactive</option></select></div>
<div style="font-size:11px;color:var(--text3)">To change the quantity, use <strong>Restock</strong> (adds) or record usage on a job (removes).</div>
</div><div class="modal-footer"><button type="button" class="btn btn-outline" onclick="closeModal('edit-supply-modal')">Cancel</button><button type="submit" class="btn btn-primary">Save Changes</button></div></form></div></div>
<?php endif; ?>

<?php
$extra_js = <<<'JS'
<style>.pay-methods label.pay-method{cursor:pointer;text-align:center}</style>
<script>
function zccRestock(s){
  document.getElementById('rs-id').value = s.id;
  document.getElementById('rs-name').textContent = s.name;
  document.getElementById('rs-cost').value = s.cost;
  document.getElementById('rs-qty').value = '';
  openModal('restock-modal');
  setTimeout(() => document.getElementById('rs-qty').focus(), 50);
}
function zccEditSupply(s){
  document.getElementById('ed-id').value = s.id;
  document.getElementById('ed-name').value = s.name;
  document.getElementById('ed-source').value = s.source;
  document.getElementById('ed-unit').value = s.unit;
  document.getElementById('ed-cost').value = s.cost_price;
  document.getElementById('ed-thr').value = s.low_stock_threshold;
  document.getElementById('ed-status').value = s.status;
  openModal('edit-supply-modal');
}
function zccSourceChanged(r){
  document.querySelectorAll('#add-supply-modal .pay-method').forEach(l => l.classList.toggle('active', l.querySelector('input').checked));
  // Z Series → suggest the Z Series catalog; Other → free typing.
  document.getElementById('as-name').setAttribute('list', r.value === 'z_series' ? 'zcc-zseries-list' : '');
}
</script>
JS;
require_once 'includes/footer.php';
?>
