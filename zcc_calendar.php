<?php
$page_title = 'ZCC — Cleaners Calendar';
$content_class = 'content premium-content';
require_once 'includes/header.php';
requirePrivilege('zcc');
require_once 'includes/zcc_helpers.php';

$today = date('Y-m-d');
$month = preg_match('/^\d{4}-\d{2}$/', $_GET['month'] ?? '') ? $_GET['month'] : date('Y-m');
$month_start = $month . '-01';
$month_end = date('Y-m-t', strtotime($month_start));
$day = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['day'] ?? '') ? $_GET['day'] : (substr($today, 0, 7) === $month ? $today : $month_start);
$cleaner_f = sanitizeInt($_GET['cleaner'] ?? 0);

$prev_month = date('Y-m', strtotime($month_start . ' -1 month'));
$next_month = date('Y-m', strtotime($month_start . ' +1 month'));

$cleaners = $conn->query("SELECT id, name, phone FROM zcc_employees WHERE status='active' ORDER BY name")->fetch_all(MYSQLI_ASSOC);

// All non-cancelled jobs in the month (or on the selected day, if it's outside the month).
$range_start = min($month_start, $day);
$range_end = max($month_end, $day);
if ($cleaner_f) {
  $stmt = $conn->prepare("SELECT j.* FROM zcc_jobs j WHERE j.status <> 'cancelled' AND j.job_date BETWEEN ? AND ? AND EXISTS (SELECT 1 FROM zcc_job_cleaners x WHERE x.job_id = j.id AND x.employee_id = ?) ORDER BY j.job_date, j.start_time IS NULL, j.start_time");
  $stmt->bind_param('ssi', $range_start, $range_end, $cleaner_f);
} else {
  $stmt = $conn->prepare("SELECT j.* FROM zcc_jobs j WHERE j.status <> 'cancelled' AND j.job_date BETWEEN ? AND ? ORDER BY j.job_date, j.start_time IS NULL, j.start_time");
  $stmt->bind_param('ss', $range_start, $range_end);
}
$stmt->execute();
$jobs = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);

$crew = [];
if ($jobs) {
  $ids = implode(',', array_map('intval', array_column($jobs, 'id')));
  $res = $conn->query("SELECT jc.job_id, e.id, e.name FROM zcc_job_cleaners jc JOIN zcc_employees e ON e.id = jc.employee_id WHERE jc.job_id IN ($ids) ORDER BY e.name");
  while ($r = $res->fetch_assoc()) $crew[$r['job_id']][] = $r;
}

$by_day = [];
foreach ($jobs as $j) $by_day[$j['job_date']][] = $j;

// Day board: each cleaner's jobs on the selected day.
$day_jobs = $by_day[$day] ?? [];
$board = [];
$unassigned = [];
foreach ($day_jobs as $j) {
  if (empty($crew[$j['id']])) { $unassigned[] = $j; continue; }
  foreach ($crew[$j['id']] as $c) $board[$c['id']][] = $j;
}

$first_weekday = (int)date('w', strtotime($month_start));
$days_in_month = (int)date('t', strtotime($month_start));
$dow_labels = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];

function zccCalUrl($month, $day, $cleaner) {
  return '?' . http_build_query(array_filter(['month' => $month, 'day' => $day, 'cleaner' => $cleaner ?: null]));
}
?>
<div class="no-print" style="margin-bottom:16px;display:flex;gap:8px;flex-wrap:wrap;align-items:center">
  <a href="zcc.php" class="btn btn-outline btn-sm">&larr; ZCC</a>
  <a href="zcc_jobs.php" class="btn btn-outline btn-sm">All Jobs</a>
  <span style="flex:1"></span>
  <a href="zcc_job_form.php?date=<?=htmlspecialchars($day)?>" class="btn btn-primary">+ Book Job on <?=date('d M', strtotime($day))?></a>
</div>

<!-- Cleaner legend / filter -->
<div class="zcc-legend no-print">
  <a href="<?=htmlspecialchars(zccCalUrl($month, $day, 0))?>" class="<?=$cleaner_f ? '' : 'on'?>" style="--c:var(--purple)">All cleaners</a>
  <?php foreach ($cleaners as $c): ?>
    <a href="<?=htmlspecialchars(zccCalUrl($month, $day, $c['id']))?>" class="<?=$cleaner_f === (int)$c['id'] ? 'on' : ''?>" style="--c:<?=zccCleanerColor($c['id'])?>"><span class="zcc-dot"></span><?=htmlspecialchars($c['name'])?></a>
  <?php endforeach; ?>
  <?php if (!$cleaners): ?><span style="font-size:12px;color:var(--text3)">No cleaners yet — <a href="zcc_employees.php">add cleaners</a> to see them here.</span><?php endif; ?>
