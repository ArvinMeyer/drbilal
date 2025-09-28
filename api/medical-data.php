<?php
/**
 * Medical Data API Endpoint
 * Handles medical tests, categories, providers, subcategories, and pricing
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
$id = $_GET['id'] ?? null;

try {
    switch ($action) {
        // Categories
        case 'categories':
            handleCategories($method, $id, $userId);
            break;
            
        // Medical Tests
        case 'tests':
            handleMedicalTests($method, $id, $userId);
            break;
            
        // Insurance Providers
        case 'providers':
            handleProviders($method, $id, $userId);
            break;
            
        // Provider Subcategories
        case 'subcategories':
            handleSubcategories($method, $id, $userId);
            break;
            
        // Degrees
        case 'degrees':
            handleDegrees($method, $id, $userId);
            break;
            
        // Pricing
        case 'pricing':
            handlePricing($method, $id, $userId);
            break;
            
        // Get all data for frontend
        case 'all-data':
            getAllMedicalData();
            break;
            
        // System settings
        case 'settings':
            handleSettings($method, $userId);
            break;
            
        default:
            sendJsonResponse(['error' => true, 'message' => 'Invalid action'], 400);
    }
} catch (Exception $e) {
    if (DEBUG_MODE) {
        sendJsonResponse(['error' => true, 'message' => $e->getMessage(), 'trace' => $e->getTraceAsString()], 500);
    } else {
        sendJsonResponse(['error' => true, 'message' => 'Internal server error'], 500);
    }
}

/**
 * Handle categories operations
 */
