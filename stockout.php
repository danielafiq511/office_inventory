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

// Handle form actions
$message = '';
$message_type = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['add_transaction'])) {
        // Add new transaction
        try {
            $item_id = intval($_POST['item_id']);
            $qty = intval($_POST['qty']);
            $type = $_POST['type'];
            $reference = trim($_POST['reference']);
            $supplier_id = $_POST['supplier_id'] ? intval($_POST['supplier_id']) : null;
            $notes = trim($_POST['notes']);
            $user_id = $_SESSION['user_id'];

            // Validate quantity
            if ($qty <= 0) {
                $message = "Error: Quantity must be greater than 0.";
                $message_type = "error";
            } else {
                $stmt = $pdo->prepare("INSERT INTO stock_transactions (item_id, qty, type, reference, supplier_id, notes, user_id) VALUES (?, ?, ?, ?, ?, ?, ?)");
                $stmt->execute([$item_id, $qty, $type, $reference, $supplier_id, $notes, $user_id]);
                
                $action = $type === 'IN' ? 'added to' : 'removed from';
                $message = "Successfully {$action} stock!";
                $message_type = "success";
            }
        } catch (PDOException $e) {
            $message = "Error recording transaction: " . $e->getMessage();
            $message_type = "error";
        }
    } elseif (isset($_POST['delete_transaction'])) {
        // Delete transaction
        try {
            $transaction_id = $_POST['transaction_id'];
            
            $stmt = $pdo->prepare("DELETE FROM stock_transactions WHERE id = ?");
            $stmt->execute([$transaction_id]);
            
            $message = "Transaction deleted successfully!";
            $message_type = "success";
        } catch (PDOException $e) {
            $message = "Error deleting transaction: " . $e->getMessage();
            $message_type = "error";
        }
    }
}

// Get filter parameters
$type_filter = isset($_GET['type']) ? $_GET['type'] : '';
$item_filter = isset($_GET['item']) ? intval($_GET['item']) : '';
$supplier_filter = isset($_GET['supplier']) ? intval($_GET['supplier']) : '';
$date_from = isset($_GET['date_from']) ? $_GET['date_from'] : '';
$date_to = isset($_GET['date_to']) ? $_GET['date_to'] : '';
$search_term = isset($_GET['search']) ? trim($_GET['search']) : '';

// Build query with filters
$query = "
    SELECT st.*, i.name as item_name, i.sku, 
           s.name as supplier_name, u.full_name as user_name,
           st.type, st.qty, st.trans_date, st.reference, st.notes
    FROM stock_transactions st
    LEFT JOIN items i ON st.item_id = i.id
    LEFT JOIN suppliers s ON st.supplier_id = s.id
    LEFT JOIN users u ON st.user_id = u.id
";

$where_conditions = [];
$params = [];

// Add search filter
if (!empty($search_term)) {
    $where_conditions[] = "(i.name LIKE ? OR st.reference LIKE ? OR st.notes LIKE ?)";
    $search_param = "%{$search_term}%";
    $params[] = $search_param;
    $params[] = $search_param;
    $params[] = $search_param;
}

// Add type filter
if (!empty($type_filter) && in_array($type_filter, ['IN', 'OUT'])) {
    $where_conditions[] = "st.type = ?";
    $params[] = $type_filter;
}

// Add item filter
if (!empty($item_filter)) {
    $where_conditions[] = "st.item_id = ?";
    $params[] = $item_filter;
}

// Add supplier filter
if (!empty($supplier_filter)) {
    $where_conditions[] = "st.supplier_id = ?";
    $params[] = $supplier_filter;
}

// Add date filters
if (!empty($date_from)) {
    $where_conditions[] = "DATE(st.trans_date) >= ?";
    $params[] = $date_from;
}

if (!empty($date_to)) {
    $where_conditions[] = "DATE(st.trans_date) <= ?";
    $params[] = $date_to;
}

// Complete query
if (!empty($where_conditions)) {
    $query .= " WHERE " . implode(" AND ", $where_conditions);
}

$query .= " ORDER BY st.trans_date DESC, st.id DESC";

