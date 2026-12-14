<?php
$page_title = 'Manzese POS';
$content_class = 'content premium-content';
require_once 'includes/header.php';
requirePrivilege('manzese');

$products_result = $conn->query("SELECT * FROM manzese_products WHERE status='active' ORDER BY name");
$products = [];
while ($p = $products_result->fetch_assoc()) $products[] = $p;

$customers_result = $conn->query("SELECT * FROM manzese_customers WHERE status='active' ORDER BY name");
$customers = [];
while ($c = $customers_result->fetch_assoc()) $customers[] = $c;

$sales_reps_result = $conn->query("SELECT id, name FROM manzese_employees WHERE status='active' ORDER BY name");
$sales_reps = [];
while ($r = $sales_reps_result->fetch_assoc()) $sales_reps[] = $r;
?>
<div class="no-print" style="margin-bottom:16px"><a href="manzese.php" class="btn btn-outline btn-sm">&larr; Manzese Branch</a></div>

<div class="card">
  <div class="card-header"><span class="card-title">Sell Manzese Products</span></div>
  <div class="card-body">
    <div style="display:flex;gap:16px;flex-wrap:wrap">
      <div style="flex:2;min-width:280px">
        <div class="pos-products" id="manzese-products-grid" style="display:grid;grid-template-columns:repeat(auto-fill,minmax(150px,1fr));gap:10px">
          <?php foreach ($products as $p): ?>
          <div class="pos-product <?= $p['stock']==0?'out-of-stock':'' ?>"
               data-id="<?= $p['id'] ?>"
               data-name="<?= htmlspecialchars($p['name']) ?>"
               data-rejareja="<?= $p['rejareja_price'] ?>"
               data-jumla="<?= $p['jumla_price'] ?>"
               data-stock="<?= $p['stock'] ?>"
               data-unit="<?= htmlspecialchars($p['unit']) ?>"
               onclick="manzeseAddToCart(this)">
            <div class="pos-product-name"><?= htmlspecialchars($p['name']) ?></div>
            <div class="pos-product-prices">
              <div class="pos-product-price">Rejareja: <span><?= tzs($p['rejareja_price']) ?></span></div>
              <div class="pos-product-price">Jumla: <span><?= tzs($p['jumla_price']) ?></span></div>
            </div>
            <div class="pos-product-stock <?= $p['stock']==0?'out':($p['stock']<=$p['low_stock_threshold']?'low':'') ?>">
              <?= $p['stock']==0 ? 'Out of stock' : 'Stock: '.$p['stock'].' '.unitLabel($p['unit']) ?>
            </div>
          </div>
          <?php endforeach; ?>
          <?php if (!$products): ?>
          <div style="color:var(--text3);padding:12px">No Manzese products yet — add one in <a href="manzese_inventory.php">Inventory</a>.</div>
          <?php endif; ?>
        </div>
      </div>
      <div style="flex:1;min-width:260px">
        <div style="position:relative;margin-bottom:10px">
          <input type="text" class="form-control" id="manzese-customer-search" style="font-size:12px" placeholder="Walk-in Customer — search to select..." autocomplete="off"/>
          <div id="manzese-customer-search-results" style="display:none;position:absolute;z-index:20;top:100%;left:0;right:0;max-height:220px;overflow-y:auto;background:var(--card-bg);border:1px solid var(--border);border-radius:8px;margin-top:4px;box-shadow:0 8px 20px rgba(0,0,0,0.35)"></div>
        </div>
        <select id="manzese-customer-select" style="display:none">
          <option value="">Walk-in Customer</option>
          <?php foreach ($customers as $c): ?>
          <option value="<?= $c['id'] ?>"><?= htmlspecialchars($c['name']) ?></option>
          <?php endforeach; ?>
        </select>
        <select class="form-control" id="manzese-sales-rep-select" style="font-size:12px;margin-bottom:10px">
          <option value="">— Sales Rep (optional) —</option>
          <?php foreach ($sales_reps as $r): ?>
          <option value="<?= $r['id'] ?>"><?= htmlspecialchars($r['name']) ?></option>
          <?php endforeach; ?>
        </select>
        <div class="price-type-btns">
          <button class="price-type-btn active" id="manzese-btn-rejareja" onclick="manzeseSetPriceType('rejareja')">Rejareja (Retail)</button>
          <button class="price-type-btn" id="manzese-btn-jumla" onclick="manzeseSetPriceType('jumla')">Jumla (Wholesale)</button>
        </div>
        <div id="manzese-cart" style="margin-top:10px;max-height:260px;overflow-y:auto">
          <div class="cart-empty">No items yet<br/><small>Click a product to add</small></div>
        </div>
        <div class="pos-totals" style="margin-top:10px">
          <div class="pos-total-row"><span>Subtotal</span><span id="manzese-subtotal">TZS 0</span></div>
          <div class="pos-total-row"><span>Discount (TZS)</span><input type="number" id="manzese-discount" class="discount-input" value="0" min="0" oninput="manzeseUpdateTotals()"/></div>
          <div class="pos-total-row grand"><span>TOTAL</span><span id="manzese-total">TZS 0</span></div>
        </div>
        <div class="pay-methods" style="margin-top:10px">
          <button class="pay-method active" id="manzese-pay-cash" onclick="manzeseSetPayMethod('cash')">Cash</button>
          <button class="pay-method" id="manzese-pay-lipa" onclick="manzeseSetPayMethod('lipa')">Lipa</button>
          <button class="pay-method" id="manzese-pay-bank" onclick="manzeseSetPayMethod('bank')">Bank</button>
          <button class="pay-method" id="manzese-pay-debt" onclick="manzeseOpenDebtModal()">Debt</button>
        </div>
        <button class="pay-btn" style="margin-top:10px;width:100%" onclick="manzeseProcessSale()">Complete Sale & Print</button>
      </div>
    </div>
  </div>
