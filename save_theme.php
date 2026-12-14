<?php
session_start();
if (!isset($_SESSION['User_id'])) {
    http_response_code(401);
    echo json_encode(['error' => 'Unauthorized']);
    exit;
}

require_once "config.php";
no_cache_json_headers();

if (!verify_app_csrf()) {
    http_response_code(403);
    echo json_encode(['error' => 'Invalid or missing security token.']);
    exit;
}

$db = new Database();
$conn = $db->getConnection();

$theme = $_POST['theme'] ?? 'dark';
if (!in_array($theme, ['dark', 'light'])) $theme = 'dark';

try {
    // Upsert into settings table
    $stmt = $conn->prepare("INSERT INTO settings (id, theme) VALUES (1, ?) ON DUPLICATE KEY UPDATE theme = ?");
    $stmt->execute([$theme, $theme]);
    echo json_encode(['success' => true, 'theme' => $theme]);
} catch (PDOException $e) {
    // Try updating without ON DUPLICATE KEY (fallback)
    try {
        $stmt = $conn->prepare("UPDATE settings SET theme = ? WHERE id = 1");
        $stmt->execute([$theme]);
        echo json_encode(['success' => true, 'theme' => $theme]);
    } catch (PDOException $e2) {
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => 'Could not save the theme.']);
    }
}
?>