try {
    $stmt = $pdo->prepare($query);
    $stmt->execute($params);
    $transactions = $stmt->fetchAll();

    // Get items for dropdown
    $items_stmt = $pdo->query("SELECT id, name, sku FROM items ORDER BY name");
    $items = $items_stmt->fetchAll();

    // Get suppliers for dropdown
    $suppliers_stmt = $pdo->query("SELECT id, name FROM suppliers ORDER BY name");
    $suppliers = $suppliers_stmt->fetchAll();

    // Get statistics for summary cards
    $total_transactions = count($transactions);
    
    $today_stmt = $pdo->query("
        SELECT COUNT(*) as count,
               SUM(CASE WHEN type = 'IN' THEN qty ELSE 0 END) as stock_in,
               SUM(CASE WHEN type = 'OUT' THEN qty ELSE 0 END) as stock_out
        FROM stock_transactions 
        WHERE DATE(trans_date) = CURDATE()
    ");
    $today_stats = $today_stmt->fetch();
    
    $month_stmt = $pdo->query("
        SELECT COUNT(*) as count,
               SUM(CASE WHEN type = 'IN' THEN qty ELSE 0 END) as stock_in,
               SUM(CASE WHEN type = 'OUT' THEN qty ELSE 0 END) as stock_out
        FROM stock_transactions 
        WHERE MONTH(trans_date) = MONTH(CURDATE()) 
        AND YEAR(trans_date) = YEAR(CURDATE())
    ");
    $month_stats = $month_stmt->fetch();

} catch (PDOException $e) {
    error_log("Transactions page error: " . $e->getMessage());
    $message = "Unable to load transactions data.";
    $message_type = "error";
    $transactions = [];
    $items = [];
    $suppliers = [];
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Stock Transactions - Office Inventory System</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        :root {
            --primary: #4361ee;
            --primary-light: #4895ef;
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

        .container {
            max-width: 1400px;
            margin: 2rem auto;
            padding: 0 2rem;
        }

        .page-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 2rem;
            flex-wrap: wrap;
            gap: 1rem;
        }

        .page-title {
            color: var(--dark);
            font-size: 2rem;
            font-weight: 700;
            display: flex;
            align-items: center;
            gap: 0.75rem;
        }

        .btn {
            padding: 0.75rem 1.5rem;
            border: none;
            border-radius: 8px;
            cursor: pointer;
            text-decoration: none;
            display: inline-flex;
            align-items: center;
            gap: 0.5rem;
            font-weight: 600;
            transition: var(--transition);
            font-size: 0.9rem;
        }

        .btn-primary {
            background: var(--primary);
            color: white;
            box-shadow: 0 4px 12px rgba(67, 97, 238, 0.3);
        }

        .btn-primary:hover {
            background: var(--primary-light);
            transform: translateY(-2px);
            box-shadow: 0 6px 20px rgba(67, 97, 238, 0.4);
        }

        .btn-success {
            background: var(--success);
            color: white;
            box-shadow: 0 4px 12px rgba(76, 201, 240, 0.3);
        }

        .btn-success:hover {
            background: #3aa8d8;
            transform: translateY(-2px);
            box-shadow: 0 6px 20px rgba(76, 201, 240, 0.4);
        }

        .btn-danger {
            background: var(--danger);
            color: white;
            box-shadow: 0 4px 12px rgba(230, 57, 70, 0.3);
        }

        .btn-danger:hover {
            background: #d32f2f;
            transform: translateY(-2px);
            box-shadow: 0 6px 20px rgba(230, 57, 70, 0.4);
        }

        .btn-sm {
            padding: 0.5rem 1rem;
            font-size: 0.8rem;
        }

        .stats-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
            gap: 1.5rem;
            margin-bottom: 2rem;
        }

        .stat-card {
            background: white;
            padding: 1.8rem;
            border-radius: var(--border-radius);
            box-shadow: var(--shadow);
            text-align: center;
            border-left: 4px solid;
            transition: var(--transition);
            position: relative;
            overflow: hidden;
        }

        .stat-card:hover {
            transform: translateY(-5px);
            box-shadow: 0 10px 25px rgba(0,0,0,0.12);
        }

        .stat-card.total { border-left-color: var(--primary); }
        .stat-card.today { border-left-color: var(--success); }
        .stat-card.month { border-left-color: var(--info); }
        .stat-card.stock-in { border-left-color: var(--success); }
        .stat-card.stock-out { border-left-color: var(--danger); }

        .stat-number {
            font-size: 2.5rem;
            font-weight: bold;
            margin-bottom: 0.5rem;
            line-height: 1;
        }

        .stat-card.total .stat-number { color: var(--primary); }
        .stat-card.today .stat-number { color: var(--success); }
        .stat-card.month .stat-number { color: var(--info); }
        .stat-card.stock-in .stat-number { color: var(--success); }
        .stat-card.stock-out .stat-number { color: var(--danger); }

        .stat-label {
            color: var(--gray);
            font-size: 0.9rem;
            font-weight: 500;
            margin-bottom: 0.5rem;
        }

        .stat-subtext {
            font-size: 0.8rem;
            color: var(--gray);
            display: flex;
            justify-content: center;
            gap: 0.5rem;
            flex-wrap: wrap;
        }

        .stat-badge {
            padding: 0.2rem 0.6rem;
            border-radius: 12px;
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

        .filters-card {
            background: white;
            padding: 1.8rem;
            border-radius: var(--border-radius);
            box-shadow: var(--shadow);
            margin-bottom: 2rem;
            border: 1px solid rgba(0,0,0,0.03);
        }

        .filters-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
            gap: 1.5rem;
            align-items: end;
        }

        .form-group {
            margin-bottom: 0;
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
            padding: 0.75rem;
            border: 2px solid #e1e8ed;
            border-radius: 8px;
            font-size: 0.9rem;
            transition: var(--transition);
            background: white;
            font-family: inherit;
        }

        .form-control:focus {
            outline: none;
            border-color: var(--primary);
            box-shadow: 0 0 0 3px rgba(67, 97, 238, 0.1);
        }

        .table-container {
            background: white;
            border-radius: var(--border-radius);
            box-shadow: var(--shadow);
            overflow: hidden;
            margin-bottom: 2rem;
            border: 1px solid rgba(0,0,0,0.03);
        }

        .table {
            width: 100%;
            border-collapse: collapse;
            background: white;
        }

        .table th {
            background: var(--primary);
            color: white;
            font-weight: 600;
            padding: 1.2rem 1rem;
            text-align: left;
            font-size: 0.85rem;
            text-transform: uppercase;
            letter-spacing: 0.5px;
        }

        .table td {
            padding: 1.2rem 1rem;
            border-bottom: 1px solid #e1e8ed;
            vertical-align: middle;
        }

        .table tr:last-child td {
            border-bottom: none;
        }

        .table tr:hover {
            background: #f8f9fa;
            transform: scale(1.002);
            transition: var(--transition);
        }

        .transaction-type {
            padding: 0.4rem 0.8rem;
            border-radius: 20px;
            font-size: 0.8rem;
            font-weight: 600;
            display: inline-flex;
            align-items: center;
            gap: 0.3rem;
        }

        .type-in {
            background: rgba(76, 201, 240, 0.1);
            color: var(--success);
            border: 1px solid rgba(76, 201, 240, 0.2);
        }

        .type-out {
            background: rgba(230, 57, 70, 0.1);
            color: var(--danger);
            border: 1px solid rgba(230, 57, 70, 0.2);
        }

        .quantity {
            font-weight: 700;
            font-size: 1.1rem;
            display: flex;
            align-items: center;
            gap: 0.25rem;
        }

        .quantity-in {
            color: var(--success);
        }

        .quantity-out {
            color: var(--danger);
        }

        .action-buttons {
            display: flex;
            gap: 0.5rem;
            flex-wrap: wrap;
        }

        .message {
            padding: 1.2rem 1.5rem;
            border-radius: var(--border-radius);
            margin-bottom: 1.5rem;
            border-left: 4px solid;
            font-weight: 500;
            box-shadow: var(--shadow);
            display: flex;
            align-items: center;
            gap: 0.75rem;
        }

        .message-success {
            background: rgba(76, 201, 240, 0.1);
            color: #0c5460;
            border-left-color: var(--success);
        }

        .message-error {
            background: rgba(230, 57, 70, 0.1);
            color: #721c24;
            border-left-color: var(--danger);
        }

        .modal {
            display: none;
            position: fixed;
            top: 0;
            left: 0;
            width: 100%;
            height: 100%;
            background: rgba(0,0,0,0.5);
            backdrop-filter: blur(5px);
            z-index: 2000;
            align-items: center;
            justify-content: center;
            padding: 1rem;
        }

        .modal-content {
            background: white;
            padding: 2rem;
            border-radius: var(--border-radius);
            width: 100%;
            max-width: 700px;
            max-height: 90vh;
            overflow-y: auto;
            box-shadow: 0 20px 40px rgba(0,0,0,0.3);
            border: 1px solid rgba(0,0,0,0.1);
        }

        .modal-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 1.5rem;
            padding-bottom: 1rem;
            border-bottom: 2px solid #e1e8ed;
        }

        .modal-title {
            font-size: 1.5rem;
            color: var(--dark);
            font-weight: 700;
            display: flex;
            align-items: center;
            gap: 0.5rem;
        }

        .close-btn {
            background: none;
            border: none;
            font-size: 1.5rem;
            cursor: pointer;
            color: var(--gray);
            padding: 0.5rem;
            border-radius: 4px;
            transition: var(--transition);
            width: 40px;
            height: 40px;
            display: flex;
            align-items: center;
            justify-content: center;
        }

        .close-btn:hover {
            background: rgba(230, 57, 70, 0.1);
            color: var(--danger);
        }

        .form-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(250px, 1fr));
            gap: 1.5rem;
            margin-bottom: 1.5rem;
        }

        .empty-state {
            text-align: center;
            padding: 4rem 2rem;
            color: var(--gray);
        }

        .empty-state-icon {
            font-size: 4rem;
            margin-bottom: 1.5rem;
            opacity: 0.5;
            color: var(--primary);
        }

        .empty-state h3 {
            font-size: 1.5rem;
            margin-bottom: 1rem;
            color: var(--dark);
        }

        .empty-state p {
            font-size: 1rem;
            margin-bottom: 2rem;
            max-width: 400px;
            margin-left: auto;
            margin-right: auto;
        }

        .search-box {
            position: relative;
        }

        .search-icon {
            position: absolute;
            left: 0.75rem;
            top: 50%;
            transform: translateY(-50%);
            color: var(--gray);
        }

        .search-input {
            padding-left: 2.5rem;
        }

        .transaction-notes {
            max-width: 200px;
            overflow: hidden;
            text-overflow: ellipsis;
            white-space: nowrap;
            color: var(--gray);
            font-size: 0.9rem;
        }

        .date-range {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 0.75rem;
        }

        .transaction-details {
            display: flex;
            flex-direction: column;
            gap: 0.25rem;
        }

        .transaction-item {
            font-weight: 600;
            color: var(--dark);
        }

        .transaction-sku {
            font-size: 0.8rem;
            color: var(--gray);
        }

        .transaction-meta {
            display: flex;
            flex-direction: column;
            gap: 0.25rem;
        }

        .transaction-date {
            font-weight: 600;
            color: var(--dark);
        }

        .transaction-time {
            font-size: 0.8rem;
            color: var(--gray);
        }

        .badge {
            padding: 0.3rem 0.7rem;
            border-radius: 20px;
            font-size: 0.75rem;
            font-weight: 600;
            display: inline-flex;
            align-items: center;
            gap: 0.3rem;
        }

        .badge-primary {
            background: rgba(67, 97, 238, 0.1);
            color: var(--primary);
        }

        .badge-success {
            background: rgba(76, 201, 240, 0.1);
            color: var(--success);
        }

        .badge-warning {
            background: rgba(247, 37, 133, 0.1);
            color: var(--warning);
        }

        .badge-danger {
            background: rgba(230, 57, 70, 0.1);
            color: var(--danger);
        }

        /* Responsive adjustments */
        @media (max-width: 1200px) {
            .filters-grid {
                grid-template-columns: repeat(auto-fit, minmax(180px, 1fr));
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
            
            .page-header {
                flex-direction: column;
                align-items: stretch;
            }
            
            .action-buttons {
                flex-direction: column;
            }
            
            .btn {
                justify-content: center;
            }

            .table-container {
                overflow-x: auto;
            }

            .table {
                min-width: 1000px;
            }

            .stats-grid {
                grid-template-columns: repeat(2, 1fr);
            }

            .date-range {
                grid-template-columns: 1fr;
            }
        }

        @media (max-width: 480px) {
            .nav-link, .logout-btn {
                padding: 0.5rem 0.8rem;
                font-size: 0.9rem;
            }

            .stats-grid {
                grid-template-columns: 1fr;
            }

            .filters-grid {
                grid-template-columns: 1fr;
            }

            .container {
                padding: 0 1rem;
            }

            .modal-content {
                padding: 1.5rem;
            }

            .form-grid {
                grid-template-columns: 1fr;
            }
        }

        /* Animation classes */
        .fade-in {
            animation: fadeIn 0.6s ease-in-out;
        }

        @keyframes fadeIn {
            from { opacity: 0; transform: translateY(20px); }
            to { opacity: 1; transform: translateY(0); }
        }

        .pulse {
            animation: pulse 2s infinite;
        }

        @keyframes pulse {
            0% { box-shadow: 0 0 0 0 rgba(247, 37, 133, 0.4); }
            70% { box-shadow: 0 0 0 10px rgba(247, 37, 133, 0); }
            100% { box-shadow: 0 0 0 0 rgba(247, 37, 133, 0); }
        }

        /* User filter info styling */
.user-filter-info {
    padding: 10px;
    background: #f8f9fa;
    border-radius: 4px;
    border: 1px solid #e9ecef;
}

.user-filter-info .badge {
    font-size: 14px;
    padding: 6px 12px;
}

.user-filter-info .text-muted {
    font-size: 12px;
    line-height: 1.4;
}

/* Info card styling */
.info-card {
    background: #fff3cd;
    border-left: 4px solid #ffc107;
    border-radius: 4px;
    padding: 15px;
    margin-top: 20px;
}

.info-card i {
    color: #856404;
    font-size: 16px;
}

/* Adjust form group labels */
.form-group label {
    font-weight: 600;
    color: #495057;
    margin-bottom: 8px;
    display: block;
}

/* Date range inputs */
.date-range {
    display: flex;
    gap: 10px;
}

.date-range input {
    flex: 1;
}

/* Filter header */
.filters-card {
    background: #fff;
    border-radius: 8px;
    padding: 20px;
    box-shadow: 0 2px 4px rgba(0,0,0,0.1);
    margin-bottom: 20px;
}

.filters-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(250px, 1fr));
    gap: 15px;
}

