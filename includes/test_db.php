<?php
require_once 'c:/xampp/htdocs/INVENTORY_SYSTEM/config.php';
$db = new Database();
$conn = $db->getConnection();
if ($conn) {
    echo "Connection successful!";
} else {
    echo "Connection failed!";
}
?>