<?php
session_start();
require_once 'config/database.php';
require_once 'audit_logger.php';

// Check if user is logged in and is admin
if (!isset($_SESSION['logged_in']) || $_SESSION['logged_in'] !== true) {
    header('Location: login.php');
    exit();
}

if ($_SESSION['role'] !== 'admin') {
    header('Location: admin_dashboard.php');
    exit();
}

$full_name = $_SESSION['full_name'];
$user_role = $_SESSION['role'];

// Initialize audit logger
$auditLogger = new AuditLogger($pdo);

// Handle filters
$action_filter = $_GET['action_type'] ?? '';
$user_filter = $_GET['user_id'] ?? '';
$date_from = $_GET['date_from'] ?? '';
$date_to = $_GET['date_to'] ?? '';

// Build query with filters
$query = "SELECT al.*, DATE_FORMAT(al.created_at, '%Y-%m-%d %H:%i:%s') as formatted_date FROM audit_logs al WHERE 1=1";
$params = [];

if ($action_filter) {
    $query .= " AND al.action_type = :action_type";
    $params[':action_type'] = $action_filter;
}

if ($user_filter) {
    $query .= " AND al.user_id = :user_id";
    $params[':user_id'] = $user_filter;
}

if ($date_from) {
    $query .= " AND DATE(al.created_at) >= :date_from";
    $params[':date_from'] = $date_from;
}

if ($date_to) {
    $query .= " AND DATE(al.created_at) <= :date_to";
    $params[':date_to'] = $date_to;
}

$query .= " ORDER BY al.created_at DESC";

// Get distinct action types for filter dropdown
$action_types_stmt = $pdo->query("SELECT DISTINCT action_type FROM audit_logs ORDER BY action_type");
$action_types = $action_types_stmt->fetchAll(PDO::FETCH_COLUMN);

// Get distinct users for filter dropdown
$users_stmt = $pdo->query("SELECT DISTINCT user_id, user_name FROM audit_logs ORDER BY user_name");
$users = $users_stmt->fetchAll();

// Pagination
$per_page = 20;
$page = $_GET['page'] ?? 1;
$offset = ($page - 1) * $per_page;

$count_query = str_replace("SELECT al.*, DATE_FORMAT(al.created_at, '%Y-%m-%d %H:%i:%s') as formatted_date", "SELECT COUNT(*)", $query);
$count_stmt = $pdo->prepare($count_query);
$count_stmt->execute($params);
$total_logs = $count_stmt->fetchColumn();

$query .= " LIMIT :offset, :per_page";
$params[':offset'] = $offset;
$params[':per_page'] = $per_page;

$stmt = $pdo->prepare($query);
foreach ($params as $key => &$val) {
    if ($key === ':offset' || $key === ':per_page') {
        $stmt->bindValue($key, (int)$val, PDO::PARAM_INT);
    } else {
        $stmt->bindValue($key, $val);
    }
}
$stmt->execute();
$audit_logs = $stmt->fetchAll();

// Log viewing of audit trail
$auditLogger->log('AUDIT_VIEW', "Viewed system audit trail");

