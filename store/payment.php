<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/header.php';

if (!store_is_logged_in()) {
    header('Location: login.php?return_to=cart.php');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || empty($_POST['payment_method'])) {
    $_SESSION['store_msg'] = 'Please select a valid payment method.';
    header('Location: checkout.php');
    exit;
}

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
    header('Location: checkout.php');
    exit;
}

$payment_method = $_POST['payment_method'];
$selected_indices = $_POST['selected_items'] ?? [];

// Hardcoded logic per spec
$payment_name = "Kicks on the South Official";
$payment_number = "0917 123 4567";
$qr_src = "https://chart.googleapis.com/chart?chs=300x300&cht=qr&chl=" . urlencode($payment_number) . "&choe=UTF-8";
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
    padding: 8px;
    border-radius: var(--radius-md);
    display: block;
    width: 160px;
    margin: 0 auto 18px;
    border: 4px solid var(--border-color);
    box-sizing: content-box;
}

  .qr-box img {
    display: block;
    width: 160px;
    height: 160px;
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
            width:50%; 
            margin: 30px auto 0;
            border-radius:20px; 
            box-sizing:border-box; 
            padding:12px 16px; 
            font-size:0.85rem; 
            font-weight:700; 
            text-transform:uppercase; 
            justify-content:center;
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
    </style>

   <div class="pay-container fade-in">

    <div class="pay-card">

        <div class="payment-info">

           <div class="payment-title-row">

    <h2 class="pay-title">Complete your Payment</h2>

    <div class="payment-method-logo">
        <?php if ($payment_method === 'GCash'): ?>
            <img src="https://upload.wikimedia.org/wikipedia/commons/5/52/GCash_logo.svg"
                alt="GCash">
        <?php else: ?>
            <img src="https://upload.wikimedia.org/wikipedia/commons/9/9a/PayMaya_Logo.png"
                alt="PayMaya">
        <?php endif; ?>
    </div>

</div>


            <p class="pay-subtitle">
                Scan the exact QR code below using your
                <strong><?= htmlspecialchars($payment_method) ?></strong>
                app, or manually transfer funds to the account detailed below.
            </p>

            <div class="qr-box">
                <img src="<?= $qr_src ?>" alt="QR Code">
            </div>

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

                <input type="hidden"
                    name="payment_method"
                    value="<?= htmlspecialchars($payment_method) ?>">

                <input type="hidden"
                    name="selected_address_id"
                    value="<?= (int) ($selectedAddressId ?: ($selectedAddress['Address_ID'] ?? 0)) ?>">

                <input type="hidden"
                    name="redeem_points"
                    value="<?= (int) ($_POST['redeem_points'] ?? 0) ?>">

                <?php foreach ($selected_indices as $idx): ?>
                    <input type="hidden"
                        name="selected_items[]"
                        value="<?= htmlspecialchars($idx) ?>">
                <?php endforeach; ?>

                <div class="upload-zone" id="uploadZone">

                    <input type="file"
                        name="proof_of_payment"
                        class="file-input"
                        id="proofInput"
                        accept="image/jpeg, image/png, image/jpg"
                        required>

                    <img id="previewImg" src="" alt="Preview">

                    <div class="upload-zone-content">

                        <i class="fas fa-cloud-upload-alt"
                            style="font-size:3rem; color:var(--text-muted); margin-bottom:16px; display:block;"
                            id="uploadIcon"></i>

                        <span
                            style="font-size:1.1rem; font-weight:700; color:var(--text-primary); display:block;"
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
            <div
    style="width: 90%; margin:50px auto 18px; background:rgba(245,158,11,0.08); border:1px solid rgba(245,158,11,0.35);
    border-radius:var(--radius-sm); padding:10px 12px; text-align:left; display:flex;
    align-items:flex-start; gap:9px;">

    <i class="fas fa-truck"
        style="color:#f59e0b; font-size:0.9rem; margin-top:2px; flex-shrink:0;"></i>

    <div>
        <div style="font-weight:800; color:#f59e0b; font-size:0.68rem; margin-bottom:3px;">
            Shipping Fee Notice
        </div>

        <div style="font-size:0.72rem; color:var(--text-secondary); line-height:1.4;">
            Shipping fee is <strong style="color:var(--text-primary);">Cash on Delivery (COD)</strong> and
            depends on your location.
            You will be <strong style="color:var(--text-primary);">notified of the exact shipping fee
            amount</strong> once your order is marked <em>Out for Delivery</em>. 
        </div>
    </div>
</div>

                <button type="submit"
                    class="btn btn-submit-pay"
                    id="btnSubmitProof"
                    disabled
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

        proofInput.addEventListener('change', function (e) {
            if (this.files && this.files[0]) {
                const file = this.files[0];

                if (!file.type.match('image.*')) {
                    alert('Please upload a valid image file (JPG, PNG).');
                    this.value = '';
                    btnSubmit.disabled = true;
                    btnSubmit.style.opacity = '0.4';
                    btnSubmit.style.cursor = 'not-allowed';
                    return;
                }

                const reader = new FileReader();
                reader.onload = function (e) {
                    previewImg.src = e.target.result;
                    previewImg.style.display = 'block';

                    uploadIcon.className = 'fas fa-check-circle';
                    uploadIcon.style.color = '#10B981';
                    uploadIcon.style.textShadow = '0 0 10px rgba(0,0,0,0.8)';
                    uploadText.innerText = 'Image Uploaded Ready';
                    uploadText.style.textShadow = '0 0 5px rgba(0,0,0,0.8)';

                    btnSubmit.disabled = false;
                    btnSubmit.style.opacity = '1';
                    btnSubmit.style.cursor = 'pointer';
                }
                reader.readAsDataURL(file);
            }
        });
    });
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>