<?php
/**
 * Danh sách CIDR/IP được phép truy cập trang chấm công (webcam).
 * Ví dụ:
 * '192.168.100.0/24' (dải Wi-Fi nội bộ)
 * '183.81.127.43/32' (IP public modem)
 */
return [
    'allowed_cidrs' => [
        '192.168.100.0/24',
    ],
];
