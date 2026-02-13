<?php
session_start();
require_once 'config/database.php';

date_default_timezone_set('Asia/Kuala_Lumpur');

header('Content-Type: application/json');

try {
    // Get today's statistics
    $stmt = $pdo->query("
        SELECT 
            COUNT(*) as pending_count,
            SUM(CASE WHEN status = 'approved' AND DATE(approved_at) = CURDATE() THEN 1 ELSE 0 END) as today_approved,
            SUM(CASE WHEN status = 'rejected' AND DATE(approved_at) = CURDATE() THEN 1 ELSE 0 END) as today_rejected,
            SUM(CASE WHEN status = 'pending' AND DATE(created_at) = CURDATE() THEN 1 ELSE 0 END) as today_pending
        FROM requests
    ");
    $stats = $stmt->fetch();
    
    echo json_encode([
        'success' => true,
        'pending_count' => $stats['pending_count'] ?? 0,
        'today_approved' => $stats['today_approved'] ?? 0,
        'today_rejected' => $stats['today_rejected'] ?? 0,
        'today_pending' => $stats['today_pending'] ?? 0
    ]);
    
} catch (PDOException $e) {
    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
}