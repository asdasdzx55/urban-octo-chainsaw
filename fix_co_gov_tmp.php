<?php
header('Content-Type: application/json; charset=utf-8');
if (($_GET['token'] ?? '') !== 'syrian_home_pos_secret_token_2026') { http_response_code(403); die(json_encode(['error' => 'Forbidden'])); }

$checkout = dirname(__DIR__) . '/checkout.php';
$raw = file_get_contents($checkout);
if ($raw === false) die(json_encode(['success' => false, 'error' => 'unreadable']));

$bak = $checkout . '.bak_before_gov_fix';
if (!file_exists($bak)) file_put_contents($bak, $raw);

$is_crlf = strpos($raw, "\r\n") !== false;
$txt = str_replace("\r\n", "\n", $raw);

$old = <<<'JS'
        if (matchedName) {
            for (let i = 0; i < select.options.length; i++) {
                const optName = select.options[i].getAttribute('data-name') || '';
                if (optName.includes(matchedName) || matchedName.includes(optName)) {
                    select.selectedIndex = i;
                    return;
                }
            }
        }

        // مطابقة عامة بديلة
        for (let i = 0; i < select.options.length; i++) {
            const optName = select.options[i].getAttribute('data-name') || '';
            if (!optName) continue;
            const cleanGov = optName.replace('محافظة', '').trim();
            if (target.includes(cleanGov.toLowerCase()) || cleanGov.toLowerCase().includes(stateName.toLowerCase())) {
                select.selectedIndex = i;
                return;
            }
        }
JS;

$new = <<<'JS'
        const normAr = (s) => String(s || '')
            .toLowerCase()
            .replace(/محافظة|governorate/g, '')
            .replace(/[أإآ]/g, 'ا')
            .replace(/ة/g, 'ه')
            .replace(/ى/g, 'ي')
            .trim();

        const normMatched = normAr(matchedName);
        if (normMatched) {
            for (let i = 0; i < select.options.length; i++) {
                const opt = select.options[i];
                const optName = (opt.getAttribute('data-name') || '').trim();
                if (!opt.value || !optName) continue;
                const normOpt = normAr(optName);
                if (!normOpt) continue;
                if (normOpt === normMatched || normOpt.includes(normMatched) || normMatched.includes(normOpt)) {
                    select.selectedIndex = i;
                    select.dispatchEvent(new Event('change'));
                    return;
                }
            }
        }

        // مطابقة عامة بديلة (بدون مطابقة نص فارغ أبداً)
        const normTarget = normAr(target);
        const normState = normAr(stateName);
        for (let i = 0; i < select.options.length; i++) {
            const opt = select.options[i];
            const optName = (opt.getAttribute('data-name') || '').trim();
            if (!opt.value || !optName) continue;
            const cleanGov = normAr(optName);
            if (!cleanGov) continue;
            if ((normTarget && normTarget.includes(cleanGov)) || (normState && (cleanGov.includes(normState) || normState.includes(cleanGov)))) {
                select.selectedIndex = i;
                select.dispatchEvent(new Event('change'));
                return;
            }
        }
JS;

$cnt = substr_count($txt, $old);
if ($cnt !== 1) {
    echo json_encode(['success' => false, 'error' => "expected 1 match, got $cnt"], JSON_UNESCAPED_UNICODE);
    exit;
}
$txt = str_replace($old, $new, $txt);
if ($is_crlf) $txt = str_replace("\n", "\r\n", $txt);
file_put_contents($checkout, $txt);
if (function_exists('opcache_invalidate')) @opcache_invalidate($checkout, true);
echo json_encode(['success' => true, 'patched' => true, 'crlf' => $is_crlf], JSON_UNESCAPED_UNICODE);
