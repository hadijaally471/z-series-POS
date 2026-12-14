<?php
$page_title = 'ZCC — Clients';
$content_class = 'content premium-content';
require_once 'includes/header.php';
requirePrivilege('zcc');
require_once 'includes/zcc_helpers.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  requireCsrfToken();
  $action = $_POST['action'] ?? '';
  $msg = '';
  $back = 'zcc_customers.php';
  $name = sanitizeString($_POST['name'] ?? '', 150);
  $phone = sanitizeString($_POST['phone'] ?? '', 30);
  $location = sanitizeString($_POST['location'] ?? '', 200);
  $notes = sanitizeString($_POST['notes'] ?? '', 500);
  if ($action === 'add' || $action === 'edit') {
    if ($name === '') {
      $msg = zccMsg('error', 'Client name is required.');
    } elseif ($action === 'add') {
      $stmt = $conn->prepare("INSERT INTO zcc_customers (name, phone, location, notes) VALUES (?,?,?,?)");
      $stmt->bind_param('ssss', $name, $phone, $location, $notes);
      $stmt->execute();
      logActivity($conn, "ZCC client added: $name", 'system');
      $msg = zccMsg('success', 'Client added!');
      $back = 'zcc_customers.php?client=' . $conn->insert_id;
    } else {
      $id = sanitizeInt($_POST['id'] ?? 0);
      $status = ($_POST['status'] ?? '') === 'inactive' ? 'inactive' : 'active';
      $stmt = $conn->prepare("UPDATE zcc_customers SET name=?, phone=?, location=?, notes=?, status=? WHERE id=?");
      $stmt->bind_param('sssssi', $name, $phone, $location, $notes, $status, $id);
      $stmt->execute();
      logActivity($conn, "ZCC client updated: $name", 'system');
      $msg = zccMsg('success', 'Client updated!');
      $back = 'zcc_customers.php?client=' . $id;
    }
  }
  $_SESSION['zcc_customers_flash'] = $msg;
  header('Location: ' . $back);
  exit;
}

