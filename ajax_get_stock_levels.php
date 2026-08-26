<?php
// ajax_get_stock_levels.php
session_start();
date_default_timezone_set('Asia/Manila');

// Ensure user is logged in
if (empty($_SESSION['User_id'])) {
    http_response_code(403);
    echo json_encode(['error' => 'Unauthorized']);
    exit;
}

require_once "config.php";
$db = new Database();
$conn = $db->getConnection();

try {
    // Fetch specifically the variant-level stock mapped by Variant_ID
    // and also the product-level total stock mapped by Product_ID
    $stmt = $conn->query("
        SELECT v.Variant_ID, p.Product_ID, IFNULL(i.Quantity_In_Stock, 0) as Quantity_In_Stock
        FROM product_variants v
        JOIN products p ON v.Product_ID = p.Product_ID
        LEFT JOIN inventory i ON v.Variant_ID = i.Variant_ID
    ");
    $allStocks = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $variants = [];
    $products = [];

    foreach ($allStocks as $row) {
        $vid = $row['Variant_ID'];
        $pid = $row['Product_ID'];
        $qty = (int) $row['Quantity_In_Stock'];

        $variants[$vid] = $qty;

        if (!isset($products[$pid])) {
            $products[$pid] = 0;
        }
        $products[$pid] += $qty;
    }

    echo json_encode([
        'success' => true,
        'variants' => $variants,
        'products' => $products
    ]);
} catch (PDOException $e) {
    http_response_code(500);
    echo json_encode(['error' => 'Database error']);
}
