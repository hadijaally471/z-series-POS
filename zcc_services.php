<?php
$page_title = 'ZCC — Services';
$content_class = 'content premium-content';
require_once 'includes/header.php';
requirePrivilege('zcc');
require_once 'includes/zcc_helpers.php';
$is_admin = ($_SESSION['user_role'] ?? '') === 'admin';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  requireCsrfToken();
  $action = $_POST['action'] ?? '';
  $msg = '';
  if (!$is_admin) {
    $msg = zccMsg('error', 'Only an admin can change services.');
  } elseif ($action === 'add' || $action === 'edit') {
    $name = sanitizeString($_POST['name'] ?? '', 150);
    $desc = sanitizeString($_POST['description'] ?? '', 500);
    $price = max(0, sanitizeFloat($_POST['default_price'] ?? 0));
    $unit = array_key_exists($_POST['price_unit'] ?? '', ZCC_PRICE_UNITS) ? $_POST['price_unit'] : 'job';
    if ($name === '') {
      $msg = zccMsg('error', 'Service name is required.');
    } elseif ($action === 'add') {
      $stmt = $conn->prepare("INSERT INTO zcc_services (name, description, default_price, price_unit) VALUES (?,?,?,?)");
      $stmt->bind_param('ssds', $name, $desc, $price, $unit);
      $stmt->execute();
      logActivity($conn, "ZCC service added: $name", 'system');
      $msg = zccMsg('success', 'Service added!');
    } else {
      $id = sanitizeInt($_POST['id'] ?? 0);
      $status = ($_POST['status'] ?? '') === 'inactive' ? 'inactive' : 'active';
      $stmt = $conn->prepare("UPDATE zcc_services SET name=?, description=?, default_price=?, price_unit=?, status=? WHERE id=?");
      $stmt->bind_param('ssdssi', $name, $desc, $price, $unit, $status, $id);
      $stmt->execute();
      logActivity($conn, "ZCC service updated: $name", 'system');
      $msg = zccMsg('success', 'Service updated!');
    }
  }
  $_SESSION['zcc_services_flash'] = $msg;
  header('Location: zcc_services.php');
  exit;
}

