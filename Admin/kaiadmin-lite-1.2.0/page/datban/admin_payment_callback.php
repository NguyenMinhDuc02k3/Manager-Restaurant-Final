<?php
require_once __DIR__ . '/../../includes/auth.php';
admin_auth_bootstrap_session();

require_once __DIR__ . '/../../class/clsconnect.php';
require_once __DIR__ . '/../../class/clsdatban.php';
require_once __DIR__ . '/../../../../User/restoran-1.0.0/helpers/booking_qr.php';

$db = new connect_db();

/**
 * Nạp autoload Gmail API.
 */
function admin_load_gmail_autoload(): bool
{
    static $loaded = false;
    if ($loaded) {
        return true;
    }
    $cnmRoot = realpath(__DIR__ . '/../../../..'); // /CNM
    $candidates = [
        $cnmRoot . '/vendor/autoload.php',
        __DIR__ . '/../../../vendor/autoload.php',
        __DIR__ . '/../../vendor/autoload.php',
        __DIR__ . '/../vendor/autoload.php',
    ];
    foreach ($candidates as $autoload) {
        if ($autoload && file_exists($autoload)) {
            require_once $autoload;
            $loaded = true;
            error_log("[gmail] Loaded autoload from: {$autoload}");
            break;
        }
    }
    if (!$loaded) {
        error_log('[gmail] Không tìm thấy vendor/autoload.php (Gmail API).');
    }
    return $loaded;
}

/**
 * Khởi tạo Gmail Client dùng refresh token.
 */
function admin_init_gmail_client_basic(): ?Google_Client
{
    if (!admin_load_gmail_autoload()) {
        return null;
    }
    if (!class_exists('Google_Client')) {
        error_log('[gmail] Google_Client chưa sẵn sàng.');
        return null;
    }

    $cnmRoot = realpath(__DIR__ . '/../../../..'); // /CNM
    $clientSecretCandidates = [
        $cnmRoot . '/gmail/client_secret.json',
        __DIR__ . '/../../../../gmail/client_secret.json',
        __DIR__ . '/../../../gmail/client_secret.json',
        __DIR__ . '/../../gmail/client_secret.json',
        __DIR__ . '/client_secret.json',
    ];
    $tokenCandidates = [
        $cnmRoot . '/gmail/token_gmail.json',
        __DIR__ . '/../../../../gmail/token_gmail.json',
        __DIR__ . '/../../../gmail/token_gmail.json',
        __DIR__ . '/../../gmail/token_gmail.json',
        __DIR__ . '/token_gmail.json',
    ];

    $clientSecretPath = null;
    foreach ($clientSecretCandidates as $path) {
        if ($path && file_exists($path)) {
            $clientSecretPath = $path;
            error_log("[gmail] Using client_secret.json at: {$path}");
            break;
        }
    }
    if (!$clientSecretPath) {
        error_log('[gmail] Không tìm thấy client_secret.json.');
        return null;
    }

    $client = new Google_Client();
    $client->setApplicationName('CNM Restaurant Gmail');
    $client->setAuthConfig($clientSecretPath);
    $client->setAccessType('offline');
    $client->setPrompt('consent');
    $client->setScopes([Google_Service_Gmail::GMAIL_SEND]);

    $token = null;
    $tokenPathUsed = null;
    foreach ($tokenCandidates as $path) {
        if ($path && file_exists($path)) {
            $token = json_decode(file_get_contents($path), true);
            $tokenPathUsed = $path;
            error_log("[gmail] Using token_gmail.json at: {$path}");
            break;
        }
    }
    if (!$token) {
        error_log('[gmail] Chưa có token_gmail.json.');
        return null;
    }

    $client->setAccessToken($token);
    if ($client->isAccessTokenExpired()) {
        if ($client->getRefreshToken()) {
            $client->fetchAccessTokenWithRefreshToken($client->getRefreshToken());
            $newToken = $client->getAccessToken();
            $targetPath = $tokenPathUsed ?: ($cnmRoot . '/gmail/token_gmail.json');
            if ($targetPath) {
                @file_put_contents($targetPath, json_encode($newToken));
                error_log("[gmail] Refresh token thành công, đã ghi lại token tại: {$targetPath}");
            }
        } else {
            error_log('[gmail] Token hết hạn và không có refresh_token.');
            return null;
        }
    }

    return $client;
}

/**
 * Build raw MIME cho Gmail API.
 */
