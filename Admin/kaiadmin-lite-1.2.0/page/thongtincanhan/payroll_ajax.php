<?php
if (!function_exists('admin_auth_bootstrap_session')) {
    require_once __DIR__ . '/../../includes/auth.php';
}
if (!class_exists('clsPayroll')) {
    require_once __DIR__ . '/../../class/clsPayroll.php';
}

header('Content-Type: application/json; charset=utf-8');
admin_auth_bootstrap_session();

$currentUserId = $_SESSION['nhanvien_id'] ?? null;
if (!$currentUserId) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'message' => 'Chưa đăng nhập.']);
    exit;
}

$period = isset($_GET['pay_period']) ? trim((string) $_GET['pay_period']) : date('Y-m');
if (!preg_match('/^\d{4}-\d{2}$/', $period)) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'message' => 'Mã kỳ lương không hợp lệ (YYYY-MM).']);
    exit;
}

try {
    $payrollDb = new clsPayroll();
    $line = $payrollDb->getPersonalLine($period, (int) $currentUserId);
    if (!$line) {
        echo json_encode(['ok' => false, 'message' => 'Chưa có bảng lương cho kỳ này. Vui lòng liên hệ quản lý để được tính lương.']);
        exit;
    }

    $note = '';
    if (!empty($line['detail_json'])) {
        $decoded = json_decode((string) $line['detail_json'], true);
        if (is_array($decoded) && isset($decoded['note'])) {
            $note = (string) $decoded['note'];
        }
    }

    echo json_encode([
        'ok' => true,
        'data' => [
            'period_code'   => $line['period_code'] ?? $period,
            'from_date'     => $line['from_date'] ?? '',
            'to_date'       => $line['to_date'] ?? '',
            'status'        => $line['status'] ?? 'draft',
            'base_salary'   => (float) ($line['base_salary'] ?? 0),
            'working_hours' => (float) ($line['working_hours'] ?? 0),
            'paid_days'     => (float) ($line['paid_days'] ?? 0),
            'net_pay'       => (float) ($line['net_pay'] ?? 0),
            'note'          => $note,
        ],
    ]);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'message' => 'Không tải được bảng lương: ' . $e->getMessage()]);
}
exit;
