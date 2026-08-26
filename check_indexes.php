<pre>
<?php
require_once __DIR__ . '/config.php';

try {
    $db = new Database();
    $conn = $db->getConnection();
    $stmt = $conn->query("SHOW INDEX FROM purchase_orders");
    $indexes = $stmt->fetchAll(PDO::FETCH_ASSOC);
    echo "purchase_orders indexes:\n";
    print_r($indexes);

    $stmt = $conn->query("SHOW INDEX FROM transaction");
    $indexes = $stmt->fetchAll(PDO::FETCH_ASSOC);
    echo "\ntransaction indexes:\n";
    print_r($indexes);
} catch (PDOException $e) {
    echo "ERROR: " . $e->getMessage() . "\n";
}
?>
</pre>
