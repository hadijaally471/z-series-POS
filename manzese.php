<?php
$page_title = 'Manzese Branch';
$content_class = 'content premium-content';
require_once 'includes/header.php';
requirePrivilege('manzese');
?>
<div class="manzese-hub-grid">
  <a href="manzese_reports.php" class="manzese-hub-card">
    <div class="manzese-hub-icon">📈</div>
    <div class="manzese-hub-title">Report</div>
    <div class="manzese-hub-sub">Revenue, by-product breakdown, recent sales</div>
  </a>
  <a href="manzese_pos.php" class="manzese-hub-card">
    <div class="manzese-hub-icon">🛒</div>
    <div class="manzese-hub-title">POS</div>
    <div class="manzese-hub-sub">Sell Manzese products &amp; print receipts</div>
  </a>
  <a href="manzese_inventory.php" class="manzese-hub-card">
    <div class="manzese-hub-icon">📦</div>
    <div class="manzese-hub-title">Inventory</div>
    <div class="manzese-hub-sub">Add products, set prices &amp; stock</div>
  </a>
  <a href="manzese_customers.php" class="manzese-hub-card">
    <div class="manzese-hub-icon">👥</div>
    <div class="manzese-hub-title">Customers</div>
    <div class="manzese-hub-sub">Manage customers &amp; track purchases</div>
  </a>
  <a href="manzese_employees.php" class="manzese-hub-card">
    <div class="manzese-hub-icon">🧑‍💼</div>
    <div class="manzese-hub-title">Employees</div>
    <div class="manzese-hub-sub">Manage Manzese's own Sales Reps</div>
  </a>
  <a href="manzese_debts.php" class="manzese-hub-card">
    <div class="manzese-hub-icon">💰</div>
    <div class="manzese-hub-title">Debt</div>
    <div class="manzese-hub-sub">Track and collect customer debts</div>
  </a>
  <a href="manzese_purchase_orders.php" class="manzese-hub-card">
    <div class="manzese-hub-icon">📋</div>
    <div class="manzese-hub-title">Purchase Orders</div>
    <div class="manzese-hub-sub">Record orders placed with suppliers</div>
  </a>
  <a href="manzese_expenses.php" class="manzese-hub-card">
    <div class="manzese-hub-icon">🧾</div>
    <div class="manzese-hub-title">Expenses</div>
    <div class="manzese-hub-sub">Track transport, rent &amp; other costs</div>
  </a>
</div>

<?php
$extra_js = <<<'JS'
<style>
.manzese-hub-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:18px;margin-top:8px}
.manzese-hub-card{display:block;background:var(--card-bg);border:1px solid var(--border);border-radius:16px;padding:32px 24px;text-align:center;text-decoration:none;transition:transform .15s,border-color .15s}
.manzese-hub-card:hover{transform:translateY(-3px);border-color:var(--purple)}
.manzese-hub-icon{font-size:36px;margin-bottom:12px}
.manzese-hub-title{font-family:'Syne',sans-serif;font-weight:700;font-size:18px;color:var(--text);margin-bottom:6px}
.manzese-hub-sub{font-size:12px;color:var(--text2)}
</style>
JS;
require_once 'includes/footer.php';
?>
