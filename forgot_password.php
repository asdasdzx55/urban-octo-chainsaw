<?php
require_once 'config.php';

$error = '';
$success = '';
$step = 1; // 1: أدخل الإيميل لإرسال كود، 2: أدخل الكود + كلمة المرور الجديدة، 3: تم بنجاح
$google_client_id = trim((string)($settings['google_client_id'] ?? ''));

// إرسال كود تحقق من 6 أرقام إلى البريد الإلكتروني المسجل (مؤمّن ضد تغيير كلمة المرور بدون تحقق!)
if (isset($_POST['send_code_submit'])) {
    $email = strtolower(trim((string)($_POST['email'] ?? '')));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = "يرجى إدخال بريد إلكتروني صحيح.";
    } else {
        $stmt = $pdo->prepare("SELECT id, username, role, email FROM users WHERE LOWER(email) = ? LIMIT 1");
        $stmt->execute([$email]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($user && ($user['role'] ?? 'user') === 'admin') {
            $error = "لحماية الأمان، لا يمكن استعادة حساب الإدارة من هذه الصفحة.";
        } elseif ($user) {
            $code = (string)random_int(100000, 999999);
            $code_hash = password_hash($code, PASSWORD_DEFAULT);
            $expires = date('Y-m-d H:i:s', time() + 900); // 15 دقيقة

            $pdo->prepare("UPDATE users SET reset_token_hash = ?, reset_token_expires = ? WHERE id = ?")
                ->execute([$code_hash, $expires, $user['id']]);

            $_SESSION['reset_email'] = $email;

            $store_name = $settings['store_name'] ?? 'المنزل السوري';
            $from_email = 'no-reply@' . preg_replace('/^www\./', '', ($_SERVER['HTTP_HOST'] ?? 'syrianhouse.weptron.com'));
            $subject = "=?UTF-8?B?" . base64_encode("كود استعادة كلمة المرور - {$store_name}") . "?=";
            $body = "أهلاً بك في {$store_name}\n\n"
                  . "كود استعادة كلمة المرور الخاص بحسابك هو:\n\n"
                  . "    {$code}\n\n"
                  . "هذا الكود صالح لمدة 15 دقيقة فقط.\n"
                  . "إذا لم تطلب ذلك، يمكنك تجاهل هذه الرسالة بأمان.\n";
            $headers = "From: {$from_email}\r\n"
                     . "Content-Type: text/plain; charset=UTF-8\r\n";

            @mail($email, $subject, $body, $headers);
            $step = 2;
            $success = "لو الإيميل مسجل عندنا، أرسلنا لك كود تحقق من 6 أرقام. افتح بريدك (وجلّد Spam/الرسائل غير المرغوب فيها لو ما ظهرش).";
        } else {
            // نفس الرسالة حتى لا نكشف الإيميلات المسجلة
            $_SESSION['reset_email'] = $email;
            $step = 2;
            $success = "لو الإيميل مسجل عندنا، أرسلنا لك كود تحقق من 6 أرقام. افتح بريدك (وجلّد Spam لو ما ظهرش).";
        }
    }
}