/* Search box enhancement */
.search-box {
    position: relative;
}

.search-icon {
    position: absolute;
    left: 10px;
    top: 40px;
    color: #6c757d;
}

.search-input {
    padding-left: 35px;
}

    </style>
</head>
<body>
    <div class="header">
        <div class="header-left">
            <h1><i class="fas fa-boxes"></i> Office Inventory System</h1>
            <div class="user-info">
                <i class="fas fa-user-circle"></i>
                Welcome, <strong><?php echo htmlspecialchars($full_name); ?></strong> 
                • <?php echo htmlspecialchars(ucfirst($user_role)); ?>
            </div>
        </div>
        <div class="nav-menu">
            <a href="dashboard.php" class="nav-link "><i class="fas fa-tachometer-alt"></i> Dashboard</a>
            <a href="stockin.php" class="nav-link"><i class="fas fa-arrow-down"></i> Stock In</a>
            <a href="stockout.php" class="nav-link active"><i class="fas fa-arrow-up"></i> Stock Out</a>
            <?php if ($user_role === 'admin'): ?>
                <a href="items.php" class="nav-link"><i class="fas fa-box"></i> Items</a>
                <a href="transactions.php" class="nav-link"><i class="fas fa-exchange-alt"></i> Transactions</a>
                <a href="suppliers.php" class="nav-link"><i class="fas fa-truck"></i> Suppliers</a>
            <?php endif; ?>
            <a href="logout.php" class="logout-btn"><i class="fas fa-sign-out-alt"></i> Logout</a>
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

    <div class="container">
        <?php if ($message): ?>
            <div class="message message-<?php echo $message_type === 'error' ? 'error' : 'success'; ?> fade-in">
                <i class="fas fa-<?php echo $message_type === 'error' ? 'exclamation-triangle' : 'check-circle'; ?>"></i>
                <?php echo htmlspecialchars($message); ?>
            </div>
        <?php endif; ?>

        <div class="page-header">
            <h2 class="page-title"><i class="fas fa-arrow-up"></i> Stock Out</h2>
            <div style="display: flex; gap: 1rem; flex-wrap: wrap;">
                <button class="btn btn-danger" onclick="openModal('addTransactionModal', 'OUT')">
                    <i class="fas fa-arrow-up"></i> Stock Out
                </button>
            </div>
        </div>

       <?php
