<?php
require_once 'config.php';
no_cache_json_headers();

$conn = require_json_auth(['ADMIN']);

try {
    $sql = "SELECT t.Activity_ID, t.Activity_Type, t.Reference_ID, t.Processed_By AS raw_processed_by,
        COALESCE(CONCAT(u.First_Name, ' ', u.Last_Name), CONCAT(su.First_Name, ' ', su.Last_Name), CONCAT(pu.First_Name, ' ', pu.Last_Name), t.Processed_By, 'Unknown') AS Processed_By
        FROM activity t
        LEFT JOIN users u ON t.Processed_By = u.User_ID
        LEFT JOIN sales s ON t.Reference_ID = s.Sale_ID
        LEFT JOIN users su ON s.User_ID = su.User_ID
        LEFT JOIN purchase_orders po ON t.Reference_ID = po.Purchase_Order_ID
        LEFT JOIN users pu ON po.User_ID = pu.User_ID
        WHERE t.Activity_Type IN ('PURCHASE ORDER','PURCHASE','SALE')
        ORDER BY t.Transaction_Date DESC
        LIMIT 20";
    $stmt = $conn->query($sql);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    header('Content-Type: application/json');
    echo json_encode($rows, JSON_PRETTY_PRINT);
} catch (PDOException $e) {
    http_response_code(500);
    error_log('debug_processed_by error: ' . $e->getMessage());
    echo json_encode(['error' => 'Query failed.']);
}
