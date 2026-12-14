<?php
require_once __DIR__ . '/config.php';

if (!store_is_logged_in()) {
    header('Location: login.php?return_to=cart.php');
    exit;
}
store_no_cache_headers();

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || empty($_POST['payment_method'])) {
    $_SESSION['store_msg'] = 'Please select a valid payment method.';
    header('Location: checkout.php' . (!empty($_REQUEST['buy_now']) ? '?buy_now=1' : ''));
    exit;
}

$isBuyNow = !empty($_REQUEST['buy_now']) && !empty($_SESSION['buy_now']) && is_array($_SESSION['buy_now']);

$selectedAddressId = (int) ($_POST['selected_address_id'] ?? 0);

// Validate using the new customer_addresses table
if ($selectedAddressId > 0) {
    $addrStmt = $conn->prepare("SELECT * FROM customer_addresses WHERE Address_ID = ? AND Customer_ID = ? LIMIT 1");
    $addrStmt->execute([$selectedAddressId, $_SESSION['customer_id']]);
    $selectedAddress = $addrStmt->fetch(PDO::FETCH_ASSOC);
} else {
    // Fall back to default address
    $addrStmt = $conn->prepare("SELECT * FROM customer_addresses WHERE Customer_ID = ? AND Is_Default = 1 LIMIT 1");
    $addrStmt->execute([$_SESSION['customer_id']]);
    $selectedAddress = $addrStmt->fetch(PDO::FETCH_ASSOC);
    if (!$selectedAddress) {
        // Any address will do
        $addrStmt = $conn->prepare("SELECT * FROM customer_addresses WHERE Customer_ID = ? ORDER BY Is_Default DESC LIMIT 1");
        $addrStmt->execute([$_SESSION['customer_id']]);
        $selectedAddress = $addrStmt->fetch(PDO::FETCH_ASSOC);
    }
}

if (!$selectedAddress) {
    $_SESSION['store_msg'] = 'Delivery address is required. Please add an address before proceeding.';
    header('Location: checkout.php' . ($isBuyNow ? '?buy_now=1' : ''));
    exit;
}

$payment_method = $_POST['payment_method'];
$selected_indices = $_POST['selected_items'] ?? [];

// Fetch payment and QR details from database settings
$storeSettings = [];
try {
    $sStmt = $conn->query("SELECT * FROM settings WHERE id = 1 LIMIT 1");
    $storeSettings = $sStmt ? $sStmt->fetch(PDO::FETCH_ASSOC) : [];
} catch (Throwable $e) {
}

$is_gcash = (strcasecmp($payment_method, 'GCash') === 0);
$is_maya = (strcasecmp($payment_method, 'PayMaya') === 0 || strcasecmp($payment_method, 'Maya') === 0);

if ($is_gcash) {
    $payment_name = !empty($storeSettings['gcash_account_name'])
        ? $storeSettings['gcash_account_name']
        : (!empty($storeSettings['payment_account_name']) ? $storeSettings['payment_account_name'] : "Kicks on the South Official");
    $payment_number = !empty($storeSettings['gcash_account_number'])
        ? $storeSettings['gcash_account_number']
        : (!empty($storeSettings['payment_account_number']) ? $storeSettings['payment_account_number'] : (!empty($storeSettings['store_contact']) ? $storeSettings['store_contact'] : "0917 123 4567"));
} elseif ($is_maya) {
    $payment_name = !empty($storeSettings['maya_account_name'])
        ? $storeSettings['maya_account_name']
        : (!empty($storeSettings['payment_account_name']) ? $storeSettings['payment_account_name'] : "Kicks on the South Official");
    $payment_number = !empty($storeSettings['maya_account_number'])
        ? $storeSettings['maya_account_number']
        : (!empty($storeSettings['payment_account_number']) ? $storeSettings['payment_account_number'] : (!empty($storeSettings['store_contact']) ? $storeSettings['store_contact'] : "0917 123 4567"));
} else {
    $payment_name = !empty($storeSettings['payment_account_name']) ? $storeSettings['payment_account_name'] : "Kicks on the South Official";
    $payment_number = !empty($storeSettings['payment_account_number']) ? $storeSettings['payment_account_number'] : (!empty($storeSettings['store_contact']) ? $storeSettings['store_contact'] : "0917 123 4567");
}

