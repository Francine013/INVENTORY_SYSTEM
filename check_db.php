<?php
require 'config.php';
$db = new Database();
$conn = $db->getConnection();
$stmt = $conn->query("SELECT t.Transaction_ID, t.Reference_ID, t.Processed_By, po.PO_Number FROM transaction t RIGHT JOIN purchase_orders po ON t.Reference_ID = po.Purchase_Order_ID WHERE t.Transaction_Type = 'PURCHASE' OR t.Transaction_Type IS NULL");
print_r($stmt->fetchAll(PDO::FETCH_ASSOC));
