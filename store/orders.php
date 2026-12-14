<?php
require_once __DIR__ . '/config.php';

if (!store_is_logged_in()) {
  header('Location: login.php?return_to=dashboard.php');
  exit;
}
$cust = $_SESSION['customer_id'];

$stmt = $conn->prepare("SELECT o.*, 
  s.Transaction_Number AS Sales_Transaction_Number,
    (SELECT GROUP_CONCAT(CONCAT(p.Product_Name, ' (x', oi.Quantity, ')') SEPARATOR ', ')
     FROM customer_order_items oi 
     JOIN products p ON oi.Product_ID = p.Product_ID
     WHERE oi.Order_ID = o.Order_ID) as ItemsSummary
  FROM customer_orders o
  LEFT JOIN sales s ON s.Transaction_Number = o.Transaction_Number
  WHERE o.Customer_ID = ? ORDER BY o.Created_At DESC");
$stmt->execute([$cust]);
$orders = $stmt->fetchAll(PDO::FETCH_ASSOC);

function getOrderBadgeColor($status)
{
  switch (strtolower(trim($status))) {
    case 'pending payment':
    case 'pending payment verification':
      return '#F59E0B';
    case 'payment verified':
    case 'preparing order':
      return '#3B82F6';
    case 'ready for pickup':
    case 'to ship':
      return '#8B5CF6';
    case 'completed':
      return '#10B981';
    case 'payment rejected':
    case 'cancelled':
      return '#EF4444';
    default:
      return '#6B7280';
  }
}

require_once __DIR__ . '/includes/header.php';
?>

<style>
  .orders-container {
    max-width: 1200px;
    margin: 0 auto;
    padding: 16px;
  }

  .orders-card {
    background: var(--bg-secondary);
    border: 1px solid var(--border-color);
    border-radius: var(--radius-md);
    overflow: hidden;
    box-shadow: var(--shadow-sm);
  }

  .orders-table-wrapper {
    overflow-x: auto;
    -webkit-overflow-scrolling: touch;
  }

  .orders-table {
    width: 100%;
    border-collapse: collapse;
    text-align: left;
    font-size: 0.8rem;
  }

  .orders-table th {
    background: rgba(255, 255, 255, 0.02);
    color: var(--text-muted);
    font-size: 0.7rem;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.06em;
    padding: 10px 12px;
    border-bottom: 1px solid var(--border-color);
    white-space: nowrap;
  }

  .orders-table td {
    padding: 8px 12px;
    border-bottom: 1px solid var(--border-light);
    vertical-align: middle;
    color: var(--text-secondary);
    transition: background 0.2s ease;
  }

  .orders-table tbody tr {
    cursor: pointer;
    transition: background-color 0.2s ease;
  }

  .orders-table tbody tr:hover td {
    background: rgba(255, 255, 255, 0.035);
  }

  .orders-table tbody tr:last-child td {
    border-bottom: none;
  }

  .order-id-badge {
    font-weight: 800;
    font-size: 0.8rem;
    color: var(--text-primary);
    letter-spacing: -0.01em;
  }

  .order-date-main {
    color: var(--text-primary);
    font-weight: 600;
    font-size: 0.78rem;
  }

  .order-date-sub {
    font-size: 0.68rem;
    color: var(--text-muted);
    margin-top: 1px;
  }

  .order-items-preview {
    max-width: 360px;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
    color: var(--text-secondary);
    font-size: 0.78rem;
  }

  .order-payment-tag {
    display: inline-flex;
    align-items: center;
    gap: 5px;
    font-size: 0.78rem;
    font-weight: 600;
    color: var(--text-secondary);
  }

  .order-price {
    font-weight: 800;
    font-size: 0.85rem;
    color: var(--accent-primary);
    letter-spacing: -0.01em;
  }

  .order-status-pill {
    display: inline-flex;
    align-items: center;
    padding: 3px 8px;
    border-radius: 9999px;
    font-size: 0.68rem;
    font-weight: 800;
    letter-spacing: 0.04em;
    text-transform: uppercase;
    white-space: nowrap;
  }

  .orders-empty-state {
    text-align: center;
    padding: 50px 20px;
    color: var(--text-muted);
  }

  .orders-empty-state i {
    font-size: 3rem;
    margin-bottom: 16px;
    opacity: 0.35;
    color: var(--text-muted);
  }

  .orders-empty-state h3 {
    font-size: 1.15rem;
    color: var(--text-primary);
    margin-bottom: 6px;
    font-weight: 700;
  }

  .orders-empty-state p {
    font-size: 0.85rem;
    color: var(--text-secondary);
    max-width: 400px;
    margin: 0 auto 20px;
    line-height: 1.5;
  }

  .order-view-btn {
    color: var(--text-muted);
    font-size: 0.8rem;
    transition: color 0.2s ease, transform 0.2s ease;
  }

  .orders-table tbody tr:hover .order-view-btn {
    color: var(--accent-primary);
    transform: translateX(3px);
  }
</style>

<div class="store-content orders-container">
  <div class="store-section-header" style="margin-bottom: 16px;">
    <h2><i class="fas fa-box" style="margin-right: 6px; color: var(--accent-primary);"></i> My Orders</h2>
    <div class="store-section-line"></div>
  </div>

  <div class="orders-card">
    <?php if (empty($orders)): ?>
      <div class="orders-empty-state">
        <i class="fas fa-box-open"></i>
        <h3>No Orders Placed Yet</h3>
        <p>Looks like you haven't placed any orders with us so far. Browse our latest sneaker drops and place your first
          order.</p>
        <a class="btn" href="index.php" style="display:inline-flex; align-items:center; gap:8px;">
          <i class="fas fa-store"></i> Start Shopping
        </a>
      </div>
    <?php else: ?>
      <div class="orders-table-wrapper">
        <table class="orders-table">
          <thead>
            <tr>
              <th>Transaction Number</th>
              <th>Date</th>
              <th>Items</th>
              <th>Payment</th>
              <th>Total Amount</th>
              <th>Order Status</th>
              <th style="width: 40px; text-align: center;"></th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($orders as $o):
              $badgeColor = getOrderBadgeColor($o['Status']);
              ?>
              <tr onclick="window.location='order_summary.php?id=<?= $o['Order_ID'] ?>'">
                <td>
                  <span
                    class="order-id-badge"><?= htmlspecialchars($o['Sales_Transaction_Number'] ?: $o['Transaction_Number'] ?: 'N/A') ?></span>
                </td>
                <td>
                  <div class="order-date-main"><?= date('M d, Y', strtotime($o['Created_At'])) ?></div>
                  <div class="order-date-sub"><?= date('h:i A', strtotime($o['Created_At'])) ?></div>
                </td>
                <td>
                  <div class="order-items-preview" title="<?= htmlspecialchars($o['ItemsSummary'] ?? '') ?>">
                    <?= htmlspecialchars($o['ItemsSummary'] ?? 'No items') ?>
                  </div>
                </td>
                <td>
                  <div class="order-payment-tag">
                    <i class="fas fa-credit-card" style="font-size:0.75rem; color:var(--text-muted);"></i>
                    <?= htmlspecialchars($o['Payment_Method'] ?? 'N/A') ?>
                  </div>
                </td>
                <td>
                  <span class="order-price">₱<?= number_format($o['Total_Amount'], 2) ?></span>
                </td>
                <td>
                  <span class="order-status-pill"
                    style="background: <?= $badgeColor ?>1A; color: <?= $badgeColor ?>; border: 1px solid <?= $badgeColor ?>40;">
                    <?= htmlspecialchars($o['Status']) ?>
                  </span>
                </td>
                <td style="text-align: center;">
                  <i class="fas fa-chevron-right order-view-btn"></i>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </div>
</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>