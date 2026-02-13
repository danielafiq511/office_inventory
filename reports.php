<?php
session_start();
require_once 'config/database.php';

// Check if user is logged in
if (!isset($_SESSION['logged_in']) || $_SESSION['logged_in'] !== true) {
    header('Location: login.php');
    exit();
}

$user_role = $_SESSION['role'];
$full_name = $_SESSION['full_name'];
$current_user_id = $_SESSION['user_id'] ?? null;

// Set Malaysia timezone
date_default_timezone_set('Asia/Kuala_Lumpur');

// Report filters - simplified to just request reports
$date_from = isset($_GET['date_from']) ? $_GET['date_from'] : '';
$date_to = isset($_GET['date_to']) ? $_GET['date_to'] : '';
$item_filter = isset($_GET['item']) ? $_GET['item'] : '';
$category_filter = isset($_GET['category']) ? $_GET['category'] : '';
$status_filter = isset($_GET['status']) ? $_GET['status'] : '';
$priority_filter = isset($_GET['priority']) ? $_GET['priority'] : '';
$user_filter = isset($_GET['user']) ? $_GET['user'] : '';
$search_term = isset($_GET['search']) ? $_GET['search'] : '';

// Default date range: last 30 days
if (empty($date_from)) {
    $date_from = date('Y-m-d', strtotime('-30 days'));
}
if (empty($date_to)) {
    $date_to = date('Y-m-d');
}

// Initialize variables
$error = '';
$success = '';
$report_title = 'Request Report';
$report_result = [];
$items = [];
$users = [];
$db_categories = [];
$category_colors = [];
$statistics = [];

