<?php
// gmail_test.php
// Test gửi mail bằng Gmail API (không dùng port 587)

error_reporting(E_ALL);
ini_set('display_errors', 1);

echo "<pre>=== gmail_test.php START ===\n";

// 1. Autoload Google API Client
$autoload1 = __DIR__ . '/vendor/autoload.php';              // nếu composer cài trong /CNM/gmail
$autoload2 = __DIR__ . '/../vendor/autoload.php';           // nếu composer cài trong /CNM

if (file_exists($autoload1)) {
    require $autoload1;
    echo "Đã load autoload từ gmail/vendor/autoload.php\n";
} elseif (file_exists($autoload2)) {
    require $autoload2;
    echo "Đã load autoload từ CNM/vendor/autoload.php\n";
} else {
    echo "❌ Không tìm thấy vendor/autoload.php. Hãy chạy:\n";
    echo "   cd /var/www/html/CNM/gmail\n";
    echo "   composer require google/apiclient:^2.0\n";
    exit;
}

session_start();

echo "=== Sau autoload ===\n";

$client = new Google_Client();
$client->setApplicationName('CNM Restaurant Gmail');
$client->setAuthConfig(__DIR__ . '/client_secret.json');   // file ông đã upload
$client->setRedirectUri('https://restorant.site/CNM/gmail/gmail_test.php');
$client->setAccessType('offline');                         // để lấy refresh_token
$client->setPrompt('consent');                             // luôn hiện màn hình cho phép lần đầu
$client->setScopes([
    Google_Service_Gmail::GMAIL_SEND,
]);

// Cho phép logout thủ công để test lại flow OAuth
if (isset($_GET['logout'])) {
    unset($_SESSION['gmail_token']);
    @unlink(__DIR__ . '/token_gmail.json');
    echo "Đã xoá token, bấm F5 để auth lại.\n";
    exit;
}

// 2. Nếu Google trả về ?code=... thì xử lý lấy token
if (isset($_GET['code'])) {
    echo "=== Nhận được code từ Google, tiến hành fetchAccessTokenWithAuthCode ===\n";
    $code = $_GET['code'];

    $token = $client->fetchAccessTokenWithAuthCode($code);

    if (isset($token['error'])) {
        echo "❌ Lỗi khi fetchAccessTokenWithAuthCode:\n";
        var_dump($token);
        exit;
    }

    // Lưu token vào session + file
    $_SESSION['gmail_token'] = $token;
    file_put_contents(__DIR__ . '/token_gmail.json', json_encode($token));

    echo "✅ Lưu token thành công. Reload lại trang không có ?code...\n";
    // Redirect để URL sạch (không còn ?code)
    $redirectUrl = 'https://restorant.site/CNM/gmail/gmail_test.php';
    header("Location: $redirectUrl");
    exit;
}

// 3. Load token chỉ từ file (tránh ưu tiên session)
$tokenPath = __DIR__ . '/token_gmail.json';
$token = null;

if (file_exists($tokenPath)) {
    echo "Đang load token từ file token_gmail.json.\n";
    $token = json_decode(file_get_contents($tokenPath), true);
}

// Nếu chưa có token trong file -> redirect sang Google
if (!$token) {
    echo "Chưa có token, chuyển hướng qua Google để cấp quyền...\n";
    $authUrl = $client->createAuthUrl();
    echo "Nếu trình duyệt không tự redirect, click link sau:\n$authUrl\n";
    header("Location: " . $authUrl);
    exit;
}

// Đặt token và refresh nếu hết hạn
$client->setAccessToken($token);

if ($client->isAccessTokenExpired()) {
    echo "Token đã hết hạn, thử refresh...\n";
    $refreshToken = $client->getRefreshToken();
    if ($refreshToken) {
        $newToken = $client->fetchAccessTokenWithRefreshToken($refreshToken);

        // Giữ lại refresh_token nếu Google không trả về
        if (empty($newToken['refresh_token'])) {
            $newToken['refresh_token'] = $refreshToken;
        }

        file_put_contents($tokenPath, json_encode($newToken));
        $_SESSION['gmail_token'] = $newToken; // optional
        $client->setAccessToken($newToken);
        echo "✅ Refresh token OK, đã ghi lại file.\n";
    } else {
        echo "❌ Không có refresh_token, phải auth lại.\n";
        unset($_SESSION['gmail_token']);
        @unlink($tokenPath);
        $authUrl = $client->createAuthUrl();
        header("Location: " . $authUrl);
        exit;
    }
}

// 5. Có token rồi -> gửi mail test
echo "✅ Đã có token, chuẩn bị gửi mail test...\n";

$service   = new Google_Service_Gmail($client);

$to        = 'tn6888295@gmail.com';
$subject   = 'Test Gmail API từ CNM';  // có UTF-8
$bodyText  = "Xin chào Đức,\n\nĐây là email test gửi bằng Gmail API từ hệ thống CNM (restorant.site).\n\nHave a nice day!";
$bodyHtml  = "<p>Xin chào <b>Đức</b>,</p>
              <p>Đây là email <b>test</b> gửi bằng Gmail API từ hệ thống <b>CNM (restorant.site)</b>.</p>
              <p>Chúc bạn một ngày tốt lành 😎✨</p>";

// ===== FIX LỖI FONT UTF-8 CHO SUBJECT =====
$subjectEncoded = '=?UTF-8?B?' . base64_encode($subject) . '?=';

// Tạo MIME email
$boundary = uniqid("CNM", true);

$rawMessageString =
    "From: CNM Restaurant <me>\r\n" .
    "To: {$to}\r\n" .
    "Subject: {$subjectEncoded}\r\n" .
    "MIME-Version: 1.0\r\n" .
    "Content-Type: multipart/alternative; boundary=\"{$boundary}\"\r\n\r\n" .

    "--{$boundary}\r\n" .
    "Content-Type: text/plain; charset=UTF-8\r\n\r\n" .
    $bodyText . "\r\n\r\n" .

    "--{$boundary}\r\n" .
    "Content-Type: text/html; charset=UTF-8\r\n\r\n" .
    $bodyHtml . "\r\n\r\n" .

    "--{$boundary}--";

// Encode MIME -> base64url
$rawMessage = base64_encode($rawMessageString);
$rawMessage = strtr($rawMessage, ['+' => '-', '/' => '_', '=' => '']);

$message = new Google_Service_Gmail_Message();
$message->setRaw($rawMessage);

try {
    $sent = $service->users_messages->send('me', $message);
    echo "✅ Gửi mail thành công! ID: " . $sent->getId() . "\n";
} catch (Exception $e) {
    echo "❌ Lỗi khi gửi mail:\n" . $e->getMessage() . "\n";
}

echo "\n=== gmail_test.php END ===\n";

?>
