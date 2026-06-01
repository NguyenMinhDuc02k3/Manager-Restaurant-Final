<?php
// Admin/kaiadmin-lite-1.2.0/page/kho/dashboard_nguyenvatlieu.php

require_once __DIR__ . '/../../class/clsconnect.php';
include_once 'includes/config_permission.php';

date_default_timezone_set('Asia/Ho_Chi_Minh');

// Quyền (nếu dự án bạn có RBAC)
if (function_exists('hasPermission') && isset($permissions) && !hasPermission('xem ton kho', $permissions)) {
    echo "<script>alert('Bạn không có quyền truy cập chức năng này!'); window.location.href='index.php';</script>";
    exit();
}

function tableExists(mysqli $conn, string $table): bool {
    $sql = "SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1";
    $stmt = $conn->prepare($sql);
    $stmt->bind_param("s", $table);
    $stmt->execute();
    $stmt->store_result();
    $ok = $stmt->num_rows > 0;
    $stmt->close();
    return $ok;
}

function detectColumn(mysqli $conn, string $table, array $candidates): ?string {
    $sql = "SELECT COLUMN_NAME
            FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?
              AND COLUMN_NAME IN (" . implode(",", array_fill(0, count($candidates), "?")) . ")
            LIMIT 1";
    $types = str_repeat("s", 1 + count($candidates));
    $params = array_merge([$table], $candidates);

    $stmt = $conn->prepare($sql);
    $stmt->bind_param($types, ...$params);
    $stmt->execute();
    $res = $stmt->get_result();
    $row = $res ? $res->fetch_assoc() : null;
    $stmt->close();

    return $row ? $row['COLUMN_NAME'] : null;
}

function scalar(mysqli $conn, string $sql, string $types = "", array $params = []) {
    $stmt = $conn->prepare($sql);
    if ($types !== "") $stmt->bind_param($types, ...$params);
    $stmt->execute();
    $res = $stmt->get_result();
    $val = null;
    if ($res) {
        $row = $res->fetch_row();
        if ($row) $val = $row[0];
    }
    $stmt->close();
    return $val;
}

// ====== DATE FILTER ======
$to = isset($_GET['to']) ? $_GET['to'] : date('Y-m-d');
$from = isset($_GET['from']) ? $_GET['from'] : date('Y-m-d', strtotime('-30 days'));

$from_dt = $from . " 00:00:00";
$to_dt   = $to   . " 23:59:59";

// ====== SCHEMA DETECT ======
$has_tonkho = tableExists($conn, "tonkho");
$has_nhapkho = tableExists($conn, "nhapkho");
$has_ctnk = tableExists($conn, "chitietnhapkho");

$tk_id   = $has_tonkho ? detectColumn($conn, "tonkho", ["matonkho","MaTonKho","id","id_tonkho"]) : null;
$tk_name = $has_tonkho ? detectColumn($conn, "tonkho", ["tentonkho","tennguyenlieu","TenNguyenLieu","ten","Ten","tenvattu","TenVatTu"]) : null;
$tk_unit = $has_tonkho ? detectColumn($conn, "tonkho", ["DonViTinh","donvi","DonVi","dvt","DVT"]) : null;
$tk_qty  = $has_tonkho ? detectColumn($conn, "tonkho", ["soluong","SoLuong","soluongton","SoLuongTon","so_luong_ton","ton","Ton"]) : null;
$tk_min  = $has_tonkho ? detectColumn($conn, "tonkho", ["nguongcanhbao","NguongCanhBao","nguong","Nguong","min_qty","ton_toithieu","TonToiThieu"]) : null;

$nk_pk   = $has_nhapkho ? detectColumn($conn, "nhapkho", ["manhapkho","MaNhapKho","id","id_nhapkho"]) : null;
$nk_date = $has_nhapkho ? detectColumn($conn, "nhapkho", ["ngaynhap","NgayNhap","created_at","CreatedAt","ngaylap","NgayLap"]) : null;

$cards = [
    "total_items" => 0,
    "low_stock"   => 0,
    "out_stock"   => 0,
    "import_orders" => 0,
    "import_amount" => 0,
];

