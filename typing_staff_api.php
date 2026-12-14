<?php
session_start();
require_once "config.php";
no_cache_json_headers();
header('Content-Type: application/json');

$conn = require_json_auth(['ADMIN', 'CASHIER']);

$typingDir = __DIR__ . '/store/cache_typing';
if (!is_dir($typingDir)) mkdir($typingDir, 0755, true);

$action = $_GET['action'] ?? $_POST['action'] ?? '';
$customer_id = (int) ($_POST['customer_id'] ?? $_GET['customer_id'] ?? 0);
$order_id = (int) ($_POST['order_id'] ?? $_GET['order_id'] ?? 0);
$user_id = (int) ($_SESSION['user_id'] ?? 0);

foreach (glob($typingDir . '/typing_*.json') as $f) {
    $data = json_decode(file_get_contents($f), true);
    if (!$data || (time() - ($data['time'] ?? 0)) > 5) {
        @unlink($f);
    }
}

switch ($action) {
    case 'set':
        if ($user_id <= 0 || $customer_id <= 0) { echo json_encode(['success' => false]); exit; }
        $file = $typingDir . '/typing_cashier_' . $user_id . '_' . $customer_id . '_' . $order_id . '.json';
        file_put_contents($file, json_encode([
            'user_type' => 'CASHIER',
            'user_id' => $user_id,
            'customer_id' => $customer_id,
            'order_id' => $order_id,
            'time' => time()
        ]));
        echo json_encode(['success' => true]);
        break;

    case 'check':
        if ($customer_id <= 0) { echo json_encode(['success' => true, 'typing' => false]); exit; }
        $found = false;
        foreach (glob($typingDir . '/typing_customer_' . $customer_id . '_*.json') as $f) {
            $data = json_decode(file_get_contents($f), true);
            if ($data && (time() - ($data['time'] ?? 0)) <= 5) {
                $found = true;
                break;
            }
        }
        echo json_encode(['success' => true, 'typing' => $found]);
        break;

    case 'clear':
        if ($user_id <= 0) { echo json_encode(['success' => false]); exit; }
        $files = glob($typingDir . '/typing_cashier_' . $user_id . '_*_*.json');
        foreach ($files as $f) @unlink($f);
        echo json_encode(['success' => true]);
        break;

    default:
        echo json_encode(['success' => false, 'error' => 'Invalid action']);
        break;
}
