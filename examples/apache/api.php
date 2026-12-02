<?php

// Number plate API for Apache + PHP.
//
//   POST api.php   form field "image" (file upload), or "image" = base64 / data URL,
//                  or a JSON body {"image": "<base64>"}  (or {"url": "https://..."} when ANPR_ALLOW_URLS=1)
//   GET  api.php   health check
//
// Response: the same JSON as the JavaScript SDK's ANPR.read():
//   {"success":true,"plate":"MH12AB1234","confidence":0.87,"box":[...],"plates":[...],"timeMs":420}
//   {"success":false,"error":"NO_PLATE","message":"...","plates":[],"timeMs":300}

declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

header('Content-Type: application/json');
header('Access-Control-Allow-Origin: ' . (getenv('ANPR_CORS_ORIGIN') ?: '*'));
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ($method === 'OPTIONS') {
    http_response_code(204);
    exit;
}
if ($method === 'GET') {
    echo json_encode(['service' => 'anpr', 'version' => Anpr\Anpr::VERSION, 'ok' => true]);
    exit;
}
if ($method !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'BAD_INPUT', 'message' => 'Use POST']);
    exit;
}

Anpr\Anpr::configure([
    'threads' => (int) (getenv('ANPR_THREADS') ?: 2), // per request; keep low when many requests run at once
    'allowUrls' => getenv('ANPR_ALLOW_URLS') === '1',
]);

if (isset($_FILES['image'])) {
    $input = $_FILES['image'];
} elseif (isset($_POST['image']) || isset($_POST['url'])) {
    $input = $_POST['image'] ?? $_POST['url'];
} else {
    $body = json_decode((string) file_get_contents('php://input'), true);
    $input = is_array($body) ? ($body['image'] ?? $body['url'] ?? null) : null;
}

$res = anpr_read($input);
http_response_code(match ($res['error'] ?? null) {
    'BAD_INPUT' => 400,
    'LOAD_FAILED', 'MODEL_ERROR' => 500,
    default => 200, // success, NO_PLATE and UNREADABLE are normal answers
});
echo json_encode($res, JSON_UNESCAPED_SLASHES);
