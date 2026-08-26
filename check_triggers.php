<pre>
<?php
require_once __DIR__ . '/config.php';
try {
    $db = new Database();
    $conn = $db->getConnection();
    
    $stmt = $conn->query("SHOW TRIGGERS");
    $triggers = $stmt->fetchAll(PDO::FETCH_ASSOC);
    echo "Triggers in the database:\n";
    print_r($triggers);
} catch (PDOException $e) {
    echo "ERROR: " . $e->getMessage() . "\n";
}
?>
</pre>
