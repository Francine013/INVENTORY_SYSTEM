<?php
$conn = new PDO(
    "mysql:host=localhost;dbname=u471803939_inventory_db",
    "u471803939_inventory_user",
    "KicksSouth08"
);
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

try {
    $conn->exec("ALTER TABLE customer_orders DROP FOREIGN KEY customer_orders_ibfk_1");
    echo "Dropped old customer_orders_ibfk_1\n";
} catch (Exception $e) {
    echo $e->getMessage() . "\n";
}

try {
    $conn->exec("ALTER TABLE customer_orders DROP FOREIGN KEY fk_curr_cust");
    echo "Dropped fk_curr_cust\n";
} catch (Exception $e) {
}
try {
    $conn->exec("ALTER TABLE customer_orders DROP FOREIGN KEY fk_customer_orders_customer");
    echo "Dropped fk_customer_orders_customer\n";
} catch (Exception $e) {
}

try {
    $conn->exec("ALTER TABLE customer_orders ADD CONSTRAINT fk_curr_cust FOREIGN KEY (Customer_ID) REFERENCES customer(Customer_ID)");
    echo "Added correct FK \n";
} catch (Exception $e) {
    echo $e->getMessage() . "\n";
}

?>