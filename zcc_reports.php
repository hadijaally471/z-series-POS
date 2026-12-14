<?php
$page_title = 'ZCC — Reports';
$content_class = 'content premium-content';
require_once 'includes/header.php';
requirePrivilege('zcc');
require_once 'includes/zcc_helpers.php';
$is_admin = ($_SESSION['user_role'] ?? '') === 'admin';

$today = date('Y-m-d');
$presets = [
  'today'      => ['Today', $today, $today],
  'week'       => ['This Week', date('Y-m-d', strtotime('monday this week')), $today],
  'month'      => ['This Month', date('Y-m-01'), $today],
  'last_month' => ['Last Month', date('Y-m-01', strtotime('first day of last month')), date('Y-m-t', strtotime('last day of last month'))],
  'year'       => ['This Year', date('Y-01-01'), $today],
];
$period = $_GET['period'] ?? 'month';
if ($period === 'custom') {
  $from = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['from'] ?? '') ? $_GET['from'] : date('Y-m-01');
  $to = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['to'] ?? '') ? $_GET['to'] : $today;
  if ($to < $from) [$from, $to] = [$to, $from];
  $label = date('d M Y', strtotime($from)) . ' – ' . date('d M Y', strtotime($to));
} else {
  if (!isset($presets[$period])) $period = 'month';
  [$label, $from, $to] = $presets[$period];
}

function zccOne($conn, $sql, $types, ...$params) {
  $stmt = $conn->prepare($sql);
  $stmt->bind_param($types, ...$params);
  $stmt->execute();
  return $stmt->get_result()->fetch_assoc();
}
function zccAll($conn, $sql, $types, ...$params) {
  $stmt = $conn->prepare($sql);
  $stmt->bind_param($types, ...$params);
  $stmt->execute();
  return $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
}

$jobs = zccOne($conn, "SELECT COUNT(*) AS n, SUM(status='completed') AS done, COALESCE(SUM(total),0) AS invoiced FROM zcc_jobs WHERE status <> 'cancelled' AND job_date BETWEEN ? AND ?", 'ss', $from, $to);
$collected = (float)zccOne($conn, "SELECT COALESCE(SUM(amount),0) AS v FROM zcc_payments WHERE DATE(created_at) BETWEEN ? AND ?", 'ss', $from, $to)['v'];
$outstanding = (float)$conn->query("SELECT COALESCE(SUM(GREATEST(total-amount_paid,0)),0) AS v FROM zcc_jobs WHERE status <> 'cancelled'")->fetch_assoc()['v'];
$supplies_cost = (float)zccOne($conn, "SELECT COALESCE(SUM(m.qty*m.unit_cost),0) AS v FROM zcc_supply_movements m JOIN zcc_jobs j ON j.id = m.job_id WHERE m.type='usage' AND j.status <> 'cancelled' AND j.job_date BETWEEN ? AND ?", 'ss', $from, $to)['v'];
$expenses = (float)zccOne($conn, "SELECT COALESCE(SUM(amount),0) AS v FROM zcc_expenses WHERE expense_date BETWEEN ? AND ?", 'ss', $from, $to)['v'];
$profit = (float)$jobs['invoiced'] - $supplies_cost - $expenses;

// Daily chart: invoiced (by job date) vs collected (by payment date)
$daily = [];
for ($d = $from; $d <= $to; $d = date('Y-m-d', strtotime($d . ' +1 day'))) {
  $daily[$d] = ['inv' => 0, 'col' => 0];
  if (count($daily) > 400) break;
}
foreach (zccAll($conn, "SELECT job_date AS d, SUM(total) AS v FROM zcc_jobs WHERE status <> 'cancelled' AND job_date BETWEEN ? AND ? GROUP BY job_date", 'ss', $from, $to) as $r) if (isset($daily[$r['d']])) $daily[$r['d']]['inv'] = (float)$r['v'];
foreach (zccAll($conn, "SELECT DATE(created_at) AS d, SUM(amount) AS v FROM zcc_payments WHERE DATE(created_at) BETWEEN ? AND ? GROUP BY DATE(created_at)", 'ss', $from, $to) as $r) if (isset($daily[$r['d']])) $daily[$r['d']]['col'] = (float)$r['v'];
// Long ranges read better grouped by month.
$group_monthly = count($daily) > 62;
$chart = [];
foreach ($daily as $d => $v) {
  $k = $group_monthly ? date('M Y', strtotime($d)) : date('d M', strtotime($d));
  $chart[$k]['inv'] = ($chart[$k]['inv'] ?? 0) + $v['inv'];
  $chart[$k]['col'] = ($chart[$k]['col'] ?? 0) + $v['col'];
}