$msg = zccTakeFlash('zcc_customers_flash');
$clients = $conn->query("SELECT c.*,
    COUNT(j.id) AS jobs,
    COALESCE(SUM(j.total),0) AS billed,
    COALESCE(SUM(GREATEST(j.total - j.amount_paid, 0)),0) AS owes,
    MAX(CASE WHEN j.job_date <= CURDATE() THEN j.job_date END) AS last_job,
    MIN(CASE WHEN j.job_date >= CURDATE() AND j.status IN ('scheduled','in_progress') THEN j.job_date END) AS next_job
  FROM zcc_customers c LEFT JOIN zcc_jobs j ON j.customer_id = c.id AND j.status <> 'cancelled'
  GROUP BY c.id ORDER BY c.status='active' DESC, c.name")->fetch_all(MYSQLI_ASSOC);

$sel_id = sanitizeInt($_GET['client'] ?? 0);
$sel = null;
foreach ($clients as $c) if ((int)$c['id'] === $sel_id) $sel = $c;
$sel_jobs = [];
if ($sel) {
  $stmt = $conn->prepare("SELECT * FROM zcc_jobs WHERE customer_id = ? ORDER BY job_date DESC LIMIT 50");
  $stmt->bind_param('i', $sel_id);
  $stmt->execute();
  $sel_jobs = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
}
$wa = function ($phone) {
  $p = preg_replace('/\D+/', '', (string)$phone);
  if (strlen($p) === 10 && $p[0] === '0') $p = '255' . substr($p, 1);
  return $p;
};
?>
<?=zccBackLink()?>
<?=$msg?>

<?php if ($sel): ?>
<div class="card" style="margin-bottom:16px">
  <div class="card-body">
    <div style="display:flex;justify-content:space-between;gap:16px;flex-wrap:wrap">
      <div>
        <div style="font-size:11px;color:var(--text3);letter-spacing:.1em;font-weight:700">CLIENT</div>
        <div style="font-family:'Syne',sans-serif;font-size:24px;font-weight:700;color:var(--text);margin:4px 0"><?=htmlspecialchars($sel['name'])?></div>
        <div style="display:flex;gap:16px;flex-wrap:wrap;font-size:13px;color:var(--text2)">
          <?php if ($sel['phone']): ?><span>📞 <a href="tel:<?=htmlspecialchars($sel['phone'])?>" style="color:var(--text2)"><?=htmlspecialchars($sel['phone'])?></a></span><?php endif; ?>
          <?php if ($sel['location']): ?><span>📍 <a href="https://www.google.com/maps/search/?api=1&query=<?=rawurlencode($sel['location'])?>" target="_blank" rel="noopener" style="color:var(--text2)"><?=htmlspecialchars($sel['location'])?></a></span><?php endif; ?>
        </div>
        <?php if ($sel['notes']): ?><div style="font-size:12px;color:var(--text3);margin-top:6px"><?=htmlspecialchars($sel['notes'])?></div><?php endif; ?>
      </div>
      <div style="display:flex;gap:10px;flex-wrap:wrap">
        <div class="zcc-mini-stat"><span>Jobs</span><strong><?=(int)$sel['jobs']?></strong></div>
        <div class="zcc-mini-stat"><span>Total billed</span><strong><?=tzs($sel['billed'])?></strong></div>
        <div class="zcc-mini-stat"><span>Owes</span><strong style="color:<?=$sel['owes'] > 0 ? 'var(--danger)' : 'var(--success)'?>"><?=tzs($sel['owes'])?></strong></div>
      </div>
    </div>
    <div style="display:flex;gap:8px;flex-wrap:wrap;margin-top:14px;padding-top:14px;border-top:1px solid var(--border2)">
      <a href="zcc_job_form.php?client=<?=$sel_id?>" class="btn btn-primary">+ Book a Job</a>
      <?php if ($sel['phone']): ?><a href="https://wa.me/<?=$wa($sel['phone'])?>" target="_blank" rel="noopener" class="btn btn-outline">💬 WhatsApp</a><?php endif; ?>
      <button type="button" class="btn btn-outline" onclick='zccEditClient(<?=json_encode($sel, JSON_HEX_APOS | JSON_HEX_QUOT)?>)'>✏️ Edit</button>
      <a href="zcc_customers.php" class="btn btn-outline">Close</a>
    </div>
  </div>
  <div class="table-wrap"><table>
    <thead><tr><th>Invoice</th><th>Date</th><th>Location</th><th>Total</th><th>Balance</th><th>Status</th></tr></thead>
    <tbody>
    <?php foreach ($sel_jobs as $j): $bal = max(0, $j['total'] - $j['amount_paid']); ?>
      <tr class="zcc-row" onclick="location.href='zcc_job.php?id=<?=$j['id']?>'">
        <td class="td-bold"><?=htmlspecialchars($j['invoice_number'])?></td>
        <td><?=date('d M Y', strtotime($j['job_date']))?></td>
        <td class="text-muted"><?=htmlspecialchars($j['location'] ?? '')?></td>
        <td><?=tzs($j['total'])?></td>
        <td style="color:<?=$bal > 0 && $j['status'] !== 'cancelled' ? 'var(--danger)' : 'var(--success)'?>"><?=$j['status'] === 'cancelled' ? '—' : ($bal > 0 ? tzs($bal) : '✓ Paid')?></td>
        <td><?=zccStatusBadge($j['status'])?></td>
      </tr>
    <?php endforeach; ?>
    <?php if (!$sel_jobs): ?><tr><td colspan="6" style="text-align:center;padding:20px;color:var(--text3)">No jobs yet for this client.</td></tr><?php endif; ?>
    </tbody>
  </table></div>
</div>
<?php endif; ?>

<div class="card">
  <div class="card-header">
    <span class="card-title">Clients <span class="text-muted" style="font-weight:400">(<?=count($clients)?>)</span></span>
    <div style="display:flex;gap:8px">
      <input type="text" id="zcc-client-filter" class="form-control" placeholder="🔍 Search…" style="width:200px;padding:7px 10px"/>
      <button type="button" class="btn btn-primary btn-sm" onclick="openModal('add-client-modal')">+ Add Client</button>
    </div>
  </div>
  <div class="table-wrap"><table>
    <thead><tr><th>Client</th><th>Phone</th><th>Jobs</th><th>Billed</th><th>Owes</th><th>Last / Next job</th></tr></thead>
    <tbody id="zcc-client-rows">
    <?php foreach ($clients as $c): ?>
      <tr class="zcc-row<?=(int)$c['id'] === $sel_id ? ' zcc-sel' : ''?>" onclick="location.href='zcc_customers.php?client=<?=$c['id']?>'" data-search="<?=htmlspecialchars(strtolower($c['name'] . ' ' . $c['phone'] . ' ' . $c['location']))?>"<?=$c['status'] !== 'active' ? ' style="opacity:.55"' : ''?>>
        <td><span class="td-bold"><?=htmlspecialchars($c['name'])?></span><?php if ($c['location']): ?><div style="font-size:11px;color:var(--text3)">📍 <?=htmlspecialchars($c['location'])?></div><?php endif; ?></td>
        <td class="text-muted"><?=htmlspecialchars($c['phone'] ?: '—')?></td>
        <td><?=(int)$c['jobs']?></td>
        <td><?=tzs($c['billed'])?></td>
        <td style="color:<?=$c['owes'] > 0 ? 'var(--danger)' : 'var(--text3)'?>"><?=$c['owes'] > 0 ? tzs($c['owes']) : '—'?></td>
        <td class="text-muted" style="font-size:12px"><?=$c['last_job'] ? date('d M', strtotime($c['last_job'])) : '—'?> / <?=$c['next_job'] ? '<span style="color:var(--purple2)">' . date('d M', strtotime($c['next_job'])) . '</span>' : '—'?></td>
      </tr>
    <?php endforeach; ?>
    <?php if (!$clients): ?><tr><td colspan="6"><div class="empty-state" style="padding:30px"><div class="empty-state-icon">👥</div><div class="empty-state-title">No clients yet</div><div class="empty-state-sub">Clients are saved automatically when you book a job — or add one here.</div></div></td></tr><?php endif; ?>
    </tbody>
  </table></div>
</div>

<div class="modal-overlay" id="add-client-modal" data-dismiss="true"><div class="modal"><div class="modal-header"><span class="modal-title">Add Client</span><button class="modal-close" onclick="closeModal('add-client-modal')">&#x2715;</button></div>
<form method="POST"><input type="hidden" name="action" value="add"><?=csrfInput()?><div class="modal-body">
<div class="form-group"><label class="form-label">Client Name *</label><input name="name" class="form-control" placeholder="e.g. ABC Offices Ltd / Mama Asha" required/></div>
<div class="form-row">
<div class="form-group"><label class="form-label">Phone</label><input name="phone" class="form-control" placeholder="+255 7xx xxx xxx"/></div>
<div class="form-group"><label class="form-label">Location</label><input name="location" class="form-control" placeholder="e.g. Masaki"/></div>
</div>
<div class="form-group"><label class="form-label">Notes</label><input name="notes" class="form-control" maxlength="500" placeholder="Contact person, preferences…"/></div>
</div><div class="modal-footer"><button type="button" class="btn btn-outline" onclick="closeModal('add-client-modal')">Cancel</button><button type="submit" class="btn btn-primary">Add Client</button></div></form></div></div>

<div class="modal-overlay" id="edit-client-modal" data-dismiss="true"><div class="modal"><div class="modal-header"><span class="modal-title">Edit Client</span><button class="modal-close" onclick="closeModal('edit-client-modal')">&#x2715;</button></div>
<form method="POST"><input type="hidden" name="action" value="edit"><input type="hidden" name="id" id="ec-id"><?=csrfInput()?><div class="modal-body">
<div class="form-group"><label class="form-label">Client Name *</label><input name="name" id="ec-name" class="form-control" required/></div>
<div class="form-row">
<div class="form-group"><label class="form-label">Phone</label><input name="phone" id="ec-phone" class="form-control"/></div>
<div class="form-group"><label class="form-label">Location</label><input name="location" id="ec-location" class="form-control"/></div>
</div>
<div class="form-group"><label class="form-label">Notes</label><input name="notes" id="ec-notes" class="form-control" maxlength="500"/></div>
<div class="form-group"><label class="form-label">Status</label><select name="status" id="ec-status" class="form-control"><option value="active">Active</option><option value="inactive">Inactive</option></select></div>
</div><div class="modal-footer"><button type="button" class="btn btn-outline" onclick="closeModal('edit-client-modal')">Cancel</button><button type="submit" class="btn btn-primary">Save Changes</button></div></form></div></div>

<?php
$extra_js = <<<'JS'
<style>
.zcc-row{cursor:pointer}
.zcc-row:hover td,.zcc-sel td{background:var(--purple-light)}
.zcc-mini-stat{background:var(--bg3);border-radius:10px;padding:10px 14px;min-width:120px}
.zcc-mini-stat span{display:block;font-size:11px;color:var(--text3)}
.zcc-mini-stat strong{font-size:16px;color:var(--text)}
</style>
<script>
function zccEditClient(c){
  document.getElementById('ec-id').value = c.id;
  document.getElementById('ec-name').value = c.name;
  document.getElementById('ec-phone').value = c.phone || '';
  document.getElementById('ec-location').value = c.location || '';
  document.getElementById('ec-notes').value = c.notes || '';
  document.getElementById('ec-status').value = c.status;
  openModal('edit-client-modal');
}
document.getElementById('zcc-client-filter').addEventListener('input', e => {
  const q = e.target.value.trim().toLowerCase();
  document.querySelectorAll('#zcc-client-rows tr[data-search]').forEach(r => r.style.display = !q || r.dataset.search.includes(q) ? '' : 'none');
});
</script>
JS;
require_once 'includes/footer.php';
?>
