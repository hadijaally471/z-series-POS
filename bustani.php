<?php
$page_title = 'Bustani';
$content_class = 'content premium-content';
require_once 'includes/header.php';
requirePrivilege('bustani');
?>
<div class="bustani-hub-grid">
  <a href="bustani_reports.php" class="bustani-hub-card">
    <div class="bustani-hub-icon">📈</div>
    <div class="bustani-hub-title">Report</div>
    <div class="bustani-hub-sub">Revenue, by-product breakdown, recent sales</div>
  </a>
  <a href="bustani_pos.php" class="bustani-hub-card">
    <div class="bustani-hub-icon">🛒</div>
    <div class="bustani-hub-title">POS</div>
    <div class="bustani-hub-sub">Sell Bustani products &amp; print receipts</div>
  </a>
  <a href="bustani_inventory.php" class="bustani-hub-card">
    <div class="bustani-hub-icon">📦</div>
    <div class="bustani-hub-title">Inventory</div>
    <div class="bustani-hub-sub">Add products, set prices &amp; stock</div>
  </a>
  <a href="bustani_customers.php" class="bustani-hub-card">
    <div class="bustani-hub-icon">👥</div>
    <div class="bustani-hub-title">Customers</div>
    <div class="bustani-hub-sub">Manage customers &amp; track purchases</div>
  </a>
  <a href="bustani_employees.php" class="bustani-hub-card">
    <div class="bustani-hub-icon">🧑‍💼</div>
    <div class="bustani-hub-title">Employees</div>
    <div class="bustani-hub-sub">Manage Bustani's own Sales Reps</div>
  </a>
  <a href="bustani_debts.php" class="bustani-hub-card">
    <div class="bustani-hub-icon">💰</div>
    <div class="bustani-hub-title">Debt</div>
    <div class="bustani-hub-sub">Track and collect customer debts</div>
  </a>
  <a href="bustani_purchase_orders.php" class="bustani-hub-card">
    <div class="bustani-hub-icon">📋</div>
    <div class="bustani-hub-title">Purchase Orders</div>
    <div class="bustani-hub-sub">Record orders placed with suppliers</div>
  </a>
  <a href="bustani_expenses.php" class="bustani-hub-card">
    <div class="bustani-hub-icon">🧾</div>
    <div class="bustani-hub-title">Expenses</div>
    <div class="bustani-hub-sub">Track transport, rent &amp; other costs</div>
  </a>
</div>

<?php
$extra_js = <<<'JS'
<style>
.bustani-hub-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:18px;margin-top:8px}
.bustani-hub-card{display:block;background:var(--card-bg);border:1px solid var(--border);border-radius:16px;padding:32px 24px;text-align:center;text-decoration:none;transition:transform .15s,border-color .15s}
.bustani-hub-card:hover{transform:translateY(-3px);border-color:var(--purple)}
.bustani-hub-icon{font-size:36px;margin-bottom:12px}
.bustani-hub-title{font-family:'Syne',sans-serif;font-weight:700;font-size:18px;color:var(--text);margin-bottom:6px}
.bustani-hub-sub{font-size:12px;color:var(--text2)}
</style>
JS;
require_once 'includes/footer.php';
?>
