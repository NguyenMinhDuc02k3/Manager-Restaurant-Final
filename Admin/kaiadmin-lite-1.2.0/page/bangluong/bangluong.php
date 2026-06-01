<?php
require_once __DIR__ . '/../../class/clsconnect.php';
require_once __DIR__ . '/../../class/clsPayroll.php';

$db = new clsPayroll();
$actionMessage = '';
$messageType = 'success';
$payrollStartDay = $db->getPayrollStartDay();

$periodCode = isset($_GET['period']) ? trim($_GET['period']) : (isset($_POST['period_code']) ? trim($_POST['period_code']) : date('Y-m'));

// Cập nhật ngày bắt đầu kỳ lương
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_start_day'])) {
    $newStartDay = isset($_POST['start_day']) ? (int) $_POST['start_day'] : 1;
    try {
        $db->savePayrollStartDay($newStartDay);
        $payrollStartDay = $db->getPayrollStartDay();
        $actionMessage = 'Đã lưu ngày bắt đầu kỳ lương: ngày ' . $payrollStartDay . ' hàng tháng.';
        $messageType = 'success';
    } catch (Exception $e) {
        $actionMessage = 'Không lưu được cấu hình kỳ lương: ' . $e->getMessage();
        $messageType = 'danger';
    }
}

// Tự động tính khi người dùng chọn kỳ lương (auto_calc=1) hoặc bấm nút tính lại (POST tính lương)
if (($_SERVER['REQUEST_METHOD'] === 'POST' && !isset($_POST['update_start_day'])) || (isset($_GET['auto_calc']) && $_SERVER['REQUEST_METHOD'] !== 'POST')) {
    try {
        $calc = $db->calculateSalaryForPeriod($periodCode, $_SESSION['nhanvien_id'] ?? null);
        $actionMessage = 'Đã tính bảng lương kỳ ' . htmlspecialchars($periodCode) . ' (' . count($calc['lines']) . ' nhân viên).';
        $messageType = 'success';
    } catch (Exception $e) {
        $actionMessage = 'Lỗi: ' . $e->getMessage();
        $messageType = 'danger';
    }
}

$rows = $db->listPeriodLines($periodCode);
$totalNet = 0;
$totalEmployees = count($rows);
$totalHours = 0;
foreach ($rows as $r) {
    $totalNet += (float)($r['net_pay'] ?? 0);
    $totalHours += (float)($r['working_hours'] ?? 0);
}
?>

