<?php
/**
 * fix_trans_sequence.php
 * ─────────────────────────────────────────────────────────────────────────────
 * One-time migration: Re-sequences all TRANS-YYYYMMDD-NNNN transaction numbers
 * so they are globally continuous (never resets per day).
 *
 * The date prefix stays on the day the sale was ORIGINALLY created.
 * Only the 4-digit suffix is renumbered globally in chronological order.
 *
 * Tables updated:  sales  →  activity  →  customer_orders  →  notifications (message text)
 *
 * USAGE: Open http://localhost/INVENTORY_SYSTEM/fix_trans_sequence.php
 * DELETE this file after running!
 * ─────────────────────────────────────────────────────────────────────────────
 */

// Safety gate – only allow from localhost
if (!in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'])) {
    http_response_code(403);
    die('Forbidden.');
}

require_once __DIR__ . '/config.php';
$db = new Database();
$conn = $db->getConnection();

$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

// ── 1. Fetch all TRANS-YYYYMMDD-NNNN rows ordered by Sale_ID (creation order) ──
$rows = $conn->query("
    SELECT Sale_ID, Transaction_Number, DATE(Sale_Date) AS saleDate
    FROM   sales
    WHERE  Transaction_Number REGEXP '^TRANS-[0-9]{8}-[0-9]+\$'
    ORDER  BY Sale_ID ASC
")->fetchAll(PDO::FETCH_ASSOC);

if (empty($rows)) {
    die('<pre>No TRANS-YYYYMMDD-NNNN records found. Nothing to fix.</pre>');
}

// ── 2. Build old → new mapping ──────────────────────────────────────────────
$mapping = []; // old_number => new_number
$counter = 0;

foreach ($rows as $row) {
    $counter++;
    $datePart = date('Ymd', strtotime($row['saleDate']));
    $newNumber = 'TRANS-' . $datePart . '-' . str_pad($counter, 4, '0', STR_PAD_LEFT);
    $oldNumber = $row['Transaction_Number'];

    if ($oldNumber !== $newNumber) {
        $mapping[$oldNumber] = $newNumber;
    }
}

if (empty($mapping)) {
    die('<pre>All transaction numbers are already globally sequential. Nothing to change.</pre>');
}

// ── 3. Apply within a transaction ───────────────────────────────────────────
$conn->beginTransaction();
try {
    // Use a temp prefix to avoid unique-key collisions during the update
    $tempPrefix = 'FIXING-';

    // Step A: rename all old → temp (to free up key space)
    $updSales = $conn->prepare("UPDATE sales            SET Transaction_Number = ?  WHERE Transaction_Number = ?");
    $updAct = $conn->prepare("UPDATE activity         SET Activity_Number    = ?  WHERE Activity_Number    = ?");
    $updCo = $conn->prepare("UPDATE customer_orders  SET Transaction_Number = ?  WHERE Transaction_Number = ?");

    foreach ($mapping as $old => $new) {
        $temp = $tempPrefix . $old;
        $updSales->execute([$temp, $old]);
        $updAct->execute([$temp, $old]);
        $updCo->execute([$temp, $old]);
    }

    // Step B: rename temp → new
    foreach ($mapping as $old => $new) {
        $temp = $tempPrefix . $old;
        $updSales->execute([$new, $temp]);
        $updAct->execute([$new, $temp]);
        $updCo->execute([$new, $temp]);

        // Also patch notification message text (best-effort)
        $conn->prepare("UPDATE notifications SET Message = REPLACE(Message, ?, ?) WHERE Message LIKE ?")->execute([$old, $new, '%' . $old . '%']);
    }

    $conn->commit();

    // ── 4. Print summary ────────────────────────────────────────────────────
    echo '<pre style="font-family:monospace;font-size:13px;max-width:700px;margin:20px auto;">';
    echo "✅ Successfully renumbered " . count($mapping) . " transaction(s):\n\n";
    echo str_pad('OLD', 30) . '  →  ' . str_pad('NEW', 30) . "\n";
    echo str_repeat('─', 65) . "\n";
    foreach ($mapping as $old => $new) {
        echo str_pad($old, 30) . '  →  ' . str_pad($new, 30) . "\n";
    }
    echo "\n⚠️  Please DELETE this file from the server now!\n";
    echo '</pre>';

} catch (Exception $e) {
    $conn->rollBack();
    echo '<pre style="color:red;">❌ Migration FAILED and was rolled back.<br>' . htmlspecialchars($e->getMessage()) . '</pre>';
}