// Assuming you have the current user's ID stored in session
$current_user_id = $_SESSION['user_id'] ?? null;

// Filter transactions for current user and stock-out only
$user_out_transactions = array_filter($transactions, function($transaction) use ($current_user_id) {
    return $transaction['type'] === 'OUT' && $transaction['user_id'] == $current_user_id;
});

// Calculate statistics
$total_user_out_transactions = count($user_out_transactions);

// Today's stats
$today = date('Y-m-d');
$user_today_count = 0;
$user_today_qty = 0;

// Week stats
$week_start = date('Y-m-d', strtotime('monday this week'));
$week_end = date('Y-m-d', strtotime('sunday this week'));
$user_week_count = 0;
$user_week_qty = 0;

// Month stats
$current_month = date('Y-m');
$user_month_count = 0;
$user_month_qty = 0;

// All-time quantity
$user_total_qty = 0;

foreach ($user_out_transactions as $transaction) {
    $trans_date = date('Y-m-d', strtotime($transaction['trans_date']));
    $trans_week = date('Y-m-d', strtotime($transaction['trans_date']));
    $trans_month = date('Y-m', strtotime($transaction['trans_date']));
    $qty = $transaction['qty'];
    
    // Today
    if ($trans_date == $today) {
        $user_today_count++;
        $user_today_qty += $qty;
    }
    
    // This week
    if ($trans_week >= $week_start && $trans_week <= $week_end) {
        $user_week_count++;
        $user_week_qty += $qty;
    }
    
    // This month
    if ($trans_month == $current_month) {
        $user_month_count++;
        $user_month_qty += $qty;
    }
    
    // All-time total quantity
    $user_total_qty += $qty;
}
?>

