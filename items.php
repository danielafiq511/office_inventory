<?php
session_start();
require_once 'config/database.php';
// Set timezone to Malaysia
date_default_timezone_set('Asia/Kuala_Lumpur');

// Check if user is logged in
if (!isset($_SESSION['logged_in']) || $_SESSION['logged_in'] !== true || $_SESSION['role'] !== 'admin') {
    header('Location: login.php');
    exit();
}

$user_role = $_SESSION['role'];
$full_name = $_SESSION['full_name'];
$user_id = $_SESSION['user_id'];

$message = '';
$message_type = '';

// Handle form actions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['add_item'])) {
        try {
            $sku = trim($_POST['sku']);
            $name = trim($_POST['name']);
            $category_id = $_POST['category_id'] ?: null;
            $unit = trim($_POST['unit']);
            $reorder_level = intval($_POST['reorder_level']);
            $location = trim($_POST['location']);
            $initial_stock = intval($_POST['initial_stock']);

            // Check if SKU already exists
            $check_stmt = $pdo->prepare("SELECT id FROM items WHERE sku = ?");
            $check_stmt->execute([$sku]);
            
            if ($check_stmt->rowCount() > 0) {
                $message = "❌ Error: SKU already exists. Please use a unique SKU.";
                $message_type = "error";
            } else {
                $pdo->beginTransaction();
                
                // Insert item
                $stmt = $pdo->prepare("INSERT INTO items (sku, name, category_id, unit, reorder_level, location, created_at) VALUES (?, ?, ?, ?, ?, ?, NOW())");
                $stmt->execute([$sku, $name, $category_id, $unit, $reorder_level, $location]);
                $item_id = $pdo->lastInsertId();
                
                // If initial stock is provided, create stock transaction
                if ($initial_stock > 0) {
                    $reference = 'INITIAL-' . date('Ymd') . '-' . strtoupper(substr(uniqid(), -6));
                    $notes = "Initial stock for new item";
                    
                    $stmt = $pdo->prepare("
                        INSERT INTO stock_transactions 
                        (item_id, qty, type, reference, notes, user_id, status, trans_date, approved_by, approved_at)
                        VALUES (?, ?, 'IN', ?, ?, ?, 'approved', NOW(), ?, NOW())
                    ");
                    $stmt->execute([$item_id, $initial_stock, $reference, $notes, $user_id, $user_id]);
                }
                
                $pdo->commit();
                $message = "✅ Item '{$name}' added successfully" . ($initial_stock > 0 ? " with {$initial_stock} units initial stock!" : "!");
                $message_type = "success";
            }
        } catch (PDOException $e) {
            if (isset($pdo) && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $message = "❌ Error adding item: " . $e->getMessage();
            $message_type = "error";
        }
        
    } elseif (isset($_POST['update_item'])) {
        try {
            $item_id = $_POST['item_id'];
            $sku = trim($_POST['sku']);
            $name = trim($_POST['name']);
            $category_id = $_POST['category_id'] ?: null;
            $unit = trim($_POST['unit']);
            $reorder_level = intval($_POST['reorder_level']);
            $location = trim($_POST['location']);

            // Check if SKU already exists (excluding current item)
            $check_stmt = $pdo->prepare("SELECT id FROM items WHERE sku = ? AND id != ?");
            $check_stmt->execute([$sku, $item_id]);
            
            if ($check_stmt->rowCount() > 0) {
                $message = "❌ Error: SKU already exists. Please use a unique SKU.";
                $message_type = "error";
            } else {
                $stmt = $pdo->prepare("UPDATE items SET sku = ?, name = ?, category_id = ?, unit = ?, reorder_level = ?, location = ? WHERE id = ?");
                $stmt->execute([$sku, $name, $category_id, $unit, $reorder_level, $location, $item_id]);
                
                $message = "✅ Item '{$name}' updated successfully!";
                $message_type = "success";
            }
        } catch (PDOException $e) {
            $message = "❌ Error updating item: " . $e->getMessage();
            $message_type = "error";
        }
        
    } elseif (isset($_POST['delete_item'])) {
        try {
            $item_id = $_POST['item_id'];
            
            // Check if item has transactions
            $check_stmt = $pdo->prepare("SELECT COUNT(*) as transaction_count FROM stock_transactions WHERE item_id = ?");
            $check_stmt->execute([$item_id]);
            $result = $check_stmt->fetch();
            
            if ($result['transaction_count'] > 0) {
                $message = "❌ Cannot delete item. There are transactions linked to this item.";
                $message_type = "error";
            } else {
                $stmt = $pdo->prepare("DELETE FROM items WHERE id = ?");
                $stmt->execute([$item_id]);
                
                $message = "✅ Item deleted successfully!";
                $message_type = "success";
            }
        } catch (PDOException $e) {
            $message = "❌ Error deleting item: " . $e->getMessage();
            $message_type = "error";
        }
        
    } elseif (isset($_POST['adjust_stock'])) {
        try {
            $item_id = $_POST['item_id'];
            $adjustment_type = $_POST['adjustment_type'];
            $quantity = intval($_POST['quantity']);
            $notes = trim($_POST['notes']);
            
            if ($quantity <= 0) {
                throw new Exception("❌ Quantity must be greater than 0.");
            }
            
            // Get item name for reference
            $stmt = $pdo->prepare("SELECT name, sku FROM items WHERE id = ?");
            $stmt->execute([$item_id]);
            $item = $stmt->fetch();
            
            if (!$item) {
                throw new Exception("❌ Item not found.");
            }
            
            $pdo->beginTransaction();
            
            // Create stock transaction
            $reference = 'ADJ-' . strtoupper($adjustment_type) . '-' . date('Ymd') . '-' . strtoupper(substr(uniqid(), -6));
            $type = ($adjustment_type === 'increase') ? 'IN' : 'OUT';
            
            $stmt = $pdo->prepare("
                INSERT INTO stock_transactions 
                (item_id, qty, type, reference, notes, user_id, status, trans_date, approved_by, approved_at)
                VALUES (?, ?, ?, ?, ?, ?, 'approved', NOW(), ?, NOW())
            ");
            $stmt->execute([$item_id, $quantity, $type, $reference, $notes, $user_id, $user_id]);
            
            // Create audit log
            $stmt = $pdo->prepare("
                INSERT INTO audit_logs 
                (user_id, user_name, user_role, action_type, action_description, item_id, item_name, created_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, NOW())
            ");
            $action_type = ($adjustment_type === 'increase') ? 'STOCK_IN' : 'STOCK_OUT';
            $action_desc = ($adjustment_type === 'increase') 
                ? "Stock increased by {$quantity} units for {$item['name']}"
                : "Stock decreased by {$quantity} units for {$item['name']}";
            
            $stmt->execute([$user_id, $full_name, $user_role, $action_type, $action_desc, $item_id, $item['name']]);
            
            $pdo->commit();
            
            $message = "✅ Stock " . ($adjustment_type === 'increase' ? 'increased' : 'decreased') . " by {$quantity} units for '{$item['name']}'!";
            $message_type = "success";
            
        } catch (Exception $e) {
            if (isset($pdo) && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $message = $e->getMessage();
            $message_type = "error";
        }
    }
    
    // Redirect to avoid form resubmission
    header("Location: items.php?" . ($message ? "message=" . urlencode($message) . "&type=" . $message_type : ""));
    exit();
}

// Get message from URL
if (isset($_GET['message'])) {
    $message = urldecode($_GET['message']);
    $message_type = $_GET['type'] ?? 'info';
}

// Get filter parameters
$category_filter = isset($_GET['category']) ? intval($_GET['category']) : '';
$stock_filter = isset($_GET['stock']) ? $_GET['stock'] : '';
$search_term = isset($_GET['search']) ? trim($_GET['search']) : '';

// Build query with filters
$query = "
    SELECT 
        i.*, 
        c.name as category_name,
        c.color as category_color,
        (
            SELECT COALESCE(SUM(CASE WHEN st.type = 'IN' AND st.status = 'approved' THEN st.qty ELSE 0 END), 0) - 
                   COALESCE(SUM(CASE WHEN st.type = 'OUT' AND st.status = 'approved' THEN st.qty ELSE 0 END), 0)
            FROM stock_transactions st
            WHERE st.item_id = i.id
        ) as current_stock,
        (
            SELECT COUNT(*) 
            FROM stock_transactions st 
            WHERE st.item_id = i.id AND st.status = 'pending'
        ) as pending_transactions
    FROM items i
    LEFT JOIN categories c ON i.category_id = c.id
";

$where_conditions = [];
$params = [];

// Add search filter
if (!empty($search_term)) {
    $where_conditions[] = "(i.name LIKE ? OR i.sku LIKE ? OR i.location LIKE ?)";
    $search_param = "%{$search_term}%";
    $params[] = $search_param;
    $params[] = $search_param;
    $params[] = $search_param;
}

// Add category filter
if (!empty($category_filter)) {
    $where_conditions[] = "i.category_id = ?";
    $params[] = $category_filter;
}

// Add stock filter
if (!empty($stock_filter)) {
    if ($stock_filter === 'low') {
        $where_conditions[] = "(
            SELECT COALESCE(SUM(CASE WHEN st.type = 'IN' AND st.status = 'approved' THEN st.qty ELSE 0 END), 0) - 
                   COALESCE(SUM(CASE WHEN st.type = 'OUT' AND st.status = 'approved' THEN st.qty ELSE 0 END), 0)
            FROM stock_transactions st
            WHERE st.item_id = i.id
        ) <= i.reorder_level AND i.reorder_level > 0";
    } elseif ($stock_filter === 'out') {
        $where_conditions[] = "(
            SELECT COALESCE(SUM(CASE WHEN st.type = 'IN' AND st.status = 'approved' THEN st.qty ELSE 0 END), 0) - 
                   COALESCE(SUM(CASE WHEN st.type = 'OUT' AND st.status = 'approved' THEN st.qty ELSE 0 END), 0)
            FROM stock_transactions st
            WHERE st.item_id = i.id
        ) = 0";
    } elseif ($stock_filter === 'healthy') {
        $where_conditions[] = "(
            SELECT COALESCE(SUM(CASE WHEN st.type = 'IN' AND st.status = 'approved' THEN st.qty ELSE 0 END), 0) - 
                   COALESCE(SUM(CASE WHEN st.type = 'OUT' AND st.status = 'approved' THEN st.qty ELSE 0 END), 0)
            FROM stock_transactions st
            WHERE st.item_id = i.id
        ) > i.reorder_level OR i.reorder_level = 0";
    }
}

