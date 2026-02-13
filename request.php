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
$error = '';
$success = '';

// Handle request approval/rejection (for admin only)
if ($user_role === 'admin' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['action']) && isset($_POST['request_id'])) {
        $request_id = $_POST['request_id'];
        $action = $_POST['action'];
        
        try {
            $pdo->beginTransaction();
            
            // Get request details
            $stmt = $pdo->prepare("
                SELECT r.*, i.name as item_name, i.id as item_id, i.category_id, c.name as category_name, c.color as category_color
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
            
            if ($action === 'approve') {
                // Check stock availability
                $stmt = $pdo->prepare("
                    SELECT i.id, i.name, i.reorder_level,
                           COALESCE(SUM(CASE WHEN st.type = 'IN' THEN st.qty ELSE 0 END), 0) - 
                           COALESCE(SUM(CASE WHEN st.type = 'OUT' THEN st.qty ELSE 0 END), 0) as current_stock
                    FROM items i
                    LEFT JOIN stock_transactions st ON i.id = st.item_id
                    WHERE i.id = ?
                    GROUP BY i.id
                ");
                $stmt->execute([$request['item_id']]);
                $item = $stmt->fetch();
                
                if ($item['current_stock'] < $request['quantity']) {
                    throw new Exception("Insufficient stock. Available: " . $item['current_stock'] . " units.");
                }
                
                // Update request status
                $stmt = $pdo->prepare("
                    UPDATE requests 
                    SET status = 'approved', 
                        approved_by = ?, 
                        approved_at = NOW()
                    WHERE id = ?
                ");
                $stmt->execute([$current_user_id, $request_id]);
                
                // Create stock transaction
                $reference = 'REQ-APPROVED-' . date('Ymd') . '-' . strtoupper(substr(uniqid(), -6));
                $notes = "Approved request #{$request['reference']}: {$request['reason']}";
                
                $stmt = $pdo->prepare("
                    INSERT INTO stock_transactions 
                    (item_id, qty, type, reference, notes, user_id, status, requested_by)
                    VALUES (?, ?, 'OUT', ?, ?, ?, 'approved', ?)
                ");
                $stmt->execute([
                    $request['item_id'],
                    $request['quantity'],
                    $reference,
                    $notes,
                    $current_user_id,
                    $request['user_id']
                ]);
                
                // Create audit log
                $stmt = $pdo->prepare("
                    INSERT INTO audit_logs 
                    (user_id, user_name, user_role, action_type, action_description, item_id, item_name, before_data, after_data)
                    VALUES (?, ?, ?, 'REQUEST_APPROVE', ?, ?, ?, ?, ?)
                ");
                $stmt->execute([
                    $current_user_id,
                    $full_name,
                    $user_role,
                    "Approved request #{$request['reference']} for {$request['quantity']} units of {$request['item_name']}",
                    $request['item_id'],
                    $request['item_name'],
                    json_encode(['status' => 'pending']),
                    json_encode(['status' => 'approved', 'approved_by' => $full_name])
                ]);
                
                $success = "Request #{$request['reference']} approved successfully!";
                
            } elseif ($action === 'reject') {
                $reject_reason = $_POST['reject_reason'] ?? 'No reason provided';
                
                // Update request status
                $stmt = $pdo->prepare("
                    UPDATE requests 
                    SET status = 'rejected', 
                        approved_by = ?, 
                        approved_at = NOW(),
                        notes = CONCAT(IFNULL(notes, ''), ' | Rejected: ', ?)
                    WHERE id = ?
                ");
                $stmt->execute([$current_user_id, $reject_reason, $request_id]);
                
                $success = "Request #{$request['reference']} rejected.";
                
            } elseif ($action === 'complete') {
                // Update request status
                $stmt = $pdo->prepare("
                    UPDATE requests 
                    SET status = 'completed'
                    WHERE id = ?
                ");
                $stmt->execute([$request_id]);
                
                $success = "Request #{$request['reference']} marked as completed.";
            }
            
            $pdo->commit();
            
        } catch (Exception $e) {
            $pdo->rollBack();
            $error = $e->getMessage();
        }
    }
}

// Handle new request submission
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['submit_request'])) {
    $item_id = $_POST['item_id'] ?? null;
    $quantity = $_POST['quantity'] ?? null;
    $reason = $_POST['reason'] ?? '';
    $priority = $_POST['priority'] ?? 'medium';
    $needed_by = $_POST['needed_by'] ?? null;
    $notes = $_POST['notes'] ?? '';

    // Validate inputs
    if (empty($item_id) || empty($quantity) || $quantity <= 0) {
        $error = "Please select an item and enter a valid quantity.";
    } else {
        try {
            $pdo->beginTransaction();
            
            // Check item availability
            $stmt = $pdo->prepare("
                SELECT i.id, i.name, i.sku, i.reorder_level,
                       COALESCE(SUM(CASE WHEN st.type = 'IN' THEN st.qty ELSE 0 END), 0) - 
                       COALESCE(SUM(CASE WHEN st.type = 'OUT' THEN st.qty ELSE 0 END), 0) as current_stock
                FROM items i
                LEFT JOIN stock_transactions st ON i.id = st.item_id
                WHERE i.id = ?
                GROUP BY i.id, i.name, i.sku, i.reorder_level
            ");
            $stmt->execute([$item_id]);
            $item = $stmt->fetch();
            
            if (!$item) {
                $error = "Selected item not found.";
            } elseif ($item['current_stock'] < $quantity) {
                $error = "Insufficient stock. Available: " . $item['current_stock'] . " units.";
            } else {
                // Get category info for audit log
                $stmt = $pdo->prepare("
                    SELECT c.name as category_name, c.color as category_color 
                    FROM items i 
                    LEFT JOIN categories c ON i.category_id = c.id 
                    WHERE i.id = ?
                ");
                $stmt->execute([$item_id]);
                $category = $stmt->fetch();
                
                // Generate request reference number
                $reference = 'REQ-' . date('Ymd') . '-' . strtoupper(substr(uniqid(), -6));
                
                // Insert into requests table
                $stmt = $pdo->prepare("
                    INSERT INTO requests 
                    (user_id, item_id, item_category, quantity, reason, priority, needed_by, notes, status, reference, created_at)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'pending', ?, NOW())
                ");
                
                $stmt->execute([
                    $current_user_id,
                    $item_id,
                    $category['category_name'] ?? 'Uncategorized',
                    $quantity,
                    $reason,
                    $priority,
                    $needed_by ? date('Y-m-d', strtotime($needed_by)) : null,
                    $notes,
                    $reference
                ]);
                
                $request_id = $pdo->lastInsertId();
                
                // Create audit log
                $stmt = $pdo->prepare("
                    INSERT INTO audit_logs 
                    (user_id, user_name, user_role, action_type, action_description, item_id, item_name, category_id, category_name, before_data, after_data)
                    VALUES (?, ?, ?, 'REQUEST_CREATE', ?, ?, ?, NULL, ?, NULL, ?)
                ");
                $stmt->execute([
                    $current_user_id,
                    $full_name,
                    $user_role,
                    "Created request #$reference for $quantity units of {$item['name']}",
                    $item_id,
                    $item['name'],
                    $category['category_name'] ?? 'Uncategorized',
                    json_encode([
                        'request_id' => $request_id,
                        'quantity' => $quantity,
                        'reason' => $reason,
                        'priority' => $priority,
                        'status' => 'pending'
                    ])
                ]);
                
                // If user is admin, auto-approve
                if ($user_role === 'admin') {
                    // Auto-approve for admin
                    $stmt = $pdo->prepare("
                        UPDATE requests 
                        SET status = 'approved', 
                            approved_by = ?, 
                            approved_at = NOW() 
                        WHERE id = ?
                    ");
                    $stmt->execute([$current_user_id, $request_id]);
                    
                    // Create stock transaction
                    $transaction_ref = 'REQ-AUTO-' . date('Ymd') . '-' . strtoupper(substr(uniqid(), -6));
                    $transaction_notes = "Auto-approved request #$reference: $reason";
                    
                    $stmt = $pdo->prepare("
                        INSERT INTO stock_transactions 
                        (item_id, qty, type, reference, notes, user_id, status, requested_by, trans_date)
                        VALUES (?, ?, 'OUT', ?, ?, ?, 'approved', ?, NOW())
                    ");
                    $stmt->execute([
                        $item_id,
                        $quantity,
                        $transaction_ref,
                        $transaction_notes,
                        $current_user_id,
                        $current_user_id
                    ]);
                    
                    $success = "Request #$reference auto-approved and processed successfully!";
                } else {
                    $success = "Request #$reference submitted successfully! Awaiting admin approval.";
                }
                
                $pdo->commit();
                
                // Reset form if successful
                if ($success) {
                    $_POST = [];
                }
            }
        } catch (PDOException $e) {
            $pdo->rollBack();
            error_log("Request error: " . $e->getMessage());
            $error = "Unable to process request. Please try again.";
        }
    }
}

// Get items for dropdown with category info
try {
    $stmt = $pdo->query("
        SELECT i.id, i.name, i.sku, i.category_id, i.unit,
               c.name as category_name, c.color as category_color,
               COALESCE(SUM(CASE WHEN st.type = 'IN' THEN st.qty ELSE 0 END), 0) - 
               COALESCE(SUM(CASE WHEN st.type = 'OUT' THEN st.qty ELSE 0 END), 0) as current_stock
        FROM items i
        LEFT JOIN categories c ON i.category_id = c.id
        LEFT JOIN stock_transactions st ON i.id = st.item_id
        GROUP BY i.id, i.name, i.sku, i.category_id, i.unit, c.name, c.color
        HAVING current_stock > 0
        ORDER BY i.name
    ");
    $available_items = $stmt->fetchAll();
    
    // Get user's requests
    $stmt = $pdo->prepare("
        SELECT r.*, i.name as item_name, i.sku, i.unit,
               c.name as category_name, c.color as category_color,
               DATE_FORMAT(r.created_at, '%Y-%m-%d %H:%i') as request_date,
               DATE_FORMAT(r.needed_by, '%Y-%m-%d') as needed_date,
               u2.full_name as approver_name
        FROM requests r
        JOIN items i ON r.item_id = i.id
        LEFT JOIN categories c ON i.category_id = c.id
        LEFT JOIN users u2 ON r.approved_by = u2.id
        WHERE r.user_id = ?
        ORDER BY 
            CASE r.priority 
                WHEN 'urgent' THEN 1
                WHEN 'high' THEN 2
                WHEN 'medium' THEN 3
                WHEN 'low' THEN 4
            END,
            r.created_at DESC
        LIMIT 10
    ");
    $stmt->execute([$current_user_id]);
    $user_requests = $stmt->fetchAll();
    
    // Get pending requests for admin
    $pending_requests = [];
    if ($user_role === 'admin') {
        $stmt = $pdo->query("
            SELECT r.*, i.name as item_name, i.sku, i.unit,
                   c.name as category_name, c.color as category_color,
                   u.username as requester_username, u.full_name as requester_name,
                   DATE_FORMAT(r.created_at, '%Y-%m-%d %H:%i') as request_date,
                   DATE_FORMAT(r.needed_by, '%Y-%m-%d') as needed_date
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
    }
    
    // Get categories with colors
    $stmt = $pdo->query("SELECT * FROM categories ORDER BY name");
    $categories = $stmt->fetchAll();
    
    // Create category color map
    $category_colors = [];
    foreach ($categories as $cat) {
        $category_colors[$cat['name']] = $cat['color'];
    }
    
} catch (PDOException $e) {
    error_log("Request page error: " . $e->getMessage());
    $error = $error ?: "Unable to load request data.";
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Request Items - Office Inventory System</title>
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

        .grid-2col {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 2rem;
            margin-bottom: 2rem;
        }

        @media (max-width: 992px) {
            .grid-2col {
                grid-template-columns: 1fr;
            }
        }

        .card {
            background: white;
            border-radius: var(--border-radius);
            padding: 1.8rem;
            box-shadow: var(--shadow);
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
            padding-bottom: 0.75rem;
            border-bottom: 2px solid var(--light);
        }

        .form-group {
            margin-bottom: 1.5rem;
        }

        .form-control {
            width: 100%;
            padding: 0.75rem 1rem;
            border: 1px solid #dee2e6;
            border-radius: 6px;
            font-size: 1rem;
            transition: var(--transition);
        }

        .form-control:focus {
            outline: none;
            border-color: var(--primary);
            box-shadow: 0 0 0 3px rgba(0, 115, 255, 0.1);
        }

        .btn {
            display: inline-flex;
            align-items: center;
            gap: 0.5rem;
            padding: 0.75rem 1.5rem;
            border: none;
            border-radius: 8px;
            font-weight: 500;
            cursor: pointer;
            transition: var(--transition);
            text-decoration: none;
            font-size: 0.95rem;
        }

        .btn-primary {
            background: var(--primary);
            color: white;
        }

        .btn-primary:hover {
            background: var(--primary-light);
            transform: translateY(-2px);
            box-shadow: 0 6px 20px rgba(0, 115, 255, 0.3);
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

        .btn-danger {
            background: var(--danger);
            color: white;
        }

        .btn-danger:hover {
            background: #c1121f;
            transform: translateY(-2px);
            box-shadow: 0 6px 20px rgba(230, 57, 70, 0.3);
        }

        .btn-warning {
            background: var(--warning);
            color: white;
        }

        .btn-warning:hover {
            background: #d41c6e;
            transform: translateY(-2px);
            box-shadow: 0 6px 20px rgba(247, 37, 133, 0.3);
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

        .alert {
            padding: 1rem 1.5rem;
            border-radius: 8px;
            margin-bottom: 1.5rem;
            display: flex;
            align-items: center;
            gap: 1rem;
            animation: slideIn 0.3s ease;
        }

        .alert-success {
            background: linear-gradient(135deg, #d4edda, #c3e6cb);
            border: 1px solid #b1dfbb;
            color: #155724;
        }

        .alert-danger {
            background: linear-gradient(135deg, #f8d7da, #f5c6cb);
            border: 1px solid #f5c6cb;
            color: #721c24;
        }

        .stock-badge {
            padding: 0.25rem 0.75rem;
            border-radius: 20px;
            font-size: 0.85rem;
            font-weight: 600;
        }

        .stock-available {
            background: rgba(76, 201, 240, 0.1);
            color: var(--success);
        }

        .priority-badges {
            display: flex;
            gap: 0.5rem;
            margin-top: 0.5rem;
        }

        .priority-badge {
            flex: 1;
            text-align: center;
            padding: 0.5rem;
            border: 2px solid transparent;
            border-radius: 6px;
            cursor: pointer;
            transition: var(--transition);
            font-weight: 500;
        }

        .priority-low {
            background: rgba(76, 201, 240, 0.1);
            color: var(--success);
        }

        .priority-medium {
            background: rgba(255, 193, 7, 0.1);
            color: #ffc107;
        }

        .priority-high {
            background: rgba(247, 37, 133, 0.1);
            color: var(--warning);
        }

        .priority-urgent {
            background: rgba(230, 57, 70, 0.1);
            color: var(--danger);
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

        .status-badge {
            padding: 0.3rem 0.8rem;
            border-radius: 20px;
            font-size: 0.8rem;
            font-weight: 600;
        }

        .status-pending {
            background: rgba(255, 193, 7, 0.1);
            color: #ffc107;
        }

        .status-approved {
            background: rgba(76, 201, 240, 0.1);
            color: var(--success);
        }

        .status-rejected {
            background: rgba(230, 57, 70, 0.1);
            color: var(--danger);
        }

        .status-processing {
            background: rgba(86, 11, 173, 0.1);
            color: var(--info);
        }

        .status-completed {
            background: rgba(40, 167, 69, 0.1);
            color: #28a745;
        }

        .category-badge {
            display: inline-block;
            padding: 0.25rem 0.75rem;
            border-radius: 20px;
            font-size: 0.75rem;
            font-weight: 600;
            margin-right: 0.5rem;
        }

        .badge {
            display: inline-block;
            padding: 0.25rem 0.75rem;
            border-radius: 20px;
            font-size: 0.75rem;
            font-weight: 600;
        }

        .badge-danger {
            background: rgba(230, 57, 70, 0.1);
            color: var(--danger);
        }

        .badge-warning {
            background: rgba(247, 37, 133, 0.1);
            color: var(--warning);
        }

        .badge-info {
            background: rgba(86, 11, 173, 0.1);
            color: var(--info);
        }

        .badge-success {
            background: rgba(76, 201, 240, 0.1);
            color: var(--success);
        }

        .badge-secondary {
            background: rgba(108, 117, 125, 0.1);
            color: var(--gray);
        }

        .empty-state {
            text-align: center;
            padding: 3rem 2rem;
            color: var(--gray);
        }

        .empty-state-icon {
            font-size: 3rem;
            margin-bottom: 1rem;
            color: var(--gray-light);
        }

        .form-row {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 1rem;
        }

        .action-buttons {
            display: flex;
            gap: 0.5rem;
        }

        .tab-container {
            margin-bottom: 2rem;
        }

        .tab-header {
            display: flex;
            gap: 0;
            background: white;
            border-radius: var(--border-radius) var(--border-radius) 0 0;
            overflow: hidden;
            box-shadow: var(--shadow);
        }

        .tab-button {
            padding: 1rem 2rem;
            background: white;
            border: none;
            font-weight: 600;
            cursor: pointer;
            transition: var(--transition);
            border-bottom: 3px solid transparent;
            display: flex;
            align-items: center;
            gap: 0.5rem;
        }

        .tab-button:hover {
            background: var(--primary-light);
            color: white;
        }

        .tab-button.active {
            background: var(--primary);
            color: white;
            border-bottom-color: var(--secondary);
        }

        .tab-content {
            display: none;
            background: white;
            padding: 2rem;
            border-radius: 0 0 var(--border-radius) var(--border-radius);
            box-shadow: var(--shadow);
        }

        .tab-content.active {
            display: block;
            animation: fadeIn 0.3s ease;
        }

        @keyframes fadeIn {
            from { opacity: 0; transform: translateY(10px); }
            to { opacity: 1; transform: translateY(0); }
        }

        @keyframes slideIn {
            from { opacity: 0; transform: translateY(-10px); }
            to { opacity: 1; transform: translateY(0); }
        }

        .category-filter {
            display: flex;
            gap: 0.5rem;
            margin-bottom: 1rem;
            flex-wrap: wrap;
        }

        .category-filter-btn {
            padding: 0.5rem 1rem;
            border: none;
            border-radius: 20px;
            background: var(--light);
            cursor: pointer;
            transition: var(--transition);
            font-size: 0.875rem;
        }

        .category-filter-btn.active {
            background: var(--primary);
            color: white;
        }

        .item-card {
            background: #f8f9fa;
            padding: 1rem;
            border-radius: 8px;
            border-left: 4px solid var(--primary);
            transition: var(--transition);
            cursor: pointer;
            border: 1px solid rgba(0,0,0,0.05);
        }

        .item-card:hover {
            transform: translateY(-2px);
            box-shadow: 0 4px 12px rgba(0,0,0,0.1);
            background: white;
        }

        .modal {
            display: none;
            position: fixed;
            top: 0;
            left: 0;
            width: 100%;
            height: 100%;
            background: rgba(0,0,0,0.5);
            z-index: 1100;
            align-items: center;
            justify-content: center;
        }

        .modal-content {
            background: white;
            padding: 2rem;
            border-radius: var(--border-radius);
            max-width: 500px;
            width: 90%;
            max-height: 80vh;
            overflow-y: auto;
            box-shadow: var(--shadow);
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
            
            .form-row {
                grid-template-columns: 1fr;
            }
            
            .tab-button {
                padding: 0.75rem 1rem;
                font-size: 0.9rem;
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
            
            .tab-button {
                padding: 0.5rem 0.75rem;
                font-size: 0.8rem;
            }
        }

        .text-muted {
            color: var(--gray) !important;
        }

        .fade-in {
            animation: fadeIn 0.5s ease-in;
        }
    </style>
</head>
<body>
    <!-- Navigation Header - Synchronized with Dashboard -->
    <div class="header">
        <div class="header-left">
            <h1><i class="fas fa-hand-paper"></i> Request Items</h1>
            <div class="user-info">
                <i class="fas fa-user-circle"></i>
                Welcome, <strong><?php echo htmlspecialchars($full_name); ?></strong> 
                • <?php echo htmlspecialchars(ucfirst($user_role)); ?> 
                • <?php echo date('l, F j, Y'); ?>
            </div>
        </div>
        <div class="nav-menu">
            <a href="dashboard.php" class="nav-link"><i class="fas fa-tachometer-alt"></i> Dashboard</a>
            <a href="request.php" class="nav-link active"><i class="fas fa-hand-paper"></i> Request</a>
            <a href="reports.php" class="nav-link"><i class="fas fa-file"></i> Report</a>
            <?php if ($user_role === 'admin'): ?>
                <a href="items.php" class="nav-link"><i class="fas fa-box"></i> Items</a>
            <?php endif; ?>
            <a href="logout.php" class="logout-btn"><i class="fas fa-sign-out-alt"></i> Logout</a>
        </div>
    </div>

    <div class="container">
        <!-- Welcome Section -->
        <div class="welcome-section fade-in">
            <h2 id="dynamic-greeting">Request Items from Inventory <i class="fas fa-hand-wave"></i></h2>
            <p>Submit a request for items you need. <?php echo $user_role === 'admin' ? 'Your requests are auto-approved.' : 'Requests require approval from admin.'; ?></p>
            <div class="malaysia-time-display">
                <i class="fas fa-globe-asia"></i>
                <span id="malaysia-time"><?php echo date('h:i:s A'); ?></span>
                <span class="timezone-label">MYT</span>
                <span class="live-indicator"></span>
            </div>
        </div>

        <!-- Alerts -->
        <?php if ($success): ?>
            <div class="alert alert-success">
                <i class="fas fa-check-circle"></i>
                <div><?php echo htmlspecialchars($success); ?></div>
            </div>
        <?php endif; ?>
        
        <?php if ($error): ?>
            <div class="alert alert-danger">
                <i class="fas fa-exclamation-circle"></i>
                <div><?php echo htmlspecialchars($error); ?></div>
            </div>
        <?php endif; ?>

        <!-- Tab Container -->
        <div class="tab-container">
            <div class="tab-header">
                <button class="tab-button active" onclick="switchTab('request-form')">
                    <i class="fas fa-plus-circle"></i> New Request
                </button>
                <button class="tab-button" onclick="switchTab('my-requests')">
                    <i class="fas fa-history"></i> My Requests
                </button>
                <?php if ($user_role === 'admin'): ?>
                    <button class="tab-button" onclick="switchTab('pending-requests')">
                        <i class="fas fa-clock"></i> Pending Approval
                        <?php if (!empty($pending_requests)): ?>
                            <span class="badge badge-danger" style="margin-left: 0.5rem;">
                                <?php echo count($pending_requests); ?>
                            </span>
                        <?php endif; ?>
                    </button>
                <?php endif; ?>
            </div>

            <!-- New Request Form Tab -->
            <div id="request-form" class="tab-content active">
                <div class="grid-2col">
                    <!-- Left: Request Form -->
                    <div class="card">
                        <h3 class="card-title"><i class="fas fa-edit"></i> Submit New Request</h3>
                        
                        <form method="POST" action="" name="requestForm">
                            <input type="hidden" name="submit_request" value="1">
                            
                            <!-- Item Selection -->
                            <div class="form-group">
                                <label for="item_id"><i class="fas fa-box"></i> Select Item *</label>
                                <select id="item_id" name="item_id" class="form-control" required>
                                    <option value="">-- Select an item --</option>
                                    <?php foreach ($available_items as $item): ?>
                                        <option value="<?php echo $item['id']; ?>" 
                                            data-stock="<?php echo $item['current_stock']; ?>"
                                            data-unit="<?php echo htmlspecialchars($item['unit'] ?? 'units'); ?>"
                                            data-category="<?php echo htmlspecialchars($item['category_name'] ?? 'Uncategorized'); ?>"
                                            data-color="<?php echo htmlspecialchars($item['category_color'] ?? '#6b7280'); ?>">
                                            <?php echo htmlspecialchars($item['name']); ?> 
                                            (SKU: <?php echo htmlspecialchars($item['sku']); ?>)
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                                <div class="stock-info" style="margin-top: 0.5rem;">
                                    <span id="stock-status" class="stock-badge"></span>
                                    <span id="category-display" class="category-badge" style="display: none;"></span>
                                </div>
                            </div>

                            <!-- Quantity and Priority -->
                            <div class="form-row">
                                <div class="form-group">
                                    <label for="quantity"><i class="fas fa-balance-scale"></i> Quantity *</label>
                                    <input type="number" id="quantity" name="quantity" class="form-control" 
                                           min="1" step="1" required 
                                           placeholder="Enter quantity">
                                </div>

                                <div class="form-group">
                                    <label><i class="fas fa-flag"></i> Priority</label>
                                    <div class="priority-badges">
                                        <div class="priority-badge priority-low">
                                            <input type="radio" id="priority-low" name="priority" value="low" checked>
                                            <label for="priority-low">Low</label>
                                        </div>
                                        <div class="priority-badge priority-medium">
                                            <input type="radio" id="priority-medium" name="priority" value="medium">
                                            <label for="priority-medium">Medium</label>
                                        </div>
                                        <div class="priority-badge priority-high">
                                            <input type="radio" id="priority-high" name="priority" value="high">
                                            <label for="priority-high">High</label>
                                        </div>
                                        <div class="priority-badge priority-urgent">
                                            <input type="radio" id="priority-urgent" name="priority" value="urgent">
                                            <label for="priority-urgent">Urgent</label>
                                        </div>
                                    </div>
                                </div>
                            </div>

                            <!-- Reason and Needed By -->
                            <div class="form-row">
                                <div class="form-group">
                                    <label for="reason"><i class="fas fa-question-circle"></i> Reason *</label>
                                    <input type="text" id="reason" name="reason" class="form-control" 
                                           required placeholder="Enter reason for request">
                                </div>

                                <div class="form-group">
                                    <label for="needed_by"><i class="fas fa-calendar-check"></i> Needed By</label>
                                    <input type="date" id="needed_by" name="needed_by" class="form-control"
                                           min="<?php echo date('Y-m-d'); ?>">
                                </div>
                            </div>

                            <!-- Notes -->
                            <div class="form-group">
                                <label for="notes"><i class="fas fa-sticky-note"></i> Notes (Optional)</label>
                                <textarea id="notes" name="notes" class="form-control" 
                                          placeholder="Any additional information..."></textarea>
                            </div>

                            <!-- Submit Button -->
                            <div class="form-group">
                                <button type="submit" class="btn btn-primary">
                                    <i class="fas fa-paper-plane"></i> 
                                    <?php echo $user_role === 'admin' ? 'Submit & Auto-Approve' : 'Submit Request'; ?>
                                </button>
                            </div>
                        </form>
                    </div>

                    <!-- Right: Available Items -->
                    <div class="card">
                        <h3 class="card-title"><i class="fas fa-box-open"></i> Available Items</h3>
                        
                        <!-- Category Filter -->
                        <div class="category-filter">
                            <button class="category-filter-btn active" data-category="all">All</button>
                            <?php foreach ($categories as $cat): ?>
                                <button class="category-filter-btn" 
                                        data-category="<?php echo htmlspecialchars($cat['name']); ?>"
                                        style="background: <?php echo $cat['color']; ?>20; color: <?php echo $cat['color']; ?>;">
                                    <?php echo htmlspecialchars($cat['name']); ?>
                                </button>
                            <?php endforeach; ?>
                        </div>
                        
                        <!-- Items Grid -->
                        <div class="available-items-grid" style="max-height: 400px; overflow-y: auto; padding-right: 0.5rem;">
                            <?php if (!empty($available_items)): ?>
                                <div style="display: grid; gap: 1rem;">
                                    <?php foreach ($available_items as $item): 
                                        $stock_class = 'stock-available';
                                        if ($item['current_stock'] <= 10) $stock_class = 'badge-warning';
                                        if ($item['current_stock'] <= 5) $stock_class = 'badge-danger';
                                    ?>
                                        <div class="item-card item-category-<?php echo htmlspecialchars(strtolower(str_replace(' ', '-', $item['category_name'] ?? 'uncategorized'))); ?>"
                                             onclick="selectItem(<?php echo $item['id']; ?>, '<?php echo addslashes($item['name']); ?>', <?php echo $item['current_stock']; ?>, '<?php echo addslashes($item['unit']); ?>', '<?php echo addslashes($item['category_name'] ?? 'Uncategorized'); ?>', '<?php echo addslashes($item['category_color'] ?? '#6b7280'); ?>')"
                                             style="border-left-color: <?php echo $item['category_color'] ?? '#6b7280'; ?>;">
                                            <div style="display: flex; justify-content: space-between; align-items: flex-start;">
                                                <div>
                                                    <div style="font-weight: 600; color: var(--dark);"><?php echo htmlspecialchars($item['name']); ?></div>
                                                    <div style="font-size: 0.85rem; color: var(--gray); margin-top: 0.25rem;">
                                                        SKU: <?php echo htmlspecialchars($item['sku']); ?>
                                                    </div>
                                                </div>
                                                <div style="text-align: right;">
                                                    <span class="<?php echo $stock_class; ?> badge" style="font-weight: 600;">
                                                        <?php echo $item['current_stock']; ?> <?php echo htmlspecialchars($item['unit']); ?>
                                                    </span>
                                                </div>
                                            </div>
                                            <div style="display: flex; justify-content: space-between; align-items: center; margin-top: 0.5rem;">
                                                <span class="category-badge" style="background: <?php echo $item['category_color'] ?? '#6b7280'; ?>20; color: <?php echo $item['category_color'] ?? '#6b7280'; ?>;">
                                                    <?php echo htmlspecialchars($item['category_name'] ?? 'Uncategorized'); ?>
                                                </span>
                                                <button type="button" class="btn btn-sm" style="background: var(--primary); color: white; padding: 0.25rem 0.75rem;" 
                                                        onclick="event.stopPropagation(); selectItem(<?php echo $item['id']; ?>, '<?php echo addslashes($item['name']); ?>', <?php echo $item['current_stock']; ?>, '<?php echo addslashes($item['unit']); ?>', '<?php echo addslashes($item['category_name'] ?? 'Uncategorized'); ?>', '<?php echo addslashes($item['category_color'] ?? '#6b7280'); ?>')">
                                                    <i class="fas fa-hand-pointer"></i> Select
                                                </button>
                                            </div>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                            <?php else: ?>
                                <div class="empty-state" style="padding: 2rem;">
                                    <div class="empty-state-icon">
                                        <i class="fas fa-boxes"></i>
                                    </div>
                                    <h4 style="color: var(--dark); margin-bottom: 0.5rem;">No Items Available</h4>
                                    <p>All items are currently out of stock.</p>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>

            <!-- My Requests Tab -->
            <div id="my-requests" class="tab-content">
                <div class="card">
                    <h3 class="card-title"><i class="fas fa-history"></i> My Request History</h3>
                    
                    <?php if (!empty($user_requests)): ?>
                        <div class="table-container">
                            <table class="table">
                                <thead>
                                    <tr>
                                        <th>Reference</th>
                                        <th>Item</th>
                                        <th>Qty</th>
                                        <th>Status</th>
                                        <th>Category</th>
                                        <th>Date</th>
                                        <th>Actions</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($user_requests as $req): ?>
                                        <tr>
                                            <td>
                                                <strong style="color: var(--dark);"><?php echo htmlspecialchars($req['reference']); ?></strong>
                                                <?php if ($req['priority'] === 'urgent'): ?>
                                                    <span class="badge badge-danger" style="margin-left: 0.5rem; font-size: 0.7rem;">URGENT</span>
                                                <?php endif; ?>
                                            </td>
                                            <td>
                                                <div style="font-weight: 500; color: var(--dark);"><?php echo htmlspecialchars($req['item_name']); ?></div>
                                                <div style="font-size: 0.85rem; color: var(--gray); margin-top: 0.25rem;">
                                                    SKU: <?php echo htmlspecialchars($req['sku']); ?>
                                                </div>
                                            </td>
                                            <td>
                                                <span class="badge badge-secondary" style="font-weight: 600;">
                                                    <?php echo $req['quantity']; ?> <?php echo htmlspecialchars($req['unit']); ?>
                                                </span>
                                            </td>
                                            <td>
                                                <span class="status-badge status-<?php echo strtolower($req['status']); ?>">
                                                    <i class="fas 
                                                        <?php 
                                                        switch(strtolower($req['status'])) {
                                                            case 'pending': echo 'fa-clock'; break;
                                                            case 'approved': echo 'fa-check'; break;
                                                            case 'completed': echo 'fa-check-double'; break;
                                                            case 'rejected': echo 'fa-times'; break;
                                                            default: echo 'fa-question';
                                                        }
                                                        ?> mr-1">
                                                    </i>
                                                    <?php echo ucfirst($req['status']); ?>
                                                </span>
                                                <?php if ($req['status'] === 'approved' && $req['approver_name']): ?>
                                                    <div style="font-size: 0.8rem; color: var(--gray); margin-top: 0.25rem;">
                                                        By: <?php echo htmlspecialchars($req['approver_name']); ?>
                                                    </div>
                                                <?php endif; ?>
                                            </td>
                                            <td>
                                                <span class="category-badge" style="background: <?php echo $req['category_color'] ?? '#6b7280'; ?>20; color: <?php echo $req['category_color'] ?? '#6b7280'; ?>;">
                                                    <?php echo htmlspecialchars($req['category_name'] ?? 'Uncategorized'); ?>
                                                </span>
                                            </td>
                                            <td>
                                                <div style="font-weight: 500; color: var(--dark);"><?php echo date('M j, Y', strtotime($req['request_date'])); ?></div>
                                                <div style="font-size: 0.85rem; color: var(--gray);"><?php echo date('g:i A', strtotime($req['request_date'])); ?></div>
                                            </td>
                                            <td>
                                                <?php if ($req['status'] === 'pending'): ?>
                                                    <span class="status-badge status-pending">Awaiting Approval</span>
                                                <?php elseif ($req['status'] === 'approved'): ?>
                                                    <form method="POST" style="display: inline;">
                                                        <input type="hidden" name="request_id" value="<?php echo $req['id']; ?>">
                                                        <input type="hidden" name="action" value="complete">
                                                        <button type="submit" class="btn btn-success btn-sm" onclick="return confirm('Mark this request as complete?')">
                                                            <i class="fas fa-check"></i> Complete
                                                        </button>
                                                    </form>
                                                <?php endif; ?>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php else: ?>
                        <div class="empty-state">
                            <div class="empty-state-icon">
                                <i class="fas fa-inbox"></i>
                            </div>
                            <h4 style="color: var(--dark); margin-bottom: 0.5rem;">No Requests Yet</h4>
                            <p>You haven't submitted any requests yet.</p>
                        </div>
                    <?php endif; ?>
                </div>
            </div>

            <!-- Pending Requests Tab (Admin Only) -->
            <?php if ($user_role === 'admin'): ?>
                <div id="pending-requests" class="tab-content">
                    <div class="card">
                        <h3 class="card-title"><i class="fas fa-clock"></i> Pending Requests for Approval</h3>
                        
                        <?php if (!empty($pending_requests)): ?>
                            <div class="table-container">
                                <table class="table">
                                    <thead>
                                        <tr>
                                            <th>Reference</th>
                                            <th>Requester</th>
                                            <th>Item</th>
                                            <th>Category</th>
                                            <th>Qty</th>
                                            <th>Priority</th>
                                            <th>Reason</th>
                                            <th>Date</th>
                                            <th>Actions</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($pending_requests as $req): ?>
                                            <tr>
                                                <td><strong style="color: var(--dark);"><?php echo htmlspecialchars($req['reference']); ?></strong></td>
                                                <td>
                                                    <div style="font-weight: 500; color: var(--dark);"><?php echo htmlspecialchars($req['requester_name']); ?></div>
                                                    <div style="font-size: 0.85rem; color: var(--gray); margin-top: 0.25rem;">
                                                        @<?php echo htmlspecialchars($req['requester_username']); ?>
                                                    </div>
                                                </td>
                                                <td>
                                                    <div style="font-weight: 500; color: var(--dark);"><?php echo htmlspecialchars($req['item_name']); ?></div>
                                                    <div style="font-size: 0.85rem; color: var(--gray); margin-top: 0.25rem;">
                                                        SKU: <?php echo htmlspecialchars($req['sku']); ?>
                                                    </div>
                                                </td>
                                                <td>
                                                    <span class="category-badge" style="background: <?php echo $req['category_color'] ?? '#6b7280'; ?>20; color: <?php echo $req['category_color'] ?? '#6b7280'; ?>;">
                                                        <?php echo htmlspecialchars($req['category_name'] ?? 'Uncategorized'); ?>
                                                    </span>
                                                </td>
                                                <td>
                                                    <span class="badge badge-secondary" style="font-weight: 600;">
                                                        <?php echo $req['quantity']; ?> <?php echo htmlspecialchars($req['unit']); ?>
                                                    </span>
                                                </td>
                                                <td>
                                                    <span class="badge 
                                                        <?php 
                                                        echo $req['priority'] === 'urgent' ? 'badge-danger' : 
                                                             ($req['priority'] === 'high' ? 'badge-warning' : 
                                                             ($req['priority'] === 'medium' ? 'badge-info' : 'badge-success')); 
                                                        ?>" style="font-weight: 600;">
                                                        <i class="fas 
                                                            <?php 
                                                            switch($req['priority']) {
                                                                case 'urgent': echo 'fa-exclamation-triangle'; break;
                                                                case 'high': echo 'fa-arrow-up'; break;
                                                                case 'medium': echo 'fa-minus'; break;
                                                                case 'low': echo 'fa-arrow-down'; break;
                                                                default: echo 'fa-flag';
                                                            }
                                                            ?> mr-1">
                                                        </i>
                                                        <?php echo ucfirst($req['priority']); ?>
                                                    </span>
                                                </td>
                                                <td>
                                                    <div style="max-width: 200px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap;" 
                                                         title="<?php echo htmlspecialchars($req['reason']); ?>">
                                                        <?php echo htmlspecialchars($req['reason']); ?>
                                                    </div>
                                                </td>
                                                <td>
                                                    <div style="font-weight: 500; color: var(--dark);"><?php echo date('M j, Y', strtotime($req['request_date'])); ?></div>
                                                    <div style="font-size: 0.85rem; color: var(--gray);"><?php echo date('g:i A', strtotime($req['request_date'])); ?></div>
                                                </td>
                                                <td>
                                                    <div class="action-buttons">
                                                        <form method="POST" style="display: inline;">
                                                            <input type="hidden" name="request_id" value="<?php echo $req['id']; ?>">
                                                            <input type="hidden" name="action" value="approve">
                                                            <button type="submit" class="btn btn-success btn-sm" onclick="return confirm('Approve this request?')">
                                                                <i class="fas fa-check"></i> Approve
                                                            </button>
                                                        </form>
                                                        <button type="button" class="btn btn-danger btn-sm" onclick="showRejectModal(<?php echo $req['id']; ?>)">
                                                            <i class="fas fa-times"></i> Reject
                                                        </button>
                                                    </div>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        <?php else: ?>
                            <div class="empty-state">
                                <div class="empty-state-icon">
                                    <i class="fas fa-check-circle"></i>
                                </div>
                                <h4 style="color: var(--dark); margin-bottom: 0.5rem;">No Pending Requests</h4>
                                <p>All requests have been processed.</p>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <!-- Reject Modal -->
    <div id="rejectModal" class="modal">
        <div class="modal-content">
            <h3 style="margin-bottom: 1.5rem; color: var(--dark); display: flex; align-items: center; gap: 0.5rem;">
                <i class="fas fa-times-circle" style="color: var(--danger);"></i> Reject Request
            </h3>
            <form id="rejectForm" method="POST">
                <input type="hidden" name="request_id" id="modalRequestId">
                <input type="hidden" name="action" value="reject">
                <div class="form-group">
                    <label for="reject_reason" style="display: flex; align-items: center; gap: 0.5rem; color: var(--dark);">
                        <i class="fas fa-comment-alt"></i> Reason for Rejection *
                    </label>
                    <textarea id="reject_reason" name="reject_reason" class="form-control" 
                              placeholder="Please provide a reason for rejection..." 
                              rows="4" required></textarea>
                </div>
                <div style="display: flex; gap: 1rem; margin-top: 1.5rem;">
                    <button type="submit" class="btn btn-danger" style="flex: 1;">
                        <i class="fas fa-times"></i> Confirm Reject
                    </button>
                    <button type="button" class="btn btn-secondary" style="flex: 1;" onclick="closeModal()">
                        <i class="fas fa-times"></i> Cancel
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
        }

        // Update immediately and every second
        updateMalaysiaTime();
        setInterval(updateMalaysiaTime, 1000);

        // Tab switching
        function switchTab(tabId) {
            // Hide all tabs
            document.querySelectorAll('.tab-content').forEach(tab => {
                tab.classList.remove('active');
            });
            
            // Show selected tab
            document.getElementById(tabId).classList.add('active');
            
            // Update tab buttons
            document.querySelectorAll('.tab-button').forEach(btn => {
                btn.classList.remove('active');
            });
            
            event.currentTarget.classList.add('active');
        }

        // Item selection from grid
        function selectItem(itemId, itemName, stock, unit, category, color) {
            const select = document.getElementById('item_id');
            select.value = itemId;
            
            // Update stock info
            const stockStatus = document.getElementById('stock-status');
            stockStatus.textContent = `Available: ${stock} ${unit}`;
            stockStatus.className = 'badge ' + (stock > 10 ? 'badge-success' : stock > 5 ? 'badge-warning' : 'badge-danger');
            
            // Update category display
            const categoryDisplay = document.getElementById('category-display');
            categoryDisplay.textContent = category;
            categoryDisplay.style.display = 'inline-block';
            categoryDisplay.style.background = color + '20';
            categoryDisplay.style.color = color;
            
            // Set max quantity
            document.getElementById('quantity').max = stock;
            document.getElementById('quantity').value = Math.min(1, stock);
            
            // Switch to request form tab
            switchTab('request-form');
            
            // Scroll to form
            document.getElementById('item_id').scrollIntoView({ behavior: 'smooth', block: 'center' });
        }

        // Update stock info when dropdown changes
        document.getElementById('item_id').addEventListener('change', function() {
            const selectedOption = this.options[this.selectedIndex];
            if (selectedOption.value) {
                const stock = selectedOption.dataset.stock;
                const unit = selectedOption.dataset.unit;
                const category = selectedOption.dataset.category;
                const color = selectedOption.dataset.color;
                
                const stockStatus = document.getElementById('stock-status');
                stockStatus.textContent = `Available: ${stock} ${unit}`;
                stockStatus.className = 'badge ' + (stock > 10 ? 'badge-success' : stock > 5 ? 'badge-warning' : 'badge-danger');
                
                const categoryDisplay = document.getElementById('category-display');
                categoryDisplay.textContent = category;
                categoryDisplay.style.display = 'inline-block';
                categoryDisplay.style.background = color + '20';
                categoryDisplay.style.color = color;
                
                document.getElementById('quantity').max = stock;
            }
        });

        // Category filter
        document.querySelectorAll('.category-filter-btn').forEach(btn => {
            btn.addEventListener('click', function() {
                const category = this.dataset.category;
                
                // Update active button
                document.querySelectorAll('.category-filter-btn').forEach(b => {
                    b.classList.remove('active');
                });
                this.classList.add('active');
                
                // Filter items
                document.querySelectorAll('.item-card').forEach(item => {
                    if (category === 'all') {
                        item.style.display = 'block';
                    } else {
                        const itemCategory = item.classList.contains('item-category-' + category.toLowerCase().replace(/ /g, '-'));
                        item.style.display = itemCategory ? 'block' : 'none';
                    }
                });
            });
        });

        // Priority badge selection
        document.querySelectorAll('.priority-badge').forEach(badge => {
            badge.addEventListener('click', function() {
                const radio = this.querySelector('input[type="radio"]');
                radio.checked = true;
                
                // Update active state
                document.querySelectorAll('.priority-badge').forEach(b => {
                    b.style.opacity = '0.6';
                });
                this.style.opacity = '1';
            });
        });

        // Set default date for needed_by (3 days from now)
        document.addEventListener('DOMContentLoaded', function() {
            const neededByInput = document.getElementById('needed_by');
            if (neededByInput && !neededByInput.value) {
                const today = new Date();
                today.setDate(today.getDate() + 3);
                const formattedDate = today.toISOString().split('T')[0];
                neededByInput.value = formattedDate;
            }
            
            // Initialize priority badges
            document.querySelectorAll('.priority-badge').forEach(b => {
                if (b.querySelector('input[type="radio"]').checked) {
                    b.style.opacity = '1';
                } else {
                    b.style.opacity = '0.6';
                }
            });
            
            // Add smooth animations to cards
            const cards = document.querySelectorAll('.card, .tab-content');
            cards.forEach((card, index) => {
                card.style.opacity = '0';
                card.style.transform = 'translateY(20px)';
                
                setTimeout(() => {
                    card.style.transition = 'all 0.5s ease';
                    card.style.opacity = '1';
                    card.style.transform = 'translateY(0)';
                }, index * 100);
            });
        });

        // Modal functions
        function showRejectModal(requestId) {
            document.getElementById('modalRequestId').value = requestId;
            document.getElementById('rejectModal').style.display = 'flex';
        }

        function closeModal() {
            document.getElementById('rejectModal').style.display = 'none';
            document.getElementById('reject_reason').value = '';
        }

        // Close modal when clicking outside
        window.onclick = function(event) {
            const modal = document.getElementById('rejectModal');
            if (event.target === modal) {
                closeModal();
            }
        }

        // Form validation
        document.forms.requestForm?.addEventListener('submit', function(e) {
            const quantity = parseInt(document.getElementById('quantity').value);
            const max = parseInt(document.getElementById('quantity').max);
            
            if (quantity > max) {
                e.preventDefault();
                alert(`Quantity cannot exceed available stock of ${max}`);
                return false;
            }
            
            if (quantity <= 0) {
                e.preventDefault();
                alert('Please enter a valid quantity');
                return false;
            }
            
            // Show loading
            const submitBtn = this.querySelector('button[type="submit"]');
            const originalText = submitBtn.innerHTML;
            submitBtn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Processing...';
            submitBtn.disabled = true;
            
            setTimeout(() => {
                submitBtn.innerHTML = originalText;
                submitBtn.disabled = false;
            }, 5000);
        });

        // Update time when user returns to tab
        document.addEventListener('visibilitychange', function() {
            if (!document.hidden) {
                updateMalaysiaTime();
            }
        });

        // Add hover effects to table rows
        document.querySelectorAll('.table tbody tr').forEach(row => {
            row.style.transition = 'all 0.3s ease';
            row.addEventListener('mouseenter', function() {
                this.style.backgroundColor = 'rgba(0, 115, 255, 0.02)';
            });
            row.addEventListener('mouseleave', function() {
                this.style.backgroundColor = '';
            });
        });
    </script>
</body>
</html>