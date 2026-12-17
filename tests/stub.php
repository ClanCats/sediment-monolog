<?php

declare(strict_types=1);

// A stand-in for sediment's /api/ingest under `php -S`. It answers the statuses listed in
// $STUB_DIR/mode in turn (the last one repeats) and records each request it got.

$dir = getenv('STUB_DIR');
$statuses = array_map('intval', explode(',', trim((string) @file_get_contents("$dir/mode")) ?: '200'));
$seen = glob("$dir/req-*.json") ?: [];
$n = count($seen);
$status = $statuses[min($n, count($statuses) - 1)];

$body = file_get_contents('php://input');
$headers = array_change_key_case(getallheaders(), CASE_LOWER);
if (($headers['content-encoding'] ?? '') === 'gzip') {
    $body = gzdecode($body);
}
file_put_contents(sprintf('%s/req-%04d.json', $dir, $n), json_encode([
    'path' => $_SERVER['REQUEST_URI'],
    'status' => $status,
    'headers' => $headers,
    'body' => $body,
]));

http_response_code($status);
header('Content-Type: application/json');
echo '{}';