</div>

<!-- Receipt Modal -->
<div class="modal-overlay" id="manzese-receipt-modal" data-dismiss="true">
  <div class="modal" style="width:380px">
    <div class="modal-header">
      <span class="modal-title">Receipt</span>
      <button class="modal-close" onclick="closeModal('manzese-receipt-modal')">&times;</button>
    </div>
    <div class="modal-body" id="manzese-receipt-content"></div>
    <div class="modal-footer">
      <button class="btn btn-outline" onclick="closeModal('manzese-receipt-modal')">Close</button>
      <button class="btn btn-primary" onclick="printReceipt('#manzese-receipt-content .receipt-box')">Print</button>
    </div>
  </div>
</div>

<!-- Debt Details Modal -->
<div class="modal-overlay" id="manzese-debt-modal" data-dismiss="true">
  <div class="modal" style="width:380px">
    <div class="modal-header">
      <span class="modal-title">Debt Sale Details</span>
      <button class="modal-close" onclick="closeModal('manzese-debt-modal')">&times;</button>
    </div>
    <div class="modal-body">
      <div style="margin-bottom:14px;padding:14px;background:var(--bg3);border-radius:10px">
        <div style="font-size:13px;color:var(--text2)">Total Sale: <strong id="manzese-debt-total-display" style="color:var(--text)"></strong></div>
      </div>
      <div class="form-group"><label class="form-label">Amount Paid Now (TZS)</label><input type="number" id="manzese-debt-amount-paid" class="form-control" value="0" min="0" oninput="manzeseUpdateDebtBalance()"/></div>
      <div class="form-group"><label class="form-label">Remaining Balance</label><input type="text" id="manzese-debt-balance-display" class="form-control" readonly/></div>
      <div class="form-group"><label class="form-label">Due Date *</label><input type="date" id="manzese-debt-due-date" class="form-control"/></div>
    </div>
    <div class="modal-footer">
      <button type="button" class="btn btn-outline" onclick="closeModal('manzese-debt-modal')">Cancel</button>
      <button type="button" class="btn btn-primary" onclick="manzeseConfirmDebtModal()">Confirm</button>
    </div>
  </div>
</div>

<?php
$extra_js = <<<'JS'
<script>
let manzeseCart = [], manzesePriceType = 'rejareja', manzesePayMethod = 'cash', manzeseDebtAmountPaid = 0, manzeseDebtDueDate = '';

function manzeseFmt(n){return 'TZS '+(+n).toLocaleString();}

// --- Customer search box: filters the hidden <select id="manzese-customer-select"> ---
const manzeseCustomerOptions = Array.from(document.getElementById('manzese-customer-select').options).filter(o => o.value);

function manzeseSelectCustomer(id, label){
  const sel = document.getElementById('manzese-customer-select');
  sel.value = id;
  document.getElementById('manzese-customer-search').value = label;
  document.getElementById('manzese-customer-search-results').style.display = 'none';
}

function manzeseRenderCustomerResults(matches){
  const box = document.getElementById('manzese-customer-search-results');
  if(!matches.length){ box.style.display='none'; box.innerHTML=''; return; }
  box.innerHTML = matches.slice(0,50).map(o =>
    `<div class="customer-result-item" data-id="${o.value}" style="padding:8px 12px;cursor:pointer;font-size:12px;border-bottom:1px solid var(--border2)" onmousedown="manzeseSelectCustomer('${o.value}', this.textContent)">${o.text}</div>`
  ).join('');
  box.style.display = 'block';
}

