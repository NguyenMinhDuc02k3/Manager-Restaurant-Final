<?php
/**
 * Manual attendance endpoint (bỏ qua validate khung giờ, ghi trực tiếp bảng chamcong).
 * Input JSON: { idnv, idca (1/2/3), action: "checkin"|"checkout", datetime: "YYYY-MM-DD HH:MM:SS", note? }
 */
header('Content-Type: application/json; charset=utf-8');
date_default_timezone_set('Asia/Ho_Chi_Minh');

require_once __DIR__ . '/../class/clsconnect.php';

function error_response(int $code, string $msg): void
{
    http_response_code($code);
    echo json_encode(['success' => false, 'message' => $msg], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    error_response(405, 'Method not allowed');
}

$body = file_get_contents('php://input');
$payload = json_decode($body, true);
if (!is_array($payload)) {
    error_response(400, 'Invalid JSON body');
}

$employeeId = isset($payload['idnv']) ? (int) $payload['idnv'] : 0;
$shiftId = isset($payload['idca']) ? (int) $payload['idca'] : 0;
$action = ($payload['action'] ?? '') === 'checkout' ? 'checkout' : 'checkin';
$note = trim($payload['note'] ?? '');
$datetimeStr = trim($payload['datetime'] ?? '');

if ($employeeId <= 0) {
    error_response(400, 'Thiếu idnv');
}
if (!in_array($shiftId, [1, 2, 3], true)) {
    error_response(400, 'idca phải là 1/2/3');
}

if ($datetimeStr === '') {
    $datetimeStr = date('Y-m-d H:i:s');
}
$dt = DateTime::createFromFormat('Y-m-d H:i:s', $datetimeStr);
if (!$dt) {
    error_response(400, 'datetime phải dạng YYYY-MM-DD HH:MM:SS');
}
$workingDate = $dt->format('Y-m-d');

$db = new connect_db();
$conn = $db->getConnection();

// Kiểm tra nhân viên tồn tại
$stmtEmp = $conn->prepare('SELECT HoTen FROM nhanvien WHERE idnv = ? LIMIT 1');
$stmtEmp->bind_param('i', $employeeId);
$stmtEmp->execute();
$stmtEmp->bind_result($empName);
if (!$stmtEmp->fetch()) {
    $stmtEmp->close();
    error_response(404, 'Nhân viên không tồn tại');
}
$stmtEmp->close();

// Tìm bản ghi ca/ ngày
$stmt = $conn->prepare('SELECT id, checkin_at, checkout_at FROM chamcong WHERE idnv = ? AND ngay = ? AND idca = ? LIMIT 1');
$stmt->bind_param('isi', $employeeId, $workingDate, $shiftId);
$stmt->execute();
$stmt->bind_result($attendanceId, $checkinAt, $checkoutAt);
$exists = $stmt->fetch();
$stmt->close();

if ($exists) {
    if ($action === 'checkin') {
        $update = $conn->prepare('UPDATE chamcong SET checkin_at = ?, last_score = 1 WHERE id = ?');
        $update->bind_param('si', $datetimeStr, $attendanceId);
        $update->execute();
        $update->close();
    } else {
        $update = $conn->prepare('UPDATE chamcong SET checkout_at = ?, last_score = 1 WHERE id = ?');
        $update->bind_param('si', $datetimeStr, $attendanceId);
        $update->execute();
        $update->close();
    }
    $recordId = $attendanceId;
} else {
    $checkinVal = $action === 'checkin' ? $datetimeStr : null;
    $checkoutVal = $action === 'checkout' ? $datetimeStr : null;
    $insert = $conn->prepare('INSERT INTO chamcong (idnv, idca, ngay, checkin_at, checkout_at, last_score) VALUES (?, ?, ?, ?, ?, 1)');
    $insert->bind_param('iisss', $employeeId, $shiftId, $workingDate, $checkinVal, $checkoutVal);
    $insert->execute();
    $recordId = $insert->insert_id;
    $insert->close();
}

// Ghi log (tùy chọn)
$logNote = sprintf('[%s] %s', strtoupper($action), $note ?: 'manual insert');
$log = $conn->prepare('INSERT INTO attendance_log (idnv, matched, score, source, snapshot_path, note) VALUES (?, 1, 1, "manual_api", "", ?)');
$log->bind_param('is', $employeeId, $logNote);
$log->execute();
$log->close();

echo json_encode([
    'success' => true,
    'action' => $action,
    'record_id' => $recordId,
    'ngay' => $workingDate,
    'idca' => $shiftId,
]);
?>
