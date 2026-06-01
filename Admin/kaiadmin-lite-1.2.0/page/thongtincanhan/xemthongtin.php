<?php
if (!function_exists('admin_auth_bootstrap_session')) {
    require_once __DIR__ . '/../../includes/auth.php';
}
if (!class_exists('connect_db')) {
    require_once __DIR__ . '/../../class/clsconnect.php';
}
if (!class_exists('clsPayroll')) {
    require_once __DIR__ . '/../../class/clsPayroll.php';
}

admin_auth_bootstrap_session();

$currentUserId = $_SESSION['nhanvien_id'] ?? null;
if (!$currentUserId) {
    echo '<div class="container py-5"><div class="alert alert-danger">Vui lòng đăng nhập để tiếp tục.</div></div>';
    return;
}

$db = isset($GLOBALS['admin_db']) && $GLOBALS['admin_db'] instanceof connect_db
    ? $GLOBALS['admin_db']
    : new connect_db();

$employeeRows = $db->xuatdulieu_prepared(
    "SELECT n.idnv, n.HinhAnh, n.HoTen, n.GioiTinh, n.SoDienThoai, n.Email, n.DiaChi, n.ChucVu, v.tenvaitro
     FROM nhanvien n
     LEFT JOIN vaitro v ON n.idvaitro = v.idvaitro
     WHERE n.idnv = ?
     LIMIT 1",
    [(int) $currentUserId]
);
$employee = $employeeRows[0] ?? null;

if (!$employee) {
    echo '<div class="container py-5"><div class="alert alert-warning">Không tìm thấy thông tin nhân viên.</div></div>';
    return;
}

$weekOffset = isset($_GET['week']) ? (int) $_GET['week'] : 0;

$today = new DateTime();
$today->setTime(0, 0, 0);
$currentMonday = clone $today;
$currentMonday->modify('Monday this week');

$viewMonday = clone $currentMonday;
if ($weekOffset !== 0) {
    $viewMonday->modify(($weekOffset > 0 ? '+' : '') . $weekOffset . ' week');
}

$selectedDateValue = null;
if (isset($_GET['date'])) {
    $selectedDate = DateTime::createFromFormat('Y-m-d', $_GET['date']);
    if ($selectedDate) {
        $selectedDate->setTime(0, 0, 0);
        $selectedMonday = clone $selectedDate;
        $selectedMonday->modify('Monday this week');
        $viewMonday = $selectedMonday;
        $selectedDateValue = $selectedDate->format('Y-m-d');
        $diffSeconds = $selectedMonday->getTimestamp() - $currentMonday->getTimestamp();
        $weekOffset = intdiv($diffSeconds, 604800);
    }
}

$viewSunday = clone $viewMonday;
$viewSunday->modify('+6 days');

$startDate = $viewMonday->format('Y-m-d');
$endDate = $viewSunday->format('Y-m-d');
$weekRangeText = $viewMonday->format('d/m/Y') . ' - ' . $viewSunday->format('d/m/Y');

$weekDates = [];
for ($i = 0; $i < 7; $i++) {
    $day = clone $viewMonday;
    $day->modify('+' . $i . ' days');
    $weekDates[$day->format('N')] = $day;
}

$selectedDateValue = $selectedDateValue ?? $viewMonday->format('Y-m-d');

$caInfo = [];
$caRows = $db->xuatdulieu_prepared(
    "SELECT idca, tenca, giobatdau, gioketthuc
     FROM calamviec
     ORDER BY giobatdau, idca"
);
foreach ($caRows as $ca) {
    $caInfo[(int) $ca['idca']] = [
        'tenca' => $ca['tenca'],
        'giobatdau' => $ca['giobatdau'],
        'gioketthuc' => $ca['gioketthuc'],
    ];
}

