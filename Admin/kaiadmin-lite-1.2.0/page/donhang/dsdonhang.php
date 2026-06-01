<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

date_default_timezone_set('Asia/Ho_Chi_Minh');

require_once __DIR__ . '/../../class/clsconnect.php';
require_once __DIR__ . '/../../class/clsDonHang.php';
require_once __DIR__ . '/../../includes/config_permission.php';

if (!hasPermission('xem don hang', $permissions)) {
    echo "<div class='container py-5'><div class='alert alert-danger'>Bạn không có quyền xem danh sách đơn hàng.</div></div>";
    exit;
}

$redirecting = false;
// Nếu bấm "Mở đơn mới" từ danh sách: xóa flow cũ để chọn bàn lại
if (isset($_GET['start_new_order']) && $_GET['start_new_order'] === '1') {
    unset($_SESSION['open_table_flow']);
    $redirecting = true;
    if (!headers_sent()) {
        header('Location: index.php?page=moBan');
    } else {
        echo '<script>window.location.href="index.php?page=moBan";</script>';
    }
    exit;
}

$db = isset($GLOBALS['admin_db']) && $GLOBALS['admin_db'] instanceof connect_db
    ? $GLOBALS['admin_db']
    : new connect_db();
$conn = $db->getConnection();

mysqli_set_charset($conn, 'utf8mb4');

$statusMap = [
    clsDonHang::ORDER_STATUS_OPEN => 'Đang phục vụ',
    clsDonHang::ORDER_STATUS_PENDING_PAYMENT => 'Chờ thanh toán',
    clsDonHang::ORDER_STATUS_DONE => 'Hoàn thành',
    clsDonHang::ORDER_STATUS_CANCELLED => 'Đã hủy'
];

$statusBadges = [
    clsDonHang::ORDER_STATUS_OPEN => 'bg-warning text-dark',
    clsDonHang::ORDER_STATUS_PENDING_PAYMENT => 'bg-info text-dark',
    clsDonHang::ORDER_STATUS_DONE => 'bg-success',
    clsDonHang::ORDER_STATUS_CANCELLED => 'bg-secondary'
];

$filterableStatuses = [
    clsDonHang::ORDER_STATUS_OPEN,
    clsDonHang::ORDER_STATUS_DONE,
];
$allowedFilters = array_merge(['all', 'new_orders'], $filterableStatuses);
$filter = isset($_GET['trangthai']) ? trim((string)$_GET['trangthai']) : 'all';
if (!in_array($filter, $allowedFilters, true)) {
    $filter = 'all';
}

// Date filter: allow 'date' param in format YYYY-MM-DD, or 'all' to disable
$date = isset($_GET['date']) ? trim((string)$_GET['date']) : '';
if ($date === 'all') {
    $date = '';
} elseif ($date !== '') {
    $d = DateTime::createFromFormat('Y-m-d', $date);
    if (!$d || $d->format('Y-m-d') !== $date) {
        $date = '';
    }
}

