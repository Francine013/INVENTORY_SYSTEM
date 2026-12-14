<?php
session_start();
require_once "config.php";
no_cache_json_headers();
header('Content-Type: application/json');

$conn = require_json_auth(['ADMIN', 'CASHIER']);

$user_id = (int) $_SESSION['User_id'];
$action = $_GET['action'] ?? $_POST['action'] ?? '';

// Ensure uploads directory exists
$uploadsDir = __DIR__ . '/uploads/chat/';
if (!is_dir($uploadsDir)) {
    mkdir($uploadsDir, 0755, true);
}

try {
    // Active Orders passes sales.Sale_ID, but chat threads are keyed by
    // customer_orders.Order_ID (shared Transaction_Number). Resolve once so
    // staff always land in the same conversation the customer sees.
    $resolveSaleToOrder = function (int $saleId, int $customerId) use ($conn): array {
        if ($saleId <= 0) {
            return [null, $customerId];
        }
        $rs = $conn->prepare("SELECT co.Order_ID, co.Customer_ID FROM customer_orders co JOIN sales s ON s.Transaction_Number = co.Transaction_Number WHERE s.Sale_ID = ? LIMIT 1");
        $rs->execute([$saleId]);
        $row = $rs->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return [null, $customerId];
        }
        if ($customerId <= 0) {
            $customerId = (int) ($row['Customer_ID'] ?? 0);
        }
        return [(int) $row['Order_ID'], $customerId];
    };

    // FIND-OR-CREATE (one thread per customer): if the requested thread already
    // has messages, keep it. Otherwise reuse the customer's most recent existing
    // thread instead of spawning a duplicate under a different order_id. Only
    // customers with no threads at all start a new one (with order context).
    // Existing messages/threads are never moved or deleted.
    $pickCustomerThread = function (int $customerId, $requestedOrderId) use ($conn) {
        if ($customerId <= 0) {
            return null;
        }
        $st = $conn->prepare("SELECT Order_ID, MAX(Message_ID) AS last_id FROM chat_messages WHERE Customer_ID = ? GROUP BY Order_ID ORDER BY last_id DESC");
        $st->execute([$customerId]);
        $threads = $st->fetchAll(PDO::FETCH_ASSOC);
        if (empty($threads)) {
            return $requestedOrderId ? (int) $requestedOrderId : null;
        }
        $wanted = $requestedOrderId ? (int) $requestedOrderId : null;
        foreach ($threads as $t) {
            $tOid = ($t['Order_ID'] === null) ? null : (int) $t['Order_ID'];
            if ($tOid === $wanted) {
                return $wanted;
            }
        }
        $top = $threads[0]['Order_ID'];
        return ($top === null) ? null : (int) $top;
    };

    $customerDisplayName = function (int $customerId) use ($conn): string {
        $cs = $conn->prepare("SELECT First_Name, Last_Name, FB_Name, Username, Email FROM customer WHERE Customer_ID = ? LIMIT 1");
        $cs->execute([$customerId]);
        $c = $cs->fetch(PDO::FETCH_ASSOC);
        if (!$c) {
            return 'Customer';
        }
        $nm = trim(($c['First_Name'] ?? '') . ' ' . ($c['Last_Name'] ?? ''));
        if ($nm === '') {
            $nm = $c['FB_Name'] ?? $c['Username'] ?? $c['Email'] ?? 'Customer';
        }
        return $nm;
    };

    switch ($action) {
    case 'send':
        if (!verify_app_csrf()) {
            http_response_code(403);
            echo json_encode(['success' => false, 'error' => 'Invalid CSRF token.']);
            exit;
        }

        // Handle both multipart/form-data and application/x-www-form-urlencoded
        $customer_id = (int) ($_POST['customer_id'] ?? 0);
        $order_id = !empty($_POST['order_id']) ? (int) $_POST['order_id'] : null;
        $sale_id = (int) ($_POST['sale_id'] ?? 0);
        if ($sale_id > 0 && empty($order_id)) {
            [$order_id, $customer_id] = $resolveSaleToOrder($sale_id, $customer_id);
        }
        $message = trim($_POST['message'] ?? '');
        $reply_to = !empty($_POST['reply_to']) ? (int) $_POST['reply_to'] : null;

        if ($customer_id <= 0) {
            echo json_encode(['success' => false, 'error' => 'Invalid customer.']);
            exit;
        }
        if ($message === '' && empty($_FILES['attachment']['name'])) {
            echo json_encode(['success' => false, 'error' => 'Message or attachment required.']);
            exit;
        }
        if (mb_strlen($message) > 2000) {
            echo json_encode(['success' => false, 'error' => 'Message too long (max 2000 characters).']);
            exit;
        }

        // Verify customer exists
        $custCheck = $conn->prepare("SELECT Customer_ID FROM customer WHERE Customer_ID = ?");
        $custCheck->execute([$customer_id]);
        if (!$custCheck->fetch()) {
            echo json_encode(['success' => false, 'error' => 'Customer not found.']);
            exit;
        }

        // Find-or-create: reuse the existing thread — never spawn a duplicate
        // just because the requested order_id differs.
        $order_id = $pickCustomerThread($customer_id, $order_id);

        // Verify reply_to message exists if provided
        if ($reply_to) {
            $replyCheck = $conn->prepare("SELECT Message_ID FROM chat_messages WHERE Message_ID = ? AND Customer_ID = ?");
            $replyCheck->execute([$reply_to, $customer_id]);
            if (!$replyCheck->fetch()) {
                $reply_to = null;
            }
        }

        // Handle file upload
        $attachment_path = null;
        $attachment_type = null;
        $attachment_name = null;
        $attachment_size = null;

        if (!empty($_FILES['attachment']['name'])) {
            $file = $_FILES['attachment'];
            if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
                $tooLarge = in_array((int) ($file['error'] ?? UPLOAD_ERR_NO_FILE), [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true);
                echo json_encode([
                    'success' => false,
                    'code' => $tooLarge ? 'FILE_TOO_LARGE' : 'UPLOAD_FAILED',
                    'error' => $tooLarge
                        ? 'You reached the 15 MB limit. Please try again.'
                        : 'The upload did not complete. Please choose the file again and retry.'
                ]);
                exit;
            }

            $maxSize = 15 * 1024 * 1024;
            if ((int) $file['size'] > $maxSize) {
                echo json_encode([
                    'success' => false,
                    'code' => 'FILE_TOO_LARGE',
                    'error' => 'You reached the 15 MB limit. Please try again.'
                ]);
                exit;
            }
            $allowedTypes = [
                'image/jpeg' => 'image',
                'image/png' => 'image',
                'image/gif' => 'image',
                'image/webp' => 'image',
                'video/mp4' => 'video',
                'video/webm' => 'video',
                'video/quicktime' => 'video'
            ];

            $finfo = finfo_open(FILEINFO_MIME_TYPE);
            $mimeType = finfo_file($finfo, $file['tmp_name']);
            finfo_close($finfo);

            if (!isset($allowedTypes[$mimeType])) {
                echo json_encode(['success' => false, 'error' => 'Invalid file type. Only images (JPG, PNG, GIF, WebP) and videos (MP4, WebM, MOV) allowed.']);
                exit;
            }

            $ext = pathinfo($file['name'], PATHINFO_EXTENSION);
            $filename = 'chat_' . $customer_id . '_' . $order_id . '_' . time() . '_' . bin2hex(random_bytes(8)) . '.' . $ext;
            $destination = $uploadsDir . $filename;

            if (!move_uploaded_file($file['tmp_name'], $destination)) {
                echo json_encode(['success' => false, 'error' => 'Failed to upload file.']);
                exit;
            }

            $attachment_path = '/INVENTORY_SYSTEM/uploads/chat/' . $filename;
            $attachment_type = $allowedTypes[$mimeType];
            $attachment_name = $file['name'];
            $attachment_size = $file['size'];
        }

        $stmt = $conn->prepare("INSERT INTO chat_messages (Customer_ID, Order_ID, Sender_Type, Sender_ID, Message, Attachment_Path, Attachment_Type, Attachment_Name, Attachment_Size, Reply_To) VALUES (?, ?, 'CASHIER', ?, ?, ?, ?, ?, ?, ?)");
        $stmt->execute([$customer_id, $order_id, $user_id, $message, $attachment_path, $attachment_type, $attachment_name, $attachment_size, $reply_to]);
        $msg_id = $conn->lastInsertId();

        echo json_encode(['success' => true, 'message_id' => (int) $msg_id]);
        break;

    case 'fetch':
        $customer_id = (int) ($_GET['customer_id'] ?? 0);
        $order_id = !empty($_GET['order_id']) ? (int) $_GET['order_id'] : null;
        $sale_id = (int) ($_GET['sale_id'] ?? 0);
        $all_threads = !empty($_GET['all_threads']);
        if ($sale_id > 0) {
            [$resolved_order, $customer_id] = $resolveSaleToOrder($sale_id, $customer_id);
            if ($resolved_order !== null && empty($order_id)) {
                $order_id = $resolved_order;
            }
        }
        $before = !empty($_GET['before']) ? (int) $_GET['before'] : null;
        $after = !empty($_GET['after']) ? (int) $_GET['after'] : null;
        $limit = min(50, max(1, (int) ($_GET['limit'] ?? 50)));

        if ($customer_id <= 0) {
            echo json_encode(['success' => false, 'error' => 'Invalid customer.']);
            exit;
        }

        $sql = "SELECT m.Message_ID, m.Customer_ID, m.Order_ID, m.Sender_Type, m.Sender_ID, m.Message, 
                       m.Attachment_Path, m.Attachment_Type, m.Attachment_Name, m.Attachment_Size,
                       m.Reply_To, m.Is_Read, m.Created_At,
                r.Message AS Reply_Message, r.Sender_Type AS Reply_Sender_Type
                FROM chat_messages m
                LEFT JOIN chat_messages r ON m.Reply_To = r.Message_ID
                WHERE m.Customer_ID = ?";
        $params = [$customer_id];

        if (!$all_threads) {
            if ($order_id) {
                $sql .= " AND m.Order_ID = ?";
                $params[] = $order_id;
            } else {
                $sql .= " AND (m.Order_ID IS NULL OR m.Order_ID = 0)";
            }
        }

        if ($before) {
            $sql .= " AND m.Message_ID < ?";
            $params[] = $before;
        }
        if ($after) {
            $sql .= " AND m.Message_ID > ?";
            $params[] = $after;
        }

        $sql .= " ORDER BY m.Message_ID " . ($after ? 'ASC' : 'DESC') . " LIMIT " . $limit;

        $stmt = $conn->prepare($sql);
        $stmt->execute($params);
        $messages = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if (!$after) {
            $messages = array_reverse($messages);
        }

        echo json_encode(['success' => true, 'messages' => $messages]);
        break;

    case 'unread':
        $stmt = $conn->query("SELECT COUNT(DISTINCT Customer_ID) FROM chat_messages WHERE Sender_Type = 'CUSTOMER' AND Is_Read = 0");
        $count = (int) $stmt->fetchColumn();

        echo json_encode(['success' => true, 'count' => $count]);
        break;

    case 'unread_by_customer':
        // Get unread count per customer for the sidebar
        $stmt = $conn->query("
            SELECT Customer_ID, COUNT(*) as unread_count
            FROM chat_messages
            WHERE Sender_Type = 'CUSTOMER' AND Is_Read = 0
            GROUP BY Customer_ID
        ");
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $result = [];
        foreach ($rows as $r) {
            $result[(int) $r['Customer_ID']] = (int) $r['unread_count'];
        }
        echo json_encode(['success' => true, 'unread' => $result]);
        break;

    case 'mark_read':
        if (!verify_app_csrf()) {
            http_response_code(403);
            echo json_encode(['success' => false, 'error' => 'Invalid CSRF token.']);
            exit;
        }
        $customer_id = (int) ($_POST['customer_id'] ?? 0);
        $sender_type = $_POST['sender_type'] ?? 'CUSTOMER';

        if ($customer_id <= 0) {
            echo json_encode(['success' => false, 'error' => 'Invalid customer.']);
            exit;
        }

        $stmt = $conn->prepare("UPDATE chat_messages SET Is_Read = 1 WHERE Customer_ID = ? AND Sender_Type = ? AND Is_Read = 0");
        $stmt->execute([$customer_id, $sender_type]);

        echo json_encode(['success' => true]);
        break;

    case 'resolve_thread':
        // Find-or-create lookup WITHOUT inserting: tells the UI exactly which
        // thread to open (and which key a send would use) for a customer,
        // optionally in the context of a sale. Opening is always read-only,
        // so rapid/double clicks can never duplicate conversations.
        $customer_id = (int) ($_GET['customer_id'] ?? 0);
        $sale_id = (int) ($_GET['sale_id'] ?? 0);
        $requested = null;
        $trans = null;
        if ($sale_id > 0) {
            [$requested, $customer_id] = $resolveSaleToOrder($sale_id, $customer_id);
            $ts = $conn->prepare("SELECT Transaction_Number FROM sales WHERE Sale_ID = ? LIMIT 1");
            $ts->execute([$sale_id]);
            $trans = $ts->fetchColumn() ?: null;
        }
        if ($customer_id <= 0) {
            echo json_encode(['success' => false, 'error' => 'Invalid customer.']);
            exit;
        }
        $final = $pickCustomerThread($customer_id, $requested);
        echo json_encode([
            'success' => true,
            'customer_id' => $customer_id,
            'order_id' => $final,
            'requested_order_id' => $requested,
            'sale_id' => $sale_id,
            'customer_name' => $customerDisplayName($customer_id),
            'transaction_number' => $trans
        ]);
        break;

    case 'conversations':
        // List all conversations with customer info and last message
        $stmt = $conn->query("
            SELECT 
                cm.Customer_ID,
                COALESCE(cm.Order_ID, 0) as conv_key,
                MAX(cm.Message_ID) as last_msg_id,
                MAX(cm.Created_At) as last_msg_time,
                SUM(CASE WHEN cm.Sender_Type = 'CUSTOMER' AND cm.Is_Read = 0 THEN 1 ELSE 0 END) as unread_count
            FROM chat_messages cm
            GROUP BY cm.Customer_ID, conv_key
            ORDER BY last_msg_time DESC
        ");
        $convRows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $conversations = [];
        foreach ($convRows as $row) {
            $custId = (int) $row['Customer_ID'];

            // Fetch customer info
            if (!isset($conversations[$custId])) {
                $custStmt = $conn->prepare("SELECT Customer_ID, First_Name, Last_Name, FB_Name, Contact_Number FROM customer WHERE Customer_ID = ?");
                $custStmt->execute([$custId]);
                $cust = $custStmt->fetch(PDO::FETCH_ASSOC);
                if (!$cust) continue;

                $custName = trim(($cust['First_Name'] ?? '') . ' ' . ($cust['Last_Name'] ?? ''));
                if (empty($custName)) $custName = $cust['FB_Name'] ?? 'Customer';

                $conversations[$custId] = [
                    'customer_id' => $custId,
                    'customer_name' => $custName,
                    'contact' => $cust['Contact_Number'] ?? '',
                    'conversations' => []
                ];
            }

            // Last message preview
            $msgStmt = $conn->prepare("SELECT Message, Attachment_Path, Attachment_Type, Attachment_Name FROM chat_messages WHERE Message_ID = ?");
            $msgStmt->execute([$row['last_msg_id']]);
            $lastMsg = $msgStmt->fetch(PDO::FETCH_ASSOC);

            $preview = $lastMsg['Message'] ?? '';
            if ($lastMsg['Attachment_Path']) {
                $preview = ($preview ? $preview . ' ' : '') . '📎 ' . ($lastMsg['Attachment_Name'] ?? ($lastMsg['Attachment_Type'] === 'image' ? 'Image' : 'Video'));
            }

            $conversations[$custId]['conversations'][] = [
                'order_id' => (int) $row['conv_key'] ?: null,
                'last_message' => $preview,
                'last_msg_time' => $row['last_msg_time'],
                'unread_count' => (int) $row['unread_count']
            ];
        }

        echo json_encode(['success' => true, 'conversations' => array_values($conversations)]);
        break;

    case 'search_customers':
        $q = trim($_GET['q'] ?? '');
        if (mb_strlen($q) < 2) {
            echo json_encode(['success' => true, 'customers' => []]);
            exit;
        }

        $like = '%' . $q . '%';
        $stmt = $conn->prepare("
            SELECT 
                c.Customer_ID,
                c.First_Name,
                c.Last_Name,
                c.FB_Name,
                c.Contact_Number,
                c.Email,
                COALESCE(NULLIF(CONCAT(c.First_Name, ' ', c.Last_Name), ' '), c.FB_Name, c.Username, c.Email) AS display_name,
                COALESCE(uc.unread_count, 0) AS unread_count,
                uc.last_msg_time
            FROM customer c
            LEFT JOIN (
                SELECT Customer_ID, 
                       SUM(CASE WHEN Sender_Type = 'CUSTOMER' AND Is_Read = 0 THEN 1 ELSE 0 END) AS unread_count,
                       MAX(Created_At) AS last_msg_time
                FROM chat_messages
                GROUP BY Customer_ID
            ) uc ON uc.Customer_ID = c.Customer_ID
            WHERE c.First_Name LIKE ? OR c.Last_Name LIKE ? OR c.FB_Name LIKE ? OR c.Email LIKE ? OR c.Username LIKE ?
            ORDER BY uc.last_msg_time DESC, c.First_Name ASC
            LIMIT 30
        ");
        $stmt->execute([$like, $like, $like, $like, $like]);
        $customers = $stmt->fetchAll(PDO::FETCH_ASSOC);

        echo json_encode(['success' => true, 'customers' => $customers]);
        break;

    default:
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Invalid action.']);
        break;
    }
} catch (Throwable $e) {
    error_log('Chat staff API error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Server error. Please try again.']);
}
