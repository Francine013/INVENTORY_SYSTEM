<?php
require_once __DIR__ . '/../config.php';
no_cache_json_headers();
header('Content-Type: application/json');

$conn = require_json_auth(['ADMIN', 'INVENTORY_STAFF']);

try {
    $stmt = $conn->prepare("SELECT Audit_ID, Audit_Date, Audit_Type, Initiated_By, Approved_By, Status,
        (SELECT COUNT(*) FROM audit_details WHERE Audit_ID = da.Audit_ID) as Total_Items,
        (SELECT SUM(Variance) FROM audit_details WHERE Audit_ID = da.Audit_ID) as Total_Variance
        FROM daily_audits da
        ORDER BY Audit_Date DESC
        LIMIT 50");
    $stmt->execute();
    echo json_encode($stmt->fetchAll(PDO::FETCH_ASSOC), JSON_PRETTY_PRINT);
} catch (PDOException $e) {
    http_response_code(500);
    error_log('web_fetch_daily_audits error: ' . $e->getMessage());
    echo json_encode(['error' => 'Could not load the audit list.']);
}
