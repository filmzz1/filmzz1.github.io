<?php
error_reporting(E_ALL);
ini_set('display_errors', 1);

require 'db.php';

// ฟังก์ชันคำนวณยอดของออเดอร์ (เผื่อใช้)
function getOrderTotal($conn, $orderId) {
    $stmt = $conn->prepare("
        SELECT SUM(qty * price) AS total 
        FROM order_items 
        WHERE order_id = ?
    ");
    $stmt->bind_param("i", $orderId);
    $stmt->execute();
    $res = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $res['total'] ?? 0;
}

$message = "";

// ---------------------------
// จัดการปิดบิล / ยืนยันโอน
// ---------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['order_id'], $_POST['action'])) {
    $orderId = intval($_POST['order_id']);
    $action  = $_POST['action']; // cash / transfer / confirm_transfer

    // ปิดบิลปกติจากสถานะ open
    if ($action === 'cash' || $action === 'transfer') {

        $stmt = $conn->prepare("
            UPDATE orders 
            SET status='paid', payment_method=? 
            WHERE id=? AND status='open'
        ");
        $stmt->bind_param("si", $action, $orderId);
        $stmt->execute();
        if ($stmt->affected_rows > 0) {
            $message = "ปิดบิลเรียบร้อยแล้ว (" . ($action === 'cash' ? 'เงินสด' : 'โอน') . ")";
        } else {
            $message = "ไม่สามารถปิดบิลได้ (อาจปิดไปแล้ว)";
        }
        $stmt->close();

    // ยืนยันว่าบิลที่ waiting_confirm ได้รับเงินโอนแล้ว
    } elseif ($action === 'confirm_transfer') {

        $payment = 'transfer';
        $stmt = $conn->prepare("
            UPDATE orders
            SET status='paid', payment_method=?
            WHERE id=? AND status='waiting_confirm'
        ");
        $stmt->bind_param("si", $payment, $orderId);
        $stmt->execute();
        if ($stmt->affected_rows > 0) {
            $message = "ยืนยันรับเงินโอนและปิดบิลเรียบร้อย";
        } else {
            $message = "ไม่สามารถยืนยันรับเงินได้ (อาจปิดบิลไปแล้ว หรือสถานะไม่ถูกต้อง)";
        }
        $stmt->close();
    }
}

// โต๊ะที่เลือกดูอยู่
$currentTableId = isset($_GET['table']) ? intval($_GET['table']) : 0;

// ---------------------------
// ดึงโต๊ะทั้งหมด + ยอดเปิดบิล (รวม open + waiting_confirm)
// ---------------------------
$tables = [];
$tablesRes = $conn->query("
    SELECT 
        t.id,
        t.name,
        (
          SELECT COALESCE(SUM(oi.qty * oi.price),0)
          FROM orders o 
          JOIN order_items oi ON oi.order_id=o.id
          WHERE o.table_id=t.id AND o.status IN ('open','waiting_confirm')
        ) AS open_total
    FROM tables t
    ORDER BY t.id ASC
");
while ($row = $tablesRes->fetch_assoc()) {
    $tables[] = $row;
}

// ---------------------------
// ถ้ามีเลือกโต๊ะ: ดึงออเดอร์ปัจจุบัน + ประวัติ
// ---------------------------
$openOrder    = null;
$openItems    = [];
$openTotal    = 0;
$tableHistory = [];

if ($currentTableId > 0) {
    // หาบิลที่ยังไม่ปิด: ทั้ง open และ waiting_confirm
    $stmt = $conn->prepare("
        SELECT id, created_at, status
        FROM orders
        WHERE table_id=? AND status IN ('open','waiting_confirm')
        ORDER BY (status='waiting_confirm') DESC, id DESC
        LIMIT 1
    ");
    $stmt->bind_param("i", $currentTableId);
    $stmt->execute();
    $res = $stmt->get_result();
    $openOrder = $res->fetch_assoc();
    $stmt->close();

    if ($openOrder) {
        $orderId = $openOrder['id'];
        $stmt = $conn->prepare("
            SELECT m.name, oi.qty, oi.price
            FROM order_items oi
            JOIN menu_items m ON m.id = oi.menu_item_id
            WHERE oi.order_id = ?
        ");
        $stmt->bind_param("i", $orderId);
        $stmt->execute();
        $resItems = $stmt->get_result();
        while ($row = $resItems->fetch_assoc()) {
            $openItems[] = $row;
            $openTotal += $row['qty'] * $row['price'];
        }
        $stmt->close();
    }

    // ประวัติออเดอร์ของโต๊ะนี้
    $stmt = $conn->prepare("
        SELECT 
          o.id,
          o.created_at,
          o.status,
          o.payment_method,
          SUM(oi.qty * oi.price) AS total
        FROM orders o
        JOIN order_items oi ON oi.order_id=o.id
        WHERE o.table_id=?
        GROUP BY o.id, o.created_at, o.status, o.payment_method
        ORDER BY o.id DESC
        LIMIT 20
    ");
    $stmt->bind_param("i", $currentTableId);
    $stmt->execute();
    $resHis = $stmt->get_result();
    while ($row = $resHis->fetch_assoc()) {
        $tableHistory[] = $row;
    }
    $stmt->close();
}

// ---------------------------
// สรุปรายได้วันนี้ (นับเฉพาะ paid เท่านั้น)
// ---------------------------
$todaySummary = [];
$totalToday   = 0;

$sumRes = $conn->query("
    SELECT 
      payment_method,
      SUM(oi.qty * oi.price) AS total
    FROM orders o
    JOIN order_items oi ON oi.order_id = o.id
    WHERE o.status='paid' AND DATE(o.created_at) = CURDATE()
    GROUP BY payment_method
");
while ($row = $sumRes->fetch_assoc()) {
    $todaySummary[] = $row;
    $totalToday += $row['total'];
}
?>
<!doctype html>
<html lang="th">
<head>
  <meta charset="utf-8" />
  <meta name="viewport" content="width=device-width,initial-scale=1" />
  <title>หน้าร้าน - จัดการโต๊ะและสรุปรายได้</title>
  <style>
    :root{
      --bg:#020617;
      --card:#020617;
      --card2:#0f172a;
      --muted:#9ca3af;
      --accent:#e5e7eb;
      --primary:#38bdf8;
      --primary-soft:#0ea5e9;
      --danger:#ef4444;
      --radius:16px;
    }
    *{box-sizing:border-box;font-family:system-ui,-apple-system,"Segoe UI",sans-serif;}
    body{
      margin:0;
      background:radial-gradient(circle at top,#0f172a,#020617);
      color:var(--accent);
      padding:16px;
    }
    .container{
      max-width:1100px;
      margin:0 auto;
    }
    .top-bar{
      display:flex;
      justify-content:space-between;
      align-items:flex-start;
      gap:12px;
      margin-bottom:16px;
    }
    .title{
      font-size:1.6rem;
      font-weight:700;
      margin:0 0 4px;
    }
    .subtitle{
      margin:0;
      color:var(--muted);
      font-size:.9rem;
    }
    .pill{
      padding:4px 10px;
      border-radius:999px;
      border:1px solid rgba(148,163,184,.6);
      font-size:.8rem;
      display:inline-flex;
      align-items:center;
      gap:6px;
    }
    .card{
      background:linear-gradient(to bottom right,rgba(15,23,42,.9),rgba(15,23,42,.98));
      border-radius:var(--radius);
      padding:14px 16px;
      border:1px solid rgba(148,163,184,.2);
      box-shadow:0 18px 40px rgba(15,23,42,.7);
      margin-bottom:14px;
    }
    .flex{
      display:flex;
      gap:12px;
    }
    .col{
      flex:1;
      min-width:0;
    }
    .tables-grid{
      display:grid;
      grid-template-columns:repeat(auto-fill,minmax(150px,1fr));
      gap:10px;
      margin-top:8px;
    }
    .table-card{
      border-radius:14px;
      padding:10px 12px;
      border:1px solid rgba(148,163,184,.35);
      background:radial-gradient(circle at top left,rgba(59,130,246,.12),rgba(15,23,42,.9));
      cursor:pointer;
      text-decoration:none;
      color:inherit;
      display:flex;
      flex-direction:column;
      gap:4px;
    }
    .table-name{ font-weight:600; font-size:.95rem; }
    .table-total{ font-size:.9rem; }
    .badge-open{
      font-size:.75rem;
      padding:2px 8px;
      border-radius:999px;
      background:rgba(250,204,21,.15);
      color:#facc15;
      display:inline-block;
    }
    .badge-empty{
      font-size:.75rem;
      padding:2px 8px;
      border-radius:999px;
      background:rgba(148,163,184,.1);
      color:var(--muted);
      display:inline-block;
    }
    table{
      width:100%;
      border-collapse:collapse;
      font-size:.85rem;
      margin-top:6px;
    }
    th,td{
      padding:6px 4px;
      border-bottom:1px solid rgba(51,65,85,.9);
      text-align:left;
    }
    th{
      color:var(--muted);
      font-weight:500;
      font-size:.8rem;
    }
    .text-right{text-align:right;}
    .btn{
      border:none;
      border-radius:999px;
      padding:6px 12px;
      font-size:.8rem;
      cursor:pointer;
    }
    .btn-cash{
      background:#16a34a;
      color:white;
    }
    .btn-transfer{
      background:#2563eb;
      color:white;
    }
    .btn:hover{ opacity:.9; }

    .status-open{color:#facc15;}
    .status-wait{color:#f97316;}
    .status-paid{color:#4ade80;}
    .pm-cash{color:#22c55e;}
    .pm-transfer{color:#60a5fa;}
    .message{
      margin-top:6px;
      font-size:.9rem;
      color:#22c55e;
    }
    @media(max-width:768px){
      .flex{flex-direction:column;}
    }
  </style>
</head>
<body>
  <div class="container">
    <div class="top-bar">
      <div>
        <h1 class="title">หน้าจัดการร้านอาหาร</h1>
        <p class="subtitle">ดูสถานะโต๊ะ เช็คบิลลูกค้า และสรุปรายได้ของวัน</p>
      </div>
      <div class="pill">
        สรุปรายได้วันนี้ 
        <strong><?= number_format($totalToday, 2) ?> บาท</strong>
      </div>
    </div>

    <?php if ($message): ?>
      <div class="card" style="padding:8px 10px;">
        <div class="message"><?= htmlspecialchars($message) ?></div>
      </div>
    <?php endif; ?>

    <div class="flex">
      <!-- ซ้าย: รายการโต๊ะทั้งหมด -->
      <div class="col">
        <div class="card">
          <h2 style="margin:0 0 6px;font-size:1rem;">โต๊ะทั้งหมด</h2>
          <p class="subtitle" style="font-size:.8rem;">กดเลือกโต๊ะเพื่อดูรายละเอียดบิล</p>
          <div class="tables-grid">
            <?php foreach($tables as $t): ?>
              <a class="table-card" href="admin.php?table=<?= $t['id'] ?>">
                <div class="table-name"><?= htmlspecialchars($t['name']) ?></div>
                <?php if ($t['open_total'] > 0): ?>
                  <div class="table-total">
                    ยอดเปิดบิล: <?= number_format($t['open_total'], 2) ?> ฿
                  </div>
                  <span class="badge-open">มีออเดอร์ยังไม่ปิดบิล</span>
                <?php else: ?>
                  <span class="badge-empty">ยังไม่มีออเดอร์เปิด</span>
                <?php endif; ?>
              </a>
            <?php endforeach; ?>
          </div>
        </div>

        <div class="card">
          <h2 style="margin:0 0 6px;font-size:1rem;">สรุปรายได้วันนี้</h2>
          <?php if (count($todaySummary) > 0): ?>
            <table>
              <thead>
                <tr>
                  <th>วิธีชำระเงิน</th>
                  <th class="text-right">ยอดรวม</th>
                </tr>
              </thead>
              <tbody>
                <?php foreach($todaySummary as $row): ?>
                  <tr>
                    <td>
                      <?php if ($row['payment_method'] === 'cash'): ?>
                        เงินสด
                      <?php elseif ($row['payment_method'] === 'transfer'): ?>
                        โอน
                      <?php else: ?>
                        อื่นๆ / ไม่ระบุ
                      <?php endif; ?>
                    </td>
                    <td class="text-right"><?= number_format($row['total'], 2) ?> ฿</td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
              <tfoot>
                <tr>
                  <th>รวมทั้งหมด</th>
                  <th class="text-right"><?= number_format($totalToday, 2) ?> ฿</th>
                </tr>
              </tfoot>
            </table>
          <?php else: ?>
            <p class="subtitle">วันนี้ยังไม่มีบิลที่ปิดแล้ว</p>
          <?php endif; ?>
        </div>
      </div>

      <!-- ขวา: รายละเอียดโต๊ะที่เลือก -->
      <div class="col">
        <div class="card">
          <h2 style="margin:0 0 6px;font-size:1rem;">
            โต๊ะที่เลือก:
            <?php
            $currentTableName = "";
            foreach($tables as $t){ if($t['id'] == $currentTableId){ $currentTableName = $t['name']; break; } }
            echo $currentTableId > 0 ? htmlspecialchars($currentTableName) : "ยังไม่ได้เลือกโต๊ะ";
            ?>
          </h2>

          <?php if ($currentTableId > 0): ?>
            <h3 style="margin:8px 0 4px;font-size:.95rem;">ออเดอร์ที่ยังไม่ปิดบิล</h3>
            <?php if ($openOrder && count($openItems) > 0): ?>
              <p class="subtitle" style="font-size:.8rem;margin-bottom:4px;">
                เลขบิล #<?= $openOrder['id'] ?> เวลา <?= htmlspecialchars($openOrder['created_at']) ?>
                <?php if ($openOrder['status'] === 'waiting_confirm'): ?>
                  • <span class="status-wait">ลูกค้าแจ้งโอนแล้ว / รอตรวจสอบ</span>
                <?php else: ?>
                  • <span class="status-open">ยังไม่ปิดบิล</span>
                <?php endif; ?>
              </p>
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
                  <?php foreach($openItems as $item): ?>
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
                    <th class="text-right"><?= number_format($openTotal, 2) ?> ฿</th>
                  </tr>
                </tfoot>
              </table>

              <?php if ($openOrder['status'] === 'open'): ?>
                <form method="post" style="margin-top:8px;display:flex;gap:8px;">
                  <input type="hidden" name="order_id" value="<?= $openOrder['id'] ?>">
                  <button type="submit" name="action" value="cash" class="btn btn-cash">ปิดบิล - เงินสด</button>
                  <button type="submit" name="action" value="transfer" class="btn btn-transfer">ปิดบิล - โอน</button>
                </form>
              <?php elseif ($openOrder['status'] === 'waiting_confirm'): ?>
                <form method="post" style="margin-top:8px;display:flex;gap:8px;">
                  <input type="hidden" name="order_id" value="<?= $openOrder['id'] ?>">
                  <button type="submit" name="action" value="confirm_transfer" class="btn btn-transfer">
                    ยืนยันรับเงินโอนและปิดบิล
                  </button>
                </form>
              <?php endif; ?>

            <?php else: ?>
              <p class="subtitle">ไม่มีออเดอร์ที่ยังไม่ปิดบิลของโต๊ะนี้</p>
            <?php endif; ?>

            <h3 style="margin:12px 0 4px;font-size:.95rem;">ประวัติการสั่งของโต๊ะนี้</h3>
            <?php if (count($tableHistory) > 0): ?>
              <table>
                <thead>
                  <tr>
                    <th>บิล</th>
                    <th>เวลา</th>
                    <th class="text-right">ยอดรวม</th>
                    <th>สถานะ</th>
                    <th>ชำระเงิน</th>
                  </tr>
                </thead>
                <tbody>
                  <?php foreach($tableHistory as $h): ?>
                    <tr>
                      <td>#<?= $h['id'] ?></td>
                      <td><?= htmlspecialchars($h['created_at']) ?></td>
                      <td class="text-right"><?= number_format($h['total'], 2) ?> ฿</td>
                      <td>
                        <?php if ($h['status'] === 'open'): ?>
                          <span class="status-open">ยังไม่ปิดบิล</span>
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
              <p class="subtitle">ยังไม่มีประวัติการสั่งโต๊ะนี้</p>
            <?php endif; ?>

          <?php else: ?>
            <p class="subtitle">โปรดเลือกโต๊ะจากด้านซ้ายเพื่อดูรายละเอียด</p>
          <?php endif; ?>
        </div>
      </div>
    </div>
  </div>
</body>
</html>