</div>

<div class="card" style="margin-bottom:16px">
  <div class="cal-header">
    <div class="cal-title"><?=date('F Y', strtotime($month_start))?></div>
    <div class="cal-nav">
      <a class="btn btn-outline btn-sm" href="<?=htmlspecialchars(zccCalUrl($prev_month, '', $cleaner_f))?>">&larr; Prev</a>
      <a class="btn btn-outline btn-sm" href="<?=htmlspecialchars(zccCalUrl(date('Y-m'), $today, $cleaner_f))?>">Today</a>
      <a class="btn btn-outline btn-sm" href="<?=htmlspecialchars(zccCalUrl($next_month, '', $cleaner_f))?>">Next &rarr;</a>
    </div>
  </div>
  <div class="cal-grid">
    <?php foreach ($dow_labels as $dow): ?><div class="cal-dow"><?=$dow?></div><?php endforeach; ?>
    <?php for ($i = 0; $i < $first_weekday; $i++): ?><div class="cal-day other-month"></div><?php endfor; ?>
    <?php for ($d = 1; $d <= $days_in_month; $d++):
      $date_str = $month . '-' . str_pad($d, 2, '0', STR_PAD_LEFT);
      $list = $by_day[$date_str] ?? []; ?>
    <div class="cal-day zcc-cal-day<?=$date_str === $today ? ' today' : ''?><?=$date_str === $day ? ' selected' : ''?><?=$date_str < $today ? ' past' : ''?>" onclick="location.href='<?=htmlspecialchars(zccCalUrl($month, $date_str, $cleaner_f), ENT_QUOTES)?>'" ondblclick="location.href='zcc_job_form.php?date=<?=$date_str?>'" title="Click to see the day · double-click to book a job">
      <div class="cal-day-num"><?=$d?><?php if ($list): ?><span class="zcc-count"><?=count($list)?></span><?php endif; ?></div>
      <div class="cal-day-tasks">
        <?php foreach (array_slice($list, 0, 3) as $j):
          $first = $crew[$j['id']][0]['id'] ?? null;
          $color = $first ? zccCleanerColor($first) : '#6B5F8A'; ?>
          <div class="zcc-cal-chip<?=$j['status'] === 'completed' ? ' done' : ''?>" style="--c:<?=$color?>"><?=$j['start_time'] ? zccTime($j['start_time']) . ' ' : ''?><?=htmlspecialchars($j['client_name'])?></div>
        <?php endforeach; ?>
        <?php if (count($list) > 3): ?><div class="cal-day-more">+<?=count($list) - 3?> more</div><?php endif; ?>
      </div>
    </div>
    <?php endfor; ?>
  </div>
</div>

