<?php
$page_title = 'Bustani POS';
$content_class = 'content premium-content';
require_once 'includes/header.php';
requirePrivilege('bustani');

$products_result = $conn->query("SELECT * FROM bustani_products WHERE status='active' ORDER BY name");
$products = [];
while ($p = $products_result->fetch_assoc()) $products[] = $p;

$customers_result = $conn->query("SELECT * FROM bustani_customers WHERE status='active' ORDER BY name");
$customers = [];
while ($c = $customers_result->fetch_assoc()) $customers[] = $c;

$sales_reps_result = $conn->query("SELECT id, name FROM bustani_employees WHERE status='active' ORDER BY name");
$sales_reps = [];
while ($r = $sales_reps_result->fetch_assoc()) $sales_reps[] = $r;
?>
<div class="no-print" style="margin-bottom:16px"><a href="bustani.php" class="btn btn-outline btn-sm">&larr; Bustani</a></div>

<div class="card">
  <div class="card-header"><span class="card-title">Sell Bustani Products</span></div>
  <div class="card-body">
    <div style="display:flex;gap:16px;flex-wrap:wrap">
      <div style="flex:2;min-width:280px">
        <div class="pos-products" id="bustani-products-grid" style="display:grid;grid-template-columns:repeat(auto-fill,minmax(150px,1fr));gap:10px">
          <?php foreach ($products as $p): ?>
          <div class="pos-product <?= $p['stock']==0?'out-of-stock':'' ?>"
               data-id="<?= $p['id'] ?>"
               data-name="<?= htmlspecialchars($p['name']) ?>"
               data-rejareja="<?= $p['rejareja_price'] ?>"
               data-jumla="<?= $p['jumla_price'] ?>"
               data-stock="<?= $p['stock'] ?>"
               data-unit="<?= htmlspecialchars($p['unit']) ?>"
               onclick="bustaniAddToCart(this)">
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
          <div style="color:var(--text3);padding:12px">No Bustani products yet — add one in <a href="bustani_inventory.php">Inventory</a>.</div>
          <?php endif; ?>
        </div>
      </div>
      <div style="flex:1;min-width:260px">
        <div style="position:relative;margin-bottom:10px">
          <input type="text" class="form-control" id="bustani-customer-search" style="font-size:12px" placeholder="Walk-in Customer — search to select..." autocomplete="off"/>
          <div id="bustani-customer-search-results" style="display:none;position:absolute;z-index:20;top:100%;left:0;right:0;max-height:220px;overflow-y:auto;background:var(--card-bg);border:1px solid var(--border);border-radius:8px;margin-top:4px;box-shadow:0 8px 20px rgba(0,0,0,0.35)"></div>
        </div>
        <select id="bustani-customer-select" style="display:none">
          <option value="">Walk-in Customer</option>
          <?php foreach ($customers as $c): ?>
          <option value="<?= $c['id'] ?>"><?= htmlspecialchars($c['name']) ?></option>
          <?php endforeach; ?>
        </select>
        <select class="form-control" id="bustani-sales-rep-select" style="font-size:12px;margin-bottom:10px">
          <option value="">— Sales Rep (optional) —</option>
          <?php foreach ($sales_reps as $r): ?>
          <option value="<?= $r['id'] ?>"><?= htmlspecialchars($r['name']) ?></option>
          <?php endforeach; ?>
        </select>
        <div class="price-type-btns">
          <button class="price-type-btn active" id="bustani-btn-rejareja" onclick="bustaniSetPriceType('rejareja')">Rejareja (Retail)</button>
          <button class="price-type-btn" id="bustani-btn-jumla" onclick="bustaniSetPriceType('jumla')">Jumla (Wholesale)</button>
        </div>
        <div id="bustani-cart" style="margin-top:10px;max-height:260px;overflow-y:auto">
          <div class="cart-empty">No items yet<br/><small>Click a product to add</small></div>
        </div>
        <div class="pos-totals" style="margin-top:10px">
          <div class="pos-total-row"><span>Subtotal</span><span id="bustani-subtotal">TZS 0</span></div>
          <div class="pos-total-row"><span>Discount (TZS)</span><input type="number" id="bustani-discount" class="discount-input" value="0" min="0" oninput="bustaniUpdateTotals()"/></div>
          <div class="pos-total-row grand"><span>TOTAL</span><span id="bustani-total">TZS 0</span></div>
        </div>
        <div class="pay-methods" style="margin-top:10px">
          <button class="pay-method active" id="bustani-pay-cash" onclick="bustaniSetPayMethod('cash')">Cash</button>
          <button class="pay-method" id="bustani-pay-lipa" onclick="bustaniSetPayMethod('lipa')">Lipa</button>
          <button class="pay-method" id="bustani-pay-bank" onclick="bustaniSetPayMethod('bank')">Bank</button>
          <button class="pay-method" id="bustani-pay-debt" onclick="bustaniOpenDebtModal()">Debt</button>
        </div>
        <button class="pay-btn" style="margin-top:10px;width:100%" onclick="bustaniProcessSale()">Complete Sale & Print</button>
      </div>
    </div>
  </div>