function admin_build_gmail_raw_message_basic(string $to, string $subject, string $bodyText, string $bodyHtml): string
{
    $subjectEncoded  = '=?UTF-8?B?' . base64_encode($subject) . '?=';
    $fromNameEncoded = '=?UTF-8?B?' . base64_encode('Nhà hàng Restoran') . '?=';
    $boundaryAlt     = '=_Alt_' . uniqid();

    $raw  = '';
    $raw .= "From: {$fromNameEncoded} <me>\r\n";
    $raw .= "To: {$to}\r\n";
    $raw .= "Subject: {$subjectEncoded}\r\n";
    $raw .= "MIME-Version: 1.0\r\n";
    $raw .= "Content-Type: multipart/alternative; boundary=\"{$boundaryAlt}\"\r\n\r\n";

    $raw .= "--{$boundaryAlt}\r\n";
    $raw .= "Content-Type: text/plain; charset=UTF-8\r\n";
    $raw .= "Content-Transfer-Encoding: 8bit\r\n\r\n";
    $raw .= $bodyText . "\r\n\r\n";

    $raw .= "--{$boundaryAlt}\r\n";
    $raw .= "Content-Type: text/html; charset=UTF-8\r\n";
    $raw .= "Content-Transfer-Encoding: 8bit\r\n\r\n";
    $raw .= $bodyHtml . "\r\n\r\n";

    $raw .= "--{$boundaryAlt}--";

    $base64 = base64_encode($raw);
    return rtrim(strtr($base64, ['+' => '-', '/' => '_']), '=');
}

/**
 * Gửi email xác nhận đặt bàn thành công qua Gmail API.
 */
function admin_send_booking_success_email(array $bookingInfo, array $tablesInfo, array $menuItemsInfo, array $metaInfo, float $totalAmountValue, float $depositAmountValue, float $remainingAmountValue): void
{
    $email = trim($bookingInfo['email'] ?? '');
    if ($email === '') {
        return;
    }
    if (!class_exists('Google_Service_Gmail')) {
        admin_load_gmail_autoload();
    }
    if (!class_exists('Google_Service_Gmail')) {
        error_log('[gmail] Google_Service_Gmail chưa sẵn sàng, bỏ qua gửi email xác nhận.');
        return;
    }
    $client = admin_init_gmail_client_basic();
    if (!$client) {
        return;
    }
    $service = new Google_Service_Gmail($client);

    $bookingId = $bookingInfo['madatban'] ?? '';
    $bookingTime = isset($bookingInfo['NgayDatBan']) ? date('d/m/Y H:i', strtotime($bookingInfo['NgayDatBan'])) : '—';
    $tableLabels = [];
    foreach ($tablesInfo as $tableRow) {
        $label = 'Bàn ' . ($tableRow['SoBan'] ?? ('#' . ($tableRow['idban'] ?? '')));
        if (!empty($tableRow['TenKV'])) {
            $label .= ' (' . $tableRow['TenKV'] . ')';
        }
        $tableLabels[] = $label;
    }
    $tableList = !empty($tableLabels) ? implode(', ', $tableLabels) : 'Chưa gán bàn';
    $noteDisplay = trim($metaInfo['note'] ?? '');
    $customerName = $bookingInfo['tenKH'] ?? 'Quý khách';
    $qrUrl = build_booking_qr_url($bookingInfo['madatban'] ?? 0, $bookingInfo['NgayDatBan'] ?? '');

    $subject = 'Xác nhận đặt bàn thành công #' . $bookingId;
    $plainText = "Chào {$customerName},\n\n"
        . "Đơn đặt bàn #{$bookingId} đã được xác nhận.\n"
        . "Thời gian: {$bookingTime}\n"
        . "Bàn: {$tableList}\n"
        . "Tổng: " . number_format($totalAmountValue) . "đ\n"
        . "Đã cọc: " . number_format($depositAmountValue) . "đ\n"
        . "Còn lại: " . number_format($remainingAmountValue) . "đ\n"
        . "Xem chi tiết/QR: {$qrUrl}\n\n"
        . "Cảm ơn bạn!";

    $htmlTables = '';
    if (!empty($tablesInfo)) {
        $htmlTables .= '<ul style="padding-left:18px;margin:8px 0;">';
        foreach ($tablesInfo as $tRow) {
            $htmlTables .= '<li><strong>Bàn ' . htmlspecialchars($tRow['SoBan'] ?? '') . '</strong>'
                . (!empty($tRow['TenKV']) ? ' - ' . htmlspecialchars($tRow['TenKV']) : '')
                . '</li>';
        }
        $htmlTables .= '</ul>';
    }

    $htmlMenu = '';
    if (!empty($menuItemsInfo)) {
        $htmlMenu .= '<table style="width:100%;border-collapse:collapse;margin-top:10px;font-size:14px;">'
            . '<thead><tr><th style="border:1px solid #ddd;padding:6px;text-align:left;">Món</th>'
            . '<th style="border:1px solid #ddd;padding:6px;text-align:center;">SL</th>'
            . '<th style="border:1px solid #ddd;padding:6px;text-align:right;">Thành tiền</th></tr></thead><tbody>';
        foreach ($menuItemsInfo as $item) {
            $htmlMenu .= '<tr>'
                . '<td style="border:1px solid #ddd;padding:6px;">' . htmlspecialchars($item['tenmonan'] ?? 'Món') . '</td>'
                . '<td style="border:1px solid #ddd;padding:6px;text-align:center;">' . (int)($item['SoLuong'] ?? 0) . '</td>'
                . '<td style="border:1px solid #ddd;padding:6px;text-align:right;">' . number_format((float)($item['ThanhTien'] ?? 0)) . 'đ</td>'
                . '</tr>';
        }
        $htmlMenu .= '</tbody></table>';
    }

    $bodyHtml = '
    <div style="font-family:Arial,sans-serif;line-height:1.6;color:#333;max-width:640px;margin:0 auto;padding:20px;">
        <h2 style="color:#d97706;margin:0 0 10px;">Xác nhận đặt bàn thành công</h2>
        <p>Chào ' . htmlspecialchars($customerName) . ',</p>
        <p>Đơn đặt bàn <strong>#' . htmlspecialchars($bookingId) . '</strong> đã được xác nhận.</p>
        <p><strong>Thời gian:</strong> ' . htmlspecialchars($bookingTime) . '<br>
           <strong>Bàn:</strong> ' . htmlspecialchars($tableList) . '<br>
           <strong>Tổng:</strong> ' . number_format($totalAmountValue) . 'đ<br>
           <strong>Đã cọc:</strong> ' . number_format($depositAmountValue) . 'đ<br>
           <strong>Còn lại:</strong> ' . number_format($remainingAmountValue) . 'đ</p>
        ' . ($noteDisplay !== '' ? '<p><strong>Ghi chú:</strong><br>' . nl2br(htmlspecialchars($noteDisplay)) . '</p>' : '') . '
        ' . $htmlTables . '
        ' . $htmlMenu . '
        <p><a href="' . htmlspecialchars($qrUrl) . '" style="display:inline-block;background:#d97706;color:#fff;padding:12px 18px;border-radius:8px;text-decoration:none;font-weight:bold;">Xem chi tiết/QR</a></p>
        <p>Cảm ơn bạn đã chọn Nhà hàng Restoran.</p>
    </div>';

    try {
        $raw = admin_build_gmail_raw_message_basic($email, $subject, $plainText, $bodyHtml);
        $message = new Google_Service_Gmail_Message();
        $message->setRaw($raw);
        $sent = $service->users_messages->send('me', $message);
        if ($sent && $sent->getId()) {
            error_log("✅ Gửi email xác nhận đặt bàn (admin) thành công tới {$email}");
        } else {
            error_log("❌ Gmail API không trả về ID khi gửi email xác nhận (admin) tới {$email}");
        }
    } catch (Exception $e) {
        error_log('admin_send_booking_success_email error: ' . $e->getMessage());
    }
}

