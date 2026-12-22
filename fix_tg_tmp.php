<?php
header('Content-Type: application/json; charset=utf-8');
$token = $_GET['token'] ?? '';
if ($token !== 'syrian_home_pos_secret_token_2026') {
    http_response_code(403);
    die(json_encode(['error' => 'Unauthorized']));
}

$checkout = dirname(__DIR__) . '/checkout.php';
$raw = file_get_contents($checkout);
if ($raw === false) {
    die(json_encode(['success' => false, 'error' => 'checkout.php not readable']));
}

$bak = $checkout . '.bak_before_tg_fix';
if (!file_exists($bak)) {
    file_put_contents($bak, $raw);
}

$old_tok = '8914669961:AAGYxT2-DydCm4ZjlddBZ_E6LheJSeiLhEs';
$old_cid = '6746619336';
$new_tok = '9125382124:AAE_j_nA9ii6dnR2mbugADuON12dafYnFTo';
$new_cid = '-1006045909184';

$replaced_tok = 0;
$replaced_cid = 0;
$updated = str_replace($old_tok, $new_tok, $raw, $replaced_tok);
$updated = str_replace($old_cid, $new_cid, $updated, $replaced_cid);

if ($replaced_tok > 0 || $replaced_cid > 0) {
    file_put_contents($checkout, $updated);
    if (function_exists('opcache_invalidate')) {
        @opcache_invalidate($checkout, true);
    }
}

$lines = file($checkout);
$snippet = array_slice($lines, 204, 48);
echo json_encode([
    'success' => true,
    'replaced_token_count' => $replaced_tok,
    'replaced_chat_id_count' => $replaced_cid,
    'remaining_hudue_token' => strpos($updated, $old_tok) !== false,
    'remaining_hudue_chat' => strpos($updated, $old_cid) !== false,
    'snippet' => array_map('rtrim', $snippet),
], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