document.getElementById('manzese-customer-search')?.addEventListener('input', (e) => {
  const q = e.target.value.trim().toLowerCase();
  if(!q){ document.getElementById('manzese-customer-select').value=''; document.getElementById('manzese-customer-search-results').style.display='none'; return; }
  manzeseRenderCustomerResults(manzeseCustomerOptions.filter(o => o.text.toLowerCase().includes(q)));
});

document.getElementById('manzese-customer-search')?.addEventListener('focus', (e) => {
  const q = e.target.value.trim().toLowerCase();
  manzeseRenderCustomerResults(q ? manzeseCustomerOptions.filter(o => o.text.toLowerCase().includes(q)) : manzeseCustomerOptions);
});

document.addEventListener('click', (e) => {
  if(!e.target.closest('#manzese-customer-search') && !e.target.closest('#manzese-customer-search-results')){
    document.getElementById('manzese-customer-search-results').style.display = 'none';
  }
});

function manzeseAddToCart(el){
  if(el.classList.contains('out-of-stock')){showToast('Out of stock!','error');return;}
  const id = el.dataset.id;
  const existing = manzeseCart.find(x=>x.id===id);
  if(existing){
    if(existing.qty>=parseInt(el.dataset.stock)){showToast('Not enough stock!','error');return;}
    existing.qty++;
  } else {
    manzeseCart.push({id,name:el.dataset.name,rejareja:+el.dataset.rejareja,jumla:+el.dataset.jumla,stock:+el.dataset.stock,unit:el.dataset.unit,qty:1});
  }
  manzeseRenderCart();
  showToast(el.dataset.name+' added!','info');
}

function manzeseChangeQty(id, delta){
  const item = manzeseCart.find(x=>x.id===id);
  if(!item) return;
  item.qty += delta;
  if(item.qty<=0) manzeseCart = manzeseCart.filter(x=>x.id!==id);
  manzeseRenderCart();
}

function manzeseRenderCart(){
  const el = document.getElementById('manzese-cart');
  if(!manzeseCart.length){el.innerHTML='<div class="cart-empty">No items yet<br/><small>Click a product to add</small></div>';manzeseUpdateTotals();return;}
  el.innerHTML = manzeseCart.map(item=>`
    <div class="cart-item">
      <div class="cart-item-name">${item.name}<small>${manzeseFmt(item[manzesePriceType])} each</small></div>
      <div class="cart-qty">
        <button class="qty-btn" onclick="manzeseChangeQty('${item.id}',-1)">−</button>
        <span class="qty-val">${item.qty}</span>
        <button class="qty-btn" onclick="manzeseChangeQty('${item.id}',1)">+</button>
      </div>
      <div class="cart-item-price">${manzeseFmt(item[manzesePriceType]*item.qty)}</div>
    </div>`).join('');
  manzeseUpdateTotals();
}

function manzeseSetPriceType(type){
  manzesePriceType = type;
  document.getElementById('manzese-btn-rejareja').classList.toggle('active', type==='rejareja');
  document.getElementById('manzese-btn-jumla').classList.toggle('active', type==='jumla');
  manzeseRenderCart();
}

function manzeseSetPayMethod(m){
  manzesePayMethod = m;
  ['cash','lipa','bank','debt'].forEach(x=>document.getElementById('manzese-pay-'+x).classList.toggle('active',x===m));
}

function manzeseOpenDebtModal(){
  if(!manzeseCart.length){showToast('Cart is empty!','error');return;}
  if(!document.getElementById('manzese-customer-select').value){showToast('Select a customer for debt sales','error');return;}
  const total = manzeseGetTotal();
  document.getElementById('manzese-debt-total-display').textContent = manzeseFmt(total);
  document.getElementById('manzese-debt-amount-paid').value = 0;
  document.getElementById('manzese-debt-amount-paid').max = total;
  document.getElementById('manzese-debt-balance-display').value = manzeseFmt(total);
  const d = new Date(); d.setDate(d.getDate()+30);
  document.getElementById('manzese-debt-due-date').value = d.toISOString().slice(0,10);
  openModal('manzese-debt-modal');
}

function manzeseUpdateDebtBalance(){
  const total = manzeseGetTotal();
  let paid = +document.getElementById('manzese-debt-amount-paid').value || 0;
  if(paid<0) paid = 0;
  if(paid>total) paid = total;
  document.getElementById('manzese-debt-balance-display').value = manzeseFmt(total-paid);
}

function manzeseConfirmDebtModal(){
  const total = manzeseGetTotal();
  let paid = +document.getElementById('manzese-debt-amount-paid').value || 0;
  if(paid<0) paid = 0;
  if(paid>total) paid = total;
  const due = document.getElementById('manzese-debt-due-date').value;
  if(!due){showToast('Due date is required','error');return;}
  manzeseDebtAmountPaid = paid;
  manzeseDebtDueDate = due;
  manzeseSetPayMethod('debt');
  closeModal('manzese-debt-modal');
}

