<?php
/**
 * Configurable attendance windows (24h HH:MM).
 * Hỗ trợ nhiều khung giờ cho checkin/checkout.
 */
return [
    'checkin' => [
        // Ca sáng: 08:00 - 09:30 (đệm 90 phút checkin)
        ['start' => '08:00', 'end' => '08:15'],
        // Ca chiều: 13:00 - 14:30
        ['start' => '14:00', 'end' => '14:15'],
        // Ca tối: 17:00 - 18:30
        ['start' => '18:00', 'end' => '18:15'],
    ],
    'checkout' => [
        // Checkout ca sáng: 11:30 - 13:00
        ['start' => '11:30', 'end' => '12:00'],
        // Checkout ca chiều: 17:00 - 18:30
        ['start' => '17:00', 'end' => '17:30'],
        // Checkout ca tối: 21:00 - 22:30
        ['start' => '21:00', 'end' => '22:30'],
    ],
];
