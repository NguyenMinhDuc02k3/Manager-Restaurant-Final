<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

date_default_timezone_set('Asia/Ho_Chi_Minh');

require_once __DIR__ . '/../../class/clsconnect.php';
require_once __DIR__ . '/../../class/clsDonHang.php';

$db = new connect_db();
$conn = $db->getConnection();
mysqli_set_charset($conn, 'utf8mb4');

$sinceParam = isset($_GET['since']) ? trim((string)$_GET['since']) : '';
$windowSince = date('Y-m-d H:i:s', time() - 10 * 60);
$parsedSince = DateTime::createFromFormat('Y-m-d H:i:s', $sinceParam);
if ($parsedSince && $parsedSince->format('Y-m-d H:i:s') === $sinceParam) {
    $windowSince = $sinceParam;
}

$rows = $db->xuatdulieu_prepared(
    "SELECT COUNT(*) AS total FROM donhang
     WHERE TrangThai IN (?, ?)
       AND NgayDatHang >= ?",
    [clsDonHang::ORDER_STATUS_OPEN, clsDonHang::ORDER_STATUS_PENDING_PAYMENT, $windowSince]
);
$count = isset($rows[0]['total']) ? (int)$rows[0]['total'] : 0;

// Kiểm tra xem bảng có cột updated_at để bắt cập nhật món
$hasUpdatedAt = false;
try {
    $colInfo = $db->xuatdulieu("SHOW COLUMNS FROM chitietdonhang LIKE 'updated_at'");
    $hasUpdatedAt = !empty($colInfo);
} catch (Throwable $th) {
    $hasUpdatedAt = false;
}
$itemTimeExpr = $hasUpdatedAt ? "COALESCE(ct.updated_at, ct.created_at)" : "ct.created_at";
$itemTimeExpr = $hasUpdatedAt
    ? "COALESCE(ct.updated_at, ct.created_at, d.NgayDatHang)"
    : "COALESCE(ct.created_at, d.NgayDatHang)";

// Số món mới gửi xuống bếp
$itemRows = $db->xuatdulieu_prepared(
    "SELECT COUNT(*) AS total FROM chitietdonhang ct
     JOIN donhang d ON ct.idDH = d.idDH
     WHERE d.TrangThai IN (?, ?)
       AND $itemTimeExpr >= ?
       AND ct.TrangThai <> 'cancelled'",
    [clsDonHang::ORDER_STATUS_OPEN, clsDonHang::ORDER_STATUS_PENDING_PAYMENT, $windowSince]
);
$newItems = isset($itemRows[0]['total']) ? (int)$itemRows[0]['total'] : 0;

// Số món mới theo từng đơn
$itemsPerOrderRows = $db->xuatdulieu_prepared(
    "SELECT d.idDH, COUNT(*) AS total
     FROM chitietdonhang ct
     JOIN donhang d ON ct.idDH = d.idDH
     WHERE d.TrangThai IN (?, ?)
       AND $itemTimeExpr >= ?
       AND ct.TrangThai <> 'cancelled'
     GROUP BY d.idDH",
    [clsDonHang::ORDER_STATUS_OPEN, clsDonHang::ORDER_STATUS_PENDING_PAYMENT, $windowSince]
);
$itemsPerOrder = [];
foreach ($itemsPerOrderRows as $r) {
    $itemsPerOrder[(int)$r['idDH']] = (int)$r['total'];
}

header('Content-Type: application/json; charset=utf-8');
echo json_encode([
    'new_orders' => $count,
    'new_items' => $newItems,
    'items_per_order' => $itemsPerOrder,
    'since' => $windowSince,
    'now' => date('Y-m-d H:i:s'),
]);
exit;