function manzeseGetSubtotal(){ return manzeseCart.reduce((s,i)=>s+i[manzesePriceType]*i.qty,0); }
function manzeseGetDiscount(){
  const sub = manzeseGetSubtotal();
  let d = +document.getElementById('manzese-discount').value || 0;
  if(d<0) d = 0;
  if(d>sub) d = sub;
  return d;
}
function manzeseGetTotal(){ return manzeseGetSubtotal() - manzeseGetDiscount(); }

function manzeseUpdateTotals(){
  document.getElementById('manzese-subtotal').textContent = manzeseFmt(manzeseGetSubtotal());
  document.getElementById('manzese-total').textContent = manzeseFmt(manzeseGetTotal());
}

function manzeseProcessSale(){
  if(!manzeseCart.length){showToast('Cart is empty!','error');return;}
  const sub = manzeseGetSubtotal();
  const discount = manzeseGetDiscount();
  const total = manzeseGetTotal();
  const customerId = document.getElementById('manzese-customer-select').value;
  const customerName = document.getElementById('manzese-customer-select').selectedOptions[0].text;
  const salesRepId = document.getElementById('manzese-sales-rep-select').value;
  const salesRepName = salesRepId ? document.getElementById('manzese-sales-rep-select').selectedOptions[0].text : '';
  const csrfToken = document.querySelector('meta[name="csrf-token"]')?.content || '';

  fetch('api/manzese_sales.php', {
    method:'POST',
    headers:{'Content-Type':'application/json','X-CSRF-Token':csrfToken},
    body: JSON.stringify({cart:manzeseCart,priceType:manzesePriceType,payMethod:manzesePayMethod,discount,total,sub,customerId,customerName:customerId?customerName:'Walk-in',salesRepId,debtAmountPaid:manzesePayMethod==='debt'?manzeseDebtAmountPaid:0,debtDueDate:manzesePayMethod==='debt'?manzeseDebtDueDate:''})
  })
  .then(r=>r.json())
  .then(data=>{
    if(data.success){
      manzeseShowReceipt(data.receipt_number, total, sub, discount, customerId?customerName:'Walk-in', salesRepName);
      manzeseCart=[];
      document.getElementById('manzese-discount').value = 0;
      document.getElementById('manzese-customer-select').value = '';
      document.getElementById('manzese-customer-search').value = '';
      document.getElementById('manzese-sales-rep-select').value = '';
      manzeseDebtAmountPaid = 0;
      manzeseDebtDueDate = '';
      manzeseSetPayMethod('cash');
      manzeseRenderCart();
    } else showToast(data.message||'Error!','error');
  }).catch(()=>showToast('Connection error!','error'));
}

function manzeseShowReceipt(rno, total, sub, discount, customerName, salesRepName){
  const date = new Date().toLocaleString('en-TZ');
  const items = manzeseCart.map(i=>`<div class="receipt-row"><span>${i.name} x${i.qty}</span><span>${manzeseFmt(i[manzesePriceType]*i.qty)}</span></div>`).join('');
  const discountLine = discount>0 ? `<div class="receipt-row"><span>Discount:</span><span>-${manzeseFmt(discount)}</span></div>` : '';
  const repLine = salesRepName ? `<div class="receipt-row"><span>Sales Rep:</span><span>${salesRepName}</span></div>` : '';
  document.getElementById('manzese-receipt-content').innerHTML = `
    <div class="receipt-box">
      <div class="receipt-header">
        <div class="receipt-company">Z-SERIES PRODUCTS — MANZESE BRANCH</div>
        <div class="receipt-sub">+255 755 059 387</div>
      </div>
      <div class="receipt-row"><span>Receipt:</span><span>${rno}</span></div>
      <div class="receipt-row"><span>Date:</span><span>${date}</span></div>
      <div class="receipt-row"><span>Customer:</span><span>${customerName}</span></div>
      ${repLine}
      <div class="receipt-row"><span>Payment:</span><span>${manzesePayMethod.toUpperCase()}</span></div>
      <div class="receipt-row"><span>Type:</span><span>${manzesePriceType.toUpperCase()}</span></div>
      <hr class="receipt-divider"/>
      ${items}
      <hr class="receipt-divider"/>
      <div class="receipt-row"><span>Subtotal:</span><span>${manzeseFmt(sub)}</span></div>
      ${discountLine}
      <div class="receipt-row receipt-total"><span>TOTAL:</span><span>${manzeseFmt(total)}</span></div>
      <div class="receipt-footer"><div>Thank you for your business!</div><div>Z-Series Products © 2026</div></div>
    </div>`;
  openModal('manzese-receipt-modal');
}

document.addEventListener('DOMContentLoaded', manzeseRenderCart);
</script>
JS;
require_once 'includes/footer.php';
?>
