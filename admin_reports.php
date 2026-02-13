<?php
session_start();
require_once 'config/database.php';

// Set Malaysia timezone
date_default_timezone_set('Asia/Kuala_Lumpur');

// Check if user is logged in and is admin
if (!isset($_SESSION['logged_in']) || $_SESSION['logged_in'] !== true || $_SESSION['role'] !== 'admin') {
    header('Location: login.php');
    exit();
}

$user_role = $_SESSION['role'];
$full_name = $_SESSION['full_name'];
$current_user_id = $_SESSION['user_id'] ?? null;

// --- REPORT FILTERS ---
$report_type = isset($_GET['report']) ? $_GET['report'] : 'stock';
$transaction_type = isset($_GET['type']) ? $_GET['type'] : '';
$date_from = isset($_GET['date_from']) ? $_GET['date_from'] : '';
$date_to = isset($_GET['date_to']) ? $_GET['date_to'] : '';
$item_filter = isset($_GET['item']) ? $_GET['item'] : '';
$category_filter = isset($_GET['category']) ? $_GET['category'] : '';
$search_term = isset($_GET['search']) ? $_GET['search'] : '';

// --- ENHANCED REPORT FUNCTIONS FOR ADMIN ---

/**
 * Fetches current inventory levels with enhanced admin data
 */