<!-- Statistics Cards -->
<div class="stats-grid">
    <div class="stat-card total fade-in">
        <div class="stat-number"><?php echo $total_user_out_transactions; ?></div>
        <div class="stat-label">Total Stock-Out</div>
        <div class="stat-subtext">Your transactions</div>
    </div>
    
    <div class="stat-card today fade-in">
        <div class="stat-number"><?php echo $user_today_count; ?></div>
        <div class="stat-label">Today's Stock-Out</div>
        <div class="stat-subtext">
            <span class="stat-badge out">QTY: <?php echo $user_today_qty ?: 0; ?></span>
        </div>
    </div>
    
    <div class="stat-card week fade-in">
        <div class="stat-number"><?php echo $user_week_count; ?></div>
        <div class="stat-label">This Week's Stock-Out</div>
        <div class="stat-subtext">
            <span class="stat-badge out">QTY: <?php echo $user_week_qty ?: 0; ?></span>
        </div>
    </div>
    
    <div class="stat-card month fade-in">
        <div class="stat-number"><?php echo $user_month_count; ?></div>
        <div class="stat-label">This Month's Stock-Out</div>
        <div class="stat-subtext">
            <span class="stat-badge out">QTY: <?php echo $user_month_qty ?: 0; ?></span>
        </div>
    </div>
    
    <div class="stat-card stock-out fade-in">
        <div class="stat-number">-<?php echo $user_total_qty ?: 0; ?></div>
        <div class="stat-label">Total Items Issued</div>
        <div class="stat-subtext">All-time quantity</div>
    </div>
</div>

