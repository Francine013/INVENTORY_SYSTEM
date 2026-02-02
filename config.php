<?php

class Database {
    private $host = "localhost";
    private $db = "inventory_db";
    private $user = "root";
    private $pass = "";
    public $conn;

    public function getConnection() {
        try {
            $this->conn = new PDO("mysql:host=$this->host;dbname=$this->db", $this->user, $this->pass);
            $this->conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $this->conn->exec("SET NAMES utf8");
            
        } catch (PDOException $e) {
            echo "DB Error: " . $e->getMessage();
        }
        return $this->conn;
    }
}
?>