if (!function_exists('admin_ensure_customer_record')) {
    /**
     * Tạo mới khách hàng nếu chưa tồn tại theo email/SDT. Trả về idKH (cũ hoặc mới).
     */
    function admin_ensure_customer_record(connect_db $db, string $name, string $phone, string $email): ?int
    {
        $email = trim($email);
        $phone = trim($phone);
        if ($email === '' || $phone === '') {
            return null;
        }

        $existing = $db->xuatdulieu_prepared(
            "SELECT idKH FROM khachhang WHERE email = ? OR sodienthoai = ? LIMIT 1",
            [$email, $phone]
        );
        if (!empty($existing) && isset($existing[0]['idKH'])) {
            return (int)$existing[0]['idKH'];
        }

        try {
            $hashedPassword = password_hash('123456', PASSWORD_BCRYPT);
            $customerName = $name !== '' ? $name : 'Khách hàng';
            $db->tuychinh(
                "INSERT INTO khachhang (tenKH, sodienthoai, email, password) VALUES (?, ?, ?, ?)",
                [$customerName, $phone, $email, $hashedPassword]
            );
            $conn = $db->getConnection();
            if ($conn instanceof mysqli) {
                return (int)$conn->insert_id;
            }
        } catch (Exception $e) {
            error_log('admin_ensure_customer_record error: ' . $e->getMessage());
        }

        return null;
    }
}

