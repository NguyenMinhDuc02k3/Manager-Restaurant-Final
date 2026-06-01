<?php
// Thiết lập mã hóa UTF-8
header('Content-Type: text/html; charset=utf-8');

// Bật hiển thị lỗi cho mục đích gỡ lỗi
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

require_once __DIR__ . '/../../class/clsconnect.php';
require_once __DIR__ . '/../../class/clsDonHang.php';

// Ghi log bắt đầu quá trình
error_log("Starting send_invoice_email.php script");

// Kiểm tra dữ liệu gửi lên
if (!isset($_POST['idHD']) || !isset($_POST['email'])) {
    error_log("Missing required parameters: idHD or email");
    die("Thiếu thông tin cần thiết! idHD: " . (isset($_POST['idHD']) ? $_POST['idHD'] : 'không có') . 
        ", email: " . (isset($_POST['email']) ? $_POST['email'] : 'không có'));
}

$idHD = $_POST['idHD'];
$customerEmail = $_POST['email'];

error_log("Processing invoice email for idHD: $idHD, email: $customerEmail");

/**
 * Tìm và nạp autoload (Composer) để dùng Gmail API.
 */
function loadComposerAutoload(): bool {
    static $loaded = false;
    if ($loaded) {
        return true;
    }

    $cnmRoot = realpath(__DIR__ . '/../../../../'); // /CNM
    $candidates = [
        $cnmRoot . '/vendor/autoload.php',
        __DIR__ . '/../../../vendor/autoload.php',
        __DIR__ . '/../../vendor/autoload.php',
        __DIR__ . '/../vendor/autoload.php',
    ];

    foreach ($candidates as $autoload) {
        if ($autoload && file_exists($autoload)) {
            require_once $autoload;
            error_log("[gmail] Loaded autoload from: {$autoload}");
            $loaded = true;
            break;
        }
    }

    if (!$loaded) {
        error_log('[gmail] Không tìm thấy vendor/autoload.php. Hãy chạy composer install tại thư mục CNM.');
    }

    return $loaded;
}

/**
 * Khởi tạo Gmail Client sử dụng refresh token đã cấp sẵn.
 */
