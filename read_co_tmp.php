<?php
header('Content-Type: application/json; charset=utf-8');
$token = $_GET['token'] ?? '';
if ($token !== 'syrian_home_pos_secret_token_2026') {
    http_response_code(403);
    die(json_encode(['error' => 'Unauthorized']));
}
$p = dirname(__DIR__) . '/checkout.php';
$lines = file($p);
$hits = [];
foreach ($lines as $i => $ln) {
    if (preg_match('/governor|gov_?id|gov_?name|nominatim|getCurrentPosition|reverse|L\.map|setMarker|updateLocation|delivery_lat| المحافظة|محافظة/iu', $ln)) {
        $hits[] = ($i + 1) . ': ' . rtrim($ln);
    }
}
echo json_encode(['total_lines' => count($lines), 'hits' => $hits], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
