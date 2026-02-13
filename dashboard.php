<?php
session_start();
require_once 'config/database.php';
// Set Malaysia timezone
date_default_timezone_set('Asia/Kuala_Lumpur');

// Check if user is logged in
if (!isset($_SESSION['logged_in']) || $_SESSION['logged_in'] !== true) {
    header('Location: login.php');
    exit();
}

$user_role = $_SESSION['role'];
$full_name = $_SESSION['full_name'];
$current_user_id = $_SESSION['user_id'] ?? null;

// Get comprehensive dashboard statistics
try {
    // Basic counts
    $stmt = $pdo->query("SELECT COUNT(*) as total FROM items");
    $total_items = $stmt->fetch()['total'];

    $stmt = $pdo->query("SELECT COUNT(*) as total FROM suppliers");
    $total_suppliers = $stmt->fetch()['total'];

    $stmt = $pdo->query("SELECT COUNT(*) as total FROM categories");
    $total_categories = $stmt->fetch()['total'];

    // Get categories with colors
    $stmt = $pdo->query("SELECT id, name, color FROM categories ORDER BY name");
    $categories = $stmt->fetchAll();
    
    // Create category color map
    $category_colors = [];
    $category_names = [];
    foreach ($categories as $cat) {
        $category_colors[$cat['id']] = $cat['color'];
        $category_names[$cat['id']] = $cat['name'];
    }

    // Low Stock Items
    $stmt = $pdo->query("
        SELECT i.id, i.name, i.reorder_level, i.category_id,
               c.name as category_name, c.color as category_color,
               COALESCE(SUM(st.qty), 0) as current_stock
        FROM items i
        LEFT JOIN stock_transactions st ON i.id = st.item_id
        LEFT JOIN categories c ON i.category_id = c.id
        GROUP BY i.id, i.name, i.reorder_level, i.category_id, c.name, c.color
        HAVING current_stock <= i.reorder_level AND i.reorder_level > 0
    ");
    $low_stock_items = $stmt->fetchAll();
    $low_stock_count = count($low_stock_items);

    // TODAY'S STATISTICS FOR CURRENT USER ONLY
    $stmt = $pdo->prepare("
        SELECT COUNT(*) as total,
               SUM(CASE WHEN type = 'IN' THEN 1 ELSE 0 END) as stock_ins,
               SUM(CASE WHEN type = 'OUT' THEN 1 ELSE 0 END) as stock_outs,
               SUM(CASE WHEN type = 'IN' THEN qty ELSE 0 END) as qty_in,
               SUM(CASE WHEN type = 'OUT' THEN qty ELSE 0 END) as qty_out
        FROM stock_transactions 
        WHERE DATE(trans_date) = CURDATE() AND user_id = ?
    ");
    $stmt->execute([$current_user_id]);
    $today_stats = $stmt->fetch();

    // This month's statistics for current user
    $stmt = $pdo->prepare("
        SELECT COUNT(*) as count,
               SUM(CASE WHEN type = 'IN' THEN 1 ELSE 0 END) as stock_in,
               SUM(CASE WHEN type = 'OUT' THEN 1 ELSE 0 END) as stock_out,
               SUM(CASE WHEN type = 'IN' THEN qty ELSE 0 END) as qty_in,
               SUM(CASE WHEN type = 'OUT' THEN qty ELSE 0 END) as qty_out
        FROM stock_transactions 
        WHERE MONTH(trans_date) = MONTH(CURDATE()) 
          AND YEAR(trans_date) = YEAR(CURDATE())
          AND user_id = ?
    ");
    $stmt->execute([$current_user_id]);
    $month_stats = $stmt->fetch();

    // User's total transactions count
    $stmt = $pdo->prepare("
        SELECT COUNT(*) as total FROM stock_transactions WHERE user_id = ?
    ");
    $stmt->execute([$current_user_id]);
    $total_user_transactions = $stmt->fetch()['total'];

    // Recent transactions for activity feed (user only)
    $stmt = $pdo->prepare("
        SELECT st.*, i.name as item_name, i.sku, i.category_id,
               c.name as category_name, c.color as category_color,
               s.name as supplier_name, u.full_name as user_name,
               st.type, st.qty, st.trans_date
        FROM stock_transactions st
        LEFT JOIN items i ON st.item_id = i.id
        LEFT JOIN categories c ON i.category_id = c.id
        LEFT JOIN suppliers s ON st.supplier_id = s.id
        LEFT JOIN users u ON st.user_id = u.id
        WHERE st.user_id = ?
        ORDER BY st.trans_date DESC 
        LIMIT 8
    ");
    $stmt->execute([$current_user_id]);
    $recent_transactions = $stmt->fetchAll();

    // Top items by stock movement for current user (last 30 days)
    $stmt = $pdo->prepare("
        SELECT i.name, i.sku, i.category_id,
               c.name as category_name, c.color as category_color,
               SUM(CASE WHEN st.type = 'IN' THEN st.qty ELSE 0 END) as total_in,
               SUM(CASE WHEN st.type = 'OUT' THEN st.qty ELSE 0 END) as total_out
        FROM items i
        LEFT JOIN stock_transactions st ON i.id = st.item_id 
            AND st.trans_date >= DATE_SUB(NOW(), INTERVAL 30 DAY)
            AND st.user_id = ?
        LEFT JOIN categories c ON i.category_id = c.id
        GROUP BY i.id, i.name, i.sku, i.category_id, c.name, c.color
        HAVING (total_in + total_out) > 0
        ORDER BY (total_in + total_out) DESC
        LIMIT 5
    ");
    $stmt->execute([$current_user_id]);
    $top_items = $stmt->fetchAll();

    // Monthly stock movement for chart (user only)
    $stmt = $pdo->prepare("
        SELECT 
            DATE_FORMAT(trans_date, '%Y-%m') as month,
            DATE_FORMAT(trans_date, '%b %Y') as month_display,
            SUM(CASE WHEN type = 'IN' THEN qty ELSE 0 END) as stock_in,
            SUM(CASE WHEN type = 'OUT' THEN qty ELSE 0 END) as stock_out
        FROM stock_transactions 
        WHERE trans_date >= DATE_SUB(NOW(), INTERVAL 6 MONTH)
          AND user_id = ?
        GROUP BY DATE_FORMAT(trans_date, '%Y-%m'), DATE_FORMAT(trans_date, '%b %Y')
        ORDER BY month
    ");
    $stmt->execute([$current_user_id]);
    $monthly_data = $stmt->fetchAll();

    // GET FILTERED TRANSACTIONS FOR USER (STOCK-OUT ONLY)
    $search_term = $_GET['search'] ?? '';
    $item_filter = $_GET['item'] ?? '';
    $category_filter = $_GET['category'] ?? '';
    $date_from = $_GET['date_from'] ?? '';
    $date_to = $_GET['date_to'] ?? '';
    
    $user_transactions_query = "
        SELECT st.*, i.name as item_name, i.sku, i.category_id,
               c.name as category_name, c.color as category_color,
               s.name as supplier_name, u.full_name as user_name
        FROM stock_transactions st
        LEFT JOIN items i ON st.item_id = i.id
        LEFT JOIN categories c ON i.category_id = c.id
        LEFT JOIN suppliers s ON st.supplier_id = s.id
        LEFT JOIN users u ON st.user_id = u.id
        WHERE st.user_id = :user_id AND st.type = 'OUT'";
    
    $params = [':user_id' => $current_user_id];
    
    if (!empty($search_term)) {
        $user_transactions_query .= " AND (i.name LIKE :search OR st.reference LIKE :search OR st.notes LIKE :search)";
        $params[':search'] = "%$search_term%";
    }
    
    if (!empty($item_filter)) {
        $user_transactions_query .= " AND st.item_id = :item_id";
        $params[':item_id'] = $item_filter;
    }
    
    if (!empty($category_filter)) {
        $user_transactions_query .= " AND i.category_id = :category_id";
        $params[':category_id'] = $category_filter;
    }
    
    if (!empty($date_from)) {
        $user_transactions_query .= " AND DATE(st.trans_date) >= :date_from";
        $params[':date_from'] = $date_from;
    }
    
    if (!empty($date_to)) {
        $user_transactions_query .= " AND DATE(st.trans_date) <= :date_to";
        $params[':date_to'] = $date_to;
    }
    
    $user_transactions_query .= " ORDER BY st.trans_date DESC";
    $stmt = $pdo->prepare($user_transactions_query);
    $stmt->execute($params);
    $user_transactions = $stmt->fetchAll();
    
    // Filter only OUT transactions for current user
    $user_out_transactions = array_filter($user_transactions, function($transaction) use ($current_user_id) {
        return $transaction['type'] === 'OUT';
    });
    
    // Calculate statistics for current user's stock-out transactions
    $total_user_out_transactions = count($user_out_transactions);
    
    // Today's date
    $today = date('Y-m-d');
    $user_today_count = 0;
    $user_today_qty = 0;
    
    // Current month
    $current_month = date('Y-m');
    $user_month_count = 0;
    $user_month_qty = 0;
    
    // Calculate total quantity
    $user_total_qty = 0;
    
    foreach ($user_out_transactions as $transaction) {
        $trans_date = date('Y-m-d', strtotime($transaction['trans_date']));
        $trans_month = date('Y-m', strtotime($transaction['trans_date']));
        $qty = $transaction['qty'];
        
        // Today's stats
        if ($trans_date == $today) {
            $user_today_count++;
            $user_today_qty += $qty;
        }
        
        // Month stats
        if ($trans_month == $current_month) {
            $user_month_count++;
            $user_month_qty += $qty;
        }
        
        // All-time total quantity
        $user_total_qty += $qty;
    }
    
    // Get items for filter dropdown
    $stmt = $pdo->query("SELECT id, name, sku FROM items ORDER BY name");
    $items = $stmt->fetchAll();
    
    // CATEGORIZED ITEMS DATA FOR CURRENT USER
    // Get categorized items data for current user (last 30 days)
    $thirty_days_ago = date('Y-m-d', strtotime('-30 days'));
    
    $stmt = $pdo->prepare("
        SELECT 
            COALESCE(c.id, 0) as category_id,
            COALESCE(c.name, 'Uncategorized') as category_name,
            COALESCE(c.color, '#6b7280') as category_color,
            i.name,
            i.sku,
            SUM(CASE WHEN st.type = 'IN' THEN st.qty ELSE 0 END) as total_in,
            SUM(CASE WHEN st.type = 'OUT' THEN st.qty ELSE 0 END) as total_out
        FROM items i
        LEFT JOIN categories c ON i.category_id = c.id
        LEFT JOIN stock_transactions st ON i.id = st.item_id 
            AND st.user_id = :user_id 
            AND st.trans_date >= :thirty_days_ago
        WHERE st.id IS NOT NULL
        GROUP BY i.id, COALESCE(c.id, 0), COALESCE(c.name, 'Uncategorized'), COALESCE(c.color, '#6b7280'), i.name, i.sku
        HAVING (total_in + total_out) > 0
        ORDER BY (total_in + total_out) DESC
    ");
    $stmt->execute([':user_id' => $current_user_id, ':thirty_days_ago' => $thirty_days_ago]);
    $category_items_data = $stmt->fetchAll();
    
    // Initialize category totals including Uncategorized
    $category_totals = [];
    foreach ($categories as $cat) {
        $category_totals[$cat['id']] = [
            'name' => $cat['name'],
            'color' => $cat['color'],
            'total_in' => 0,
            'total_out' => 0,
            'items' => []
        ];
    }
    // Add Uncategorized
    $category_totals[0] = [
        'name' => 'Uncategorized',
        'color' => '#6b7280',
        'total_in' => 0,
        'total_out' => 0,
        'items' => []
    ];
    
    // Populate category data
    foreach ($category_items_data as $item) {
        $category_id = $item['category_id'] ?? 0;
        
        if (!isset($category_totals[$category_id])) {
            $category_totals[$category_id] = [
                'name' => $item['category_name'],
                'color' => $item['category_color'],
                'total_in' => 0,
                'total_out' => 0,
                'items' => []
            ];
        }
        
        $category_totals[$category_id]['total_in'] += $item['total_in'];
        $category_totals[$category_id]['total_out'] += $item['total_out'];
        $category_totals[$category_id]['items'][] = [
            'name' => $item['name'],
            'sku' => $item['sku'],
            'total_in' => $item['total_in'],
            'total_out' => $item['total_out'],
            'total_movement' => $item['total_in'] + $item['total_out']
        ];
    }

    // Quick stats for cards
    $total_transactions_today = $today_stats['total'] ?? 0;
    $stock_ins_today = $today_stats['stock_ins'] ?? 0;
    $stock_outs_today = $today_stats['stock_outs'] ?? 0;

    // Get user's request statistics
    $stmt = $pdo->prepare("
        SELECT 
            status,
            COUNT(*) as count
        FROM requests 
        WHERE user_id = ?
        GROUP BY status
    ");
    $stmt->execute([$current_user_id]);
    $request_stats = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
    
    $pending_requests = $request_stats['pending'] ?? 0;
    $approved_requests = $request_stats['approved'] ?? 0;
    $rejected_requests = $request_stats['rejected'] ?? 0;
    $completed_requests = $request_stats['completed'] ?? 0;
    $total_requests = $pending_requests + $approved_requests + $rejected_requests + $completed_requests;
    
    // Get recent requests for current user
    $stmt = $pdo->prepare("
        SELECT r.*, i.name as item_name, i.sku, 
               c.name as category_name, c.color as category_color,
               DATE_FORMAT(r.created_at, '%Y-%m-%d %H:%i') as request_date
        FROM requests r
        JOIN items i ON r.item_id = i.id
        LEFT JOIN categories c ON i.category_id = c.id
        WHERE r.user_id = ?
        ORDER BY r.created_at DESC
        LIMIT 5
    ");
    $stmt->execute([$current_user_id]);
    $recent_requests = $stmt->fetchAll();
    
    // Get pending requests for admin (if admin)
    $admin_pending_requests = [];
    if ($user_role === 'admin') {
        $stmt = $pdo->query("
            SELECT r.*, i.name as item_name, i.sku,
                   c.name as category_name, c.color as category_color,
                   u.full_name as requester_name,
                   DATE_FORMAT(r.created_at, '%Y-%m-%d %H:%i') as request_date
            FROM requests r
            JOIN items i ON r.item_id = i.id
            LEFT JOIN categories c ON i.category_id = c.id
            JOIN users u ON r.user_id = u.id
            WHERE r.status = 'pending'
            ORDER BY 
                CASE r.priority 
                    WHEN 'urgent' THEN 1
                    WHEN 'high' THEN 2
                    WHEN 'medium' THEN 3
                    WHEN 'low' THEN 4
                END,
                r.created_at ASC
            LIMIT 5
        ");
        $admin_pending_requests = $stmt->fetchAll();
    }

} catch (PDOException $e) {
    error_log("Dashboard error: " . $e->getMessage());
    $error = "Unable to load dashboard data.";
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>User Dashboard - Office Inventory System</title>
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        :root {
            --primary: rgb(0, 115, 255);
            --primary-light: rgb(77, 121, 242);
            --secondary: #3f37c9;
            --success: #4cc9f0;
            --warning: #f72585;
            --danger: #e63946;
            --info: #560bad;
            --light: #f8f9fa;
            --dark: #212529;
            --gray: #6c757d;
            --gray-light: #adb5bd;
            --border-radius: 12px;
            --shadow: 0 4px 20px rgba(0, 0, 0, 0.08);
            --transition: all 0.3s ease;
        }

        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        body {
            font-family: 'Inter', 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
            background: linear-gradient(135deg, #f5f7fa 0%, #e4e8f0 100%);
            color: var(--dark);
            line-height: 1.6;
            min-height: 100vh;
        }

        .header {
            background: rgba(255, 255, 255, 0.95);
            backdrop-filter: blur(10px);
            padding: 1rem 2rem;
            box-shadow: 0 2px 15px rgba(0,0,0,0.1);
            display: flex;
            justify-content: space-between;
            align-items: center;
            position: sticky;
            top: 0;
            z-index: 1000;
            border-bottom: 1px solid rgba(0,0,0,0.05);
        }

        .header-left h1 {
            color: var(--primary);
            margin-bottom: 0.25rem;
            font-size: 1.5rem;
            font-weight: 700;
            display: flex;
            align-items: center;
            gap: 0.5rem;
        }

        .user-info {
            color: var(--gray);
            font-size: 0.9rem;
            display: flex;
            align-items: center;
            gap: 0.5rem;
        }

        .user-info i {
            color: var(--primary);
        }

        .nav-menu {
            display: flex;
            gap: 0.5rem;
            align-items: center;
        }

        .nav-link {
            color: var(--gray);
            text-decoration: none;
            padding: 0.6rem 1.2rem;
            border-radius: 8px;
            transition: var(--transition);
            font-weight: 500;
            display: flex;
            align-items: center;
            gap: 0.5rem;
        }

        .nav-link:hover {
            background: var(--primary-light);
            color: white;
            transform: translateY(-2px);
            box-shadow: 0 4px 12px rgba(242, 77, 77, 0.3);
        }

        .nav-link.active {
            background: var(--primary);
            color: white;
            box-shadow: 0 4px 12px rgba(255, 0, 0, 0.4);
        }

        .logout-btn {
            background: var(--danger);
            color: white;
            border: none;
            padding: 0.6rem 1.2rem;
            border-radius: 8px;
            cursor: pointer;
            text-decoration: none;
            transition: var(--transition);
            font-weight: 500;
            display: flex;
            align-items: center;
            gap: 0.5rem;
        }

        .logout-btn:hover {
            background: #c1121f;
            transform: translateY(-2px);
            box-shadow: 0 4px 12px rgba(230, 57, 70, 0.4);
        }

        .container {
            max-width: 1400px;
            margin: 2rem auto;
            padding: 0 2rem;
        }

        .welcome-section {
            background: linear-gradient(135deg, var(--primary), var(--secondary));
            color: white;
            padding: 2.5rem;
            border-radius: var(--border-radius);
            margin-bottom: 2rem;
            box-shadow: var(--shadow);
            position: relative;
            overflow: hidden;
        }

        .welcome-section::before {
            content: '';
            position: absolute;
            top: -50%;
            right: -50%;
            width: 100%;
            height: 200%;
            background: rgba(255, 255, 255, 0.1);
            transform: rotate(30deg);
        }

        .welcome-section h2 {
            font-size: 2rem;
            margin-bottom: 0.5rem;
            position: relative;
        }

        .welcome-section p {
            opacity: 0.9;
            font-size: 1.1rem;
            position: relative;
        }

        .malaysia-time-display {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            background: rgba(255, 255, 255, 0.1);
            padding: 8px 16px;
            border-radius: 25px;
            margin-top: 10px;
            font-size: 0.9rem;
            border: 1px solid rgba(255, 255, 255, 0.2);
            backdrop-filter: blur(10px);
        }

        .malaysia-time-display i {
            color: #ffcc00;
        }

        #malaysia-time {
            font-family: 'Courier New', monospace;
            font-weight: bold;
            letter-spacing: 1px;
            min-width: 85px;
            text-align: center;
        }

        .timezone-label {
            background: var(--primary);
            color: white;
            padding: 2px 8px;
            border-radius: 10px;
            font-size: 0.75rem;
            font-weight: 600;
        }

        .live-indicator {
            width: 6px;
            height: 6px;
            background: #4CAF50;
            border-radius: 50%;
            animation: pulse 1.5s infinite;
        }

        .dashboard-grid {
            display: grid;
            grid-template-columns: 2fr 1fr;
            gap: 2rem;
            margin-bottom: 2rem;
        }

        .stats-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(240px, 1fr));
            gap: 1.5rem;
            margin-bottom: 2rem;
        }

        .stat-card {
            background: white;
            padding: 1.8rem;
            border-radius: var(--border-radius);
            box-shadow: var(--shadow);
            transition: var(--transition);
            position: relative;
            overflow: hidden;
            display: flex;
            flex-direction: column;
            border: 1px solid rgba(0,0,0,0.03);
        }

        .stat-card:hover {
            transform: translateY(-5px);
            box-shadow: 0 10px 25px rgba(0,0,0,0.12);
        }

        .stat-card::before {
            content: '';
            position: absolute;
            top: 0;
            left: 0;
            right: 0;
            height: 4px;
            background: inherit;
        }

        .stat-card.primary::before { background: var(--primary); }
        .stat-card.warning::before { background: var(--warning); }
        .stat-card.success::before { background: var(--success); }
        .stat-card.info::before { background: var(--info); }
        .stat-card.danger::before { background: var(--danger); }

        .stat-header {
            display: flex;
            justify-content: space-between;
            align-items: flex-start;
            margin-bottom: 1rem;
        }

        .stat-icon {
            font-size: 2.5rem;
            opacity: 0.9;
            color: var(--primary);
        }

        .stat-card.warning .stat-icon { color: var(--warning); }
        .stat-card.success .stat-icon { color: var(--success); }
        .stat-card.info .stat-icon { color: var(--info); }
        .stat-card.danger .stat-icon { color: var(--danger); }

        .badge {
            display: inline-block;
            padding: 0.25rem 0.75rem;
            border-radius: 20px;
            font-size: 0.75rem;
            font-weight: 600;
        }

        .badge-primary { background: rgba(255, 0, 0, 0.1); color: var(--primary); }
        .badge-success { background: rgba(76, 201, 240, 0.1); color: var(--success); }
        .badge-info { background: rgba(86, 11, 173, 0.1); color: var(--info); }
        .badge-danger { background: rgba(230, 57, 70, 0.1); color: var(--danger); }
        .badge-warning { background: rgba(247, 37, 133, 0.1); color: var(--warning); }

        .stat-content h3 {
            font-size: 0.9rem;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            color: var(--gray);
            margin-bottom: 0.5rem;
            font-weight: 600;
        }

        .stat-number {
            font-size: 2.5rem;
            font-weight: 700;
            margin-bottom: 0.5rem;
            line-height: 1;
        }

        .stat-card.primary .stat-number { color: var(--primary); }
        .stat-card.warning .stat-number { color: var(--warning); }
        .stat-card.success .stat-number { color: var(--success); }
        .stat-card.info .stat-number { color: var(--info); }
        .stat-card.danger .stat-number { color: var(--danger); }

        .stat-description {
            font-size: 0.85rem;
            color: var(--gray);
            margin-top: auto;
        }

        .chart-container, .activity-card, .filters-card {
            background: white;
            padding: 1.8rem;
            border-radius: var(--border-radius);
            box-shadow: var(--shadow);
            margin-bottom: 2rem;
            border: 1px solid rgba(0,0,0,0.03);
        }

        .card-title {
            font-size: 1.3rem;
            font-weight: 600;
            color: var(--dark);
            margin-bottom: 1.5rem;
            display: flex;
            align-items: center;
            gap: 0.5rem;
        }

        .request-stats {
            display: grid;
            grid-template-columns: repeat(4, 1fr);
            gap: 0.75rem;
            margin-top: 1rem;
        }

        .request-stat-item {
            text-align: center;
            padding: 0.75rem;
            border-radius: 8px;
            background: var(--light);
        }

        .request-stat-number {
            font-size: 1.25rem;
            font-weight: 700;
            margin-bottom: 0.2rem;
        }

        .request-stat-label {
            font-size: 0.8rem;
            color: var(--gray);
        }

        .filters-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
            gap: 1.2rem;
        }

        .form-group {
            margin-bottom: 1rem;
        }

        .form-group label {
            display: block;
            margin-bottom: 0.5rem;
            font-weight: 600;
            color: var(--dark);
            font-size: 0.9rem;
            display: flex;
            align-items: center;
            gap: 0.5rem;
        }

        .form-control {
            width: 100%;
            padding: 0.75rem 1rem;
            border: 1px solid var(--gray-light);
            border-radius: 8px;
            font-size: 0.95rem;
            transition: var(--transition);
            background: white;
        }

        .form-control:focus {
            outline: none;
            border-color: var(--primary);
            box-shadow: 0 0 0 3px rgba(255, 0, 0, 0.1);
        }

        .btn {
            padding: 0.75rem 1.5rem;
            border: none;
            border-radius: 8px;
            cursor: pointer;
            font-weight: 500;
            display: inline-flex;
            align-items: center;
            gap: 0.5rem;
            transition: var(--transition);
            font-size: 0.95rem;
            text-decoration: none;
        }

        .btn-primary {
            background: var(--primary);
            color: white;
        }

        .btn-primary:hover {
            background: var(--primary-light);
            transform: translateY(-2px);
            box-shadow: 0 6px 20px rgba(255, 0, 0, 0.3);
        }

        .btn-secondary {
            background: var(--light);
            color: var(--dark);
            border: 1px solid var(--gray-light);
        }

        .btn-secondary:hover {
            background: #f1f3f9;
            transform: translateY(-2px);
        }

        .btn-sm {
            padding: 0.5rem 1rem;
            font-size: 0.85rem;
        }

        .table-container {
            background: white;
            border-radius: var(--border-radius);
            overflow: hidden;
            box-shadow: var(--shadow);
            border: 1px solid rgba(0,0,0,0.03);
        }

        .table {
            width: 100%;
            border-collapse: collapse;
        }

        .table th {
            padding: 1rem 1.5rem;
            text-align: left;
            font-weight: 600;
            color: var(--dark);
            border-bottom: 2px solid rgba(0,0,0,0.1);
            background: var(--light);
        }

        .table td {
            padding: 1rem 1.5rem;
            border-bottom: 1px solid rgba(0,0,0,0.05);
        }

        .table tr:hover {
            background: rgba(0,0,0,0.02);
        }

        .category-badge {
            padding: 0.25rem 0.75rem;
            border-radius: 20px;
            font-size: 0.75rem;
            font-weight: 600;
            display: inline-block;
        }

        .status-badge {
            padding: 0.25rem 0.75rem;
            border-radius: 20px;
            font-size: 0.75rem;
            font-weight: 600;
        }

        .status-pending { background: rgba(247, 37, 133, 0.1); color: var(--warning); }
        .status-approved { background: rgba(76, 201, 240, 0.1); color: var(--success); }
        .status-rejected { background: rgba(230, 57, 70, 0.1); color: var(--danger); }

        .priority-badge {
            padding: 0.25rem 0.75rem;
            border-radius: 20px;
            font-size: 0.75rem;
            font-weight: 600;
        }

        .priority-low { background: rgba(76, 201, 240, 0.1); color: var(--success); }
        .priority-medium { background: rgba(255, 193, 7, 0.1); color: #ffc107; }
        .priority-high { background: rgba(247, 37, 133, 0.1); color: var(--warning); }
        .priority-urgent { background: rgba(230, 57, 70, 0.1); color: var(--danger); }

        .category-tabs {
            margin-bottom: 1.5rem;
        }

        .tabs-nav {
            display: flex;
            flex-wrap: wrap;
            gap: 0.5rem;
            border-bottom: 2px solid rgba(0,0,0,0.1);
            padding-bottom: 1rem;
            margin-bottom: 1.5rem;
        }

        .tab-btn {
            padding: 0.5rem 1rem;
            border: none;
            background: none;
            border-radius: 6px;
            cursor: pointer;
            display: flex;
            align-items: center;
            gap: 0.5rem;
            color: var(--gray);
            transition: var(--transition);
            font-weight: 500;
            font-size: 0.9rem;
        }

        .tab-btn.active {
            background: var(--primary);
            color: white;
        }

        .tab-btn:hover:not(.active) {
            background: var(--primary-light);
            color: white;
        }

        .category-pane {
            display: none;
        }

        .category-pane.active {
            display: block;
            animation: fadeIn 0.5s ease;
        }

        .empty-state {
            text-align: center;
            padding: 3rem;
            color: var(--gray);
            display: flex;
            flex-direction: column;
            align-items: center;
            gap: 1rem;
        }

        .empty-state i {
            font-size: 3rem;
            opacity: 0.5;
        }

        @keyframes fadeIn {
            from { opacity: 0; transform: translateY(10px); }
            to { opacity: 1; transform: translateY(0); }
        }

        @keyframes pulse {
            0% { box-shadow: 0 0 0 0 rgba(247, 37, 133, 0.4); }
            70% { box-shadow: 0 0 0 10px rgba(247, 37, 133, 0); }
            100% { box-shadow: 0 0 0 0 rgba(247, 37, 133, 0); }
        }

        @media (max-width: 1200px) {
            .dashboard-grid {
                grid-template-columns: 1fr;
            }
        }

        @media (max-width: 768px) {
            .header {
                flex-direction: column;
                gap: 1rem;
                text-align: center;
                padding: 1rem;
            }
            
            .nav-menu {
                flex-wrap: wrap;
                justify-content: center;
            }
            
            .container {
                padding: 0 1rem;
            }
            
            .welcome-section {
                padding: 1.5rem;
            }
            
            .welcome-section h2 {
                font-size: 1.5rem;
            }
            
            .stats-grid {
                grid-template-columns: 1fr;
            }
            
            .request-stats {
                grid-template-columns: repeat(2, 1fr);
            }
            
            .filters-grid {
                grid-template-columns: 1fr;
            }
            
            .table {
                display: block;
                overflow-x: auto;
            }
        }

        @media (max-width: 480px) {
            .nav-link, .logout-btn {
                padding: 0.5rem 0.8rem;
                font-size: 0.9rem;
            }
            
            .btn {
                padding: 0.6rem 1rem;
            }
            
            .table th, .table td {
                padding: 0.75rem 1rem;
            }
        }
    </style>
</head>
<body>
    <div class="header">
        <div class="header-left">
            <h1><i class="fas fa-boxes"></i> O.S.I.S</h1>
            <div class="user-info">
                <i class="fas fa-user-circle"></i>
                Welcome back, <strong><?php echo htmlspecialchars($full_name); ?></strong> 
                • <?php echo htmlspecialchars(ucfirst($user_role)); ?> 
                • <?php echo date('l, F j, Y'); ?>
            </div>
        </div>
        <div class="nav-menu">
            <a href="dashboard.php" class="nav-link active"><i class="fas fa-tachometer-alt"></i> Dashboard</a>
            <a href="request.php" class="nav-link"><i class="fas fa-hand-paper"></i> Request</a>
            <a href="reports.php" class="nav-link"><i class="fas fa-file"></i> Report</a>
            <a href="logout.php" class="logout-btn"><i class="fas fa-sign-out-alt"></i> Logout</a>
        </div>
    </div>

    <div class="container">
        <!-- Welcome Section -->
        <div class="welcome-section">
            <h2 id="dynamic-greeting">Good <span id="time-of-day"><?php echo (date('H') < 12) ? 'Morning' : ((date('H') < 17) ? 'Afternoon' : 'Evening'); ?></span>, <?php echo htmlspecialchars(explode(' ', $full_name)[0]); ?>! <i class="fas fa-hand-wave"></i></h2>
            <p>Here's your personalized dashboard with your activity and requests.</p>
            <div class="malaysia-time-display">
                <i class="fas fa-globe-asia"></i>
                <span id="malaysia-time"><?php echo date('h:i:s A'); ?></span>
                <span class="timezone-label">MYT</span>
                <span class="live-indicator"></span>
            </div>
        </div>

        <!-- Statistics Cards -->
        <div class="stats-grid">
            <!-- Request Statistics Card -->
            <div class="stat-card primary">
                <div class="stat-header">
                    <div class="stat-icon"><i class="fas fa-hand-paper"></i></div>
                    <div class="badge badge-primary">Your Requests</div>
                </div>
                <div class="stat-content">
                    <h3>Request Status</h3>
                    <div class="stat-number"><?php echo $total_requests; ?></div>
                    <div class="stat-description">Total requests made</div>
                    <div class="request-stats">
                        <div class="request-stat-item">
                            <div class="request-stat-number" style="color: var(--warning);"><?php echo $pending_requests; ?></div>
                            <div class="request-stat-label">Pending</div>
                        </div>
                        <div class="request-stat-item">
                            <div class="request-stat-number" style="color: var(--success);"><?php echo $approved_requests; ?></div>
                            <div class="request-stat-label">Approved</div>
                        </div>
                        <div class="request-stat-item">
                            <div class="request-stat-number" style="color: #28a745;"><?php echo $completed_requests; ?></div>
                            <div class="request-stat-label">Completed</div>
                        </div>
                        <div class="request-stat-item">
                            <div class="request-stat-number" style="color: var(--danger);"><?php echo $rejected_requests; ?></div>
                            <div class="request-stat-label">Rejected</div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- User Statistics Cards -->
            <div class="stat-card success">
                <div class="stat-header">
                    <div class="stat-icon"><i class="fas fa-calendar-day"></i></div>
                    <div class="badge badge-success">Today</div>
                </div>
                <div class="stat-content">
                    <h3>Today's Stock-Out</h3>
                    <div class="stat-number"><?php echo $user_today_count; ?></div>
                    <div class="stat-description">
                        <span class="badge badge-danger">QTY: <?php echo $user_today_qty ?: 0; ?></span>
                    </div>
                </div>
            </div>

            <div class="stat-card info">
                <div class="stat-header">
                    <div class="stat-icon"><i class="fas fa-calendar-alt"></i></div>
                    <div class="badge badge-info">This Month</div>
                </div>
                <div class="stat-content">
                    <h3>This Month's Stock-Out</h3>
                    <div class="stat-number"><?php echo $user_month_count; ?></div>
                    <div class="stat-description">
                        <span class="badge badge-danger">QTY: <?php echo $user_month_qty ?: 0; ?></span>
                    </div>
                </div>
            </div>

            <div class="stat-card danger">
                <div class="stat-header">
                    <div class="stat-icon"><i class="fas fa-boxes"></i></div>
                    <div class="badge badge-danger">Your Total</div>
                </div>
                <div class="stat-content">
                    <h3>Total Items Issued</h3>
                    <div class="stat-number">-<?php echo $user_total_qty ?: 0; ?></div>
                    <div class="stat-description">All-time quantity</div>
                </div>
            </div>
        </div>

        <!-- Main Content Grid -->
        <div class="dashboard-grid">
            <!-- Left Column - Charts and Main Content -->
            <div class="main-content">
                <!-- Filters Card -->
                <div class="filters-card">
                    <h3 class="card-title"><i class="fas fa-filter"></i> Filter Transactions</h3>
                    <form method="GET" action="">
                        <div class="filters-grid">
                            <div class="form-group">
                                <label for="search"><i class="fas fa-search"></i> Search</label>
                                <input type="text" id="search" name="search" class="form-control" 
                                       placeholder="Search transactions..." 
                                       value="<?php echo htmlspecialchars($search_term); ?>">
                            </div>
                            
                            <div class="form-group">
                                <label for="item"><i class="fas fa-box"></i> Item</label>
                                <select id="item" name="item" class="form-control">
                                    <option value="">All Items</option>
                                    <?php foreach ($items as $item): ?>
                                        <option value="<?php echo $item['id']; ?>" 
                                            <?php echo $item_filter == $item['id'] ? 'selected' : ''; ?>>
                                            <?php echo htmlspecialchars($item['name']); ?> (<?php echo htmlspecialchars($item['sku']); ?>)
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            
                            <div class="form-group">
                                <label for="category"><i class="fas fa-tags"></i> Category</label>
                                <select id="category" name="category" class="form-control">
                                    <option value="">All Categories</option>
                                    <?php foreach ($categories as $cat): ?>
                                        <option value="<?php echo $cat['id']; ?>" 
                                            style="color: <?php echo $cat['color']; ?>;"
                                            <?php echo $category_filter == $cat['id'] ? 'selected' : ''; ?>>
                                            <?php echo htmlspecialchars($cat['name']); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            
                            <div class="form-group">
                                <label><i class="fas fa-calendar"></i> Date Range</label>
                                <div style="display: flex; gap: 0.5rem;">
                                    <input type="date" id="date_from" name="date_from" class="form-control" 
                                           value="<?php echo htmlspecialchars($date_from); ?>" placeholder="From">
                                    <input type="date" id="date_to" name="date_to" class="form-control" 
                                           value="<?php echo htmlspecialchars($date_to); ?>" placeholder="To">
                                </div>
                            </div>
                            
                            <div class="form-group" style="grid-column: 1 / -1; display: flex; gap: 0.5rem; margin-top: 0.5rem;">
                                <button type="submit" class="btn btn-primary" style="flex: 1;">
                                    <i class="fas fa-filter"></i> Apply Filters
                                </button>
                                
                                <?php if ($search_term || $item_filter || $category_filter || $date_from || $date_to): ?>
                                <a href="dashboard.php" class="btn btn-secondary" style="flex: 1;">
                                    <i class="fas fa-times"></i> Clear Filters
                                </a>
                                <?php endif; ?>
                            </div>
                        </div>
                    </form>
                </div>

                <!-- Transactions Table -->
                <div class="table-container">
                    <div class="card-title" style="padding: 1.5rem 1.5rem 0; margin-bottom: 1rem;">
                        <i class="fas fa-exchange-alt"></i> Your Stock-Out Transactions
                        <span class="badge badge-danger" style="margin-left: auto;">
                            <?php echo $total_user_out_transactions; ?> records
                        </span>
                    </div>
                    
                    <?php if (!empty($user_out_transactions)): ?>
                        <table class="table">
                            <thead>
                                <tr>
                                    <th>Date & Time</th>
                                    <th>Item Details</th>
                                    <th>Category</th>
                                    <th>Qty</th>
                                    <th>Reference</th>
                                    <th>Notes</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($user_out_transactions as $transaction): ?>
                                    <tr>
                                        <td>
                                            <div style="font-weight: 600; color: var(--dark);"><?php echo date('M j, Y', strtotime($transaction['trans_date'])); ?></div>
                                            <div style="font-size: 0.85rem; color: var(--gray);"><?php echo date('g:i A', strtotime($transaction['trans_date'])); ?></div>
                                        </td>
                                        <td>
                                            <div style="font-weight: 600; color: var(--dark);"><?php echo htmlspecialchars($transaction['item_name']); ?></div>
                                            <div style="font-size: 0.85rem; color: var(--gray);">SKU: <?php echo htmlspecialchars($transaction['sku']); ?></div>
                                        </td>
                                        <td>
                                            <?php if ($transaction['category_name']): ?>
                                                <span class="category-badge" 
                                                      style="background: <?php echo $transaction['category_color'] ?? '#6b7280'; ?>20; 
                                                             color: <?php echo $transaction['category_color'] ?? '#6b7280'; ?>;">
                                                    <?php echo htmlspecialchars($transaction['category_name']); ?>
                                                </span>
                                            <?php else: ?>
                                                <span style="font-size: 0.85rem; color: var(--gray);">Uncategorized</span>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <span class="badge badge-danger">
                                                <i class="fas fa-minus"></i> <?php echo $transaction['qty']; ?>
                                            </span>
                                        </td>
                                        <td>
                                            <?php if ($transaction['reference']): ?>
                                                <span class="badge badge-primary" style="font-size: 0.75rem;">
                                                    <?php echo htmlspecialchars($transaction['reference']); ?>
                                                </span>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <?php if ($transaction['notes']): ?>
                                                <div style="font-size: 0.85rem; color: var(--gray); max-width: 200px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap;" 
                                                     title="<?php echo htmlspecialchars($transaction['notes']); ?>">
                                                    <?php echo htmlspecialchars($transaction['notes']); ?>
                                                </div>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    <?php else: ?>
                        <div class="empty-state">
                            <i class="fas fa-user-slash"></i>
                            <h3>No Transactions Found</h3>
                            <p>
                                <?php 
                                if ($search_term || $item_filter || $category_filter || $date_from || $date_to) {
                                    echo 'Try adjusting your filters or search terms.';
                                } else {
                                    echo 'You haven\'t recorded any stock-out transactions yet.';
                                }
                                ?>
                            </p>
                        </div>
                    <?php endif; ?>
                </div>

                <!-- Categorized Items Movement -->
                <div class="chart-container">
                    <h3 class="card-title">
                        <i class="fas fa-tags"></i> Your Items by Category (Last 30 Days)
                    </h3>
                    
                    <!-- Category Tabs -->
                    <div class="category-tabs">
                        <div class="tabs-nav">
                            <?php 
                            $has_categories = false;
                            foreach ($category_totals as $cat_id => $cat_data): 
                                $total_movement = $cat_data['total_in'] + $cat_data['total_out'];
                                if ($total_movement > 0): 
                                    $has_categories = true;
                            ?>
                                <button class="tab-btn" 
                                        data-category="<?php echo $cat_id; ?>"
                                        onclick="showCategory(<?php echo $cat_id; ?>)"
                                        style="border-left: 3px solid <?php echo $cat_data['color']; ?>;">
                                    <i class="fas 
                                        <?php 
                                        $icon = 'fa-box';
                                        if (strpos(strtolower($cat_data['name']), 'station') !== false) $icon = 'fa-pencil-alt';
                                        elseif (strpos(strtolower($cat_data['name']), 'it') !== false) $icon = 'fa-laptop';
                                        elseif (strpos(strtolower($cat_data['name']), 'electric') !== false) $icon = 'fa-plug';
                                        elseif (strpos(strtolower($cat_data['name']), 'furniture') !== false) $icon = 'fa-chair';
                                        echo $icon;
                                        ?>">
                                    </i>
                                    <?php echo htmlspecialchars($cat_data['name']); ?>
                                    <span class="badge" style="background: <?php echo $cat_data['color']; ?>20; color: <?php echo $cat_data['color']; ?>;">
                                        <?php echo $total_movement; ?>
                                    </span>
                                </button>
                            <?php 
                                endif;
                            endforeach; 
                            
                            if (!$has_categories): ?>
                                <div class="empty-state" style="padding: 1.5rem; width: 100%;">
                                    <i class="fas fa-chart-line"></i>
                                    <p>No category movement data available</p>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>
                    
                    <!-- Category Content -->
                    <div class="category-content">
                        <?php 
                        $first_category = true;
                        foreach ($category_totals as $cat_id => $cat_data): ?>
                            <?php if (!empty($cat_data['items'])): ?>
                                <div class="category-pane <?php echo $first_category ? 'active' : ''; ?>" id="category-<?php echo $cat_id; ?>">
                                    <?php $first_category = false; ?>
                                    <div style="margin-bottom: 1.5rem;">
                                        <h4 style="color: var(--dark); margin-bottom: 1rem; font-size: 1.1rem; display: flex; align-items: center; gap: 0.5rem;">
                                            <i class="fas fa-tag" style="color: <?php echo $cat_data['color']; ?>;"></i>
                                            <?php echo htmlspecialchars($cat_data['name']); ?> Category
                                        </h4>
                                        <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: 1rem;">
                                            <div style="background: rgba(76, 201, 240, 0.1); padding: 1rem; border-radius: 8px; border-left: 3px solid var(--success);">
                                                <div style="font-size: 0.85rem; color: var(--gray); margin-bottom: 0.5rem;">Stock In</div>
                                                <div style="font-size: 1.5rem; font-weight: bold; color: var(--success);">+<?php echo $cat_data['total_in']; ?></div>
                                            </div>
                                            <div style="background: rgba(230, 57, 70, 0.1); padding: 1rem; border-radius: 8px; border-left: 3px solid var(--danger);">
                                                <div style="font-size: 0.85rem; color: var(--gray); margin-bottom: 0.5rem;">Stock Out</div>
                                                <div style="font-size: 1.5rem; font-weight: bold; color: var(--danger);">-<?php echo $cat_data['total_out']; ?></div>
                                            </div>
                                            <div style="background: rgba(255, 0, 0, 0.1); padding: 1rem; border-radius: 8px; border-left: 3px solid var(--primary);">
                                                <div style="font-size: 0.85rem; color: var(--gray); margin-bottom: 0.5rem;">Total Movement</div>
                                                <div style="font-size: 1.5rem; font-weight: bold; color: var(--primary);"><?php echo $cat_data['total_in'] + $cat_data['total_out']; ?></div>
                                            </div>
                                        </div>
                                    </div>
                                    
                                    <h5 style="color: var(--dark); margin-bottom: 1rem; font-size: 1rem; display: flex; align-items: center; gap: 0.5rem;">
                                        <i class="fas fa-box"></i> Items in this Category
                                    </h5>
                                    <div style="display: grid; grid-template-columns: repeat(auto-fill, minmax(250px, 1fr)); gap: 1rem;">
                                        <?php 
                                        // Sort items by total movement (descending)
                                        usort($cat_data['items'], function($a, $b) {
                                            return $b['total_movement'] - $a['total_movement'];
                                        });
                                        
                                        foreach ($cat_data['items'] as $item): ?>
                                        <div style="background: white; border: 1px solid rgba(0,0,0,0.1); border-radius: 8px; padding: 1rem; border-left: 3px solid <?php echo $cat_data['color']; ?>; transition: var(--transition);">
                                            <div style="display: flex; justify-content: space-between; align-items: flex-start; margin-bottom: 0.75rem;">
                                                <div style="font-weight: 600; font-size: 0.95rem; color: var(--dark);"><?php echo htmlspecialchars($item['name']); ?></div>
                                                <span class="badge" style="background: <?php echo $cat_data['color']; ?>20; color: <?php echo $cat_data['color']; ?>;">
                                                    Total: <?php echo $item['total_movement']; ?>
                                                </span>
                                            </div>
                                            <div style="font-size: 0.85rem; color: var(--gray); margin-bottom: 0.75rem;">
                                                SKU: <?php echo htmlspecialchars($item['sku']); ?>
                                            </div>
                                            <div style="display: flex; gap: 0.5rem;">
                                                <span style="flex: 1; text-align: center; padding: 0.5rem; background: rgba(76, 201, 240, 0.1); color: var(--success); border-radius: 6px; font-size: 0.85rem; display: flex; align-items: center; justify-content: center; gap: 0.25rem;">
                                                    <i class="fas fa-arrow-down"></i> IN: <?php echo $item['total_in']; ?>
                                                </span>
                                                <span style="flex: 1; text-align: center; padding: 0.5rem; background: rgba(230, 57, 70, 0.1); color: var(--danger); border-radius: 6px; font-size: 0.85rem; display: flex; align-items: center; justify-content: center; gap: 0.25rem;">
                                                    <i class="fas fa-arrow-up"></i> OUT: <?php echo $item['total_out']; ?>
                                                </span>
                                            </div>
                                        </div>
                                        <?php endforeach; ?>
                                    </div>
                                </div>
                            <?php endif; ?>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>

            <!-- Right Column - Activity and Alerts -->
            <div class="sidebar">
                <!-- Recent Activity -->
                <div class="activity-card">
                    <h3 class="card-title"><i class="fas fa-history"></i> Your Recent Activity</h3>
                    <div style="max-height: 400px; overflow-y: auto; padding-right: 0.5rem;">
                        <?php if (!empty($recent_transactions)): ?>
                            <?php foreach ($recent_transactions as $transaction): ?>
                                <div style="display: flex; align-items: center; gap: 1rem; padding: 1rem; border-bottom: 1px solid rgba(0,0,0,0.05); transition: var(--transition);">
                                    <div style="width: 40px; height: 40px; border-radius: 50%; display: flex; align-items: center; justify-content: center; 
                                         background: <?php echo $transaction['type'] === 'IN' ? 'rgba(76, 201, 240, 0.1)' : 'rgba(230, 57, 70, 0.1)'; ?>;
                                         color: <?php echo $transaction['type'] === 'IN' ? 'var(--success)' : 'var(--danger)'; ?>; flex-shrink: 0;">
                                        <i class="fas fa-<?php echo $transaction['type'] === 'IN' ? 'arrow-down' : 'arrow-up'; ?>"></i>
                                    </div>
                                    <div style="flex: 1;">
                                        <div style="font-weight: 500; font-size: 0.95rem; color: var(--dark);"><?php echo htmlspecialchars($transaction['item_name']); ?></div>
                                        <div style="font-size: 0.85rem; color: var(--gray); margin-top: 0.25rem;">
                                            <?php echo $transaction['type']; ?>: <?php echo $transaction['qty']; ?> units
                                            <?php if ($transaction['category_name']): ?>
                                                • <span style="color: <?php echo $transaction['category_color'] ?? '#6b7280'; ?>;">
                                                    <?php echo htmlspecialchars($transaction['category_name']); ?>
                                                </span>
                                            <?php endif; ?>
                                        </div>
                                        <div style="font-size: 0.8rem; color: var(--gray-light); margin-top: 0.25rem;">
                                            <?php echo date('g:i A', strtotime($transaction['trans_date'])); ?>
                                        </div>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                            <div style="text-align: center; margin-top: 1rem; padding-top: 1rem; border-top: 1px solid rgba(0,0,0,0.1);">
                                <a href="transactions.php" class="btn btn-secondary btn-sm">
                                    <i class="fas fa-arrow-right"></i> View All Activity
                                </a>
                            </div>
                        <?php else: ?>
                            <div class="empty-state" style="padding: 2rem 1rem;">
                                <i class="fas fa-clock"></i>
                                <div>No recent activity</div>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>

                <!-- Recent Requests -->
                <div class="activity-card">
                    <h3 class="card-title"><i class="fas fa-hand-paper"></i> Your Recent Requests</h3>
                    <div style="max-height: 400px; overflow-y: auto; padding-right: 0.5rem;">
                        <?php if (!empty($recent_requests)): ?>
                            <?php foreach ($recent_requests as $request): ?>
                                <div style="display: flex; align-items: center; gap: 1rem; padding: 1rem; border-bottom: 1px solid rgba(0,0,0,0.05);">
                                    <div style="width: 40px; height: 40px; border-radius: 50%; display: flex; align-items: center; justify-content: center; 
                                         background: <?php 
                                            switch($request['status']) {
                                                case 'pending': echo 'rgba(247, 37, 133, 0.1)'; break;
                                                case 'approved': echo 'rgba(76, 201, 240, 0.1)'; break;
                                                case 'completed': echo 'rgba(40, 167, 69, 0.1)'; break;
                                                case 'rejected': echo 'rgba(230, 57, 70, 0.1)'; break;
                                                default: echo 'rgba(0,0,0,0.05)';
                                            }
                                         ?>; 
                                         color: <?php 
                                            switch($request['status']) {
                                                case 'pending': echo 'var(--warning)'; break;
                                                case 'approved': echo 'var(--success)'; break;
                                                case 'completed': echo '#28a745'; break;
                                                case 'rejected': echo 'var(--danger)'; break;
                                                default: echo 'var(--gray)';
                                            }
                                         ?>; flex-shrink: 0;">
                                        <i class="fas 
                                            <?php 
                                            switch($request['status']) {
                                                case 'pending': echo 'fa-clock'; break;
                                                case 'approved': echo 'fa-check'; break;
                                                case 'completed': echo 'fa-check-double'; break;
                                                case 'rejected': echo 'fa-times'; break;
                                                default: echo 'fa-question';
                                            }
                                            ?>">
                                        </i>
                                    </div>
                                    <div style="flex: 1;">
                                        <div style="font-weight: 500; font-size: 0.95rem; color: var(--dark);"><?php echo htmlspecialchars($request['item_name']); ?></div>
                                        <div style="font-size: 0.85rem; color: var(--gray); margin-top: 0.25rem;">
                                            Qty: <?php echo $request['quantity']; ?>
                                            <?php if ($request['category_name']): ?>
                                                • <span style="color: <?php echo $request['category_color'] ?? '#6b7280'; ?>;">
                                                    <?php echo htmlspecialchars($request['category_name']); ?>
                                                </span>
                                            <?php endif; ?>
                                        </div>
                                        <div style="display: flex; gap: 0.5rem; margin-top: 0.5rem;">
                                            <span class="status-badge status-<?php echo $request['status']; ?>" style="font-size: 0.75rem;">
                                                <?php echo ucfirst($request['status']); ?>
                                            </span>
                                            <?php if ($request['priority'] !== 'medium'): ?>
                                                <span class="priority-badge priority-<?php echo $request['priority']; ?>" style="font-size: 0.75rem;">
                                                    <?php echo ucfirst($request['priority']); ?>
                                                </span>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                            <div style="text-align: center; margin-top: 1rem; padding-top: 1rem; border-top: 1px solid rgba(0,0,0,0.1);">
                                <a href="request.php" class="btn btn-secondary btn-sm">
                                    <i class="fas fa-arrow-right"></i> View All Requests
                                </a>
                            </div>
                        <?php else: ?>
                            <div class="empty-state" style="padding: 2rem 1rem;">
                                <i class="fas fa-inbox"></i>
                                <div>No recent requests</div>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>

                <!-- Admin Pending Requests -->
                <?php if ($user_role === 'admin' && !empty($admin_pending_requests)): ?>
                    <div class="activity-card" style="border-left: 4px solid var(--warning);">
                        <h3 class="card-title" style="color: var(--warning);">
                            <i class="fas fa-clock"></i> Pending Approvals
                            <span class="badge badge-warning" style="margin-left: auto;">
                                <?php echo count($admin_pending_requests); ?>
                            </span>
                        </h3>
                        <div style="max-height: 300px; overflow-y: auto; padding-right: 0.5rem;">
                            <?php foreach ($admin_pending_requests as $request): ?>
                                <div style="padding: 0.875rem; border-bottom: 1px solid rgba(0,0,0,0.05);">
                                    <div style="font-weight: 500; font-size: 0.95rem; color: var(--dark);"><?php echo htmlspecialchars($request['item_name']); ?></div>
                                    <div style="font-size: 0.85rem; color: var(--gray); margin-top: 0.25rem;">
                                        By: <?php echo htmlspecialchars($request['requester_name']); ?>
                                        • Qty: <?php echo $request['quantity']; ?>
                                    </div>
                                    <div style="display: flex; align-items: center; justify-content: space-between; margin-top: 0.5rem;">
                                        <span class="priority-badge priority-<?php echo $request['priority']; ?>" style="font-size: 0.75rem;">
                                            <?php echo ucfirst($request['priority']); ?>
                                        </span>
                                        <span style="font-size: 0.8rem; color: var(--gray);">
                                            <?php echo date('M j, g:i A', strtotime($request['request_date'])); ?>
                                        </span>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                            <div style="text-align: center; margin-top: 1rem;">
                                <a href="approval.php" class="btn btn-warning btn-sm" style="background: var(--warning); color: white;">
                                    <i class="fas fa-arrow-right"></i> Review All
                                </a>
                            </div>
                        </div>
                    </div>
                <?php endif; ?>

                <!-- Low Stock Alerts -->
                <?php if ($low_stock_count > 0): ?>
                    <div class="activity-card" style="border-left: 4px solid var(--danger);">
                        <h3 class="card-title" style="color: var(--danger);">
                            <i class="fas fa-exclamation-triangle"></i> Low Stock Alerts
                            <span class="badge badge-danger" style="margin-left: auto;">
                                <?php echo $low_stock_count; ?>
                            </span>
                        </h3>
                        <div style="max-height: 300px; overflow-y: auto; padding-right: 0.5rem;">
                            <?php foreach (array_slice($low_stock_items, 0, 3) as $item): ?>
                                <div style="display: flex; align-items: center; gap: 1rem; padding: 1rem; border-bottom: 1px solid rgba(0,0,0,0.05);">
                                    <div style="width: 40px; height: 40px; border-radius: 50%; display: flex; align-items: center; justify-content: center; 
                                         background: rgba(230, 57, 70, 0.1); color: var(--danger); flex-shrink: 0;">
                                        <i class="fas fa-exclamation"></i>
                                    </div>
                                    <div style="flex: 1;">
                                        <div style="font-weight: 500; font-size: 0.95rem; color: var(--dark);"><?php echo htmlspecialchars($item['name']); ?></div>
                                        <div style="font-size: 0.85rem; color: var(--gray); margin-top: 0.25rem;">
                                            Current: <?php echo $item['current_stock']; ?> • Reorder: <?php echo $item['reorder_level']; ?>
                                        </div>
                                        <?php if ($item['category_name']): ?>
                                            <span class="category-badge" style="background: <?php echo $item['category_color'] ?? '#6b7280'; ?>20; 
                                                         color: <?php echo $item['category_color'] ?? '#6b7280'; ?>; 
                                                         font-size: 0.75rem; margin-top: 0.5rem;">
                                                <?php echo htmlspecialchars($item['category_name']); ?>
                                            </span>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                            <?php if ($low_stock_count > 3): ?>
                                <div style="text-align: center; padding: 1rem; color: var(--warning); font-weight: 500; font-size: 0.85rem;">
                                    <i class="fas fa-ellipsis-h"></i> +<?php echo $low_stock_count - 3; ?> more items
                                </div>
                            <?php endif; ?>
                            <div style="text-align: center; margin-top: 0.5rem;">
                                <a href="items.php?filter=low_stock" class="btn btn-danger btn-sm" style="background: var(--danger); color: white;">
                                    <i class="fas fa-arrow-right"></i> View All
                                </a>
                            </div>
                        </div>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <script>
        // Real-time Malaysia time updater
        function updateMalaysiaTime() {
            const now = new Date();
            const utc = now.getTime() + (now.getTimezoneOffset() * 60000);
            const malaysiaTime = new Date(utc + (8 * 3600000));
            
            let hours = malaysiaTime.getHours();
            const minutes = String(malaysiaTime.getMinutes()).padStart(2, '0');
            const seconds = String(malaysiaTime.getSeconds()).padStart(2, '0');
            const ampm = hours >= 12 ? 'PM' : 'AM';
            
            hours = hours % 12;
            hours = hours ? hours : 12;
            
            const timeString = `${hours}:${minutes}:${seconds} ${ampm}`;
            
            const timeElement = document.getElementById('malaysia-time');
            if (timeElement) {
                timeElement.textContent = timeString;
            }
            
            const greetingElement = document.getElementById('time-of-day');
            if (greetingElement) {
                const currentHour = malaysiaTime.getHours();
                let greeting = 'Evening';
                if (currentHour < 12) greeting = 'Morning';
                else if (currentHour < 17) greeting = 'Afternoon';
                
                if (greetingElement.textContent !== greeting) {
                    greetingElement.textContent = greeting;
                }
            }
        }

        // Update immediately and every second
        updateMalaysiaTime();
        setInterval(updateMalaysiaTime, 1000);

        // Category Tabs Functionality
        function showCategory(categoryId) {
            // Hide all category panes
            document.querySelectorAll('.category-pane').forEach(pane => {
                pane.style.display = 'none';
            });
            
            // Show selected category pane
            const selectedPane = document.getElementById('category-' + categoryId);
            if (selectedPane) {
                selectedPane.style.display = 'block';
            }
            
            // Update active tab
            document.querySelectorAll('.tab-btn').forEach(btn => {
                btn.classList.remove('active');
                if (btn.dataset.category == categoryId) {
                    btn.classList.add('active');
                }
            });
        }

        // Initialize when page loads
        document.addEventListener('DOMContentLoaded', function() {
            // Show first category by default if exists
            const firstTab = document.querySelector('.tab-btn');
            if (firstTab) {
                showCategory(firstTab.dataset.category);
            }
            
            // Add smooth animations to cards
            const cards = document.querySelectorAll('.stat-card, .activity-card, .chart-container');
            cards.forEach((card, index) => {
                card.style.opacity = '0';
                card.style.transform = 'translateY(20px)';
                
                setTimeout(() => {
                    card.style.transition = 'all 0.5s ease';
                    card.style.opacity = '1';
                    card.style.transform = 'translateY(0)';
                }, index * 100);
            });
            
            // Auto-submit date range when both dates are selected
            const dateFrom = document.getElementById('date_from');
            const dateTo = document.getElementById('date_to');
            
            if (dateFrom && dateTo) {
                dateFrom.addEventListener('change', function() {
                    if (dateTo.value) {
                        setTimeout(() => {
                            dateFrom.closest('form').submit();
                        }, 500);
                    }
                });
                
                dateTo.addEventListener('change', function() {
                    if (dateFrom.value) {
                        setTimeout(() => {
                            dateTo.closest('form').submit();
                        }, 500);
                    }
                });
            }
            
            // Auto-refresh dashboard every 5 minutes if user is active
            setTimeout(() => {
                if (!document.hidden) {
                    window.location.reload();
                }
            }, 300000); // 5 minutes
            
            // Add hover effects to table rows
            const tableRows = document.querySelectorAll('.table tbody tr');
            tableRows.forEach(row => {
                row.style.transition = 'all 0.3s ease';
                row.addEventListener('mouseenter', function() {
                    this.style.backgroundColor = 'rgba(255, 0, 0, 0.02)';
                });
                row.addEventListener('mouseleave', function() {
                    this.style.backgroundColor = '';
                });
            });
        });

        // Update time when user returns to tab
        document.addEventListener('visibilitychange', function() {
            if (!document.hidden) {
                updateMalaysiaTime();
            }
        });

        // Create chart for monthly data
        <?php if (!empty($monthly_data)): ?>
        const monthlyData = <?php echo json_encode($monthly_data); ?>;
        const ctx = document.createElement('canvas');
        ctx.style.width = '100%';
        ctx.style.height = '300px';
        
        const chartContainer = document.querySelector('.chart-container');
        if (chartContainer) {
            chartContainer.appendChild(ctx);
            
            const monthlyChart = new Chart(ctx.getContext('2d'), {
                type: 'line',
                data: {
                    labels: monthlyData.map(item => item.month_display),
                    datasets: [
                        {
                            label: 'Stock In',
                            data: monthlyData.map(item => item.stock_in),
                            borderColor: '#4cc9f0',
                            backgroundColor: 'rgba(76, 201, 240, 0.1)',
                            borderWidth: 3,
                            fill: true,
                            tension: 0.4
                        },
                        {
                            label: 'Stock Out',
                            data: monthlyData.map(item => item.stock_out),
                            borderColor: '#e63946',
                            backgroundColor: 'rgba(230, 57, 70, 0.1)',
                            borderWidth: 3,
                            fill: true,
                            tension: 0.4
                        }
                    ]
                },
                options: {
                    responsive: true,
                    plugins: {
                        legend: {
                            position: 'top',
                        },
                        tooltip: {
                            mode: 'index',
                            intersect: false
                        }
                    },
                    scales: {
                        y: {
                            beginAtZero: true,
                            title: {
                                display: true,
                                text: 'Quantity'
                            }
                        }
                    }
                }
            });
        }
        <?php endif; ?>
    </script>
</body>
</html>