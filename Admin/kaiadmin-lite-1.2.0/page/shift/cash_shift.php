<?php
// Giao ca / Kết ca — đếm tiền theo mệnh giá và theo dõi chênh lệch
require_once __DIR__ . '/../../class/clsconnect.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/config_permission.php';

admin_auth_require_login();

if (!hasPermission('xem giao ca', $permissions)) {
    echo "<div class='container py-5'><div class='alert alert-danger'>Bạn không có quyền truy cập chức năng giao ca.</div></div>";
    return;
}

date_default_timezone_set('Asia/Ho_Chi_Minh');
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

$db   = new connect_db();
$conn = $db->getConnection();
mysqli_set_charset($conn, 'utf8mb4');

$denoms = [500000, 200000, 100000, 50000, 20000, 10000, 5000, 2000, 1000];

function vnd(int $n): string {
    return number_format($n, 0, ',', '.') . ' đ';
}

function ensure_cash_shift_table(mysqli $conn): void {
    $conn->query("
        CREATE TABLE IF NOT EXISTS cash_shifts (
            id INT AUTO_INCREMENT PRIMARY KEY,
            nhanvien_id INT NULL,
            shift_code VARCHAR(50) NULL,
            start_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            end_at DATETIME NULL,
            status ENUM('open','closed') NOT NULL DEFAULT 'open',
            opening_total BIGINT DEFAULT 0,
            closing_total BIGINT DEFAULT 0,
            expected_close BIGINT DEFAULT 0,
            revenue_today BIGINT DEFAULT 0,
            transfer_today BIGINT DEFAULT 0,
            carry_in BIGINT DEFAULT 0,
            diff_total BIGINT DEFAULT 0,
            opening_note TEXT NULL,
            closing_note TEXT NULL,
            opening_denoms TEXT NULL,
            closing_denoms TEXT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci
    ");
    // Bổ sung cột nếu thiếu (deploy cũ)
    $res = $conn->query("SHOW COLUMNS FROM cash_shifts LIKE 'transfer_today'");
    if (!$res || $res->num_rows === 0) {
        $conn->query("ALTER TABLE cash_shifts ADD COLUMN transfer_today BIGINT DEFAULT 0 AFTER revenue_today");
    }
    if ($res instanceof mysqli_result) {
        $res->free();
    }
}

ensure_cash_shift_table($conn);

function fetch_one(mysqli $conn, string $sql, string $types = '', array $params = []): ?array {
    $stmt = $conn->prepare($sql);
    if ($types !== '') {
        $bind = [$types];
        foreach ($params as $k => $v) {
            $bind[] = &$params[$k];
        }
        call_user_func_array([$stmt, 'bind_param'], $bind);
    }
    $stmt->execute();
    $res = $stmt->get_result();
    $row = $res ? $res->fetch_assoc() : null;
    $stmt->close();
    return $row ?: null;
}

function fetch_all_rows(mysqli $conn, string $sql, string $types = '', array $params = []): array {
    $stmt = $conn->prepare($sql);
    if ($types !== '') {
        $bind = [$types];
        foreach ($params as $k => $v) {
            $bind[] = &$params[$k];
        }
        call_user_func_array([$stmt, 'bind_param'], $bind);
    }
    $stmt->execute();
    $res = $stmt->get_result();
    $rows = $res ? $res->fetch_all(MYSQLI_ASSOC) : [];
    $stmt->close();
    return $rows;
}

function read_denoms(array $denoms, string $prefix): array {
    $data = [];
    foreach ($denoms as $d) {
        $key = $prefix . $d;
        $val = isset($_POST[$key]) ? (int)$_POST[$key] : 0;
        $data[$d] = max(0, $val);
    }
    return $data;
}

function denoms_total(array $denomsCount): int {
    $total = 0;
    foreach ($denomsCount as $value => $qty) {
        $total += ((int)$value) * ((int)$qty);
    }
    return $total;
}

$openShift = fetch_one($conn, "SELECT * FROM cash_shifts WHERE status = 'open' ORDER BY start_at DESC LIMIT 1");
$lastClosed = fetch_one($conn, "SELECT * FROM cash_shifts WHERE status = 'closed' ORDER BY end_at DESC LIMIT 1");

$lastClosingDenoms = [];
$lastClosingDenomsRaw = $lastClosed['closing_denoms'] ?? '';
if ($lastClosingDenomsRaw) {
    $decoded = json_decode($lastClosingDenomsRaw, true);
    if (is_array($decoded)) {
        $lastClosingDenoms = array_map('intval', $decoded);
    }
}

$lastActualAll = $lastExpectedAll = $lastDiffAll = null;
if ($lastClosed) {
    $lastTransfer = (int)($lastClosed['transfer_today'] ?? 0);
    $lastOpening  = (int)($lastClosed['opening_total'] ?? 0);
    $lastRevenue  = (int)($lastClosed['revenue_today'] ?? 0);
    $lastCashEnd  = (int)($lastClosed['closing_total'] ?? 0);
    $lastExpectedAll = $lastOpening + $lastRevenue + $lastTransfer;
    $lastActualAll   = $lastCashEnd + $lastTransfer;
    $lastDiffAll     = $lastActualAll - $lastExpectedAll; // đủ ca khi = 0
}

$message = '';
$messageType = 'success';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['form_action'] ?? '';
    if ($action === 'open_shift') {
        if (!hasPermission('them giao ca', $permissions)) {
            $message = 'Bạn không có quyền mở ca.';
            $messageType = 'danger';
        } else
        if ($openShift) {
            $message = 'Hiện đang có ca mở, vui lòng kết ca trước khi mở ca mới.';
            $messageType = 'danger';
        } else {
            $nhanvienId = isset($_POST['nhanvien_id']) ? (int)$_POST['nhanvien_id'] : null;
            $carryIn = isset($_POST['carry_in']) ? max(0, (int)$_POST['carry_in']) : 0;
            $openingDenoms = read_denoms($denoms, 'opening_qty_');
            $openingTotal = denoms_total($openingDenoms);
            $note = trim($_POST['opening_note'] ?? '');

            $stmt = $conn->prepare("
                INSERT INTO cash_shifts
                (nhanvien_id, carry_in, opening_total, opening_denoms, opening_note, status, start_at)
                VALUES (?, ?, ?, ?, ?, 'open', NOW())
            ");
            $jsonDenoms = json_encode($openingDenoms);
            $stmt->bind_param('iiiss', $nhanvienId, $carryIn, $openingTotal, $jsonDenoms, $note);
            $stmt->execute();
            $stmt->close();

            $openShift = fetch_one($conn, "SELECT * FROM cash_shifts WHERE status = 'open' ORDER BY start_at DESC LIMIT 1");
            $message = 'Đã mở ca thành công.';
            $messageType = 'success';
        }
    } elseif ($action === 'close_shift' && $openShift) {
        if (!hasPermission('them giao ca', $permissions)) {
            $message = 'Bạn không có quyền kết ca.';
            $messageType = 'danger';
        } else {
        $revenueCash = isset($_POST['revenue_today']) ? max(0, (int)$_POST['revenue_today']) : 0;
        $revenueTransfer = isset($_POST['transfer_today']) ? max(0, (int)$_POST['transfer_today']) : 0;
        $closingDenoms = read_denoms($denoms, 'closing_qty_');
        $closingTotal = denoms_total($closingDenoms);
        $noteClose = trim($_POST['closing_note'] ?? '');

        // Chỉ tính tiền mặt vào expected_close; chuyển khoản lưu để tham chiếu
        $expectedClose = (int)$openShift['opening_total'] + $revenueCash;
        $diff = $closingTotal - $expectedClose;

        $stmt = $conn->prepare("
            UPDATE cash_shifts
            SET
                revenue_today = ?,
                transfer_today = ?,
                closing_total = ?,
                closing_denoms = ?,
                expected_close = ?,
                diff_total = ?,
                closing_note = ?,
                status = 'closed',
                end_at = NOW()
            WHERE id = ?
        ");
        $jsonDenoms = json_encode($closingDenoms);
        $stmt->bind_param('iiisiisi', $revenueCash, $revenueTransfer, $closingTotal, $jsonDenoms, $expectedClose, $diff, $noteClose, $openShift['id']);
        $stmt->execute();
        $stmt->close();

        $message = 'Đã kết ca thành công.';
        $messageType = 'success';

        $openShift = null;
        $lastClosed = fetch_one($conn, "SELECT * FROM cash_shifts WHERE status = 'closed' ORDER BY end_at DESC LIMIT 1");
        }
    }
}

$history = fetch_all_rows($conn, "SELECT * FROM cash_shifts ORDER BY start_at DESC LIMIT 20");

function render_denoms_inputs(array $denoms, string $prefix, array $prefill = []): void {
    foreach ($denoms as $d) {
        $val = isset($prefill[$d]) ? (int)$prefill[$d] : 0;
        echo '<div class="col-6 col-md-4 col-xl-3 mb-3">';
        echo '<label class="form-label fw-semibold">' . number_format($d) . 'đ</label>';
        echo '<input type="number" min="0" step="1" class="form-control denom-input" name="' . $prefix . $d . '" value="' . $val . '" data-denom="' . $d . '">';
        echo '</div>';
    }
}

?>

<div class="container py-4">
    <div class="d-flex justify-content-between flex-wrap align-items-center mb-3 gap-3">
        <div>
            <h3 class="mb-1">Mở ca / Giao ca</h3>
            <small class="text-muted">Đếm mệnh giá (1.000 → 500.000) và so sánh tiền cuối ca.</small>
        </div>
    </div>

    <?php if ($message !== ''): ?>
        <div class="alert alert-<?php echo $messageType; ?> alert-dismissible fade show" role="alert">
            <?php echo htmlspecialchars($message); ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
    <?php endif; ?>

    <div class="row g-4">
        <div class="col-lg-7">
            <div class="card shadow-sm border-0">
                <div class="card-body">
                    <div class="d-flex justify-content-between align-items-center mb-2">
                        <h5 class="card-title mb-0">Ca hiện tại</h5>
                        <?php if ($openShift): ?>
                            <span class="badge bg-success">Đang mở</span>
                        <?php else: ?>
                            <span class="badge bg-secondary">Chưa mở</span>
                        <?php endif; ?>
                    </div>
                    <?php if ($openShift): ?>
                        <p class="text-muted mb-1">Mã NV: <?php echo (int)($openShift['nhanvien_id'] ?? 0); ?> • Mở lúc: <?php echo htmlspecialchars(date('d/m/Y H:i', strtotime($openShift['start_at']))); ?></p>
                        <p class="mb-0">Tồn đầu ca: <strong><?php echo vnd((int)$openShift['opening_total']); ?></strong></p>
                        <?php if ((int)($openShift['carry_in'] ?? 0) > 0): ?>
                            <p class="mb-0 text-muted">Từ ca trước: <?php echo vnd((int)$openShift['carry_in']); ?></p>
                        <?php endif; ?>
                        <p class="mb-3 text-muted">Ghi chú: <?php echo htmlspecialchars($openShift['opening_note'] ?? ''); ?></p>
                        <hr>
                        <form method="POST" id="closeShiftForm">
                            <input type="hidden" name="form_action" value="close_shift">
                            <div class="mb-3">
                                <label class="form-label fw-semibold">Doanh thu tiền mặt</label>
                                <input type="number" min="0" step="1000" class="form-control" name="revenue_today" value="0">
                                <small class="text-muted">Dùng để so sánh với tiền thực đếm cuối ca.</small>
                            </div>
                            <div class="mb-3">
                                <label class="form-label fw-semibold">Doanh thu chuyển khoản</label>
                                <input type="number" min="0" step="1000" class="form-control" name="transfer_today" value="0">
                                <small class="text-muted">Không tính vào số tiền mặt kỳ vọng, chỉ để ghi nhận.</small>
                            </div>
                            <div class="mb-2">
                                <label class="form-label fw-semibold">Đếm tiền cuối ca</label>
                                <div class="row">
                                    <?php render_denoms_inputs($denoms, 'closing_qty_'); ?>
                                </div>
                            </div>
                            <div class="mb-3">
                                <label class="form-label">Ghi chú kết ca</label>
                                <textarea class="form-control" name="closing_note" rows="2" placeholder="Ví dụ: bàn giao lại cho ca sau"><?php echo htmlspecialchars($openShift['closing_note'] ?? ''); ?></textarea>
                            </div>
                            <div class="d-flex justify-content-between align-items-center mb-3">
                                <div>
                                    <small class="text-muted d-block">Tổng tiền đếm</small>
                                    <strong id="closingTotalDisplay">0 đ</strong>
                                </div>
                                <button type="submit" class="btn btn-primary">Kết ca</button>
                            </div>
                        </form>
                    <?php else: ?>
                        <form method="POST" id="openShiftForm">
                            <input type="hidden" name="form_action" value="open_shift">
                            <div class="row g-3">
                                <div class="col-md-4">
                                    <label class="form-label fw-semibold">Mã nhân viên mở ca</label>
                                    <input type="number" min="1" class="form-control" name="nhanvien_id" value="<?php echo (int)($_SESSION['nhanvien_id'] ?? 0); ?>" required>
                                </div>
                                <div class="col-md-4">
                                    <label class="form-label fw-semibold">Tiền chuyển từ ca trước</label>
                                    <input type="number" min="0" step="1000" class="form-control" name="carry_in" value="<?php echo (int)($lastClosed['closing_total'] ?? 0); ?>">
                                    <small class="text-muted">Tham khảo: ca trước bàn giao <?php echo vnd((int)($lastClosed['closing_total'] ?? 0)); ?></small>
                                </div>
                                <div class="col-md-4">
                                    <label class="form-label fw-semibold">Ghi chú</label>
                                    <input type="text" class="form-control" name="opening_note" placeholder="Ví dụ: tiền lẻ ca trước">
                                </div>
                            </div>
                            <hr>
                            <label class="form-label fw-semibold">Đếm tiền đầu ca</label>
                            <div class="row">
                                <?php render_denoms_inputs($denoms, 'opening_qty_', $lastClosingDenoms); ?>
                            </div>
                            <div class="d-flex justify-content-between align-items-center">
                                <div>
                                    <small class="text-muted d-block">Tổng tiền đếm</small>
                                    <strong id="openingTotalDisplay">0 đ</strong>
                                </div>
                                <button type="submit" class="btn btn-success">Mở ca</button>
                            </div>
                        </form>
                    <?php endif; ?>
                </div>
            </div>
        </div>
        <div class="col-lg-5">
            <div class="card shadow-sm border-0 mb-4">
                <div class="card-body">
                    <h5 class="card-title">Tình hình giao ca</h5>
                    <?php if ($lastClosed): ?>
                        <p class="mb-1 text-muted">Ca gần nhất: kết lúc <?php echo htmlspecialchars(date('d/m/Y H:i', strtotime($lastClosed['end_at']))); ?></p>
                        <p class="mb-1">Bàn giao: <strong><?php echo vnd((int)$lastClosed['closing_total']); ?></strong></p>
                        <p class="mb-1 text-muted">Doanh thu CK: <?php echo vnd((int)($lastClosed['transfer_today'] ?? 0)); ?></p>
                        <p class="mb-0 text-muted">
                            Chênh lệch (tiền mặt + CK): <strong><?php echo vnd((int)$lastDiffAll); ?></strong><br>
                            <small>So sánh: (Tiền cuối ca + CK) - (Tiền đầu ca + DT tiền mặt + CK) = 0 thì đủ ca.</small>
                            <small class="d-block mt-1">Mệnh giá ca trước đã tự điền sẵn cho ca mới.</small>
                        </p>
                    <?php else: ?>
                        <p class="text-muted mb-0">Chưa có dữ liệu ca trước.</p>
                    <?php endif; ?>
                </div>
            </div>
            <div class="card shadow-sm border-0">
                <div class="card-body">
                    <h5 class="card-title">Lịch sử 20 ca gần nhất</h5>
                    <?php if (empty($history)): ?>
                        <p class="text-muted mb-0">Chưa có dữ liệu.</p>
                    <?php else: ?>
                        <div class="table-responsive">
                            <table class="table table-sm align-middle">
                                <thead>
                                    <tr>
                                        <th>Ca</th>
                                        <th>Bắt đầu</th>
                                        <th>Trạng thái</th>
                                        <th class="text-end">Chênh (TM+CK)</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($history as $row): ?>
                                        <?php
                                            $rowTransfer = (int)($row['transfer_today'] ?? 0);
                                            $rowOpening  = (int)($row['opening_total'] ?? 0);
                                            $rowRevenue  = (int)($row['revenue_today'] ?? 0);
                                            $rowCashEnd  = (int)($row['closing_total'] ?? 0);
                                            $rowExpectedAll = $rowOpening + $rowRevenue + $rowTransfer;
                                            $rowActualAll   = $rowCashEnd + $rowTransfer;
                                            $rowDiffAll     = $rowActualAll - $rowExpectedAll;
                                        ?>
                                        <tr>
                                            <td>#<?php echo (int)$row['id']; ?></td>
                                            <td><?php echo htmlspecialchars(date('d/m H:i', strtotime($row['start_at']))); ?></td>
                                            <td>
                                                <?php if ($row['status'] === 'open'): ?>
                                                    <span class="badge bg-success">Đang mở</span>
                                                <?php else: ?>
                                                    <span class="badge bg-secondary">Đã đóng</span>
                                                <?php endif; ?>
                                            </td>
                                            <td class="text-end <?php echo $rowDiffAll === 0 ? '' : ($rowDiffAll > 0 ? 'text-success' : 'text-danger'); ?>">
                                                <?php echo vnd((int)$rowDiffAll); ?>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
    const fmtVnd = (n) => {
        return new Intl.NumberFormat('vi-VN').format(n) + ' đ';
    };

    function bindDenomTotals(formId, displayId) {
        const form = document.getElementById(formId);
        if (!form) return;
        const update = () => {
            const inputs = form.querySelectorAll('.denom-input');
            let total = 0;
            inputs.forEach((inp) => {
                const qty = parseInt(inp.value || '0', 10) || 0;
                const denom = parseInt(inp.dataset.denom || '0', 10) || 0;
                total += qty * denom;
            });
            const display = document.getElementById(displayId);
            if (display) display.textContent = fmtVnd(total);
        };
        form.addEventListener('input', update);
        update();
    }

    bindDenomTotals('openShiftForm', 'openingTotalDisplay');
    bindDenomTotals('closeShiftForm', 'closingTotalDisplay');
</script>
