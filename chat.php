<?php
require_once __DIR__ . '/config.php';

if (!store_is_logged_in()) {
    header('Location: login.php?return_to=chat.php');
    exit;
}

$cust_id = (int) $_SESSION['customer_id'];
$in_iframe = !empty($_GET['embed']);
$storeBasePath = rtrim(dirname(str_replace('\\', '/', $_SERVER['SCRIPT_NAME'] ?? '/chat.php')), '/');
if ($storeBasePath === '.' || $storeBasePath === '/') {
    $storeBasePath = '';
}
$chatAttachmentEndpoint = $storeBasePath . '/chat_attachment.php';

// Fetch customer conversations
$conversations = [];
try {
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
        $msgStmt = $conn->prepare("SELECT Message FROM chat_messages WHERE Message_ID = ?");
        $msgStmt->execute([$conv['last_msg_id']]);
        $conv['last_message'] = $msgStmt->fetchColumn();
    }
    unset($conv);
} catch (Throwable $e) {
    $conversations = [];
}

$storeName = 'Kicks on the South';
try {
    $settings = $conn->query("SELECT store_name FROM settings WHERE id = 1")->fetch(PDO::FETCH_ASSOC);
    if ($settings && !empty($settings['store_name'])) {
        $storeName = $settings['store_name'];
    }
} catch (Throwable $e) {
}

