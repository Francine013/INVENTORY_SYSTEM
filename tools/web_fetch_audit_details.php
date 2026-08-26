<?php
require_once __DIR__ . '/../config.php';
header('Content-Type: application/json');
$db = new Database();
$conn = $db->getConnection();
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
    echo json_encode(['error' => $e->getMessage()]);
}
