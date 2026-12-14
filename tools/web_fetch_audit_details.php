<?php
require_once __DIR__ . '/../config.php';
no_cache_json_headers();
header('Content-Type: application/json');

$conn = require_json_auth(['ADMIN', 'INVENTORY_STAFF']);

$audit_id = isset($_GET['audit_id']) ? intval($_GET['audit_id']) : null;
$limit = isset($_GET['limit']) ? intval($_GET['limit']) : 100;
try {
    if ($audit_id) {
        $stmt = $conn->prepare("SELECT ad.Detail_ID, ad.Audit_ID, ad.Variant_ID, ad.Expected_Qty, ad.Counted_Qty, ad.Variance, ad.Reason, pv.SKU, p.Product_Name, p.Brand, sz.Size, cl.Color_Name
            FROM audit_details ad
            LEFT JOIN product_variants pv ON ad.Variant_ID = pv.Variant_ID
            LEFT JOIN products p ON pv.Product_ID = p.Product_ID
            LEFT JOIN sizes sz ON pv.Size_ID = sz.Size_ID
            LEFT JOIN colors cl ON pv.Color_ID = cl.Color_ID
            WHERE ad.Audit_ID = ?");
        $stmt->execute([$audit_id]);
    } else {
        $stmt = $conn->prepare("SELECT ad.Detail_ID, ad.Audit_ID, ad.Variant_ID, ad.Expected_Qty, ad.Counted_Qty, ad.Variance, ad.Reason, pv.SKU, p.Product_Name, p.Brand, sz.Size, cl.Color_Name
            FROM audit_details ad
            LEFT JOIN product_variants pv ON ad.Variant_ID = pv.Variant_ID
            LEFT JOIN products p ON pv.Product_ID = p.Product_ID
            LEFT JOIN sizes sz ON pv.Size_ID = sz.Size_ID
            LEFT JOIN colors cl ON pv.Color_ID = cl.Color_ID
            ORDER BY ad.Audit_ID DESC LIMIT ?");
        $stmt->bindValue(1, $limit, PDO::PARAM_INT);
        $stmt->execute();
    }
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    echo json_encode($rows, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
} catch (PDOException $e) {
    http_response_code(500);
    error_log('web_fetch_audit_details error: ' . $e->getMessage());
    echo json_encode(['error' => 'Could not load the audit details.']);
}
