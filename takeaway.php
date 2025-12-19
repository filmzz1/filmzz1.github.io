<?php
// -----------------------------
// takeaway.php : หน้า "สั่งกลับบ้าน"
// -----------------------------
error_reporting(E_ALL);
ini_set('display_errors', 1);

require 'db.php';

// -----------------------------
// หา/สร้าง "โต๊ะกลับบ้าน" ในตาราง tables
// -----------------------------
$takeawayName = 'กลับบ้าน';

$stmt = $conn->prepare("SELECT id FROM tables WHERE name = ? LIMIT 1");
$stmt->bind_param("s", $takeawayName);
$stmt->execute();
$res  = $stmt->get_result();
$row  = $res->fetch_assoc();
$stmt->close();

if ($row) {
    $tableId = (int)$row['id'];
} else {
    $stmt = $conn->prepare("INSERT INTO tables (name) VALUES (?)");
    $stmt->bind_param("s", $takeawayName);
    $stmt->execute();
    $tableId = $stmt->insert_id;
    $stmt->close();
}

$message          = "";
$lastOrderId      = null;
$lastOrderTotal   = 0.0;
$justWaitingState = false; // true เมื่อเพิ่งเปลี่ยนเป็น waiting_confirm

// -----------------------------
// จัดการ POST
// 1) cart_data      -> สร้างบิล (status = open, payment_method=transfer)
// 2) confirm_paid   -> เปลี่ยนเป็น waiting_confirm
// -----------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    // ขั้นที่ 1 : ลูกค้ากดยืนยันสั่งกลับบ้าน (สร้างบิลใหม่)
    if (isset($_POST['cart_data'])) {

        $cartData = json_decode($_POST['cart_data'], true);

        if (json_last_error() === JSON_ERROR_NONE && is_array($cartData) && count($cartData) > 0) {

            $status  = 'open';
            $payment = 'transfer';

            // สร้าง order
            $stmt = $conn->prepare("
                INSERT INTO orders (table_id, status, payment_method)
                VALUES (?,?,?)
            ");
            $stmt->bind_param("iss", $tableId, $status, $payment);
            $stmt->execute();
            $orderId = $stmt->insert_id;
            $stmt->close();

            // เพิ่มรายการ order_items
            $orderTotal = 0;
            $stmtMenu = $conn->prepare("SELECT price FROM menu_items WHERE id = ?");
            foreach ($cartData as $item) {
                if (!isset($item['id']) || !isset($item['qty'])) continue;

                $menuId = (int)$item['id'];
                $qty    = max(1, (int)$item['qty']);

                $stmtMenu->bind_param("i", $menuId);
                $stmtMenu->execute();
                $res = $stmtMenu->get_result();
                if ($row = $res->fetch_assoc()) {
                    $price = (float)$row['price'];
                    $orderTotal += $qty * $price;

                    $stmtInsert = $conn->prepare("
                        INSERT INTO order_items (order_id, menu_item_id, qty, price)
                        VALUES (?,?,?,?)
                    ");
                    $stmtInsert->bind_param("iiid", $orderId, $menuId, $qty, $price);
                    $stmtInsert->execute();
                    $stmtInsert->close();
                }
            }
            $stmtMenu->close();

            $lastOrderId    = $orderId;
            $lastOrderTotal = $orderTotal;

            $message = "สร้างบิลสั่งกลับบ้านเรียบร้อยแล้ว กรุณาโอนเงินตามจำนวนที่กำหนด";

        } else {
            $message = "ไม่พบรายการในตะกร้าที่ส่งมา";
        }

    // ขั้นที่ 2 : ลูกค้ากดปุ่ม "ฉันโอนเงินแล้ว"
    } elseif (isset($_POST['confirm_paid'], $_POST['order_id'])) {

        $orderId = (int)$_POST['order_id'];

        // เปลี่ยนสถานะจาก open -> waiting_confirm
        $stmt = $conn->prepare("
            UPDATE orders
            SET status = 'waiting_confirm'
            WHERE id = ? AND table_id = ? AND status = 'open'
        ");
        $stmt->bind_param("ii", $orderId, $tableId);
        $stmt->execute();
        $updated = $stmt->affected_rows;
        $stmt->close();

        if ($updated > 0) {
            $message          = "ลูกค้าแจ้งโอนแล้ว กรุณารอให้ร้านตรวจสอบยอดเงิน";
            $justWaitingState = true;
        } else {
            $message = "ไม่สามารถอัปเดตบิลได้ (อาจถูกปิดบิลไปแล้ว หรือบิลไม่ถูกต้อง)";
        }
    }
}

// -----------------------------
// ดึงเมนูทั้งหมด
// -----------------------------
$menus = [];
$menuResult = $conn->query("SELECT * FROM menu_items ORDER BY id ASC");
while ($row = $menuResult->fetch_assoc()) {
    $menus[] = $row;
}

// map รูปเมนู
$imageMap = [
    1 => 'krapao.jpg',
    2 => 'fried_rice.jpg',
    3 => 'padthai.jpg',
    4 => 'water.jpg',
    5 => 'coke.jpg',
];

// map หมวดหมู่เมนู
$categoryMap = [
    1 => 'food',
    2 => 'food',
    3 => 'food',
    4 => 'drink',
    5 => 'drink',
];

// ประวัติสั่งกลับบ้านล่าสุด
$history = [];
$stmt = $conn->prepare("
    SELECT 
        o.id,
        o.created_at,
        o.status,
        o.payment_method,
        SUM(oi.qty * oi.price) AS total
    FROM orders o
    JOIN order_items oi ON oi.order_id = o.id
    WHERE o.table_id = ?
    GROUP BY o.id, o.created_at, o.status, o.payment_method
    ORDER BY o.id DESC
    LIMIT 10
");
$stmt->bind_param("i", $tableId);
$stmt->execute();
$hisRes = $stmt->get_result();
while ($row = $hisRes->fetch_assoc()) {
    $history[] = $row;
}
$stmt->close();
?>
<!doctype html>
<html lang="th">
<head>
  <meta charset="utf-8" />
  <meta name="viewport" content="width=device-width,initial-scale=1" />
  <title>เจ้นกแม่นน - สั่งกลับบ้าน</title>
  <style>
    :root{
      --bg:#f3f4f6;
      --card:#ffffff;
      --muted:#6b7280;
      --accent:#0f172a;
      --primary:#0ea5e9;
      --primary-soft:#e0f2fe;
      --danger:#dc2626;
      --radius:18px;
    }
    *{box-sizing:border-box;font-family:system-ui,-apple-system,"Segoe UI",sans-serif;}
    body{
      margin:0;
      background:radial-gradient(circle at top,#e0f2fe,#f9fafb);
      color:#020617;
      padding:16px;
    }
    .container{
      max-width:1150px;
      margin:0 auto;
    }
    .brand-card{
      background:linear-gradient(135deg,#0ea5e9,#22c55e);
      border-radius:24px;
      padding:18px 20px;
      color:white;
      box-shadow:0 20px 40px rgba(15,23,42,.4);
      margin-bottom:18px;
      display:flex;
      justify-content:space-between;
      gap:12px;
      align-items:flex-start;
    }
    .brand-main h1{
      margin:0 0 4px;
      font-size:1.6rem;
      letter-spacing:.03em;
    }
    .brand-main p{
      margin:0;
      font-size:.9rem;
      opacity:.95;
    }
    .brand-pill{
      padding:6px 12px;
      border-radius:999px;
      border:1px solid rgba(248,250,252,.7);
      font-size:.8rem;
      display:inline-flex;
      gap:6px;
      align-items:center;
      backdrop-filter:blur(10px);
      background:rgba(15,23,42,.15);
    }
    .card{
      background:var(--card);
      border-radius:var(--radius);
      padding:16px 18px;
      box-shadow:0 10px 25px rgba(15,23,42,.08);
      margin-bottom:16px;
    }
    .subtitle{
      margin:0;
      color:var(--muted);
      font-size:.9rem;
    }

    .layout-main{
      display:flex;
      gap:16px;
      align-items:flex-start;
      margin-bottom:16px;
    }
    .col-left{ flex:3; min-width:0; }
    .col-right{ flex:2; min-width:0; }

    .category-tabs{
      display:inline-flex;
      gap:6px;
      background:#e5f2ff;
      padding:4px;
      border-radius:999px;
      margin:4px 0 10px;
    }
    .cat-tab{
      border:none;
      border-radius:999px;
      padding:6px 12px;
      font-size:.8rem;
      cursor:pointer;
      background:transparent;
      color:#0f172a;
    }
    .cat-tab.active{
      background:#0ea5e9;
      color:white;
      box-shadow:0 6px 14px rgba(14,165,233,.35);
    }

    .menu-grid{
      display:grid;
      grid-template-columns:repeat(auto-fill,minmax(210px,1fr));
      gap:12px;
      margin-top:8px;
    }
    .menu-item{
      border-radius:14px;
      border:1px solid #e5e7eb;
      padding:10px 12px;
      display:flex;
      flex-direction:column;
      gap:6px;
      background:#ffffff;
      transition:transform .15s, box-shadow .15s, border-color .15s;
    }
    .menu-item:hover{
      transform:translateY(-3px);
      box-shadow:0 12px 22px rgba(15,23,42,.08);
      border-color:#bfdbfe;
    }
    .menu-img-wrap{
      width:100%;
      height:120px;
      border-radius:12px;
      overflow:hidden;
      background:#f3f4f6;
      margin-bottom:6px;
    }
    .menu-img-wrap img{
      width:100%;
      height:100%;
      object-fit:cover;
      display:block;
    }
    .menu-name{ font-weight:600; font-size:.95rem; }
    .menu-price{ color:var(--muted); font-size:.85rem; }

    .menu-form{
      display:flex;
      gap:6px;
      margin-top:4px;
      align-items:center;
    }
    input[type="number"]{
      width:64px;
      padding:6px 8px;
      border-radius:999px;
      border:1px solid #d1d5db;
      font-size:.9rem;
    }
    button{
      border:none;
      border-radius:999px;
      padding:6px 12px;
      font-size:.9rem;
      cursor:pointer;
    }
    .btn-primary{
      background:var(--primary);
      color:white;
    }
    .btn-primary:hover{
      opacity:.95;
      box-shadow:0 8px 16px rgba(14,165,233,.35);
    }
    .btn-outline{
      background:transparent;
      border:1px solid #d1d5db;
      color:#111827;
    }
    .btn-outline:hover{
      background:#f3f4f6;
    }
    .btn-danger{
      background: var(--danger);
      color:#ffffff;
      border:none;
    }
    .btn-danger:hover{ opacity:.9; }

    .message{
      margin-top:8px;
      color:#16a34a;
      font-size:.9rem;
    }
    table{
      width:100%;
      border-collapse:collapse;
      margin-top:8px;
      font-size:.9rem;
    }
    th,td{
      padding:6px 4px;
      border-bottom:1px solid #e5e7eb;
      text-align:left;
    }
    th{
      background:#f9fafb;
      font-weight:600;
      font-size:.8rem;
    }
    .text-right{text-align:right;}

    .status-open{color:#eab308;}
    .status-wait{color:#f97316;}
    .status-paid{color:#16a34a;}
    .pm-cash{color:#0f766e;}
    .pm-transfer{color:#1d4ed8;}

    .cart-footer{
      display:flex;
      justify-content:flex-end;
      align-items:center;
      gap:8px;
      margin-top:8px;
    }
    .qty-btn{
      border-radius:999px;
      border:1px solid #d1d5db;
      background:#f9fafb;
      width:26px;
      height:26px;
      padding:0;
      font-size:.9rem;
      line-height:1;
      cursor:pointer;
    }
    .qty-btn:hover{ background:#e5e7eb; }
    .cart-qty-wrap{
      display:flex;
      align-items:center;
      justify-content:flex-end;
      gap:4px;
    }

    @media (max-width: 768px){
      .layout-main{ flex-direction:column; }
      .brand-card{ flex-direction:column; }
    }
  </style>
</head>
<body>
  <div class="container">
    <!-- หัวร้าน -->
    <div class="brand-card">
      <div class="brand-main">
        <h1>เจ้นกแม่นน – สั่งกลับบ้าน</h1>
        <p>เลือกเมนูที่ต้องการ แล้วกดยืนยันสั่งกลับบ้าน จากนั้นโอนเงินผ่าน QR</p>
      </div>
      <div class="brand-pill">
        <span>โหมด</span>
        <span style="width:7px;height:7px;border-radius:999px;background:#22c55e;"></span>
        สั่งกลับบ้าน
      </div>
    </div>

    <?php if ($message): ?>
      <div class="card">
        <div class="message"><?= htmlspecialchars($message) ?></div>
      </div>
    <?php endif; ?>

    <?php if ($lastOrderId && $lastOrderTotal > 0 && !$justWaitingState): ?>
      <div class="card">
        <p class="subtitle" style="margin-bottom:4px;">
          บิลสั่งกลับบ้านสร้างเรียบร้อยแล้ว กรุณาโอนเงินตามจำนวนด้านล่าง
        </p>
        <p style="margin:0 0 4px;">
          ยอดที่ต้องชำระ: <strong><?= number_format($lastOrderTotal, 2) ?> บาท</strong>
        </p>
        <p style="margin:0 0 6px;">สแกน QR เพื่อโอนเงิน:</p>
        <img src="images/qr_promptpay.png"
             alt="QR พร้อมเพย์"
             style="max-width:220px;border-radius:12px;margin-top:4px;"><br><br>

        <form method="post" style="margin-top:4px;">
          <input type="hidden" name="order_id" value="<?= $lastOrderId ?>">
          <button type="submit"
                  name="confirm_paid"
                  value="1"
                  style="padding:6px 12px;border-radius:999px;border:none;background:#22c55e;color:white;cursor:pointer;">
            ✅ ฉันโอนเงินแล้ว
          </button>
        </form>
      </div>
    <?php endif; ?>

    <!-- ซ้าย: เมนู / ขวา: ตะกร้า -->
    <div class="layout-main">
      <div class="col-left">
        <div class="card">
          <h2 style="margin:0 0 4px;font-size:1.05rem;">เมนูสั่งกลับบ้าน</h2>
          <p class="subtitle">เลือกหมวดด้านล่าง แล้วเพิ่มเมนูลงตะกร้า</p>

          <div class="category-tabs">
            <button type="button" class="cat-tab active" data-cat="all">ทั้งหมด</button>
            <button type="button" class="cat-tab" data-cat="food">อาหาร</button>
            <button type="button" class="cat-tab" data-cat="drink">เครื่องดื่ม</button>
          </div>

          <div class="menu-grid">
            <?php foreach($menus as $menu): ?>
              <?php
                $imageFile = $imageMap[$menu['id']] ?? null;
                $cat       = $categoryMap[$menu['id']] ?? 'food';
              ?>
              <div class="menu-item" data-menu-id="<?= $menu['id'] ?>" data-category="<?= $cat ?>">
                <?php if ($imageFile): ?>
                  <div class="menu-img-wrap">
                    <img src="images/<?= htmlspecialchars($imageFile) ?>"
                         alt="<?= htmlspecialchars($menu['name']) ?>">
                  </div>
                <?php endif; ?>
                <div class="menu-name"><?= htmlspecialchars($menu['name']) ?></div>
                <div class="menu-price"><?= number_format($menu['price'], 2) ?> บาท</div>
                <div class="menu-form">
                  <input type="number" name="qty" min="1" value="1">
                  <button type="button"
                          class="btn-primary add-to-cart"
                          data-id="<?= $menu['id'] ?>"
                          data-name="<?= htmlspecialchars($menu['name']) ?>"
                          data-price="<?= $menu['price'] ?>">
                    เพิ่มลงตะกร้า
                  </button>
                </div>
              </div>
            <?php endforeach; ?>
          </div>
        </div>
      </div>

      <div class="col-right">
        <!-- ตะกร้า -->
        <form method="post" id="cart-form">
          <input type="hidden" name="cart_data" id="cart-data-input">
          <div class="card">
            <h2 style="margin:0 0 8px;font-size:1.05rem;">ตะกร้ากลับบ้าน</h2>
            <p class="subtitle" id="cart-empty">ยังไม่มีรายการในตะกร้า</p>

            <table id="cart-table" style="display:none;">
              <thead>
                <tr>
                  <th>เมนู</th>
                  <th class="text-right">จำนวน</th>
                  <th class="text-right">ราคา/หน่วย</th>
                  <th class="text-right">รวม</th>
                  <th></th>
                </tr>
              </thead>
              <tbody id="cart-body"></tbody>
              <tfoot>
                <tr>
                  <th colspan="3" class="text-right">ยอดรวมในตะกร้า</th>
                  <th class="text-right" id="cart-total">0.00 บาท</th>
                  <th></th>
                </tr>
              </tfoot>
            </table>

            <div class="cart-footer">
              <button type="button" class="btn-outline" id="btn-clear-cart">ล้างตะกร้า</button>
              <button type="button" class="btn-primary" id="btn-confirm">
                ยืนยันสั่งกลับบ้าน & โอนเงิน
              </button>
            </div>
          </div>
        </form>
      </div>
    </div>

    <!-- ประวัติสั่งกลับบ้าน -->
    <div class="card">
      <h2 style="margin:0 0 8px;font-size:1.05rem;">ประวัติสั่งกลับบ้าน (ล่าสุด)</h2>
      <?php if (count($history) > 0): ?>
        <table>
          <thead>
            <tr>
              <th>เลขบิล</th>
              <th>เวลา</th>
              <th class="text-right">ยอดรวม</th>
              <th>สถานะ</th>
              <th>การชำระเงิน</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach($history as $h): ?>
              <tr>
                <td>#<?= $h['id'] ?></td>
                <td><?= htmlspecialchars($h['created_at']) ?></td>
                <td class="text-right"><?= number_format($h['total'], 2) ?></td>
                <td>
                  <?php if ($h['status'] === 'open'): ?>
                    <span class="status-open">ยังไม่ยืนยันโอน</span>
                  <?php elseif ($h['status'] === 'waiting_confirm'): ?>
                    <span class="status-wait">ลูกค้าแจ้งโอนแล้ว</span>
                  <?php else: ?>
                    <span class="status-paid">ปิดบิลแล้ว</span>
                  <?php endif; ?>
                </td>
                <td>
                  <?php if ($h['payment_method'] === 'cash'): ?>
                    <span class="pm-cash">เงินสด</span>
                  <?php elseif ($h['payment_method'] === 'transfer'): ?>
                    <span class="pm-transfer">โอน</span>
                  <?php else: ?>
                    -
                  <?php endif; ?>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      <?php else: ?>
        <p class="subtitle">ยังไม่มีประวัติสั่งกลับบ้าน</p>
      <?php endif; ?>
    </div>
  </div>

  <!-- JS จัดการตะกร้า + หมวดหมู่ -->
  <script>
    const cart        = [];
    const cartEmpty   = document.getElementById('cart-empty');
    const cartTable   = document.getElementById('cart-table');
    const cartBody    = document.getElementById('cart-body');
    const cartTotalEl = document.getElementById('cart-total');
    const btnConfirm  = document.getElementById('btn-confirm');
    const btnClear    = document.getElementById('btn-clear-cart');
    const cartForm    = document.getElementById('cart-form');
    const cartDataInp = document.getElementById('cart-data-input');

    function renderCart() {
      if (cart.length === 0) {
        cartEmpty.style.display = 'block';
        cartTable.style.display = 'none';
        cartTotalEl.textContent = '0.00 บาท';
        return;
      }

      cartEmpty.style.display = 'none';
      cartTable.style.display = 'table';
      cartBody.innerHTML = '';

      let total = 0;

      cart.forEach((item, index) => {
        const row = document.createElement('tr');

        const nameTd = document.createElement('td');
        nameTd.textContent = item.name;
        row.appendChild(nameTd);

        const qtyTd = document.createElement('td');
        qtyTd.className = 'text-right';
        const wrap = document.createElement('div');
        wrap.className = 'cart-qty-wrap';

        const btnMinus = document.createElement('button');
        btnMinus.type = 'button';
        btnMinus.className = 'qty-btn';
        btnMinus.textContent = '-';

        const spanQty = document.createElement('span');
        spanQty.textContent = item.qty;

        const btnPlus = document.createElement('button');
        btnPlus.type = 'button';
        btnPlus.className = 'qty-btn';
        btnPlus.textContent = '+';

        btnMinus.addEventListener('click', () => {
          if (item.qty > 1) {
            item.qty--;
          } else {
            cart.splice(index, 1);
          }
          renderCart();
        });

        btnPlus.addEventListener('click', () => {
          item.qty++;
          renderCart();
        });

        wrap.appendChild(btnMinus);
        wrap.appendChild(spanQty);
        wrap.appendChild(btnPlus);
        qtyTd.appendChild(wrap);
        row.appendChild(qtyTd);

        const priceTd = document.createElement('td');
        priceTd.className = 'text-right';
        priceTd.textContent = item.price.toFixed(2);
        row.appendChild(priceTd);

        const sum = item.price * item.qty;
        total += sum;

        const sumTd = document.createElement('td');
        sumTd.className = 'text-right';
        sumTd.textContent = sum.toFixed(2);
        row.appendChild(sumTd);

        const actionTd = document.createElement('td');
        const btnRemove = document.createElement('button');
        btnRemove.type = 'button';
        btnRemove.className = 'btn-danger';
        btnRemove.textContent = '🗑️';
        btnRemove.addEventListener('click', () => {
          cart.splice(index, 1);
          renderCart();
        });
        actionTd.appendChild(btnRemove);
        row.appendChild(actionTd);

        cartBody.appendChild(row);
      });

      cartTotalEl.textContent = total.toFixed(2) + ' บาท';
    }

    document.querySelectorAll('.add-to-cart').forEach(btn => {
      btn.addEventListener('click', () => {
        const id    = parseInt(btn.dataset.id, 10);
        const name  = btn.dataset.name;
        const price = parseFloat(btn.dataset.price);

        const wrapper  = btn.closest('.menu-item');
        const qtyInput = wrapper.querySelector('input[name="qty"]');
        let qty = parseInt(qtyInput.value, 10);
        if (isNaN(qty) || qty <= 0) qty = 1;

        const existing = cart.find(i => i.id === id);
        if (existing) {
          existing.qty += qty;
        } else {
          cart.push({ id, name, price, qty });
        }
        renderCart();
      });
    });

    btnClear.addEventListener('click', () => {
      if (cart.length === 0) return;
      if (!confirm('ต้องการล้างตะกร้าทั้งหมดหรือไม่')) return;
      cart.length = 0;
      renderCart();
    });

    btnConfirm.addEventListener('click', () => {
      if (cart.length === 0) {
        alert('ยังไม่มีรายการในตะกร้า');
        return;
      }
      cartDataInp.value = JSON.stringify(cart);
      cartForm.submit();
    });

    const catTabs   = document.querySelectorAll('.cat-tab');
    const menuItems = document.querySelectorAll('.menu-item');

    catTabs.forEach(tab => {
      tab.addEventListener('click', () => {
        const cat = tab.dataset.cat;
        catTabs.forEach(t => t.classList.remove('active'));
        tab.classList.add('active');

        menuItems.forEach(item => {
          const itemCat = item.dataset.category || 'food';
          if (cat === 'all' || cat === itemCat) {
            item.style.display = '';
          } else {
            item.style.display = 'none';
          }
        });
      });
    });

    renderCart();
  </script>
</body>
</html>
