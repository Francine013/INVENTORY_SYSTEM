<pre>
<?php
require_once __DIR__ . '/config.php';
try {
    $db = new Database();
    $conn = $db->getConnection();
    
    $stmt = $conn->query("SHOW CREATE TABLE purchase_orders");
    $result = $stmt->fetch(PDO::FETCH_ASSOC);
    echo "purchase_orders schema:\n";
    print_r($result['Create Table']);

} catch (PDOException $e) {
    echo "ERROR: " . $e->getMessage() . "\n";
}
?>
</pre>
