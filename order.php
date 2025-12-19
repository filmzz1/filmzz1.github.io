<?php
// -----------------------------
// สั่งอาหาร - เจ้นกแม่นน (order.php)
// -----------------------------
error_reporting(E_ALL);
ini_set('display_errors', 1);

require 'db.php';

$tableId = isset($_GET['table']) ? intval($_GET['table']) : 0;
if ($tableId <= 0) {
    die("ไม่พบหมายเลขโต๊ะ");
}

// ดึงข้อมูลโต๊ะ
$stmt = $conn->prepare("SELECT * FROM tables WHERE id = ?");
$stmt->bind_param("i", $tableId);
$stmt->execute();
$tableResult = $stmt->get_result();
$table = $tableResult->fetch_assoc();
$stmt->close();

if (!$table) {
    die("ไม่พบโต๊ะนี้ในระบบ");
}

// ฟังก์ชันหาหรือสร้างออเดอร์ที่ยังไม่ปิดบิลของโต๊ะนี้
function getOrCreateOpenOrder($conn, $tableId) {
    $stmt = $conn->prepare("SELECT id FROM orders WHERE table_id = ? AND status = 'open' LIMIT 1");
    $stmt->bind_param("i", $tableId);
    $stmt->execute();
    $res = $stmt->get_result();
    $row = $res->fetch_assoc();
    $stmt->close();

    if ($row) {
        return $row['id'];
    }

    $stmt = $conn->prepare("INSERT INTO orders (table_id) VALUES (?)");
    $stmt->bind_param("i", $tableId);
    $stmt->execute();
    $newId = $stmt->insert_id;
    $stmt->close();

    return $newId;
}

$message = "";

// ---------- รับตะกร้าจากฟอร์มแล้วบันทึกลงฐานข้อมูล ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['cart_data'])) {
    $cartData = json_decode($_POST['cart_data'], true);

    if (json_last_error() === JSON_ERROR_NONE && is_array($cartData) && count($cartData) > 0) {
        $orderId = getOrCreateOpenOrder($conn, $tableId);

        // เตรียม statement สำหรับดึงราคาเมนู
        $stmtMenu = $conn->prepare("SELECT price FROM menu_items WHERE id = ?");
        foreach ($cartData as $item) {
            if (!isset($item['id']) || !isset($item['qty'])) {
                continue;
            }
            $menuId = intval($item['id']);
            $qty    = max(1, intval($item['qty']));
            $size   = isset($item['size']) ? $item['size'] : 'ธรรมดา';

            $stmtMenu->bind_param("i", $menuId);
            $stmtMenu->execute();
            $res = $stmtMenu->get_result();
            if ($row = $res->fetch_assoc()) {
                $price = $row['price'];

                // ถ้าเลือก "พิเศษ" ให้บวกเพิ่ม 10 บาท
                if ($size === 'พิเศษ') {
                    $price += 10;
                }

                $stmtInsert = $conn->prepare("INSERT INTO order_items (order_id, menu_item_id, qty, price) VALUES (?,?,?,?)");
                $stmtInsert->bind_param("iiid", $orderId, $menuId, $qty, $price);
                $stmtInsert->execute();
                $stmtInsert->close();
            }
        }
        $stmtMenu->close();

        $message = "ส่งออเดอร์จากตะกร้าเรียบร้อยแล้ว";
    } else {
        $message = "ไม่พบรายการในตะกร้าที่ส่งมา";
    }
}

// ดึงเมนูทั้งหมดเก็บเป็น array
$menus = [];
$menuResult = $conn->query("SELECT * FROM menu_items ORDER BY id ASC");
while ($row = $menuResult->fetch_assoc()) {
    $menus[] = $row;
}

// map รูปภาพของแต่ละเมนู (id ของ menu_items → ชื่อไฟล์รูปในโฟลเดอร์ images)
$imageMap = [
    1 => 'krapao.jpg',      // ข้าวกะเพรา
    2 => 'fried_rice.jpg',  // ข้าวผัดกุ้ง
    3 => 'padthai.jpg',     // ผัดไทย
    4 => 'water.jpg',       // น้ำเปล่า
    5 => 'coke.jpg',        // โค้ก
];

// map หมวดของแต่ละเมนู (food / drink)
$categoryMap = [
    1 => 'food',
    2 => 'food',
    3 => 'food',
    4 => 'drink',
    5 => 'drink',
];

/*
  map ประเภทเมนูสำหรับตัวเลือกเพิ่มเติม:
  - spicy  = มีตัวเลือกเผ็ด (ไม่เผ็ด / น้อย / กลาง / มาก) + ขนาด
  - noodle = มีตัวเลือกผัก (ใส่ผัก / ไม่ใส่ผัก) + ขนาด
  - none   = ไม่มีตัวเลือกพิเศษ
*/
$optionTypeMap = [
    1 => 'spicy',   // ตัวอย่าง: id 1 เป็นผัดกะเพรา
    // 3 => 'noodle', // ถ้า id 3 เป็นก๋วยเตี๋ยวให้เปิดบรรทัดนี้และแก้ตามจริง
];

