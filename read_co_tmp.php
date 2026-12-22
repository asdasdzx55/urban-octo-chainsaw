<?php
header('Content-Type: text/plain; charset=utf-8');
if (($_GET['token'] ?? '') !== 'syrian_home_pos_secret_token_2026') { http_response_code(403); die('Forbidden'); }
$lines = file(dirname(__DIR__) . '/checkout.php');
for ($i = 975; $i < min(1135, count($lines)); $i++) {
    echo ($i + 1) . ': ' . $lines[$i];
}
