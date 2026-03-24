<?php  
    class User{ 
        private $conn; 
        private $table = "users"; 
 
        public $User_id; 
        public $Username; 
        public $First_Name; 
        public $Last_Name; 
        public $Email;
        public $Password_Hash; 
        public $Role; 
        public $Status; 
        public $Last_Login;
        public $Changed_Password;
        public $Login_Attempts;
        public $Reset_Code;
        public $Created_At; 
 
        public function __construct($db){ 
            $this->conn = $db;
        } 
         
        public function userNameExists(){ 
            $stmt = $this->conn->prepare("SELECT * FROM $this->table WHERE Username = :username LIMIT 1"); 
            $stmt->bindParam(':username', $this->Username); 
            $stmt->execute(); 
 
            $row = $stmt->fetch(PDO::FETCH_ASSOC); 
            if ($row) { 
                $this->assignData($row);
                return true;
            } 
            return false;
        } 

        public function emailExists($email){
            $stmt = $this->conn->prepare("SELECT * FROM $this->table WHERE Email = :email LIMIT 1");
            $stmt->bindParam(':email', $email);
            $stmt->execute();
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($row) {
                $this->assignData($row);
                return true;
            }
            return false;
        }

        private function assignData($row){
            $this->User_id = $row['User_ID'] ?? $row['User_id'];
            $this->Username = $row['Username'];
            $this->First_Name = $row['First_Name'];
            $this->Last_Name = $row['Last_Name'];
            $this->Email = $row['Email'] ?? '';
            $this->Password_Hash = $row['Password_Hash'];
            $this->Role = $row['Role'];
            $this->Status = $row['Status'];
            $this->Last_Login = $row['Last_Login'];
            $this->Changed_Password = $row['Changed_Password'];
            $this->Login_Attempts = $row['Login_Attempts'];
            $this->Reset_Code = $row['Reset_Code'];
            $this->Created_At = $row['Created_At'];
        }
 
        public function verifyPassword($passwordInput){ 
            return password_verify($passwordInput, $this->Password_Hash); 
        } 

        public function recordLastLogin(){
            $stmt = $this->conn->prepare("UPDATE $this->table SET Last_Login = NOW(), Login_Attempts = 3 WHERE User_ID = ?");
            return $stmt->execute([$this->User_id]);
        }

        public function recordFailedAttempt(){
            $stmt = $this->conn->prepare("UPDATE $this->table SET Login_Attempts = Login_Attempts - 1 WHERE User_ID = ? AND Login_Attempts > 0");
            return $stmt->execute([$this->User_id]);
        }
 
        public function hashPassword($plainPassword){ 
            return password_hash($plainPassword, PASSWORD_DEFAULT);
        } 

        // Update createUser to include Email and Login_Attempts
        public function createUser(){ 
            $query = "INSERT INTO " . $this->table . " 
                (Username, First_Name, Last_Name, Email, Password_Hash, Role, Status, Login_Attempts) 
                VALUES (:username, :fname, :lname, :email, :password, :role, :status, 3)"; 
             
            $stmt = $this->conn->prepare($query); 
 
            $this->Password_Hash = password_hash($this->Password_Hash, PASSWORD_DEFAULT); 
 
            $stmt->bindParam(':username', $this->Username); 
            $stmt->bindParam(':fname', $this->First_Name); 
            $stmt->bindParam(':lname', $this->Last_Name); 
            $stmt->bindParam(':email', $this->Email);
            $stmt->bindParam(':password', $this->Password_Hash); 
            $stmt->bindParam(':role', $this->Role); 
            $stmt->bindParam(':status', $this->Status); 
 
            return $stmt->execute();
        } 
    } 
?>