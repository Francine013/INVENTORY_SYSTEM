<?php
session_start();
require_once __DIR__ . '/config.php';
store_no_cache_headers();
header('Content-Type: application/json');

if (!store_is_logged_in()) {
    http_response_code(401);
    echo json_encode(['success' => false, 'error' => 'Please log in to use chat.']);
    exit;
}

$cust_id = (int) $_SESSION['customer_id'];
$action = $_GET['action'] ?? $_POST['action'] ?? '';

// Ensure uploads directory exists
$uploadsDir = __DIR__ . '/../uploads/chat/';
if (!is_dir($uploadsDir)) {
    mkdir($uploadsDir, 0755, true);
}

try {
    switch ($action) {
        case 'send':
            store_require_csrf_json();
            $message = trim($_POST['message'] ?? '');
            $order_id = !empty($_POST['order_id']) ? (int) $_POST['order_id'] : null;
            $reply_to = !empty($_POST['reply_to']) ? (int) $_POST['reply_to'] : null;
            $file = $_FILES['attachment'] ?? null;
            $uploadError = is_array($file) ? (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) : UPLOAD_ERR_NO_FILE;
            if (is_array($file) && $uploadError !== UPLOAD_ERR_NO_FILE && $uploadError !== UPLOAD_ERR_OK) {
                $tooLarge = in_array($uploadError, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true);
                echo json_encode([
                    'success' => false,
                    'code' => $tooLarge ? 'FILE_TOO_LARGE' : 'UPLOAD_FAILED',
                    'error' => $tooLarge
                        ? 'You reached the 15 MB limit. Please try again.'
                        : 'The upload did not complete. Please choose the file again and retry.'
                ]);
                exit;
            }
            $hasAttachment = $uploadError === UPLOAD_ERR_OK;

            if ($message === '' && !$hasAttachment) {
                echo json_encode(['success' => false, 'error' => 'Message or attachment required.']);
                exit;
            }
            if (mb_strlen($message) > 2000) {
                echo json_encode(['success' => false, 'error' => 'Message too long (max 2000 characters).']);
                exit;
            }

            if ($order_id) {
                $stmt = $conn->prepare("SELECT Order_ID FROM customer_orders WHERE Order_ID = ? AND Customer_ID = ?");
                $stmt->execute([$order_id, $cust_id]);
                if (!$stmt->fetch()) {
                    echo json_encode(['success' => false, 'error' => 'Invalid order.']);
                    exit;
                }
            }

            // Verify reply_to message exists if provided
            if ($reply_to) {
                $replyCheck = $conn->prepare("SELECT Message_ID FROM chat_messages WHERE Message_ID = ? AND Customer_ID = ?");
                $replyCheck->execute([$reply_to, $cust_id]);
                if (!$replyCheck->fetch()) {
                    $reply_to = null;
                }
            }

            // Handle file upload
            $attachment_path = null;
            $attachment_type = null;
            $attachment_name = null;
            $attachment_size = null;

            if (is_array($file) && $uploadError !== UPLOAD_ERR_NO_FILE) {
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

                $maxSize = 15 * 1024 * 1024;
                if ($file['size'] > $maxSize) {
                    echo json_encode(['success' => false, 'code' => 'FILE_TOO_LARGE', 'error' => 'You reached the 15 MB limit. Please try again.']);
                    exit;
                }

                $ext = pathinfo($file['name'], PATHINFO_EXTENSION);
                $filename = 'chat_' . $cust_id . '_' . $order_id . '_' . time() . '_' . bin2hex(random_bytes(8)) . '.' . $ext;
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

            $stmt = $conn->prepare("INSERT INTO chat_messages (Customer_ID, Order_ID, Sender_Type, Sender_ID, Message, Attachment_Path, Attachment_Type, Attachment_Name, Attachment_Size, Reply_To) VALUES (?, ?, 'CUSTOMER', ?, ?, ?, ?, ?, ?, ?)");
            $stmt->execute([$cust_id, $order_id, $cust_id, $message, $attachment_path, $attachment_type, $attachment_name, $attachment_size, $reply_to]);
            $msg_id = $conn->lastInsertId();

            echo json_encode(['success' => true, 'message_id' => (int) $msg_id]);
            break;

        case 'faq_send':
            store_require_csrf_json();
            $message = trim($_POST['message'] ?? '');
            $answer = trim($_POST['answer'] ?? '');
            $order_id = !empty($_POST['order_id']) ? (int) $_POST['order_id'] : null;

            if ($message === '' || $answer === '') {
                echo json_encode(['success' => false, 'error' => 'Invalid FAQ data.']);
                exit;
            }

            if ($order_id) {
                $stmt = $conn->prepare("SELECT Order_ID FROM customer_orders WHERE Order_ID = ? AND Customer_ID = ?");
                $stmt->execute([$order_id, $cust_id]);
                if (!$stmt->fetch()) {
                    echo json_encode(['success' => false, 'error' => 'Invalid order.']);
                    exit;
                }
            }

            $existing = $conn->prepare("SELECT Message_ID FROM chat_messages WHERE Customer_ID = ? AND Sender_Type = 'CUSTOMER' AND Message = ? AND Order_ID = ? AND Created_At >= DATE_SUB(NOW(), INTERVAL 10 MINUTE) ORDER BY Message_ID DESC LIMIT 1");
            $existing->execute([$cust_id, $message, $order_id]);
            $duplicateQuestion = $existing->fetchColumn();

            if ($duplicateQuestion) {
                echo json_encode(['success' => true, 'duplicate' => true, 'question_id' => (int) $duplicateQuestion]);
                exit;
            }

            // Insert customer question
            $stmt = $conn->prepare("INSERT INTO chat_messages (Customer_ID, Order_ID, Sender_Type, Sender_ID, Message, Attachment_Path, Attachment_Type, Attachment_Name, Attachment_Size) VALUES (?, ?, 'CUSTOMER', ?, ?, NULL, NULL, NULL, NULL)");
            $stmt->execute([$cust_id, $order_id, $cust_id, $message]);
            $question_msg_id = (int) $conn->lastInsertId();

            // Insert system answer
            $stmt = $conn->prepare("INSERT INTO chat_messages (Customer_ID, Order_ID, Sender_Type, Sender_ID, Message, Attachment_Path, Attachment_Type, Attachment_Name, Attachment_Size) VALUES (?, ?, 'SYSTEM', NULL, ?, NULL, NULL, NULL, NULL)");
            $stmt->execute([$cust_id, $order_id, $answer]);
            $answer_msg_id = (int) $conn->lastInsertId();

            echo json_encode(['success' => true, 'question_id' => $question_msg_id, 'answer_id' => $answer_msg_id]);
            break;

        case 'fetch':
            $before = !empty($_GET['before']) ? (int) $_GET['before'] : null;
            $after = !empty($_GET['after']) ? (int) $_GET['after'] : null;
            $limit = min(50, max(1, (int) ($_GET['limit'] ?? 50)));

            // Customer chat is one conversation across the order-context threads
            // used by staff, so cashier replies remain visible to the customer.
            $sql = "SELECT m.Message_ID, m.Customer_ID, m.Order_ID, m.Sender_Type, m.Sender_ID, m.Message, 
                           m.Attachment_Path, m.Attachment_Type, m.Attachment_Name, m.Attachment_Size,
                           m.Reply_To, m.Is_Read, m.Created_At,
                    r.Message AS Reply_Message, r.Sender_Type AS Reply_Sender_Type
                    FROM chat_messages m
                    LEFT JOIN chat_messages r ON m.Reply_To = r.Message_ID
                    WHERE m.Customer_ID = ?";
            $params = [$cust_id];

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
            $stmt = $conn->prepare("SELECT COUNT(*) FROM chat_messages WHERE Customer_ID = ? AND Sender_Type = 'CASHIER' AND Is_Read = 0");
            $stmt->execute([$cust_id]);
            $count = (int) $stmt->fetchColumn();

            echo json_encode(['success' => true, 'count' => $count]);
            break;

        case 'mark_read':
            store_require_csrf_json();
            $sender_type = $_POST['sender_type'] ?? 'CASHIER';

            $stmt = $conn->prepare("UPDATE chat_messages SET Is_Read = 1 WHERE Customer_ID = ? AND Sender_Type = ? AND Is_Read = 0");
            $stmt->execute([$cust_id, $sender_type]);

            echo json_encode(['success' => true]);
            break;

        case 'read_status':
            $order_id = !empty($_GET['order_id']) ? (int) $_GET['order_id'] : null;
            $sql = "SELECT Message_ID, Is_Read FROM chat_messages WHERE Customer_ID = ? AND Sender_Type = 'CASHIER'";
            $params = [$cust_id];
            if ($order_id) {
                $sql .= " AND Order_ID = ?";
                $params[] = $order_id;
            } else {
                $sql .= " AND (Order_ID IS NULL OR Order_ID = 0)";
            }
            $stmt = $conn->prepare($sql);
            $stmt->execute($params);
            $statusMap = [];
            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $statusMap[(int) $row['Message_ID']] = (int) $row['Is_Read'];
            }
            echo json_encode(['success' => true, 'status' => $statusMap]);
            break;

        case 'conversations':
            $stmt = $conn->prepare("
                SELECT 
                    COALESCE(Order_ID, 0) as conv_key,
                    MAX(Message_ID) as last_msg_id,
                    MAX(Created_At) as last_msg_time,
                    SUM(CASE WHEN Sender_Type = 'CASHIER' AND Is_Read = 0 THEN 1 ELSE 0 END) as unread_count
                FROM chat_messages
                WHERE Customer_ID = ?
                GROUP BY conv_key
                ORDER BY last_msg_time DESC
            ");
            $stmt->execute([$cust_id]);
            $conversations = $stmt->fetchAll(PDO::FETCH_ASSOC);

            foreach ($conversations as &$conv) {
                $msgStmt = $conn->prepare("SELECT Message, Attachment_Path, Attachment_Type, Attachment_Name FROM chat_messages WHERE Message_ID = ?");
                $msgStmt->execute([$conv['last_msg_id']]);
                $lastMsg = $msgStmt->fetch(PDO::FETCH_ASSOC);

                $preview = $lastMsg['Message'] ?? '';
                if ($lastMsg['Attachment_Path']) {
                    $preview = ($preview ? $preview . ' ' : '') . '📎 ' . ($lastMsg['Attachment_Name'] ?? ($lastMsg['Attachment_Type'] === 'image' ? 'Image' : 'Video'));
                }
                $conv['last_message'] = $preview;
            }
            unset($conv);

            echo json_encode(['success' => true, 'conversations' => $conversations]);
            break;

        default:
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Invalid action.']);
            break;
    }
} catch (Throwable $e) {
    error_log('Store chat API error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Server error. Please try again.']);
}
