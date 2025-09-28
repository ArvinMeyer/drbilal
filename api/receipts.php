<?php
/**
 * Receipts API Endpoint
 * Handles receipt CRUD operations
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
$receiptId = $_GET['id'] ?? null;

try {
    switch ($method) {
        case 'GET':
            if ($receiptId) {
                getReceipt($receiptId);
            } else {
                getAllReceipts();
            }
            break;
            
        case 'POST':
            createReceipt($userId);
            break;
            
        case 'PUT':
            if (!$receiptId) {
                sendJsonResponse(['error' => true, 'message' => 'Receipt ID is required'], 400);
            }
            updateReceipt($receiptId, $userId);
            break;
            
        case 'DELETE':
            if (!$receiptId) {
                sendJsonResponse(['error' => true, 'message' => 'Receipt ID is required'], 400);
            }
            deleteReceipt($receiptId, $userId);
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
 * Get all receipts with filtering and pagination
 */
function getAllReceipts() {
    $db = getDB();
    
    // Get query parameters
    $search = $_GET['search'] ?? '';
    $status = $_GET['status'] ?? '';
    $method = $_GET['payment_method'] ?? '';
    $dateFrom = $_GET['date_from'] ?? '';
    $dateTo = $_GET['date_to'] ?? '';
    $limit = (int)($_GET['limit'] ?? 20);
    $offset = (int)($_GET['offset'] ?? 0);
    $sortBy = $_GET['sort_by'] ?? 'created_at';
    $sortOrder = $_GET['sort_order'] ?? 'DESC';
    
    // Build WHERE clause
    $whereConditions = [];
    $params = [];
    
    if (!empty($search)) {
        $whereConditions[] = "(r.receipt_number LIKE ? OR c.name LIKE ?)";
        $searchTerm = "%$search%";
        $params[] = $searchTerm;
        $params[] = $searchTerm;
    }
    
    if (!empty($status)) {
        $whereConditions[] = "r.payment_status = ?";
        $params[] = $status;
    }
    
    if (!empty($method)) {
        $whereConditions[] = "r.payment_method = ?";
        $params[] = $method;
    }
    
    if (!empty($dateFrom)) {
        $whereConditions[] = "DATE(r.created_at) >= ?";
        $params[] = $dateFrom;
    }
    
    if (!empty($dateTo)) {
        $whereConditions[] = "DATE(r.created_at) <= ?";
        $params[] = $dateTo;
    }
    
    $whereClause = !empty($whereConditions) ? 'WHERE ' . implode(' AND ', $whereConditions) : '';
    
    // Validate sort parameters
    $validSortFields = ['receipt_number', 'customer_name', 'total_usd', 'payment_status', 'created_at'];
    if (!in_array($sortBy, $validSortFields)) {
        $sortBy = 'created_at';
    }
    
    if (!in_array(strtoupper($sortOrder), ['ASC', 'DESC'])) {
        $sortOrder = 'DESC';
    }
    
    // Get total count
    $countQuery = "
        SELECT COUNT(*) as total 
        FROM receipts r
        LEFT JOIN customers c ON r.customer_id = c.id
        $whereClause
    ";
    $countStmt = $db->prepare($countQuery);
    $countStmt->execute($params);
    $totalCount = $countStmt->fetch()['total'];
    
    // Get receipts
    $query = "
        SELECT r.*, c.name as customer_name, c.phone as customer_phone,
               u.username as created_by_username,
               (SELECT COUNT(*) FROM receipt_items WHERE receipt_id = r.id) as item_count
        FROM receipts r
        LEFT JOIN customers c ON r.customer_id = c.id
        LEFT JOIN users u ON r.created_by = u.id
        $whereClause
        ORDER BY " . ($sortBy === 'customer_name' ? 'c.name' : "r.$sortBy") . " $sortOrder
        LIMIT ? OFFSET ?
    ";
    
    $stmt = $db->prepare($query);
    $stmt->execute([...$params, $limit, $offset]);
    $receipts = $stmt->fetchAll();
    
    sendJsonResponse([
        'error' => false,
        'message' => 'Receipts retrieved successfully',
        'data' => [
            'receipts' => $receipts,
            'total' => $totalCount,
            'limit' => $limit,
            'offset' => $offset
        ]
    ]);
}

/**
 * Get single receipt with items
 */
