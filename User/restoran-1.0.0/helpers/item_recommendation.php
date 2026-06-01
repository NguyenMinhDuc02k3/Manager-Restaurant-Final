<?php
// Simple shared helper to fetch item recommendations from chatbot_item_rules.
require_once __DIR__ . '/../class/clsconnect.php';

/**
 * Lấy gợi ý món dựa trên luật từ bảng chatbot_item_rules.
 *
 * @param int[] $selectedIds Danh sách idmonan đã chọn (dùng làm lhs để ưu tiên)
 * @param int   $limit       Số gợi ý tối đa
 * @return array[]
 */
function get_item_recommendations(array $selectedIds = [], int $limit = 6): array
{
    try {
        $db = new connect_db();

        $selectedIds = array_values(array_filter(array_map('intval', $selectedIds), function ($v) {
            return $v > 0;
        }));

        $where = '';
        $params = [];
        if (!empty($selectedIds)) {
            $placeholders = implode(',', array_fill(0, count($selectedIds), '?'));
            $where = "WHERE r.lhs_ids IN ($placeholders)";
            $params = $selectedIds;
        }

        $sql = "
            SELECT 
                r.lhs_ids,
                r.rhs_id,
                r.confidence,
                r.support_count,
                m_lhs.tenmonan AS lhs_name,
                m_rhs.tenmonan AS rhs_name,
                m_rhs.hinhanh AS rhs_image,
                m_rhs.DonGia AS rhs_price,
                m_rhs.mota AS rhs_desc
            FROM chatbot_item_rules r
            LEFT JOIN monan m_lhs ON r.lhs_ids = m_lhs.idmonan
            LEFT JOIN monan m_rhs ON r.rhs_id = m_rhs.idmonan
            $where
            ORDER BY r.confidence DESC, r.support_count DESC, m_rhs.tenmonan ASC
            LIMIT ?
        ";
        $params[] = $limit;

        $rows = $db->xuatdulieu_prepared($sql, $params);
        if (!is_array($rows)) {
            return [];
        }

        // Loại bỏ trùng lặp rhs_id và những dòng thiếu thông tin món
        $unique = [];
        $result = [];
        foreach ($rows as $row) {
            $rhsId = (int)($row['rhs_id'] ?? 0);
            if ($rhsId > 0 && !isset($unique[$rhsId])) {
                $unique[$rhsId] = true;
                $result[] = $row;
            }
            if (count($result) >= $limit) {
                break;
            }
        }
        return $result;
    } catch (Throwable $e) {
        error_log('[item_reco] ' . $e->getMessage());
        return [];
    }
}