<div class="container py-4">
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-3 mb-3">
        <div>
            <h3 class="mb-1"><i class="fas fa-money-check-alt me-2 text-primary"></i>Bảng lương</h3>
            <small class="text-muted">Tính theo giờ: lương cơ bản/26/8 * giờ làm * hệ số ngày (lễ 300%). Kỳ lương bắt đầu từ ngày <?php echo htmlspecialchars($payrollStartDay); ?> hàng tháng.</small>
        </div>
        <div class="d-flex align-items-end gap-2 flex-wrap">
            <form method="GET" class="d-flex align-items-end gap-2" id="form-period">
                <input type="hidden" name="page" value="bangluong">
                <input type="hidden" name="auto_calc" value="1">
                <div>
                    <label class="form-label mb-1">Kỳ lương (YYYY-MM)</label>
                    <input type="month" name="period" class="form-control" value="<?php echo htmlspecialchars($periodCode); ?>" required>
                </div>
                <button type="submit" class="btn btn-warning mt-auto"><i class="fas fa-calculator me-1"></i>Tính lại</button>
            </form>
            <button type="button" class="btn btn-outline-danger mt-auto" id="btnExportPayroll">
                <i class="fas fa-file-pdf me-1"></i>Xuất PDF
            </button>
        </div>
    </div>

    <div class="card border-0 shadow-sm mb-3">
        <div class="card-body">
            <form method="POST" class="row g-3 align-items-end">
                <input type="hidden" name="page" value="bangluong">
                <input type="hidden" name="update_start_day" value="1">
                <div class="col-sm-4 col-md-3">
                    <label class="form-label mb-1 fw-semibold">Ngày bắt đầu kỳ lương</label>
                    <input type="number" name="start_day" class="form-control" min="1" max="28" value="<?php echo htmlspecialchars($payrollStartDay); ?>" required>
                    <div class="form-text">Ví dụ nhập 5: kỳ 2025-12 sẽ tính từ 05/12 đến 04/01.</div>
                </div>
                <div class="col-auto">
                    <button type="submit" class="btn btn-primary"><i class="fa-solid fa-gear me-1"></i>Lưu cấu hình</button>
                </div>
            </form>
        </div>
    </div>

    <?php if ($actionMessage): ?>
        <div class="alert alert-<?php echo $messageType; ?> alert-dismissible fade show" role="alert">
            <?php echo htmlspecialchars($actionMessage); ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
    <?php endif; ?>

    <div class="row g-3 mb-3">
        <div class="col-md-3">
            <div class="card border-0 shadow-sm">
                <div class="card-body py-3">
                    <div class="text-muted small">Nhân viên</div>
                    <div class="h5 mb-0"><?php echo number_format($totalEmployees); ?></div>
                </div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="card border-0 shadow-sm">
                <div class="card-body py-3">
                    <div class="text-muted small">Tổng giờ</div>
                    <div class="h5 mb-0"><?php echo number_format($totalHours, 1); ?> h</div>
                </div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="card border-0 shadow-sm">
                <div class="card-body py-3">
                    <div class="text-muted small">Tổng chi</div>
                    <div class="h5 mb-0 text-success"><?php echo number_format($totalNet); ?>đ</div>
                </div>
            </div>
        </div>
    </div>

    <div class="card border-0 shadow-sm">
        <div class="card-body">
            <div class="table-responsive">
                <table class="table table-hover align-middle">
                    <thead class="table-light">
                        <tr>
                            <th>Nhân viên</th>
                            <th>Giờ làm</th>
                            <th>Lương cơ bản</th>
                            <th>Thực lĩnh</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (!empty($rows)): ?>
                            <?php foreach ($rows as $r): ?>
                                <tr>
                                    <td>
                                        <div class="fw-semibold"><?php echo htmlspecialchars($r['HoTen'] ?? 'Nhân viên'); ?></div>
                                        <small class="text-muted">Mã NV: <?php echo (int)($r['staff_id'] ?? 0); ?></small>
                                    </td>
                                    <td><?php echo number_format((float)$r['working_hours'], 1); ?> h</td>
                                    <td><?php echo number_format((float)$r['base_salary']); ?>đ</td>
                                    <td class="fw-semibold text-success"><?php echo number_format((float)$r['net_pay']); ?>đ</td>
                                </tr>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <tr>
                                <td colspan="7" class="text-center text-muted py-4">Chưa có dữ liệu cho kỳ <?php echo htmlspecialchars($periodCode); ?>.</td>
                            </tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
            <p class="text-muted small mb-0">Công thức: lương giờ = lương cơ bản / 26 / 8; Net = Σ(giờ làm * hệ số ngày * lương giờ). Ngày lễ hệ số 3x, không tính OT/phụ cấp.</p>
        </div>
    </div>
</div>