function admin_payment_compute_finance(connect_db $db, int $madatban): ?array
{
    $bookingRows = $db->xuatdulieu_prepared(
        "SELECT madatban, TrangThai, TongTien FROM datban WHERE madatban = ? LIMIT 1",
        [$madatban]
    );

    if (empty($bookingRows)) {
        return null;
    }

    $booking = $bookingRows[0];
    $totalAmount = (float)($booking['TongTien'] ?? 0);
    $requiredDeposit = (int)ceil($totalAmount * 0.5);

    $paymentRows = $db->xuatdulieu_prepared(
        "SELECT COALESCE(SUM(SoTien),0) AS paid_amount
         FROM thanhtoan
         WHERE madatban = ? AND TrangThai = 'completed'",
        [$madatban]
    );
    $paidAmount = (int)($paymentRows[0]['paid_amount'] ?? 0);
    $amountToPay = max(0, $requiredDeposit - $paidAmount);

    return [
        'booking' => $booking,
        'total_amount' => (int)$totalAmount,
        'required_deposit' => $requiredDeposit,
        'paid_amount' => $paidAmount,
        'amount_to_pay' => $amountToPay,
    ];
}

function admin_payment_update_deposit_note(connect_db $db, int $madatban, int $depositAmount): void
{
    if ($madatban <= 0 || $depositAmount <= 0) {
        return;
    }

    $depositLine = 'Đã cọc 50% số tiền: ' . number_format($depositAmount) . 'đ (cập nhật ' . date('d/m/Y H:i') . ')';

    $metaRows = $db->xuatdulieu_prepared(
        "SELECT id, note FROM datban_admin_meta WHERE madatban = ? LIMIT 1",
        [$madatban]
    );

    if (!empty($metaRows)) {
        $existingNote = $metaRows[0]['note'] ?? '';
        $existingNote = is_string($existingNote) ? trim($existingNote) : '';

        $updatedNote = $existingNote;
        $pattern = '/^Đã cọc 50%.*$/mu';
        $updatedNote = preg_replace($pattern, $depositLine, $updatedNote, -1, $replacedCount);
        if ($replacedCount === 0) {
            $updatedNote = $updatedNote === '' ? $depositLine : $updatedNote . PHP_EOL . $depositLine;
        }

        $db->tuychinh(
            "UPDATE datban_admin_meta SET note = ? WHERE madatban = ?",
            [$updatedNote, $madatban]
        );
    } else {
        $db->tuychinh(
            "INSERT INTO datban_admin_meta (madatban, booking_channel, payment_method, note)
             VALUES (?, 'phone', 'transfer', ?)",
            [$madatban, $depositLine]
        );
    }
}

$action = $_GET['action'] ?? null;
$madatban = isset($_GET['madatban']) ? (int)$_GET['madatban'] : (isset($_POST['madatban']) ? (int)$_POST['madatban'] : 0);

if (in_array($action, ['check_status', 'finalize'], true) && !admin_auth_is_logged_in()) {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['status' => 'error', 'message' => 'Chưa đăng nhập']);
    exit;
}

if ($action === 'check_status') {
    header('Content-Type: application/json; charset=utf-8');
    if ($madatban <= 0) {
        echo json_encode(['status' => 'error', 'message' => 'Mã đơn không hợp lệ']);
        exit;
    }

    $finance = admin_payment_compute_finance($db, $madatban);
    if ($finance === null) {
        echo json_encode(['status' => 'error', 'message' => 'Không tìm thấy đơn đặt bàn']);
        exit;
    }

    echo json_encode([
        'status' => 'success',
        'booking_status' => $finance['booking']['TrangThai'],
        'required_deposit' => $finance['required_deposit'],
        'paid_amount' => $finance['paid_amount'],
        'amount_to_pay' => $finance['amount_to_pay'],
        'deposit_status' => $finance['amount_to_pay'] <= 0 ? 'paid' : 'pending'
    ]);
    exit;
}

