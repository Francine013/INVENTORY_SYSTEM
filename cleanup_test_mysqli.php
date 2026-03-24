<?php
$conn = mysqli_connect("localhost", "root", "", "inventory_db");
if (!$conn) {
    die("Connection failed: " . mysqli_connect_error());
}
$sql = "DELETE FROM users WHERE Username = 'testuser1'";
if (mysqli_query($conn, $sql)) {
    echo "Record deleted successfully";
} else {
    echo "Error deleting record: " . mysqli_query_error($conn);
}
mysqli_close($conn);
?>
