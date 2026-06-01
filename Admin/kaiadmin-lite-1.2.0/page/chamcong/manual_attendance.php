<?php
require_once __DIR__ . '/../../class/clsconnect.php';
if (!isset($conn) || !($conn instanceof mysqli)) {
    $admin_db = new connect_db();
    $conn = $admin_db->getConnection();
}



$messages = [];
$errors = [];
$debugDbError = '';
$selectedEmployee = '';
$selectedAction = 'checkin';
$selectedDate = date('Y-m-d');
$selectedTime = date('H:i');
$selectedShift = '';
$inputReason = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $employeeId = isset($_POST['idnv']) ? (int) $_POST['idnv'] : 0;
    $selectedEmployee = (string) $employeeId;
    $selectedAction = $_POST['action'] === 'checkout' ? 'checkout' : 'checkin';
    $selectedDate = $_POST['ngay'] ?: date('Y-m-d');
    $selectedTime = $_POST['thoigian'] ?: date('H:i');
    $selectedShift = isset($_POST['idca']) ? (string) (int) $_POST['idca'] : '';
    $inputReason = trim($_POST['reason'] ?? '');

    if ($employeeId <= 0) {
        $errors[] = 'Vui lòng chọn nhân viên.';
    }
    $shiftInt = (int) $selectedShift;
    if (!in_array($shiftInt, [1, 2, 3], true)) {
        $errors[] = 'Vui lòng chọn ca (sáng/chiều/tối).';
    }
    if ($inputReason === '') {
        $errors[] = 'Vui lòng nhập lý do nhân viên chấm công thủ công.';
    }

    $timestamp = DateTime::createFromFormat('Y-m-d H:i', $selectedDate . ' ' . $selectedTime);
    if (!$timestamp) {
        $errors[] = 'Ngày hoặc giờ không hợp lệ.';
    }

    if (!$errors) {
        $employeeStmt = $conn->prepare('SELECT HoTen FROM nhanvien WHERE idnv = ? LIMIT 1');
        $employeeStmt->bind_param('i', $employeeId);
        $employeeStmt->execute();
        $employeeStmt->bind_result($employeeName);
        if (!$employeeStmt->fetch()) {
            $errors[] = 'Không tìm thấy nhân viên.';
        }
        $employeeStmt->close();
    }

    if (!$errors && isset($timestamp)) {
        $timestampStr = $timestamp->format('Y-m-d H:i:s');
        $workingDate = $timestamp->format('Y-m-d');

        // Kiểm tra bản ghi cùng ngày + cùng ca
        $stmt = $conn->prepare('SELECT id, checkin_at, checkout_at, idca FROM chamcong WHERE idnv = ? AND ngay = ? AND idca = ? LIMIT 1');
        $stmt->bind_param('isi', $employeeId, $workingDate, $shiftInt);
        $stmt->execute();
        $stmt->bind_result($attendanceId, $checkinAt, $checkoutAt, $existingShift);
        $recordExists = $stmt->fetch();
        $stmt->close();

        $ok = true;

        if ($recordExists) {
            if ($selectedAction === 'checkin') {
                $update = $conn->prepare('UPDATE chamcong SET checkin_at = ?, idca = ?, last_score = 1 WHERE id = ?');
                $update->bind_param('sii', $timestampStr, $shiftInt, $attendanceId);
            } else {
                // Giữ idca cũ nếu đã có, ngược lại set theo lựa chọn mới
                $shiftToUse = $existingShift ?: $shiftInt;
                $update = $conn->prepare('UPDATE chamcong SET checkout_at = ?, idca = ?, last_score = 1 WHERE id = ?');
                $update->bind_param('sii', $timestampStr, $shiftToUse, $attendanceId);
            }
            if (!$update->execute()) {
                $ok = false;
                $debugDbError = $conn->error ?: 'Lỗi ghi dữ liệu';
            }
            $update->close();
        } else {
            $checkinValue = $selectedAction === 'checkin' ? $timestampStr : null;
            $checkoutValue = $selectedAction === 'checkout' ? $timestampStr : null;
            $insert = $conn->prepare('INSERT INTO chamcong (idnv, idca, ngay, checkin_at, checkout_at, last_score) VALUES (?, ?, ?, ?, ?, 1)');
            $insert->bind_param('iisss', $employeeId, $shiftInt, $workingDate, $checkinValue, $checkoutValue);
            if (!$insert->execute()) {
                $ok = false;
                $debugDbError = $conn->error ?: 'Lỗi ghi dữ liệu';
            }
            $insert->close();
        }

        if ($ok) {
            $note = sprintf('[%s] %s', strtoupper($selectedAction), $inputReason);
            $log = $conn->prepare('INSERT INTO attendance_log (idnv, matched, score, source, snapshot_path, note) VALUES (?, 1, 1, "manual", "", ?)');
            $log->bind_param('is', $employeeId, $note);
            $log->execute();
            $log->close();

            $messages[] = sprintf(
                '%s đã được ghi nhận %s thủ công vào %s.',
                htmlspecialchars($employeeName ?? ('NV' . $employeeId)),
                $selectedAction === 'checkout' ? 'checkout' : 'checkin',
                $timestampStr
            );
            $inputReason = '';
        } else {
            $errors[] = 'Không ghi được vào bảng chấm công. ' . $debugDbError;
        }
    }
}

