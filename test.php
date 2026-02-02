<?php 
require_once "config.php";

$db = new Database();
$conn = $db->getConnection();

if ($conn){
    echo "DB connected successfully";
} else{
    echo "DB connection failed";
    }

?>