<?php
session_start();
require_once 'config/database.php';

date_default_timezone_set('Asia/Kuala_Lumpur');

// Check if user is logged in
if (!isset($_SESSION['logged_in']) || $_SESSION['logged_in'] !== true) {
    header('Location: login.php');
    exit();
}

$user_role = $_SESSION['role'];
$full_name = $_SESSION['full_name'];
$user_id = $_SESSION['user_id'];

try {
    // Get user's requests
    $stmt = $pdo->prepare("
        SELECT 
            r.*,
            i.name as item_name,
            i.sku,
            i.category_id,
            c.name as category_name,
            c.color as category_color,
            approver.full_name as approver_name,
            DATE_FORMAT(r.created_at, '%Y-%m-%d %H:%i:%s') as request_date_formatted,
            DATE_FORMAT(r.approved_at, '%Y-%m-%d %H:%i:%s') as approved_date_formatted,
            DATE_FORMAT(r.needed_by, '%Y-%m-%d') as needed_by_formatted
        FROM requests r
        JOIN items i ON r.item_id = i.id
        LEFT JOIN categories c ON i.category_id = c.id
        LEFT JOIN users approver ON r.approved_by = approver.id
        WHERE r.user_id = ?
        ORDER BY r.created_at DESC
    ");
    $stmt->execute([$user_id]);
    $user_requests = $stmt->fetchAll();
    
    // Get request statistics
    $stmt = $pdo->prepare("
        SELECT 
            COUNT(*) as total_requests,
            SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END) as pending_count,
            SUM(CASE WHEN status = 'approved' THEN 1 ELSE 0 END) as approved_count,
            SUM(CASE WHEN status = 'rejected' THEN 1 ELSE 0 END) as rejected_count
        FROM requests 
        WHERE user_id = ?
    ");
    $stmt->execute([$user_id]);
    $request_stats = $stmt->fetch();
    
} catch (PDOException $e) {
    error_log("My requests page error: " . $e->getMessage());
    $error = "Unable to load request data.";
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>My Requests - Office Inventory System</title>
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

        .container {
            max-width: 1200px;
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
        }

        .stats-grid {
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
            border-left: 4px solid;
            transition: var(--transition);
        }

        .stat-card.total { border-left-color: var(--primary); }
        .stat-card.pending { border-left-color: var(--warning); }
        .stat-card.approved { border-left-color: var(--success); }
        .stat-card.rejected { border-left-color: var(--danger); }

        .stat-card:hover {
            transform: translateY(-5px);
            box-shadow: 0 10px 25px rgba(0,0,0,0.15);
        }

        .stat-number {
            font-size: 2.5rem;
            font-weight: 700;
            margin-bottom: 0.5rem;
        }

        .stat-card.total .stat-number { color: var(--primary); }
        .stat-card.pending .stat-number { color: var(--warning); }
        .stat-card.approved .stat-number { color: var(--success); }
        .stat-card.rejected .stat-number { color: var(--danger); }

        .stat-label {
            font-size: 0.9rem;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            color: var(--gray);
            font-weight: 600;
        }

        .requests-container {
            background: white;
            padding: 1.8rem;
            border-radius: var(--border-radius);
            box-shadow: var(--shadow);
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

        .request-item {
            padding: 1.5rem;
            border-bottom: 1px solid rgba(0,0,0,0.1);
            display: grid;
            grid-template-columns: 2fr 1fr 1fr;
            gap: 1.5rem;
            align-items: center;
            transition: var(--transition);
        }

        .request-item:hover {
            background: #f8f9fa;
        }

        .request-item:last-child {
            border-bottom: none;
        }

        @media (max-width: 768px) {
            .request-item {
                grid-template-columns: 1fr;
                gap: 1rem;
            }
        }

        .request-info h4 {
            margin-bottom: 0.5rem;
            color: var(--dark);
        }

        .request-meta {
            display: flex;
            flex-direction: column;
            gap: 0.5rem;
        }

        .request-ref {
            font-weight: 600;
            color: var(--primary);
        }

        .request-date {
            color: var(--gray);
            font-size: 0.85rem;
        }

        .item-details {
            display: flex;
            align-items: center;
            gap: 1rem;
        }

        .category-badge {
            padding: 0.25rem 0.75rem;
            border-radius: 20px;
            font-size: 0.75rem;
            font-weight: 600;
            display: inline-block;
        }

        .status-section {
            text-align: right;
        }

        @media (max-width: 768px) {
            .status-section {
                text-align: left;
            }
        }

        .status-badge {
            padding: 0.5rem 1rem;
            border-radius: 20px;
            font-size: 0.9rem;
            font-weight: 600;
            display: inline-block;
        }

        .status-pending {
            background: rgba(247, 37, 133, 0.1);
            color: var(--warning);
            border: 1px solid rgba(247, 37, 133, 0.2);
        }

        .status-approved {
            background: rgba(76, 201, 240, 0.1);
            color: var(--success);
            border: 1px solid rgba(76, 201, 240, 0.2);
        }

        .status-rejected {
            background: rgba(230, 57, 70, 0.1);
            color: var(--danger);
            border: 1px solid rgba(230, 57, 70, 0.2);
        }

        .priority-badge {
            padding: 0.25rem 0.75rem;
            border-radius: 20px;
            font-size: 0.75rem;
            font-weight: 600;
            display: inline-block;
            margin-left: 0.5rem;
        }

        .priority-low { background: rgba(76, 201, 240, 0.1); color: var(--success); }
        .priority-medium { background: rgba(255, 193, 7, 0.1); color: #ffc107; }
        .priority-high { background: rgba(247, 37, 133, 0.1); color: var(--warning); }
        .priority-urgent { background: rgba(230, 57, 70, 0.1); color: var(--danger); }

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

        .request-details {
            font-size: 0.9rem;
            color: var(--gray);
            margin-top: 0.5rem;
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
                • <?php echo date('l, F j, Y'); ?>
            </div>
        </div>
        <div class="nav-menu">
            <a href="dashboard.php" class="nav-link"><i class="fas fa-tachometer-alt"></i> Dashboard</a>
            <a href="request.php" class="nav-link"><i class="fas fa-hand-paper"></i> New Request</a>
            <a href="my_requests.php" class="nav-link active"><i class="fas fa-history"></i> My Requests</a>
            <?php if ($user_role === 'admin'): ?>
                <a href="approval.php" class="nav-link"><i class="fas fa-check-circle"></i> Approvals</a>
            <?php endif; ?>
            <a href="logout.php" class="logout-btn"><i class="fas fa-sign-out-alt"></i> Logout</a>
        </div>
    </div>

    <div class="container">
        <!-- Welcome Section -->
        <div class="welcome-section">
            <h2><i class="fas fa-history"></i> My Request History</h2>
            <p>Track the status of all your item requests</p>
        </div>

        <!-- Statistics -->
        <div class="stats-grid">
            <div class="stat-card total">
                <div class="stat-number"><?php echo $request_stats['total_requests'] ?? 0; ?></div>
                <div class="stat-label">Total Requests</div>
            </div>
            
            <div class="stat-card pending">
                <div class="stat-number"><?php echo $request_stats['pending_count'] ?? 0; ?></div>
                <div class="stat-label">Pending</div>
            </div>
            
            <div class="stat-card approved">
                <div class="stat-number"><?php echo $request_stats['approved_count'] ?? 0; ?></div>
                <div class="stat-label">Approved</div>
            </div>
            
            <div class="stat-card rejected">
                <div class="stat-number"><?php echo $request_stats['rejected_count'] ?? 0; ?></div>
                <div class="stat-label">Rejected</div>
            </div>
        </div>

        <!-- Requests List -->
        <div class="requests-container">
            <h3 class="section-title"><i class="fas fa-list"></i> All Requests</h3>
            
            <?php if (empty($user_requests)): ?>
                <div class="empty-state">
                    <i class="fas fa-inbox"></i>
                    <div>No requests found</div>
                    <small>You haven't submitted any requests yet.</small>
                    <a href="request.php" class="nav-link" style="margin-top: 1rem;">
                        <i class="fas fa-plus"></i> Submit Your First Request
                    </a>
                </div>
            <?php else: ?>
                <?php foreach ($user_requests as $request): ?>
                <div class="request-item">
                    <div class="request-info">
                        <h4><?php echo htmlspecialchars($request['item_name']); ?></h4>
                        <div class="request-ref">Reference: <?php echo htmlspecialchars($request['reference']); ?></div>
                        <div class="request-date">
                            Submitted: <?php echo date('M d, Y h:i A', strtotime($request['request_date_formatted'])); ?>
                            <?php if ($request['needed_by_formatted']): ?>
                                • Needed by: <?php echo $request['needed_by_formatted']; ?>
                            <?php endif; ?>
                        </div>
                        <div class="request-details">
                            <span class="priority-badge priority-<?php echo $request['priority']; ?>">
                                <?php echo ucfirst($request['priority']); ?> priority
                            </span>
                            • Quantity: <?php echo $request['quantity']; ?> units
                        </div>
                    </div>
                    
                    <div class="item-details">
                        <div class="category-badge" style="background: <?php echo $request['category_color'] ?? '#6b7280'; ?>20; color: <?php echo $request['category_color'] ?? '#6b7280'; ?>;">
                            <?php echo htmlspecialchars($request['category_name'] ?? 'Uncategorized'); ?>
                        </div>
                        <div>
                            <div>SKU: <?php echo htmlspecialchars($request['sku']); ?></div>
                            <div style="font-size: 0.85rem; color: var(--gray); margin-top: 0.25rem;">
                                <i class="fas fa-comment-alt"></i> "<?php echo htmlspecialchars($request['reason']); ?>"
                            </div>
                        </div>
                    </div>
                    
                    <div class="status-section">
                        <span class="status-badge status-<?php echo $request['status']; ?>">
                            <?php echo ucfirst($request['status']); ?>
                        </span>
                        <?php if ($request['status'] === 'approved' && $request['approver_name']): ?>
                            <div style="font-size: 0.85rem; color: var(--gray); margin-top: 0.5rem;">
                                Approved by: <?php echo htmlspecialchars($request['approver_name']); ?>
                                <br>
                                <?php echo date('M d, Y h:i A', strtotime($request['approved_date_formatted'])); ?>
                            </div>
                        <?php elseif ($request['status'] === 'rejected'): ?>
                            <div style="font-size: 0.85rem; color: var(--danger); margin-top: 0.5rem;">
                                <i class="fas fa-info-circle"></i> <?php echo htmlspecialchars($request['notes'] ?? 'Request rejected'); ?>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
    </div>

    <script>
        // Auto-refresh page every 30 seconds if there are pending requests
        <?php if (isset($request_stats['pending_count']) && $request_stats['pending_count'] > 0): ?>
        setInterval(function() {
            location.reload();
        }, 30000);
        <?php endif; ?>
    </script>
</body>
</html>