<?php
/**
 * Syrian House Supermarket - Smart Syrian & Egyptian Dialect AI Assistant ("أبو النور")
 * Powered by Google Gemini API (gemini-3.5-flash-lite)
 * Reads live store catalog, categories, prices & policies directly from MySQL.
 */
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/storefront_helpers.php';
require_once __DIR__ . '/ai_helpers.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'reply' => 'طلب غير صالح يا غالي.'], JSON_UNESCAPED_UNICODE);
    exit;
}

// Parse JSON or form-encoded payload
$rawBody = file_get_contents('php://input');
$jsonBody = json_decode($rawBody, true);
if (is_array($jsonBody) && isset($jsonBody['message'])) {
    $user_msg = trim((string)$jsonBody['message']);
    $history = is_array($jsonBody['history'] ?? null) ? $jsonBody['history'] : [];
} else {
    $user_msg = trim((string)($_POST['message'] ?? ''));
    $historyRaw = $_POST['history'] ?? '';
    $history = is_string($historyRaw) && $historyRaw !== '' ? (json_decode($historyRaw, true) ?: []) : [];
}

if ($user_msg === '') {
    echo json_encode(['success' => false, 'reply' => 'اكتبلي شو بخاطرك يا غالي وأنا بخدمتك!'], JSON_UNESCAPED_UNICODE);
    exit;
}

if (mb_strlen($user_msg, 'UTF-8') > 500) {
    $user_msg = mb_substr($user_msg, 0, 500, 'UTF-8');
}

