<?php
// Dashboard đặt bàn (refactor xịn hơn)
require_once 'class/clsconnect.php';
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

$db   = new connect_db();
$conn = $db->getConnection();
mysqli_set_charset($conn, 'utf8mb4');

function e($str): string {
    return htmlspecialchars((string)$str, ENT_QUOTES, 'UTF-8');
}

function parseIntInRange($val, int $min, int $max): ?int {
    if ($val === null || $val === '') return null;
    if (!is_numeric($val)) return null;
    $v = (int)$val;
    if ($v < $min || $v > $max) return null;
    return $v;
}

function parseDateYmd(?string $ymd): ?DateTime {
    if (!$ymd) return null;
    $dt = DateTime::createFromFormat('Y-m-d', $ymd);
    if (!$dt) return null;
    // ensure strict match
    if ($dt->format('Y-m-d') !== $ymd) return null;
    return $dt;
}

function stmtFetchAll(mysqli $conn, string $sql, string $types = '', array $params = []): array {
    $stmt = $conn->prepare($sql);
    if ($types !== '') {
        // bind_param cần pass-by-reference
        $bind = [];
        $bind[] = $types;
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

date_default_timezone_set('Asia/Ho_Chi_Minh');

// ====== Filters ======
$selectedDay   = parseIntInRange($_GET['day'] ?? null, 1, 31);
$selectedMonth = parseIntInRange($_GET['month'] ?? null, 1, 12);
$selectedYear  = parseIntInRange($_GET['year'] ?? null, 1970, 2100);

$fromRaw = $_GET['from'] ?? null;
$toRaw   = $_GET['to'] ?? null;

$fromDt = parseDateYmd(is_string($fromRaw) ? $fromRaw : null);
$toDt   = parseDateYmd(is_string($toRaw) ? $toRaw : null);

// preset nhanh
$preset = $_GET['preset'] ?? null;
if (is_string($preset) && $preset !== '') {
    $today = new DateTime('today');
    if ($preset === 'today') {
        $fromDt = clone $today;
        $toDt   = clone $today;
    } elseif ($preset === 'tomorrow') {
        $fromDt = (clone $today)->modify('+1 day');
        $toDt   = (clone $today)->modify('+1 day');
    } elseif ($preset === 'this_week') {
        // Mon..Sun
        $fromDt = (clone $today)->modify('monday this week');
        $toDt   = (clone $fromDt)->modify('sunday this week');
    } elseif ($preset === 'this_month') {
        $fromDt = new DateTime(date('Y-m-01'));
        $toDt   = (clone $fromDt)->modify('last day of this month');
    }
}

// Build WHERE (an toàn + reuse)
$where = [];
$types = '';
$params = [];

// Base trạng thái
$where[] = "db.TrangThai IN (?, ?)";
$types  .= "ss";
$params[] = "confirmed";
$params[] = "completed";

// Ưu tiên lọc from/to nếu có (xịn + dễ dùng)
$filterNote = [];
if ($fromDt || $toDt) {
    if ($fromDt && !$toDt) $toDt = clone $fromDt; // nếu chỉ chọn from => coi như 1 ngày

    if (!$fromDt && $toDt) {
        // chỉ có to => lọc tới hết ngày đó
        $fromDt = (clone $toDt); // set from = to để note, còn SQL dùng " < endExclusive"
    }

    $start = (clone $fromDt)->setTime(0, 0, 0)->format('Y-m-d H:i:s');
    $endExclusive = (clone $toDt)->setTime(0, 0, 0)->modify('+1 day')->format('Y-m-d H:i:s');

    $where[] = "db.NgayDatBan >= ? AND db.NgayDatBan < ?";
    $types  .= "ss";
    $params[] = $start;
    $params[] = $endExclusive;

    $filterNote[] = "Từ <b>" . e($fromDt->format('d/m/Y')) . "</b> đến <b>" . e($toDt->format('d/m/Y')) . "</b>";
} else {
    // fallback theo day/month/year như cũ (nhưng bind param)
    if ($selectedYear) {
        $where[] = "YEAR(db.NgayDatBan) = ?";
        $types  .= "i";
        $params[] = $selectedYear;
        $filterNote[] = "Năm <b>" . e($selectedYear) . "</b>";
    }
    if ($selectedMonth) {
        $where[] = "MONTH(db.NgayDatBan) = ?";
        $types  .= "i";
        $params[] = $selectedMonth;
        $filterNote[] = "Tháng <b>" . e($selectedMonth) . "</b>";
    }
    if ($selectedDay) {
        $where[] = "DAY(db.NgayDatBan) = ?";
        $types  .= "i";
        $params[] = $selectedDay;
        $filterNote[] = "Ngày <b>" . e($selectedDay) . "</b>";
    }
}

$conditions = implode(' AND ', $where);

// ====== Summary ======
$summary = stmtFetchOne($conn, "
    SELECT
        COUNT(*) AS total_bookings,
        COALESCE(SUM(db.SoLuongKhach), 0) AS total_guests
    FROM datban db
    WHERE $conditions
", $types, $params);

$totalBookings = (int)($summary['total_bookings'] ?? 0);
$totalGuests   = (int)($summary['total_guests'] ?? 0);
$avgGuests     = $totalBookings > 0 ? round($totalGuests / $totalBookings, 1) : 0;

// ====== Channels ======
$channelRows = stmtFetchAll($conn, "
    SELECT COALESCE(dam.booking_channel, 'user') AS channel, COUNT(*) AS total
    FROM datban db
    LEFT JOIN datban_admin_meta dam ON dam.madatban = db.madatban
    WHERE $conditions
    GROUP BY COALESCE(dam.booking_channel, 'user')
", $types, $params);

$channelMap = ['user' => 0, 'phone' => 0, 'walkin' => 0];
foreach ($channelRows as $row) {
    $key = $row['channel'] ?? 'user';
    if (!isset($channelMap[$key])) $channelMap[$key] = 0;
    $channelMap[$key] += (int)($row['total'] ?? 0);
}

// ====== Trend by hour ======
$trendPoints = stmtFetchAll($conn, "
    SELECT DATE_FORMAT(db.NgayDatBan, '%Y-%m-%d %H:00') AS label, COUNT(*) AS total
    FROM datban db
    WHERE $conditions
    GROUP BY DATE_FORMAT(db.NgayDatBan, '%Y-%m-%d %H')
    ORDER BY MIN(db.NgayDatBan)
", $types, $params);

$peak = ['label' => '-', 'total' => 0];
foreach ($trendPoints as $p) {
    $t = (int)($p['total'] ?? 0);
    if ($t > $peak['total']) $peak = ['label' => (string)($p['label'] ?? '-'), 'total' => $t];
}

// ====== Tomorrow menu (giữ logic cũ, độc lập filter dashboard) ======
$tomorrowMenu = stmtFetchAll($conn, "
    SELECT COALESCE(m.tenmonan, 'Khác') AS tenmonan, SUM(ct.SoLuong) AS total
    FROM chitietdatban ct
    JOIN datban db ON db.madatban = ct.madatban
    LEFT JOIN monan m ON m.idmonan = ct.idmonan
    WHERE DATE(db.NgayDatBan) = DATE(CURDATE() + INTERVAL 1 DAY)
      AND db.TrangThai IN ('confirmed','completed')
    GROUP BY COALESCE(m.tenmonan, 'Khác')
    ORDER BY total DESC
");
?>
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.1/dist/chart.umd.min.js"></script>

<style>
  .kpi-sub { font-size: 12px; opacity: .75; }
  .badge-soft { background: rgba(13,110,253,.08); color: #0d6efd; border: 1px solid rgba(13,110,253,.25); }
  .quick-pill { border-radius: 999px; }
  .chart-empty { text-align:center; padding: 28px 0; color: #6c757d; }
</style>

<div class="container py-4">
  <div class="d-flex flex-wrap justify-content-between align-items-center mb-3">
    <div>
      <h3 class="mb-1"><i class="fas fa-chair text-primary me-2"></i>Dashboard đặt bàn</h3>
      <p class="text-muted mb-0">Theo dõi kênh đặt bàn, khách sẽ tiếp đón và món chuẩn bị.</p>
    </div>
    <div class="d-flex gap-2">
      <a class="btn btn-outline-primary" href="index.php?page=quanly"><i class="fas fa-chart-line me-1"></i>Doanh thu</a>
      <a class="btn btn-primary" href="index.php?page=quanly_datban"><i class="fas fa-chair me-1"></i>Đặt bàn</a>
    </div>
  </div>

  <div class="card card-round mb-3">
    <div class="card-header">
      <div class="card-head-row">
        <div class="card-title">Bộ lọc thời gian</div>
      </div>
    </div>
    <div class="card-body">
      <div class="d-flex flex-wrap gap-2 mb-3">
        <?php
          // Build preset links (giữ page=quanly_datban)
          $base = "index.php?page=quanly_datban";
        ?>
        <a class="btn btn-outline-secondary btn-sm quick-pill" href="<?php echo e($base . "&preset=today"); ?>">
          <i class="fas fa-bolt me-1"></i>Hôm nay
        </a>
        <a class="btn btn-outline-secondary btn-sm quick-pill" href="<?php echo e($base . "&preset=tomorrow"); ?>">
          Ngày mai
        </a>
        <a class="btn btn-outline-secondary btn-sm quick-pill" href="<?php echo e($base . "&preset=this_week"); ?>">
          Tuần này
        </a>
        <a class="btn btn-outline-secondary btn-sm quick-pill" href="<?php echo e($base . "&preset=this_month"); ?>">
          Tháng này
        </a>
        <a class="btn btn-outline-danger btn-sm quick-pill" href="<?php echo e($base); ?>">
          Xóa lọc
        </a>
      </div>

      <form class="row g-2 align-items-end" method="get" action="index.php">
        <input type="hidden" name="page" value="quanly_datban" />

        <div class="col-12">
          <div class="small text-muted mb-2">
            Tip: Lọc <b>from/to</b> là “xịn” nhất. Day/Month/Year là fallback cho kiểu lọc cũ.
          </div>
        </div>

        <div class="col-sm-6 col-lg-3">
          <label class="form-label mb-1">Từ ngày</label>
          <input type="date" class="form-control" name="from" value="<?php echo e($fromDt ? $fromDt->format('Y-m-d') : ''); ?>">
        </div>
        <div class="col-sm-6 col-lg-3">
          <label class="form-label mb-1">Đến ngày</label>
          <input type="date" class="form-control" name="to" value="<?php echo e($toDt ? $toDt->format('Y-m-d') : ''); ?>">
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
          <button type="submit" class="btn btn-primary w-100">
            <i class="fas fa-filter me-1"></i>Lọc
          </button>
        </div>

        <div class="col-sm-4 col-md-3 col-lg-3">
          <?php if (!empty($filterNote)): ?>
            <div class="mt-2 mt-lg-0">
              <span class="badge badge-soft">
                <i class="fas fa-sliders-h me-1"></i>
                <?php echo implode(' • ', $filterNote); ?>
              </span>
            </div>
          <?php else: ?>
            <div class="mt-2 mt-lg-0 text-muted small">
              Đang xem: <b>Tất cả thời gian</b> (chỉ tính confirmed/completed)
            </div>
          <?php endif; ?>
        </div>
      </form>
    </div>
  </div>

  <div class="row g-3 mb-3">
    <div class="col-sm-6 col-lg-3">
      <div class="card card-stats card-round">
        <div class="card-body">
          <div class="row align-items-center">
            <div class="col-icon">
              <div class="icon-big text-center icon-primary bubble-shadow-small">
                <i class="fas fa-calendar-check"></i>
              </div>
            </div>
            <div class="col col-stats ms-3 ms-sm-0">
              <div class="numbers">
                <p class="card-category mb-1">Tổng đơn đặt bàn</p>
                <h4 class="card-title mb-0"><?php echo number_format($totalBookings); ?></h4>
                <div class="kpi-sub">Confirmed/Completed</div>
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
              <div class="icon-big text-center icon-success bubble-shadow-small">
                <i class="fas fa-users"></i>
              </div>
            </div>
            <div class="col col-stats ms-3 ms-sm-0">
              <div class="numbers">
                <p class="card-category mb-1">Tổng khách</p>
                <h4 class="card-title mb-0"><?php echo number_format($totalGuests); ?></h4>
                <div class="kpi-sub">TB: <?php echo e($avgGuests); ?> khách/đơn</div>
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
              <div class="icon-big text-center icon-info bubble-shadow-small">
                <i class="fas fa-mobile-alt"></i>
              </div>
            </div>
            <div class="col col-stats ms-3 ms-sm-0">
              <div class="numbers">
                <p class="card-category mb-1">Qua điện thoại</p>
                <h4 class="card-title mb-0"><?php echo number_format($channelMap['phone']); ?></h4>
                <div class="kpi-sub">Kênh Phone</div>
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
              <div class="icon-big text-center icon-warning bubble-shadow-small">
                <i class="fas fa-clock"></i>
              </div>
            </div>
            <div class="col col-stats ms-3 ms-sm-0">
              <div class="numbers">
                <p class="card-category mb-1">Giờ cao điểm</p>
                <h4 class="card-title mb-0"><?php echo e($peak['label']); ?></h4>
                <div class="kpi-sub"><?php echo e((int)$peak['total']); ?> đơn</div>
              </div>
            </div>
          </div>
        </div>
      </div>
    </div>

  </div>

  <div class="row g-3">
    <div class="col-lg-8">
      <div class="card card-round">
        <div class="card-header">
          <div class="card-head-row">
            <div class="card-title">Số đơn đặt bàn theo giờ</div>
          </div>
        </div>
        <div class="card-body">
          <?php if (empty($trendPoints)): ?>
            <div class="chart-empty">
              <i class="fas fa-inbox mb-2"></i><br/>
              Không có dữ liệu theo filter hiện tại.
            </div>
          <?php else: ?>
            <div class="chart-container" style="min-height: 360px;">
              <canvas id="bookingTrendChart"></canvas>
            </div>
          <?php endif; ?>
        </div>
      </div>
    </div>

    <div class="col-lg-4">
      <div class="card card-round mb-3">
        <div class="card-header">
          <div class="card-head-row">
            <div class="card-title">Tỉ lệ kênh đặt</div>
          </div>
        </div>
        <div class="card-body">
          <div class="chart-container" style="min-height: 220px;">
            <canvas id="channelChart"></canvas>
          </div>
        </div>
      </div>

      <div class="card card-round">
        <div class="card-header">
          <div class="card-head-row">
            <div class="card-title">Món chuẩn bị cho ngày mai</div>
          </div>
        </div>
        <div class="card-body">
          <p class="text-muted small mb-2">Dựa trên <code>chitietdatban</code> của lịch đặt bàn ngày mai.</p>

          <?php if (empty($tomorrowMenu)): ?>
            <div class="chart-empty">
              Chưa có lịch đặt bàn ngày mai nên chưa có món cần chuẩn bị.
            </div>
          <?php else: ?>
            <div class="chart-container" style="min-height: 280px;">
              <canvas id="tomorrowMenuChart"></canvas>
            </div>

            <div class="mt-3">
              <div class="small text-muted mb-2"><i class="fas fa-list me-1"></i>Top món</div>
              <div class="table-responsive">
                <table class="table table-sm align-middle mb-0">
                  <thead>
                    <tr>
                      <th>Món</th>
                      <th class="text-end">SL</th>
                    </tr>
                  </thead>
                  <tbody>
                    <?php foreach (array_slice($tomorrowMenu, 0, 6) as $r): ?>
                      <tr>
                        <td><?php echo e($r['tenmonan'] ?? ''); ?></td>
                        <td class="text-end"><?php echo number_format((int)($r['total'] ?? 0)); ?></td>
                      </tr>
                    <?php endforeach; ?>
                  </tbody>
                </table>
              </div>
            </div>
          <?php endif; ?>
        </div>
      </div>
    </div>
  </div>
</div>

<script>
  // Đồng bộ ngày theo tháng/năm (fallback select)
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

  // Data
  const trendData = <?php echo json_encode($trendPoints, JSON_UNESCAPED_UNICODE); ?>;
  const channelMap = <?php echo json_encode($channelMap, JSON_UNESCAPED_UNICODE); ?>;
  const tomorrowData = <?php echo json_encode($tomorrowMenu, JSON_UNESCAPED_UNICODE); ?>;

  // Trend chart
  const trendCanvas = document.getElementById('bookingTrendChart');
  if (trendCanvas && trendData?.length) {
    const labels = trendData.map(i => i.label);
    const values = trendData.map(i => Number(i.total));

    new Chart(trendCanvas.getContext('2d'), {
      type: 'line',
      data: {
        labels,
        datasets: [{
          label: 'Số đơn',
          data: values,
          borderColor: '#0d6efd',
          backgroundColor: 'rgba(13,110,253,.12)',
          fill: true,
          tension: 0.35,
          pointRadius: 3,
          pointHoverRadius: 5
        }]
      },
      options: {
        responsive: true,
        plugins: {
          legend: { position: 'top' },
          tooltip: {
            callbacks: {
              title: (items) => items?.[0]?.label ? `Giờ: ${items[0].label}` : '',
              label: (ctx) => ` ${ctx.formattedValue} đơn`
            }
          }
        },
        scales: {
          y: { beginAtZero: true, ticks: { precision: 0 } },
          x: { ticks: { maxRotation: 0, autoSkip: true, maxTicksLimit: 10 } }
        }
      }
    });
  }

  // Channel doughnut
  const channelCanvas = document.getElementById('channelChart');
  if (channelCanvas) {
    const labels = ['Website', 'Điện thoại', 'Tại nhà hàng'];
    const values = [
      Number(channelMap?.user || 0),
      Number(channelMap?.phone || 0),
      Number(channelMap?.walkin || 0)
    ];

    new Chart(channelCanvas.getContext('2d'), {
      type: 'doughnut',
      data: {
        labels,
        datasets: [{
          data: values,
          backgroundColor: ['#20c997', '#0dcaf0', '#ffc107']
        }]
      },
      options: {
        responsive: true,
        cutout: '62%',
        plugins: {
          legend: { position: 'bottom' },
          tooltip: {
            callbacks: {
              label: (ctx) => ` ${ctx.label}: ${ctx.formattedValue} đơn`
            }
          }
        }
      }
    });
  }

  // Tomorrow menu bar
  const menuCanvas = document.getElementById('tomorrowMenuChart');
  if (menuCanvas && tomorrowData?.length) {
    new Chart(menuCanvas.getContext('2d'), {
      type: 'bar',
      data: {
        labels: tomorrowData.map(i => i.tenmonan),
        datasets: [{
          label: 'Số lượng món',
          data: tomorrowData.map(i => Number(i.total)),
          backgroundColor: '#fd7e14'
        }]
      },
      options: {
        responsive: true,
        plugins: { legend: { display: false } },
        scales: { y: { beginAtZero: true, ticks: { precision: 0 } } }
      }
    });
  }
</script>
