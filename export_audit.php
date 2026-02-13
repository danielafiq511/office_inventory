<?php
session_start();
require_once 'config/database.php';

if (!isset($_SESSION['logged_in']) || $_SESSION['logged_in'] !== true || $_SESSION['role'] !== 'admin') {
    header('Location: login.php');
    exit();
}

$format = $_GET['format'] ?? 'csv';

// Fetch all audit logs for export
$stmt = $pdo->query("
    SELECT al.*, DATE_FORMAT(al.created_at, '%Y-%m-%d %H:%i:%s') as formatted_date
    FROM audit_logs al
    ORDER BY al.created_at DESC
");
$logs = $stmt->fetchAll(PDO::FETCH_ASSOC);

if ($format === 'csv') {
    header('Content-Type: text/csv');
    header('Content-Disposition: attachment; filename="audit_trail_' . date('Y-m-d') . '.csv"');
    
    $output = fopen('php://output', 'w');
    
    // Header row
    fputcsv($output, [
        'Date/Time', 'User ID', 'User Name', 'User Role', 'Action Type',
        'Description', 'Item ID', 'Item Name', 'Supplier ID', 'Supplier Name',
        'IP Address', 'Created At'
    ]);
    
    // Data rows
    foreach ($logs as $log) {
        fputcsv($output, [
            $log['formatted_date'],
            $log['user_id'],
            $log['user_name'],
            $log['user_role'],
            $log['action_type'],
            $log['action_description'],
            $log['item_id'],
            $log['item_name'],
            $log['supplier_id'],
            $log['supplier_name'],
            $log['ip_address'],
            $log['created_at']
        ]);
    }
    
    fclose($output);
    exit;
}

// Log the export action
$auditLogger = new AuditLogger($pdo);
$auditLogger->log('AUDIT_EXPORT', "Exported audit trail in $format format");
?>