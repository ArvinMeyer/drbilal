<?php
/**
 * Database Configuration for Medical Pricing System
 * For Hostinger deployment - DRBILALDB
 */

// Prevent direct access
if (!defined('APP_ROOT')) {
    define('APP_ROOT', dirname(__DIR__));
}

// Database Configuration for Hostinger
define('DB_HOST', 'localhost');
define('DB_NAME', 'u283524470_DRBILALDB'); // ✅ Correct database name
define('DB_USER', 'u283524470_admin'); // Your actual database username
define('DB_PASS', 'your_actual_password_here'); // Your actual database password
define('DB_CHARSET', 'utf8mb4');

// Security Configuration
define('JWT_SECRET', 'medical-pricing-system-jwt-secret-key-2024-hostinger');
define('SESSION_LIFETIME', 3600); // 1 hour
define('MAX_LOGIN_ATTEMPTS', 5);
define('LOGIN_LOCKOUT_TIME', 900); // 15 minutes

// Application Configuration
define('APP_NAME', 'Medical Pricing System');
define('APP_VERSION', '1.0.0');
define('DEFAULT_TIMEZONE', 'Asia/Beirut');
define('DEFAULT_EXCHANGE_RATE', 1500);

// Security Headers
define('ENABLE_CORS', true);
define('ALLOWED_ORIGINS', ['*']); // Change to your domain in production

// File Upload Configuration
define('MAX_FILE_SIZE', 5242880); // 5MB
define('UPLOAD_PATH', APP_ROOT . '/uploads/');

// Error Reporting (disable in production)
define('DEBUG_MODE', false); // Set to false in production
define('LOG_ERRORS', true);
define('ERROR_LOG_PATH', APP_ROOT . '/logs/');

// Set timezone
date_default_timezone_set(DEFAULT_TIMEZONE);

// Error reporting based on debug mode
if (DEBUG_MODE) {
    error_reporting(E_ALL);
    ini_set('display_errors', 1);
} else {
    error_reporting(0);
    ini_set('display_errors', 0);
    ini_set('log_errors', 1);
    ini_set('error_log', ERROR_LOG_PATH . 'php_errors.log');
}

/**
 * Database Connection Class
 */
class Database {
    private static $instance = null;
    private $connection = null;
    
    private function __construct() {
        try {
            $dsn = "mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=" . DB_CHARSET;
            $options = [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
                PDO::MYSQL_ATTR_INIT_COMMAND => "SET NAMES " . DB_CHARSET,
                PDO::ATTR_PERSISTENT => false
            ];
            
            $this->connection = new PDO($dsn, DB_USER, DB_PASS, $options);
            
        } catch (PDOException $e) {
            $this->logError('Database connection failed: ' . $e->getMessage());
            if (DEBUG_MODE) {
                die('Database connection failed: ' . $e->getMessage());
            } else {
                die('Database connection failed. Please try again later.');
            }
        }
    }
    
    public static function getInstance() {
        if (self::$instance === null) {
            self::$instance = new Database();
        }
        return self::$instance;
    }
    
    public function getConnection() {
        return $this->connection;
    }
    
    private function logError($message) {
        if (LOG_ERRORS) {
            $logDir = ERROR_LOG_PATH;
            if (!is_dir($logDir)) {
                mkdir($logDir, 0755, true);
            }
            error_log(date('Y-m-d H:i:s') . " - " . $message . PHP_EOL, 3, $logDir . 'database.log');
        }
    }
    
    // Prevent cloning
    private function __clone() {}
    
    // Prevent unserialization
    public function __wakeup() {
        throw new Exception("Cannot unserialize singleton");
    }
}

/**
 * Utility Functions
 */
function getDB() {
    return Database::getInstance()->getConnection();
}

function sanitizeInput($data) {
    if (is_array($data)) {
        return array_map('sanitizeInput', $data);
    }
    return htmlspecialchars(trim($data), ENT_QUOTES, 'UTF-8');
}

function validateEmail($email) {
    return filter_var($email, FILTER_VALIDATE_EMAIL);
}

function generateToken($length = 32) {
    return bin2hex(random_bytes($length));
}

function hashPassword($password) {
    return password_hash($password, PASSWORD_BCRYPT, ['cost' => 12]);
}

function verifyPassword($password, $hash) {
    return password_verify($password, $hash);
}

function logActivity($userId, $action, $details = null) {
    try {
        $db = getDB();
        $stmt = $db->prepare("
            INSERT INTO audit_logs (user_id, action, table_name, ip_address, user_agent, created_at) 
            VALUES (?, ?, ?, ?, ?, NOW())
        ");
        $stmt->execute([
            $userId,
            $action,
            $details,
            $_SERVER['REMOTE_ADDR'] ?? 'unknown',
            $_SERVER['HTTP_USER_AGENT'] ?? 'unknown'
        ]);
    } catch (Exception $e) {
        error_log('Failed to log activity: ' . $e->getMessage());
    }
}

function sendJsonResponse($data, $statusCode = 200) {
    http_response_code($statusCode);
    header('Content-Type: application/json');
    
    if (ENABLE_CORS) {
        $origin = $_SERVER['HTTP_ORIGIN'] ?? '*';
        if (in_array('*', ALLOWED_ORIGINS) || in_array($origin, ALLOWED_ORIGINS)) {
            header('Access-Control-Allow-Origin: ' . $origin);
        }
        header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
        header('Access-Control-Allow-Headers: Content-Type, Authorization');
        header('Access-Control-Allow-Credentials: true');
    }
    
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

function getSystemSetting($key, $default = null) {
    try {
        $db = getDB();
        $stmt = $db->prepare("SELECT setting_value FROM system_settings WHERE setting_key = ?");
        $stmt->execute([$key]);
        $result = $stmt->fetch();
        return $result ? $result['setting_value'] : $default;
    } catch (Exception $e) {
        return $default;
    }
}

function setSystemSetting($key, $value, $description = null) {
    try {
        $db = getDB();
        $stmt = $db->prepare("
            INSERT INTO system_settings (setting_key, setting_value, description) 
            VALUES (?, ?, ?) 
            ON DUPLICATE KEY UPDATE 
            setting_value = VALUES(setting_value),
            description = COALESCE(VALUES(description), description)
        ");
        return $stmt->execute([$key, $value, $description]);
    } catch (Exception $e) {
        return false;
    }
}

// Handle CORS preflight requests
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS' && ENABLE_CORS) {
    $origin = $_SERVER['HTTP_ORIGIN'] ?? '*';
    if (in_array('*', ALLOWED_ORIGINS) || in_array($origin, ALLOWED_ORIGINS)) {
        header('Access-Control-Allow-Origin: ' . $origin);
    }
    header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type, Authorization');
    header('Access-Control-Allow-Credentials: true');
    header('Access-Control-Max-Age: 86400');
    exit;
}

// Create necessary directories
$directories = [ERROR_LOG_PATH, UPLOAD_PATH];
foreach ($directories as $dir) {
    if (!is_dir($dir)) {
        mkdir($dir, 0755, true);
    }
}

?> 