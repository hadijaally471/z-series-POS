<?php
$page_title = 'ZCC — Jobs';
$content_class = 'content premium-content';
require_once 'includes/header.php';
requirePrivilege('zcc');
require_once 'includes/zcc_helpers.php';

$msg = zccTakeFlash('zcc_jobs_flash');
$today = date('Y-m-d');

$tab = $_GET['tab'] ?? 'upcoming';
$tabs = [
  'upcoming'    => 'Upcoming',
  'today'       => 'Today',
  'in_progress' => 'In Progress',
  'completed'   => 'Completed',
  'unpaid'      => 'Unpaid',
  'cancelled'   => 'Cancelled',
  'all'         => 'All',
];
if (!isset($tabs[$tab])) $tab = 'upcoming';
$q = sanitizeString($_GET['q'] ?? '', 100);
$from = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['from'] ?? '') ? $_GET['from'] : '';
$to = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['to'] ?? '') ? $_GET['to'] : '';
$cleaner = sanitizeInt($_GET['cleaner'] ?? 0);
$client = sanitizeInt($_GET['client'] ?? 0);

$where = [];
$types = '';
$params = [];
switch ($tab) {
  case 'upcoming':    $where[] = "j.status IN ('scheduled','in_progress') AND j.job_date >= ?"; $types .= 's'; $params[] = $today; break;
  case 'today':       $where[] = "j.status <> 'cancelled' AND j.job_date = ?"; $types .= 's'; $params[] = $today; break;
  case 'in_progress': $where[] = "j.status = 'in_progress'"; break;
  case 'completed':   $where[] = "j.status = 'completed'"; break;
  case 'unpaid':      $where[] = "j.status <> 'cancelled' AND j.total > j.amount_paid"; break;
  case 'cancelled':   $where[] = "j.status = 'cancelled'"; break;
}
if ($q !== '') {
  $where[] = '(j.client_name LIKE ? OR j.invoice_number LIKE ? OR j.location LIKE ? OR j.client_phone LIKE ?)';
  $like = '%' . $q . '%';
  $types .= 'ssss';
  array_push($params, $like, $like, $like, $like);
}
if ($from) { $where[] = 'j.job_date >= ?'; $types .= 's'; $params[] = $from; }
if ($to)   { $where[] = 'j.job_date <= ?'; $types .= 's'; $params[] = $to; }
if ($cleaner) { $where[] = 'EXISTS (SELECT 1 FROM zcc_job_cleaners x WHERE x.job_id = j.id AND x.employee_id = ?)'; $types .= 'i'; $params[] = $cleaner; }
if ($client) { $where[] = 'j.customer_id = ?'; $types .= 'i'; $params[] = $client; }

$order = in_array($tab, ['upcoming', 'today'], true) ? 'j.job_date ASC, j.start_time IS NULL, j.start_time ASC' : 'j.job_date DESC, j.start_time DESC';
$sql = "SELECT j.* FROM zcc_jobs j" . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . " ORDER BY $order LIMIT 300";
$stmt = $conn->prepare($sql);
if ($types) $stmt->bind_param($types, ...$params);
$stmt->execute();
$jobs = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);

// Cleaners per job, in one query.
$crew = [];
if ($jobs) {
  $ids = implode(',', array_map('intval', array_column($jobs, 'id')));
  $res = $conn->query("SELECT jc.job_id, e.id, e.name FROM zcc_job_cleaners jc JOIN zcc_employees e ON e.id = jc.employee_id WHERE jc.job_id IN ($ids) ORDER BY e.name");
  while ($r = $res->fetch_assoc()) $crew[$r['job_id']][] = $r;
}

$cleaners = $conn->query("SELECT id, name FROM zcc_employees WHERE status='active' ORDER BY name")->fetch_all(MYSQLI_ASSOC);
$client_name = '';
if ($client) {
  $stmt = $conn->prepare("SELECT name FROM zcc_customers WHERE id = ?");
  $stmt->bind_param('i', $client);
  $stmt->execute();
  $client_name = $stmt->get_result()->fetch_assoc()['name'] ?? '';
}

