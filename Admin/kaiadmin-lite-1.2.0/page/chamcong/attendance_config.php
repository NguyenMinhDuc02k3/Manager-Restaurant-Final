<?php
// Admin/kaiadmin-lite-1.2.0/page/chamcong/attendance_config.php
// Trang cấu hình dải IP cho phép và khung giờ chấm công.

$networkPath = __DIR__ . '/../../includes/attendance_network.php';
$schedulePath = __DIR__ . '/../../includes/attendance_schedule.php';

$errors = [];
$success = null;

$networkConfig = loadNetworkConfig($networkPath);
$scheduleConfig = loadScheduleConfig($schedulePath);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $allowedCidrs = parseCidrs($_POST['allowed_cidrs'] ?? '');
    $checkinWindows = parseWindows($_POST['checkin_windows'] ?? '');
    $checkoutWindows = parseWindows($_POST['checkout_windows'] ?? '');

    if ($allowedCidrs === null) {
        $errors[] = 'Định dạng CIDR/IP không hợp lệ. Mỗi dòng: 192.168.100.0/24 hoặc 183.81.127.43/32.';
    }
    if ($checkinWindows === null || $checkoutWindows === null) {
        $errors[] = 'Định dạng khung giờ không hợp lệ. Mỗi dòng: HH:MM-HH:MM (ví dụ 08:00-08:15).';
    }

    if (!$errors) {
        $networkSaveOk = saveNetworkConfig($networkPath, ['allowed_cidrs' => $allowedCidrs]);
        $scheduleSaveOk = saveScheduleConfig($schedulePath, [
            'checkin' => $checkinWindows,
            'checkout' => $checkoutWindows,
        ]);

        if ($networkSaveOk && $scheduleSaveOk) {
            $success = 'Đã lưu cấu hình.';
            $networkConfig['allowed_cidrs'] = $allowedCidrs;
            $scheduleConfig['checkin'] = $checkinWindows;
            $scheduleConfig['checkout'] = $checkoutWindows;
        } else {
            if (!$networkSaveOk) {
                $errors[] = 'Không ghi được file attendance_network.php (kiểm tra quyền ghi).';
            }
            if (!$scheduleSaveOk) {
                $errors[] = 'Không ghi được file attendance_schedule.php (kiểm tra quyền ghi).';
            }
        }
    }
}

function loadNetworkConfig(string $path): array
{
    if (file_exists($path)) {
        $loaded = include $path;
        if (is_array($loaded) && isset($loaded['allowed_cidrs'])) {
            return ['allowed_cidrs' => (array) $loaded['allowed_cidrs']];
        }
    }
    return ['allowed_cidrs' => []];
}

function loadScheduleConfig(string $path): array
{
    if (file_exists($path)) {
        $loaded = include $path;
        if (is_array($loaded)) {
            return [
                'checkin' => isset($loaded['checkin']) && is_array($loaded['checkin']) ? $loaded['checkin'] : [],
                'checkout' => isset($loaded['checkout']) && is_array($loaded['checkout']) ? $loaded['checkout'] : [],
            ];
        }
    }
    return ['checkin' => [], 'checkout' => []];
}

function parseCidrs(string $raw): ?array
{
    $lines = array_filter(array_map('trim', preg_split('/\r\n|\r|\n/', $raw)));
    $result = [];
    foreach ($lines as $line) {
        // Chấp nhận IPv4 CIDR hoặc IP đơn (không mask -> gán /32)
        if (preg_match('/^\\d{1,3}(?:\\.\\d{1,3}){3}(?:\\/\\d{1,2})?$/', $line)) {
            if (strpos($line, '/') === false) {
                $line .= '/32';
            }
            $result[] = $line;
            continue;
        }
        // Cho phép IPv6 CIDR cơ bản
        if (preg_match('/^[0-9a-fA-F:]+\\/\\d{1,3}$/', $line)) {
            $result[] = $line;
            continue;
        }
        return null;
    }
    return $result;
}

