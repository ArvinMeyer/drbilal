<?php
/**
 * Authentication API Endpoint
 * Handles login, logout, token verification, and user management
 */

require_once '../config/database.php';

// Set content type
header('Content-Type: application/json');

// Handle CORS
if (ENABLE_CORS) {
    $origin = $_SERVER['HTTP_ORIGIN'] ?? '*';
    if (in_array('*', ALLOWED_ORIGINS) || in_array($origin, ALLOWED_ORIGINS)) {
        header('Access-Control-Allow-Origin: ' . $origin);
    }
    header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type, Authorization');
    header('Access-Control-Allow-Credentials: true');
}

// Handle preflight requests
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    exit;
}

// Get request method and action
$method = $_SERVER['REQUEST_METHOD'];
$action = $_GET['action'] ?? '';

try {
    switch ($method) {
        case 'POST':
            switch ($action) {
                case 'login':
                    handleLogin();
                    break;
                case 'logout':
                    handleLogout();
                    break;
                case 'refresh':
                    handleRefreshToken();
                    break;
                case 'change-password':
                    handleChangePassword();
                    break;
                default:
                    sendJsonResponse(['error' => true, 'message' => 'Invalid action'], 400);
            }
            break;
            
        case 'GET':
            switch ($action) {
                case 'verify':
                    handleVerifyToken();
                    break;
                case 'profile':
                    handleGetProfile();
                    break;
                default:
                    sendJsonResponse(['error' => true, 'message' => 'Invalid action'], 400);
            }
            break;
            
        default:
            sendJsonResponse(['error' => true, 'message' => 'Method not allowed'], 405);
    }
} catch (Exception $e) {
    if (DEBUG_MODE) {
        sendJsonResponse(['error' => true, 'message' => $e->getMessage(), 'trace' => $e->getTraceAsString()], 500);
    } else {
        sendJsonResponse(['error' => true, 'message' => 'Internal server error'], 500);
    }
}

/**
 * Handle user login
 */
