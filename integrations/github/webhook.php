<?php
declare(strict_types=1);

require_once __DIR__ . '/github_service.php';

header('Content-Type: application/json; charset=utf-8');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    echo json_encode(['error' => 'Method not allowed.']);
    exit;
}

$maxBodyBytes = 1048576; // 1 MiB limit
$contentLength = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
if ($contentLength > $maxBodyBytes) {
    http_response_code(413);
    echo json_encode(['error' => 'Payload too large.']);
    exit;
}

$rawBody = file_get_contents('php://input', false, null, 0, $maxBodyBytes + 1);
if (!is_string($rawBody) || strlen($rawBody) > $maxBodyBytes) {
    http_response_code(413);
    echo json_encode(['error' => 'Payload too large.']);
    exit;
}

try {
    $secret = fs_github_webhook_secret();
} catch (Throwable $e) {
    error_log('FairShare GitHub webhook misconfigured: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['error' => 'Webhook secret is not configured.']);
    exit;
}

$signature = (string) ($_SERVER['HTTP_X_HUB_SIGNATURE_256'] ?? '');
if (!fs_github_verify_webhook_signature($rawBody, $signature, $secret)) {
    http_response_code(403);
    echo json_encode(['error' => 'Invalid webhook signature.']);
    exit;
}

try {
    $payload = json_decode($rawBody, true, 512, JSON_BIGINT_AS_STRING | JSON_THROW_ON_ERROR);
} catch (Throwable $e) {
    http_response_code(400);
    echo json_encode(['error' => 'Invalid JSON payload.']);
    exit;
}
if (!is_array($payload)) {
    http_response_code(400);
    echo json_encode(['error' => 'Invalid JSON payload.']);
    exit;
}

$eventName = (string) ($_SERVER['HTTP_X_GITHUB_EVENT'] ?? '');
$deliveryId = trim((string) ($_SERVER['HTTP_X_GITHUB_DELIVERY'] ?? ''));

try {
    $pdo = require_db();
    $result = fs_github_handle_webhook_event($pdo, $eventName, $payload, $deliveryId !== '' ? $deliveryId : null);
    http_response_code(200);
    echo json_encode($result, JSON_UNESCAPED_SLASHES);
} catch (InvalidArgumentException $e) {
    http_response_code(400);
    echo json_encode(['error' => $e->getMessage()]);
} catch (Throwable $e) {
    // Log only event/delivery metadata and exception class, never raw payload or secrets.
    error_log('FairShare GitHub webhook error [' . $eventName . ' / ' . $deliveryId . ']: ' . get_class($e));
    http_response_code(500);
    echo json_encode(['error' => 'Webhook processing failed.']);
}
