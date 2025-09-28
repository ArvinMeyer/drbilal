<?php
/**
 * Customers API Endpoint
 * Handles customer CRUD operations
 */

require_once '../config/database.php';

// Set content type and handle CORS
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

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    exit;
}

// Authentication check
$userId = getCurrentUserId();
if (!$userId) {
    sendJsonResponse(['error' => true, 'message' => 'Authentication required'], 401);
}

$method = $_SERVER['REQUEST_METHOD'];
$action = $_GET['action'] ?? '';
$customerId = $_GET['id'] ?? null;

try {
    switch ($method) {
        case 'GET':
            if ($customerId) {
                getCustomer($customerId);
            } else {
                getAllCustomers();
            }
            break;
            
        case 'POST':
            createCustomer($userId);
            break;
            
        case 'PUT':
            if (!$customerId) {
                sendJsonResponse(['error' => true, 'message' => 'Customer ID is required'], 400);
            }
            updateCustomer($customerId, $userId);
            break;
            
        case 'DELETE':
            if (!$customerId) {
                sendJsonResponse(['error' => true, 'message' => 'Customer ID is required'], 400);
            }
            deleteCustomer($customerId, $userId);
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
 * Get all customers
 */
function getAllCustomers() {
    $db = getDB();
    
    $search = $_GET['search'] ?? '';
    $limit = (int)($_GET['limit'] ?? 50);
    $offset = (int)($_GET['offset'] ?? 0);
    
    $whereClause = '';
    $params = [];
    
    if (!empty($search)) {
        $whereClause = "WHERE name LIKE ? OR phone LIKE ? OR email LIKE ?";
        $searchTerm = "%$search%";
        $params = [$searchTerm, $searchTerm, $searchTerm];
    }
    
    // Get total count
    $countStmt = $db->prepare("SELECT COUNT(*) as total FROM customers $whereClause");
    $countStmt->execute($params);
    $totalCount = $countStmt->fetch()['total'];
    
    // Get customers
    $stmt = $db->prepare("
        SELECT * FROM customers 
        $whereClause 
        ORDER BY created_at DESC 
        LIMIT ? OFFSET ?
    ");
    $stmt->execute([...$params, $limit, $offset]);
    $customers = $stmt->fetchAll();
    
    sendJsonResponse([
        'error' => false,
        'message' => 'Customers retrieved successfully',
        'data' => [
            'customers' => $customers,
            'total' => $totalCount,
            'limit' => $limit,
            'offset' => $offset
        ]
    ]);
}

/**
 * Get single customer
 */
function getCustomer($customerId) {
    $db = getDB();
    
    $stmt = $db->prepare("SELECT * FROM customers WHERE id = ?");
    $stmt->execute([$customerId]);
    $customer = $stmt->fetch();
    
    if (!$customer) {
        sendJsonResponse(['error' => true, 'message' => 'Customer not found'], 404);
    }
    
    sendJsonResponse([
        'error' => false,
        'message' => 'Customer retrieved successfully',
        'data' => ['customer' => $customer]
    ]);
}

/**
 * Create new customer
 */
function createCustomer($userId) {
    $input = json_decode(file_get_contents('php://input'), true);
    
    if (!$input || !isset($input['name'])) {
        sendJsonResponse(['error' => true, 'message' => 'Customer name is required'], 400);
    }
    
    $data = sanitizeInput($input);
    
    // Validate email if provided
    if (!empty($data['email']) && !validateEmail($data['email'])) {
        sendJsonResponse(['error' => true, 'message' => 'Invalid email format'], 400);
    }
    
    // Validate blood type if provided
    $validBloodTypes = ['A+', 'A-', 'B+', 'B-', 'AB+', 'AB-', 'O+', 'O-'];
    if (!empty($data['blood_type']) && !in_array($data['blood_type'], $validBloodTypes)) {
        sendJsonResponse(['error' => true, 'message' => 'Invalid blood type'], 400);
    }
    
    $db = getDB();
    
    try {
        $stmt = $db->prepare("
            INSERT INTO customers (
                name, phone, email, address, insurance_provider, insurance_degree, 
                weight, height, blood_type, comments, created_at
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
        ");
        
        $stmt->execute([
            $data['name'],
            $data['phone'] ?? null,
            $data['email'] ?? null,
            $data['address'] ?? null,
            $data['insurance_provider'] ?? null,
            $data['insurance_degree'] ?? null,
            $data['weight'] ?? null,
            $data['height'] ?? null,
            $data['blood_type'] ?? null,
            $data['comments'] ?? null
        ]);
        
        $customerId = $db->lastInsertId();
        
        // Log activity
        logActivity($userId, 'CREATE_CUSTOMER', "Created customer: {$data['name']}");
        
        // Get the created customer
        $stmt = $db->prepare("SELECT * FROM customers WHERE id = ?");
        $stmt->execute([$customerId]);
        $customer = $stmt->fetch();
        
        sendJsonResponse([
            'error' => false,
            'message' => 'Customer created successfully',
            'data' => ['customer' => $customer]
        ], 201);
        
    } catch (PDOException $e) {
        if ($e->getCode() == 23000) { // Duplicate entry
            sendJsonResponse(['error' => true, 'message' => 'Customer with this email already exists'], 409);
        }
        throw $e;
    }
}

/**
 * Update customer
 */
function updateCustomer($customerId, $userId) {
    $input = json_decode(file_get_contents('php://input'), true);
    
    if (!$input) {
        sendJsonResponse(['error' => true, 'message' => 'Invalid input data'], 400);
    }
    
    $db = getDB();
    
    // Check if customer exists
    $stmt = $db->prepare("SELECT * FROM customers WHERE id = ?");
    $stmt->execute([$customerId]);
    $existingCustomer = $stmt->fetch();
    
    if (!$existingCustomer) {
        sendJsonResponse(['error' => true, 'message' => 'Customer not found'], 404);
    }
    
    $data = sanitizeInput($input);
    
    // Validate email if provided
    if (!empty($data['email']) && !validateEmail($data['email'])) {
        sendJsonResponse(['error' => true, 'message' => 'Invalid email format'], 400);
    }
    
    // Validate blood type if provided
    $validBloodTypes = ['A+', 'A-', 'B+', 'B-', 'AB+', 'AB-', 'O+', 'O-'];
    if (!empty($data['blood_type']) && !in_array($data['blood_type'], $validBloodTypes)) {
        sendJsonResponse(['error' => true, 'message' => 'Invalid blood type'], 400);
    }
    
    try {
        $stmt = $db->prepare("
            UPDATE customers SET 
                name = ?, phone = ?, email = ?, address = ?, insurance_provider = ?, 
                insurance_degree = ?, weight = ?, height = ?, blood_type = ?, 
                comments = ?, updated_at = NOW()
            WHERE id = ?
        ");
        
        $stmt->execute([
            $data['name'] ?? $existingCustomer['name'],
            $data['phone'] ?? $existingCustomer['phone'],
            $data['email'] ?? $existingCustomer['email'],
            $data['address'] ?? $existingCustomer['address'],
            $data['insurance_provider'] ?? $existingCustomer['insurance_provider'],
            $data['insurance_degree'] ?? $existingCustomer['insurance_degree'],
            $data['weight'] ?? $existingCustomer['weight'],
            $data['height'] ?? $existingCustomer['height'],
            $data['blood_type'] ?? $existingCustomer['blood_type'],
            $data['comments'] ?? $existingCustomer['comments'],
            $customerId
        ]);
        
        // Log activity
        logActivity($userId, 'UPDATE_CUSTOMER', "Updated customer: {$data['name']}");
        
        // Get updated customer
        $stmt = $db->prepare("SELECT * FROM customers WHERE id = ?");
        $stmt->execute([$customerId]);
        $customer = $stmt->fetch();
        
        sendJsonResponse([
            'error' => false,
            'message' => 'Customer updated successfully',
            'data' => ['customer' => $customer]
        ]);
        
    } catch (PDOException $e) {
        if ($e->getCode() == 23000) { // Duplicate entry
            sendJsonResponse(['error' => true, 'message' => 'Customer with this email already exists'], 409);
        }
        throw $e;
    }
}

/**
 * Delete customer
 */
function deleteCustomer($customerId, $userId) {
    $db = getDB();
    
    // Check if customer exists
    $stmt = $db->prepare("SELECT name FROM customers WHERE id = ?");
    $stmt->execute([$customerId]);
    $customer = $stmt->fetch();
    
    if (!$customer) {
        sendJsonResponse(['error' => true, 'message' => 'Customer not found'], 404);
    }
    
    // Check if customer has receipts
    $stmt = $db->prepare("SELECT COUNT(*) as count FROM receipts WHERE customer_id = ?");
    $stmt->execute([$customerId]);
    $receiptCount = $stmt->fetch()['count'];
    
    if ($receiptCount > 0) {
        sendJsonResponse([
            'error' => true, 
            'message' => 'Cannot delete customer with existing receipts. Please delete receipts first.'
        ], 409);
    }
    
    // Delete customer
    $stmt = $db->prepare("DELETE FROM customers WHERE id = ?");
    $stmt->execute([$customerId]);
    
    // Log activity
    logActivity($userId, 'DELETE_CUSTOMER', "Deleted customer: {$customer['name']}");
    
    sendJsonResponse([
        'error' => false,
        'message' => 'Customer deleted successfully'
    ]);
}

/**
 * Get current user ID from JWT token (same as auth.php)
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
 * Verify JWT token and return user ID (same as auth.php)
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