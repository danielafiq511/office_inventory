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
    if (isset($_POST['add_supplier'])) {
        // Add new supplier
        try {
            $name = trim($_POST['name']);
            $contact = trim($_POST['contact']);
            $email = trim($_POST['email']);
            $phone = trim($_POST['phone']);

            // Check if supplier already exists
            $check_stmt = $pdo->prepare("SELECT id FROM suppliers WHERE name = ?");
            $check_stmt->execute([$name]);
            
            if ($check_stmt->rowCount() > 0) {
                $message = "Error: Supplier with this name already exists.";
                $message_type = "error";
            } else {
                $stmt = $pdo->prepare("INSERT INTO suppliers (name, contact, email, phone) VALUES (?, ?, ?, ?)");
                $stmt->execute([$name, $contact, $email, $phone]);
                
                $message = "Supplier '{$name}' added successfully!";
                $message_type = "success";
            }
        } catch (PDOException $e) {
            $message = "Error adding supplier: " . $e->getMessage();
            $message_type = "error";
        }
    } elseif (isset($_POST['update_supplier'])) {
        // Update existing supplier
        try {
            $supplier_id = $_POST['supplier_id'];
            $name = trim($_POST['name']);
            $contact = trim($_POST['contact']);
            $email = trim($_POST['email']);
            $phone = trim($_POST['phone']);

            // Check if supplier name already exists (excluding current supplier)
            $check_stmt = $pdo->prepare("SELECT id FROM suppliers WHERE name = ? AND id != ?");
            $check_stmt->execute([$name, $supplier_id]);
            
            if ($check_stmt->rowCount() > 0) {
                $message = "Error: Supplier with this name already exists.";
                $message_type = "error";
            } else {
                $stmt = $pdo->prepare("UPDATE suppliers SET name = ?, contact = ?, email = ?, phone = ? WHERE id = ?");
                $stmt->execute([$name, $contact, $email, $phone, $supplier_id]);
                
                $message = "Supplier '{$name}' updated successfully!";
                $message_type = "success";
            }
        } catch (PDOException $e) {
            $message = "Error updating supplier: " . $e->getMessage();
            $message_type = "error";
        }
    } elseif (isset($_POST['delete_supplier'])) {
        // Delete supplier
        try {
            $supplier_id = $_POST['supplier_id'];
            
            // Check if supplier has transactions
            $check_stmt = $pdo->prepare("SELECT COUNT(*) as transaction_count FROM stock_transactions WHERE supplier_id = ?");
            $check_stmt->execute([$supplier_id]);
            $result = $check_stmt->fetch();
            
            if ($result['transaction_count'] > 0) {
                $message = "Cannot delete supplier. There are transactions linked to this supplier.";
                $message_type = "error";
            } else {
                $stmt = $pdo->prepare("DELETE FROM suppliers WHERE id = ?");
                $stmt->execute([$supplier_id]);
                
                $message = "Supplier deleted successfully!";
                $message_type = "success";
            }
        } catch (PDOException $e) {
            $message = "Error deleting supplier: " . $e->getMessage();
            $message_type = "error";
        }
    }
}

// Get filter parameters
$search_term = isset($_GET['search']) ? trim($_GET['search']) : '';
$activity_filter = isset($_GET['activity']) ? $_GET['activity'] : '';

// Build query with filters
$query = "
    SELECT s.*, 
           COUNT(st.id) as transaction_count,
           MAX(st.trans_date) as last_transaction,
           SUM(CASE WHEN st.type = 'IN' THEN st.qty ELSE 0 END) as total_stock_in
    FROM suppliers s
    LEFT JOIN stock_transactions st ON s.id = st.supplier_id
";

$where_conditions = [];
$params = [];

// Add search filter
if (!empty($search_term)) {
    $where_conditions[] = "(s.name LIKE ? OR s.contact LIKE ? OR s.email LIKE ? OR s.phone LIKE ?)";
    $search_param = "%{$search_term}%";
    $params[] = $search_param;
    $params[] = $search_param;
    $params[] = $search_param;
    $params[] = $search_param;
}

// Add activity filter
if (!empty($activity_filter)) {
    if ($activity_filter === 'active') {
        $where_conditions[] = "COUNT(st.id) > 0";
    } elseif ($activity_filter === 'inactive') {
        $where_conditions[] = "COUNT(st.id) = 0";
    }
}

// Complete query
if (!empty($where_conditions)) {
    $query .= " WHERE " . implode(" AND ", $where_conditions);
}

$query .= " GROUP BY s.id, s.name, s.contact, s.email, s.phone";

