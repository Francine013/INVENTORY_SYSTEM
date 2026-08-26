<?php
require_once __DIR__ . '/../config.php';
header('Content-Type: application/json');
$db = new Database();
$conn = $db->getConnection();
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
    echo json_encode(['error' => $e->getMessage()]);
}