$scheduleData = [];
if (!empty($caInfo)) {
    $scheduleRows = $db->xuatdulieu_prepared(
        "SELECT llv.ngay, llv.idca
         FROM lichlamviec llv
         INNER JOIN calamviec clv ON llv.idca = clv.idca
         WHERE llv.idnv = ? AND llv.ngay BETWEEN ? AND ?
         ORDER BY llv.ngay, clv.giobatdau",
        [(int) $currentUserId, $startDate, $endDate]
    );

    foreach ($scheduleRows as $row) {
        $rowDate = DateTime::createFromFormat('Y-m-d', $row['ngay']) ?: new DateTime($row['ngay']);
        $dayOfWeek = (int) $rowDate->format('N');
        $caId = (int) $row['idca'];

        if (!isset($scheduleData[$dayOfWeek])) {
            $scheduleData[$dayOfWeek] = [];
        }

        $scheduleData[$dayOfWeek][$caId] = true;
    }
}

$dayLabels = [
    1 => 'Thứ 2',
    2 => 'Thứ 3',
    3 => 'Thứ 4',
    4 => 'Thứ 5',
    5 => 'Thứ 6',
    6 => 'Thứ 7',
    7 => 'Chủ nhật',
];

$payrollPeriod = isset($_GET['pay_period']) ? trim($_GET['pay_period']) : date('Y-m');
if (!preg_match('/^\d{4}-\d{2}$/', $payrollPeriod)) {
    $payrollPeriod = date('Y-m');
}

$payrollLine = null;
$payrollError = '';
$payrollNote = '';

try {
    $payrollDb = new clsPayroll();
    $payrollLine = $payrollDb->getPersonalLine($payrollPeriod, (int) $currentUserId);
    if (!$payrollLine) {
        $payrollError = 'Chưa có bảng lương cho kỳ này. Vui lòng liên hệ quản lý để được tính lương.';
    } else {
        if (!empty($payrollLine['detail_json'])) {
            $decoded = json_decode((string) $payrollLine['detail_json'], true);
            if (is_array($decoded) && isset($decoded['note'])) {
                $payrollNote = (string) $decoded['note'];
            }
        }
    }
} catch (Throwable $e) {
    $payrollError = 'Không tải được bảng lương: ' . $e->getMessage();
}

$profileImage = 'assets/img/profile.jpg';
if (!empty($employee['HinhAnh'])) {
    $customPath = 'assets/img/' . ltrim($employee['HinhAnh'], '/');
    $absolutePath = realpath(__DIR__ . '/../../' . $customPath);
    $basePath = realpath(__DIR__ . '/../../');
    if ($absolutePath && $basePath && strpos($absolutePath, $basePath) === 0 && file_exists($absolutePath)) {
        $profileImage = $customPath;
    }
}

$gender = $employee['GioiTinh'] ?? 'Chưa cập nhật';

$contactItems = [
    'Số điện thoại' => $employee['SoDienThoai'] ?? '',
    'Email' => $employee['Email'] ?? '',
    'Địa chỉ' => $employee['DiaChi'] ?? '',
];
?>
<style>
/* Cho phép cuộn khi nội dung dài (lịch + bảng lương). */
.main-panel {
    height: auto !important;
    min-height: 100vh;
}
.main-panel > .container,
.main-panel > .container-full {
    min-height: auto !important;
    overflow: visible !important;
}
</style>