if (!$in_iframe) {
    require_once __DIR__ . '/includes/header.php';
}
?>
<script>window.STORE_CSRF_TOKEN = <?= json_encode(store_csrf_token()); ?>;</script>
<?php if ($in_iframe): ?>
<!DOCTYPE html>
<html lang="en" data-theme="light">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <base href="<?= htmlspecialchars((isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on' ? 'https' : 'http') . '://' . $_SERVER['HTTP_HOST'] . dirname($_SERVER['SCRIPT_NAME']) . '/') ?>">
    <title>Chat</title>
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }
        html, body { height: 100%; overflow: hidden; font-family: 'Jakarta Sans', sans-serif; background: #181818; color: var(--text-primary, #f0f0f0); }
    </style>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link rel="stylesheet" href="../jakarta-sans.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
    <link rel="stylesheet" href="style.css">
    <script>window.STORE_CSRF_TOKEN = <?= json_encode(store_csrf_token()); ?>;</script>
</head>
<body>
<?php endif; ?>

<?php if ($in_iframe): ?>
<!-- EMBED MODE: Direct conversation view inside the panel -->
<div style="display:flex; flex-direction:column; height:100%; overflow:hidden; background:#181818;">
    <div id="chatPageConvList" style="display:none;"></div>
    <!-- Messages area (active conversation directly shown) -->
    <div id="chatPageMessages" style="flex:1; overflow-y:auto; overflow-x:hidden; padding:16px; display:flex; flex-direction:column; gap:10px; background:#181818;"></div>

    <!-- FAQ Section -->
    <div id="chatPageFaq" style="border-top:1px solid rgba(255,255,255,0.08); background:#202020; flex-shrink:0;">
        <button id="chatFaqToggle" onclick="toggleFaq()" style="width:100%; padding:9px 16px; background:none; border:none; color:var(--text-secondary, #b3b3b3); font-size:0.75rem; font-weight:600; cursor:pointer; display:flex; align-items:center; justify-content:center; gap:7px; font-family:inherit; transition:color 0.2s;">
            <i class="fas fa-circle-question" style="color:var(--accent-primary, #B00020); font-size:0.85rem;"></i>
            Frequently Asked Questions
            <i id="chatFaqArrow" class="fas fa-chevron-up" style="font-size:0.6rem; transition:transform 0.2s;"></i>
        </button>
        <div id="chatFaqBody" class="chat-faq-section" style="padding:0 12px 10px; display:none;"></div>
    </div>

    <!-- Input always visible at bottom -->
    <div style="padding:11px 12px; border-top:1px solid rgba(255,255,255,0.08); background:#202020; flex-shrink:0;">
        <div id="chatPageAttachmentPreview" style="display:none; align-items:center; gap:8px; margin-bottom:8px; padding:6px 8px; background:#181818; border:1px solid rgba(255,255,255,0.12); border-radius:8px;">
            <div id="chatPageAttachmentThumbnail" style="width:42px; height:42px; display:flex; align-items:center; justify-content:center; overflow:hidden; border-radius:5px; background:#222222; color:var(--text-secondary); flex-shrink:0;"></div>
            <span id="chatPageAttachmentName" style="min-width:0; flex:1; overflow:hidden; text-overflow:ellipsis; white-space:nowrap; color:var(--text-primary); font-size:11px;"></span>
            <button type="button" onclick="clearChatPageAttachment()" title="Remove attachment" aria-label="Remove attachment" style="width:28px; height:28px; border:0; border-radius:6px; background:transparent; color:var(--text-secondary); cursor:pointer;"><i class="fas fa-times"></i></button>
        </div>
        <div id="chatReplyPreview" style="display:none; padding:6px 10px; margin-bottom:6px; background:rgba(176,0,32,0.1); border-left:3px solid var(--accent-primary, #B00020); border-radius:0 6px 6px 0; font-size:0.75rem; color:var(--text-secondary, #b3b3b3); position:relative;">
            <div id="chatReplyPreviewText" style="overflow:hidden; text-overflow:ellipsis; white-space:nowrap; padding-right:20px;"></div>
            <button onclick="cancelChatReply()" style="position:absolute; top:4px; right:4px; width:18px; height:18px; border-radius:50%; border:none; background:rgba(255,255,255,0.1); color:var(--text-secondary, #b3b3b3); cursor:pointer; display:flex; align-items:center; justify-content:center; font-size:9px;">&times;</button>
        </div>
        <form id="chatPageSendForm" action="javascript:void(0);" onsubmit="sendChatPageMessage(event); return false;" style="display:flex; gap:8px; align-items:flex-end;">
            <input type="hidden" id="chatPageOrderId" value="">
            <input type="file" id="chatPageAttachment" accept="image/jpeg,image/png,image/gif,image/webp,video/mp4,video/webm,video/quicktime" style="display:none;" onchange="previewChatPageAttachment(this)">
            <button type="button" onclick="document.getElementById('chatPageAttachment').click()" title="Attach image or video" aria-label="Attach image or video" style="width:40px; height:40px; border:1px solid rgba(255,255,255,0.14); border-radius:10px; background:#181818; color:var(--text-secondary, #b3b3b3); cursor:pointer; display:flex; align-items:center; justify-content:center; flex-shrink:0; transition:border-color 0.2s, color 0.2s;">
                <i class="fas fa-paperclip"></i>
            </button>
            <textarea id="chatPageInput" placeholder="Type a message..." rows="1"
                style="flex:1; background:#181818; border:1px solid rgba(255,255,255,0.14); border-radius:10px; padding:10px 14px; color:var(--text-primary, #f0f0f0); font-size:0.85rem; resize:none; max-height:100px; font-family:inherit; outline:none; line-height:1.4; transition:border-color 0.2s;"
                onkeydown="handleChatPageKeydown(event)" oninput="autoResizeChatPageInput(this); sendChatTyping();"></textarea>
            <button type="submit" id="chatPageSendBtn"
                style="width:40px; height:40px; border-radius:50%; border:none; background:var(--accent-gradient, linear-gradient(135deg, #B00020 0%, #800015 100%)); color:#fff; cursor:pointer; display:flex; align-items:center; justify-content:center; flex-shrink:0; font-size:0.9rem; box-shadow: 0 2px 8px rgba(176,0,32,0.35);">
                <i class="fas fa-paper-plane"></i>
            </button>
        </form>
    </div>
</div>

<?php else: ?>
<!-- STANDALONE MODE: Full page with its own header (mobile) -->
<style>
    .chat-page-container {
        max-width: 680px;
        margin: 0 auto;
        padding: 16px 14px 40px;
        min-height: calc(100vh - 200px);
    }
    .chat-page-header {
        display: flex;
        align-items: center;
        gap: 12px;
        margin-bottom: 16px;
        padding-bottom: 12px;
        border-bottom: 1px solid var(--border-color, rgba(255,255,255,0.08));
    }
    .chat-back-btn {
        width: 36px; height: 36px; border-radius: 50%;
        background: rgba(255,255,255,0.06);
        border: 1px solid rgba(255,255,255,0.14);
        color: var(--text-primary, #f0f0f0);
        display: inline-flex; align-items: center; justify-content: center;
        text-decoration: none; transition: all 0.2s ease;
    }
    .chat-back-btn:hover { background: rgba(255,255,255,0.12); color: var(--accent-primary, #B00020); border-color: var(--accent-primary, #B00020); }
    @media (max-width: 768px) {
        .chat-back-btn { display: none !important; }
    }
    .chat-page-title {
        font-size: 1.25rem; font-weight: 800; color: var(--text-primary, #ffffff);
        margin: 0; font-family: 'Jakarta Sans', sans-serif;
    }
    .chat-conv-card {
        background: #202020;
        border: 1px solid rgba(255,255,255,0.1);
        border-radius: 12px; padding: 14px 16px;
        cursor: pointer; transition: all 0.2s ease;
        display: flex; gap: 12px; align-items: center;
        margin-bottom: 10px;
    }
    .chat-conv-card:hover { background: #262626; border-color: rgba(255,255,255,0.18); }
    .chat-conv-icon {
        width: 44px; height: 44px; border-radius: 50%;
        background: rgba(176,0,32,0.15); display: flex; align-items: center; justify-content: center;
        flex-shrink: 0; color: var(--accent-primary, #B00020); font-size: 1.1rem;
    }
    .chat-conv-info { flex: 1; min-width: 0; }
    .chat-conv-title-row { display: flex; justify-content: space-between; align-items: center; }
    .chat-full-container {
        max-width: 680px; margin: 0 auto;
        display: flex; flex-direction: column;
        height: calc(100vh - 120px);
    }
    .chat-full-header {
        padding: 13px 16px; border-bottom: 1px solid rgba(255,255,255,0.08);
        display: flex; align-items: center; gap: 10px;
        background: #202020;
        border-radius: 12px 12px 0 0; flex-shrink: 0;
    }
    .chat-full-messages {
        flex: 1; overflow-y: auto; overflow-x: hidden; padding: 16px;
        background: #181818;
        border-left: 1px solid rgba(255,255,255,0.08);
        border-right: 1px solid rgba(255,255,255,0.08);
        display: flex; flex-direction: column; gap: 10px;
        min-height: 300px;
    }
    .chat-full-input {
        padding: 12px 16px; border-top: 1px solid rgba(255,255,255,0.08);
        background: #202020;
        border-radius: 0 0 12px 12px; flex-shrink: 0;
    }
</style>

<div class="store-content chat-page-container" id="chatPageContainer">
    <div id="chatPageListView" style="display:none;"></div>

    <div id="chatPageActiveView" style="display:block;">
        <div class="chat-full-container">
            <div class="chat-full-header">
                <a href="index.php" class="chat-back-btn" style="width:32px; height:32px;" title="Back to Store">
                    <i class="fas fa-arrow-left" style="font-size:0.85rem;"></i>
                </a>
                <div>
                    <div style="font-weight:700; font-size:0.9rem; color:var(--text-primary, #ffffff);" id="chatPageConvTitle">Store Support</div>
                    <div style="font-size:0.75rem; color:var(--text-secondary, #b3b3b3);"><?= htmlspecialchars($storeName) ?></div>
                </div>
            </div>
            <div class="chat-full-messages" id="chatPageMessages">
                <div style="text-align:center; padding:40px 20px; color:var(--text-secondary);">
                    <i class="fas fa-spinner fa-spin" style="font-size:1.5rem; opacity:0.4;"></i>
                </div>
            </div>
            <!-- FAQ Section -->
            <div id="chatPageFaq" style="border-top:1px solid rgba(255,255,255,0.08); background:#202020; flex-shrink:0;">
                <button id="chatFaqToggle" onclick="toggleFaq()" style="width:100%; padding:9px 16px; background:none; border:none; color:var(--text-secondary, #b3b3b3); font-size:0.75rem; font-weight:600; cursor:pointer; display:flex; align-items:center; justify-content:center; gap:7px; font-family:inherit; transition:color 0.2s;">
                    <i class="fas fa-circle-question" style="color:var(--accent-primary, #B00020); font-size:0.85rem;"></i>
                    Frequently Asked Questions
                    <i id="chatFaqArrow" class="fas fa-chevron-up" style="font-size:0.6rem; transition:transform 0.2s;"></i>
                </button>
                <div id="chatFaqBody" class="chat-faq-section" style="padding:0 12px 10px; display:none;"></div>
            </div>
            <div class="chat-full-input">
                <div id="chatPageAttachmentPreview" style="display:none; align-items:center; gap:8px; margin-bottom:8px; padding:6px 8px; background:#181818; border:1px solid rgba(255,255,255,0.12); border-radius:8px;">
                    <div id="chatPageAttachmentThumbnail" style="width:42px; height:42px; display:flex; align-items:center; justify-content:center; overflow:hidden; border-radius:5px; background:#222222; color:var(--text-secondary); flex-shrink:0;"></div>
                    <span id="chatPageAttachmentName" style="min-width:0; flex:1; overflow:hidden; text-overflow:ellipsis; white-space:nowrap; color:var(--text-primary); font-size:11px;"></span>
                    <button type="button" onclick="clearChatPageAttachment()" title="Remove attachment" aria-label="Remove attachment" style="width:28px; height:28px; border:0; border-radius:6px; background:transparent; color:var(--text-secondary); cursor:pointer;"><i class="fas fa-times"></i></button>
                </div>
                <div id="chatReplyPreview2" style="display:none; padding:6px 10px; margin-bottom:6px; background:rgba(176,0,32,0.1); border-left:3px solid var(--accent-primary, #B00020); border-radius:0 6px 6px 0; font-size:0.75rem; color:var(--text-secondary, #b3b3b3); position:relative;">
                    <div id="chatReplyPreviewText2" style="overflow:hidden; text-overflow:ellipsis; white-space:nowrap; padding-right:20px;"></div>
                    <button onclick="cancelChatReply()" style="position:absolute; top:4px; right:4px; width:18px; height:18px; border-radius:50%; border:none; background:rgba(255,255,255,0.1); color:var(--text-secondary, #b3b3b3); cursor:pointer; display:flex; align-items:center; justify-content:center; font-size:9px;">&times;</button>
                </div>
                <form id="chatPageSendForm" action="javascript:void(0);" onsubmit="sendChatPageMessage(event); return false;" style="display:flex; gap:8px; align-items:flex-end;">
                    <input type="hidden" id="chatPageOrderId" value="">
                    <input type="file" id="chatPageAttachment" accept="image/jpeg,image/png,image/gif,image/webp,video/mp4,video/webm,video/quicktime" style="display:none;" onchange="previewChatPageAttachment(this)">
                    <button type="button" onclick="document.getElementById('chatPageAttachment').click()" title="Attach image or video" aria-label="Attach image or video" style="width:40px; height:40px; border:1px solid rgba(255,255,255,0.14); border-radius:10px; background:#181818; color:var(--text-secondary, #b3b3b3); cursor:pointer; display:flex; align-items:center; justify-content:center; flex-shrink:0; transition:border-color 0.2s, color 0.2s;">
                        <i class="fas fa-paperclip"></i>
                    </button>
                    <textarea id="chatPageInput" placeholder="Type a message..." rows="1"
                        style="flex:1; background:#181818; border:1px solid rgba(255,255,255,0.14); border-radius:10px; padding:10px 14px; color:var(--text-primary, #f0f0f0); font-size:0.85rem; resize:none; max-height:100px; font-family:inherit; outline:none; line-height:1.4; transition:border-color 0.2s;"
                        onkeydown="handleChatPageKeydown(event)" oninput="autoResizeChatPageInput(this); sendChatTyping();"></textarea>
                    <button type="submit" id="chatPageSendBtn"
                        style="width:40px; height:40px; border-radius:50%; border:none; background:var(--accent-gradient, linear-gradient(135deg, #B00020 0%, #800015 100%)); color:#fff; cursor:pointer; display:flex; align-items:center; justify-content:center; flex-shrink:0; font-size:0.9rem; box-shadow: 0 2px 8px rgba(176,0,32,0.35);">
                        <i class="fas fa-paper-plane"></i>
                    </button>
                </form>
            </div>
        </div>
    </div>
</div>
<?php endif; ?>

<div id="chatUploadValidationModal" role="dialog" aria-modal="true" aria-labelledby="chatUploadValidationTitle" style="display:none; position:fixed; inset:0; z-index:1100000; align-items:center; justify-content:center; padding:16px; background:rgba(0,0,0,.68);">
    <div style="width:min(100%,360px); padding:20px; border-radius:12px; background:#222222; border:1px solid rgba(255,255,255,0.14); color:var(--text-primary,#fff); box-shadow:0 18px 50px rgba(0,0,0,.5);">
        <div style="display:flex; align-items:center; gap:10px; margin-bottom:10px;">
            <i class="fas fa-circle-exclamation" style="font-size:20px; color:var(--accent-primary, #B00020);"></i>
            <h2 id="chatUploadValidationTitle" style="margin:0; font-size:16px;">Attachment not accepted</h2>
        </div>
        <p id="chatUploadValidationMessage" style="margin:0 0 16px; color:var(--text-secondary,#b3b3b3); font-size:13px; line-height:1.5;"></p>
        <div style="display:flex; justify-content:flex-end;">
            <button type="button" onclick="closeChatUploadValidation()" style="min-width:84px; padding:9px 16px; border:0; border-radius:7px; background:var(--accent-gradient, linear-gradient(135deg, #B00020 0%, #800015 100%)); color:#fff; font-weight:700; cursor:pointer;">OK</button>
        </div>
    </div>
</div>

<style>
    .chat-faq-section { text-align:center; max-height:220px; overflow-y:auto; }
    .chat-faq-title { font-size:0.72rem; color:var(--text-muted, #888888); margin-bottom:10px; text-transform:uppercase; letter-spacing:0.5px; font-weight:600; }
    .chat-faq-btn {
        display:flex; align-items:center; gap:8px; width:100%; text-align:left; padding:10px 14px; margin-bottom:6px;
        background:rgba(255,255,255,0.05); border:1px solid rgba(255,255,255,0.08);
        border-radius:10px; color:var(--text-primary, #f0f0f0); font-size:0.82rem;
        cursor:pointer; transition:all 0.2s ease; font-family:inherit; line-height:1.4;
    }
    .chat-faq-btn:hover { background:rgba(176,0,32,0.12); border-color:rgba(176,0,32,0.35); color:#ffffff; }
    .chat-faq-btn:active { transform:scale(0.98); }
    .chat-faq-btn i { color:var(--accent-primary, #B00020); font-size:0.8rem; flex-shrink:0; }
    .chat-faq-section::-webkit-scrollbar { width:4px; }
    .chat-faq-section::-webkit-scrollbar-thumb { background:rgba(255,255,255,0.15); border-radius:4px; }

    /* Modern slim scrollbar for chat messages */
    #chatPageMessages::-webkit-scrollbar,
    .chat-full-messages::-webkit-scrollbar {
        width: 5px;
    }
    #chatPageMessages::-webkit-scrollbar-track,
    .chat-full-messages::-webkit-scrollbar-track {
        background: transparent;
    }
    #chatPageMessages::-webkit-scrollbar-thumb,
    .chat-full-messages::-webkit-scrollbar-thumb {
        background: rgba(255, 255, 255, 0.2);
        border-radius: 4px;
    }
    #chatPageMessages::-webkit-scrollbar-thumb:hover,
    .chat-full-messages::-webkit-scrollbar-thumb:hover {
        background: rgba(255, 255, 255, 0.35);
    }
    #chatPageMessages,
    .chat-full-messages {
        scrollbar-width: thin;
        scrollbar-color: rgba(255, 255, 255, 0.2) transparent;
        overflow-x: hidden !important;
    }

    @keyframes chatBubbleIn {
        from { opacity:0; transform:translateY(12px) scale(0.95); }
        to { opacity:1; transform:translateY(0) scale(1); }
    }
    .chat-bubble-anim { animation: chatBubbleIn 0.3s ease forwards; }

    .chat-typing { display:flex; align-items:center; gap:4px; }
    .chat-typing-dot {
        width:7px; height:7px; border-radius:50%; background:var(--text-muted, #888888);
        animation: chatTypingBounce 1.2s infinite ease-in-out;
    }
    .chat-typing-dot:nth-child(2) { animation-delay:0.15s; }
    .chat-typing-dot:nth-child(3) { animation-delay:0.3s; }
    @keyframes chatTypingBounce {
        0%, 60%, 100% { transform:translateY(0); opacity:0.4; }
        30% { transform:translateY(-5px); opacity:1; }
    }

    .chat-bubble-wrap {
        position: relative;
        display: flex;
        align-items: flex-start;
        margin-bottom: 2px;
        width: 100%;
        box-sizing: border-box;
    }
    .chat-bubble {
        position: relative;
        max-width: min(82%, 360px);
        min-width: 0;
        padding: 10px 14px;
        border-radius: 14px;
        font-size: 0.82rem;
        line-height: 1.4;
        word-break: break-word;
        overflow-wrap: anywhere;
        box-sizing: border-box;
    }
    .chat-attachment-image-button,
    .chat-attachment-video-wrap {
        display: block;
        width: 100%;
        max-width: 100%;
        min-width: 0;
        margin-top: 6px;
    }
    .chat-attachment-image {
        display: block;
        max-width: 100%;
        max-height: min(50vh, 320px);
        width: auto;
        height: auto;
        object-fit: contain;
        border-radius: 8px;
    }
    .chat-attachment-video-wrap { position: relative; }
    .chat-attachment-video { display: block; width: 100%; max-width: 100%; max-height: min(50vh, 320px); border-radius: 8px; }
    .chat-bubble.bubble-in {
        align-self: flex-start;
        background: #252528;
        color: var(--text-primary, #f0f0f0);
        border-bottom-left-radius: 4px;
        border: 1px solid rgba(255, 255, 255, 0.12);
    }
    .chat-bubble.bubble-out {
        align-self: flex-end;
        background: var(--accent-gradient, linear-gradient(135deg, #B00020 0%, #800015 100%));
        color: #ffffff !important;
        border-bottom-right-radius: 4px;
        box-shadow: 0 2px 8px rgba(176, 0, 32, 0.25);
    }
    .chat-bubble-reply {
        display: none;
        position: absolute;
        top: 6px;
        width: 24px;
        height: 24px;
        border-radius: 50%;
        border: none;
        cursor: pointer;
        align-items: center;
        justify-content: center;
        font-size: 10px;
        background: rgba(0, 0, 0, 0.25);
        color: rgba(255, 255, 255, 0.8);
        backdrop-filter: blur(4px);
        transition: all 0.15s ease;
        z-index: 2;
    }
    .chat-bubble:hover .chat-bubble-reply,
    .chat-bubble-wrap:hover .chat-bubble-reply {
        display: flex;
    }
    .chat-bubble-reply:hover {
        background: rgba(0, 0, 0, 0.45);
        color: #fff;
    }
    .bubble-out .chat-bubble-reply { left: -30px; }
    .bubble-in .chat-bubble-reply { right: -30px; }
    .chat-reply-ref {
        padding: 6px 10px; margin-bottom: 5px; border-radius: 8px;
        background: rgba(255, 255, 255, 0.08); border-left: 3px solid;
        font-size: 0.72rem; line-height: 1.3; max-height: 48px; overflow: hidden;
        cursor: default;
    }
    .bubble-out .chat-reply-ref { border-color: rgba(255, 255, 255, 0.5); color: rgba(255, 255, 255, 0.85); }
    .bubble-in .chat-reply-ref { border-color: var(--accent-primary, #B00020); color: var(--text-muted, #a1a1aa); }
    .chat-reply-ref-sender { font-weight: 700; margin-bottom: 2px; }
    .bubble-out .chat-reply-ref-sender { color: rgba(255, 255, 255, 0.95); }
    .bubble-in .chat-reply-ref-sender { color: var(--text-primary, #ffffff); }
    @media (max-width: 600px) {
        .chat-bubble { max-width: 92%; }
        .chat-bubble-reply,
        .bubble-out .chat-bubble-reply,
        .bubble-in .chat-bubble-reply {
            position: static;
            display: inline-flex;
            width: 24px;
            height: 24px;
            margin-top: 6px;
            vertical-align: middle;
        }
    }
</style>
<script src="includes/chat_media_viewer.js?v=<?= time(); ?>"></script>
<script>
(function(){
    var activeConv = null;
    var lastMsgId = 0;
    var pollInterval = null;
    var chatInitialLoadDone = false;
    var isInIframe = <?= $in_iframe ? 'true' : 'false' ?>;

    var FAQ_DATA = {
        'What products do you sell?': 'We sell a wide variety of sneakers, shoes, and footwear from popular brands. We also offer free socks with every shoe purchase, subject to stock availability.',
        'How can I place an order?': 'Simply browse our products, add items to your cart, and proceed to checkout. Choose your payment method (GCash or PayMaya), upload your proof of payment, and we\'ll process your order right away.',
        'What payment methods do you accept?': 'We accept GCash and PayMaya as our payment methods. You can pay by scanning the QR code provided during checkout and uploading your proof of payment.',
        'Do you accept Cash on Delivery (COD)?': 'Product payment must be made upfront via GCash or PayMaya. However, the shipping fee is Cash on Delivery (COD) — you pay the rider directly upon delivery.',
        'How much is the shipping fee?': 'Shipping fees vary depending on your delivery location. The exact shipping fee will be shown in your order tracking once your order status reaches "Out for Delivery."',
        'How long does delivery take?': 'Delivery times depend on your location. You can track your order\'s progress in real-time through the order tracking feature in your account.',
        'How can I track my order?': 'You can track your order by going to your account and viewing the order tracking timeline. It shows each step from payment verification to delivery, including rider assignment and delivery status.',
        'Can I cancel, return, or exchange my order?': 'You may cancel your order before it is processed. For delivery concerns or issues, please contact us through the chat and our team will assist you. Reach out to us for any order-related concerns.'
    };

    var convListEl = document.getElementById('chatPageConvList');
    var messagesEl = document.getElementById('chatPageMessages');
    var chatInput = document.getElementById('chatPageInput');
    var faqBody = document.getElementById('chatFaqBody');
    var faqArrow = document.getElementById('chatFaqArrow');
    var chatReplyToId = null;
    var chatReplyToMsg = null;
    var chatTypingTimer = null;
    var chatTypingSent = 0;
    var chatPageAttachmentPreviewUrl = null;
    var chatAttachmentEndpoint = <?= json_encode($chatAttachmentEndpoint, JSON_UNESCAPED_SLASHES); ?>;

    window.showChatUploadValidation = function(message) {
        var modal = document.getElementById('chatUploadValidationModal');
        var messageEl = document.getElementById('chatUploadValidationMessage');
        if (!modal || !messageEl) return;
        messageEl.textContent = message;
        modal.style.display = 'flex';
        var closeButton = modal.querySelector('button');
        if (closeButton) closeButton.focus();
    };

    window.closeChatUploadValidation = function() {
        var modal = document.getElementById('chatUploadValidationModal');
        if (modal) modal.style.display = 'none';
    };

    document.addEventListener('keydown', function(event) {
        if (event.key === 'Escape') window.closeChatUploadValidation();
    });

    var listView = document.getElementById('chatPageListView') || convListEl;

    function sendChatTyping() {
        if (activeConv === null) return;
        var now = Date.now();
        if (now - chatTypingSent < 2000) return;
        chatTypingSent = now;
        fetch('typing_api.php?action=set&order_id=' + (activeConv || ''), { credentials: 'include' })
            .catch(function() {});
    }

    function clearChatTyping() {
        fetch('typing_api.php?action=clear&order_id=' + (activeConv || ''), { credentials: 'include' })
            .catch(function() {});
    }

    function showChatTypingIndicator() {
        var existing = messagesEl.querySelector('.chat-typing-wrap');
        if (existing) return;
        var el = document.createElement('div');
        el.className = 'chat-typing-wrap';
        el.style.cssText = 'width:100%; display:flex; justify-content:flex-start; align-items:flex-start; margin-bottom:2px;';
        el.innerHTML = '<div class="chat-typing" style="background:#252528; border:1px solid rgba(255,255,255,0.12); border-radius:14px; border-bottom-left-radius:4px; padding:10px 16px;">'
            + '<div class="chat-typing-dot"></div><div class="chat-typing-dot"></div><div class="chat-typing-dot"></div></div>';
        messagesEl.appendChild(el);
        messagesEl.scrollTop = messagesEl.scrollHeight;
    }

    function hideChatTypingIndicator() {
        var el = messagesEl.querySelector('.chat-typing-wrap');
        if (el) el.remove();
    }

    function checkCashierTyping() {
        if (activeConv === null) return;
        fetch('typing_api.php?action=check&order_id=' + (activeConv || ''), { credentials: 'include' })
            .then(function(r) { return r.json(); })
            .then(function(data) {
                if (data.success && data.typing) {
                    showChatTypingIndicator();
                } else {
                    hideChatTypingIndicator();
                }
            })
            .catch(function() {});
    }

    function populateFaq() {
        var html = '';
        Object.keys(FAQ_DATA).forEach(function(q) {
            html += '<button class="chat-faq-btn" onclick="handleFaqClick(this)" data-question="' + escapeHtml(q) + '">'
                + '<i class="fas fa-circle-question"></i>' + escapeHtml(q) + '</button>';
        });
        faqBody.innerHTML = html;
    }

    window.toggleFaq = function() {
        var isVisible = faqBody.style.display !== 'none';
        faqBody.style.display = isVisible ? 'none' : 'block';
        faqArrow.style.transform = isVisible ? 'rotate(0deg)' : 'rotate(180deg)';
        setTimeout(function() {
            if (messagesEl) messagesEl.scrollTop = messagesEl.scrollHeight;
        }, 50);
    };

    window.setChatReplyTo = function(msgId, senderType, message) {
        chatReplyToId = msgId;
        chatReplyToMsg = { Sender_Type: senderType, Message: message };
        var label = senderType === 'CUSTOMER' ? 'You' : (senderType === 'SYSTEM' ? 'Store Assistant' : 'Store Support');
        var text = label + ': ' + (message.length > 80 ? message.substring(0, 80) + '...' : message);
        var preview1 = document.getElementById('chatReplyPreview');
        var text1 = document.getElementById('chatReplyPreviewText');
        var preview2 = document.getElementById('chatReplyPreview2');
        var text2 = document.getElementById('chatReplyPreviewText2');
        if (preview1 && text1) { text1.textContent = text; preview1.style.display = 'block'; }
        if (preview2 && text2) { text2.textContent = text; preview2.style.display = 'block'; }
        chatInput.focus();
    };

    window.cancelChatReply = function() {
        chatReplyToId = null;
        chatReplyToMsg = null;
        var preview1 = document.getElementById('chatReplyPreview');
        var preview2 = document.getElementById('chatReplyPreview2');
        if (preview1) preview1.style.display = 'none';
        if (preview2) preview2.style.display = 'none';
    };

    window.previewChatPageAttachment = function(input) {
        var file = input && input.files ? input.files[0] : null;
        var preview = document.getElementById('chatPageAttachmentPreview');
        var thumbnail = document.getElementById('chatPageAttachmentThumbnail');
        var name = document.getElementById('chatPageAttachmentName');
        if (!file || !preview || !thumbnail || !name) return;

        var allowedTypes = ['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'video/mp4', 'video/webm', 'video/quicktime'];
        if (allowedTypes.indexOf(file.type) === -1) {
            window.showChatUploadValidation('Choose a JPG, PNG, GIF, WebP, MP4, WebM, or MOV file.');
            input.value = '';
            return;
        }
        if (file.size > 35 * 1024 * 1024) {
            window.showChatUploadValidation('This file is too large. Choose an image or video smaller than 35 MB.');
            input.value = '';
            return;
        }

        if (chatPageAttachmentPreviewUrl) URL.revokeObjectURL(chatPageAttachmentPreviewUrl);
        chatPageAttachmentPreviewUrl = URL.createObjectURL(file);
        name.textContent = file.name;
        thumbnail.textContent = '';
        if (file.type.indexOf('image/') === 0) {
            var image = document.createElement('img');
            image.src = chatPageAttachmentPreviewUrl;
            image.alt = 'Selected image preview';
            image.style.cssText = 'width:100%; height:100%; object-fit:cover;';
            thumbnail.appendChild(image);
        } else {
            var icon = document.createElement('i');
            icon.className = 'fas fa-video';
            thumbnail.appendChild(icon);
        }
        preview.style.display = 'flex';
    };

    window.clearChatPageAttachment = function() {
        var input = document.getElementById('chatPageAttachment');
        var preview = document.getElementById('chatPageAttachmentPreview');
        var thumbnail = document.getElementById('chatPageAttachmentThumbnail');
        var name = document.getElementById('chatPageAttachmentName');
        if (input) input.value = '';
        if (preview) preview.style.display = 'none';
        if (thumbnail) thumbnail.textContent = '';
        if (name) name.textContent = '';
        if (chatPageAttachmentPreviewUrl) {
            URL.revokeObjectURL(chatPageAttachmentPreviewUrl);
            chatPageAttachmentPreviewUrl = null;
        }
    };

    function buildChatReplyRefHtml(m) {
        if (!m.Reply_To || !m.Reply_Message) return '';
        var refSender = m.Reply_Sender_Type === 'CUSTOMER' ? 'You' : (m.Reply_Sender_Type === 'SYSTEM' ? 'Store Assistant' : 'Store Support');
        var refText = (m.Reply_Message || '').length > 100 ? m.Reply_Message.substring(0, 100) + '...' : m.Reply_Message;
        return '<div class="chat-reply-ref">'
            + '<div class="chat-reply-ref-sender">' + escapeHtml(refSender) + '</div>'
            + '<div>' + escapeHtml(refText) + '</div>'
            + '</div>';
    }

    window.showChatPageConversations = function() {
        clearChatTyping();
        activeConv = null;
        lastMsgId = 0;
        if (pollInterval) { clearInterval(pollInterval); pollInterval = null; }
        if (isInIframe) {
            convListEl.style.display = 'block';
            messagesEl.style.display = 'none';
        } else {
            listView.style.display = 'block';
            document.getElementById('chatPageActiveView').style.display = 'none';
        }
    };

    window.openChatPageConversation = function(orderId) {
        activeConv = orderId;
        document.getElementById('chatPageOrderId').value = orderId || '';
        cancelChatReply();
        if (isInIframe) {
            convListEl.style.display = 'none';
            messagesEl.style.display = 'flex';
            messagesEl.innerHTML = '<div style="text-align:center; padding:40px 20px; color:var(--text-secondary);"><i class="fas fa-spinner fa-spin" style="font-size:1.5rem; opacity:0.4;"></i></div>';
        } else {
            var title = orderId > 0 ? 'Order #' + orderId : '';
            var titleEl = document.getElementById('chatPageConvTitle');
            if (titleEl) {
                titleEl.textContent = title || 'Store Support';
                titleEl.style.display = 'block';
            }
            listView.style.display = 'none';
            document.getElementById('chatPageActiveView').style.display = 'block';
        }
        lastMsgId = 0;
        chatInitialLoadDone = false;
        fetchChatPageMessages(orderId);
        if (pollInterval) clearInterval(pollInterval);
        pollInterval = setInterval(function() {
            if (activeConv !== null) {
                fetchChatPageMessages(activeConv);
                syncReadStatus();
                checkCashierTyping();
            }
        }, 1500);
    };

    function createMessageBubbleElement(m, isAnimated) {
        var isCustomer = m.Sender_Type === 'CUSTOMER';
        var isSystem = m.Sender_Type === 'SYSTEM';
        var isRead = parseInt(m.Is_Read, 10) === 1;

        var wrap = document.createElement('div');
        wrap.setAttribute('data-msg-id', m.Message_ID);
        wrap.className = 'chat-bubble-wrap';
        wrap.style.cssText = 'position:relative; display:flex; align-items:flex-start; margin-bottom:2px; width:100%; '
            + (isCustomer ? 'justify-content:flex-end;' : 'justify-content:flex-start;');

        var bubble = document.createElement('div');
        bubble.className = 'chat-bubble ' + (isCustomer ? 'bubble-out' : 'bubble-in');
        if (isAnimated) {
            bubble.classList.add('chat-bubble-anim');
        }

        var safeMsg = (m.Message || '').replace(/\\/g, '\\\\').replace(/'/g, "\\'").replace(/\n/g, ' ');
        var replyBtnHtml = '<button class="chat-bubble-reply" onclick="setChatReplyTo(' + m.Message_ID + ',\'' + m.Sender_Type + '\',\'' + safeMsg + '\')" title="Reply"><i class="fas fa-reply"></i></button>';

        if (isSystem) {
            bubble.innerHTML = '<div style="font-size:0.68rem; color:var(--accent-primary, #B00020); font-weight:700; margin-bottom:4px; display:flex; align-items:center; gap:5px;"><i class="fas fa-headset" style="font-size:0.75rem;"></i> Store Assistant</div>'
                + buildChatReplyRefHtml(m)
                + '<div style="color:var(--text-primary, #f0f0f0) !important;">' + escapeHtml(m.Message) + '</div>'
                + '<div style="font-size:0.65rem; margin-top:4px; color:var(--text-muted, #a1a1aa) !important; text-align:left;">'
                + '<span>' + (m.Created_At ? formatChatTime(m.Created_At) : 'Just now') + '</span></div>'
                + replyBtnHtml;
        } else {
            var statusText = '';
            if (isCustomer) {
                statusText = isRead
                    ? ' <span data-read-status style="margin-left:6px; color:#ffffff !important; font-weight:600;" title="Read by store"><i class="fas fa-check-double"></i> Read</span>'
                    : ' <span data-read-status style="margin-left:6px; color:rgba(255,255,255,0.9) !important;" title="Sent"><i class="fas fa-check"></i> Sent</span>';
            }

            var senderHeader = '';
            if (!isCustomer) {
                senderHeader = '<div style="font-size:0.68rem; color:var(--accent-primary, #B00020); font-weight:700; margin-bottom:4px; display:flex; align-items:center; gap:5px;"><i class="fas fa-shield-halved" style="font-size:0.75rem;"></i> Store Support</div>';
            }

            var attachmentMarkup = '';
            var attachmentUrl = chatAttachmentEndpoint + '?id=' + encodeURIComponent(m.Message_ID);
            if (m.Attachment_Path && m.Attachment_Type === 'image') {
                attachmentMarkup = '<button type="button" class="chat-attachment-image-button" onclick="openChatMediaViewer(\'' + attachmentUrl + '\', \'image\')" aria-label="View attached image" style="padding:0; border:0; background:transparent; cursor:zoom-in;">'
                    + '<img class="chat-attachment-image" src="' + attachmentUrl + '" alt="' + escapeHtml(m.Attachment_Name || 'Chat image') + '" loading="lazy">'
                    + '</button>';
            } else if (m.Attachment_Path && m.Attachment_Type === 'video') {
                attachmentMarkup = '<div class="chat-attachment-video-wrap">'
                    + '<video class="chat-attachment-video" controls playsinline preload="metadata">'
                    + '<source src="' + attachmentUrl + '">Your browser does not support video playback.'
                    + '</video><button type="button" onclick="openChatMediaViewer(\'' + attachmentUrl + '\', \'video\')" aria-label="Expand video" title="Expand video" style="position:absolute; top:6px; right:6px; width:28px; height:28px; border:0; border-radius:6px; background:rgba(0,0,0,.65); color:#fff; cursor:pointer;"><i class="fas fa-expand"></i></button></div>';
            }

            bubble.innerHTML = senderHeader
                + buildChatReplyRefHtml(m)
                + '<div style="color:' + (isCustomer ? '#ffffff !important' : 'var(--text-primary, #f0f0f0) !important') + ';">' + escapeHtml(m.Message) + '</div>'
                    + attachmentMarkup
                + '<div style="font-size:0.65rem; margin-top:4px; color:' + (isCustomer ? 'rgba(255,255,255,0.9) !important' : 'var(--text-muted, #a1a1aa) !important') + '; text-align:' + (isCustomer ? 'right' : 'left') + '; display:flex; align-items:center; justify-content:' + (isCustomer ? 'flex-end' : 'flex-start') + ';">'
                + '<span>' + (m.Created_At ? formatChatTime(m.Created_At) : 'Just now') + '</span>'
                + statusText
                + '</div>'
                + replyBtnHtml;
        }

        wrap.appendChild(bubble);
        return wrap;
    }

    function fetchChatPageMessages(orderId) {
        var url = 'chat_api.php?action=fetch&order_id=' + (orderId || '');
        if (lastMsgId > 0) url += '&after=' + encodeURIComponent(lastMsgId);
        fetch(url, { credentials: 'include' })
            .then(function(r) { return r.json(); })
            .then(function(data) {
                if (!data.success) return;
                var msgs = data.messages || [];

                if (msgs.length === 0) {
                    if (lastMsgId === 0) {
                        messagesEl.innerHTML = '<div style="text-align:center; padding:40px 20px; color:var(--text-secondary);"><i class="fas fa-comments" style="font-size:2rem; opacity:0.25; margin-bottom:10px; display:block; color:var(--text-muted);"></i><p style="margin:0; font-size:0.82rem; color:var(--text-secondary);">No messages yet. Send a message or select a question below.</p></div>';
                    }
                    return;
                }

                if (lastMsgId === 0) messagesEl.innerHTML = '';
                var existingBubbles = messagesEl.querySelectorAll('[data-msg-id]');
                var existingIds = {};
                existingBubbles.forEach(function(b) { existingIds[b.getAttribute('data-msg-id')] = true; });

                msgs.forEach(function(m) {
                    if (existingIds[m.Message_ID]) return;
                    var wrap = createMessageBubbleElement(m, chatInitialLoadDone);
                    messagesEl.appendChild(wrap);
                });

                // Update read status of existing customer bubbles
                msgs.forEach(function(m) {
                    if (m.Sender_Type !== 'CUSTOMER') return;
                    var wrap = messagesEl.querySelector('[data-msg-id="' + m.Message_ID + '"]');
                    if (!wrap) return;
                    var readEl = wrap.querySelector('[data-read-status]');
                    if (!readEl) return;
                    var nowRead = parseInt(m.Is_Read, 10) === 1;
                    if (nowRead && readEl.innerHTML.indexOf('fa-check-double') === -1) {
                        readEl.innerHTML = '<i class="fas fa-check-double"></i> Read';
                        readEl.style.cssText = 'margin-left:6px; color:#ffffff !important; font-weight:600;';
                    }
                });

                lastMsgId = Math.max(lastMsgId, parseInt(msgs[msgs.length - 1].Message_ID, 10) || 0);
                chatInitialLoadDone = true;
                messagesEl.scrollTop = messagesEl.scrollHeight;

                // Mark both CASHIER and SYSTEM messages as read immediately
                fetch('chat_api.php?action=mark_read', {
                    method: 'POST',
                    headers: {'Content-Type': 'application/x-www-form-urlencoded'},
                    body: 'action=mark_read&csrf_token=' + encodeURIComponent(window.STORE_CSRF_TOKEN || '') + '&sender_type=CASHIER',
                    credentials: 'include'
                });
                fetch('chat_api.php?action=mark_read', {
                    method: 'POST',
                    headers: {'Content-Type': 'application/x-www-form-urlencoded'},
                    body: 'action=mark_read&csrf_token=' + encodeURIComponent(window.STORE_CSRF_TOKEN || '') + '&sender_type=SYSTEM',
                    credentials: 'include'
                });
            })
            .catch(function(err) {
                console.error('Chat fetch error:', err);
            });
    }

    function syncReadStatus() {
        if (activeConv === null) return;
        fetch('chat_api.php?action=read_status&order_id=' + (activeConv || ''), { credentials: 'include' })
            .then(function(r) { return r.json(); })
            .then(function(data) {
                if (!data.success || !data.status) return;
                var statusMap = data.status;
                var keys = Object.keys(statusMap);
                for (var i = 0; i < keys.length; i++) {
                    var msgId = keys[i];
                    var isRead = statusMap[msgId] === 1;
                    if (!isRead) continue;
                    var wrap = messagesEl.querySelector('[data-msg-id="' + msgId + '"]');
                    if (!wrap) continue;
                    var readEl = wrap.querySelector('[data-read-status]');
                    if (!readEl) continue;
                    if (readEl.innerHTML.indexOf('fa-check-double') === -1) {
                        readEl.innerHTML = '<i class="fas fa-check-double"></i> Read';
                        readEl.style.cssText = 'margin-left:6px; color:#ffffff !important; font-weight:600;';
                    }
                }
            })
            .catch(function() {});
    }

    window.sendChatPageMessage = function(e) {
        if (e && e.preventDefault) e.preventDefault();
        var msg = chatInput.value.trim();
        var attachmentInput = document.getElementById('chatPageAttachment');
        var attachment = attachmentInput && attachmentInput.files ? attachmentInput.files[0] : null;
        if (!msg && !attachment) return false;

        if (activeConv === null) {
            activeConv = parseInt(document.getElementById('chatPageOrderId').value || '0', 10) || 0;
        }

        if (isInIframe && convListEl && messagesEl && convListEl.style.display !== 'none' && messagesEl.style.display !== 'flex') {
            convListEl.style.display = 'none';
            messagesEl.style.display = 'flex';
            messagesEl.innerHTML = '';
        }

        var sendBtn = document.getElementById('chatPageSendBtn');
        if (sendBtn) sendBtn.disabled = true;

        var formData = new FormData();
        formData.append('action', 'send');
        formData.append('message', msg);
        formData.append('order_id', document.getElementById('chatPageOrderId').value || '');
        formData.append('csrf_token', window.STORE_CSRF_TOKEN || '');
        if (chatReplyToId) formData.append('reply_to', chatReplyToId);
        if (attachment) formData.append('attachment', attachment);

        fetch('chat_api.php?action=send', {
            method: 'POST',
            body: formData,
            credentials: 'include'
        })
        .then(function(r) { return r.json(); })
        .then(function(data) {
            if (sendBtn) sendBtn.disabled = false;
            if (data.success) {
                chatInput.value = '';
                chatInput.style.height = 'auto';
                window.clearChatPageAttachment();
                cancelChatReply();
                clearChatTyping();
                fetchChatPageMessages(activeConv);
                if (!pollInterval) {
                    pollInterval = setInterval(function() {
                        if (activeConv !== null) fetchChatPageMessages(activeConv);
                    }, 1500);
                }
            } else {
                if (data.code === 'FILE_TOO_LARGE') {
                    window.showChatUploadValidation(data.error || 'This file is too large. Choose an image or video smaller than 35 MB.');
                } else {
                    alert(data.error || 'Failed to send message.');
                }
            }
        })
        .catch(function() { if (sendBtn) sendBtn.disabled = false; });

        return false;
    };

    window.handleChatPageKeydown = function(e) {
        if (e.key === 'Enter' && !e.shiftKey) {
            if (e && e.preventDefault) e.preventDefault();
            sendChatPageMessage(e);
            return false;
        }
    };

    window.autoResizeChatPageInput = function(el) {
        el.style.height = 'auto';
        el.style.height = Math.min(el.scrollHeight, 100) + 'px';
    };

    function formatChatTime(dateStr) {
        if (!dateStr) return '';
        var d = new Date(dateStr.replace(' ', 'T'));
        var now = new Date();
        var diffMs = now - d;
        var diffMin = Math.floor(diffMs / 60000);
        if (diffMin < 1) return 'Just now';
        if (diffMin < 60) return diffMin + 'm ago';
        var diffHr = Math.floor(diffMin / 60);
        if (diffHr < 24) return diffHr + 'h ago';
        return d.toLocaleDateString('en-US', { month: 'short', day: 'numeric' });
    }

    function escapeHtml(s) {
        var div = document.createElement('div');
        div.textContent = s || '';
        return div.innerHTML;
    }

    window.handleFaqClick = function(btn) {
        var question = btn.getAttribute('data-question');
        var answer = FAQ_DATA[question];
        if (!question || !answer) return;
        if (btn.dataset.sending === '1') return;

        btn.dataset.sending = '1';
        btn.disabled = true;
        btn.style.opacity = '0.5';

        // Show typing indicator
        showChatTypingIndicator();

        var orderId = document.getElementById('chatPageOrderId').value || '';

        fetch('chat_api.php?action=faq_send', {
            method: 'POST',
            headers: {'Content-Type': 'application/x-www-form-urlencoded'},
            body: 'message=' + encodeURIComponent(question)
                + '&answer=' + encodeURIComponent(answer)
                + '&order_id=' + orderId
                + '&csrf_token=' + encodeURIComponent(window.STORE_CSRF_TOKEN || ''),
            credentials: 'include'
        })
        .then(function(r) { return r.json(); })
        .then(function(data) {
            hideChatTypingIndicator();

            if (data.success) {
                fetchChatPageMessages(activeConv);
            }

            btn.dataset.sending = '0';
            btn.disabled = false;
            btn.style.opacity = '1';
        })
        .catch(function() {
            hideChatTypingIndicator();
            btn.dataset.sending = '0';
            btn.disabled = false;
            btn.style.opacity = '1';
        });
    };

    window.pollChatNow = function() {
        if (activeConv !== null) {
            fetchChatPageMessages(activeConv);
            syncReadStatus();
            checkCashierTyping();
        }
    };

    populateFaq();

    var initialOrderId = parseInt(new URLSearchParams(window.location.search).get('order_id') || '0', 10) || 0;
    openChatPageConversation(initialOrderId);
})();
</script>

<?php if ($in_iframe): ?>
<script>
if (window.parent && window.parent !== window) {
    window.parent.postMessage({ type: 'chat-loaded' }, '*');
}
</script>
</body></html>
<?php else: ?>
<?php require_once __DIR__ . '/includes/footer.php'; ?>
<?php endif; ?>