function handleCategories($method, $id, $userId) {
    $db = getDB();
    
    switch ($method) {
        case 'GET':
            if ($id) {
                $stmt = $db->prepare("SELECT * FROM categories WHERE id = ?");
                $stmt->execute([$id]);
                $category = $stmt->fetch();
                
                if (!$category) {
                    sendJsonResponse(['error' => true, 'message' => 'Category not found'], 404);
                }
                
                sendJsonResponse([
                    'error' => false,
                    'message' => 'Category retrieved successfully',
                    'data' => ['category' => $category]
                ]);
            } else {
                $type = $_GET['type'] ?? null;
                $whereClause = $type ? "WHERE type = ?" : "";
                $params = $type ? [$type] : [];
                
                $stmt = $db->prepare("SELECT * FROM categories $whereClause ORDER BY display_order, name");
                $stmt->execute($params);
                $categories = $stmt->fetchAll();
                
                sendJsonResponse([
                    'error' => false,
                    'message' => 'Categories retrieved successfully',
                    'data' => ['categories' => $categories]
                ]);
            }
            break;
            
        case 'POST':
            $input = json_decode(file_get_contents('php://input'), true);
            
            if (!$input || !isset($input['name']) || !isset($input['type'])) {
                sendJsonResponse(['error' => true, 'message' => 'Name and type are required'], 400);
            }
            
            $data = sanitizeInput($input);
            
            if (!in_array($data['type'], ['test', 'insurance'])) {
                sendJsonResponse(['error' => true, 'message' => 'Invalid category type'], 400);
            }
            
            try {
                $stmt = $db->prepare("
                    INSERT INTO categories (name, type, display_order, is_active) 
                    VALUES (?, ?, ?, ?)
                ");
                $stmt->execute([
                    $data['name'],
                    $data['type'],
                    $data['display_order'] ?? 0,
                    $data['is_active'] ?? 1
                ]);
                
                $categoryId = $db->lastInsertId();
                logActivity($userId, 'CREATE_CATEGORY', "Created category: {$data['name']}");
                
                $stmt = $db->prepare("SELECT * FROM categories WHERE id = ?");
                $stmt->execute([$categoryId]);
                $category = $stmt->fetch();
                
                sendJsonResponse([
                    'error' => false,
                    'message' => 'Category created successfully',
                    'data' => ['category' => $category]
                ], 201);
                
            } catch (PDOException $e) {
                if ($e->getCode() == 23000) {
                    sendJsonResponse(['error' => true, 'message' => 'Category already exists'], 409);
                }
                throw $e;
            }
            break;
            
        case 'PUT':
            if (!$id) {
                sendJsonResponse(['error' => true, 'message' => 'Category ID is required'], 400);
            }
            
            $input = json_decode(file_get_contents('php://input'), true);
            
            if (!$input) {
                sendJsonResponse(['error' => true, 'message' => 'Invalid input data'], 400);
            }
            
            $data = sanitizeInput($input);
            
            $stmt = $db->prepare("
                UPDATE categories SET 
                    name = COALESCE(?, name),
                    display_order = COALESCE(?, display_order),
                    is_active = COALESCE(?, is_active)
                WHERE id = ?
            ");
            $stmt->execute([
                $data['name'] ?? null,
                $data['display_order'] ?? null,
                $data['is_active'] ?? null,
                $id
            ]);
            
            if ($stmt->rowCount() === 0) {
                sendJsonResponse(['error' => true, 'message' => 'Category not found'], 404);
            }
            
            logActivity($userId, 'UPDATE_CATEGORY', "Updated category ID: $id");
            
            sendJsonResponse([
                'error' => false,
                'message' => 'Category updated successfully'
            ]);
            break;
            
        case 'DELETE':
            if (!$id) {
                sendJsonResponse(['error' => true, 'message' => 'Category ID is required'], 400);
            }
            
            // Check if category has tests
            $stmt = $db->prepare("SELECT COUNT(*) as count FROM medical_tests WHERE category_id = ?");
            $stmt->execute([$id]);
            $testCount = $stmt->fetch()['count'];
            
            if ($testCount > 0) {
                sendJsonResponse([
                    'error' => true,
                    'message' => 'Cannot delete category with existing tests'
                ], 409);
            }
            
            $stmt = $db->prepare("DELETE FROM categories WHERE id = ?");
            $stmt->execute([$id]);
            
            if ($stmt->rowCount() === 0) {
                sendJsonResponse(['error' => true, 'message' => 'Category not found'], 404);
            }
            
            logActivity($userId, 'DELETE_CATEGORY', "Deleted category ID: $id");
            
            sendJsonResponse([
                'error' => false,
                'message' => 'Category deleted successfully'
            ]);
            break;
            
        default:
            sendJsonResponse(['error' => true, 'message' => 'Method not allowed'], 405);
    }
}

/**
 * Handle medical tests operations
 */
function handleMedicalTests($method, $id, $userId) {
    $db = getDB();
    
    switch ($method) {
        case 'GET':
            if ($id) {
                $stmt = $db->prepare("
                    SELECT t.*, c.name as category_name 
                    FROM medical_tests t 
                    LEFT JOIN categories c ON t.category_id = c.id 
                    WHERE t.id = ?
                ");
                $stmt->execute([$id]);
                $test = $stmt->fetch();
                
                if (!$test) {
                    sendJsonResponse(['error' => true, 'message' => 'Test not found'], 404);
                }
                
                sendJsonResponse([
                    'error' => false,
                    'message' => 'Test retrieved successfully',
                    'data' => ['test' => $test]
                ]);
            } else {
                $categoryId = $_GET['category_id'] ?? null;
                $whereClause = $categoryId ? "WHERE t.category_id = ?" : "";
                $params = $categoryId ? [$categoryId] : [];
                
                $stmt = $db->prepare("
                    SELECT t.*, c.name as category_name 
                    FROM medical_tests t 
                    LEFT JOIN categories c ON t.category_id = c.id 
                    $whereClause 
                    ORDER BY c.display_order, t.display_order, t.name
                ");
                $stmt->execute($params);
                $tests = $stmt->fetchAll();
                
                sendJsonResponse([
                    'error' => false,
                    'message' => 'Tests retrieved successfully',
                    'data' => ['tests' => $tests]
                ]);
            }
            break;
            
        case 'POST':
            $input = json_decode(file_get_contents('php://input'), true);
            
            if (!$input || !isset($input['name']) || !isset($input['category_id'])) {
                sendJsonResponse(['error' => true, 'message' => 'Name and category_id are required'], 400);
            }
            
            $data = sanitizeInput($input);
            
            try {
                $stmt = $db->prepare("
                    INSERT INTO medical_tests (name, category_id, description, display_order, is_active) 
                    VALUES (?, ?, ?, ?, ?)
                ");
                $stmt->execute([
                    $data['name'],
                    $data['category_id'],
                    $data['description'] ?? null,
                    $data['display_order'] ?? 0,
                    $data['is_active'] ?? 1
                ]);
                
                $testId = $db->lastInsertId();
                logActivity($userId, 'CREATE_TEST', "Created test: {$data['name']}");
                
                sendJsonResponse([
                    'error' => false,
                    'message' => 'Test created successfully',
                    'data' => ['test_id' => $testId]
                ], 201);
                
            } catch (PDOException $e) {
                throw $e;
            }
            break;
            
        case 'PUT':
            if (!$id) {
                sendJsonResponse(['error' => true, 'message' => 'Test ID is required'], 400);
            }
            
            $input = json_decode(file_get_contents('php://input'), true);
            
            if (!$input) {
                sendJsonResponse(['error' => true, 'message' => 'Invalid input data'], 400);
            }
            
            $data = sanitizeInput($input);
            
            $stmt = $db->prepare("
                UPDATE medical_tests SET 
                    name = COALESCE(?, name),
                    category_id = COALESCE(?, category_id),
                    description = COALESCE(?, description),
                    display_order = COALESCE(?, display_order),
                    is_active = COALESCE(?, is_active)
                WHERE id = ?
            ");
            $stmt->execute([
                $data['name'] ?? null,
                $data['category_id'] ?? null,
                $data['description'] ?? null,
                $data['display_order'] ?? null,
                $data['is_active'] ?? null,
                $id
            ]);
            
            if ($stmt->rowCount() === 0) {
                sendJsonResponse(['error' => true, 'message' => 'Test not found'], 404);
            }
            
            logActivity($userId, 'UPDATE_TEST', "Updated test ID: $id");
            
            sendJsonResponse([
                'error' => false,
                'message' => 'Test updated successfully'
            ]);
            break;
            
        case 'DELETE':
            if (!$id) {
                sendJsonResponse(['error' => true, 'message' => 'Test ID is required'], 400);
            }
            
            // Check if test has pricing data
            $stmt = $db->prepare("SELECT COUNT(*) as count FROM test_prices WHERE test_id = ?");
            $stmt->execute([$id]);
            $priceCount = $stmt->fetch()['count'];
            
            if ($priceCount > 0) {
                // Delete pricing data first
                $stmt = $db->prepare("DELETE FROM test_prices WHERE test_id = ?");
                $stmt->execute([$id]);
            }
            
            $stmt = $db->prepare("DELETE FROM medical_tests WHERE id = ?");
            $stmt->execute([$id]);
            
            if ($stmt->rowCount() === 0) {
                sendJsonResponse(['error' => true, 'message' => 'Test not found'], 404);
            }
            
            logActivity($userId, 'DELETE_TEST', "Deleted test ID: $id");
            
            sendJsonResponse([
                'error' => false,
                'message' => 'Test deleted successfully'
            ]);
            break;
            
        default:
            sendJsonResponse(['error' => true, 'message' => 'Method not allowed'], 405);
    }
}

/**
 * Handle providers operations
 */
function handleProviders($method, $id, $userId) {
    $db = getDB();
    
    switch ($method) {
        case 'GET':
            if ($id) {
                $stmt = $db->prepare("SELECT * FROM insurance_providers WHERE id = ?");
                $stmt->execute([$id]);
                $provider = $stmt->fetch();
                
                if (!$provider) {
                    sendJsonResponse(['error' => true, 'message' => 'Provider not found'], 404);
                }
                
                // Get subcategories
                $stmt = $db->prepare("
                    SELECT s.*, GROUP_CONCAT(d.degree_name ORDER BY d.display_order) as degrees
                    FROM provider_subcategories s
                    LEFT JOIN subcategory_degrees d ON s.id = d.subcategory_id
                    WHERE s.provider_id = ? AND s.is_active = 1
                    GROUP BY s.id
                    ORDER BY s.display_order
                ");
                $stmt->execute([$id]);
                $subcategories = $stmt->fetchAll();
                
                $provider['subcategories'] = $subcategories;
                
                sendJsonResponse([
                    'error' => false,
                    'message' => 'Provider retrieved successfully',
                    'data' => ['provider' => $provider]
                ]);
            } else {
                $stmt = $db->prepare("SELECT * FROM insurance_providers ORDER BY display_order, name");
                $stmt->execute();
                $providers = $stmt->fetchAll();
                
                sendJsonResponse([
                    'error' => false,
                    'message' => 'Providers retrieved successfully',
                    'data' => ['providers' => $providers]
                ]);
            }
            break;
            
        case 'POST':
            $input = json_decode(file_get_contents('php://input'), true);
            
            if (!$input || !isset($input['name'])) {
                sendJsonResponse(['error' => true, 'message' => 'Provider name is required'], 400);
            }
            
            $data = sanitizeInput($input);
            
            try {
                $stmt = $db->prepare("
                    INSERT INTO insurance_providers (name, display_order, is_active) 
                    VALUES (?, ?, ?)
                ");
                $stmt->execute([
                    $data['name'],
                    $data['display_order'] ?? 0,
                    $data['is_active'] ?? 1
                ]);
                
                $providerId = $db->lastInsertId();
                logActivity($userId, 'CREATE_PROVIDER', "Created provider: {$data['name']}");
                
                sendJsonResponse([
                    'error' => false,
                    'message' => 'Provider created successfully',
                    'data' => ['provider_id' => $providerId]
                ], 201);
                
            } catch (PDOException $e) {
                if ($e->getCode() == 23000) {
                    sendJsonResponse(['error' => true, 'message' => 'Provider already exists'], 409);
                }
                throw $e;
            }
            break;
            
        default:
            sendJsonResponse(['error' => true, 'message' => 'Method not allowed for providers'], 405);
    }
}

/**
 * Handle pricing operations
 */
function handlePricing($method, $id, $userId) {
    $db = getDB();
    
    switch ($method) {
        case 'GET':
            // Get all pricing data
            $stmt = $db->prepare("
                SELECT tp.*, t.name as test_name, p.name as provider_name,
                       s.name as subcategory_name, d.degree_name
                FROM test_prices tp
                JOIN medical_tests t ON tp.test_id = t.id
                JOIN insurance_providers p ON tp.provider_id = p.id
                LEFT JOIN provider_subcategories s ON tp.subcategory_id = s.id
                LEFT JOIN subcategory_degrees d ON tp.degree_id = d.id
                ORDER BY t.name, p.display_order
            ");
            $stmt->execute();
            $pricing = $stmt->fetchAll();
            
            sendJsonResponse([
                'error' => false,
                'message' => 'Pricing data retrieved successfully',
                'data' => ['pricing' => $pricing]
            ]);
            break;
            
        case 'POST':
        case 'PUT':
            $input = json_decode(file_get_contents('php://input'), true);
            
            if (!$input || !isset($input['test_id']) || !isset($input['provider_id']) || !isset($input['price_usd'])) {
                sendJsonResponse(['error' => true, 'message' => 'test_id, provider_id, and price_usd are required'], 400);
            }
            
            $data = sanitizeInput($input);
            
            try {
                $stmt = $db->prepare("
                    INSERT INTO test_prices (test_id, provider_id, subcategory_id, degree_id, price_usd)
                    VALUES (?, ?, ?, ?, ?)
                    ON DUPLICATE KEY UPDATE price_usd = VALUES(price_usd)
                ");
                $stmt->execute([
                    $data['test_id'],
                    $data['provider_id'],
                    $data['subcategory_id'] ?? null,
                    $data['degree_id'] ?? null,
                    $data['price_usd']
                ]);
                
                logActivity($userId, 'UPDATE_PRICING', "Updated pricing for test {$data['test_id']}");
                
                sendJsonResponse([
                    'error' => false,
                    'message' => 'Pricing updated successfully'
                ]);
                
            } catch (PDOException $e) {
                throw $e;
            }
            break;
            
        default:
            sendJsonResponse(['error' => true, 'message' => 'Method not allowed for pricing'], 405);
    }
}

/**
 * Get all medical data for frontend
 */
function getAllMedicalData() {
    $db = getDB();
    
    // Get categories
    $stmt = $db->prepare("SELECT * FROM categories ORDER BY type, display_order, name");
    $stmt->execute();
    $categories = $stmt->fetchAll();
    
    // Get medical tests with categories
    $stmt = $db->prepare("
        SELECT t.*, c.name as category_name, c.type as category_type
        FROM medical_tests t
        LEFT JOIN categories c ON t.category_id = c.id
        WHERE t.is_active = 1
        ORDER BY c.display_order, t.display_order, t.name
    ");
    $stmt->execute();
    $tests = $stmt->fetchAll();
    
    // Get providers
    $stmt = $db->prepare("SELECT * FROM insurance_providers WHERE is_active = 1 ORDER BY display_order, name");
    $stmt->execute();
    $providers = $stmt->fetchAll();
    
    // Get subcategories with degrees
    $stmt = $db->prepare("
        SELECT s.*, p.name as provider_name,
               GROUP_CONCAT(d.degree_name ORDER BY d.display_order) as degrees
        FROM provider_subcategories s
        LEFT JOIN insurance_providers p ON s.provider_id = p.id
        LEFT JOIN subcategory_degrees d ON s.id = d.subcategory_id
        WHERE s.is_active = 1
        GROUP BY s.id
        ORDER BY p.display_order, s.display_order
    ");
    $stmt->execute();
    $subcategories = $stmt->fetchAll();
    
    // Get pricing data
    $stmt = $db->prepare("
        SELECT tp.*, t.name as test_name, p.name as provider_name,
               s.name as subcategory_name, d.degree_name
        FROM test_prices tp
        JOIN medical_tests t ON tp.test_id = t.id
        JOIN insurance_providers p ON tp.provider_id = p.id
        LEFT JOIN provider_subcategories s ON tp.subcategory_id = s.id
        LEFT JOIN subcategory_degrees d ON tp.degree_id = d.id
    ");
    $stmt->execute();
    $pricing = $stmt->fetchAll();
    
    // Get system settings
    $exchangeRate = getSystemSetting('exchange_rate', DEFAULT_EXCHANGE_RATE);
    
    sendJsonResponse([
        'error' => false,
        'message' => 'All medical data retrieved successfully',
        'data' => [
            'categories' => $categories,
            'tests' => $tests,
            'providers' => $providers,
            'subcategories' => $subcategories,
            'pricing' => $pricing,
            'exchange_rate' => (float)$exchangeRate
        ]
    ]);
}

/**
 * Handle system settings
 */
function handleSettings($method, $userId) {
    switch ($method) {
        case 'GET':
            $settings = [
                'exchange_rate' => getSystemSetting('exchange_rate', DEFAULT_EXCHANGE_RATE),
                'company_name' => getSystemSetting('company_name', 'Medical Pricing System'),
                'company_address' => getSystemSetting('company_address', ''),
                'company_phone' => getSystemSetting('company_phone', ''),
                'receipt_prefix' => getSystemSetting('receipt_prefix', 'RCP')
            ];
            
            sendJsonResponse([
                'error' => false,
                'message' => 'Settings retrieved successfully',
                'data' => ['settings' => $settings]
            ]);
            break;
            
        case 'PUT':
            $input = json_decode(file_get_contents('php://input'), true);
            
            if (!$input) {
                sendJsonResponse(['error' => true, 'message' => 'Invalid input data'], 400);
            }
            
            $data = sanitizeInput($input);
            
            foreach ($data as $key => $value) {
                if (in_array($key, ['exchange_rate', 'company_name', 'company_address', 'company_phone', 'receipt_prefix'])) {
                    setSystemSetting($key, $value);
                }
            }
            
            logActivity($userId, 'UPDATE_SETTINGS', 'Updated system settings');
            
            sendJsonResponse([
                'error' => false,
                'message' => 'Settings updated successfully'
            ]);
            break;
            
        default:
            sendJsonResponse(['error' => true, 'message' => 'Method not allowed for settings'], 405);
    }
}

/**
 * Authentication helper functions (same as other API files)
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