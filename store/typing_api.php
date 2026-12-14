<?php
require_once __DIR__ . '/config.php';
header('Content-Type: application/json');

$typingDir = __DIR__ . '/cache_typing';
if (!is_dir($typingDir)) mkdir($typingDir, 0755, true);

$action = $_GET['action'] ?? $_POST['action'] ?? '';
$customer_id = (int) ($_SESSION['customer_id'] ?? 0);
$order_id = !empty($_GET['order_id']) ? (int) $_GET['order_id'] : 0;

// Clean old typing files (>5 seconds)
foreach (glob($typingDir . '/typing_*.json') as $f) {
    $data = json_decode(file_get_contents($f), true);
    if (!$data || (time() - ($data['time'] ?? 0)) > 5) {
        @unlink($f);
    }
}

switch ($action) {
    case 'set':
        if ($customer_id <= 0) { echo json_encode(['success' => false]); exit; }
        $file = $typingDir . '/typing_customer_' . $customer_id . '_' . $order_id . '.json';
        file_put_contents($file, json_encode([
            'user_type' => 'CUSTOMER',
            'customer_id' => $customer_id,
            'order_id' => $order_id,
            'time' => time()
        ]));
        echo json_encode(['success' => true]);
        break;

    case 'check':
        // Customer checks if cashier is typing
        $found = false;
        foreach (glob($typingDir . '/typing_cashier_*_' . $order_id . '.json') as $f) {
            $data = json_decode(file_get_contents($f), true);
            if ($data && $data['order_id'] == $order_id && (time() - ($data['time'] ?? 0)) <= 5) {
                $found = true;
                break;
            }
        }
        echo json_encode(['success' => true, 'typing' => $found]);
        break;

    case 'clear':
        if ($customer_id <= 0) { echo json_encode(['success' => false]); exit; }
        $file = $typingDir . '/typing_customer_' . $customer_id . '_' . $order_id . '.json';
        if (file_exists($file)) @unlink($file);
        echo json_encode(['success' => true]);
        break;

    default:
        echo json_encode(['success' => false, 'error' => 'Invalid action']);
        break;
}
