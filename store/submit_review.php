<?php
session_start();
require_once __DIR__ . '/config.php';
store_no_cache_headers();

header('Content-Type: application/json');

if (!store_is_logged_in()) {
    echo json_encode(['success' => false, 'error' => 'Please log in to submit a review.']);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['success' => false, 'error' => 'Invalid request method.']);
    exit;
}

store_require_csrf_json();

$itemId = (int) ($_POST['item_id'] ?? 0);
$rating = (int) ($_POST['rating'] ?? 0);
$comment = trim($_POST['comment'] ?? '');

if ($itemId <= 0 || $rating < 1 || $rating > 5) {
    echo json_encode(['success' => false, 'error' => 'Rating and product identification are required. Rating must be 1 to 5 Stars.']);
    exit;
}

if (strlen($comment) > 500) {
    echo json_encode(['success' => false, 'error' => 'Comments must be 500 characters or less.']);
    exit;
}

try {
    $cust = $_SESSION['customer_id'];

    // Verify ownership and order completion using sales_item
    $stmt = $conn->prepare("
        SELECT si.Item_ID, s.Sale_ID, si.Variant_ID, pv.Product_ID, s.Customer_ID, s.Status
        FROM sales_item si
        JOIN sales s ON si.Sale_ID = s.Sale_ID
        JOIN product_variants pv ON si.Variant_ID = pv.Variant_ID
        WHERE si.Item_ID = ?
    ");
    $stmt->execute([$itemId]);
    $itemData = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$itemData) {
        echo json_encode(['success' => false, 'error' => 'Purchased item not found.']);
        exit;
    }

    if ((int) $itemData['Customer_ID'] !== (int) $cust) {
        echo json_encode(['success' => false, 'error' => 'You do not own this order.']);
        exit;
    }

    if (strcasecmp($itemData['Status'], 'Completed') !== 0) {
        echo json_encode(['success' => false, 'error' => 'Reviews can only be submitted for completed orders.']);
        exit;
    }

    $saleId = (int) $itemData['Sale_ID'];
    $variantId = (int) $itemData['Variant_ID'];
    $productId = (int) $itemData['Product_ID'];

    // Check if review already exists
    $revStmt = $conn->prepare("SELECT * FROM product_reviews WHERE Item_ID = ?");
    $revStmt->execute([$itemId]);
    $existingReview = $revStmt->fetch(PDO::FETCH_ASSOC);

    $isEdit = false;
    if ($existingReview) {
        // Enforce 24-hour edit window
        $createdTime = strtotime($existingReview['Created_At']);
        $currentTime = time();
        if (($currentTime - $createdTime) > 86400) {
            echo json_encode(['success' => false, 'error' => 'Reviews can only be updated within 24 hours of submission.']);
            exit;
        }
        $isEdit = true;
    }

    // Handle File Uploads (1-3 images)
    $uploadedPaths = [];
    if (isset($_FILES['review_images']) && !empty($_FILES['review_images']['name'][0])) {
        $files = $_FILES['review_images'];
        $numOfFiles = count($files['name']);

        if ($numOfFiles > 3) {
            echo json_encode(['success' => false, 'error' => 'You can upload up to 3 photos only.']);
            exit;
        }

        $targetDir = __DIR__ . '/../uploads/reviews/';
        if (!file_exists($targetDir)) {
            mkdir($targetDir, 0755, true);
        }

        $allowedExts = ['jpg', 'png', 'jpeg', 'webp'];
        $extMap = [
            'image/jpeg' => 'jpg',
            'image/jpg'  => 'jpg',
            'image/png'  => 'png',
            'image/webp' => 'webp'
        ];
        for ($i = 0; $i < $numOfFiles; $i++) {
            if ($files['error'][$i] !== UPLOAD_ERR_OK) {
                continue;
            }

            $tmpFile = $files['tmp_name'][$i];

            // Validate actual content, never the client-sent filename/MIME type.
            if (!is_file($tmpFile) || !@getimagesize($tmpFile)) {
                echo json_encode(['success' => false, 'error' => 'One of the uploaded files is not a valid image.']);
                exit;
            }

            $finfo = new finfo(FILEINFO_MIME_TYPE);
            $mimeType = $finfo->file($tmpFile);
            if (!isset($extMap[$mimeType])) {
                echo json_encode(['success' => false, 'error' => 'Sorry, only JPG, JPEG, and PNG files are allowed.']);
                exit;
            }

            // Limit to 5MB
            if ($files['size'][$i] > 5 * 1024 * 1024) {
                echo json_encode(['success' => false, 'error' => 'Each image must be smaller than 5MB.']);
                exit;
            }

            $newFileName = bin2hex(random_bytes(16)) . '.' . $extMap[$mimeType];
            $targetFilePath = $targetDir . $newFileName;

            if (move_uploaded_file($tmpFile, $targetFilePath)) {
                $uploadedPaths[] = 'uploads/reviews/' . $newFileName;
            } else {
                echo json_encode(['success' => false, 'error' => 'Failed to upload review image(s).']);
                exit;
            }
        }
    }

    $imageJson = null;
    if (!empty($uploadedPaths)) {
        $imageJson = json_encode($uploadedPaths);
    } elseif ($isEdit) {
        // If editing and no new files were uploaded, retain existing files
        $imageJson = $existingReview['Image_Paths'];
    }

    $conn->beginTransaction();

    if ($isEdit) {
        $upd = $conn->prepare("
            UPDATE product_reviews
            SET Rating = ?, Comment = ?, Image_Paths = ?, Updated_At = CURRENT_TIMESTAMP
            WHERE Review_ID = ?
        ");
        $upd->execute([$rating, $comment ?: null, $imageJson, $existingReview['Review_ID']]);
    } else {
        $ins = $conn->prepare("
            INSERT INTO product_reviews (Sale_ID, Item_ID, Variant_ID, Product_ID, Customer_ID, Rating, Comment, Image_Paths, Is_Active)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1)
        ");
        $ins->execute([$saleId, $itemId, $variantId, $productId, $cust, $rating, $comment ?: null, $imageJson]);
    }

    // Refresh cash rating on products table
    store_update_product_rating_cache($conn, $productId);

    $conn->commit();
    echo json_encode(['success' => true]);

} catch (Exception $e) {
    if ($conn->inTransaction()) {
        $conn->rollBack();
    }
    echo json_encode(['success' => false, 'error' => 'Your review could not be saved. Please try again.']);
}
