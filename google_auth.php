<?php
/**
 * Syrian House Supermarket - Server-side Google Sign-In (OAuth / GIS ID Token) Handler
 * Verifies the Google JWT strictly with Google's tokeninfo endpoint before creating/linking accounts.
 */
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/config.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'طلب غير صالح.'], JSON_UNESCAPED_UNICODE);
    exit;
}

$client_id = trim((string)($settings['google_client_id'] ?? ''));
if ($client_id === '') {
    http_response_code(503);
    echo json_encode(['success' => false, 'error' => 'تسجيل الدخول بحساب جوجل غير مفعّل بعد من الإدارة.'], JSON_UNESCAPED_UNICODE);
    exit;
}

$raw = file_get_contents('php://input');
$payload = json_decode($raw, true);
$id_token = trim((string)($payload['credential'] ?? $_POST['credential'] ?? ''));
$next_url = trim((string)($payload['next'] ?? $_POST['next'] ?? ''));

// Safe local redirect check (prevents open redirect attacks)
$safe_next = 'index.php';
if ($next_url !== '' && preg_match('/^[a-zA-Z0-9_\-]+\.php(\?[a-zA-Z0-9_=&%\-]*)?$/', $next_url)) {
    $safe_next = $next_url;
}

if ($id_token === '') {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'رمز التحقق من جوجل مفقود.'], JSON_UNESCAPED_UNICODE);
    exit;
}

// Verify ID token with Google's official endpoint
$verify_url = 'https://oauth2.googleapis.com/tokeninfo?id_token=' . urlencode($id_token);
$ch = curl_init($verify_url);
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_TIMEOUT => 12,
    CURLOPT_SSL_VERIFYPEER => true,
]);
$resp = curl_exec($ch);
$http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
$curl_err = curl_error($ch);
curl_close($ch);

if ($curl_err || $http_code !== 200 || !$resp) {
    http_response_code(401);
    echo json_encode(['success' => false, 'error' => 'تعذر التحقق من حساب جوجل حالياً. حاول مرة أخرى.'], JSON_UNESCAPED_UNICODE);
    exit;
}

$info = json_decode($resp, true);
$aud = trim((string)($info['aud'] ?? ''));
$iss = trim((string)($info['iss'] ?? ''));
$sub = trim((string)($info['sub'] ?? ''));
$email = strtolower(trim((string)($info['email'] ?? '')));
$email_verified = ($info['email_verified'] ?? '') === 'true' || ($info['email_verified'] ?? false) === true;
$exp = (int)($info['exp'] ?? 0);
$full_name = trim((string)($info['name'] ?? ''));
$avatar_url = trim((string)($info['picture'] ?? ''));

if (
    $aud !== $client_id ||
    !in_array($iss, ['accounts.google.com', 'https://accounts.google.com'], true) ||
    $sub === '' ||
    $email === '' ||
    !$email_verified ||
    $exp < time()
) {
    http_response_code(401);
    echo json_encode(['success' => false, 'error' => 'بيانات حساب جوجل غير صالحة أو غير موثقة.'], JSON_UNESCAPED_UNICODE);
    exit;
}

try {
    // 1. Find by google_sub
    $stmt = $pdo->prepare("SELECT * FROM users WHERE google_sub = ? LIMIT 1");
    $stmt->execute([$sub]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);

    // 2. Or link existing user by verified email (enables instant recovery via Google!)
    if (!$user) {
        $stmt = $pdo->prepare("SELECT * FROM users WHERE LOWER(email) = ? LIMIT 1");
        $stmt->execute([$email]);
        $existing = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($existing) {
            if (($existing['role'] ?? 'user') === 'admin') {
                // Do not auto-link admin account blindly via Google Sign-In
                http_response_code(403);
                echo json_encode(['success' => false, 'error' => 'لحماية الأمان، حساب الإدارة يُفتح بكلمة المرور فقط.'], JSON_UNESCAPED_UNICODE);
                exit;
            }
            $pdo->prepare("UPDATE users SET google_sub = ?, avatar_url = COALESCE(NULLIF(avatar_url,''), ?), full_name = COALESCE(NULLIF(full_name,''), ?) WHERE id = ?")
                ->execute([$sub, $avatar_url, $full_name, $existing['id']]);
            $stmt = $pdo->prepare("SELECT * FROM users WHERE id = ? LIMIT 1");
            $stmt->execute([$existing['id']]);
            $user = $stmt->fetch(PDO::FETCH_ASSOC);
        }
    }

    // 3. Or create brand-new regular customer account
    $is_new = false;
    if (!$user) {
        $is_new = true;
        $base_username = preg_replace('/[^a-zA-Z0-9_]/', '', explode('@', $email)[0]);
        if (strlen($base_username) < 3) {
            $base_username = 'user';
        }
        $base_username = substr($base_username, 0, 36);
        $username = $base_username;
        $suffix = 1;
        while (true) {
            $chk = $pdo->prepare("SELECT COUNT(*) FROM users WHERE username = ?");
            $chk->execute([$username]);
            if ((int)$chk->fetchColumn() === 0) break;
            $username = substr($base_username, 0, 32) . '_' . $suffix;
            $suffix++;
        }

        $rand_pass = password_hash(bin2hex(random_bytes(24)), PASSWORD_DEFAULT);
        $pdo->prepare("INSERT INTO users (username, password, email, role, google_sub, full_name, avatar_url) VALUES (?, ?, ?, 'user', ?, ?, ?)")
            ->execute([$username, $rand_pass, $email, $sub, ($full_name !== '' ? $full_name : $username), $avatar_url]);
        $new_id = (int)$pdo->lastInsertId();
        $stmt = $pdo->prepare("SELECT * FROM users WHERE id = ? LIMIT 1");
        $stmt->execute([$new_id]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);
    }

    // Establish secure session
    session_regenerate_id(true);
    $_SESSION['user_id'] = $user['id'];
    $_SESSION['username'] = $user['username'];
    $_SESSION['full_name'] = $user['full_name'] ?: $user['username'];
    $_SESSION['avatar_url'] = $user['avatar_url'] ?? '';
    $_SESSION['role'] = $user['role'] ?? 'user';

    // Google does NOT share phone numbers or home addresses in basic Sign-In — ask once!
    $needs_profile = empty(trim((string)($user['phone'] ?? ''))) || empty(trim((string)($user['street'] ?? '')));
    $redirect = $needs_profile
        ? 'profile.php?complete=1' . ($safe_next !== 'index.php' ? '&next=' . urlencode($safe_next) : '')
        : $safe_next;

    echo json_encode([
        'success' => true,
        'is_new' => $is_new,
        'needs_profile' => $needs_profile,
        'redirect' => $redirect
    ], JSON_UNESCAPED_UNICODE);
    exit;
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'حدث خطأ أثناء حفظ الحساب. حاول مرة أخرى.'], JSON_UNESCAPED_UNICODE);
    exit;
}
