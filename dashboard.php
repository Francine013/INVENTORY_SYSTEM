<?php
session_start();
if(!isset($_SESSION['User_id'])){
    header("Location: login.php");
    exit;
}

require_once "config.php";
$db = new Database();
$conn = $db->getConnection();

$Username = $_SESSION['Username'] ?? '';
$User_id = $_SESSION['User_id'];

$table = 'users';
$stmt = $conn->prepare("SELECT Role FROM $table WHERE User_id = ?");
$stmt->execute([$User_id]);
$user = $stmt->fetch(PDO::FETCH_ASSOC);
$Role = $user['Role'] ?? 'ADMIN';

try {
    $totalProducts = $conn->query("SELECT COUNT(*) FROM products")->fetchColumn() ?? 0;
    $lowStock = $conn->query("SELECT COUNT(*) FROM products WHERE stock_quantity < 10")->fetchColumn() ?? 0;
    $todaySales = $conn->query("SELECT COALESCE(SUM(total_amount),0) FROM sales WHERE DATE(created_at) = CURDATE()")->fetchColumn() ?? 0;
    $monthSales = $conn->query("SELECT COALESCE(SUM(total_amount),0) FROM sales WHERE MONTH(created_at)=MONTH(CURDATE()) AND YEAR(created_at)=YEAR(CURDATE())")->fetchColumn() ?? 0;
} catch(PDOException $e){
    $totalProducts = $lowStock = $todaySales = $monthSales = 0;
}
$username = $Username;
$role = $Role;
?>

<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Dashboard</title>
<link rel="stylesheet" href="style.css">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
<style>
body {font-family: sans-serif; margin:0; padding:0; background:#f5f5f5;}
.main {margin-left:220px; padding:20px;}
.card {background:#fff; padding:20px; border-radius:10px; margin-bottom:15px; box-shadow:0 2px 5px rgba(0,0,0,0.1);}
.stats {display:flex; gap:15px;}
.stat {flex:1; text-align:center; padding:15px; background:#eee; border-radius:8px;}
.role-badge {font-size:0.8em; padding:2px 6px; background:#444; border-radius:4px;}
</style>
</head>
<body>

<?php include 'includes/sidebar.php'; ?>

<div class="main">
    <h1>Welcome back, <?php echo htmlspecialchars($username); ?>! 👋</h1>
    
    <div class="stats">
        <div class="stat"><strong><?php echo $totalProducts; ?></strong><br>Total Products</div>
        <div class="stat"><strong><?php echo $lowStock; ?></strong><br>Low Stock</div>
        <div class="stat"><strong>₱<?php echo number_format($todaySales,2); ?></strong><br>Today's Sales</div>
        <div class="stat"><strong>₱<?php echo number_format($monthSales,2); ?></strong><br>Monthly Sales</div>
    </div>

    <?php if($lowStock>0): ?>
    <div class="card" style="background:#ffe0e0; color:#900;">
        ⚠️ <?php echo $lowStock; ?> item(s) low in stock!
    </div>
    <?php endif; ?>

    <div class="card">
        <h3>Recent Sales</h3>
        <?php
        try {
            $sales = $conn->query("SELECT * FROM sales ORDER BY created_at DESC LIMIT 5")->fetchAll(PDO::FETCH_ASSOC);
            if($sales) {
                foreach($sales as $s){
                    echo "<p>Sale #{$s['sale_id']} - ₱".number_format($s['total_amount'],2)." ({$s['created_at']})</p>";
                }
            } else { echo "<p>No recent sales.</p>"; }
        } catch(PDOException $e){ echo "<p>No recent sales.</p>"; }
        ?>
    </div>
</div>

</body>
</html>
