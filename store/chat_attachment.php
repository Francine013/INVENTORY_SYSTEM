<?php
session_start();
require_once __DIR__ . '/config.php';

$message_id = (int) ($_GET['id'] ?? 0);
if ($message_id <= 0) {
    http_response_code(404);
    exit;
}

$customer_id = (int) ($_SESSION['customer_id'] ?? 0);
$user_id = (int) ($_SESSION['User_id'] ?? 0);
if ($customer_id <= 0 && $user_id <= 0) {
    http_response_code(401);
    exit;
}

try {
    $db = new Database();
    $conn = $db->getConnection();
    $stmt = $conn->prepare("SELECT Customer_ID, Attachment_Path, Attachment_Type, Attachment_Name FROM chat_messages WHERE Message_ID = ? AND Attachment_Path IS NOT NULL");
    $stmt->execute([$message_id]);
    $attachment = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$attachment) {
        http_response_code(404);
        exit;
    }

    $authorized = $customer_id > 0 && $customer_id === (int) $attachment['Customer_ID'];
    if (!$authorized && $user_id > 0) {
        $userStmt = $conn->prepare("SELECT Role, Status FROM users WHERE User_ID = ?");
        $userStmt->execute([$user_id]);
        $user = $userStmt->fetch(PDO::FETCH_ASSOC);
        $authorized = $user
            && $user['Status'] === 'ACTIVE'
            && in_array($user['Role'], ['ADMIN', 'CASHIER'], true);
    }

    if (!$authorized) {
        http_response_code(403);
        exit;
    }

    $stored_path = parse_url((string) $attachment['Attachment_Path'], PHP_URL_PATH);
    $filename = basename((string) $stored_path);
    if (!preg_match('/^chat_[A-Za-z0-9_-]+\.(?:jpe?g|png|gif|webp|mp4|webm|mov)$/i', $filename)) {
        http_response_code(404);
        exit;
    }

    $upload_dirs = [
        __DIR__ . '/uploads/chat',
        __DIR__ . '/INVENTORY_SYSTEM/uploads/chat',
        dirname(__DIR__) . '/uploads/chat',
    ];
    $file_path = false;
    foreach (array_unique($upload_dirs) as $upload_dir_candidate) {
        $upload_dir = realpath($upload_dir_candidate);
        if (!$upload_dir) {
            continue;
        }

        $candidate_path = realpath($upload_dir . DIRECTORY_SEPARATOR . $filename);
        if ($candidate_path && strpos($candidate_path, $upload_dir . DIRECTORY_SEPARATOR) === 0 && is_file($candidate_path)) {
            $file_path = $candidate_path;
            break;
        }
    }

    if (!$file_path) {
        http_response_code(404);
        exit;
    }

    $finfo = finfo_open(FILEINFO_MIME_TYPE);
    $mime_type = $finfo ? finfo_file($finfo, $file_path) : false;
    if ($finfo) {
        finfo_close($finfo);
    }

    $allowed_types = [
        'image/jpeg' => 'image',
        'image/png' => 'image',
        'image/gif' => 'image',
        'image/webp' => 'image',
        'video/mp4' => 'video',
        'video/webm' => 'video',
        'video/quicktime' => 'video',
    ];
    if (!$mime_type || !isset($allowed_types[$mime_type]) || $allowed_types[$mime_type] !== $attachment['Attachment_Type']) {
        http_response_code(415);
        exit;
    }

    $download_name = trim((string) ($attachment['Attachment_Name'] ?? '')) ?: $filename;
    header('Content-Type: ' . $mime_type);
    header('Content-Length: ' . filesize($file_path));
    header("Content-Disposition: inline; filename*=UTF-8''" . rawurlencode($download_name));
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, max-age=300');
    readfile($file_path);
} catch (Throwable $e) {
    error_log('Chat attachment read failed: ' . $e->getMessage());
    http_response_code(500);
}
