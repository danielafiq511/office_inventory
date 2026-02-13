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

// Handle form submission
$message = '';
$message_type = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        $item_id = intval($_POST['item_id']);
        $qty = intval($_POST['qty']);
        $reference = trim($_POST['reference']);
        $supplier_id = $_POST['supplier_id'] ? intval($_POST['supplier_id']) : null;
        $notes = trim($_POST['notes']);
        $user_id = $_SESSION['user_id'];

        // Validate inputs
        if ($qty <= 0) {
            $message = "Error: Quantity must be greater than 0.";
            $message_type = "error";
        } elseif (empty($item_id)) {
            $message = "Error: Please select an item.";
            $message_type = "error";
        } else {
            // Insert stock transaction
            $stmt = $pdo->prepare("INSERT INTO stock_transactions (item_id, qty, type, reference, supplier_id, notes, user_id) VALUES (?, ?, 'IN', ?, ?, ?, ?)");
            $stmt->execute([$item_id, $qty, $reference, $supplier_id, $notes, $user_id]);
            
            // Get item name for success message
            $item_stmt = $pdo->prepare("SELECT name FROM items WHERE id = ?");
            $item_stmt->execute([$item_id]);
            $item = $item_stmt->fetch();
            
            $message = "Successfully added {$qty} units of '{$item['name']}' to stock!";
            $message_type = "success";
            
            // Clear form on success
            $_POST = array();
        }
    } catch (PDOException $e) {
        $message = "Error recording stock intake: " . $e->getMessage();
        $message_type = "error";
    }
}

