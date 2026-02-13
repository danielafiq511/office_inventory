<?php
session_start();
require_once 'config/database.php';
require_once 'audit_logger.php';

if (isset($_SESSION['logged_in'])) {
    $auditLogger = new AuditLogger($pdo);
    $auditLogger->logLogout($_SESSION['user_id'], $_SESSION['full_name']);
}

session_destroy();
header('Location: login.php');
exit();
?>