<?php
require_once "config.php";
try {
    $db = new Database();
    $conn = $db->getConnection();
    if (!$conn) {
        die("Connection failed\n");
    }
    
    // Check columns
    $stmt = $conn->query("SHOW COLUMNS FROM settings");
    $columns = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $columnNames = array_column($columns, 'Field');
    $output = "COLUMNS: " . implode(", ", $columnNames) . "\n";
    
    // Check value
    $theme = $conn->query("SELECT theme FROM settings WHERE id = 1")->fetchColumn();
    $output .= "CURRENT_THEME_IN_DB: [" . ($theme === false ? 'NOT_FOUND' : $theme) . "]\n";
    file_put_contents('verify_output.txt', $output);

} catch (Exception $e) {
    file_put_contents('verify_output.txt', "ERROR: " . $e->getMessage() . "\n");
}