<!-- Filters Card -->
<div class="filters-card fade-in">
    <form method="GET" action="">
        <!-- Hidden input to force stock-out filter -->
        <input type="hidden" name="type" value="OUT">
        
        <div class="filters-grid">
            <div class="form-group search-box">
                <label for="search"><i class="fas fa-search"></i> Search Stock-Out Transactions</label>
                <div class="search-icon"><i class="fas fa-search"></i></div>
                <input type="text" id="search" name="search" class="form-control search-input" 
                       placeholder="Search your stock-out transactions..." 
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
                <label for="date_from"><i class="fas fa-calendar"></i> Date Range</label>
                <div class="date-range">
                    <input type="date" id="date_from" name="date_from" class="form-control" 
                           value="<?php echo htmlspecialchars($date_from); ?>" placeholder="From">
                    <input type="date" id="date_to" name="date_to" class="form-control" 
                           value="<?php echo htmlspecialchars($date_to); ?>" placeholder="To">
                </div>
            </div>
            
            <div class="form-group">
                <label><i class="fas fa-user"></i> Your Account</label>
                <div class="user-filter-info">
                    <span class="badge badge-info">
                        <i class="fas fa-user-check"></i> 
                        <?php 
                        echo isset($_SESSION['username']) ? htmlspecialchars($_SESSION['username']) : 
                             (isset($_SESSION['user_name']) ? htmlspecialchars($_SESSION['user_name']) : 'Your Account');
                        ?>
                    </span>
                    <small class="text-muted" style="display: block; margin-top: 5px;">
                        Only showing your stock-out transactions
                    </small>
                </div>
            </div>
            
            <div class="form-group">
                <label>&nbsp;</label>
                <button type="submit" class="btn btn-primary" style="width: 100%;">
                    <i class="fas fa-filter"></i> Apply Filters
                </button>
            </div>
            
            <?php if ($search_term || $item_filter || $date_from || $date_to): ?>
            <div class="form-group">
                <label>&nbsp;</label>
                <a href="?type=OUT" class="btn btn-outline-secondary" style="width: 100%;">
                    <i class="fas fa-times"></i> Clear Filters
                </a>
            </div>
            <?php endif; ?>
        </div>
        
        <!-- Stock-Out Information Card -->
        <div class="info-card" style="margin-top: 20px; padding: 15px; background: #fff3cd; border-left: 4px solid #ffc107; border-radius: 4px;">
            <div style="display: flex; align-items: flex-start;">
                <i class="fas fa-info-circle" style="color: #856404; margin-right: 10px; margin-top: 2px;"></i>
                <div>
                    <h4 style="margin: 0 0 5px 0; color: #856404; font-size: 14px;">Stock-Out Transactions Only</h4>
                    <p style="margin: 0; color: #856404; font-size: 13px;">
                        This page shows only your stock-out (issue) transactions. 
                        Stock-in (receive) transactions are not displayed here.
                    </p>
                </div>
            </div>
        </div>
    </form>
</div>

<?php
// Assuming you have the current user's ID stored in session
$current_user_id = $_SESSION['user_id'] ?? null;

// Initialize filters
$search_term = $_GET['search'] ?? '';
$item_filter = $_GET['item'] ?? '';
$date_from = $_GET['date_from'] ?? '';
$date_to = $_GET['date_to'] ?? '';

// Force type to OUT
$type_filter = 'OUT'; // Always stock-out

// Build the query with filters for current user and stock-out
$query = "SELECT t.*, i.name as item_name, i.sku, u.username as user_name, s.name as supplier_name 
          FROM transactions t
          LEFT JOIN items i ON t.item_id = i.id
          LEFT JOIN users u ON t.user_id = u.id
          LEFT JOIN suppliers s ON t.supplier_id = s.id
          WHERE t.type = 'OUT' 
          AND t.user_id = :current_user_id";

$params = [':current_user_id' => $current_user_id];

// Apply search filter
if (!empty($search_term)) {
    $query .= " AND (i.name LIKE :search OR t.reference LIKE :search OR t.notes LIKE :search)";
    $params[':search'] = "%$search_term%";
}

// Apply item filter
if (!empty($item_filter)) {
    $query .= " AND t.item_id = :item_id";
    $params[':item_id'] = $item_filter;
}

// Apply date range filter
if (!empty($date_from)) {
    $query .= " AND DATE(t.trans_date) >= :date_from";
    $params[':date_from'] = $date_from;
}

if (!empty($date_to)) {
    $query .= " AND DATE(t.trans_date) <= :date_to";
    $params[':date_to'] = $date_to;
}

$query .= " ORDER BY t.trans_date DESC";

// Execute query and fetch transactions...
?>