// Determine which QR code to show based on payment method and uploaded photos
$qr_src = null;
$qr_full_url = null;
$is_custom_qr = false;

$targetQrRel = null;
if ($is_gcash && !empty($storeSettings['gcash_qr_image'])) {
    $targetQrRel = $storeSettings['gcash_qr_image'];
} elseif ($is_maya && !empty($storeSettings['maya_qr_image'])) {
    $targetQrRel = $storeSettings['maya_qr_image'];
} elseif (!empty($storeSettings['payment_qr_image'])) {
    $targetQrRel = $storeSettings['payment_qr_image'];
}

if ($targetQrRel) {
    $cleanRel = ltrim($targetQrRel, '/');
    $diskPath = __DIR__ . '/../' . $cleanRel;
    if (file_exists($diskPath)) {
        // Embed directly from server disk as Base64 Data URI so subdomains (like shop.kicksonthesouth.store) display it without 404
        $mime = 'image/png';
        if (function_exists('mime_content_type')) {
            $detected = @mime_content_type($diskPath);
            if ($detected) {
                $mime = $detected;
            }
        }
        $fileBytes = @file_get_contents($diskPath);
        if ($fileBytes !== false) {
            $qr_src = 'data:' . $mime . ';base64,' . base64_encode($fileBytes);
            $is_custom_qr = true;
        }

        // Build absolute public URL for "Tap to view full size"
        $host = $_SERVER['HTTP_HOST'] ?? '';
        $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https://' : 'http://';
        if (stripos($host, 'shop.') === 0) {
            $mainHost = substr($host, 5);
            $qr_full_url = $scheme . $mainHost . '/' . $cleanRel;
        } else {
            $qr_full_url = getPublicFileUrl($cleanRel, $_SERVER['SCRIPT_NAME'] ?? '/');
        }
    }
}

// No auto-generation: QR code must be uploaded by the Admin in Settings

require_once __DIR__ . '/includes/header.php';
?>

