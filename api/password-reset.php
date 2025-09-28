<?php
/**
 * Password Reset API for Medical Management System
 * Handles password reset requests and token validation
 */

require_once '../config/database.php';

// Set CORS headers
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, GET, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');
header('Content-Type: application/json');

// Handle preflight requests
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    exit(0);
}

// Get request method and action
$method = $_SERVER['REQUEST_METHOD'];
$action = $_GET['action'] ?? '';

try {
    switch ($method) {
        case 'POST':
            switch ($action) {
                case 'request':
                    handlePasswordResetRequest();
                    break;
                case 'reset':
                    handlePasswordReset();
                    break;
                case 'change':
                    handlePasswordChange();
                    break;
                default:
                    Response::error('Invalid action', 400);
            }
            break;
        
        case 'GET':
            switch ($action) {
                case 'verify':
                    handleVerifyResetToken();
                    break;
                default:
                    Response::error('Invalid action', 400);
            }
            break;
        
        default:
            Response::error('Method not allowed', 405);
    }
} catch (Exception $e) {
    error_log("Password Reset API Error: " . $e->getMessage());
    Response::error('Internal server error', 500);
}

/**
 * Handle password reset request
 */
function handlePasswordResetRequest() {
    $input = json_decode(file_get_contents('php://input'), true);
    
    // Validate input
    if (!isset($input['email'])) {
        Response::error('Email address is required');
    }
    
    $email = Validator::sanitize($input['email']);
    
    // Validate email format
    if (!Validator::email($email)) {
        Response::error('Invalid email address format');
    }
    
    try {
        $db = Database::getInstance();
        
        // Check if user exists
        $stmt = $db->query(
            "SELECT id, username, email, full_name FROM users WHERE email = ? AND active = 1",
            [$email]
        );
        
        $user = $stmt->fetch();
        
        // Always return success to prevent email enumeration
        if (!$user) {
            Response::success(null, 'If the email address exists, a password reset link has been sent.');
        }
        
        // Generate reset token
        $resetToken = bin2hex(random_bytes(32));
        $expiresAt = date('Y-m-d H:i:s', time() + 3600); // 1 hour expiry
        
        // Store reset token in database
        $stmt = $db->query(
            "INSERT INTO password_resets (user_id, token, expires_at, created_at) VALUES (?, ?, ?, NOW()) 
             ON DUPLICATE KEY UPDATE token = VALUES(token), expires_at = VALUES(expires_at), created_at = NOW()",
            [$user['id'], password_hash($resetToken, PASSWORD_DEFAULT), $expiresAt]
        );
        
        // In production, send email with reset link
        $resetLink = APP_URL . "/reset-password.html?token=" . $resetToken;
        
        // For demo purposes, we'll just log the reset link
        error_log("Password reset link for {$email}: {$resetLink}");
        
        // Log audit trail
        logAuditAction($user['id'], 'PASSWORD_RESET_REQUEST', 'users', $user['id'], null, [
            'email' => $email,
            'ip_address' => $_SERVER['REMOTE_ADDR']
        ]);
        
        Response::success([
            'resetLink' => $resetLink // Remove this in production
        ], 'If the email address exists, a password reset link has been sent.');
        
    } catch (Exception $e) {
        error_log("Password reset request error: " . $e->getMessage());
        Response::error('Failed to process password reset request', 500);
    }
}

/**
 * Handle password reset with token
 */
function handlePasswordReset() {
    $input = json_decode(file_get_contents('php://input'), true);
    
    // Validate input
    if (!isset($input['token']) || !isset($input['password'])) {
        Response::error('Reset token and new password are required');
    }
    
    $token = $input['token'];
    $newPassword = $input['password'];
    $confirmPassword = $input['confirmPassword'] ?? '';
    
    // Validate password
    if (strlen($newPassword) < 6) {
        Response::error('Password must be at least 6 characters long');
    }
    
    if ($newPassword !== $confirmPassword) {
        Response::error('Passwords do not match');
    }
    
    try {
        $db = Database::getInstance();
        
        // Find valid reset token
        $stmt = $db->query(
            "SELECT pr.user_id, pr.token, pr.expires_at, u.username, u.email 
             FROM password_resets pr 
             JOIN users u ON pr.user_id = u.id 
             WHERE pr.expires_at > NOW() AND u.active = 1"
        );
        
        $resetRecord = null;
        while ($row = $stmt->fetch()) {
            if (password_verify($token, $row['token'])) {
                $resetRecord = $row;
                break;
            }
        }
        
        if (!$resetRecord) {
            Response::error('Invalid or expired reset token', 400);
        }
        
        // Update password
        $passwordHash = password_hash($newPassword, PASSWORD_DEFAULT);
        
        $db->query(
            "UPDATE users SET password_hash = ?, updated_at = NOW() WHERE id = ?",
            [$passwordHash, $resetRecord['user_id']]
        );
        
        // Delete used reset token
        $db->query(
            "DELETE FROM password_resets WHERE user_id = ?",
            [$resetRecord['user_id']]
        );
        
        // Log audit trail
        logAuditAction($resetRecord['user_id'], 'PASSWORD_RESET', 'users', $resetRecord['user_id'], null, [
            'email' => $resetRecord['email'],
            'ip_address' => $_SERVER['REMOTE_ADDR']
        ]);
        
        Response::success(null, 'Password has been reset successfully');
        
    } catch (Exception $e) {
        error_log("Password reset error: " . $e->getMessage());
        Response::error('Failed to reset password', 500);
    }
}

