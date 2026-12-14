<?php
$page_title = 'Z Series Cleaning Company (ZCC)';
$content_class = 'content premium-content';
require_once 'includes/header.php';
requirePrivilege('zcc');
require_once 'includes/zcc_helpers.php';

$today = date('Y-m-d');
$stmt = $conn->prepare("SELECT * FROM zcc_jobs WHERE status <> 'cancelled' AND job_date = ? ORDER BY start_time IS NULL, start_time");
$stmt->bind_param('s', $today);
$stmt->execute();
$today_jobs = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$crew = [];
if ($today_jobs) {
  $ids = implode(',', array_map('intval', array_column($today_jobs, 'id')));
  $res = $conn->query("SELECT jc.job_id, e.id, e.name FROM zcc_job_cleaners jc JOIN zcc_employees e ON e.id = jc.employee_id WHERE jc.job_id IN ($ids) ORDER BY e.name");
  while ($r = $res->fetch_assoc()) $crew[$r['job_id']][] = $r;
}

$s = $conn->prepare("SELECT
  SUM(status IN ('scheduled','in_progress') AND job_date > ? AND job_date <= DATE_ADD(?, INTERVAL 7 DAY)) AS next7,
  COALESCE(SUM(GREATEST(total-amount_paid,0)),0) AS owed,
  SUM(total > amount_paid AND due_date < ?) AS overdue
  FROM zcc_jobs WHERE status <> 'cancelled'");
$s->bind_param('sss', $today, $today, $today);
$s->execute();
$st = $s->get_result()->fetch_assoc();
$s = $conn->prepare("SELECT COALESCE(SUM(amount),0) AS v FROM zcc_payments WHERE DATE_FORMAT(created_at,'%Y-%m') = DATE_FORMAT(?, '%Y-%m')");
$s->bind_param('s', $today);
$s->execute();
$month_collected = (float)$s->get_result()->fetch_assoc()['v'];
$low_stock = $conn->query("SELECT name FROM zcc_supplies WHERE status='active' AND stock <= low_stock_threshold ORDER BY name")->fetch_all(MYSQLI_ASSOC);
$counts = $conn->query("SELECT (SELECT COUNT(*) FROM zcc_employees WHERE status='active') AS cleaners, (SELECT COUNT(*) FROM zcc_services WHERE status='active') AS services, (SELECT COUNT(*) FROM zcc_supplies WHERE status='active') AS supplies, (SELECT COUNT(*) FROM zcc_jobs) AS jobs")->fetch_assoc();
$hour = (int)date('G');
$greet = $hour < 12 ? 'Good morning' : ($hour < 17 ? 'Good afternoon' : 'Good evening');
?>
<div class="zcc-hero">
  <div>
    <div class="zcc-hero-kicker">🧽 Z SERIES CLEANING COMPANY</div>
    <div class="zcc-hero-title"><?=$greet?>, <?=htmlspecialchars(explode(' ', $_SESSION['user_name'] ?? '')[0])?>!</div>
    <div class="zcc-hero-sub"><?=date('l, d F Y')?> · <?=count($today_jobs) ? count($today_jobs) . ' job' . (count($today_jobs) > 1 ? 's' : '') . ' today' : 'No jobs booked today'?></div>
  </div>
  <div style="display:flex;gap:8px;flex-wrap:wrap">
    <a href="zcc_job_form.php" class="btn btn-primary zcc-big-btn">+ Book a Job</a>
    <a href="zcc_calendar.php" class="btn btn-outline zcc-big-btn">📅 Calendar</a>
  </div>
</div>

<?php if (!$counts['jobs'] && (!$counts['cleaners'] || !$counts['supplies'])): ?>
<div class="card" style="margin-bottom:16px;border-color:rgba(245,158,11,0.4)">
  <div class="card-body">
    <div style="font-weight:700;color:var(--text);margin-bottom:8px">👋 Getting started — 3 quick steps</div>
    <div class="zcc-steps">
      <a href="zcc_employees.php" class="<?=$counts['cleaners'] ? 'done' : ''?>"><span><?=$counts['cleaners'] ? '✓' : '1'?></span>Add your cleaners</a>
      <a href="zcc_supplies.php" class="<?=$counts['supplies'] ? 'done' : ''?>"><span><?=$counts['supplies'] ? '✓' : '2'?></span>Add cleaning supplies</a>
      <a href="zcc_job_form.php"><span>3</span>Book your first job</a>
    </div>
  </div>
</div>
<?php endif; ?>

<div class="stats-grid">
  <a class="stat-card purple" href="zcc_jobs.php?tab=upcoming" style="text-decoration:none"><div class="stat-label">Next 7 Days</div><div class="stat-value"><?=(int)$st['next7']?></div><div class="stat-sub">Jobs coming up</div></a>
  <a class="stat-card green" href="zcc_invoices.php" style="text-decoration:none"><div class="stat-label">Collected This Month</div><div class="stat-value"><?=tzs($month_collected)?></div></a>
  <a class="stat-card red" href="zcc_invoices.php?tab=unpaid" style="text-decoration:none"><div class="stat-label">Clients Owe</div><div class="stat-value"><?=tzs($st['owed'])?></div><div class="stat-sub"><?=(int)$st['overdue'] ? (int)$st['overdue'] . ' overdue' : 'None overdue'?></div></a>
  <a class="stat-card <?=$low_stock ? 'amber' : 'blue'?>" href="zcc_supplies.php" style="text-decoration:none"><div class="stat-label">Supplies Running Low</div><div class="stat-value"><?=count($low_stock)?></div><div class="stat-sub"><?=$low_stock ? htmlspecialchars(implode(', ', array_slice(array_column($low_stock, 'name'), 0, 2))) . (count($low_stock) > 2 ? '…' : '') : 'All stocked'?></div></a>
</div>

<div class="card" style="margin-bottom:20px">
  <div class="card-header"><span class="card-title">Today's Schedule</span><a href="zcc_calendar.php" class="btn btn-outline btn-sm">Full calendar</a></div>
  <div class="card-body">
    <?php if (!$today_jobs): ?>
      <div class="empty-state" style="padding:24px"><div class="empty-state-icon">☀️</div><div class="empty-state-title">Free day</div><div class="empty-state-sub"><a href="zcc_job_form.php">Book a job</a> for today.</div></div>
    <?php else: ?>
      <div class="zcc-timeline">
        <?php foreach ($today_jobs as $j): $bal = max(0, $j['total'] - $j['amount_paid']); ?>
        <a class="zcc-tl-item" href="zcc_job.php?id=<?=$j['id']?>">
          <div class="zcc-tl-time"><?=$j['start_time'] ? zccTime($j['start_time']) : '—'?></div>
          <div class="zcc-tl-body">
            <div style="display:flex;justify-content:space-between;gap:8px;flex-wrap:wrap"><span class="zcc-tl-client"><?=htmlspecialchars($j['client_name'])?></span><span><?=zccStatusBadge($j['status'])?> <?=zccPayBadge($j)?></span></div>
            <?php if ($j['location']): ?><div class="zcc-tl-loc">📍 <?=htmlspecialchars($j['location'])?></div><?php endif; ?>
            <div style="margin-top:6px">
              <?php foreach ($crew[$j['id']] ?? [] as $c): ?><span class="zcc-mini-chip" style="--c:<?=zccCleanerColor($c['id'])?>"><?=htmlspecialchars($c['name'])?></span><?php endforeach; ?>
              <?php if (empty($crew[$j['id']])): ?><span style="font-size:11px;color:var(--warning)">⚠ No cleaner assigned</span><?php endif; ?>
              <?php if ($bal > 0): ?><span style="font-size:11px;color:var(--danger);margin-left:6px">Balance <?=tzs($bal)?></span><?php endif; ?>
            </div>
          </div>
        </a>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </div>
</div>

<div class="zcc-hub-grid">
  <a href="zcc_jobs.php" class="zcc-hub-card"><div class="zcc-hub-icon">🧽</div><div class="zcc-hub-title">Jobs</div><div class="zcc-hub-sub">Book, track &amp; complete cleaning jobs</div></a>
  <a href="zcc_calendar.php" class="zcc-hub-card"><div class="zcc-hub-icon">📅</div><div class="zcc-hub-title">Calendar</div><div class="zcc-hub-sub">Which cleaners go where each day</div></a>
  <a href="zcc_invoices.php" class="zcc-hub-card"><div class="zcc-hub-icon">🧾</div><div class="zcc-hub-title">Invoices &amp; Payments</div><div class="zcc-hub-sub">Print invoices &amp; receipts, chase debts</div></a>
  <a href="zcc_customers.php" class="zcc-hub-card"><div class="zcc-hub-icon">👥</div><div class="zcc-hub-title">Clients</div><div class="zcc-hub-sub">Client history &amp; balances</div></a>
  <a href="zcc_employees.php" class="zcc-hub-card"><div class="zcc-hub-icon">🧑‍🔧</div><div class="zcc-hub-title">Cleaners</div><div class="zcc-hub-sub">Your cleaning team</div></a>
  <a href="zcc_services.php" class="zcc-hub-card"><div class="zcc-hub-icon">📋</div><div class="zcc-hub-title">Services</div><div class="zcc-hub-sub">Your price list</div></a>
  <a href="zcc_supplies.php" class="zcc-hub-card"><div class="zcc-hub-icon">🧴</div><div class="zcc-hub-title">Supplies</div><div class="zcc-hub-sub">Z Series &amp; other cleaning products</div></a>
  <a href="zcc_reports.php" class="zcc-hub-card"><div class="zcc-hub-icon">📈</div><div class="zcc-hub-title">Reports</div><div class="zcc-hub-sub">Revenue, profit, best clients &amp; cleaners</div></a>
  <a href="zcc_expenses.php" class="zcc-hub-card"><div class="zcc-hub-icon">💸</div><div class="zcc-hub-title">Expenses</div><div class="zcc-hub-sub">Transport, wages, equipment &amp; more</div></a>
  <a href="zcc_purchase_orders.php" class="zcc-hub-card"><div class="zcc-hub-icon">📦</div><div class="zcc-hub-title">Purchase Orders</div><div class="zcc-hub-sub">Orders placed with suppliers</div></a>
</div>

<?php
$extra_js = <<<'JS'
<style>
.zcc-hero{display:flex;justify-content:space-between;align-items:center;gap:16px;flex-wrap:wrap;padding:24px 26px;margin-bottom:18px;border-radius:18px;background:linear-gradient(120deg,rgba(124,58,237,0.22),rgba(16,185,129,0.10));border:1px solid var(--border)}
.zcc-hero-kicker{font-size:11px;letter-spacing:.18em;color:var(--purple2);font-weight:800}
.zcc-hero-title{font-family:'Syne',sans-serif;font-size:26px;font-weight:700;color:var(--text);margin:6px 0 4px}
.zcc-hero-sub{font-size:13px;color:var(--text2)}
.zcc-big-btn{padding:11px 18px;font-size:14px}
.zcc-steps{display:flex;gap:10px;flex-wrap:wrap}
.zcc-steps a{display:flex;align-items:center;gap:8px;padding:9px 14px;border-radius:10px;background:var(--bg3);border:1px solid var(--border);color:var(--text);text-decoration:none;font-size:13px}
.zcc-steps a span{width:22px;height:22px;border-radius:50%;background:var(--purple);color:#fff;display:inline-flex;align-items:center;justify-content:center;font-size:11px;font-weight:700}
.zcc-steps a.done{opacity:.6}.zcc-steps a.done span{background:var(--success)}
.zcc-timeline{display:flex;flex-direction:column;gap:10px}
.zcc-tl-item{display:flex;gap:14px;text-decoration:none;padding:12px;border-radius:12px;background:var(--bg3);border:1px solid var(--border2);transition:all .15s}
.zcc-tl-item:hover{border-color:var(--purple);transform:translateX(3px)}
.zcc-tl-time{font-family:'Syne',sans-serif;font-weight:700;color:var(--purple2);min-width:52px;font-size:16px}
.zcc-tl-body{flex:1}
.zcc-tl-client{font-weight:700;color:var(--text);font-size:14px}
.zcc-tl-loc{font-size:12px;color:var(--text3);margin-top:2px}
.zcc-mini-chip{display:inline-block;font-size:11px;padding:2px 8px;border-radius:999px;margin:1px 3px 1px 0;border:1px solid var(--c);color:var(--text);background:var(--bg2)}
.zcc-hub-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:14px}
.zcc-hub-card{display:block;background:var(--card-bg);border:1px solid var(--border);border-radius:16px;padding:24px 18px;text-align:center;text-decoration:none;transition:transform .15s,border-color .15s,box-shadow .15s}
.zcc-hub-card:hover{transform:translateY(-3px);border-color:var(--purple);box-shadow:0 10px 24px rgba(124,58,237,.15)}
.zcc-hub-icon{font-size:32px;margin-bottom:10px}
.zcc-hub-title{font-family:'Syne',sans-serif;font-weight:700;font-size:16px;color:var(--text);margin-bottom:5px}
.zcc-hub-sub{font-size:12px;color:var(--text2)}
</style>
JS;
require_once 'includes/footer.php';
?>