</div>

<!-- Receipt Modal -->
<div class="modal-overlay" id="bustani-receipt-modal" data-dismiss="true">
  <div class="modal" style="width:380px">
    <div class="modal-header">
      <span class="modal-title">Receipt</span>
      <button class="modal-close" onclick="closeModal('bustani-receipt-modal')">&times;</button>
    </div>
    <div class="modal-body" id="bustani-receipt-content"></div>
    <div class="modal-footer">
      <button class="btn btn-outline" onclick="closeModal('bustani-receipt-modal')">Close</button>
      <button class="btn btn-primary" onclick="printReceipt('#bustani-receipt-content .receipt-box')">Print</button>
    </div>
  </div>
</div>

<!-- Debt Details Modal -->
<div class="modal-overlay" id="bustani-debt-modal" data-dismiss="true">
  <div class="modal" style="width:380px">
    <div class="modal-header">
      <span class="modal-title">Debt Sale Details</span>
      <button class="modal-close" onclick="closeModal('bustani-debt-modal')">&times;</button>
    </div>
    <div class="modal-body">
      <div style="margin-bottom:14px;padding:14px;background:var(--bg3);border-radius:10px">
        <div style="font-size:13px;color:var(--text2)">Total Sale: <strong id="bustani-debt-total-display" style="color:var(--text)"></strong></div>
      </div>
      <div class="form-group"><label class="form-label">Amount Paid Now (TZS)</label><input type="number" id="bustani-debt-amount-paid" class="form-control" value="0" min="0" oninput="bustaniUpdateDebtBalance()"/></div>
      <div class="form-group"><label class="form-label">Remaining Balance</label><input type="text" id="bustani-debt-balance-display" class="form-control" readonly/></div>
      <div class="form-group"><label class="form-label">Due Date *</label><input type="date" id="bustani-debt-due-date" class="form-control"/></div>
    </div>
    <div class="modal-footer">
      <button type="button" class="btn btn-outline" onclick="closeModal('bustani-debt-modal')">Cancel</button>
      <button type="button" class="btn btn-primary" onclick="bustaniConfirmDebtModal()">Confirm</button>
    </div>
  </div>
</div>

<?php
$extra_js = <<<'JS'
<script>
let bustaniCart = [], bustaniPriceType = 'rejareja', bustaniPayMethod = 'cash', bustaniDebtAmountPaid = 0, bustaniDebtDueDate = '';

function bustaniFmt(n){return 'TZS '+(+n).toLocaleString();}

// --- Customer search box: filters the hidden <select id="bustani-customer-select"> ---
const bustaniCustomerOptions = Array.from(document.getElementById('bustani-customer-select').options).filter(o => o.value);

function bustaniSelectCustomer(id, label){
  const sel = document.getElementById('bustani-customer-select');
  sel.value = id;
  document.getElementById('bustani-customer-search').value = label;
  document.getElementById('bustani-customer-search-results').style.display = 'none';
}

function bustaniRenderCustomerResults(matches){
  const box = document.getElementById('bustani-customer-search-results');
  if(!matches.length){ box.style.display='none'; box.innerHTML=''; return; }
  box.innerHTML = matches.slice(0,50).map(o =>
    `<div class="customer-result-item" data-id="${o.value}" style="padding:8px 12px;cursor:pointer;font-size:12px;border-bottom:1px solid var(--border2)" onmousedown="bustaniSelectCustomer('${o.value}', this.textContent)">${o.text}</div>`
  ).join('');
  box.style.display = 'block';
}

document.getElementById('bustani-customer-search')?.addEventListener('input', (e) => {
  const q = e.target.value.trim().toLowerCase();
  if(!q){ document.getElementById('bustani-customer-select').value=''; document.getElementById('bustani-customer-search-results').style.display='none'; return; }
  bustaniRenderCustomerResults(bustaniCustomerOptions.filter(o => o.text.toLowerCase().includes(q)));
});

document.getElementById('bustani-customer-search')?.addEventListener('focus', (e) => {
  const q = e.target.value.trim().toLowerCase();
  bustaniRenderCustomerResults(q ? bustaniCustomerOptions.filter(o => o.text.toLowerCase().includes(q)) : bustaniCustomerOptions);
});