<!-- DAY BOARD -->
<div class="card">
  <div class="card-header">
    <span class="card-title">🗓 <?=date('l, d M Y', strtotime($day))?> — who goes where</span>
    <span class="text-muted" style="font-size:12px"><?=count($day_jobs)?> job<?=count($day_jobs) === 1 ? '' : 's'?></span>
  </div>
  <div class="card-body">
    <?php if (!$day_jobs): ?>
      <div class="empty-state" style="padding:30px"><div class="empty-state-icon">🧹</div><div class="empty-state-title">Nothing booked this day</div><div class="empty-state-sub"><a href="zcc_job_form.php?date=<?=htmlspecialchars($day)?>">Book a job</a> for <?=date('d M', strtotime($day))?>.</div></div>
    <?php else: ?>
    <div class="zcc-board">
      <?php foreach ($cleaners as $c):
        if ($cleaner_f && $cleaner_f !== (int)$c['id']) continue;
        $cj = $board[$c['id']] ?? []; ?>
        <div class="zcc-lane" style="--c:<?=zccCleanerColor($c['id'])?>">
          <div class="zcc-lane-head"><span class="zcc-dot"></span><?=htmlspecialchars($c['name'])?><span class="zcc-lane-count"><?=$cj ? count($cj) . ' job' . (count($cj) > 1 ? 's' : '') : 'Free'?></span></div>
          <?php foreach ($cj as $j): ?>
            <a class="zcc-card" href="zcc_job.php?id=<?=$j['id']?>">
              <div class="zcc-card-time"><?=zccTimeRange($j['start_time'], $j['end_time'])?> <?=zccStatusBadge($j['status'])?></div>
              <div class="zcc-card-client"><?=htmlspecialchars($j['client_name'])?></div>
              <?php if ($j['location']): ?><div class="zcc-card-loc">📍 <?=htmlspecialchars($j['location'])?></div><?php endif; ?>
              <?php if (count($crew[$j['id']]) > 1): ?><div class="zcc-card-loc">👥 with <?=htmlspecialchars(implode(', ', array_column(array_filter($crew[$j['id']], fn($x) => (int)$x['id'] !== (int)$c['id']), 'name')))?></div><?php endif; ?>
            </a>
          <?php endforeach; ?>
          <?php if (!$cj): ?><div class="zcc-free">Available</div><?php endif; ?>
        </div>
      <?php endforeach; ?>
      <?php if ($unassigned && !$cleaner_f): ?>
        <div class="zcc-lane" style="--c:var(--warning)">
          <div class="zcc-lane-head"><span class="zcc-dot"></span>⚠ No cleaner yet<span class="zcc-lane-count"><?=count($unassigned)?></span></div>
          <?php foreach ($unassigned as $j): ?>
            <a class="zcc-card" href="zcc_job_form.php?id=<?=$j['id']?>">
              <div class="zcc-card-time"><?=zccTimeRange($j['start_time'], $j['end_time'])?></div>
              <div class="zcc-card-client"><?=htmlspecialchars($j['client_name'])?></div>
              <?php if ($j['location']): ?><div class="zcc-card-loc">📍 <?=htmlspecialchars($j['location'])?></div><?php endif; ?>
              <div class="zcc-card-loc" style="color:var(--warning)">Tap to assign cleaners</div>
            </a>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </div>
    <?php endif; ?>
  </div>
</div>

<?php
$extra_js = <<<'JS'
<style>
.zcc-legend{display:flex;flex-wrap:wrap;gap:6px;margin-bottom:14px}
.zcc-legend a{display:inline-flex;align-items:center;gap:6px;padding:6px 12px;border-radius:999px;font-size:12px;color:var(--text2);background:var(--bg3);border:1px solid var(--border2);text-decoration:none;transition:all .15s}
.zcc-legend a:hover{border-color:var(--c);color:var(--text)}
.zcc-legend a.on{border-color:var(--c);color:var(--text);box-shadow:inset 0 0 0 1px var(--c);background:var(--purple-light)}
.zcc-dot{width:9px;height:9px;border-radius:50%;background:var(--c);display:inline-block;flex-shrink:0}
.zcc-cal-day{min-height:92px}
.zcc-cal-day.past{opacity:.75}
.zcc-cal-day .cal-day-num{display:flex;justify-content:space-between;align-items:center}
.zcc-count{font-size:10px;background:var(--purple);color:#fff;border-radius:999px;padding:1px 7px}
.zcc-cal-chip{font-size:10px;padding:2px 5px;border-radius:4px;background:var(--bg4);border-left:3px solid var(--c);color:var(--text);white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.zcc-cal-chip.done{opacity:.55;text-decoration:line-through}
@media(max-width:768px){.zcc-cal-chip{display:none}.zcc-cal-day{min-height:52px}}
.zcc-board{display:grid;grid-template-columns:repeat(auto-fill,minmax(230px,1fr));gap:12px}
.zcc-lane{background:var(--bg3);border:1px solid var(--border2);border-top:3px solid var(--c);border-radius:12px;padding:10px}
.zcc-lane-head{display:flex;align-items:center;gap:8px;font-weight:700;font-size:13px;color:var(--text);margin-bottom:8px}
.zcc-lane-count{margin-left:auto;font-size:11px;font-weight:500;color:var(--text3)}
.zcc-card{display:block;background:var(--card-bg);border:1px solid var(--border2);border-radius:10px;padding:10px;margin-bottom:8px;text-decoration:none;transition:all .15s}
.zcc-card:hover{border-color:var(--c);transform:translateY(-2px)}
.zcc-card-time{font-size:11px;color:var(--text2);display:flex;justify-content:space-between;align-items:center;gap:6px}
.zcc-card-client{font-weight:700;color:var(--text);font-size:14px;margin:4px 0 2px}
.zcc-card-loc{font-size:11px;color:var(--text3)}
.zcc-free{font-size:12px;color:var(--success);padding:12px;text-align:center;border:1px dashed rgba(16,185,129,.35);border-radius:10px}
</style>
JS;
require_once 'includes/footer.php';
?>