$deleteMessage = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_idDH'])) {
    if (!hasPermission('xoa don hang', $permissions)) {
        $deleteMessage = ['type' => 'danger', 'text' => 'Bạn không có quyền xóa đơn hàng.'];
    } else {
        $deleteId = (int)$_POST['delete_idDH'];
        if ($deleteId > 0) {
            $orderRow = $db->xuatdulieu_prepared(
                "SELECT TrangThai, idban FROM donhang WHERE idDH = ? LIMIT 1",
                [$deleteId]
            );
            if (!empty($orderRow)) {
                $orderStatus = $orderRow[0]['TrangThai'];
                $orderTableId = isset($orderRow[0]['idban']) ? (int)$orderRow[0]['idban'] : 0;
                // Thu thập tất cả id bàn liên quan (cột idban + danh sách table_ids trong meta)
                $tableIdsToRelease = [];
                if ($orderTableId > 0) {
                    $tableIdsToRelease[] = $orderTableId;
                }
                $metaRows = $db->xuatdulieu_prepared(
                    "SELECT table_ids FROM donhang_admin_meta WHERE idDH = ? LIMIT 1",
                    [$deleteId]
                );
                if (!empty($metaRows) && !empty($metaRows[0]['table_ids'])) {
                    $decodedTables = json_decode($metaRows[0]['table_ids'], true);
                    if (is_array($decodedTables)) {
                        foreach ($decodedTables as $tid) {
                            $tid = (int)$tid;
                            if ($tid > 0) {
                                $tableIdsToRelease[] = $tid;
                            }
                        }
                    }
                }
                $tableIdsToRelease = array_values(array_unique(array_filter($tableIdsToRelease, static function ($v) {
                    return $v > 0;
                })));
                if (in_array($orderStatus, [clsDonHang::ORDER_STATUS_OPEN, clsDonHang::ORDER_STATUS_CANCELLED], true)) {
                    $db->beginTransaction();
                    try {
                        if (!empty($tableIdsToRelease)) {
                            $placeholders = implode(',', array_fill(0, count($tableIdsToRelease), '?'));
                            $db->tuychinh(
                                "UPDATE ban SET TrangThai = 'empty' WHERE idban IN ($placeholders)",
                                $tableIdsToRelease
                            );
                        }
                        $db->tuychinh("DELETE FROM chitietdonhang WHERE idDH = ?", [$deleteId]);
                        $db->tuychinh("DELETE FROM donhang WHERE idDH = ?", [$deleteId]);
                        $db->commit();
                        $deleteMessage = ['type' => 'success', 'text' => 'Đã xóa đơn hàng.'];
                    } catch (Throwable $th) {
                        $db->rollback();
                        $deleteMessage = ['type' => 'danger', 'text' => 'Không thể xóa đơn hàng: ' . $th->getMessage()];
                    }
                } else {
                    $deleteMessage = ['type' => 'warning', 'text' => 'Chỉ có thể xóa đơn hàng đang phục vụ hoặc đã hủy.'];
                }
            }
        }
    }
}

// Build WHERE clause from optional filters
$conditions = [];
$params = [];
// Mốc thời gian để nhận diện đơn mới
$newOrderSince = date('Y-m-d H:i:s', time() - 15 * 60);
if ($filter !== 'all') {
    if ($filter === 'new_orders') {
        $conditions[] = 'd.TrangThai IN (?, ?)';
        $params[] = clsDonHang::ORDER_STATUS_OPEN;
        $params[] = clsDonHang::ORDER_STATUS_PENDING_PAYMENT;
        $conditions[] = 'd.NgayDatHang >= ?';
        $params[] = $newOrderSince;
    } else {
        $conditions[] = 'd.TrangThai = ?';
        $params[] = $filter;
    }
}
if ($date !== '') {
    $conditions[] = 'DATE(d.NgayDatHang) = ?';
    $params[] = $date;
}
$whereClause = '';
if (!empty($conditions)) {
    $whereClause = 'WHERE ' . implode(' AND ', $conditions);
}

$orderRows = $db->xuatdulieu_prepared(
    "
    SELECT 
        d.idDH,
        d.MaDonHang,
        d.NgayDatHang,
        d.TrangThai,
        d.TongTien,
        d.DanhGia AS rating,
        COALESCE(kh.tenKH, 'Khách tại bàn') AS tenKH,
        meta.table_label,
        meta.area_name,
        meta.payment_method AS meta_payment_method,
        meta.people_count,
        COALESCE(dbmeta.booking_channel, 'other') AS booking_channel,
        b.SoBan,
        pay.PhuongThuc AS payment_method_display,
        pay.NgayThanhToan AS paid_at
    FROM donhang d
    LEFT JOIN khachhang kh ON d.idKH = kh.idKH
    LEFT JOIN donhang_admin_meta meta ON d.idDH = meta.idDH
    LEFT JOIN datban dbk ON d.madatban = dbk.madatban
    LEFT JOIN datban_admin_meta dbmeta ON dbk.madatban = dbmeta.madatban
    LEFT JOIN ban b ON d.idban = b.idban
    LEFT JOIN (
        SELECT idDH, MAX(NgayThanhToan) AS NgayThanhToan, MAX(PhuongThuc) AS PhuongThuc
        FROM thanhtoan
        WHERE TrangThai = 'completed'
        GROUP BY idDH
    ) pay ON pay.idDH = d.idDH
    $whereClause
    ORDER BY d.idDH DESC
    ",
    $params
);