if ($action === 'finalize') {
    header('Content-Type: application/json; charset=utf-8');
    if ($madatban <= 0) {
        echo json_encode(['status' => 'error', 'message' => 'Mã đơn không hợp lệ']);
        exit;
    }

    $finance = admin_payment_compute_finance($db, $madatban);
    if ($finance === null) {
        echo json_encode(['status' => 'error', 'message' => 'Không tìm thấy đơn đặt bàn']);
        exit;
    }

    if ($finance['amount_to_pay'] > 0) {
        echo json_encode(['status' => 'error', 'message' => 'Đơn vẫn chưa đủ mức đặt cọc.']);
        exit;
    }

    if (($finance['booking']['TrangThai'] ?? '') !== 'confirmed') {
        $db->tuychinh(
            "UPDATE datban SET TrangThai = 'confirmed', payment_expires = NULL WHERE madatban = ?",
            [$madatban]
        );
    }
    $depositAmount = (int)min(
        max($finance['required_deposit'], 0),
        max($finance['paid_amount'], 0)
    );
    admin_payment_update_deposit_note($db, $madatban, $depositAmount);
    if (isset($_SESSION['admin_momo_qr'][$madatban])) {
        unset($_SESSION['admin_momo_qr'][$madatban]);
    }
    if (isset($_SESSION['admin_momo_order_time'][$madatban])) {
        unset($_SESSION['admin_momo_order_time'][$madatban]);
    }

    $_SESSION['admin_flash'] = [
        'type' => 'success',
        'message' => 'Đã ghi nhận khoản đặt cọc cho đơn #' . $madatban . '.'
    ];

    echo json_encode([
        'status' => 'success',
        'redirect_url' => 'index.php?page=dsdatban'
    ]);
    exit;
}

$momoConfig = [
    'partnerCode' => 'MOMOBKUN20180529',
    'accessKey' => 'klm05TvNBzhg7h7j',
    'secretKey' => 'at67qH6mk8w5Y1nAyMoYKMWACiEi2bsa'
];

// MoMo callback / return handling
$resultCode = $_REQUEST['resultCode'] ?? null;
$orderId = $_REQUEST['orderId'] ?? null;