// التحقق من الكود وتحديث كلمة المرور
if (isset($_POST['reset_submit'])) {
    $email = strtolower(trim((string)($_POST['email'] ?? $_SESSION['reset_email'] ?? '')));
    $code = trim((string)($_POST['reset_code'] ?? ''));
    $new_password = (string)($_POST['new_password'] ?? '');
    $confirm_password = (string)($_POST['confirm_password'] ?? '');

    if ($email === '' || $code === '') {
        $error = "يرجى إدخال البريد الإلكتروني وكود التحقق.";
        $step = 2;
    } elseif (strlen($new_password) < 6) {
        $error = "كلمة المرور الجديدة يجب ألا تقل عن 6 أحرف.";
        $step = 2;
    } elseif ($new_password !== $confirm_password) {
        $error = "كلمتا المرور غير متطابقتين.";
        $step = 2;
    } else {
        $stmt = $pdo->prepare("SELECT id, role, reset_token_hash, reset_token_expires FROM users WHERE LOWER(email) = ? LIMIT 1");
        $stmt->execute([$email]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);

        if (
            !$user ||
            ($user['role'] ?? 'user') === 'admin' ||
            empty($user['reset_token_hash']) ||
            empty($user['reset_token_expires']) ||
            strtotime($user['reset_token_expires']) < time() ||
            !password_verify($code, $user['reset_token_hash'])
        ) {
            $error = "كود التحقق غير صحيح أو انتهت صلاحيته. اطلب كوداً جديداً أو تواصل معنا واتساب.";
            $step = 2;
        } else {
            $new_hash = password_hash($new_password, PASSWORD_DEFAULT);
            $pdo->prepare("UPDATE users SET password = ?, reset_token_hash = NULL, reset_token_expires = NULL WHERE id = ?")
                ->execute([$new_hash, $user['id']]);
            unset($_SESSION['reset_email']);
            $success = "تم تغيير كلمة المرور بنجاح! يمكنك تسجيل الدخول الآن.";
            $step = 3;
        }
    }
}

include 'header.php';
$whatsapp_number = $settings['social_whatsapp'] ?? ($settings['contact_phone'] ?? '');
$cur_sn = $settings['store_name'] ?? 'المنزل السوري';
$wa_url = "https://wa.me/" . preg_replace('/[^0-9]/', '', $whatsapp_number) . "?text=" . urlencode("أهلاً متجر {$cur_sn}، محتاج مساعدة في استعادة حسابي.");
?>