$newOrderRows = $db->xuatdulieu_prepared(
    "SELECT idDH FROM donhang
     WHERE TrangThai IN (?, ?)
       AND NgayDatHang >= ?",
    [clsDonHang::ORDER_STATUS_OPEN, clsDonHang::ORDER_STATUS_PENDING_PAYMENT, $newOrderSince]
);
$hasNewOrders = !empty($newOrderRows);

?>
<div class="container mb-5">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-3 mt-4">
        <div class="btn-group" role="group" aria-label="Lọc trạng thái đơn hàng">
            <a class="btn btn-outline-dark <?php echo $filter === 'all' ? 'active' : ''; ?>" href="index.php?page=dsdonhang">Tất cả</a>
            <a class="btn btn-outline-dark <?php echo $filter === 'new_orders' ? 'active' : ''; ?>"
               href="index.php?page=dsdonhang&amp;trangthai=new_orders">
                Order mới
            </a>
            <?php foreach ($filterableStatuses as $key): ?>
                <?php $label = $statusMap[$key] ?? $key; ?>
                <a class="btn btn-outline-dark <?php echo $filter === $key ? 'active' : ''; ?>"
                   href="index.php?page=dsdonhang&amp;trangthai=<?php echo htmlspecialchars($key); ?>">
                    <?php echo htmlspecialchars($label); ?>
                </a>
            <?php endforeach; ?>
        </div>
          <form method="GET" class="d-flex align-items-center" style="gap:.5rem;">
                <input type="hidden" name="page" value="dsdonhang">
                <input type="hidden" name="trangthai" value="<?php echo htmlspecialchars($filter); ?>">
                <input type="date" name="date" class="form-control form-control-sm w-50" value="<?php echo htmlspecialchars($date); ?>">
                <button type="submit" class="btn btn-sm btn-primary">Lọc theo ngày</button>
                <a href="<?php echo 'index.php?page=dsdonhang&date=' . urlencode(date('Y-m-d')); ?>" class="btn btn-sm btn-outline-success">Hôm nay</a>
                <a href="index.php?page=dsdonhang" class="btn btn-sm btn-outline-secondary">Hiển thị tất cả</a>
            </form>
        <div class="d-flex gap-2 align-items-center">
          
            <?php if (hasPermission('them don hang', $permissions)) { ?>
                <a href="index.php?page=dsdonhang&start_new_order=1" class="btn btn-warning">
                    <i class="fas fa-plus me-2"></i>Mở đơn mới
                </a>
            <?php } ?>
            <button type="button" id="enableSound" class="btn btn-success">
                <i class="fas fa-volume-up me-2"></i>Bật âm thông báo
            </button>
        </div>
    </div>

    <?php if ($deleteMessage): ?>
        <div class="alert alert-<?php echo htmlspecialchars($deleteMessage['type']); ?> mt-3">
            <?php echo htmlspecialchars($deleteMessage['text']); ?>
        </div>
    <?php endif; ?>

    <?php if ($hasNewOrders): ?>
        <div class="alert alert-success d-flex align-items-center gap-2 mt-3">
            <i class="fas fa-bell fa-shake"></i>
            <strong>Bạn có đơn order mới</strong> — mở bộ lọc "Order mới" để xem nhanh.
        </div>
    <?php endif; ?>

    <div class="card shadow-sm border-0 mt-4">
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead class="table-light">
                        <tr>
                            <th>Mã đơn</th>
                            <th>Bàn/Khu vực</th>
                            <th>Khách</th>
                            <th>Thời gian mở</th>
                            <th>Tổng tiền</th>
                            <th>Trạng thái</th>
                            <th>Đánh giá</th>
                            <th class="text-end">Tùy chọn</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($orderRows)): ?>
                            <tr>
                                <td colspan="7" class="text-center text-muted py-4">
                                    <i class="fas fa-info-circle me-2"></i>Không tìm thấy đơn hàng nào phù hợp.
                                </td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($orderRows as $row): ?>
                                <?php
                                    $status = $row['TrangThai'];
                                    $badge = $statusBadges[$status] ?? 'bg-secondary';
                                    $statusLabel = $statusMap[$status] ?? ucfirst($status);
                                    $tableLabel = $row['table_label'] ?: ($row['SoBan'] ?? '');
                                    $areaLabel = $row['area_name'] ?? '';
                                    $paymentMethod = $row['payment_method_display']
                                        ?: ($row['meta_payment_method'] && $row['meta_payment_method'] !== 'none' ? $row['meta_payment_method'] : null);
                                ?>
                                <tr>
                                    <td>
                                        <div class="fw-semibold"><?php echo htmlspecialchars($row['MaDonHang'] ?? ('DH#' . $row['idDH'])); ?></div>
                                        <div class="text-muted small">ID: <?php echo (int)$row['idDH']; ?></div>
                                    </td>
                                    <td>
                                        <div class="fw-semibold">
                                            <?php echo htmlspecialchars($tableLabel ?: '—'); ?>
                                        </div>
                                        <div class="text-muted small">
                                            <?php if ($areaLabel): ?>
                                                Khu vực: <?php echo htmlspecialchars($areaLabel); ?>
                                            <?php else: ?>
                                                Bàn: <?php echo htmlspecialchars($row['SoBan'] ?? '—'); ?>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                    <td>
                                        <div class="fw-semibold"><?php echo htmlspecialchars($row['tenKH']); ?></div>
                                        <?php if (!empty($row['people_count'])): ?>
                                            <div class="text-muted small"><?php echo (int)$row['people_count']; ?> khách</div>
                                        <?php endif; ?>
                                        <div class="text-danger small fw-semibold d-none order-new-items" data-order-id="<?php echo (int)$row['idDH']; ?>"></div>
                                    </td>
                                    <td>
                                        <div><?php echo htmlspecialchars(date('d/m/Y H:i', strtotime($row['NgayDatHang']))); ?></div>
                                        <?php if (!empty($row['paid_at'])): ?>
                                            <div class="text-muted small">Thanh toán: <?php echo htmlspecialchars(date('d/m H:i', strtotime($row['paid_at']))); ?></div>
                                        <?php endif; ?>
                                    </td>
                                    <td class="fw-semibold">
                                        <?php echo number_format((float)$row['TongTien'], 0, ',', '.'); ?>đ
                                    </td>
                                    <td>
                                        <span class="badge <?php echo $badge; ?>"><?php echo htmlspecialchars($statusLabel); ?></span>
                                        <?php if ($paymentMethod && $status === clsDonHang::ORDER_STATUS_DONE):
                                            $pm = (string)$paymentMethod;
                                            if (strcasecmp($pm, 'Cash') === 0) {
                                                $pmLabel = 'Tiền mặt';
                                            } elseif (strcasecmp($pm, 'Transfer') === 0) {
                                                $pmLabel = 'Chuyển khoản';
                                            } else {
                                                $pmLabel = ucfirst($pm);
                                            }
                                        ?>
                                            <div class="text-muted small">
                                                <?php echo htmlspecialchars($pmLabel); ?>
                                            </div>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php
                                            $isWebBooking = (($row['booking_channel'] ?? '') === 'user');
                                            $rating = $row['rating'] ?? null;
                                            $ratingValue = is_numeric($rating) ? (float)$rating : null;
                                            $filledStars = $ratingValue !== null ? max(0, min(5, (int)round($ratingValue))) : 0;
                                            $emptyStars = 5 - $filledStars;
                                            $starsHtml = str_repeat('★', $filledStars) . str_repeat('☆', $emptyStars);
                                            if ($ratingValue !== null) {
                                                if ($ratingValue >= 4) {
                                                    $ratingBadge = 'bg-success';
                                                } elseif ($ratingValue >= 3) {
                                                    $ratingBadge = 'bg-warning text-dark';
                                                } else {
                                                    $ratingBadge = 'bg-danger';
                                                }
                                            }
                                        ?>
                                        <?php if ($isWebBooking): ?>
                                            <?php if ($ratingValue !== null): ?>
                                                <span class="badge <?php echo $ratingBadge; ?>">
                                                    <?php echo htmlspecialchars($starsHtml); ?> (<?php echo htmlspecialchars($ratingValue); ?>/5)
                                                </span>
                                            <?php else: ?>
                                                <span class="text-muted small">Chưa đánh giá</span>
                                            <?php endif; ?>
                                        <?php else: ?>
                                            <span class="text-muted small">N/A</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-end">
                                        <?php if (in_array($status, [clsDonHang::ORDER_STATUS_OPEN, clsDonHang::ORDER_STATUS_PENDING_PAYMENT], true)): ?>
                                            <a href="index.php?page=moBan&amp;order_id=<?php echo (int)$row['idDH']; ?>" class="btn btn-outline-success btn-sm" title="Mở giao diện phục vụ">
                                                <i class="fas fa-door-open"></i>
                                            </a>
                                        <?php endif; ?>
                                        <a href="index.php?page=xemDH&amp;idDH=<?php echo (int)$row['idDH']; ?>" class="btn btn-outline-primary btn-sm">
                                            <i class="fas fa-eye"></i>
                                        </a>
                                        <?php if (in_array($status, [clsDonHang::ORDER_STATUS_OPEN, clsDonHang::ORDER_STATUS_CANCELLED], true) && hasPermission('xoa don hang', $permissions)): ?>
                                            <button type="button"
                                                    class="btn btn-outline-danger btn-sm"
                                                    data-bs-toggle="modal"
                                                    data-bs-target="#deleteModal"
                                                    data-order-id="<?php echo (int)$row['idDH']; ?>"
                                                    data-order-code="<?php echo htmlspecialchars($row['MaDonHang'] ?? ('DH#' . $row['idDH'])); ?>">
                                                <i class="fas fa-trash-alt"></i>
                                            </button>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<div class="modal fade" id="deleteModal" tabindex="-1" aria-labelledby="deleteModalLabel" aria-hidden="true">
    <div class="modal-dialog">
        <form method="post" class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="deleteModalLabel"><i class="fas fa-trash-alt text-danger me-2"></i>Xóa đơn hàng</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <p>Bạn có chắc chắn muốn xóa đơn hàng <strong id="deleteOrderCode">#</strong>? Hành động này không thể hoàn tác.</p>
                <input type="hidden" name="delete_idDH" id="deleteOrderId" value="">
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Hủy</button>
                <button type="submit" class="btn btn-danger">Xóa đơn</button>
            </div>
        </form>
    </div>
