<?php
// CLI-only audit tool — dies immediately when reached over the web.
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}

require_once __DIR__ . '/../config.php';
$db = new Database();
$conn = $db->getConnection();
$audit_id = $argv[1] ?? null;
try {
    if ($audit_id) {
        $stmt = $conn->prepare("SELECT Detail_ID, Audit_ID, Variant_ID, Expected_Qty, Counted_Qty, Variance, Reason FROM audit_details WHERE Audit_ID = ? ORDER BY Detail_ID DESC");
        $stmt->execute([$audit_id]);
    } else {
        $stmt = $conn->prepare("SELECT Detail_ID, Audit_ID, Variant_ID, Expected_Qty, Counted_Qty, Variance, Reason FROM audit_details ORDER BY Audit_ID DESC LIMIT 100");
        $stmt->execute();
    }
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    echo json_encode($rows, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
} catch (PDOException $e) {
    fwrite(STDERR, 'fetch_audit_details error: ' . $e->getMessage() . PHP_EOL);
    echo json_encode(['error' => 'Query failed.']);
}