/**
 * Handle password change (authenticated user)
 */
function handlePasswordChange() {
    $userId = Auth::getCurrentUser();
    
    if (!$userId) {
        Response::error('Authentication required', 401);
    }
    
    $input = json_decode(file_get_contents('php://input'), true);
    
    // Validate input
    if (!isset($input['currentPassword']) || !isset($input['newPassword'])) {
        Response::error('Current password and new password are required');
    }
    
    $currentPassword = $input['currentPassword'];
    $newPassword = $input['newPassword'];
    $confirmPassword = $input['confirmPassword'] ?? '';
    
    // Validate new password
    if (strlen($newPassword) < 6) {
        Response::error('New password must be at least 6 characters long');
    }
    
    if ($newPassword !== $confirmPassword) {
        Response::error('New passwords do not match');
    }
    
    try {
        $db = Database::getInstance();
        
        // Get current user
        $stmt = $db->query(
            "SELECT id, username, password_hash FROM users WHERE id = ? AND active = 1",
            [$userId]
        );
        
        $user = $stmt->fetch();
        
        if (!$user) {
            Response::error('User not found', 404);
        }
        
        // Verify current password
        if (!password_verify($currentPassword, $user['password_hash'])) {
            Response::error('Current password is incorrect', 400);
        }
        
        // Update password
        $passwordHash = password_hash($newPassword, PASSWORD_DEFAULT);
        
        $db->query(
            "UPDATE users SET password_hash = ?, updated_at = NOW() WHERE id = ?",
            [$passwordHash, $userId]
        );
        
        // Log audit trail
        logAuditAction($userId, 'PASSWORD_CHANGE', 'users', $userId, null, [
            'username' => $user['username'],
            'ip_address' => $_SERVER['REMOTE_ADDR']
        ]);
        
        Response::success(null, 'Password changed successfully');
        
    } catch (Exception $e) {
        error_log("Password change error: " . $e->getMessage());
        Response::error('Failed to change password', 500);
    }
}

/**
 * Handle reset token verification
 */
function handleVerifyResetToken() {
    $token = $_GET['token'] ?? '';
    
    if (empty($token)) {
        Response::error('Reset token is required');
    }
    
    try {
        $db = Database::getInstance();
        
        // Find valid reset token
        $stmt = $db->query(
            "SELECT pr.user_id, pr.token, pr.expires_at, u.email 
             FROM password_resets pr 
             JOIN users u ON pr.user_id = u.id 
             WHERE pr.expires_at > NOW() AND u.active = 1"
        );
        
        $isValid = false;
        $email = null;
        
        while ($row = $stmt->fetch()) {
            if (password_verify($token, $row['token'])) {
                $isValid = true;
                $email = $row['email'];
                break;
            }
        }
        
        if ($isValid) {
            Response::success([
                'valid' => true,
                'email' => $email
            ], 'Reset token is valid');
        } else {
            Response::error('Invalid or expired reset token', 400);
        }
        
    } catch (Exception $e) {
        error_log("Reset token verification error: " . $e->getMessage());
        Response::error('Failed to verify reset token', 500);
    }
}

/**
 * Log audit action
 */
function logAuditAction($userId, $action, $tableName, $recordId, $oldValues, $newValues) {
    try {
        $db = Database::getInstance();
        
        $db->query(
            "INSERT INTO audit_log (user_id, action, table_name, record_id, old_values, new_values, ip_address, user_agent, created_at) 
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW())",
            [
                $userId,
                $action,
                $tableName,
                $recordId,
                $oldValues ? json_encode($oldValues) : null,
                $newValues ? json_encode($newValues) : null,
                $_SERVER['REMOTE_ADDR'],
                $_SERVER['HTTP_USER_AGENT'] ?? ''
            ]
        );
        
    } catch (Exception $e) {
        error_log("Audit logging error: " . $e->getMessage());
    }
}
?> 