// Stats
$s = $conn->prepare("SELECT
  SUM(status <> 'cancelled' AND job_date = ?) AS today_jobs,
  SUM(status IN ('scheduled','in_progress') AND job_date > ? AND job_date <= DATE_ADD(?, INTERVAL 7 DAY)) AS next7,
  COALESCE(SUM(CASE WHEN status <> 'cancelled' THEN GREATEST(total - amount_paid, 0) END),0) AS owed,
  SUM(status = 'completed' AND DATE_FORMAT(job_date,'%Y-%m') = DATE_FORMAT(?, '%Y-%m')) AS done_month
  FROM zcc_jobs");
$s->bind_param('ssss', $today, $today, $today, $today);
$s->execute();
$stats = $s->get_result()->fetch_assoc();

function zccTabUrl($tab) {
  $qs = $_GET;
  $qs['tab'] = $tab;
  return '?' . http_build_query($qs);
}
?>
<div class="no-print" style="margin-bottom:16px;display:flex;gap:8px;flex-wrap:wrap">
  <a href="zcc.php" class="btn btn-outline btn-sm">&larr; ZCC</a>
  <a href="zcc_calendar.php" class="btn btn-outline btn-sm">📅 Calendar</a>
</div>

<div class="stats-grid">
  <a class="stat-card purple" href="<?=htmlspecialchars(zccTabUrl('today'))?>" style="text-decoration:none"><div class="stat-label">Today's Jobs</div><div class="stat-value"><?=(int)$stats['today_jobs']?></div><div class="stat-sub">Tap to view</div></a>
  <a class="stat-card blue" href="<?=htmlspecialchars(zccTabUrl('upcoming'))?>" style="text-decoration:none"><div class="stat-label">Next 7 Days</div><div class="stat-value"><?=(int)$stats['next7']?></div><div class="stat-sub">Scheduled</div></a>
  <a class="stat-card red" href="<?=htmlspecialchars(zccTabUrl('unpaid'))?>" style="text-decoration:none"><div class="stat-label">Clients Owe</div><div class="stat-value"><?=tzs($stats['owed'])?></div><div class="stat-sub">Unpaid balances</div></a>
  <a class="stat-card green" href="<?=htmlspecialchars(zccTabUrl('completed'))?>" style="text-decoration:none"><div class="stat-label">Completed This Month</div><div class="stat-value"><?=(int)$stats['done_month']?></div><div class="stat-sub">Jobs done</div></a>
</div>

<?=$msg?>

<div style="display:flex;gap:10px;flex-wrap:wrap;align-items:center;margin-bottom:14px">
  <a href="zcc_job_form.php" class="btn btn-primary">+ New Job</a>
  <div class="zcc-tabs">
    <?php foreach ($tabs as $k => $label): ?>
      <a href="<?=htmlspecialchars(zccTabUrl($k))?>" class="<?=$tab === $k ? 'on' : ''?>"><?=$label?></a>
    <?php endforeach; ?>
  </div>
</div>

<form method="GET" class="no-print zcc-filters">
  <input type="hidden" name="tab" value="<?=htmlspecialchars($tab)?>">
  <?php if ($client): ?><input type="hidden" name="client" value="<?=$client?>"><?php endif; ?>
  <input type="text" name="q" value="<?=htmlspecialchars($q)?>" class="form-control" placeholder="🔍 Search client, invoice, place, phone…" style="flex:2;min-width:200px"/>
  <input type="date" name="from" value="<?=htmlspecialchars($from)?>" class="form-control" title="From date" style="width:150px"/>
  <input type="date" name="to" value="<?=htmlspecialchars($to)?>" class="form-control" title="To date" style="width:150px"/>
  <select name="cleaner" class="form-control" style="width:160px" onchange="this.form.submit()">
    <option value="0">All cleaners</option>
    <?php foreach ($cleaners as $c): ?><option value="<?=$c['id']?>" <?=$cleaner === (int)$c['id'] ? 'selected' : ''?>><?=htmlspecialchars($c['name'])?></option><?php endforeach; ?>
  </select>
  <button class="btn btn-primary">Filter</button>
  <?php if ($q || $from || $to || $cleaner || $client): ?><a href="?tab=<?=htmlspecialchars($tab)?>" class="btn btn-outline">Clear</a><?php endif; ?>
</form>

<?php if ($client_name): ?><div style="margin-bottom:10px;font-size:13px;color:var(--text2)">Showing jobs for <strong style="color:var(--text)"><?=htmlspecialchars($client_name)?></strong></div><?php endif; ?>

<div class="card">
  <div class="card-header"><span class="card-title"><?=$tabs[$tab]?> Jobs <span class="text-muted" style="font-weight:400">(<?=count($jobs)?>)</span></span></div>
  <div class="table-wrap"><table>
    <thead><tr><th>Invoice</th><th>When</th><th>Client</th><th>Cleaners</th><th>Total</th><th>Balance</th><th>Status</th></tr></thead>
    <tbody>
    <?php foreach ($jobs as $j):
      $bal = max(0, $j['total'] - $j['amount_paid']);
      $is_today = $j['job_date'] === $today; ?>
      <tr class="zcc-row" onclick="location.href='zcc_job.php?id=<?=$j['id']?>'">
        <td class="td-bold"><?=htmlspecialchars($j['invoice_number'])?></td>
        <td><?=$is_today ? '<span class="badge badge-purple">Today</span>' : date('D d M', strtotime($j['job_date']))?><div style="font-size:11px;color:var(--text3)"><?=zccTimeRange($j['start_time'], $j['end_time'])?></div></td>
        <td><span class="td-bold"><?=htmlspecialchars($j['client_name'])?></span><?php if ($j['location']): ?><div style="font-size:11px;color:var(--text3)">📍 <?=htmlspecialchars($j['location'])?></div><?php endif; ?></td>
        <td><?php foreach ($crew[$j['id']] ?? [] as $c): ?><span class="zcc-mini-chip" style="--c:<?=zccCleanerColor($c['id'])?>" title="<?=htmlspecialchars($c['name'])?>"><?=htmlspecialchars($c['name'])?></span><?php endforeach; ?><?php if (empty($crew[$j['id']]) && $j['status'] !== 'cancelled'): ?><span style="font-size:11px;color:var(--warning)">⚠ none</span><?php endif; ?></td>
        <td><?=tzs($j['total'])?></td>
        <td style="color:<?=$bal > 0 && $j['status'] !== 'cancelled' ? 'var(--danger)' : 'var(--success)'?>"><?=$j['status'] === 'cancelled' ? '—' : ($bal > 0 ? tzs($bal) : '✓ Paid')?></td>
        <td><?=zccStatusBadge($j['status'])?></td>
      </tr>
    <?php endforeach; ?>
    <?php if (!$jobs): ?>
      <tr><td colspan="7"><div class="empty-state"><div class="empty-state-icon">🧽</div><div class="empty-state-title">No jobs here</div><div class="empty-state-sub"><a href="zcc_job_form.php">Book a new job</a> or try another tab.</div></div></td></tr>
    <?php endif; ?>
    </tbody>
  </table></div>
</div>

<?php
$extra_js = <<<'JS'
<style>
.zcc-tabs{display:flex;flex-wrap:wrap;gap:4px;background:var(--bg3);padding:4px;border-radius:12px;border:1px solid var(--border2)}
.zcc-tabs a{padding:7px 13px;border-radius:9px;font-size:12px;color:var(--text2);text-decoration:none;transition:all .15s}
.zcc-tabs a:hover{color:var(--text)}
.zcc-tabs a.on{background:var(--purple);color:#fff;box-shadow:0 4px 12px rgba(124,58,237,.3)}
.zcc-filters{display:flex;gap:8px;flex-wrap:wrap;margin-bottom:14px}
.zcc-row{cursor:pointer;transition:background .12s}
.zcc-row:hover td{background:var(--purple-light)}
.zcc-mini-chip{display:inline-block;font-size:11px;padding:2px 8px;border-radius:999px;margin:1px 3px 1px 0;border:1px solid var(--c);color:var(--text);background:var(--bg3)}
</style>
JS;
require_once 'includes/footer.php';
?>
