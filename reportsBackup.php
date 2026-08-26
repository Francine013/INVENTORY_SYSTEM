<?php
session_start();
if (!isset($_SESSION['User_id'])) {
    header("Location: login.php");
    exit;
}

require_once "config.php";
$db = new Database();
$conn = $db->getConnection();

$User_id = $_SESSION['User_id'];
$Role = $_SESSION['Role'] ?? 'ADMIN';
$First_Name = $_SESSION['First_Name'] ?? '';



// AJAX Handler for Audit Details
if (isset($_GET['get_audit_details'])) {
    $audit_id = $_GET['get_audit_details'];
    $stmt = $conn->prepare("
        SELECT 
            ad.*, 
            p.Product_Name, 
            p.Brand, 
            s.Size, 
            c.Color_Name
        FROM audit_details ad
        JOIN product_variants pv ON ad.Variant_ID = pv.Variant_ID
        JOIN products p ON pv.Product_ID = p.Product_ID
        LEFT JOIN sizes s ON pv.Size_ID = s.Size_ID
        LEFT JOIN colors c ON pv.Color_ID = c.Color_ID
        WHERE ad.Audit_ID = ?
    ");
    $stmt->execute([$audit_id]);
    $details = $stmt->fetchAll(PDO::FETCH_ASSOC);
    echo json_encode($details);
    exit;
}

// AJAX Handler for Sale Details
if (isset($_GET['get_sale_details'])) {
    $sale_id = $_GET['get_sale_details'];
    try {
        $stmt = $conn->prepare("
            SELECT s.*, u.First_Name, u.Last_Name, CONCAT(u.First_Name, ' ', u.Last_Name) as Cashier_Name,
                   c.FB_Name, c.Contact_Number, c.FB_Link, c.Delivery_Address
            FROM sales s
            INNER JOIN users u ON s.User_ID = u.User_ID
            LEFT JOIN customer c ON s.Customer_ID = c.Customer_ID
            WHERE s.Sale_ID = ?
        ");
        $stmt->execute([$sale_id]);
        $sale = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($sale) {
            $stmt = $conn->prepare("
                SELECT si.*, pv.SKU, p.Product_Name, p.Brand, sz.Size, sz.Size_Unit, cl.Color_Name
                FROM sales_item si
                INNER JOIN product_variants pv ON si.Variant_ID = pv.Variant_ID
                INNER JOIN products p ON pv.Product_ID = p.Product_ID
                INNER JOIN sizes sz ON pv.Size_ID = sz.Size_ID
                INNER JOIN colors cl ON pv.Color_ID = cl.Color_ID
                WHERE si.Sale_ID = ?
            ");
            $stmt->execute([$sale_id]);
            $sale['items'] = $stmt->fetchAll(PDO::FETCH_ASSOC);
            echo json_encode($sale);
        } else {
            echo json_encode(['error' => 'Sale not found']);
        }
    } catch (PDOException $e) {
        echo json_encode(['error' => $e->getMessage()]);
    }
    exit;
}

// AJAX Handler for Product Details (from products.php)
if (isset($_GET['get_product'])) {
    $product_id = $_GET['get_product'];
    $stmt = $conn->prepare("SELECT * FROM products WHERE Product_ID = ?");
    $stmt->execute([$product_id]);
    echo json_encode($stmt->fetch(PDO::FETCH_ASSOC));
    exit;
}

// AJAX Handler for Product Images (multi-image)
if (isset($_GET['get_product_images'])) {
    $product_id = $_GET['get_product_images'];
    $stmt = $conn->prepare("SELECT * FROM product_images WHERE Product_ID = ? ORDER BY Sort_Order, Image_ID");
    $stmt->execute([$product_id]);
    echo json_encode($stmt->fetchAll(PDO::FETCH_ASSOC));
    exit;
}

// AJAX Handler for Deleting a Product Image
if (isset($_GET['delete_product_image'])) {
    $image_id = $_GET['delete_product_image'];
    try {
        // Get image info before deleting
        $stmt = $conn->prepare("SELECT * FROM product_images WHERE Image_ID = ?");
        $stmt->execute([$image_id]);
        $img = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($img) {
            // Delete from DB
            $conn->prepare("DELETE FROM product_images WHERE Image_ID = ?")->execute([$image_id]);
            // Delete file if it's a local upload
            $filePath = __DIR__ . '/' . $img['Image_Path'];
            if (!filter_var($img['Image_Path'], FILTER_VALIDATE_URL) && file_exists($filePath)) {
                unlink($filePath);
            }
            // Update products.Image_Path to next available image or NULL
            $next = $conn->prepare("SELECT Image_Path FROM product_images WHERE Product_ID = ? ORDER BY Sort_Order, Image_ID LIMIT 1");
            $next->execute([$img['Product_ID']]);
            $nextPath = $next->fetchColumn();
            $conn->prepare("UPDATE products SET Image_Path = ? WHERE Product_ID = ?")->execute([$nextPath ?: null, $img['Product_ID']]);
            echo json_encode(['success' => true]);
        } else {
            echo json_encode(['success' => false, 'error' => 'Image not found']);
        }
    } catch (PDOException $e) {
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
    }
    exit;
}

// AJAX Handler for Product Variants (from products.php)
if (isset($_GET['get_variants'])) {
    $product_id = $_GET['get_variants'];
    $stmt = $conn->prepare("
        SELECT pv.Variant_ID, pv.SKU, s.Size, s.Size_Unit, c.Color_Name, COALESCE(i.Quantity_In_Stock, 0) as Stock
        FROM product_variants pv
        INNER JOIN sizes s ON pv.Size_ID = s.Size_ID
        INNER JOIN colors c ON pv.Color_ID = c.Color_ID
        LEFT JOIN inventory i ON pv.Variant_ID = i.Variant_ID
        WHERE pv.Product_ID = ?
        ORDER BY s.Size, c.Color_Name
    ");
    $stmt->execute([$product_id]);
    echo json_encode($stmt->fetchAll(PDO::FETCH_ASSOC));
    exit;
}

// AJAX Handler for Customer Orders (from customers.php)
if (isset($_GET['get_customer_orders'])) {
    $customer_id = $_GET['get_customer_orders'];
    $stmt = $conn->prepare("
        SELECT Sale_ID, Activity_Number, Sale_Date, Payment_Method, Status, Total
        FROM sales
        WHERE Customer_ID = ?
        ORDER BY Sale_Date DESC
    ");
    $stmt->execute([$customer_id]);
    echo json_encode($stmt->fetchAll(PDO::FETCH_ASSOC));
    exit;
}

// POST Handler for Customers & Products
if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    if (isset($_POST['add_customer']) || isset($_POST['update_customer'])) {
        $first_name = $_POST['first_name'] ?? '';
        $last_name = $_POST['last_name'] ?? '';
        $gender = $_POST['gender'] ?? '';
        $contact = $_POST['contact_number'] ?? '';
        $address = $_POST['address'] ?? '';
        $fb_name = $_POST['fb_name'] ?? '';
        $fb_link = $_POST['fb_link'] ?? '';

        try {
            if (isset($_POST['add_customer'])) {
                $stmt = $conn->prepare("INSERT INTO customer (First_Name, Last_Name, Gender, Contact_Number, Delivery_Address, FB_Name, FB_Link, Created_At) VALUES (?, ?, ?, ?, ?, ?, ?, NOW())");
                $stmt->execute([$first_name, $last_name, $gender, $contact, $address, $fb_name, $fb_link]);
            } else {
                $customer_id = $_POST['customer_id'];
                $stmt = $conn->prepare("UPDATE customer SET First_Name=?, Last_Name=?, Gender=?, Contact_Number=?, Delivery_Address=?, FB_Name=?, FB_Link=? WHERE Customer_ID=?");
                $stmt->execute([$first_name, $last_name, $gender, $contact, $address, $fb_name, $fb_link, $customer_id]);
            }
            header("Location: reports.php?report=customers&success=1");
            exit;
        } catch (PDOException $e) {
            die("Error: " . $e->getMessage());
        }
    }
}

// Define role-based permissions
$allowedReports = [
    'ADMIN' => [
        'sales_summary',
        'product_catalog',
        'product_sales',
        'purchase_orders',
        'x_read',
        'transaction_history',
        'z_read',
        'stock_performance',
        'receiving_history',
        'customers',
        'audit_logs',
        'activity_logs'
    ],
    'INVENTORY_STAFF' => [
        'product_catalog',
        'purchase_orders',
        'stock_performance',
        'receiving_history',
        'audit_logs',
        'activity_logs'
    ],
    'CASHIER' => [
        'product_catalog',
        'x_read',
        'customers'
    ]
];

// Define Report Categories for UI
$reportCategories = [
    'Sales' => [
        'sales_summary' => ['label' => 'Sales Dashboard', 'icon' => 'fas fa-chart-line'],
        'transaction_history' => ['label' => 'Transaction History', 'icon' => 'fas fa-history'],
        'product_sales' => ['label' => 'Sales by Item & Profit', 'icon' => 'fas fa-box'],
        'x_read' => ['label' => 'Shift Report', 'icon' => 'fas fa-cash-register'],
        'z_read' => ['label' => 'Closing Report', 'icon' => 'fas fa-lock']
    ],
    'Inventory' => [
        'product_catalog' => ['label' => 'Product Catalog', 'icon' => 'fas fa-boxes-stacked'],
        'stock_performance' => ['label' => 'Inventory Health', 'icon' => 'fas fa-heart-pulse'],
        'receiving_history' => ['label' => 'Stock-In History', 'icon' => 'fas fa-truck-loading'],
        'audit_logs' => ['label' => 'Audit History', 'icon' => 'fas fa-clipboard-check'],
        'activity_logs' => ['label' => 'Activity Log Report', 'icon' => 'fas fa-history']
    ],
    'Other' => [
        'purchase_orders' => ['label' => 'Suppliers (PO)', 'icon' => 'fas fa-file-invoice'],
        'customers' => ['label' => 'Customer List', 'icon' => 'fas fa-users']
    ]
];

// Check if user has access to reports
if (!isset($allowedReports[$Role])) {
    header("Location: dashboard.php");
    exit;
}

// --- HUB METRICS (ALWAYS CALCULATED) ---
$hubMetrics = [];
try {
    // Today's Profit
    $stmt = $conn->prepare("SELECT SUM(si.Subtotal - (si.Quantity * p.Cost_Price)) FROM sales s JOIN sales_item si ON s.Sale_ID = si.Sale_ID JOIN product_variants pv ON si.Variant_ID = pv.Variant_ID JOIN products p ON pv.Product_ID = p.Product_ID WHERE s.Status = 'COMPLETED' AND DATE(s.Sale_Date) = CURDATE()");
    $stmt->execute();
    $hubMetrics['sales_summary'] = '₱' . number_format($stmt->fetchColumn() ?: 0, 0);

    // Inventory Health (Underperforming)
    $stmt = $conn->query("SELECT COUNT(*) FROM product_variants pv JOIN inventory i ON pv.Variant_ID = i.Variant_ID WHERE (SELECT SUM(si.Quantity) FROM sales_item si WHERE si.Variant_ID = pv.Variant_ID) / NULLIF((SELECT SUM(si.Quantity) FROM sales_item si WHERE si.Variant_ID = pv.Variant_ID) + i.Quantity_In_Stock, 0) < 0.1");
    $hubMetrics['stock_performance'] = $stmt->fetchColumn() . ' Slow Items';

    // Total SKUs
    $stmt = $conn->query("SELECT COUNT(*) FROM product_variants");
    $hubMetrics['product_catalog'] = $stmt->fetchColumn() . ' Active SKUs';

    // Total Customers
    $stmt = $conn->query("SELECT COUNT(*) FROM customer");
    $hubMetrics['customers'] = $stmt->fetchColumn() . ' Customers';

    // Pending POs
    $stmt = $conn->query("SELECT COUNT(*) FROM purchase_orders WHERE Status = 'PENDING'");
    $hubMetrics['purchase_orders'] = $stmt->fetchColumn() . ' Pending POs';

    // Last Stock In
    $stmt = $conn->query("SELECT DATE_FORMAT(MAX(Transaction_Date), '%M %d') FROM inventory_transactions WHERE Activity_Type = 'RECEIVING'");
    $hubMetrics['receiving_history'] = 'Last: ' . ($stmt->fetchColumn() ?: 'N/A');

    // Audit History
    $stmt = $conn->query("SELECT COUNT(*) FROM daily_audits WHERE DATE(Audit_Date) = CURDATE()");
    $hubMetrics['audit_logs'] = $stmt->fetchColumn() > 0 ? 'Audited Today' : 'Pending Audit';

    // Activity Log (damaged products)
    $stmt = $conn->query("SELECT COUNT(*) FROM `activity` WHERE Activity_Type = 'ADJUSTMENT' AND Notes LIKE '%[DAMAGED PRODUCT]%'");
    $hubMetrics['activity_logs'] = $stmt->fetchColumn() . ' Damage Records';

} catch (Exception $e) {
    // Fallback for missing tables or columns
}

$report_type = $_GET['report_type'] ?? 'sales_summary'; // Default to Sales Summary

// Check if user can access requested report type
if ($report_type && !in_array($report_type, $allowedReports[$Role])) {
    header("Location: reports.php"); // Send back to Hub if unauthorized
    exit;
}

// Determine if user can see cost/profit data
$canSeeCosts = in_array($Role, ['ADMIN']);

// Get filter parameters (Activity logs default to all records unless a date range is provided)
$is_initial_load = !isset($_GET['date_from']) && !isset($_GET['date_to']);
$date_from = $_GET['date_from'] ?? ($report_type === 'activity_logs' ? '' : ($report_type == 'sales_summary' ? date('Y-01-01') : date('Y-m-01')));
$date_to = $_GET['date_to'] ?? ($report_type === 'activity_logs' ? '' : date('Y-m-d'));
$is_date_filter = $date_from !== '' && $date_to !== '';
$category_filter = $_GET['category'] ?? '';
$brand_filter = $_GET['brand'] ?? '';
$status_filter = $_GET['status_filter'] ?? 'all';

// Initialize variables
$categories = [];
$brands = [];
$reportData = [];
$reportTitle = '';
$reportDescription = '';
$summary = [];
$error_msg = '';

// Handle Z-Read Generation
if (isset($_POST['generate_z_read']) && in_array($Role, ['ADMIN'])) {
    try {
        $z_date = $_POST['z_date'];

        // 1. Aggregate daily data
        $stmt = $conn->prepare("
            SELECT
                COALESCE(SUM(Total), 0) AS Total_Sales,
                0 AS Total_VAT,
                COALESCE(SUM(Discount_Amount), 0) AS Total_Discounts
            FROM sales
            WHERE DATE(Sale_Date) = ? AND Status = 'COMPLETED'
        ");
        $stmt->execute([$z_date]);
        $salesZ = $stmt->fetch(PDO::FETCH_ASSOC);

        $stmt = $conn->prepare("
            SELECT
                COALESCE(SUM(CASE WHEN Exchange_Difference < 0 THEN ABS(Exchange_Difference) ELSE 0 END), 0) AS Total_Returns,
                COALESCE(SUM(Exchange_Difference), 0) AS Exchange_Cash
            FROM activity
            WHERE Activity_Type = 'EXCHANGE' AND DATE(Transaction_Date) = ? AND Status = 'COMPLETED'
        ");
        $stmt->execute([$z_date]);
        $exchangeZ = $stmt->fetch(PDO::FETCH_ASSOC);

        $z_data = [
            'Total_Sales' => ($salesZ['Total_Sales'] ?? 0),
            'Total_VAT' => 0,
            'Total_Discounts' => ($salesZ['Total_Discounts'] ?? 0),
            'Total_Returns' => ($exchangeZ['Total_Returns'] ?? 0),
            'Net_Sales' => ($salesZ['Total_Sales'] ?? 0) + ($exchangeZ['Exchange_Cash'] ?? 0),
        ];

        // 2. Breakdown by payment method — include exchange cash movement using activity notes
        $stmt = $conn->prepare("SELECT Payment_Method, SUM(TotalAmount) as Total FROM (
                SELECT Payment_Method, Total as TotalAmount FROM sales
                WHERE DATE(Sale_Date) = ? AND Status = 'COMPLETED'
                UNION ALL
                SELECT JSON_UNQUOTE(JSON_EXTRACT(Notes, '$.payment_method')) AS Payment_Method,
                       GREATEST(0.00, Exchange_Difference) AS TotalAmount
                FROM activity
                WHERE Activity_Type = 'EXCHANGE' AND DATE(Transaction_Date) = ? AND Status = 'COMPLETED'
            ) t
            GROUP BY Payment_Method");
        $stmt->execute([$z_date, $z_date]);
        $payments = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);

        $cash = $payments['CASH'] ?? 0;
        $gcash = $payments['GCASH'] ?? 0;
        $card = ($payments['CARD'] ?? 0) + ($payments['CREDIT'] ?? 0);

        // 3. Items count
        $stmt = $conn->prepare("SELECT SUM(si.Quantity) FROM sales_item si JOIN sales s ON si.Sale_ID = s.Sale_ID WHERE DATE(s.Sale_Date) = ? AND s.Status = 'COMPLETED'");
        $stmt->execute([$z_date]);
        $items_sold = $stmt->fetchColumn() ?: 0;

        // 4. Save to z_reads
        $stmt = $conn->prepare("
            INSERT INTO z_reads (User_ID, Date, Total_Sales, Total_VAT, Total_Discounts, Total_Returns, Gross_Sales, Net_Sales, Cash_Sales, GCash_Sales, Card_Sales, Items_Sold, Transactions_Count)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $stmt->execute([
            $User_id,
            $z_date,
            $z_data['Total_Sales'] ?: 0,
            $z_data['Total_VAT'] ?: 0,
            $z_data['Total_Discounts'] ?: 0,
            $z_data['Total_Returns'] ?: 0,
            $z_data['Total_Sales'] ?: 0,
            $z_data['Net_Sales'] ?: 0,
            $cash,
            $gcash,
            $card,
            $items_sold,
            $z_data['Trans_Count'] ?: 0
        ]);

        // 5. Close all shifts for this date
        $stmt = $conn->prepare("UPDATE cash_drawer SET Status = 'CLOSED', Closed_At = NOW() WHERE DATE(Opened_At) = ? AND Status = 'OPEN'");
        $stmt->execute([$z_date]);

        $_SESSION['successMsg'] = "Z-Read report for $z_date generated and day closed successfully.";
        header("Location: reports.php?report_type=z_read&date=$z_date");
        exit;
    } catch (PDOException $e) {
        $error_msg = "Error generating Z-Read: " . $e->getMessage();
    }
}

// Handle Void Sale Action (POST)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'void_sale') {
    if ($Role !== 'ADMIN') {
        header("Location: reports.php?report_type=transaction_history&error=Unauthorized action");
        exit;
    }

    $sale_id = $_POST['sale_id'];
    $reason = $_POST['reason'];
    $Transaction_Number = $_POST['Transaction_Number'] ?? '';

    try {
        $conn->beginTransaction();

        $stmt = $conn->prepare("UPDATE sales SET Status = 'VOIDED', Void_Reason = ?, Void_By = ? WHERE Sale_ID = ? AND Status IN ('COMPLETED', 'DELIVERED')");
        $stmt->execute([$reason, $User_id, $sale_id]);

        if ($stmt->rowCount() === 0 && $Transaction_Number) {
            // fallback in case sale ID did not match due to stale data; try by Activity_Number
            $stmt = $conn->prepare("UPDATE sales SET Status = 'VOIDED', Void_Reason = ?, Void_By = ? WHERE Transaction_Number = ? AND Status IN ('COMPLETED', 'DELIVERED')");
            $stmt->execute([$reason, $User_id, $Transaction_Number]);
        }

        if ($stmt->rowCount() > 0) {
            $saleInfoStmt = $conn->prepare("SELECT Sale_ID, Transaction_Number, Customer_ID, is_Online FROM sales WHERE Sale_ID = ? OR Transaction_Number = ? LIMIT 1");
            $saleInfoStmt->execute([$sale_id, $Transaction_Number]);
            $saleInfo = $saleInfoStmt->fetch(PDO::FETCH_ASSOC);
            $sale_id = $saleInfo['Sale_ID'] ?? $sale_id;
            $saleNum = $saleInfo['Transaction_Number'] ?? $Transaction_Number;
            if (!$Transaction_Number) {
                $Transaction_Number = $saleNum;
            }
            $itemsStmt = $conn->prepare("SELECT Variant_ID, Quantity, Price FROM sales_item WHERE Sale_ID = ?");
            $itemsStmt->execute([$sale_id]);
            $items = $itemsStmt->fetchAll(PDO::FETCH_ASSOC);

            $stockChanges = [];
            foreach ($items as $item) {
                $prevStockStmt = $conn->prepare("SELECT Quantity_In_Stock FROM inventory WHERE Variant_ID = ?");
                $prevStockStmt->execute([$item['Variant_ID']]);
                $previousStock = (int)$prevStockStmt->fetchColumn();
                $newStock = $previousStock + $item['Quantity'];

                $conn->prepare("UPDATE inventory SET Quantity_In_Stock = Quantity_In_Stock + ? WHERE Variant_ID = ?")
                    ->execute([$item['Quantity'], $item['Variant_ID']]);

                $stockChanges[] = [
                    'Variant_ID' => $item['Variant_ID'],
                    'Quantity' => $item['Quantity'],
                    'Previous_Stock' => $previousStock,
                    'New_Stock' => $newStock,
                    'Unit_Price' => $item['Price']
                ];
            }

            $conn->prepare("UPDATE sales_item SET Status = 'VOIDED' WHERE Sale_ID = ?")->execute([$sale_id]);

            $auditDescription = "Voided Transaction #$Transaction_Number. Sale: $saleNum. Reason: $reason";
            $conn->prepare("INSERT INTO system_audit_logs (User_ID, Action, Entity_ID, Description) VALUES (?, 'VOID_SALE', ?, ?)")
                ->execute([$User_id, $sale_id, $auditDescription]);

            // Log the void action in cart_action_logs so it appears under cart/activity history filters.
            $cartDetails = "Voided Transaction #$Transaction_Number | Sale #: $saleNum | Reason: $reason";
            $conn->prepare("INSERT INTO cart_action_logs (user_id, action_type, item_details) VALUES (?, 'void_sale', ?)")
                ->execute([$User_id, $cartDetails]);

            // Record in activity logs as a void transaction so it appears in Activity Log Report
            $transactionNumber = generateActivityNumber($conn);
            $activityStmt = $conn->prepare("INSERT INTO `activity` (Activity_Type, Activity_Number, is_Online, Processed_By, Reference_ID, Customer_ID, Status, Notes) VALUES ('VOID', ?, ?, ?, ?, ?, 'COMPLETED', ?)");
            $activityStmt->execute([
                $transactionNumber,
                $saleInfo['is_Online'] ?? 'No',
                $User_id,
                $sale_id,
                $saleInfo['Customer_ID'] ?: null,
                $auditDescription
            ]);
            $activityTransactionId = $conn->lastInsertId();

            foreach ($stockChanges as $change) {
                $conn->prepare("INSERT INTO activity_details (Activity_ID, Variant_ID, Quantity, Previous_Stock, New_Stock, Unit_Price) VALUES (?, ?, ?, ?, ?, ?)")
                    ->execute([
                        $activityTransactionId,
                        $change['Variant_ID'],
                        $change['Quantity'],
                        $change['Previous_Stock'],
                        $change['New_Stock'],
                        $change['Unit_Price']
                    ]);
            }

            $conn->commit();
            $_SESSION['successMsg'] = "Transaction #$saleNum voided successfully";
        } else {
            $conn->rollBack();
            $_SESSION['errorMsg'] = "Failed to void sale or sale already voided/not completed";
        }
    } catch (Exception $e) {
        $conn->rollBack();
        $_SESSION['errorMsg'] = "Error: " . $e->getMessage();
    }
    header("Location: reports.php?report_type=transaction_history");
    exit;
}



// Handle Edit Product Action (POST)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'edit_product') {
    checkAccess(['ADMIN', 'INVENTORY_STAFF']);
    $id = $_POST['product_id'];
    $name = trim($_POST['product_name']);
    $brand = trim($_POST['brand']);
    $cat_id = $_POST['category_id'];
    $cost = floatval($_POST['cost_price']);
    $selling = floatval($_POST['selling_price']);
    $image_path = '';

    try {
        // Get the category name to check if it's Sock-Freebies
        $stmt = $conn->prepare("SELECT Category_Name FROM category WHERE Category_ID = ?");
        $stmt->execute([$cat_id]);
        $category = $stmt->fetch(PDO::FETCH_ASSOC);
        $category_name = $category['Category_Name'] ?? '';

        // Validate selling price
        if ($category_name !== 'Sock-Freebies' && $selling <= $cost) {
            $_SESSION['errorMsg'] = "Selling Price must be greater than Cost Price (unless category is Sock-Freebies)!";
            header("Location: reports.php?report_type=product_catalog");
            exit;
        }

        $image_path = '';
        if (isset($_FILES['product_image']) && $_FILES['product_image']['error'] === UPLOAD_ERR_OK) {
            $file = $_FILES['product_image'];
            $allowed_types = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];
            if (in_array($file['type'], $allowed_types) && $file['size'] <= 5 * 1024 * 1024) {
                $upload_dir = __DIR__ . '/uploads/products/';
                if (!is_dir($upload_dir))
                    mkdir($upload_dir, 0755, true);
                $file_ext = pathinfo($file['name'], PATHINFO_EXTENSION);
                $file_name = 'product_' . $id . '_' . time() . '.' . $file_ext;
                $file_path = $upload_dir . $file_name;
                if (move_uploaded_file($file['tmp_name'], $file_path)) {
                    $image_path = 'uploads/products/' . $file_name;
                }
            }
        }

        if ($image_path) {
            $stmt = $conn->prepare("UPDATE products SET Product_Name = ?, Brand = ?, Category_ID = ?, Cost_Price = ?, Selling_Price = ?, Image_Path = ? WHERE Product_ID = ?");
            $stmt->execute([$name, $brand, $cat_id, $cost, $selling, $image_path, $id]);
        } else {
            $stmt = $conn->prepare("UPDATE products SET Product_Name = ?, Brand = ?, Category_ID = ?, Cost_Price = ?, Selling_Price = ? WHERE Product_ID = ?");
            $stmt->execute([$name, $brand, $cat_id, $cost, $selling, $id]);
        }

        $_SESSION['successMsg'] = "Product '$name' updated successfully!";
    } catch (Exception $e) {
        $_SESSION['errorMsg'] = "Error: " . $e->getMessage();
    }
    header("Location: reports.php?report_type=product_catalog");
    exit;
}

// Only load categories and brands if needed for current report type
if (in_array($report_type, ['product_sales', 'inventory_analytics', 'category_sales', 'product_catalog'])) {
    $categories = $conn->query("SELECT * FROM category ORDER BY Category_Name")->fetchAll(PDO::FETCH_ASSOC);
    $brands = $conn->query("SELECT DISTINCT Brand FROM products ORDER BY Brand")->fetchAll(PDO::FETCH_ASSOC);
}

try {
    switch ($report_type) {
        case 'product_catalog':
            $reportTitle = 'Product Catalog';
            $reportDescription = 'Full inventory of products including availability and out-of-stock items';

            $whereConditions = ["1=1"];
            $params = [];

            if ($brand_filter) {
                $whereConditions[] = "p.Brand = :brand";
                $params[':brand'] = $brand_filter;
            }
            if ($category_filter) {
                $whereConditions[] = "p.Category_ID = :category";
                $params[':category'] = $category_filter;
            }

            $sql = "
                SELECT 
                    p.*,
                    c.Category_Name,
                    COUNT(DISTINCT pv.Variant_ID) as Variant_Count,
                    COALESCE(SUM(i.Quantity_In_Stock), 0) as Total_Stock
                FROM products p
                INNER JOIN category c ON p.Category_ID = c.Category_ID
                LEFT JOIN product_variants pv ON p.Product_ID = pv.Product_ID
                LEFT JOIN inventory i ON pv.Variant_ID = i.Variant_ID
                WHERE " . implode(" AND ", $whereConditions) . "
                GROUP BY p.Product_ID
                ORDER BY p.Product_Name
            ";
            $stmt = $conn->prepare($sql);
            $stmt->execute($params);
            $reportData = $stmt->fetchAll(PDO::FETCH_ASSOC);
            break;

        case 'transaction_history':
            $reportTitle = 'Transaction History';
            $reportDescription = 'Detailed sales transactions with void controls and status tracking';

            // Pagination Logic
            $p = isset($_GET['p']) ? (int) $_GET['p'] : 1;
            $limit = 20;
            $offset = ($p - 1) * $limit;

            $countSql = "SELECT COUNT(*) FROM sales WHERE Sale_Date BETWEEN :date_from AND :date_to";
            $countParams = [
                ':date_from' => $date_from . ' 00:00:00',
                ':date_to' => $date_to . ' 23:59:59'
            ];
            if ($status_filter !== 'all') {
                $countSql .= " AND Status = :status_filter";
                $countParams[':status_filter'] = $status_filter === 'VOID' ? 'VOIDED' : $status_filter;
            }
            $countStmt = $conn->prepare($countSql);
            $countStmt->execute($countParams);
            $totalRecords = $countStmt->fetchColumn();
            $totalPages = ceil($totalRecords / $limit);

            $sql = "
                SELECT 
                    s.Sale_ID,
                    s.Transaction_Number,
                    DATE_FORMAT(s.Sale_Date, '%Y-%m-%d %h:%i %p') as Sale_Date,
                    s.Subtotal,
                    s.Total,
                    s.Discount_Amount,
                    s.Amount_Paid,
                    s.Change_Amount,
                    s.Payment_Method,
                    s.is_Online,
                    CASE WHEN s.Status = 'VOIDED' THEN 'VOID TRANSACTION' ELSE s.Status END as Status,
                    CONCAT(u.First_Name, ' ', u.Last_Name) as Cashier,
                    c.FB_Name as Customer_Name,
                    (SELECT COUNT(*) FROM sales_item WHERE Sale_ID = s.Sale_ID) as Total_Items
                FROM sales s
                LEFT JOIN users u ON s.User_ID = u.User_ID
                LEFT JOIN customer c ON s.Customer_ID = c.Customer_ID
                WHERE s.Sale_Date BETWEEN :date_from AND :date_to";
            if ($status_filter !== 'all') {
                $sql .= " AND s.Status = :status_filter";
            }
            $sql .= "
                ORDER BY s.Sale_Date DESC
                LIMIT :limit OFFSET :offset
            ";

            $stmt = $conn->prepare($sql);
            $stmt->bindValue(':date_from', $date_from . ' 00:00:00');
            $stmt->bindValue(':date_to', $date_to . ' 23:59:59');
            if ($status_filter !== 'all') {
                $stmt->bindValue(':status_filter', $status_filter === 'VOID' ? 'VOIDED' : $status_filter);
            }
            $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
            $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
            $stmt->execute();
            $reportData = $stmt->fetchAll(PDO::FETCH_ASSOC);

            break;

        case 'sales_summary':
            $reportTitle = 'Sales Dashboard';
            $reportDescription = 'General business performance and summaries';

            // Pagination Logic
            $p = isset($_GET['p']) ? (int) $_GET['p'] : 1;
            $limit = 20;
            $offset = ($p - 1) * $limit;

            // 1. Get total records for pagination
            $countSql = "SELECT COUNT(*) FROM sales WHERE Sale_Date BETWEEN :date_from AND :date_to";
            $countStmt = $conn->prepare($countSql);
            $countStmt->execute([':date_from' => $date_from . ' 00:00:00', ':date_to' => $date_to . ' 23:59:59']);
            $totalRecords = $countStmt->fetchColumn();
            $totalPages = ceil($totalRecords / $limit);

            // 2. Main paginated transactions query
            $sql = "
                SELECT 
                    s.Sale_ID,
                    s.Transaction_Number,
                    DATE_FORMAT(s.Sale_Date, '%Y-%m-%d %h:%i %p') as Sale_Date,
                    s.Subtotal,
                    s.Total,
                    s.Discount_Amount,
                    s.Amount_Paid,
                    s.Change_Amount,
                    s.Payment_Method,
                    s.is_Online,
                    CASE WHEN s.Status = 'VOIDED' THEN 'VOID TRANSACTION' ELSE s.Status END as Status,
                    CONCAT(u.First_Name, ' ', u.Last_Name) as Cashier,
                    c.FB_Name as Customer_Name,
                    (SELECT COUNT(*) FROM sales_item WHERE Sale_ID = s.Sale_ID) as Total_Items
                FROM sales s
                LEFT JOIN users u ON s.User_ID = u.User_ID
                LEFT JOIN customer c ON s.Customer_ID = c.Customer_ID
                WHERE s.Sale_Date BETWEEN :date_from AND :date_to
                ORDER BY s.Sale_Date DESC
                LIMIT :limit OFFSET :offset
            ";

            $stmt = $conn->prepare($sql);
            $stmt->bindValue(':date_from', $date_from . ' 00:00:00');
            $stmt->bindValue(':date_to', $date_to . ' 23:59:59');
            $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
            $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
            $stmt->execute();
            $reportData = $stmt->fetchAll(PDO::FETCH_ASSOC);

            // 3. Advanced Metrics (Gross, Net, Online/Walkin, Returns)
            $metricsSql = "
                SELECT 
                    SUM(CASE WHEN Status != 'VOIDED' THEN Subtotal ELSE 0 END) as Gross_Sales,
                    SUM(CASE WHEN Status != 'VOIDED' THEN Total ELSE 0 END)
                    + COALESCE((SELECT SUM(Exchange_Difference) FROM activity WHERE Activity_Type = 'EXCHANGE' AND Transaction_Date BETWEEN :date_from AND :date_to AND Status = 'COMPLETED'), 0) as Net_Sales,
                    COUNT(CASE WHEN Status = 'REFUNDED' OR Status = 'CANCELLED' THEN 1 END) as Refund_Count,
                    SUM(CASE WHEN Status = 'REFUNDED' OR Status = 'CANCELLED' THEN Subtotal ELSE 0 END) as Refund_Amount,
                    COUNT(CASE WHEN Status != 'VOIDED' THEN Sale_ID END) as Total_Trans,
                    SUM(CASE WHEN is_Online = 'Yes' AND Status != 'VOIDED' THEN 1 ELSE 0 END) as Total_Online,
                    SUM(CASE WHEN is_Online = 'No' AND Status != 'VOIDED' THEN 1 ELSE 0 END) as Total_Walkin,
                    SUM(CASE WHEN Status != 'VOIDED' THEN Subtotal - (SELECT SUM(si.Quantity * p.Cost_Price) FROM sales_item si JOIN products p ON (SELECT Product_ID FROM product_variants WHERE Variant_ID = si.Variant_ID) = p.Product_ID WHERE si.Sale_ID = sales.Sale_ID) ELSE 0 END) as Total_Profit
                FROM sales
                WHERE Sale_Date BETWEEN :date_from AND :date_to
            ";
            $metricsStmt = $conn->prepare($metricsSql);
            $metricsStmt->execute([':date_from' => $date_from . ' 00:00:00', ':date_to' => $date_to . ' 23:59:59']);
            $metrics = $metricsStmt->fetch(PDO::FETCH_ASSOC);

            $summary['gross_sales'] = $metrics['Total_Sales'] ?? ($metrics['Net_Sales'] ?? 0);
            $summary['net_sales'] = $metrics['Net_Sales'] ?? 0;
            $summary['total_transactions'] = $metrics['Total_Trans'] ?? 0;
            $summary['total_online'] = $metrics['Total_Online'] ?? 0;
            $summary['total_walkin'] = $metrics['Total_Walkin'] ?? 0;
            $summary['refund_count'] = $metrics['Refund_Count'] ?? 0;
            $summary['refund_amount'] = $metrics['Refund_Amount'] ?? 0;
            $summary['total_profit'] = $metrics['Total_Profit'] ?? 0;

            // 4. Top 5 Selling Products
            $topProductsSql = "
                SELECT p.Product_Name, SUM(si.Quantity) as Sold, SUM(si.Subtotal) as Revenue
                FROM sales s
                JOIN sales_item si ON s.Sale_ID = si.Sale_ID
                JOIN product_variants pv ON si.Variant_ID = pv.Variant_ID
                JOIN products p ON pv.Product_ID = p.Product_ID
                WHERE s.Sale_Date BETWEEN :date_from AND :date_to AND s.Status != 'VOIDED'
                GROUP BY p.Product_ID
                ORDER BY Sold DESC
                LIMIT 5
            ";
            $topProductsStmt = $conn->prepare($topProductsSql);
            $topProductsStmt->execute([':date_from' => $date_from . ' 00:00:00', ':date_to' => $date_to . ' 23:59:59']);
            $summary['top_products'] = $topProductsStmt->fetchAll(PDO::FETCH_ASSOC);

            // 5. Sales Trend (Growth Analysis)
            $trendSql = "
                SELECT Day, SUM(Total) AS Total FROM (
                    SELECT DATE(Sale_Date) as Day, Total FROM sales
                    WHERE Sale_Date BETWEEN :date_from AND :date_to AND Status != 'VOIDED'
                    UNION ALL
                    SELECT DATE(Transaction_Date) as Day, Exchange_Difference AS Total
                    FROM activity
                    WHERE Activity_Type = 'EXCHANGE' AND Transaction_Date BETWEEN :date_from AND :date_to AND Status = 'COMPLETED'
                ) t
                GROUP BY Day
                ORDER BY Day ASC
            ";
            $trendStmt = $conn->prepare($trendSql);
            $trendStmt->execute([':date_from' => $date_from . ' 00:00:00', ':date_to' => $date_to . ' 23:59:59']);
            $summary['trends'] = $trendStmt->fetchAll(PDO::FETCH_ASSOC);
            break;



        case 'product_sales':
            $reportTitle = 'Sales by Item & Profit';
            $reportDescription = 'Detailed profitability for every shoe variant';

            $whereConditions = ["s.Sale_Date BETWEEN :date_from AND :date_to"];
            $params = [
                ':date_from' => $date_from . ' 00:00:00',
                ':date_to' => $date_to . ' 23:59:59'
            ];

            if ($category_filter) {
                $whereConditions[] = "p.Category_ID = :category";
                $params[':category'] = $category_filter;
            }

            if ($brand_filter) {
                $whereConditions[] = "p.Brand = :brand";
                $params[':brand'] = $brand_filter;
            }

            $sql = "
                SELECT 
                    p.Brand,
                    p.Product_Name,
                    cat.Category_Name,
                    pv.SKU,
                    CONCAT(sz.Size, ' ', sz.Size_Unit) as Size,
                    c.Color_Name,
                    SUM(si.Quantity) as Units_Sold,
                    p.Cost_Price,
                    si.Price as Selling_Price,
                    SUM(si.Subtotal) as Total_Revenue,
                    SUM((si.Price - p.Cost_Price) * si.Quantity) as Total_Profit,
                    ROUND((SUM((si.Price - p.Cost_Price) * si.Quantity) / SUM(si.Subtotal)) * 100, 2) as Profit_Margin
                FROM sales s
                INNER JOIN sales_item si ON s.Sale_ID = si.Sale_ID
                INNER JOIN product_variants pv ON si.Variant_ID = pv.Variant_ID
                INNER JOIN products p ON pv.Product_ID = p.Product_ID
                INNER JOIN category cat ON p.Category_ID = cat.Category_ID
                LEFT JOIN sizes sz ON pv.Size_ID = sz.Size_ID
                LEFT JOIN colors c ON pv.Color_ID = c.Color_ID
                WHERE " . implode(" AND ", $whereConditions) . "
                AND s.Status = 'COMPLETED'
                GROUP BY pv.Variant_ID
                ORDER BY Units_Sold DESC
            ";

            $stmt = $conn->prepare($sql);
            $stmt->execute($params);
            $reportData = $stmt->fetchAll(PDO::FETCH_ASSOC);

            $summary['total_units'] = array_sum(array_column($reportData, 'Units_Sold'));
            $summary['total_revenue'] = array_sum(array_column($reportData, 'Total_Revenue'));
            $summary['total_profit'] = array_sum(array_column($reportData, 'Total_Profit'));
            $summary['avg_profit_margin'] = $summary['total_revenue'] > 0 ?
                ($summary['total_profit'] / $summary['total_revenue']) * 100 : 0;
            break;



        // Consolidated into Sales Dashboard




        case 'purchase_orders':
            $reportTitle = 'Purchase Orders Report';
            $reportDescription = 'Supplier orders and delivery tracking';

            $sql = "
                SELECT 
                    po.PO_Number,
                    s.Supplier_Name,
                    DATE_FORMAT(po.Order_Date, '%Y-%m-%d') as Order_Date,
                    DATE_FORMAT(po.Expected_Date, '%Y-%m-%d') as Expected_Delivery,
                    DATE_FORMAT(po.Received_Date, '%Y-%m-%d') as Actual_Delivery,
                    po.Total_Cost as Subtotal,
                    po.Status,
                    'PAID' as Payment_Status,
                    CONCAT(u.First_Name, ' ', u.Last_Name) as Ordered_By,
                    1 as Total_Items,
                    po.Quantity_Ordered as Total_Quantity
                FROM purchase_orders po
                LEFT JOIN users u ON po.User_ID = u.User_ID
                LEFT JOIN supplier s ON po.Supplier_ID = s.Supplier_ID
                WHERE po.Order_Date BETWEEN :date_from AND :date_to
                ORDER BY po.Order_Date DESC
            ";

            $stmt = $conn->prepare($sql);
            $stmt->execute([
                ':date_from' => $date_from . ' 00:00:00',
                ':date_to' => $date_to . ' 23:59:59'
            ]);
            $reportData = $stmt->fetchAll(PDO::FETCH_ASSOC);

            $summary['total_orders'] = count($reportData);
            $summary['subtotal'] = array_sum(array_column($reportData, 'Subtotal'));
            $summary['pending'] = count(array_filter($reportData, function ($item) {
                return $item['Status'] == 'PENDING';
            }));
            $summary['delivered'] = count(array_filter($reportData, function ($item) {
                return $item['Status'] == 'RECEIVED';
            }));
            $summary['cancelled'] = count(array_filter($reportData, function ($item) {
                return $item['Status'] == 'CANCELLED';
            }));
            $summary['total_items'] = array_sum(array_column($reportData, 'Total_Quantity'));
            break;

        case 'x_read':
            $reportTitle = 'Shift Report';
            $reportDescription = 'Sales for the current cashier shift';

            // Get current open drawer if no drawer_id specified
            $drawer_id = $_GET['drawer_id'] ?? null;
            if (!$drawer_id) {
                $stmt = $conn->prepare("SELECT Drawer_ID FROM cash_drawer WHERE Status = 'OPEN' ORDER BY Opened_At DESC LIMIT 1");
                $stmt->execute();
                $drawer_id = $stmt->fetchColumn();
            }

            if ($drawer_id) {
                $sql = "
                    SELECT 
                        cd.*, 
                        u.First_Name, u.Last_Name,
                        (SELECT COALESCE(SUM(Total), 0) FROM sales WHERE Drawer_ID = cd.Drawer_ID AND Status = 'COMPLETED')
                        + (SELECT COALESCE(SUM(GREATEST(0.00, Exchange_Difference)), 0) FROM activity WHERE Activity_Type = 'EXCHANGE' AND JSON_UNQUOTE(JSON_EXTRACT(Notes, '$.drawer_id')) = cd.Drawer_ID AND Status = 'COMPLETED') as Total_Sales,
                        (SELECT COALESCE(ABS(SUM(CASE WHEN Exchange_Difference < 0 THEN Exchange_Difference ELSE 0 END)), 0) FROM activity WHERE Activity_Type = 'EXCHANGE' AND JSON_UNQUOTE(JSON_EXTRACT(Notes, '$.drawer_id')) = cd.Drawer_ID AND Status = 'COMPLETED') as Total_Refunds,
                        (SELECT COUNT(*) FROM sales WHERE Drawer_ID = cd.Drawer_ID AND Status = 'COMPLETED')
                        + (SELECT COUNT(*) FROM activity WHERE Activity_Type = 'EXCHANGE' AND JSON_UNQUOTE(JSON_EXTRACT(Notes, '$.drawer_id')) = cd.Drawer_ID AND Status = 'COMPLETED') as Trans_Count,
                        (SELECT COALESCE(SUM(Quantity), 0) FROM sales_item si JOIN sales s ON si.Sale_ID = s.Sale_ID WHERE s.Drawer_ID = cd.Drawer_ID AND s.Status = 'COMPLETED')
                        + (SELECT COALESCE(SUM(ad.Quantity), 0) FROM activity_details ad JOIN activity a ON ad.Activity_ID = a.Activity_ID WHERE a.Activity_Type = 'EXCHANGE' AND JSON_UNQUOTE(JSON_EXTRACT(a.Notes, '$.drawer_id')) = cd.Drawer_ID AND a.Status = 'COMPLETED') as Items_Count
                    FROM cash_drawer cd
                    JOIN users u ON cd.User_ID = u.User_ID
                    WHERE cd.Drawer_ID = ?
                ";
                $stmt = $conn->prepare($sql);
                $stmt->execute([$drawer_id]);
                $drawer = $stmt->fetch(PDO::FETCH_ASSOC);

                if ($drawer) {
                    $reportData = [$drawer];
                    $summary['opening_balance'] = $drawer['Opening_Balance'];
                    $summary['total_sales'] = $drawer['Total_Sales'] ?? 0;
                    $summary['total_refunds'] = $drawer['Total_Refunds'] ?? 0;
                    $summary['trans_count'] = $drawer['Trans_Count'] ?? 0;
                    $summary['items_count'] = $drawer['Items_Count'] ?? 0;

                    // Payment breakdown — for exchanges, only count the actual cash movement (Exchange_Difference)
                    $stmt = $conn->prepare("SELECT Payment_Method, SUM(TotalAmount) AS Total FROM (
                            SELECT Payment_Method, Total AS TotalAmount FROM sales
                            WHERE Drawer_ID = ? AND Status = 'COMPLETED'
                            UNION ALL
                            SELECT JSON_UNQUOTE(JSON_EXTRACT(Notes, '$.payment_method')) AS Payment_Method,
                                   GREATEST(0.00, Exchange_Difference) AS TotalAmount
                            FROM activity
                            WHERE Activity_Type = 'EXCHANGE' AND JSON_UNQUOTE(JSON_EXTRACT(Notes, '$.drawer_id')) = ? AND Status = 'COMPLETED'
                        ) t
                        GROUP BY Payment_Method");
                    $stmt->execute([$drawer_id, $drawer_id]);
                    $summary['payments'] = $stmt->fetchAll(PDO::FETCH_ASSOC);
                }
            } else {
                $error_msg = "No active shift found.";
            }
            break;

        case 'z_read':
            $reportTitle = 'Closing Report';
            $reportDescription = 'Final summary for day-end reconciliation';

            $target_date = $_GET['date'] ?? date('Y-m-d');

            // Check if Z-Read already exists for this date
            $stmt = $conn->prepare("SELECT * FROM z_reads WHERE Date = ?");
            $stmt->execute([$target_date]);
            $existing_z = $stmt->fetch(PDO::FETCH_ASSOC);

            if ($existing_z) {
                $reportData = [$existing_z];
                $summary = $existing_z;
            } else {
                // Aggregate from sales for the date
                // For exchanges, use Exchange_Difference as actual net cash movement
                $sql = "
                    SELECT
                        (SELECT COUNT(*) FROM sales WHERE DATE(Sale_Date) = :date AND STATUS = 'COMPLETED')
                        + (SELECT COUNT(*) FROM activity WHERE Activity_Type = 'EXCHANGE' AND DATE(Transaction_Date) = :date AND Status = 'COMPLETED') as Trans_Count,
                        (SELECT COALESCE(SUM(Total), 0) FROM sales WHERE DATE(Sale_Date) = :date AND STATUS = 'COMPLETED')
                        + (SELECT COALESCE(SUM(GREATEST(0.00, Exchange_Difference)), 0) FROM activity WHERE Activity_Type = 'EXCHANGE' AND DATE(Transaction_Date) = :date AND Status = 'COMPLETED') as Total_Sales,
                        0 as Total_VAT,
                        (SELECT COALESCE(SUM(Discount_Amount), 0) FROM sales WHERE DATE(Sale_Date) = :date AND STATUS = 'COMPLETED') as Total_Discounts,
                        COALESCE(ABS((SELECT COALESCE(SUM(CASE WHEN Exchange_Difference < 0 THEN Exchange_Difference ELSE 0 END), 0) FROM activity WHERE Activity_Type = 'EXCHANGE' AND DATE(Transaction_Date) = :date AND Status = 'COMPLETED')), 0) as Total_Returns,
                        (SELECT COALESCE(SUM(Total), 0) FROM sales WHERE DATE(Sale_Date) = :date AND STATUS = 'COMPLETED')
                        + (SELECT COALESCE(SUM(GREATEST(0.00, Exchange_Difference)), 0) FROM activity WHERE Activity_Type = 'EXCHANGE' AND DATE(Transaction_Date) = :date AND Status = 'COMPLETED') as Net_Sales
                    ";
                $stmt = $conn->prepare($sql);
                $stmt->execute([':date' => $target_date]);
                $summary = $stmt->fetch(PDO::FETCH_ASSOC);

                // Get Items count
                $itemsStmt = $conn->prepare("SELECT SUM(si.Quantity) FROM sales_item si JOIN sales s ON si.Sale_ID = s.Sale_ID WHERE DATE(s.Sale_Date) = ? AND s.Status = 'COMPLETED'");
                $itemsStmt->execute([$target_date]);
                $items_sold = $itemsStmt->fetchColumn() ?: 0;

                // Build a reportData row for the table display (pending z-read)
                $reportData = [array_merge($summary ?? [], [
                    'Date'               => $target_date,
                    'Total_Discounts'    => $summary['Total_Discounts'] ?? 0,
                    'Total_Returns'      => $summary['Total_Returns'] ?? 0,
                    'Items_Sold'         => $items_sold,
                    'Transactions_Count' => $summary['Trans_Count'] ?? 0,
                    'Generated_At'       => null,
                ])];
            }
            break;

        case 'stock_performance':
            $reportTitle = 'Inventory Health';
            $reportDescription = 'Analysis of movement, age, and stock levels';

            $sql = "
                SELECT 
                    p.Brand, p.Product_Name, pv.SKU,
                    COALESCE(SUM(si.Quantity), 0) as Units_Sold,
                    COALESCE(i.Quantity_In_Stock, 0) as Current_Stock,
                    ROUND(COALESCE(SUM(si.Quantity), 0) / NULLIF(COALESCE(SUM(si.Quantity), 0) + COALESCE(i.Quantity_In_Stock, 0), 0) * 100, 2) as Sell_Through_Rate,
                    DATEDIFF(NOW(), i.Last_Updated) as Days_In_Stock,
                    MAX(s.Sale_Date) as Last_Sale_Date
                FROM product_variants pv
                JOIN products p ON pv.Product_ID = p.Product_ID
                LEFT JOIN sales_item si ON pv.Variant_ID = si.Variant_ID
                LEFT JOIN sales s ON si.Sale_ID = s.Sale_ID AND s.Status = 'COMPLETED'
                LEFT JOIN inventory i ON pv.Variant_ID = i.Variant_ID
                GROUP BY pv.Variant_ID
                ORDER BY Units_Sold DESC
            ";
            $stmt = $conn->query($sql);
            $reportData = $stmt->fetchAll(PDO::FETCH_ASSOC);
            break;

        case 'inventory_analytics':
        case 'stock_aging':
            // Merged into stock_performance
            break;

        case 'receiving_history':
            $reportTitle = 'Stock-In History';
            $reportDescription = 'Log of all inventory added to stock';

            $sql = "
                SELECT 
                    tr.Transaction_Date,
                    tr.Activity_Number,
                    po.PO_Number,
                    p.Brand, p.Product_Name, pv.SKU,
                    td.Quantity as Received_Qty,
                    td.Unit_Price as Cost_Price,
                    (td.Quantity * td.Unit_Price) as Subtotal
                FROM activity_details td
                JOIN activity tr ON td.Activity_ID = tr.Activity_ID
                JOIN product_variants pv ON td.Variant_ID = pv.Variant_ID
                JOIN products p ON pv.Product_ID = p.Product_ID
                LEFT JOIN purchase_orders po ON tr.Reference_ID = po.Purchase_Order_ID AND tr.Activity_Type = 'PURCHASE'
                WHERE tr.Transaction_Date BETWEEN :date_from AND :date_to
                ORDER BY tr.Transaction_Date DESC
            ";
            $stmt = $conn->prepare($sql);
            $stmt->execute([':date_from' => $date_from . ' 00:00:00', ':date_to' => $date_to . ' 23:59:59']);
            $reportData = $stmt->fetchAll(PDO::FETCH_ASSOC);
            break;

        case 'gross_profit':
        case 'sales_trends':
        case 'category_sales':
            // Redirect to Sales Dashboard
            header("Location: reports.php?report_type=sales_summary");
            exit;

        case 'audit_logs':
            $reportTitle = 'Audit History';
            $reportDescription = 'List of manual inventory counts and stock corrections';

            // Handle Approval Action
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
            break;

        case 'activity_logs':
                $activity_filter = $_GET['activity_filter'] ?? 'all';

            $transactionSql = "
                SELECT
                    t.Activity_ID AS Entry_ID,
                    t.Activity_ID AS Activity_ID,
                    t.Transaction_Date AS Entry_Date,
                    t.Activity_Number AS Reference_Number,
                    COALESCE(p.Brand, 'N/A') AS Brand,
                    COALESCE(p.Product_Name, 'N/A') AS Product_Name,
                    COALESCE(pv.SKU, 'N/A') AS SKU,
                    COALESCE(CONCAT(sz.Size, ' ', sz.Size_Unit), 'N/A') AS Size,
                    COALESCE(c.Color_Name, 'N/A') AS Color_Name,
                    td.Quantity AS Qty_Changed,
                    td.Previous_Stock,
                    td.New_Stock,
                    COALESCE(CONCAT(u.First_Name, ' ', u.Last_Name), 'Unknown') AS Processed_By,
                    t.Activity_Type AS Activity_Type,
                    IF(t.Notes LIKE '%[DAMAGED PRODUCT]%', 'YES', 'NO') AS Is_Damaged,
                    t.Notes,
                    t.Reference_ID AS Reference_ID,
                    orig.Transaction_Number AS Related_Sale_Number,
                    t.is_Online AS is_Online,
                    t.Rider_Name AS Rider_Name,
                    s.Sale_ID AS Sale_ID,
                    'TRANSACTION' AS Source
                FROM `activity` t
                LEFT JOIN users u ON t.Processed_By = u.User_ID
                LEFT JOIN activity_details td ON t.Activity_ID = td.Activity_ID
                LEFT JOIN product_variants pv ON td.Variant_ID = pv.Variant_ID
                LEFT JOIN products p ON pv.Product_ID = p.Product_ID
                LEFT JOIN sizes sz ON pv.Size_ID = sz.Size_ID
                LEFT JOIN colors c ON pv.Color_ID = c.Color_ID
                LEFT JOIN sales s ON t.Reference_ID = s.Sale_ID
                LEFT JOIN sales orig ON t.Reference_ID = orig.Sale_ID
                WHERE t.Activity_Type IN ('ADJUSTMENT', 'VOID', 'PURCHASE ORDER', 'SALE', 'RETURN', 'EXCHANGE')
            ";
            if ($is_date_filter) {
                $transactionSql .= "\n                AND t.Transaction_Date BETWEEN :date_from AND :date_to";
            }

            $cartSql = "
                SELECT
                    cal.log_id AS Entry_ID,
                    NULL AS Activity_ID,
                    cal.created_at AS Entry_Date,
                    NULL AS Reference_Number,
                    'N/A' AS Brand,
                    'N/A' AS Product_Name,
                    'N/A' AS SKU,
                    'N/A' AS Size,
                    'N/A' AS Color_Name,
                    NULL AS Qty_Changed,
                    NULL AS Previous_Stock,
                    NULL AS New_Stock,
                    COALESCE(CONCAT(u.First_Name, ' ', u.Last_Name), 'Unknown') AS Processed_By,
                    cal.action_type AS Activity_Type,
                    'NO' AS Is_Damaged,
                    cal.item_details AS Notes,
                    NULL AS Reference_ID,
                    NULL AS Related_Sale_Number,
                    'No' AS is_Online,
                    NULL AS Rider_Name,
                    NULL AS Sale_ID,
                    'CART' AS Source
                FROM cart_action_logs cal
                LEFT JOIN users u ON cal.user_id = u.User_ID
                WHERE 1=1
            ";
            if ($is_date_filter) {
                $cartSql .= "\n                AND cal.created_at BETWEEN :date_from AND :date_to";
            }

            $params = [];
            if ($is_date_filter) {
                $params = [
                    ':date_from' => $date_from . ' 00:00:00',
                    ':date_to' => $date_to . ' 23:59:59'
                ];
            }

            if ($activity_filter === 'damaged') {
                $transactionSql .= " AND t.Notes LIKE :dmg";
                $params[':dmg'] = '%[DAMAGED PRODUCT]%';
                $sql = $transactionSql;
            } elseif ($activity_filter === 'purchase_orders') {
                $transactionSql .= " AND t.Activity_Type = 'PURCHASE ORDER'";
                $sql = $transactionSql;
            } elseif ($activity_filter === 'sales') {
                $transactionSql .= " AND t.Activity_Type = 'SALE'";
                $sql = $transactionSql;
            } elseif ($activity_filter === 'void_transactions') {
                // Refund transaction logs: include both void transactions and void-sale cart actions.
                $transactionSql .= " AND t.Activity_Type = 'VOID'";
                $transactionSql .= " AND (t.Activity_Number LIKE 'VOID-%' OR t.Notes LIKE :void_note OR t.Notes LIKE :refund_note)";
                $params[':void_note'] = '%Voided Transaction%';
                $params[':refund_note'] = '%REFUND%';
                $cartSql .= " AND LOWER(cal.action_type) IN ('void','void_sale')";
                $sql = "{$transactionSql} UNION ALL {$cartSql}";
            } elseif ($activity_filter === 'void_items') {
                // Void item logs should be cart-only actions (remove/clear/void item)
                $cartSql .= " AND LOWER(cal.action_type) IN ('void_item','remove_item','clear_cart','void')";
                // Exclude cart logs that are recorded as part of a sale void (these contain 'Voided Transaction' in item_details)
                $cartSql .= " AND cal.item_details NOT LIKE :void_note";
                $params[':void_note'] = '%Voided Transaction%';
                $sql = $cartSql;
            } elseif ($activity_filter === 'voids') {
                // Legacy support for old 'voids' filter
                $transactionSql .= " AND (t.Notes LIKE :void OR t.Activity_Type LIKE '%VOID%')";
                $cartSql .= " AND LOWER(cal.action_type) IN ('void_item','remove_item','clear_cart','void','void_sale')";
                $params[':void'] = '%Voided Transaction%';
                $sql = "{$transactionSql} UNION ALL {$cartSql}";
            } else {
                $sql = "{$transactionSql} UNION ALL {$cartSql}";
            }

            $sql .= " ORDER BY Entry_Date DESC";

            $stmt = $conn->prepare($sql);
            foreach ($params as $key => $value) {
                $stmt->bindValue($key, $value);
            }
            $stmt->execute();
            $reportData = $stmt->fetchAll(PDO::FETCH_ASSOC);

            // If the user asked for void_items, ensure we exclude refund/void-sale entries
            if (($activity_filter ?? '') === 'void_items') {
                $reportData = array_values(array_filter($reportData, function ($r) {
                    $atype = strtoupper($r['Activity_Type'] ?? '');
                    $source = strtoupper($r['Source'] ?? '');
                    $notes = strtoupper($r['Notes'] ?? '');
                    // Exclude transaction-based refunds or any log that references a void/refund
                    if (str_contains($atype, 'REFUND') || str_contains($atype, 'VOID')) return false;
                    if (str_contains($source, 'REFUND') || str_contains($notes, 'VOID') || str_contains($notes, 'REFUND')) return false;
                    return true;
                }));
            }

            // Normalize activity type labels for refund transaction view
            if (($activity_filter ?? '') === 'void_transactions') {
                foreach ($reportData as &$r) {
                    $notes = strtoupper($r['Notes'] ?? '');
                    $refNum = strtoupper($r['Reference_Number'] ?? ($r['Transaction_Number'] ?? ''));
                    $atype = strtoupper($r['Activity_Type'] ?? '');
                    $source = strtoupper($r['Source'] ?? '');
                    // If it's a cart 'void' or a transaction void/refund, label as REFUND
                    if (
                        ($source === 'CART' && str_contains($atype, 'VOID')) ||
                        str_contains($notes, 'VOIDED TRANSACTION') ||
                        str_starts_with($refNum, 'VOID-') ||
                        str_contains($atype, 'VOID') ||
                        str_contains($notes, 'REFUND') ||
                        str_contains($atype, 'REFUND')
                    ) {
                        $r['Activity_Type'] = 'REFUND';
                    }
                }
                unset($r);
            }

            $summary['total_adjustments'] = count($reportData);
            $summary['damaged_count'] = count(array_filter($reportData, fn($r) => stripos($r['Notes'] ?? '', '[DAMAGED PRODUCT]') !== false));
            $summary['cart_action_count'] = count(array_filter($reportData, fn($r) => $r['Source'] === 'CART'));
            // Activity Log pagination (server-side slice)
            $p = isset($_GET['p']) ? max(1, (int)$_GET['p']) : 1;
            $limit = 10; // rows per page for activity log
            $offset = ($p - 1) * $limit;
            $totalRecords = count($reportData);
            $totalPages = $totalRecords > 0 ? (int)ceil($totalRecords / $limit) : 1;
            $reportData = array_slice($reportData, $offset, $limit);
            break;

        case 'customers':
            $reportTitle = 'Customer Life-time Value';
            $reportDescription = 'Who are your best customers?';

            $search = $_GET['search'] ?? '';
            $where = ["1=1"];
            $params = [];

            if ($search) {
                $where[] = "(c.First_Name LIKE :search OR c.Last_Name LIKE :search OR c.FB_Name LIKE :search OR c.Contact_Number LIKE :search)";
                $params[':search'] = "%$search%";
            }

            $whereSQL = implode(" AND ", $where);
            $sql = "
                SELECT c.*, 
                       COUNT(s.Sale_ID) as Total_Orders,
                       SUM(IF(s.Status = 'COMPLETED', s.Total, 0)) as Total_Spent
                FROM customer c
                LEFT JOIN sales s ON c.Customer_ID = s.Customer_ID
                WHERE $whereSQL
                GROUP BY c.Customer_ID
                ORDER BY c.Created_At DESC
            ";
            $stmt = $conn->prepare($sql);
            $stmt->execute($params);
            $reportData = $stmt->fetchAll(PDO::FETCH_ASSOC);

            // Fetch stats for the header
            $totalCustomers = $conn->query("SELECT COUNT(*) FROM customer")->fetchColumn();
            $totalTransactions = $conn->query("SELECT COUNT(*) FROM sales WHERE Customer_ID IS NOT NULL AND Status = 'COMPLETED'")->fetchColumn();
            $totalRevenue = $conn->query(
                "SELECT 
                    COALESCE((SELECT SUM(Total) FROM sales WHERE Customer_ID IS NOT NULL AND Status = 'COMPLETED'), 0)
                    + COALESCE((SELECT SUM(GREATEST(0.00, Exchange_Difference)) FROM activity WHERE Customer_ID IS NOT NULL AND Activity_Type = 'EXCHANGE' AND Status = 'COMPLETED'), 0)
                "
            )->fetchColumn() ?? 0;
            break;

        default:
            $reportTitle = 'Select a Report';
            $reportDescription = 'Please select a report type from the tabs above.';
            break;
    }

} catch (PDOException $e) {
    error_log("Report Error [" . $report_type . "]: " . $e->getMessage());
    $error_msg = "Error generating report. Please try again or contact support.";
}
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Reports - Kicks on the South</title>

    <!-- Font Awesome Icons -->
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">

    <!-- External Stylesheets -->
    <link rel="stylesheet" href="style.css">
    <!-- Flatpickr datepicker -->
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/flatpickr/dist/flatpickr.min.css">

    <style>
        /* Categorized Reports Navigation */
        .reports-nav-container {
            margin-bottom: 25px;
            background: var(--bg-card);
            border-radius: 12px;
            padding: 5px;
            box-shadow: var(--shadow);
            border: 1px solid var(--border-color);
        }

        .reports-nav-list {
            display: flex;
            flex-wrap: wrap;
            list-style: none;
            padding: 0;
            margin: 0;
            gap: 5px;
        }

        .nav-item-dropdown {
            position: relative;
        }

        .nav-category-toggle {
            display: flex;
            align-items: center;
            gap: 10px;
            padding: 12px 20px;
            color: var(--text-secondary);
            font-weight: 600;
            text-decoration: none;
            cursor: pointer;
            border-radius: 8px;
            transition: all 0.2s ease;
            background: none;
            border: none;
            font-size: 14px;
            white-space: nowrap;
        }

        .nav-category-toggle:hover {
            background: var(--bg-primary);
            color: var(--text-primary);
        }

        .nav-category-toggle.active {
            color: #c11b17;
            background: rgba(193, 27, 23, 0.08);
        }

        .nav-category-toggle i.fa-chevron-down {
            font-size: 12px;
            transition: transform 0.2s ease;
        }

        .nav-item-dropdown.open .nav-category-toggle i.fa-chevron-down {
            transform: rotate(180deg);
        }

        .dropdown-menu {
            display: none;
            position: absolute;
            top: 100%;
            left: 0;
            z-index: 1000;
            min-width: 200px;
            padding: 8px 0;
            margin-top: 5px;
            background: var(--bg-card);
            border-radius: 10px;
            box-shadow: 0 10px 25px rgba(0, 0, 0, 0.35);
            border: 1px solid var(--border-color);
            animation: slideDown 0.2s ease-out;
        }

        @keyframes slideDown {
            from {
                opacity: 0;
                transform: translateY(-10px);
            }

            to {
                opacity: 1;
                transform: translateY(0);
            }
        }

        .nav-item-dropdown.open .dropdown-menu {
            display: block;
        }

        .dropdown-item {
            display: flex;
            align-items: center;
            gap: 12px;
            padding: 10px 20px;
            color: var(--text-secondary);
            text-decoration: none;
            font-size: 14px;
            transition: all 0.2s;
        }

        .dropdown-item i {
            width: 16px;
            text-align: center;
            color: var(--text-secondary);
        }

        .dropdown-item:hover {
            background: var(--bg-primary);
            color: #c11b17;
        }

        .dropdown-item:hover i {
            color: #c11b17;
        }

        .dropdown-item.active {
            color: #c11b17;
            background: rgba(193, 27, 23, 0.08);
            font-weight: 600;
        }

        .dropdown-item.active i {
            color: #c11b17;
        }

        /* Advanced Analytics Section */
        .analytics-row {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(300px, 1fr));
            gap: 20px;
            margin-bottom: 30px;
        }

        .analytics-card {
            background: var(--bg-card);
            color: var(--text-primary);
            border-radius: 12px;
            padding: 20px;
            box-shadow: var(--shadow);
            border: 1px solid var(--border-color);
            border-left: 4px solid #e74c3c;
        }

        .analytics-card.full-width {
            grid-column: 1 / -1;
        }

        .card-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 20px;
        }

        .card-header h3 {
            margin: 0;
            font-size: 1.1rem;
            color: var(--text-primary);
            display: flex;
            align-items: center;
            gap: 10px;
        }

        .card-header .badge {
            background: #e74c3c;
            color: #ffffff;
            padding: 4px 10px;
            border-radius: 4px;
            font-size: 0.75rem;
            font-weight: 600;
            text-transform: uppercase;
        }

        .analytics-list {
            display: flex;
            flex-direction: column;
            gap: 15px;
        }

        .analytics-item {
            display: flex;
            flex-direction: column;
            gap: 5px;
        }

        .item-info {
            display: flex;
            justify-content: space-between;
            font-size: 0.9rem;
        }

        .item-info .name {
            color: var(--text-secondary);
        }

        .item-info .count,
        .item-info .value {
            font-weight: 600;
            color: var(--text-primary);
        }

        .progress-bar {
            height: 8px;
            background: var(--border-color);
            border-radius: 4px;
            overflow: hidden;
        }

        .progress-fill {
            height: 100%;
            background: #e74c3c;
            border-radius: 4px;
        }

        .payment-grid {
            display: grid;
            grid-template-columns: repeat(2, 1fr);
            gap: 15px;
        }

        .payment-box {
            display: flex;
            align-items: center;
            gap: 12px;
            background: var(--bg-primary);
            border: 1px solid var(--border-color);
            padding: 12px;
            border-radius: 8px;
        }

        .payment-box .icon {
            font-size: 1.5rem;
            color: #e74c3c;
            width: 40px;
            text-align: center;
        }

        .pay-info {
            display: flex;
            flex-direction: column;
        }

        .pay-info .label {
            font-size: 0.75rem;
            color: var(--text-secondary);
        }

        .pay-info .amount {
            font-weight: 600;
            color: var(--text-primary);
        }

        /* Trend Chart */
        .trend-wrapper {
            height: 200px;
            display: flex;
            align-items: flex-end;
            padding-top: 20px;
        }

        .trend-chart-list {
            display: flex;
            align-items: flex-end;
            gap: 5px;
            height: 100%;
            width: 100%;
            overflow-x: auto;
            padding-bottom: 20px;
        }

        .trend-bar-wrapper {
            flex: 1;
            min-width: 25px;
            display: flex;
            flex-direction: column;
            align-items: center;
            gap: 10px;
            height: 100%;
            justify-content: flex-end;
        }

        .trend-bar {
            width: 80%;
            background: linear-gradient(to top, #c0392b, #e74c3c);
            border-radius: 4px 4px 0 0;
            transition: height 0.3s ease;
            cursor: pointer;
        }

        .trend-bar:hover {
            background: #ff5e5e;
        }

        .trend-label {
            font-size: 0.7rem;
            color: var(--text-secondary);
        }

        /* Pagination */
        .pagination {
            display: flex;
            justify-content: center;
            align-items: center;
            gap: 10px;
            margin-top: 30px;
            padding: 20px 0;
        }

        .page-link {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            min-width: 35px;
            height: 35px;
            padding: 0 10px;
            background: var(--bg-card);
            border: 1px solid var(--border-color);
            color: var(--text-secondary);
            text-decoration: none;
            border-radius: 6px;
            font-size: 0.9rem;
            transition: all 0.2s;
        }

        .page-link:hover {
            background: var(--bg-primary);
            color: var(--text-primary);
            border-color: #e74c3c;
        }

        .page-link.active {
            background: #e74c3c;
            color: #fff;
            border-color: #e74c3c;
        }

        .page-info {
            color: var(--text-secondary);
            font-size: 0.9rem;
        }


        /* Professional Print Header (Visible only on print) */
        @media print {

            .reports-nav-container,
            .no-print {
                display: none !important;
            }
        }

        /* --- HUB STYLES (ULTRA-COMPACT STATUS BAR) --- */
        .hub-container {
            padding: 5px 0;
            animation: fadeIn 0.6s cubic-bezier(0.16, 1, 0.3, 1);
        }

        .report-hub-grid {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(180px, 1fr));
            gap: 10px;
            padding: 5px;
        }

        .hub-card {
            background: var(--bg-card);
            border: 1px solid var(--border-color);
            border-radius: 10px;
            padding: 10px 14px;
            text-decoration: none;
            display: flex;
            align-items: center;
            gap: 12px;
            transition: all 0.3s ease;
            position: relative;
            overflow: hidden;
        }

        .hub-card:hover {
            transform: translateY(-2px);
            border-color: #ff4d4d;
            background: var(--bg-primary);
        }

        .hub-card-icon {
            width: 32px;
            height: 32px;
            background: rgba(255, 77, 77, 0.1);
            color: #ff4d4d;
            border-radius: 6px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 1rem;
            flex-shrink: 0;
        }

        .fa-heart-pulse {
            animation: heartPulse 2s infinite;
        }

        @keyframes heartPulse {

            0%,
            100% {
                transform: scale(1);
                opacity: 1;
            }

            50% {
                transform: scale(1.1);
                opacity: 0.8;
            }
        }

        .hub-card-info {
            display: flex;
            flex-direction: column;
            gap: 0;
            flex-grow: 1;
            overflow: hidden;
        }

        .hub-card-label {
            color: var(--text-secondary);
            font-weight: 500;
            font-size: 0.75rem;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }

        .hub-card-metric {
            color: var(--text-primary);
            font-size: 0.95rem;
            font-weight: 700;
        }

        .hub-card-category {
            display: none;
        }

        .activity-filter-card {
            display: flex;
            flex-wrap: wrap;
            gap: 20px;
            align-items: flex-end;
            background: var(--bg-card);
            border: 1px solid var(--border-color);
            border-radius: 14px;
            padding: 24px 24px 20px;
            box-shadow: var(--shadow);
        }

        .activity-filter-card > form {
            display: flex;
            flex-wrap: wrap;
            gap: 40px;
            width: 100%;
            align-items: flex-end;
            justify-content: space-between;
        }

        .activity-filter-card > form > div {
            flex: 1 1 280px;
            min-width: 240px;
            padding: 8px 0;
        }

        .activity-filter-card label {
            display: block;
            margin-bottom: 12px;
            color: var(--text-secondary);
            font-size: 0.88rem;
            font-weight: 700;
        }

        .activity-filter-card input[type="date"],
        .activity-filter-card select,
        .activity-filter-card .date-picker,
        .activity-filter-card .flatpickr-input,
        .activity-filter-card .flatpickr-alt {
            width: 100%;
            padding: 10px 12px;
            border-radius: 10px;
            border: 1px solid var(--border-color);
            background: var(--bg-primary);
            color: var(--text-primary);
            font-size: 0.95rem;
            height: 42px;
            box-sizing: border-box;
        }

        .activity-filter-card .filter-actions {
            display: flex;
            flex-direction: row;
            justify-content: flex-end;
            gap: 10px;
            min-width: 180px;
            align-items: center;
        }

        /* Activity badge variants */
        .activity-badge { display:inline-flex; align-items:center; justify-content:center; color:#fff; padding:6px 12px; border-radius:18px; font-size:0.78rem; font-weight:700; white-space:nowrap; }
        .activity-badge-refund { background:#e74c3c; }
        .activity-badge-sale { background:#2ecc71; }
        .activity-badge-po { background:#3498db; }
        .activity-badge-cart { background:#9b59b6; }
        .activity-badge-damaged { background:#e67e22; }
        .activity-badge-adjust { background:#f1c40f; color:#222; }

        .activity-filter-card .filter-actions .note {
            color: var(--text-secondary);
            font-size: 0.85rem;
            margin: 0;
            line-height: 1.4;
        }

        @media (max-width: 1100px) {
            .activity-filter-card > form > div {
                flex: 1 1 100%;
            }
        }

        @media (max-width: 720px) {
            .activity-filter-card {
                grid-template-columns: 1fr;
            }
        }

        @keyframes fadeIn {
            from {
                opacity: 0;
                transform: translateY(10px);
            }

            to {
                opacity: 1;
                transform: translateY(0);
            }
        }

        /* Responsive Adjustments */
        @media (max-width: 768px) {
            .reports-nav-list {
                flex-direction: column;
                width: 100%;
            }

            .nav-item-dropdown {
                width: 100%;
            }

            .dropdown-menu {
                position: static;
                width: 100%;
                box-shadow: none;
                border: none;
                border-left: 2px solid var(--border-color);
                margin-left: 20px;
                padding-left: 0;
                border-radius: 0;
            }

            .nav-category-toggle {
                justify-content: space-between;
                width: 100%;
            }

            .report-hub-grid {
                grid-template-columns: 1fr;
            }
        }

        /* ── Reports-page modal theming ── */
        .rpt-modal-content {
            background: var(--bg-card);
            border: 1px solid var(--border-color);
            color: var(--text-primary);
            margin: 5% auto;
            padding: 20px;
            border-radius: 12px;
            box-shadow: 0 5px 30px rgba(0, 0, 0, 0.35);
        }

        .rpt-modal-content.w-70 {
            width: 70%;
        }

        .rpt-modal-content.w-60 {
            width: 60%;
        }

        .rpt-modal-content.w-50 {
            width: 50%;
        }

        .rpt-modal-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 20px;
            border-bottom: 1px solid var(--border-color);
            padding-bottom: 10px;
        }

        .rpt-modal-header h2 {
            margin: 0;
            color: var(--text-primary);
        }

        .rpt-modal-close {
            color: var(--text-secondary);
            font-size: 28px;
            font-weight: bold;
            cursor: pointer;
            line-height: 1;
            transition: color 0.2s;
        }

        .rpt-modal-close:hover {
            color: var(--text-primary);
        }

        .rpt-modal-footer {
            margin-top: 20px;
            text-align: right;
        }

        .rpt-modal-body {
            max-height: 500px;
            overflow-y: auto;
        }

        /* report-table inside modals */
        .report-table {
            width: 100%;
            border-collapse: collapse;
        }

        .report-table th,
        .report-table td {
            padding: 8px 12px;
            border-bottom: 1px solid var(--border-color);
            color: var(--text-primary);
            font-size: 0.9rem;
        }

        .report-table thead th {
            background: var(--bg-primary);
            font-weight: 600;
        }
    </style>
</head>

<body>

    <?php include 'includes/sidebar.php'; ?>

    <div class="main-content">
        <div class="page-header">
            <p class="date"><?php echo date('l, F j, Y'); ?></p>
            <h1 class="page-title"><?php echo $report_type ? 'Reports' : 'Command Center'; ?></h1>
            <div class="user-header-info">
                <?php include 'includes/notif_bell.php'; ?>
                <span class="user-name"><?php echo htmlspecialchars($First_Name . ' ' . $Last_Name); ?></span>
                <span class="role-badge <?php echo strtolower($Role); ?>"><?php echo $Role; ?></span>
            </div>
        </div>

        <?php if ($error_msg): ?>
            <div class="alert alert-error">
                <i class="fas fa-exclamation-circle"></i> <?php echo htmlspecialchars($error_msg); ?>
            </div>
            <?php
        endif; ?>

        <!-- Hub Content (Metric Snapshot Bar) -->
        <div class="hub-container no-print">
            <div class="report-hub-grid">
                <?php foreach ($reportCategories as $catName => $reports): ?>
                    <?php foreach ($reports as $type => $config):
                        $isAllowed = in_array($type, $allowedReports[$Role]);
                        if (!$isAllowed)
                            continue;
                        ?>
                        <a href="?report_type=<?php echo $type; ?>"
                            class="hub-card">
                            <div class="hub-card-icon">
                                <i class="<?php echo $config['icon']; ?>"></i>
                            </div>
                            <div class="hub-card-info">
                                <div class="hub-card-label"><?php echo $config['label']; ?></div>
                                <div class="hub-card-metric"><?php echo $hubMetrics[$type] ?? 'View Report'; ?></div>
                            </div>
                            <div class="hub-card-category"><?php echo $catName; ?></div>
                        </a>
                    <?php endforeach; ?>
                <?php endforeach; ?>
            </div>
        </div>


        <!-- Filters -->
        <?php if ($report_type && in_array($report_type, ['sales_summary', 'transaction_history', 'product_sales', 'top_selling', 'purchase_orders', 'sales_trends'])): ?>
            <form method="GET" action="reports.php" class="no-print">
                <input type="hidden" name="report_type" value="<?php echo htmlspecialchars($report_type); ?>">
                <div class="filters">
                    <div class="filter-group">
                        <label>Date From</label>
                        <input type="date" name="date_from" value="<?php echo htmlspecialchars($date_from); ?>" required>
                    </div>
                    <div class="filter-group">
                        <label>Date To</label>
                        <input type="date" name="date_to" value="<?php echo htmlspecialchars($date_to); ?>" required>
                    </div>
                    <?php if ($report_type === 'transaction_history'): ?>
                        <div class="filter-group">
                            <label>Status</label>
                            <select name="status_filter">
                                <?php
                                $transactionStatusOptions = [
                                    'all' => 'All Statuses',
                                    'COMPLETED' => 'Completed',
                                    'VOID' => 'Void',
                                    'CANCELLED' => 'Cancelled',
                                    'REFUNDED' => 'Refunded',
                                    'PENDING' => 'Pending',
                                ];
                                foreach ($transactionStatusOptions as $value => $label): ?>
                                    <option value="<?php echo $value; ?>" <?php echo $status_filter === $value ? 'selected' : ''; ?>><?php echo $label; ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    <?php endif; ?>

                    <?php if (in_array($report_type, ['product_sales'])): ?>
                        <div class="filter-group">
                            <label>Category</label>
                            <select name="category">
                                <option value="">All Categories</option>
                                <?php foreach ($categories as $cat): ?>
                                    <option value="<?php echo $cat['Category_ID']; ?>" <?php echo $category_filter == $cat['Category_ID'] ? 'selected' : ''; ?>>
                                        <?php echo htmlspecialchars($cat['Category_Name']); ?>
                                    </option>
                                    <?php
                                endforeach; ?>
                            </select>
                        </div>

                        <div class="filter-group">
                            <label>Brand</label>
                            <select name="brand">
                                <option value="">All Brands</option>
                                <?php foreach ($brands as $brand): ?>
                                    <option value="<?php echo htmlspecialchars($brand['Brand']); ?>" <?php echo $brand_filter == $brand['Brand'] ? 'selected' : ''; ?>>
                                        <?php echo htmlspecialchars($brand['Brand']); ?>
                                    </option>
                                    <?php
                                endforeach; ?>
                            </select>
                        </div>
                        <?php
                    endif; ?>

                    <div class="filter-group" style="display: flex; align-items: flex-end;">
                        <button type="submit" class="btn btn-primary">
                            <i class="fas fa-filter"></i> Apply Filters
                        </button>
                    </div>
                </div>
            </form>
            <?php
        endif; ?>

        <?php if ($report_type): ?>
            <!-- Professional Print Header (Visible only on print) -->
            <div class="print-only-header">
                <div class="print-brand">
                    <div class="print-logo-text">👟 Kicks on the South</div>
                    <div class="print-tagline">Premium Shoe Inventory & Sales Analytics</div>
                </div>
                <div class="print-report-info">
                    <h2><?php echo htmlspecialchars($reportTitle); ?></h2>
                    <div class="print-meta">
                        <span><strong>Date Generated:</strong> <?php echo date('F d, Y h:i A'); ?></span>
                        <span><strong>Generated By:</strong>
                            <?php echo $_SESSION['First_Name'] . ' ' . $_SESSION['Last_Name']; ?></span>
                        <span><strong>Report Period:</strong>
                            <?php echo $is_date_filter ? date('M d, Y', strtotime($date_from)) . ' to ' . date('M d, Y', strtotime($date_to)) : 'All Records'; ?>
                        </span>
                    </div>
                </div>
            </div>
        <?php endif; ?>

        <?php if ($report_type): ?>
            <!-- Report Header (Screen Only) -->
            <div class="report-header no-print">
                <h1><?php echo htmlspecialchars($reportTitle); ?></h1>
                <p><?php echo htmlspecialchars($reportDescription); ?></p>

                <p><strong>Period:</strong> <?php echo $is_date_filter ? date('F d, Y', strtotime($date_from)) . ' to ' . date('F d, Y', strtotime($date_to)) : 'All Records'; ?></p>
            </div>
            <!-- Export Buttons -->
            <div class="export-buttons no-print">
                <?php if ($report_type === 'audit_logs'): ?>
                    <?php if (isSODCompleted($conn)): ?>
                        <a href="audit.php?type=EOD" class="btn btn-primary"
                            style="background: #e74c3c; color: #fff; padding: 8px 15px; text-decoration: none; border-radius: 6px; font-weight: 600; display: inline-flex; align-items: center; gap: 8px; border: 1px solid #e74c3c; margin-right: 10px;">
                            <i class="fas fa-moon"></i> Initiate End of Day
                        </a>
                    <?php else: ?>
                        <span
                            style="display:inline-block; padding: 8px 15px; background: #333; color: #888; border-radius: 6px; font-size: 13px; margin-right: 10px; border: 1px solid #444;">
                            <i class="fas fa-lock"></i> SOD required for EOD
                        </span>
                    <?php endif; ?>
                <?php endif; ?>
                <button class="print-btn" id="printReportBtn">
                    <i class="fas fa-print"></i> Print Report
                </button>
                <button class="excel-btn" id="exportExcelBtn">
                    <i class="fas fa-file-excel"></i> Export to Excel
                </button>
            </div>
        <?php endif; ?>

        <?php if ($report_type): ?>
            <!-- Report-Specific Actions -->
            <div class="report-actions no-print" style="margin-bottom: 20px;">
                <?php if ($report_type == 'customers'): ?>
                    <button onclick="openAddCustomerModal()" class="btn btn-primary">
                        <i class="fas fa-plus-circle"></i> Add Customer
                    </button>
                <?php endif; ?>
            </div>
        <?php endif; ?>

        <!-- Summary Section -->
        <?php if (!empty($summary)): ?>
            <div class="summary-grid">
                <?php
                switch ($report_type) {
                    case 'transaction_history':
                        ?>
                        <div class="summary-box">
                            <h4>Total Transactions</h4>
                            <div class="value"><?php echo number_format(count($reportData)); ?></div>
                        </div>
                        <div class="summary-box revenue">
                            <h4>Total Revenue</h4>
                            <div class="value">₱<?php echo number_format(array_sum(array_column($reportData, 'Total')), 2); ?></div>
                        </div>
                        <?php
                        break;

                    case 'product_catalog':
                        $activeCount = count(array_filter($reportData, function ($p) {
                            return $p['Status'] == 'ACTIVE';
                        }));
                        $oosCount = count(array_filter($reportData, function ($p) {
                            return $p['Total_Stock'] <= 0;
                        }));
                        ?>
                        <div class="summary-box">
                            <h4>Total Products</h4>
                            <div class="value"><?php echo number_format(count($reportData)); ?></div>
                        </div>
                        <div class="summary-box profit">
                            <h4>Active</h4>
                            <div class="value"><?php echo number_format($activeCount); ?></div>
                        </div>
                        <div class="summary-box cost">
                            <h4>Out of Stock</h4>
                            <div class="value"><?php echo number_format($oosCount); ?></div>
                        </div>
                        <?php
                        break;

                    case 'customers':
                        ?>
                        <div class="summary-box">
                            <h4>Total Customers</h4>
                            <div class="value"><?php echo number_format($totalCustomers); ?></div>
                        </div>
                        <div class="summary-box success">
                            <h4>Transactions</h4>
                            <div class="value"><?php echo number_format($totalTransactions); ?></div>
                        </div>
                        <div class="summary-box revenue">
                            <h4>Total Revenue</h4>
                            <div class="value">₱<?php echo number_format($totalRevenue, 2); ?></div>
                        </div>
                        <?php
                        break;

                    case 'sales_summary':
                        ?>
                        <div class="summary-box">
                            <h4>Orders</h4>
                            <div class="value"><?php echo number_format($summary['total_transactions']); ?></div>
                        </div>
                        <div class="summary-box revenue">
                            <h4>Subtotal</h4>
                            <div class="value">₱<?php echo number_format($summary['gross_sales'], 2); ?></div>
                        </div>
                        <div class="summary-box profit">
                            <h4>Profit</h4>
                            <div class="value">₱<?php echo number_format($summary['total_profit'], 2); ?></div>
                        </div>
                        <div class="summary-box success">
                            <h4>Net Sales</h4>
                            <div class="value">₱<?php echo number_format($summary['net_sales'], 2); ?></div>
                        </div>
                        <?php
                        break;

                    case 'product_sales':
                        ?>
                        <div class="summary-box">
                            <h4>Total Units Sold</h4>
                            <div class="value"><?php echo number_format($summary['total_units']); ?></div>
                        </div>
                        <div class="summary-box revenue">
                            <h4>Total Revenue</h4>
                            <div class="value">₱<?php echo number_format($summary['total_revenue'], 2); ?></div>
                        </div>
                        <div class="summary-box profit">
                            <h4>Total Profit</h4>
                            <div class="value">₱<?php echo number_format($summary['total_profit'], 2); ?></div>
                        </div>
                        <div class="summary-box">
                            <h4>Average Profit Margin</h4>
                            <div class="value"><?php echo number_format($summary['avg_profit_margin'], 2); ?>%</div>
                        </div>
                        <?php
                        break;







                    case 'purchase_orders':
                        ?>
                        <div class="summary-box">
                            <h4>Total PO Orders</h4>
                            <div class="value"><?php echo number_format($summary['total_orders']); ?></div>
                        </div>
                        <div class="summary-box cost">
                            <h4>Total</h4>
                            <div class="value">₱<?php echo number_format($summary['subtotal'], 2); ?></div>
                        </div>
                        <div class="summary-box warning">
                            <h4>Pending</h4>
                            <div class="value"><?php echo $summary['pending']; ?></div>
                        </div>
                        <div class="summary-box profit">
                            <h4>Delivered</h4>
                            <div class="value"><?php echo $summary['delivered']; ?></div>
                        </div>
                        <div class="summary-box cost">
                            <h4>Cancelled</h4>
                            <div class="value"><?php echo $summary['cancelled']; ?></div>
                        </div>
                        <div class="summary-box">
                            <h4>Total Items</h4>
                            <div class="value"><?php echo number_format($summary['total_items']); ?></div>
                        </div>
                        <?php
                        break;

                    case 'x_read':
                        ?>
                        <div class="summary-box">
                            <h4>Shift Status</h4>
                            <div class="value"><?php echo $reportData[0]['Status'] ?? 'N/A'; ?></div>
                        </div>
                        <div class="summary-box revenue">
                            <h4>Shift Sales (Net Cash)</h4>
                            <div class="value">₱<?php echo number_format($summary['total_sales'], 2); ?></div>
                        </div>
                        <?php if (!empty($summary['total_refunds']) && $summary['total_refunds'] > 0): ?>
                        <div class="summary-box cost">
                            <h4>Exchange Refunds Out</h4>
                            <div class="value">-₱<?php echo number_format($summary['total_refunds'], 2); ?></div>
                        </div>
                        <?php endif; ?>
                        <div class="summary-box">
                            <h4>Transactions</h4>
                            <div class="value"><?php echo number_format($summary['trans_count']); ?></div>
                        </div>
                        <div class="summary-box">
                            <h4>Items Sold</h4>
                            <div class="value"><?php echo number_format($summary['items_count']); ?></div>
                        </div>
                        <?php foreach ($summary['payments'] as $pay): ?>
                            <div class="summary-box">
                                <h4><?php echo $pay['Payment_Method']; ?></h4>
                                <div class="value">₱<?php echo number_format($pay['Total'], 2); ?></div>
                            </div>
                            <?php
                        endforeach; ?>
                        <?php
                        break;

                    case 'z_read':
                        ?>
                        <div class="summary-box revenue">
                            <h4>Subtotal</h4>
                            <div class="value">₱<?php echo number_format($summary['Total_Sales'], 2); ?></div>
                        </div>
                        <div class="summary-box">
                            <h4>VAT (12%)</h4>
                            <div class="value">₱<?php echo number_format($summary['Total_VAT'], 2); ?></div>
                        </div>
                        <div class="summary-box cost">
                            <h4>Returns</h4>
                            <div class="value">₱<?php echo number_format($summary['Total_Returns'], 2); ?></div>
                        </div>
                        <div class="summary-box profit">
                            <h4>Total</h4>
                            <div class="value">₱<?php echo number_format($summary['Net_Sales'], 2); ?></div>
                        </div>
                        <?php if (!isset($existing_z) || !$existing_z): ?>
                            <div class="summary-box warning">
                                <h4>Status</h4>
                                <div class="value">PENDING</div>
                                <form method="POST" style="margin-top: 10px;">
                                    <input type="hidden" name="z_date" value="<?php echo $target_date; ?>">
                                    <button type="submit" name="generate_z_read" id="generateZReadBtn" class="btn btn-primary btn-sm">
                                        Generate & Close Day
                                    </button>
                                </form>
                            </div>
                            <?php
                        else: ?>
                            <div class="summary-box profit">
                                <h4>Status</h4>
                                <div class="value">CLOSED</div>
                            </div>
                            <?php
                        endif; ?>
                        <?php
                        break;

                    case 'stock_performance':
                        ?>
                        <div class="summary-box">
                            <h4>Underperfoming</h4>
                            <div class="value">
                                <?php
                                echo count(array_filter($reportData, function ($r) {
                                    return $r['Sell_Through_Rate'] < 10;
                                }));
                                ?>
                            </div>
                        </div>
                        <div class="summary-box profit">
                            <h4>Best Sellers</h4>
                            <div class="value">
                                <?php
                                echo count(array_filter($reportData, function ($r) {
                                    return $r['Sell_Through_Rate'] > 50;
                                }));
                                ?>
                            </div>
                        </div>
                        <?php
                        break;

                    case 'audit_logs':
                        ?>
                        <div class="summary-box">
                            <h4>Total Audits</h4>
                            <div class="value"><?php echo count($reportData); ?></div>
                        </div>
                        <div class="summary-box warning">
                            <h4>Pending Approval</h4>
                            <div class="value">
                                <?php echo count(array_filter($reportData, function ($a) {
                                    return $a['Status'] == 'PENDING';
                                })); ?>
                            </div>
                        </div>
                        <?php
                        break;

                    case 'activity_logs':
                        ?>
                        <div class="summary-box">
                            <h4>Total Adjustments</h4>
                            <div class="value"><?php echo $summary['total_adjustments']; ?></div>
                        </div>
                        <div class="summary-box warning">
                            <h4>Damaged Products</h4>
                            <div class="value" style="color: #e67e22;"><?php echo $summary['damaged_count']; ?></div>
                        </div>
                        <?php
                        break;
                        ?>
                        <div class="summary-box revenue">
                            <h4>Total Revenue</h4>
                            <div class="value">
                                ₱<?php echo number_format(array_sum(array_column($reportData, 'Total_Revenue')), 2); ?></div>
                        </div>
                        <div class="summary-box cost">
                            <h4>Total Cost</h4>
                            <div class="value">₱<?php echo number_format(array_sum(array_column($reportData, 'Total_Cost')), 2); ?>
                            </div>
                        </div>
                        <div class="summary-box profit">
                            <h4>Overall Profit</h4>
                            <div class="value">
                                ₱<?php echo number_format(array_sum(array_column($reportData, 'Gross_Profit')), 2); ?></div>
                        </div>
                        <?php
                        break;


                }
                ?>
            </div>
            <?php
        endif; ?>

        <!-- Report Data Table -->
        <?php if ($report_type === 'activity_logs'): ?>
            <!-- Activity Log Filter Bar -->
            <div class="card no-print activity-filter-card">
                <form method="GET" class="activity-filter-form" id="activityFilterForm">
                    <input type="hidden" name="report_type" value="activity_logs">
                    <div>
                        <label>Date From</label>
                        <input type="text" name="date_from" class="date-picker" placeholder="dd/mm/yyyy" value="<?php echo htmlspecialchars($date_from); ?>" onchange="document.getElementById('activityFilterForm').submit()">
                    </div>
                    <div>
                        <label>Date To</label>
                        <input type="text" name="date_to" class="date-picker" placeholder="dd/mm/yyyy" value="<?php echo htmlspecialchars($date_to); ?>" onchange="document.getElementById('activityFilterForm').submit()">
                    </div>
                    <div>
                        <label>Filter by Type</label>
                        <select name="activity_filter" onchange="document.getElementById('activityFilterForm').submit()">
                            <option value="all"              <?php echo ($activity_filter ?? 'all') === 'all' ? 'selected' : ''; ?>>All Activities</option>
                            <option value="purchase_orders"  <?php echo ($activity_filter ?? 'all') === 'purchase_orders' ? 'selected' : ''; ?>>Purchase Order Logs</option>
                            <option value="sales"            <?php echo ($activity_filter ?? 'all') === 'sales' ? 'selected' : ''; ?>>Sales Transaction Logs</option>
                            <option value="void_transactions"<?php echo ($activity_filter ?? 'all') === 'void_transactions' ? 'selected' : ''; ?>>Refund Transaction Logs</option>
                            <option value="damaged"         <?php echo ($activity_filter ?? 'all') === 'damaged' ? 'selected' : ''; ?>>Damaged Product Logs</option>
                            <option value="void_items"       <?php echo ($activity_filter ?? 'all') === 'void_items' ? 'selected' : ''; ?>>Cart Logs</option>
                        </select>
                    </div>
                    <div class="filter-actions">
                        <!-- <span class="note">Leave both dates empty for all records.</span> -->
                    </div>
                    <?php if (($activity_filter ?? 'all') === 'damaged'): ?>
                        <div style="grid-column: span 2; display: flex; align-items: center;">
                            <span style="background: linear-gradient(135deg,#e67e22,#d35400); color:#fff; padding: 10px 14px; border-radius: 12px; font-size: 0.85rem; font-weight: 700;">
                                <i class="fas fa-exclamation-triangle"></i>&nbsp; Showing Damaged Products Only
                            </span>
                        </div>
                    <?php endif; ?>
                </form>
            </div>
        <?php endif; ?>
        <div class="card">

            <?php if (count($reportData) > 0): ?>
                    <div style="overflow-x: auto;">
                        <table id="reportTable">
                            <thead>
                                <tr>
                                    <?php
                                    switch ($report_type) {
                                        case 'sales_summary':
                                            echo '<th>Transaction No.</th><th>Date</th><th>Customer</th><th>Cashier</th><th>Items</th><th>Total</th><th>Discount</th><th>Subtotal</th><th>Status</th><th class="no-print">Actions</th>';
                                            break;

                                        case 'transaction_history':
                                            echo '<th>Date</th><th>Trans #</th><th>Customer</th><th>Cashier</th><th>Items</th><th>Total</th><th>Payment</th><th>Status</th><th class="no-print">Actions</th>';
                                                    break;

                                        case 'product_catalog':
                                            echo '<th>Brand</th><th>Product Name</th><th>Category</th><th>Variants</th><th>Stock</th><th>Status</th><th class="no-print">Actions</th>';
                                            break;

                                        case 'customers':
                                            echo '<th>Date Added</th><th>Name / FB</th><th>Contact</th><th>Address</th><th>Orders</th><th>Spent</th><th class="no-print">Actions</th>';
                                            break;

                                        case 'audit_logs':
                                            echo '<th>Date</th><th>Type</th><th>Items</th><th>Total Variance</th><th>Initiated By</th><th>Status</th><th>Approved By</th><th class="no-print">Actions</th>';
                                            break;

                                        case 'activity_logs':
                                            if (($activity_filter ?? '') === 'void_items') {
                                                echo '<th>Date</th><th>Brand</th><th>Product</th><th>Processed By</th><th>Type</th><th>Source</th><th class="no-print">Actions</th>';
                                            } else {
                                                echo '<th>Date</th><th>Type</th><th>Reference #</th><th>Brand</th><th>Product</th><th>SKU</th><th>Variant</th><th>Qty Purchased</th><th>Prev. Stock</th><th>New Stock</th><th>Processed By</th><th>Source</th><th class="no-print">Actions</th>';
                                            }
                                            break;


                                        case 'product_sales':
                                            echo '<th>Brand</th><th>Product</th><th>Category</th><th>SKU</th><th>Size</th><th>Color</th><th>Units Sold</th><th>Cost Price</th><th>Selling Price</th><th>Revenue</th><th>Profit</th><th>Margin %</th>';
                                            break;




                                        case 'top_selling':
                                            echo '<th>#</th><th>Brand</th><th>Product</th><th>Category</th><th>Units Sold</th><th>Revenue</th><th>Profit</th><th>Sales Count</th><th>Avg Qty/Sale</th>';
                                            break;




                                        case 'purchase_orders':
                                            echo '<th>PO Number</th><th>Supplier</th><th>Order Date</th><th>Expected Delivery</th><th>Actual Delivery</th><th>Items</th><th>Quantity</th><th>Total</th><th>Status</th><th>Payment</th><th>Ordered By</th>';
                                            break;

                                        case 'x_read':
                                            echo '<th>Shift #</th><th>Cashier</th><th>Opened At</th><th>Closed At</th><th>Opening Bal.</th><th>Total Sales</th><th>Transactions</th><th>Items</th><th>Status</th>';
                                            break;

                                        case 'z_read':
                                            echo '<th>Date</th><th>Subtotal</th><th>VAT</th><th>Discounts</th><th>Returns</th><th>Total</th><th>Items Sold</th><th>Transactions</th><th>Generated At</th>';
                                            break;

                                        case 'stock_performance':
                                            echo '<th>Brand</th><th>Product</th><th>SKU</th><th>Sold</th><th>Stock</th><th>Sell-Through</th><th>Age (Days)</th><th>Last Sale</th>';
                                            break;

                                        case 'receiving_history':
                                            echo '<th>Date</th><th>Stock-In #</th><th>PO #</th><th>Brand</th><th>Product</th><th>SKU</th><th>Qty</th><th>Cost</th><th>Subtotal</th>';
                                            break;



                                        case 'sales_trends':
                                            echo '<th>Date / Label</th><th>Value</th>';
                                            break;
                                    }
                                    ?>
                                </tr>
                            </thead>
                            <tbody>
                                <?php
                                $row_num = 1;
                                foreach ($reportData as $row):
                                    switch ($report_type) {

                                        case 'sales_summary':
                                            ?>
                                                        <tr>
                                                            <td><strong><?php echo htmlspecialchars($row['Transaction_Number']); ?></strong></td>
                                                            <td><?php echo htmlspecialchars($row['Sale_Date']); ?></td>
                                                            <td><?php echo htmlspecialchars($row['Customer_Name'] ?? 'Walk-in'); ?></td>
                                                            <td><?php echo htmlspecialchars($row['Cashier']); ?></td>
                                                            <td><?php echo $row['Total_Items']; ?></td>
                                                            <td>₱<?php echo number_format($row['Subtotal'], 2); ?></td>
                                                            <td class="text-danger">-₱<?php echo number_format($row['Discount_Amount'], 2); ?></td>
                                                            <td><strong>₱<?php echo number_format($row['Total'], 2); ?></strong></td>
                                                            <td><span
                                                                    class="status-badge status-<?php echo strtolower($row['Status']); ?>"><?php echo htmlspecialchars($row['Status']); ?></span>
                                                            </td>
                                                            <td class="no-print">
                                                                <div class="action-buttons">
                                                                    <button class="btn btn-sm btn-info" onclick="viewSaleDetails(<?php echo $row['Sale_ID']; ?>)" title="View Details">
                                                                        <i class="fas fa-eye"></i>
                                                                    </button>
                                                                    <?php if ($Role === 'ADMIN' && in_array($row['Status'], ['COMPLETED', 'DELIVERED'])): ?>
                                                                        <!-- <button class="btn btn-sm btn-danger" onclick="voidSale(<?php echo $row['Sale_ID']; ?>, '<?php echo addslashes($row['Transaction_Number']); ?>')" title="Void Transaction">
                                                                            <i class="fas fa-ban"></i> Void
                                                                        </button> -->
                                                                    <?php endif; ?>
                                                                </div>
                                                            </td>
                                                        </tr>
                                                        <?php
                                                        break;

                                        case 'transaction_history':
                                            ?>
                                                        <tr>
                                                            <td><?php echo htmlspecialchars($row['Sale_Date']); ?></td>
                                                            <td><strong><?php echo htmlspecialchars($row['Transaction_Number']); ?></strong></td>
                                                            <td><?php echo htmlspecialchars($row['Customer_Name'] ?? 'Walk-in'); ?></td>
                                                            <td><?php echo htmlspecialchars($row['Cashier']); ?></td>
                                                            <td><?php echo $row['Total_Items']; ?></td>
                                                            <td><strong>₱<?php echo number_format($row['Total'], 2); ?></strong></td>
                                                            <td><?php echo htmlspecialchars($row['Payment_Method']); ?></td>
                                                            <td><span class="status-badge status-<?php echo strtolower($row['Status']); ?>"><?php echo htmlspecialchars($row['Status']); ?></span></td>
                                                            <td class="no-print">
                                                                <div class="action-buttons">
                                                                    <button class="btn btn-sm btn-info" onclick="viewSaleDetails(<?php echo $row['Sale_ID']; ?>)" title="View Details">
                                                                        <i class="fas fa-eye"></i>
                                                                    </button>
                                                                    <?php if ($Role === 'ADMIN' && in_array($row['Status'], ['COMPLETED', 'DELIVERED'])): ?>
                                                                        <button class="btn btn-sm btn-danger" onclick="voidSale(<?php echo $row['Sale_ID']; ?>, '<?php echo addslashes($row['Transaction_Number']); ?>')" title="Void Transaction">
                                                                            <i class="fas fa-ban"></i> Void
                                                                        </button>
                                                                    <?php endif; ?>
                                                                </div>
                                                            </td>
                                                        </tr>
                                                        <?php
                                                        break;



                                        case 'product_catalog':
                                            ?>
                                                        <tr>
                                                            <td><?php echo htmlspecialchars($row['Brand']); ?></td>
                                                            <td><strong><?php echo htmlspecialchars($row['Product_Name']); ?></strong></td>
                                                            <td><?php echo htmlspecialchars($row['Category_Name']); ?></td>
                                                            <td><span class="badge"><?php echo $row['Variant_Count']; ?> Variants</span></td>
                                                            <td>
                                                                <span
                                                                    class="badge <?php echo $row['Total_Stock'] <= 2 ? 'variance-neg' : 'variance-pos'; ?>"
                                                                    style="color:white; padding: 4px 8px; border-radius: 4px;">
                                                                    <?php echo $row['Total_Stock']; ?> in stock
                                                                </span>
                                                            </td>
                                                            <td><span
                                                                    class="status-badge status-<?php echo strtolower($row['Status']); ?>"><?php echo $row['Status']; ?></span>
                                                            </td>
                                                            <td class="no-print">
                                                                <div class="action-buttons">
                                                                    <button class="btn btn-sm btn-secondary"
                                                                        onclick="viewVariants(<?php echo $row['Product_ID']; ?>)" title="View Variants">
                                                                        <i class="fas fa-layer-group"></i>
                                                                    </button>
                                                                    <?php if (in_array($Role, ['ADMIN', 'INVENTORY_STAFF'])): ?>
                                                                            <button class="btn btn-sm btn-info"
                                                                                onclick="openEditProductModal(<?php echo $row['Product_ID']; ?>)"
                                                                                title="Edit Product">
                                                                                <i class="fas fa-edit"></i>
                                                                            </button>
                                                                    <?php endif; ?>
                                                                </div>
                                                            </td>
                                                        </tr>
                                                        <?php
                                                        break;

                                        case 'customers':
                                            ?>
                                                        <tr>
                                                            <td><?php echo date('M d, Y', strtotime($row['Created_At'])); ?></td>
                                                            <td>
                                                                <div style="font-weight: 600;">
                                                                    <?php echo htmlspecialchars(trim($row['First_Name'] . ' ' . $row['Last_Name']) ?: 'Unnamed'); ?>
                                                                </div>
                                                                <div style="font-size: 0.8em; color: var(--text-secondary);">
                                                                    <?php echo htmlspecialchars($row['FB_Name'] ? 'FB: ' . $row['FB_Name'] : ''); ?>
                                                                </div>
                                                            </td>
                                                            <td><?php echo htmlspecialchars($row['Contact_Number'] ?: '-'); ?></td>
                                                            <td><?php echo htmlspecialchars($row['Delivery_Address'] ?: '-'); ?></td>
                                                            <td><span class="badge"><?php echo $row['Total_Orders']; ?></span></td>
                                                            <td><strong>₱<?php echo number_format($row['Total_Spent'], 2); ?></strong></td>
                                                            <td class="no-print">
                                                                <div class="action-buttons">
                                                                    <button class="btn btn-sm btn-info"
                                                                        onclick='openEditCustomerModal(<?php echo json_encode($row); ?>)'
                                                                        title="Edit Customer">
                                                                        <i class="fas fa-edit"></i>
                                                                    </button>
                                                                    <button class="btn btn-sm btn-secondary"
                                                                        onclick="viewCustomerOrderHistory(<?php echo $row['Customer_ID']; ?>, '<?php echo addslashes($row['First_Name'] . ' ' . $row['Last_Name']); ?>')"
                                                                        title="View History">
                                                                        <i class="fas fa-history"></i>
                                                                    </button>
                                                                </div>
                                                            </td>
                                                        </tr>
                                                        <?php
                                                        break;



                                        case 'product_sales':
                                            ?>
                                                        <tr>
                                                            <td><?php echo htmlspecialchars($row['Brand']); ?></td>
                                                            <td><?php echo htmlspecialchars($row['Product_Name']); ?></td>
                                                            <td><?php echo htmlspecialchars($row['Category_Name']); ?></td>
                                                            <td><?php echo htmlspecialchars($row['SKU']); ?></td>
                                                            <td><?php echo htmlspecialchars($row['Size']); ?></td>
                                                            <td><?php echo htmlspecialchars($row['Color_Name']); ?></td>
                                                            <td><strong><?php echo $row['Units_Sold']; ?></strong></td>
                                                            <td>₱<?php echo number_format($row['Cost_Price'], 2); ?></td>
                                                            <td>₱<?php echo number_format($row['Selling_Price'], 2); ?></td>
                                                            <td><strong>₱<?php echo number_format($row['Total_Revenue'], 2); ?></strong></td>
                                                            <td>
                                                                <strong>₱<?php echo number_format($row['Total_Profit'], 2); ?></strong>
                                                            </td>
                                                            <td><?php echo $row['Profit_Margin']; ?>%</td>
                                                        </tr>
                                                        <?php
                                                        break;




                                        case 'top_selling':
                                            ?>
                                                        <tr>
                                                            <td><?php echo $row_num++; ?></td>
                                                            <td><?php echo htmlspecialchars($row['Brand']); ?></td>
                                                            <td><?php echo htmlspecialchars($row['Product_Name']); ?></td>
                                                            <td><?php echo htmlspecialchars($row['Category_Name']); ?></td>
                                                            <td><strong><?php echo $row['Total_Sold']; ?></strong></td>
                                                            <td>₱<?php echo number_format($row['Total_Revenue'], 2); ?></td>
                                                            <td>₱<?php echo number_format($row['Total_Profit'], 2); ?></td>
                                                            <td><?php echo $row['Number_of_Sales']; ?></td>
                                                            <td><?php echo $row['Avg_Quantity_Per_Sale']; ?></td>
                                                        </tr>
                                                        <?php
                                                        break;




                                        case 'purchase_orders':
                                            ?>
                                                        <tr>
                                                            <td><strong><?php echo htmlspecialchars($row['PO_Number']); ?></strong></td>
                                                            <td><?php echo htmlspecialchars($row['Supplier_Name']); ?></td>
                                                            <td><?php echo date('M d, Y', strtotime($row['Order_Date'])); ?></td>
                                                            <td><?php echo $row['Expected_Delivery'] ? date('M d, Y', strtotime($row['Expected_Delivery'])) : '-'; ?>
                                                            </td>
                                                            <td><?php echo $row['Actual_Delivery'] ? date('M d, Y', strtotime($row['Actual_Delivery'])) : '-'; ?>
                                                            </td>
                                                            <td><?php echo $row['Total_Items']; ?></td>
                                                            <td><?php echo $row['Total_Quantity']; ?></td>
                                                            <td><strong>₱<?php echo number_format($row['Subtotal'], 2); ?></strong></td>
                                                            <td><span
                                                                    class="status-badge status-<?php echo strtolower($row['Status']); ?>"><?php echo htmlspecialchars($row['Status']); ?></span>
                                                            </td>
                                                            <td><?php echo htmlspecialchars($row['Payment_Status']); ?></td>
                                                            <td><?php echo htmlspecialchars($row['Ordered_By']); ?></td>
                                                        </tr>
                                                        <?php
                                                        break;

                                        case 'x_read':
                                            ?>
                                                        <tr>
                                                            <td><strong>#<?php echo $row['Drawer_ID']; ?></strong></td>
                                                            <td><?php echo htmlspecialchars($row['First_Name'] . ' ' . $row['Last_Name']); ?></td>
                                                            <td><?php echo date('M d, Y h:i A', strtotime($row['Opened_At'])); ?></td>
                                                            <td><?php echo $row['Closed_At'] ? date('M d, Y h:i A', strtotime($row['Closed_At'])) : '-'; ?>
                                                            </td>
                                                            <td>₱<?php echo number_format($row['Opening_Balance'], 2); ?></td>
                                                            <td><strong>₱<?php echo number_format($row['Total_Sales'], 2); ?></strong></td>
                                                            <td><?php echo $row['Trans_Count']; ?></td>
                                                            <td><?php echo $row['Items_Count']; ?></td>
                                                            <td><span
                                                                    class="status-badge status-<?php echo strtolower($row['Status']); ?>"><?php echo $row['Status']; ?></span>
                                                            </td>
                                                        </tr>
                                                        <?php
                                                        break;

                                        case 'z_read':
                                            ?>
                                                        <tr>
                                                            <td><strong><?php echo date('M d, Y', strtotime($row['Date'])); ?></strong></td>
                                                            <td>₱<?php echo number_format($row['Total_Sales'], 2); ?></td>
                                                            <td>₱<?php echo number_format($row['Total_VAT'], 2); ?></td>
                                                            <td>₱<?php echo number_format($row['Total_Discounts'], 2); ?></td>
                                                            <td>₱<?php echo number_format($row['Total_Returns'], 2); ?></td>
                                                            <td><strong>₱<?php echo number_format($row['Net_Sales'], 2); ?></strong></td>
                                                            <td><?php echo $row['Items_Sold']; ?></td>
                                                            <td><?php echo $row['Transactions_Count']; ?></td>
                                                            <td><?php echo $row['Generated_At'] ? date('M d, Y h:i A', strtotime($row['Generated_At'])) : '<em style="color:var(--text-secondary)">Pending</em>'; ?></td>
                                                        </tr>
                                                        <?php
                                                        break;

                                        case 'audit_logs':
                                            ?>
                                                        <tr>
                                                            <td><strong><?php echo date('M d, Y', strtotime($row['Audit_Date'])); ?></strong></td>
                                                            <td><?php echo $row['Audit_Type']; ?></td>
                                                            <td><?php echo $row['Total_Items']; ?></td>
                                                            <td>
                                                                <span
                                                                    class="variance-badge <?php echo $row['Total_Variance'] > 0 ? 'variance-neg' : 'variance-zero'; ?>">
                                                                    <?php echo $row['Total_Variance']; ?>
                                                                </span>
                                                            </td>
                                                            <td><?php echo htmlspecialchars($row['Initiator']); ?></td>
                                                            <td><span
                                                                    class="status-badge status-<?php echo strtolower($row['Status']); ?>"><?php echo $row['Status']; ?></span>
                                                            </td>
                                                            <td><?php echo $row['Approver'] ?: '-'; ?></td>
                                                            <td class="no-print">
                                                                <div class="action-buttons">
                                                                    <button class="btn btn-sm btn-info"
                                                                        onclick="viewAuditDetails(<?php echo $row['Audit_ID']; ?>, '<?php echo $row['Audit_Date']; ?>', '<?php echo $row['Audit_Type']; ?>')"
                                                                        title="View Details">
                                                                        <i class="fas fa-eye"></i>
                                                                    </button>
                                                                </div>
                                                            </td>
                                                        </tr>
                                                        <?php
                                                        break;

                                        case 'stock_performance':
                                            ?>
                                                        <tr>
                                                            <td><?php echo htmlspecialchars($row['Brand']); ?></td>
                                                            <td><?php echo htmlspecialchars($row['Product_Name']); ?></td>
                                                            <td><?php echo htmlspecialchars($row['SKU']); ?></td>
                                                            <td><?php echo $row['Units_Sold']; ?></td>
                                                            <td><?php echo $row['Current_Stock']; ?></td>
                                                            <td>
                                                                <div class="progress-bar">
                                                                    <div class="progress-fill"
                                                                        style="width: <?php echo min(100, $row['Sell_Through_Rate']); ?>%"></div>
                                                                </div>
                                                                <small><?php echo $row['Sell_Through_Rate']; ?>%</small>
                                                            </td>
                                                            <td><?php echo $row['Days_In_Stock']; ?></td>
                                                            <td><?php echo $row['Last_Sale_Date'] ? date('M d, Y', strtotime($row['Last_Sale_Date'])) : '-'; ?>
                                                            </td>
                                                        </tr>
                                                        <?php
                                                        break;

                                        case 'receiving_history':
                                            ?>
                                                        <tr>
                                                            <td><?php echo date('M d, Y', strtotime($row['Transaction_Date'])); ?></td>
                                                            <td><?php echo htmlspecialchars($row['Transaction_Number']); ?></td>
                                                            <td><?php echo htmlspecialchars($row['PO_Number'] ?? '-'); ?></td>
                                                            <td><?php echo htmlspecialchars($row['Brand']); ?></td>
                                                            <td><?php echo htmlspecialchars($row['Product_Name']); ?></td>
                                                            <td><?php echo htmlspecialchars($row['SKU']); ?></td>
                                                            <td><?php echo $row['Received_Qty']; ?></td>
                                                            <td>₱<?php echo number_format($row['Cost_Price'], 2); ?></td>
                                                            <td><strong>₱<?php echo number_format($row['Subtotal'], 2); ?></strong></td>
                                                        </tr>
                                                        <?php
                                                        break;

                                        case 'activity_logs':
                                            ?>
                                                                                        <?php
                                                                                            $isDamaged = stripos($row['Notes'] ?? '', '[DAMAGED PRODUCT]') !== false || (isset($row['Is_Damaged']) && $row['Is_Damaged'] === 'YES');
                                                                                            $qtyChanged = $row['Qty_Changed'] ?? '';
                                                                                            $qtyDisplay = $isDamaged ? abs($qtyChanged) : $qtyChanged;
                                                                                            $qtyColor = ($isDamaged || ($qtyChanged !== '' && $qtyChanged < 0)) ? '#e74c3c' : '#2ecc71';
                                                                                            $entryDate = $row['Entry_Date'] ?? $row['Transaction_Date'] ?? '';
                                                                                            $rawNotes = $row['Notes'] ?? '';
                                                                                            $cartRefNumber = '';
                                                                                            if (strtoupper($row['Source'] ?? '') === 'CART') {
                                                                                                if (preg_match('/Sale\s*#\s*([^\|\s]+)/i', $rawNotes, $match)) {
                                                                                                    $cartRefNumber = $match[1];
                                                                                                } elseif (preg_match('/Transaction\s*#\s*([^\|\s]+)/i', $rawNotes, $match)) {
                                                                                                    $cartRefNumber = $match[1];
                                                                                                }
                                                                                            }
                                                                                            $referenceNumber = $row['Reference_Number'] ?? ($row['Transaction_Number'] ?? ($cartRefNumber ?: '—'));
                                                                                            $extractedNotes = preg_replace('/\[DAMAGED PRODUCT\]\s*/i', '', $rawNotes);
                                                                                            $extractedNotes = preg_replace('/^\s*\[ADJUSTMENT[^\]]*\][^\.]*\.\s*/i', '', $extractedNotes);
                                                                                            if (preg_match('/Note:\s*(.+)$/i', $extractedNotes, $noteMatch)) {
                                                                                                $extractedNotes = trim($noteMatch[1]);
                                                                                            }
                                                                                            $extractedNotes = trim($extractedNotes, ". \t\n\r");
                                                                                            $notes = htmlspecialchars($extractedNotes);
                                                                                            $activityType = strtoupper(trim($row['Activity_Type'] ?? ''));
                                                                                            $activitySource = strtoupper(trim($row['Source'] ?? 'TRANSACTION'));
                                                                                            $isVoided = stripos($rawNotes, 'Voided Transaction') !== false || str_contains($activityType, 'VOID');
                                                                                            $originalSaleNumber = $row['Related_Sale_Number'] ?? '';
                                                                                            $badgeLabel = $activityType ?: $activitySource;
                                                                                            $badgeColor = '#95a5a6';
                                                                                            $rowBorder = '';
                                                                                            if ($isDamaged) {
                                                                                                $badgeLabel = 'DAMAGED PRODUCT';
                                                                                                $badgeColor = '#e67e22';
                                                                                                $rowBorder = 'border-left: 3px solid #e67e22;';
                                                                                            } elseif ($isVoided) {
                                                                                                $badgeLabel = 'REFUND';
                                                                                                $badgeColor = '#e74c3c';
                                                                                                $rowBorder = 'border-left: 3px solid #e74c3c;';
                                                                                            } elseif ($activityType === 'REFUND') {
                                                                                                $badgeLabel = 'REFUND';
                                                                                                $badgeColor = '#e74c3c';
                                                                                                $rowBorder = 'border-left: 3px solid #e74c3c;';
                                                                                            } elseif ($activityType === 'SALE') {
                                                                                                $badgeLabel = 'SALE';
                                                                                                $badgeColor = '#2ecc71';
                                                                                                $rowBorder = 'border-left: 3px solid #2ecc71;';
                                                                                            } elseif ($activityType === 'PURCHASE ORDER' || $activityType === 'PURCHASE') {
                                                                                                $badgeLabel = 'PURCHASE ORDER';
                                                                                                $badgeColor = '#3498db';
                                                                                                $rowBorder = 'border-left: 3px solid #3498db;';
                                                                                            } elseif ($activitySource === 'CART') {
                                                                                                $badgeLabel = str_contains(strtoupper($activityType), 'VOID') ? 'VOID ITEM' : ($activityType ?: 'CART ACTION');
                                                                                                $badgeColor = '#9b59b6';
                                                                                                $rowBorder = 'border-left: 3px solid #9b59b6;';
                                                                                            } elseif ($activityType === 'ADJUSTMENT') {
                                                                                                $badgeLabel = 'ADJUSTMENT';
                                                                                                $badgeColor = '#f1c40f';
                                                                                                $rowBorder = 'border-left: 3px solid #f1c40f;';
                                                                                            }
                                                                                            // badge class mapping for consistent styling
                                                                                            $badgeClass = 'activity-badge';
                                                                                            if ($isDamaged) {
                                                                                                $badgeClass .= ' activity-badge-damaged';
                                                                                            } elseif ($isVoided || $activityType === 'REFUND') {
                                                                                                $badgeClass .= ' activity-badge-refund';
                                                                                            } elseif ($activityType === 'SALE') {
                                                                                                $badgeClass .= ' activity-badge-sale';
                                                                                            } elseif ($activityType === 'PURCHASE ORDER' || $activityType === 'PURCHASE') {
                                                                                                $badgeClass .= ' activity-badge-po';
                                                                                            } elseif ($activitySource === 'CART') {
                                                                                                $badgeClass .= ' activity-badge-cart';
                                                                                            } elseif ($activityType === 'ADJUSTMENT') {
                                                                                                $badgeClass .= ' activity-badge-adjust';
                                                                                            }
                                                                                            $variantLabel = trim(($row['Size'] ?? '') . ' / ' . ($row['Color_Name'] ?? '')) ?: '—';
                                                                                            $sourceLabel = '';
                                                                                            if ($isDamaged) {
                                                                                                $sourceLabel = $notes ? 'Note: ' . $notes : 'Damaged Product';
                                                                                            } elseif ($isVoided) {
                                                                                                if ($originalSaleNumber) {
                                                                                                    $sourceLabel = 'Refund of ' . $originalSaleNumber;
                                                                                                } elseif ($cartRefNumber) {
                                                                                                    $sourceLabel = 'Refund of Sale #' . $cartRefNumber;
                                                                                                } else {
                                                                                                    $sourceLabel = $notes ? 'Refund note: ' . $notes : 'Refund Transaction';
                                                                                                }
                                                                                            } elseif ($activityType === 'PURCHASE ORDER') {
                                                                                                if (preg_match('/Received\s*([0-9]+),\s*Returned\s*([0-9]+)\.\s*Rider:\s*([^\.]+)\.?/i', $row['Notes'] ?? '', $poMatch)) {
                                                                                                    $sourceLabel = 'Received ' . $poMatch[1] . ', Returned ' . $poMatch[2] . '. Rider: ' . trim($poMatch[3]);
                                                                                                } else {
                                                                                                    $sourceLabel = 'Note: ' . ($notes ?: 'Purchase order activity');
                                                                                                }
                                                                                            } elseif ($activityType === 'SALE') {
                                                                                                $sourceLabel = (strtoupper(trim($row['is_Online'] ?? 'No')) === 'YES') ? 'Online Customer' : 'Walk-in Customer';
                                                                                            } else {
                                                                                                $sourceLabel = $activitySource;
                                                                                            }
                                                                                            $actionData = json_encode([
                                                                                                'Entry_Date' => $entryDate,
                                                                                                'Activity_Type' => $activityType,
                                                                                                'Activity_ID' => $row['Activity_ID'] ?? null,
                                                                                                'Sale_ID' => $row['Sale_ID'] ?? null,
                                                                                                'Reference_Number' => $referenceNumber,
                                                                                                'Related_Sale_Number' => $originalSaleNumber,
                                                                                                'Brand' => $row['Brand'] ?? '',
                                                                                                'Product_Name' => $row['Product_Name'] ?? '',
                                                                                                'SKU' => $row['SKU'] ?? '',
                                                                                                'Variant' => $variantLabel,
                                                                                                'Qty_Changed' => $qtyDisplay,
                                                                                                'Previous_Stock' => $row['Previous_Stock'] ?? '',
                                                                                                'New_Stock' => $row['New_Stock'] ?? '',
                                                                                                'Processed_By' => $row['Processed_By'] ?? '',
                                                                                                'Source' => $sourceLabel,
                                                                                                'Notes' => $notes,
                                                                                            ], JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP);
                                                                                        ?>
                                                                                        <?php if (($activity_filter ?? '') === 'void_items'): ?>
                                                                                            <?php
                                                                                                // Extract product name from item details (Notes)
                                                                                                $details = $row['Notes'] ?? '';
                                                                                                $detailsClean = preg_replace('/\[.*?\]/', '', $details);
                                                                                                $productName = '';
                                                                                                if (preg_match('/["\']([^"\']+)["\']/', $detailsClean, $m)) {
                                                                                                    $productName = trim($m[1]);
                                                                                                } else {
                                                                                                    $productName = preg_replace('/\b(Removed|Cleared|from cart|from the cart)\b/i', '', $detailsClean);
                                                                                                    $productName = trim($productName, " \t\n\r\"'-.()");
                                                                                                }
                                                                                                // Derive brand as first word of product name if available
                                                                                                $brandPart = '';
                                                                                                if ($productName !== '') {
                                                                                                    $parts = preg_split('/\s+/', $productName);
                                                                                                    $brandPart = $parts[0] ?? '';
                                                                                                }
                                                                                                $displayDate = $entryDate ? date('M d, Y h:i A', strtotime($entryDate)) : '—';
                                                                                            ?>
                                                                                            <tr style="<?php echo $rowBorder; ?>">
                                                                                                <td><?php echo htmlspecialchars($displayDate); ?></td>
                                                                                                <td><?php echo htmlspecialchars($brandPart ?: ($row['Brand'] ?? '—')); ?></td>
                                                                                                <td><?php echo htmlspecialchars($productName ?: ($row['Product_Name'] ?? '—')); ?></td>
                                                                                                <td><?php echo htmlspecialchars($row['Processed_By'] ?? '—'); ?></td>
                                                                                                <td>
                                                                                                    <span class="<?php echo $badgeClass; ?>" title="<?php echo htmlspecialchars($badgeLabel); ?>">
                                                                                                        <?php echo htmlspecialchars($badgeLabel); ?>
                                                                                                    </span>
                                                                                                </td>
                                                                                                <td style="font-size: 0.82rem; color: var(--text-secondary); max-width: 200px;">
                                                                                                    <?php echo $sourceLabel; ?>
                                                                                                </td>
                                                                                                <td class="no-print" style="text-align:center;">
                                                                                                    <button class="btn btn-sm btn-danger" onclick='viewActivityLogRow(<?php echo $actionData; ?>)' title="View Details">
                                                                                                        <i class="fas fa-eye"></i> View
                                                                                                    </button>
                                                                                                </td>
                                                                                            </tr>
                                                                                        <?php else: ?>
                                                                                            <tr style="<?php echo $rowBorder; ?>">
                                                                                                <td><?php echo $entryDate ? date('M d, Y h:i A', strtotime($entryDate)) : '—'; ?></td>
                                                                                                <td>
                                                                                                    <span class="<?php echo $badgeClass; ?>" title="<?php echo htmlspecialchars($badgeLabel); ?>">
                                                                                                        <?php echo htmlspecialchars($badgeLabel); ?>
                                                                                                    </span>
                                                                                                </td>
                                                                                                <td><strong><?php echo htmlspecialchars($referenceNumber); ?></strong></td>
                                                                                                <td><?php echo htmlspecialchars($row['Brand'] ?? '—'); ?></td>
                                                                                                <td><?php echo htmlspecialchars($row['Product_Name'] ?? '—'); ?></td>
                                                                                                <td><code><?php echo htmlspecialchars($row['SKU'] ?? '—'); ?></code></td>
                                                                                                <td><?php echo htmlspecialchars($variantLabel); ?></td>
                                                                                                <td style="color: <?php echo $qtyColor; ?>; font-weight: 700;">
                                                                                                    <?php echo $qtyDisplay !== '' ? $qtyDisplay : '—'; ?>
                                                                                                </td>
                                                                                                <td><?php echo htmlspecialchars($row['Previous_Stock'] ?? '—'); ?></td>
                                                                                                <td><?php echo htmlspecialchars($row['New_Stock'] ?? '—'); ?></td>
                                                                                                <td><?php echo htmlspecialchars($row['Processed_By'] ?? '—'); ?></td>
                                                                                                <td style="font-size: 0.82rem; color: var(--text-secondary); max-width: 200px;">
                                                                                                    <?php echo $sourceLabel; ?>
                                                                                                </td>
                                                                                                <td class="no-print" style="text-align:center;">
                                                                                                    <button class="btn btn-sm btn-danger" onclick='viewActivityLogRow(<?php echo $actionData; ?>)' title="View Details">
                                                                                                        <i class="fas fa-eye"></i> View
                                                                                                    </button>
                                                                                                </td>
                                                                                            </tr>
                                                                                        <?php endif; ?>
                                                                                        <?php
                                                                                        break;
                                    }
                                endforeach;
                                ?>
                                    </tbody>
                                </table>
                            </div>

                            <?php if (in_array($report_type, ['sales_summary', 'transaction_history', 'activity_logs']) && $totalPages > 1): ?>
                                <?php
                                    // preserve relevant extra filter param depending on report
                                    $extraParam = '';
                                    if ($report_type === 'activity_logs') {
                                        $extraParam = '&activity_filter=' . urlencode($activity_filter ?? 'all');
                                    } else {
                                        $extraParam = '&status_filter=' . urlencode($status_filter ?? 'all');
                                    }
                                ?>
                                            <div class="pagination no-print">
                                                <?php if ($p > 1): ?>
                                                                <a href="?report_type=<?php echo $report_type; ?>&p=<?php echo $p - 1; ?>&date_from=<?php echo $date_from; ?>&date_to=<?php echo $date_to; ?><?php echo $extraParam; ?>"
                                                                    class="page-link">
                                                                    <i class="fas fa-chevron-left"></i>
                                                                </a>
                                                                <?php
                                                endif; ?>

                                                <div class="page-info">
                                                    Page <?php echo $p; ?> of <?php echo $totalPages; ?>
                                                </div>

                                                <?php if ($p < $totalPages): ?>
                                                                <a href="?report_type=<?php echo $report_type; ?>&p=<?php echo $p + 1; ?>&date_from=<?php echo $date_from; ?>&date_to=<?php echo $date_to; ?><?php echo $extraParam; ?>"
                                                                    class="page-link">
                                                                    <i class="fas fa-chevron-right"></i>
                                                                </a>
                                                                <?php
                                                endif; ?>
                                            </div>
                                            <?php
                            endif; ?>

                            <?php
            else: ?>
                            <div class="empty-state">
                                <i class="fas fa-chart-line"></i>
                                <h3>No Data Found</h3>
                                <p>No data available for the selected filters and date range.</p>
                            </div>
                            <?php
            endif; ?>
        </div>
    </div>

    <!-- External JavaScript -->
    <form id="voidSaleForm" method="POST" action="reports.php" style="display:none;">
        <input type="hidden" name="action" value="void_sale">
        <input type="hidden" name="sale_id" id="void_sale_id">
        <input type="hidden" name="reason" id="void_sale_reason">
        <input type="hidden" name="Transaction_Number" id="void_sale_transaction">
    </form>

    <div id="passwordConfirmModal" class="modal">
        <div class="modal-content" style="max-width: 420px;">
            <div class="modal-header"
                style="position:relative; display:flex; align-items:center; gap:10px; padding-right:36px;">
                <i id="passwordConfirmIcon" class="fas fa-shield-alt" style="color:#27ae60; font-size:1.3rem;"></i>
                <h2 style="margin:0;">Confirm Action</h2>
                <span class="close" onclick="closePasswordConfirmModal()"
                    style="position:absolute; top:15%; right:12px; transform:translateY(-50%); line-height:1;">&times;</span>
            </div>

            <div style="margin: 18px 0 20px; padding: 14px 16px; background: #f0f0f0; border-radius: 8px; border-left: 4px solid #c11b17; color: #1a1a1a; font-size: 0.93rem; line-height: 1.55;"
                id="password_confirm_message">
                Please enter your password to confirm this action.
            </div>

            <div id="password_confirm_reason_group" class="form-group" style="display:none; margin-bottom: 20px;">
                <label>Reason <span style="color:#e74c3c;">*</span></label>
                <textarea id="password_confirm_reason" rows="3" placeholder="Provide a reason for this action..."
                    style="width:100%; border-radius:6px; border:1px solid var(--border-color); padding:10px; font-family:inherit;"></textarea>
            </div>

            <div class="form-group" style="position:relative;">
                <label>Your Password <span style="color:#e74c3c;">*</span></label>
                <input type="password" id="generic_auth_password" placeholder="Enter your password to proceed..."
                    style="padding-right: 42px;" onkeydown="if(event.key === 'Enter') confirmActionWithPassword()">
                <button type="button"
                    onclick="(function(){var i=document.getElementById('generic_auth_password');i.type=i.type==='password'?'text':'password';})()"
                    style="position:absolute;right:10px;top:34px;background:none;border:none;cursor:pointer;color:var(--text-secondary,#888);font-size:0.95rem;"
                    title="Show/hide password">
                    <i class="fas fa-eye"></i>
                </button>
            </div>

            <div style="display:flex; gap:10px; margin-top:6px;">
                <button type="button" id="passwordConfirmBtn" class="btn btn-primary"
                    style="flex:2; background-color: #2c3e50; border-color: #2c3e50;"
                    onclick="confirmActionWithPassword()">
                    <i class="fas fa-check-circle"></i> Confirm
                </button>
            </div>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/flatpickr"></script>
    <script src="functionality.js"></script>
    <script>
        // Initialize flatpickr on date inputs in activity filter
        document.addEventListener('DOMContentLoaded', function () {
            if (window.flatpickr) {
                        flatpickr('.date-picker', {
                            dateFormat: 'Y-m-d',
                            altInput: true,
                            altFormat: 'd/m/Y',
                            altInputClass: 'flatpickr-alt',
                            allowInput: true,
                            clickOpens: true,
                            onChange: function(selectedDates, dateStr, instance) {
                                // small timeout to ensure native input updated then submit
                                const f = document.getElementById('activityFilterForm');
                                if (f) setTimeout(() => f.submit(), 60);
                            }
                        });
            }
        });
        function toggleDropdown(button) {
            const parent = button.closest('.nav-item-dropdown');
            const isOpen = parent.classList.contains('open');

            // Close all other dropdowns
            document.querySelectorAll('.nav-item-dropdown').forEach(item => {
                if (item !== parent) item.classList.remove('open');
            });

            // Toggle current
            parent.classList.toggle('open');
        }

        // Close dropdowns when clicking outside
        document.addEventListener('click', function (event) {
            if (!event.target.closest('.nav-item-dropdown')) {
                document.querySelectorAll('.nav-item-dropdown').forEach(item => {
                    item.classList.remove('open');
                });
            }
        });

        function viewAuditDetails(auditId, date, type) {
            // Show loading or clear previous
            const container = document.getElementById('auditDetailsContent');
            container.innerHTML = '<tr><td colspan="5" style="text-align:center;">Loading...</td></tr>';
            document.getElementById('auditDetailTitle').textContent = type + ' Audit Details - ' + date;
            document.getElementById('auditModal').style.display = 'block';

            fetch('reports.php?get_audit_details=' + auditId)
                .then(response => response.json())
                .then(data => {
                    let html = '';
                    data.forEach(item => {
                        const varClass = item.Variance == 0 ? 'variance-zero' : (item.Variance > 0 ? 'variance-pos' : 'variance-neg');
                        html += `
                        <tr>
                            <td>
                                <strong>${item.Brand} ${item.Product_Name}</strong><br>
                                <small>${item.Size} | ${item.Color_Name}</small>
                            </td>
                            <td>${item.Expected_Qty}</td>
                            <td>${item.Counted_Qty}</td>
                            <td><span class="variance-badge ${varClass}">${item.Variance > 0 ? '+' : ''}${item.Variance}</span></td>
                            <td>${item.Reason || '-'}</td>
                        </tr>
                    `;
                    });
                    container.innerHTML = html;
                })
                .catch(err => {
                    container.innerHTML = '<tr><td colspan="5" style="text-align:center; color:red;">Error loading details.</td></tr>';
                });
        }

        function closeAuditModal() {
            document.getElementById('auditModal').style.display = 'none';
        }

        function viewSaleDetails(saleId) {
            const container = document.getElementById('saleDetailsContent');
            container.innerHTML = '<p style="text-align:center;">Loading details...</p>';
            document.getElementById('saleDetailsModal').style.display = 'block';

            fetch('reports.php?get_sale_details=' + saleId)
                .then(response => response.json())
                .then(sale => {
                    if (sale.error) {
                        container.innerHTML = `<p style="color:red;">Error: ${sale.error}</p>`;
                        return;
                    }
                    let itemsHtml = '';
                    sale.items.forEach(item => {
                        itemsHtml += `
                        <tr>
                            <td>${item.SKU}</td>
                            <td>${item.Brand} ${item.Product_Name}</td>
                            <td>${item.Size}${item.Size_Unit} / ${item.Color_Name}</td>
                            <td>${item.Quantity}</td>
                            <td>₱${parseFloat(item.Price).toLocaleString()}</td>
                            <td><strong>₱${parseFloat(item.Subtotal).toLocaleString()}</strong></td>
                        </tr>`;
                    });

                    container.innerHTML = `
                    <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 20px; margin-bottom: 20px;">
                        <div>
                            <p><strong>Transaction:</strong> ${sale.Transaction_Number}</p>
                            <p><strong>Date:</strong> ${sale.Sale_Date}</p>
                            <p><strong>Cashier:</strong> ${sale.Cashier_Name}</p>
                        </div>
                        <div>
                            <p><strong>Customer:</strong> ${sale.FB_Name || 'Walk-in'}</p>
                            <p><strong>Payment:</strong> ${sale.Payment_Method}</p>
                            <p><strong>Status:</strong> <span class="status-badge status-${sale.Status.toLowerCase()}">${sale.Status}</span></p>
                        </div>
                    </div>
                    <table class="report-table">
                        <thead><tr><th>SKU</th><th>Product</th><th>Variant</th><th>Qty</th><th>Price</th><th>Total</th></tr></thead>
                        <tbody>${itemsHtml}</tbody>
                    </table>
                    <div style="text-align: right; margin-top: 20px; font-size: 1.1rem;">
                        <p>Subtotal: ₱${parseFloat(sale.Subtotal).toLocaleString()}</p>
                        <p>Discount: -₱${parseFloat(sale.Discount_Amount).toLocaleString()}</p>
                        <p><strong>Total: ₱${parseFloat(sale.Total).toLocaleString()}</strong></p>
                    </div>
                `;
                });
        }

        function closeSaleModal() {
            document.getElementById('saleDetailsModal').style.display = 'none';
        }

        function viewActivityLogRow(data) {
            const container = document.getElementById('activityLogContent');
            if (!container) return;
            const details = [
                ['Refund Date', data.Entry_Date ? new Date(data.Entry_Date).toLocaleString() : '—'],
                ['Activity Type', data.Activity_Type || '—'],
                ['Reference Number', data.Reference_Number || '—'],
                ['Related Order', data.Related_Sale_Number || '—'],
                ['Brand', data.Brand || '—'],
                ['Product', data.Product_Name || '—'],
                ['SKU', data.SKU || '—'],
                ['Variant', data.Variant || '—'],
                ['Qty Changed', data.Qty_Changed || '—'],
                ['Previous Stock', data.Previous_Stock || '—'],
                ['New Stock', data.New_Stock || '—'],
                ['Processed By', data.Processed_By || '—'],
                ['Source', data.Source || '—'],
                ['Refund Reason', data.Notes || '—']
            ];
            let html = '<table class="report-table" style="width:100%; margin-bottom: 16px;"><tbody>';
            details.forEach(([label, value]) => {
                html += `<tr><td style="padding:10px; width: 36%; font-weight:700; color:var(--text-secondary);">${label}</td><td style="padding:10px;">${value}</td></tr>`;
            });
            html += '</tbody></table>';
            container.innerHTML = html;
            document.getElementById('activityLogModal').style.display = 'block';
        }

        function closeActivityLogModal() {
            document.getElementById('activityLogModal').style.display = 'none';
        }

        function voidSale(saleId, transactionNumber) {
            const form = document.getElementById('voidSaleForm');
            if (!form) {
                console.error('Void sale form is missing.');
                return;
            }
            document.getElementById('void_sale_id').value = saleId;
            document.getElementById('void_sale_transaction').value = transactionNumber;
            openPasswordConfirmModal(
                'voidSaleForm',
                `<strong>Void Transaction</strong><br><span style="color:var(--text-secondary)">${transactionNumber}</span><br><br>Voiding this transaction will restock the sold items and record the action in the audit log. Enter your password and a reason to continue.`,
                'void'
            );
        }

        // Variants Logic
        function viewVariants(productId) {
            const container = document.getElementById('variantContent');
            container.innerHTML = '<p>Loading...</p>';
            document.getElementById('variantModal').style.display = 'block';
            fetch('reports.php?get_variants=' + productId)
                .then(r => r.json())
                .then(data => {
                    let html = '<table class="report-table"><thead><tr><th>Barcode</th><th>SKU</th><th>Variant</th><th>Stock</th><th class="no-print">Action</th></tr></thead><tbody>';
                    data.forEach(v => {
                        html += `<tr>
                            <td style="font-family: monospace; font-weight: bold;">${v.Barcode || '-'}</td>
                            <td>${v.SKU}</td>
                            <td>${v.Size}${v.Size_Unit} / ${v.Color_Name}</td>
                            <td>${v.Stock}</td>
                            <td class="no-print">
                                <button class="btn btn-sm" onclick="printBarcode('${v.Barcode}')" title="Print Barcode">
                                    <i class="fas fa-barcode"></i>
                                </button>
                            </td>
                        </tr>`;
                    });
                    html += '</tbody></table>';
                    container.innerHTML = html;
                });
        }

        function closeVariantModal() {
            document.getElementById('variantModal').style.display = 'none';
        }

        function openAddProductModal() {
            document.getElementById('productAction').value = 'add_product';
            document.getElementById('productModalTitle').textContent = 'Add New Product';
            document.getElementById('productForm').reset();
            document.getElementById('p_cost').readOnly = false;  // Enable cost field for adding
            document.getElementById('p_selling').readOnly = false;  // Enable selling field
            document.getElementById('image_preview').style.display = 'none';  // Hide image preview
            document.getElementById('price_error').style.display = 'none';  // Hide error
            handleCategoryChange();  // Initialize category validation
            document.getElementById('productModal').style.display = 'block';
        }

        function openEditProductModal(productId) {
            document.getElementById('productAction').value = 'edit_product';
            document.getElementById('productModalTitle').textContent = 'Edit Product';
            document.getElementById('edit_product_id').value = productId;
            document.getElementById('productModal').style.display = 'block';

            fetch('reports.php?get_product=' + productId)
                .then(r => r.json())
                .then(p => {
                    document.getElementById('p_name').value = p.Product_Name;
                    document.getElementById('p_brand').value = p.Brand;
                    document.getElementById('p_category').value = p.Category_ID;
                    document.getElementById('p_cost').value = p.Cost_Price;
                    document.getElementById('p_selling').value = p.Selling_Price;

                    // Show image preview if exists
                    if (p.Image_Path) {
                        document.getElementById('preview_img').src = p.Image_Path;
                        document.getElementById('image_preview').style.display = 'block';
                    } else {
                        document.getElementById('image_preview').style.display = 'none';
                    }

                    // Clear file input and validate selling price
                    document.getElementById('product_image').value = '';
                    handleCategoryChange();
                });
        }

        function closeProductModal() {
            document.getElementById('productModal').style.display = 'none';
        }

        function handleCategoryChange() {
            const categorySelect = document.getElementById('p_category');
            const selectedOption = categorySelect.options[categorySelect.selectedIndex];
            const categoryName = selectedOption.getAttribute('data-category-name');
            const costPrice = parseFloat(document.getElementById('p_cost').value) || 0;
            const sellingPriceInput = document.getElementById('p_selling');
            const action = document.getElementById('productAction').value;

            // Auto-set selling price to 0 for Sock-Freebies category
            if (categoryName === 'Sock-Freebies') {
                sellingPriceInput.value = '0';
                sellingPriceInput.readOnly = true;
            } else {
                sellingPriceInput.readOnly = false;
            }

            validateSellingPrice();
        }

        function validateSellingPrice() {
            const categorySelect = document.getElementById('p_category');
            const selectedOption = categorySelect.options[categorySelect.selectedIndex];
            const categoryName = selectedOption.getAttribute('data-category-name');
            const costPrice = parseFloat(document.getElementById('p_cost').value) || 0;
            const sellingPrice = parseFloat(document.getElementById('p_selling').value) || 0;
            const errorMsg = document.getElementById('price_error');
            const submitBtn = document.getElementById('productSubmitBtn');

            // Check if selling price is valid
            if (categoryName !== 'Sock-Freebies' && sellingPrice <= costPrice) {
                errorMsg.textContent = 'Selling Price must be greater than Cost Price!';
                errorMsg.style.display = 'block';
                submitBtn.disabled = true;
            } else {
                errorMsg.style.display = 'none';
                submitBtn.disabled = false;
            }
        }

        // Image preview on file select
        document.addEventListener('DOMContentLoaded', function () {
            const fileInput = document.getElementById('product_image');
            if (fileInput) {
                fileInput.addEventListener('change', function (e) {
                    const file = e.target.files[0];
                    if (file) {
                        const reader = new FileReader();
                        reader.onload = function (event) {
                            document.getElementById('preview_img').src = event.target.result;
                            document.getElementById('image_preview').style.display = 'block';
                        };
                        reader.readAsDataURL(file);
                    }
                });
            }

            // Add form submit handler to validate before submitting
            const productForm = document.getElementById('productForm');
            if (productForm) {
                productForm.addEventListener('submit', function (e) {
                    const action = document.getElementById('productAction').value;
                    if (action === 'edit_product') {
                        const categorySelect = document.getElementById('p_category');
                        const selectedOption = categorySelect.options[categorySelect.selectedIndex];
                        const categoryName = selectedOption.getAttribute('data-category-name');
                        const costPrice = parseFloat(document.getElementById('p_cost').value) || 0;
                        const sellingPrice = parseFloat(document.getElementById('p_selling').value) || 0;

                        if (categoryName !== 'Sock-Freebies' && sellingPrice <= costPrice) {
                            e.preventDefault();
                            alert('Selling Price must be greater than Cost Price!');
                            return false;
                        }
                    }
                });
            }
        });

        // Close modals on outside click
        window.onclick = function (event) {
            const auditModal = document.getElementById('auditModal');
            const saleModal = document.getElementById('saleDetailsModal');
            const variantModal = document.getElementById('variantModal');
            const productModal = document.getElementById('productModal');
            const addCustModal = document.getElementById('addCustomerModal');
            const editCustModal = document.getElementById('editCustomerModal');
            const histCustModal = document.getElementById('customerHistoryModal');

            if (event.target == auditModal) auditModal.style.display = 'none';
            if (event.target == saleModal) saleModal.style.display = 'none';
            if (event.target == variantModal) variantModal.style.display = 'none';
            if (event.target == productModal) productModal.style.display = 'none';
            if (event.target == addCustModal) addCustModal.style.display = 'none';
            if (event.target == editCustModal) editCustModal.style.display = 'none';
            if (event.target == histCustModal) histCustModal.style.display = 'none';
        }

        // Customer Modals Logic
        function openAddCustomerModal() { document.getElementById('addCustomerModal').style.display = 'block'; }
        function closeAddCustomerModal() { document.getElementById('addCustomerModal').style.display = 'none'; }

        function openEditCustomerModal(c) {
            document.getElementById('edit_cust_id').value = c.Customer_ID;
            document.getElementById('edit_cust_first').value = c.First_Name || '';
            document.getElementById('edit_cust_last').value = c.Last_Name || '';
            document.getElementById('edit_cust_gender').value = c.Gender || '';
            document.getElementById('edit_cust_contact').value = c.Contact_Number || '';
            document.getElementById('edit_cust_address').value = c.Delivery_Address || '';
            document.getElementById('edit_cust_fb_name').value = c.FB_Name || '';
            document.getElementById('edit_cust_fb_link').value = c.FB_Link || '';
            document.getElementById('editCustomerModal').style.display = 'block';
        }

        function closeEditCustomerModal() { document.getElementById('editCustomerModal').style.display = 'none'; }

        function closeCustomerHistoryModal() { document.getElementById('customerHistoryModal').style.display = 'none'; }

        function viewCustomerOrderHistory(custId, name) {
            document.getElementById('custHistoryTitle').textContent = name + "'s Order History";
            const container = document.getElementById('custHistoryContent');
            container.innerHTML = '<p style="text-align:center;">Loading...</p>';
            document.getElementById('customerHistoryModal').style.display = 'block';

            fetch('reports.php?get_customer_orders=' + custId)
                .then(r => r.json())
                .then(data => {
                    if (data.length === 0) {
                        container.innerHTML = '<p style="text-align:center; padding: 20px;">No orders found for this customer.</p>';
                        return;
                    }
                    let html = '<table class="report-table"><thead><tr><th>Date</th><th>TXN #</th><th>Payment</th><th>Status</th><th>Total</th></tr></thead><tbody>';
                    data.forEach(o => {
                        html += `<tr>
                            <td>${o.Sale_Date}</td>
                            <td><strong>${o.Transaction_Number}</strong></td>
                            <td>${o.Payment_Method}</td>
                            <td><span class="status-badge status-${o.Status.toLowerCase()}">${o.Status}</span></td>
                            <td>₱${parseFloat(o.Total).toLocaleString()}</td>
                        </tr>`;
                    });
                    html += '</tbody></table>';
                    container.innerHTML = html;
                })
                .catch(err => {
                    container.innerHTML = '<p style="text-align:center; color:red; padding: 20px;">Error loading order history.</p>';
                });
        }
    </script>

    <!-- Audit Details Modal -->
    <div id="auditModal" class="modal"
        style="display:none; position: fixed; z-index: 2000; left: 0; top: 0; width: 100%; height: 100%; overflow: auto; background-color: rgba(0,0,0,0.4);">
        <!-- ... audit modal content ... -->
    </div>

    <!-- Sale Details Modal -->
    <div id="saleDetailsModal" class="modal"
        style="display:none; position: fixed; z-index: 2000; left: 0; top: 0; width: 100%; height: 100%; overflow: auto; background-color: rgba(0,0,0,0.4);">
        <div class="rpt-modal-content w-60">
            <div class="rpt-modal-header">
                <h2>Sale Details</h2>
                <span onclick="closeSaleModal()" class="rpt-modal-close">&times;</span>
            </div>
            <div id="saleDetailsContent">
                <!-- Loaded via AJAX -->
            </div>
            <div class="rpt-modal-footer">
                <button onclick="closeSaleModal()" class="btn btn-secondary">Close</button>
            </div>
        </div>
    </div>

    <!-- Activity Log Row Details Modal -->
    <div id="activityLogModal" class="modal"
        style="display:none; position: fixed; z-index: 2000; left: 0; top: 0; width: 100%; height: 100%; overflow: auto; background-color: rgba(0,0,0,0.4);">
        <div class="rpt-modal-content w-50">
            <div class="rpt-modal-header">
                <h2>Activity Details</h2>
                <span onclick="closeActivityLogModal()" class="rpt-modal-close">&times;</span>
            </div>
            <div id="activityLogContent">
                <!-- Loaded by JS -->
            </div>
            <div class="rpt-modal-footer">
                <button onclick="closeActivityLogModal()" class="btn btn-secondary">Close</button>
            </div>
        </div>
    </div>

    <!-- Product Variants Modal -->
    <div id="variantModal" class="modal"
        style="display:none; position: fixed; z-index: 2000; left: 0; top: 0; width: 100%; height: 100%; overflow: auto; background-color: rgba(0,0,0,0.4);">
        <div class="rpt-modal-content w-50">
            <div class="rpt-modal-header">
                <h2 id="variantTitle">Product Variants</h2>
                <span onclick="closeVariantModal()" class="rpt-modal-close">&times;</span>
            </div>
            <div id="variantContent">
                <!-- Loaded via AJAX -->
            </div>
        </div>
    </div>

    <!-- Product Add/Edit Modal -->
    <div id="productModal" class="modal"
        style="display:none; position: fixed; z-index: 2000; left: 0; top: 0; width: 100%; height: 100%; overflow: auto; background-color: rgba(0,0,0,0.4);">
        <div class="rpt-modal-content w-50">
            <div class="rpt-modal-header">
                <h2 id="productModalTitle">Add New Product</h2>
                <span onclick="closeProductModal()" class="rpt-modal-close">&times;</span>
            </div>
            <form method="POST" id="productForm" enctype="multipart/form-data">
                <input type="hidden" name="action" id="productAction" value="add_product">
                <input type="hidden" name="product_id" id="edit_product_id">

                <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 15px;">
                    <div class="form-group">
                        <label>Product Name</label>
                        <input type="text" name="product_name" id="p_name" required class="form-control">
                    </div>
                    <div class="form-group">
                        <label>Brand</label>
                        <input type="text" name="brand" id="p_brand" required class="form-control">
                    </div>
                    <div class="form-group">
                        <label>Category</label>
                        <select name="category_id" id="p_category" required class="form-control"
                            onchange="handleCategoryChange()">
                            <?php foreach ($categories as $cat): ?>
                                            <option value="<?php echo $cat['Category_ID']; ?>"
                                                data-category-name="<?php echo htmlspecialchars($cat['Category_Name']); ?>">
                                                <?php echo htmlspecialchars($cat['Category_Name']); ?>
                                            </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label>Cost Price</label>
                        <input type="number" step="0.01" name="cost_price" id="p_cost" required class="form-control"
                            readonly>
                    </div>
                    <div class="form-group">
                        <label>Selling Price</label>
                        <input type="number" step="0.01" name="selling_price" id="p_selling" required
                            class="form-control" onchange="validateSellingPrice()">
                        <small id="price_error" style="color: red; display: none;"></small>
                    </div>
                    <div class="form-group" style="grid-column: span 2;">
                        <label>Product Image</label>
                        <input type="file" name="product_image" id="product_image" accept="image/*"
                            class="form-control">
                        <small style="color: var(--text-secondary);">Accepted formats: JPEG, PNG, GIF, WebP (Max
                            5MB)</small>
                    </div>
                    <div id="image_preview" style="grid-column: span 2; display: none;">
                        <img id="preview_img" src="" alt="Image Preview"
                            style="max-width: 200px; max-height: 200px; border-radius: 4px;">
                    </div>
                </div>

                <div class="rpt-modal-footer">
                    <button type="button" onclick="closeProductModal()" class="btn btn-secondary">Cancel</button>
                    <button type="submit" class="btn btn-primary" id="productSubmitBtn">Save Product</button>
                </div>
            </form>
        </div>
    </div>

    <!-- Add Customer Modal -->
    <div id="addCustomerModal" class="modal"
        style="display:none; position: fixed; z-index: 2000; left: 0; top: 0; width: 100%; height: 100%; overflow: auto; background-color: rgba(0,0,0,0.4);">
        <div class="rpt-modal-content w-50">
            <div class="rpt-modal-header">
                <h2>Add New Customer</h2>
                <span onclick="closeAddCustomerModal()" class="rpt-modal-close">&times;</span>
            </div>
            <form id="addCustomerForm" method="POST">
                <input type="hidden" name="add_customer" value="1">
                <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 15px;">
                    <div class="form-group"><label>First Name</label><input type="text" name="first_name"
                            class="form-control" required></div>
                    <div class="form-group"><label>Last Name</label><input type="text" name="last_name"
                            class="form-control" required></div>
                    <div class="form-group"><label>Gender</label><select name="gender" class="form-control">
                            <option value="Male">Male</option>
                            <option value="Female">Female</option>
                        </select></div>
                    <div class="form-group"><label>Contact Number</label><input type="text" name="contact_number"
                            class="form-control"></div>
                    <div class="form-group" style="grid-column: span 2;"><label>Address</label><textarea name="address"
                            class="form-control" style="width:100%; height:80px;"></textarea></div>
                    <div class="form-group"><label>FB Name</label><input type="text" name="fb_name"
                            class="form-control"></div>
                    <div class="form-group"><label>FB Link</label><input type="text" name="fb_link"
                            class="form-control"></div>
                </div>
                <div class="rpt-modal-footer">
                    <button type="button" onclick="closeAddCustomerModal()" class="btn btn-secondary">Cancel</button>
                    <button type="submit" class="btn btn-primary">Save Customer</button>
                </div>
            </form>
        </div>
    </div>

    <!-- Edit Customer Modal -->
    <div id="editCustomerModal" class="modal"
        style="display:none; position: fixed; z-index: 2000; left: 0; top: 0; width: 100%; height: 100%; overflow: auto; background-color: rgba(0,0,0,0.4);">
        <div class="rpt-modal-content w-50">
            <div class="rpt-modal-header">
                <h2>Edit Customer</h2>
                <span onclick="closeEditCustomerModal()" class="rpt-modal-close">&times;</span>
            </div>
            <form id="editCustomerForm" method="POST">
                <input type="hidden" name="update_customer" value="1">
                <input type="hidden" name="customer_id" id="edit_cust_id">
                <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 15px;">
                    <div class="form-group"><label>First Name</label><input type="text" name="first_name"
                            id="edit_cust_first" class="form-control" required></div>
                    <div class="form-group"><label>Last Name</label><input type="text" name="last_name"
                            id="edit_cust_last" class="form-control" required></div>
                    <div class="form-group"><label>Gender</label><select name="gender" id="edit_cust_gender"
                            class="form-control">
                            <option value="Male">Male</option>
                            <option value="Female">Female</option>
                        </select></div>
                    <div class="form-group"><label>Contact Number</label><input type="text" name="contact_number"
                            id="edit_cust_contact" class="form-control"></div>
                    <div class="form-group" style="grid-column: span 2;"><label>Address</label><textarea name="address"
                            id="edit_cust_address" class="form-control" style="width:100%; height:80px;"></textarea>
                    </div>
                    <div class="form-group"><label>FB Name</label><input type="text" name="fb_name"
                            id="edit_cust_fb_name" class="form-control"></div>
                    <div class="form-group"><label>FB Link</label><input type="text" name="fb_link"
                            id="edit_cust_fb_link" class="form-control"></div>
                </div>
                <div class="rpt-modal-footer">
                    <button type="button" onclick="closeEditCustomerModal()" class="btn btn-secondary">Cancel</button>
                    <button type="submit" class="btn btn-primary">Save Changes</button>
                </div>
            </form>
        </div>
    </div>

    <!-- Customer History Modal -->
    <div id="customerHistoryModal" class="modal"
        style="display:none; position: fixed; z-index: 2000; left: 0; top: 0; width: 100%; height: 100%; overflow: auto; background-color: rgba(0,0,0,0.4);">
        <div class="rpt-modal-content w-70">
            <div class="rpt-modal-header">
                <h2 id="custHistoryTitle">Customer Order History</h2>
                <span onclick="closeCustomerHistoryModal()" class="rpt-modal-close">&times;</span>
            </div>
            <div id="custHistoryContent" class="rpt-modal-body">
                <!-- Loaded via AJAX -->
            </div>
        </div>
    </div>

</body>

</html>