document.addEventListener('click', (e) => {
  if(!e.target.closest('#bustani-customer-search') && !e.target.closest('#bustani-customer-search-results')){
    document.getElementById('bustani-customer-search-results').style.display = 'none';
  }
});

function bustaniAddToCart(el){
  if(el.classList.contains('out-of-stock')){showToast('Out of stock!','error');return;}
  const id = el.dataset.id;
  const existing = bustaniCart.find(x=>x.id===id);
  if(existing){
    if(existing.qty>=parseInt(el.dataset.stock)){showToast('Not enough stock!','error');return;}
    existing.qty++;
  } else {
    bustaniCart.push({id,name:el.dataset.name,rejareja:+el.dataset.rejareja,jumla:+el.dataset.jumla,stock:+el.dataset.stock,unit:el.dataset.unit,qty:1});
  }
  bustaniRenderCart();
  showToast(el.dataset.name+' added!','info');
}

function bustaniChangeQty(id, delta){
  const item = bustaniCart.find(x=>x.id===id);
  if(!item) return;
  item.qty += delta;
  if(item.qty<=0) bustaniCart = bustaniCart.filter(x=>x.id!==id);
  bustaniRenderCart();
}

function bustaniRenderCart(){
  const el = document.getElementById('bustani-cart');
  if(!bustaniCart.length){el.innerHTML='<div class="cart-empty">No items yet<br/><small>Click a product to add</small></div>';bustaniUpdateTotals();return;}
  el.innerHTML = bustaniCart.map(item=>`
    <div class="cart-item">
      <div class="cart-item-name">${item.name}<small>${bustaniFmt(item[bustaniPriceType])} each</small></div>
      <div class="cart-qty">
        <button class="qty-btn" onclick="bustaniChangeQty('${item.id}',-1)">−</button>
        <span class="qty-val">${item.qty}</span>
        <button class="qty-btn" onclick="bustaniChangeQty('${item.id}',1)">+</button>
      </div>
      <div class="cart-item-price">${bustaniFmt(item[bustaniPriceType]*item.qty)}</div>
    </div>`).join('');
  bustaniUpdateTotals();
}

function bustaniSetPriceType(type){
  bustaniPriceType = type;
  document.getElementById('bustani-btn-rejareja').classList.toggle('active', type==='rejareja');
  document.getElementById('bustani-btn-jumla').classList.toggle('active', type==='jumla');
  bustaniRenderCart();
}

function bustaniSetPayMethod(m){
  bustaniPayMethod = m;
  ['cash','lipa','bank','debt'].forEach(x=>document.getElementById('bustani-pay-'+x).classList.toggle('active',x===m));
}

function bustaniOpenDebtModal(){
  if(!bustaniCart.length){showToast('Cart is empty!','error');return;}
  if(!document.getElementById('bustani-customer-select').value){showToast('Select a customer for debt sales','error');return;}
  const total = bustaniGetTotal();
  document.getElementById('bustani-debt-total-display').textContent = bustaniFmt(total);
  document.getElementById('bustani-debt-amount-paid').value = 0;
  document.getElementById('bustani-debt-amount-paid').max = total;
  document.getElementById('bustani-debt-balance-display').value = bustaniFmt(total);
  const d = new Date(); d.setDate(d.getDate()+30);
  document.getElementById('bustani-debt-due-date').value = d.toISOString().slice(0,10);
  openModal('bustani-debt-modal');
}

function bustaniUpdateDebtBalance(){
  const total = bustaniGetTotal();
  let paid = +document.getElementById('bustani-debt-amount-paid').value || 0;
  if(paid<0) paid = 0;
  if(paid>total) paid = total;
  document.getElementById('bustani-debt-balance-display').value = bustaniFmt(total-paid);
}

function bustaniConfirmDebtModal(){
  const total = bustaniGetTotal();
  let paid = +document.getElementById('bustani-debt-amount-paid').value || 0;
  if(paid<0) paid = 0;
  if(paid>total) paid = total;
  const due = document.getElementById('bustani-debt-due-date').value;
  if(!due){showToast('Due date is required','error');return;}
  bustaniDebtAmountPaid = paid;
  bustaniDebtDueDate = due;
  bustaniSetPayMethod('debt');
  closeModal('bustani-debt-modal');
}