// Add HAVING clause for activity filter (since it uses aggregate)
if (!empty($activity_filter)) {
    if ($activity_filter === 'active') {
        $query .= " HAVING transaction_count > 0";
    } elseif ($activity_filter === 'inactive') {
        $query .= " HAVING transaction_count = 0";
    }
}

$query .= " ORDER BY s.name";

try {
    $stmt = $pdo->prepare($query);
    $stmt->execute($params);
    $suppliers = $stmt->fetchAll();

    // Get statistics for summary cards
    $total_suppliers = count($suppliers);
    $active_suppliers = 0;
    $suppliers_with_email = 0;
    $total_transactions = 0;

    foreach ($suppliers as $supplier) {
        if ($supplier['transaction_count'] > 0) {
            $active_suppliers++;
        }
        if (!empty($supplier['email'])) {
            $suppliers_with_email++;
        }
        $total_transactions += $supplier['transaction_count'];
    }

} catch (PDOException $e) {
    error_log("Suppliers page error: " . $e->getMessage());
    $message = "Unable to load suppliers data.";
    $message_type = "error";
    $suppliers = [];
}

// Get supplier details for editing
$edit_supplier = null;
if (isset($_GET['edit'])) {
    $edit_id = intval($_GET['edit']);
    $stmt = $pdo->prepare("SELECT * FROM suppliers WHERE id = ?");
    $stmt->execute([$edit_id]);
    $edit_supplier = $stmt->fetch();
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Manage Suppliers - Office Inventory System</title>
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

        .btn-warning {
            background: var(--warning);
            color: white;
            box-shadow: 0 4px 12px rgba(247, 37, 133, 0.3);
        }

        .btn-warning:hover {
            background: #e01a7a;
            transform: translateY(-2px);
            box-shadow: 0 6px 20px rgba(247, 37, 133, 0.4);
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

        .btn-info {
            background: var(--info);
            color: white;
            box-shadow: 0 4px 12px rgba(86, 11, 173, 0.3);
        }

        .btn-info:hover {
            background: #4a0a9e;
            transform: translateY(-2px);
            box-shadow: 0 6px 20px rgba(86, 11, 173, 0.4);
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
        .stat-card.active { border-left-color: var(--success); }
        .stat-card.email { border-left-color: var(--info); }
        .stat-card.transactions { border-left-color: var(--warning); }

        .stat-number {
            font-size: 2.5rem;
            font-weight: bold;
            margin-bottom: 0.5rem;
            line-height: 1;
        }

        .stat-card.total .stat-number { color: var(--primary); }
        .stat-card.active .stat-number { color: var(--success); }
        .stat-card.email .stat-number { color: var(--info); }
        .stat-card.transactions .stat-number { color: var(--warning); }

        .stat-label {
            color: var(--gray);
            font-size: 0.9rem;
            font-weight: 500;
            margin-bottom: 0.5rem;
        }

        .stat-subtext {
            font-size: 0.8rem;
            color: var(--gray);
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

        .supplier-activity {
            padding: 0.4rem 0.8rem;
            border-radius: 20px;
            font-size: 0.8rem;
            font-weight: 600;
            display: inline-flex;
            align-items: center;
            gap: 0.3rem;
        }

        .activity-active {
            background: rgba(76, 201, 240, 0.1);
            color: var(--success);
            border: 1px solid rgba(76, 201, 240, 0.2);
        }

        .activity-inactive {
            background: rgba(108, 117, 125, 0.1);
            color: var(--gray);
            border: 1px solid rgba(108, 117, 125, 0.2);
        }

        .contact-info {
            color: var(--gray);
            font-size: 0.9rem;
        }

        .transaction-badge {
            background: var(--info);
            color: white;
            padding: 0.4rem 0.7rem;
            border-radius: 12px;
            font-size: 0.75rem;
            font-weight: 600;
            display: inline-flex;
            align-items: center;
            gap: 0.3rem;
        }

        .last-transaction {
            font-size: 0.8rem;
            color: var(--gray);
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
            max-width: 600px;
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

        .supplier-email {
            color: var(--primary);
            text-decoration: none;
            transition: var(--transition);
        }

        .supplier-email:hover {
            text-decoration: underline;
            color: var(--primary-light);
        }

        .supplier-phone {
            color: var(--success);
        }

        .supplier-details {
            display: flex;
            flex-direction: column;
            gap: 0.25rem;
        }

        .supplier-name {
            font-weight: 600;
            color: var(--dark);
        }

        .supplier-stats {
            font-size: 0.8rem;
            color: var(--success);
            display: flex;
            align-items: center;
            gap: 0.25rem;
        }

        .contact-details {
            display: flex;
            flex-direction: column;
            gap: 0.25rem;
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
    </style>
</head>
<body>
    <!-- Header/Navbar - with Inventory Dropdown -->
    <div class="header">
        <div class="header-left">
            <h1><i class="fas fa-boxes"></i> O.S.I.S</h1>
            <div class="user-info">
                <i class="fas fa-user-circle"></i>
                Welcome, <strong><?php echo htmlspecialchars($full_name); ?></strong> 
                • <?php echo htmlspecialchars(ucfirst($user_role)); ?>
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
        <?php if ($message): ?>
            <div class="message message-<?php echo $message_type === 'error' ? 'error' : 'success'; ?> fade-in">
                <i class="fas fa-<?php echo $message_type === 'error' ? 'exclamation-triangle' : 'check-circle'; ?>"></i>
                <?php echo htmlspecialchars($message); ?>
            </div>
        <?php endif; ?>

        <div class="page-header">
            <h2 class="page-title"><i class="fas fa-truck"></i> Manage Suppliers</h2>
            <button class="btn btn-primary" onclick="openModal('addSupplierModal')">
                <i class="fas fa-plus"></i> Add New Supplier
            </button>
        </div>

        <!-- Statistics Cards -->
        <div class="stats-grid">
            <div class="stat-card total fade-in">
                <div class="stat-number"><?php echo $total_suppliers; ?></div>
                <div class="stat-label">Total Suppliers</div>
                <div class="stat-subtext">All registered vendors</div>
            </div>
            
            <div class="stat-card active fade-in">
                <div class="stat-number"><?php echo $active_suppliers; ?></div>
                <div class="stat-label">Active Suppliers</div>
                <div class="stat-subtext">With transaction history</div>
            </div>
            
            <div class="stat-card email fade-in">
                <div class="stat-number"><?php echo $suppliers_with_email; ?></div>
                <div class="stat-label">With Email</div>
                <div class="stat-subtext">Suppliers with email contact</div>
            </div>
            
            <div class="stat-card transactions fade-in">
                <div class="stat-number"><?php echo $total_transactions; ?></div>
                <div class="stat-label">Total Transactions</div>
                <div class="stat-subtext">Across all suppliers</div>
            </div>
        </div>

        <!-- Filters Card -->
        <div class="filters-card fade-in">
            <form method="GET" action="">
                <div class="filters-grid">
                    <div class="form-group search-box">
                        <label for="search"><i class="fas fa-search"></i> Search Suppliers</label>
                        <div class="search-icon"><i class=""></i></div>
                        <input type="text" id="search" name="search" class="form-control search-input" 
                               placeholder="Search by name, contact, email, or phone..." 
                               value="<?php echo htmlspecialchars($search_term); ?>">
                    </div>
                    
                    <div class="form-group">
                        <label for="activity"><i class="fas fa-chart-line"></i> Activity Status</label>
                        <select id="activity" name="activity" class="form-control">
                            <option value="">All Suppliers</option>
                            <option value="active" <?php echo $activity_filter === 'active' ? 'selected' : ''; ?>>Active Suppliers</option>
                            <option value="inactive" <?php echo $activity_filter === 'inactive' ? 'selected' : ''; ?>>Inactive Suppliers</option>
                        </select>
                    </div>
                    
                    <div class="form-group">
                        <label>&nbsp;</label>
                        <button type="submit" class="btn btn-primary" style="width: 100%;">
                            <i class="fas fa-filter"></i> Apply Filters
                        </button>
                    </div>
                    
                    <?php if ($search_term || $activity_filter): ?>
                    <div class="form-group">
                        <label>&nbsp;</label>
                        <a href="suppliers.php" class="btn" style="width: 100%; background: var(--gray); color: white;">
                            <i class="fas fa-times"></i> Clear Filters
                        </a>
                    </div>
                    <?php endif; ?>
                </div>
            </form>
        </div>

        <!-- Suppliers Table -->
        <div class="table-container fade-in">
            <?php if (!empty($suppliers)): ?>
                <table class="table">
                    <thead>
                        <tr>
                            <th>Supplier Details</th>
                            <th>Contact Information</th>
                            <th>Activity Status</th>
                            <th>Transactions</th>
                            <th>Last Activity</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($suppliers as $supplier): ?>
                            <tr class="fade-in">
                                <td>
                                    <div class="supplier-details">
                                        <div class="supplier-name"><?php echo htmlspecialchars($supplier['name']); ?></div>
                                        <?php if ($supplier['total_stock_in'] > 0): ?>
                                            <div class="supplier-stats">
                                                <i class="fas fa-box"></i> <?php echo $supplier['total_stock_in']; ?> items supplied
                                            </div>
                                        <?php endif; ?>
                                    </div>
                                </td>
                                <td>
                                    <div class="contact-details">
                                        <?php if (!empty($supplier['contact'])): ?>
                                            <div class="contact-info">
                                                <i class="fas fa-user"></i> <?php echo htmlspecialchars($supplier['contact']); ?>
                                            </div>
                                        <?php endif; ?>
                                        <?php if (!empty($supplier['email'])): ?>
                                            <a href="mailto:<?php echo htmlspecialchars($supplier['email']); ?>" class="supplier-email">
                                                <i class="fas fa-envelope"></i> <?php echo htmlspecialchars($supplier['email']); ?>
                                            </a>
                                        <?php endif; ?>
                                        <?php if (!empty($supplier['phone'])): ?>
                                            <div class="supplier-phone">
                                                <i class="fas fa-phone"></i> <?php echo htmlspecialchars($supplier['phone']); ?>
                                            </div>
                                        <?php endif; ?>
                                    </div>
                                </td>
                                <td>
                                    <span class="supplier-activity <?php echo $supplier['transaction_count'] > 0 ? 'activity-active' : 'activity-inactive'; ?>">
                                        <i class="fas fa-<?php echo $supplier['transaction_count'] > 0 ? 'check-circle' : 'clock'; ?>"></i>
                                        <?php echo $supplier['transaction_count'] > 0 ? 'Active' : 'Inactive'; ?>
                                    </span>
                                </td>
                                <td>
                                    <span class="transaction-badge">
                                        <i class="fas fa-exchange-alt"></i> <?php echo $supplier['transaction_count']; ?> trans
                                    </span>
                                </td>
                                <td>
                                    <?php if ($supplier['last_transaction']): ?>
                                        <div class="last-transaction">
                                            <i class="fas fa-calendar"></i> <?php echo date('M j, Y', strtotime($supplier['last_transaction'])); ?>
                                        </div>
                                    <?php else: ?>
                                        <span class="contact-info">No transactions</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <div class="action-buttons">
                                        <button class="btn btn-warning btn-sm" onclick="editSupplier(<?php echo $supplier['id']; ?>)">
                                            <i class="fas fa-edit"></i> Edit
                                        </button>
                                        <form method="POST" style="display: inline;" onsubmit="return confirmDelete(<?php echo $supplier['transaction_count']; ?>)">
                                            <input type="hidden" name="supplier_id" value="<?php echo $supplier['id']; ?>">
                                            <button type="submit" name="delete_supplier" class="btn btn-danger btn-sm">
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
                        <i class="fas fa-truck"></i>
                    </div>
                    <h3>No Suppliers Found</h3>
                    <p><?php echo ($search_term || $activity_filter) ? 'Try adjusting your filters or search terms.' : 'Get started by adding your first supplier.'; ?></p>
                    <?php if (!($search_term || $activity_filter)): ?>
                        <button class="btn btn-primary" onclick="openModal('addSupplierModal')" style="margin-top: 1rem;">
                            <i class="fas fa-plus"></i> Add Your First Supplier
                        </button>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <!-- Add Supplier Modal -->
    <div id="addSupplierModal" class="modal">
        <div class="modal-content">
            <div class="modal-header">
                <h3 class="modal-title"><i class="fas fa-plus"></i> Add New Supplier</h3>
                <button class="close-btn" onclick="closeModal('addSupplierModal')">&times;</button>
            </div>
            <form method="POST">
                <div class="form-grid">
                    <div class="form-group">
                        <label for="name"><i class="fas fa-building"></i> Supplier Name *</label>
                        <input type="text" id="name" name="name" class="form-control" required 
                               placeholder="Enter supplier company name">
                    </div>
                    
                    <div class="form-group">
                        <label for="contact"><i class="fas fa-user"></i> Contact Person</label>
                        <input type="text" id="contact" name="contact" class="form-control" 
                               placeholder="Contact person name">
                    </div>
                    
                    <div class="form-group">
                        <label for="email"><i class="fas fa-envelope"></i> Email</label>
                        <input type="email" id="email" name="email" class="form-control" 
                               placeholder="supplier@example.com">
                    </div>
                    
                    <div class="form-group">
                        <label for="phone"><i class="fas fa-phone"></i> Phone</label>
                        <input type="tel" id="phone" name="phone" class="form-control" 
                               placeholder="Phone number">
                    </div>
                </div>
                
                <div style="display: flex; gap: 1rem; justify-content: flex-end; margin-top: 1.5rem;">
                    <button type="button" class="btn" onclick="closeModal('addSupplierModal')" 
                            style="background: var(--gray); color: white;">
                        <i class="fas fa-times"></i> Cancel
                    </button>
                    <button type="submit" name="add_supplier" class="btn btn-success">
                        <i class="fas fa-check"></i> Add Supplier
                    </button>
                </div>
            </form>
        </div>
    </div>

    <!-- Edit Supplier Modal -->
    <?php if ($edit_supplier): ?>
    <div id="editSupplierModal" class="modal" style="display: flex;">
        <div class="modal-content">
            <div class="modal-header">
                <h3 class="modal-title"><i class="fas fa-edit"></i> Edit Supplier</h3>
                <button class="close-btn" onclick="closeModal('editSupplierModal')">&times;</button>
            </div>
            <form method="POST">
                <input type="hidden" name="supplier_id" value="<?php echo $edit_supplier['id']; ?>">
                <div class="form-grid">
                    <div class="form-group">
                        <label for="edit_name"><i class="fas fa-building"></i> Supplier Name *</label>
                        <input type="text" id="edit_name" name="name" class="form-control" 
                               value="<?php echo htmlspecialchars($edit_supplier['name']); ?>" required>
                    </div>
                    
                    <div class="form-group">
                        <label for="edit_contact"><i class="fas fa-user"></i> Contact Person</label>
                        <input type="text" id="edit_contact" name="contact" class="form-control" 
                               value="<?php echo htmlspecialchars($edit_supplier['contact']); ?>">
                    </div>
                    
                    <div class="form-group">
                        <label for="edit_email"><i class="fas fa-envelope"></i> Email</label>
                        <input type="email" id="edit_email" name="email" class="form-control" 
                               value="<?php echo htmlspecialchars($edit_supplier['email']); ?>">
                    </div>
                    
                    <div class="form-group">
                        <label for="edit_phone"><i class="fas fa-phone"></i> Phone</label>
                        <input type="tel" id="edit_phone" name="phone" class="form-control" 
                               value="<?php echo htmlspecialchars($edit_supplier['phone']); ?>">
                    </div>
                </div>
                
                <div style="display: flex; gap: 1rem; justify-content: flex-end; margin-top: 1.5rem;">
                    <button type="button" class="btn" onclick="closeModal('editSupplierModal')" 
                            style="background: var(--gray); color: white;">
                        <i class="fas fa-times"></i> Cancel
                    </button>
                    <button type="submit" name="update_supplier" class="btn btn-success">
                        <i class="fas fa-check"></i> Update Supplier
                    </button>
                </div>
            </form>
        </div>
    </div>
    <?php endif; ?>

    <script>
        // Modal functions
        function openModal(modalId) {
            document.getElementById(modalId).style.display = 'flex';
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

        function editSupplier(supplierId) {
            window.location.href = 'suppliers.php?edit=' + supplierId;
        }

        // Delete confirmation with transaction check
        function confirmDelete(transactionCount) {
            if (transactionCount > 0) {
                return confirm('This supplier has ' + transactionCount + ' transactions. Are you sure you want to delete it? This action cannot be undone.');
            }
            return confirm('Are you sure you want to delete this supplier?');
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

        // Auto-open edit modal if editing
        <?php if ($edit_supplier): ?>
            document.addEventListener('DOMContentLoaded', function() {
                openModal('editSupplierModal');
            });
        <?php endif; ?>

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

        // Email validation
        document.addEventListener('DOMContentLoaded', function() {
            const emailInputs = document.querySelectorAll('input[type="email"]');
            emailInputs.forEach(input => {
                input.addEventListener('blur', function() {
                    if (this.value && !this.checkValidity()) {
                        this.style.borderColor = 'var(--danger)';
                    } else {
                        this.style.borderColor = '#e1e8ed';
                    }
                });
            });
        });

        // Phone number formatting (basic)
        document.addEventListener('DOMContentLoaded', function() {
            const phoneInputs = document.querySelectorAll('input[type="tel"]');
            phoneInputs.forEach(input => {
                input.addEventListener('blur', function() {
                    // Basic phone validation - you can enhance this
                    const phone = this.value.replace(/\D/g, '');
                    if (phone && phone.length < 10) {
                        this.style.borderColor = 'var(--warning)';
                    } else {
                        this.style.borderColor = '#e1e8ed';
                    }
                });
            });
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