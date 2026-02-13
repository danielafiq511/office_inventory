<?php
// audit_logger.php
require_once 'config/database.php';

class AuditLogger {
    private $pdo;
    
    public function __construct($pdo) {
        $this->pdo = $pdo;
    }
    
    public function log($action_type, $action_description, $additional_data = []) {
        try {
            // Get user info from session
            $user_id = $_SESSION['user_id'] ?? 0;
            $user_name = $_SESSION['full_name'] ?? 'Unknown';
            $user_role = $_SESSION['role'] ?? 'unknown';
            
            // Get client info
            $ip_address = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
            $user_agent = $_SERVER['HTTP_USER_AGENT'] ?? '';
            
            // Prepare data for JSON storage
            $before_data = isset($additional_data['before_data']) ? 
                json_encode($additional_data['before_data']) : null;
            $after_data = isset($additional_data['after_data']) ? 
                json_encode($additional_data['after_data']) : null;
            
            $sql = "INSERT INTO audit_logs (
                user_id, user_name, user_role, action_type, action_description,
                item_id, item_name, supplier_id, supplier_name, category_id, category_name,
                before_data, after_data, ip_address, user_agent
            ) VALUES (
                :user_id, :user_name, :user_role, :action_type, :action_description,
                :item_id, :item_name, :supplier_id, :supplier_name, :category_id, :category_name,
                :before_data, :after_data, :ip_address, :user_agent
            )";
            
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([
                ':user_id' => $user_id,
                ':user_name' => $user_name,
                ':user_role' => $user_role,
                ':action_type' => $action_type,
                ':action_description' => $action_description,
                ':item_id' => $additional_data['item_id'] ?? null,
                ':item_name' => $additional_data['item_name'] ?? null,
                ':supplier_id' => $additional_data['supplier_id'] ?? null,
                ':supplier_name' => $additional_data['supplier_name'] ?? null,
                ':category_id' => $additional_data['category_id'] ?? null,
                ':category_name' => $additional_data['category_name'] ?? null,
                ':before_data' => $before_data,
                ':after_data' => $after_data,
                ':ip_address' => $ip_address,
                ':user_agent' => $user_agent
            ]);
            
            return $this->pdo->lastInsertId();
        } catch (Exception $e) {
            error_log("Audit log error: " . $e->getMessage());
            return false;
        }
    }
    
    // Helper method for common actions
    public function logLogin($user_id, $user_name, $role) {
        return $this->log('LOGIN', "User logged into the system", [
            'user_name' => $user_name,
            'user_role' => $role
        ]);
    }
    
    public function logLogout($user_id, $user_name) {
        return $this->log('LOGOUT', "User logged out of the system", [
            'user_name' => $user_name
        ]);
    }
    
    public function logStockIn($item_id, $item_name, $quantity, $supplier_name = null) {
        return $this->log('STOCK_IN', "Added $quantity units of '$item_name' to inventory", [
            'item_id' => $item_id,
            'item_name' => $item_name,
            'supplier_name' => $supplier_name
        ]);
    }
    
    public function logStockOut($item_id, $item_name, $quantity, $reason = '') {
        $desc = "Removed $quantity units of '$item_name' from inventory";
        if ($reason) $desc .= " (Reason: $reason)";
        
        return $this->log('STOCK_OUT', $desc, [
            'item_id' => $item_id,
            'item_name' => $item_name
        ]);
    }
    
    public function logItemUpdate($item_id, $item_name, $before_data, $after_data) {
        return $this->log('ITEM_UPDATE', "Updated item '$item_name'", [
            'item_id' => $item_id,
            'item_name' => $item_name,
            'before_data' => $before_data,
            'after_data' => $after_data
        ]);
    }
    
    public function logItemDelete($item_id, $item_name, $item_data) {
        return $this->log('ITEM_DELETE', "Deleted item '$item_name' from system", [
            'item_id' => $item_id,
            'item_name' => $item_name,
            'before_data' => $item_data
        ]);
    }
}
?>