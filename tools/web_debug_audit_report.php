<?php
require_once __DIR__ . '/../config.php';
no_cache_json_headers();
header('Content-Type: application/json');

$conn = require_json_auth(['ADMIN', 'INVENTORY_STAFF']);

$date_from = $_GET['date_from'] ?? date('Y-m-01');
$date_to = $_GET['date_to'] ?? date('Y-m-d');
try {
    $sql = "
        SELECT 
            da.*,
            CONCAT(u1.First_Name, ' ', u1.Last_Name) as Initiator,
            CONCAT(u2.First_Name, ' ', u2.Last_Name) as Approver,
            (SELECT COUNT(*) FROM audit_details WHERE Audit_ID = da.Audit_ID) as Total_Items,
            (SELECT SUM(ABS(Variance)) FROM audit_details WHERE Audit_ID = da.Audit_ID) as Total_Variance
        FROM daily_audits da
        JOIN users u1 ON da.Initiated_By = u1.User_ID
        LEFT JOIN users u2 ON da.Approved_By = u2.User_ID
        WHERE da.Audit_Date BETWEEN :date_from AND :date_to
        ORDER BY da.Audit_Date DESC, da.Audit_Type DESC
    ";
    $stmt = $conn->prepare($sql);
    $stmt->execute([':date_from' => $date_from, ':date_to' => $date_to]);
    $reportData = $stmt->fetchAll(PDO::FETCH_ASSOC);
    foreach ($reportData as $idx => $r) {
        $detailStmt = $conn->prepare("SELECT ad.Detail_ID, ad.Audit_ID, ad.Variant_ID, ad.Expected_Qty, ad.Counted_Qty, ad.Variance, ad.Reason,
            pv.SKU AS SKU, p.Product_Name AS Product_Name, p.Brand AS Brand,
            sz.Size AS Size, sz.Size_Unit AS Size_Unit, cl.Color_Name AS Color_Name
            FROM audit_details ad
            LEFT JOIN product_variants pv ON ad.Variant_ID = pv.Variant_ID
            LEFT JOIN products p ON pv.Product_ID = p.Product_ID
            LEFT JOIN sizes sz ON pv.Size_ID = sz.Size_ID
            LEFT JOIN colors cl ON pv.Color_ID = cl.Color_ID
            WHERE ad.Audit_ID = ? ORDER BY ad.Detail_ID ASC");
        $detailStmt->execute([$r['Audit_ID']]);
        $reportData[$idx]['details'] = $detailStmt->fetchAll(PDO::FETCH_ASSOC);
    }
    echo json_encode($reportData, JSON_PRETTY_PRINT);
} catch (PDOException $e) {
    http_response_code(500);
    error_log('web_debug_audit_report error: ' . $e->getMessage());
    echo json_encode(['error' => 'Could not load the audit report.']);
}
