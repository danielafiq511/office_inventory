<?php
session_start();
require_once 'config/database.php';
// Set timezone to Malaysia
date_default_timezone_set('Asia/Kuala_Lumpur');

// Check if user is logged in
if (!isset($_SESSION['logged_in']) || $_SESSION['logged_in'] !== true) {
    header('Location: login.php');
    exit();
}

$user_role = $_SESSION['role'];
$full_name = $_SESSION['full_name'];

// Get comprehensive dashboard statistics
try {
    // Basic counts
    $stmt = $pdo->query("SELECT COUNT(*) as total FROM items");
    $total_items = $stmt->fetch()['total'];

    $stmt = $pdo->query("SELECT COUNT(*) as total FROM suppliers");
    $total_suppliers = $stmt->fetch()['total'];

    $stmt = $pdo->query("SELECT COUNT(*) as total FROM categories");
    $total_categories = $stmt->fetch()['total'];

    // Get all categories for the top-moving items
    $stmt = $pdo->query("SELECT id, name FROM categories");
    $categories = $stmt->fetchAll();

    // Top items by category (last 30 days) - NEW QUERY
    $top_items_by_category = [];
    foreach ($categories as $category) {
        $stmt = $pdo->prepare("
            SELECT 
                i.name, 
                i.sku,
                c.name as category_name,
                c.id as category_id,
                SUM(CASE WHEN st.type = 'IN' THEN st.qty ELSE 0 END) as total_in,
                SUM(CASE WHEN st.type = 'OUT' THEN st.qty ELSE 0 END) as total_out,
                (SUM(CASE WHEN st.type = 'IN' THEN st.qty ELSE 0 END) + 
                 SUM(CASE WHEN st.type = 'OUT' THEN st.qty ELSE 0 END)) as total_movement
            FROM items i
            LEFT JOIN stock_transactions st ON i.id = st.item_id 
                AND st.trans_date >= DATE_SUB(NOW(), INTERVAL 30 DAY)
            LEFT JOIN categories c ON i.category_id = c.id
            WHERE c.id = ?
            GROUP BY i.id, i.name, i.sku, c.name, c.id
            HAVING total_movement > 0
            ORDER BY total_movement DESC
            LIMIT 1
        ");
        $stmt->execute([$category['id']]);
        $top_item = $stmt->fetch();
        if ($top_item) {
            $top_items_by_category[] = $top_item;
        }
    }

    // Low Stock Items
    $stmt = $pdo->query("
        SELECT i.id, i.name, i.reorder_level, 
               COALESCE(SUM(st.qty), 0) as current_stock
        FROM items i
        LEFT JOIN stock_transactions st ON i.id = st.item_id
        GROUP BY i.id, i.name, i.reorder_level
        HAVING current_stock <= i.reorder_level AND i.reorder_level > 0
    ");
    $low_stock_items = $stmt->fetchAll();
    $low_stock_count = count($low_stock_items);

    // Today's transactions
    $stmt = $pdo->query("
        SELECT COUNT(*) as total,
               SUM(CASE WHEN type = 'IN' THEN 1 ELSE 0 END) as stock_ins,
               SUM(CASE WHEN type = 'OUT' THEN 1 ELSE 0 END) as stock_outs
        FROM stock_transactions 
        WHERE DATE(trans_date) = CURDATE()
    ");
    $today_stats = $stmt->fetch();

    // Recent stock movements (last 7 days)
    $stmt = $pdo->query("
        SELECT 
            DATE(trans_date) as date,
            SUM(CASE WHEN type = 'IN' THEN qty ELSE 0 END) as stock_in,
            SUM(CASE WHEN type = 'OUT' THEN qty ELSE 0 END) as stock_out
        FROM stock_transactions 
        WHERE trans_date >= DATE_SUB(NOW(), INTERVAL 7 DAY)
        GROUP BY DATE(trans_date)
        ORDER BY date DESC
    ");
    $weekly_movements = $stmt->fetchAll();

    // Recent transactions for activity feed
    $stmt = $pdo->query("
        SELECT st.*, i.name as item_name, i.sku, 
               s.name as supplier_name, u.full_name as user_name,
               st.type, st.qty, st.trans_date
        FROM stock_transactions st
        LEFT JOIN items i ON st.item_id = i.id
        LEFT JOIN suppliers s ON st.supplier_id = s.id
        LEFT JOIN users u ON st.user_id = u.id
        ORDER BY st.trans_date DESC 
        LIMIT 8
    ");
    $recent_transactions = $stmt->fetchAll();

    // Top items overall by stock movement (last 30 days)
    $stmt = $pdo->query("
        SELECT i.name, i.sku,
               SUM(CASE WHEN st.type = 'IN' THEN st.qty ELSE 0 END) as total_in,
               SUM(CASE WHEN st.type = 'OUT' THEN st.qty ELSE 0 END) as total_out
        FROM items i
        LEFT JOIN stock_transactions st ON i.id = st.item_id 
            AND st.trans_date >= DATE_SUB(NOW(), INTERVAL 30 DAY)
        GROUP BY i.id, i.name, i.sku
        ORDER BY (total_in + total_out) DESC
        LIMIT 5
    ");
    $top_items_overall = $stmt->fetchAll();

    // Monthly stock movement for chart
    $stmt = $pdo->query("
        SELECT 
            DATE_FORMAT(trans_date, '%Y-%m') as month,
            DATE_FORMAT(trans_date, '%b %Y') as month_display,
            SUM(CASE WHEN type = 'IN' THEN qty ELSE 0 END) as stock_in,
            SUM(CASE WHEN type = 'OUT' THEN qty ELSE 0 END) as stock_out
        FROM stock_transactions 
        WHERE trans_date >= DATE_SUB(NOW(), INTERVAL 6 MONTH)
        GROUP BY DATE_FORMAT(trans_date, '%Y-%m'), DATE_FORMAT(trans_date, '%b %Y')
        ORDER BY month
    ");
    $monthly_data = $stmt->fetchAll();

    // Quick stats for cards
    $total_transactions_today = $today_stats['total'];
    $stock_ins_today = $today_stats['stock_ins'];
    $stock_outs_today = $today_stats['stock_outs'];

    // Get related content: Recent Items Added
    $stmt = $pdo->query("
        SELECT i.*, c.name as category_name 
        FROM items i 
        LEFT JOIN categories c ON i.category_id = c.id 
        ORDER BY i.created_at DESC 
        LIMIT 5
    ");
    $recent_items = $stmt->fetchAll();

    // Get related content: Recent Suppliers
    $stmt = $pdo->query("
        SELECT * FROM suppliers 
        ORDER BY created_at DESC 
        LIMIT 5
    ");
    $recent_suppliers = $stmt->fetchAll();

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
    <title>Dashboard - Office Inventory System</title>
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/chartjs-plugin-datalabels@2.0.0"></script>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        :root {
            --primary: #ff0000ff;
            --primary-light: #f24d4dff;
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
            --category-colors: #FF6B6B, #4ECDC4, #FFD166, #06D6A0, #118AB2, #EF476F, #073B4C, #7209B7, #F72585, #3A0CA3;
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
            box-shadow: 0 4px 12px rgba(67, 97, 238, 0.3);
        }

        .nav-link.active {
            background: var(--primary);
            color: white;
            box-shadow: 0 4px 12px rgba(67, 97, 238, 0.4);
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

        /* ========== DROPDOWN MENU ========== */
        .dropdown {
            position: relative;
            display: inline-block;
        }

        .dropdown-btn {
            background: none;
            border: none;
            cursor: pointer;
            font-family: inherit;
            font-size: inherit;
            display: flex;
            align-items: center;
            gap: 0.5rem;
            padding: 0.6rem 1.2rem;
            border-radius: 8px;
            transition: var(--transition);
            color: var(--gray);
            font-weight: 500;
        }

        .dropdown-btn i:last-child {
            font-size: 0.8rem;
            transition: transform 0.2s ease;
        }

        .dropdown-content {
            display: none;
            position: absolute;
            top: 100%;
            left: 0;
            min-width: 180px;
            background: white;
            border-radius: var(--border-radius);
            box-shadow: var(--shadow);
            padding: 0.5rem 0;
            z-index: 1000;
            border: 1px solid rgba(0,0,0,0.05);
            margin-top: 0.25rem;
        }

        .dropdown-content .nav-link {
            display: flex;
            align-items: center;
            gap: 0.5rem;
            padding: 0.6rem 1.2rem;
            color: var(--gray);
            text-decoration: none;
            border-radius: 0;
            white-space: nowrap;
        }

        .dropdown-content .nav-link:hover {
            background: var(--primary-light);
            color: white;
        }

        .dropdown-content .nav-link.active {
            background: var(--primary);
            color: white;
        }

        /* Show dropdown on hover (desktop) */
        .dropdown:hover .dropdown-content {
            display: block;
        }

        .dropdown:hover .dropdown-btn i:last-child {
            transform: rotate(180deg);
        }

        /* Mobile / touch-friendly toggle via JavaScript */
        .dropdown.active .dropdown-content {
            display: block;
        }

        .dropdown.active .dropdown-btn i:last-child {
            transform: rotate(180deg);
        }

        /* Ensure dropdown appears above other content */
        @media (max-width: 768px) {
            .dropdown-content {
                position: static;
                box-shadow: none;
                border: 1px solid rgba(0,0,0,0.1);
                margin-top: 0.5rem;
                width: 100%;
            }
            
            .dropdown-content .nav-link {
                white-space: normal;
            }
            
            .dropdown-btn {
                width: 100%;
                justify-content: space-between;
            }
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

        .stat-card.total::before { background: var(--primary); }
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

        .stat-trend {
            font-size: 0.8rem;
            padding: 0.3rem 0.6rem;
            border-radius: 20px;
            background: rgba(67, 97, 238, 0.1);
            color: var(--primary);
            display: flex;
            align-items: center;
            gap: 0.3rem;
        }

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

        .stat-card.total .stat-number { color: var(--primary); }
        .stat-card.warning .stat-number { color: var(--warning); }
        .stat-card.success .stat-number { color: var(--success); }
        .stat-card.info .stat-number { color: var(--info); }
        .stat-card.danger .stat-number { color: var(--danger); }

        .stat-description {
            font-size: 0.85rem;
            color: var(--gray);
            margin-top: auto;
        }

        .chart-container {
            background: white;
            padding: 1.8rem;
            border-radius: var(--border-radius);
            box-shadow: var(--shadow);
            margin-bottom: 2rem;
            border: 1px solid rgba(0,0,0,0.03);
        }

        .chart-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 1.5rem;
        }

        .chart-title {
            font-size: 1.3rem;
            font-weight: 600;
            color: var(--dark);
            display: flex;
            align-items: center;
            gap: 0.5rem;
        }

        .chart-actions {
            display: flex;
            gap: 0.5rem;
        }

        .chart-btn {
            background: var(--light);
            border: none;
            padding: 0.5rem 1rem;
            border-radius: 6px;
            font-size: 0.8rem;
            color: var(--gray);
            cursor: pointer;
            transition: var(--transition);
        }

        .chart-btn.active {
            background: var(--primary);
            color: white;
        }

        .chart-btn:hover {
            background: var(--primary-light);
            color: white;
        }

        .activity-card {
            background: white;
            padding: 1.8rem;
            border-radius: var(--border-radius);
            box-shadow: var(--shadow);
            height: fit-content;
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

        .activity-list {
            display: flex;
            flex-direction: column;
            gap: 0.75rem;
        }

        .activity-item {
            display: flex;
            align-items: center;
            gap: 1rem;
            padding: 1.2rem;
            background: var(--light);
            border-radius: 10px;
            border-left: 4px solid;
            transition: var(--transition);
            position: relative;
            overflow: hidden;
        }

        .activity-item:hover {
            transform: translateX(5px);
            box-shadow: 0 4px 12px rgba(0,0,0,0.08);
        }

        .activity-item.in { border-left-color: var(--success); }
        .activity-item.out { border-left-color: var(--danger); }

        .activity-icon {
            width: 45px;
            height: 45px;
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            font-weight: bold;
            color: white;
            flex-shrink: 0;
        }

        .activity-item.in .activity-icon { 
            background: var(--success);
            box-shadow: 0 4px 10px rgba(76, 201, 240, 0.4);
        }
        .activity-item.out .activity-icon { 
            background: var(--danger);
            box-shadow: 0 4px 10px rgba(230, 57, 70, 0.4);
        }

        .activity-content {
            flex: 1;
        }

        .activity-item-name {
            font-weight: 600;
            margin-bottom: 0.25rem;
            color: var(--dark);
        }

        .activity-meta {
            font-size: 0.8rem;
            color: var(--gray);
            display: flex;
            gap: 0.5rem;
        }

        .quick-actions {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
            gap: 1.2rem;
            margin-bottom: 2rem;
        }

        .action-btn {
            background: white;
            border: 1px solid rgba(0,0,0,0.05);
            color: var(--primary);
            padding: 1.5rem;
            text-align: center;
            text-decoration: none;
            border-radius: var(--border-radius);
            transition: var(--transition);
            font-weight: 600;
            display: flex;
            flex-direction: column;
            align-items: center;
            gap: 0.8rem;
            box-shadow: var(--shadow);
            position: relative;
            overflow: hidden;
        }

        .action-btn::before {
            content: '';
            position: absolute;
            top: 0;
            left: 0;
            right: 0;
            height: 4px;
            background: var(--primary);
            transform: scaleX(0);
            transition: transform 0.3s ease;
        }

        .action-btn:hover {
            transform: translateY(-5px);
            box-shadow: 0 10px 25px rgba(0,0,0,0.15);
            color: var(--primary);
        }

        .action-btn:hover::before {
            transform: scaleX(1);
        }

        .action-icon {
            font-size: 2rem;
            color: var(--primary);
        }

        .alert-banner {
            background: linear-gradient(135deg, #fff3cd, #ffeaa7);
            border: 1px solid #ffeaa7;
            color: #856404;
            padding: 1.2rem 1.8rem;
            border-radius: var(--border-radius);
            margin-bottom: 2rem;
            display: flex;
            align-items: center;
            gap: 1rem;
            box-shadow: 0 4px 12px rgba(255, 193, 7, 0.2);
        }

        .alert-banner.warning {
            background: linear-gradient(135deg, #f8d7da, #f5c6cb);
            border-color: #f5c6cb;
            color: #721c24;
        }

        .alert-icon {
            font-size: 1.8rem;
        }

        .top-items {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(280px, 1fr));
            gap: 1.2rem;
            margin-top: 1.5rem;
        }

        .top-item-card {
            background: white;
            padding: 1.2rem;
            border-radius: 10px;
            box-shadow: 0 4px 12px rgba(0,0,0,0.06);
            border-left: 4px solid var(--primary);
            transition: var(--transition);
            position: relative;
            overflow: hidden;
        }

        .top-item-card.top-moving {
            animation: pulse-glow 2s infinite alternate;
            border-left-width: 6px;
            box-shadow: 0 6px 20px rgba(255, 107, 107, 0.3);
        }

        .top-item-card:hover {
            transform: translateY(-5px);
            box-shadow: 0 8px 25px rgba(0,0,0,0.12);
        }

        .category-badge {
            display: inline-block;
            padding: 0.3rem 0.8rem;
            border-radius: 15px;
            font-size: 0.75rem;
            font-weight: 600;
            margin-bottom: 0.8rem;
            background: rgba(0,0,0,0.05);
        }

        .top-item-name {
            font-weight: 600;
            margin-bottom: 0.8rem;
            color: var(--dark);
            font-size: 1.1rem;
        }

        .top-item-stats {
            display: flex;
            justify-content: space-between;
            font-size: 0.85rem;
            color: var(--gray);
        }

        .stat-badge {
            padding: 0.3rem 0.8rem;
            border-radius: 20px;
            font-size: 0.75rem;
            font-weight: 600;
        }

        .stat-badge.in {
            background: rgba(76, 201, 240, 0.1);
            color: var(--success);
        }

        .stat-badge.out {
            background: rgba(230, 57, 70, 0.1);
            color: var(--danger);
        }

        .total-movement {
            font-weight: bold;
            color: var(--primary);
        }

        .no-data {
            text-align: center;
            color: var(--gray);
            padding: 2.5rem;
            font-style: italic;
            display: flex;
            flex-direction: column;
            align-items: center;
            gap: 1rem;
        }

        .no-data i {
            font-size: 2.5rem;
            opacity: 0.5;
        }

        .view-all {
            text-align: center;
            margin-top: 1rem;
        }

        .view-all-btn {
            color: var(--primary);
            text-decoration: none;
            font-weight: 500;
            display: inline-flex;
            align-items: center;
            gap: 0.5rem;
            transition: var(--transition);
        }

        .view-all-btn:hover {
            gap: 0.8rem;
        }

        .related-content-section {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(300px, 1fr));
            gap: 2rem;
            margin-bottom: 2rem;
        }

        .related-content-card {
            background: white;
            padding: 1.8rem;
            border-radius: var(--border-radius);
            box-shadow: var(--shadow);
            border: 1px solid rgba(0,0,0,0.03);
        }

        .content-list {
            display: flex;
            flex-direction: column;
            gap: 0.8rem;
        }

        .content-item {
            padding: 1rem;
            border-radius: 8px;
            background: var(--light);
            display: flex;
            align-items: center;
            gap: 1rem;
            transition: var(--transition);
        }

        .content-item:hover {
            transform: translateX(5px);
            background: #f1f3f9;
        }

        .content-icon {
            width: 40px;
            height: 40px;
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            background: var(--primary);
            color: white;
            flex-shrink: 0;
        }

        .content-details {
            flex: 1;
        }

        .content-name {
            font-weight: 600;
            margin-bottom: 0.2rem;
        }

        .content-meta {
            font-size: 0.8rem;
            color: var(--gray);
        }

        /* Animations */
        @keyframes pulse-glow {
            0% {
                box-shadow: 0 6px 20px rgba(255, 107, 107, 0.3);
                border-left-color: #FF6B6B;
            }
            100% {
                box-shadow: 0 6px 25px rgba(255, 107, 107, 0.5);
                border-left-color: #FF0000;
            }
        }

        @keyframes shimmer {
            100% {
                transform: translateX(100%);
            }
        }

        @keyframes pulse {
            0% {
                box-shadow: 0 0 0 0 rgba(247, 37, 133, 0.4);
            }
            70% {
                box-shadow: 0 0 0 10px rgba(247, 37, 133, 0);
            }
            100% {
                box-shadow: 0 0 0 0 rgba(247, 37, 133, 0);
            }
        }

        .pulse {
            animation: pulse 2s infinite;
        }

        .loading {
            position: relative;
            overflow: hidden;
        }

        .loading::after {
            content: '';
            position: absolute;
            top: 0;
            right: 0;
            bottom: 0;
            left: 0;
            transform: translateX(-100%);
            background: linear-gradient(
                90deg,
                rgba(255, 255, 255, 0) 0%,
                rgba(255, 255, 255, 0.3) 50%,
                rgba(255, 255, 255, 0) 100%
            );
            animation: shimmer 2s infinite;
        }

        /* Malaysia Time Display */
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

        /* Responsive adjustments */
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

            .quick-actions {
                grid-template-columns: repeat(auto-fit, minmax(150px, 1fr));
            }

            .related-content-section {
                grid-template-columns: 1fr;
            }
        }

        @media (max-width: 480px) {
            .nav-link, .logout-btn {
                padding: 0.5rem 0.8rem;
                font-size: 0.9rem;
            }

            .chart-header {
                flex-direction: column;
                align-items: flex-start;
                gap: 1rem;
            }

            .chart-actions {
                align-self: flex-end;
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

        <!-- ========== UPDATED NAVIGATION WITH INVENTORY DROPDOWN ========== -->
        <div class="nav-menu">
            <?php 
            $current_page = basename($_SERVER['PHP_SELF']);
            $is_inventory_active = ($current_page == 'admin_stockin.php' || $current_page == 'admin_stockout.php');
            ?>
            <a href="admin_dashboard.php" class="nav-link <?php echo $current_page == 'admin_dashboard.php' ? 'active' : ''; ?>">
                <i class="fas fa-tachometer-alt"></i> Dashboard
            </a>

            <!-- Inventory Dropdown -->
            <div class="dropdown">
                <button class="dropdown-btn nav-link <?php echo $is_inventory_active ? 'active' : ''; ?>">
                    <i class="fas fa-boxes"></i> Inventory <i class="fas fa-chevron-down"></i>
                </button>
                <div class="dropdown-content">
                    <a href="admin_stockin.php" class="nav-link <?php echo $current_page == 'admin_stockin.php' ? 'active' : ''; ?>">
                        <i class="fas fa-arrow-down"></i> Stock In
                    </a>
                    <a href="admin_stockout.php" class="nav-link <?php echo $current_page == 'admin_stockout.php' ? 'active' : ''; ?>">
                        <i class="fas fa-arrow-up"></i> Stock Out
                    </a>
                </div>
            </div>

            <a href="items.php" class="nav-link <?php echo $current_page == 'items.php' ? 'active' : ''; ?>">
                <i class="fas fa-box"></i> Items
            </a>

            <?php if ($user_role === 'admin'): ?>
                <a href="approval.php" class="nav-link <?php echo $current_page == 'approval.php' ? 'active' : ''; ?>">
                    <i class="fas fa-check"></i> Approval
                </a>
            <?php endif; ?>

            <a href="suppliers.php" class="nav-link <?php echo $current_page == 'suppliers.php' ? 'active' : ''; ?>">
                <i class="fas fa-truck"></i> Suppliers
            </a>

            <a href="logout.php" class="logout-btn">
                <i class="fas fa-sign-out-alt"></i> Logout
            </a>
        </div>
    </div>

    <div class="container">
        <!-- Welcome Section -->
        <div class="welcome-section">
            <h2 id="dynamic-greeting">Good <span id="time-of-day"><?php echo (date('H') < 12) ? 'Morning' : ((date('H') < 17) ? 'Afternoon' : 'Evening'); ?></span>, <?php echo htmlspecialchars(explode(' ', $full_name)[0]); ?>! <i class="fas fa-hand-wave"></i></h2>
            <p>Here's what's happening with your inventory today in Malaysia.</p>
            <div class="malaysia-time-display">
                <i class="fas fa-globe-asia"></i>
                <span id="malaysia-time"><?php echo date('h:i:s A'); ?></span>
                <span class="timezone-label">MYT</span>
                <span class="live-indicator"></span>
            </div>
        </div>

        <!-- Alert Banner for Low Stock -->
        <?php if ($low_stock_count > 0): ?>
            <div class="alert-banner warning pulse">
                <div class="alert-icon"><i class="fas fa-exclamation-triangle"></i></div>
                <div>
                    <strong>Stock Alert:</strong> You have <strong><?php echo $low_stock_count; ?></strong> 
                    item(s) that are below reorder level and need attention.
                    <a href="items.php?filter=low_stock" style="color: inherit; text-decoration: underline; margin-left: 0.5rem;">View Details</a>
                </div>
            </div>
        <?php endif; ?>

        <!-- Quick Actions -->
        <div class="quick-actions">
            <a href="admin_stockin.php" class="action-btn">
                <span class="action-icon"><i class="fas fa-arrow-down"></i></span>
                <span>Stock In</span>
            </a>
            <a href="admin_stockout.php" class="action-btn">
                <span class="action-icon"><i class="fas fa-arrow-up"></i></span>
                <span>Stock Out</span>
            </a>
            <a href="items.php" class="action-btn">
                <span class="action-icon"><i class="fas fa-boxes"></i></span>
                <span>Manage Items</span>
            </a>
            <a href="suppliers.php" class="action-btn">
                <span class="action-icon"><i class="fas fa-truck-loading"></i></span>
                <span>Suppliers</span>
            </a>

            <?php if ($user_role === 'admin'): ?>
                <a href="admin_reports.php" class="action-btn">
                    <span class="action-icon"><i class="fas fa-chart-bar"></i></span>
                    <span>Reports</span>
                </a>
            <?php endif; ?>
        </div>

        <!-- Related Content Section -->
        <div class="related-content-section">
            <!-- Recent Items -->
            <div class="related-content-card">
                <h3 class="card-title"><i class="fas fa-box-open"></i> Recently Added Items</h3>
                <div class="content-list">
                    <?php if (empty($recent_items)): ?>
                        <div class="no-data">
                            <i class="fas fa-inbox"></i>
                            <p>No recent items added</p>
                        </div>
                    <?php else: ?>
                        <?php foreach ($recent_items as $item): ?>
                            <div class="content-item">
                                <div class="content-icon">
                                    <i class="fas fa-box"></i>
                                </div>
                                <div class="content-details">
                                    <div class="content-name"><?php echo htmlspecialchars($item['name']); ?></div>
                                    <div class="content-meta">
                                        <span>SKU: <?php echo htmlspecialchars($item['sku']); ?></span>
                                        <?php if (!empty($item['category_name'])): ?>
                                            <span>• Category: <?php echo htmlspecialchars($item['category_name']); ?></span>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
                <div class="view-all">
                    <a href="items.php" class="view-all-btn">View All Items <i class="fas fa-arrow-right"></i></a>
                </div>
            </div>

            <!-- Recent Suppliers -->
            <div class="related-content-card">
                <h3 class="card-title"><i class="fas fa-truck"></i> Recent Suppliers</h3>
                <div class="content-list">
                    <?php if (empty($recent_suppliers)): ?>
                        <div class="no-data">
                            <i class="fas fa-truck"></i>
                            <p>No recent suppliers</p>
                        </div>
                    <?php else: ?>
                        <?php foreach ($recent_suppliers as $supplier): ?>
                            <div class="content-item">
                                <div class="content-icon">
                                    <i class="fas fa-user-tie"></i>
                                </div>
                                <div class="content-details">
                                    <div class="content-name"><?php echo htmlspecialchars($supplier['name']); ?></div>
                                    <div class="content-meta">
                                        <span>Contact: <?php echo htmlspecialchars($supplier['contact_person']); ?></span>
                                        <span>• Phone: <?php echo htmlspecialchars($supplier['phone']); ?></span>
                                    </div>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
                <div class="view-all">
                    <a href="suppliers.php" class="view-all-btn">View All Suppliers <i class="fas fa-arrow-right"></i></a>
                </div>
            </div>
        </div>

        <!-- Statistics Cards -->
        <div class="stats-grid">
            <div class="stat-card total">
                <div class="stat-header">
                    <div class="stat-icon"><i class="fas fa-boxes"></i></div>
                    <div class="stat-trend"><i class="fas fa-arrow-up"></i> 5%</div>
                </div>
                <div class="stat-content">
                    <h3>Total Items</h3>
                    <div class="stat-number"><?php echo $total_items; ?></div>
                    <div class="stat-description">Active inventory items</div>
                </div>
            </div>

            <div class="stat-card warning">
                <div class="stat-header">
                    <div class="stat-icon"><i class="fas fa-exclamation-triangle"></i></div>
                    <div class="stat-trend"><i class="fas fa-arrow-up"></i> 2</div>
                </div>
                <div class="stat-content">
                    <h3>Low Stock Items</h3>
                    <div class="stat-number"><?php echo $low_stock_count; ?></div>
                    <div class="stat-description">Need restocking</div>
                </div>
            </div>

            <div class="stat-card success">
                <div class="stat-header">
                    <div class="stat-icon"><i class="fas fa-clipboard-list"></i></div>
                    <div class="stat-trend"><i class="fas fa-arrow-up"></i> 12%</div>
                </div>
                <div class="stat-content">
                    <h3>Today's Transactions</h3>
                    <div class="stat-number"><?php echo $total_transactions_today; ?></div>
                    <div class="stat-description">
                        <span class="stat-badge in"><?php echo $stock_ins_today; ?> IN</span>
                        <span class="stat-badge out"><?php echo $stock_outs_today; ?> OUT</span>
                    </div>
                </div>
            </div>

            <div class="stat-card info">
                <div class="stat-header">
                    <div class="stat-icon"><i class="fas fa-tags"></i></div>
                    <div class="stat-trend"><i class="fas fa-minus"></i> 0%</div>
                </div>
                <div class="stat-content">
                    <h3>Categories</h3>
                    <div class="stat-number"><?php echo $total_categories; ?></div>
                    <div class="stat-description">Product categories</div>
                </div>
            </div>
        </div>

        <!-- Main Content Grid -->
        <div class="dashboard-grid">
            <!-- Left Column - Charts and Main Content -->
            <div class="main-content">
                <!-- Stock Movement Chart -->
                <div class="chart-container">
                    <div class="chart-header">
                        <h3 class="chart-title"><i class="fas fa-chart-line"></i> Stock Movement Trend (Last 6 Months)</h3>
                        <div class="chart-actions">
                            <button class="chart-btn active">Monthly</button>
                            <button class="chart-btn">Weekly</button>
                            <button class="chart-btn">Daily</button>
                        </div>
                    </div>
                    <canvas id="stockChart"></canvas>
                </div>

                <!-- Top Moving Items by Category -->
                <div class="activity-card">
                    <h3 class="card-title"><i class="fas fa-trophy"></i> Top Moving Items by Category (Last 30 Days)</h3>
                    <?php if (empty($top_items_by_category)): ?>
                        <div class="no-data">
                            <i class="fas fa-chart-line"></i>
                            <p>No stock movement data available</p>
                        </div>
                    <?php else: ?>
                        <div class="top-items">
                            <?php 
                            $category_colors = explode(', ', 'var(--primary), #FF6B6B, #4ECDC4, #FFD166, #06D6A0, #118AB2, #EF476F, #7209B7, #F72585, #3A0CA3');
                            $color_index = 0;
                            ?>
                            <?php foreach ($top_items_by_category as $index => $item): ?>
                                <?php 
                                $border_color = $category_colors[$color_index % count($category_colors)];
                                $color_index++;
                                ?>
                                <div class="top-item-card <?php echo $index === 0 ? 'top-moving' : ''; ?>" 
                                     style="border-left-color: <?php echo $border_color; ?>;">
                                    <div class="category-badge" style="background: <?php echo $border_color; ?>20; color: <?php echo $border_color; ?>;">
                                        <?php echo htmlspecialchars($item['category_name']); ?>
                                    </div>
                                    <div class="top-item-name"><?php echo htmlspecialchars($item['name']); ?></div>
                                    <div class="top-item-stats">
                                        <span class="stat-badge in"><?php echo $item['total_in']; ?> IN</span>
                                        <span class="stat-badge out"><?php echo $item['total_out']; ?> OUT</span>
                                        <span class="total-movement">Total: <?php echo $item['total_movement']; ?></span>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>
            </div>

            <!-- Right Column - Activity and Recent Transactions -->
            <div class="right-sidebar">
                <!-- Recent Activity -->
                <div class="activity-card">
                    <h3 class="card-title"><i class="fas fa-history"></i> Recent Activity</h3>
                    <div class="activity-list">
                        <?php if (empty($recent_transactions)): ?>
                            <div class="no-data">
                                <i class="fas fa-inbox"></i>
                                <p>No recent transactions</p>
                            </div>
                        <?php else: ?>
                            <?php foreach ($recent_transactions as $transaction): ?>
                                <div class="activity-item <?php echo strtolower($transaction['type']); ?>">
                                    <div class="activity-icon">
                                        <?php echo $transaction['type'] == 'IN' ? 'IN' : 'OUT'; ?>
                                    </div>
                                    <div class="activity-content">
                                        <div class="activity-item-name"><?php echo htmlspecialchars($transaction['item_name']); ?> (<?php echo htmlspecialchars($transaction['sku']); ?>)</div>
                                        <div class="activity-meta">
                                            <span><i class="fas fa-user"></i> <?php echo htmlspecialchars($transaction['user_name']); ?></span>
                                            <span><i class="fas fa-clock"></i> <?php echo date('h:i A', strtotime($transaction['trans_date'])); ?></span>
                                            <span><i class="fas fa-box"></i> Qty: <?php echo $transaction['qty']; ?></span>
                                        </div>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </div>
                    <div class="view-all">
                        <a href="transactions.php" class="view-all-btn">View All Transactions <i class="fas fa-arrow-right"></i></a>
                    </div>
                </div>

                <!-- Overall Top Items -->
                <div class="activity-card">
                    <h3 class="card-title"><i class="fas fa-chart-line"></i> Overall Top Items (Last 30 Days)</h3>
                    <div class="top-items">
                        <?php if (empty($top_items_overall)): ?>
                            <div class="no-data">
                                <i class="fas fa-chart-line"></i>
                                <p>No stock movement data</p>
                            </div>
                        <?php else: ?>
                            <?php foreach ($top_items_overall as $index => $item): ?>
                                <div class="top-item-card">
                                    <div class="top-item-name"><?php echo htmlspecialchars($item['name']); ?></div>
                                    <div class="top-item-stats">
                                        <span class="stat-badge in"><?php echo $item['total_in']; ?> IN</span>
                                        <span class="stat-badge out"><?php echo $item['total_out']; ?> OUT</span>
                                        <span class="total-movement">Total: <?php echo $item['total_in'] + $item['total_out']; ?></span>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </div>
                </div>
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

        // Stock Movement Chart
        const monthlyData = <?php echo json_encode($monthly_data); ?>;
        
        const ctx = document.getElementById('stockChart').getContext('2d');
        const stockChart = new Chart(ctx, {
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

        // Chart period toggle
        document.querySelectorAll('.chart-btn').forEach(btn => {
            btn.addEventListener('click', function() {
                document.querySelectorAll('.chart-btn').forEach(b => b.classList.remove('active'));
                this.classList.add('active');
                
                // Here you would typically fetch new data based on the selected period
                // For now, we'll just show an alert
                console.log('Switching to', this.textContent, 'view');
            });
        });

        // Smooth scroll for top-moving items highlight
        document.addEventListener('DOMContentLoaded', function() {
            const topMovingCards = document.querySelectorAll('.top-item-card.top-moving');
            topMovingCards.forEach(card => {
                // Add a subtle pulsing effect
                setInterval(() => {
                    card.style.transform = card.style.transform === 'scale(1.02)' ? 'scale(1)' : 'scale(1.02)';
                }, 2000);
            });
        });

        // ========== MOBILE DROPDOWN TOGGLE ==========
        document.addEventListener('DOMContentLoaded', function() {
            const isTouchDevice = 'ontouchstart' in window || navigator.maxTouchPoints > 0;
            if (isTouchDevice) {
                const dropdowns = document.querySelectorAll('.dropdown');
                dropdowns.forEach(dropdown => {
                    const btn = dropdown.querySelector('.dropdown-btn');
                    btn.addEventListener('click', function(e) {
                        e.preventDefault();
                        dropdown.classList.toggle('active');
                    });
                });
                
                // Close dropdown when clicking outside
                document.addEventListener('click', function(e) {
                    dropdowns.forEach(dropdown => {
                        if (!dropdown.contains(e.target)) {
                            dropdown.classList.remove('active');
                        }
                    });
                });
            }
        });
    </script>
</body>
</html>