<!-- Transactions Table -->
<div class="table-container fade-in">
    <?php if (!empty($user_out_transactions)): ?>
        <table class="table">
            <thead>
                <tr>
                    <th>Date & Time</th>
                    <th>Item Details</th>
                    <th>Type</th>
                    <th>Quantity</th>
                    <th>Reference</th>
                    <th>Supplier</th>
                    <th>User</th>
                    <th>Notes</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($user_out_transactions as $transaction): ?>
                    <tr class="fade-in">
                        <td>
                            <div class="transaction-meta">
                                <div class="transaction-date"><?php echo date('M j, Y', strtotime($transaction['trans_date'])); ?></div>
                                <div class="transaction-time"><?php echo date('g:i A', strtotime($transaction['trans_date'])); ?></div>
                            </div>
                        </td>
                        <td>
                            <div class="transaction-details">
                                <div class="transaction-item"><?php echo htmlspecialchars($transaction['item_name']); ?></div>
                                <div class="transaction-sku">SKU: <?php echo htmlspecialchars($transaction['sku']); ?></div>
                            </div>
                        </td>
                        <td>
                            <span class="transaction-type type-out">
                                <i class="fas fa-arrow-up"></i>
                                OUT
                            </span>
                        </td>
                        <td>
                            <span class="quantity quantity-out">
                                <i class="fas fa-minus"></i>
                                <?php echo $transaction['qty']; ?>
                            </span>
                        </td>
                        <td>
                            <?php if ($transaction['reference']): ?>
                                <span class="badge badge-primary">
                                    <i class="fas fa-hashtag"></i> <?php echo htmlspecialchars($transaction['reference']); ?>
                                </span>
                            <?php else: ?>
                                <span style="color: var(--gray);">N/A</span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php if ($transaction['supplier_name']): ?>
                                <span class="badge badge-success">
                                    <i class="fas fa-truck"></i> <?php echo htmlspecialchars($transaction['supplier_name']); ?>
                                </span>
                            <?php else: ?>
                                <span style="color: var(--gray);">N/A</span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <span class="badge badge-info">
                                <i class="fas fa-user"></i> <?php echo htmlspecialchars($transaction['user_name']); ?>
                            </span>
                        </td>
                        <td class="transaction-notes" title="<?php echo htmlspecialchars($transaction['notes']); ?>">
                            <?php if ($transaction['notes']): ?>
                                <i class="fas fa-sticky-note"></i> <?php echo htmlspecialchars($transaction['notes']); ?>
                            <?php else: ?>
                                <span style="color: var(--gray);">No notes</span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <div class="action-buttons">
                                <form method="POST" style="display: inline;" onsubmit="return confirm('Are you sure you want to delete this transaction? This will affect stock levels.')">
                                    <input type="hidden" name="transaction_id" value="<?php echo $transaction['id']; ?>">
                                    <button type="submit" name="delete_transaction" class="btn btn-danger btn-sm">
                                        <i class="fas fa-trash"></i> Delete
                                    </button>
                                </form>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    <?php else: ?>
        <div class="empty-state">
            <div class="empty-state-icon">
                <i class="fas fa-user-slash"></i>
            </div>
            <h3>No Transactions Found</h3>
            <p>
                <?php 
                if ($search_term || $item_filter || $supplier_filter || $date_from || $date_to) {
                    echo 'Try adjusting your filters or search terms.';
                } else {
                    echo 'You haven\'t recorded any stock-out transactions yet.';
                }
                ?>
            </p>
            <?php if (!($search_term || $item_filter || $supplier_filter || $date_from || $date_to)): ?>
                <div style="display: flex; gap: 1rem; justify-content: center; margin-top: 1rem; flex-wrap: wrap;">
                    <button class="btn btn-danger" onclick="openModal('addTransactionModal', 'OUT')">
                        <i class="fas fa-arrow-up"></i> Record Your First Stock Out
                    </button>
                </div>
            <?php endif; ?>
        </div>
    <?php endif; ?>