// Calculate total pages
$total_pages = ceil($total_logs / $per_page);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Audit Trail - Office Inventory System</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        /* Add this to your existing CSS or create new file */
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
        }
        
        body {
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
            background: linear-gradient(135deg, #f5f7fa 0%, #e4e8f0 100%);
            min-height: 100vh;
            margin: 0;
            padding: 0;
        }
        
        .header {
            background: rgba(255, 255, 255, 0.95);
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
        }
        
        .container {
            max-width: 1400px;
            margin: 2rem auto;
            padding: 0 2rem;
        }
        
        .audit-header {
            background: white;
            padding: 2rem;
            border-radius: 12px;
            box-shadow: 0 4px 20px rgba(0,0,0,0.08);
            margin-bottom: 2rem;
        }
        
        .audit-header h2 {
            color: var(--dark);
            margin-bottom: 1.5rem;
            display: flex;
            align-items: center;
            gap: 0.5rem;
        }
        
        .filter-section {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
            gap: 1rem;
            margin-bottom: 1.5rem;
            padding: 1.5rem;
            background: var(--light);
            border-radius: 8px;
        }
        
        .filter-group {
            display: flex;
            flex-direction: column;
            gap: 0.5rem;
        }
        
        .filter-group label {
            font-weight: 600;
            color: var(--gray);
            font-size: 0.9rem;
        }
        
        .filter-group select,
        .filter-group input {
            padding: 0.75rem;
            border: 1px solid #dee2e6;
            border-radius: 6px;
            font-size: 0.9rem;
        }
        
        .filter-buttons {
            display: flex;
            gap: 0.5rem;
            align-items: flex-end;
        }
        
        .btn {
            padding: 0.75rem 1.5rem;
            border: none;
            border-radius: 6px;
            cursor: pointer;
            font-weight: 600;
            transition: all 0.3s ease;
        }
        
        .btn-primary {
            background: var(--primary);
            color: white;
        }
        
        .btn-primary:hover {
            background: var(--primary-light);
        }
        
        .btn-secondary {
            background: var(--light);
            color: var(--gray);
        }
        
        .audit-table-container {
            background: white;
            border-radius: 12px;
            box-shadow: 0 4px 20px rgba(0,0,0,0.08);
            overflow: hidden;
        }
        
        .audit-table {
            width: 100%;
            border-collapse: collapse;
        }
        
        .audit-table th {
            background: var(--primary);
            color: white;
            padding: 1rem;
            text-align: left;
            font-weight: 600;
        }
        
        .audit-table td {
            padding: 1rem;
            border-bottom: 1px solid #eee;
        }
        
        .audit-table tr:hover {
            background: #f8f9fa;
        }
        
        .action-badge {
            padding: 0.25rem 0.75rem;
            border-radius: 20px;
            font-size: 0.75rem;
            font-weight: 600;
            text-transform: uppercase;
        }
        
        .badge-login { background: rgba(76, 201, 240, 0.1); color: var(--success); }
        .badge-logout { background: rgba(247, 37, 133, 0.1); color: var(--warning); }
        .badge-stock_in { background: rgba(76, 201, 240, 0.1); color: var(--success); }
        .badge-stock_out { background: rgba(230, 57, 70, 0.1); color: var(--danger); }
        .badge-item_update { background: rgba(255, 0, 0, 0.1); color: var(--primary); }
        .badge-item_delete { background: rgba(230, 57, 70, 0.1); color: var(--danger); }
        .badge-audit_view { background: rgba(86, 11, 173, 0.1); color: var(--info); }
        
        .pagination {
            display: flex;
            justify-content: center;
            gap: 0.5rem;
            padding: 1.5rem;
            background: white;
            border-top: 1px solid #eee;
        }
        
        .page-link {
            padding: 0.5rem 1rem;
            border: 1px solid #dee2e6;
            border-radius: 4px;
            text-decoration: none;
            color: var(--primary);
        }
        
        .page-link.active {
            background: var(--primary);
            color: white;
            border-color: var(--primary);
        }
        
        .json-viewer {
            background: #f8f9fa;
            padding: 0.5rem;
            border-radius: 4px;
            font-family: monospace;
            font-size: 0.8rem;
            max-height: 100px;
            overflow-y: auto;
            white-space: pre-wrap;
        }
        
        .no-data {
            text-align: center;
            padding: 3rem;
            color: var(--gray);
        }
        
        .export-buttons {
            display: flex;
            gap: 0.5rem;
            margin-bottom: 1rem;
        }
        
        .btn-export {
            background: var(--success);
            color: white;
            padding: 0.5rem 1rem;
            border: none;
            border-radius: 4px;
            cursor: pointer;
            text-decoration: none;
            display: inline-flex;
            align-items: center;
            gap: 0.5rem;
        }
        
        @media (max-width: 768px) {
            .audit-table {
                display: block;
                overflow-x: auto;
            }
            
            .filter-section {
                grid-template-columns: 1fr;
            }
        }
    </style>
</head>
<body>
    <div class="header">
        <div class="header-left">
            <h1><i class="fas fa-clipboard-list"></i> System Audit Trail</h1>
            <div class="user-info">
                <i class="fas fa-user-circle"></i>
                Logged in as: <strong><?php echo htmlspecialchars($full_name); ?></strong> 
                (<?php echo htmlspecialchars(ucfirst($user_role)); ?>)
            </div>
        </div>
        <div class="nav-menu">
            <a href="admin_dashboard.php" class="nav-link"><i class="fas fa-tachometer-alt"></i> Dashboard</a>
            <a href="logout.php" class="logout-btn"><i class="fas fa-sign-out-alt"></i> Logout</a>
        </div>
    </div>
    
    <div class="container">
        <div class="audit-header">
            <h2><i class="fas fa-history"></i> System Activity Log</h2>
            
            <div class="export-buttons">
                <a href="export_audit.php?format=csv" class="btn-export">
                    <i class="fas fa-file-csv"></i> Export CSV
                </a>
                <a href="export_audit.php?format=pdf" class="btn-export">
                    <i class="fas fa-file-pdf"></i> Export PDF
                </a>
            </div>
            
            <form method="GET" class="filter-section">
                <div class="filter-group">
                    <label>Action Type</label>
                    <select name="action_type">
                        <option value="">All Actions</option>
                        <?php foreach ($action_types as $type): ?>
                        <option value="<?php echo $type; ?>" <?php echo $action_filter === $type ? 'selected' : ''; ?>>
                            <?php echo $type; ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                
                <div class="filter-group">
                    <label>User</label>
                    <select name="user_id">
                        <option value="">All Users</option>
                        <?php foreach ($users as $user): ?>
                        <option value="<?php echo $user['user_id']; ?>" <?php echo $user_filter == $user['user_id'] ? 'selected' : ''; ?>>
                            <?php echo htmlspecialchars($user['user_name']); ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                
                <div class="filter-group">
                    <label>Date From</label>
                    <input type="date" name="date_from" value="<?php echo htmlspecialchars($date_from); ?>">
                </div>
                
                <div class="filter-group">
                    <label>Date To</label>
                    <input type="date" name="date_to" value="<?php echo htmlspecialchars($date_to); ?>">
                </div>
                
                <div class="filter-buttons">
                    <button type="submit" class="btn btn-primary">
                        <i class="fas fa-filter"></i> Apply Filters
                    </button>
                    <a href="audit_trail.php" class="btn btn-secondary">
                        <i class="fas fa-redo"></i> Clear Filters
                    </a>
                </div>
            </form>
            
            <div style="color: var(--gray); font-size: 0.9rem;">
                <i class="fas fa-info-circle"></i> Showing <?php echo number_format($total_logs); ?> total audit logs
            </div>
        </div>
        
        <div class="audit-table-container">
            <table class="audit-table">
                <thead>
                    <tr>
                        <th>Date & Time</th>
                        <th>User</th>
                        <th>Action</th>
                        <th>Description</th>
                        <th>Related Item</th>
                        <th>IP Address</th>
                        <th>Details</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!empty($audit_logs)): ?>
                        <?php foreach ($audit_logs as $log): ?>
                        <tr>
                            <td><?php echo htmlspecialchars($log['formatted_date']); ?></td>
                            <td>
                                <strong><?php echo htmlspecialchars($log['user_name']); ?></strong><br>
                                <small style="color: var(--gray);"><?php echo htmlspecialchars($log['user_role']); ?></small>
                            </td>
                            <td>
                                <span class="action-badge badge-<?php echo strtolower($log['action_type']); ?>">
                                    <?php echo htmlspecialchars($log['action_type']); ?>
                                </span>
                            </td>
                            <td><?php echo htmlspecialchars($log['action_description']); ?></td>
                            <td>
                                <?php if ($log['item_name']): ?>
                                    <?php echo htmlspecialchars($log['item_name']); ?>
                                <?php else: ?>
                                    <span style="color: var(--gray);">-</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <small><?php echo htmlspecialchars($log['ip_address']); ?></small>
                            </td>
                            <td>
                                <?php if ($log['before_data'] || $log['after_data']): ?>
                                    <button onclick="showDetails(<?php echo $log['id']; ?>)" class="btn" style="font-size: 0.8rem;">
                                        <i class="fas fa-eye"></i> View
                                    </button>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <tr>
                            <td colspan="7" class="no-data">
                                <i class="fas fa-clipboard" style="font-size: 2rem; margin-bottom: 1rem;"></i>
                                <div>No audit logs found</div>
                            </td>
                        </tr>
                    <?php endif; ?>
                </tbody>
            </table>
            
            <?php if ($total_pages > 1): ?>
            <div class="pagination">
                <?php for ($i = 1; $i <= $total_pages; $i++): ?>
                    <a href="?page=<?php echo $i; ?>&<?php echo http_build_query($_GET); ?>" 
                       class="page-link <?php echo $i == $page ? 'active' : ''; ?>">
                        <?php echo $i; ?>
                    </a>
                <?php endfor; ?>
            </div>
            <?php endif; ?>
        </div>
    </div>
    
    <script>
        function showDetails(logId) {
            // AJAX call to fetch detailed data
            fetch('get_audit_details.php?id=' + logId)
                .then(response => response.json())
                .then(data => {
                    let details = '';
                    
                    if (data.before_data) {
                        details += '<strong>Before:</strong><br>';
                        details += '<div class="json-viewer">' + 
                                  JSON.stringify(JSON.parse(data.before_data), null, 2) + 
                                  '</div><br>';
                    }
                    
                    if (data.after_data) {
                        details += '<strong>After:</strong><br>';
                        details += '<div class="json-viewer">' + 
                                  JSON.stringify(JSON.parse(data.after_data), null, 2) + 
                                  '</div>';
                    }
                    
                    Swal.fire({
                        title: 'Audit Log Details',
                        html: details,
                        width: '800px',
                        showCloseButton: true
                    });
                });
        }
        
        // Auto-refresh every 30 seconds
        setTimeout(() => {
            window.location.reload();
        }, 30000);
    </script>
    
    <!-- Include SweetAlert for modal -->
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
</body>
</html> 