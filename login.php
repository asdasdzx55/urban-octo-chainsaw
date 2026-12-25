<?php
require_once 'config.php';

// تسجيل خروج نظيف وكامل (مع حذف الكوكي وتفادي أخطاء إعادة التوجيه)
if (isset($_GET['action']) && $_GET['action'] === 'logout') {
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], $params['secure'], $params['httponly']);
    }
    session_destroy();
    if (!headers_sent()) {
        header("Location: index.php");
        exit;
    }
    echo '<script>location.href="index.php";</script>';
    exit;
}

$next_param = trim((string)($_GET['next'] ?? $_POST['next'] ?? ''));
$safe_next = 'index.php';
if ($next_param !== '' && preg_match('/^[a-zA-Z0-9_\-]+\.php(\?[a-zA-Z0-9_=&%\-]*)?$/', $next_param)) {
    $safe_next = $next_param;
}

if (isset($_SESSION['user_id'])) {
    if (($_SESSION['role'] ?? 'user') === 'admin') {
        header("Location: admin_orders.php");
    } else {
        header("Location: " . $safe_next);
    }
    exit;
}

$auth_error = '';
$google_client_id = trim((string)($settings['google_client_id'] ?? ''));

if (isset($_POST['login_submit'])) {
    $identifier = trim((string)($_POST['username'] ?? ''));
    $password = (string)($_POST['password'] ?? '');

    // Normalize possible Egyptian phone input (+20 / spaces / dashes)
    $norm_phone = preg_replace('/[^\d]/', '', $identifier);
    if (strpos($norm_phone, '20') === 0 && strlen($norm_phone) === 12) {
        $norm_phone = '0' . substr($norm_phone, 2);
    }

    if ($identifier === '' || $password === '') {
        $auth_error = "يرجى إدخال البريد الإلكتروني أو رقم الموبايل أو اسم المستخدم مع كلمة المرور.";
    } else {
        $stmt = $pdo->prepare("SELECT * FROM users WHERE username = ? OR LOWER(email) = LOWER(?) OR (phone IS NOT NULL AND phone != '' AND (phone = ? OR phone = ?)) LIMIT 1");
        $stmt->execute([$identifier, $identifier, $identifier, $norm_phone]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($user && password_verify($password, $user['password'])) {
            session_regenerate_id(true);
            $_SESSION['user_id'] = $user['id'];
            $_SESSION['username'] = $user['username'];
            $_SESSION['full_name'] = $user['full_name'] ?? $user['username'];
            $_SESSION['avatar_url'] = $user['avatar_url'] ?? '';
            $_SESSION['role'] = $user['role'] ?? 'user';

            if (($user['role'] ?? 'user') === 'admin') {
                header("Location: admin_orders.php");
            } else {
                $needs_profile = empty(trim((string)($user['phone'] ?? ''))) || empty(trim((string)($user['street'] ?? '')));
                if ($needs_profile && $safe_next === 'checkout.php') {
                    header("Location: profile.php?complete=1&next=checkout.php");
                } else {
                    header("Location: " . $safe_next);
                }
            }
            exit;
        } else {
            $auth_error = "البيانات غير صحيحة. تأكد من الإيميل/الموبايل وكلمة المرور أو استعد حسابك.";
        }
    }
}

include 'header.php';
?>

<div class="min-h-[72vh] flex items-center justify-center py-10 sm:py-16 px-4">
    <div class="w-full max-w-md bg-white p-7 sm:p-9 border border-[#163A2E]/12 shadow-[0_20px_50px_-20px_rgba(14,39,30,0.22)] rounded-[28px]">
        <div class="text-center mb-6">
            <span class="w-12 h-12 mx-auto mb-3 rounded-2xl bg-[#163A2E] text-[#E7CB82] flex items-center justify-center text-xl shadow-sm">
                <i class="fa-solid fa-user"></i>
            </span>
            <h2 class="text-2xl font-extrabold text-[#0E271E]">تسجيل الدخول</h2>
            <p class="text-xs text-[#5B6B65] mt-1.5">ادخل بحسابك لمتابعة طلباتك وحفظ عنوانك للتوصيل السريع.</p>
        </div>

        <?php if (!empty($auth_error)): ?>
            <div class="bg-[#FFF1EE] text-[#C24B38] p-3.5 mb-5 text-xs border border-[#C24B38]/25 rounded-2xl font-semibold flex items-center gap-2">
                <i class="fa-solid fa-circle-exclamation shrink-0"></i>
                <span><?php echo htmlspecialchars($auth_error); ?></span>
            </div>
        <?php endif; ?>

        <?php if ($google_client_id !== ''): ?>
            <div class="mb-5">
                <div class="sh-google-wrap">
                    <span class="text-[11px] font-bold text-[#163A2E] mb-2.5 flex items-center gap-1.5">
                        <i class="fa-solid fa-bolt text-[#C89B3C] text-[10px]"></i> دخول سريع وآمن بضغطة واحدة
                    </span>
                    <div id="g_id_onload"
                         data-client_id="<?php echo htmlspecialchars($google_client_id); ?>"
                         data-callback="handleGoogleSignIn"
                         data-auto_prompt="false"></div>
                    <div class="g_id_signin"
                         data-type="standard"
                         data-size="large"
                         data-theme="outline"
                         data-text="signin_with"
                         data-shape="pill"
                         data-logo_alignment="left"
                         data-width="300"
                         data-locale="ar"></div>
                    <p id="google-auth-status" class="hidden text-center text-xs font-bold mt-2"></p>
                </div>
                <div class="flex items-center gap-3 my-5">
                    <span class="flex-1 h-px bg-gray-200"></span>
                    <span class="text-[11px] text-[#5B6B65] font-medium">أو الدخول بالموبايل / الإيميل</span>
                    <span class="flex-1 h-px bg-gray-200"></span>
                </div>
            </div>
            <script src="https://accounts.google.com/gsi/client" async defer></script>
            <script>
                async function handleGoogleSignIn(response) {
                    const statusEl = document.getElementById('google-auth-status');
                    statusEl.className = 'text-center text-xs font-bold mt-2 text-[#163A2E]';
                    statusEl.textContent = 'جاري التحقق من حساب جوجل...';
                    try {
                        const res = await fetch('google_auth.php', {
                            method: 'POST',
                            headers: { 'Content-Type': 'application/json' },
                            body: JSON.stringify({
                                credential: response.credential,
                                next: <?php echo json_encode($safe_next); ?>
                            })
                        });
                        const data = await res.json();
                        if (data.success && data.redirect) {
                            location.href = data.redirect;
                        } else {
                            statusEl.className = 'text-center text-xs font-bold mt-2 text-[#C24B38]';
                            statusEl.textContent = data.error || 'تعذر تسجيل الدخول بجوجل.';
                        }
                    } catch (e) {
                        statusEl.className = 'text-center text-xs font-bold mt-2 text-[#C24B38]';
                        statusEl.textContent = 'حدث خطأ في الاتصال. حاول مرة أخرى.';
                    }
                }
            </script>
        <?php endif; ?>

        <form method="POST" action="login.php" class="space-y-4">
            <?php if (function_exists('csrf_field')) echo csrf_field(); ?>
            <input type="hidden" name="next" value="<?php echo htmlspecialchars($safe_next); ?>">

            <div>
                <label class="block text-[11px] font-bold text-[#182420] mb-1.5">رقم الموبايل أو البريد الإلكتروني أو اسم المستخدم</label>
                <input type="text" name="username" required autocomplete="username"
                       placeholder="مثال: 01012345678 أو name@gmail.com"
                       class="w-full px-4 py-3.5 border border-[#163A2E]/15 bg-[#F4F7F4] outline-none rounded-2xl text-sm focus:border-[#163A2E] focus:bg-white transition">
            </div>

            <div>
                <label class="block text-[11px] font-bold text-[#182420] mb-1.5">كلمة المرور</label>
                <div class="relative">
                    <input type="password" id="login-password" name="password" required autocomplete="current-password"
                           placeholder="أدخل كلمة المرور"
                           class="w-full px-4 py-3.5 pl-11 border border-[#163A2E]/15 bg-[#F4F7F4] outline-none rounded-2xl text-sm focus:border-[#163A2E] focus:bg-white transition">
                    <button type="button" onclick="const i=document.getElementById('login-password');i.type=i.type==='password'?'text':'password';" class="absolute left-3.5 top-1/2 -translate-y-1/2 text-[#5B6B65] hover:text-[#163A2E]" aria-label="إظهار كلمة المرور">
                        <i class="fa-regular fa-eye text-sm"></i>
                    </button>
                </div>
            </div>

            <div class="flex justify-between items-center text-xs px-0.5">
                <a href="forgot_password.php" class="text-[#163A2E] hover:text-[#C24B38] font-bold transition">نسيت كلمة المرور؟</a>
            </div>

            <button type="submit" name="login_submit" class="w-full bg-[#163A2E] hover:bg-[#0E271E] text-white font-bold py-3.5 rounded-full shadow-md transition text-sm cursor-pointer">
                دخول لحسابي
            </button>
        </form>

        <div class="mt-7 pt-5 border-t border-gray-100 text-center text-xs text-[#5B6B65]">
            لسه جديد معانا؟
            <a href="register.php<?php echo $safe_next !== 'index.php' ? '?next=' . urlencode($safe_next) : ''; ?>" class="text-[#163A2E] hover:text-[#C24B38] font-extrabold underline underline-offset-4 mr-1">إنشاء حساب جديد</a>
        </div>
    </div>
</div>

<?php include 'footer.php'; ?>