<div class="store-content">
    <style>
        .pay-container {
            max-width: 1100px;
            margin: 0 auto;
            padding-top: 20px;
        }

        .pay-card {
            background: transparent;
            border: 1px solid var(--border-color);
            border-radius: 0;
            padding: 24px;
            margin-bottom: 30px;
            border: 1px solid #4D4D4F;
            display: grid !important;
            grid-template-columns: 1fr 1fr !important;
            gap: 30px;
            box-sizing: border-box;
        }

        .pay-title {
            width: 100%;
            font-size: 1.1rem;
            font-weight: 800;
            text-transform: uppercase;
            letter-spacing: 0.1em;
            color: var(--text-secondary);
            margin-bottom: 16px;
            border-bottom: 1px solid var(--border-color);
            padding-bottom: 10px;
            display: flex;
            align-items: center;
        }

        .pay-subtitle {
            font-size: 0.80rem;
            color: var(--text-secondary);
            margin-bottom: 30px;
            line-height: 1.6;
        }

        .qr-box {
            background: #fff;
            padding: 10px;
            border-radius: var(--radius-md);
            display: flex;
            align-items: center;
            justify-content: center;
            width: 100%;
            max-width: 220px;
            min-height: 180px;
            margin: 0 auto 12px;
            border: 3px solid var(--border-color);
            box-sizing: border-box;
            box-shadow: 0 4px 15px rgba(0, 0, 0, 0.25);
            overflow: hidden;
        }

        .qr-box:hover {
            border-color: var(--accent-primary);
            transform: scale(1.02);
            transition: all 0.2s ease;
        }

        .qr-box img {
            display: block;
            max-width: 100%;
            max-height: 240px;
            height: auto;
            object-fit: contain;
        }

        .qr-modal-close-btn:hover {
            background: #c0392b !important;
            transform: scale(1.15);
        }

        .acct-details {
            background: rgba(255, 255, 255, 0.03);
            border-radius: var(--radius-sm);
            border: 1px solid var(--border-light);
            padding: 12px 14px;
            text-align: left;
            margin-top: 20px;
            margin-bottom: 20px;
            transform: translateY(15px);
        }

        .acct-row {
            display: flex;
            justify-content: space-between;
            padding: 7px 0;
            border-bottom: 1px dashed var(--border-color);
        }

        .acct-row:last-child {
            border-bottom: none;
        }

        .acct-label {
            color: var(--text-muted);
            font-size: 0.95rem;
            font-weight: 600;
        }

        .acct-val {
            color: var(--text-primary);
            font-size: 0.8rem;
            font-weight: 800;
        }

        .upload-zone {
            width: 60%;
            margin: 0 auto;
            box-sizing: border-box;
            border: 2px dashed var(--border-color);
            border-radius: var(--radius-md);
            padding: 25px 15px;
            background: rgba(255, 255, 255, 0.02);
            transition: all 0.2s ease;
            position: relative;
            overflow: hidden;
        }

        .upload-zone:hover {
            border-color: var(--accent-primary);
            background: rgba(176, 0, 32, 0.05);
        }

        #previewImg {
            position: absolute;
            top: 0;
            left: 0;
            width: 100%;
            height: 100%;
            object-fit: cover;
            z-index: 1;
            display: none;
            opacity: 0.6;
        }

        .upload-zone-content {
            position: relative;
            z-index: 2;
            pointer-events: none;
            text-align: center;
            width: 100%;
        }

        .file-input {
            position: absolute;
            top: 0;
            left: 0;
            width: 100%;
            height: 100%;
            opacity: 0;
            cursor: pointer;
            z-index: 3;
        }

        .btn-submit-pay {
            display: block;
            width: 50%;
            margin: 30px auto 0;
            border-radius: 20px;
            box-sizing: border-box;
            padding: 12px 16px;
            font-size: 0.85rem;
            font-weight: 700;
            text-transform: uppercase;
            justify-content: center;
        }

        .payment-info {
            grid-column: 1;
            width: 100%;
        }

        .proof-payment {
            grid-column: 2;
            border-radius: var(--radius-md);
            width: 100%;
            background: #0C090A;
            padding: 24px 20px;
            border: 1px solid #4D4D4F;
        }

        .payment-title-row {
            width: 100%;
            display: flex;
            align-items: center;
            justify-content: space-between;
            border-bottom: 1px solid var(--border-color);
            padding-bottom: 10px;
            margin-bottom: 16px;
        }

        .payment-title-row .pay-title {
            margin: 0;
            border: none;
            padding: 0;
        }

        .payment-method-logo {
            display: flex;
            align-items: center;
            justify-content: center;
        }

        .payment-method-logo img {
            display: block;
            max-height: 80px;
            max-width: 120px;
            object-fit: contain;
        }

        @media (max-width: 1024px) {
            .pay-card {
                grid-template-columns: 1fr !important;
                gap: 20px !important;
                padding: 16px !important;
            }

            .payment-info,
            .proof-payment {
                grid-column: 1 !important;
                width: 100% !important;
            }

            .upload-zone {
                width: 100% !important;
            }

            .btn-submit-pay {
                width: 100% !important;
                margin-top: 20px !important;
            }

            .acct-details {
                transform: none !important;
                margin-top: 14px !important;
                margin-bottom: 14px !important;
            }
        }

        @media (max-width: 480px) {
            .pay-container {
                padding-top: 10px;
            }

            .pay-title {
                font-size: 0.95rem;
            }

            .acct-label {
                font-size: 0.85rem;
            }

            .acct-val {
                font-size: 0.75rem;
            }
        }
    </style>

    <div class="pay-container fade-in">

        <div class="pay-card">

            <div class="payment-info">

                <div class="payment-title-row">

                    <h2 class="pay-title">Complete your Payment</h2>

                    <div class="payment-method-logo">
                        <?php if ($payment_method === 'GCash'): ?>
                            <img src="https://upload.wikimedia.org/wikipedia/commons/5/52/GCash_logo.svg" alt="GCash">
                        <?php else: ?>
                            <img src="https://upload.wikimedia.org/wikipedia/commons/9/9a/PayMaya_Logo.png" alt="PayMaya">
                        <?php endif; ?>
                    </div>

                </div>


                <p class="pay-subtitle">
                    <?php if (!empty($qr_src)): ?>
                        Scan the exact QR code below using your
                        <strong><?= htmlspecialchars($payment_method) ?></strong>
                        app, or manually transfer funds to the account detailed below.
                    <?php else: ?>
                        Please transfer your payment directly to the
                        <strong><?= htmlspecialchars($payment_method) ?></strong>
                        account detailed below.
                    <?php endif; ?>
                </p>

                <?php if (!empty($qr_src)): ?>
                    <div class="qr-box" onclick="openQrModal()" style="cursor:pointer;" title="Click to view full size">
                        <img src="<?= htmlspecialchars($qr_src) ?>" alt="<?= htmlspecialchars($payment_method) ?> QR Code">
                    </div>
                    <div style="text-align:center; margin-top:-4px; margin-bottom:14px;">
                        <button type="button" onclick="openQrModal()"
                            style="background:none; border:none; cursor:pointer; font-size:0.75rem; color:var(--accent-primary); text-decoration:none; display:inline-flex; align-items:center; gap:5px; font-weight:600; padding:4px 8px;">
                            <i class="fas fa-expand-arrows-alt"></i> Tap to view full size
                        </button>
                    </div>
                <?php else: ?>
                    <div class="qr-box"
                        style="display:flex; flex-direction:column; align-items:center; justify-content:center; padding:24px 16px; text-align:center; background:rgba(255,255,255,0.03); border:1px dashed var(--border-color); color:var(--text-secondary);">
                        <i class="fas fa-qrcode" style="font-size:2.8rem; color:var(--text-muted); margin-bottom:10px;"></i>
                        <span style="font-size:0.85rem; font-weight:700; color:var(--text-primary); margin-bottom:4px;">No
                            QR Code Uploaded</span>
                        <span style="font-size:0.72rem; color:var(--text-muted); line-height:1.4;">The admin hasn't uploaded
                            a QR code for <?= htmlspecialchars($payment_method) ?> yet. Please use the mobile number
                            below.</span>
                    </div>
                <?php endif; ?>

                <div class="acct-details">

                    <div class="acct-row">
                        <span class="acct-label">Payment Method</span>
                        <span class="acct-val" style="color:var(--accent-primary);">
                            <?= htmlspecialchars($payment_method) ?>
                        </span>
                    </div>

                    <div class="acct-row">
                        <span class="acct-label">Account Name</span>
                        <span class="acct-val">
                            <?= htmlspecialchars($payment_name) ?>
                        </span>
                    </div>

                    <div class="acct-row">
                        <span class="acct-label">Mobile Number</span>
                        <span class="acct-val">
                            <?= htmlspecialchars($payment_number) ?>
                        </span>
                    </div>

                </div>

            </div>


            <div class="proof-payment">


                <h3 class="pay-title">Proof of Payment</h3>

                <p style="font-size:0.80rem; color:var(--text-secondary); margin-bottom:24px;">
                    Please complete your payment first. After paying, take a screenshot
                    of your payment confirmation and upload it below to verify your order.
                </p>


                <form action="process_payment.php" method="POST" enctype="multipart/form-data">

                    <?php $_SESSION['pay_nonce'] = $_SESSION['pay_nonce'] ?? bin2hex(random_bytes(16)); ?>
                    <?php echo store_csrf_field(); ?>
                    <input type="hidden" name="pay_nonce"
                        value="<?= htmlspecialchars($_SESSION['pay_nonce'] ?? '', ENT_QUOTES, 'UTF-8') ?>">

                    <input type="hidden" name="payment_method" value="<?= htmlspecialchars($payment_method) ?>">

                    <input type="hidden" name="selected_address_id"
                        value="<?= (int) ($selectedAddressId ?: ($selectedAddress['Address_ID'] ?? 0)) ?>">

                    <input type="hidden" name="redeem_points" value="<?= (int) ($_POST['redeem_points'] ?? 0) ?>">

                    <input type="hidden" name="confirm_no_promo"
                        value="<?= htmlspecialchars($_POST['confirm_no_promo'] ?? '0') ?>">

                    <?php if (!empty($isBuyNow)): ?>
                        <input type="hidden" name="buy_now" value="1">
                    <?php else: ?>
                    <?php foreach ($selected_indices as $idx): ?>
                        <input type="hidden" name="selected_items[]" value="<?= htmlspecialchars($idx) ?>">
                    <?php endforeach; ?>
                    <?php endif; ?>

                    <div class="upload-zone" id="uploadZone">

                        <input type="file" name="proof_of_payment" class="file-input" id="proofInput"
                            accept="image/jpeg, image/png, image/jpg" required>

                        <img id="previewImg" src="" alt="Preview">

                        <div class="upload-zone-content">

                            <i class="fas fa-cloud-upload-alt"
                                style="font-size:3rem; color:var(--text-muted); margin-bottom:16px; display:block;"
                                id="uploadIcon"></i>

                            <span style="font-size:1.1rem; font-weight:700; color:var(--text-primary); display:block;"
                                id="uploadText">
                                Click or Drag Image Here
                            </span>

                            <span
                                style="font-size:0.85rem; color:var(--text-secondary); margin-top:8px; display:block;">
                                Accepts JPG, JPEG, PNG
                            </span>

                        </div>

                    </div>

                    <!-- Shipping Fee Notice -->
                    <div style="width: 90%; margin:50px auto 18px; background:rgba(245,158,11,0.08); border:1px solid rgba(245,158,11,0.35);
    border-radius:var(--radius-sm); padding:10px 12px; text-align:left; display:flex;
    align-items:flex-start; gap:9px;">

                        <i class="fas fa-truck"
                            style="color:#f59e0b; font-size:0.9rem; margin-top:2px; flex-shrink:0;"></i>

                        <div>
                            <div style="font-weight:800; color:#f59e0b; font-size:0.68rem; margin-bottom:3px;">
                                Shipping Fee Notice
                            </div>

                            <div style="font-size:0.72rem; color:var(--text-secondary); line-height:1.4;">
                                Shipping fee is <strong style="color:var(--text-primary);">Cash on Delivery
                                    (COD)</strong> and
                                depends on your location.
                                You will be <strong style="color:var(--text-primary);">notified of the exact shipping
                                    fee
                                    amount</strong> once your order is marked <em>Out for Delivery</em>.
                            </div>
                        </div>
                    </div>

                    <button type="submit" class="btn btn-submit-pay" id="btnSubmitProof" disabled
                        style="opacity:0.4; cursor:not-allowed;">
                        Confirm & Secure Order
                    </button>

                </form>

            </div>

        </div>

    </div>

    <script>
        document.addEventListener('DOMContentLoaded', () => {
            const proofInput = document.getElementById('proofInput');
            const previewImg = document.getElementById('previewImg');
            const btnSubmit = document.getElementById('btnSubmitProof');
            const uploadText = document.getElementById('uploadText');
            const uploadIcon = document.getElementById('uploadIcon');
            const form = btnSubmit.closest('form');
            const originalLabel = btnSubmit.textContent.trim();
            const MAX_BYTES = 5 * 1024 * 1024; // 5 MB
            const ALLOWED_EXT = ['jpg', 'jpeg', 'png'];

            // The file that will actually be sent (may be a compressed version
            // of what the user originally selected).
            let currentProofFile = null;
            let selectionSeq = 0; // guards against a stale async pick overwriting a newer one

            function getExt(name) {
                const dot = (name || '').lastIndexOf('.');
                return dot === -1 ? '' : name.slice(dot + 1).toLowerCase();
            }

            function resetUploadUI() {
                currentProofFile = null;
                previewImg.src = '';
                previewImg.style.display = 'none';
                uploadIcon.className = 'fas fa-cloud-upload-alt';
                uploadIcon.style.color = '';
                uploadIcon.style.textShadow = '';
                uploadText.innerText = 'Click or Drag Image Here';
                uploadText.style.textShadow = '';
                disableButton();
            }

            function enableButton() {
                btnSubmit.disabled = false;
                btnSubmit.style.opacity = '1';
                btnSubmit.style.cursor = 'pointer';
            }

            function disableButton() {
                btnSubmit.disabled = true;
                btnSubmit.style.opacity = '0.4';
                btnSubmit.style.cursor = 'not-allowed';
            }

            function lockButtonForSubmit() {
                btnSubmit.disabled = true;
                btnSubmit.style.opacity = '0.6';
                btnSubmit.style.cursor = 'not-allowed';
                btnSubmit.innerHTML = 'Processing... <i class="fas fa-spinner fa-spin"></i>';
            }

            function restoreButton() {
                btnSubmit.innerHTML = originalLabel;
                if (currentProofFile) {
                    enableButton();
                } else {
                    disableButton();
                }
            }

            // Byte-signature sniffing: authoritative on the client because it reads
            // the actual file bytes, never the client-declared MIME type or name.
            function sniffImageType(file) {
                return new Promise((resolve) => {
                    const reader = new FileReader();
                    reader.onload = () => {
                        const b = new Uint8Array(reader.result);
                        // JPEG magic: FF D8 FF; PNG magic: 89 50 4E 47 0D 0A 1A 0A
                        if (b.length >= 3 && b[0] === 0xFF && b[1] === 0xD8 && b[2] === 0xFF) {
                            resolve('jpeg');
                        } else if (b.length >= 8 && b[0] === 0x89 && b[1] === 0x50 && b[2] === 0x4E &&
                                   b[3] === 0x47 && b[4] === 0x0D && b[5] === 0x0A && b[6] === 0x1A && b[7] === 0x0A) {
                            resolve('png');
                        } else {
                            resolve(null);
                        }
                    };
                    reader.onerror = () => resolve(null);
                    reader.readAsArrayBuffer(file.slice(0, 8));
                });
            }

            // Compress/resize a JPEG/PNG so a file bigger than 5 MB is brought back
            // under the limit before sending. Keeps the image large enough that
            // reference numbers, dates, and names stay readable.
            function compressToLimit(file, detected, targetBytes) {
                return new Promise((resolve) => {
                    const jpegQuality = [0.9, 0.8, 0.7, 0.6]; // JPEG quality ladder
                    const url = URL.createObjectURL(file);
                    const img = new Image();
                    img.onload = () => {
                        URL.revokeObjectURL(url);
                        try {
                            let maxDim = 2000;   // never downscale below 1200px (readability floor)
                            let qIdx = 0;
                            const encode = () => {
                                const scale = Math.min(1, maxDim / Math.max(img.naturalWidth || 1, img.naturalHeight || 1));
                                const w = Math.max(1, Math.round((img.naturalWidth || 1) * scale));
                                const h = Math.max(1, Math.round((img.naturalHeight || 1) * scale));
                                const canvas = document.createElement('canvas');
                                canvas.width = w;
                                canvas.height = h;
                                canvas.getContext('2d').drawImage(img, 0, 0, w, h);
                                const finish = (blob) => {
                                    if (blob && blob.size <= targetBytes) {
                                        resolve(blob);
                                    } else if (detected === 'png') {
                                        if (maxDim > 1200) { maxDim -= 200; encode(); } else { resolve(null); }
                                    } else if (qIdx < jpegQuality.length - 1) {
                                        qIdx++;
                                        encode();
                                    } else if (maxDim > 1200) {
                                        maxDim -= 300;
                                        qIdx = 0;
                                        encode();
                                    } else {
                                        resolve(null);
                                    }
                                };
                                if (detected === 'png') {
                                    canvas.toBlob(finish, 'image/png');
                                } else {
                                    canvas.toBlob(finish, 'image/jpeg', jpegQuality[qIdx]);
                                }
                            };
                            encode();
                        } catch (err) {
                            resolve(null);
                        }
                    };
                    img.onerror = () => { URL.revokeObjectURL(url); resolve(null); };
                    img.src = url;
                });
            }

            // Swap the input's file with the compressed blob so the native form
            // POST still works exactly as before. Falls back to rejecting when the
            // browser cannot replace the file (old Safari/Edge).
            function replaceInputWithBlob(input, blob, name) {
                if (window.DataTransfer && DataTransfer.prototype.items) {
                    const dt = new DataTransfer();
                    dt.items.add(new File([blob], name, { type: blob.type }));
                    input.files = dt.files;
                    return true;
                }
                return false;
            }

            proofInput.addEventListener('change', async function (e) {
                const seq = ++selectionSeq;
                const file = this.files && this.files[0];
                if (!file) {
                    resetUploadUI();
                    return;
                }

                // 1) Client-side validation: only JPEG/JPG/PNG are accepted.
                //    Real check is byte-signature based; extension is a sanity hint.
                const ext = getExt(file.name);
                const detected = await sniffImageType(file);
                if ((detected !== 'jpeg' && detected !== 'png') || !ALLOWED_EXT.includes(ext)) {
                    alert('Invalid file type. Please upload a JPEG, JPG, or PNG image.');
                    this.value = '';
                    resetUploadUI();
                    return;
                }
                if (seq !== selectionSeq) return; // a newer file was picked meanwhile

                // 2) Size: anything above 5 MB is compressed back under the limit.
                //    If it still cannot fit, block submission entirely.
                let finalFile = file;
                if (file.size > MAX_BYTES) {
                    const compressed = await compressToLimit(file, detected, MAX_BYTES);
                    if (seq !== selectionSeq) return;
                    if (!compressed) {
                        alert('File is too large. Please upload an image that is 5 MB or smaller.');
                        this.value = '';
                        resetUploadUI();
                        return;
                    }
                    if (!replaceInputWithBlob(this, compressed, 'proof_of_payment.' + (detected === 'png' ? 'png' : 'jpg'))) {
                        alert('File is too large. Please upload an image that is 5 MB or smaller.');
                        this.value = '';
                        resetUploadUI();
                        return;
                    }
                    finalFile = compressed;
                }

                currentProofFile = finalFile;

                const reader = new FileReader();
                reader.onload = function (ev) {
                    previewImg.src = ev.target.result;
                    previewImg.style.display = 'block';

                    uploadIcon.className = 'fas fa-check-circle';
                    uploadIcon.style.color = '#10B981';
                    uploadIcon.style.textShadow = '0 0 10px rgba(0,0,0,0.8)';
                    uploadText.innerText = 'Image Uploaded Ready';
                    uploadText.style.textShadow = '0 0 5px rgba(0,0,0,0.8)';

                    enableButton();
                };
                reader.readAsDataURL(finalFile);
            });

            // Lock the button on the very first click so rapid spam-clicks can
            // never fire more than one request. The server-side CSRF + one-time
            // nonce protection remains the authoritative guard.
            form.addEventListener('submit', function (ev) {
                if (this.dataset.submitting === '1') {
                    ev.preventDefault(); // already processing; drop extra attempts
                    return;
                }

                const file = proofInput.files && proofInput.files[0];
                if (!file || !currentProofFile) {
                    ev.preventDefault();
                    alert('Please select your proof of payment before confirming your order.');
                    enableButton();
                    return;
                }
                if (currentProofFile.size > MAX_BYTES) {
                    ev.preventDefault();
                    alert('File is too large. Please upload an image that is 5 MB or smaller.');
                    enableButton();
                    return;
                }

                this.dataset.submitting = '1';
                lockButtonForSubmit();

                // Safety net: if the request never completes (network failure/hang),
                // restore the button so the user can retry. On a real submission the
                // page navigates away, so this timer never fires.
                setTimeout(() => {
                    if (this.dataset.submitting === '1') {
                        this.dataset.submitting = '0';
                        restoreButton();
                    }
                }, 15000);

                // Native submission proceeds unchanged.
            });
        });

        function openQrModal() {
            const modal = document.getElementById('qrModal');
            if (modal) {
                modal.style.display = 'flex';
                document.body.style.overflow = 'hidden';
            }
        }

        function closeQrModal() {
            const modal = document.getElementById('qrModal');
            if (modal) {
                modal.style.display = 'none';
                document.body.style.overflow = '';
            }
        }

        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape') {
                closeQrModal();
            }
        });
    </script>

    <?php if (!empty($qr_src)): ?>
        <!-- Responsive Full-Size QR Lightbox Modal -->
        <div id="qrModal" class="qr-modal-overlay" onclick="if(event.target === this) closeQrModal();">
            <div class="qr-modal-card">
                <!-- Red X at the top right of the picture card -->
                <button type="button" onclick="closeQrModal()" class="qr-modal-close-btn"
                    title="Close and return to payment">
                    <i class="fas fa-times"></i>
                </button>
                <img src="<?= htmlspecialchars($qr_src) ?>" alt="<?= htmlspecialchars($payment_method) ?> QR Code"
                    class="qr-modal-img">
                <div
                    style="font-size:0.75rem; color:#555; margin-top:8px; font-weight:700; display:flex; align-items:center; justify-content:center; gap:6px;">
                    <i class="fas fa-qrcode" style="color:var(--accent-primary);"></i> Scan with
                    <?= htmlspecialchars($payment_method) ?> app
                </div>
            </div>
        </div>

        <style>
            .qr-modal-overlay {
                position: fixed !important;
                top: 0 !important;
                left: 0 !important;
                width: 100vw !important;
                height: 100vh !important;
                z-index: 99999999 !important;
                background: rgba(0, 0, 0, 0.88) !important;
                backdrop-filter: blur(8px);
                -webkit-backdrop-filter: blur(8px);
                display: none;
                align-items: center;
                justify-content: center;
                padding: 16px;
                box-sizing: border-box;
            }

            .qr-modal-card {
                position: relative;
                background: #ffffff;
                border-radius: 14px;
                padding: 12px 12px 14px;
                width: 90%;
                max-width: 320px;
                box-shadow: 0 20px 50px rgba(0, 0, 0, 0.9);
                text-align: center;
                box-sizing: border-box;
                animation: qrModalPop 0.22s cubic-bezier(0.34, 1.56, 0.64, 1);
            }

            @keyframes qrModalPop {
                from {
                    opacity: 0;
                    transform: scale(0.85);
                }

                to {
                    opacity: 1;
                    transform: scale(1);
                }
            }

            .qr-modal-img {
                width: 100%;
                max-height: 65vh;
                height: auto;
                object-fit: contain;
                display: block;
                border-radius: 8px;
                margin: 0 auto;
            }

            .qr-modal-close-btn {
                position: absolute;
                top: -14px;
                right: -14px;
                width: 36px;
                height: 36px;
                border-radius: 50%;
                background: #e74c3c;
                color: #ffffff;
                border: 2px solid #ffffff;
                font-size: 1.05rem;
                display: flex;
                align-items: center;
                justify-content: center;
                cursor: pointer;
                box-shadow: 0 4px 14px rgba(0, 0, 0, 0.6);
                z-index: 10000;
                transition: transform 0.15s ease, background-color 0.15s ease;
            }

            .qr-modal-close-btn:hover {
                background: #c0392b !important;
                transform: scale(1.15);
            }

            /* Mobile adjustments */
            @media (max-width: 480px) {
                .qr-modal-card {
                    max-width: 280px;
                    padding: 10px 10px 12px;
                }

                .qr-modal-img {
                    max-height: 58vh;
                }

                .qr-modal-close-btn {
                    top: -12px;
                    right: -12px;
                    width: 32px;
                    height: 32px;
                    font-size: 0.95rem;
                }
            }
        </style>
    <?php endif; ?>

    <?php require_once __DIR__ . '/includes/footer.php'; ?>