<?php
$page_title = 'ZCC — Invoices & Payments';
$content_class = 'content premium-content';
require_once 'includes/header.php';
requirePrivilege('zcc');
require_once 'includes/zcc_helpers.php';

$today = date('Y-m-d');
$tab = $_GET['tab'] ?? 'unpaid';
$tabs = ['unpaid' => 'Unpaid', 'overdue' => 'Overdue', 'paid' => 'Paid', 'all' => 'All Invoices'];
if (!isset($tabs[$tab])) $tab = 'unpaid';
$q = sanitizeString($_GET['q'] ?? '', 100);

$where = ["j.status <> 'cancelled'"];
$types = '';
$params = [];
if ($tab === 'unpaid')  $where[] = 'j.total > j.amount_paid';
if ($tab === 'overdue') { $where[] = 'j.total > j.amount_paid AND j.due_date IS NOT NULL AND j.due_date < ?'; $types .= 's'; $params[] = $today; }
if ($tab === 'paid')    $where[] = 'j.total > 0 AND j.amount_paid >= j.total';
if ($q !== '') {
  $where[] = '(j.client_name LIKE ? OR j.invoice_number LIKE ?)';
  $like = "%$q%";
  $types .= 'ss';
  array_push($params, $like, $like);
}
$order = $tab === 'paid' || $tab === 'all' ? 'j.job_date DESC' : 'j.due_date IS NULL, j.due_date ASC, j.job_date ASC';
$stmt = $conn->prepare('SELECT j.* FROM zcc_jobs j WHERE ' . implode(' AND ', $where) . " ORDER BY $order LIMIT 300");
if ($types) $stmt->bind_param($types, ...$params);
$stmt->execute();
$invoices = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);