$msg = zccTakeFlash('zcc_services_flash');
$services = $conn->query("SELECT s.*, (SELECT COUNT(DISTINCT i.job_id) FROM zcc_job_items i JOIN zcc_jobs j ON j.id = i.job_id WHERE i.service_id = s.id AND j.status <> 'cancelled') AS times_used,
  (SELECT COALESCE(SUM(i.total),0) FROM zcc_job_items i JOIN zcc_jobs j ON j.id = i.job_id WHERE i.service_id = s.id AND j.status <> 'cancelled') AS revenue
  FROM zcc_services s ORDER BY s.status='active' DESC, s.name")->fetch_all(MYSQLI_ASSOC);
$unit_options = function ($sel) {
  $o = '';
  foreach (ZCC_PRICE_UNITS as $k => $l) $o .= '<option value="' . $k . '"' . ($k === $sel ? ' selected' : '') . '>' . htmlspecialchars($l) . '</option>';
  return $o;
};
?>
<?=zccBackLink()?>
<?=$msg?>

<div class="card">
  <div class="card-header">
    <span class="card-title">Services &amp; Price List</span>
    <?php if ($is_admin): ?><button type="button" class="btn btn-primary btn-sm" onclick="openModal('add-service-modal')">+ Add Service</button><?php endif; ?>
  </div>
  <div class="card-body" style="padding-bottom:0;font-size:12px;color:var(--text2)">Prices here are only <strong>suggestions</strong> that fill in when you add the service to a job — you can always type a different price on each job.</div>
  <div class="table-wrap"><table>
    <thead><tr><th>Service</th><th>Suggested Price</th><th>Jobs</th><th>Revenue</th><th>Status</th><?php if ($is_admin): ?><th></th><?php endif; ?></tr></thead>
    <tbody>
    <?php foreach ($services as $s): ?>
      <tr<?=$s['status'] !== 'active' ? ' style="opacity:.55"' : ''?>>
        <td><span class="td-bold"><?=htmlspecialchars($s['name'])?></span><?php if ($s['description']): ?><div style="font-size:11px;color:var(--text3)"><?=htmlspecialchars($s['description'])?></div><?php endif; ?></td>
        <td><?=(float)$s['default_price'] > 0 ? tzs($s['default_price']) . ' <span class="text-muted" style="font-size:11px">' . htmlspecialchars(zccPriceUnitLabel($s['price_unit'])) . '</span>' : '<span class="text-muted">Agree per job</span>'?></td>
        <td><?=(int)$s['times_used']?></td>
        <td class="text-success"><?=tzs($s['revenue'])?></td>
        <td><span class="badge badge-<?=$s['status'] === 'active' ? 'success' : 'danger'?>"><?=ucfirst($s['status'])?></span></td>
        <?php if ($is_admin): ?><td><button type="button" class="btn btn-outline btn-sm" onclick='zccEditService(<?=json_encode($s, JSON_HEX_APOS | JSON_HEX_QUOT)?>)'>Edit</button></td><?php endif; ?>
      </tr>
    <?php endforeach; ?>
    <?php if (!$services): ?><tr><td colspan="6" style="text-align:center;padding:24px;color:var(--text3)">No services yet.</td></tr><?php endif; ?>
    </tbody>
  </table></div>
</div>

<?php if ($is_admin): ?>
<div class="modal-overlay" id="add-service-modal" data-dismiss="true"><div class="modal"><div class="modal-header"><span class="modal-title">Add Service</span><button class="modal-close" onclick="closeModal('add-service-modal')">&#x2715;</button></div>
<form method="POST"><input type="hidden" name="action" value="add"><?=csrfInput()?><div class="modal-body">
<div class="form-group"><label class="form-label">Service Name *</label><input name="name" class="form-control" placeholder="e.g. Window Cleaning" required/></div>
<div class="form-group"><label class="form-label">Description</label><input name="description" class="form-control" placeholder="Short note (optional)"/></div>
<div class="form-row">
<div class="form-group"><label class="form-label">Suggested Price (TZS)</label><input type="number" name="default_price" class="form-control" min="0" step="any" value="0"/></div>
<div class="form-group"><label class="form-label">Charged</label><select name="price_unit" class="form-control"><?=$unit_options('job')?></select></div>
</div>
</div><div class="modal-footer"><button type="button" class="btn btn-outline" onclick="closeModal('add-service-modal')">Cancel</button><button type="submit" class="btn btn-primary">Add Service</button></div></form></div></div>

<div class="modal-overlay" id="edit-service-modal" data-dismiss="true"><div class="modal"><div class="modal-header"><span class="modal-title">Edit Service</span><button class="modal-close" onclick="closeModal('edit-service-modal')">&#x2715;</button></div>
<form method="POST"><input type="hidden" name="action" value="edit"><input type="hidden" name="id" id="es-id"><?=csrfInput()?><div class="modal-body">
<div class="form-group"><label class="form-label">Service Name *</label><input name="name" id="es-name" class="form-control" required/></div>
<div class="form-group"><label class="form-label">Description</label><input name="description" id="es-desc" class="form-control"/></div>
<div class="form-row">
<div class="form-group"><label class="form-label">Suggested Price (TZS)</label><input type="number" name="default_price" id="es-price" class="form-control" min="0" step="any"/></div>
<div class="form-group"><label class="form-label">Charged</label><select name="price_unit" id="es-unit" class="form-control"><?=$unit_options('job')?></select></div>
</div>
<div class="form-group"><label class="form-label">Status</label><select name="status" id="es-status" class="form-control"><option value="active">Active</option><option value="inactive">Inactive (hidden from new jobs)</option></select></div>
</div><div class="modal-footer"><button type="button" class="btn btn-outline" onclick="closeModal('edit-service-modal')">Cancel</button><button type="submit" class="btn btn-primary">Save Changes</button></div></form></div></div>
<?php endif; ?>

<?php
$extra_js = <<<'JS'
<script>
function zccEditService(s){
  document.getElementById('es-id').value = s.id;
  document.getElementById('es-name').value = s.name;
  document.getElementById('es-desc').value = s.description || '';
  document.getElementById('es-price').value = s.default_price;
  document.getElementById('es-unit').value = s.price_unit;
  document.getElementById('es-status').value = s.status;
  openModal('edit-service-modal');
}
</script>
JS;
require_once 'includes/footer.php';
?>