// Get items for dropdown
try {
    $items_stmt = $pdo->query("
        SELECT i.*, 
               COALESCE(SUM(st.qty), 0) as current_stock
        FROM items i
        LEFT JOIN stock_transactions st ON i.id = st.item_id
        GROUP BY i.id, i.name, i.sku, i.unit, i.reorder_level, i.location
        ORDER BY i.name
    ");
    $items = $items_stmt->fetchAll();

    // Get suppliers for dropdown
    $suppliers_stmt = $pdo->query("SELECT id, name FROM suppliers ORDER BY name");
    $suppliers = $suppliers_stmt->fetchAll();

    // Get recent stock-in transactions
    $recent_stmt = $pdo->query("
        SELECT st.*, i.name as item_name, i.sku, 
               s.name as supplier_name, u.full_name as user_name,
               st.qty, st.trans_date, st.reference
        FROM stock_transactions st
        LEFT JOIN items i ON st.item_id = i.id
        LEFT JOIN suppliers s ON st.supplier_id = s.id
        LEFT JOIN users u ON st.user_id = u.id
        WHERE st.type = 'IN'
        ORDER BY st.trans_date DESC 
        LIMIT 10
    ");
    $recent_transactions = $recent_stmt->fetchAll();

} catch (PDOException $e) {
    error_log("Stock In page error: " . $e->getMessage());
    $message = "Unable to load page data.";
    $message_type = "error";
    $items = [];
    $suppliers = [];
    $recent_transactions = [];
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Stock In - Office Inventory System</title>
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

        .btn-outline {
            background: transparent;
            border: 2px solid var(--primary);
            color: var(--primary);
        }

        .btn-outline:hover {
            background: var(--primary);
            color: white;
        }

        .dashboard-grid {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 2rem;
            margin-bottom: 2rem;
        }

        @media (max-width: 1024px) {
            .dashboard-grid {
                grid-template-columns: 1fr;
            }
        }

        .form-card {
            background: white;
            padding: 2rem;
            border-radius: var(--border-radius);
            box-shadow: var(--shadow);
            border-left: 4px solid var(--success);
            border: 1px solid rgba(0,0,0,0.03);
        }

        .activity-card {
            background: white;
            padding: 2rem;
            border-radius: var(--border-radius);
            box-shadow: var(--shadow);
            border-left: 4px solid var(--info);
            border: 1px solid rgba(0,0,0,0.03);
        }

        .card-title {
            font-size: 1.5rem;
            color: var(--dark);
            margin-bottom: 1.5rem;
            display: flex;
            align-items: center;
            gap: 0.75rem;
            font-weight: 700;
        }

        .form-group {
            margin-bottom: 1.5rem;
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

        textarea.form-control {
            resize: vertical;
            min-height: 80px;
        }

        .item-info {
            background: rgba(76, 201, 240, 0.05);
            padding: 1.2rem;
            border-radius: 8px;
            margin-top: 0.75rem;
            border-left: 3px solid var(--info);
            border: 1px solid rgba(76, 201, 240, 0.2);
        }

        .item-detail {
            display: flex;
            justify-content: space-between;
            margin-bottom: 0.5rem;
            font-size: 0.9rem;
        }

        .item-detail:last-child {
            margin-bottom: 0;
        }

        .detail-label {
            color: var(--gray);
            font-weight: 500;
        }

        .detail-value {
            color: var(--dark);
            font-weight: 600;
        }

        .stock-low {
            color: var(--warning);
        }

        .stock-healthy {
            color: var(--success);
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

        .activity-list {
            display: flex;
            flex-direction: column;
            gap: 1rem;
        }

        .activity-item {
            display: flex;
            align-items: center;
            gap: 1rem;
            padding: 1.2rem;
            background: #f8f9fa;
            border-radius: 10px;
            border-left: 4px solid var(--success);
            transition: var(--transition);
            position: relative;
            overflow: hidden;
        }

        .activity-item:hover {
            transform: translateX(5px);
            box-shadow: 0 4px 12px rgba(0,0,0,0.1);
        }

        .activity-icon {
            width: 45px;
            height: 45px;
            border-radius: 50%;
            background: var(--success);
            display: flex;
            align-items: center;
            justify-content: center;
            color: white;
            font-weight: bold;
            font-size: 1.2rem;
            flex-shrink: 0;
            box-shadow: 0 4px 10px rgba(76, 201, 240, 0.4);
        }

        .activity-content {
            flex: 1;
        }

        .activity-item-name {
            font-weight: 600;
            margin-bottom: 0.25rem;
            color: var(--dark);
            display: flex;
            align-items: center;
            gap: 0.5rem;
        }

        .activity-meta {
            font-size: 0.8rem;
            color: var(--gray);
            display: flex;
            gap: 1rem;
            flex-wrap: wrap;
        }

        .activity-quantity {
            color: var(--success);
            font-weight: 700;
            font-size: 1rem;
        }

        .empty-state {
            text-align: center;
            padding: 3rem 2rem;
            color: var(--gray);
        }

        .empty-state-icon {
            font-size: 3rem;
            margin-bottom: 1rem;
            opacity: 0.5;
            color: var(--primary);
        }

        .quick-stats {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
            gap: 1.5rem;
            margin-bottom: 2rem;
        }

        .stat-card {
            background: white;
            padding: 1.8rem;
            border-radius: var(--border-radius);
            box-shadow: var(--shadow);
            text-align: center;
            border-left: 4px solid var(--success);
            transition: var(--transition);
            position: relative;
            overflow: hidden;
        }

        .stat-card:hover {
            transform: translateY(-5px);
            box-shadow: 0 10px 25px rgba(0,0,0,0.12);
        }

        .stat-number {
            font-size: 2.5rem;
            font-weight: bold;
            margin-bottom: 0.5rem;
            color: var(--success);
            line-height: 1;
        }

        .stat-label {
            color: var(--gray);
            font-size: 0.9rem;
            font-weight: 500;
        }

        .form-actions {
            display: flex;
            gap: 1rem;
            justify-content: flex-end;
            margin-top: 2rem;
            padding-top: 1.5rem;
            border-top: 2px solid #e1e8ed;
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
            
            .form-actions {
                flex-direction: column;
            }
            
            .btn {
                justify-content: center;
            }
        }

        .stock-preview {
            background: rgba(76, 201, 240, 0.08);
            border: 2px solid var(--success);
            border-radius: 10px;
            padding: 1.5rem;
            margin-top: 1.5rem;
            display: none;
            border-left: 4px solid var(--success);
        }

        .preview-title {
            font-weight: 700;
            color: var(--success);
            margin-bottom: 1rem;
            display: flex;
            align-items: center;
            gap: 0.5rem;
            font-size: 1.1rem;
        }

        .preview-details {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(150px, 1fr));
            gap: 1rem;
        }

        .preview-item {
            font-size: 0.9rem;
        }

        .preview-label {
            color: var(--gray);
            font-weight: 500;
            display: block;
            margin-bottom: 0.25rem;
        }

        .preview-value {
            color: var(--dark);
            font-weight: 600;
            font-size: 1rem;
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
            0% { box-shadow: 0 0 0 0 rgba(76, 201, 240, 0.4); }
            70% { box-shadow: 0 0 0 10px rgba(76, 201, 240, 0); }
            100% { box-shadow: 0 0 0 0 rgba(76, 201, 240, 0); }
        }

        /* Responsive adjustments */
        @media (max-width: 480px) {
            .nav-link, .logout-btn {
                padding: 0.5rem 0.8rem;
                font-size: 0.9rem;
            }

            .container {
                padding: 0 1rem;
            }

            .form-card, .activity-card {
                padding: 1.5rem;
            }

            .preview-details {
                grid-template-columns: 1fr;
            }

            .activity-meta {
                flex-direction: column;
                gap: 0.5rem;
            }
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
            <a href="stockin.php" class="nav-link active"><i class="fas fa-arrow-down"></i> Stock In</a>
            <a href="stockout.php" class="nav-link"><i class="fas fa-arrow-up"></i> Stock Out</a>
            <?php if ($user_role === 'admin'): ?>
                <a href="items.php" class="nav-link"><i class="fas fa-box"></i> Items</a>
                <a href="transactions.php" class="nav-link"><i class="fas fa-exchange-alt"></i> Transactions</a>
                <a href="suppliers.php" class="nav-link"><i class="fas fa-truck"></i> Suppliers</a>
            <?php endif; ?>
            <a href="logout.php" class="logout-btn"><i class="fas fa-sign-out-alt"></i> Logout</a>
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
            <h2 class="page-title"><i class="fas fa-arrow-down"></i> Stock Intake</h2>
            <div style="display: flex; gap: 1rem; flex-wrap: wrap;">
                <a href="stockout.php" class="btn btn-outline">
                    <i class="fas fa-arrow-down"></i> Stock In
                </a>
            </div>
        </div>

        <!-- Quick Stats -->
        <div class="quick-stats">
            <div class="stat-card fade-in">
                <div class="stat-number"><?php echo count($recent_transactions); ?></div>
                <div class="stat-label">Recent Stock Ins</div>
            </div>
            <div class="stat-card fade-in">
                <div class="stat-number"><?php echo count($items); ?></div>
                <div class="stat-label">Available Items</div>
            </div>
            <div class="stat-card fade-in">
                <div class="stat-number"><?php echo count($suppliers); ?></div>
                <div class="stat-label">Suppliers</div>
            </div>
        </div>

        <div class="dashboard-grid">
            <!-- Stock In Form -->
            <div class="form-card fade-in">
                <h3 class="card-title"><i class="fas fa-plus-circle"></i> Add New Stock</h3>
                
                <form method="POST" id="stockInForm">
                    <div class="form-group">
                        <label for="item_id"><i class="fas fa-box"></i> Select Item *</label>
                        <select id="item_id" name="item_id" class="form-control" required onchange="updateItemInfo()">
                            <option value="">Choose an item...</option>
                            <?php foreach ($items as $item): ?>
                                <option value="<?php echo $item['id']; ?>" 
                                        data-stock="<?php echo $item['current_stock']; ?>"
                                        data-unit="<?php echo htmlspecialchars($item['unit']); ?>"
                                        data-location="<?php echo htmlspecialchars($item['location']); ?>"
                                        data-reorder="<?php echo $item['reorder_level']; ?>"
                                        data-sku="<?php echo htmlspecialchars($item['sku']); ?>"
                                        <?php echo isset($_POST['item_id']) && $_POST['item_id'] == $item['id'] ? 'selected' : ''; ?>>
                                    <?php echo htmlspecialchars($item['name']); ?> 
                                    (SKU: <?php echo htmlspecialchars($item['sku']); ?>)
                                    - Stock: <?php echo $item['current_stock']; ?> <?php echo htmlspecialchars($item['unit']); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <div id="itemInfo" class="item-info" style="display: none;">
                            <!-- Item details will be populated by JavaScript -->
                        </div>
                    </div>

                    <div class="form-group">
                        <label for="qty"><i class="fas fa-balance-scale"></i> Quantity to Add *</label>
                        <input type="number" id="qty" name="qty" class="form-control" 
                               min="1" required placeholder="Enter quantity"
                               value="<?php echo isset($_POST['qty']) ? htmlspecialchars($_POST['qty']) : ''; ?>"
                               oninput="updateStockPreview()">
                    </div>

                    <div class="form-group">
                        <label for="supplier_id"><i class="fas fa-truck"></i> Supplier</label>
                        <select id="supplier_id" name="supplier_id" class="form-control">
                            <option value="">Select supplier (optional)</option>
                            <?php foreach ($suppliers as $supplier): ?>
                                <option value="<?php echo $supplier['id']; ?>"
                                    <?php echo isset($_POST['supplier_id']) && $_POST['supplier_id'] == $supplier['id'] ? 'selected' : ''; ?>>
                                    <?php echo htmlspecialchars($supplier['name']); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="form-group">
                        <label for="reference"><i class="fas fa-hashtag"></i> Reference Number</label>
                        <input type="text" id="reference" name="reference" class="form-control" 
                               placeholder="e.g., PO-001, Delivery-123, Invoice-456"
                               value="<?php echo isset($_POST['reference']) ? htmlspecialchars($_POST['reference']) : ''; ?>">
                    </div>

                    <div class="form-group">
                        <label for="notes"><i class="fas fa-sticky-note"></i> Notes</label>
                        <textarea id="notes" name="notes" class="form-control" 
                                  placeholder="Additional notes about this stock intake..."
                                  rows="3"><?php echo isset($_POST['notes']) ? htmlspecialchars($_POST['notes']) : ''; ?></textarea>
                    </div>

                    <!-- Stock Preview -->
                    <div id="stockPreview" class="stock-preview">
                        <div class="preview-title">
                            <i class="fas fa-chart-line"></i> Stock Update Preview
                        </div>
                        <div class="preview-details" id="previewDetails">
                            <!-- Preview details will be populated by JavaScript -->
                        </div>
                    </div>

                    <div class="form-actions">
                        <button type="reset" class="btn" style="background: var(--gray); color: white;" onclick="resetForm()">
                            <i class="fas fa-undo"></i> Clear Form
                        </button>
                        <button type="submit" class="btn btn-success">
                            <i class="fas fa-arrow-down"></i> Add to Stock
                        </button>
                    </div>
                </form>
            </div>

           <!-- Recent Activity -->
<div class="activity-card fade-in">
    <h3 class="card-title"><i class="fas fa-history"></i> My Recent Stock Ins</h3>
    
    <div class="activity-list">
        <?php
        // Get current user ID from session
        $current_user_id = $_SESSION['user_id'] ?? 0;
        
        // Get recent transactions for current user only
        try {
            $user_transactions_stmt = $pdo->prepare("
                SELECT st.*, i.name as item_name, i.sku, 
                       s.name as supplier_name, u.full_name as user_name,
                       st.type, st.qty, st.trans_date, st.reference, st.notes
                FROM stock_transactions st
                LEFT JOIN items i ON st.item_id = i.id
                LEFT JOIN suppliers s ON st.supplier_id = s.id
                LEFT JOIN users u ON st.user_id = u.id
                WHERE st.user_id = ? AND st.type = 'IN'
                ORDER BY st.trans_date DESC 
                LIMIT 5
            ");
            $user_transactions_stmt->execute([$current_user_id]);
            $user_recent_transactions = $user_transactions_stmt->fetchAll();
        } catch (PDOException $e) {
            $user_recent_transactions = [];
            error_log("Error fetching user transactions: " . $e->getMessage());
        }
        ?>
        
        <?php if (!empty($user_recent_transactions)): ?>
            <?php foreach ($user_recent_transactions as $transaction): ?>
                <div class="activity-item fade-in">
                    <div class="activity-icon">
                        <i class="fas fa-arrow-down"></i>
                    </div>
                    <div class="activity-content">
                        <div class="activity-item-name">
                            <?php echo htmlspecialchars($transaction['item_name']); ?>
                            <span class="activity-quantity">+<?php echo $transaction['qty']; ?></span>
                        </div>
                        <div class="activity-meta">
                            <span><i class="fas fa-clock"></i> <?php echo date('M j, g:i A', strtotime($transaction['trans_date'])); ?></span>
                            <?php if ($transaction['reference']): ?>
                                <span class="badge badge-primary">
                                    <i class="fas fa-hashtag"></i> <?php echo htmlspecialchars($transaction['reference']); ?>
                                </span>
                            <?php endif; ?>
                            <?php if ($transaction['supplier_name']): ?>
                                <span class="badge badge-success">
                                    <i class="fas fa-truck"></i> <?php echo htmlspecialchars($transaction['supplier_name']); ?>
                                </span>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>
        <?php else: ?>
            <div class="empty-state">
                <div class="empty-state-icon">
                    <i class="fas fa-arrow-down"></i>
                </div>
                <h3>No Recent Stock Ins by You</h3>
                <p>Your stock intake transactions will appear here once recorded</p>
                <a href="stockin.php" class="btn btn-primary" style="margin-top: 1rem;">
                    <i class="fas fa-plus"></i> Add Your First Stock In
                </a>
            </div>
        <?php endif; ?>
    </div>

    <?php if (!empty($user_recent_transactions)): ?>
        <div style="text-align: center; margin-top: 1.5rem;">
            <a href="transactions.php?type=IN&user_id=<?php echo $current_user_id; ?>" class="btn btn-outline" style="width: 100%;">
                <i class="fas fa-exchange-alt"></i> View All My Stock In Transactions
            </a>
        </div>
    <?php endif; ?>
</div>

<!-- Recent Activity - Stock Outs -->
<div class="activity-card fade-in" style="margin-top: 1.5rem;">
    <h3 class="card-title"><i class="fas fa-history"></i> My Recent Stock Outs</h3>
    
    <div class="activity-list">
        <?php
        // Get recent stock out transactions for current user only
        try {
            $user_stockout_stmt = $pdo->prepare("
                SELECT st.*, i.name as item_name, i.sku, 
                       u.full_name as user_name,
                       st.type, st.qty, st.trans_date, st.reference, st.notes
                FROM stock_transactions st
                LEFT JOIN items i ON st.item_id = i.id
                LEFT JOIN users u ON st.user_id = u.id
                WHERE st.user_id = ? AND st.type = 'OUT'
                ORDER BY st.trans_date DESC 
                LIMIT 5
            ");
            $user_stockout_stmt->execute([$current_user_id]);
            $user_recent_stockouts = $user_stockout_stmt->fetchAll();
        } catch (PDOException $e) {
            $user_recent_stockouts = [];
            error_log("Error fetching user stockouts: " . $e->getMessage());
        }
        ?>
        
        <?php if (!empty($user_recent_stockouts)): ?>
            <?php foreach ($user_recent_stockouts as $transaction): 
                // Parse notes for recipient info
                $recipient = "Unknown";
                if (preg_match('/Issued to: ([^|]+)/', $transaction['notes'], $matches)) {
                    $recipient = trim($matches[1]);
                }
            ?>
                <div class="activity-item fade-in">
                    <div class="activity-icon">
                        <i class="fas fa-arrow-up"></i>
                    </div>
                    <div class="activity-content">
                        <div class="activity-item-name">
                            <?php echo htmlspecialchars($transaction['item_name']); ?>
                            <span class="activity-quantity">-<?php echo $transaction['qty']; ?></span>
                        </div>
                        <div class="activity-meta">
                            <span><i class="fas fa-clock"></i> <?php echo date('M j, g:i A', strtotime($transaction['trans_date'])); ?></span>
                            <span><i class="fas fa-user-check"></i> <?php echo htmlspecialchars($recipient); ?></span>
                            <?php if ($transaction['reference']): ?>
                                <span class="badge badge-primary">
                                    <i class="fas fa-hashtag"></i> <?php echo htmlspecialchars($transaction['reference']); ?>
                                </span>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>
        <?php else: ?>
            <div class="empty-state">
                <div class="empty-state-icon">
                    <i class="fas fa-arrow-up"></i>
                </div>
                <h3>No Recent Stock Outs by You</h3>
                <p>Your stock issuance transactions will appear here once recorded</p>
                <a href="stockout.php" class="btn btn-danger" style="margin-top: 1rem;">
                    <i class="fas fa-arrow-up"></i> Issue Your First Stock Out
                </a>
            </div>
        <?php endif; ?>
    </div>

    <?php if (!empty($user_recent_stockouts)): ?>
        <div style="text-align: center; margin-top: 1.5rem;">
            <a href="transactions.php?type=OUT&user_id=<?php echo $current_user_id; ?>" class="btn btn-outline" style="width: 100%;">
                <i class="fas fa-exchange-alt"></i> View All My Stock Out Transactions
            </a>
        </div>
    <?php endif; ?>
</div>

<!-- User Activity Summary -->
<?php
// Get user activity summary
try {
    $user_activity_stmt = $pdo->prepare("
        SELECT 
            SUM(CASE WHEN type = 'IN' THEN 1 ELSE 0 END) as total_stockins,
            SUM(CASE WHEN type = 'OUT' THEN 1 ELSE 0 END) as total_stockouts,
            SUM(CASE WHEN type = 'IN' THEN qty ELSE 0 END) as total_stockin_qty,
            SUM(CASE WHEN type = 'OUT' THEN qty ELSE 0 END) as total_stockout_qty,
            MAX(trans_date) as last_activity
        FROM stock_transactions 
        WHERE user_id = ?
    ");
    $user_activity_stmt->execute([$current_user_id]);
    $user_activity = $user_activity_stmt->fetch();
} catch (PDOException $e) {
    $user_activity = ['total_stockins' => 0, 'total_stockouts' => 0, 'total_stockin_qty' => 0, 'total_stockout_qty' => 0];
    error_log("Error fetching user activity: " . $e->getMessage());
}
?>

<div class="activity-card fade-in" style="margin-top: 1.5rem; background: linear-gradient(135deg, #4361ee, #3a0ca3); color: white;">
    <h3 class="card-title" style="color: white;"><i class="fas fa-chart-line"></i> My Activity Summary</h3>
    
    <div class="activity-stats">
        <div style="display: grid; grid-template-columns: repeat(2, 1fr); gap: 1rem; margin-top: 1rem;">
            <div class="user-stat">
                <div class="user-stat-number"><?php echo $user_activity['total_stockins'] ?? 0; ?></div>
                <div class="user-stat-label">Stock Ins</div>
                <div class="user-stat-sub"><?php echo $user_activity['total_stockin_qty'] ?? 0; ?> items</div>
            </div>
            <div class="user-stat">
                <div class="user-stat-number"><?php echo $user_activity['total_stockouts'] ?? 0; ?></div>
                <div class="user-stat-label">Stock Outs</div>
                <div class="user-stat-sub"><?php echo $user_activity['total_stockout_qty'] ?? 0; ?> items</div>
            </div>
        </div>
        
        <?php if ($user_activity['last_activity']): ?>
            <div style="text-align: center; margin-top: 1rem; font-size: 0.9rem; opacity: 0.9;">
                <i class="fas fa-clock"></i> Last activity: <?php echo date('M j, g:i A', strtotime($user_activity['last_activity'])); ?>
            </div>
        <?php else: ?>
            <div style="text-align: center; margin-top: 1rem; font-size: 0.9rem; opacity: 0.9;">
                <i class="fas fa-clock"></i> No activity recorded yet
            </div>
        <?php endif; ?>
    </div>
</div>

    <script>
        // Update item information when item is selected
        function updateItemInfo() {
            const itemSelect = document.getElementById('item_id');
            const itemInfo = document.getElementById('itemInfo');
            const selectedOption = itemSelect.options[itemSelect.selectedIndex];
            
            if (selectedOption.value) {
                const currentStock = selectedOption.getAttribute('data-stock');
                const unit = selectedOption.getAttribute('data-unit') || 'units';
                const location = selectedOption.getAttribute('data-location') || 'Not specified';
                const reorderLevel = selectedOption.getAttribute('data-reorder') || '0';
                const sku = selectedOption.getAttribute('data-sku');
                
                const stockClass = currentStock <= reorderLevel ? 'stock-low' : 'stock-healthy';
                const stockStatus = currentStock <= reorderLevel ? 'Low Stock' : 'Healthy';
                
                itemInfo.innerHTML = `
                    <div class="item-detail">
                        <span class="detail-label">SKU:</span>
                        <span class="detail-value">${sku}</span>
                    </div>
                    <div class="item-detail">
                        <span class="detail-label">Current Stock:</span>
                        <span class="detail-value ${stockClass}">${currentStock} ${unit} (${stockStatus})</span>
                    </div>
                    <div class="item-detail">
                        <span class="detail-label">Location:</span>
                        <span class="detail-value">${location}</span>
                    </div>
                    <div class="item-detail">
                        <span class="detail-label">Reorder Level:</span>
                        <span class="detail-value">${reorderLevel} ${unit}</span>
                    </div>
                `;
                itemInfo.style.display = 'block';
            } else {
                itemInfo.style.display = 'none';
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
                const currentStock = parseInt(selectedOption.getAttribute('data-stock')) || 0;
                const unit = selectedOption.getAttribute('data-unit') || 'units';
                const newStock = currentStock + qty;
                
                previewDetails.innerHTML = `
                    <div class="preview-item">
                        <span class="preview-label">Current Stock:</span>
                        <span class="preview-value">${currentStock} ${unit}</span>
                    </div>
                    <div class="preview-item">
                        <span class="preview-label">Adding:</span>
                        <span class="preview-value" style="color: var(--success);">+${qty} ${unit}</span>
                    </div>
                    <div class="preview-item">
                        <span class="preview-label">New Total:</span>
                        <span class="preview-value" style="color: var(--primary); font-size: 1.1em;">${newStock} ${unit}</span>
                    </div>
                `;
                preview.style.display = 'block';
            } else {
                preview.style.display = 'none';
            }
        }

        // Reset form function
        function resetForm() {
            document.getElementById('itemInfo').style.display = 'none';
            document.getElementById('stockPreview').style.display = 'none';
            updateStockPreview();
        }

        // Form validation
        document.getElementById('stockInForm').addEventListener('submit', function(e) {
            const itemId = document.getElementById('item_id').value;
            const qty = document.getElementById('qty').value;
            
            if (!itemId) {
                e.preventDefault();
                alert('Please select an item.');
                return false;
            }
            
            if (!qty || qty < 1) {
                e.preventDefault();
                alert('Please enter a valid quantity (minimum 1).');
                return false;
            }
        });

        // Auto-focus on quantity field when item is selected
        document.getElementById('item_id').addEventListener('change', function() {
            if (this.value) {
                document.getElementById('qty').focus();
            }
        });

        // Add smooth animations
        document.addEventListener('DOMContentLoaded', function() {
            const cards = document.querySelectorAll('.form-card, .activity-card, .stat-card');
            cards.forEach((card, index) => {
                card.style.opacity = '0';
                card.style.transform = 'translateY(20px)';
                
                setTimeout(() => {
                    card.style.transition = 'all 0.6s ease';
                    card.style.opacity = '1';
                    card.style.transform = 'translateY(0)';
                }, index * 100);
            });
            
            // Initialize item info if form was submitted with errors
            updateItemInfo();
        });

        // Auto-generate reference number if empty
        document.addEventListener('DOMContentLoaded', function() {
            const referenceInput = document.getElementById('reference');
            if (!referenceInput.value) {
                const now = new Date();
                const timestamp = now.toISOString().slice(0,10).replace(/-/g, '') + 
                                now.getHours().toString().padStart(2, '0') +
                                now.getMinutes().toString().padStart(2, '0');
                referenceInput.value = 'STOCK-IN-' + timestamp;
            }
        });

        // Real-time quantity validation
        document.getElementById('qty').addEventListener('input', function() {
            if (this.value < 1) {
                this.style.borderColor = 'var(--danger)';
            } else {
                this.style.borderColor = '#e1e8ed';
            }
        });
    </script>
</body>
</html>