function handleLogin() {
    $input = json_decode(file_get_contents('php://input'), true);
    
    if (!$input || !isset($input['username']) || !isset($input['password'])) {
        sendJsonResponse(['error' => true, 'message' => 'Username and password are required'], 400);
    }
    
    $username = sanitizeInput($input['username']);
    $password = $input['password'];
    
    // Check if login is blocked
    if (isLoginBlocked($username)) {
        sendJsonResponse([
            'error' => true, 
            'message' => 'Too many failed login attempts. Please try again later.',
            'blocked_until' => getBlockedUntil($username)
        ], 429);
    }
    
    $db = getDB();
    
    // Get user
    $stmt = $db->prepare("
        SELECT id, username, email, password, full_name, role, is_active, login_attempts, locked_until 
        FROM users 
        WHERE (username = ? OR email = ?) AND is_active = 1
    ");
    $stmt->execute([$username, $username]);
    $user = $stmt->fetch();
    
    if (!$user || !verifyPassword($password, $user['password'])) {
        logLoginAttempt($username, false);
        sendJsonResponse(['error' => true, 'message' => 'Invalid credentials'], 401);
    }
    
    // Reset login attempts on successful login
    $stmt = $db->prepare("
        UPDATE users 
        SET login_attempts = 0, locked_until = NULL, last_login = NOW() 
        WHERE id = ?
    ");
    $stmt->execute([$user['id']]);
    
    // Generate JWT token
    $token = generateJWTToken($user);
    
    // Log successful login
    logActivity($user['id'], 'LOGIN', 'Successful login');
    
    sendJsonResponse([
        'error' => false,
        'message' => 'Login successful',
        'data' => [
            'token' => $token,
            'user' => [
                'id' => $user['id'],
                'username' => $user['username'],
                'email' => $user['email'],
                'full_name' => $user['full_name'],
                'role' => $user['role']
            ]
        ]
    ]);
}

/**
 * Handle user logout
 */
function handleLogout() {
    $userId = getCurrentUserId();
    
    if ($userId) {
        logActivity($userId, 'LOGOUT', 'User logged out');
    }
    
    sendJsonResponse([
        'error' => false,
        'message' => 'Logout successful'
    ]);
}

/**
 * Handle token verification
 */
function handleVerifyToken() {
    $userId = getCurrentUserId();
    
    if (!$userId) {
        sendJsonResponse(['error' => true, 'message' => 'Invalid or expired token'], 401);
    }
    
    $db = getDB();
    $stmt = $db->prepare("
        SELECT id, username, email, full_name, role 
        FROM users 
        WHERE id = ? AND is_active = 1
    ");
    $stmt->execute([$userId]);
    $user = $stmt->fetch();
    
    if (!$user) {
        sendJsonResponse(['error' => true, 'message' => 'User not found'], 404);
    }
    
    sendJsonResponse([
        'error' => false,
        'message' => 'Token is valid',
        'data' => [
            'user' => $user
        ]
    ]);
}

/**
 * Handle get user profile
 */
function handleGetProfile() {
    $userId = getCurrentUserId();
    
    if (!$userId) {
        sendJsonResponse(['error' => true, 'message' => 'Unauthorized'], 401);
    }
    
    $db = getDB();
    $stmt = $db->prepare("
        SELECT id, username, email, full_name, role, last_login, created_at 
        FROM users 
        WHERE id = ? AND is_active = 1
    ");
    $stmt->execute([$userId]);
    $user = $stmt->fetch();
    
    if (!$user) {
        sendJsonResponse(['error' => true, 'message' => 'User not found'], 404);
    }
    
    sendJsonResponse([
        'error' => false,
        'message' => 'Profile retrieved successfully',
        'data' => [
            'user' => $user
        ]
    ]);
}

/**
 * Handle refresh token
 */
function handleRefreshToken() {
    $userId = getCurrentUserId();
    
    if (!$userId) {
        sendJsonResponse(['error' => true, 'message' => 'Invalid token'], 401);
    }
    
    $db = getDB();
    $stmt = $db->prepare("
        SELECT id, username, email, full_name, role 
        FROM users 
        WHERE id = ? AND is_active = 1
    ");
    $stmt->execute([$userId]);
    $user = $stmt->fetch();
    
    if (!$user) {
        sendJsonResponse(['error' => true, 'message' => 'User not found'], 404);
    }
    
    // Generate new token
    $token = generateJWTToken($user);
    
    sendJsonResponse([
        'error' => false,
        'message' => 'Token refreshed successfully',
        'data' => [
            'token' => $token,
            'user' => $user
        ]
    ]);
}

/**
 * Handle change password
 */
function handleChangePassword() {
    $userId = getCurrentUserId();
    
    if (!$userId) {
        sendJsonResponse(['error' => true, 'message' => 'Unauthorized'], 401);
    }
    
    $input = json_decode(file_get_contents('php://input'), true);
    
    if (!$input || !isset($input['current_password']) || !isset($input['new_password'])) {
        sendJsonResponse(['error' => true, 'message' => 'Current password and new password are required'], 400);
    }
    
    $currentPassword = $input['current_password'];
    $newPassword = $input['new_password'];
    
    if (strlen($newPassword) < 6) {
        sendJsonResponse(['error' => true, 'message' => 'New password must be at least 6 characters'], 400);
    }
    
    $db = getDB();
    
    // Verify current password
    $stmt = $db->prepare("SELECT password FROM users WHERE id = ?");
    $stmt->execute([$userId]);
    $user = $stmt->fetch();
    
    if (!$user || !verifyPassword($currentPassword, $user['password'])) {
        sendJsonResponse(['error' => true, 'message' => 'Current password is incorrect'], 400);
    }
    
    // Update password
    $hashedPassword = hashPassword($newPassword);
    $stmt = $db->prepare("UPDATE users SET password = ? WHERE id = ?");
    $stmt->execute([$hashedPassword, $userId]);
    
    logActivity($userId, 'PASSWORD_CHANGE', 'Password changed successfully');
    
    sendJsonResponse([
        'error' => false,
        'message' => 'Password changed successfully'
    ]);
}

/**
 * Check if login is blocked due to too many attempts
 */
function isLoginBlocked($username) {
    $db = getDB();
    $stmt = $db->prepare("
        SELECT login_attempts, locked_until 
        FROM users 
        WHERE username = ? OR email = ?
    ");
    $stmt->execute([$username, $username]);
    $user = $stmt->fetch();
    
    if (!$user) {
        return false;
    }
    
    // Check if user is currently locked
    if ($user['locked_until'] && strtotime($user['locked_until']) > time()) {
        return true;
    }
    
    return false;
}

/**
 * Get blocked until timestamp
 */
function getBlockedUntil($username) {
    $db = getDB();
    $stmt = $db->prepare("
        SELECT locked_until 
        FROM users 
        WHERE username = ? OR email = ?
    ");
    $stmt->execute([$username, $username]);
    $user = $stmt->fetch();
    
    return $user ? $user['locked_until'] : null;
}

/**
 * Log login attempt
 */
function logLoginAttempt($username, $success) {
    $db = getDB();
    
    if ($success) {
        return;
    }
    
    // Increment failed attempts
    $stmt = $db->prepare("
        UPDATE users 
        SET login_attempts = login_attempts + 1,
            locked_until = CASE 
                WHEN login_attempts + 1 >= ? THEN DATE_ADD(NOW(), INTERVAL ? SECOND)
                ELSE locked_until
            END
        WHERE username = ? OR email = ?
    ");
    $stmt->execute([MAX_LOGIN_ATTEMPTS, LOGIN_LOCKOUT_TIME, $username, $username]);
}

/**
 * Generate JWT token
 */
function generateJWTToken($user) {
    $header = json_encode(['typ' => 'JWT', 'alg' => 'HS256']);
    $payload = json_encode([
        'user_id' => $user['id'],
        'username' => $user['username'],
        'role' => $user['role'],
        'iat' => time(),
        'exp' => time() + SESSION_LIFETIME
    ]);
    
    $headerEncoded = str_replace(['+', '/', '='], ['-', '_', ''], base64_encode($header));
    $payloadEncoded = str_replace(['+', '/', '='], ['-', '_', ''], base64_encode($payload));
    
    $signature = hash_hmac('sha256', $headerEncoded . "." . $payloadEncoded, JWT_SECRET, true);
    $signatureEncoded = str_replace(['+', '/', '='], ['-', '_', ''], base64_encode($signature));
    
    return $headerEncoded . "." . $payloadEncoded . "." . $signatureEncoded;
}

/**
 * Get current user ID from JWT token
 */
function getCurrentUserId() {
    $headers = getallheaders();
    $authHeader = $headers['Authorization'] ?? $headers['authorization'] ?? '';
    
    if (strpos($authHeader, 'Bearer ') !== 0) {
        return null;
    }
    
    $token = substr($authHeader, 7);
    return verifyJWTToken($token);
}

/**
 * Verify JWT token and return user ID
 */
function verifyJWTToken($token) {
    $parts = explode('.', $token);
    if (count($parts) !== 3) {
        return null;
    }
    
    [$headerEncoded, $payloadEncoded, $signatureEncoded] = $parts;
    
    // Verify signature
    $signature = base64_decode(str_replace(['-', '_'], ['+', '/'], $signatureEncoded));
    $expectedSignature = hash_hmac('sha256', $headerEncoded . "." . $payloadEncoded, JWT_SECRET, true);
    
    if (!hash_equals($signature, $expectedSignature)) {
        return null;
    }
    
    // Decode payload
    $payload = json_decode(base64_decode(str_replace(['-', '_'], ['+', '/'], $payloadEncoded)), true);
    
    // Check expiration
    if (!$payload || $payload['exp'] < time()) {
        return null;
    }
    
    return $payload['user_id'];
}

?> 