// ====== CARDS ======
if ($has_tonkho && $tk_id) {
    $cards["total_items"] = (int) scalar($conn, "SELECT COUNT(*) FROM tonkho");

    if ($tk_qty) {
        $cards["out_stock"] = (int) scalar($conn, "SELECT COUNT(*) FROM tonkho WHERE `$tk_qty` <= 0");
        if ($tk_min) {
            $cards["low_stock"] = (int) scalar(
                $conn,
                "SELECT COUNT(*) FROM tonkho WHERE `$tk_qty` > 0 AND `$tk_min` IS NOT NULL AND `$tk_qty` <= `$tk_min`"
            );
        }
    }
}

$recent_imports = [];
$top_imported = [];
$import_by_day = [];

if ($has_nhapkho && $has_ctnk && $nk_pk && $nk_date) {
    // số phiếu nhập trong range
    $cards["import_orders"] = (int) scalar(
        $conn,
        "SELECT COUNT(DISTINCT nk.`$nk_pk`)
         FROM nhapkho nk
         WHERE nk.`$nk_date` BETWEEN ? AND ?",
        "ss",
        [$from_dt, $to_dt]
    );

    // tổng tiền nhập trong range
    $cards["import_amount"] = (float) scalar(
        $conn,
        "SELECT COALESCE(SUM(ctnk.thanhtien),0)
         FROM chitietnhapkho ctnk
         JOIN nhapkho nk ON nk.`$nk_pk` = ctnk.manhapkho
         WHERE nk.`$nk_date` BETWEEN ? AND ?",
        "ss",
        [$from_dt, $to_dt]
    );

    // phiếu nhập gần đây
    $sql_recent = "
        SELECT nk.`$nk_pk` AS manhapkho,
               nk.`$nk_date` AS ngaynhap,
               COALESCE(SUM(ctnk.thanhtien),0) AS tongtien
        FROM nhapkho nk
        JOIN chitietnhapkho ctnk ON ctnk.manhapkho = nk.`$nk_pk`
        GROUP BY nk.`$nk_pk`, nk.`$nk_date`
        ORDER BY nk.`$nk_date` DESC
        LIMIT 10
    ";
    $rs = $conn->query($sql_recent);
    if ($rs) $recent_imports = $rs->fetch_all(MYSQLI_ASSOC);

    // top nguyên vật liệu nhập nhiều (theo soluongthucte) trong range
    if ($has_tonkho && $tk_id && $tk_name) {
        $sql_top = "
            SELECT tk.`$tk_id` AS matonkho,
                   tk.`$tk_name` AS ten,
                   " . ($tk_unit ? "tk.`$tk_unit` AS donvi," : "NULL AS donvi,") . "
                   COALESCE(SUM(ctnk.soluongthucte),0) AS tongsl,
                   COALESCE(SUM(ctnk.thanhtien),0) AS tongtien
            FROM chitietnhapkho ctnk
            JOIN nhapkho nk ON nk.`$nk_pk` = ctnk.manhapkho
            JOIN tonkho tk ON tk.`$tk_id` = ctnk.matonkho
            WHERE nk.`$nk_date` BETWEEN ? AND ?
            GROUP BY tk.`$tk_id`
            ORDER BY tongsl DESC
            LIMIT 8
        ";
        $stmt = $conn->prepare($sql_top);
        $stmt->bind_param("ss", $from_dt, $to_dt);
        $stmt->execute();
        $res = $stmt->get_result();
        if ($res) $top_imported = $res->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
    }

    // nhập theo ngày (chart/table)
    $sql_day = "
        SELECT DATE(nk.`$nk_date`) AS ngay,
               COALESCE(SUM(ctnk.thanhtien),0) AS tongtien
        FROM chitietnhapkho ctnk
        JOIN nhapkho nk ON nk.`$nk_pk` = ctnk.manhapkho
        WHERE nk.`$nk_date` BETWEEN ? AND ?
        GROUP BY DATE(nk.`$nk_date`)
        ORDER BY ngay ASC
    ";
    $stmt = $conn->prepare($sql_day);
    $stmt->bind_param("ss", $from_dt, $to_dt);
    $stmt->execute();
    $res = $stmt->get_result();
    if ($res) $import_by_day = $res->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
}