function getReceipt($receiptId) {
    $db = getDB();
    
    // Get receipt details
    $stmt = $db->prepare("
        SELECT r.*, c.name as customer_name, c.phone as customer_phone,
               c.email as customer_email, c.address as customer_address,
               c.insurance_provider, c.insurance_degree, c.weight, c.height,
               c.blood_type, c.comments as customer_comments,
               u.username as created_by_username
        FROM receipts r
        LEFT JOIN customers c ON r.customer_id = c.id
        LEFT JOIN users u ON r.created_by = u.id
        WHERE r.id = ?
    ");
    $stmt->execute([$receiptId]);
    $receipt = $stmt->fetch();
    
    if (!$receipt) {
        sendJsonResponse(['error' => true, 'message' => 'Receipt not found'], 404);
    }
    
    // Get receipt items
    $stmt = $db->prepare("
        SELECT ri.*, t.name as test_name, t.description as test_description
        FROM receipt_items ri
        LEFT JOIN medical_tests t ON ri.test_id = t.id
        WHERE ri.receipt_id = ?
        ORDER BY ri.id
    ");
    $stmt->execute([$receiptId]);
    $items = $stmt->fetchAll();
    
    $receipt['items'] = $items;
    
    sendJsonResponse([
        'error' => false,
        'message' => 'Receipt retrieved successfully',
        'data' => ['receipt' => $receipt]
    ]);
}

/**
 * Create new receipt
 */
function createReceipt($userId) {
    $input = json_decode(file_get_contents('php://input'), true);
    
    if (!$input || !isset($input['customer_id']) || !isset($input['items']) || empty($input['items'])) {
        sendJsonResponse(['error' => true, 'message' => 'Customer ID and items are required'], 400);
    }
    
    $data = sanitizeInput($input);
    
    $db = getDB();
    
    try {
        $db->beginTransaction();
        
        // Generate receipt number
        $receiptPrefix = getSystemSetting('receipt_prefix', 'RCP');
        $receiptNumber = generateReceiptNumber($db, $receiptPrefix);
        
        // Get exchange rate
        $exchangeRate = (float)getSystemSetting('exchange_rate', DEFAULT_EXCHANGE_RATE);
        
        // Calculate totals
        $totalUSD = 0;
        foreach ($data['items'] as $item) {
            $totalUSD += $item['unit_price_usd'] * $item['quantity'];
        }
        $totalLBP = $totalUSD * $exchangeRate;
        
        // Create receipt
        $stmt = $db->prepare("
            INSERT INTO receipts (
                receipt_number, customer_id, total_usd, total_lbp, exchange_rate,
                payment_method, payment_status, notes, created_by, created_at
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
        ");
        
        $stmt->execute([
            $receiptNumber,
            $data['customer_id'],
            $totalUSD,
            $totalLBP,
            $exchangeRate,
            $data['payment_method'] ?? 'cash',
            $data['payment_status'] ?? 'pending',
            $data['notes'] ?? null,
            $userId
        ]);
        
        $receiptId = $db->lastInsertId();
        
        // Add receipt items
        $itemStmt = $db->prepare("
            INSERT INTO receipt_items (
                receipt_id, test_id, test_name, quantity, 
                unit_price_usd, unit_price_lbp, total_price_usd, total_price_lbp
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?)
        ");
        
        foreach ($data['items'] as $item) {
            $unitPriceLBP = $item['unit_price_usd'] * $exchangeRate;
            $totalPriceUSD = $item['unit_price_usd'] * $item['quantity'];
            $totalPriceLBP = $totalPriceUSD * $exchangeRate;
            
            $itemStmt->execute([
                $receiptId,
                $item['test_id'],
                $item['test_name'],
                $item['quantity'],
                $item['unit_price_usd'],
                $unitPriceLBP,
                $totalPriceUSD,
                $totalPriceLBP
            ]);
        }
        
        $db->commit();
        
        // Log activity
        logActivity($userId, 'CREATE_RECEIPT', "Created receipt: $receiptNumber");
        
        // Get the created receipt
        $stmt = $db->prepare("
            SELECT r.*, c.name as customer_name
            FROM receipts r
            LEFT JOIN customers c ON r.customer_id = c.id
            WHERE r.id = ?
        ");
        $stmt->execute([$receiptId]);
        $receipt = $stmt->fetch();
        
        sendJsonResponse([
            'error' => false,
            'message' => 'Receipt created successfully',
            'data' => ['receipt' => $receipt]
        ], 201);
        
    } catch (Exception $e) {
        $db->rollback();
        throw $e;
    }
}

/**
 * Update receipt
 */
function updateReceipt($receiptId, $userId) {
    $input = json_decode(file_get_contents('php://input'), true);
    
    if (!$input) {
        sendJsonResponse(['error' => true, 'message' => 'Invalid input data'], 400);
    }
    
    $db = getDB();
    
    // Check if receipt exists
    $stmt = $db->prepare("SELECT * FROM receipts WHERE id = ?");
    $stmt->execute([$receiptId]);
    $existingReceipt = $stmt->fetch();
    
    if (!$existingReceipt) {
        sendJsonResponse(['error' => true, 'message' => 'Receipt not found'], 404);
    }
    
    $data = sanitizeInput($input);
    
    try {
        $db->beginTransaction();
        
        // Update receipt
        $stmt = $db->prepare("
            UPDATE receipts SET 
                payment_method = COALESCE(?, payment_method),
                payment_status = COALESCE(?, payment_status),
                notes = COALESCE(?, notes),
                updated_at = NOW()
            WHERE id = ?
        ");
        
        $stmt->execute([
            $data['payment_method'] ?? null,
            $data['payment_status'] ?? null,
            $data['notes'] ?? null,
            $receiptId
        ]);
        
        // If items are provided, update them
        if (isset($data['items']) && is_array($data['items'])) {
            // Delete existing items
            $stmt = $db->prepare("DELETE FROM receipt_items WHERE receipt_id = ?");
            $stmt->execute([$receiptId]);
            
            // Get exchange rate
            $exchangeRate = (float)getSystemSetting('exchange_rate', DEFAULT_EXCHANGE_RATE);
            
            // Calculate new totals
            $totalUSD = 0;
            foreach ($data['items'] as $item) {
                $totalUSD += $item['unit_price_usd'] * $item['quantity'];
            }
            $totalLBP = $totalUSD * $exchangeRate;
            
            // Update totals
            $stmt = $db->prepare("
                UPDATE receipts SET total_usd = ?, total_lbp = ?, exchange_rate = ? WHERE id = ?
            ");
            $stmt->execute([$totalUSD, $totalLBP, $exchangeRate, $receiptId]);
            
            // Add new items
            $itemStmt = $db->prepare("
                INSERT INTO receipt_items (
                    receipt_id, test_id, test_name, quantity, 
                    unit_price_usd, unit_price_lbp, total_price_usd, total_price_lbp
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?)
            ");
            
            foreach ($data['items'] as $item) {
                $unitPriceLBP = $item['unit_price_usd'] * $exchangeRate;
                $totalPriceUSD = $item['unit_price_usd'] * $item['quantity'];
                $totalPriceLBP = $totalPriceUSD * $exchangeRate;
                
                $itemStmt->execute([
                    $receiptId,
                    $item['test_id'],
                    $item['test_name'],
                    $item['quantity'],
                    $item['unit_price_usd'],
                    $unitPriceLBP,
                    $totalPriceUSD,
                    $totalPriceLBP
                ]);
            }
        }
        
        $db->commit();
        
        // Log activity
        logActivity($userId, 'UPDATE_RECEIPT', "Updated receipt ID: $receiptId");
        
        sendJsonResponse([
            'error' => false,
            'message' => 'Receipt updated successfully'
        ]);
        
    } catch (Exception $e) {
        $db->rollback();
        throw $e;
    }
}

/**
 * Delete receipt
 */
function deleteReceipt($receiptId, $userId) {
    $db = getDB();
    
    // Check if receipt exists
    $stmt = $db->prepare("SELECT receipt_number FROM receipts WHERE id = ?");
    $stmt->execute([$receiptId]);
    $receipt = $stmt->fetch();
    
    if (!$receipt) {
        sendJsonResponse(['error' => true, 'message' => 'Receipt not found'], 404);
    }
    
    try {
        $db->beginTransaction();
        
        // Delete receipt items first
        $stmt = $db->prepare("DELETE FROM receipt_items WHERE receipt_id = ?");
        $stmt->execute([$receiptId]);
        
        // Delete receipt
        $stmt = $db->prepare("DELETE FROM receipts WHERE id = ?");
        $stmt->execute([$receiptId]);
        
        $db->commit();
        
        // Log activity
        logActivity($userId, 'DELETE_RECEIPT', "Deleted receipt: {$receipt['receipt_number']}");
        
        sendJsonResponse([
            'error' => false,
            'message' => 'Receipt deleted successfully'
        ]);
        
    } catch (Exception $e) {
        $db->rollback();
        throw $e;
    }
}

/**
 * Generate unique receipt number
 */
function generateReceiptNumber($db, $prefix) {
    $year = date('Y');
    $month = date('m');
    
    // Get the last receipt number for this month
    $stmt = $db->prepare("
        SELECT receipt_number 
        FROM receipts 
        WHERE receipt_number LIKE ? 
        ORDER BY id DESC 
        LIMIT 1
    ");
    $stmt->execute(["$prefix-$year$month-%"]);
    $lastReceipt = $stmt->fetch();
    
    $sequence = 1;
    if ($lastReceipt) {
        // Extract sequence number from last receipt
        $parts = explode('-', $lastReceipt['receipt_number']);
        if (count($parts) === 3) {
            $sequence = (int)$parts[2] + 1;
        }
    }
    
    return sprintf('%s-%s%s-%04d', $prefix, $year, $month, $sequence);
}

/**
 * Authentication helper functions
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

function verifyJWTToken($token) {
    $parts = explode('.', $token);
    if (count($parts) !== 3) {
        return null;
    }
    
    [$headerEncoded, $payloadEncoded, $signatureEncoded] = $parts;
    
    $signature = base64_decode(str_replace(['-', '_'], ['+', '/'], $signatureEncoded));
    $expectedSignature = hash_hmac('sha256', $headerEncoded . "." . $payloadEncoded, JWT_SECRET, true);
    
    if (!hash_equals($signature, $expectedSignature)) {
        return null;
    }
    
    $payload = json_decode(base64_decode(str_replace(['-', '_'], ['+', '/'], $payloadEncoded)), true);
    
    if (!$payload || $payload['exp'] < time()) {
        return null;
    }
    
    return $payload['user_id'];
}

?> 