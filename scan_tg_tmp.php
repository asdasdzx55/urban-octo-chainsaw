<?php
header('Content-Type: application/json; charset=utf-8');
$token = $_GET['token'] ?? '';
if ($token !== 'syrian_home_pos_secret_token_2026') {
    http_response_code(403);
    die(json_encode(['error' => 'Unauthorized']));
}

$root = dirname(__DIR__); // public_html
$hits = [];
$files = glob($root . '/*.php') ?: [];
foreach ($files as $f) {
    $bn = basename($f);
    $lines = @file($f);
    if (!$lines) continue;
    foreach ($lines as $i => $ln) {
        if (preg_match('/api\.telegram\.org|telegram|هدوء|hudue|bot[0-9]{6,}|sendMessage/i', $ln)) {
            $safe = preg_replace('/([0-9]{8,}:[A-Za-z0-9_-]{20,})/', '[BOT_TOKEN_FOUND:$1_LEN=' . strlen('$1') . ']', $ln);
            $hits[] = [
                'file' => $bn,
                'line' => $i + 1,
                'text' => trim($ln),
            ];
        }
    }
}
echo json_encode(['count' => count($hits), 'hits' => $hits], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