</div>

<script>
    document.addEventListener('DOMContentLoaded', () => {
        const deleteModal = document.getElementById('deleteModal');
        if (!deleteModal) {
            return;
        }
        deleteModal.addEventListener('show.bs.modal', (event) => {
            const button = event.relatedTarget;
            if (!button) {
                return;
            }
            const orderId = button.getAttribute('data-order-id');
            const orderCode = button.getAttribute('data-order-code');
            deleteModal.querySelector('#deleteOrderId').value = orderId;
            deleteModal.querySelector('#deleteOrderCode').textContent = orderCode || '#';
        });
    });

    // Poll đơn mới theo thời gian thực và đọc loa khi có
    (function setupNewOrderPolling() {
        const indicatorContainer = document.createElement('div');
        indicatorContainer.style.position = 'fixed';
        indicatorContainer.style.bottom = '16px';
        indicatorContainer.style.right = '16px';
        indicatorContainer.style.zIndex = '1060';
        document.body.appendChild(indicatorContainer);

        const alertAudio = new Audio('assets/audio/voice.m4a');
        alertAudio.preload = 'auto';

        let lastOrderCount = <?php echo $hasNewOrders ? count($newOrderRows) : 0; ?>;
        let lastSince = "<?php echo date('Y-m-d H:i:s'); ?>";
        let firstRun = true;
        let audioEnabled = false;
        let pendingReload = false;

        document.addEventListener('click', () => { audioEnabled = true; }, { once: true });
        const enableBtn = document.getElementById('enableSound');
        if (enableBtn) {
            enableBtn.addEventListener('click', () => {
                audioEnabled = true;
                alertAudio.currentTime = 0;
                alertAudio.play().catch((err) => console.warn('Không phát được âm thanh:', err));
            });
        }

        const playAlertSound = () => {
            if (!audioEnabled) return;
            try {
                const sound = alertAudio.cloneNode(true);
                sound.play().catch((err) => console.warn('Không phát được âm thanh:', err));
            } catch (err) {
                console.warn('Lỗi phát âm thanh:', err);
            }
        };

        const renderToast = (orders, items) => {
            const parts = [];
            if (orders > 0) parts.push(`${orders} đơn mới`);
            if (items > 0) parts.push(`${items} món mới`);
            const msg = parts.length ? parts.join(' • ') : 'Hoạt động mới';
            indicatorContainer.innerHTML = `
                <div class="toast align-items-center text-bg-success border-0 show" role="alert">
                    <div class="d-flex">
                        <div class="toast-body">
                            <i class="fas fa-bell me-2"></i>${msg}.
                        </div>
                        <button type="button" class="btn-close btn-close-white me-2 m-auto" data-bs-dismiss="toast"></button>
                    </div>
                </div>
            `;
        };

        const poll = () => {
            const url = new URL('page/donhang/poll_new_orders.php', window.location.origin + window.location.pathname);
            url.searchParams.set('since', lastSince);

            fetch(url.toString(), { credentials: 'same-origin' })
                .then((res) => {
                    const ct = (res.headers.get('content-type') || '').toLowerCase();
                    if (!res.ok) {
                        console.warn('[POLL] Non-OK status', res.status, res.statusText);
                        return null;
                    }
                    if (ct.includes('application/json')) return res.json();
                    console.warn('[POLL] Unexpected content-type', ct);
                    return res.text().then((txt) => {
                        console.warn('[POLL] Body snippet', txt.slice(0, 200));
                        return null;
                    });
                })
                .then((payload) => {
                    if (!payload || typeof payload.new_orders !== 'number') {
                        console.log('[POLL] Invalid payload', payload);
                        return;
                    }
                    const countOrders = payload.new_orders;
                    const countItems = payload.new_items ?? 0;
                    const itemsPerOrder = payload.items_per_order || {};
                    console.log('[POLL] counts', { countOrders, countItems, since: lastSince, now: payload.now });

                    // Hiển thị số món mới cho từng đơn
                    document.querySelectorAll('.order-new-items').forEach((el) => {
                        const oid = parseInt(el.getAttribute('data-order-id'), 10);
                        const c = itemsPerOrder[oid] || 0;
                        if (c > 0) {
                            el.textContent = `+${c} món mới`;
                            el.classList.remove('d-none');
                        } else {
                            el.textContent = '';
                            el.classList.add('d-none');
                        }
                    });

                    const hasActivity = (countOrders + countItems) > 0;
                    if (hasActivity) {
                        renderToast(countOrders, countItems);
                        if (!firstRun || countOrders > lastOrderCount || countItems > 0) {
                            console.log('[POLL] Trigger alert sound');
                            playAlertSound();
                            // Tự reload để cập nhật danh sách khi phát hiện đơn/món mới
                            if (!pendingReload && (countOrders > lastOrderCount || countItems > 0)) {
                                pendingReload = true;
                                setTimeout(() => window.location.reload(), 1500);
                            }
                        }
                    } else {
                        indicatorContainer.innerHTML = '';
                    }
                    lastOrderCount = countOrders;
                    lastSince = payload.now || new Date().toISOString().slice(0, 19).replace('T', ' ');
                    firstRun = false;
                })
                .catch((e) => { console.error('Poll error:', e); });
        };

        setInterval(poll, 3000);
        poll();
    })();
</script>