$by_service = zccAll($conn, "SELECT i.description AS name, COUNT(DISTINCT i.job_id) AS jobs, SUM(i.total) AS revenue FROM zcc_job_items i JOIN zcc_jobs j ON j.id = i.job_id WHERE j.status <> 'cancelled' AND j.job_date BETWEEN ? AND ? GROUP BY COALESCE(CAST(i.service_id AS CHAR), i.description), i.description ORDER BY revenue DESC LIMIT 15", 'ss', $from, $to);
$by_client = zccAll($conn, "SELECT client_name AS name, customer_id, COUNT(*) AS jobs, SUM(total) AS revenue, SUM(GREATEST(total-amount_paid,0)) AS owes FROM zcc_jobs WHERE status <> 'cancelled' AND job_date BETWEEN ? AND ? GROUP BY customer_id, client_name ORDER BY revenue DESC LIMIT 10", 'ss', $from, $to);
$by_cleaner = zccAll($conn, "SELECT e.id, e.name, COUNT(j.id) AS jobs, SUM(j.status='completed') AS done, COALESCE(SUM(j.total),0) AS value FROM zcc_employees e LEFT JOIN zcc_job_cleaners jc ON jc.employee_id = e.id LEFT JOIN zcc_jobs j ON j.id = jc.job_id AND j.status <> 'cancelled' AND j.job_date BETWEEN ? AND ? WHERE e.status='active' GROUP BY e.id, e.name ORDER BY jobs DESC, e.name", 'ss', $from, $to);
$by_supply = zccAll($conn, "SELECT s.name, s.source, s.unit, SUM(m.qty) AS qty, SUM(m.qty*m.unit_cost) AS cost FROM zcc_supply_movements m JOIN zcc_supplies s ON s.id = m.supply_id JOIN zcc_jobs j ON j.id = m.job_id WHERE m.type='usage' AND j.status <> 'cancelled' AND j.job_date BETWEEN ? AND ? GROUP BY s.id, s.name, s.source, s.unit ORDER BY cost DESC", 'ss', $from, $to);
$by_expense = zccAll($conn, "SELECT category, SUM(amount) AS total FROM zcc_expenses WHERE expense_date BETWEEN ? AND ? GROUP BY category ORDER BY total DESC", 'ss', $from, $to);
$n = function ($q) { return rtrim(rtrim(number_format($q, 2), '0'), '.'); };
?>
<?=zccBackLink()?>

<form method="GET" class="no-print" style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;margin-bottom:16px">
  <div class="zcc-tabs">
    <?php foreach ($presets as $k => $p): ?><a href="?period=<?=$k?>" class="<?=$period === $k ? 'on' : ''?>"><?=$p[0]?></a><?php endforeach; ?>
  </div>
  <input type="hidden" name="period" value="custom">
  <input type="date" name="from" value="<?=htmlspecialchars($from)?>" class="form-control" style="width:150px"/>
  <input type="date" name="to" value="<?=htmlspecialchars($to)?>" class="form-control" style="width:150px"/>
  <button class="btn btn-primary">View</button>
  <button type="button" class="btn btn-outline" onclick="window.print()">🖨 Print</button>
</form>

<div style="font-size:13px;color:var(--text2);margin-bottom:12px">Showing <strong style="color:var(--text)"><?=htmlspecialchars($label)?></strong></div>

