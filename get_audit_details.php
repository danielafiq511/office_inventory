<?php
session_start();
require_once 'config/database.php';

if (!isset($_SESSION['logged_in']) || $_SESSION['logged_in'] !== true || $_SESSION['role'] !== 'admin') {
    http_response_code(403);
    exit();
}

$log_id = $_GET['id'] ?? 0;

$stmt = $pdo->prepare("SELECT before_data, after_data FROM audit_logs WHERE id = ?");
$stmt->execute([$log_id]);
$data = $stmt->fetch(PDO::FETCH_ASSOC);

header('Content-Type: application/json');
echo json_encode($data);
?>