<?php
// Fake Watchtower platform and ingest for integration tests. Behaviour from /data/mode.json ({"auth":200,"ingest":202,"settings":{}}); every call is logged to /data/calls.ndjson.
$mode = json_decode(@file_get_contents('/data/mode.json') ?: '{}', true) + ['auth' => 200, 'ingest' => 202, 'settings' => new stdClass];
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$headers = function_exists('getallheaders') ? array_change_key_case(getallheaders()) : [];
$body = file_get_contents('php://input');
if (($headers['content-encoding'] ?? '') === 'gzip') { $body = gzdecode($body); }
$entry = ['t' => microtime(true), 'path' => $path, 'auth' => $headers['authorization'] ?? '', 'ua' => $headers['user-agent'] ?? '', 'server' => $headers['watchtower-server'] ?? '', 'internal' => $headers['x-watchtower-internal'] ?? ''];
header('Content-Type: application/json');
if ($path === '/api/agent-auth') {
    $entry['body'] = json_decode($body, true);
    $status = $headers['authorization'] === 'Bearer test-env-token' ? $mode['auth'] : 401;
    $entry['status'] = $status; file_put_contents('/data/calls.ndjson', json_encode($entry) . "\n", FILE_APPEND | LOCK_EX);
    http_response_code($status);
    if ($status === 200) { echo json_encode(['token' => 'ingest-' . bin2hex(random_bytes(4)), 'expires_in' => 3600, 'refresh_in' => 3300, 'ingest_url' => 'http://wtit-fake:8080/api/ingest', 'settings' => $mode['settings'], 'browser' => ['key' => 'pk_test_123']]); }
    elseif ($status === 401) { echo json_encode(['message' => 'Unauthorized', 'stop' => true]); }
    else { echo json_encode(['message' => 'Paused in the panel', 'stop' => true, 'refresh_in' => 60]); }
    exit;
}
if ($path === '/api/ingest') {
    $status = strpos($entry['auth'], 'Bearer ingest-') === 0 ? $mode['ingest'] : 401;
    $entry['status'] = $status; $entry['bytes'] = strlen($body);
    $decoded = json_decode($body, true); $entry['records'] = $decoded['records'] ?? null; $entry['valid_json'] = is_array($decoded);
    file_put_contents('/data/calls.ndjson', json_encode($entry) . "\n", FILE_APPEND | LOCK_EX);
    if ($status === 503) { header('Retry-After: 5'); }
    http_response_code($status);
    echo $status === 403 ? json_encode(['message' => 'Event limit reached', 'stop' => true, 'refresh_in' => 60]) : '{}';
    exit;
}
$entry['status'] = 200; file_put_contents('/data/calls.ndjson', json_encode($entry) . "\n", FILE_APPEND | LOCK_EX);
echo '{"pong":true,"customer":"buyer3@example.test"}';
