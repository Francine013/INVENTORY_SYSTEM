<?php
require_once "config.php";
$db = new Database();
$conn = $db->getConnection();

$out = "=== CASHIER FETCH (User_ID = 8, Role = 'CASHIER') ===\n";
$user_id = 8;
$role = 'CASHIER';
$stmt = $conn->prepare("SELECT * FROM notifications WHERE ((User_ID = ? AND (Target_Role IS NULL OR Target_Role != 'CUSTOMER')) OR (User_ID IS NULL AND (Target_Role IS NULL OR Target_Role = ?))) ORDER BY Notification_ID DESC LIMIT 10");
$stmt->execute([$user_id, $role]);
$cashier_notifs = $stmt->fetchAll(PDO::FETCH_ASSOC);
$out .= print_r($cashier_notifs, true);

$out .= "\n=== CUSTOMER FETCH (Customer_ID = 8) ===\n";
$cust_id = 8;
$stmt = $conn->prepare("SELECT * FROM notifications WHERE (User_ID = ? OR User_ID IS NULL) AND Target_Role = 'CUSTOMER' ORDER BY Created_At DESC, Notification_ID DESC LIMIT 10");
$stmt->execute([$cust_id]);
$cust_notifs = $stmt->fetchAll(PDO::FETCH_ASSOC);
$out .= print_r($cust_notifs, true);

file_put_contents("tmp_notif_out.txt", $out);
echo "Done\n";
?>