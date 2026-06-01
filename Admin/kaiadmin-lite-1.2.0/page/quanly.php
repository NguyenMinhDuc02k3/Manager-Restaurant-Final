<?php
// quanly.php — Dashboard doanh thu + đặt bàn (KPI so sánh kỳ trước, combo chart, giờ vàng, weekday, booking charts)
require_once 'class/clsconnect.php';
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

$db   = new connect_db();
$conn = $db->getConnection();
mysqli_set_charset($conn, 'utf8mb4');

date_default_timezone_set('Asia/Ho_Chi_Minh');

function e($s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

function parseIntInRange($val, int $min, int $max): ?int {
    if ($val === null || $val === '') return null;
    if (!is_numeric($val)) return null;
    $v = (int)$val;
    return ($v >= $min && $v <= $max) ? $v : null;
}

function parseDateYmd(?string $ymd): ?DateTime {
    if (!$ymd) return null;
    $dt = DateTime::createFromFormat('Y-m-d', $ymd);
    if (!$dt || $dt->format('Y-m-d') !== $ymd) return null;
    return $dt;
}

function stmtFetchAll(mysqli $conn, string $sql, string $types = '', array $params = []): array {
    $stmt = $conn->prepare($sql);
    if ($types !== '') {
        $bind = [$types];
        foreach ($params as $k => $v) $bind[] = &$params[$k];
        call_user_func_array([$stmt, 'bind_param'], $bind);
    }
    $stmt->execute();
    $res = $stmt->get_result();
    $rows = $res ? $res->fetch_all(MYSQLI_ASSOC) : [];
    $stmt->close();
    return $rows;
}

function stmtFetchOne(mysqli $conn, string $sql, string $types = '', array $params = []): array {
    $rows = stmtFetchAll($conn, $sql, $types, $params);
    return $rows[0] ?? [];
}

function buildDateFilter(string $column, ?DateTime $fromDt, ?DateTime $toDt, ?int $day, ?int $month, ?int $year): array {
    // return: [whereSql, types, params, filterNoteHtml]
    $where = [];
    $types = '';
    $params = [];
    $note = [];

    if ($fromDt || $toDt) {
        if ($fromDt && !$toDt) $toDt = clone $fromDt;
        if (!$fromDt && $toDt) $fromDt = clone $toDt;

        $start = (clone $fromDt)->setTime(0,0,0)->format('Y-m-d H:i:s');
        $endExclusive = (clone $toDt)->setTime(0,0,0)->modify('+1 day')->format('Y-m-d H:i:s');

        $where[] = "$column >= ? AND $column < ?";
        $types  .= "ss";
        $params[] = $start;
        $params[] = $endExclusive;

        $note[] = "Từ <b>".e($fromDt->format('d/m/Y'))."</b> đến <b>".e($toDt->format('d/m/Y'))."</b>";
        return [implode(' AND ', $where), $types, $params, implode(' • ', $note)];
    }

    // fallback filter day/month/year
    if ($year) {
        $where[] = "YEAR($column) = ?";
        $types .= "i";
        $params[] = $year;
        $note[] = "Năm <b>".e($year)."</b>";
    }
    if ($month) {
        $where[] = "MONTH($column) = ?";
        $types .= "i";
        $params[] = $month;
        $note[] = "Tháng <b>".e($month)."</b>";
    }
    if ($day) {
        $where[] = "DAY($column) = ?";
        $types .= "i";
        $params[] = $day;
        $note[] = "Ngày <b>".e($day)."</b>";
    }

    return [implode(' AND ', $where), $types, $params, implode(' • ', $note)];
}

function tableExists(mysqli $conn, string $table): bool {
    $row = stmtFetchOne($conn, "
        SELECT COUNT(*) AS c
        FROM information_schema.tables
        WHERE table_schema = DATABASE() AND table_name = ?
    ", "s", [$table]);
    return (int)($row['c'] ?? 0) > 0;
}

function columnExists(mysqli $conn, string $table, string $col): bool {
    $row = stmtFetchOne($conn, "
        SELECT COUNT(*) AS c
        FROM information_schema.columns
        WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?
    ", "ss", [$table, $col]);
    return (int)($row['c'] ?? 0) > 0;
}

// ===== So sánh kỳ trước (delta KPI) =====
function concreteRange(?DateTime $fromDt, ?DateTime $toDt, ?int $day, ?int $month, ?int $year): ?array {
    if ($fromDt || $toDt) {
        if ($fromDt && !$toDt) $toDt = clone $fromDt;
        if (!$fromDt && $toDt) $fromDt = clone $toDt;
        return [$fromDt, $toDt];
    }
    if ($year && $month && $day) {
        $d = DateTime::createFromFormat('Y-m-d', sprintf('%04d-%02d-%02d', $year, $month, $day));
        return $d ? [$d, clone $d] : null;
    }
    if ($year && $month) {
        $start = DateTime::createFromFormat('Y-m-d', sprintf('%04d-%02d-01', $year, $month));
        if (!$start) return null;
        $end = (clone $start)->modify('last day of this month');
        return [$start, $end];
    }
    if ($year) {
        $start = DateTime::createFromFormat('Y-m-d', sprintf('%04d-01-01', $year));
        if (!$start) return null;
        $end = (clone $start)->modify('last day of december');
        return [$start, $end];
    }
    return null;
}

function prevRange(DateTime $from, DateTime $to): array {
    $days = (int)$from->diff($to)->format('%a') + 1;
    $prevTo = (clone $from)->modify('-1 day');
    $prevFrom = (clone $prevTo)->modify('-'.($days-1).' day');
    return [$prevFrom, $prevTo];
}

function pctChange(float $cur, float $prev): ?float {
    if ($prev == 0.0) return null;
    return (($cur - $prev) / $prev) * 100.0;
}

function deltaBadge(?float $pct): array {
    // return [text, class, icon]
    if ($pct === null) return ['—', 'text-muted', 'fa-minus'];
    $txt = ($pct >= 0 ? '+' : '') . number_format($pct, 2) . '%';
    $cls = $pct >= 0 ? 'text-success' : 'text-danger';
    $ico = $pct >= 0 ? 'fa-arrow-trend-up' : 'fa-arrow-trend-down';
    return [$txt, $cls, $ico];
}

// ===== Filters =====
$selectedDay   = parseIntInRange($_GET['day'] ?? null, 1, 31);
$selectedMonth = parseIntInRange($_GET['month'] ?? null, 1, 12);
$selectedYear  = parseIntInRange($_GET['year'] ?? null, 1970, 2100);

$fromDt = parseDateYmd(is_string($_GET['from'] ?? null) ? $_GET['from'] : null);
$toDt   = parseDateYmd(is_string($_GET['to'] ?? null) ? $_GET['to'] : null);

$preset = $_GET['preset'] ?? null;
if (is_string($preset) && $preset !== '') {
    $today = new DateTime('today');
    if ($preset === 'today') {
        $fromDt = clone $today; $toDt = clone $today;
    } elseif ($preset === 'yesterday') {
        $fromDt = (clone $today)->modify('-1 day');
        $toDt   = (clone $today)->modify('-1 day');
    } elseif ($preset === 'this_week') {
        $fromDt = (clone $today)->modify('monday this week');
        $toDt   = (clone $fromDt)->modify('sunday this week');
    } elseif ($preset === 'this_month') {
        $fromDt = new DateTime(date('Y-m-01'));
        $toDt   = (clone $fromDt)->modify('last day of this month');
    }
}

// nhóm trend
$group = $_GET['group'] ?? 'day';
$allowedGroup = ['day','month','quarter','year'];
if (!in_array($group, $allowedGroup, true)) $group = 'day';

// tab
$tab = $_GET['tab'] ?? 'rev';
$tab = in_array($tab, ['rev','bk'], true) ? $tab : 'rev';

// ===== Build Revenue WHERE =====
$revWhereParts = [];
$revTypes = '';
$revParams = [];

// trạng thái đơn hàng
$revWhereParts[] = "d.TrangThai = ?";
$revTypes .= "s";
$revParams[] = "hoan_thanh";

// filter theo ngày hóa đơn
[$dateWhere, $dateTypes, $dateParams, $filterNote] = buildDateFilter("h.Ngay", $fromDt, $toDt, $selectedDay, $selectedMonth, $selectedYear);
if ($dateWhere !== '') {
    $revWhereParts[] = $dateWhere;
    $revTypes .= $dateTypes;
    $revParams = array_merge($revParams, $dateParams);
}

$revConditions = implode(' AND ', $revWhereParts);

// ===== Summary Revenue =====
$summary = stmtFetchOne($conn, "
    SELECT COALESCE(SUM(h.TongTien),0) AS revenue,
           COUNT(DISTINCT d.idDH) AS orders
    FROM hoadon h
    JOIN donhang d ON h.idDH = d.idDH
    WHERE $revConditions
", $revTypes, $revParams);

$totalRevenue = (float)($summary['revenue'] ?? 0);
$totalOrders  = (int)($summary['orders'] ?? 0);
$aov          = $totalOrders > 0 ? ($totalRevenue / $totalOrders) : 0;

// ===== Customers: registered + guestOrders =====
$custRow = stmtFetchOne($conn, "
    SELECT
        COUNT(DISTINCT d.idKH) AS registered_customers,
        SUM(CASE WHEN d.idKH IS NULL THEN 1 ELSE 0 END) AS guest_orders
    FROM hoadon h
    JOIN donhang d ON h.idDH = d.idDH
    WHERE $revConditions
", $revTypes, $revParams);

$registeredCustomers = (int)($custRow['registered_customers'] ?? 0);
$guestOrders         = (int)($custRow['guest_orders'] ?? 0);
$totalCustomers      = $registeredCustomers + $guestOrders;

// ===== KPI delta vs previous period (chỉ khi có range cụ thể) =====
$rangeCur = concreteRange($fromDt, $toDt, $selectedDay, $selectedMonth, $selectedYear);
$revDelta = $ordersDelta = $aovDelta = null;
$prevNote = null;

if ($rangeCur) {
    [$curFrom, $curTo] = $rangeCur;
    [$prevFrom, $prevTo] = prevRange($curFrom, $curTo);

    [$prevDateWhere, $prevDateTypes, $prevDateParams, $prevNoteHtml] =
        buildDateFilter("h.Ngay", $prevFrom, $prevTo, null, null, null);

    $revWherePartsPrev = [];
    $revTypesPrev = '';
    $revParamsPrev = [];

    $revWherePartsPrev[] = "d.TrangThai = ?";
    $revTypesPrev .= "s";
    $revParamsPrev[] = "hoan_thanh";

    if ($prevDateWhere !== '') {
        $revWherePartsPrev[] = $prevDateWhere;
        $revTypesPrev .= $prevDateTypes;
        $revParamsPrev = array_merge($revParamsPrev, $prevDateParams);
    }

    $revConditionsPrev = implode(' AND ', $revWherePartsPrev);

    $summaryPrev = stmtFetchOne($conn, "
        SELECT COALESCE(SUM(h.TongTien),0) AS revenue,
               COUNT(DISTINCT d.idDH) AS orders
        FROM hoadon h
        JOIN donhang d ON h.idDH = d.idDH
        WHERE $revConditionsPrev
    ", $revTypesPrev, $revParamsPrev);

    $prevRevenue = (float)($summaryPrev['revenue'] ?? 0);
    $prevOrders  = (int)($summaryPrev['orders'] ?? 0);
    $prevAov     = $prevOrders > 0 ? ($prevRevenue / $prevOrders) : 0;

    $revDelta    = pctChange($totalRevenue, $prevRevenue);
    $ordersDelta = pctChange((float)$totalOrders, (float)$prevOrders);
    $aovDelta    = pctChange($aov, $prevAov);

    $prevNote = "So với kỳ trước: ".$prevFrom->format('d/m/Y')." → ".$prevTo->format('d/m/Y');
}

// ===== Revenue Trend (Revenue + Orders) =====
$selectGroup = "DATE(h.Ngay)";
if ($group === 'month')   $selectGroup = "DATE_FORMAT(h.Ngay, '%Y-%m')";
if ($group === 'quarter') $selectGroup = "CONCAT(YEAR(h.Ngay), '-Q', QUARTER(h.Ngay))";
if ($group === 'year')    $selectGroup = "YEAR(h.Ngay)";

$revenuePoints = stmtFetchAll($conn, "
    SELECT $selectGroup AS label,
           COALESCE(SUM(h.TongTien),0) AS revenue,
           COUNT(DISTINCT d.idDH) AS orders
    FROM hoadon h
    JOIN donhang d ON h.idDH = d.idDH
    WHERE $revConditions
    GROUP BY label
    ORDER BY MIN(h.Ngay)
", $revTypes, $revParams);

// ===== Drivers: theo giờ & theo thứ =====
$hourlySales = stmtFetchAll($conn, "
    SELECT LPAD(HOUR(h.Ngay), 2, '0') AS hr,
           COUNT(DISTINCT d.idDH) AS orders,
           COALESCE(SUM(h.TongTien),0) AS revenue
    FROM hoadon h
    JOIN donhang d ON h.idDH = d.idDH
    WHERE $revConditions
    GROUP BY HOUR(h.Ngay)
    ORDER BY HOUR(h.Ngay)
", $revTypes, $revParams);

$weekdaySales = stmtFetchAll($conn, "
    SELECT DAYOFWEEK(h.Ngay) AS dow,
           COUNT(DISTINCT d.idDH) AS orders,
           COALESCE(SUM(h.TongTien),0) AS revenue
    FROM hoadon h
    JOIN donhang d ON h.idDH = d.idDH
    WHERE $revConditions
    GROUP BY DAYOFWEEK(h.Ngay)
    ORDER BY DAYOFWEEK(h.Ngay)
", $revTypes, $revParams);

// ===== Top products =====
$topProducts = stmtFetchAll($conn, "
    SELECT
        COALESCE(m.tenmonan, cthd.item_name, 'Khác') AS tenmonan,
        COALESCE(SUM(
            cthd.soluong * COALESCE(cthd.unit_price, cthd.thanhtien / NULLIF(cthd.soluong,0), 0)
        ),0) AS total
    FROM chitiethoadon cthd
    JOIN hoadon h ON cthd.idHD = h.idHD
    JOIN donhang d ON h.idDH = d.idDH
    LEFT JOIN monan m ON m.idmonan = cthd.idmonan
    WHERE $revConditions
    GROUP BY COALESCE(m.tenmonan, cthd.item_name, 'Khác')
    ORDER BY total DESC
    LIMIT 10
", $revTypes, $revParams);

// ===== Top customers =====
$topCustomers = stmtFetchAll($conn, "
    SELECT COALESCE(k.tenKH, 'Khách lẻ') AS tenKH,
           COALESCE(SUM(h.TongTien),0) AS total,
           COUNT(DISTINCT d.idDH) AS orders
    FROM hoadon h
    JOIN donhang d ON h.idDH = d.idDH
    LEFT JOIN khachhang k ON k.idKH = d.idKH
    WHERE $revConditions
    GROUP BY d.idKH, k.tenKH
    ORDER BY total DESC
    LIMIT 7
", $revTypes, $revParams);

// ===== Order channel (rule: có mã đặt bàn => lấy kênh meta, không có => tại quán) =====
$orderChannels = null; // null => không xác định được
$orderChannelNote = null;

$bookingRefCandidates = ['madatban','MaDatBan','maDatBan','booking_id','idDatBan','id_datban','id_dat_ban'];
$bookingRefCol = null;
foreach ($bookingRefCandidates as $c) {
    if (columnExists($conn, 'donhang', $c)) { $bookingRefCol = $c; break; }
}

if ($bookingRefCol) {
    $hasDbMeta = tableExists($conn, 'datban_admin_meta') && columnExists($conn, 'datban_admin_meta', 'booking_channel');

    if ($hasDbMeta) {
        $rows = stmtFetchAll($conn, "
            SELECT
              CASE
                WHEN d.$bookingRefCol IS NOT NULL THEN COALESCE(meta.booking_channel, 'user')
                ELSE 'walkin'
              END AS channel,
              COUNT(*) AS total
            FROM hoadon h
            JOIN donhang d ON h.idDH = d.idDH
            LEFT JOIN datban_admin_meta meta ON meta.madatban = d.$bookingRefCol
            WHERE $revConditions
            GROUP BY channel
        ", $revTypes, $revParams);

        $orderChannels = ['online' => 0, 'walkin' => 0, 'phone' => 0, 'other' => 0];
        foreach ($rows as $r) {
            $ch  = strtolower((string)($r['channel'] ?? 'unknown'));
            $val = (int)($r['total'] ?? 0);

            if (in_array($ch, ['user','web','online','app','qr'], true)) $orderChannels['online'] += $val;
            elseif (in_array($ch, ['walkin','counter','store','offline','tai_quay','taiquan'], true)) $orderChannels['walkin'] += $val;
            elseif (in_array($ch, ['phone','call','hotline'], true)) $orderChannels['phone'] += $val;
            else $orderChannels['other'] += $val;
        }

        $orderChannelNote = "Rule: Đơn có <code>$bookingRefCol</code> ⇒ lấy <code>datban_admin_meta.booking_channel</code>; không có ⇒ mặc định <b>Tại quán</b>.";
    } else {
        $rows = stmtFetchAll($conn, "
            SELECT
              CASE WHEN d.$bookingRefCol IS NOT NULL THEN 'online' ELSE 'walkin' END AS channel,
              COUNT(*) AS total
            FROM hoadon h
            JOIN donhang d ON h.idDH = d.idDH
            WHERE $revConditions
            GROUP BY channel
        ", $revTypes, $revParams);

        $orderChannels = ['online' => 0, 'walkin' => 0, 'phone' => 0, 'other' => 0];
        foreach ($rows as $r) {
            $ch  = strtolower((string)($r['channel'] ?? 'unknown'));
            $val = (int)($r['total'] ?? 0);
            if ($ch === 'online') $orderChannels['online'] += $val;
            elseif ($ch === 'walkin') $orderChannels['walkin'] += $val;
            else $orderChannels['other'] += $val;
        }

        $orderChannelNote = "Đã áp rule theo <code>$bookingRefCol</code> nhưng DB chưa có <code>datban_admin_meta.booking_channel</code> nên chỉ tách: <b>Online</b> / <b>Tại quán</b>.";
    }
} else {
    // Fallback: nếu donhang có cột kênh trực tiếp
    $channelCandidates = ['booking_channel','order_channel','channel','order_source','source','kenh'];
    $foundCol = null;
    foreach ($channelCandidates as $col) {
        if (columnExists($conn, 'donhang', $col)) { $foundCol = $col; break; }
    }

    if ($foundCol) {
        $rows = stmtFetchAll($conn, "
            SELECT COALESCE(d.$foundCol,'unknown') AS channel, COUNT(*) AS total
            FROM hoadon h
            JOIN donhang d ON h.idDH = d.idDH
            WHERE $revConditions
            GROUP BY COALESCE(d.$foundCol,'unknown')
        ", $revTypes, $revParams);

        $orderChannels = ['online' => 0, 'walkin' => 0, 'phone' => 0, 'other' => 0];
        foreach ($rows as $r) {
            $ch = strtolower((string)($r['channel'] ?? 'unknown'));
            $val = (int)($r['total'] ?? 0);
            if (in_array($ch, ['user','web','online','qr','app'], true)) $orderChannels['online'] += $val;
            elseif (in_array($ch, ['walkin','counter','store','offline'], true)) $orderChannels['walkin'] += $val;
            elseif (in_array($ch, ['phone','call'], true)) $orderChannels['phone'] += $val;
            else $orderChannels['other'] += $val;
        }

        $orderChannelNote = "Fallback: lấy kênh trực tiếp từ cột <code>$foundCol</code> trong <code>donhang</code>.";
    } else {
        // Fallback meta cũ nếu có
        if (tableExists($conn, 'donhang_admin_meta') && columnExists($conn, 'donhang_admin_meta', 'booking_channel')) {
            $rows = stmtFetchAll($conn, "
                SELECT COALESCE(meta.booking_channel,'unknown') AS channel, COUNT(*) AS total
                FROM hoadon h
                JOIN donhang d ON h.idDH = d.idDH
                LEFT JOIN donhang_admin_meta meta ON meta.idDH = d.idDH
                WHERE $revConditions
                GROUP BY COALESCE(meta.booking_channel,'unknown')
            ", $revTypes, $revParams);

            $orderChannels = ['online' => 0, 'walkin' => 0, 'phone' => 0, 'other' => 0];
            foreach ($rows as $r) {
                $ch = strtolower((string)($r['channel'] ?? 'unknown'));
                $val = (int)($r['total'] ?? 0);
                if (in_array($ch, ['user','web','online','qr','app'], true)) $orderChannels['online'] += $val;
                elseif (in_array($ch, ['walkin','counter','store','offline'], true)) $orderChannels['walkin'] += $val;
                elseif (in_array($ch, ['phone','call'], true)) $orderChannels['phone'] += $val;
                else $orderChannels['other'] += $val;
            }

            $orderChannelNote = "Fallback: lấy kênh từ <code>donhang_admin_meta.booking_channel</code>.";
        }
    }
}

// ===== Booking report for PDF & UI (same filter timeframe) =====
$bkWhereParts = [];
$bkTypes = '';
$bkParams = [];

$bkWhereParts[] = "db.TrangThai IN (?,?,?,?)";
$bkTypes .= "ssss";
$bkParams = array_merge($bkParams, ['confirmed','completed','canceled','pending']);

[$bkDateWhere, $bkDateTypes, $bkDateParams, $bkFilterNote] = buildDateFilter("db.NgayDatBan", $fromDt, $toDt, $selectedDay, $selectedMonth, $selectedYear);
if ($bkDateWhere !== '') {
    $bkWhereParts[] = $bkDateWhere;
    $bkTypes .= $bkDateTypes;
    $bkParams = array_merge($bkParams, $bkDateParams);
}

$bookingConditions = implode(' AND ', $bkWhereParts);

$bookingSummary = stmtFetchOne($conn, "
    SELECT COUNT(*) AS total_bookings,
           COALESCE(SUM(db.SoLuongKhach),0) AS total_guests,
           COALESCE(SUM(db.TongTien),0) AS total_amount
    FROM datban db
    WHERE $bookingConditions
", $bkTypes, $bkParams);

$bookingAov = ((int)($bookingSummary['total_bookings'] ?? 0)) > 0
    ? ((float)$bookingSummary['total_amount'] / (int)$bookingSummary['total_bookings'])
    : 0;

// Trạng thái đặt bàn
$bookingStatus = ['confirmed' => 0, 'completed' => 0, 'canceled' => 0, 'pending' => 0];
$statusRows = stmtFetchAll($conn, "
    SELECT db.TrangThai AS status, COUNT(*) AS total
    FROM datban db
    WHERE $bookingConditions
    GROUP BY db.TrangThai
", $bkTypes, $bkParams);
foreach ($statusRows as $row) {
    $st = (string)($row['status'] ?? '');
    if (isset($bookingStatus[$st])) $bookingStatus[$st] = (int)$row['total'];
}
$totalStatus = array_sum($bookingStatus);
$completedRate = $totalStatus ? round(($bookingStatus['completed'] / $totalStatus) * 100, 2) : null;
$canceledRate  = $totalStatus ? round(($bookingStatus['canceled'] / $totalStatus) * 100, 2) : null;

// ===== Kênh đặt bàn: CHỈ 3 kênh user / walkin / phone =====
$bookingChannelMap = [
    'user'   => ['label' => 'Website',        'badge' => 'bg-secondary'],
    'walkin' => ['label' => 'Tại nhà hàng',   'badge' => 'bg-primary'],
    'phone'  => ['label' => 'Qua điện thoại', 'badge' => 'bg-info text-dark'],
];

$bookingChannels = ['user' => 0, 'walkin' => 0, 'phone' => 0];
$hasBookingMeta = tableExists($conn, 'datban_admin_meta') && columnExists($conn, 'datban_admin_meta', 'booking_channel');

if ($hasBookingMeta) {
    $chanRows = stmtFetchAll($conn, "
        SELECT COALESCE(meta.booking_channel, 'user') AS channel, COUNT(*) AS total
        FROM datban db
        LEFT JOIN datban_admin_meta meta ON meta.madatban = db.madatban
        WHERE $bookingConditions
        GROUP BY COALESCE(meta.booking_channel, 'user')
    ", $bkTypes, $bkParams);

    foreach ($chanRows as $row) {
        $ch = strtolower((string)($row['channel'] ?? 'user'));
        $v  = (int)($row['total'] ?? 0);

        if (in_array($ch, ['phone','call','hotline'], true)) {
            $bookingChannels['phone'] += $v;
        } elseif (in_array($ch, ['walkin','counter','store','offline','tai_quay','taiquan'], true)) {
            $bookingChannels['walkin'] += $v;
        } else {
            // mặc định gom về Website
            $bookingChannels['user'] += $v;
        }
    }
} else {
    // không có meta => coi như tất cả từ Website
    $bookingChannels['user'] = (int)($bookingSummary['total_bookings'] ?? 0);
}

$bookingChannelChartLabels = [];
$bookingChannelChartValues = [];
foreach ($bookingChannels as $k => $v) {
    $bookingChannelChartLabels[] = $bookingChannelMap[$k]['label'] ?? $k;
    $bookingChannelChartValues[] = (int)$v;
}

// Peak hours (booking)
$peakHours = stmtFetchAll($conn, "
    SELECT DATE_FORMAT(db.NgayDatBan, '%H:00') AS hour_label, COUNT(*) AS total
    FROM datban db
    WHERE $bookingConditions
    GROUP BY DATE_FORMAT(db.NgayDatBan, '%H')
    ORDER BY DATE_FORMAT(db.NgayDatBan, '%H')
", $bkTypes, $bkParams);

// Top areas
$topAreas = [];
if (tableExists($conn, 'chitiet_ban_datban')) {
    $topAreas = stmtFetchAll($conn, "
        SELECT COALESCE(kv.TenKV, 'Không rõ') AS area, COUNT(*) AS total
        FROM datban db
        JOIN chitiet_ban_datban cbd ON cbd.madatban = db.madatban
        LEFT JOIN ban b ON b.idban = cbd.idban
        LEFT JOIN khuvucban kv ON kv.MaKV = b.MaKV
        WHERE $bookingConditions
        GROUP BY COALESCE(kv.TenKV, 'Không rõ')
        ORDER BY total DESC
        LIMIT 7
    ", $bkTypes, $bkParams);
}

// Top preorder dishes (chỉ confirmed/completed)
$topPreorderDishes = [];
if (tableExists($conn, 'chitietdatban')) {
    $topPreorderDishes = stmtFetchAll($conn, "
        SELECT COALESCE(m.tenmonan, 'Khác') AS tenmonan, SUM(ct.SoLuong) AS total
        FROM chitietdatban ct
        JOIN datban db ON db.madatban = ct.madatban
        LEFT JOIN monan m ON m.idmonan = ct.idmonan
        WHERE $bookingConditions
          AND db.TrangThai IN ('confirmed','completed')
        GROUP BY COALESCE(m.tenmonan, 'Khác')
        ORDER BY total DESC
        LIMIT 7
    ", $bkTypes, $bkParams);
}

// Deposit stats (chỉ confirmed/completed)
$depositStats = ['paid' => 0, 'required' => 0, 'shortage' => 0];
if (tableExists($conn, 'thanhtoan') && columnExists($conn, 'thanhtoan', 'TrangThai') && columnExists($conn, 'thanhtoan', 'SoTien')) {
    $depRow = stmtFetchOne($conn, "
        SELECT
            COALESCE(SUM(COALESCE(pay.deposit_paid,0)),0) AS total_paid,
            COALESCE(SUM(CEIL(db.TongTien * 0.5)),0) AS total_required,
            COALESCE(SUM(GREATEST(CEIL(db.TongTien * 0.5) - COALESCE(pay.deposit_paid,0), 0)),0) AS total_shortage
        FROM datban db
        LEFT JOIN (
            SELECT madatban,
                   SUM(CASE WHEN TrangThai = 'completed' THEN SoTien ELSE 0 END) AS deposit_paid
            FROM thanhtoan
            GROUP BY madatban
        ) pay ON pay.madatban = db.madatban
        WHERE $bookingConditions
          AND db.TrangThai IN ('confirmed','completed')
    ", $bkTypes, $bkParams);

    $depositStats['paid']     = (float)($depRow['total_paid'] ?? 0);
    $depositStats['required'] = (float)($depRow['total_required'] ?? 0);
    $depositStats['shortage'] = (float)($depRow['total_shortage'] ?? 0);
}

$depositRate = ($depositStats['required'] > 0) ? round(($depositStats['paid'] / $depositStats['required']) * 100, 2) : null;

// Customer type (booking)
$customerType = stmtFetchOne($conn, "
    SELECT
        SUM(CASE WHEN db.idKH IS NULL THEN 1 ELSE 0 END) AS walkin,
        SUM(CASE WHEN db.idKH IS NOT NULL THEN 1 ELSE 0 END) AS registered
    FROM datban db
    WHERE $bookingConditions
", $bkTypes, $bkParams);

// ===== UI helper values =====
[$revDeltaText, $revDeltaClass, $revDeltaIcon] = deltaBadge($revDelta);
[$ordDeltaText, $ordDeltaClass, $ordDeltaIcon] = deltaBadge($ordersDelta);
[$aovDeltaText, $aovDeltaClass, $aovDeltaIcon] = deltaBadge($aovDelta);
?>

<!-- Chart.js + Export libs -->
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.1/dist/chart.umd.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/html2canvas/1.4.1/html2canvas.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/jspdf/2.5.1/jspdf.umd.min.js"></script>

<style>
  .badge-soft { background: rgba(13,110,253,.08); color: #0d6efd; border: 1px solid rgba(13,110,253,.25); }
  .quick-pill { border-radius: 999px; }
  .chart-empty { text-align:center; padding: 28px 0; color: #6c757d; }
  .kpi-sub { font-size: 12px; opacity: .85; }
  .kpi-delta { font-weight: 600; }
  .section-title { font-weight: 700; letter-spacing: .2px; }
  .tab-pill .nav-link { border-radius: 999px; }
</style>

<div class="container py-4" id="dashboardWrap">
  <div class="d-flex flex-wrap justify-content-between align-items-center mb-3">
    <div>
      <h3 class="mb-1"><i class="fas fa-chart-line text-primary me-2"></i>Dashboard phân tích</h3>
      <p class="text-muted mb-0">Doanh thu • Đơn hàng • Driver theo giờ/thứ • Báo cáo đặt bàn</p>
    </div>
    <div class="d-flex gap-2 align-items-center">
      <button id="exportReport" class="btn btn-outline-secondary">
        <i class="fas fa-file-pdf me-1"></i>Xuất PDF
      </button>
    </div>
  </div>

  <!-- Tabs -->
  <ul class="nav nav-pills tab-pill gap-2 mb-3">
    <li class="nav-item">
      <a class="nav-link <?php echo $tab==='rev'?'active':''; ?>" href="index.php?page=quanly&tab=rev">📈 Doanh thu</a>
    </li>
    <li class="nav-item">
      <a class="nav-link <?php echo $tab==='bk'?'active':''; ?>" href="index.php?page=quanly&tab=bk">🪑 Đặt bàn</a>
    </li>
    <li class="nav-item">
      <a class="nav-link" href="index.php?page=nvl_dashboard">📦 Nguyên vật liệu</a>
    </li>
  </ul>

  <!-- Filter -->
  <div class="card card-round mb-3">
    <div class="card-header">
      <div class="card-head-row">
        <div class="card-title section-title">Bộ lọc thời gian</div>
      </div>
    </div>

    <div class="card-body">
      <?php $base = "index.php?page=quanly&tab=".$tab; ?>
      <div class="d-flex flex-wrap gap-2 mb-3">
        <a class="btn btn-outline-secondary btn-sm quick-pill" href="<?php echo e($base . "&preset=today"); ?>"><i class="fas fa-bolt me-1"></i>Hôm nay</a>
        <a class="btn btn-outline-secondary btn-sm quick-pill" href="<?php echo e($base . "&preset=yesterday"); ?>">Hôm qua</a>
        <a class="btn btn-outline-secondary btn-sm quick-pill" href="<?php echo e($base . "&preset=this_week"); ?>">Tuần này</a>
        <a class="btn btn-outline-secondary btn-sm quick-pill" href="<?php echo e($base . "&preset=this_month"); ?>">Tháng này</a>
        <a class="btn btn-outline-danger btn-sm quick-pill" href="<?php echo e("index.php?page=quanly&tab=".$tab); ?>">Xóa lọc</a>
      </div>

      <form class="row g-2 align-items-end" method="get" action="index.php">
        <input type="hidden" name="page" value="quanly" />
        <input type="hidden" name="tab" value="<?php echo e($tab); ?>" />

        <div class="col-sm-6 col-lg-3">
          <label class="form-label mb-1">Từ ngày</label>
          <input type="date" class="form-control" name="from" value="<?php echo e($fromDt ? $fromDt->format('Y-m-d') : ''); ?>">
        </div>
        <div class="col-sm-6 col-lg-3">
          <label class="form-label mb-1">Đến ngày</label>
          <input type="date" class="form-control" name="to" value="<?php echo e($toDt ? $toDt->format('Y-m-d') : ''); ?>">
        </div>

        <div class="col-sm-6 col-lg-2">
          <label class="form-label mb-1">Nhóm trend</label>
          <select name="group" class="form-select">
            <option value="day" <?php echo $group==='day'?'selected':''; ?>>Theo ngày</option>
            <option value="month" <?php echo $group==='month'?'selected':''; ?>>Theo tháng</option>
            <option value="quarter" <?php echo $group==='quarter'?'selected':''; ?>>Theo quý</option>
            <option value="year" <?php echo $group==='year'?'selected':''; ?>>Theo năm</option>
          </select>
        </div>

        <div class="col-12"><hr class="my-2"></div>

        <div class="col-sm-4 col-md-3 col-lg-2">
          <label for="filter-day" class="form-label mb-1">Ngày</label>
          <select id="filter-day" name="day" class="form-select">
            <option value="">Tất cả</option>
            <?php for ($d = 1; $d <= 31; $d++): ?>
              <option value="<?php echo $d; ?>" <?php echo ($selectedDay === $d) ? 'selected' : ''; ?>><?php echo $d; ?></option>
            <?php endfor; ?>
          </select>
        </div>

        <div class="col-sm-4 col-md-3 col-lg-2">
          <label for="filter-month" class="form-label mb-1">Tháng</label>
          <select id="filter-month" name="month" class="form-select">
            <option value="">Tất cả</option>
            <?php for ($m = 1; $m <= 12; $m++): ?>
              <option value="<?php echo $m; ?>" <?php echo ($selectedMonth === $m) ? 'selected' : ''; ?>><?php echo $m; ?></option>
            <?php endfor; ?>
          </select>
        </div>

        <div class="col-sm-4 col-md-3 col-lg-2">
          <label for="filter-year" class="form-label mb-1">Năm</label>
          <select id="filter-year" name="year" class="form-select">
            <option value="">Tất cả</option>
            <?php
              $currentYear = (int)date('Y');
              for ($y = $currentYear + 1; $y >= $currentYear - 10; $y--):
            ?>
              <option value="<?php echo $y; ?>" <?php echo ($selectedYear === $y) ? 'selected' : ''; ?>><?php echo $y; ?></option>
            <?php endfor; ?>
          </select>
        </div>

        <div class="col-sm-4 col-md-3 col-lg-2">
          <button type="submit" class="btn btn-primary w-100"><i class="fas fa-filter me-1"></i>Lọc</button>
        </div>

        <div class="col-sm-8 col-lg-4">
          <?php if ($filterNote !== ''): ?>
            <div class="mt-2 mt-lg-0">
              <span class="badge badge-soft">
                <i class="fas fa-sliders-h me-1"></i><?php echo $filterNote; ?>
              </span>
              <?php if ($prevNote): ?>
                <div class="text-muted small mt-1"><?php echo e($prevNote); ?></div>
              <?php endif; ?>
            </div>
          <?php else: ?>
            <div class="mt-2 mt-lg-0 text-muted small">Đang xem: <b>Tất cả thời gian</b> (chỉ đơn hoàn thành / đặt bàn các trạng thái)</div>
          <?php endif; ?>
        </div>
      </form>
    </div>
  </div>

  <?php if ($tab === 'rev'): ?>
    <!-- KPI Revenue -->
    <div class="row g-3 mb-3">
      <div class="col-sm-6 col-lg-3">
        <div class="card card-stats card-round">
          <div class="card-body">
            <div class="row align-items-center">
              <div class="col-icon">
                <div class="icon-big text-center icon-success bubble-shadow-small"><i class="fas fa-coins"></i></div>
              </div>
              <div class="col col-stats ms-3 ms-sm-0">
                <div class="numbers">
                  <p class="card-category mb-1">Tổng doanh thu</p>
                  <h4 class="card-title mb-0"><?php echo number_format($totalRevenue); ?> VNĐ</h4>
                  <div class="kpi-sub">
                    <span class="kpi-delta <?php echo $revDeltaClass; ?>">
                      <i class="fas <?php echo e($revDeltaIcon); ?> me-1"></i><?php echo e($revDeltaText); ?>
                    </span>
                    <span class="text-muted ms-2">Đơn hoàn thành</span>
                  </div>
                </div>
              </div>
            </div>
          </div>
        </div>
      </div>

      <div class="col-sm-6 col-lg-3">
        <div class="card card-stats card-round">
          <div class="card-body">
            <div class="row align-items-center">
              <div class="col-icon">
                <div class="icon-big text-center icon-primary bubble-shadow-small"><i class="fas fa-shopping-bag"></i></div>
              </div>
              <div class="col col-stats ms-3 ms-sm-0">
                <div class="numbers">
                  <p class="card-category mb-1">Số đơn</p>
                  <h4 class="card-title mb-0"><?php echo number_format($totalOrders); ?></h4>
                  <div class="kpi-sub">
                    <span class="kpi-delta <?php echo $ordDeltaClass; ?>">
                      <i class="fas <?php echo e($ordDeltaIcon); ?> me-1"></i><?php echo e($ordDeltaText); ?>
                    </span>
                    <span class="text-muted ms-2">Distinct</span>
                  </div>
                </div>
              </div>
            </div>
          </div>
        </div>
      </div>

      <div class="col-sm-6 col-lg-3">
        <div class="card card-stats card-round">
          <div class="card-body">
            <div class="row align-items-center">
              <div class="col-icon">
                <div class="icon-big text-center icon-info bubble-shadow-small"><i class="fas fa-balance-scale"></i></div>
              </div>
              <div class="col col-stats ms-3 ms-sm-0">
                <div class="numbers">
                  <p class="card-category mb-1">AOV (đơn TB)</p>
                  <h4 class="card-title mb-0"><?php echo number_format($aov); ?> VNĐ</h4>
                  <div class="kpi-sub">
                    <span class="kpi-delta <?php echo $aovDeltaClass; ?>">
                      <i class="fas <?php echo e($aovDeltaIcon); ?> me-1"></i><?php echo e($aovDeltaText); ?>
                    </span>
                    <span class="text-muted ms-2">Revenue / Orders</span>
                  </div>
                </div>
              </div>
            </div>
          </div>
        </div>
      </div>

      <div class="col-sm-6 col-lg-3">
        <div class="card card-stats card-round">
          <div class="card-body">
            <div class="row align-items-center">
              <div class="col-icon">
                <div class="icon-big text-center icon-warning bubble-shadow-small"><i class="fas fa-user-friends"></i></div>
              </div>
              <div class="col col-stats ms-3 ms-sm-0">
                <div class="numbers">
                  <p class="card-category mb-1">Tổng khách hàng</p>
                  <h4 class="card-title mb-0"><?php echo number_format($totalCustomers); ?></h4>
                  <div class="kpi-sub"><?php echo number_format($registeredCustomers); ?> TK • <?php echo number_format($guestOrders); ?> khách lẻ</div>
                </div>
              </div>
            </div>
          </div>
        </div>
      </div>
    </div>

    <!-- Row 1: Combo trend + Channel -->
    <div class="row g-3">
      <div class="col-lg-8">
        <div class="card card-round">
          <div class="card-header">
            <div class="card-head-row">
              <div class="card-title section-title">Revenue vs Orders (trend)</div>
            </div>
          </div>
          <div class="card-body">
            <?php if (empty($revenuePoints)): ?>
              <div class="chart-empty">Không có dữ liệu theo bộ lọc hiện tại.</div>
            <?php else: ?>
              <div style="min-height: 360px;">
                <canvas id="revOrdersChart"></canvas>
              </div>
            <?php endif; ?>
          </div>
        </div>
      </div>

      <div class="col-lg-4">
        <div class="card card-round">
          <div class="card-header">
            <div class="card-head-row">
              <div class="card-title section-title">Phân bổ kênh đơn hàng</div>
            </div>
          </div>
          <div class="card-body">
            <?php if ($orderChannels === null): ?>
              <p class="text-muted mb-2">
                Chưa có dữ liệu kênh (DB chưa đủ thông tin để suy ra kênh theo rule).
                Gợi ý: thêm cột <code>madatban</code> (hoặc tương đương) vào <code>donhang</code> để tự suy kênh theo mã đặt bàn.
              </p>
            <?php else: ?>
              <?php if ($orderChannelNote): ?>
                <div class="text-muted small mb-2"><?php echo $orderChannelNote; ?></div>
              <?php endif; ?>
            <?php endif; ?>

            <div style="min-height: 240px;">
              <canvas id="channelChart"></canvas>
            </div>
          </div>
        </div>
      </div>
    </div>

    <!-- Row 2: Top products + top customers -->
    <div class="row g-3 mt-0">
      <div class="col-lg-8">
        <div class="card card-round mt-3">
          <div class="card-header">
            <div class="card-head-row">
              <div class="card-title section-title">Top món theo doanh thu</div>
            </div>
          </div>
          <div class="card-body">
            <?php if (empty($topProducts)): ?>
              <div class="chart-empty">Chưa có dữ liệu món trong khoảng lọc.</div>
            <?php else: ?>
              <div style="min-height: 320px;">
                <canvas id="productChart"></canvas>
              </div>
            <?php endif; ?>
          </div>
        </div>
      </div>

      <div class="col-lg-4">
        <div class="card card-round mt-3">
          <div class="card-header">
            <div class="card-head-row">
              <div class="card-title section-title">Top khách hàng</div>
            </div>
          </div>
          <div class="card-body">
            <?php if (empty($topCustomers)): ?>
              <div class="chart-empty">Chưa có khách hàng trong khoảng lọc.</div>
            <?php else: ?>
              <div style="min-height: 320px;">
                <canvas id="customerChart"></canvas>
              </div>
            <?php endif; ?>
          </div>
        </div>
      </div>
    </div>

    <!-- Row 3: Drivers -->
    <div class="row g-3 mt-0">
      <div class="col-lg-6">
        <div class="card card-round mt-3">
          <div class="card-header">
            <div class="card-head-row">
              <div class="card-title section-title">Giờ vàng bán chạy</div>
            </div>
          </div>
          <div class="card-body">
            <?php if (empty($hourlySales)): ?>
              <div class="chart-empty">Chưa có dữ liệu theo giờ.</div>
            <?php else: ?>
              <div style="min-height: 280px;">
                <canvas id="hourlyChart"></canvas>
              </div>
            <?php endif; ?>
          </div>
        </div>
      </div>

      <div class="col-lg-6">
        <div class="card card-round mt-3">
          <div class="card-header">
            <div class="card-head-row">
              <div class="card-title section-title">Doanh thu theo thứ</div>
            </div>
          </div>
          <div class="card-body">
            <?php if (empty($weekdaySales)): ?>
              <div class="chart-empty">Chưa có dữ liệu theo thứ.</div>
            <?php else: ?>
              <div style="min-height: 280px;">
                <canvas id="weekdayChart"></canvas>
              </div>
            <?php endif; ?>
          </div>
        </div>
      </div>
    </div>

  <?php else: ?>
    <!-- Booking tab -->
    <div class="row g-3 mb-3">
      <div class="col-sm-6 col-lg-3">
        <div class="card card-stats card-round">
          <div class="card-body">
            <p class="card-category mb-1">Tổng đơn đặt bàn</p>
            <h4 class="card-title mb-0"><?php echo number_format((int)($bookingSummary['total_bookings'] ?? 0)); ?></h4>
            <div class="kpi-sub text-muted">Tất cả trạng thái</div>
          </div>
        </div>
      </div>
      <div class="col-sm-6 col-lg-3">
        <div class="card card-stats card-round">
          <div class="card-body">
            <p class="card-category mb-1">Tổng khách</p>
            <h4 class="card-title mb-0"><?php echo number_format((int)($bookingSummary['total_guests'] ?? 0)); ?></h4>
            <div class="kpi-sub text-muted">SoLuongKhach</div>
          </div>
        </div>
      </div>
      <div class="col-sm-6 col-lg-3">
        <div class="card card-stats card-round">
          <div class="card-body">
            <p class="card-category mb-1">Tổng tiền đặt bàn</p>
            <h4 class="card-title mb-0"><?php echo number_format((float)($bookingSummary['total_amount'] ?? 0)); ?> VNĐ</h4>
            <div class="kpi-sub text-muted">Theo bộ lọc</div>
          </div>
        </div>
      </div>
      <div class="col-sm-6 col-lg-3">
        <div class="card card-stats card-round">
          <div class="card-body">
            <p class="card-category mb-1">TB / đơn (AOV)</p>
            <h4 class="card-title mb-0"><?php echo number_format((float)$bookingAov); ?> VNĐ</h4>
            <div class="kpi-sub text-muted">
              Hoàn tất: <?php echo $completedRate !== null ? $completedRate.'%' : '—'; ?> • Hủy: <?php echo $canceledRate !== null ? $canceledRate.'%' : '—'; ?>
            </div>
          </div>
        </div>
      </div>
    </div>

    <div class="row g-3">
      <div class="col-lg-4">
        <div class="card card-round">
          <div class="card-header"><div class="card-title section-title">Booking status</div></div>
          <div class="card-body">
            <?php if ($totalStatus === 0): ?>
              <div class="chart-empty">Không có dữ liệu booking trong khoảng lọc.</div>
            <?php else: ?>
              <div style="min-height:240px;"><canvas id="bookingStatusChart"></canvas></div>
            <?php endif; ?>
          </div>
        </div>
      </div>

      <div class="col-lg-4">
        <div class="card card-round">
          <div class="card-header"><div class="card-title section-title">Kênh đặt bàn</div></div>
          <div class="card-body">
            <div class="text-muted small mb-2">
              <?php echo $hasBookingMeta ? "Lấy từ <code>datban_admin_meta.booking_channel</code> (gom về 3 kênh)." : "Chưa có meta kênh ⇒ tạm gom vào Website."; ?>
            </div>
            <div style="min-height:240px;"><canvas id="bookingChannelChart"></canvas></div>

            <div class="d-flex flex-wrap gap-2 mt-2">
              <?php foreach ($bookingChannels as $k => $v):
                $meta = $bookingChannelMap[$k] ?? ['label'=>$k,'badge'=>'bg-light text-dark']; ?>
                <span class="badge <?php echo e($meta['badge']); ?>">
                  <?php echo e($meta['label']); ?>: <?php echo (int)$v; ?>
                </span>
              <?php endforeach; ?>
            </div>
          </div>
        </div>
      </div>

      <div class="col-lg-4">
        <div class="card card-round">
          <div class="card-header"><div class="card-title section-title">Tỷ lệ thu cọc</div></div>
          <div class="card-body">
            <div class="kpi-sub text-muted mb-2">
              Đã thu: <b><?php echo number_format($depositStats['paid']); ?></b> /
              Yêu cầu: <b><?php echo number_format($depositStats['required']); ?></b> •
              Rate: <b><?php echo $depositRate !== null ? $depositRate.'%' : '—'; ?></b>
            </div>
            <div style="min-height:240px;"><canvas id="depositGauge"></canvas></div>
          </div>
        </div>
      </div>
    </div>

    <div class="row g-3 mt-0">
      <div class="col-lg-6">
        <div class="card card-round mt-3">
          <div class="card-header"><div class="card-title section-title">Khung giờ đặt bàn</div></div>
          <div class="card-body">
            <?php if (empty($peakHours)): ?>
              <div class="chart-empty">Không có dữ liệu theo giờ.</div>
            <?php else: ?>
              <div style="min-height:280px;"><canvas id="peakHourChart"></canvas></div>
            <?php endif; ?>
          </div>
        </div>
      </div>

      <div class="col-lg-6">
        <div class="card card-round mt-3">
          <div class="card-header"><div class="card-title section-title">Top khu vực được đặt</div></div>
          <div class="card-body">
            <?php if (empty($topAreas)): ?>
              <div class="chart-empty">Chưa có dữ liệu khu vực (hoặc thiếu bảng liên kết).</div>
            <?php else: ?>
              <div style="min-height:280px;"><canvas id="topAreaChart"></canvas></div>
            <?php endif; ?>
          </div>
        </div>
      </div>
    </div>

    <div class="row g-3 mt-0">
      <div class="col-lg-12">
        <div class="card card-round mt-3">
          <div class="card-header"><div class="card-title section-title">Top món được đặt trước (confirmed/completed)</div></div>
          <div class="card-body">
            <?php if (empty($topPreorderDishes)): ?>
              <div class="chart-empty">Chưa có dữ liệu món đặt trước.</div>
            <?php else: ?>
              <div style="min-height:320px;"><canvas id="preorderDishChart"></canvas></div>
            <?php endif; ?>
          </div>
        </div>
      </div>
    </div>

  <?php endif; ?>
</div>

<!-- PDF content (ẩn) -->
<div id="reportPdfContent" style="display:none; max-width:900px; font-family: Arial, sans-serif; color:#000;">
  <style>
    .report-table { width: 100%; border-collapse: collapse; margin-bottom: 12px; }
    .report-table th, .report-table td { border: 1px solid #555; padding: 6px 8px; font-size: 13px; }
    .report-table th { background: #f1f1f1; text-align: left; }
    .report-section { margin-bottom: 14px; }
    .report-title { margin: 0 0 6px 0; }
    .muted { color:#555; font-size:12px; }
  </style>

  <h2 class="report-title">BÁO CÁO TỔNG HỢP (Doanh thu + Đặt bàn)</h2>
  <p class="muted" style="margin:0 0 8px 0;">
    Thời gian xuất: <?php echo date('d/m/Y H:i'); ?> |
    Bộ lọc:
    <?php echo ($filterNote !== '') ? strip_tags($filterNote) : "Tất cả thời gian"; ?>
  </p>

  <div class="report-section">
    <h3 class="report-title">1) Doanh thu</h3>
    <table class="report-table">
      <tr><th>Chỉ số</th><th>Giá trị</th></tr>
      <tr><td>Tổng doanh thu</td><td><?php echo number_format($totalRevenue); ?> VNĐ</td></tr>
      <tr><td>Số đơn</td><td><?php echo number_format($totalOrders); ?></td></tr>
      <tr><td>AOV (đơn TB)</td><td><?php echo number_format($aov); ?> VNĐ</td></tr>
      <tr><td>Khách hàng</td><td><?php echo number_format($totalCustomers); ?> (<?php echo number_format($registeredCustomers); ?> TK • <?php echo number_format($guestOrders); ?> khách lẻ)</td></tr>
      <?php if ($prevNote): ?>
        <tr><td>So với kỳ trước</td><td><?php echo e($prevNote); ?> | Doanh thu: <?php echo e($revDeltaText); ?> • Đơn: <?php echo e($ordDeltaText); ?> • AOV: <?php echo e($aovDeltaText); ?></td></tr>
      <?php endif; ?>
    </table>
  </div>

  <div class="report-section">
    <h3 class="report-title">2) Đặt bàn</h3>
    <table class="report-table">
      <tr><th>Chỉ số</th><th>Giá trị</th></tr>
      <tr><td>Tổng đơn</td><td><?php echo number_format((int)($bookingSummary['total_bookings'] ?? 0)); ?></td></tr>
      <tr><td>Tổng khách</td><td><?php echo number_format((int)($bookingSummary['total_guests'] ?? 0)); ?></td></tr>
      <tr><td>Tổng doanh thu</td><td><?php echo number_format((float)($bookingSummary['total_amount'] ?? 0)); ?> VNĐ</td></tr>
      <tr><td>Doanh thu bình quân/đơn</td><td><?php echo number_format((float)$bookingAov); ?> VNĐ</td></tr>
      <tr>
        <td>Tỷ lệ hoàn thành / hủy</td>
        <td>
          <?php echo $totalStatus ? ($completedRate."% hoàn tất - ".$canceledRate."% hủy") : "Chưa có dữ liệu trong khoảng lọc"; ?>
        </td>
      </tr>
      <tr>
        <td>Kênh đặt</td>
        <td>
          Website <?php echo (int)($bookingChannels['user'] ?? 0); ?> |
          Tại nhà hàng <?php echo (int)($bookingChannels['walkin'] ?? 0); ?> |
          Qua điện thoại <?php echo (int)($bookingChannels['phone'] ?? 0); ?>
        </td>
      </tr>
      <tr>
        <td>Cọc đã thu / Yêu cầu / Thiếu</td>
        <td><?php echo number_format($depositStats['paid']); ?> / <?php echo number_format($depositStats['required']); ?> / <?php echo number_format($depositStats['shortage']); ?> VNĐ</td>
      </tr>
      <tr>
        <td>Khách có tài khoản / Khách lẻ</td>
        <td><?php echo (int)($customerType['registered'] ?? 0); ?> / <?php echo (int)($customerType['walkin'] ?? 0); ?></td>
      </tr>
    </table>
  </div>

  <div class="report-section">
    <h4 class="report-title">Khung giờ cao điểm (đặt bàn)</h4>
    <table class="report-table">
      <tr><th>Giờ</th><th>Số đơn</th></tr>
      <?php if (!empty($peakHours)): foreach ($peakHours as $row): ?>
        <tr><td><?php echo e($row['hour_label']); ?></td><td><?php echo (int)$row['total']; ?></td></tr>
      <?php endforeach; else: ?>
        <tr><td colspan="2">Không có dữ liệu</td></tr>
      <?php endif; ?>
    </table>
  </div>

  <div class="report-section">
    <h4 class="report-title">Khu vực/bàn được dùng nhiều</h4>
    <table class="report-table">
      <tr><th>Khu vực</th><th>Lượt</th></tr>
      <?php if (!empty($topAreas)): foreach ($topAreas as $row): ?>
        <tr><td><?php echo e($row['area']); ?></td><td><?php echo (int)$row['total']; ?></td></tr>
      <?php endforeach; else: ?>
        <tr><td colspan="2">Không có dữ liệu</td></tr>
      <?php endif; ?>
    </table>
  </div>

  <div class="report-section">
    <h4 class="report-title">Top món được đặt trước</h4>
    <table class="report-table">
      <tr><th>Món</th><th>Số suất</th></tr>
      <?php if (!empty($topPreorderDishes)): foreach ($topPreorderDishes as $row): ?>
        <tr><td><?php echo e($row['tenmonan']); ?></td><td><?php echo (int)$row['total']; ?></td></tr>
      <?php endforeach; else: ?>
        <tr><td colspan="2">Không có dữ liệu</td></tr>
      <?php endif; ?>
    </table>
  </div>

  <p class="muted">Ghi chú: Báo cáo dựa trên bộ lọc thời gian hiện tại.</p>
</div>

<script>
  // Đồng bộ ngày theo tháng/năm
  const daySelect = document.getElementById('filter-day');
  const monthSelect = document.getElementById('filter-month');
  const yearSelect = document.getElementById('filter-year');

  function getDaysInMonth(month, year) {
    if (!month) return 31;
    const safeYear = year || new Date().getFullYear();
    return new Date(safeYear, month, 0).getDate();
  }

  function renderDayOptions() {
    if (!daySelect || !monthSelect || !yearSelect) return;
    const currentSelection = daySelect.value;
    const month = parseInt(monthSelect.value, 10);
    const year = parseInt(yearSelect.value, 10);
    const totalDays = getDaysInMonth(month, year);

    daySelect.innerHTML = '';
    daySelect.add(new Option('Tất cả', ''));
    for (let d = 1; d <= totalDays; d++) daySelect.add(new Option(d, d));

    if (currentSelection && parseInt(currentSelection, 10) <= totalDays) daySelect.value = currentSelection;
    else daySelect.value = '';
  }

  monthSelect?.addEventListener('change', renderDayOptions);
  yearSelect?.addEventListener('change', renderDayOptions);
  renderDayOptions();

  const fmtVND = new Intl.NumberFormat('vi-VN');

  // ===== Auto color helper (mỗi cột 1 màu) =====
  function genColors(n, opts = {}) {
    const { s = 72, l = 52, a = 0.85, start = 210 } = opts;
    const colors = [];
    const step = 360 / Math.max(1, n);
    for (let i = 0; i < n; i++) {
      const h = Math.round((start + i * step) % 360);
      colors.push(`hsla(${h}, ${s}%, ${l}%, ${a})`);
    }
    return colors;
  }

  // ===== Revenue: Combo chart (Orders bar + Revenue line) =====
  const trend = <?php echo json_encode($revenuePoints, JSON_UNESCAPED_UNICODE); ?>;
  const revOrdersCanvas = document.getElementById('revOrdersChart');
  if (revOrdersCanvas && trend?.length) {
    new Chart(revOrdersCanvas.getContext('2d'), {
      data: {
        labels: trend.map(x => x.label),
        datasets: [
          {
            type: 'bar',
            label: 'Số đơn',
            data: trend.map(x => Number(x.orders || 0)),
            yAxisID: 'yOrders',
            borderRadius: 10
          },
          {
            type: 'line',
            label: 'Doanh thu',
            data: trend.map(x => Number(x.revenue || 0)),
            yAxisID: 'yRevenue',
            tension: 0.35,
            fill: true,
            pointRadius: 2,
            pointHoverRadius: 5
          }
        ]
      },
      options: {
        responsive: true,
        interaction: { mode: 'index', intersect: false },
        plugins: {
          legend: { position: 'top' },
          tooltip: {
            callbacks: {
              label: (ctx) => {
                const v = ctx.parsed.y;
                if (ctx.dataset.yAxisID === 'yRevenue') return ` Doanh thu: ${fmtVND.format(v)}đ`;
                return ` Số đơn: ${fmtVND.format(v)}`;
              }
            }
          }
        },
        scales: {
          yRevenue: { position: 'left', beginAtZero: true, ticks: { callback: v => fmtVND.format(v) + 'đ' } },
          yOrders:  { position: 'right', beginAtZero: true, grid: { drawOnChartArea: false } }
        }
      }
    });
  }

  // ===== Top products (mỗi món 1 màu) =====
  const prodData = <?php echo json_encode($topProducts, JSON_UNESCAPED_UNICODE); ?>;
  const prodCanvas = document.getElementById('productChart');
  if (prodCanvas && prodData?.length) {
    const colors = genColors(prodData.length, { start: 25 });
    new Chart(prodCanvas.getContext('2d'), {
      type: 'bar',
      data: {
        labels: prodData.map(i => i.tenmonan),
        datasets: [{
          label: 'Doanh thu món ăn',
          data: prodData.map(i => Number(i.total)),
          backgroundColor: colors,
          borderRadius: 10
        }]
      },
      options: {
        responsive: true,
        plugins: {
          legend: { display: false },
          tooltip: { callbacks: { label: (ctx) => ` ${fmtVND.format(ctx.parsed.y)}đ` } }
        },
        scales: { y: { beginAtZero: true, ticks: { callback: v => fmtVND.format(v) + 'đ' } } }
      }
    });
  }

  // ===== Top customers (mỗi khách 1 màu) =====
  const custData = <?php echo json_encode($topCustomers, JSON_UNESCAPED_UNICODE); ?>;
  const custCanvas = document.getElementById('customerChart');
  if (custCanvas && custData?.length) {
    const colors = genColors(custData.length, { start: 280 });
    new Chart(custCanvas.getContext('2d'), {
      type: 'bar',
      data: {
        labels: custData.map(i => i.tenKH),
        datasets: [{
          label: 'Doanh thu',
          data: custData.map(i => Number(i.total)),
          backgroundColor: colors,
          borderRadius: 10
        }]
      },
      options: {
        responsive: true,
        plugins: { legend: { display: false }, tooltip: { callbacks: { label: (ctx) => ` ${fmtVND.format(ctx.parsed.x)}đ` } } },
        indexAxis: 'y',
        scales: { x: { ticks: { callback: v => fmtVND.format(v) + 'đ' } } }
      }
    });
  }

  // ===== Channel breakdown (Order) =====
  const channelData = <?php echo json_encode($orderChannels, JSON_UNESCAPED_UNICODE); ?>;
  const channelCanvas = document.getElementById('channelChart');
  if (channelCanvas) {
    const labels = ['Online/Web', 'Tại quầy', 'Điện thoại', 'Khác'];
    const values = channelData
      ? [Number(channelData.online||0), Number(channelData.walkin||0), Number(channelData.phone||0), Number(channelData.other||0)]
      : [0,0,0,0];

    new Chart(channelCanvas.getContext('2d'), {
      type: 'doughnut',
      data: { labels, datasets: [{ data: values }] },
      options: { responsive: true, plugins: { legend: { position: 'bottom' } }, cutout: '65%' }
    });
  }

  // ===== Drivers: hourly =====
  const hourly = <?php echo json_encode($hourlySales, JSON_UNESCAPED_UNICODE); ?>;
  const hourlyCanvas = document.getElementById('hourlyChart');
  if (hourlyCanvas && hourly?.length) {
    new Chart(hourlyCanvas.getContext('2d'), {
      data: {
        labels: hourly.map(x => `${x.hr}:00`),
        datasets: [
          { type:'bar', label:'Số đơn', data: hourly.map(x => Number(x.orders||0)), borderRadius: 10 },
          { type:'line', label:'Doanh thu', data: hourly.map(x => Number(x.revenue||0)), tension: 0.35, yAxisID:'y2', pointRadius: 2 }
        ]
      },
      options: {
        responsive: true,
        interaction: { mode: 'index', intersect: false },
        plugins: { legend: { position: 'bottom' } },
        scales: {
          y: { beginAtZero: true },
          y2: { position:'right', beginAtZero:true, grid:{ drawOnChartArea:false }, ticks:{ callback:v=>fmtVND.format(v)+'đ' } }
        }
      }
    });
  }

  // ===== Drivers: weekday =====
  const weekday = <?php echo json_encode($weekdaySales, JSON_UNESCAPED_UNICODE); ?>;
  const weekdayCanvas = document.getElementById('weekdayChart');
  if (weekdayCanvas && weekday?.length) {
    const mapDow = {1:'CN',2:'T2',3:'T3',4:'T4',5:'T5',6:'T6',7:'T7'};
    new Chart(weekdayCanvas.getContext('2d'), {
      type: 'bar',
      data: {
        labels: weekday.map(x => mapDow[x.dow] || x.dow),
        datasets: [{
          label:'Doanh thu',
          data: weekday.map(x => Number(x.revenue||0)),
          backgroundColor: genColors(weekday.length, { start: 150 }),
          borderRadius: 10
        }]
      },
      options: {
        responsive: true,
        plugins: { legend: { display:false }, tooltip: { callbacks: { label: (ctx) => ` ${fmtVND.format(ctx.parsed.y)}đ` } } },
        scales: { y: { beginAtZero:true, ticks:{ callback:v=>fmtVND.format(v)+'đ' } } }
      }
    });
  }

  // ===== Booking charts =====
  const bookingStatus = <?php echo json_encode($bookingStatus, JSON_UNESCAPED_UNICODE); ?>;
  const bs = document.getElementById('bookingStatusChart');
  if (bs && bookingStatus) {
    new Chart(bs.getContext('2d'), {
      type:'doughnut',
      data:{ labels:['confirmed','completed','canceled','pending'], datasets:[{ data:[
        bookingStatus.confirmed||0, bookingStatus.completed||0, bookingStatus.canceled||0, bookingStatus.pending||0
      ]}]},
      options:{ plugins:{ legend:{ position:'bottom' } }, cutout:'65%' }
    });
  }

  const bkChanLabels = <?php echo json_encode($bookingChannelChartLabels, JSON_UNESCAPED_UNICODE); ?>;
  const bkChanValues = <?php echo json_encode($bookingChannelChartValues, JSON_UNESCAPED_UNICODE); ?>;
  const bc = document.getElementById('bookingChannelChart');
  if (bc && bkChanLabels && bkChanValues) {
    new Chart(bc.getContext('2d'), {
      type:'doughnut',
      data:{ labels: bkChanLabels, datasets:[{ data: bkChanValues }]},
      options:{ plugins:{ legend:{ position:'bottom' } }, cutout:'65%' }
    });
  }

  const dep = <?php echo json_encode($depositStats, JSON_UNESCAPED_UNICODE); ?>;
  const dg = document.getElementById('depositGauge');
  if (dg && dep) {
    const required = Number(dep.required||0);
    const paid = Number(dep.paid||0);
    const missing = Math.max(required - paid, 0);
    new Chart(dg.getContext('2d'), {
      type:'doughnut',
      data:{ labels:['Đã thu','Còn thiếu'], datasets:[{ data:[paid, missing] }]},
      options:{
        cutout:'75%',
        plugins:{
          legend:{ position:'bottom' },
          tooltip:{ callbacks:{ label:(ctx)=>` ${ctx.label}: ${fmtVND.format(ctx.parsed)}đ` } }
        }
      }
    });
  }

  const peakHours = <?php echo json_encode($peakHours, JSON_UNESCAPED_UNICODE); ?>;
  const ph = document.getElementById('peakHourChart');
  if (ph && peakHours?.length) {
    new Chart(ph.getContext('2d'), {
      type:'bar',
      data:{
        labels: peakHours.map(x => x.hour_label),
        datasets:[{ label:'Số đơn', data: peakHours.map(x => Number(x.total||0)), backgroundColor: genColors(peakHours.length, { start: 10 }), borderRadius: 10 }]
      },
      options:{ responsive:true, plugins:{ legend:{ display:false } }, scales:{ y:{ beginAtZero:true } } }
    });
  }

  const topAreas = <?php echo json_encode($topAreas, JSON_UNESCAPED_UNICODE); ?>;
  const ta = document.getElementById('topAreaChart');
  if (ta && topAreas?.length) {
    const colors = genColors(topAreas.length, { start: 190 });
    new Chart(ta.getContext('2d'), {
      type:'bar',
      data:{
        labels: topAreas.map(x => x.area),
        datasets:[{ label:'Lượt', data: topAreas.map(x => Number(x.total||0)), backgroundColor: colors, borderRadius: 10 }]
      },
      options:{ responsive:true, plugins:{ legend:{ display:false } }, indexAxis:'y', scales:{ x:{ beginAtZero:true } } }
    });
  }

  const preorder = <?php echo json_encode($topPreorderDishes, JSON_UNESCAPED_UNICODE); ?>;
  const pd = document.getElementById('preorderDishChart');
  if (pd && preorder?.length) {
    const colors = genColors(preorder.length, { start: 330 });
    new Chart(pd.getContext('2d'), {
      type:'bar',
      data:{
        labels: preorder.map(x => x.tenmonan),
        datasets:[{ label:'Số suất', data: preorder.map(x => Number(x.total||0)), backgroundColor: colors, borderRadius: 10 }]
      },
      options:{ responsive:true, plugins:{ legend:{ display:false } }, scales:{ y:{ beginAtZero:true } } }
    });
  }

  // ===== Export PDF (multi-page) =====
  document.getElementById('exportReport')?.addEventListener('click', async () => {
    const { jsPDF } = window.jspdf || {};
    const reportEl = document.getElementById('reportPdfContent');
    if (!jsPDF || !reportEl) return;

    reportEl.style.display = 'block';
    const canvas = await html2canvas(reportEl, { scale: 2, useCORS: true });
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

    pdf.save('bao-cao-dashboard.pdf');
    reportEl.style.display = 'none';
  });
</script>
