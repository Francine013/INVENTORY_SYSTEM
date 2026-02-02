<?php  
    class User{ 
        private $conn; 
        private $table = "users"; 
 
        public $User_id; 
        public $Username; 
        public $First_Name; 
        public $Last_Name; 
        public $Password_Hash; 
        public $Role; 
        public $Status; 
        public $Created_At; 
 
        public function __construct($db){ 
            $this->conn = $db;
        } 
         
        public function userNameExists(){ 
            $stmt = $this->conn->prepare("SELECT User_id, Username, First_Name, Last_Name, Password_Hash, Role, Status, Created_At FROM $this->table WHERE Username = :username LIMIT 1"); 
            $stmt->bindParam(':username', $this->Username); 
            $stmt->execute(); 
 
            $row = $stmt->fetch(PDO::FETCH_ASSOC); 
            if ($row) { 
                $this->User_id = $row['User_id'];
                $this->Username = $row['Username'];
                $this->First_Name = $row['First_Name'];
                $this->Last_Name = $row['Last_Name'];
                $this->Password_Hash = $row['Password_Hash'];
                $this->Role = $row['Role'];
                $this->Status = $row['Status'];
                $this->Created_At = $row['Created_At'];
                return true;
            } 
            return false;
        } 
 
 
        public function verifyPassword($passwordInput){ 
            return password_verify($passwordInput, $this->Password_Hash); 
        } 
 
        public function hashPassword($plainPassword){ 
            return password_hash($plainPassword, PASSWORD_DEFAULT);
        } 
 
        public function createUser(){ 
            $query = "INSERT INTO " . $this->table . " 
                (Username, First_Name, Last_Name, Password_Hash, Role, Status) 
                VALUES (:username, :fname, :lname, :password, :role, :status)"; 
             
            $stmt = $this->conn->prepare($query); 
 
            $this->Password_Hash = password_hash($this->Password_Hash, PASSWORD_DEFAULT); 
 
            $stmt->bindParam(':username', $this->Username); 
            $stmt->bindParam(':fname', $this->First_Name); 
            $stmt->bindParam(':lname', $this->Last_Name); 
            $stmt->bindParam(':password', $this->Password_Hash); 
            $stmt->bindParam(':role', $this->Role); 
            $stmt->bindParam(':status', $this->Status); 
 
            return $stmt->execute();
        } 
 
     
    } 
?>