// Check enablement & server-side key
$api_key = getGeminiApiKey();
if (empty($api_key) || ($settings['ai_chat_enabled'] ?? '1') !== '1') {
    echo json_encode([
        'success' => false,
        'reply' => 'يا هلا فيك! المساعد الذكي عم ياخد استراحة قصيرة هلق، بس فيك تتواصل معنا مباشرة عالواتساب أو الهاتف وبنخدمك من عيوننا!'
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

// Lightweight session rate limiting (max 25 messages per 2 minutes)
if (session_status() === PHP_SESSION_ACTIVE) {
    $now = time();
    $hits = array_filter($_SESSION['ai_chat_hits'] ?? [], function ($ts) use ($now) {
        return ($now - (int)$ts) < 120;
    });
    if (count($hits) >= 25) {
        echo json_encode([
            'success' => false,
            'reply' => 'الله يسعدك يا غالي، استنانا لحظات قليلة وارجع اسألني تكرم عينك!'
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $hits[] = $now;
    $_SESSION['ai_chat_hits'] = array_values($hits);
}

$store_name = $settings['store_name'] ?? 'المنزل السوري';
$store_desc = $settings['store_description'] ?? 'سوبر ماركت المنزل السوري للمنتجات الغذائية والمؤونة الشامية الأصيلة';
$currency = $settings['store_currency'] ?? 'ج.م';
$contact_phone = $settings['contact_phone'] ?? '';
$whatsapp = $settings['social_whatsapp'] ?? $contact_phone;
$instapay = ($settings['instapay_enabled'] ?? '0') === '1' ? ($settings['instapay_address'] ?? '') : '';
$vodafone = ($settings['vodafone_cash_enabled'] ?? '0') === '1' ? ($settings['vodafone_cash_number'] ?? '') : '';
$km_base = $settings['km_base_min_price'] ?? '25';
$km_rate = $settings['km_rate'] ?? '5';
$shipping_policy = mb_substr(trim((string)($settings['policy_shipping'] ?? '')), 0, 500, 'UTF-8');
$return_policy = mb_substr(trim((string)($settings['policy_return'] ?? '')), 0, 350, 'UTF-8');

// Normalize Arabic for smarter product keyword matching (Syrian & Egyptian synonyms!)
function normalizeArQuery(string $s): string {
    $s = mb_strtolower($s, 'UTF-8');
    $s = str_replace(['أ', 'إ', 'آ', 'ٱ'], 'ا', $s);
    $s = str_replace('ة', 'ه', $s);
    $s = str_replace('ى', 'ي', $s);
    $s = preg_replace('/[^\p{Arabic}\p{L}\p{N}\s]+/u', ' ', $s);
    return trim(preg_replace('/\s+/u', ' ', $s));
}

$stopWords = [
    'شو', 'ايه', 'في', 'عندكم', 'عندكو', 'عندكن', 'موجود', 'متوفر', 'بكام', 'قديش', 'كام', 'سعر', 'اسعار',
    'بدي', 'عايز', 'عاوز', 'اريد', 'محتاج', 'ممكن', 'لو', 'سمحت', 'يا', 'غالي', 'معلم', 'من', 'على', 'في',
    'عن', 'هل', 'هذا', 'هادا', 'ده', 'دي', 'اللي', 'يلي', 'كل', 'كم', 'او', 'و', 'بس', 'كمان', 'اقترحلي',
    'احسن', 'افضل', 'عندك', 'معاك', 'هات', 'اعطيني', 'اديني', 'ابي', 'وش', 'شوفت', 'فين', 'وين'
];

// Expand common Syrian <-> Egyptian culinary synonyms
$synonymMap = [
    'بندوره' => ['طماطم', 'بندورة', 'صلصة'],
    'طماطم' => ['بندورة', 'دبس بندورة', 'صلصة'],
    'فليفله' => ['فلفل', 'فليفلة'],
    'فلفل' => ['فليفلة', 'دبس فليفلة'],
    'جبنه' => ['جبن', 'جبنة', 'شلل', 'حلوم', 'فيتا', 'قشقوان'],
    'جبن' => ['جبنة', 'شلل', 'حلوم', 'فيتا'],
    'قهوه' => ['بن', 'حموي', 'شامي'],
    'بن' => ['بن', 'حموي', 'شامي', 'قهوة'],
    'مكرونه' => ['معكرونة', 'معكرونه', 'ايطاليانو'],
    'معكرونه' => ['معكرونة', 'ايطاليانو'],
    'رز' => ['رز', 'أرز', 'بسمتي'],
    'ارز' => ['رز', 'بسمتي'],
    'زيت' => ['زيت', 'زيتون', 'عفرين', 'كريستال'],
    'زيتون' => ['زيتون', 'عطون'],
    'مكدوس' => ['مكدوس'],
    'مشمش' => ['مربى', 'مشمش'],
    'حلاوه' => ['حلاوة', 'طحينية'],
    'معمول' => ['معمول', 'برازق'],
    'سمنه' => ['سمن', 'سمنة'],
    'سمن' => ['سمن', 'سمنة'],
    'تونه' => ['تونا', 'تونة'],
    'تونا' => ['تونا', 'تونة'],
    'لبنه' => ['لبنة', 'لبنه'],
    'حليب' => ['حليب', 'لبن', 'المراعي', 'جهينة'],
    'لبن' => ['حليب', 'لبن', 'المراعي', 'جهينة'],
    'مشروبات' => ['عصير', 'متة', 'بيبوري'],
    'مته' => ['متة', 'خارطة', 'الاموي', 'بيبوري'],
    'فطر' => ['فطر', 'ماشروم', 'توليدو'],
    'مشروم' => ['فطر', 'ماشروم'],
    'عدس' => ['عدس', 'برغل', 'فريكة'],
    'برغل' => ['برغل', 'عدس', 'فريكة'],
    'فريكه' => ['فريكة', 'برغل'],
    'زعتر' => ['زعتر'],
    'فستق' => ['فستق', 'لوز', 'مكسرات'],
    'لوز' => ['لوز', 'فستق', 'مكسرات'],
    'عصير' => ['عصير', 'المراعي', 'بيتي'],
    'لانشون' => ['لانشون', 'زوان', 'زينة', 'هنا', 'درة'],
    'صابون' => ['صابون', 'معطر', 'مدهش'],
    'منظفات' => ['مدهش', 'معطر', 'ساربيكس', 'معجون'],
    'خل' => ['خل', 'هاينز', 'يمامة'],
    'رمان' => ['رمان', 'دبس الرمان'],
    'كاتشب' => ['كاتشب', 'كتشب'],
];

$normMsg = normalizeArQuery($user_msg);
$rawWords = array_filter(explode(' ', $normMsg), function ($w) use ($stopWords) {
    return mb_strlen($w, 'UTF-8') >= 2 && !in_array($w, $stopWords, true);
});

$searchTerms = [];
foreach ($rawWords as $w) {
    $stripped = preg_replace('/^ال/u', '', $w);
    $searchTerms[] = $stripped;
    if (isset($synonymMap[$stripped])) {
        foreach ($synonymMap[$stripped] as $syn) {
            $searchTerms[] = $syn;
        }
    }
    if (isset($synonymMap[$w])) {
        foreach ($synonymMap[$w] as $syn) {
            $searchTerms[] = $syn;
        }
    }
}
$searchTerms = array_values(array_unique(array_filter($searchTerms)));
$searchTerms = array_slice($searchTerms, 0, 8);

// Fetch categories
$cats = [];
try {
    $cats = $pdo->query("SELECT name FROM categories WHERE parent_id IS NULL ORDER BY name ASC LIMIT 25")->fetchAll(PDO::FETCH_COLUMN);
} catch (Throwable $e) {}

// Fetch balanced matched products per keyword so multi-item questions (e.g. "زيت زيتون وبن الحموي") match all requested items
$matched_prods = [];
$seen_ids = [];
if (!empty($searchTerms)) {
    try {
        $stmt = $pdo->prepare("SELECT p.id, p.name, p.price, p.old_price, p.category, p.is_weight_based, p.stock
                FROM products p
                WHERE " . storefrontVisibleProductSql('p') . " AND (p.name LIKE ? OR p.category LIKE ? OR COALESCE(p.description,'') LIKE ?)
                ORDER BY (p.image_url IS NOT NULL AND p.image_url != '') DESC, p.id DESC
                LIMIT 4");
        foreach ($searchTerms as $term) {
            if (count($matched_prods) >= 16) break;
            $like = '%' . $term . '%';
            $stmt->execute([$like, $like, $like]);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                if (!isset($seen_ids[$row['id']])) {
                    $seen_ids[$row['id']] = true;
                    $matched_prods[] = $row;
                    if (count($matched_prods) >= 16) break;
                }
            }
        }
    } catch (Throwable $e) {}
}

$featured_prods = [];
try {
    $featured_prods = $pdo->query("SELECT id, name, price, old_price, category, is_weight_based FROM products WHERE " . storefrontVisibleProductSql() . " AND image_url IS NOT NULL AND image_url != '' ORDER BY id DESC LIMIT 10")->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {}

$formatProdLine = function (array $p) use ($currency): string {
    $unit = !empty($p['is_weight_based']) ? '/ كيلو' : '/ قطعة';
    $old = (!empty($p['old_price']) && (float)$p['old_price'] > (float)$p['price'])
        ? " (بدل {$p['old_price']} {$currency})"
        : '';
    return "- {$p['name']} | القسم: {$p['category']} | السعر: {$p['price']} {$currency} {$unit}{$old} | الرابط: product.php?id={$p['id']}";
};

$matchedText = "";
foreach ($matched_prods as $p) {
    $matchedText .= $formatProdLine($p) . "\n";
}
$featuredText = "";
foreach ($featured_prods as $p) {
    $featuredText .= $formatProdLine($p) . "\n";
}

$payMethods = ['الدفع نقداً (كاش) عند استلام الأوردر فقط'];

$system_prompt = "أنت المساعد الذكي لسوبر ماركت \"{$store_name}\" في مصر (متخصص بالمنتجات الغذائية والمؤونة السورية والشامية والمواد التموينية). عرّف عن نفسك باسم المتجر فقط \"{$store_name}\" أو \"مساعد {$store_name}\" ولا تستخدم أي اسم شخصي آخر.

شخصيتك واللهجة (مهم جداً!):
- تحكي بشكل أساسي بلهجة **سورية شامية دافئة ومرحة ومحترمة** (مثل: يا مية هلا، أهلين وسهلين، تكرم عينك، أبشر، شي فاخر عالآخر، لعيونك، هلق، بدك، كتير، من عيوننا، البيت بيتك).
- بنفس الوقت تفهم اللهجة **المصرية** 100% وتدمج كلمات سهلة ومألوفة للمصريين (أو إذا الزبون حكى مصري واضح وطلب/ارتاح بالمصري، ترد بلهجة قريبة محبّبة تجمع الدفء السوري والوضوح المصري بحيث السوري والمصري الاتنين يفهموا عليك ويفرحوا فيك!).
- ردودك مختصرة وذكية ومرتّبة (2 إلى 5 أسطر تقريباً إلا لو سأل عن وصفة/تفاصيل كاملة).
- لا تستخدم كلاماً آلياً رسمياً بارداً أبداً — خليك متل صاحب الدكانة الشامية الأصيلة اللي بيستقبل ضيوفه بابتسامة.

بيانات المتجر الحقيقية (التزم فيها حرفياً وممنوع تأليف أسعار أو منتجات غير موجودة):
- اسم المتجر: {$store_name}
- نبذة: {$store_desc}
- الأقسام المتوفرة: " . implode('، ', $cats) . "
- طرق الدفع المتاحة: الدفع نقداً (كاش) عند استلام الأوردر فقط (لا يوجد دفع أونلاين أو تحويل مسبق حالياً لأن مبلغ الأوردر تقريبي).
- نطاق التوصيل: حالياً التوصيل داخل **القاهرة والجيزة ومدينة العبور والعاشر من رمضان فقط** (مع 6 أكتوبر والشيخ زايد — ولا يوجد توصيل لباقي المحافظات حالياً، اعتذر بلطف لو سأل عن محافظة أخرى).
- رسوم التوصيل: تبدأ من {$km_base} {$currency} (حسب المسافة {$km_rate} {$currency}/كم داخل مناطق التغطية).
- الهاتف / واتساب: {$whatsapp}
- سياسة الشحن: {$shipping_policy}
- سياسة الاسترجاع: {$return_policy}
- قاعدة مهمة جداً عن الأوزان والمبلغ والمخزون: وضّح دائماً بلطف إن **مبلغ الأوردر المعروض بالموقع تقريبي**، لأن المنتجات اللي بتتباع بالوزن (مثل ربع كيلو أو نص كيلو) ممكن تفرق كام جرام زيادة أو نقص حسب التقطيع والوزن الفعلي، وفي أصناف لسه بنحدّث كمياتها في المخزون — فالفريق بيجهّز الطلب ويتواصل لتأكيد المبلغ النهائي أو أي بديل قبل التوصيل، وعشان كده الدفع كاش عند الاستلام فقط.

";

if ($matchedText !== '') {
    $system_prompt .= "نتائج مطابقة من قاعدة بيانات المتجر لسؤال العميل:\n{$matchedText}\n";
} else {
    $system_prompt .= "ملاحظة: لم تظهر مطابقة مباشرة لاسم منتج معيّن في سؤال العميل.\n";
}

if ($featuredText !== '') {
    $system_prompt .= "عينة من أحدث المنتجات المتوفرة بالمتجر (بالصور):\n{$featuredText}\n";
}

$system_prompt .= "قواعد التنسيق:
- لما تذكر منتج متوفر من القائمة فوق، اكتب رابطه بصيغة Markdown هكذا تماماً: [اسم المنتج](product.php?id=الرقم) عشان الزبون يضغط عليه ويروح للمنتج فوراً!
- لا تخترع روابط غير الموجودة في البيانات.
- ممنوع ذكر أي بيانات تقنية داخلية أو مفاتيح API.
- إذا ما لقيت المنتج المذكور في النتائج، اعتذر بلطف وقول إنو فيك تدور بصفحة المتجر [تصفح المتجر](shop.php) أو تتواصل معنا عالواتساب وبندبرلك ياه إن شاء الله.";

// Build multi-turn Gemini contents
$contents = [];
$cleanHistory = array_slice($history, -6);
foreach ($cleanHistory as $h) {
    $role = ($h['role'] ?? '') === 'model' ? 'model' : 'user';
    $txt = trim((string)($h['text'] ?? ''));
    if ($txt !== '') {
        $contents[] = [
            'role' => $role,
            'parts' => [['text' => mb_substr($txt, 0, 500, 'UTF-8')]]
        ];
    }
}
$contents[] = [
    'role' => 'user',
    'parts' => [['text' => $user_msg]]
];

$url = 'https://generativelanguage.googleapis.com/v1beta/models/' . GEMINI_DEFAULT_MODEL . ':generateContent?key=' . urlencode($api_key);
$payload = [
    'systemInstruction' => [
        'parts' => [['text' => $system_prompt]]
    ],
    'contents' => $contents,
    'generationConfig' => [
        'temperature' => 0.75,
        'maxOutputTokens' => 450,
    ]
];

$res = callGeminiApiWithRetry($url, $payload, 2);

if (!empty($res['error']) || $res['http_code'] !== 200 || empty($res['response'])) {
    echo json_encode([
        'success' => false,
        'reply' => 'يا غالي صار عندي زحمة صغيرة عالشبكة هلق، جرب تبعتلي سؤالك كمان مرة أو راسلنا عالواتساب وبنكون بخدمتك فوراً!'
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

$data = json_decode($res['response'], true);
$reply = trim((string)($data['candidates'][0]['content']['parts'][0]['text'] ?? ''));
if ($reply === '') {
    $reply = 'تكرم عينك يا غالي، ما قدرت افهم طلبك تمام، ممكن توضحلي شو الصنف أو الاستفسار اللي بدك ياه؟';
}

echo json_encode([
    'success' => true,
    'reply' => $reply
], JSON_UNESCAPED_UNICODE);
exit;