function bustaniGetSubtotal(){ return bustaniCart.reduce((s,i)=>s+i[bustaniPriceType]*i.qty,0); }
function bustaniGetDiscount(){
  const sub = bustaniGetSubtotal();
  let d = +document.getElementById('bustani-discount').value || 0;
  if(d<0) d = 0;
  if(d>sub) d = sub;
  return d;
}
function bustaniGetTotal(){ return bustaniGetSubtotal() - bustaniGetDiscount(); }

function bustaniUpdateTotals(){
  document.getElementById('bustani-subtotal').textContent = bustaniFmt(bustaniGetSubtotal());
  document.getElementById('bustani-total').textContent = bustaniFmt(bustaniGetTotal());
}

function bustaniProcessSale(){
  if(!bustaniCart.length){showToast('Cart is empty!','error');return;}
  const sub = bustaniGetSubtotal();
  const discount = bustaniGetDiscount();
  const total = bustaniGetTotal();
  const customerId = document.getElementById('bustani-customer-select').value;
  const customerName = document.getElementById('bustani-customer-select').selectedOptions[0].text;
  const salesRepId = document.getElementById('bustani-sales-rep-select').value;
  const salesRepName = salesRepId ? document.getElementById('bustani-sales-rep-select').selectedOptions[0].text : '';
  const csrfToken = document.querySelector('meta[name="csrf-token"]')?.content || '';

  fetch('api/bustani_sales.php', {
    method:'POST',
    headers:{'Content-Type':'application/json','X-CSRF-Token':csrfToken},
    body: JSON.stringify({cart:bustaniCart,priceType:bustaniPriceType,payMethod:bustaniPayMethod,discount,total,sub,customerId,customerName:customerId?customerName:'Walk-in',salesRepId,debtAmountPaid:bustaniPayMethod==='debt'?bustaniDebtAmountPaid:0,debtDueDate:bustaniPayMethod==='debt'?bustaniDebtDueDate:''})
  })
  .then(r=>r.json())
  .then(data=>{
    if(data.success){
      bustaniShowReceipt(data.receipt_number, total, sub, discount, customerId?customerName:'Walk-in', salesRepName);
      bustaniCart=[];
      document.getElementById('bustani-discount').value = 0;
      document.getElementById('bustani-customer-select').value = '';
      document.getElementById('bustani-customer-search').value = '';
      document.getElementById('bustani-sales-rep-select').value = '';
      bustaniDebtAmountPaid = 0;
      bustaniDebtDueDate = '';
      bustaniSetPayMethod('cash');
      bustaniRenderCart();
    } else showToast(data.message||'Error!','error');
  }).catch(()=>showToast('Connection error!','error'));
}

function bustaniShowReceipt(rno, total, sub, discount, customerName, salesRepName){
  const date = new Date().toLocaleString('en-TZ');
  const items = bustaniCart.map(i=>`<div class="receipt-row"><span>${i.name} x${i.qty}</span><span>${bustaniFmt(i[bustaniPriceType]*i.qty)}</span></div>`).join('');
  const discountLine = discount>0 ? `<div class="receipt-row"><span>Discount:</span><span>-${bustaniFmt(discount)}</span></div>` : '';
  const repLine = salesRepName ? `<div class="receipt-row"><span>Sales Rep:</span><span>${salesRepName}</span></div>` : '';
  document.getElementById('bustani-receipt-content').innerHTML = `
    <div class="receipt-box">
      <div class="receipt-header">
        <div class="receipt-company">Z-SERIES PRODUCTS — BUSTANI</div>
        <div class="receipt-sub">+255 755 059 387</div>
      </div>
      <div class="receipt-row"><span>Receipt:</span><span>${rno}</span></div>
      <div class="receipt-row"><span>Date:</span><span>${date}</span></div>
      <div class="receipt-row"><span>Customer:</span><span>${customerName}</span></div>
      ${repLine}
      <div class="receipt-row"><span>Payment:</span><span>${bustaniPayMethod.toUpperCase()}</span></div>
      <div class="receipt-row"><span>Type:</span><span>${bustaniPriceType.toUpperCase()}</span></div>
      <hr class="receipt-divider"/>
      ${items}
      <hr class="receipt-divider"/>
      <div class="receipt-row"><span>Subtotal:</span><span>${bustaniFmt(sub)}</span></div>
      ${discountLine}
      <div class="receipt-row receipt-total"><span>TOTAL:</span><span>${bustaniFmt(total)}</span></div>
      <div class="receipt-footer"><div>Thank you for your business!</div><div>Z-Series Products © 2026</div></div>
    </div>`;
  openModal('bustani-receipt-modal');
}

document.addEventListener('DOMContentLoaded', bustaniRenderCart);
</script>
JS;
require_once 'includes/footer.php';
?>
