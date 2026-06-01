<?php
include_once 'includes/config_permission.php';

// Giới hạn quyền truy cập: quyền riêng cho prompt chatbot
$canView = hasPermission('xem prompt chatbot', $permissions) || hasPermission('xem vai tro', $permissions);
if (!$canView) {
    echo '<div class="container py-4"><div class="alert alert-warning">Bạn không có quyền truy cập trang cấu hình prompt chatbot.</div></div>';
    return;
}

$configBase = __DIR__ . '/../../../chat_app/config';
$botConfigPath = $configBase . '/bot.php';
$promptFilePath = $configBase . '/bot_prompt.txt';

$currentPrompt = '';
$modelName = '';

$builderDefaults = [
    'topic' => 'Bạn là trợ lý nhà hàng CNM, ưu tiên tiếng Việt.',
    'style' => 'Trả lời ngắn gọn (1-2 câu), thân thiện; dùng bullet khi cần liệt kê.',
    'constraints' => 'Giờ mở cửa 08:00 - 22:00; không hẹn ngoài khung giờ. Không bịa món/giá; chỉ dùng dữ liệu có trong hệ thống. Từ chối lịch sự khi câu hỏi ngoài phạm vi (y tế/tài chính...).',
    'flow' => 'Luồng đặt bàn: hỏi ngày, giờ (trong giờ mở), số khách, khu vực/bàn mong muốn, tên, SĐT, email, ghi chú đặc biệt; yêu cầu cọc 50% trong 12h; hủy/sửa trước giờ đặt 12h.',
    'handoff' => 'Khi khách muốn đặt ngay trong chat: hướng dẫn họ đặt trên website, tới nhà hàng, hoặc gọi 0928449664; không tự đặt thay khách.',
];

if (file_exists($botConfigPath)) {
    require_once $botConfigPath;
    $currentPrompt = defined('BOT_SYSTEM_PROMPT') ? BOT_SYSTEM_PROMPT : '';
    $modelName = defined('BOT_MODEL') ? BOT_MODEL : '';
} else {
    $currentPrompt = 'Không tìm thấy file cấu hình bot: chat_app/config/bot.php';
}

$saveMessage = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $builderDefaults['topic'] = trim($_POST['topic_prompt'] ?? $builderDefaults['topic']);
    $builderDefaults['style'] = trim($_POST['style_prompt'] ?? $builderDefaults['style']);
    $builderDefaults['constraints'] = trim($_POST['constraints_prompt'] ?? $builderDefaults['constraints']);
    $builderDefaults['flow'] = trim($_POST['flow_prompt'] ?? $builderDefaults['flow']);
    $builderDefaults['handoff'] = trim($_POST['handoff_prompt'] ?? $builderDefaults['handoff']);

    $finalPrompt = trim($_POST['final_prompt'] ?? '');
    if ($finalPrompt === '') {
        $saveMessage = ['type' => 'danger', 'text' => 'Prompt không được để trống.'];
    } else {
        if (!is_dir(dirname($promptFilePath))) {
            mkdir(dirname($promptFilePath), 0775, true);
        }
        $bytes = @file_put_contents($promptFilePath, $finalPrompt, LOCK_EX);
        if ($bytes === false) {
            $saveMessage = ['type' => 'danger', 'text' => 'Không ghi được file bot_prompt.txt. Vui lòng kiểm tra quyền ghi thư mục chat_app/config.'];
        } else {
            $saveMessage = ['type' => 'success', 'text' => 'Đã lưu prompt mới. Bot sẽ dùng prompt này cho các cuộc trò chuyện tiếp theo.'];
            $currentPrompt = $finalPrompt;
        }
    }
}

$finalPromptValue = $_POST['final_prompt'] ?? $currentPrompt;
?>