// เมนูแนะนำ (ใส่เป็น id ที่อยากให้มี badge "เมนูแนะนำ")
$recommendMap = [
    1 => true,
    3 => true,
];

// ดึงออเดอร์ open ของโต๊ะนี้ (ถ้ามี)
$stmt = $conn->prepare("
    SELECT o.id AS order_id
    FROM orders o
    WHERE o.table_id = ? AND o.status = 'open' 
    ORDER BY o.id DESC
    LIMIT 1
");
$stmt->bind_param("i", $tableId);
$stmt->execute();
$res = $stmt->get_result();
$currentOrder = $res->fetch_assoc();
$stmt->close();

$currentItems = [];
$currentTotal = 0;

if ($currentOrder) {
    $orderId = $currentOrder['order_id'];
    $stmt = $conn->prepare("
        SELECT oi.qty, oi.price, m.name
        FROM order_items oi
        JOIN menu_items m ON m.id = oi.menu_item_id
        WHERE oi.order_id = ?
    ");
    $stmt->bind_param("i", $orderId);
    $stmt->execute();
    $itemsRes = $stmt->get_result();
    while ($row = $itemsRes->fetch_assoc()) {
        $currentItems[] = $row;
        $currentTotal += $row['qty'] * $row['price'];
    }
    $stmt->close();
}

// ประวัติออเดอร์ของโต๊ะนี้ (ล่าสุด 10 รายการ)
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
$historyRes = $stmt->get_result();
$history = [];
while ($row = $historyRes->fetch_assoc()) {
    $history[] = $row;
}
$stmt->close();
?>
<!doctype html>
<html lang="th">
<head>
  <meta charset="utf-8" />
  <meta name="viewport" content="width=device-width,initial-scale=1" />
  <title>เจ้นกแม่นน - สั่งอาหารโต๊ะ <?= htmlspecialchars($table['name']) ?></title>
  <style>
    :root{
      --bg:#020617;
      --bg-soft:#0b1220;
      --card:#020617;
      --card-soft:#0f172a;
      --muted:#9ca3af;
      --accent:#f9fafb;
      --primary:#38bdf8;
      --primary-soft:#0ea5e9;
      --danger:#ef4444;
      --radius:18px;
      --radius-lg:24px;
    }
    *{box-sizing:border-box;font-family:system-ui,-apple-system,"Segoe UI",sans-serif;}
    body{
      margin:0;
      background:
        radial-gradient(circle at top,#1e293b,#020617)
        fixed;
      color:var(--accent);
      padding:16px;
    }
    .container{
      max-width:1180px;
      margin:0 auto;
    }

    /* แถบหัวเว็บ */
    .top-nav{
      display:flex;
      justify-content:space-between;
      align-items:center;
      margin-bottom:14px;
      gap:10px;
    }
    .brand-logo{
      display:flex;
      align-items:center;
      gap:8px;
    }
    .brand-icon{
      width:32px;
      height:32px;
      border-radius:999px;
      background:radial-gradient(circle at top,#f97316,#b91c1c);
      display:flex;
      align-items:center;
      justify-content:center;
      font-size:1.1rem;
      box-shadow:0 0 0 2px rgba(15,23,42,.7);
    }
    .brand-text-main{
      font-weight:700;
      letter-spacing:.03em;
    }
    .brand-text-sub{
      font-size:.75rem;
      color:var(--muted);
    }
    .table-pill{
      padding:6px 10px;
      border-radius:999px;
      border:1px solid rgba(148,163,184,.6);
      font-size:.8rem;
      display:inline-flex;
      align-items:center;
      gap:6px;
      background:rgba(15,23,42,.7);
      backdrop-filter:blur(10px);
    }
    .table-dot{
      width:7px;
      height:7px;
      border-radius:999px;
      background:#22c55e;
      box-shadow:0 0 10px #22c55e;
    }

    .brand-card{
      background:radial-gradient(circle at top left,#0ea5e9,#22c55e);
      border-radius:var(--radius-lg);
      padding:18px 20px;
      color:white;
      box-shadow:0 24px 55px rgba(15,23,42,.75);
      margin-bottom:18px;
      display:flex;
      justify-content:space-between;
      gap:12px;
      align-items:flex-start;
    }
    .brand-main h1{
      margin:0 0 4px;
      font-size:1.6rem;
      letter-spacing:.04em;
    }
    .brand-main p{
      margin:0;
      font-size:.9rem;
      opacity:.96;
    }
    .brand-badge-row{
      display:flex;
      flex-wrap:wrap;
      gap:6px;
      margin-top:8px;
    }
    .brand-pill-ghost{
      padding:4px 10px;
      border-radius:999px;
      border:1px solid rgba(241,245,249,.7);
      font-size:.75rem;
      display:inline-flex;
      align-items:center;
      gap:6px;
      background:rgba(15,23,42,.15);
      backdrop-filter:blur(10px);
    }

    .card{
      background:linear-gradient(to bottom right,rgba(15,23,42,.98),rgba(15,23,42,.96));
      border-radius:var(--radius);
      padding:14px 16px;
      box-shadow:0 16px 40px rgba(15,23,42,.9);
      margin-bottom:16px;
      border:1px solid rgba(148,163,184,.25);
    }
    .card-header-row{
      display:flex;
      justify-content:space-between;
      align-items:center;
      gap:8px;
      margin-bottom:6px;
    }
    .card-title{
      margin:0;
      font-size:1.02rem;
      font-weight:600;
    }
    .subtitle{
      margin:0;
      color:var(--muted);
      font-size:.86rem;
    }

    /* layout ซ้าย-ขวา */
    .layout-main{
      display:flex;
      gap:16px;
      align-items:flex-start;
      margin-bottom:16px;
    }
    .col-left{
      flex:3;
      min-width:0;
    }
    .col-right{
      flex:2;
      min-width:0;
      position:sticky;
      top:10px;
    }

    /* category tabs */
    .category-tabs{
      display:inline-flex;
      gap:4px;
      background:rgba(15,23,42,.85);
      padding:4px;
      border-radius:999px;
      margin:4px 0 10px;
      border:1px solid rgba(148,163,184,.4);
    }
    .cat-tab{
      border:none;
      border-radius:999px;
      padding:6px 12px;
      font-size:.8rem;
      cursor:pointer;
      background:transparent;
      color:var(--muted);
      display:inline-flex;
      align-items:center;
      gap:4px;
    }
    .cat-tab-dot{
      width:6px;
      height:6px;
      border-radius:999px;
      background:rgba(148,163,184,.8);
    }
    .cat-tab.active{
      background:radial-gradient(circle at top,#0ea5e9,#22c55e);
      color:white;
      box-shadow:0 8px 20px rgba(14,165,233,.55);
    }
    .cat-tab.active .cat-tab-dot{
      background:white;
    }

    .menu-grid{
      display:grid;
      grid-template-columns:repeat(auto-fill,minmax(220px,1fr));
      gap:12px;
      margin-top:8px;
    }
    .menu-item{
      border-radius:16px;
      border:1px solid rgba(148,163,184,.4);
      padding:9px 10px 10px;
      display:flex;
      flex-direction:column;
      gap:6px;
      background:linear-gradient(to bottom right,rgba(15,23,42,.95),rgba(15,23,42,.88));
      transition:transform .12s, box-shadow .12s, border-color .12s, background .12s;
      cursor:pointer;
    }
    .menu-item:hover{
      transform:translateY(-3px);
      box-shadow:0 12px 26px rgba(15,23,42,.9);
      border-color:rgba(96,165,250,.9);
      background:linear-gradient(to bottom right,rgba(15,23,42,1),rgba(15,23,42,.92));
    }
    .menu-img-wrap{
      width:100%;
      height:120px;
      border-radius:12px;
      overflow:hidden;
      background:#0f172a;
      margin-bottom:6px;
    }
    .menu-img-wrap img{
      width:100%;
      height:100%;
      object-fit:cover;
      display:block;
    }
    .menu-head-row{
      display:flex;
      justify-content:space-between;
      align-items:flex-start;
      gap:6px;
    }
    .menu-name{
      font-weight:600;
      font-size:.95rem;
    }
    .menu-price{
      color:#e5e7eb;
      font-size:.9rem;
      font-weight:600;
    }
    .menu-badge{
      font-size:.7rem;
      padding:2px 6px;
      border-radius:999px;
      border:1px solid rgba(251,191,36,.9);
      color:#facc15;
      background:rgba(30,64,175,.6);
      display:inline-flex;
      align-items:center;
      gap:3px;
    }
    .menu-note{
      font-size:.76rem;
      color:var(--muted);
    }
    .menu-form{
      display:flex;
      justify-content:flex-end;
      margin-top:4px;
    }
    .btn-primary{
      border:none;
      border-radius:999px;
      padding:6px 12px;
      font-size:.8rem;
      cursor:pointer;
      background:radial-gradient(circle at top,#0ea5e9,#2563eb);
      color:white;
      display:inline-flex;
      align-items:center;
      gap:4px;
    }
    .btn-primary:hover{
      opacity:.96;
      box-shadow:0 8px 18px rgba(37,99,235,.7);
    }
    .btn-outline{
      background:transparent;
      border:1px solid rgba(148,163,184,.7);
      color:var(--accent);
      border-radius:999px;
      padding:6px 12px;
      font-size:.8rem;
      cursor:pointer;
    }
    .btn-outline:hover{
      background:rgba(15,23,42,.9);
    }
    .btn-danger{
      background:var(--danger);
      color:#ffffff;
      border:none;
      border-radius:999px;
      padding:4px 8px;
      cursor:pointer;
      font-size:.8rem;
    }
    .btn-danger:hover{
      opacity:.95;
      box-shadow:0 0 0 1px rgba(248,113,113,.7);
    }
    .message{
      margin-top:6px;
      color:#22c55e;
      font-size:.9rem;
    }

    table{
      width:100%;
      border-collapse:collapse;
      margin-top:8px;
      font-size:.86rem;
    }
    th,td{
      padding:6px 4px;
      border-bottom:1px solid rgba(51,65,85,.9);
      text-align:left;
    }
    th{
      color:var(--muted);
      font-weight:500;
      font-size:.78rem;
      text-transform:uppercase;
      letter-spacing:.03em;
      background:rgba(15,23,42,.9);
    }
    .text-right{text-align:right;}
    .status-open{color:#facc15;}
    .status-paid{color:#4ade80;}
    .pm-cash{color:#22c55e;}
    .pm-transfer{color:#60a5fa;}

    .cart-footer{
      display:flex;
      justify-content:space-between;
      align-items:center;
      gap:8px;
      margin-top:8px;
      flex-wrap:wrap;
    }
    .cart-summary{
      font-size:.85rem;
      color:var(--muted);
    }
    .cart-summary strong{
      color:var(--accent);
    }

    .qty-btn{
      border-radius:999px;
      border:1px solid rgba(148,163,184,.7);
      background:rgba(15,23,42,.9);
      width:26px;
      height:26px;
      padding:0;
      font-size:.85rem;
      line-height:1;
      cursor:pointer;
      color:var(--accent);
    }
    .qty-btn:hover{
      background:rgba(30,64,175,.8);
    }
    .cart-qty-wrap{
      display:flex;
      align-items:center;
      justify-content:flex-end;
      gap:4px;
    }

    /* badge บนหัวตะกร้า */
    .cart-header-extra{
      display:flex;
      align-items:center;
      gap:6px;
      font-size:.8rem;
      color:var(--muted);
    }
    .cart-count-badge{
      padding:2px 8px;
      border-radius:999px;
      background:rgba(56,189,248,.18);
      color:#7dd3fc;
      border:1px solid rgba(56,189,248,.7);
      font-size:.75rem;
    }

    /* Modal ตัวเลือกเมนู */
    .modal-backdrop{
      position:fixed;
      inset:0;
      background:rgba(15,23,42,.72);
      display:flex;
      align-items:center;
      justify-content:center;
      z-index:50;
    }
    .modal{
      background:radial-gradient(circle at top,#0f172a,#020617);
      border-radius:20px;
      padding:16px 18px;
      width:100%;
      max-width:380px;
      box-shadow:0 24px 50px rgba(0,0,0,.9);
      border:1px solid rgba(148,163,184,.5);
      color:var(--accent);
      transform:translateY(10px);
      animation:modal-in .16s ease-out forwards;
    }
    @keyframes modal-in{
      from{opacity:0;transform:translateY(10px) scale(.98);}
      to{opacity:1;transform:translateY(0) scale(1);}
    }
    .modal-header{
      display:flex;
      justify-content:space-between;
      align-items:center;
      margin-bottom:6px;
    }
    .modal-title{
      margin:0;
      font-size:1rem;
      font-weight:600;
    }
    .modal-close{
      border:none;
      background:transparent;
      font-size:1.2rem;
      cursor:pointer;
      color:var(--muted);
    }
    .modal-img-wrap{
      width:100%;
      height:150px;
      border-radius:14px;
      overflow:hidden;
      background:#020617;
      margin:6px 0 8px;
      border:1px solid rgba(30,64,175,.8);
    }
    .modal-img-wrap img{
      width:100%;
      height:100%;
      object-fit:cover;
      display:block;
    }
    .modal-sub{
      font-size:.85rem;
      color:var(--muted);
      margin-bottom:6px;
    }
    .modal-section-title{
      font-size: .85rem;
      font-weight: 600;
      margin: 8px 0 4px;
    }
    .radio-row{
      display:flex;
      flex-wrap:wrap;
      gap:6px;
      font-size:.82rem;
    }
    .radio-row label{
      display:inline-flex;
      align-items:center;
      gap:4px;
      padding:4px 8px;
      border-radius:999px;
      border:1px solid rgba(148,163,184,.8);
      cursor:pointer;
      background:rgba(15,23,42,.9);
      color:var(--accent);
    }
    .radio-row input{
      accent-color:#0ea5e9;
    }
    .modal-footer{
      display:flex;
      justify-content:flex-end;
      gap:8px;
      margin-top:10px;
    }
    .modal-qty{
      width:80px;
      padding:6px 8px;
      border-radius:999px;
      border:1px solid rgba(148,163,184,.8);
      font-size:.9rem;
      background:#020617;
      color:var(--accent);
    }

    @media (max-width: 900px){
      body{
        padding:10px;
      }
      .layout-main{
        flex-direction:column;
      }
      .col-right{
        position:static;
      }
      .brand-card{
        flex-direction:column;
      }
      .card{
        padding:12px 12px;
      }
    }
  </style>
</head>
<body>
  <div class="container">
    <!-- Top nav -->
    <div class="top-nav">
      <div class="brand-logo">
        <div class="brand-icon">🍛</div>
        <div>
          <div class="brand-text-main">เจ้นกแม่นน</div>
          <div class="brand-text-sub">ระบบสั่งอาหารผ่านมือถือ</div>
        </div>
      </div>
      <div class="table-pill">
        <span class="table-dot"></span>
        โต๊ะ: <strong><?= htmlspecialchars($table['name']) ?></strong>
      </div>
    </div>

    <!-- หัวร้าน -->
    <div class="brand-card">
      <div class="brand-main">
        <h1>สแกนแล้วสั่งได้เลย</h1>
        <p>เลือกเมนูที่ต้องการ ปรับความเผ็ด หรือสั่งพิเศษ แล้วกดส่งเข้าครัว ระบบจะบันทึกเข้าหน้าร้านให้อัตโนมัติ</p>
        <div class="brand-badge-row">
          <span class="brand-pill-ghost">⚡ สั่งง่าย แค่ไม่กี่คลิก</span>
          <span class="brand-pill-ghost">📱 หน้าจอออกแบบสำหรับมือถือ</span>
        </div>
      </div>
      <div class="brand-pill-ghost">
        <span class="table-dot"></span>
        ออนไลน์พร้อมรับออเดอร์
      </div>
    </div>

    <?php if ($message): ?>
      <div class="card">
        <div class="message"><?= htmlspecialchars($message) ?></div>
      </div>
    <?php endif; ?>

    <!-- layout ซ้าย: เมนู / ขวา: ตะกร้า -->
    <div class="layout-main">
      <div class="col-left">
        <div class="card">
          <div class="card-header-row">
            <div>
              <h2 class="card-title">เมนูสั่งอาหาร</h2>
              <p class="subtitle">แตะที่เมนูเพื่อเลือกขนาด / ความเผ็ด หรือผัก แล้วเพิ่มลงตะกร้า</p>
            </div>
          </div>

          <!-- ปุ่มหมวดหมู่ -->
          <div class="category-tabs">
            <button type="button" class="cat-tab active" data-cat="all">
              <span class="cat-tab-dot"></span> ทั้งหมด
            </button>
            <button type="button" class="cat-tab" data-cat="food">
              <span class="cat-tab-dot"></span> อาหาร
            </button>
            <button type="button" class="cat-tab" data-cat="drink">
              <span class="cat-tab-dot"></span> เครื่องดื่ม
            </button>
          </div>

          <div class="menu-grid">
            <?php foreach($menus as $menu): ?>
              <?php
                $imageFile = $imageMap[$menu['id']] ?? null;
                $cat       = $categoryMap[$menu['id']] ?? 'food';
                $optType   = $optionTypeMap[$menu['id']] ?? 'none';
                $imgPath   = $imageFile ? 'images/'.htmlspecialchars($imageFile) : '';
                $isRec     = isset($recommendMap[$menu['id']]);
              ?>
              <div class="menu-item"
                   data-menu-id="<?= $menu['id'] ?>"
                   data-category="<?= $cat ?>"
                   data-name="<?= htmlspecialchars($menu['name'], ENT_QUOTES) ?>"
                   data-price="<?= $menu['price'] ?>"
                   data-opt-type="<?= $optType ?>"
                   data-img="<?= $imgPath ?>">
                <?php if ($imageFile): ?>
                  <div class="menu-img-wrap">
                    <img src="images/<?= htmlspecialchars($imageFile) ?>" alt="<?= htmlspecialchars($menu['name']) ?>">
                  </div>
                <?php endif; ?>

                <div class="menu-head-row">
                  <div>
                    <div class="menu-name"><?= htmlspecialchars($menu['name']) ?></div>
                    <div class="menu-note">
                      <?php if ($optType === 'spicy'): ?>
                        เลือกขนาด + ความเผ็ดได้
                      <?php elseif ($optType === 'noodle'): ?>
                        เลือกขนาด + ใส่ผัก / ไม่ใส่ผัก
                      <?php else: ?>
                        เมนูมาตรฐาน
                      <?php endif; ?>
                    </div>
                  </div>
                  <div style="text-align:right;">
                    <div class="menu-price"><?= number_format($menu['price'], 2) ?> ฿</div>
                    <?php if ($isRec): ?>
                      <div class="menu-badge">★ เมนูแนะนำ</div>
                    <?php endif; ?>
                  </div>
                </div>

                <div class="menu-form">
                  <button type="button" class="btn-primary btn-open-option">
                    เลือกตัวเลือก / ใส่ตะกร้า
                  </button>
                </div>
              </div>
            <?php endforeach; ?>
          </div>
        </div>
      </div>

      <div class="col-right">
        <!-- ตะกร้าของโต๊ะนี้ -->
        <form method="post" id="cart-form">
          <input type="hidden" name="cart_data" id="cart-data-input">
          <div class="card">
            <div class="card-header-row">
              <div>
                <h2 class="card-title">ตะกร้าของโต๊ะนี้</h2>
              </div>
              <div class="cart-header-extra">
                <span id="cart-count-badge" class="cart-count-badge">0 รายการ</span>
              </div>
            </div>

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
              <div class="cart-summary">
                รวม <strong id="cart-summary-count">0</strong> รายการ |
                ยอดสุทธิ <strong id="cart-summary-total">0.00</strong> บาท
              </div>
              <div style="display:flex;gap:6px;flex-wrap:wrap;">
                <button type="button" class="btn-outline" id="btn-clear-cart">ล้างตะกร้า</button>
                <button type="button" class="btn-primary" id="btn-confirm">
                  ส่งเข้าครัว
                </button>
              </div>
            </div>
          </div>
        </form>
      </div>
    </div>

    <!-- ออเดอร์ปัจจุบัน -->
    <div class="card">
      <div class="card-header-row">
        <h2 class="card-title">ออเดอร์ปัจจุบัน</h2>
      </div>
      <?php if ($currentOrder && count($currentItems) > 0): ?>
        <table>
          <thead>
            <tr>
              <th>เมนู</th>
              <th class="text-right">จำนวน</th>
              <th class="text-right">ราคา/หน่วย</th>
              <th class="text-right">รวม</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach($currentItems as $item): ?>
              <tr>
                <td><?= htmlspecialchars($item['name']) ?></td>
                <td class="text-right"><?= $item['qty'] ?></td>
                <td class="text-right"><?= number_format($item['price'], 2) ?></td>
                <td class="text-right"><?= number_format($item['qty'] * $item['price'], 2) ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
          <tfoot>
            <tr>
              <th colspan="3" class="text-right">ยอดรวม</th>
              <th class="text-right"><?= number_format($currentTotal, 2) ?> บาท</th>
            </tr>
          </tfoot>
        </table>
      <?php else: ?>
        <p class="subtitle">ยังไม่มีรายการสั่งที่บันทึกในโต๊ะนี้</p>
      <?php endif; ?>
    </div>

    <!-- ประวัติการสั่ง -->
    <div class="card">
      <div class="card-header-row">
        <h2 class="card-title">ประวัติการสั่งของโต๊ะนี้ (ล่าสุด)</h2>
      </div>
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
                    <span class="status-open">ยังไม่ปิดบิล</span>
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
        <p class="subtitle">ยังไม่มีประวัติการสั่งของโต๊ะนี้</p>
      <?php endif; ?>
    </div>
  </div>

  <!-- Modal เลือกตัวเลือกเมนู -->
  <div id="option-modal-backdrop" class="modal-backdrop" style="display:none;">
    <div class="modal">
      <div class="modal-header">
        <h3 class="modal-title" id="opt-modal-title">เลือกตัวเลือก</h3>
        <button type="button" class="modal-close" id="opt-modal-close">&times;</button>
      </div>

      <div class="modal-img-wrap" id="opt-modal-img-wrap" style="display:none;">
        <img id="opt-modal-img" src="" alt="">
      </div>

      <div class="modal-sub" id="opt-modal-price"></div>

      <div class="modal-section">
        <div class="modal-section-title">ขนาด</div>
        <div class="radio-row">
          <label>
            <input type="radio" name="opt-size" value="ธรรมดา" checked>
            ธรรมดา
          </label>
          <label>
            <input type="radio" name="opt-size" value="พิเศษ">
            พิเศษ (+10 บาท)
          </label>
        </div>
      </div>

      <div class="modal-section" id="opt-spicy-block" style="display:none;">
        <div class="modal-section-title">ความเผ็ด</div>
        <div class="radio-row">
          <label><input type="radio" name="opt-spicy" value="ไม่เผ็ด" checked> ไม่เผ็ด</label>
          <label><input type="radio" name="opt-spicy" value="เผ็ดน้อย"> เผ็ดน้อย</label>
          <label><input type="radio" name="opt-spicy" value="ปานกลาง"> กลาง</label>
          <label><input type="radio" name="opt-spicy" value="เผ็ดมาก"> เผ็ดมาก</label>
        </div>
      </div>

      <div class="modal-section" id="opt-noodle-block" style="display:none;">
        <div class="modal-section-title">ผัก</div>
        <div class="radio-row">
          <label><input type="radio" name="opt-veg" value="ใส่ผัก" checked> ใส่ผัก</label>
          <label><input type="radio" name="opt-veg" value="ไม่ใส่ผัก"> ไม่ใส่ผัก</label>
        </div>
      </div>

      <div class="modal-section">
        <div class="modal-section-title">จำนวน</div>
        <input type="number" min="1" value="1" id="opt-qty" class="modal-qty">
      </div>

      <div class="modal-footer">
        <button type="button" class="btn-outline" id="opt-cancel">ยกเลิก</button>
        <button type="button" class="btn-primary" id="opt-add">เพิ่มลงตะกร้า</button>
      </div>
    </div>
  </div>

  <!-- JavaScript จัดการตะกร้า + หมวดหมู่ + Modal -->
  <script>
    const cart = [];
    const cartEmpty = document.getElementById('cart-empty');
    const cartTable = document.getElementById('cart-table');
    const cartBody = document.getElementById('cart-body');
    const cartTotalEl = document.getElementById('cart-total');
    const btnConfirm = document.getElementById('btn-confirm');
    const btnClearCart = document.getElementById('btn-clear-cart');
    const cartForm = document.getElementById('cart-form');
    const cartDataInput = document.getElementById('cart-data-input');
    const cartCountBadge = document.getElementById('cart-count-badge');
    const cartSummaryCount = document.getElementById('cart-summary-count');
    const cartSummaryTotal = document.getElementById('cart-summary-total');

    // สำหรับ modal
    const modalBackdrop = document.getElementById('option-modal-backdrop');
    const modalTitle = document.getElementById('opt-modal-title');
    const modalPrice = document.getElementById('opt-modal-price');
    const modalClose = document.getElementById('opt-modal-close');
    const modalCancel = document.getElementById('opt-cancel');
    const modalAdd = document.getElementById('opt-add');
    const modalQty = document.getElementById('opt-qty');
    const spicyBlock = document.getElementById('opt-spicy-block');
    const noodleBlock = document.getElementById('opt-noodle-block');
    const modalImgWrap = document.getElementById('opt-modal-img-wrap');
    const modalImg = document.getElementById('opt-modal-img');

    let currentMenu = null; // {id, name, price, optType, img}

    function openOptionModal(menuData) {
      currentMenu = menuData;
      modalTitle.textContent = menuData.name;
      modalPrice.textContent = `ราคา ${menuData.price.toFixed(2)} บาท (พิเศษ +10 บาท)`;
      modalQty.value = 1;

      // รูปเมนู
      if (menuData.img) {
        modalImgWrap.style.display = 'block';
        modalImg.src = menuData.img;
        modalImg.alt = menuData.name;
      } else {
        modalImgWrap.style.display = 'none';
        modalImg.src = '';
        modalImg.alt = '';
      }

      // reset radio default
      document.querySelector('input[name="opt-size"][value="ธรรมดา"]').checked = true;
      const spicyDefault = document.querySelector('input[name="opt-spicy"][value="ไม่เผ็ด"]');
      if (spicyDefault) spicyDefault.checked = true;
      const vegDefault = document.querySelector('input[name="opt-veg"][value="ใส่ผัก"]');
      if (vegDefault) vegDefault.checked = true;

      // show/hide เผ็ด / ผัก ตาม optType
      if (menuData.optType === 'spicy') {
        spicyBlock.style.display = 'block';
        noodleBlock.style.display = 'none';
      } else if (menuData.optType === 'noodle') {
        spicyBlock.style.display = 'none';
        noodleBlock.style.display = 'block';
      } else {
        spicyBlock.style.display = 'none';
        noodleBlock.style.display = 'none';
      }

      modalBackdrop.style.display = 'flex';
    }

    function closeOptionModal() {
      modalBackdrop.style.display = 'none';
      currentMenu = null;
    }

    modalClose.addEventListener('click', closeOptionModal);
    modalCancel.addEventListener('click', closeOptionModal);

    function updateCartBadges(totalItems, totalAmount) {
      cartCountBadge.textContent = `${totalItems} รายการ`;
      cartSummaryCount.textContent = totalItems;
      cartSummaryTotal.textContent = totalAmount.toFixed(2);
    }

    function renderCart() {
      if (cart.length === 0) {
        cartEmpty.style.display = 'block';
        cartTable.style.display = 'none';
        cartTotalEl.textContent = '0.00 บาท';
        updateCartBadges(0, 0);
        return;
      }

      cartEmpty.style.display = 'none';
      cartTable.style.display = 'table';

      cartBody.innerHTML = '';
      let total = 0;
      let totalItems = 0;

      cart.forEach((item, index) => {
        const row = document.createElement('tr');

        const nameTd = document.createElement('td');
        nameTd.textContent = item.displayName;
        row.appendChild(nameTd);

        // จำนวน + ปุ่ม +/- 
        const qtyTd = document.createElement('td');
        qtyTd.className = 'text-right';
        const qtyWrap = document.createElement('div');
        qtyWrap.className = 'cart-qty-wrap';

        const btnMinus = document.createElement('button');
        btnMinus.type = 'button';
        btnMinus.className = 'qty-btn';
        btnMinus.textContent = '-';

        const qtySpan = document.createElement('span');
        qtySpan.textContent = item.qty;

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

        qtyWrap.appendChild(btnMinus);
        qtyWrap.appendChild(qtySpan);
        qtyWrap.appendChild(btnPlus);
        qtyTd.appendChild(qtyWrap);
        row.appendChild(qtyTd);

        const priceTd = document.createElement('td');
        priceTd.className = 'text-right';
        priceTd.textContent = item.price.toFixed(2);
        row.appendChild(priceTd);

        const sum = item.price * item.qty;
        total += sum;
        totalItems += item.qty;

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
      updateCartBadges(totalItems, total);
    }

    // กด "เพิ่มลงตะกร้า" ใน modal
    modalAdd.addEventListener('click', () => {
      if (!currentMenu) return;

      let qty = parseInt(modalQty.value, 10);
      if (isNaN(qty) || qty <= 0) qty = 1;

      const size = document.querySelector('input[name="opt-size"]:checked').value;
      let optionsText = size;

      if (currentMenu.optType === 'spicy') {
        const spicy = document.querySelector('input[name="opt-spicy"]:checked').value;
        optionsText = `${size} / ${spicy}`;
      } else if (currentMenu.optType === 'noodle') {
        const veg = document.querySelector('input[name="opt-veg"]:checked').value;
        optionsText = `${size} / ${veg}`;
      }

      // ราคาเริ่มต้นจากฐานข้อมูล
      let unitPrice = currentMenu.price;
      // ถ้าเลือก "พิเศษ" บวกเพิ่ม 10 บาท
      if (size === 'พิเศษ') {
        unitPrice += 10;
      }

      const displayName = optionsText ? `${currentMenu.name} (${optionsText})` : currentMenu.name;

      // ถ้ามีเมนู+ตัวเลือกเหมือนกันในตะกร้าแล้ว ให้บวกจำนวน
      const existing = cart.find(i => i.id === currentMenu.id && i.optionsText === optionsText);
      if (existing) {
        existing.qty += qty;
      } else {
        cart.push({
          id: currentMenu.id,
          name: currentMenu.name,
          displayName,
          price: unitPrice,
          qty,
          optionsText,
          size: size  // เก็บ size ไว้ส่งไป PHP
        });
      }

      renderCart();
      closeOptionModal();
    });

    // ล้างตะกร้า
    btnClearCart.addEventListener('click', () => {
      if (cart.length === 0) return;
      if (!confirm('ต้องการล้างตะกร้าทั้งหมดหรือไม่')) return;
      cart.length = 0;
      renderCart();
    });

    // ยืนยันการสั่ง ส่งเข้า PHP
    btnConfirm.addEventListener('click', () => {
      if (cart.length === 0) {
        alert('ยังไม่มีรายการในตะกร้า');
        return;
      }

      // ส่ง id, qty, size ไปให้ PHP
      const payload = cart.map(item => ({
        id: item.id,
        qty: item.qty,
        size: item.size || 'ธรรมดา'
      }));

      cartDataInput.value = JSON.stringify(payload);
      cartForm.submit();
    });

    // ปุ่มเปิด modal บนแต่ละเมนู
    document.querySelectorAll('.btn-open-option').forEach(btn => {
      btn.addEventListener('click', (e) => {
        e.stopPropagation();
        const itemEl = btn.closest('.menu-item');
        const id = parseInt(itemEl.dataset.menuId, 10);
        const name = itemEl.dataset.name;
        const price = parseFloat(itemEl.dataset.price);
        const optType = itemEl.dataset.optType || 'none';
        const img = itemEl.dataset.img || '';

        openOptionModal({ id, name, price, optType, img });
      });
    });

    // กดตรง card เมนูก็เปิด modal ได้
    document.querySelectorAll('.menu-item').forEach(card => {
      card.addEventListener('click', (e) => {
        // ถ้ากดปุ่มแล้ว ไม่ต้องเปิดซ้ำ
        if (e.target.classList.contains('btn-open-option')) return;
        const id = parseInt(card.dataset.menuId, 10);
        const name = card.dataset.name;
        const price = parseFloat(card.dataset.price);
        const optType = card.dataset.optType || 'none';
        const img = card.dataset.img || '';
        openOptionModal({ id, name, price, optType, img });
      });
    });

    // ปุ่มหมวดหมู่
    const catTabs = document.querySelectorAll('.cat-tab');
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

    // เริ่มต้นให้ตะกร้าว่าง
    renderCart();
  </script>
</body>
</html>