<div class="stats-grid">
  <div class="stat-card purple"><div class="stat-label">Work Invoiced</div><div class="stat-value"><?=tzs($jobs['invoiced'])?></div><div class="stat-sub"><?=(int)$jobs['n']?> jobs · <?=(int)$jobs['done']?> completed</div></div>
  <div class="stat-card green"><div class="stat-label">Cash Collected</div><div class="stat-value"><?=tzs($collected)?></div><div class="stat-sub">Payments received</div></div>
  <div class="stat-card red"><div class="stat-label">Clients Owe (all time)</div><div class="stat-value"><?=tzs($outstanding)?></div><div class="stat-sub"><a href="zcc_invoices.php" style="color:inherit">See unpaid invoices →</a></div></div>
  <?php if ($is_admin): ?>
  <div class="stat-card <?=$profit >= 0 ? 'blue' : 'amber'?>"><div class="stat-label">Profit</div><div class="stat-value"><?=tzs($profit)?></div><div class="stat-sub">Invoiced − supplies <?=tzs($supplies_cost)?> − expenses <?=tzs($expenses)?></div></div>
  <?php endif; ?>
</div>

<div class="card" style="margin-bottom:16px">
  <div class="card-header"><span class="card-title">Invoiced vs Collected</span></div>
  <div class="card-body"><canvas id="zccChart" height="90"></canvas></div>
</div>

<div class="grid-2" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(340px,1fr));gap:16px;margin-bottom:16px">
  <div class="card">
    <div class="card-header"><span class="card-title">By Service</span></div>
    <div class="table-wrap"><table>
      <thead><tr><th>Service</th><th>Jobs</th><th>Revenue</th></tr></thead>
      <tbody>
      <?php foreach ($by_service as $r): ?><tr><td class="td-bold"><?=htmlspecialchars($r['name'])?></td><td><?=(int)$r['jobs']?></td><td class="text-success"><?=tzs($r['revenue'])?></td></tr><?php endforeach; ?>
      <?php if (!$by_service): ?><tr><td colspan="3" style="text-align:center;padding:18px;color:var(--text3)">No jobs in this period</td></tr><?php endif; ?>
      </tbody>
    </table></div>
  </div>
  <div class="card">
    <div class="card-header"><span class="card-title">Top Clients</span></div>
    <div class="table-wrap"><table>
      <thead><tr><th>Client</th><th>Jobs</th><th>Revenue</th><th>Owes</th></tr></thead>
      <tbody>
      <?php foreach ($by_client as $r): ?><tr><td class="td-bold"><?=$r['customer_id'] ? '<a href="zcc_customers.php?client=' . (int)$r['customer_id'] . '" style="color:var(--text)">' . htmlspecialchars($r['name']) . '</a>' : htmlspecialchars($r['name'])?></td><td><?=(int)$r['jobs']?></td><td class="text-success"><?=tzs($r['revenue'])?></td><td style="color:<?=$r['owes'] > 0 ? 'var(--danger)' : 'var(--text3)'?>"><?=$r['owes'] > 0 ? tzs($r['owes']) : '—'?></td></tr><?php endforeach; ?>
      <?php if (!$by_client): ?><tr><td colspan="4" style="text-align:center;padding:18px;color:var(--text3)">No jobs in this period</td></tr><?php endif; ?>
      </tbody>
    </table></div>
  </div>
  <div class="card">
    <div class="card-header"><span class="card-title">Cleaners</span></div>
    <div class="table-wrap"><table>
      <thead><tr><th>Cleaner</th><th>Jobs</th><th>Completed</th><th>Work value</th></tr></thead>
      <tbody>
      <?php foreach ($by_cleaner as $r): ?><tr><td><span class="zcc-dot" style="--c:<?=zccCleanerColor($r['id'])?>"></span> <a href="zcc_jobs.php?tab=all&cleaner=<?=$r['id']?>&from=<?=$from?>&to=<?=$to?>" class="td-bold" style="color:var(--text)"><?=htmlspecialchars($r['name'])?></a></td><td><?=(int)$r['jobs']?></td><td><?=(int)$r['done']?></td><td><?=tzs($r['value'])?></td></tr><?php endforeach; ?>
      <?php if (!$by_cleaner): ?><tr><td colspan="4" style="text-align:center;padding:18px;color:var(--text3)">No cleaners yet</td></tr><?php endif; ?>
      </tbody>
    </table></div>
    <div style="font-size:11px;color:var(--text3);padding:8px 16px 14px">Work value = full total of the jobs each cleaner was on (shared jobs count for each cleaner).</div>
  </div>
  <div class="card">
    <div class="card-header"><span class="card-title">Supplies Used</span></div>
    <div class="table-wrap"><table>
      <thead><tr><th>Product</th><th>Qty</th><?php if ($is_admin): ?><th>Cost</th><?php endif; ?></tr></thead>
      <tbody>
      <?php foreach ($by_supply as $r): ?><tr><td class="td-bold"><?=htmlspecialchars($r['name'])?> <?=$r['source'] === 'z_series' ? '<span class="badge badge-purple">Z Series</span>' : ''?></td><td><?=$n($r['qty'])?></td><?php if ($is_admin): ?><td class="text-danger"><?=tzs($r['cost'])?></td><?php endif; ?></tr><?php endforeach; ?>
      <?php if (!$by_supply): ?><tr><td colspan="3" style="text-align:center;padding:18px;color:var(--text3)">No supplies recorded on jobs in this period</td></tr><?php endif; ?>
      </tbody>
    </table></div>
  </div>
  <?php if ($is_admin): ?>
  <div class="card">
    <div class="card-header"><span class="card-title">Expenses</span><a href="zcc_expenses.php" class="btn btn-outline btn-sm">Open</a></div>
    <div class="table-wrap"><table>
      <thead><tr><th>Category</th><th>Amount</th></tr></thead>
      <tbody>
      <?php foreach ($by_expense as $r): ?><tr><td><span class="badge badge-purple"><?=ucwords(str_replace('_', ' ', $r['category']))?></span></td><td class="text-danger"><?=tzs($r['total'])?></td></tr><?php endforeach; ?>
      <?php if (!$by_expense): ?><tr><td colspan="2" style="text-align:center;padding:18px;color:var(--text3)">No expenses in this period</td></tr><?php endif; ?>
      </tbody>
    </table></div>
  </div>
  <?php endif; ?>