<div class="min-h-[75vh] flex items-center justify-center py-12 px-4">
    <div class="w-full max-w-md bg-white p-7 sm:p-9 border border-[#163A2E]/12 shadow-[0_20px_50px_-20px_rgba(14,39,30,0.22)] rounded-[28px]">
        <div class="text-center mb-6">
            <span class="w-12 h-12 mx-auto mb-3 rounded-2xl bg-[#163A2E] text-[#E7CB82] flex items-center justify-center text-xl shadow-sm">
                <i class="fa-solid fa-key"></i>
            </span>
            <h2 class="text-2xl font-extrabold text-[#0E271E]">استعادة الحساب</h2>
            <p class="text-xs text-[#5B6B65] mt-1.5">
                <?php if ($step === 1): ?>استعد دخولك بسرعة عبر جوجل أو كود تحقق على إيميلك.<?php elseif ($step === 2): ?>أدخل الكود المرسل لبريدك وكلمة المرور الجديدة.<?php endif; ?>
            </p>
        </div>

        <?php if (!empty($error)): ?>
            <div class="bg-[#FFF1EE] text-[#C24B38] p-3.5 mb-5 text-xs border border-[#C24B38]/25 rounded-2xl font-semibold">
                <i class="fa-solid fa-circle-exclamation ml-1"></i> <?php echo htmlspecialchars($error); ?>
            </div>
        <?php endif; ?>
        <?php if (!empty($success)): ?>
            <div class="bg-emerald-50 text-emerald-800 p-3.5 mb-5 text-xs border border-emerald-200 rounded-2xl font-semibold">
                <i class="fa-solid fa-circle-check ml-1"></i> <?php echo htmlspecialchars($success); ?>
            </div>
        <?php endif; ?>

        <?php if ($step === 1 && $google_client_id !== ''): ?>
            <div class="bg-[#F4F7F4] border border-[#163A2E]/12 rounded-2xl p-4 mb-5 text-center">
                <p class="text-xs font-bold text-[#163A2E] mb-2.5">لو إيميلك Gmail، ادخل مباشرة بدون كلمة مرور:</p>
                <div id="g_id_onload" data-client_id="<?php echo htmlspecialchars($google_client_id); ?>" data-callback="handleGoogleRecover" data-auto_prompt="false"></div>
                <div class="flex justify-center">
                    <div class="g_id_signin" data-type="standard" data-size="large" data-theme="outline" data-text="continue_with" data-shape="pill" data-width="280" data-locale="ar"></div>
                </div>
            </div>
            <script src="https://accounts.google.com/gsi/client" async defer></script>
            <script>
                async function handleGoogleRecover(r) {
                    const res = await fetch('google_auth.php', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json' },
                        body: JSON.stringify({ credential: r.credential, next: 'profile.php' })
                    });
                    const d = await res.json();
                    if (d.success && d.redirect) location.href = d.redirect;
                    else alert(d.error || 'تعذر التحقق من حساب جوجل.');
                }
            </script>
        <?php endif; ?>

        <?php if ($step === 1): ?>
            <form method="POST" action="forgot_password.php" class="space-y-4">
                <div>
                    <label class="block text-[11px] font-bold text-[#182420] mb-1.5">البريد الإلكتروني المسجل *</label>
                    <input type="email" name="email" required placeholder="name@gmail.com" class="w-full px-4 py-3.5 border border-[#163A2E]/15 bg-[#F4F7F4] outline-none rounded-2xl text-sm focus:border-[#163A2E] focus:bg-white transition">
                </div>
                <button type="submit" name="send_code_submit" class="w-full bg-[#163A2E] hover:bg-[#0E271E] text-white font-bold py-3.5 rounded-full shadow transition text-sm cursor-pointer">
                    إرسال كود التحقق
                </button>
            </form>
        <?php elseif ($step === 2): ?>
            <form method="POST" action="forgot_password.php" class="space-y-3.5">
                <input type="hidden" name="email" value="<?php echo htmlspecialchars($_SESSION['reset_email'] ?? ($_POST['email'] ?? '')); ?>">
                <div>
                    <label class="block text-[11px] font-bold text-[#182420] mb-1">كود التحقق (6 أرقام) *</label>
                    <input type="text" name="reset_code" required maxlength="6" inputmode="numeric" dir="ltr" placeholder="123456" class="w-full px-4 py-3.5 border border-[#163A2E]/15 bg-[#F4F7F4] outline-none rounded-2xl text-lg tracking-[0.4em] text-center font-bold focus:border-[#163A2E] focus:bg-white">
                </div>
                <div>
                    <label class="block text-[11px] font-bold text-[#182420] mb-1">كلمة المرور الجديدة *</label>
                    <input type="password" name="new_password" required minlength="6" placeholder="6 أحرف أو أكثر" class="w-full px-4 py-3 border border-[#163A2E]/15 bg-[#F4F7F4] outline-none rounded-2xl text-sm focus:border-[#163A2E] focus:bg-white">
                </div>
                <div>
                    <label class="block text-[11px] font-bold text-[#182420] mb-1">تأكيد كلمة المرور *</label>
                    <input type="password" name="confirm_password" required minlength="6" placeholder="أعد كتابة كلمة المرور" class="w-full px-4 py-3 border border-[#163A2E]/15 bg-[#F4F7F4] outline-none rounded-2xl text-sm focus:border-[#163A2E] focus:bg-white">
                </div>
                <button type="submit" name="reset_submit" class="w-full bg-[#C89B3C] hover:bg-[#b5892f] text-[#0E271E] font-bold py-3.5 rounded-full shadow transition text-sm cursor-pointer">
                    تحديث كلمة المرور
                </button>
            </form>
        <?php else: ?>
            <a href="login.php" class="block w-full text-center bg-[#163A2E] hover:bg-[#0E271E] text-white font-bold py-3.5 rounded-full shadow transition text-sm">
                الذهاب لتسجيل الدخول
            </a>
        <?php endif; ?>

        <div class="mt-6 pt-5 border-t border-gray-100 text-center space-y-3">
            <a href="<?php echo htmlspecialchars($wa_url); ?>" target="_blank" class="inline-flex items-center gap-2 text-xs bg-emerald-50 hover:bg-emerald-100 text-emerald-800 px-5 py-2.5 rounded-full border border-emerald-200 font-bold transition">
                <i class="fa-brands fa-whatsapp text-sm"></i> مساعدة سريعة عبر واتساب
            </a>
            <div>
                <a href="login.php" class="text-xs text-[#5B6B65] hover:text-[#163A2E] font-semibold">العودة لصفحة الدخول</a>
            </div>
        </div>
    </div>
</div>

<?php include 'footer.php'; ?>
