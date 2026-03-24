<?php
require_once "config.php";
$db = new Database();
$conn = $db->getConnection();

try {
    $sql = "CREATE TABLE IF NOT EXISTS pos_cart_sessions (
        user_id INT PRIMARY KEY,
        cart_data LONGTEXT,
        discount_percentage DECIMAL(5,2) DEFAULT 0,
        discount_fixed DECIMAL(10,2) DEFAULT 0,
        order_type VARCHAR(20) DEFAULT 'walk-in',
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        FOREIGN KEY (user_id) REFERENCES users(User_ID) ON DELETE CASCADE
    )";
    $conn->exec($sql);
    echo "Successfully created pos_cart_sessions table.\n";
} catch(PDOException $e) {
    echo "Error creating table: " . $e->getMessage() . "\n";
}
?>