function getAdminCurrentStockReport($pdo, $search_term = '', $item_filter = '', $category_filter = '') {
    $sql = "
    SELECT
        i.id,
        i.sku,
        i.name AS item_name,
        c.name AS category_name,
        c.color AS category_color,
        i.unit,
        i.location,
        i.reorder_level,
        (
            COALESCE(SUM(CASE WHEN st.type = 'IN' THEN st.qty ELSE 0 END), 0) -
            COALESCE(SUM(CASE WHEN st.type = 'OUT' THEN st.qty ELSE 0 END), 0)
        ) AS current_stock,
        COUNT(DISTINCT st.id) AS total_transactions,
        MAX(st.trans_date) AS last_transaction_date
    FROM
        items i
    LEFT JOIN stock_transactions st ON i.id = st.item_id
    LEFT JOIN categories c ON i.category_id = c.id
    ";
    
    $conditions = [];
    $params = [];
    
    if (!empty($search_term)) {
        $conditions[] = "(i.name LIKE :search OR i.sku LIKE :search OR c.name LIKE :search)";
        $params[':search'] = "%$search_term%";
    }
    
    if (!empty($item_filter)) {
        $conditions[] = "i.id = :item_id";
        $params[':item_id'] = $item_filter;
    }
    
    if (!empty($category_filter)) {
        $conditions[] = "c.id = :category_id";
        $params[':category_id'] = $category_filter;
    }
    
    if (!empty($conditions)) {
        $sql .= " WHERE " . implode(" AND ", $conditions);
    }
    
    $sql .= "
    GROUP BY
        i.id, i.sku, i.name, c.name, c.color, i.unit, i.location, i.reorder_level
    ORDER BY
        c.name, i.name;
    ";
    
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Fetches enhanced transaction history for admin
 */
function getAdminTransactionReport($pdo, $transaction_type = '', $date_from = '', $date_to = '', 
                                 $item_filter = '', $category_filter = '', $search_term = '') {
    $sql = "
    SELECT
        st.id,
        st.trans_date,
        st.type,
        st.qty,
        st.reference,
        st.notes,
        st.status,
        i.name AS item_name,
        i.sku,
        c.name AS category_name,
        c.color AS category_color,
        u.full_name AS performed_by,
        u.role AS user_role,
        s.name AS supplier_name,
        a.full_name AS approved_by_name,
        st.approved_at,
        st.reject_reason
    FROM
        stock_transactions st
    JOIN items i ON st.item_id = i.id
    LEFT JOIN categories c ON i.category_id = c.id
    LEFT JOIN users u ON st.user_id = u.id
    LEFT JOIN suppliers s ON st.supplier_id = s.id
    LEFT JOIN users a ON st.approved_by = a.id
    ";
    
    $conditions = [];
    $params = [];
    
    // Admin sees all transactions - no user filtering
    // Transaction type filter
    if (!empty($transaction_type) && in_array($transaction_type, ['IN', 'OUT'])) {
        $conditions[] = "st.type = :type";
        $params[':type'] = $transaction_type;
    }
    
    // Date range filter
    if (!empty($date_from)) {
        $conditions[] = "DATE(st.trans_date) >= :date_from";
        $params[':date_from'] = $date_from;
    }
    
    if (!empty($date_to)) {
        $conditions[] = "DATE(st.trans_date) <= :date_to";
        $params[':date_to'] = $date_to;
    }
    
    // Item filter
    if (!empty($item_filter)) {
        $conditions[] = "st.item_id = :item_id";
        $params[':item_id'] = $item_filter;
    }
    
    // Category filter
    if (!empty($category_filter)) {
        $conditions[] = "c.id = :category_id";
        $params[':category_id'] = $category_filter;
    }
    
    // Search term filter
    if (!empty($search_term)) {
        $conditions[] = "(i.name LIKE :search OR st.reference LIKE :search OR 
                         st.notes LIKE :search OR i.sku LIKE :search OR 
                         u.full_name LIKE :search OR s.name LIKE :search)";
        $params[':search'] = "%$search_term%";
    }
    
    if (!empty($conditions)) {
        $sql .= " WHERE " . implode(" AND ", $conditions);
    }
    
    $sql .= " ORDER BY st.trans_date DESC, st.id DESC";
    
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Fetches approval-related reports (pending approvals)
 */
function getApprovalReport($pdo, $date_from = '', $date_to = '', $search_term = '') {
    $sql = "
    SELECT
        r.id,
        r.reference,
        r.created_at,
        r.quantity,
        r.reason,
        r.priority,
        r.status,
        r.needed_by,
        i.name AS item_name,
        i.sku,
        c.name AS category_name,
        c.color AS category_color,
        u.full_name AS requested_by,
        u.role AS requester_role,
        a.full_name AS approved_by_name,
        r.approved_at,
        r.notes AS request_notes
    FROM
        requests r
    JOIN items i ON r.item_id = i.id
    LEFT JOIN categories c ON i.category_id = c.id
    LEFT JOIN users u ON r.user_id = u.id
    LEFT JOIN users a ON r.approved_by = a.id
    ";
    
    $conditions = [];
    $params = [];
    
    $conditions[] = "r.status IN ('pending', 'processing')";
    
    // Date range filter
    if (!empty($date_from)) {
        $conditions[] = "DATE(r.created_at) >= :date_from";
        $params[':date_from'] = $date_from;
    }
    
    if (!empty($date_to)) {
        $conditions[] = "DATE(r.created_at) <= :date_to";
        $params[':date_to'] = $date_to;
    }
    
    // Search term filter
    if (!empty($search_term)) {
        $conditions[] = "(i.name LIKE :search OR r.reference LIKE :search OR 
                         r.reason LIKE :search OR i.sku LIKE :search OR 
                         u.full_name LIKE :search)";
        $params[':search'] = "%$search_term%";
    }
    
    if (!empty($conditions)) {
        $sql .= " WHERE " . implode(" AND ", $conditions);
    }
    
    $sql .= " ORDER BY 
              CASE r.priority 
                WHEN 'urgent' THEN 1
                WHEN 'high' THEN 2
                WHEN 'medium' THEN 3
                WHEN 'low' THEN 4
              END,
              r.created_at DESC";
    
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

// Fetch data for filters
try {
    // Fetch items for filter dropdowns
    $stmt = $pdo->query("SELECT id, name, sku FROM items ORDER BY name");
    $items = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    // Fetch categories for filter dropdowns
    $stmt = $pdo->query("SELECT id, name, color FROM categories ORDER BY name");
    $categories = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    // Determine which report to show
    $report_title = '';
    $report_result = [];
    
    switch ($report_type) {
        case 'transactions':
            $report_title = 'Stock Transaction History (Admin View)';
            $report_result = getAdminTransactionReport($pdo, $transaction_type, $date_from, $date_to, 
                                                       $item_filter, $category_filter, $search_term);
            break;
            
        case 'approvals':
            $report_title = 'Pending Approvals & Requests';
            $report_result = getApprovalReport($pdo, $date_from, $date_to, $search_term);
            break;
            
        case 'stock':
        default:
            $report_title = 'Current Inventory Levels';
            $report_result = getAdminCurrentStockReport($pdo, $search_term, $item_filter, $category_filter);
            break;
    }
    
    // Calculate statistics
    $stats = [
        'total_items' => 0,
        'low_stock_count' => 0,
        'out_of_stock_count' => 0,
        'total_transactions' => 0,
        'stock_in_total' => 0,
        'stock_out_total' => 0,
        'pending_approvals' => 0,
        'high_priority_requests' => 0
    ];
    
    if (!empty($report_result)) {
        if ($report_type === 'stock') {
            $stats['total_items'] = count($report_result);
            foreach ($report_result as $row) {
                $current_stock = (int)$row['current_stock'];
                $reorder_level = (int)$row['reorder_level'];
                
                if ($current_stock === 0) {
                    $stats['out_of_stock_count']++;
                } elseif ($current_stock <= $reorder_level && $reorder_level > 0) {
                    $stats['low_stock_count']++;
                }
            }
        } elseif ($report_type === 'transactions') {
            $stats['total_transactions'] = count($report_result);
            foreach ($report_result as $row) {
                if ($row['type'] === 'IN') {
                    $stats['stock_in_total'] += (int)$row['qty'];
                } else {
                    $stats['stock_out_total'] += (int)$row['qty'];
                }
            }
        } elseif ($report_type === 'approvals') {
            $stats['pending_approvals'] = count($report_result);
            foreach ($report_result as $row) {
                if (in_array($row['priority'], ['urgent', 'high'])) {
                    $stats['high_priority_requests']++;
                }
            }
        }
    }
    
} catch (PDOException $e) {
    error_log("Reports error: " . $e->getMessage());
    $error = "Unable to load report data: " . $e->getMessage();
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Admin Reports - <?php echo $report_title; ?></title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <!-- Chart.js for graphs -->
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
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

        /* Report Navigation */
        .report-nav {
            display: flex;
            gap: 0.5rem;
            margin-bottom: 2rem;
            flex-wrap: wrap;
        }

        .report-nav-btn {
            color: var(--gray);
            text-decoration: none;
            padding: 0.8rem 1.5rem;
            border-radius: var(--border-radius);
            transition: var(--transition);
            font-weight: 500;
            display: flex;
            align-items: center;
            gap: 0.5rem;
            background: white;
            border: 1px solid rgba(0,0,0,0.1);
            box-shadow: var(--shadow);
        }

        .report-nav-btn:hover {
            background: var(--primary-light);
            color: white;
            transform: translateY(-2px);
            box-shadow: 0 6px 20px rgba(242, 77, 77, 0.3);
        }

        .report-nav-btn.active {
            background: var(--primary);
            color: white;
            border-color: var(--primary);
            box-shadow: 0 6px 20px rgba(255, 0, 0, 0.3);
        }

        /* Filter Section */
        .filter-section {
            background: white;
            padding: 2rem;
            border-radius: var(--border-radius);
            box-shadow: var(--shadow);
            margin-bottom: 2rem;
            border: 1px solid rgba(0,0,0,0.03);
        }

        .filter-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(250px, 1fr));
            gap: 1.5rem;
            margin-bottom: 1.5rem;
        }

        .form-group {
            margin-bottom: 1rem;
        }

        .form-label {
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
            background: #3da8c9;
            transform: translateY(-2px);
            box-shadow: 0 6px 20px rgba(76, 201, 240, 0.3);
        }

        /* Statistics Cards */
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

        /* Report Table */
        .report-container {
            background: white;
            padding: 2rem;
            border-radius: var(--border-radius);
            box-shadow: var(--shadow);
            margin-bottom: 2rem;
            border: 1px solid rgba(0,0,0,0.03);
        }

        .report-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 1.5rem;
            padding-bottom: 1rem;
            border-bottom: 1px solid rgba(0,0,0,0.1);
        }

        .section-title {
            font-size: 1.5rem;
            font-weight: 600;
            color: var(--dark);
            display: flex;
            align-items: center;
            gap: 0.5rem;
        }

        .table-container {
            overflow-x: auto;
            border-radius: 8px;
            border: 1px solid rgba(0,0,0,0.1);
        }

        .report-table {
            width: 100%;
            border-collapse: collapse;
            min-width: 1000px;
        }

        .report-table th {
            background: var(--light);
            padding: 1rem;
            text-align: left;
            font-weight: 600;
            color: var(--dark);
            border-bottom: 2px solid rgba(0,0,0,0.1);
        }

        .report-table td {
            padding: 1rem;
            border-bottom: 1px solid rgba(0,0,0,0.05);
            vertical-align: top;
        }

        .report-table tr:hover {
            background: rgba(0,0,0,0.02);
        }

        .report-table tr:last-child td {
            border-bottom: none;
        }

        /* Category badges */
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
        .status-processing { background: rgba(67, 97, 238, 0.1); color: var(--secondary); }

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

        .stock-status {
            padding: 0.25rem 0.75rem;
            border-radius: 20px;
            font-size: 0.75rem;
            font-weight: 600;
        }

        .stock-available { background: rgba(76, 201, 240, 0.1); color: var(--success); }
        .stock-low { background: rgba(255, 193, 7, 0.1); color: #ffc107; }
        .stock-out { background: rgba(230, 57, 70, 0.1); color: var(--danger); }

        /* Active Filters */
        .active-filters {
            background: rgba(255, 0, 0, 0.05);
            border: 1px solid rgba(255, 0, 0, 0.1);
            border-radius: 8px;
            padding: 1rem;
            margin-top: 1rem;
        }

        .filter-tag {
            display: inline-flex;
            align-items: center;
            background: var(--primary);
            color: white;
            padding: 0.25rem 0.75rem;
            border-radius: 20px;
            font-size: 0.75rem;
            margin: 0.25rem;
        }

        .filter-tag i {
            margin-right: 0.25rem;
        }

        /* Empty State */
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

        /* ============ NEW PRINT STYLES ============ */
        /* Hide print-only elements on screen */
        .print-only {
            display: none;
        }

        @media print {
            /* Hide all non-print elements */
            .no-print,
            .header,
            .report-nav,
            .filter-section,
            .stats-grid,
            .btn,
            footer,
            .active-filters,
            .welcome-section {
                display: none !important;
            }

            /* Show print-only elements */
            .print-only {
                display: block !important;
            }

            /* Reset page layout */
            body {
                background: white !important;
                font-family: 'Times New Roman', Georgia, serif !important;
                font-size: 11pt !important;
                line-height: 1.4;
                color: black;
                margin: 0.5in;
                padding: 0;
            }

            .container {
                max-width: 100%;
                padding: 0;
                margin: 0;
            }

            /* Report container – remove shadows, borders, background */
            .report-container {
                box-shadow: none !important;
                border: none !important;
                background: white !important;
                padding: 0 !important;
                margin: 0 !important;
            }

            /* Print header – appears on every page */
            .print-report-header {
                position: running(header);
                width: 100%;
                border-bottom: 2px solid #000;
                padding-bottom: 10px;
                margin-bottom: 20px;
                display: flex;
                justify-content: space-between;
                align-items: flex-end;
            }
            .print-report-header .company {
                font-size: 18pt;
                font-weight: bold;
                letter-spacing: 1px;
            }
            .print-report-header .report-title {
                font-size: 14pt;
                font-weight: 600;
            }
            .print-report-header .meta {
                font-size: 10pt;
                color: #333;
            }

            /* Print footer – page numbers */
            @page {
                size: A4 portrait;
                margin: 0.8in 0.5in;
                @top-center {
                    content: element(header);
                }
                @bottom-center {
                    content: "Page " counter(page) " of " counter(pages);
                    font-size: 9pt;
                    color: #333;
                }
            }

            /* Force page break before major sections if needed */
            .page-break-before {
                page-break-before: always;
            }
            .page-break-after {
                page-break-after: always;
            }

            /* Table styles – clean, black & white, repeat header */
            .table-container {
                overflow: visible !important;
                border: none;
            }
            .report-table {
                width: 100%;
                border-collapse: collapse;
                border: 1px solid black;
                font-size: 10pt;
                page-break-inside: auto;
            }
            .report-table thead {
                display: table-header-group; /* repeat header on every page */
                background: #f0f0f0 !important;
                -webkit-print-color-adjust: exact;
                print-color-adjust: exact;
            }
            .report-table th {
                background: #e0e0e0 !important;
                color: black;
                font-weight: bold;
                border: 1px solid black;
                padding: 8px 5px;
                text-align: left;
            }
            .report-table td {
                border: 1px solid black;
                padding: 6px 5px;
                vertical-align: top;
                background: white !important;
                color: black;
            }
            .report-table tr {
                page-break-inside: avoid;
            }

            /* Remove all background colours, badges, shadows */
            .category-badge,
            .status-badge,
            .priority-badge,
            .stock-status {
                background: none !important;
                color: black !important;
                border: 1px solid black;
                padding: 2px 6px;
                border-radius: 0;
                font-weight: normal;
            }
            .badge i,
            .status-badge i {
                display: inline;
            }

            /* Print summary block – filter info, totals */
            .print-summary {
                border: 1px solid #ccc;
                padding: 15px;
                margin-bottom: 20px;
                background: #fafafa;
                font-size: 10pt;
            }
            .print-summary h4 {
                margin-top: 0;
                border-bottom: 1px solid #aaa;
                padding-bottom: 5px;
            }
            .print-summary-grid {
                display: grid;
                grid-template-columns: 1fr 1fr;
                gap: 10px 30px;
            }

            /* Adjust icons – replace with text or hide */
            i {
                display: inline;
                font-family: 'FontAwesome', sans-serif;
            }

            /* Totals row */
            .report-footer {
                margin-top: 20px;
                padding-top: 10px;
                border-top: 2px solid black;
                font-weight: bold;
            }
        }

        @keyframes pulse {
            0% { box-shadow: 0 0 0 0 rgba(247, 37, 133, 0.4); }
            70% { box-shadow: 0 0 0 10px rgba(247, 37, 133, 0); }
            100% { box-shadow: 0 0 0 0 rgba(247, 37, 133, 0); }
        }

        @keyframes fadeIn {
            from { opacity: 0; transform: translateY(10px); }
            to { opacity: 1; transform: translateY(0); }
        }

        .fade-in {
            animation: fadeIn 0.5s ease-in;
        }

        @media (max-width: 768px) {
            .header {
                flex-direction: column;
                gap: 1rem;
                text-align: center;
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
            
            .report-nav {
                flex-direction: column;
            }
            
            .filter-grid {
                grid-template-columns: 1fr;
            }
            
            .stats-grid {
                grid-template-columns: 1fr;
            }
        }

        @media (max-width: 480px) {
            .nav-link, .logout-btn {
                padding: 0.5rem 0.8rem;
                font-size: 0.9rem;
            }
            
            .report-nav-btn {
                padding: 0.6rem 1rem;
            }
            
            .btn {
                padding: 0.6rem 1rem;
            }
            
            .report-header {
                flex-direction: column;
                gap: 1rem;
                align-items: flex-start;
            }
        }
    </style>
</head>
<body>
    <!-- Header -->
    <div class="header no-print">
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
            <a href="admin_dashboard.php" class="nav-link"><i class="fas fa-tachometer-alt"></i> Dashboard</a>
            <a href="admin_stockin.php" class="nav-link"><i class="fas fa-arrow-down"></i> Stock In</a>
            <a href="admin_stockout.php" class="nav-link"><i class="fas fa-arrow-up"></i> Stock Out</a>
            <a href="items.php" class="nav-link"><i class="fas fa-box"></i> Items</a>
            <a href="approval.php" class="nav-link"><i class="fas fa-check"></i> Approval</a>
            <a href="suppliers.php" class="nav-link"><i class="fas fa-truck"></i> Suppliers</a>
            <a href="logout.php" class="logout-btn"><i class="fas fa-sign-out-alt"></i> Logout</a>
        </div>
    </div>

    <div class="container">
        <!-- ============ NEW PRINT HEADER (appears only when printing) ============ -->
        <div class="print-report-header print-only">
            <div>
                <div class="company">O.S.I.S – Office Inventory System</div>
                <div class="meta">Generated by: <?php echo htmlspecialchars($full_name); ?> (Admin)</div>
                <div class="meta">Date: <?php echo date('F j, Y'); ?> | Time: <?php echo date('g:i A'); ?></div>
            </div>
            <div>
                <div class="report-title"><?php echo $report_title; ?></div>
                <div class="meta">Report Type: <?php echo ucfirst($report_type); ?></div>
            </div>
        </div>

        <!-- ============ NEW PRINT SUMMARY (filters & statistics) ============ -->
        <div class="print-summary print-only">
            <h4><i class="fas fa-filter"></i> Report Criteria</h4>
            <div class="print-summary-grid">
                <div><strong>Date Range:</strong> 
                    <?php echo $date_from ? date('M d, Y', strtotime($date_from)) : 'All time'; ?> – 
                    <?php echo $date_to ? date('M d, Y', strtotime($date_to)) : 'Present'; ?>
                </div>
                <div><strong>Item:</strong> 
                    <?php 
                        if ($item_filter) {
                            foreach ($items as $it) {
                                if ($it['id'] == $item_filter) echo htmlspecialchars($it['name']);
                            }
                        } else { echo 'All'; }
                    ?>
                </div>
                <div><strong>Category:</strong> 
                    <?php 
                        if ($category_filter) {
                            foreach ($categories as $cat) {
                                if ($cat['id'] == $category_filter) echo htmlspecialchars($cat['name']);
                            }
                        } else { echo 'All'; }
                    ?>
                </div>
                <div><strong>Transaction Type:</strong> 
                    <?php echo $transaction_type ?: 'All'; ?>
                </div>
                <div><strong>Search:</strong> 
                    <?php echo $search_term ?: 'None'; ?>
                </div>
            </div>
            <hr style="margin: 15px 0; border: 0.5px solid #ccc;">
            <div style="display: flex; justify-content: space-between;">
                <span><strong>Records found:</strong> <?php echo count($report_result); ?></span>
                <?php if ($report_type === 'stock'): ?>
                    <span><strong>Low stock:</strong> <?php echo $stats['low_stock_count']; ?></span>
                    <span><strong>Out of stock:</strong> <?php echo $stats['out_of_stock_count']; ?></span>
                <?php elseif ($report_type === 'transactions'): ?>
                    <span><strong>Total IN:</strong> +<?php echo $stats['stock_in_total']; ?></span>
                    <span><strong>Total OUT:</strong> -<?php echo $stats['stock_out_total']; ?></span>
                    <span><strong>Net:</strong> <?php echo $stats['stock_in_total'] - $stats['stock_out_total']; ?></span>
                <?php elseif ($report_type === 'approvals'): ?>
                    <span><strong>Pending:</strong> <?php echo $stats['pending_approvals']; ?></span>
                    <span><strong>High priority:</strong> <?php echo $stats['high_priority_requests']; ?></span>
                <?php endif; ?>
            </div>
        </div>

        <!-- Welcome Section (screen only) -->
        <div class="welcome-section no-print">
            <h2 id="dynamic-greeting">Good <span id="time-of-day"><?php echo (date('H') < 12) ? 'Morning' : ((date('H') < 17) ? 'Afternoon' : 'Evening'); ?></span>, <?php echo htmlspecialchars(explode(' ', $full_name)[0]); ?>! <i class="fas fa-hand-wave"></i></h2>
            <p>Comprehensive reports and analytics for inventory management in Malaysia.</p>
            <div class="malaysia-time-display">
                <i class="fas fa-globe-asia"></i>
                <span id="malaysia-time"><?php echo date('h:i:s A'); ?></span>
                <span class="timezone-label">MYT</span>
                <span class="live-indicator"></span>
            </div>
        </div>

        <!-- Report Navigation (screen only) -->
        <div class="report-nav no-print">
            <a href="?report=stock" class="report-nav-btn <?php echo $report_type === 'stock' ? 'active' : ''; ?>">
                <i class="fas fa-boxes"></i> Inventory Status
            </a>
            <a href="?report=transactions" class="report-nav-btn <?php echo $report_type === 'transactions' ? 'active' : ''; ?>">
                <i class="fas fa-exchange-alt"></i> Transactions
            </a>
            <a href="?report=approvals" class="report-nav-btn <?php echo $report_type === 'approvals' ? 'active' : ''; ?>">
                <i class="fas fa-check-circle"></i> Pending Approvals
                <?php if ($stats['pending_approvals'] > 0): ?>
                    <span class="badge" style="background: var(--danger); color: white; padding: 0.1rem 0.4rem; border-radius: 10px; font-size: 0.7rem; margin-left: 0.5rem;">
                        <?php echo $stats['pending_approvals']; ?>
                    </span>
                <?php endif; ?>
            </a>
        </div>

        <!-- Filter Section (screen only) -->
        <div class="filter-section no-print">
            <div class="report-header">
                <h3 class="section-title"><i class="fas fa-filter"></i> Report Filters</h3>
                <div style="display: flex; gap: 0.5rem;">
                    <button type="button" onclick="window.print()" class="btn btn-secondary">
                        <i class="fas fa-print"></i> Print
                    </button>
                    <button type="button" onclick="downloadReport()" class="btn btn-success">
                        <i class="fas fa-download"></i> Export CSV
                    </button>
                </div>
            </div>
            
            <form method="GET" action="" class="filter-form">
                <input type="hidden" name="report" value="<?php echo $report_type; ?>">
                
                <div class="filter-grid">
                    <!-- Report Type -->
                    <div class="form-group">
                        <label class="form-label"><i class="fas fa-file-alt"></i> Report Type</label>
                        <select name="report" class="form-control" onchange="this.form.submit()">
                            <option value="stock" <?php echo $report_type === 'stock' ? 'selected' : ''; ?>>Inventory Status</option>
                            <option value="transactions" <?php echo $report_type === 'transactions' ? 'selected' : ''; ?>>Transaction History</option>
                            <option value="approvals" <?php echo $report_type === 'approvals' ? 'selected' : ''; ?>>Pending Approvals</option>
                        </select>
                    </div>
                    
                    <!-- Transaction Type Filter -->
                    <?php if ($report_type === 'transactions'): ?>
                    <div class="form-group">
                        <label class="form-label"><i class="fas fa-exchange-alt"></i> Type</label>
                        <select name="type" class="form-control">
                            <option value="">All Types</option>
                            <option value="IN" <?php echo $transaction_type === 'IN' ? 'selected' : ''; ?>>Stock In</option>
                            <option value="OUT" <?php echo $transaction_type === 'OUT' ? 'selected' : ''; ?>>Stock Out</option>
                        </select>
                    </div>
                    <?php endif; ?>
                    
                    <!-- Item Filter -->
                    <div class="form-group">
                        <label class="form-label"><i class="fas fa-box"></i> Item</label>
                        <select name="item" class="form-control">
                            <option value="">All Items</option>
                            <?php foreach ($items as $item): ?>
                                <option value="<?php echo $item['id']; ?>" 
                                    <?php echo $item_filter == $item['id'] ? 'selected' : ''; ?>>
                                    <?php echo htmlspecialchars($item['name']); ?> (<?php echo htmlspecialchars($item['sku']); ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    
                    <!-- Category Filter -->
                    <div class="form-group">
                        <label class="form-label"><i class="fas fa-tag"></i> Category</label>
                        <select name="category" class="form-control">
                            <option value="">All Categories</option>
                            <?php foreach ($categories as $category): ?>
                                <option value="<?php echo $category['id']; ?>" 
                                    <?php echo $category_filter == $category['id'] ? 'selected' : ''; ?>>
                                    <?php echo htmlspecialchars($category['name']); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    
                    <!-- Date Range -->
                    <div class="form-group">
                        <label class="form-label"><i class="fas fa-calendar-alt"></i> Date Range</label>
                        <div style="display: flex; gap: 0.5rem;">
                            <input type="date" name="date_from" value="<?php echo $date_from; ?>" 
                                   class="form-control" placeholder="From">
                            <input type="date" name="date_to" value="<?php echo $date_to; ?>" 
                                   class="form-control" placeholder="To">
                        </div>
                    </div>
                    
                    <!-- Search -->
                    <div class="form-group">
                        <label class="form-label"><i class="fas fa-search"></i> Search</label>
                        <input type="text" name="search" value="<?php echo htmlspecialchars($search_term); ?>" 
                               class="form-control" placeholder="Search...">
                    </div>
                </div>
                
                <div style="display: flex; gap: 0.5rem; margin-top: 1rem;">
                    <button type="submit" class="btn btn-primary">
                        <i class="fas fa-filter"></i> Apply Filters
                    </button>
                    <a href="admin_reports.php?report=<?php echo $report_type; ?>" class="btn btn-secondary">
                        <i class="fas fa-redo"></i> Reset
                    </a>
                </div>
                
                <!-- Active Filters Display -->
                <?php if ($transaction_type || $date_from || $date_to || $item_filter || $category_filter || $search_term): ?>
                <div class="active-filters">
                    <div style="display: flex; align-items: center; gap: 0.5rem; margin-bottom: 0.5rem;">
                        <i class="fas fa-filter" style="color: var(--primary);"></i>
                        <span style="font-weight: 600;">Active filters:</span>
                    </div>
                    <div style="display: flex; flex-wrap: wrap; gap: 0.25rem;">
                        <?php if ($transaction_type): ?>
                            <span class="filter-tag">
                                <i class="fas fa-exchange-alt"></i> Type: <?php echo $transaction_type; ?>
                            </span>
                        <?php endif; ?>
                        <?php if ($date_from || $date_to): ?>
                            <span class="filter-tag">
                                <i class="fas fa-calendar"></i> 
                                <?php echo $date_from ? date('M d, Y', strtotime($date_from)) : 'Start'; ?> - 
                                <?php echo $date_to ? date('M d, Y', strtotime($date_to)) : 'End'; ?>
                            </span>
                        <?php endif; ?>
                        <?php if ($item_filter): 
                            $item_name = '';
                            foreach ($items as $item) {
                                if ($item['id'] == $item_filter) {
                                    $item_name = $item['name'];
                                    break;
                                }
                            }
                        ?>
                            <span class="filter-tag">
                                <i class="fas fa-box"></i> Item: <?php echo htmlspecialchars($item_name); ?>
                            </span>
                        <?php endif; ?>
                        <?php if ($category_filter): 
                            $cat_name = '';
                            foreach ($categories as $cat) {
                                if ($cat['id'] == $category_filter) {
                                    $cat_name = $cat['name'];
                                    break;
                                }
                            }
                        ?>
                            <span class="filter-tag">
                                <i class="fas fa-tag"></i> Category: <?php echo htmlspecialchars($cat_name); ?>
                            </span>
                        <?php endif; ?>
                        <?php if ($search_term): ?>
                            <span class="filter-tag">
                                <i class="fas fa-search"></i> Search: "<?php echo htmlspecialchars($search_term); ?>"
                            </span>
                        <?php endif; ?>
                    </div>
                </div>
                <?php endif; ?>
            </form>
        </div>

        <!-- Statistics Cards (screen only) -->
        <?php if (!empty($report_result)): ?>
        <div class="stats-grid no-print fade-in">
            <?php if ($report_type === 'stock'): ?>
                <div class="stat-card total">
                    <div class="stat-header">
                        <div class="stat-icon"><i class="fas fa-boxes"></i></div>
                    </div>
                    <div class="stat-content">
                        <h3>Total Items</h3>
                        <div class="stat-number"><?php echo $stats['total_items']; ?></div>
                        <div class="stat-description">Active inventory items</div>
                    </div>
                </div>
                
                <div class="stat-card warning">
                    <div class="stat-header">
                        <div class="stat-icon"><i class="fas fa-exclamation-triangle"></i></div>
                    </div>
                    <div class="stat-content">
                        <h3>Low Stock</h3>
                        <div class="stat-number"><?php echo $stats['low_stock_count']; ?></div>
                        <div class="stat-description">Below reorder level</div>
                    </div>
                </div>
                
                <div class="stat-card danger">
                    <div class="stat-header">
                        <div class="stat-icon"><i class="fas fa-times-circle"></i></div>
                    </div>
                    <div class="stat-content">
                        <h3>Out of Stock</h3>
                        <div class="stat-number"><?php echo $stats['out_of_stock_count']; ?></div>
                        <div class="stat-description">Zero inventory items</div>
                    </div>
                </div>
                
                <div class="stat-card info">
                    <div class="stat-header">
                        <div class="stat-icon"><i class="fas fa-tags"></i></div>
                    </div>
                    <div class="stat-content">
                        <h3>Categories</h3>
                        <div class="stat-number"><?php echo count($categories); ?></div>
                        <div class="stat-description">Product categories</div>
                    </div>
                </div>
                
            <?php elseif ($report_type === 'transactions'): ?>
                <div class="stat-card total">
                    <div class="stat-header">
                        <div class="stat-icon"><i class="fas fa-exchange-alt"></i></div>
                    </div>
                    <div class="stat-content">
                        <h3>Total Transactions</h3>
                        <div class="stat-number"><?php echo $stats['total_transactions']; ?></div>
                        <div class="stat-description">All stock movements</div>
                    </div>
                </div>
                
                <div class="stat-card success">
                    <div class="stat-header">
                        <div class="stat-icon"><i class="fas fa-arrow-down"></i></div>
                    </div>
                    <div class="stat-content">
                        <h3>Stock In</h3>
                        <div class="stat-number">+<?php echo $stats['stock_in_total']; ?></div>
                        <div class="stat-description">Total units received</div>
                    </div>
                </div>
                
                <div class="stat-card danger">
                    <div class="stat-header">
                        <div class="stat-icon"><i class="fas fa-arrow-up"></i></div>
                    </div>
                    <div class="stat-content">
                        <h3>Stock Out</h3>
                        <div class="stat-number">-<?php echo $stats['stock_out_total']; ?></div>
                        <div class="stat-description">Total units issued</div>
                    </div>
                </div>
                
                <div class="stat-card info">
                    <div class="stat-header">
                        <div class="stat-icon"><i class="fas fa-balance-scale"></i></div>
                    </div>
                    <div class="stat-content">
                        <h3>Net Change</h3>
                        <div class="stat-number"><?php echo $stats['stock_in_total'] - $stats['stock_out_total']; ?></div>
                        <div class="stat-description">Overall inventory change</div>
                    </div>
                </div>
                
            <?php elseif ($report_type === 'approvals'): ?>
                <div class="stat-card warning">
                    <div class="stat-header">
                        <div class="stat-icon"><i class="fas fa-clock"></i></div>
                    </div>
                    <div class="stat-content">
                        <h3>Pending Approvals</h3>
                        <div class="stat-number"><?php echo $stats['pending_approvals']; ?></div>
                        <div class="stat-description">Awaiting approval</div>
                    </div>
                </div>
                
                <div class="stat-card danger">
                    <div class="stat-header">
                        <div class="stat-icon"><i class="fas fa-exclamation-circle"></i></div>
                    </div>
                    <div class="stat-content">
                        <h3>High Priority</h3>
                        <div class="stat-number"><?php echo $stats['high_priority_requests']; ?></div>
                        <div class="stat-description">Urgent/High priority</div>
                    </div>
                </div>
            <?php endif; ?>
        </div>
        <?php endif; ?>

        <!-- Report Content -->
        <div class="report-container fade-in">
            <div class="report-header">
                <h3 class="section-title">
                    <?php if ($report_type === 'stock'): ?>
                        <i class="fas fa-boxes"></i>
                    <?php elseif ($report_type === 'transactions'): ?>
                        <i class="fas fa-exchange-alt"></i>
                    <?php elseif ($report_type === 'approvals'): ?>
                        <i class="fas fa-check-circle"></i>
                    <?php endif; ?>
                    <?php echo $report_title; ?>
                </h3>
                <div style="display: flex; align-items: center; gap: 1rem;">
                    <span style="font-size: 0.9rem; color: var(--gray);">
                        <i class="fas fa-database"></i> <?php echo count($report_result); ?> records
                    </span>
                    <?php if (!empty($report_result)): ?>
                        <span style="font-size: 0.9rem; color: var(--gray);">
                            <i class="fas fa-clock"></i> Generated: <?php echo date('g:i A'); ?>
                        </span>
                    <?php endif; ?>
                </div>
            </div>

            <div class="table-container">
                <?php if (isset($error)): ?>
                    <!-- Error Message -->
                    <div class="empty-state">
                        <i class="fas fa-exclamation-triangle"></i>
                        <h3>Error Loading Report</h3>
                        <p><?php echo htmlspecialchars($error); ?></p>
                    </div>

                <?php elseif (empty($report_result)): ?>
                    <!-- No Data -->
                    <div class="empty-state">
                        <i class="fas fa-inbox"></i>
                        <h3>No Data Available</h3>
                        <p>No records found with the current filters.</p>
                        <a href="admin_reports.php?report=<?php echo $report_type; ?>" class="btn btn-primary">
                            <i class="fas fa-redo"></i> Clear Filters
                        </a>
                    </div>

                <?php elseif ($report_type === 'stock'): ?>
                    <!-- Inventory Status Report -->
                    <table class="report-table">
                        <thead>
                            <tr>
                                <th>Item Details</th>
                                <th>Category</th>
                                <th>Location</th>
                                <th style="text-align: center;">Current Stock</th>
                                <th style="text-align: center;">Reorder Level</th>
                                <th style="text-align: center;">Status</th>
                                <th style="text-align: center;">Last Activity</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($report_result as $row): ?>
                                <?php 
                                    $current_stock = (int)$row['current_stock'];
                                    $reorder_level = (int)$row['reorder_level'];
                                    $is_low = $current_stock <= $reorder_level && $reorder_level > 0;
                                    $is_out = $current_stock === 0;
                                    $category_color = $row['category_color'] ?? '#6b7280';
                                    
                                    if ($is_out) {
                                        $status_class = 'stock-out';
                                        $status_icon = 'fas fa-times-circle';
                                        $status_text = 'OUT OF STOCK';
                                    } else if ($is_low) {
                                        $status_class = 'stock-low';
                                        $status_icon = 'fas fa-exclamation-triangle';
                                        $status_text = 'LOW STOCK';
                                    } else {
                                        $status_class = 'stock-available';
                                        $status_icon = 'fas fa-check-circle';
                                        $status_text = 'IN STOCK';
                                    }
                                ?>
                                <tr>
                                    <td>
                                        <div style="display: flex; align-items: center; gap: 1rem;">
                                            <div style="width: 40px; height: 40px; background: rgba(255, 0, 0, 0.1); border-radius: 8px; display: flex; align-items: center; justify-content: center;">
                                                <i class="fas fa-box" style="color: var(--primary);"></i>
                                            </div>
                                            <div>
                                                <div style="font-weight: 600; color: var(--dark);"><?php echo htmlspecialchars($row['item_name']); ?></div>
                                                <div style="font-size: 0.85rem; color: var(--gray);">SKU: <?php echo htmlspecialchars($row['sku'] ?: 'N/A'); ?></div>
                                            </div>
                                        </div>
                                    </td>
                                    <td>
                                        <?php if ($row['category_name']): ?>
                                            <span class="category-badge" style="background: <?php echo $category_color; ?>20; color: <?php echo $category_color; ?>;">
                                                <?php echo htmlspecialchars($row['category_name']); ?>
                                            </span>
                                        <?php else: ?>
                                            <span style="color: var(--gray); font-size: 0.9rem;">Uncategorized</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <i class="fas fa-map-marker-alt" style="color: var(--gray); margin-right: 0.5rem;"></i>
                                        <?php echo htmlspecialchars($row['location'] ?: 'N/A'); ?>
                                    </td>
                                    <td style="text-align: center; font-weight: 600; font-size: 1.1rem; color: <?php echo $is_out ? 'var(--danger)' : ($is_low ? '#ffc107' : 'var(--success)'); ?>">
                                        <?php echo $current_stock; ?> <?php echo htmlspecialchars($row['unit']); ?>
                                    </td>
                                    <td style="text-align: center;">
                                        <span style="font-weight: 500;">
                                            <?php echo $reorder_level > 0 ? $reorder_level : '--'; ?>
                                        </span>
                                    </td>
                                    <td style="text-align: center;">
                                        <span class="status-badge <?php echo $status_class; ?>">
                                            <i class="<?php echo $status_icon; ?>"></i> <?php echo $status_text; ?>
                                        </span>
                                    </td>
                                    <td style="text-align: center; color: var(--gray); font-size: 0.9rem;">
                                        <?php if ($row['last_transaction_date']): ?>
                                            <?php echo date('M j, Y', strtotime($row['last_transaction_date'])); ?>
                                        <?php else: ?>
                                            <span style="color: var(--gray-light);">No activity</span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>

                <?php elseif ($report_type === 'transactions'): ?>
                    <!-- Transaction History Report -->
                    <table class="report-table">
                        <thead>
                            <tr>
                                <th>Date/Time</th>
                                <th>Item & Category</th>
                                <th style="text-align: center;">Type</th>
                                <th style="text-align: center;">Quantity</th>
                                <th>Reference</th>
                                <th>Performed By</th>
                                <th>Status</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($report_result as $row): ?>
                                <?php
                                    $is_in = $row['type'] === 'IN';
                                    $type_class = $is_in ? 'bg-green-100 text-green-800' : 'bg-blue-100 text-blue-800';
                                    $type_icon = $is_in ? 'fas fa-arrow-down' : 'fas fa-arrow-up';
                                    $category_color = $row['category_color'] ?? '#6b7280';
                                    
                                    // Status badge
                                    if ($row['status'] === 'approved') {
                                        $status_class = 'status-approved';
                                        $status_icon = 'fas fa-check-circle';
                                    } elseif ($row['status'] === 'rejected') {
                                        $status_class = 'status-rejected';
                                        $status_icon = 'fas fa-times-circle';
                                    } elseif ($row['status'] === 'processing') {
                                        $status_class = 'status-processing';
                                        $status_icon = 'fas fa-cog';
                                    } else {
                                        $status_class = 'status-pending';
                                        $status_icon = 'fas fa-clock';
                                    }
                                ?>
                                <tr>
                                    <td>
                                        <div style="font-weight: 600; color: var(--dark);"><?php echo date('M j, Y', strtotime($row['trans_date'])); ?></div>
                                        <div style="font-size: 0.85rem; color: var(--gray);"><?php echo date('g:i A', strtotime($row['trans_date'])); ?></div>
                                    </td>
                                    <td>
                                        <div style="font-weight: 600; color: var(--dark);"><?php echo htmlspecialchars($row['item_name']); ?></div>
                                        <div style="display: flex; align-items: center; gap: 0.5rem; margin-top: 0.25rem;">
                                            <?php if ($row['category_name']): ?>
                                                <span class="category-badge" style="background: <?php echo $category_color; ?>20; color: <?php echo $category_color; ?>;">
                                                    <?php echo htmlspecialchars($row['category_name']); ?>
                                                </span>
                                            <?php endif; ?>
                                            <span style="font-size: 0.85rem; color: var(--gray);">SKU: <?php echo htmlspecialchars($row['sku'] ?: 'N/A'); ?></span>
                                        </div>
                                    </td>
                                    <td style="text-align: center;">
                                        <span class="status-badge" style="background: <?php echo $is_in ? 'rgba(76, 201, 240, 0.1)' : 'rgba(67, 97, 238, 0.1)'; ?>; color: <?php echo $is_in ? 'var(--success)' : 'var(--secondary)'; ?>;">
                                            <i class="<?php echo $type_icon; ?>"></i> <?php echo $row['type']; ?>
                                        </span>
                                    </td>
                                    <td style="text-align: center; font-weight: 600; font-size: 1.1rem; color: <?php echo $is_in ? 'var(--success)' : 'var(--secondary)'; ?>">
                                        <?php echo ($is_in ? '+' : '-') . $row['qty']; ?>
                                    </td>
                                    <td style="color: var(--gray);">
                                        <?php echo htmlspecialchars($row['reference'] ?: 'N/A'); ?>
                                    </td>
                                    <td>
                                        <div style="display: flex; align-items: center; gap: 0.5rem;">
                                            <div style="width: 32px; height: 32px; background: rgba(0,0,0,0.1); border-radius: 50%; display: flex; align-items: center; justify-content: center;">
                                                <i class="fas fa-user" style="color: var(--gray);"></i>
                                            </div>
                                            <div>
                                                <div style="font-weight: 500;"><?php echo htmlspecialchars($row['performed_by'] ?: 'System'); ?></div>
                                                <div style="font-size: 0.85rem; color: var(--gray);"><?php echo htmlspecialchars($row['user_role'] ?: 'Unknown'); ?></div>
                                            </div>
                                        </div>
                                    </td>
                                    <td>
                                        <span class="status-badge <?php echo $status_class; ?>">
                                            <i class="<?php echo $status_icon; ?>"></i> <?php echo ucfirst($row['status']); ?>
                                        </span>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>

                <?php elseif ($report_type === 'approvals'): ?>
                    <!-- Pending Approvals Report -->
                    <table class="report-table">
                        <thead>
                            <tr>
                                <th>Request ID</th>
                                <th>Item & Category</th>
                                <th style="text-align: center;">Quantity</th>
                                <th style="text-align: center;">Priority</th>
                                <th>Requested By</th>
                                <th>Reason</th>
                                <th>Status</th>
                                <th>Needed By</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($report_result as $row): ?>
                                <?php
                                    $category_color = $row['category_color'] ?? '#6b7280';
                                    $priority_class = 'priority-' . $row['priority'];
                                    $status_class = 'status-' . $row['status'];
                                    
                                    $status_icons = [
                                        'pending' => 'fas fa-clock',
                                        'approved' => 'fas fa-check-circle',
                                        'rejected' => 'fas fa-times-circle',
                                        'processing' => 'fas fa-cog'
                                    ];
                                ?>
                                <tr>
                                    <td>
                                        <div style="font-weight: 600; color: var(--dark);"><?php echo htmlspecialchars($row['reference']); ?></div>
                                        <div style="font-size: 0.85rem; color: var(--gray);"><?php echo date('M j, Y', strtotime($row['created_at'])); ?></div>
                                    </td>
                                    <td>
                                        <div style="font-weight: 600; color: var(--dark);"><?php echo htmlspecialchars($row['item_name']); ?></div>
                                        <div style="margin-top: 0.25rem;">
                                            <?php if ($row['category_name']): ?>
                                                <span class="category-badge" style="background: <?php echo $category_color; ?>20; color: <?php echo $category_color; ?>;">
                                                    <?php echo htmlspecialchars($row['category_name']); ?>
                                                </span>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                    <td style="text-align: center; font-weight: 600; font-size: 1.1rem; color: var(--primary);">
                                        <?php echo $row['quantity']; ?>
                                    </td>
                                    <td style="text-align: center;">
                                        <span class="priority-badge <?php echo $priority_class; ?>">
                                            <i class="fas fa-flag"></i> <?php echo ucfirst($row['priority']); ?>
                                        </span>
                                    </td>
                                    <td>
                                        <div style="display: flex; align-items: center; gap: 0.5rem;">
                                            <div style="width: 32px; height: 32px; background: rgba(0,0,0,0.1); border-radius: 50%; display: flex; align-items: center; justify-content: center;">
                                                <i class="fas fa-user" style="color: var(--gray);"></i>
                                            </div>
                                            <div>
                                                <div style="font-weight: 500;"><?php echo htmlspecialchars($row['requested_by'] ?: 'Unknown'); ?></div>
                                                <div style="font-size: 0.85rem; color: var(--gray);"><?php echo htmlspecialchars($row['requester_role'] ?: 'User'); ?></div>
                                            </div>
                                        </div>
                                    </td>
                                    <td>
                                        <div style="color: var(--dark);"><?php echo htmlspecialchars($row['reason'] ?: 'No reason provided'); ?></div>
                                        <?php if ($row['request_notes']): ?>
                                            <div style="font-size: 0.85rem; color: var(--gray); margin-top: 0.25rem;"><?php echo htmlspecialchars($row['request_notes']); ?></div>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <span class="status-badge <?php echo $status_class; ?>">
                                            <i class="<?php echo $status_icons[$row['status']] ?? 'fas fa-question'; ?>"></i> <?php echo ucfirst($row['status']); ?>
                                        </span>
                                    </td>
                                    <td>
                                        <?php if ($row['needed_by']): ?>
                                            <?php 
                                                $needed_date = new DateTime($row['needed_by']);
                                                $today = new DateTime();
                                                $interval = $today->diff($needed_date);
                                                
                                                if ($interval->days == 0) {
                                                    $date_class = 'bg-red-100 text-red-800';
                                                } elseif ($interval->days <= 3) {
                                                    $date_class = 'bg-yellow-100 text-yellow-800';
                                                } else {
                                                    $date_class = 'bg-green-100 text-green-800';
                                                }
                                            ?>
                                            <span class="status-badge" style="<?php echo $date_class; ?> padding: 0.25rem 0.75rem;">
                                                <i class="fas fa-calendar-day"></i> <?php echo date('M j, Y', strtotime($row['needed_by'])); ?>
                                            </span>
                                        <?php else: ?>
                                            <span style="color: var(--gray-light); font-size: 0.9rem;">Not specified</span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                <?php endif; ?>
            </div>
            
            <!-- Report Footer -->
            <?php if (!empty($report_result)): ?>
            <div style="padding-top: 1.5rem; margin-top: 1.5rem; border-top: 1px solid rgba(0,0,0,0.1); display: flex; justify-content: space-between; align-items: center; font-size: 0.9rem; color: var(--gray);">
                <div>
                    <span style="font-weight: 600;"><?php echo count($report_result); ?></span> records found
                    <?php if ($report_type === 'transactions'): ?>
                        <span style="margin-left: 1rem;">
                            (<span style="color: var(--success); font-weight: 600;">+<?php echo $stats['stock_in_total']; ?> in</span> / 
                            <span style="color: var(--secondary); font-weight: 600;">-<?php echo $stats['stock_out_total']; ?> out</span>)
                        </span>
                    <?php endif; ?>
                </div>
                <div style="display: flex; align-items: center; gap: 0.5rem;">
                    <i class="fas fa-info-circle"></i>
                    Report generated in <?php echo round(microtime(true) - $_SERVER["REQUEST_TIME_FLOAT"], 3); ?> seconds
                </div>
            </div>
            <?php endif; ?>
        </div>

        <!-- Footer (screen only) -->
        <footer class="no-print" style="text-align: center; color: var(--gray); font-size: 0.9rem; margin-top: 2rem; padding-top: 2rem; border-top: 1px solid rgba(0,0,0,0.1);">
            <div style="display: flex; flex-direction: column; gap: 0.5rem;">
                <div>Office Inventory Management System v2.0</div>
                <div>Administrator Reports Module</div>
                <div>&copy; <?php echo date('Y'); ?> All Rights Reserved</div>
            </div>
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

        // Function to download report as CSV
        function downloadReport() {
            let csv = [];
            
            // Get table headers
            let headers = [];
            document.querySelectorAll('.report-table thead th').forEach(th => {
                headers.push(`"${th.textContent.trim()}"`);
            });
            csv.push(headers.join(','));
            
            // Get table rows
            document.querySelectorAll('.report-table tbody tr').forEach(tr => {
                let row = [];
                tr.querySelectorAll('td').forEach(td => {
                    // Remove icons and get clean text
                    let text = td.textContent.replace(/[\n\r]+|[\s]{2,}/g, ' ').trim();
                    row.push(`"${text}"`);
                });
                csv.push(row.join(','));
            });
            
            // Create and download CSV file
            let csvContent = "data:text/csv;charset=utf-8," + csv.join('\n');
            let encodedUri = encodeURI(csvContent);
            let link = document.createElement("a");
            link.setAttribute("href", encodedUri);
            link.setAttribute("download", "admin_report_<?php echo $report_type; ?>_<?php echo date('Y-m-d'); ?>.csv");
            document.body.appendChild(link);
            link.click();
            document.body.removeChild(link);
        }
        
        // Add print event listener
        window.addEventListener('beforeprint', function() {
            // Add print-specific classes
            document.querySelectorAll('.print-only').forEach(el => {
                el.style.display = 'block';
            });
        });
        
        window.addEventListener('afterprint', function() {
            // Remove print-specific classes
            document.querySelectorAll('.print-only').forEach(el => {
                el.style.display = 'none';
            });
        });
    </script>
</body>
</html>