// Complete query
if (!empty($where_conditions)) {
    $query .= " WHERE " . implode(" AND ", $where_conditions);
}

$query .= " ORDER BY i.name";

try {
    $stmt = $pdo->prepare($query);
    $stmt->execute($params);
    $items = $stmt->fetchAll();

    // Get categories for dropdown
    $categories_stmt = $pdo->query("SELECT * FROM categories ORDER BY name");
    $categories = $categories_stmt->fetchAll();

    // Get statistics
    $total_items = count($items);
    $low_stock_count = 0;
    $out_of_stock_count = 0;
    $total_stock_value = 0;

    foreach ($items as $item) {
        if ($item['current_stock'] <= $item['reorder_level'] && $item['reorder_level'] > 0) {
            $low_stock_count++;
        }
        if ($item['current_stock'] == 0) {
            $out_of_stock_count++;
        }
    }

} catch (PDOException $e) {
    error_log("Items page error: " . $e->getMessage());
    $message = "Unable to load items data.";
    $message_type = "error";
    $items = [];
    $categories = [];
}

// Get item details for editing
$edit_item = null;
if (isset($_GET['edit'])) {
    $edit_id = intval($_GET['edit']);
    $stmt = $pdo->prepare("SELECT * FROM items WHERE id = ?");
    $stmt->execute([$edit_id]);
    $edit_item = $stmt->fetch();
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Manage Items - Office Inventory System</title>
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

        /* Welcome Section */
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

        /* Message Alerts */
        .alert {
            padding: 1rem 1.5rem;
            border-radius: var(--border-radius);
            margin-bottom: 1.5rem;
            display: flex;
            align-items: center;
            gap: 1rem;
            animation: fadeIn 0.5s ease-in-out;
        }

        .alert-success {
            background: linear-gradient(135deg, #d1fae5, #a7f3d0);
            border: 1px solid #10b981;
            color: #065f46;
        }

        .alert-error {
            background: linear-gradient(135deg, #fee2e2, #fecaca);
            border: 1px solid #ef4444;
            color: #7f1d1d;
        }

        /* Page Header */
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
            font-size: 1.8rem;
            font-weight: 700;
            display: flex;
            align-items: center;
            gap: 0.75rem;
        }

        .btn {
            padding: 0.875rem 1.75rem;
            border-radius: 8px;
            font-weight: 600;
            cursor: pointer;
            transition: var(--transition);
            border: none;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 0.5rem;
        }

        .btn-primary {
            background: linear-gradient(135deg, var(--primary), var(--primary-light));
            color: white;
        }

        .btn-primary:hover {
            transform: translateY(-2px);
            box-shadow: 0 4px 12px rgba(255, 0, 0, 0.3);
        }

        .btn-success {
            background: linear-gradient(135deg, var(--success), #06D6A0);
            color: white;
        }

        .btn-success:hover {
            transform: translateY(-2px);
            box-shadow: 0 4px 12px rgba(76, 201, 240, 0.3);
        }

        .btn-warning {
            background: linear-gradient(135deg, var(--warning), #FF6B9D);
            color: white;
        }

        .btn-warning:hover {
            transform: translateY(-2px);
            box-shadow: 0 4px 12px rgba(247, 37, 133, 0.3);
        }

        .btn-danger {
            background: linear-gradient(135deg, var(--danger), #c1121f);
            color: white;
        }

        .btn-danger:hover {
            transform: translateY(-2px);
            box-shadow: 0 4px 12px rgba(230, 57, 70, 0.3);
        }

        .btn-sm {
            padding: 0.5rem 1rem;
            font-size: 0.8rem;
        }

        /* Statistics Cards */
        .stats-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
            gap: 1.5rem;
            margin-bottom: 2rem;
        }

        .stat-card {
            background: white;
            padding: 1.5rem;
            border-radius: var(--border-radius);
            box-shadow: var(--shadow);
            text-align: center;
            border-left: 4px solid;
            transition: var(--transition);
            cursor: pointer;
        }

        .stat-card:hover {
            transform: translateY(-3px);
            box-shadow: 0 6px 20px rgba(0,0,0,0.12);
        }

        .stat-card.total { border-left-color: var(--primary); }
        .stat-card.warning { border-left-color: var(--warning); }
        .stat-card.danger { border-left-color: var(--danger); }
        .stat-card.success { border-left-color: var(--success); }

        .stat-icon {
            font-size: 2rem;
            margin-bottom: 0.5rem;
        }

        .stat-card.total .stat-icon { color: var(--primary); }
        .stat-card.warning .stat-icon { color: var(--warning); }
        .stat-card.danger .stat-icon { color: var(--danger); }
        .stat-card.success .stat-icon { color: var(--success); }

        .stat-number {
            font-size: 2rem;
            font-weight: 700;
            margin-bottom: 0.25rem;
            line-height: 1;
        }

        .stat-card.total .stat-number { color: var(--primary); }
        .stat-card.warning .stat-number { color: var(--warning); }
        .stat-card.danger .stat-number { color: var(--danger); }
        .stat-card.success .stat-number { color: var(--success); }

        .stat-label {
            color: var(--gray);
            font-size: 0.85rem;
            font-weight: 500;
        }

        /* Filters Card */
        .filters-card {
            background: white;
            padding: 1.5rem;
            border-radius: var(--border-radius);
            box-shadow: var(--shadow);
            margin-bottom: 2rem;
        }

        .filters-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
            gap: 1rem;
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
        }

        .form-control:focus {
            outline: none;
            border-color: var(--primary);
            box-shadow: 0 0 0 3px rgba(255, 0, 0, 0.1);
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

        /* Table Container */
        .table-container {
            background: white;
            border-radius: var(--border-radius);
            box-shadow: var(--shadow);
            overflow: hidden;
            margin-bottom: 2rem;
        }

        .table {
            width: 100%;
            border-collapse: collapse;
        }

        .table th {
            background: linear-gradient(135deg, var(--primary), var(--primary-light));
            color: white;
            font-weight: 600;
            padding: 1.2rem 1rem;
            text-align: left;
        }

        .table td {
            padding: 1.2rem 1rem;
            border-bottom: 1px solid #e1e8ed;
            vertical-align: middle;
        }

        .table tr:hover {
            background: #f8f9fa;
        }

        /* Stock Level Badges */
        .stock-level {
            font-weight: 600;
            padding: 0.4rem 0.8rem;
            border-radius: 20px;
            font-size: 0.8rem;
            display: inline-flex;
            align-items: center;
            gap: 0.3rem;
        }

        .stock-low {
            background: rgba(247, 37, 133, 0.1);
            color: var(--warning);
            border: 1px solid rgba(247, 37, 133, 0.2);
        }

        .stock-out {
            background: rgba(230, 57, 70, 0.1);
            color: var(--danger);
            border: 1px solid rgba(230, 57, 70, 0.2);
        }

        .stock-healthy {
            background: rgba(76, 201, 240, 0.1);
            color: var(--success);
            border: 1px solid rgba(76, 201, 240, 0.2);
        }

        /* Action Buttons */
        .action-buttons {
            display: flex;
            gap: 0.5rem;
            flex-wrap: wrap;
        }

        /* Badges */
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
            background: rgba(255, 0, 0, 0.1);
            color: var(--primary);
        }

        .badge-warning {
            background: rgba(247, 37, 133, 0.1);
            color: var(--warning);
        }

        .badge-danger {
            background: rgba(230, 57, 70, 0.1);
            color: var(--danger);
        }

        .badge-success {
            background: rgba(76, 201, 240, 0.1);
            color: var(--success);
        }

        .category-color {
            display: inline-block;
            width: 12px;
            height: 12px;
            border-radius: 50%;
            margin-right: 0.5rem;
            vertical-align: middle;
        }

        /* Stock Actions */
        .stock-actions {
            display: flex;
            gap: 0.5rem;
            margin-top: 0.5rem;
        }

        .stock-action-btn {
            padding: 0.25rem 0.75rem;
            border-radius: 4px;
            border: 1px solid;
            background: transparent;
            cursor: pointer;
            font-size: 0.8rem;
            display: flex;
            align-items: center;
            gap: 0.25rem;
            transition: var(--transition);
        }

        .stock-in-btn {
            color: var(--success);
            border-color: var(--success);
        }

        .stock-in-btn:hover {
            background: rgba(76, 201, 240, 0.1);
        }

        .stock-out-btn {
            color: var(--danger);
            border-color: var(--danger);
        }

        .stock-out-btn:hover {
            background: rgba(230, 57, 70, 0.1);
        }

        /* Item Details */
        .item-details {
            display: flex;
            flex-direction: column;
            gap: 0.25rem;
        }

        .item-name {
            font-weight: 600;
            color: var(--dark);
        }

        .item-sku {
            font-size: 0.8rem;
            color: var(--gray);
        }

        /* Empty State */
        .empty-state {
            text-align: center;
            padding: 3rem 2rem;
            color: var(--gray);
        }

        .empty-state-icon {
            font-size: 3rem;
            margin-bottom: 1rem;
            opacity: 0.5;
        }

        /* Modal Styles */
        .modal {
            display: none;
            position: fixed;
            top: 0;
            left: 0;
            width: 100%;
            height: 100%;
            background: rgba(0,0,0,0.5);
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
            font-size: 1.3rem;
            color: var(--dark);
            font-weight: 600;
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
        }

        .close-btn:hover {
            background: rgba(230, 57, 70, 0.1);
            color: var(--danger);
        }

        .form-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(250px, 1fr));
            gap: 1rem;
            margin-bottom: 1.5rem;
        }

        /* Responsive adjustments */
        @media (max-width: 1200px) {
            .form-grid {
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

            .filters-grid {
                grid-template-columns: 1fr;
            }

            .page-header {
                flex-direction: column;
                align-items: stretch;
            }
            
            .action-buttons {
                flex-direction: column;
            }
            
            .table-container {
                overflow-x: auto;
            }

            .table {
                min-width: 800px;
            }
        }

        @media (max-width: 480px) {
            .nav-link, .logout-btn {
                padding: 0.5rem 0.8rem;
                font-size: 0.9rem;
            }

            .modal-content {
                padding: 1.5rem;
            }
        }

        /* Animations */
        @keyframes fadeIn {
            from { opacity: 0; transform: translateY(10px); }
            to { opacity: 1; transform: translateY(0); }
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
    </style>
</head>
<body>
    <!-- Header/Navbar - with Inventory Dropdown -->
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

        <?php 
        $current_page = basename($_SERVER['PHP_SELF']);
        $is_inventory_active = ($current_page == 'admin_stockin.php' || $current_page == 'admin_stockout.php');
        ?>

        <div class="nav-menu">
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
            <p>Manage your inventory items, track stock levels, and maintain product information</p>
            <div class="malaysia-time-display">
                <i class="fas fa-globe-asia"></i>
                <span id="malaysia-time"><?php echo date('h:i:s A'); ?></span>
                <span class="timezone-label">MYT</span>
                <span class="live-indicator"></span>
            </div>
        </div>

        <?php if ($message): ?>
            <div class="alert alert-<?php echo $message_type === 'error' ? 'error' : 'success'; ?>">
                <div class="alert-icon">
                    <i class="fas <?php echo $message_type === 'error' ? 'fa-exclamation-triangle' : 'fa-check-circle'; ?>"></i>
                </div>
                <div>
                    <?php echo htmlspecialchars($message); ?>
                </div>
            </div>
        <?php endif; ?>

        <!-- Page Header -->
        <div class="page-header">
            <h2 class="page-title"><i class="fas fa-boxes"></i> Manage Items & Stock</h2>
            <button class="btn btn-primary" onclick="openModal('addItemModal')">
                <i class="fas fa-plus"></i> Add New Item
            </button>
        </div>

        <!-- Statistics Cards -->
        <div class="stats-grid">
            <div class="stat-card total">
                <div class="stat-icon">
                    <i class="fas fa-boxes"></i>
                </div>
                <div class="stat-number"><?php echo $total_items; ?></div>
                <div class="stat-label">Total Items</div>
            </div>
            <div class="stat-card warning">
                <div class="stat-icon">
                    <i class="fas fa-exclamation-triangle"></i>
                </div>
                <div class="stat-number"><?php echo $low_stock_count; ?></div>
                <div class="stat-label">Low Stock Items</div>
            </div>
            <div class="stat-card danger">
                <div class="stat-icon">
                    <i class="fas fa-times-circle"></i>
                </div>
                <div class="stat-number"><?php echo $out_of_stock_count; ?></div>
                <div class="stat-label">Out of Stock</div>
            </div>
            <div class="stat-card success">
                <div class="stat-icon">
                    <i class="fas fa-check-circle"></i>
                </div>
                <div class="stat-number"><?php echo $total_items - $low_stock_count - $out_of_stock_count; ?></div>
                <div class="stat-label">Healthy Stock</div>
            </div>
        </div>

        <!-- Filters Card -->
        <div class="filters-card">
            <form method="GET" action="">
                <div class="filters-grid">
                    <div class="form-group search-box">
                        <label for="search"><i class="fas fa-search"></i> Search Items</label>
                        <div class="search-icon"><i class="fas fa-search"></i></div>
                        <input type="text" id="search" name="search" class="form-control search-input" 
                               placeholder="Search by name, SKU, or location..." 
                               value="<?php echo htmlspecialchars($search_term); ?>">
                    </div>
                    
                    <div class="form-group">
                        <label for="category"><i class="fas fa-tags"></i> Category</label>
                        <select id="category" name="category" class="form-control">
                            <option value="">All Categories</option>
                            <?php foreach ($categories as $category): ?>
                                <option value="<?php echo $category['id']; ?>" 
                                    <?php echo $category_filter == $category['id'] ? 'selected' : ''; ?>>
                                    <?php echo htmlspecialchars($category['name']); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    
                    <div class="form-group">
                        <label for="stock"><i class="fas fa-chart-bar"></i> Stock Level</label>
                        <select id="stock" name="stock" class="form-control">
                            <option value="">All Stock Levels</option>
                            <option value="healthy" <?php echo $stock_filter === 'healthy' ? 'selected' : ''; ?>>Healthy Stock</option>
                            <option value="low" <?php echo $stock_filter === 'low' ? 'selected' : ''; ?>>Low Stock</option>
                            <option value="out" <?php echo $stock_filter === 'out' ? 'selected' : ''; ?>>Out of Stock</option>
                        </select>
                    </div>
                    
                    <div class="form-group">
                        <label>&nbsp;</label>
                        <button type="submit" class="btn btn-primary" style="width: 100%;">
                            <i class="fas fa-filter"></i> Apply Filters
                        </button>
                    </div>
                    
                    <?php if ($search_term || $category_filter || $stock_filter): ?>
                    <div class="form-group">
                        <label>&nbsp;</label>
                        <a href="items.php" class="btn" style="width: 100%; background: var(--gray); color: white;">
                            <i class="fas fa-times"></i> Clear Filters
                        </a>
                    </div>
                    <?php endif; ?>
                </div>
            </form>
        </div>

        <!-- Items Table -->
        <div class="table-container">
            <?php if (!empty($items)): ?>
                <table class="table">
                    <thead>
                        <tr>
                            <th>Item Details</th>
                            <th>Category</th>
                            <th>Stock Level</th>
                            <th>Unit</th>
                            <th>Reorder Level</th>
                            <th>Location</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($items as $item): ?>
                            <?php
                            // Determine stock level class
                            $stock_class = 'stock-healthy';
                            $stock_text = 'Healthy';
                            $stock_icon = 'fa-check-circle';
                            
                            if ($item['current_stock'] == 0) {
                                $stock_class = 'stock-out';
                                $stock_text = 'Out of Stock';
                                $stock_icon = 'fa-times-circle';
                            } elseif ($item['current_stock'] <= $item['reorder_level'] && $item['reorder_level'] > 0) {
                                $stock_class = 'stock-low';
                                $stock_text = 'Low Stock';
                                $stock_icon = 'fa-exclamation-triangle';
                            }
                            ?>
                            <tr>
                                <td>
                                    <div class="item-details">
                                        <div class="item-name"><?php echo htmlspecialchars($item['name']); ?></div>
                                        <div class="item-sku">SKU: <?php echo htmlspecialchars($item['sku']); ?></div>
                                        <div class="stock-actions">
                                            <button class="stock-action-btn stock-in-btn" onclick="openStockModal(<?php echo $item['id']; ?>, 'increase', '<?php echo addslashes($item['name']); ?>', <?php echo $item['current_stock']; ?>)">
                                                <i class="fas fa-plus"></i> Add Stock
                                            </button>
                                            <button class="stock-action-btn stock-out-btn" onclick="openStockModal(<?php echo $item['id']; ?>, 'decrease', '<?php echo addslashes($item['name']); ?>', <?php echo $item['current_stock']; ?>)">
                                                <i class="fas fa-minus"></i> Remove Stock
                                            </button>
                                        </div>
                                    </div>
                                </td>
                                <td>
                                    <?php if ($item['category_name']): ?>
                                        <span class="badge" style="background: <?php echo $item['category_color']; ?>20; color: <?php echo $item['category_color']; ?>;">
                                            <span class="category-color" style="background: <?php echo $item['category_color']; ?>;"></span>
                                            <?php echo htmlspecialchars($item['category_name']); ?>
                                        </span>
                                    <?php else: ?>
                                        <span class="badge" style="background: #f8f9fa; color: #6c757d;">
                                            <i class="fas fa-question-circle"></i> Uncategorized
                                        </span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <span class="stock-level <?php echo $stock_class; ?>">
                                        <i class="fas <?php echo $stock_icon; ?>"></i>
                                        <?php echo $item['current_stock']; ?>
                                    </span>
                                    <div style="font-size: 0.8rem; color: var(--gray); margin-top: 0.25rem;">
                                        <?php echo $stock_text; ?>
                                        <?php if ($item['pending_transactions'] > 0): ?>
                                            <br><small style="color: var(--warning);"><i class="fas fa-clock"></i> <?php echo $item['pending_transactions']; ?> pending</small>
                                        <?php endif; ?>
                                    </div>
                                </td>
                                <td>
                                    <?php if ($item['unit']): ?>
                                        <span class="badge badge-success">
                                            <?php echo htmlspecialchars($item['unit']); ?>
                                        </span>
                                    <?php else: ?>
                                        <span style="color: var(--gray);">N/A</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <span class="badge badge-warning">
                                        <?php echo $item['reorder_level']; ?>
                                    </span>
                                </td>
                                <td>
                                    <?php if ($item['location']): ?>
                                        <span class="badge badge-primary">
                                            <i class="fas fa-map-marker-alt"></i> <?php echo htmlspecialchars($item['location']); ?>
                                        </span>
                                    <?php else: ?>
                                        <span style="color: var(--gray);">N/A</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <div class="action-buttons">
                                        <button class="btn btn-warning btn-sm" onclick="editItem(<?php echo $item['id']; ?>)">
                                            <i class="fas fa-edit"></i> Edit
                                        </button>
                                        <form method="POST" style="display: inline;" onsubmit="return confirm('Are you sure? This will delete the item permanently.')">
                                            <input type="hidden" name="item_id" value="<?php echo $item['id']; ?>">
                                            <button type="submit" name="delete_item" class="btn btn-danger btn-sm">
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
                        <i class="fas fa-box-open"></i>
                    </div>
                    <h3>No Items Found</h3>
                    <p><?php echo ($search_term || $category_filter || $stock_filter) ? 'Try adjusting your filters.' : 'Get started by adding your first inventory item.'; ?></p>
                    <?php if (!($search_term || $category_filter || $stock_filter)): ?>
                        <button class="btn btn-primary" onclick="openModal('addItemModal')" style="margin-top: 1rem;">
                            <i class="fas fa-plus"></i> Add Your First Item
                        </button>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <!-- Add Item Modal -->
    <div id="addItemModal" class="modal">
        <div class="modal-content">
            <div class="modal-header">
                <h3 class="modal-title"><i class="fas fa-plus"></i> Add New Item</h3>
                <button class="close-btn" onclick="closeModal('addItemModal')">&times;</button>
            </div>
            <form method="POST" id="addItemForm">
                <div class="form-grid">
                    <div class="form-group">
                        <label for="sku"><i class="fas fa-barcode"></i> SKU *</label>
                        <input type="text" id="sku" name="sku" class="form-control" required 
                               placeholder="e.g., ITM-001">
                    </div>
                    <div class="form-group">
                        <label for="name"><i class="fas fa-tag"></i> Item Name *</label>
                        <input type="text" id="name" name="name" class="form-control" required 
                               placeholder="Enter item name">
                    </div>
                    <div class="form-group">
                        <label for="category_id"><i class="fas fa-tags"></i> Category</label>
                        <select id="category_id" name="category_id" class="form-control">
                            <option value="">Select Category</option>
                            <?php foreach ($categories as $category): ?>
                                <option value="<?php echo $category['id']; ?>" style="color: <?php echo $category['color']; ?>;">
                                    <?php echo htmlspecialchars($category['name']); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label for="unit"><i class="fas fa-balance-scale"></i> Unit</label>
                        <input type="text" id="unit" name="unit" class="form-control" 
                               placeholder="e.g., pieces, boxes, kg">
                    </div>
                    <div class="form-group">
                        <label for="reorder_level"><i class="fas fa-exclamation-triangle"></i> Reorder Level</label>
                        <input type="number" id="reorder_level" name="reorder_level" class="form-control" 
                               value="10" min="0" placeholder="Alert when stock reaches this level">
                    </div>
                    <div class="form-group">
                        <label for="location"><i class="fas fa-map-marker-alt"></i> Location</label>
                        <input type="text" id="location" name="location" class="form-control" 
                               placeholder="e.g., Shelf A1, Cabinet B2">
                    </div>
                    <div class="form-group">
                        <label for="initial_stock"><i class="fas fa-boxes"></i> Initial Stock</label>
                        <input type="number" id="initial_stock" name="initial_stock" class="form-control" 
                               value="0" min="0" placeholder="Initial stock quantity (optional)">
                    </div>
                </div>
                <div style="display: flex; gap: 1rem; justify-content: flex-end; margin-top: 1.5rem;">
                    <button type="button" class="btn" onclick="closeModal('addItemModal')" 
                            style="background: var(--gray); color: white;">
                        <i class="fas fa-times"></i> Cancel
                    </button>
                    <button type="submit" name="add_item" class="btn btn-success">
                        <i class="fas fa-check"></i> Add Item
                    </button>
                </div>
            </form>
        </div>
    </div>

    <!-- Edit Item Modal -->
    <?php if ($edit_item): ?>
    <div id="editItemModal" class="modal" style="display: flex;">
        <div class="modal-content">
            <div class="modal-header">
                <h3 class="modal-title"><i class="fas fa-edit"></i> Edit Item</h3>
                <button class="close-btn" onclick="closeModal('editItemModal')">&times;</button>
            </div>
            <form method="POST">
                <input type="hidden" name="item_id" value="<?php echo $edit_item['id']; ?>">
                <div class="form-grid">
                    <div class="form-group">
                        <label for="edit_sku"><i class="fas fa-barcode"></i> SKU *</label>
                        <input type="text" id="edit_sku" name="sku" class="form-control" 
                               value="<?php echo htmlspecialchars($edit_item['sku']); ?>" required>
                    </div>
                    <div class="form-group">
                        <label for="edit_name"><i class="fas fa-tag"></i> Item Name *</label>
                        <input type="text" id="edit_name" name="name" class="form-control" 
                               value="<?php echo htmlspecialchars($edit_item['name']); ?>" required>
                    </div>
                    <div class="form-group">
                        <label for="edit_category_id"><i class="fas fa-tags"></i> Category</label>
                        <select id="edit_category_id" name="category_id" class="form-control">
                            <option value="">Select Category</option>
                            <?php foreach ($categories as $category): ?>
                                <option value="<?php echo $category['id']; ?>" 
                                    <?php echo $edit_item['category_id'] == $category['id'] ? 'selected' : ''; ?>
                                    style="color: <?php echo $category['color']; ?>;">
                                    <?php echo htmlspecialchars($category['name']); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label for="edit_unit"><i class="fas fa-balance-scale"></i> Unit</label>
                        <input type="text" id="edit_unit" name="unit" class="form-control" 
                               value="<?php echo htmlspecialchars($edit_item['unit']); ?>">
                    </div>
                    <div class="form-group">
                        <label for="edit_reorder_level"><i class="fas fa-exclamation-triangle"></i> Reorder Level</label>
                        <input type="number" id="edit_reorder_level" name="reorder_level" class="form-control" 
                               value="<?php echo $edit_item['reorder_level']; ?>" min="0">
                    </div>
                    <div class="form-group">
                        <label for="edit_location"><i class="fas fa-map-marker-alt"></i> Location</label>
                        <input type="text" id="edit_location" name="location" class="form-control" 
                               value="<?php echo htmlspecialchars($edit_item['location']); ?>">
                    </div>
                </div>
                <div style="display: flex; gap: 1rem; justify-content: flex-end; margin-top: 1.5rem;">
                    <button type="button" class="btn" onclick="closeModal('editItemModal')" 
                            style="background: var(--gray); color: white;">
                        <i class="fas fa-times"></i> Cancel
                    </button>
                    <button type="submit" name="update_item" class="btn btn-success">
                        <i class="fas fa-check"></i> Update Item
                    </button>
                </div>
            </form>
        </div>
    </div>
    <?php endif; ?>

    <!-- Adjust Stock Modal -->
    <div id="adjustStockModal" class="modal">
        <div class="modal-content">
            <div class="modal-header">
                <h3 class="modal-title"><i class="fas fa-exchange-alt"></i> <span id="stockModalTitle">Adjust Stock</span></h3>
                <button class="close-btn" onclick="closeModal('adjustStockModal')">&times;</button>
            </div>
            <form method="POST" id="adjustStockForm">
                <input type="hidden" name="item_id" id="adjust_item_id">
                <input type="hidden" name="adjustment_type" id="adjustment_type">
                
                <div class="form-grid">
                    <div class="form-group">
                        <label><i class="fas fa-box"></i> Item</label>
                        <input type="text" class="form-control" id="adjust_item_name" readonly>
                    </div>
                    
                    <div class="form-group">
                        <label><i class="fas fa-boxes"></i> Current Stock</label>
                        <input type="text" class="form-control" id="current_stock_display" readonly>
                    </div>
                    
                    <div class="form-group">
                        <label for="quantity"><i class="fas fa-balance-scale"></i> Quantity *</label>
                        <input type="number" id="quantity" name="quantity" class="form-control" required 
                               min="1" placeholder="Enter quantity">
                    </div>
                    
                    <div class="form-group">
                        <label for="notes"><i class="fas fa-sticky-note"></i> Notes</label>
                        <textarea id="notes" name="notes" class="form-control" rows="3" 
                                  placeholder="Reason for stock adjustment..."></textarea>
                    </div>
                </div>
                
                <div style="display: flex; gap: 1rem; justify-content: flex-end; margin-top: 1.5rem;">
                    <button type="button" class="btn" onclick="closeModal('adjustStockModal')" 
                            style="background: var(--gray); color: white;">
                        <i class="fas fa-times"></i> Cancel
                    </button>
                    <button type="submit" name="adjust_stock" class="btn btn-success">
                        <i class="fas fa-check"></i> Confirm Adjustment
                    </button>
                </div>
            </form>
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

        // Modal functions
        function openModal(modalId) {
            document.getElementById(modalId).style.display = 'flex';
            document.body.style.overflow = 'hidden';
        }

        function closeModal(modalId) {
            document.getElementById(modalId).style.display = 'none';
            document.body.style.overflow = 'auto';
        }

        function editItem(itemId) {
            window.location.href = 'items.php?edit=' + itemId;
        }

        function openStockModal(itemId, type, itemName, currentStock) {
            document.getElementById('adjust_item_id').value = itemId;
            document.getElementById('adjustment_type').value = type;
            document.getElementById('adjust_item_name').value = itemName;
            document.getElementById('current_stock_display').value = currentStock + ' units';
            
            const title = type === 'increase' ? 'Add Stock' : 'Remove Stock';
            document.getElementById('stockModalTitle').textContent = title;
            
            // Set placeholder for quantity
            const quantityInput = document.getElementById('quantity');
            quantityInput.placeholder = type === 'increase' ? 'Quantity to add...' : 'Quantity to remove...';
            
            openModal('adjustStockModal');
            quantityInput.focus();
        }

        // Close modal when clicking outside
        window.onclick = function(event) {
            if (event.target.classList.contains('modal')) {
                const modals = document.getElementsByClassName('modal');
                for (let modal of modals) {
                    if (modal.style.display === 'flex') {
                        modal.style.display = 'none';
                        document.body.style.overflow = 'auto';
                    }
                }
            }
        }

        // Close modal with Escape key
        document.addEventListener('keydown', function(event) {
            if (event.key === 'Escape') {
                const modals = document.getElementsByClassName('modal');
                for (let modal of modals) {
                    if (modal.style.display === 'flex') {
                        modal.style.display = 'none';
                        document.body.style.overflow = 'auto';
                    }
                }
            }
        });

        // Auto-open edit modal if editing
        <?php if ($edit_item): ?>
            document.addEventListener('DOMContentLoaded', function() {
                openModal('editItemModal');
            });
        <?php endif; ?>

        // Form validation
        document.getElementById('addItemForm')?.addEventListener('submit', function(e) {
            const sku = document.getElementById('sku').value.trim();
            const name = document.getElementById('name').value.trim();
            
            if (!sku || !name) {
                e.preventDefault();
                alert('Please fill in all required fields.');
                return false;
            }
        });

        // Stock adjustment form validation
        document.getElementById('adjustStockForm')?.addEventListener('submit', function(e) {
            const quantity = parseInt(document.getElementById('quantity').value);
            const type = document.getElementById('adjustment_type').value;
            const currentStock = parseInt(document.getElementById('current_stock_display').value.split(' ')[0]);
            
            if (type === 'decrease' && quantity > currentStock) {
                e.preventDefault();
                alert('Cannot remove more stock than available!');
                return false;
            }
            
            if (quantity <= 0) {
                e.preventDefault();
                alert('Quantity must be greater than 0.');
                return false;
            }
        });

        // Auto-generate SKU suggestion
        document.getElementById('name')?.addEventListener('blur', function() {
            const name = this.value.trim();
            const skuInput = document.getElementById('sku');
            
            if (name && !skuInput.value) {
                // Generate a simple SKU from the name
                const sku = name.substring(0, 3).toUpperCase() + '-' + 
                           Math.floor(Math.random() * 9000 + 1000);
                skuInput.value = sku;
            }
        });

        // Quick filter by clicking on stats
        document.addEventListener('DOMContentLoaded', function() {
            const statCards = document.querySelectorAll('.stat-card');
            statCards.forEach(card => {
                card.addEventListener('click', function() {
                    const type = this.classList[1]; // total, warning, danger, success
                    let url = 'items.php?';
                    
                    switch(type) {
                        case 'warning':
                            url += 'stock=low';
                            break;
                        case 'danger':
                            url += 'stock=out';
                            break;
                        case 'success':
                            url += 'stock=healthy';
                            break;
                        default:
                            return;
                    }
                    
                    window.location.href = url;
                });
            });
        });

        // Real-time stock validation for decrease
        document.getElementById('quantity')?.addEventListener('input', function() {
            const type = document.getElementById('adjustment_type').value;
            const currentStock = parseInt(document.getElementById('current_stock_display').value.split(' ')[0]);
            
            if (type === 'decrease') {
                const quantity = parseInt(this.value) || 0;
                if (quantity > currentStock) {
                    this.style.borderColor = 'var(--danger)';
                    this.style.boxShadow = '0 0 0 3px rgba(230, 57, 70, 0.1)';
                } else {
                    this.style.borderColor = '';
                    this.style.boxShadow = '';
                }
            }
        });

        // Add fade-in animation to cards
        document.addEventListener('DOMContentLoaded', function() {
            const cards = document.querySelectorAll('.stat-card, .filters-card, .table-container');
            cards.forEach((card, index) => {
                card.style.animationDelay = `${index * 0.1}s`;
                card.classList.add('fade-in');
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