$employees = [];
$employeeResult = $conn->query('SELECT idnv, HoTen FROM nhanvien ORDER BY HoTen ASC');
if ($employeeResult) {
    while ($row = $employeeResult->fetch_assoc()) {
        $employees[] = $row;
    }
    $employeeResult->close();
}

$todayAttendance = [];
$viewDate = isset($_GET['view_date']) && $_GET['view_date'] !== '' ? $_GET['view_date'] : date('Y-m-d');
$stmtToday = $conn->prepare(
    'SELECT c.ngay, c.checkin_at, c.checkout_at, c.idca, n.HoTen 
     FROM chamcong c 
     JOIN nhanvien n ON c.idnv = n.idnv 
     WHERE c.ngay = ? 
     ORDER BY n.HoTen ASC'
);
$stmtToday->bind_param('s', $viewDate);
$stmtToday->execute();
$resultToday = $stmtToday->get_result();
if ($resultToday) {
    $todayAttendance = $resultToday->fetch_all(MYSQLI_ASSOC);
    $resultToday->close();
}
$stmtToday->close();
?>

<div class="container py-4">
    <div class="d-flex justify-content-between align-items-center mb-4">
        <h2>Chấm công thủ công</h2>
        <a href="index.php?page=erp" class="btn btn-secondary">
            <i class="fas fa-arrow-left me-2"></i>Quay lại ERP
        </a>
    </div>

    <?php if ($messages): ?>
        <div class="alert alert-success">
            <?php foreach ($messages as $msg): ?>
                <div><?php echo $msg; ?></div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

    <?php if ($errors): ?>
        <div class="alert alert-danger">
            <?php foreach ($errors as $err): ?>
                <div><?php echo htmlspecialchars($err, ENT_QUOTES, 'UTF-8'); ?></div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

    <div class="card mb-4">
        <div class="card-body">
            <form method="POST">
                <div class="row g-3">
                    <div class="col-md-4">
                        <label for="idnv" class="form-label">Nhân viên</label>
                        <select class="form-select" id="idnv" name="idnv" required>
                            <option value="" disabled <?php echo $selectedEmployee === '' ? 'selected' : ''; ?>>Chọn nhân viên</option>
                            <?php foreach ($employees as $emp): ?>
                                <option value="<?php echo (int) $emp['idnv']; ?>" <?php echo ((string) $emp['idnv'] === $selectedEmployee) ? 'selected' : ''; ?>>
                                    <?php echo htmlspecialchars($emp['HoTen'], ENT_QUOTES, 'UTF-8'); ?> (<?php echo (int) $emp['idnv']; ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-3">
                        <label for="ngay" class="form-label">Ngày</label>
                        <input type="date" class="form-control" id="ngay" name="ngay" value="<?php echo htmlspecialchars($selectedDate, ENT_QUOTES, 'UTF-8'); ?>" required>
                    </div>
                    <div class="col-md-3">
                        <label for="thoigian" class="form-label">Giờ</label>
                        <input type="time" class="form-control" id="thoigian" name="thoigian" value="<?php echo htmlspecialchars($selectedTime, ENT_QUOTES, 'UTF-8'); ?>" required>
                    </div>
                    <div class="col-md-2">
                        <label for="idca" class="form-label">Ca làm</label>
                        <select class="form-select" id="idca" name="idca" required>
                            <option value="" disabled <?php echo $selectedShift === '' ? 'selected' : ''; ?>>Chọn ca</option>
                            <option value="1" <?php echo $selectedShift === '1' ? 'selected' : ''; ?>>Ca sáng</option>
                            <option value="2" <?php echo $selectedShift === '2' ? 'selected' : ''; ?>>Ca chiều</option>
                            <option value="3" <?php echo $selectedShift === '3' ? 'selected' : ''; ?>>Ca tối</option>
                        </select>
                    </div>
                    <div class="col-md-2">
                        <label for="action" class="form-label">Thao tác</label>
                        <select class="form-select" id="action" name="action">
                            <option value="checkin" <?php echo $selectedAction === 'checkin' ? 'selected' : ''; ?>>Checkin</option>
                            <option value="checkout" <?php echo $selectedAction === 'checkout' ? 'selected' : ''; ?>>Checkout</option>
                        </select>
                    </div>
                </div>
                <div class="mt-3">
                    <label for="reason" class="form-label">Lý do (bắt buộc)</label>
                    <textarea class="form-control" id="reason" name="reason" rows="2" placeholder="Nhân viên trình bày lý do..." required><?php echo htmlspecialchars($inputReason, ENT_QUOTES, 'UTF-8'); ?></textarea>
                </div>
                <div class="mt-4">
                    <button type="submit" class="btn btn-primary">
                        <i class="fas fa-save me-2"></i>Ghi nhận
                    </button>
                </div>
            </form>
        </div>
    </div>

    <div class="card">
        <div class="card-header">
            <div class="d-flex align-items-center justify-content-between flex-wrap gap-2">
                <strong>Chấm công ngày</strong>
                <form method="GET" class="d-flex align-items-center gap-2 mb-0">
                    <input type="hidden" name="page" value="chamcong_tay">
                    <input type="date" class="form-control" name="view_date" value="<?php echo htmlspecialchars($viewDate, ENT_QUOTES, 'UTF-8'); ?>" style="max-width: 180px;">
                    <button type="submit" class="btn btn-outline-primary btn-sm">Xem</button>
                </form>
            </div>
            <div class="small text-muted mt-1">Ngày đang xem: <?php echo htmlspecialchars($viewDate, ENT_QUOTES, 'UTF-8'); ?></div>
        </div>
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table table-striped mb-0">
                    <thead>
                        <tr>
                            <th>Nhân viên</th>
                            <th>Ca</th>
                            <th>Checkin</th>
                            <th>Checkout</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($todayAttendance)): ?>
                            <tr>
                                <td colspan="3" class="text-center">Chưa có dữ liệu hôm nay.</td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($todayAttendance as $row): ?>
                                <tr>
                                    <td><?php echo htmlspecialchars($row['HoTen'], ENT_QUOTES, 'UTF-8'); ?></td>
                                    <td>
                                        <?php
                                        $shiftLabel = '';
                                        if ((int)$row['idca'] === 1) $shiftLabel = 'Sáng';
                                        elseif ((int)$row['idca'] === 2) $shiftLabel = 'Chiều';
                                        elseif ((int)$row['idca'] === 3) $shiftLabel = 'Tối';
                                        echo $shiftLabel ? htmlspecialchars($shiftLabel, ENT_QUOTES, 'UTF-8') : '<em>--</em>';
                                        ?>
                                    </td>
                                    <td><?php echo $row['checkin_at'] ? htmlspecialchars($row['checkin_at'], ENT_QUOTES, 'UTF-8') : '<em>--</em>'; ?></td>
                                    <td><?php echo $row['checkout_at'] ? htmlspecialchars($row['checkout_at'], ENT_QUOTES, 'UTF-8') : '<em>--</em>'; ?></td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>
