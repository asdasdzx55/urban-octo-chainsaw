<?php
require_once 'config.php';

$next_param = trim((string)($_GET['next'] ?? $_POST['next'] ?? ''));
$safe_next = 'index.php';
if ($next_param !== '' && preg_match('/^[a-zA-Z0-9_\-]+\.php(\?[a-zA-Z0-9_=&%\-]*)?$/', $next_param)) {
    $safe_next = $next_param;
}

if (isset($_SESSION['user_id'])) {
    header("Location: " . $safe_next);
    exit;
}

$google_client_id = trim((string)($settings['google_client_id'] ?? ''));

// جلب القاهرة والجيزة فقط (نطاق التوصيل الحالي)
$govs = [];
try {
    $govs = $pdo->query("SELECT id, gov_name FROM shipping_zones WHERE is_active = 1 AND (gov_name LIKE '%القاهرة%' OR gov_name LIKE '%الجيزة%' OR gov_name LIKE '%جيزة%') ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
    if (empty($govs)) {
        $govs = $pdo->query("SELECT id, gov_name FROM shipping_zones WHERE is_active = 1 ORDER BY gov_name ASC")->fetchAll(PDO::FETCH_ASSOC);
    }
} catch (Throwable $e) {}

$auth_error = '';

if (isset($_POST['register_submit'])) {
    $full_name = trim((string)($_POST['full_name'] ?? ''));
    $phone_raw = trim((string)($_POST['phone'] ?? ''));
    $email = strtolower(trim((string)($_POST['email'] ?? '')));
    $password = (string)($_POST['password'] ?? '');
    $gov_id = !empty($_POST['gov_id']) ? (int)$_POST['gov_id'] : null;
    $street = trim((string)($_POST['street'] ?? ''));
    $building = trim((string)($_POST['building'] ?? ''));
    $floor = trim((string)($_POST['floor'] ?? ''));
    $apartment = trim((string)($_POST['apartment'] ?? ''));
    $landmark = trim((string)($_POST['landmark'] ?? ''));

    $phone = preg_replace('/[^\d]/', '', $phone_raw);
    if (strpos($phone, '20') === 0 && strlen($phone) === 12) {
        $phone = '0' . substr($phone, 2);
    }

    if ($full_name === '' || $phone === '' || $email === '' || $password === '') {
        $auth_error = "يرجى إدخال الاسم ورقم الموبايل والبريد الإلكتروني وكلمة المرور.";
    } elseif (strlen($phone) < 10) {
        $auth_error = "يرجى إدخال رقم موبايل مصري صحيح (مثال: 01012345678).";
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $auth_error = "يرجى إدخال بريد إلكتروني صحيح (مفيد جداً لاسترجاع الحساب).";
    } elseif (strlen($password) < 6) {
        $auth_error = "كلمة المرور يجب ألا تقل عن 6 أحرف أو أرقام.";
    } else {
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM users WHERE LOWER(email) = ? OR (phone IS NOT NULL AND phone != '' AND phone = ?)");
        $stmt->execute([$email, $phone]);
        if ((int)$stmt->fetchColumn() > 0) {
            $auth_error = "البريد الإلكتروني أو رقم الموبايل مسجل بالفعل. يمكنك تسجيل الدخول أو استعادة كلمة المرور.";
        } else {
            // Generate clean unique username automatically so normal users don't have to invent one!
            $base_u = preg_replace('/[^a-zA-Z0-9_]/', '', explode('@', $email)[0]);
            if (strlen($base_u) < 3) $base_u = 'sh_' . substr($phone, -4);
            $base_u = substr($base_u, 0, 36);
            $username = $base_u;
            $sfx = 1;
            while (true) {
                $chk = $pdo->prepare("SELECT COUNT(*) FROM users WHERE username = ?");
                $chk->execute([$username]);
                if ((int)$chk->fetchColumn() === 0) break;
                $username = substr($base_u, 0, 32) . '_' . $sfx;
                $sfx++;
            }

            $hash = password_hash($password, PASSWORD_DEFAULT);
            $pdo->prepare("INSERT INTO users (username, full_name, password, email, phone, gov_id, street, building, floor, apartment, landmark, role) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'user')")
                ->execute([$username, $full_name, $hash, $email, $phone, $gov_id, $street, $building, $floor, $apartment, $landmark]);

            session_regenerate_id(true);
            $_SESSION['user_id'] = $pdo->lastInsertId();
            $_SESSION['username'] = $username;
            $_SESSION['full_name'] = $full_name;
            $_SESSION['role'] = 'user';

            header("Location: " . $safe_next);
            exit;
        }
    }
}

include 'header.php';
?>

<div class="min-h-[75vh] flex items-center justify-center py-10 sm:py-14 px-4">
    <div class="w-full max-w-lg bg-white p-7 sm:p-9 border border-[#163A2E]/12 shadow-[0_20px_50px_-20px_rgba(14,39,30,0.22)] rounded-[28px]">
        <div class="text-center mb-6">
            <span class="w-12 h-12 mx-auto mb-3 rounded-2xl bg-[#163A2E] text-[#E7CB82] flex items-center justify-center text-xl shadow-sm">
                <i class="fa-solid fa-user-plus"></i>
            </span>
            <h2 class="text-2xl font-extrabold text-[#0E271E]">إنشاء حساب جديد</h2>
            <p class="text-xs text-[#5B6B65] mt-1.5">سجّل بياناتك وعنوانك مرة واحدة واطلب في ثواني.</p>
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
                        <i class="fa-solid fa-bolt text-[#C89B3C] text-[10px]"></i> تسجيل سريع بحساب جوجل
                    </span>
                    <div id="g_id_onload"
                         data-client_id="<?php echo htmlspecialchars($google_client_id); ?>"
                         data-callback="handleGoogleRegister"
                         data-auto_prompt="false"></div>
                    <div class="g_id_signin"
                         data-type="standard"
                         data-size="large"
                         data-theme="outline"
                         data-text="signup_with"
                         data-shape="pill"
                         data-logo_alignment="left"
                         data-width="300"
                         data-locale="ar"></div>
                    <p id="google-reg-status" class="hidden text-center text-xs font-bold mt-2"></p>
                </div>
                <div class="flex items-center gap-3 my-5">
                    <span class="flex-1 h-px bg-gray-200"></span>
                    <span class="text-[11px] text-[#5B6B65] font-medium">أو التسجيل بالبيانات الأساسية</span>
                    <span class="flex-1 h-px bg-gray-200"></span>
                </div>
            </div>
            <script src="https://accounts.google.com/gsi/client" async defer></script>
            <script>
                async function handleGoogleRegister(response) {
                    const statusEl = document.getElementById('google-reg-status');
                    statusEl.className = 'text-center text-xs font-bold mt-2 text-[#163A2E]';
                    statusEl.textContent = 'جاري إنشاء الحساب عبر جوجل...';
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
                        if (data.success && data.redirect) location.href = data.redirect;
                        else {
                            statusEl.className = 'text-center text-xs font-bold mt-2 text-[#C24B38]';
                            statusEl.textContent = data.error || 'تعذر التسجيل بحساب جوجل.';
                        }
                    } catch (e) {
                        statusEl.className = 'text-center text-xs font-bold mt-2 text-[#C24B38]';
                        statusEl.textContent = 'حدث خطأ في الاتصال.';
                    }
                }
            </script>
        <?php endif; ?>

        <form method="POST" action="register.php" class="space-y-3.5">
            <?php if (function_exists('csrf_field')) echo csrf_field(); ?>
            <input type="hidden" name="next" value="<?php echo htmlspecialchars($safe_next); ?>">

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                <div>
                    <label class="block text-[11px] font-bold text-[#182420] mb-1">الاسم الكامل *</label>
                    <input type="text" name="full_name" required value="<?php echo htmlspecialchars($_POST['full_name'] ?? ''); ?>" placeholder="مثال: أحمد محمد" class="w-full px-3.5 py-3 border border-[#163A2E]/15 bg-[#F4F7F4] outline-none rounded-2xl text-sm focus:border-[#163A2E] focus:bg-white transition">
                </div>
                <div>
                    <label class="block text-[11px] font-bold text-[#182420] mb-1">رقم الموبايل (واتساب) *</label>
                    <input type="tel" name="phone" required dir="ltr" value="<?php echo htmlspecialchars($_POST['phone'] ?? ''); ?>" placeholder="01012345678" class="w-full px-3.5 py-3 border border-[#163A2E]/15 bg-[#F4F7F4] outline-none rounded-2xl text-sm text-right focus:border-[#163A2E] focus:bg-white transition">
                </div>
            </div>

            <div>
                <label class="block text-[11px] font-bold text-[#182420] mb-1">البريد الإلكتروني (لاسترجاع الحساب) *</label>
                <input type="email" name="email" required value="<?php echo htmlspecialchars($_POST['email'] ?? ''); ?>" placeholder="name@gmail.com" class="w-full px-3.5 py-3 border border-[#163A2E]/15 bg-[#F4F7F4] outline-none rounded-2xl text-sm focus:border-[#163A2E] focus:bg-white transition">
            </div>

            <div>
                <label class="block text-[11px] font-bold text-[#182420] mb-1">كلمة المرور (6 أحرف أو أكثر) *</label>
                <div class="relative">
                    <input type="password" id="reg-password" name="password" required minlength="6" placeholder="اختر كلمة مرور قوية" class="w-full px-3.5 py-3 pl-11 border border-[#163A2E]/15 bg-[#F4F7F4] outline-none rounded-2xl text-sm focus:border-[#163A2E] focus:bg-white transition">
                    <button type="button" onclick="const i=document.getElementById('reg-password');i.type=i.type==='password'?'text':'password';" class="absolute left-3.5 top-1/2 -translate-y-1/2 text-[#5B6B65] hover:text-[#163A2E]" aria-label="إظهار كلمة المرور">
                        <i class="fa-regular fa-eye text-sm"></i>
                    </button>
                </div>
            </div>

            <div class="pt-3 border-t border-gray-100 space-y-3">
                <div class="flex items-center justify-between">
                    <span class="text-xs font-bold text-[#163A2E]"><i class="fa-solid fa-location-dot text-[#C89B3C] ml-1"></i> عنوان التوصيل الافتراضي</span>
                    <span class="text-[10px] font-semibold bg-[#FFF8EB] text-[#8A6720] px-2.5 py-0.5 rounded-full border border-[#C89B3C]/30">القاهرة والجيزة فقط</span>
                </div>

                <select name="gov_id" class="w-full px-3.5 py-3 border border-[#163A2E]/15 bg-[#F4F7F4] outline-none rounded-2xl text-xs text-[#182420] focus:border-[#163A2E] focus:bg-white">
                    <option value="">اختر المحافظة (اختياري الآن)</option>
                    <?php foreach ($govs as $g): ?>
                        <option value="<?php echo $g['id']; ?>" <?php echo (($_POST['gov_id'] ?? '') == $g['id']) ? 'selected' : ''; ?>><?php echo htmlspecialchars($g['gov_name']); ?></option>
                    <?php endforeach; ?>
                </select>

                <input type="text" name="street" value="<?php echo htmlspecialchars($_POST['street'] ?? ''); ?>" placeholder="الشارع / المنطقة / الحي" class="w-full px-3.5 py-3 border border-[#163A2E]/15 bg-[#F4F7F4] outline-none rounded-2xl text-xs focus:border-[#163A2E] focus:bg-white transition">

                <div class="grid grid-cols-3 gap-2.5">
                    <input type="text" name="building" value="<?php echo htmlspecialchars($_POST['building'] ?? ''); ?>" placeholder="عمارة" class="w-full px-3 py-2.5 border border-[#163A2E]/15 bg-[#F4F7F4] outline-none rounded-xl text-xs text-center focus:border-[#163A2E] focus:bg-white">
                    <input type="text" name="floor" value="<?php echo htmlspecialchars($_POST['floor'] ?? ''); ?>" placeholder="دور" class="w-full px-3 py-2.5 border border-[#163A2E]/15 bg-[#F4F7F4] outline-none rounded-xl text-xs text-center focus:border-[#163A2E] focus:bg-white">
                    <input type="text" name="apartment" value="<?php echo htmlspecialchars($_POST['apartment'] ?? ''); ?>" placeholder="شقة" class="w-full px-3 py-2.5 border border-[#163A2E]/15 bg-[#F4F7F4] outline-none rounded-xl text-xs text-center focus:border-[#163A2E] focus:bg-white">
                </div>

                <input type="text" name="landmark" value="<?php echo htmlspecialchars($_POST['landmark'] ?? ''); ?>" placeholder="أقرب علامة مميزة (اختياري)" class="w-full px-3.5 py-2.5 border border-[#163A2E]/15 bg-[#F4F7F4] outline-none rounded-xl text-xs focus:border-[#163A2E] focus:bg-white">
            </div>

            <button type="submit" name="register_submit" class="w-full bg-[#163A2E] hover:bg-[#0E271E] text-white font-bold py-3.5 mt-2 rounded-full shadow-md transition text-sm cursor-pointer">
                إنشاء حسابي الآن
            </button>
        </form>

        <div class="mt-6 pt-5 border-t border-gray-100 text-center text-xs text-[#5B6B65]">
            عندك حساب بالفعل؟
            <a href="login.php<?php echo $safe_next !== 'index.php' ? '?next=' . urlencode($safe_next) : ''; ?>" class="text-[#163A2E] hover:text-[#C24B38] font-extrabold underline underline-offset-4 mr-1">تسجيل الدخول</a>
        </div>
    </div>
</div>

<?php include 'footer.php'; ?>