</div>

    <!-- Add Transaction Modal -->
    <div id="addTransactionModal" class="modal">
        <div class="modal-content">
            <div class="modal-header">
                <h3 class="modal-title" id="modalTitle"><i class="fas fa-plus"></i> Record Stock Transaction</h3>
                <button class="close-btn" onclick="closeModal('addTransactionModal')">&times;</button>
            </div>
            <form method="POST">
                <input type="hidden" id="transactionType" name="type" value="IN">
                <div class="form-grid">
                    <div class="form-group">
                        <label for="item_id"><i class="fas fa-box"></i> Item *</label>
                        <select id="item_id" name="item_id" class="form-control" required>
                            <option value="">Select Item</option>
                            <?php foreach ($items as $item): ?>
                                <option value="<?php echo $item['id']; ?>">
                                    <?php echo htmlspecialchars($item['name']); ?> (<?php echo htmlspecialchars($item['sku']); ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    
                    <div class="form-group">
                        <label for="qty"><i class="fas fa-balance-scale"></i> Quantity *</label>
                        <input type="number" id="qty" name="qty" class="form-control" required 
                               min="1" placeholder="Enter quantity">
                    </div>
                    
                    <div class="form-group">
                        <label for="reference"><i class="fas fa-hashtag"></i> Reference</label>
                        <input type="text" id="reference" name="reference" class="form-control" 
                               placeholder="e.g., PO-001, Receipt-123">
                    </div>
                    
                    <div class="form-group">
                        <label for="supplier_id"><i class="fas fa-truck"></i> Supplier</label>
                        <select id="supplier_id" name="supplier_id" class="form-control">
                            <option value="">Select Supplier</option>
                            <?php foreach ($suppliers as $supplier): ?>
                                <option value="<?php echo $supplier['id']; ?>">
                                    <?php echo htmlspecialchars($supplier['name']); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>
                
                <div class="form-group">
                    <label for="notes"><i class="fas fa-sticky-note"></i> Notes</label>
                    <textarea id="notes" name="notes" class="form-control" rows="3" 
                              placeholder="Additional notes about this transaction..."></textarea>
                </div>
                
                <div style="display: flex; gap: 1rem; justify-content: flex-end; margin-top: 1.5rem;">
                    <button type="button" class="btn" onclick="closeModal('addTransactionModal')" 
                            style="background: var(--gray); color: white;">
                        <i class="fas fa-times"></i> Cancel
                    </button>
                    <button type="submit" name="add_transaction" class="btn btn-success">
                        <i class="fas fa-check"></i> Record Transaction
                    </button>
                </div>
            </form>
        </div>
    </div>

    <script>
        // Modal functions
        function openModal(modalId, type = 'IN') {
            const modal = document.getElementById(modalId);
            const modalTitle = document.getElementById('modalTitle');
            const typeInput = document.getElementById('transactionType');
            
            if (type === 'IN') {
                modalTitle.innerHTML = '<i class="fas fa-arrow-down"></i> Record Stock In';
                typeInput.value = 'IN';
            } else {
                modalTitle.innerHTML = '<i class="fas fa-arrow-up"></i> Record Stock Out';
                typeInput.value = 'OUT';
            }
            
            modal.style.display = 'flex';
            document.body.style.overflow = 'hidden';
        }

        function closeModal(modalId) {
            document.getElementById(modalId).style.display = 'none';
            document.body.style.overflow = 'auto';
            
            // Reset form
            const form = document.querySelector(`#${modalId} form`);
            if (form) {
                form.reset();
            }
        }

        // Close modal when clicking outside
        window.onclick = function(event) {
            const modals = document.getElementsByClassName('modal');
            for (let modal of modals) {
                if (event.target === modal) {
                    closeModal(modal.id);
                }
            }
        }

        // Close modal with Escape key
        document.addEventListener('keydown', function(event) {
            if (event.key === 'Escape') {
                const modals = document.getElementsByClassName('modal');
                for (let modal of modals) {
                    if (modal.style.display === 'flex') {
                        closeModal(modal.id);
                    }
                }
            }
        });

        // Add smooth animations
        document.addEventListener('DOMContentLoaded', function() {
            const cards = document.querySelectorAll('.stat-card, .filters-card, .table-container');
            cards.forEach((card, index) => {
                card.style.opacity = '0';
                card.style.transform = 'translateY(20px)';
                
                setTimeout(() => {
                    card.style.transition = 'all 0.6s ease';
                    card.style.opacity = '1';
                    card.style.transform = 'translateY(0)';
                }, index * 100);
            });
        });

        // Auto-set date range to current month
        document.addEventListener('DOMContentLoaded', function() {
            const dateFrom = document.getElementById('date_from');
            const dateTo = document.getElementById('date_to');
            
            if (dateFrom && !dateFrom.value) {
                const firstDay = new Date();
                firstDay.setDate(1);
                dateFrom.valueAsDate = firstDay;
            }
            
            if (dateTo && !dateTo.value) {
                dateTo.valueAsDate = new Date();
            }
        });

        // Real-time form validation
        document.addEventListener('DOMContentLoaded', function() {
            const qtyInput = document.getElementById('qty');
            if (qtyInput) {
                qtyInput.addEventListener('input', function() {
                    if (this.value < 1) {
                        this.style.borderColor = 'var(--danger)';
                    } else {
                        this.style.borderColor = '#e1e8ed';
                    }
                });
            }
        });

        // Auto-focus search input
        document.addEventListener('DOMContentLoaded', function() {
            const searchInput = document.getElementById('search');
            if (searchInput && !searchInput.value) {
                setTimeout(() => {
                    searchInput.focus();
                }, 300);
            }
        });

        // Auto-generate reference number
        document.addEventListener('DOMContentLoaded', function() {
            const referenceInput = document.getElementById('reference');
            if (referenceInput && !referenceInput.value) {
                const now = new Date();
                const timestamp = now.toISOString().slice(0,10).replace(/-/g, '') + 
                                now.getHours().toString().padStart(2, '0') +
                                now.getMinutes().toString().padStart(2, '0');
                referenceInput.value = 'TRX-' + timestamp;
            }
        });

        // Add this script to enhance the filter experience
document.addEventListener('DOMContentLoaded', function() {
    // Auto-submit date range when both dates are selected
    const dateFrom = document.getElementById('date_from');
    const dateTo = document.getElementById('date_to');
    
    if (dateFrom && dateTo) {
        dateFrom.addEventListener('change', function() {
            if (dateTo.value) {
                document.querySelector('form').submit();
            }
        });
        
        dateTo.addEventListener('change', function() {
            if (dateFrom.value) {
                document.querySelector('form').submit();
            }
        });
    }
    
    // Clear filters with confirmation
    const clearBtn = document.querySelector('a[href="?type=OUT"]');
    if (clearBtn) {
        clearBtn.addEventListener('click', function(e) {
            if (document.getElementById('search').value || 
                document.getElementById('item').value || 
                document.getElementById('date_from').value || 
                document.getElementById('date_to').value) {
                if (!confirm('Clear all filters?')) {
                    e.preventDefault();
                }
            }
        });
    }
    
    // Display active filter count
    function countActiveFilters() {
        let count = 0;
        if (document.getElementById('search').value) count++;
        if (document.getElementById('item').value) count++;
        if (document.getElementById('date_from').value) count++;
        if (document.getElementById('date_to').value) count++;
        
        return count;
    }
    
    // Update filter button text with count
    const filterBtn = document.querySelector('button[type="submit"]');
    if (filterBtn) {
        const filterCount = countActiveFilters();
        if (filterCount > 0) {
            filterBtn.innerHTML = `<i class="fas fa-filter"></i> Apply Filters (${filterCount} active)`;
        }
    }
});
    </script>
</body>
</html>