</div>

<script>window.ZCC_CHART = <?=json_encode(['labels' => array_keys($chart), 'inv' => array_column($chart, 'inv'), 'col' => array_column($chart, 'col')], JSON_HEX_TAG | JSON_HEX_AMP)?>;</script>
<?php
$extra_js = <<<'JS'
<style>
.zcc-tabs{display:flex;flex-wrap:wrap;gap:4px;background:var(--bg3);padding:4px;border-radius:12px;border:1px solid var(--border2)}
.zcc-tabs a{padding:7px 13px;border-radius:9px;font-size:12px;color:var(--text2);text-decoration:none}
.zcc-tabs a.on{background:var(--purple);color:#fff;box-shadow:0 4px 12px rgba(124,58,237,.3)}
.zcc-dot{width:9px;height:9px;border-radius:50%;background:var(--c);display:inline-block}
</style>
<script>
(function(){
  const C = window.ZCC_CHART;
  if (!window.Chart || !C) return;
  const grid = {color:'rgba(255,255,255,0.04)'}, ticks = {color:'#6B5F8A'};
  new Chart(document.getElementById('zccChart'), {
    type:'bar',
    data:{labels:C.labels, datasets:[
      {label:'Invoiced', data:C.inv, backgroundColor:'rgba(124,58,237,0.7)', borderRadius:4},
      {label:'Collected', data:C.col, backgroundColor:'rgba(16,185,129,0.7)', borderRadius:4}
    ]},
    options:{responsive:true, plugins:{legend:{labels:{color:'#A89DC4'}}, tooltip:{callbacks:{label:c => c.dataset.label + ': TZS ' + Math.round(c.raw).toLocaleString()}}}, scales:{x:{grid, ticks}, y:{grid, ticks}}}
  });
})();
</script>
JS;
require_once 'includes/footer.php';
?>
