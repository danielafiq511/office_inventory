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
$user_id = $_SESSION['user_id'];
$error = '';
$success = '';

// Handle approval actions (unchanged)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['approve_request'])) {
        $request_id = $_POST['request_id'];
        $approved_quantity = isset($_POST['approved_quantity']) ? (int)$_POST['approved_quantity'] : null;
        $edit_reason = trim($_POST['edit_reason'] ?? '');
        
        try {
            $pdo->beginTransaction();
            
            $stmt = $pdo->prepare("
                SELECT r.*, i.name as item_name, i.id as item_id, 
                       i.category_id, c.name as category_name, c.color as category_color,
                       u.full_name as requester_name
                FROM requests r
                JOIN items i ON r.item_id = i.id
                LEFT JOIN categories c ON i.category_id = c.id
                JOIN users u ON r.user_id = u.id
                WHERE r.id = ? AND r.status = 'pending'
            ");
            $stmt->execute([$request_id]);
            $request = $stmt->fetch();
            
            if (!$request) {
                throw new Exception("Request not found or already processed.");
            }
            
            $final_quantity = $request['quantity'];
            $quantity_edited = false;
            $original_quantity = $request['quantity'];
            
            if ($approved_quantity !== null && $approved_quantity > 0 && $approved_quantity != $original_quantity) {
                $final_quantity = $approved_quantity;
                $quantity_edited = true;
            }
            
            $stmt = $pdo->prepare("
                SELECT i.id, i.name, i.sku,
                       COALESCE(SUM(CASE WHEN st.type = 'IN' AND st.status = 'approved' THEN st.qty ELSE 0 END), 0) - 
                       COALESCE(SUM(CASE WHEN st.type = 'OUT' AND st.status = 'approved' THEN st.qty ELSE 0 END), 0) as current_stock
                FROM items i
                LEFT JOIN stock_transactions st ON i.id = st.item_id
                WHERE i.id = ?
                GROUP BY i.id, i.name, i.sku
            ");
            $stmt->execute([$request['item_id']]);
            $item = $stmt->fetch();
            
            if ($item['current_stock'] < $final_quantity) {
                throw new Exception("Insufficient stock. Available: " . $item['current_stock'] . " units.");
            }
            
            $notes_update = "";
            if ($quantity_edited) {
                $stmt = $pdo->prepare("UPDATE requests SET quantity = ? WHERE id = ?");
                $stmt->execute([$final_quantity, $request_id]);
                
                $notes_update = " | Quantity changed from {$original_quantity} to {$final_quantity} by {$full_name}";
                if (!empty($edit_reason)) {
                    $notes_update .= " (Reason: {$edit_reason})";
                }
            }
            
            $stmt = $pdo->prepare("
                UPDATE requests 
                SET status = 'approved', 
                    approved_by = ?, 
                    approved_at = NOW(),
                    notes = CONCAT(IFNULL(notes, ''), ' | Approved by: " . $full_name . " on " . date('Y-m-d H:i') . $notes_update . "')
                WHERE id = ?
            ");
            $stmt->execute([$user_id, $request_id]);
            
            $reference = 'REQ-APPROVED-' . date('Ymd') . '-' . strtoupper(substr(uniqid(), -6));
            $notes = "Approved request #{$request['reference']} for {$final_quantity} units of {$request['item_name']}. Reason: {$request['reason']}";
            if ($quantity_edited) {
                $notes .= " (Original quantity: {$original_quantity})";
            }
            
            $stmt = $pdo->prepare("
                INSERT INTO stock_transactions 
                (item_id, qty, type, reference, notes, user_id, status, requested_by, trans_date)
                VALUES (?, ?, 'OUT', ?, ?, ?, 'approved', ?, NOW())
            ");
            $stmt->execute([
                $request['item_id'],
                $final_quantity,
                $reference,
                $notes,
                $user_id,
                $request['user_id']
            ]);
            
            $before_data = [
                'status' => 'pending',
                'request_id' => $request_id,
                'quantity' => $original_quantity
            ];
            $after_data = [
                'status' => 'approved',
                'approved_by' => $full_name,
                'approved_at' => date('Y-m-d H:i:s'),
                'stock_transaction_ref' => $reference,
                'quantity' => $final_quantity
            ];
            if ($quantity_edited) {
                $after_data['quantity_edited'] = true;
                $after_data['original_quantity'] = $original_quantity;
                $after_data['edit_reason'] = $edit_reason;
            }
            
            $stmt = $pdo->prepare("
                INSERT INTO audit_logs 
                (user_id, user_name, user_role, action_type, action_description, 
                 item_id, item_name, category_id, category_name, before_data, after_data)
                VALUES (?, ?, ?, 'REQUEST_APPROVE', ?, ?, ?, ?, ?, ?, ?)
            ");
            $stmt->execute([
                $user_id,
                $full_name,
                $user_role,
                "Approved request #{$request['reference']} for {$final_quantity} units of {$request['item_name']}" . 
                ($quantity_edited ? " (edited from {$original_quantity})" : ""),
                $request['item_id'],
                $request['item_name'],
                $request['category_id'],
                $request['category_name'],
                json_encode($before_data),
                json_encode($after_data)
            ]);
            
            $pdo->commit();
            $success = "Request #{$request['reference']} approved successfully!" . 
                      ($quantity_edited ? " (Quantity: {$final_quantity})" : "");
            
        } catch (Exception $e) {
            $pdo->rollBack();
            $error = $e->getMessage();
        }
        
    } elseif (isset($_POST['reject_request'])) {
        $request_id = $_POST['request_id'];
        $reject_reason = $_POST['reject_reason'] ?? '';
        
        try {
            $pdo->beginTransaction();
            
            $stmt = $pdo->prepare("
                SELECT r.*, i.name as item_name, i.category_id, c.name as category_name
                FROM requests r
                JOIN items i ON r.item_id = i.id
                LEFT JOIN categories c ON i.category_id = c.id
                WHERE r.id = ?
            ");
            $stmt->execute([$request_id]);
            $request = $stmt->fetch();
            
            if (!$request) {
                throw new Exception("Request not found.");
            }
            
            $stmt = $pdo->prepare("
                UPDATE requests 
                SET status = 'rejected', 
                    approved_by = ?, 
                    approved_at = NOW(),
                    notes = CONCAT(IFNULL(notes, ''), ' | Rejected by: " . $full_name . " on " . date('Y-m-d H:i') . ". Reason: " . $reject_reason . "')
                WHERE id = ?
            ");
            $stmt->execute([$user_id, $request_id]);
            
            $stmt = $pdo->prepare("
                INSERT INTO audit_logs 
                (user_id, user_name, user_role, action_type, action_description, 
                 item_id, item_name, category_id, category_name, before_data, after_data)
                VALUES (?, ?, ?, 'REQUEST_REJECT', ?, ?, ?, ?, ?, ?, ?)
            ");
            $stmt->execute([
                $user_id,
                $full_name,
                $user_role,
                "Rejected request #{$request['reference']} for {$request['quantity']} units of {$request['item_name']}",
                $request['item_id'],
                $request['item_name'],
                $request['category_id'],
                $request['category_name'],
                json_encode(['status' => 'pending', 'request_id' => $request_id]),
                json_encode([
                    'status' => 'rejected', 
                    'rejected_by' => $full_name,
                    'rejected_at' => date('Y-m-d H:i:s'),
                    'reason' => $reject_reason
                ])
            ]);
            
            $pdo->commit();
            $success = "Request #{$request['reference']} rejected.";
            
        } catch (Exception $e) {
            $pdo->rollBack();
            $error = $e->getMessage();
        }
    }
    
    header("Location: approval.php?" . ($success ? "success=" . urlencode($success) : "error=" . urlencode($error)));
    exit();
}

// Get success/error messages from URL
if (isset($_GET['success'])) {
    $success = urldecode($_GET['success']);
}
if (isset($_GET['error'])) {
    $error = urldecode($_GET['error']);
}

// --- FILTER PARAMETERS FOR APPROVAL HISTORY ---
$history_status = isset($_GET['history_status']) ? $_GET['history_status'] : '';
$history_priority = isset($_GET['history_priority']) ? $_GET['history_priority'] : '';
$history_item = isset($_GET['history_item']) ? intval($_GET['history_item']) : 0;
$history_date_from = isset($_GET['history_date_from']) ? $_GET['history_date_from'] : '';
$history_date_to = isset($_GET['history_date_to']) ? $_GET['history_date_to'] : '';
$history_search = isset($_GET['history_search']) ? trim($_GET['history_search']) : '';
$page = isset($_GET['page']) ? max(1, intval($_GET['page'])) : 1;
$per_page = 15;
$offset = ($page - 1) * $per_page;

// Get pending requests, recent approvals, statistics (unchanged)
try {
    // Count pending requests
    $stmt = $pdo->query("
        SELECT COUNT(*) as pending_count 
        FROM requests 
        WHERE status = 'pending'
    ");
    $pending_count = $stmt->fetch()['pending_count'];
    
    // Get pending requests with details
    $stmt = $pdo->query("
        SELECT 
            r.*,
            i.name as item_name,
            i.sku,
            i.category_id,
            c.name as category_name,
            c.color as category_color,
            u.full_name as requester_name,
            u.username as requester_username,
            DATE_FORMAT(r.created_at, '%Y-%m-%d %H:%i:%s') as request_date_formatted,
            DATE_FORMAT(r.needed_by, '%Y-%m-%d') as needed_by_formatted,
            (
                SELECT COALESCE(SUM(CASE WHEN st.type = 'IN' AND st.status = 'approved' THEN st.qty ELSE 0 END), 0) - 
                       COALESCE(SUM(CASE WHEN st.type = 'OUT' AND st.status = 'approved' THEN st.qty ELSE 0 END), 0)
                FROM stock_transactions st
                WHERE st.item_id = i.id
            ) as current_stock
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
    ");
    $pending_requests = $stmt->fetchAll();
    
    // Get recent approvals (last 5)
    $stmt = $pdo->query("
        SELECT 
            r.*,
            i.name as item_name,
            i.sku,
            i.category_id,
            c.name as category_name,
            c.color as category_color,
            u.full_name as requester_name,
            approver.full_name as approver_name,
            DATE_FORMAT(r.approved_at, '%Y-%m-%d %H:%i:%s') as approved_date_formatted,
            DATE_FORMAT(r.created_at, '%Y-%m-%d %H:%i:%s') as request_date_formatted
        FROM requests r
        JOIN items i ON r.item_id = i.id
        LEFT JOIN categories c ON i.category_id = c.id
        JOIN users u ON r.user_id = u.id
        LEFT JOIN users approver ON r.approved_by = approver.id
        WHERE r.status IN ('approved', 'rejected')
        ORDER BY r.approved_at DESC 
        LIMIT 5
    ");
    $recent_approvals = $stmt->fetchAll();
    
    // Get approval statistics (unchanged)
    $stmt = $pdo->query("
        SELECT 
            COUNT(*) as total,
            SUM(CASE WHEN status = 'approved' THEN 1 ELSE 0 END) as approved_count,
            SUM(CASE WHEN status = 'rejected' THEN 1 ELSE 0 END) as rejected_count,
            SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END) as pending_count,
            DATE(approved_at) as approval_date
        FROM requests 
        WHERE approved_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)
        GROUP BY DATE(approved_at)
        ORDER BY approval_date DESC
        LIMIT 7
    ");
    $approval_stats = $stmt->fetchAll();
    
    // Get today's statistics
    $stmt = $pdo->query("
        SELECT 
            COUNT(*) as today_total,
            SUM(CASE WHEN status = 'approved' AND DATE(approved_at) = CURDATE() THEN 1 ELSE 0 END) as today_approved,
            SUM(CASE WHEN status = 'rejected' AND DATE(approved_at) = CURDATE() THEN 1 ELSE 0 END) as today_rejected,
            SUM(CASE WHEN status = 'pending' AND DATE(created_at) = CURDATE() THEN 1 ELSE 0 END) as today_pending
        FROM requests
    ");
    $today_stats = $stmt->fetch();
    
    // Get all items for filter dropdown
    $items_stmt = $pdo->query("SELECT id, name, sku FROM items ORDER BY name");
    $all_items = $items_stmt->fetchAll();
    
} catch (PDOException $e) {
    error_log("Approval page error: " . $e->getMessage());
    $error = "Unable to load approval data: " . $e->getMessage();
}

// --- HISTORY QUERY WITH FILTERS AND PAGINATION (FIXED) ---
try {
    $history_conditions = [];
    $history_params = [];

    // Build WHERE conditions
    if (!empty($history_status)) {
        $history_conditions[] = "r.status = :status";
        $history_params[':status'] = $history_status;
    }
    if (!empty($history_priority)) {
        $history_conditions[] = "r.priority = :priority";
        $history_params[':priority'] = $history_priority;
    }
    if ($history_item > 0) {
        $history_conditions[] = "r.item_id = :item_id";
        $history_params[':item_id'] = $history_item;
    }
    if (!empty($history_date_from)) {
        $history_conditions[] = "DATE(r.created_at) >= :date_from";
        $history_params[':date_from'] = $history_date_from;
    }
    if (!empty($history_date_to)) {
        $history_conditions[] = "DATE(r.created_at) <= :date_to";
        $history_params[':date_to'] = $history_date_to;
    }
    if (!empty($history_search)) {
        $history_conditions[] = "(r.reference LIKE :search OR i.name LIKE :search OR i.sku LIKE :search OR u.full_name LIKE :search)";
        $history_params[':search'] = "%$history_search%";
    }

    $where_clause = "";
    if (!empty($history_conditions)) {
        $where_clause = " WHERE " . implode(" AND ", $history_conditions);
    }

    // Count total records for pagination
    $count_sql = "
        SELECT COUNT(*) as total
        FROM requests r
        JOIN items i ON r.item_id = i.id
        JOIN users u ON r.user_id = u.id
    " . $where_clause;
    $count_stmt = $pdo->prepare($count_sql);
    $count_stmt->execute($history_params);
    $total_history = $count_stmt->fetch()['total'];
    $total_pages = ceil($total_history / $per_page);

    // ✅ FIXED: Added requester_username and current_stock subquery
    $history_sql = "
        SELECT 
            r.*,
            i.name as item_name,
            i.sku,
            c.name as category_name,
            c.color as category_color,
            u.full_name as requester_name,
            u.username as requester_username,
            approver.full_name as approver_name,
            DATE_FORMAT(r.created_at, '%Y-%m-%d %H:%i:%s') as created_at_formatted,
            DATE_FORMAT(r.approved_at, '%Y-%m-%d %H:%i:%s') as approved_at_formatted,
            (
                SELECT COALESCE(SUM(CASE WHEN st.type = 'IN' AND st.status = 'approved' THEN st.qty ELSE 0 END), 0) - 
                       COALESCE(SUM(CASE WHEN st.type = 'OUT' AND st.status = 'approved' THEN st.qty ELSE 0 END), 0)
                FROM stock_transactions st
                WHERE st.item_id = i.id
            ) as current_stock
        FROM requests r
        JOIN items i ON r.item_id = i.id
        LEFT JOIN categories c ON i.category_id = c.id
        JOIN users u ON r.user_id = u.id
        LEFT JOIN users approver ON r.approved_by = approver.id
    " . $where_clause . "
        ORDER BY r.created_at DESC
        LIMIT :offset, :per_page
    ";

    $history_stmt = $pdo->prepare($history_sql);
    // Bind parameters
    foreach ($history_params as $key => $value) {
        $history_stmt->bindValue($key, $value);
    }
    $history_stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
    $history_stmt->bindValue(':per_page', $per_page, PDO::PARAM_INT);
    $history_stmt->execute();
    $history_requests = $history_stmt->fetchAll();

} catch (PDOException $e) {
    error_log("Approval history error: " . $e->getMessage());
    $history_error = "Unable to load history data.";
    $history_requests = [];
    $total_history = 0;
    $total_pages = 1;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Request Approvals - Office Inventory System</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        /* ===== EXISTING STYLES (kept as is) ===== */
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

        /* ========== NOTIFICATION BADGE (NEW) ========== */
        .notification-badge {
            background: var(--danger);
            color: white;
            font-size: 0.75rem;
            font-weight: 700;
            padding: 0.2rem 0.55rem;
            border-radius: 30px;
            margin-left: 0.5rem;
            display: inline-block;
            line-height: 1;
            box-shadow: 0 2px 5px rgba(230, 57, 70, 0.4);
            animation: pulse-notification 1.5s infinite;
        }

        @keyframes pulse-notification {
            0% { box-shadow: 0 0 0 0 rgba(230, 57, 70, 0.6); }
            70% { box-shadow: 0 0 0 8px rgba(230, 57, 70, 0); }
            100% { box-shadow: 0 0 0 0 rgba(230, 57, 70, 0); }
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

        .dropdown:hover .dropdown-content {
            display: block;
        }

        .dropdown:hover .dropdown-btn i:last-child {
            transform: rotate(180deg);
        }

        .dropdown.active .dropdown-content {
            display: block;
        }

        .dropdown.active .dropdown-btn i:last-child {
            transform: rotate(180deg);
        }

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

        .stat-card.pending::before { background: var(--warning); }
        .stat-card.approved::before { background: var(--success); }
        .stat-card.rejected::before { background: var(--danger); }
        .stat-card.today::before { background: var(--info); }

        .stat-header {
            display: flex;
            justify-content: space-between;
            align-items: flex-start;
            margin-bottom: 1rem;
        }

        .stat-icon {
            font-size: 2.5rem;
            opacity: 0.9;
        }

        .stat-card.pending .stat-icon { color: var(--warning); }
        .stat-card.approved .stat-icon { color: var(--success); }
        .stat-card.rejected .stat-icon { color: var(--danger); }
        .stat-card.today .stat-icon { color: var(--info); }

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

        .stat-card.pending .stat-number { color: var(--warning); }
        .stat-card.approved .stat-number { color: var(--success); }
        .stat-card.rejected .stat-number { color: var(--danger); }
        .stat-card.today .stat-number { color: var(--info); }

        .stat-description {
            font-size: 0.85rem;
            color: var(--gray);
            margin-top: auto;
        }

        .approval-grid {
            display: grid;
            grid-template-columns: 2fr 1fr;
            gap: 2rem;
            margin-bottom: 2rem;
        }

        @media (max-width: 1200px) {
            .approval-grid {
                grid-template-columns: 1fr;
            }
        }

        .approval-container {
            background: white;
            padding: 1.8rem;
            border-radius: var(--border-radius);
            box-shadow: var(--shadow);
            margin-bottom: 2rem;
            border: 1px solid rgba(0,0,0,0.03);
        }

        .section-title {
            font-size: 1.3rem;
            font-weight: 600;
            color: var(--dark);
            margin-bottom: 1.5rem;
            display: flex;
            align-items: center;
            gap: 0.5rem;
        }

        .request-card {
            background: white;
            border-radius: var(--border-radius);
            padding: 1.5rem;
            margin-bottom: 1rem;
            border: 1px solid rgba(0,0,0,0.1);
            transition: var(--transition);
            position: relative;
        }

        .request-card:hover {
            box-shadow: 0 5px 15px rgba(0,0,0,0.1);
            transform: translateY(-2px);
        }

        .request-header {
            display: flex;
            justify-content: space-between;
            align-items: flex-start;
            margin-bottom: 1rem;
            padding-bottom: 1rem;
            border-bottom: 1px solid rgba(0,0,0,0.1);
        }

        .request-ref {
            font-weight: 600;
            color: var(--primary);
            font-size: 1.1rem;
        }

        .request-date {
            color: var(--gray);
            font-size: 0.9rem;
        }

        .request-body {
            display: grid;
            grid-template-columns: 2fr 1fr 1fr;
            gap: 1.5rem;
            margin-bottom: 1rem;
        }

        @media (max-width: 768px) {
            .request-body {
                grid-template-columns: 1fr;
            }
        }

        .item-info {
            display: flex;
            align-items: flex-start;
            gap: 1rem;
        }

        .category-badge {
            padding: 0.25rem 0.75rem;
            border-radius: 20px;
            font-size: 0.75rem;
            font-weight: 600;
            display: inline-block;
        }

        .item-details h4 {
            margin-bottom: 0.25rem;
            color: var(--dark);
        }

        .item-details .sku {
            color: var(--gray);
            font-size: 0.85rem;
        }

        .requester-info {
            display: flex;
            flex-direction: column;
            gap: 0.5rem;
        }

        .requester-name {
            font-weight: 600;
        }

        .requester-username {
            color: var(--gray);
            font-size: 0.85rem;
        }

        .request-meta {
            display: flex;
            flex-direction: column;
            gap: 0.5rem;
        }

        .quantity-badge {
            background: rgba(255, 0, 0, 0.1);
            color: var(--primary);
            padding: 0.25rem 0.75rem;
            border-radius: 20px;
            font-weight: 600;
            display: inline-block;
            width: fit-content;
        }

        .priority-badge {
            padding: 0.25rem 0.75rem;
            border-radius: 20px;
            font-size: 0.75rem;
            font-weight: 600;
            display: inline-block;
        }

        .priority-low { background: rgba(76, 201, 240, 0.1); color: var(--success); }
        .priority-medium { background: rgba(255, 193, 7, 0.1); color: #ffc107; }
        .priority-high { background: rgba(247, 37, 133, 0.1); color: var(--warning); }
        .priority-urgent { background: rgba(230, 57, 70, 0.1); color: var(--danger); }

        .stock-info {
            background: rgba(0,0,0,0.02);
            padding: 0.75rem;
            border-radius: 8px;
            margin-top: 0.5rem;
            font-size: 0.9rem;
        }

        .stock-available { color: var(--success); font-weight: 600; }
        .stock-low { color: var(--warning); font-weight: 600; }
        .stock-critical { color: var(--danger); font-weight: 600; }

        .request-footer {
            display: flex;
            justify-content: space-between;
            align-items: center;
            padding-top: 1rem;
            border-top: 1px solid rgba(0,0,0,0.1);
        }

        .request-reason {
            color: var(--dark);
            font-style: italic;
            max-width: 70%;
        }

        .approval-actions {
            display: flex;
            gap: 0.5rem;
        }

        .btn {
            padding: 0.5rem 1.25rem;
            border: none;
            border-radius: 6px;
            cursor: pointer;
            font-weight: 500;
            display: flex;
            align-items: center;
            gap: 0.5rem;
            transition: var(--transition);
            font-size: 0.9rem;
        }

        .btn-approve {
            background: var(--success);
            color: white;
        }

        .btn-approve:hover {
            background: #3da8c9;
            transform: translateY(-2px);
            box-shadow: 0 4px 12px rgba(76, 201, 240, 0.3);
        }

        .btn-reject {
            background: var(--danger);
            color: white;
        }

        .btn-reject:hover {
            background: #c1121f;
            transform: translateY(-2px);
            box-shadow: 0 4px 12px rgba(230, 57, 70, 0.3);
        }

        .btn-edit {
            background: var(--info);
            color: white;
        }

        .btn-edit:hover {
            background: #4a0a9e;
            transform: translateY(-2px);
            box-shadow: 0 4px 12px rgba(86, 11, 173, 0.3);
        }

        .empty-state {
            text-align: center;
            color: var(--gray);
            padding: 3rem;
            font-style: italic;
            display: flex;
            flex-direction: column;
            align-items: center;
            gap: 1rem;
        }

        .empty-state i {
            font-size: 3rem;
            opacity: 0.5;
        }

        .message-alert {
            padding: 1rem 1.5rem;
            border-radius: var(--border-radius);
            margin-bottom: 1.5rem;
            display: flex;
            align-items: center;
            gap: 1rem;
            animation: slideIn 0.3s ease;
        }

        .alert-success {
            background: rgba(76, 201, 240, 0.1);
            color: var(--success);
            border-left: 4px solid var(--success);
        }

        .alert-error {
            background: rgba(230, 57, 70, 0.1);
            color: var(--danger);
            border-left: 4px solid var(--danger);
        }

        .approval-history {
            max-height: 600px;
            overflow-y: auto;
        }

        .approval-item {
            padding: 1rem;
            border-bottom: 1px solid rgba(0,0,0,0.1);
            display: flex;
            justify-content: space-between;
            align-items: center;
        }

        .approval-item:last-child {
            border-bottom: none;
        }

        .approval-item-info h5 {
            margin-bottom: 0.25rem;
            color: var(--dark);
        }

        .approval-item-meta {
            display: flex;
            align-items: center;
            gap: 1rem;
            font-size: 0.85rem;
            color: var(--gray);
        }

        .status-badge {
            padding: 0.25rem 0.75rem;
            border-radius: 20px;
            font-size: 0.75rem;
            font-weight: 600;
        }

        .status-approved { background: rgba(76, 201, 240, 0.1); color: var(--success); }
        .status-rejected { background: rgba(230, 57, 70, 0.1); color: var(--danger); }
        .status-pending { background: rgba(247, 37, 133, 0.1); color: var(--warning); }

        /* ===== NEW STYLES FOR HISTORY TABLE & FILTERS ===== */
        .history-section {
            margin-top: 3rem;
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

        .btn-outline {
            background: white;
            border: 2px solid var(--primary);
            color: var(--primary);
        }

        .btn-outline:hover {
            background: var(--primary);
            color: white;
        }

        .table-container {
            background: white;
            border-radius: var(--border-radius);
            box-shadow: var(--shadow);
            overflow: hidden;
            margin-bottom: 1.5rem;
            border: 1px solid rgba(0,0,0,0.03);
        }

        .table {
            width: 100%;
            border-collapse: collapse;
        }

        .table th {
            background: var(--primary);
            color: white;
            font-weight: 600;
            padding: 1rem;
            text-align: left;
            font-size: 0.85rem;
            text-transform: uppercase;
            letter-spacing: 0.5px;
        }

        .table td {
            padding: 1rem;
            border-bottom: 1px solid #e1e8ed;
            vertical-align: middle;
        }

        .table tr:hover {
            background: #f8f9fa;
        }

        .pagination {
            display: flex;
            justify-content: center;
            align-items: center;
            gap: 0.5rem;
            margin-top: 1rem;
        }

        .pagination-btn {
            padding: 0.5rem 1rem;
            border: 1px solid #e1e8ed;
            border-radius: 6px;
            background: white;
            color: var(--dark);
            cursor: pointer;
            transition: var(--transition);
            text-decoration: none;
            display: inline-flex;
            align-items: center;
            gap: 0.3rem;
        }

        .pagination-btn:hover {
            background: var(--primary-light);
            color: white;
            border-color: var(--primary-light);
        }

        .pagination-btn.active {
            background: var(--primary);
            color: white;
            border-color: var(--primary);
        }

        .pagination-info {
            color: var(--gray);
            font-size: 0.9rem;
            margin-right: 1rem;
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

        .badge-success { background: rgba(76, 201, 240, 0.1); color: var(--success); }
        .badge-danger { background: rgba(230, 57, 70, 0.1); color: var(--danger); }
        .badge-warning { background: rgba(247, 37, 133, 0.1); color: var(--warning); }

        .modal {
            display: none;
            position: fixed;
            top: 0;
            left: 0;
            right: 0;
            bottom: 0;
            background: rgba(0,0,0,0.5);
            z-index: 2000;
            align-items: center;
            justify-content: center;
        }

        .modal-content {
            background: white;
            padding: 2rem;
            border-radius: var(--border-radius);
            max-width: 500px;
            width: 90%;
            box-shadow: var(--shadow);
        }

        .modal-actions {
            display: flex;
            justify-content: flex-end;
            gap: 0.5rem;
            margin-top: 1.5rem;
        }

        .modal textarea,
        .modal input[type="number"],
        .modal input[type="text"] {
            width: 100%;
            padding: 0.75rem;
            border: 1px solid var(--gray-light);
            border-radius: 6px;
            font-family: inherit;
            font-size: 0.95rem;
        }

        .modal input[type="number"] {
            width: 120px;
        }

        .stock-warning {
            color: var(--danger);
            font-size: 0.9rem;
            margin-top: 0.5rem;
            display: flex;
            align-items: center;
            gap: 0.3rem;
        }

        @keyframes slideIn {
            from { opacity: 0; transform: translateY(-10px); }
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
            .request-header {
                flex-direction: column;
                gap: 0.5rem;
            }
            .request-footer {
                flex-direction: column;
                gap: 1rem;
                align-items: stretch;
            }
            .request-reason {
                max-width: 100%;
                text-align: center;
            }
            .approval-actions {
                width: 100%;
                justify-content: center;
            }
            .filters-grid {
                grid-template-columns: 1fr;
            }
            .table-container {
                overflow-x: auto;
            }
            .table {
                min-width: 1000px;
            }
        }

        @media (max-width: 480px) {
            .nav-link, .logout-btn {
                padding: 0.5rem 0.8rem;
                font-size: 0.9rem;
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

            <!-- Approval link with notification badge -->
            <a href="approval.php" class="nav-link <?php echo $current_page == 'approval.php' ? 'active' : ''; ?>">
                <i class="fas fa-check"></i> Approval
                <?php if ($pending_count > 0): ?>
                    <span class="notification-badge"><?php echo $pending_count; ?></span>
                <?php endif; ?>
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
            <p>Review and manage pending item requests from users in Malaysia.</p>
            <div class="malaysia-time-display">
                <i class="fas fa-globe-asia"></i>
                <span id="malaysia-time"><?php echo date('h:i:s A'); ?></span>
                <span class="timezone-label">MYT</span>
                <span class="live-indicator"></span>
            </div>
        </div>

        <!-- Messages -->
        <?php if ($success): ?>
            <div class="message-alert alert-success">
                <i class="fas fa-check-circle"></i>
                <div><?php echo htmlspecialchars($success); ?></div>
            </div>
        <?php endif; ?>
        
        <?php if ($error): ?>
            <div class="message-alert alert-error">
                <i class="fas fa-exclamation-circle"></i>
                <div><?php echo htmlspecialchars($error); ?></div>
            </div>
        <?php endif; ?>

        <!-- Statistics -->
        <div class="stats-grid">
            <div class="stat-card pending">
                <div class="stat-header">
                    <div class="stat-icon"><i class="fas fa-hourglass-half"></i></div>
                </div>
                <div class="stat-content">
                    <h3>Pending Requests</h3>
                    <div class="stat-number"><?php echo $pending_count; ?></div>
                    <div class="stat-description">Awaiting approval</div>
                </div>
            </div>
            
            <div class="stat-card approved">
                <div class="stat-header">
                    <div class="stat-icon"><i class="fas fa-check-circle"></i></div>
                </div>
                <div class="stat-content">
                    <h3>Approved Today</h3>
                    <div class="stat-number"><?php echo isset($today_stats['today_approved']) ? $today_stats['today_approved'] : 0; ?></div>
                    <div class="stat-description">Requests approved</div>
                </div>
            </div>
            
            <div class="stat-card rejected">
                <div class="stat-header">
                    <div class="stat-icon"><i class="fas fa-times-circle"></i></div>
                </div>
                <div class="stat-content">
                    <h3>Rejected Today</h3>
                    <div class="stat-number"><?php echo isset($today_stats['today_rejected']) ? $today_stats['today_rejected'] : 0; ?></div>
                    <div class="stat-description">Requests rejected</div>
                </div>
            </div>
            
            <div class="stat-card today">
                <div class="stat-header">
                    <div class="stat-icon"><i class="fas fa-calendar-day"></i></div>
                </div>
                <div class="stat-content">
                    <h3>New Today</h3>
                    <div class="stat-number"><?php echo isset($today_stats['today_pending']) ? $today_stats['today_pending'] : 0; ?></div>
                    <div class="stat-description">New requests today</div>
                </div>
            </div>
        </div>

        <!-- Main Approval Grid -->
        <div class="approval-grid">
            <!-- Left Column - Pending Requests -->
            <div class="main-content">
                <div class="approval-container">
                    <h3 class="section-title"><i class="fas fa-hourglass-half"></i> Pending Requests (<?php echo $pending_count; ?>)</h3>
                    
                    <?php if (empty($pending_requests)): ?>
                        <div class="empty-state">
                            <i class="fas fa-check-circle"></i>
                            <div>No pending requests at the moment!</div>
                            <small>All requests have been processed.</small>
                        </div>
                    <?php else: ?>
                        <?php foreach ($pending_requests as $request): 
                            $stock_class = 'stock-available';
                            if ($request['current_stock'] <= 10) $stock_class = 'stock-low';
                            if ($request['current_stock'] <= 5) $stock_class = 'stock-critical';
                        ?>
                        <div class="request-card">
                            <div class="request-header">
                                <div class="request-ref"><?php echo htmlspecialchars($request['reference']); ?></div>
                                <div class="request-date">
                                    <?php echo date('M d, Y h:i A', strtotime($request['request_date_formatted'])); ?>
                                    <?php if ($request['needed_by_formatted']): ?>
                                        <br><small>Needed by: <?php echo $request['needed_by_formatted']; ?></small>
                                    <?php endif; ?>
                                </div>
                            </div>
                            
                            <div class="request-body">
                                <div class="item-info">
                                    <div class="category-badge" style="background: <?php echo $request['category_color'] ?? '#6b7280'; ?>20; color: <?php echo $request['category_color'] ?? '#6b7280'; ?>;">
                                        <?php echo htmlspecialchars($request['category_name'] ?? 'Uncategorized'); ?>
                                    </div>
                                    <div class="item-details">
                                        <h4><?php echo htmlspecialchars($request['item_name']); ?></h4>
                                        <div class="sku">SKU: <?php echo htmlspecialchars($request['sku']); ?></div>
                                        <div class="stock-info">
                                            Current Stock: 
                                            <span class="<?php echo $stock_class; ?>">
                                                <?php echo $request['current_stock']; ?> units
                                            </span>
                                            <?php if ($request['current_stock'] < $request['quantity']): ?>
                                                <br><small style="color: var(--danger);">⚠ Insufficient stock!</small>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                </div>
                                
                                <div class="requester-info">
                                    <div class="requester-name"><?php echo htmlspecialchars($request['requester_name']); ?></div>
                                    <div class="requester-username">@<?php echo htmlspecialchars($request['requester_username']); ?></div>
                                </div>
                                
                                <div class="request-meta">
                                    <div class="quantity-badge"><?php echo $request['quantity']; ?> units</div>
                                    <div class="priority-badge priority-<?php echo $request['priority']; ?>">
                                        <?php echo ucfirst($request['priority']); ?> priority
                                    </div>
                                </div>
                            </div>
                            
                            <div class="request-footer">
                                <div class="request-reason">
                                    <i class="fas fa-comment-alt"></i> "<?php echo htmlspecialchars($request['reason']); ?>"
                                </div>
                                
                                <div class="approval-actions">
                                    <!-- Approve with Edit button - opens modal -->
                                    <button type="button" class="btn btn-approve" 
                                            onclick="openApproveEditModal(<?php echo $request['id']; ?>, 
                                                '<?php echo addslashes($request['reference']); ?>', 
                                                <?php echo $request['quantity']; ?>, 
                                                <?php echo $request['current_stock']; ?>)">
                                        <i class="fas fa-check"></i> Edit & Approve
                                    </button>
                                    
                                    <!-- Reject Button -->
                                    <button type="button" class="btn btn-reject" 
                                            onclick="openRejectModal(<?php echo $request['id']; ?>, '<?php echo addslashes($request['reference']); ?>')">
                                        <i class="fas fa-times"></i> Reject
                                    </button>
                                </div>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
            </div>

            <!-- Right Column - Recent Approvals -->
            <div class="sidebar">
                <div class="approval-container">
                    <h3 class="section-title"><i class="fas fa-history"></i> Recent Approvals</h3>
                    
                    <div class="approval-history">
                        <?php if (empty($recent_approvals)): ?>
                            <div class="empty-state" style="padding: 2rem;">
                                <i class="fas fa-history"></i>
                                <div>No recent approvals</div>
                            </div>
                        <?php else: ?>
                            <?php foreach ($recent_approvals as $approval): ?>
                            <div class="approval-item">
                                <div class="approval-item-info">
                                    <h5><?php echo htmlspecialchars($approval['item_name']); ?></h5>
                                    <div class="approval-item-meta">
                                        <span><?php echo $approval['quantity']; ?> units</span>
                                        <span>•</span>
                                        <span class="category-badge" style="background: <?php echo $approval['category_color'] ?? '#6b7280'; ?>20; color: <?php echo $approval['category_color'] ?? '#6b7280'; ?>; padding: 0.1rem 0.5rem;">
                                            <?php echo htmlspecialchars($approval['category_name'] ?? 'Uncategorized'); ?>
                                        </span>
                                    </div>
                                </div>
                                <div>
                                    <span class="status-badge status-<?php echo $approval['status']; ?>">
                                        <?php echo ucfirst($approval['status']); ?>
                                    </span>
                                    <div style="font-size: 0.75rem; color: var(--gray); margin-top: 0.25rem;">
                                        <?php echo $approval['approver_name'] ? 'by ' . htmlspecialchars($approval['approver_name']) : 'Auto-approved'; ?>
                                    </div>
                                </div>
                            </div>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>

        <!-- ========== NEW SECTION: APPROVAL HISTORY WITH FILTERS ========== -->
        <div class="history-section">
            <!-- Filter Form -->
            <div class="filters-card">
                <h3 class="section-title" style="margin-bottom: 1.5rem;">
                    <i class="fas fa-filter"></i> Filter Approval History
                </h3>
                <form method="GET" action="">
                    <input type="hidden" name="report" value="approvals"> <!-- dummy to keep compatibility -->
                    <div class="filters-grid">
                        <!-- Status Filter -->
                        <div class="form-group">
                            <label><i class="fas fa-tag"></i> Status</label>
                            <select name="history_status" class="form-control">
                                <option value="">All Statuses</option>
                                <option value="pending" <?php echo $history_status == 'pending' ? 'selected' : ''; ?>>Pending</option>
                                <option value="approved" <?php echo $history_status == 'approved' ? 'selected' : ''; ?>>Approved</option>
                                <option value="rejected" <?php echo $history_status == 'rejected' ? 'selected' : ''; ?>>Rejected</option>
                            </select>
                        </div>
                        
                        <!-- Priority Filter -->
                        <div class="form-group">
                            <label><i class="fas fa-flag"></i> Priority</label>
                            <select name="history_priority" class="form-control">
                                <option value="">All Priorities</option>
                                <option value="low" <?php echo $history_priority == 'low' ? 'selected' : ''; ?>>Low</option>
                                <option value="medium" <?php echo $history_priority == 'medium' ? 'selected' : ''; ?>>Medium</option>
                                <option value="high" <?php echo $history_priority == 'high' ? 'selected' : ''; ?>>High</option>
                                <option value="urgent" <?php echo $history_priority == 'urgent' ? 'selected' : ''; ?>>Urgent</option>
                            </select>
                        </div>
                        
                        <!-- Item Filter -->
                        <div class="form-group">
                            <label><i class="fas fa-box"></i> Item</label>
                            <select name="history_item" class="form-control">
                                <option value="">All Items</option>
                                <?php foreach ($all_items as $item): ?>
                                    <option value="<?php echo $item['id']; ?>" <?php echo $history_item == $item['id'] ? 'selected' : ''; ?>>
                                        <?php echo htmlspecialchars($item['name'] . ' (' . $item['sku'] . ')'); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        
                        <!-- Date Range -->
                        <div class="form-group">
                            <label><i class="fas fa-calendar-alt"></i> Date From</label>
                            <input type="date" name="history_date_from" class="form-control" value="<?php echo $history_date_from; ?>">
                        </div>
                        <div class="form-group">
                            <label><i class="fas fa-calendar-alt"></i> Date To</label>
                            <input type="date" name="history_date_to" class="form-control" value="<?php echo $history_date_to; ?>">
                        </div>
                        
                        <!-- Search -->
                        <div class="form-group search-box">
                            <label><i class="fas fa-search"></i> Search</label>
                            <div class="search-icon"><i class="fas fa-search"></i></div>
                            <input type="text" name="history_search" class="form-control search-input" 
                                   placeholder="Reference, Item, Requester..." 
                                   value="<?php echo htmlspecialchars($history_search); ?>">
                        </div>
                        
                        <!-- Action Buttons -->
                        <div class="form-group">
                            <label>&nbsp;</label>
                            <button type="submit" class="btn btn-approve" style="width: 100%;">
                                <i class="fas fa-filter"></i> Apply Filters
                            </button>
                        </div>
                        <div class="form-group">
                            <label>&nbsp;</label>
                            <a href="approval.php" class="btn btn-reject" style="width: 100%; background: var(--gray);">
                                <i class="fas fa-times"></i> Clear Filters
                            </a>
                        </div>
                    </div>
                </form>
            </div>

            <!-- History Table -->
            <div class="table-container">
                <h3 class="section-title" style="padding: 1rem 1.5rem 0 1.5rem; margin-bottom: 0;">
                    <i class="fas fa-list-ul"></i> Approval History
                    <span style="font-size: 0.9rem; color: var(--gray); margin-left: 1rem;">
                        <?php echo $total_history; ?> records found
                    </span>
                </h3>
                
                <?php if (isset($history_error)): ?>
                    <div class="empty-state">
                        <i class="fas fa-exclamation-triangle"></i>
                        <p><?php echo htmlspecialchars($history_error); ?></p>
                    </div>
                <?php elseif (empty($history_requests)): ?>
                    <div class="empty-state">
                        <i class="fas fa-inbox"></i>
                        <p>No requests found matching your criteria.</p>
                    </div>
                <?php else: ?>
                    <div style="overflow-x: auto;">
                        <table class="table">
                            <thead>
                                <tr>
                                    <th>Reference</th>
                                    <th>Date Requested</th>
                                    <th>Item</th>
                                    <th>Category</th>
                                    <th>Qty</th>
                                    <th>Priority</th>
                                    <th>Requester</th>
                                    <th>Status</th>
                                    <th>Processed By</th>
                                    <th>Processed Date</th>
                                    <th>Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($history_requests as $req): ?>
                                    <tr>
                                        <td>
                                            <span style="font-weight: 600; color: var(--primary);">
                                                <?php echo htmlspecialchars($req['reference']); ?>
                                            </span>
                                        </td>
                                        <td>
                                            <div><?php echo date('M j, Y', strtotime($req['created_at_formatted'])); ?></div>
                                            <small style="color: var(--gray);"><?php echo date('g:i A', strtotime($req['created_at_formatted'])); ?></small>
                                        </td>
                                        <td>
                                            <div><?php echo htmlspecialchars($req['item_name']); ?></div>
                                            <small style="color: var(--gray);">SKU: <?php echo htmlspecialchars($req['sku']); ?></small>
                                        </td>
                                        <td>
                                            <?php if ($req['category_name']): ?>
                                                <span class="category-badge" style="background: <?php echo $req['category_color'] ?? '#6b7280'; ?>20; color: <?php echo $req['category_color'] ?? '#6b7280'; ?>;">
                                                    <?php echo htmlspecialchars($req['category_name']); ?>
                                                </span>
                                            <?php else: ?>
                                                <span style="color: var(--gray);">-</span>
                                            <?php endif; ?>
                                        </td>
                                        <td style="font-weight: 600;">
                                            <?php echo $req['quantity']; ?>
                                        </td>
                                        <td>
                                            <span class="priority-badge priority-<?php echo $req['priority']; ?>">
                                                <?php echo ucfirst($req['priority']); ?>
                                            </span>
                                        </td>
                                        <td>
                                            <div><?php echo htmlspecialchars($req['requester_name']); ?></div>
                                            <small style="color: var(--gray);"><?php echo htmlspecialchars($req['requester_username']); ?></small>
                                        </td>
                                        <td>
                                            <span class="status-badge status-<?php echo $req['status']; ?>">
                                                <?php echo ucfirst($req['status']); ?>
                                            </span>
                                        </td>
                                        <td>
                                            <?php if ($req['status'] == 'pending'): ?>
                                                <span style="color: var(--gray);">-</span>
                                            <?php else: ?>
                                                <div><?php echo htmlspecialchars($req['approver_name'] ?? 'System'); ?></div>
                                                <?php if ($req['notes'] && preg_match('/Quantity changed from \d+ to \d+/', $req['notes'])): ?>
                                                    <small style="color: var(--info);">
                                                        <i class="fas fa-pencil-alt"></i> Edited
                                                    </small>
                                                <?php endif; ?>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <?php if ($req['status'] != 'pending' && $req['approved_at_formatted']): ?>
                                                <div><?php echo date('M j, Y', strtotime($req['approved_at_formatted'])); ?></div>
                                                <small style="color: var(--gray);"><?php echo date('g:i A', strtotime($req['approved_at_formatted'])); ?></small>
                                            <?php else: ?>
                                                <span style="color: var(--gray);">-</span>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <?php if ($req['status'] == 'pending'): ?>
                                                <div class="approval-actions" style="flex-direction: column;">
                                                    <button type="button" class="btn btn-approve btn-sm" 
                                                            onclick="openApproveEditModal(<?php echo $req['id']; ?>, 
                                                                '<?php echo addslashes($req['reference']); ?>', 
                                                                <?php echo $req['quantity']; ?>, 
                                                                <?php echo $req['current_stock'] ?? 0; ?>)"
                                                            style="width: 100%; padding: 0.4rem;">
                                                        <i class="fas fa-check"></i> Approve
                                                    </button>
                                                    <button type="button" class="btn btn-reject btn-sm" 
                                                            onclick="openRejectModal(<?php echo $req['id']; ?>, '<?php echo addslashes($req['reference']); ?>')"
                                                            style="width: 100%; padding: 0.4rem;">
                                                        <i class="fas fa-times"></i> Reject
                                                    </button>
                                                </div>
                                            <?php else: ?>
                                                <span style="color: var(--gray); font-size: 0.85rem;">Completed</span>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    
                    <!-- Pagination -->
                    <?php if ($total_pages > 1): ?>
                    <div class="pagination">
                        <div class="pagination-info">
                            Page <?php echo $page; ?> of <?php echo $total_pages; ?>
                        </div>
                        <div style="display: flex; gap: 0.5rem;">
                            <?php if ($page > 1): ?>
                                <a href="?<?php echo http_build_query(array_merge($_GET, ['page' => $page - 1])); ?>" 
                                   class="pagination-btn">
                                    <i class="fas fa-chevron-left"></i> Previous
                                </a>
                            <?php endif; ?>
                            
                            <?php
                            $start = max(1, $page - 2);
                            $end = min($total_pages, $page + 2);
                            for ($i = $start; $i <= $end; $i++):
                            ?>
                                <a href="?<?php echo http_build_query(array_merge($_GET, ['page' => $i])); ?>" 
                                   class="pagination-btn <?php echo $i == $page ? 'active' : ''; ?>">
                                    <?php echo $i; ?>
                                </a>
                            <?php endfor; ?>
                            
                            <?php if ($page < $total_pages): ?>
                                <a href="?<?php echo http_build_query(array_merge($_GET, ['page' => $page + 1])); ?>" 
                                   class="pagination-btn">
                                    Next <i class="fas fa-chevron-right"></i>
                                </a>
                            <?php endif; ?>
                        </div>
                    </div>
                    <?php endif; ?>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <!-- Reject Modal -->
    <div id="rejectModal" class="modal">
        <div class="modal-content">
            <h3 style="margin-bottom: 1rem;"><i class="fas fa-times-circle"></i> Reject Request</h3>
            <p id="rejectModalText">Please provide a reason for rejecting this request:</p>
            <form method="POST" id="rejectForm">
                <input type="hidden" name="request_id" id="rejectRequestId">
                <textarea name="reject_reason" placeholder="Enter rejection reason..." required></textarea>
                <div class="modal-actions">
                    <button type="button" class="btn" onclick="closeModal('rejectModal')" style="background: var(--gray-light); color: var(--dark);">
                        Cancel
                    </button>
                    <button type="submit" name="reject_request" class="btn btn-reject">
                        <i class="fas fa-times"></i> Confirm Reject
                    </button>
                </div>
            </form>
        </div>
    </div>

    <!-- Edit & Approve Modal -->
    <div id="approveEditModal" class="modal">
        <div class="modal-content">
            <h3 style="margin-bottom: 1rem;"><i class="fas fa-check-circle"></i> Edit & Approve Request</h3>
            <form method="POST" id="approveEditForm">
                <input type="hidden" name="request_id" id="editRequestId">
                <input type="hidden" name="approve_request" value="1">
                
                <div style="margin-bottom: 1rem;">
                    <p><strong>Request Reference:</strong> <span id="editRequestRef"></span></p>
                </div>
                
                <div style="display: flex; gap: 2rem; margin-bottom: 1rem;">
                    <div>
                        <label><strong>Original Quantity:</strong></label>
                        <p id="editOriginalQty" style="font-size: 1.2rem; font-weight: bold; color: var(--primary);"></p>
                    </div>
                    <div>
                        <label><strong>Available Stock:</strong></label>
                        <p id="editAvailableStock" style="font-size: 1.2rem; font-weight: bold;"></p>
                    </div>
                </div>
                
                <div style="margin-bottom: 1rem;">
                    <label for="approved_quantity"><strong>Approved Quantity:</strong></label>
                    <input type="number" name="approved_quantity" id="approved_quantity" min="1" required style="width: 100%; margin-top: 0.25rem;">
                    <div id="quantityWarning" class="stock-warning" style="display: none;">
                        <i class="fas fa-exclamation-triangle"></i> Warning: This exceeds available stock!
                    </div>
                </div>
                
                <div style="margin-bottom: 1rem;">
                    <label for="edit_reason"><strong>Reason for Edit (Optional):</strong></label>
                    <input type="text" name="edit_reason" id="edit_reason" placeholder="e.g., Partial approval" style="width: 100%; margin-top: 0.25rem;">
                </div>
                
                <div class="modal-actions">
                    <button type="button" class="btn" onclick="closeModal('approveEditModal')" style="background: var(--gray-light); color: var(--dark);">
                        Cancel
                    </button>
                    <button type="submit" name="approve_request" class="btn btn-approve">
                        <i class="fas fa-check"></i> Confirm Approve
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

        updateMalaysiaTime();
        setInterval(updateMalaysiaTime, 1000);

        // ============ Reject Modal Functions ============
        function openRejectModal(requestId, requestRef) {
            document.getElementById('rejectRequestId').value = requestId;
            document.getElementById('rejectModalText').innerHTML = 
                `Please provide a reason for rejecting request <strong>${requestRef}</strong>:`;
            document.getElementById('rejectModal').style.display = 'flex';
        }

        // ============ Edit & Approve Modal Functions ============
        function openApproveEditModal(requestId, requestRef, originalQty, availableStock) {
            document.getElementById('editRequestId').value = requestId;
            document.getElementById('editRequestRef').innerText = requestRef;
            document.getElementById('editOriginalQty').innerText = originalQty + ' units';
            document.getElementById('editAvailableStock').innerText = availableStock + ' units';
            
            const qtyInput = document.getElementById('approved_quantity');
            qtyInput.value = originalQty;
            qtyInput.max = '';
            
            const stockEl = document.getElementById('editAvailableStock');
            stockEl.className = '';
            if (availableStock <= 5) stockEl.classList.add('stock-critical');
            else if (availableStock <= 10) stockEl.classList.add('stock-low');
            else stockEl.classList.add('stock-available');
            
            checkQuantityWarning();
            qtyInput.removeEventListener('input', checkQuantityWarning);
            qtyInput.addEventListener('input', checkQuantityWarning);
            
            document.getElementById('edit_reason').value = '';
            document.getElementById('approveEditModal').style.display = 'flex';
        }

        function checkQuantityWarning() {
            const qty = parseInt(document.getElementById('approved_quantity').value) || 0;
            const available = parseInt(document.getElementById('editAvailableStock').innerText) || 0;
            const warningEl = document.getElementById('quantityWarning');
            warningEl.style.display = qty > available ? 'flex' : 'none';
        }

        // ============ Generic Modal Close ============
        function closeModal(modalId) {
            document.getElementById(modalId).style.display = 'none';
            if (modalId === 'rejectModal') {
                document.getElementById('rejectForm').reset();
            } else if (modalId === 'approveEditModal') {
                document.getElementById('approveEditForm').reset();
            }
        }

        // Close modal when clicking outside
        window.onclick = function(event) {
            ['rejectModal', 'approveEditModal'].forEach(id => {
                const modal = document.getElementById(id);
                if (event.target === modal) closeModal(id);
            });
        }

        // Close modal with Escape key
        document.addEventListener('keydown', function(e) {
            if (e.key === 'Escape') {
                ['rejectModal', 'approveEditModal'].forEach(id => {
                    const modal = document.getElementById(id);
                    if (modal.style.display === 'flex') closeModal(id);
                });
            }
        });

        // Confirm rejection
        document.getElementById('rejectForm').addEventListener('submit', function(e) {
            const reason = this.querySelector('textarea').value.trim();
            if (!reason) {
                e.preventDefault();
                alert('Please provide a rejection reason.');
                this.querySelector('textarea').focus();
            }
        });

        // Auto-refresh page every 30 seconds if there are pending requests
        <?php if ($pending_count > 0): ?>
        setTimeout(function() { window.location.reload(); }, 30000);
        <?php endif; ?>

        // Mobile dropdown toggle
        document.addEventListener('DOMContentLoaded', function() {
            const isTouchDevice = 'ontouchstart' in window || navigator.maxTouchPoints > 0;
            if (isTouchDevice) {
                document.querySelectorAll('.dropdown').forEach(dropdown => {
                    const btn = dropdown.querySelector('.dropdown-btn');
                    btn.addEventListener('click', function(e) {
                        e.preventDefault();
                        dropdown.classList.toggle('active');
                    });
                });
                document.addEventListener('click', function(e) {
                    document.querySelectorAll('.dropdown').forEach(dropdown => {
                        if (!dropdown.contains(e.target)) dropdown.classList.remove('active');
                    });
                });
            }
        });
    </script>
</body>
</html>