<div class="container-fluid py-4">
    <div class="row">
        <div class="col-lg-8">
            <div class="card shadow-sm mb-4">
                <div class="card-header d-flex justify-content-between align-items-center">
                    <div>
                        <h5 class="mb-0">Ghép Prompt Chatbot</h5>
                        <small class="text-muted">Điền từng phần: chủ đề, cách trả lời, ràng buộc. Bấm “Lưu prompt” để ghi vào <code>chat_app/config/bot_prompt.txt</code>.</small>
                    </div>
                    <?php if ($modelName !== ''): ?>
                        <span class="badge bg-primary">Model: <?php echo htmlspecialchars($modelName, ENT_QUOTES, 'UTF-8'); ?></span>
                    <?php endif; ?>
                </div>
                <div class="card-body">
                    <?php if ($saveMessage): ?>
                        <div class="alert alert-<?php echo htmlspecialchars($saveMessage['type'], ENT_QUOTES, 'UTF-8'); ?>" role="alert">
                            <?php echo htmlspecialchars($saveMessage['text'], ENT_QUOTES, 'UTF-8'); ?>
                        </div>
                    <?php endif; ?>

                    <form method="post" class="prompt-builder">
                        <div class="row g-3">
                            <div class="col-md-6">
                                <label for="topic_prompt" class="form-label fw-semibold">Chủ đề & vai trò</label>
                                <textarea class="form-control" id="topic_prompt" name="topic_prompt" rows="3" data-section data-label="Vai trò" placeholder="Mô tả bot làm gì"><?php echo htmlspecialchars($builderDefaults['topic'], ENT_QUOTES, 'UTF-8'); ?></textarea>
                            </div>
                            <div class="col-md-6">
                                <label for="style_prompt" class="form-label fw-semibold">Cách trả lời</label>
                                <textarea class="form-control" id="style_prompt" name="style_prompt" rows="3" data-section data-label="Phong cách"><?php echo htmlspecialchars($builderDefaults['style'], ENT_QUOTES, 'UTF-8'); ?></textarea>
                            </div>
                            <div class="col-md-6">
                                <label for="constraints_prompt" class="form-label fw-semibold">Ràng buộc dữ liệu</label>
                                <textarea class="form-control" id="constraints_prompt" name="constraints_prompt" rows="4" data-section data-label="Ràng buộc"><?php echo htmlspecialchars($builderDefaults['constraints'], ENT_QUOTES, 'UTF-8'); ?></textarea>
                            </div>
                            <div class="col-md-6">
                                <label for="flow_prompt" class="form-label fw-semibold">Luồng nghiệp vụ</label>
                                <textarea class="form-control" id="flow_prompt" name="flow_prompt" rows="4" data-section data-label="Quy trình"><?php echo htmlspecialchars($builderDefaults['flow'], ENT_QUOTES, 'UTF-8'); ?></textarea>
                            </div>
                            <div class="col-12">
                                <label for="handoff_prompt" class="form-label fw-semibold">Handover & ngoại lệ</label>
                                <textarea class="form-control" id="handoff_prompt" name="handoff_prompt" rows="3" data-section data-label="Handover"><?php echo htmlspecialchars($builderDefaults['handoff'], ENT_QUOTES, 'UTF-8'); ?></textarea>
                            </div>

                            <div class="col-12">
                                <div class="d-flex align-items-center justify-content-between mb-2">
                                    <div>
                                        <label for="final_prompt" class="form-label fw-semibold mb-0">Prompt đã ghép</label>
                                        <small class="text-muted d-block">Kiểm tra lại trước khi lưu.</small>
                                    </div>
                                    <div class="d-flex gap-2">
                                        <button type="button" class="btn btn-outline-secondary btn-sm" id="copyPrompt">
                                            <i class="fa-regular fa-clone me-1"></i>Sao chép
                                        </button>
                                        <button type="button" class="btn btn-outline-info btn-sm" id="applyCurrent">
                                            <i class="fa-solid fa-download me-1"></i>Dùng prompt đang chạy
                                        </button>
                                    </div>
                                </div>
                                <textarea class="form-control" id="final_prompt" name="final_prompt" rows="8" required><?php echo htmlspecialchars($finalPromptValue, ENT_QUOTES, 'UTF-8'); ?></textarea>
                            </div>
                        </div>

                        <div class="mt-3 d-flex gap-2">
                            <button type="submit" class="btn btn-primary">
                                <i class="fa-solid fa-floppy-disk me-1"></i>Lưu prompt
                            </button>
                            <button type="button" class="btn btn-outline-primary" id="rebuildPrompt">
                                <i class="fa-solid fa-wand-magic-sparkles me-1"></i>Ghép lại từ phần nhỏ
                            </button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
        <div class="col-lg-4">
            <div class="card shadow-sm mb-3">
                <div class="card-header">
                    <h6 class="mb-0">Prompt đang sử dụng</h6>
                </div>
                <div class="card-body">
                    <p class="text-muted small mb-2">Nguồn: <code>chat_app/config/bot_prompt.txt</code> (nếu không có, bot dùng prompt mặc định trong <code>bot.php</code>).</p>
                    <textarea class="form-control" id="current_prompt" rows="14" readonly><?php echo htmlspecialchars($currentPrompt, ENT_QUOTES, 'UTF-8'); ?></textarea>
                </div>
            </div>
            <div class="card shadow-sm">
                <div class="card-header">
                    <h6 class="mb-0">Gợi ý viết prompt</h6>
                </div>
                <div class="card-body">
                    <ul class="mb-2">
                        <li>Luôn nêu rõ vai trò, ngôn ngữ, phong cách.</li>
                        <li>Đặt ràng buộc dữ liệu: giờ mở cửa, không bịa món/giá.</li>
                        <li>Viết rõ luồng đặt bàn và yêu cầu cọc.</li>
                        <li>Hướng dẫn khách chuyển sang website/điện thoại khi cần đặt ngay.</li>
                        <li>Dùng bullet để bot trả lời gọn.</li>
                    </ul>
                    <p class="small text-muted mb-0">Lưu ý: API key vẫn chỉnh trong <code>chat_app/config/bot.php</code>.</p>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
    (function () {
        const sectionInputs = document.querySelectorAll('[data-section]');
        const finalPrompt = document.getElementById('final_prompt');
        const currentPrompt = document.getElementById('current_prompt');
        const copyBtn = document.getElementById('copyPrompt');
        const applyCurrentBtn = document.getElementById('applyCurrent');
        const rebuildBtn = document.getElementById('rebuildPrompt');

        function rebuild() {
            const parts = [];
            sectionInputs.forEach((el) => {
                const value = (el.value || '').trim();
                if (!value) {
                    return;
                }
                const label = el.dataset.label ? el.dataset.label.trim() : '';
                parts.push(label ? `${label}: ${value}` : value);
            });
            finalPrompt.value = parts.join('\n\n');
        }

        sectionInputs.forEach((el) => {
            el.addEventListener('input', rebuild);
        });

        if (rebuildBtn) {
            rebuildBtn.addEventListener('click', rebuild);
        }

        copyBtn?.addEventListener('click', () => {
            const text = finalPrompt.value || '';
            const fallbackCopy = () => {
                finalPrompt.select();
                document.execCommand('copy');
            };
            if (navigator.clipboard && navigator.clipboard.writeText) {
                navigator.clipboard.writeText(text).catch(fallbackCopy);
            } else {
                fallbackCopy();
            }
            copyBtn.innerHTML = '<i class="fa-regular fa-clone me-1"></i>Đã sao chép';
            setTimeout(() => (copyBtn.innerHTML = '<i class="fa-regular fa-clone me-1"></i>Sao chép'), 1400);
        });

        applyCurrentBtn?.addEventListener('click', () => {
            finalPrompt.value = currentPrompt ? currentPrompt.value.trim() : '';
        });

        // Khởi tạo prompt ghép từ mặc định nếu chưa có nội dung
        if ((finalPrompt.value || '').trim() === '') {
            rebuild();
        }
    })();
</script>