function parseWindows(string $raw): ?array
{
    $lines = array_map('trim', preg_split('/\r\n|\r|\n/', $raw));
    $result = [];
    foreach ($lines as $line) {
        if ($line === '') {
            continue;
        }
        if (!preg_match('/^(\\d{1,2}:\\d{2})\\s*-\\s*(\\d{1,2}:\\d{2})$/', $line, $m)) {

            return null;
        }
        $result[] = ['start' => $m[1], 'end' => $m[2]];
    }
    return $result;
}

function saveNetworkConfig(string $path, array $data): bool
{
    $export = var_export($data, true);
    $content = <<<PHP
<?php
/**
 * Tự động sinh bởi trang cấu hình chấm công.
 * Danh sách CIDR/IP được phép truy cập trang chấm công (webcam).
 */
return {$export};
PHP;
    return (bool) file_put_contents($path, $content);
}

function saveScheduleConfig(string $path, array $data): bool
{
    $export = var_export($data, true);
    $content = <<<PHP
<?php
/**
 * Tự động sinh bởi trang cấu hình chấm công.
 * Khung giờ chấm công (checkin/checkout).
 */
return {$export};
PHP;
    return (bool) file_put_contents($path, $content);
}

function renderWindows(array $windows): string
{
    return implode("\n", array_map(static function ($w) {
        return ($w['start'] ?? '') . '-' . ($w['end'] ?? '');
    }, $windows));
}
?>
<div class="container py-4">
    <div class="row">
        <div class="col-lg-8 mx-auto">
            <h3 class="mb-3">Cấu hình chấm công</h3>
            <?php if ($success): ?>
                <div class="alert alert-success"><?php echo htmlspecialchars($success, ENT_QUOTES); ?></div>
            <?php endif; ?>
            <?php if ($errors): ?>
                <div class="alert alert-danger">
                    <ul class="mb-0">
                        <?php foreach ($errors as $err): ?>
                            <li><?php echo htmlspecialchars($err, ENT_QUOTES); ?></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php endif; ?>
            <div class="card shadow-sm">
                <div class="card-body">
                    <form method="post">
                        <div class="mb-3">
                            <label class="form-label fw-semibold">Danh sách IP/CIDR được phép</label>
                            <textarea name="allowed_cidrs" class="form-control" rows="4" placeholder="183.81.127.43/32&#10;192.168.100.0/24"><?php echo htmlspecialchars(implode("\n", $networkConfig['allowed_cidrs']), ENT_QUOTES); ?></textarea>
                            <div class="form-text">Mỗi dòng một mục. Nếu chỉ nhập IP, hệ thống tự thêm /32.</div>
                        </div>
                        <hr>
                        <div class="row">
                            <div class="col-md-6">
                                <label class="form-label fw-semibold">Khung giờ checkin (mỗi dòng HH:MM-HH:MM)</label>
                                <textarea name="checkin_windows" class="form-control" rows="6" placeholder="08:00-08:15&#10;14:00-14:15&#10;18:00-18:15"><?php echo htmlspecialchars(renderWindows($scheduleConfig['checkin']), ENT_QUOTES); ?></textarea>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label fw-semibold">Khung giờ checkout (mỗi dòng HH:MM-HH:MM)</label>
                                <textarea name="checkout_windows" class="form-control" rows="6" placeholder="11:30-12:00&#10;17:00-17:30&#10;21:00-22:30"><?php echo htmlspecialchars(renderWindows($scheduleConfig['checkout']), ENT_QUOTES); ?></textarea>
                            </div>
                        </div>
                        <div class="mt-4 d-flex gap-2">
                            <button type="submit" class="btn btn-primary">Lưu cấu hình</button>
                            <a href="index.php?page=erp.php" class="btn btn-outline-secondary">Về ERP</a>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </div>
</div>