<div class="container py-4">
    <div class="row g-4">
        <div class="col-lg-4">
            <div class="card profile-card shadow-sm border-0 text-center h-100">
                <div class="card-body px-4 py-5">
                    <div class="profile-avatar mx-auto mb-3">
                        <img src="<?php echo htmlspecialchars($profileImage); ?>" alt="Avatar"
                             class="rounded-circle" style="width: 140px; height: 140px; object-fit: cover;">
                    </div>
                    <h3 class="fw-bold mb-0"><?php echo htmlspecialchars($employee['HoTen'] ?? ''); ?></h3>
                    <p class="text-muted mb-4">
                        <?php
                        $role = $employee['tenvaitro'] ?? $employee['ChucVu'] ?? '';
                        echo htmlspecialchars($role !== '' ? $role : 'Nhân viên');
                        ?>
                    </p>
                    <div class="profile-info">
                        <div class="info-item">
                            <span class="text-muted">Mã nhân viên</span>
                            <strong><?php echo htmlspecialchars((string) $employee['idnv']); ?></strong>
                        </div>
                        <div class="info-item">
                            <span class="text-muted">Giới tính</span>
                            <strong><?php echo htmlspecialchars($gender !== '' ? $gender : 'Chưa cập nhật'); ?></strong>
                        </div>
                    </div>
                    <div class="contact-info mt-4 text-start">
                        <h6 class="text-uppercase text-muted mb-3">Thông tin liên hệ</h6>
                        <?php foreach ($contactItems as $label => $value): ?>
                            <div class="d-flex align-items-center mb-2">
                                <span class="text-muted" style="min-width: 120px;"><?php echo htmlspecialchars($label); ?></span>
                                <span><?php echo htmlspecialchars($value !== '' ? $value : 'Chưa cập nhật'); ?></span>
                            </div>
                        <?php endforeach; ?>
                    </div>
                    <div class="mt-4">
                        <a href="index.php?page=suathongtin&idnv=<?php echo (int) $employee['idnv']; ?>" class="btn btn-warning">
                            <i class="fas fa-pencil-alt me-2"></i>Chỉnh sửa thông tin
                        </a>
                    </div>
                </div>
            </div>
        </div>

        <div class="col-lg-8">
            <div class="card shadow-sm border-0 h-100 mb-4">
                <div class="card-body p-4">
                    <div class="d-flex align-items-center flex-wrap gap-2 mb-3">
                        <h4 class="fw-bold mb-0">Lịch làm việc</h4>
                        
                    </div>
                    <div class="d-flex align-items-center gap-2 mb-3 flex-wrap">
                        <button class="btn btn-outline-secondary btn-sm" onclick="changeWeek(-1)">Tuần trước</button>
                        <div class="input-group input-group-sm" style="max-width: 330px;">
                            <span class="input-group-text bg-light fw-semibold" id="weekRange">
                                <?php echo htmlspecialchars($weekRangeText); ?>
                            </span>
                            <input type="date"
                                   class="form-control"
                                   id="weekPicker"
                                   value="<?php echo htmlspecialchars($selectedDateValue); ?>"
                                   title="Chọn ngày để xem lịch theo tuần">
                        </div>
                        <button class="btn btn-outline-secondary btn-sm" onclick="changeWeek(1)">Tuần sau</button>
                    </div>

                    <div class="table-responsive">
                        <table class="table table-bordered align-middle">
                            <thead class="table-light text-center">
                                <tr>
                                    <th style="min-width: 200px;">Ngày</th>
                                    <?php if (!empty($caInfo)): ?>
                                        <?php foreach ($caInfo as $caData): ?>
                                            <th>
                                                <?php echo htmlspecialchars($caData['tenca']); ?><br>
                                                <span class="small text-muted">
                                                    <?php echo htmlspecialchars($caData['giobatdau']); ?> - <?php echo htmlspecialchars($caData['gioketthuc']); ?>
                                                </span>
                                            </th>
                                        <?php endforeach; ?>
                                    <?php else: ?>
                                        <th class="text-muted">Chưa cấu hình ca làm việc</th>
                                    <?php endif; ?>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($dayLabels as $dayIndex => $dayLabel): ?>
                                    <tr>
                                        <td style="width: 220px;">
                                            <div class="fw-semibold"><?php echo htmlspecialchars($dayLabel); ?></div>
                                            <div class="small text-muted">
                                                <?php echo $weekDates[$dayIndex]->format('d/m/Y'); ?>
                                            </div>
                                        </td>
                                        <?php if (!empty($caInfo)): ?>
                                            <?php foreach ($caInfo as $caId => $caData): ?>
                                                <td class="text-center">
                                                    <?php if (!empty($scheduleData[$dayIndex][$caId])): ?>
                                                        <span class="badge bg-success">Làm việc</span>
                                                    <?php else: ?>
                                                        <span class="text-muted small">--</span>
                                                    <?php endif; ?>
                                                </td>
                                            <?php endforeach; ?>
                                        <?php else: ?>
                                            <td class="text-center text-muted" colspan="1">Không có dữ liệu ca làm việc.</td>
                                        <?php endif; ?>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
            <div class="card shadow-sm border-0">
                <div class="card-body p-4">
                    <div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mb-3">
                        <div>
                            <h4 class="fw-bold mb-0">Bảng lương của tôi</h4>
                            <div class="text-muted small">Xem lương theo kỳ (YYYY-MM)</div>
                        </div>
                        <form class="d-flex align-items-end gap-2" id="payrollForm">
                            <input type="hidden" name="page" value="xemthongtin">
                            <input type="hidden" name="week" value="<?php echo htmlspecialchars((string) $weekOffset); ?>">
                            <?php if (isset($_GET['date'])): ?>
                                <input type="hidden" name="date" value="<?php echo htmlspecialchars($selectedDateValue); ?>">
                            <?php endif; ?>
                            <div>
                                <label class="form-label mb-1">Kỳ lương</label>
                                <input type="month" class="form-control" name="pay_period" value="<?php echo htmlspecialchars($payrollPeriod); ?>" required>
                            </div>
                            <button type="submit" class="btn btn-primary mt-auto"><i class="fas fa-eye me-2"></i>Xem</button>
                        </form>
                    </div>

                    <div id="payrollMessage">
                        <?php if ($payrollError): ?>
                            <div class="alert alert-warning mb-0"><?php echo htmlspecialchars($payrollError); ?></div>
                        <?php endif; ?>
                    </div>

                    <div id="payrollContent">
                        <?php if ($payrollLine): ?>
                            <div class="row g-3 mb-3">
                                
                                <div class="col-md-4">
                                    <div class="bg-light rounded p-3 h-100">
                                        <div class="text-muted small">Giờ làm</div>
                                        <div class="fw-semibold"><?php echo number_format((float) ($payrollLine['working_hours'] ?? 0), 1); ?> giờ</div>
                                    </div>
                                </div>
                                <div class="col-md-4">
                                    <div class="bg-light rounded p-3 h-100">
                                        <div class="text-muted small">Thực lĩnh</div>
                                        <div class="fw-semibold text-success"><?php echo number_format((float) ($payrollLine['net_pay'] ?? 0)); ?>đ</div>
                                    </div>
                                </div>
                            </div>

                            <div class="table-responsive">
                                <table class="table table-bordered align-middle mb-3">
                                    <thead class="table-light">
                                        <tr>
                                            <th>Kỳ lương</th>
                                            <th>Lương cơ bản</th>
                                            <th>Giờ làm</th>
                                            <th>Thực lĩnh</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <tr>
                                            <td>
                                                <div class="fw-semibold"><?php echo htmlspecialchars($payrollPeriod); ?></div>
                                                <div class="text-muted small">
                                                    <?php echo htmlspecialchars($payrollLine['from_date'] ?? ''); ?> - <?php echo htmlspecialchars($payrollLine['to_date'] ?? ''); ?>
                                                </div>
                                            </td>
                                            <td><?php echo number_format((float) ($payrollLine['base_salary'] ?? 0)); ?>đ</td>
                                            <td><?php echo number_format((float) ($payrollLine['working_hours'] ?? 0), 1); ?> giờ</td>
                                            <td class="fw-semibold text-success"><?php echo number_format((float) ($payrollLine['net_pay'] ?? 0)); ?>đ</td>
                                        </tr>
                                    </tbody>
                                </table>
                            </div>
                            <p class="text-muted small mb-0">
                                <?php echo htmlspecialchars($payrollNote !== '' ? $payrollNote : 'Công thức hiện tại: lương giờ = lương cơ bản / 26 / 8; Thực lĩnh = tổng giờ làm * lương giờ (ngày lễ x3).'); ?>
                            </p>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
    function changeWeek(offset) {
        const params = new URLSearchParams(window.location.search);
        const current = parseInt(params.get('week') || '0', 10);
        params.set('week', current + offset);
        params.delete('date');
        window.location.search = params.toString();
    }

    document.addEventListener('DOMContentLoaded', function () {
        const weekPicker = document.getElementById('weekPicker');
        if (weekPicker) {
            weekPicker.addEventListener('change', function () {
                if (!this.value) return;
                const params = new URLSearchParams(window.location.search);
                params.set('date', this.value);
                params.delete('week');
                window.location.search = params.toString();
            });
        }

        const payrollForm = document.getElementById('payrollForm');
        if (payrollForm) {
            payrollForm.addEventListener('submit', function (e) {
                e.preventDefault();
                const monthInput = payrollForm.querySelector('input[name=\"pay_period\"]');
                const period = monthInput ? monthInput.value : '';
                if (!period) return;
                loadPayroll(period);
            });
        }
    });

    function escapeHtml(str) {
        return String(str ?? '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/\"/g, '&quot;')
            .replace(/'/g, '&#039;');
    }

    function formatNumber(num, digits = 0) {
        const n = Number(num || 0);
        return n.toLocaleString('vi-VN', { minimumFractionDigits: digits, maximumFractionDigits: digits });
    }

    function renderPayroll(payload) {
        const msgEl = document.getElementById('payrollMessage');
        const contentEl = document.getElementById('payrollContent');
        if (!msgEl || !contentEl) return;

        msgEl.innerHTML = '';

        if (!payload || !payload.ok) {
            const message = payload && payload.message ? payload.message : 'Không có dữ liệu.';
            msgEl.innerHTML = '<div class=\"alert alert-warning mb-0\">' + escapeHtml(message) + '</div>';
            contentEl.innerHTML = '';
            return;
        }

        const data = payload.data || {};
        const status = data.status || 'draft';
        const statusLabel = status === 'finalized' ? 'Đã chốt' : 'Chưa chốt';
        const statusClass = status === 'finalized' ? 'success' : 'secondary';
        const note = data.note || 'Công thức hiện tại: lương giờ = lương cơ bản / 26 / 8; Thực lĩnh = tổng giờ làm * hệ số ngày * lương giờ (ngày lễ x3).';

        contentEl.innerHTML = `
            <div class=\"row g-3 mb-3\">
                <div class=\"col-md-4\">
                    <div class=\"bg-light rounded p-3 h-100\">
                        <div class=\"text-muted small\">Tình trạng</div>
                        <div class=\"fw-semibold text-${statusClass}\">${escapeHtml(statusLabel)}</div>
                    </div>
                </div>
                <div class=\"col-md-4\">
                    <div class=\"bg-light rounded p-3 h-100\">
                        <div class=\"text-muted small\">Giờ làm</div>
                        <div class=\"fw-semibold\">${formatNumber(data.working_hours, 1)} giờ</div>
                    </div>
                </div>
                <div class=\"col-md-4\">
                    <div class=\"bg-light rounded p-3 h-100\">
                        <div class=\"text-muted small\">Thực lĩnh</div>
                        <div class=\"fw-semibold text-success\">${formatNumber(data.net_pay)}đ</div>
                    </div>
                </div>
            </div>
            <div class=\"table-responsive\">
                <table class=\"table table-bordered align-middle mb-3\">
                    <thead class=\"table-light\">
                        <tr>
                            <th>Kỳ lương</th>
                            <th>Lương cơ bản</th>
                            <th>Giờ làm</th>
                            <th>Thực lĩnh</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr>
                            <td>
                                <div class=\"fw-semibold\">${escapeHtml(data.period_code || '')}</div>
                                <div class=\"text-muted small\">${escapeHtml(data.from_date || '')} - ${escapeHtml(data.to_date || '')}</div>
                            </td>
                            <td>${formatNumber(data.base_salary)}đ</td>
                            <td>${formatNumber(data.working_hours, 1)} giờ</td>
                            <td class=\"fw-semibold text-success\">${formatNumber(data.net_pay)}đ</td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <p class=\"text-muted small mb-0\">${escapeHtml(note)}</p>
        `;
    }

    async function loadPayroll(period) {
        const msgEl = document.getElementById('payrollMessage');
        if (msgEl) {
            msgEl.innerHTML = '<div class=\"alert alert-info mb-2\">Đang tải...</div>';
        }
        try {
            const res = await fetch('page/thongtincanhan/payroll_ajax.php?pay_period=' + encodeURIComponent(period), {
                credentials: 'same-origin'
            });
            const data = await res.json();
            renderPayroll(data);
        } catch (e) {
            renderPayroll({ ok: false, message: 'Không tải được dữ liệu.' });
        }
    }
</script>