try {
    // Fetch items for filter dropdowns
    $stmt = $pdo->query("SELECT id, name, sku FROM items ORDER BY name");
    $items = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    // Fetch users for filter dropdowns (admin only)
    if ($user_role === 'admin') {
        $stmt = $pdo->query("SELECT id, username, full_name FROM users ORDER BY full_name");
        $users = $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
    
    // Get categories from database with their colors
    $stmt = $pdo->query("SELECT id, name, color FROM categories ORDER BY name");
    $db_categories = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    // Create category color mapping
    $category_colors = [];
    foreach ($db_categories as $cat) {
        $category_colors[$cat['name']] = [
            'name' => $cat['name'],
            'bg' => hexToRgba($cat['color'], 0.15),
            'text' => $cat['color'],
            'border' => hexToRgba($cat['color'], 0.3),
            'hex' => $cat['color']
        ];
    }
    
    // Add default 'other' category
    $category_colors['other'] = [
        'name' => 'Other',
        'bg' => 'rgba(107, 114, 128, 0.15)',
        'text' => '#6B7280',
        'border' => 'rgba(107, 114, 128, 0.3)',
        'hex' => '#6B7280'
    ];
    
    // Get request report data
    $report_result = getRequestReport($pdo, $user_role, $current_user_id, $date_from, $date_to, 
                                      $item_filter, $category_filter, $status_filter, 
                                      $priority_filter, $user_filter, $search_term);
    
    // Calculate statistics
    if (!empty($report_result)) {
        $statistics = [
            'total_requests' => count($report_result),
            'pending' => 0,
            'approved' => 0,
            'rejected' => 0,
            'completed' => 0,
            'total_quantity' => 0,
            'urgent_count' => 0,
            'high_count' => 0,
            'medium_count' => 0,
            'low_count' => 0,
            'unique_users' => 0,
            'unique_items' => 0
        ];
        
        $user_set = [];
        $item_set = [];
        
        foreach ($report_result as $row) {
            if (isset($statistics[$row['status']])) {
                $statistics[$row['status']]++;
            }
            $statistics['total_quantity'] += $row['quantity'];
            
            if ($row['priority'] === 'urgent') $statistics['urgent_count']++;
            elseif ($row['priority'] === 'high') $statistics['high_count']++;
            elseif ($row['priority'] === 'medium') $statistics['medium_count']++;
            elseif ($row['priority'] === 'low') $statistics['low_count']++;
            
            $user_set[$row['user_id']] = true;
            $item_set[$row['item_id']] = true;
        }
        
        $statistics['unique_users'] = count($user_set);
        $statistics['unique_items'] = count($item_set);
        $statistics['approval_rate'] = $statistics['total_requests'] > 0 ? 
            round(($statistics['approved'] + $statistics['completed']) / $statistics['total_requests'] * 100, 1) : 0;
    }
    
} catch (PDOException $e) {
    error_log("Request Report error: " . $e->getMessage());
    $error = "Unable to load report data. Please try again.";
}

/**
 * Get request report - FIXED VERSION
 */
function getRequestReport($pdo, $user_role, $user_id, $date_from, $date_to, $item_filter, 
                         $category_filter, $status_filter, $priority_filter, $user_filter, $search_term) {
    
    // Start with base query - FIXED to match your database structure
    $sql = "
        SELECT 
            r.id,
            r.reference,
            r.created_at,
            r.quantity,
            r.reason,
            r.priority,
            r.status,
            r.notes,
            r.needed_by,
            r.approved_at,
            i.id as item_id,
            i.name as item_name,
            i.sku,
            i.unit,
            i.location,
            c.name as category_name,
            c.color as category_color,
            u1.id as user_id,
            u1.username as requester_username,
            u1.full_name as requester_name,
            u2.full_name as approver_name,
            DATE_FORMAT(r.created_at, '%Y-%m-%d %H:%i') as request_datetime,
            DATE_FORMAT(r.approved_at, '%Y-%m-%d %H:%i') as approved_datetime,
            DATE_FORMAT(r.needed_by, '%Y-%m-%d') as needed_date_formatted
        FROM requests r
        JOIN items i ON r.item_id = i.id
        LEFT JOIN categories c ON i.category_id = c.id
        JOIN users u1 ON r.user_id = u1.id
        LEFT JOIN users u2 ON r.approved_by = u2.id
        WHERE DATE(r.created_at) >= :date_from 
        AND DATE(r.created_at) <= :date_to
    ";
    
    $params = [
        ':date_from' => $date_from,
        ':date_to' => $date_to
    ];
    
    // Add user-specific filtering (non-admins only see their own requests)
    if ($user_role !== 'admin') {
        $sql .= " AND r.user_id = :user_id";
        $params[':user_id'] = $user_id;
    }
    
    // Add item filter
    if (!empty($item_filter) && $item_filter !== 'all') {
        $sql .= " AND r.item_id = :item_id";
        $params[':item_id'] = $item_filter;
    }
    
    // Add category filter
    if (!empty($category_filter) && $category_filter !== 'all') {
        $sql .= " AND c.name = :category";
        $params[':category'] = $category_filter;
    }
    
    // Add status filter
    if (!empty($status_filter) && $status_filter !== 'all') {
        $sql .= " AND r.status = :status";
        $params[':status'] = $status_filter;
    }
    
    // Add priority filter
    if (!empty($priority_filter) && $priority_filter !== 'all') {
        $sql .= " AND r.priority = :priority";
        $params[':priority'] = $priority_filter;
    }
    
    // Add user filter (admin only)
    if ($user_role === 'admin' && !empty($user_filter) && $user_filter !== 'all') {
        $sql .= " AND r.user_id = :filter_user_id";
        $params[':filter_user_id'] = $user_filter;
    }
    
    // Add search term filter
    if (!empty($search_term)) {
        $sql .= " AND (r.reference LIKE :search OR 
                      i.name LIKE :search OR 
                      i.sku LIKE :search OR 
                      r.reason LIKE :search OR 
                      u1.full_name LIKE :search OR 
                      u2.full_name LIKE :search)";
        $params[':search'] = "%$search_term%";
    }
    
    $sql .= " ORDER BY r.created_at DESC";
    
    try {
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        error_log("Query error: " . $e->getMessage() . "\nSQL: " . $sql);
        return [];
    }
}

/**
 * Function to get category badge HTML
 */
function getCategoryBadge($category_name, $category_colors) {
    $category = $category_name ?: 'other';
    
    if (!isset($category_colors[$category])) {
        $category = 'other';
    }
    
    $color = $category_colors[$category];
    
    return sprintf(
        '<span class="inline-flex items-center px-3 py-1 rounded-full text-xs font-medium border" 
                style="background: %s; color: %s; border-color: %s">
            <i class="fas fa-tag mr-1.5"></i>
            %s
        </span>',
        $color['bg'],
        $color['text'],
        $color['border'],
        htmlspecialchars($color['name'])
    );
}

/**
 * Get status badge HTML
 */