function initGmailClient(): ?Google_Client {
    $cnmRoot = realpath(__DIR__ . '/../../../../'); // /CNM

    $clientSecretCandidates = [
        $cnmRoot . '/gmail/client_secret.json',
        __DIR__ . '/../../../gmail/client_secret.json',
        __DIR__ . '/../../gmail/client_secret.json',
        __DIR__ . '/../gmail/client_secret.json',
        __DIR__ . '/gmail/client_secret.json',
    ];

    $tokenCandidates = [
        $cnmRoot . '/gmail/token_gmail.json',
        __DIR__ . '/../../../gmail/token_gmail.json',
        __DIR__ . '/../../gmail/token_gmail.json',
        __DIR__ . '/../gmail/token_gmail.json',
        __DIR__ . '/gmail/token_gmail.json',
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
        error_log('[gmail] Chưa có token_gmail.json. Hãy chạy script lấy token trước.');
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
 * Tạo MIME email (text + HTML) và encode base64url cho Gmail API.
 */
function buildGmailRawMessage(string $to, string $subject, string $bodyText, string $bodyHtml): string {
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

// Nạp autoload Gmail API (nếu không có, dừng lại)
if (!loadComposerAutoload()) {
    die("Không tìm thấy autoload Gmail API. Vui lòng cài đặt composer.");
}

// Kết nối CSDL qua clsconnect (dùng chung cấu hình chuẩn)
$db = isset($GLOBALS['admin_db']) && $GLOBALS['admin_db'] instanceof connect_db
    ? $GLOBALS['admin_db']
    : new connect_db();
$conn = $db->getConnection();
mysqli_set_charset($conn, "utf8mb4");
$orderService = new clsDonHang();

// Lấy thông tin hóa đơn
$invoiceInfo = null;
if ($conn) {
    $sql = "SELECT hd.idHD, hd.idDH, kh.tenKH, kh.sodienthoai, ban.SoBan, hd.ngay, hd.TongTien, hd.hinhthucthanhtoan,
                   dh.MaDonHang, kh.email, dh.madatban
            FROM hoadon hd 
              JOIN khachhang kh ON hd.idKH = kh.idKH 
              JOIN donhang dh ON hd.idDH = dh.idDH 
              JOIN ban ON dh.idban = ban.idban 
            WHERE hd.idHD = ?";
    if ($stmt = $conn->prepare($sql)) {
        $stmt->bind_param('i', $idHD);
        $stmt->execute();
        $result = $stmt->get_result();
        if ($result && $result->num_rows > 0) {
            $invoiceInfo = $result->fetch_assoc();
        }
        $stmt->close();
    }
}

if (!$invoiceInfo) {
    error_log("No invoice data found for idHD: $idHD");
    die("Không tìm thấy thông tin hóa đơn!");
}
error_log("Invoice info retrieved successfully");

$invoiceItems = [];
$orderId = (int)($invoiceInfo['idDH'] ?? 0);
if ($orderId > 0) {
    try {
        $invoiceItems = $orderService->getInvoiceDisplayItems($orderId);
    } catch (Throwable $th) {
        error_log("Failed to load invoice items: " . $th->getMessage());
        $invoiceItems = [];
    }
}
error_log("Invoice details retrieved: " . count($invoiceItems) . " items");

// Tổng phụ phí, tổng hóa đơn và đặt cọc (giống chitiethoadon)
$surcharge = 0;
$grandTotal = (float)($invoiceInfo['TongTien'] ?? 0);
if ($orderId > 0) {
    try {
        $totals = $orderService->computeOrderTotals($orderId);
        $surcharge = isset($totals['surcharge']) ? (float)$totals['surcharge'] : 0;
        $grandTotal = isset($totals['total']) ? (float)$totals['total'] : $grandTotal + $surcharge;
    } catch (Throwable $th) {
        // giữ nguyên giá trị cũ nếu có lỗi
    }
}
$bookingReferenceId = isset($invoiceInfo['madatban']) ? (int)$invoiceInfo['madatban'] : 0;
$bookingDeposit = $orderService->getBookingDepositSummary($bookingReferenceId ?: null, $grandTotal);
$depositPaid = isset($bookingDeposit['paid']) ? (float)$bookingDeposit['paid'] : 0.0;
$amountDueAfterDeposit = max(0.0, $grandTotal - $depositPaid);

// Tạo nội dung email HTML
$date = new DateTime($invoiceInfo['ngay']);
$ngay = $date->format('d');
$thang = $date->format('m');
$nam = $date->format('Y');

$emailContent = '
<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="UTF-8">
    <title>Hóa đơn từ nhà hàng Restoran</title>
    <style>
        body { font-family: Arial, sans-serif; line-height: 1.6; }
        .invoice { 
            max-width: 800px; 
            margin: 0 auto; 
            padding: 20px; 
            border: 1px solid #ddd; 
            box-shadow: 0 0 10px rgba(0, 0, 0, 0.1);
        }
        .header { text-align: center; margin-bottom: 20px; }
        .invoice-details { margin-bottom: 20px; }
        table { 
            width: 100%; 
            border-collapse: collapse; 
            margin-bottom: 20px;
        }
        th, td { 
            border: 1px solid #ddd; 
            padding: 8px; 
            text-align: left;
        }
        th { background-color: #f2f2f2; }
        .total { text-align: right; font-weight: bold; }
        .footer { text-align: center; font-style: italic; margin-top: 20px; }
    </style>
</head>
<body>
    <div class="invoice">
        <div class="header">
            <h1>HÓA ĐƠN BÁN HÀNG</h1>
            <p>Ngày <strong>' . $ngay . '</strong> tháng <strong>' . $thang . '</strong> năm <strong>' . $nam . '</strong></p>
            <p><strong>Ký hiệu:</strong> 2C21TBB - <strong>Số:</strong> 98723</p>
        </div>

        <div class="invoice-details">
            <p><strong>Người bán:</strong> Nhà hàng Restoran</p>
            <p><strong>Địa chỉ:</strong> 12 Nguyễn Văn Bảo, phường 4, quận Gò Vấp, TP.HCM</p>
            <p><strong>Điện thoại:</strong> 0123456789</p>
            <hr>
            <p><strong>Bàn:</strong> ' . $invoiceInfo['SoBan'] . '</p>
            <p><strong>Khách hàng:</strong> ' . $invoiceInfo['tenKH'] . '</p>
            <p><strong>Số điện thoại:</strong> ' . $invoiceInfo['sodienthoai'] . '</p>
            <p><strong>Hình thức thanh toán:</strong> ' . $invoiceInfo['hinhthucthanhtoan'] . '</p>
        </div>

        <table>
            <thead>
                <tr>
                    <th>STT</th>
                    <th>Tên hàng hóa</th>
                    <th>Đơn vị tính</th>
                    <th>Số lượng</th>
                    <th>Đơn giá</th>
                    <th>Thành tiền</th>
                </tr>
            </thead>
            <tbody>';

$stt = 1;
if (!empty($invoiceItems)) {
    foreach ($invoiceItems as $item) {
        $emailContent .= '
                <tr>
                    <td>' . $stt++ . '</td>
                    <td>' . htmlspecialchars($item['name']) . '</td>
                    <td>' . htmlspecialchars($item['unit'] ?? '') . '</td>
                    <td>' . (int)$item['quantity'] . '</td>
                    <td>' . number_format($item['unit_price'], 0, ',', '.') . '</td>
                    <td>' . number_format($item['total'], 0, ',', '.') . '</td>
                </tr>';
    }
} else {
    $emailContent .= '
                <tr>
                    <td colspan="6" style="text-align:center;">Không có dữ liệu món ăn.</td>
                </tr>';
}

$emailContent .= '
                <tr>
                    <td colspan="5" class="total">Phụ phí bàn:</td>
                    <td>' . number_format($surcharge, 0, ',', '.') . '</td>
                </tr>
                <tr>
                    <td colspan="5" class="total">Tổng hóa đơn:</td>
                    <td>' . number_format($grandTotal, 0, ',', '.') . '</td>
                </tr>
                <tr>
                    <td colspan="5" class="total">Đặt cọc đã thu:</td>
                    <td>-' . number_format($depositPaid, 0, ',', '.') . '</td>
                </tr>
                <tr>
                    <td colspan="5" class="total">Tổng tiền cần thanh toán:</td>
                    <td>' . number_format($amountDueAfterDeposit, 0, ',', '.') . '</td>
                </tr>
            </tbody>
        </table>

        <div class="signatures">
            <table style="border: none;">
                <tr>
                    <td style="text-align: center; border: none;">
                        <p><strong>Người mua hàng</strong></p>
                        <p>(Chữ ký số nếu có)</p>
                    </td>
                    <td style="text-align: center; border: none;">
                        <p><strong>Người bán hàng</strong></p>
                        <p>(Chữ ký điện tử, chữ ký số)</p>
                    </td>
                </tr>
            </table>
        </div>

        <div class="footer">
            <p>(Cần kiểm tra, đối chiếu khi lập, nhận hóa đơn)</p>
            <p><strong>Xin cảm ơn và hẹn gặp lại quý khách!</strong></p>
        </div>
    </div>
</body>
</html>';

error_log("Email content created successfully");

$plainText = "Chào {$invoiceInfo['tenKH']},\n\n"
    . "Hóa đơn #{$invoiceInfo['MaDonHang']} từ nhà hàng Restoran.\n"
    . "Tổng tiền: " . number_format($invoiceInfo['TongTien'], 0, ',', '.') . " VND\n\n"
    . "Cảm ơn bạn đã sử dụng dịch vụ của chúng tôi.";

try {
    $gmailClient = initGmailClient();
    if (!$gmailClient) {
        throw new Exception('Không khởi tạo được Gmail Client.');
    }

    $gmailService = new Google_Service_Gmail($gmailClient);
    $subject = 'Hóa đơn từ nhà hàng Restoran - ' . $invoiceInfo['MaDonHang'];
    $rawMessage = buildGmailRawMessage($customerEmail, $subject, $plainText, $emailContent);

    $message = new Google_Service_Gmail_Message();
    $message->setRaw($rawMessage);

    $sent = $gmailService->users_messages->send('me', $message);
    if (!$sent || !$sent->getId()) {
        throw new Exception('Gmail API không trả về ID message.');
    }

    error_log("Invoice email sent successfully via Gmail API to " . $customerEmail);

    $redirectUrl = '../../index.php?page=chitietHD&idHD=' . $idHD . '&status=success';
    $safeEmail = htmlspecialchars($customerEmail, ENT_QUOTES, 'UTF-8');
    ?>
    <!DOCTYPE html>
    <html lang="vi">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <title>Gửi hóa đơn thành công</title>
        <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@4.6.2/dist/css/bootstrap.min.css">
        <style>
            body { background: #f7f8fa; }
        </style>
    </head>
    <body>
        <div class="container py-5">
            <div class="text-center mb-4">
                <h3>Gửi hóa đơn qua email</h3>
            </div>
        </div>

        <!-- Modal -->
        <div class="modal fade show" id="successModal" tabindex="-1" role="dialog" aria-labelledby="successTitle" aria-modal="true" style="display: block; background: rgba(0,0,0,0.5);">
          <div class="modal-dialog modal-dialog-centered" role="document">
            <div class="modal-content">
              <div class="modal-header bg-success text-white">
                <h5 class="modal-title" id="successTitle">Gửi hóa đơn thành công</h5>
              </div>
              <div class="modal-body">
                <p class="mb-1">Hóa đơn đã được gửi đến: <strong><?php echo $safeEmail; ?></strong></p>
                <p class="text-muted mb-0">Bạn sẽ được chuyển về trang chi tiết sau <span id="seconds">5</span> giây.</p>
              </div>
              <div class="modal-footer">
                <a href="<?php echo $redirectUrl; ?>" class="btn btn-primary">Quay lại ngay</a>
              </div>
            </div>
          </div>
        </div>

        <script src="https://cdn.jsdelivr.net/npm/jquery@3.6.0/dist/jquery.slim.min.js"></script>
        <script src="https://cdn.jsdelivr.net/npm/bootstrap@4.6.2/dist/js/bootstrap.bundle.min.js"></script>
        <script>
            (function() {
                var seconds = 5;
                var el = document.getElementById('seconds');
                var timer = setInterval(function() {
                    seconds -= 1;
                    if (el) { el.textContent = seconds; }
                    if (seconds <= 0) {
                        clearInterval(timer);
                        window.location.href = "<?php echo $redirectUrl; ?>";
                    }
                }, 1000);
            })();
        </script>
    </body>
    </html>
    <?php
    exit();
} catch (Exception $e) {
    error_log("Invoice email sending failed (Gmail API): " . $e->getMessage());
    header('Location: ../../index.php?page=chitietHD&idHD=' . $idHD . '&status=error&msg=' . urlencode($e->getMessage()));
    exit();
}