// danh sách sắp hết
$low_list = [];
if ($has_tonkho && $tk_id && $tk_name && $tk_qty && $tk_min) {
    $sql_low = "
        SELECT `$tk_id` AS matonkho,
               `$tk_name` AS ten,
               " . ($tk_unit ? "`$tk_unit` AS donvi," : "NULL AS donvi,") . "
               `$tk_qty` AS soluongton,
               `$tk_min` AS nguong
        FROM tonkho
        WHERE `$tk_qty` > 0 AND `$tk_qty` <= `$tk_min`
        ORDER BY (`$tk_qty` / NULLIF(`$tk_min`,0)) ASC
        LIMIT 12
    ";
    $rs = $conn->query($sql_low);
    if ($rs) $low_list = $rs->fetch_all(MYSQLI_ASSOC);
}

function vnd($n) {
    return number_format((float)$n, 0, ',', '.') . "đ";
}
?>

<div class="container-fluid">
  <div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mb-3">
    <div>
      <h4 class="mb-0">Dashboard Nguyên vật liệu</h4>
      <small class="text-muted">Tổng quan tồn kho + nhập kho (lọc theo ngày)</small>
    </div>

    <form class="d-flex gap-2 align-items-end" method="get">
      <input type="hidden" name="page" value="nvl_dashboard">
      <div>
        <label class="form-label mb-1">Từ ngày</label>
        <input class="form-control" type="date" name="from" value="<?= htmlspecialchars($from) ?>">
      </div>
      <div>
        <label class="form-label mb-1">Đến ngày</label>
        <input class="form-control" type="date" name="to" value="<?= htmlspecialchars($to) ?>">
      </div>
      <button class="btn btn-primary">Lọc</button>
      <a class="btn btn-light" href="index.php?page=nvl_dashboard">Reset</a>
    </form>
  </div>

  <?php if (!$has_tonkho): ?>
    <div class="alert alert-warning">
      Chưa thấy bảng <b>tonkho</b> trong DB 😵‍💫 (dashboard vẫn chạy phần nhập kho nếu có).
      Nếu bạn chưa có bảng tonkho thì kéo xuống dưới mình có SQL mẫu.
    </div>
  <?php endif; ?>

  <div class="row g-3 mb-3">
    <div class="col-md-3">
      <div class="card card-stats card-round">
        <div class="card-body">
          <div class="numbers">
            <p class="card-category">Tổng nguyên vật liệu</p>
            <h4 class="card-title"><?= (int)$cards["total_items"] ?></h4>
          </div>
        </div>
      </div>
    </div>

    <div class="col-md-3">
      <div class="card card-stats card-round">
        <div class="card-body">
          <div class="numbers">
            <p class="card-category">Sắp hết (<= ngưỡng)</p>
            <h4 class="card-title text-warning"><?= (int)$cards["low_stock"] ?></h4>
          </div>
        </div>
      </div>
    </div>

    <div class="col-md-3">
      <div class="card card-stats card-round">
        <div class="card-body">
          <div class="numbers">
            <p class="card-category">Hết hàng (<= 0)</p>
            <h4 class="card-title text-danger"><?= (int)$cards["out_stock"] ?></h4>
          </div>
        </div>
      </div>
    </div>

    <div class="col-md-3">
      <div class="card card-stats card-round">
        <div class="card-body">
          <div class="numbers">
            <p class="card-category">Nhập kho (<?= htmlspecialchars($from) ?> → <?= htmlspecialchars($to) ?>)</p>
            <h4 class="card-title"><?= (int)$cards["import_orders"] ?> phiếu</h4>
            <div class="text-muted small">Tổng tiền: <b><?= vnd($cards["import_amount"]) ?></b></div>
          </div>
        </div>
      </div>
    </div>
  </div>

  <div class="row g-3">
    <div class="col-lg-6">
      <div class="card card-round">
        <div class="card-header">
          <div class="card-title">Nguyên vật liệu sắp hết</div>
          <small class="text-muted">Ưu tiên những món tồn thấp so với ngưỡng</small>
        </div>
        <div class="card-body">
          <?php if (empty($low_list)): ?>
            <div class="text-muted">Chưa có dữ liệu cảnh báo (hoặc thiếu cột số lượng/ngưỡng).</div>
          <?php else: ?>
            <div class="table-responsive">
              <table class="table table-hover align-middle">
                <thead>
                  <tr>
                    <th>#</th>
                    <th>Tên</th>
                    <th>ĐVT</th>
                    <th class="text-end">Tồn</th>
                    <th class="text-end">Ngưỡng</th>
                  </tr>
                </thead>
                <tbody>
                  <?php foreach ($low_list as $i => $it): ?>
                    <tr>
                      <td><?= $i+1 ?></td>
                      <td><?= htmlspecialchars($it['ten']) ?></td>
                      <td><?= htmlspecialchars($it['donvi'] ?? '-') ?></td>
                      <td class="text-end"><span class="badge bg-warning text-dark"><?= rtrim(rtrim((string)$it['soluongton'], '0'), '.') ?></span></td>
                      <td class="text-end"><?= rtrim(rtrim((string)$it['nguong'], '0'), '.') ?></td>
                    </tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
            </div>
          <?php endif; ?>
        </div>
      </div>
    </div>

    <div class="col-lg-6">
      <div class="card card-round">
        <div class="card-header">
          <div class="card-title">Top nguyên vật liệu nhập nhiều</div>
          <small class="text-muted">Theo tổng <b>số lượng thực tế</b> trong khoảng lọc</small>
        </div>
        <div class="card-body">
          <?php if (empty($top_imported)): ?>
            <div class="text-muted">Chưa có dữ liệu top (cần bảng nhapkho + chitietnhapkho + tonkho).</div>
          <?php else: ?>
            <div class="table-responsive">
              <table class="table table-hover align-middle">
                <thead>
                  <tr>
                    <th>#</th>
                    <th>Tên</th>
                    <th>ĐVT</th>
                    <th class="text-end">SL nhập</th>
                    <th class="text-end">Tổng tiền</th>
                  </tr>
                </thead>
                <tbody>
                  <?php foreach ($top_imported as $i => $it): ?>
                    <tr>
                      <td><?= $i+1 ?></td>
                      <td><?= htmlspecialchars($it['ten']) ?></td>
                      <td><?= htmlspecialchars($it['donvi'] ?? '-') ?></td>
                      <td class="text-end"><?= rtrim(rtrim((string)$it['tongsl'], '0'), '.') ?></td>
                      <td class="text-end"><b><?= vnd($it['tongtien']) ?></b></td>
                    </tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
            </div>
          <?php endif; ?>
        </div>
      </div>
    </div>

    <div class="col-lg-7">
      <div class="card card-round">
        <div class="card-header">
          <div class="card-title">Nhập kho theo ngày</div>
        </div>
        <div class="card-body">
          <?php if (empty($import_by_day)): ?>
            <div class="text-muted">Chưa có dữ liệu theo ngày (thiếu cột ngày nhập trong nhapkho).</div>
          <?php else: ?>
            <div class="table-responsive">
              <table class="table table-striped align-middle">
                <thead>
                  <tr>
                    <th>Ngày</th>
                    <th class="text-end">Tổng tiền nhập</th>
                  </tr>
                </thead>
                <tbody>
                  <?php foreach ($import_by_day as $it): ?>
                    <tr>
                      <td><?= htmlspecialchars($it['ngay']) ?></td>
                      <td class="text-end"><?= vnd($it['tongtien']) ?></td>
                    </tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
            </div>
          <?php endif; ?>
        </div>
      </div>
    </div>

    <div class="col-lg-5">
      <div class="card card-round">
        <div class="card-header">
          <div class="card-title">Phiếu nhập kho gần đây</div>
        </div>
        <div class="card-body">
          <?php if (empty($recent_imports)): ?>
            <div class="text-muted">Chưa có dữ liệu phiếu nhập.</div>
          <?php else: ?>
            <div class="table-responsive">
              <table class="table table-hover align-middle">
                <thead>
                  <tr>
                    <th>Mã phiếu</th>
                    <th>Ngày</th>
                    <th class="text-end">Tổng</th>
                  </tr>
                </thead>
                <tbody>
                  <?php foreach ($recent_imports as $it): ?>
                    <tr>
                      <td>#<?= htmlspecialchars($it['manhapkho']) ?></td>
                      <td><?= htmlspecialchars($it['ngaynhap']) ?></td>
                      <td class="text-end"><b><?= vnd($it['tongtien']) ?></b></td>
                    </tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
            </div>
          <?php endif; ?>
        </div>
      </div>
    </div>
  </div>

  

</div>
