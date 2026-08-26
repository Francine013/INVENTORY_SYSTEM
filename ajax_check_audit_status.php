<?php
session_start();
date_default_timezone_set('Asia/Manila');
if (empty($_SESSION['User_id'])) {
    http_response_code(403);
    echo json_encode(['error' => 'Unauthorized']);
    exit;
}

require_once "config.php";
$db = new Database();
$conn = $db->getConnection();

header('Content-Type: application/json');

$sod_completed = isSODCompleted($conn);
$sod_missing = !$sod_completed;
$audit_lock_message = '';
$show_audit_lock = false;

try {
    if ($sod_missing) {
        // Find the single most recent SOD before today
        $latestPrevSodStmt = $conn->query("
            SELECT sod.Audit_Date, eod.Audit_ID AS EOD_ID, CONCAT(u.First_Name, ' ', u.Last_Name) AS Staff_Name
            FROM daily_audits sod
            LEFT JOIN daily_audits eod
                ON DATE(eod.Audit_Date) = DATE(sod.Audit_Date)
               AND eod.Audit_Type = 'EOD'
               AND eod.Status = 'APPROVED'
            LEFT JOIN users u ON u.User_ID = sod.Initiated_By
            WHERE sod.Audit_Type = 'SOD'
              AND sod.Status = 'APPROVED'
              AND DATE(sod.Audit_Date) < CURDATE()
            ORDER BY sod.Audit_Date DESC
            LIMIT 1
        ");
        $latestPrevSod = $latestPrevSodStmt->fetch(PDO::FETCH_ASSOC);

        if ($latestPrevSod && empty($latestPrevSod['EOD_ID'])) {
            $staffName = trim($latestPrevSod['Staff_Name'] ?? '') ?: 'Inventory Staff';
            $auditDate = date('F j, Y', strtotime($latestPrevSod['Audit_Date']));
            $audit_lock_message = "$staffName has not completed the End of Day (EOD) audit for $auditDate. Complete the pending EOD and today's Start of Day (SOD) before processing transactions.";
            $show_audit_lock = true;
        } else {
            $audit_lock_message = 'Inventory Staff has not completed today\'s Start of Day (SOD) audit. Complete the SOD before processing transactions.';
            $show_audit_lock = true;
        }
    } else {
        $show_audit_lock = false;
        $audit_lock_message = '';
    }
} catch (PDOException $e) {
    $audit_lock_message = $sod_missing ? 'Inventory Staff has not completed the required Start of Day (SOD) audit. Complete it before processing transactions.' : '';
    $show_audit_lock = $audit_lock_message !== '';
}

echo json_encode([
    'show_audit_lock' => $show_audit_lock,
    'audit_lock_message' => $audit_lock_message,
    'sod_completed' => $sod_completed
]);