function getStatusBadge($status) {
    $status_colors = [
        'pending' => ['bg' => 'rgba(251, 191, 36, 0.15)', 'text' => '#D97706', 'icon' => 'fa-clock'],
        'approved' => ['bg' => 'rgba(34, 197, 94, 0.15)', 'text' => '#16A34A', 'icon' => 'fa-check-circle'],
        'rejected' => ['bg' => 'rgba(239, 68, 68, 0.15)', 'text' => '#DC2626', 'icon' => 'fa-times-circle'],
        'completed' => ['bg' => 'rgba(59, 130, 246, 0.15)', 'text' => '#2563EB', 'icon' => 'fa-check-double'],
        'processing' => ['bg' => 'rgba(168, 85, 247, 0.15)', 'text' => '#7C3AED', 'icon' => 'fa-cogs']
    ];
    
    $status_key = strtolower($status);
    if (!isset($status_colors[$status_key])) {
        $status_key = 'pending';
    }
    
    $color = $status_colors[$status_key];
    
    return sprintf(
        '<span class="inline-flex items-center px-3 py-1 rounded-full text-xs font-medium" 
                style="background: %s; color: %s">
            <i class="fas %s mr-1.5"></i>
            %s
        </span>',
        $color['bg'],
        $color['text'],
        $color['icon'],
        ucfirst($status)
    );
}

/**
 * Get priority badge HTML
 */
function getPriorityBadge($priority) {
    $priority_colors = [
        'low' => ['bg' => 'rgba(34, 197, 94, 0.15)', 'text' => '#16A34A', 'icon' => 'fa-arrow-down'],
        'medium' => ['bg' => 'rgba(251, 191, 36, 0.15)', 'text' => '#D97706', 'icon' => 'fa-minus'],
        'high' => ['bg' => 'rgba(249, 115, 22, 0.15)', 'text' => '#EA580C', 'icon' => 'fa-arrow-up'],
        'urgent' => ['bg' => 'rgba(239, 68, 68, 0.15)', 'text' => '#DC2626', 'icon' => 'fa-exclamation-triangle']
    ];
    
    $priority_key = strtolower($priority);
    if (!isset($priority_colors[$priority_key])) {
        $priority_key = 'medium';
    }
    
    $color = $priority_colors[$priority_key];
    
    return sprintf(
        '<span class="inline-flex items-center px-3 py-1 rounded-full text-xs font-medium" 
                style="background: %s; color: %s">
            <i class="fas %s mr-1.5"></i>
            %s
        </span>',
        $color['bg'],
        $color['text'],
        $color['icon'],
        ucfirst($priority)
    );
}

/**
 * Convert hex color to rgba
 */