if ($resultCode !== null && $orderId !== null) {
    $amount = $_REQUEST['amount'] ?? 0;
    $amountInt = (int)$amount;
    $orderInfo = $_REQUEST['orderInfo'] ?? '';
    $transId = $_REQUEST['transId'] ?? '';
    $message = $_REQUEST['message'] ?? '';
    $signature = $_REQUEST['signature'] ?? '';
    $extraData = $_REQUEST['extraData'] ?? '';
    $orderType = $_REQUEST['orderType'] ?? '';
    $payType = $_REQUEST['payType'] ?? '';
    $partnerCode = $_REQUEST['partnerCode'] ?? '';
    $requestId = $_REQUEST['requestId'] ?? '';
    $responseTime = $_REQUEST['responseTime'] ?? '';

    $rawHash = "accessKey=" . $momoConfig['accessKey'] .
               "&amount=" . $amount .
               "&extraData=" . $extraData .
               "&message=" . $message .
               "&orderId=" . $orderId .
               "&orderInfo=" . $orderInfo .
               "&orderType=" . $orderType .
               "&partnerCode=" . $partnerCode .
               "&payType=" . $payType .
               "&requestId=" . $requestId .
               "&responseTime=" . $responseTime .
               "&resultCode=" . $resultCode .
               "&transId=" . $transId;

    $computedSignature = hash_hmac('sha256', $rawHash, $momoConfig['secretKey']);

    if (!hash_equals($computedSignature, (string)$signature)) {
        http_response_code(400);
        echo 'INVALID_SIGNATURE';
        exit;
    }

    $madatbanFromOrder = 0;
    $extraDataBooking = isset($_REQUEST['extraData']) ? (int)$_REQUEST['extraData'] : 0;
    if ($extraDataBooking > 0) {
        $madatbanFromOrder = $extraDataBooking;
    } else {
        $candidate = $orderId;
        if (strpos($candidate, '_') !== false) {
            $parts = explode('_', $candidate);
            $candidate = $parts[0];
        }
        if (preg_match('/(\d+)/', (string)$candidate, $matches)) {
            $madatbanFromOrder = (int)$matches[1];
        }
    }

    if ((int)$resultCode === 0) {
        $existingTxn = [];
        if ($transId !== '') {
            $existingTxn = $db->xuatdulieu_prepared(
                "SELECT MaGiaoDich FROM thanhtoan WHERE MaGiaoDich = ? LIMIT 1",
                [$transId]
            );
        }

        $db->beginTransaction();
        $depositAmount = 0;
        try {
            if (empty($existingTxn)) {
                $db->tuychinh(
                    "INSERT INTO thanhtoan (madatban, idDH, SoTien, PhuongThuc, TrangThai, NgayThanhToan, MaGiaoDich)
                     VALUES (?, NULL, ?, 'momo_admin', 'completed', NOW(), ?)",
                    [$madatbanFromOrder, (float)$amount, $transId]
                );
            }

            $finance = admin_payment_compute_finance($db, $madatbanFromOrder);
            if ($finance !== null && $finance['amount_to_pay'] <= 0) {
                $db->tuychinh(
                    "UPDATE datban SET TrangThai = 'confirmed', payment_expires = NULL WHERE madatban = ?",
                    [$madatbanFromOrder]
                );
            }
            if (isset($_SESSION['admin_momo_qr'][$madatbanFromOrder])) {
                unset($_SESSION['admin_momo_qr'][$madatbanFromOrder]);
            }
            if (isset($_SESSION['admin_momo_order_time'][$madatbanFromOrder])) {
                unset($_SESSION['admin_momo_order_time'][$madatbanFromOrder]);
            }

            $db->commit();
            $financeAfter = admin_payment_compute_finance($db, $madatbanFromOrder);
            if ($financeAfter !== null) {
                $depositAmount = (int)min(
                    max($financeAfter['required_deposit'], 0),
                    max($financeAfter['paid_amount'], 0)
                );
                if ($depositAmount <= 0 && isset($amount)) {
                    $depositAmount = (int)$amount;
                }
                admin_payment_update_deposit_note($db, $madatbanFromOrder, $depositAmount);
            }
            $datbanModel = new datban();
            $successSnapshot = $datbanModel->getAdminBookingSnapshot($madatbanFromOrder);
            $successTotalAmount = (int)($financeAfter['total_amount'] ?? ($successSnapshot['booking']['TongTien'] ?? 0));
            $successDepositAmount = $depositAmount > 0 ? $depositAmount : $amountInt;

            // Sau khi thanh toán thành công, đảm bảo có record khách hàng
            $bookingInfo = $successSnapshot['booking'] ?? [];
            $customerName = $bookingInfo['tenKH'] ?? '';
            $customerEmail = $bookingInfo['email'] ?? '';
            $customerPhone = $bookingInfo['sodienthoai'] ?? '';
            $customerId = admin_ensure_customer_record($db, $customerName, $customerPhone, $customerEmail);
            if ($customerId) {
                $db->tuychinh(
                    "UPDATE datban SET idKH = ? WHERE madatban = ?",
                    [$customerId, $madatbanFromOrder]
                );
            }

            // Gửi email xác nhận đặt bàn thành công cho khách
            admin_send_booking_success_email(
                $successSnapshot['booking'] ?? [],
                $successSnapshot['tables'] ?? [],
                $successSnapshot['menu_items'] ?? [],
                $successSnapshot['meta'] ?? [],
                (float)$successTotalAmount,
                (float)$successDepositAmount,
                (float)max(0, $successTotalAmount - $successDepositAmount)
            );
        } catch (Exception $e) {
            $db->rollback();
            error_log('MoMo admin callback error: ' . $e->getMessage());
            http_response_code(500);
            echo 'ERROR';
            exit;
        }

        $_SESSION['admin_flash'] = [
            'type' => 'success',
            'message' => 'Đặt cọc MoMo cho đơn #' . $madatbanFromOrder . ' đã được xác nhận.'
        ];

        if (strtoupper($_SERVER['REQUEST_METHOD']) === 'POST') {
            echo 'success';
            exit;
        }

        $adminListUrl = '../../index.php?page=dsdatban';
        $tablesInfo = $successSnapshot['tables'] ?? [];
        $menuItemsInfo = $successSnapshot['menu_items'] ?? [];
        $metaInfo = $successSnapshot['meta'] ?? [];
        $menuModeSummary = $metaInfo['menu_mode'] ?? 'none';
        $menuSnapshotData = [];
        if (!empty($metaInfo['menu_snapshot'])) {
            $decodedMenuSnap = json_decode($metaInfo['menu_snapshot'], true);
            if (is_array($decodedMenuSnap)) {
                $menuSnapshotData = $decodedMenuSnap;
            }
        }
        $tableLabels = [];
        $tableCapacitySum = 0;
        foreach ($tablesInfo as $tableRow) {
            $label = 'Bàn ' . ($tableRow['SoBan'] ?? ('#' . ($tableRow['idban'] ?? '')));
            if (!empty($tableRow['TenKV'])) {
                $label .= ' (' . $tableRow['TenKV'] . ')';
            }
            $tableLabels[] = $label;
            $tableCapacitySum += (int)($tableRow['soluongKH'] ?? 0);
        }
        $bookingInfo = $successSnapshot['booking'] ?? [];
        $bookingDatetimeDisplay = isset($bookingInfo['NgayDatBan']) ? date('d/m/Y H:i', strtotime($bookingInfo['NgayDatBan'])) : '—';
        $tableListDisplay = !empty($tableLabels) ? implode(', ', $tableLabels) : 'Chưa gán bàn';
        $guestCountDisplay = max((int)($bookingInfo['SoLuongKhach'] ?? 0), $tableCapacitySum);
        $totalAmountValue = $successTotalAmount;
        $totalAmountDisplay = number_format($totalAmountValue);
        $depositAmountValue = $successDepositAmount;
        $depositAmountDisplay = number_format($depositAmountValue);
        $remainingAmountValue = max(0, $totalAmountValue - $depositAmountValue);
        $remainingAmountDisplay = number_format($remainingAmountValue);
        $noteDisplay = trim($metaInfo['note'] ?? '');
        ?>
        <!DOCTYPE html>
        <html lang="vi">
        <head>
            <meta charset="UTF-8">
            <meta name="viewport" content="width=device-width, initial-scale=1.0">
            <title>Thanh toán thành công</title>
            <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css">
            <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
        </head>
        <body class="bg-light">
            <div class="container py-5">
                <div class="row justify-content-center">
                    <div class="col-lg-8">
                        <div class="text-center mb-4">
                            <div class="text-success display-4 mb-3">
                                <i class="fas fa-check-circle"></i>
                            </div>
                            <h2 class="fw-bold mb-2">Thanh toán thành công</h2>
                            <p class="text-muted mb-0">
                                Cảm ơn bạn đã hoàn tất đặt cọc cho đơn <strong>#<?php echo htmlspecialchars($madatbanFromOrder); ?></strong>.
                                Nhân viên nhà hàng sẽ liên hệ để xác nhận thông tin đặt bàn ngay sau đây.
                            </p>
                        </div>

                        <div class="card shadow-sm border-0 mb-4">
                            <div class="card-body">
                                <h5 class="fw-semibold mb-3"><i class="fas fa-info-circle me-2 text-success"></i>Tóm tắt đặt bàn</h5>
                                <ul class="list-group list-group-flush">
                                    <li class="list-group-item d-flex justify-content-between">
                                        <span>Thời gian</span>
                                        <strong><?php echo htmlspecialchars($bookingDatetimeDisplay); ?></strong>
                                    </li>
                                    <li class="list-group-item d-flex justify-content-between">
                                        <span>Bàn</span>
                                        <strong class="text-end"><?php echo htmlspecialchars($tableListDisplay); ?></strong>
                                    </li>
                                    <li class="list-group-item d-flex justify-content-between">
                                        <span>Số lượng khách</span>
                                        <strong><?php echo (int)$guestCountDisplay; ?> người</strong>
                                    </li>
                                    <li class="list-group-item d-flex justify-content-between">
                                        <span>Tổng tạm tính</span>
                                        <strong class="text-primary"><?php echo $totalAmountDisplay; ?>đ</strong>
                                    </li>
                                    <li class="list-group-item d-flex justify-content-between">
                                        <span>Đã cọc</span>
                                        <strong class="text-success"><?php echo $depositAmountDisplay; ?>đ</strong>
                                    </li>
                                    <li class="list-group-item d-flex justify-content-between">
                                        <span>Số tiền còn lại</span>
                                        <strong class="text-warning"><?php echo $remainingAmountDisplay; ?>đ</strong>
                                    </li>
                                </ul>
                                <?php if ($noteDisplay !== ''): ?>
                                    <div class="alert alert-light border mt-3 mb-0">
                                        <strong>Ghi chú:</strong><br><?php echo nl2br(htmlspecialchars($noteDisplay)); ?>
                                    </div>
                                <?php endif; ?>
                            </div>
                        </div>

                        <?php if (!empty($tablesInfo)): ?>
                            <div class="card shadow-sm border-0 mb-4">
                                <div class="card-body">
                                    <h5 class="fw-semibold mb-3"><i class="fas fa-chair me-2 text-warning"></i>Danh sách bàn</h5>
                                    <div class="table-responsive">
                                        <table class="table table-sm align-middle mb-0">
                                            <thead>
                                                <tr>
                                                    <th>Bàn</th>
                                                    <th>Khu vực</th>
                                                    <th class="text-center">Sức chứa</th>
                                                    <th class="text-end">Phụ thu</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                <?php foreach ($tablesInfo as $tableRow): ?>
                                                    <?php $surcharge = isset($tableRow['phuthu']) ? (float)$tableRow['phuthu'] : (float)($tableRow['default_phuthu'] ?? 0); ?>
                                                    <tr>
                                                        <td><?php echo htmlspecialchars($tableRow['SoBan'] ?? ('#' . ($tableRow['idban'] ?? ''))); ?></td>
                                                        <td><?php echo htmlspecialchars($tableRow['TenKV'] ?? ''); ?></td>
                                                        <td class="text-center"><?php echo (int)($tableRow['soluongKH'] ?? 0); ?></td>
                                                        <td class="text-end"><?php echo number_format($surcharge); ?>đ</td>
                                                    </tr>
                                                <?php endforeach; ?>
                                            </tbody>
                                        </table>
                                    </div>
                                </div>
                            </div>
                        <?php endif; ?>

                        <div class="card shadow-sm border-0 mb-4">
                            <div class="card-body">
                                <h5 class="fw-semibold mb-3"><i class="fas fa-utensils me-2 text-danger"></i>Món ăn / Thực đơn</h5>
                                <?php if ($menuModeSummary === 'set' && !empty($menuSnapshotData['set'])): ?>
                                    <?php
                                        $setData = $menuSnapshotData['set'];
                                        $setItems = is_array($setData['monan'] ?? null) ? $setData['monan'] : [];
                                        $setPrice = isset($setData['tongtien']) ? (float)$setData['tongtien'] : 0;
                                    ?>
                                    <div class="mb-3">
                                        <h6 class="mb-1"><?php echo htmlspecialchars($setData['tenthucdon'] ?? 'Thực đơn'); ?></h6>
                                        <?php if ($setPrice > 0): ?>
                                            <div class="text-success fw-semibold mb-2"><?php echo number_format($setPrice); ?>đ</div>
                                        <?php endif; ?>
                                        <?php if (!empty($setItems)): ?>
                                            <ul class="mb-0 ps-3">
                                                <?php foreach ($setItems as $item): ?>
                                                    <li><?php echo htmlspecialchars($item['tenmonan'] ?? 'Món'); ?> <span class="text-muted">x<?php echo (int)($item['soluong'] ?? 0); ?></span></li>
                                                <?php endforeach; ?>
                                            </ul>
                                        <?php else: ?>
                                            <div class="text-muted">Chi tiết món trong thực đơn chưa được cập nhật.</div>
                                        <?php endif; ?>
                                    </div>
                                <?php elseif (!empty($menuItemsInfo)): ?>
                                    <div class="table-responsive">
                                        <table class="table table-sm align-middle mb-0">
                                            <thead>
                                                <tr>
                                                    <th>Món ăn</th>
                                                    <th class="text-center">Số lượng</th>
                                                    <th class="text-end">Đơn giá</th>
                                                    <th class="text-end">Thành tiền</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                <?php foreach ($menuItemsInfo as $item): ?>
                                                    <tr>
                                                        <td><?php echo htmlspecialchars($item['tenmonan'] ?? 'Món'); ?></td>
                                                        <td class="text-center"><?php echo (int)($item['SoLuong'] ?? 0); ?></td>
                                                        <td class="text-end"><?php echo number_format((float)($item['DonGia'] ?? 0)); ?>đ</td>
                                                        <td class="text-end"><?php echo number_format((float)($item['ThanhTien'] ?? 0)); ?>đ</td>
                                                    </tr>
                                                <?php endforeach; ?>
                                            </tbody>
                                        </table>
                                    </div>
                                <?php else: ?>
                                    <div class="alert alert-light border mb-0">
                                        Khách chưa chọn món ăn cụ thể. Tổng tiền tạm tính hiện chỉ bao gồm phụ thu khu vực (nếu có).
                                    </div>
                                <?php endif; ?>
                            </div>
                        </div>

                        <div class="alert alert-info text-start">
                            <h6 class="fw-semibold mb-2"><i class="fas fa-info-circle me-2"></i>Tiếp theo bạn nên</h6>
                            <ul class="mb-0 ps-3">
                                <li>Giữ lại biên lai hoặc màn hình xác nhận này.</li>
                                <li>Thông báo cho nhân viên đang hỗ trợ bạn.</li>
                                <li>Đến nhà hàng đúng giờ ghi trên đơn để được phục vụ tốt nhất.</li>
                            </ul>
                        </div>

                        <div class="d-flex flex-column flex-md-row gap-2 mt-3">
                            <a class="btn btn-outline-secondary flex-fill" href="<?php echo htmlspecialchars($adminListUrl); ?>">
                                <i class="fas fa-list me-2"></i>Quay lại danh sách đặt bàn
                            </a>
                            <button class="btn btn-success flex-fill" onclick="window.close();">
                                <i class="fas fa-window-close me-2"></i>Đóng cửa sổ
                            </button>
                        </div>
                    </div>
                </div>
            </div>
        </body>
        </html>
        <?php
        exit;
    }

    $_SESSION['admin_flash'] = [
        'type' => 'warning',
        'message' => 'Thanh toán MoMo không thành công: ' . $message
    ];
    header('Location: ../../index.php?page=admin_payment&madatban=' . $madatbanFromOrder);
    exit;
}

http_response_code(400);
echo 'INVALID_REQUEST';