<!-- Nội dung dành riêng cho PDF (ẩn khỏi giao diện) -->
<div id="payrollPdfContent" style="display:none; max-width:900px; padding:16px; font-family: Arial, sans-serif; color:#000;">
    <style>
        #payrollPdfContent h3 { margin: 0 0 8px 0; text-transform: uppercase; }
        #payrollPdfContent .muted { color: #555; font-size: 12px; margin-bottom: 10px; }
        #payrollPdfContent .summary { display: flex; gap: 18px; margin: 0 0 10px 0; font-size: 13px; }
        #payrollPdfContent .summary div { padding: 8px 10px; border: 1px solid #ccc; border-radius: 6px; }
        #payrollPdfContent table { width: 100%; border-collapse: collapse; font-size: 12px; }
        #payrollPdfContent th, #payrollPdfContent td { border: 1px solid #888; padding: 6px 8px; text-align: left; }
        #payrollPdfContent th { background: #f3f3f3; }
    </style>
    <h3>BẢNG LƯƠNG KỲ <?php echo htmlspecialchars($periodCode); ?></h3>
    <div class="muted">
        Xuất lúc: <?php echo date('d/m/Y H:i'); ?> |
        Bắt đầu kỳ lương: ngày <?php echo htmlspecialchars($payrollStartDay); ?> hàng tháng.
    </div>
    <div class="summary">
        <div>Nhân viên: <strong><?php echo number_format($totalEmployees); ?></strong></div>
        <div>Tổng giờ: <strong><?php echo number_format($totalHours, 1); ?> h</strong></div>
        <div>Tổng chi: <strong><?php echo number_format($totalNet); ?>đ</strong></div>
    </div>
    <table>
        <thead>
            <tr>
                <th>Nhân viên</th>
                <th>Giờ làm</th>
                <th>Lương cơ bản</th>
                <th>Thực lĩnh</th>
            </tr>
        </thead>
        <tbody>
            <?php if (!empty($rows)): ?>
                <?php foreach ($rows as $r): ?>
                    <tr>
                        <td><?php echo htmlspecialchars($r['HoTen'] ?? 'Nhân viên'); ?> (Mã: <?php echo (int)($r['staff_id'] ?? 0); ?>)</td>
                        <td><?php echo number_format((float)$r['working_hours'], 1); ?> h</td>
                        <td><?php echo number_format((float)$r['base_salary']); ?>đ</td>
                        <td><?php echo number_format((float)$r['net_pay']); ?>đ</td>
                    </tr>
                <?php endforeach; ?>
            <?php else: ?>
                <tr><td colspan="4">Chưa có dữ liệu cho kỳ <?php echo htmlspecialchars($periodCode); ?>.</td></tr>
            <?php endif; ?>
        </tbody>
    </table>
</div>

<script src="https://cdnjs.cloudflare.com/ajax/libs/html2canvas/1.4.1/html2canvas.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/jspdf/2.5.1/jspdf.umd.min.js"></script>
<script>
// Auto submit khi chọn kỳ lương để hiển thị bảng ngay
document.addEventListener('DOMContentLoaded', () => {
    const form = document.getElementById('form-period');
    const periodInput = document.querySelector('#form-period input[name="period"]');
    if (form && periodInput) {
        periodInput.addEventListener('change', () => form.submit());
    }

    const exportBtn = document.getElementById('btnExportPayroll');
    const pdfContent = document.getElementById('payrollPdfContent');
    const defaultPeriod = <?php echo json_encode($periodCode, JSON_UNESCAPED_UNICODE); ?>;

    exportBtn?.addEventListener('click', async () => {
        const { jsPDF } = window.jspdf || {};
        if (!jsPDF || typeof html2canvas === 'undefined') {
            alert('Không tìm thấy thư viện xuất PDF.');
            return;
        }
        if (!pdfContent) return;

        pdfContent.style.display = 'block';
        const canvas = await html2canvas(pdfContent, { scale: 2, useCORS: true });
        const imgData = canvas.toDataURL('image/png');

        const pdf = new jsPDF('p', 'mm', 'a4');
        const pageWidth = pdf.internal.pageSize.getWidth();
        const pageHeight = pdf.internal.pageSize.getHeight();
        const imgProps = pdf.getImageProperties(imgData);
        const imgHeight = (imgProps.height * pageWidth) / imgProps.width;

        let heightLeft = imgHeight;
        let position = 0;

        pdf.addImage(imgData, 'PNG', 0, position, pageWidth, imgHeight);
        heightLeft -= pageHeight;

        while (heightLeft > 0) {
            position = heightLeft - imgHeight;
            pdf.addPage();
            pdf.addImage(imgData, 'PNG', 0, position, pageWidth, imgHeight);
            heightLeft -= pageHeight;
        }

        const periodVal = periodInput?.value || defaultPeriod || 'ky-luong';
        pdf.save(`bang-luong-${periodVal}.pdf`);
        pdfContent.style.display = 'none';
    });
});
</script>