function hexToRgba($hex, $alpha = 1) {
    $hex = str_replace('#', '', $hex);
    if (strlen($hex) == 3) {
        $r = hexdec(substr($hex,0,1).substr($hex,0,1));
        $g = hexdec(substr($hex,1,1).substr($hex,1,1));
        $b = hexdec(substr($hex,2,1).substr($hex,2,1));
    } else {
        $r = hexdec(substr($hex,0,2));
        $g = hexdec(substr($hex,2,2));
        $b = hexdec(substr($hex,4,2));
    }
    return "rgba($r, $g, $b, $alpha)";
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Request Report - Office Inventory System</title>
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

        .filters-card, .table-container, .chart-container {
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

        .btn-success {
            background: var(--success);
            color: white;
        }

        .btn-success:hover {
            background: #3cb0d6;
            transform: translateY(-2px);
            box-shadow: 0 6px 20px rgba(76, 201, 240, 0.3);
        }

        .btn-sm {
            padding: 0.5rem 1rem;
            font-size: 0.85rem;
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
        .status-completed { background: rgba(59, 130, 246, 0.1); color: #2563EB; }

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

        /* Print styles */
        @media print {
            .no-print {
                display: none !important;
            }
            
            body {
                background: white !important;
                font-size: 12px !important;
            }
            
            .shadow-xl {
                box-shadow: none !important;
            }
            
            .bg-white {
                background: white !important;
            }
            
            .filters-card {
                display: none !important;
            }
            
            .table {
                font-size: 10px !important;
            }
            
            th, td {
                padding: 4px 8px !important;
            }
        }

        /* Category color preview */
        .category-color-preview {
            width: 16px;
            height: 16px;
            border-radius: 4px;
            display: inline-block;
            margin-right: 8px;
            border: 1px solid #e5e7eb;
        }

        /* Animations */
        .fade-in {
            animation: fadeIn 0.5s ease-in;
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
    <!-- Navigation Header - Synchronized with Dashboard -->
    <div class="header">
        <div class="header-left">
            <h1><i class="fas fa-chart-bar"></i> Request Reports</h1>
            <div class="user-info">
                <i class="fas fa-user-circle"></i>
                Welcome, <strong><?php echo htmlspecialchars($full_name); ?></strong> 
                • <?php echo htmlspecialchars(ucfirst($user_role)); ?> 
                • <?php echo date('l, F j, Y'); ?>
            </div>
        </div>
        <div class="nav-menu">
            <a href="dashboard.php" class="nav-link"><i class="fas fa-tachometer-alt"></i> Dashboard</a>
            <a href="request.php" class="nav-link"><i class="fas fa-hand-paper"></i> Request</a>
            <a href="reports.php" class="nav-link active"><i class="fas fa-file"></i> Report</a>
            <?php if ($user_role === 'admin'): ?>
            <a href="items.php" class="nav-link"><i class="fas fa-box"></i> Manage Items</a>
            <?php endif; ?>
            <a href="logout.php" class="logout-btn"><i class="fas fa-sign-out-alt"></i> Logout</a>
        </div>
    </div>

    <div class="container">
        <!-- Welcome Section -->
        <div class="welcome-section">
            <h2 id="dynamic-greeting">Request Analysis Report <i class="fas fa-chart-line"></i></h2>
            <p>Comprehensive view and analysis of item requests with filtering and export options.</p>
            <div class="malaysia-time-display">
                <i class="fas fa-globe-asia"></i>
                <span id="malaysia-time"><?php echo date('h:i:s A'); ?></span>
                <span class="timezone-label">MYT</span>
                <span class="live-indicator"></span>
            </div>
        </div>

        <?php if ($error): ?>
            <div style="background: rgba(230, 57, 70, 0.1); border-left: 4px solid var(--danger); padding: 1rem; border-radius: 8px; margin-bottom: 1.5rem;">
                <div style="display: flex; align-items: center; gap: 0.5rem; color: var(--danger);">
                    <i class="fas fa-exclamation-triangle"></i>
                    <span><?php echo htmlspecialchars($error); ?></span>
                </div>
            </div>
        <?php endif; ?>

        <!-- Filter Section -->
        <div class="filters-card no-print">
            <h3 class="card-title"><i class="fas fa-filter"></i> Filter Report Data</h3>
            <form method="GET" action="">
                <div class="filters-grid">
                    <div class="form-group">
                        <label for="date_from"><i class="fas fa-calendar-alt"></i> Date Range</label>
                        <div style="display: flex; gap: 0.5rem;">
                            <input type="date" id="date_from" name="date_from" class="form-control" 
                                   value="<?php echo htmlspecialchars($date_from); ?>" placeholder="From">
                            <input type="date" id="date_to" name="date_to" class="form-control" 
                                   value="<?php echo htmlspecialchars($date_to); ?>" placeholder="To">
                        </div>
                    </div>
                    
                    <div class="form-group">
                        <label for="item"><i class="fas fa-box"></i> Item</label>
                        <select id="item" name="item" class="form-control">
                            <option value="all">All Items</option>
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
                            <option value="all">All Categories</option>
                            <?php foreach ($db_categories as $cat): ?>
                                <option value="<?php echo htmlspecialchars($cat['name']); ?>" 
                                        <?php echo $category_filter == $cat['name'] ? 'selected' : ''; ?>>
                                    <span class="category-color-preview" style="background-color: <?php echo $cat['color']; ?>"></span>
                                    <?php echo htmlspecialchars($cat['name']); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    
                    <div class="form-group">
                        <label><i class="fas fa-filter"></i> Status & Priority</label>
                        <div style="display: flex; gap: 0.5rem;">
                            <select name="status" class="form-control">
                                <option value="all">All Status</option>
                                <option value="pending" <?php echo $status_filter === 'pending' ? 'selected' : ''; ?>>Pending</option>
                                <option value="approved" <?php echo $status_filter === 'approved' ? 'selected' : ''; ?>>Approved</option>
                                <option value="rejected" <?php echo $status_filter === 'rejected' ? 'selected' : ''; ?>>Rejected</option>
                                <option value="completed" <?php echo $status_filter === 'completed' ? 'selected' : ''; ?>>Completed</option>
                            </select>
                            <select name="priority" class="form-control">
                                <option value="all">All Priority</option>
                                <option value="low" <?php echo $priority_filter === 'low' ? 'selected' : ''; ?>>Low</option>
                                <option value="medium" <?php echo $priority_filter === 'medium' ? 'selected' : ''; ?>>Medium</option>
                                <option value="high" <?php echo $priority_filter === 'high' ? 'selected' : ''; ?>>High</option>
                                <option value="urgent" <?php echo $priority_filter === 'urgent' ? 'selected' : ''; ?>>Urgent</option>
                            </select>
                        </div>
                    </div>
                    
                    <?php if ($user_role === 'admin'): ?>
                    <div class="form-group">
                        <label for="user"><i class="fas fa-user"></i> Requester</label>
                        <select id="user" name="user" class="form-control">
                            <option value="all">All Users</option>
                            <?php foreach ($users as $user): ?>
                                <option value="<?php echo $user['id']; ?>" 
                                    <?php echo $user_filter == $user['id'] ? 'selected' : ''; ?>>
                                    <?php echo htmlspecialchars($user['full_name']); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <?php endif; ?>
                    
                    <div class="form-group">
                        <label for="search"><i class="fas fa-search"></i> Search</label>
                        <div style="position: relative;">
                            <input type="text" id="search" name="search" class="form-control" 
                                   placeholder="Search requests..." 
                                   value="<?php echo htmlspecialchars($search_term); ?>">
                            <i class="fas fa-search" style="position: absolute; right: 15px; top: 50%; transform: translateY(-50%); color: var(--gray);"></i>
                        </div>
                    </div>
                    
                    <div class="form-group" style="grid-column: 1 / -1; display: flex; gap: 0.5rem; margin-top: 0.5rem; justify-content: flex-end;">
                        <button type="submit" class="btn btn-primary">
                            <i class="fas fa-filter"></i> Apply Filters
                        </button>
                        
                        <a href="reports.php" class="btn btn-secondary">
                            <i class="fas fa-times"></i> Clear All
                        </a>
                        
                        <button type="button" onclick="window.print()" class="btn btn-success">
                            <i class="fas fa-print"></i> Print Report
                        </button>
                    </div>
                </div>
            </form>
        </div>

        <!-- Statistics Cards -->
        <?php if (!empty($report_result)): ?>
        <div class="stats-grid">
            <div class="stat-card primary">
                <div class="stat-header">
                    <div class="stat-icon"><i class="fas fa-file-alt"></i></div>
                    <div class="badge badge-primary">Total Requests</div>
                </div>
                <div class="stat-content">
                    <h3>Requests Found</h3>
                    <div class="stat-number"><?php echo $statistics['total_requests']; ?></div>
                    <div class="stat-description">
                        <div style="display: flex; align-items: center; gap: 1rem; margin-top: 0.5rem;">
                            <span style="font-size: 0.85rem; color: var(--gray);">
                                <i class="fas fa-cube"></i> <?php echo $statistics['unique_items']; ?> items
                            </span>
                            <span style="font-size: 0.85rem; color: var(--gray);">
                                <i class="fas fa-users"></i> <?php echo $statistics['unique_users']; ?> users
                            </span>
                        </div>
                    </div>
                </div>
            </div>
            
            <div class="stat-card success">
                <div class="stat-header">
                    <div class="stat-icon"><i class="fas fa-chart-line"></i></div>
                    <div class="badge badge-success">Approval Rate</div>
                </div>
                <div class="stat-content">
                    <h3>Approval Statistics</h3>
                    <div class="stat-number"><?php echo $statistics['approval_rate']; ?>%</div>
                    <div class="stat-description">
                        <div style="display: flex; gap: 0.5rem; margin-top: 0.5rem;">
                            <span class="badge badge-success" style="font-size: 0.75rem;">
                                <i class="fas fa-check"></i> <?php echo $statistics['approved']; ?> approved
                            </span>
                            <span class="badge badge-warning" style="font-size: 0.75rem;">
                                <i class="fas fa-clock"></i> <?php echo $statistics['pending']; ?> pending
                            </span>
                        </div>
                    </div>
                </div>
            </div>
            
            <div class="stat-card warning">
                <div class="stat-header">
                    <div class="stat-icon"><i class="fas fa-balance-scale"></i></div>
                    <div class="badge badge-warning">Total Quantity</div>
                </div>
                <div class="stat-content">
                    <h3>Items Requested</h3>
                    <div class="stat-number"><?php echo $statistics['total_quantity']; ?></div>
                    <div class="stat-description">
                        <div style="display: flex; gap: 0.5rem; margin-top: 0.5rem;">
                            <span class="badge badge-danger" style="font-size: 0.75rem;">
                                <i class="fas fa-exclamation-triangle"></i> <?php echo $statistics['urgent_count']; ?> urgent
                            </span>
                            <span class="badge badge-warning" style="font-size: 0.75rem;">
                                <i class="fas fa-arrow-up"></i> <?php echo $statistics['high_count']; ?> high
                            </span>
                        </div>
                    </div>
                </div>
            </div>
            
            <div class="stat-card info">
                <div class="stat-header">
                    <div class="stat-icon"><i class="fas fa-calendar-alt"></i></div>
                    <div class="badge badge-info">Date Range</div>
                </div>
                <div class="stat-content">
                    <h3>Report Period</h3>
                    <div style="font-size: 1.2rem; font-weight: 600; color: var(--info); margin-bottom: 0.5rem;">
                        <?php echo date('M d, Y', strtotime($date_from)); ?> to <?php echo date('M d, Y', strtotime($date_to)); ?>
                    </div>
                    <div class="stat-description">
                        <span style="font-size: 0.85rem; color: var(--gray);">
                            <i class="fas fa-calendar"></i> <?php echo round((strtotime($date_to) - strtotime($date_from)) / (60 * 60 * 24)); ?> days
                        </span>
                    </div>
                </div>
            </div>
        </div>
        <?php endif; ?>

        <!-- Report Content -->
        <div class="table-container fade-in">
            <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 1.5rem;">
                <h3 class="card-title" style="margin-bottom: 0;">
                    <i class="fas fa-table"></i> Request Details
                </h3>
                <div style="display: flex; gap: 0.5rem;">
                    <span class="badge badge-primary">
                        Generated: <?php echo date('F j, Y \a\t g:i A'); ?>
                    </span>
                    <?php if ($user_role !== 'admin'): ?>
                        <span class="badge badge-info">
                            <i class="fas fa-user-check"></i> Your Requests Only
                        </span>
                    <?php endif; ?>
                    <?php if (!empty($report_result)): ?>
                        <button onclick="exportToCSV()" class="btn btn-sm btn-success" style="margin-left: 0.5rem;">
                            <i class="fas fa-download"></i> Export CSV
                        </button>
                    <?php endif; ?>
                </div>
            </div>

            <?php if (empty($report_result)): ?>
                <div class="empty-state">
                    <i class="fas fa-inbox"></i>
                    <h3 style="font-size: 1.2rem; color: var(--dark);">No Request Data Available</h3>
                    <p>No request records match your current filters.</p>
                    <?php if (!empty($date_from) || !empty($date_to) || !empty($item_filter) || !empty($status_filter)): ?>
                    <a href="reports.php" class="btn btn-primary">
                        <i class="fas fa-times"></i> Clear Filters
                    </a>
                    <?php endif; ?>
                </div>
            <?php else: ?>
                <div style="overflow-x: auto;">
                    <table class="table">
                        <thead>
                            <tr>
                                <th>Reference</th>
                                <th>Requester</th>
                                <th>Item Details</th>
                                <th>Quantity</th>
                                <th>Priority</th>
                                <th>Status</th>
                                <th>Dates</th>
                                <th>Notes & Approver</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($report_result as $row): 
                                $category_color = $row['category_color'] ?? '#6B7280';
                            ?>
                                <tr style="border-left: 4px solid <?php echo $category_color; ?>; transition: var(--transition);">
                                    <!-- Reference -->
                                    <td>
                                        <div style="font-family: monospace; font-weight: 600; font-size: 0.95rem; color: var(--dark);">
                                            <?php echo htmlspecialchars($row['reference']); ?>
                                        </div>
                                        <div style="font-size: 0.85rem; color: var(--gray); margin-top: 0.25rem;">
                                            <?php echo date('M d, Y', strtotime($row['created_at'])); ?>
                                        </div>
                                    </td>
                                    
                                    <!-- Requester -->
                                    <td>
                                        <div style="font-weight: 500; color: var(--dark);"><?php echo htmlspecialchars($row['requester_name']); ?></div>
                                        <div style="font-size: 0.85rem; color: var(--gray);">@<?php echo htmlspecialchars($row['requester_username']); ?></div>
                                    </td>
                                    
                                    <!-- Item & Category -->
                                    <td>
                                        <div style="font-weight: 500; color: var(--dark);"><?php echo htmlspecialchars($row['item_name']); ?></div>
                                        <div style="font-size: 0.85rem; color: var(--gray); margin-bottom: 0.5rem;">
                                            SKU: <?php echo htmlspecialchars($row['sku']); ?>
                                        </div>
                                        <?php echo getCategoryBadge($row['category_name'], $category_colors); ?>
                                    </td>
                                    
                                    <!-- Quantity -->
                                    <td>
                                        <div style="font-size: 1.1rem; font-weight: 600; color: var(--dark);">
                                            <?php echo $row['quantity']; ?> <?php echo htmlspecialchars($row['unit']); ?>
                                        </div>
                                        <div style="font-size: 0.85rem; color: var(--gray); margin-top: 0.25rem; max-width: 150px;">
                                            <?php echo htmlspecialchars(substr($row['reason'], 0, 50)); ?><?php echo strlen($row['reason']) > 50 ? '...' : ''; ?>
                                        </div>
                                    </td>
                                    
                                    <!-- Priority -->
                                    <td>
                                        <?php echo getPriorityBadge($row['priority']); ?>
                                        <?php if ($row['needed_date_formatted']): ?>
                                            <div style="font-size: 0.85rem; color: var(--gray); margin-top: 0.5rem;">
                                                <i class="fas fa-calendar-day"></i> <?php echo $row['needed_date_formatted']; ?>
                                            </div>
                                        <?php endif; ?>
                                    </td>
                                    
                                    <!-- Status -->
                                    <td>
                                        <?php echo getStatusBadge($row['status']); ?>
                                        <?php if ($row['status'] === 'approved' && $row['approved_datetime']): ?>
                                            <div style="font-size: 0.85rem; color: var(--success); margin-top: 0.5rem;">
                                                <i class="fas fa-clock"></i> <?php echo date('M d, Y', strtotime($row['approved_at'])); ?>
                                            </div>
                                        <?php endif; ?>
                                    </td>
                                    
                                    <!-- Dates -->
                                    <td>
                                        <div style="font-size: 0.9rem;">
                                            <div style="color: var(--dark); margin-bottom: 0.25rem;">
                                                <i class="fas fa-paper-plane" style="color: var(--primary);"></i>
                                                Requested: <?php echo date('M d', strtotime($row['created_at'])); ?>
                                            </div>
                                            <?php if ($row['approved_at']): ?>
                                            <div style="color: var(--success);">
                                                <i class="fas fa-check" style="color: var(--success);"></i>
                                                Approved: <?php echo date('M d', strtotime($row['approved_at'])); ?>
                                            </div>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                    
                                    <!-- Notes and Approver -->
                                    <td>
                                        <?php if (!empty($row['notes'])): ?>
                                            <div style="font-size: 0.85rem; color: var(--gray); margin-bottom: 0.5rem; max-width: 200px;">
                                                <?php echo htmlspecialchars(substr($row['notes'], 0, 60)); ?><?php echo strlen($row['notes']) > 60 ? '...' : ''; ?>
                                            </div>
                                        <?php endif; ?>
                                        <?php if ($row['approver_name']): ?>
                                            <div style="font-size: 0.8rem; color: var(--gray);">
                                                Approved by: <?php echo htmlspecialchars($row['approver_name']); ?>
                                            </div>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                
                <!-- Report Summary -->
                <div style="padding: 1.5rem; background: var(--light); border-top: 1px solid rgba(0,0,0,0.1); border-radius: 0 0 var(--border-radius) var(--border-radius);">
                    <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 1rem;">
                        <div style="font-size: 0.95rem; color: var(--dark);">
                            <span style="font-weight: 600;">Report Summary:</span>
                            <span style="margin-left: 0.5rem;"><?php echo $statistics['total_requests']; ?> total requests</span>
                            <span style="margin: 0 0.5rem; color: var(--gray);">•</span>
                            <span style="color: var(--success);"><?php echo $statistics['approved']; ?> approved</span>
                            <span style="margin: 0 0.5rem; color: var(--gray);">•</span>
                            <span style="color: var(--warning);"><?php echo $statistics['pending']; ?> pending</span>
                            <span style="margin: 0 0.5rem; color: var(--gray);">•</span>
                            <span style="color: var(--danger);"><?php echo $statistics['rejected']; ?> rejected</span>
                            <span style="margin: 0 0.5rem; color: var(--gray);">•</span>
                            <span style="color: #2563EB;"><?php echo $statistics['completed']; ?> completed</span>
                        </div>
                        <div style="font-size: 0.95rem; font-weight: 600; color: var(--dark);">
                            Total quantity requested: <span style="color: var(--warning);"><?php echo $statistics['total_quantity']; ?></span> units
                        </div>
                    </div>
                </div>
            <?php endif; ?>
        </div>

        <!-- Footer -->
        <footer style="text-align: center; padding: 1.5rem; color: var(--gray); font-size: 0.9rem; margin-top: 2rem;" class="no-print">
            <p>Office Inventory System &copy; <?php echo date('Y'); ?> - Request Report</p>
            <p style="font-size: 0.8rem; margin-top: 0.5rem;">Report generated at <?php echo date('g:i:s A'); ?></p>
        </footer>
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
            
            const greetingElement = document.getElementById('dynamic-greeting');
            if (greetingElement) {
                const currentHour = malaysiaTime.getHours();
                let greeting = 'Evening';
                if (currentHour < 12) greeting = 'Morning';
                else if (currentHour < 17) greeting = 'Afternoon';
                
                // Update greeting if you want dynamic greeting based on time
                // greetingElement.innerHTML = `Good ${greeting}, Request Analysis Report <i class="fas fa-chart-line"></i>`;
            }
        }

        // Update immediately and every second
        updateMalaysiaTime();
        setInterval(updateMalaysiaTime, 1000);

        // Initialize date inputs
        document.addEventListener('DOMContentLoaded', function() {
            const dateFrom = document.querySelector('input[name="date_from"]');
            const dateTo = document.querySelector('input[name="date_to"]');
            
            if (dateFrom && !dateFrom.value) {
                const thirtyDaysAgo = new Date();
                thirtyDaysAgo.setDate(thirtyDaysAgo.getDate() - 30);
                dateFrom.value = thirtyDaysAgo.toISOString().split('T')[0];
            }
            
            if (dateTo && !dateTo.value) {
                dateTo.value = new Date().toISOString().split('T')[0];
            }
            
            // Add smooth animations to cards
            const cards = document.querySelectorAll('.stat-card, .filters-card, .table-container');
            cards.forEach((card, index) => {
                card.style.opacity = '0';
                card.style.transform = 'translateY(20px)';
                
                setTimeout(() => {
                    card.style.transition = 'all 0.5s ease';
                    card.style.opacity = '1';
                    card.style.transform = 'translateY(0)';
                }, index * 100);
            });
            
            // Add hover effects to table rows
            const tableRows = document.querySelectorAll('.table tbody tr');
            tableRows.forEach(row => {
                row.style.transition = 'all 0.3s ease';
                row.addEventListener('mouseenter', function() {
                    this.style.backgroundColor = 'rgba(0, 115, 255, 0.02)';
                });
                row.addEventListener('mouseleave', function() {
                    this.style.backgroundColor = '';
                });
            });
        });

        // Export to CSV function
        function exportToCSV() {
            let csv = 'Request Report\n';
            csv += 'Generated on,' + new Date().toLocaleString() + '\n';
            csv += 'Date Range,' + document.querySelector('input[name="date_from"]').value + ' to ' + document.querySelector('input[name="date_to"]').value + '\n\n';
            
            // Headers
            csv += 'Reference,Request Date,Requester,Item,SKU,Category,Quantity,Unit,Priority,Status,Reason,Needed By,Approved By,Approval Date,Notes\n';
            
            // Data rows
            const rows = document.querySelectorAll('.table tbody tr');
            rows.forEach(row => {
                const cells = row.querySelectorAll('td');
                const rowData = Array.from(cells).map(cell => {
                    let text = cell.textContent.trim();
                    // Remove icons and extra whitespace
                    text = text.replace(/\n/g, ' ').replace(/\s+/g, ' ').trim();
                    // Wrap in quotes if contains comma
                    if (text.includes(',')) {
                        text = '"' + text + '"';
                    }
                    return text;
                });
                
                // Join cells with commas
                csv += rowData.join(',') + '\n';
            });
            
            // Create download link
            const blob = new Blob([csv], { type: 'text/csv;charset=utf-8;' });
            const url = window.URL.createObjectURL(blob);
            const a = document.createElement('a');
            a.href = url;
            a.download = 'request_report_' + new Date().toISOString().slice(0, 10) + '.csv';
            document.body.appendChild(a);
            a.click();
            document.body.removeChild(a);
            window.URL.revokeObjectURL(url);
        }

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

        // Update time when user returns to tab
        document.addEventListener('visibilitychange', function() {
            if (!document.hidden) {
                updateMalaysiaTime();
            }
        });
    </script>
</body>
</html>