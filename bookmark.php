<?php
declare(strict_types=1);

require_once 'global.php';

// Set proper JSON headers
header("Content-Type: application/json; charset=utf-8");
header("Expires: Mon, 26 Jul 1997 05:00:00 GMT");
header("Last-Modified: " . gmdate("D, d M Y H:i:s") . "GMT");
header("Cache-Control: no-cache, must-revalidate");
header("Pragma: no-cache");

// Only the site's own script may toggle: POST + X-Requested-With (scripts/bookmark.js sends it).
// A foreign page can't add that header without a CORS preflight, which this file never allows,
// so <img src="bookmark.php?..."> or an auto-submitted form no longer changes bookmarks.
if ($_SERVER['REQUEST_METHOD'] !== 'POST'
    || strtolower((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) !== 'xmlhttprequest') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Method not allowed']);
    exit();
}

/**
 * Get request data from POST or GET
 */
function getRequestData(): array {
    // Если это POST с JSON
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $input = file_get_contents('php://input');
        $data = json_decode($input, true);
        if (json_last_error() === JSON_ERROR_NONE && is_array($data)) {
            return $data;
        }
        // Если не JSON, пробуем обычные POST параметры
        return $_POST;
    }
    return [];
}

/**
 * Process bookmark toggle action
 */
function processBookmarkToggle(): never
{
    global $db, $artcore;
    
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        sendJsonResponse(405, ['success' => false, 'message' => 'Method not allowed']);
    }
    
    // Get data from request
    $requestData = getRequestData();
    
    // Get action and torrent ID
    $action = $requestData['action'] ?? '';
    $torrentid = filter_var($requestData['id'] ?? 0, FILTER_VALIDATE_INT);
    
    if ($action !== 'toggle') {
        sendJsonResponse(400, ['success' => false, 'message' => 'Invalid action']);
    }
    
    if ($torrentid === false || $torrentid <= 0) {
        sendJsonResponse(400, ['success' => false, 'message' => 'Invalid torrent ID']);
    }
    
    // Validate user
    if (empty($artcore->user['id'])) {
        sendJsonResponse(401, ['success' => false, 'message' => 'Not authorized']);
    }
    
    $user_id = (int)$artcore->user['id'];
    
    // Check if torrent exists
    $torrentExists = $db->sql_query_prepared("SELECT id FROM torrents WHERE id = ?", [$torrentid]);
    if ($db->num_rows($torrentExists) === 0) {
        sendJsonResponse(404, ['success' => false, 'message' => 'Torrent not found']);
    }
    
    // Check current bookmark state
    $bookmarkExists = $db->sql_query_prepared(
        "SELECT id FROM bookmarks WHERE torrentid = ? AND userid = ?",
        [$torrentid, $user_id]
    );
    
    $isBookmarked = $db->num_rows($bookmarkExists) > 0;
    
    if ($isBookmarked) {
        // Remove bookmark
        $db->sql_query_prepared(
            "DELETE FROM bookmarks WHERE torrentid = ? AND userid = ?",
            [$torrentid, $user_id]
        );
        
        sendJsonResponse(200, [
            'success' => true, 
            'bookmarked' => false,
            'message' => 'Bookmark removed',
            'html' => '<i class="fa-regular fa-star fa-lg" style="color: #6c757d;"></i>'
        ]);
        
    } else {
        // Add bookmark
        $db->sql_query_prepared(
            "INSERT INTO bookmarks (torrentid, userid) VALUES (?, ?)",
            [$torrentid, $user_id]
        );
        
        sendJsonResponse(200, [
            'success' => true, 
            'bookmarked' => true,
            'message' => 'Bookmark added successfully',
            'html' => '<i class="fa-solid fa-star fa-lg" style="color: #ffc107;"></i>'
        ]);
    }
}

/**
 * Send JSON response and exit
 */
function sendJsonResponse(int $statusCode, array $data): never
{
    http_response_code($statusCode);
    
    try {
        echo json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    } catch (JsonException $e) {
        // Fallback for JSON encoding errors
        http_response_code(500);
        header("Content-Type: text/plain; charset=utf-8");
        echo "Error generating response";
        error_log("JSON encoding error: " . $e->getMessage());
    }
    
    exit;
}

// Handle exceptions
try {
    processBookmarkToggle();
} catch (Throwable $e) {
    error_log("Bookmark system error: " . $e->getMessage());
    
    if (defined('DEBUG_MODE') && DEBUG_MODE) {
        sendJsonResponse(500, [
            'success' => false, 
            'message' => 'System error: ' . $e->getMessage()
        ]);
    } else {
        sendJsonResponse(500, [
            'success' => false, 
            'message' => 'Internal server error'
        ]);
    }
}
?>