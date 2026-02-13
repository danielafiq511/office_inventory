<?php
session_start();
require_once 'config/database.php';
// Set timezone to Malaysia
date_default_timezone_set('Asia/Kuala_Lumpur');

// Check if user is logged in and is admin
if (!isset($_SESSION['logged_in']) || $_SESSION['logged_in'] !== true || $_SESSION['role'] !== 'admin') {
    header('Location: login.php');
    exit();
}

$user_role = $_SESSION['role'];
$full_name = $_SESSION['full_name'];
$user_id = $_SESSION['user_id'] ?? null;

// Handle form actions
$message = '';
$message_type = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['add_transaction'])) {
        try {
            // Get form data
            $item_id = intval($_POST['item_id']);
            $qty = intval($_POST['qty']);
            $recipient = trim($_POST['recipient']);
            $reference = trim($_POST['reference']);
            $notes = trim($_POST['notes']);
            $reason = trim($_POST['reason'] ?? '');
            
            // Validate inputs
            $errors = [];
            
            if ($item_id <= 0) {
                $errors[] = "Please select a valid item.";
            }
            
            if ($qty <= 0) {
                $errors[] = "Quantity must be greater than 0.";
            }
            
            if (empty($recipient)) {
                $errors[] = "Please enter a recipient name.";
            }
            
            if (empty($reference)) {
                // Auto-generate reference if not provided
                $reference = 'STOCK-OUT-' . date('YmdHis') . '-' . rand(1000, 9999);
            }
            
            if (empty($errors)) {
                // Begin transaction
                $pdo->beginTransaction();
                
                try {
                    // Get item details
                    $item_stmt = $pdo->prepare("SELECT name, sku, reorder_level FROM items WHERE id = ?");
                    $item_stmt->execute([$item_id]);
                    $item = $item_stmt->fetch();
                    
                    if (!$item) {
                        throw new Exception("Selected item not found.");
                    }
                    
                    $item_name = $item['name'];
                    
                    // Calculate current available stock (only from approved transactions)
                    $stock_stmt = $pdo->prepare("
                        SELECT 
                            COALESCE(SUM(CASE WHEN type = 'IN' AND status = 'approved' THEN qty ELSE 0 END), 0) -
                            COALESCE(SUM(CASE WHEN type = 'OUT' AND status = 'approved' THEN qty ELSE 0 END), 0) as available_stock
                        FROM stock_transactions 
                        WHERE item_id = ?
                    ");
                    $stock_stmt->execute([$item_id]);
                    $stock_result = $stock_stmt->fetch();
                    $available_stock = $stock_result['available_stock'] ?? 0;
                    
                    // Check if enough stock is available
                    if ($qty > $available_stock) {
                        throw new Exception("Insufficient stock. Available: {$available_stock} units.");
                    }
                    
                    // Prepare notes with recipient and reason
                    $full_notes = "Issued to: {$recipient}";
                    if (!empty($reason)) {
                        $full_notes .= " | Reason: {$reason}";
                    }
                    if (!empty($notes)) {
                        $full_notes .= " | Notes: {$notes}";
                    }
                    
                    // Insert stock transaction with auto-approval for admin
                    $stmt = $pdo->prepare("
                        INSERT INTO stock_transactions 
                        (item_id, qty, type, reference, notes, user_id, status, approved_by, approved_at) 
                        VALUES (?, ?, 'OUT', ?, ?, ?, 'approved', ?, NOW())
                    ");
                    
                    $stmt->execute([
                        $item_id, 
                        $qty, 
                        $reference, 
                        $full_notes, 
                        $user_id,
                        $user_id  // Admin auto-approves
                    ]);
                    
                    $transaction_id = $pdo->lastInsertId();
                    
                    // Calculate new stock after this transaction
                    $new_stock = $available_stock - $qty;
                    
                    // Insert into inventory_history
                    $history_stmt = $pdo->prepare("
                        INSERT INTO inventory_history 
                        (item_id, transaction_id, quantity_change, previous_qty, new_qty, action_type, performed_by, notes)
                        VALUES (?, ?, ?, ?, ?, 'STOCK_OUT', ?, ?)
                    ");
                    
                    $history_notes = "Stock Out to: {$recipient}" . (!empty($reason) ? " - Reason: {$reason}" : "");
                    $history_stmt->execute([
                        $item_id,
                        $transaction_id,
                        $qty,
                        $available_stock,
                        $new_stock,
                        $user_id,
                        $history_notes
                    ]);
                    
                    // Check if stock is now low or out
                    $reorder_stmt = $pdo->prepare("SELECT reorder_level FROM items WHERE id = ?");
                    $reorder_stmt->execute([$item_id]);
                    $reorder = $reorder_stmt->fetch();
                    $reorder_level = $reorder['reorder_level'] ?? 0;
                    
                    if ($new_stock <= 0) {
                        // Create out of stock alert
                        $alert_stmt = $pdo->prepare("
                            INSERT INTO system_alerts 
                            (item_id, alert_type, message, priority, is_resolved, created_by, created_at)
                            VALUES (?, 'OUT_OF_STOCK', ?, 'HIGH', 0, ?, NOW())
                        ");
                        $alert_message = "Item '{$item_name}' is now out of stock after issuing {$qty} units to {$recipient}";
                        $alert_stmt->execute([$item_id, $alert_message, $user_id]);
                    } elseif ($new_stock <= $reorder_level && $reorder_level > 0) {
                        // Create low stock alert
                        $alert_stmt = $pdo->prepare("
                            INSERT INTO system_alerts 
                            (item_id, alert_type, message, priority, is_resolved, created_by, created_at)
                            VALUES (?, 'LOW_STOCK', ?, 'MEDIUM', 0, ?, NOW())
                        ");
                        $alert_message = "Item '{$item_name}' is below reorder level after stock out. Current: {$new_stock}, Reorder: {$reorder_level}";
                        $alert_stmt->execute([$item_id, $alert_message, $user_id]);
                    }
                    
                    // Create audit log
                    $audit_stmt = $pdo->prepare("
                        INSERT INTO audit_logs 
                        (user_id, user_name, user_role, action_type, action_description, item_id, item_name, ip_address, user_agent)
                        VALUES (?, ?, ?, 'STOCK_OUT', ?, ?, ?, ?, ?)
                    ");
                    
                    $action_description = "Issued {$qty} units of '{$item_name}' to {$recipient}" . 
                                         (!empty($reason) ? " (Reason: {$reason})" : "");
                    
                    $audit_stmt->execute([
                        $user_id,
                        $full_name,
                        $user_role,
                        $action_description,
                        $item_id,
                        $item_name,
                        $_SERVER['REMOTE_ADDR'] ?? '::1',
                        $_SERVER['HTTP_USER_AGENT'] ?? ''
                    ]);
                    
                    // Check if there's a pending request for this item and update it
                    $request_stmt = $pdo->prepare("
                        SELECT id FROM requests 
                        WHERE item_id = ? AND status = 'pending' 
                        ORDER BY created_at DESC LIMIT 1
                    ");
                    $request_stmt->execute([$item_id]);
                    $pending_request = $request_stmt->fetch();
                    
                    if ($pending_request) {
                        $update_request_stmt = $pdo->prepare("
                            UPDATE requests SET status = 'processing' WHERE id = ?
                        ");
                        $update_request_stmt->execute([$pending_request['id']]);
                    }
                    
                    // Commit transaction
                    $pdo->commit();
                    
                    $message = "✅ Successfully issued {$qty} units of '{$item_name}' to {$recipient}! Reference: {$reference}";
                    $message_type = "success";
                    
                    // Clear form on success
                    $_POST = array();
                    
                } catch (Exception $e) {
                    $pdo->rollBack();
                    throw $e;
                }
            } else {
                $message = "❌ Error: " . implode(" ", $errors);
                $message_type = "error";
            }
            
        } catch (PDOException $e) {
            error_log("Stock Out error: " . $e->getMessage());
            $message = "❌ Database error: " . $e->getMessage();
            $message_type = "error";
        } catch (Exception $e) {
            $message = "❌ Error: " . $e->getMessage();
            $message_type = "error";
        }
    } elseif (isset($_POST['delete_transaction'])) {
        try {
            $transaction_id = intval($_POST['transaction_id']);
            
            // Begin transaction
            $pdo->beginTransaction();
            
            try {
                // Get transaction details before deletion
                $trans_stmt = $pdo->prepare("
                    SELECT st.*, i.name as item_name 
                    FROM stock_transactions st
                    JOIN items i ON st.item_id = i.id
                    WHERE st.id = ? AND st.type = 'OUT' AND st.status = 'approved'
                ");
                $trans_stmt->execute([$transaction_id]);
                $transaction = $trans_stmt->fetch();
                
                if (!$transaction) {
                    throw new Exception("Transaction not found or cannot be deleted.");
                }
                
                // Create audit log for deletion
                $audit_stmt = $pdo->prepare("
                    INSERT INTO audit_logs 
                    (user_id, user_name, user_role, action_type, action_description, item_id, item_name, ip_address, user_agent)
                    VALUES (?, ?, ?, 'STOCK_OUT_DELETE', ?, ?, ?, ?, ?)
                ");
                
                $action_description = "Deleted stock out transaction #{$transaction_id} for '{$transaction['item_name']}'";
                $audit_stmt->execute([
                    $user_id,
                    $full_name,
                    $user_role,
                    $action_description,
                    $transaction['item_id'],
                    $transaction['item_name'],
                    $_SERVER['REMOTE_ADDR'] ?? '::1',
                    $_SERVER['HTTP_USER_AGENT'] ?? ''
                ]);
                
                // Delete the transaction
                $delete_stmt = $pdo->prepare("DELETE FROM stock_transactions WHERE id = ?");
                $delete_stmt->execute([$transaction_id]);
                
                // Also delete from inventory_history
                $delete_history_stmt = $pdo->prepare("DELETE FROM inventory_history WHERE transaction_id = ?");
                $delete_history_stmt->execute([$transaction_id]);
                
                $pdo->commit();
                
                $message = "✅ Transaction deleted successfully!";
                $message_type = "success";
                
            } catch (Exception $e) {
                $pdo->rollBack();
                throw $e;
            }
            
        } catch (PDOException $e) {
            error_log("Delete transaction error: " . $e->getMessage());
            $message = "❌ Database error: " . $e->getMessage();
            $message_type = "error";
        } catch (Exception $e) {
            $message = "❌ Error: " . $e->getMessage();
            $message_type = "error";
        }
    }
}

// Get filter parameters
$item_filter = isset($_GET['item']) ? intval($_GET['item']) : '';
$date_from = isset($_GET['date_from']) ? $_GET['date_from'] : '';
$date_to = isset($_GET['date_to']) ? $_GET['date_to'] : '';
$search_term = isset($_GET['search']) ? trim($_GET['search']) : '';

// Build query with filters for stock out transactions
$query = "
    SELECT 
        st.*, 
        i.name as item_name, 
        i.sku, 
        c.name as category_name,
        c.color as category_color,
        u.full_name as user_name,
        st.type, 
        st.qty, 
        st.trans_date, 
        st.reference, 
        st.notes,
        st.approved_by,
        st.approved_at
    FROM stock_transactions st
    LEFT JOIN items i ON st.item_id = i.id
    LEFT JOIN categories c ON i.category_id = c.id
    LEFT JOIN users u ON st.user_id = u.id
    WHERE st.type = 'OUT'
";

$where_conditions = [];
$params = [];

// Add search filter
if (!empty($search_term)) {
    $where_conditions[] = "(i.name LIKE ? OR st.reference LIKE ? OR st.notes LIKE ? OR u.full_name LIKE ?)";
    $search_param = "%{$search_term}%";
    $params[] = $search_param;
    $params[] = $search_param;
    $params[] = $search_param;
    $params[] = $search_param;
}

// Add item filter
if (!empty($item_filter)) {
    $where_conditions[] = "st.item_id = ?";
    $params[] = $item_filter;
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
    $query .= " AND " . implode(" AND ", $where_conditions);
}

$query .= " ORDER BY st.trans_date DESC, st.id DESC";

try {
    // Get filtered transactions
    $stmt = $pdo->prepare($query);
    $stmt->execute($params);
    $transactions = $stmt->fetchAll();

    // Get items with current stock for dropdown
    $items_stmt = $pdo->query("
        SELECT 
            i.id,
            i.sku,
            i.name,
            i.unit,
            i.reorder_level,
            i.location,
            c.name as category_name,
            c.color as category_color,
            COALESCE(
                (SELECT 
                    SUM(CASE WHEN st.type = 'IN' AND st.status = 'approved' THEN st.qty ELSE 0 END) -
                    SUM(CASE WHEN st.type = 'OUT' AND st.status = 'approved' THEN st.qty ELSE 0 END)
                 FROM stock_transactions st 
                 WHERE st.item_id = i.id
                ), 0
            ) as available_stock
        FROM items i
        LEFT JOIN categories c ON i.category_id = c.id
        WHERE i.id IS NOT NULL
        ORDER BY i.name
    ");
    $items = $items_stmt->fetchAll();

    // Get statistics for summary cards
    $total_transactions = count($transactions);
    
    // Today's stats
    $today_stmt = $pdo->prepare("
        SELECT 
            COUNT(*) as count,
            SUM(qty) as total_qty
        FROM stock_transactions 
        WHERE type = 'OUT' AND DATE(trans_date) = CURDATE()
    ");
    $today_stmt->execute();
    $today_stats = $today_stmt->fetch();
    
    // Week stats
    $week_stmt = $pdo->prepare("
        SELECT 
            COUNT(*) as count,
            SUM(qty) as total_qty
        FROM stock_transactions 
        WHERE type = 'OUT' 
        AND YEARWEEK(trans_date, 1) = YEARWEEK(CURDATE(), 1)
    ");
    $week_stmt->execute();
    $week_stats = $week_stmt->fetch();
    
    // Month stats
    $month_stmt = $pdo->prepare("
        SELECT 
            COUNT(*) as count,
            SUM(qty) as total_qty
        FROM stock_transactions 
        WHERE type = 'OUT' 
        AND MONTH(trans_date) = MONTH(CURDATE()) 
        AND YEAR(trans_date) = YEAR(CURDATE())
    ");
    $month_stmt->execute();
    $month_stats = $month_stmt->fetch();
    
    // Total quantity issued
    $total_qty_stmt = $pdo->query("
        SELECT SUM(qty) as total_qty 
        FROM stock_transactions 
        WHERE type = 'OUT' AND status = 'approved'
    ");
    $total_qty = $total_qty_stmt->fetch()['total_qty'] ?? 0;

} catch (PDOException $e) {
    error_log("Stock Out page error: " . $e->getMessage());
    $message = "Unable to load transactions data.";
    $message_type = "error";
    $transactions = [];
    $items = [];
    $today_stats = ['count' => 0, 'total_qty' => 0];
    $week_stats = ['count' => 0, 'total_qty' => 0];
    $month_stats = ['count' => 0, 'total_qty' => 0];
    $total_qty = 0;
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Stock Out - Office Inventory System</title>
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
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

        /* Stock Out Page Specific Styles */
        .category-badge {
            display: inline-flex;
            align-items: center;
            padding: 0.25rem 0.75rem;
            border-radius: 9999px;
            font-size: 0.75rem;
            font-weight: 600;
            color: white;
        }
        
        .stock-low { color: #f59e0b; font-weight: bold; }
        .stock-healthy { color: #10b981; font-weight: bold; }
        .stock-critical { color: #ef4444; font-weight: bold; }
        
        .fade-in {
            animation: fadeIn 0.5s ease-in-out;
        }
        
        @keyframes fadeIn {
            from { opacity: 0; transform: translateY(10px); }
            to { opacity: 1; transform: translateY(0); }
        }
        
        .recipient-field {
            border: 2px solid var(--danger);
            border-radius: 8px;
            padding: 0.75rem;
            margin-bottom: 1rem;
            background: rgba(230, 57, 70, 0.05);
        }
        
        .transaction-type-out {
            background: rgba(230, 57, 70, 0.1);
            color: #e63946;
            border: 1px solid rgba(230, 57, 70, 0.2);
        }
        
        .quantity-out {
            color: #e63946;
            font-weight: bold;
        }

        /* Form Styles */
        .form-container {
            background: white;
            border-radius: var(--border-radius);
            box-shadow: var(--shadow);
            overflow: hidden;
            margin-bottom: 2rem;
            border: 1px solid rgba(0,0,0,0.03);
        }

        .form-header {
            background: linear-gradient(135deg, var(--danger), #c1121f);
            color: white;
            padding: 1.5rem 2rem;
        }

        .form-header h3 {
            font-size: 1.3rem;
            font-weight: 600;
            display: flex;
            align-items: center;
            gap: 0.5rem;
        }

        .form-content {
            padding: 2rem;
        }

        .form-group {
            margin-bottom: 1.5rem;
        }

        .form-label {
            display: block;
            font-weight: 600;
            margin-bottom: 0.5rem;
            color: var(--dark);
            display: flex;
            align-items: center;
            gap: 0.5rem;
        }

        .form-input {
            width: 100%;
            padding: 0.875rem 1rem;
            border: 1px solid #d1d5db;
            border-radius: 8px;
            font-size: 1rem;
            transition: var(--transition);
            background: white;
        }

        .form-input:focus {
            outline: none;
            border-color: var(--danger);
            box-shadow: 0 0 0 3px rgba(230, 57, 70, 0.1);
        }

        .form-select {
            width: 100%;
            padding: 0.875rem 1rem;
            border: 1px solid #d1d5db;
            border-radius: 8px;
            font-size: 1rem;
            background: white;
            appearance: none;
            cursor: pointer;
            position: relative;
        }

        .form-select:focus {
            outline: none;
            border-color: var(--danger);
            box-shadow: 0 0 0 3px rgba(230, 57, 70, 0.1);
        }

        .form-textarea {
            width: 100%;
            padding: 0.875rem 1rem;
            border: 1px solid #d1d5db;
            border-radius: 8px;
            font-size: 1rem;
            min-height: 100px;
            resize: vertical;
        }

        .form-textarea:focus {
            outline: none;
            border-color: var(--danger);
            box-shadow: 0 0 0 3px rgba(230, 57, 70, 0.1);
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
            background: linear-gradient(135deg, var(--danger), #c1121f);
            color: white;
        }

        .btn-primary:hover {
            transform: translateY(-2px);
            box-shadow: 0 4px 12px rgba(230, 57, 70, 0.3);
        }

        .btn-secondary {
            background: #f3f4f6;
            color: var(--dark);
        }

        .btn-secondary:hover {
            background: #e5e7eb;
        }

        .btn-success {
            background: linear-gradient(135deg, var(--success), #06D6A0);
            color: white;
        }

        .btn-success:hover {
            transform: translateY(-2px);
            box-shadow: 0 4px 12px rgba(76, 201, 240, 0.3);
        }

        /* Stats Grid */
        .stats-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(250px, 1fr));
            gap: 1.5rem;
            margin-bottom: 2rem;
        }

        .stat-card {
            background: white;
            padding: 1.5rem;
            border-radius: var(--border-radius);
            box-shadow: var(--shadow);
            display: flex;
            align-items: center;
            gap: 1rem;
            border-left: 4px solid;
            transition: var(--transition);
        }

        .stat-card:hover {
            transform: translateY(-3px);
            box-shadow: 0 6px 20px rgba(0,0,0,0.12);
        }

        .stat-card.today { border-left-color: var(--danger); }
        .stat-card.week { border-left-color: var(--warning); }
        .stat-card.month { border-left-color: #FF9800; }
        .stat-card.total { border-left-color: var(--primary); }

        .stat-icon {
            width: 48px;
            height: 48px;
            border-radius: 12px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 1.5rem;
        }

        .stat-card.today .stat-icon { 
            background: rgba(230, 57, 70, 0.1);
            color: var(--danger);
        }
        .stat-card.week .stat-icon { 
            background: rgba(247, 37, 133, 0.1);
            color: var(--warning);
        }
        .stat-card.month .stat-icon { 
            background: rgba(255, 152, 0, 0.1);
            color: #FF9800;
        }
        .stat-card.total .stat-icon { 
            background: rgba(255, 0, 0, 0.1);
            color: var(--primary);
        }

        .stat-content h4 {
            font-size: 0.9rem;
            color: var(--gray);
            margin-bottom: 0.25rem;
            text-transform: uppercase;
            letter-spacing: 0.5px;
        }

        .stat-content .number {
            font-size: 1.75rem;
            font-weight: 700;
        }

        .stat-content .units {
            font-size: 0.875rem;
            color: var(--danger);
            font-weight: 600;
        }

        /* Main Layout */
        .main-layout {
            display: grid;
            grid-template-columns: 2fr 1fr;
            gap: 2rem;
        }

        /* Activity Card */
        .activity-card {
            background: white;
            border-radius: var(--border-radius);
            box-shadow: var(--shadow);
            overflow: hidden;
            border: 1px solid rgba(0,0,0,0.03);
        }

        .activity-header {
            background: linear-gradient(135deg, #212529, #495057);
            color: white;
            padding: 1.5rem;
        }

        .activity-header h3 {
            font-size: 1.3rem;
            font-weight: 600;
            display: flex;
            align-items: center;
            gap: 0.5rem;
        }

        .activity-content {
            padding: 1.5rem;
            max-height: 500px;
            overflow-y: auto;
        }

        .activity-item {
            padding: 1rem;
            border-radius: 8px;
            background: #f8f9fa;
            margin-bottom: 0.75rem;
            border-left: 4px solid var(--danger);
            transition: var(--transition);
        }

        .activity-item:hover {
            transform: translateX(5px);
            background: #f1f3f9;
        }

        .activity-item-header {
            display: flex;
            justify-content: space-between;
            align-items: flex-start;
            margin-bottom: 0.5rem;
        }

        .activity-item-name {
            font-weight: 600;
            color: var(--dark);
        }

        .activity-qty {
            background: var(--danger);
            color: white;
            padding: 0.25rem 0.75rem;
            border-radius: 20px;
            font-size: 0.875rem;
            font-weight: 600;
        }

        .activity-details {
            font-size: 0.875rem;
            color: var(--gray);
            display: flex;
            flex-wrap: wrap;
            gap: 1rem;
        }

        .activity-details span {
            display: flex;
            align-items: center;
            gap: 0.25rem;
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

        /* Stock Preview */
        .stock-preview {
            background: rgba(230, 57, 70, 0.05);
            border: 1px solid rgba(230, 57, 70, 0.2);
            border-radius: 8px;
            padding: 1rem;
            margin-bottom: 1.5rem;
        }

        .stock-preview h4 {
            color: var(--danger);
            font-weight: 600;
            margin-bottom: 0.5rem;
            display: flex;
            align-items: center;
            gap: 0.5rem;
        }

        .stock-preview-grid {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 1rem;
            text-align: center;
        }

        .stock-preview-item h5 {
            font-size: 0.75rem;
            color: var(--gray);
            margin-bottom: 0.25rem;
        }

        .stock-preview-item .number {
            font-size: 1.25rem;
            font-weight: 700;
        }

        /* Quick Stats Card */
        .quick-stats-card {
            background: white;
            border-radius: var(--border-radius);
            box-shadow: var(--shadow);
            padding: 1.5rem;
            margin-top: 1.5rem;
            border: 1px solid rgba(0,0,0,0.03);
        }

        .quick-stats-card h4 {
            font-size: 1.1rem;
            font-weight: 600;
            color: var(--dark);
            margin-bottom: 1rem;
            display: flex;
            align-items: center;
            gap: 0.5rem;
        }

        .stats-list {
            display: flex;
            flex-direction: column;
            gap: 0.75rem;
        }

        .stat-row {
            display: flex;
            justify-content: space-between;
            align-items: center;
            padding: 0.5rem 0;
            border-bottom: 1px solid #f1f3f5;
        }

        .stat-row:last-child {
            border-bottom: none;
        }

        .stat-label {
            color: var(--gray);
            font-size: 0.875rem;
        }

        .stat-value {
            font-weight: 600;
        }

        .stat-value.low-stock {
            color: #f59e0b;
        }

        .stat-value.out-stock {
            color: #ef4444;
        }

        /* Responsive adjustments */
        @media (max-width: 1200px) {
            .main-layout {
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

            .stock-preview-grid {
                grid-template-columns: 1fr;
                gap: 0.5rem;
            }
        }

        @media (max-width: 480px) {
            .nav-link, .logout-btn {
                padding: 0.5rem 0.8rem;
                font-size: 0.9rem;
            }

            .form-content {
                padding: 1.5rem;
            }

            .activity-details {
                flex-direction: column;
                gap: 0.5rem;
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

            <a href="approval.php" class="nav-link <?php echo $current_page == 'approval.php' ? 'active' : ''; ?>">
                <i class="fas fa-check"></i> Approval
            </a>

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
            <p>Issue items from inventory with recipient tracking and auto-approval</p>
            <div class="malaysia-time-display">
                <i class="fas fa-globe-asia"></i>
                <span id="malaysia-time"><?php echo date('h:i:s A'); ?></span>
                <span class="timezone-label">MYT</span>
                <span class="live-indicator"></span>
            </div>
        </div>

        <?php if ($message): ?>
            <div class="alert alert-<?php echo $message_type === 'success' ? 'success' : 'error'; ?>">
                <div class="alert-icon">
                    <i class="fas <?php echo $message_type === 'success' ? 'fa-check-circle' : 'fa-exclamation-triangle'; ?>"></i>
                </div>
                <div>
                    <?php echo htmlspecialchars($message); ?>
                </div>
            </div>
        <?php endif; ?>

        <!-- Statistics Cards -->
        <div class="stats-grid">
            <div class="stat-card today">
                <div class="stat-icon">
                    <i class="fas fa-calendar-day"></i>
                </div>
                <div class="stat-content">
                    <h4>Today's Issues</h4>
                    <div class="number"><?php echo $today_stats['count']; ?></div>
                    <div class="units">-<?php echo $today_stats['total_qty']; ?> units</div>
                </div>
            </div>

            <div class="stat-card week">
                <div class="stat-icon">
                    <i class="fas fa-calendar-week"></i>
                </div>
                <div class="stat-content">
                    <h4>This Week</h4>
                    <div class="number"><?php echo $week_stats['count']; ?></div>
                    <div class="units">-<?php echo $week_stats['total_qty']; ?> units</div>
                </div>
            </div>

            <div class="stat-card month">
                <div class="stat-icon">
                    <i class="fas fa-calendar-alt"></i>
                </div>
                <div class="stat-content">
                    <h4>This Month</h4>
                    <div class="number"><?php echo $month_stats['count']; ?></div>
                    <div class="units">-<?php echo $month_stats['total_qty']; ?> units</div>
                </div>
            </div>

            <div class="stat-card total">
                <div class="stat-icon">
                    <i class="fas fa-chart-line"></i>
                </div>
                <div class="stat-content">
                    <h4>All Time</h4>
                    <div class="number"><?php echo $total_transactions; ?></div>
                    <div class="units">-<?php echo $total_qty; ?> units</div>
                </div>
            </div>
        </div>

        <!-- Main Layout -->
        <div class="main-layout">
            <!-- Stock Out Form -->
            <div class="form-container fade-in">
                <div class="form-header">
                    <h3><i class="fas fa-arrow-up"></i> Issue Stock Out</h3>
                    <p>Fill in details to issue items from inventory</p>
                </div>
                
                <div class="form-content">
                    <form method="POST" id="stockOutForm">
                        <input type="hidden" name="add_transaction" value="1">
                        
                        <!-- Item Selection -->
                        <div class="form-group">
                            <label class="form-label">
                                <i class="fas fa-box"></i> Select Item *
                            </label>
                            <div class="relative">
                                <select id="item_id" name="item_id" class="form-select" required onchange="updateItemInfo()">
                                    <option value="">-- Choose an item --</option>
                                    <?php foreach ($items as $item): 
                                        $category_color = $item['category_color'] ?? '#6b7280';
                                        $available_stock = $item['available_stock'] ?? 0;
                                        $reorder_level = $item['reorder_level'] ?? 0;
                                        $stock_status = $available_stock <= 0 ? 'stock-critical' : ($available_stock <= $reorder_level ? 'stock-low' : 'stock-healthy');
                                    ?>
                                        <option value="<?php echo $item['id']; ?>"
                                                data-stock="<?php echo $available_stock; ?>"
                                                data-unit="<?php echo htmlspecialchars($item['unit'] ?? 'units'); ?>"
                                                data-location="<?php echo htmlspecialchars($item['location'] ?? 'N/A'); ?>"
                                                data-reorder="<?php echo $reorder_level; ?>"
                                                data-sku="<?php echo htmlspecialchars($item['sku'] ?? ''); ?>"
                                                data-category="<?php echo htmlspecialchars($item['category_name'] ?? 'Uncategorized'); ?>"
                                                data-category-color="<?php echo $category_color; ?>"
                                                data-name="<?php echo htmlspecialchars($item['name']); ?>"
                                                <?php echo isset($_POST['item_id']) && $_POST['item_id'] == $item['id'] ? 'selected' : ''; ?>>
                                            <?php echo htmlspecialchars($item['name']); ?> 
                                            (Stock: <?php echo $available_stock; ?> <?php echo htmlspecialchars($item['unit'] ?? 'units'); ?>)
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            
                            <!-- Item Details Display -->
                            <div id="itemInfo" class="mt-4 p-4 bg-gray-50 rounded-lg border border-gray-200" style="display: none;">
                                <div class="grid grid-cols-2 gap-4">
                                    <div>
                                        <p class="text-xs text-gray-500">Available Stock</p>
                                        <p id="currentStockDisplay" class="font-semibold text-lg">0</p>
                                    </div>
                                    <div>
                                        <p class="text-xs text-gray-500">Unit</p>
                                        <p id="unitDisplay" class="font-semibold">units</p>
                                    </div>
                                    <div>
                                        <p class="text-xs text-gray-500">Location</p>
                                        <p id="locationDisplay" class="font-semibold">N/A</p>
                                    </div>
                                    <div>
                                        <p class="text-xs text-gray-500">Reorder Level</p>
                                        <p id="reorderDisplay" class="font-semibold">0</p>
                                    </div>
                                </div>
                                <div class="mt-3">
                                    <span id="categoryBadge" class="category-badge" style="display: none;"></span>
                                </div>
                                <div id="stockWarning" class="mt-2 text-sm" style="display: none;"></div>
                            </div>
                        </div>

                        <!-- Quantity -->
                        <div class="form-group">
                            <label class="form-label">
                                <i class="fas fa-balance-scale"></i> Quantity to Issue *
                            </label>
                            <input type="number" id="qty" name="qty" class="form-input" 
                                   min="1" required placeholder="Enter quantity"
                                   value="<?php echo isset($_POST['qty']) ? htmlspecialchars($_POST['qty']) : ''; ?>"
                                   oninput="updateStockPreview()">
                            <p class="text-xs text-gray-500 mt-1">Minimum quantity: 1 unit</p>
                        </div>

                        <!-- Recipient -->
                        <div class="form-group recipient-field">
                            <label class="form-label">
                                <i class="fas fa-user-check"></i> Recipient *
                            </label>
                            <input type="text" id="recipient" name="recipient" class="form-input" 
                                   placeholder="Enter recipient name (person/department receiving item)"
                                   value="<?php echo isset($_POST['recipient']) ? htmlspecialchars($_POST['recipient']) : ''; ?>">
                            <p class="text-xs text-gray-500 mt-1">Required: Who is receiving this item?</p>
                        </div>

                        <!-- Reason -->
                        <div class="form-group">
                            <label class="form-label">
                                <i class="fas fa-comment-alt"></i> Reason for Issue
                            </label>
                            <input type="text" id="reason" name="reason" class="form-input" 
                                   placeholder="e.g., Department request, Maintenance, Replacement"
                                   value="<?php echo isset($_POST['reason']) ? htmlspecialchars($_POST['reason']) : ''; ?>">
                        </div>

                        <!-- Reference -->
                        <div class="form-group">
                            <label class="form-label">
                                <i class="fas fa-hashtag"></i> Reference Number
                            </label>
                            <div class="relative">
                                <input type="text" id="reference" name="reference" class="form-input" 
                                       placeholder="e.g., REQ-001, Approval-123"
                                       value="<?php echo isset($_POST['reference']) ? htmlspecialchars($_POST['reference']) : 'STOCK-OUT-' . date('YmdHis'); ?>">
                                <button type="button" onclick="generateReference()" class="absolute right-2 top-2 px-3 py-1 bg-gray-100 text-gray-700 rounded text-sm hover:bg-gray-200 transition">
                                    Generate
                                </button>
                            </div>
                            <p class="text-xs text-gray-500 mt-1">Auto-generated if left blank</p>
                        </div>

                        <!-- Notes -->
                        <div class="form-group">
                            <label class="form-label">
                                <i class="fas fa-sticky-note"></i> Additional Notes (Optional)
                            </label>
                            <textarea id="notes" name="notes" class="form-textarea" 
                                      placeholder="Additional notes about this issuance..."><?php echo isset($_POST['notes']) ? htmlspecialchars($_POST['notes']) : ''; ?></textarea>
                        </div>

                        <!-- Stock Preview -->
                        <div id="stockPreview" class="stock-preview" style="display: none;">
                            <h4><i class="fas fa-chart-line"></i> Stock Update Preview</h4>
                            <div class="stock-preview-grid" id="previewDetails">
                                <!-- Preview will be populated by JavaScript -->
                            </div>
                        </div>

                        <!-- Form Actions -->
                        <div class="flex justify-end space-x-3 pt-6 border-t border-gray-200">
                            <button type="reset" class="btn btn-secondary" onclick="resetForm()">
                                <i class="fas fa-redo"></i>
                                Clear Form
                            </button>
                            <button type="submit" class="btn btn-primary">
                                <i class="fas fa-arrow-up"></i>
                                Issue Stock
                            </button>
                        </div>
                    </form>
                </div>
            </div>

            <!-- Recent Activity Sidebar -->
            <div>
                <div class="activity-card fade-in">
                    <div class="activity-header">
                        <h3><i class="fas fa-history"></i> Recent Stock Outs</h3>
                        <p>Latest stock issuance transactions</p>
                    </div>
                    
                    <div class="activity-content">
                        <?php if (!empty($transactions)): ?>
                            <div class="space-y-4">
                                <?php foreach ($transactions as $transaction): 
                                    // Extract recipient from notes
                                    $recipient = "Unknown";
                                    $notes = $transaction['notes'];
                                    if (preg_match('/Issued to: ([^|]+)/', $notes, $matches)) {
                                        $recipient = trim($matches[1]);
                                    }
                                    
                                    // Get category color
                                    $category_color = $transaction['category_color'] ?? '#6b7280';
                                ?>
                                    <div class="activity-item">
                                        <div class="activity-item-header">
                                            <div>
                                                <h4 class="activity-item-name"><?php echo htmlspecialchars($transaction['item_name']); ?></h4>
                                                <p class="text-xs text-gray-600">SKU: <?php echo htmlspecialchars($transaction['sku']); ?></p>
                                            </div>
                                            <span class="activity-qty">
                                                -<?php echo $transaction['qty']; ?>
                                            </span>
                                        </div>
                                        
                                        <div class="mb-3">
                                            <span class="category-badge" style="background-color: <?php echo $category_color; ?>">
                                                <?php echo htmlspecialchars($transaction['category_name'] ?? 'Uncategorized'); ?>
                                            </span>
                                        </div>
                                        
                                        <div class="activity-details">
                                            <div>
                                                <i class="fas fa-user-check"></i>
                                                <span><?php echo htmlspecialchars($recipient); ?></span>
                                            </div>
                                            <div>
                                                <i class="fas fa-hashtag"></i>
                                                <span><?php echo htmlspecialchars($transaction['reference']); ?></span>
                                            </div>
                                            <div>
                                                <i class="fas fa-clock"></i>
                                                <span><?php echo date('M j, g:i A', strtotime($transaction['trans_date'])); ?></span>
                                            </div>
                                        </div>
                                        
                                        <?php 
                                        // Extract additional notes
                                        $additional_notes = $notes;
                                        if (preg_match('/Notes: ([^|]+)/', $notes, $matches)) {
                                            $additional_notes = trim($matches[1]);
                                        }
                                        ?>
                                        <?php if (!empty($additional_notes) && $additional_notes !== $notes): ?>
                                            <div class="mt-2 pt-2 border-t border-gray-200">
                                                <p class="text-xs text-gray-500 italic"><?php echo htmlspecialchars($additional_notes); ?></p>
                                            </div>
                                        <?php endif; ?>
                                        
                                        <!-- Delete button for admin -->
                                        <div class="mt-3 pt-3 border-t border-gray-200">
                                            <form method="POST" onsubmit="return confirm('Are you sure you want to delete this transaction? This action cannot be undone.')">
                                                <input type="hidden" name="transaction_id" value="<?php echo $transaction['id']; ?>">
                                                <button type="submit" name="delete_transaction" class="w-full px-3 py-1.5 bg-red-100 text-red-700 rounded text-sm font-medium hover:bg-red-200 transition flex items-center justify-center">
                                                    <i class="fas fa-trash mr-2"></i>
                                                    Delete Transaction
                                                </button>
                                            </form>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        <?php else: ?>
                            <div class="text-center py-8">
                                <i class="fas fa-inbox text-gray-300 text-4xl mb-3"></i>
                                <h4 class="text-gray-500 font-medium">No Stock Out Transactions</h4>
                                <p class="text-gray-400 text-sm mt-1">Stock issuance transactions will appear here</p>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
                
                <!-- Quick Stats -->
                <div class="quick-stats-card fade-in">
                    <h4><i class="fas fa-chart-pie"></i> Quick Stats</h4>
                    <div class="stats-list">
                        <div class="stat-row">
                            <span class="stat-label">Items with Stock</span>
                            <span class="stat-value"><?php echo count(array_filter($items, fn($item) => $item['available_stock'] > 0)); ?></span>
                        </div>
                        <div class="stat-row">
                            <span class="stat-label">Out of Stock Items</span>
                            <span class="stat-value out-stock"><?php echo count(array_filter($items, fn($item) => $item['available_stock'] <= 0)); ?></span>
                        </div>
                        <div class="stat-row">
                            <span class="stat-label">Low Stock Items</span>
                            <span class="stat-value low-stock"><?php echo count(array_filter($items, fn($item) => $item['available_stock'] > 0 && $item['available_stock'] <= $item['reorder_level'])); ?></span>
                        </div>
                        <div class="stat-row">
                            <span class="stat-label">Admin Status</span>
                            <span class="px-2 py-1 bg-green-100 text-green-800 rounded-full text-xs font-bold">Auto-Approved</span>
                        </div>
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

        // Update item information when item is selected
        function updateItemInfo() {
            const itemSelect = document.getElementById('item_id');
            const itemInfo = document.getElementById('itemInfo');
            const selectedOption = itemSelect.options[itemSelect.selectedIndex];
            const categoryBadge = document.getElementById('categoryBadge');
            const stockWarning = document.getElementById('stockWarning');
            
            if (selectedOption.value) {
                const availableStock = parseInt(selectedOption.getAttribute('data-stock')) || 0;
                const unit = selectedOption.getAttribute('data-unit') || 'units';
                const location = selectedOption.getAttribute('data-location') || 'Not specified';
                const reorderLevel = parseInt(selectedOption.getAttribute('data-reorder')) || 0;
                const sku = selectedOption.getAttribute('data-sku');
                const category = selectedOption.getAttribute('data-category');
                const categoryColor = selectedOption.getAttribute('data-category-color') || '#6b7280';
                const itemName = selectedOption.getAttribute('data-name');
                
                // Update displays
                document.getElementById('currentStockDisplay').textContent = availableStock + ' ' + unit;
                document.getElementById('unitDisplay').textContent = unit;
                document.getElementById('locationDisplay').textContent = location;
                document.getElementById('reorderDisplay').textContent = reorderLevel + ' ' + unit;
                
                // Update category badge
                if (category) {
                    categoryBadge.textContent = category;
                    categoryBadge.style.backgroundColor = categoryColor;
                    categoryBadge.style.display = 'inline-flex';
                } else {
                    categoryBadge.style.display = 'none';
                }
                
                // Update stock warnings
                if (availableStock <= 0) {
                    stockWarning.innerHTML = '<div class="p-2 bg-red-100 text-red-800 rounded text-sm"><i class="fas fa-exclamation-circle mr-1"></i> Item is out of stock!</div>';
                    stockWarning.style.display = 'block';
                } else if (reorderLevel > 0 && availableStock <= reorderLevel) {
                    stockWarning.innerHTML = `<div class="p-2 bg-yellow-100 text-yellow-800 rounded text-sm"><i class="fas fa-exclamation-triangle mr-1"></i> Low stock! Below reorder level (${reorderLevel} ${unit})</div>`;
                    stockWarning.style.display = 'block';
                } else {
                    stockWarning.style.display = 'none';
                }
                
                // Show item info
                itemInfo.style.display = 'block';
            } else {
                itemInfo.style.display = 'none';
                stockWarning.style.display = 'none';
                categoryBadge.style.display = 'none';
            }
            
            updateStockPreview();
        }

        // Update stock preview when quantity changes
        function updateStockPreview() {
            const itemSelect = document.getElementById('item_id');
            const qtyInput = document.getElementById('qty');
            const preview = document.getElementById('stockPreview');
            const previewDetails = document.getElementById('previewDetails');
            
            const selectedOption = itemSelect.options[itemSelect.selectedIndex];
            const qty = parseInt(qtyInput.value) || 0;
            
            if (selectedOption.value && qty > 0) {
                const availableStock = parseInt(selectedOption.getAttribute('data-stock')) || 0;
                const unit = selectedOption.getAttribute('data-unit') || 'units';
                const newStock = availableStock - qty;
                const reorderLevel = parseInt(selectedOption.getAttribute('data-reorder')) || 0;
                
                let stockStatus = 'Healthy';
                let statusColor = 'text-green-600';
                let statusClass = '';
                
                if (newStock < 0) {
                    stockStatus = 'INSUFFICIENT';
                    statusColor = 'text-red-600';
                    statusClass = 'font-bold';
                } else if (newStock === 0) {
                    stockStatus = 'Out of Stock';
                    statusColor = 'text-red-600';
                } else if (reorderLevel > 0 && newStock <= reorderLevel) {
                    stockStatus = 'Low Stock';
                    statusColor = 'text-yellow-600';
                }
                
                previewDetails.innerHTML = `
                    <div class="stock-preview-item">
                        <h5>Available</h5>
                        <div class="number">${availableStock}</div>
                    </div>
                    <div class="stock-preview-item">
                        <h5>Issuing</h5>
                        <div class="number" style="color: var(--danger);">-${qty}</div>
                    </div>
                    <div class="stock-preview-item">
                        <h5>Remaining</h5>
                        <div class="number ${statusColor} ${statusClass}">${newStock < 0 ? 0 : newStock}</div>
                        <small class="${statusColor}">${stockStatus}</small>
                    </div>
                `;
                preview.style.display = 'block';
                
                // Highlight quantity input if insufficient stock
                if (qty > availableStock) {
                    qtyInput.classList.add('border-red-500', 'bg-red-50');
                } else {
                    qtyInput.classList.remove('border-red-500', 'bg-red-50');
                }
            } else {
                preview.style.display = 'none';
                qtyInput.classList.remove('border-red-500', 'bg-red-50');
            }
        }

        // Generate reference number
        function generateReference() {
            const now = new Date();
            const dateStr = now.getFullYear().toString() + 
                          (now.getMonth() + 1).toString().padStart(2, '0') + 
                          now.getDate().toString().padStart(2, '0');
            const timeStr = now.getHours().toString().padStart(2, '0') + 
                          now.getMinutes().toString().padStart(2, '0') + 
                          now.getSeconds().toString().padStart(2, '0');
            const random = Math.floor(Math.random() * 1000).toString().padStart(3, '0');
            
            document.getElementById('reference').value = `STOCK-OUT-${dateStr}-${timeStr}-${random}`;
        }

        // Reset form
        function resetForm() {
            document.getElementById('itemInfo').style.display = 'none';
            document.getElementById('stockPreview').style.display = 'none';
            document.getElementById('stockWarning').style.display = 'none';
            document.getElementById('categoryBadge').style.display = 'none';
            
            // Clear form but keep auto-generated reference
            document.getElementById('item_id').selectedIndex = 0;
            document.getElementById('qty').value = '';
            document.getElementById('recipient').value = '';
            document.getElementById('reason').value = '';
            document.getElementById('notes').value = '';
            generateReference();
            
            // Remove any error highlights
            document.getElementById('qty').classList.remove('border-red-500', 'bg-red-50');
        }

        // Form validation
        function validateStockOutForm() {
            const itemId = document.getElementById('item_id').value;
            const qty = parseInt(document.getElementById('qty').value) || 0;
            const recipient = document.getElementById('recipient').value.trim();
            const selectedOption = document.getElementById('item_id').options[document.getElementById('item_id').selectedIndex];
            const availableStock = parseInt(selectedOption.getAttribute('data-stock')) || 0;
            
            let errors = [];
            
            if (!itemId) {
                errors.push("Please select an item.");
                document.getElementById('item_id').classList.add('border-red-500');
            } else {
                document.getElementById('item_id').classList.remove('border-red-500');
            }
            
            if (!qty || qty < 1) {
                errors.push("Please enter a valid quantity (minimum 1).");
                document.getElementById('qty').classList.add('border-red-500');
            } else if (qty > availableStock) {
                errors.push(`Insufficient stock. Available: ${availableStock} units.`);
                document.getElementById('qty').classList.add('border-red-500');
            } else {
                document.getElementById('qty').classList.remove('border-red-500');
            }
            
            if (!recipient) {
                errors.push("Please enter a recipient name.");
                document.getElementById('recipient').classList.add('border-red-500');
            } else {
                document.getElementById('recipient').classList.remove('border-red-500');
            }
            
            if (errors.length > 0) {
                alert("Please fix the following errors:\n\n• " + errors.join("\n• "));
                return false;
            }
            
            // Confirm stock out
            const itemName = selectedOption.text.split('(')[0].trim();
            return confirm(`Confirm stock out:\n\nItem: ${itemName}\nQuantity: ${qty}\nRecipient: ${recipient}\n\nThis will reduce stock from ${availableStock} to ${availableStock - qty} units.`);
        }

        // Initialize on page load
        document.addEventListener('DOMContentLoaded', function() {
            // Auto-focus on quantity field when item is selected
            document.getElementById('item_id').addEventListener('change', function() {
                if (this.value) {
                    setTimeout(() => {
                        document.getElementById('qty').focus();
                    }, 100);
                }
            });
            
            // Real-time quantity validation
            document.getElementById('qty').addEventListener('input', function() {
                const selectedOption = document.getElementById('item_id').options[document.getElementById('item_id').selectedIndex];
                const availableStock = parseInt(selectedOption.getAttribute('data-stock')) || 0;
                const qty = parseInt(this.value) || 0;
                
                if (qty > availableStock) {
                    this.classList.add('border-red-500', 'bg-red-50');
                } else {
                    this.classList.remove('border-red-500', 'bg-red-50');
                }
                updateStockPreview();
            });
            
            // Form submission validation
            document.getElementById('stockOutForm').addEventListener('submit', function(e) {
                if (!validateStockOutForm()) {
                    e.preventDefault();
                }
            });
            
            // Initialize item info if form was submitted with errors
            updateItemInfo();
            
            // Generate reference on page load if empty
            if (!document.getElementById('reference').value) {
                generateReference();
            }
            
            // Add fade-in animation to cards
            const cards = document.querySelectorAll('.fade-in');
            cards.forEach((card, index) => {
                card.style.animationDelay = `${index * 0.1}s`;
            });
        });

        // Keyboard shortcuts
        document.addEventListener('keydown', function(e) {
            // Ctrl + Enter to submit form
            if (e.ctrlKey && e.key === 'Enter') {
                if (document.getElementById('stockOutForm')) {
                    if (validateStockOutForm()) {
                        document.getElementById('stockOutForm').submit();
                    }
                }
            }
            
            // Esc to reset form
            if (e.key === 'Escape') {
                if (confirm('Reset form?')) {
                    resetForm();
                }
            }
            
            // Ctrl + G to generate reference
            if (e.ctrlKey && e.key === 'g') {
                e.preventDefault();
                generateReference();
            }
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

        // Open stock out modal (if you want to use modal in future)
        function openStockOutModal() {
            document.getElementById('item_id').scrollIntoView({ behavior: 'smooth' });
            document.getElementById('item_id').focus();
        }
    </script>
</body>
</html>