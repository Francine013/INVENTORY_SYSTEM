<?php
/**
 * Loyalty Rewards Helper
 * Calculates loyalty points, points redeemed, and badges based on completed transactions.
 */

// Pesos of completed-order spend that earn one loyalty point.
// Matches the lifetime-points rule used below (FLOOR(Total / 100)).
if (!defined('LOYALTY_PESOS_PER_POINT')) {
    define('LOYALTY_PESOS_PER_POINT', 100);
}

function getCustomerLoyalty($customer_id, $conn)
{
    $default = [
        'points' => 0,
        'lifetime_points' => 0,
        'points_redeemed' => 0,
        'checkouts' => 0,
        'badge' => 'Regular Customer',
        'badge_color' => '#6c757d',
        'badge_icon' => 'fa-user',
        'next_badge' => 'Bronze',
        'orders_to_next' => 10,
        'target_checkouts' => 10,
        'progress_pct' => 0
    ];

    if (!$customer_id || $customer_id <= 0) {
        return $default;
    }

    try {
        // Ensure Points_Redeemed columns exist safely — check first to avoid DDL
        // (ALTER TABLE triggers MySQL implicit commit, which would break an
        //  active transaction's atomicity and PDO's transaction state).
        if (!$conn->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sales' AND COLUMN_NAME = 'Points_Redeemed'")->fetchColumn()) {
            try { $conn->exec("ALTER TABLE sales ADD COLUMN Points_Redeemed INT DEFAULT 0"); } catch (Exception $e) { }
        }

        if (!$conn->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'customer_orders' AND COLUMN_NAME = 'Points_Redeemed'")->fetchColumn()) {
            try { $conn->exec("ALTER TABLE customer_orders ADD COLUMN Points_Redeemed INT DEFAULT 0"); } catch (Exception $e) { }
        }

        // Calculate lifetime points (1 point per ₱100 spent, per completed order),
        // total points redeemed, and total completed orders
        $stmt = $conn->prepare("
            SELECT 
                COALESCE(SUM(FLOOR(Total / 100)), 0) as Lifetime_Points,
                COALESCE(SUM(Points_Redeemed), 0) as Total_Redeemed,
                COUNT(*) as Total_Checkouts
            FROM sales 
            WHERE Customer_ID = ? AND Status = 'COMPLETED'
        ");
        $stmt->execute([$customer_id]);
        $result = $stmt->fetch(PDO::FETCH_ASSOC);

        $lifetime_points = (int) ($result['Lifetime_Points'] ?? 0);
        $points_redeemed = (int) ($result['Total_Redeemed'] ?? 0);
        $checkouts = (int) ($result['Total_Checkouts'] ?? 0);

        // Available points = Lifetime points earned minus total points redeemed
        $current_points = max(0, $lifetime_points - $points_redeemed);

        // Determine badge rules:
        // Regular: 0–9 Completed Orders
        // 🥉 Bronze: 10–19 Completed Orders
        // 🥈 Silver: 20–39 Completed Orders
        // 🥇 Gold: 40+ Completed Orders
        $badge = 'Regular Customer';
        $badge_color = '#6c757d'; // Gray
        $badge_icon = 'fa-user';
        $next_badge = 'Bronze';
        $target_checkouts = 10;
        $prev_threshold = 0;

        if ($checkouts >= 40) {
            $badge = 'Gold';
            $badge_color = '#f1c40f'; // Yellow / Gold
            $badge_icon = 'fa-medal';
            $next_badge = 'Max Tier';
            $target_checkouts = 40;
            $prev_threshold = 40;
        } elseif ($checkouts >= 20) {
            $badge = 'Silver';
            $badge_color = '#bdc3c7'; // Silver / Light Gray
            $badge_icon = 'fa-award';
            $next_badge = 'Gold';
            $target_checkouts = 40;
            $prev_threshold = 20;
        } elseif ($checkouts >= 10) {
            $badge = 'Bronze';
            $badge_color = '#cd7f32'; // Bronze
            $badge_icon = 'fa-certificate';
            $next_badge = 'Silver';
            $target_checkouts = 20;
            $prev_threshold = 10;
        }

        if ($next_badge === 'Max Tier') {
            $orders_to_next = 0;
            $progress_pct = 100;
        } else {
            $orders_to_next = max(0, $target_checkouts - $checkouts);
            $range = $target_checkouts - $prev_threshold;
            $done = $checkouts - $prev_threshold;
            $progress_pct = min(100, (int) round(($done / $range) * 100));
        }

        return [
            'points' => $current_points,
            'lifetime_points' => $lifetime_points,
            'points_redeemed' => $points_redeemed,
            'checkouts' => $checkouts,
            'badge' => $badge,
            'badge_color' => $badge_color,
            'badge_icon' => $badge_icon,
            'next_badge' => $next_badge,
            'orders_to_next' => $orders_to_next,
            'target_checkouts' => $target_checkouts,
            'progress_pct' => $progress_pct
        ];
    } catch (PDOException $e) {
        return $default;
    }
}