$s = $conn->prepare("SELECT
  COALESCE(SUM(GREATEST(total - amount_paid,0)),0) AS outstanding,
  COALESCE(SUM(CASE WHEN due_date < ? THEN GREATEST(total - amount_paid,0) END),0) AS overdue,
  SUM(total > amount_paid AND due_date < ?) AS overdue_count
  FROM zcc_jobs WHERE status <> 'cancelled'");
$s->bind_param('ss', $today, $today);
$s->execute();
$stats = $s->get_result()->fetch_assoc();
$s = $conn->prepare("SELECT COALESCE(SUM(CASE WHEN DATE(created_at) = ? THEN amount END),0) AS today_c, COALESCE(SUM(CASE WHEN DATE_FORMAT(created_at,'%Y-%m') = DATE_FORMAT(?, '%Y-%m') THEN amount END),0) AS month_c FROM zcc_payments");
$s->bind_param('ss', $today, $today);
$s->execute();
$collected = $s->get_result()->fetch_assoc();

$payments = $conn->query("SELECT p.*, j.invoice_number, j.client_name, u.name AS by_name FROM zcc_payments p JOIN zcc_jobs j ON j.id = p.job_id LEFT JOIN users u ON u.id = p.received_by ORDER BY p.created_at DESC, p.id DESC LIMIT 30")->fetch_all(MYSQLI_ASSOC);
?>
<?=zccBackLink()?>

<div class="stats-grid">
  <a class="stat-card red" href="?tab=unpaid" style="text-decoration:none"><div class="stat-label">Clients Owe</div><div class="stat-value"><?=tzs($stats['outstanding'])?></div><div class="stat-sub">All unpaid invoices</div></a>
  <a class="stat-card amber" href="?tab=overdue" style="text-decoration:none"><div class="stat-label">Overdue</div><div class="stat-value"><?=tzs($stats['overdue'])?></div><div class="stat-sub"><?=(int)$stats['overdue_count']?> invoice<?=(int)$stats['overdue_count'] === 1 ? '' : 's'?> past due date</div></a>
  <div class="stat-card green"><div class="stat-label">Collected Today</div><div class="stat-value"><?=tzs($collected['today_c'])?></div></div>
  <div class="stat-card purple"><div class="stat-label">Collected This Month</div><div class="stat-value"><?=tzs($collected['month_c'])?></div></div>
</div>

<div style="display:flex;gap:10px;flex-wrap:wrap;align-items:center;margin-bottom:14px">
  <div class="zcc-tabs">
    <?php foreach ($tabs as $k => $label): ?><a href="?tab=<?=$k?><?=$q !== '' ? '&q=' . urlencode($q) : ''?>" class="<?=$tab === $k ? 'on' : ''?>"><?=$label?></a><?php endforeach; ?>
  </div>
  <form method="GET" style="display:flex;gap:8px;margin-left:auto">
    <input type="hidden" name="tab" value="<?=htmlspecialchars($tab)?>">
    <input type="text" name="q" value="<?=htmlspecialchars($q)?>" class="form-control" placeholder="🔍 Client or invoice no." style="width:220px"/>
    <button class="btn btn-primary">Search</button>
  </form>
</div>

<div class="card" style="margin-bottom:16px">
  <div class="card-header"><span class="card-title"><?=$tabs[$tab]?> <span class="text-muted" style="font-weight:400">(<?=count($invoices)?>)</span></span></div>
  <div class="table-wrap"><table>
    <thead><tr><th>Invoice</th><th>Client</th><th>Job date</th><th>Due</th><th>Total</th><th>Paid</th><th>Balance</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($invoices as $j):
      $bal = max(0, $j['total'] - $j['amount_paid']);
      $late = $bal > 0 && $j['due_date'] && $j['due_date'] < $today; ?>
      <tr<?=$late ? ' style="background:rgba(239,68,68,0.04)"' : ''?>>
        <td><a href="zcc_job.php?id=<?=$j['id']?>" class="td-bold" style="color:var(--text)"><?=htmlspecialchars($j['invoice_number'])?></a> <?=zccPayBadge($j)?></td>
        <td><?=htmlspecialchars($j['client_name'])?><?php if ($j['client_phone']): ?><div style="font-size:11px;color:var(--text3)"><?=htmlspecialchars($j['client_phone'])?></div><?php endif; ?></td>
        <td class="text-muted"><?=date('d M Y', strtotime($j['job_date']))?></td>
        <td><?=$j['due_date'] ? '<span style="color:' . ($late ? 'var(--danger)' : 'var(--text2)') . '">' . date('d M Y', strtotime($j['due_date'])) . ($late ? ' ⚠' : '') . '</span>' : '<span class="text-muted">—</span>'?></td>
        <td><?=tzs($j['total'])?></td>
        <td class="text-success"><?=tzs($j['amount_paid'])?></td>
        <td style="color:<?=$bal > 0 ? 'var(--danger)' : 'var(--success)'?>;font-weight:600"><?=$bal > 0 ? tzs($bal) : '✓'?></td>
        <td style="white-space:nowrap">
          <?php if ($bal > 0): ?><a href="zcc_job.php?id=<?=$j['id']?>&pay=1" class="btn btn-primary btn-sm">💵 Pay</a><?php endif; ?>
          <a href="zcc_invoice.php?id=<?=$j['id']?>" target="_blank" class="btn btn-outline btn-sm" title="Print invoice">🖨</a>
        </td>
      </tr>
    <?php endforeach; ?>
    <?php if (!$invoices): ?><tr><td colspan="8"><div class="empty-state" style="padding:30px"><div class="empty-state-icon"><?=$tab === 'paid' ? '🧾' : '🎉'?></div><div class="empty-state-title"><?=$tab === 'unpaid' || $tab === 'overdue' ? 'Nobody owes anything here' : 'No invoices'?></div></div></td></tr><?php endif; ?>
    </tbody>
  </table></div>
</div>

<div class="card">
  <div class="card-header"><span class="card-title">Recent Payments</span></div>
  <div class="table-wrap"><table>
    <thead><tr><th>Receipt</th><th>When</th><th>Client</th><th>Invoice</th><th>Method</th><th>Amount</th><th>By</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($payments as $p): ?>
      <tr>
        <td class="td-bold"><?=htmlspecialchars($p['receipt_number'])?></td>
        <td class="text-muted"><?=date('d M H:i', strtotime($p['created_at']))?></td>
        <td><?=htmlspecialchars($p['client_name'])?></td>
        <td><a href="zcc_job.php?id=<?=$p['job_id']?>"><?=htmlspecialchars($p['invoice_number'])?></a></td>
        <td><span class="badge badge-purple"><?=strtoupper($p['payment_method'])?></span></td>
        <td class="text-success"><?=tzs($p['amount'])?></td>
        <td class="text-muted"><?=htmlspecialchars($p['by_name'] ?? '—')?></td>
        <td><a href="zcc_receipt.php?id=<?=$p['id']?>" target="_blank" class="btn btn-outline btn-sm">🧾 Receipt</a></td>
      </tr>
    <?php endforeach; ?>
    <?php if (!$payments): ?><tr><td colspan="8" style="text-align:center;padding:20px;color:var(--text3)">No payments yet.</td></tr><?php endif; ?>
    </tbody>
  </table></div>
</div>

<?php
$extra_js = <<<'JS'
<style>
.zcc-tabs{display:flex;flex-wrap:wrap;gap:4px;background:var(--bg3);padding:4px;border-radius:12px;border:1px solid var(--border2)}
.zcc-tabs a{padding:7px 13px;border-radius:9px;font-size:12px;color:var(--text2);text-decoration:none}
.zcc-tabs a.on{background:var(--purple);color:#fff;box-shadow:0 4px 12px rgba(124,58,237,.3)}
</style>
JS;
require_once 'includes/footer.php';
?>
