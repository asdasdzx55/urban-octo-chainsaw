<?php
/**
 * Syrian House Supermarket - Smart Syrian & Egyptian Dialect AI Assistant ("مساعد المنزل السوري")
 * Powered by Google Gemini API (gemini-3.5-flash-lite)
 * Reads live store catalog, reorganized categories, prices & policies directly from MySQL.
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
$km_base = $settings['km_base_min_price'] ?? '35';
$km_rate = $settings['km_rate'] ?? '10';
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

// Expand common Syrian <-> Egyptian culinary & reorganized-category synonyms
$synonymMap = [
    'اجبان' => ['مشللة', 'مسنرة', 'شلل', 'حلوم', 'قشقوان', 'نابلسية', 'لبنة', 'جميد', 'جبنة', 'عكاوي'],
    'جبنه' => ['مشللة', 'مسنرة', 'شلل', 'حلوم', 'قشقوان', 'نابلسية', 'لبنة', 'جبنة', 'جميد'],
    'جبن' => ['مشللة', 'مسنرة', 'شلل', 'حلوم', 'قشقوان', 'نابلسية', 'لبنة', 'جبنة', 'جميد'],
    'البان' => ['لبنة', 'لبن', 'زبادي', 'حليب', 'جميد'],
    'مشلل' => ['مشللة', 'مسنرة', 'شلل'],
    'مشلله' => ['مشللة', 'مسنرة', 'شلل'],
    'مسنر' => ['مسنرة', 'مشللة', 'شلل'],
    'مسنره' => ['مسنرة', 'مشللة', 'شلل'],
    'شلل' => ['شلل', 'مشللة', 'مسنرة'],
    'حلوم' => ['حلوم', 'مجدل', 'قبرصي'],
    'قشقوان' => ['قشقوان'],
    'نابلسي' => ['نابلسية'],
    'نابلسيه' => ['نابلسية'],
    'عكاوي' => ['عكاوي'],
    'شنكليش' => ['شنكليش'],
    'جميد' => ['جميد'],
    'موزاريلا' => ['موزريلا', 'موزاريلا'],
    'موزريلا' => ['موزريلا', 'موزاريلا'],
    'فطور' => ['مشللة', 'مسنرة', 'حلوم', 'قشقوان', 'نابلسية', 'لبنة', 'زيتون', 'عفرين', 'مكدوس', 'حلاوة'],
    'بندوره' => ['طماطم', 'بندورة', 'صلصة'],
    'طماطم' => ['بندورة', 'دبس بندورة', 'صلصة'],
    'فليفله' => ['فلفل', 'فليفلة'],
    'فلفل' => ['فليفلة', 'دبس فليفلة'],
    'قهوه' => ['بن', 'الحموي', 'حموي', 'شامي', 'قهوة'],
    'بن' => ['بن', 'الحموي', 'حموي', 'شامي', 'قهوة'],
    'مكرونه' => ['معكرونة', 'معكرونه', 'ايطاليانو'],
    'معكرونه' => ['معكرونة', 'ايطاليانو'],
    'رز' => ['رز', 'أرز', 'بسمتي'],
    'ارز' => ['رز', 'بسمتي'],
    'زيت' => ['زيتون', 'عفرين', 'زيت', 'كريستال'],
    'زيوت' => ['زيت', 'زيتون', 'عفرين'],
    'زيتون' => ['زيتون', 'عطون'],
    'مكدوس' => ['مكدوس'],
    'مربي' => ['مربى', 'مشمش'],
    'مشمش' => ['مربى', 'مشمش'],
    'حلاوه' => ['حلاوة', 'طحينية'],
    'طحينه' => ['طحينة', 'حلاوة'],
    'معمول' => ['معمول', 'برازق'],
    'حلويات' => ['معمول', 'برازق', 'بقلاوة', 'حلاوة', 'غريبة', 'وربات'],
    'سمنه' => ['سمن', 'سمنة'],
    'سمن' => ['سمن', 'سمنة'],
    'تونه' => ['تونا', 'تونة'],
    'تونا' => ['تونا', 'تونة'],
    'لبنه' => ['لبنة', 'كرات'],
    'حليب' => ['حليب', 'لبن', 'المراعي', 'جهينة', 'لمار'],
    'لبن' => ['لبن', 'حليب', 'زبادي'],
    'زبادي' => ['زبادي', 'لبن'],
    'مشروبات' => ['عصير', 'متة', 'بيبوري', 'شراب'],
    'مته' => ['متة', 'خارطة', 'الاموي', 'بيبوري'],
    'شاي' => ['شاي', 'زهورات'],
    'فطر' => ['فطر', 'ماشروم', 'توليدو'],
    'مشروم' => ['فطر', 'ماشروم'],
    'عدس' => ['عدس', 'برغل', 'فريكة'],
    'برغل' => ['برغل', 'عدس', 'فريكة'],
    'فريكه' => ['فريكة', 'برغل'],
    'زعتر' => ['زعتر'],
    'فستق' => ['فستق', 'لوز', 'مكسرات'],
    'لوز' => ['لوز', 'فستق', 'مكسرات'],
    'مكسرات' => ['مكسرات', 'فستق', 'لوز', 'كاجو', 'بندق'],
    'تمر' => ['تمر', 'تمور', 'عجوة', 'رطب'],
    'تمور' => ['تمور', 'تمر', 'عجوة', 'رطب'],
    'عسل' => ['عسل'],
    'مخلل' => ['مخلل', 'كبيس', 'لفت', 'خيار'],
    'مخللات' => ['مخلل', 'كبيس', 'لفت', 'خيار'],
    'كبيس' => ['مخلل', 'كبيس', 'لفت'],
    'عصير' => ['عصير', 'المراعي', 'بيتي'],
    'لانشون' => ['لانشون', 'زوان', 'زينة', 'هنا', 'درة'],
    'صابون' => ['صابون', 'معطر', 'مدهش', 'غار'],
    'منظفات' => ['صابون', 'مدهش', 'معطر', 'ساربيكس'],
    'خل' => ['خل', 'هاينز', 'يمامة'],
    'رمان' => ['رمان', 'دبس الرمان'],
    'كاتشب' => ['كاتشب', 'كتشب'],
];

// Map normalized Syrian/Egyptian keywords directly to the live reorganized top-level categories
$categoryKeywordMap = [
    'أجبان وألبان' => ['اجبان', 'الاجبان', 'جبنه', 'جبن', 'جبنة', 'البان', 'الالبان', 'مشلل', 'مشلله', 'مسنر', 'مسنره', 'شلل', 'حلوم', 'قشقوان', 'نابلسي', 'نابلسيه', 'لبنه', 'عكاوي', 'جميد', 'شنكليش', 'زبادي', 'حليب', 'لبن', 'فيتا', 'شيدر', 'رومي', 'موزريلا', 'موزاريلا', 'قريشه'],
    'زيت' => ['زيت', 'زيوت', 'عفرين'],
    'زيتون' => ['زيتون', 'عطون'],
    'السمن' => ['سمن', 'سمنه'],
    'مشروبات ساخنة' => ['قهوه', 'بن', 'حموي', 'الحموي', 'مته', 'شاي', 'نسكافيه', 'كابتشينو', 'زهورات', 'ساخنه'],
    'مشروبات' => ['مشروبات', 'عصير', 'عصاير', 'بيبوري', 'كولا'],
    'حبوب و بقوليات' => ['حبوب', 'بقوليات', 'بقول', 'رز', 'ارز', 'بسمتي', 'برغل', 'فريكه', 'عدس', 'حمص', 'فول', 'فاصوليا', 'معكرونه', 'مكرونه', 'شعيريه', 'سميد', 'دقيق'],
    'معلبات' => ['معلبات', 'دبس', 'بندوره', 'طماطم', 'صلصه', 'تونا', 'تونه', 'فطر', 'ماشروم', 'مشروم', 'لانشون', 'سردين', 'طحينه', 'حلاوه', 'مكدوس', 'كاتشب', 'مايونيز'],
    'حلويات شامية' => ['حلويات', 'حلو', 'معمول', 'برازق', 'بقلاوه', 'غريبه', 'وربات', 'هريسه', 'راحه'],
    'حلويات ضيافة' => ['ضيافه', 'شوكولا', 'شوكولاته', 'بسكوت', 'بسكويت', 'ويفر', 'مولتو'],
    'مكسرات' => ['مكسرات', 'فستق', 'لوز', 'كاجو', 'بندق', 'جوز'],
    'تمور' => ['تمور', 'تمر', 'عجوه', 'رطب', 'بلح'],
    'مخلل' => ['مخلل', 'مخللات', 'كبيس', 'طرشي', 'لفت'],
    'توابل' => ['توابل', 'بهارات', 'زعتر', 'سماق', 'كمون', 'فلفل', 'قرفه', 'هيل', 'كركم'],
    'عسل' => ['عسل'],
    'مربى' => ['مربي', 'مربيات'],
    'صابون' => ['صابون', 'منظفات', 'غسيل', 'شامبو', 'معطر', 'غار'],
    'مناديل' => ['مناديل', 'فاين', 'فويل'],
    'مجمدات' => ['مجمدات', 'مجمد', 'فروزن', 'ملوخيه', 'باميه', 'بازيلاء', 'ناجتس'],
    'مخبوزات' => ['مخبوزات', 'خبز', 'عيش', 'كعك', 'قرشله', 'بقسماط', 'توست'],
    'مياه' => ['مياه', 'ميه', 'ماء'],
    'سكر' => ['سكر'],
    'نحيات' => ['نحيات', 'شيبس', 'سناكس', 'مقرمشات'],
];

$normMsg = normalizeArQuery($user_msg);
$rawWords = array_filter(explode(' ', $normMsg), function ($w) use ($stopWords) {
    return mb_strlen($w, 'UTF-8') >= 2 && !in_array($w, $stopWords, true);
});

$strippedWords = [];
$searchTerms = [];
foreach ($rawWords as $w) {
    $stripped = preg_replace('/^ال/u', '', $w);
    $strippedWords[] = $stripped;
    $strippedWords[] = $w;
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
$strippedWords = array_values(array_unique(array_filter($strippedWords)));
$searchTerms = array_values(array_unique(array_filter($searchTerms)));
$searchTerms = array_slice($searchTerms, 0, 12);

// Fetch live top-level categories
$cats = [];
try {
    $cats = $pdo->query("SELECT name FROM categories WHERE parent_id IS NULL ORDER BY name ASC LIMIT 30")->fetchAll(PDO::FETCH_COLUMN);
} catch (Throwable $e) {}

// Detect target categories mentioned by the user (handles plural/Syrian/Egyptian terms + "فطور")
$detectedCategories = [];
$isBreakfastQuery = in_array('فطور', $strippedWords, true) || in_array('فطار', $strippedWords, true);
if ($isBreakfastQuery) {
    $detectedCategories = ['أجبان وألبان', 'زيت', 'زيتون', 'معلبات'];
}
$normWithoutOliveOil = preg_replace('/زيت\s+(?:ال)?زيتون/u', ' ', $normMsg);
$stillMentionsOlives = (mb_strpos($normWithoutOliveOil, 'زيتون', 0, 'UTF-8') !== false || in_array('عطون', $strippedWords, true));
foreach ($categoryKeywordMap as $catName => $kwList) {
    // Avoid pulling jars of olives solely when user specifically asked for olive oil
    if ($catName === 'زيتون' && !$stillMentionsOlives) {
        continue;
    }
    foreach ($kwList as $kw) {
        if (in_array($kw, $strippedWords, true)) {
            $detectedCategories[] = $catName;
            break;
        }
    }
}
foreach ($cats as $liveCat) {
    $normCat = normalizeArQuery($liveCat);
    if ($normCat !== '' && mb_strpos($normMsg, $normCat, 0, 'UTF-8') !== false) {
        $detectedCategories[] = $liveCat;
    }
}
$detectedCategories = array_values(array_unique($detectedCategories));

// Smart ranking: prioritize authentic Syrian cheeses & weight-based specialty items over generic single-pack feta/milk
$cheesePriorityOrder = "
    CASE
        WHEN p.name LIKE '%مشلل%' OR p.name LIKE '%مسنر%' OR p.name LIKE '%شلل%' THEN 0
        WHEN p.name LIKE '%حلوم%' THEN 1
        WHEN p.name LIKE '%قشقوان%' THEN 2
        WHEN p.name LIKE '%نابلس%' THEN 3
        WHEN p.name LIKE '%لبنة%' OR p.name LIKE '%لبنه%' THEN 4
        WHEN p.name LIKE '%عكاو%' OR p.name LIKE '%شنكليش%' THEN 5
        WHEN p.name LIKE '%جميد%' THEN 6
        WHEN p.name LIKE '%زبادي عربي%' OR p.name LIKE '%لبن عربي%' THEN 7
        WHEN p.name LIKE '%فيتا%' OR p.name LIKE '%مراعي%' OR p.name LIKE '%حليب%' THEN 9
        ELSE 8
    END ASC,
    p.is_weight_based DESC,
    (p.stock > 0) DESC,
    p.id ASC
";

$defaultPriorityOrder = "
    p.is_weight_based DESC,
    (p.stock > 0) DESC,
    p.id DESC
";

$matched_prods = [];
$seen_ids = [];
$zeroPhotoCatsNote = [];
$maxTotalMatched = 32;

// Step A: Category-level balanced fetch (returns FULL authentic variety for category questions like "شو عندكن أجبان؟")
if (!empty($detectedCategories)) {
    $perCatLimit = count($detectedCategories) === 1 ? 25 : ($isBreakfastQuery ? 8 : 10);
    try {
        foreach ($detectedCategories as $catName) {
            if (count($matched_prods) >= $maxTotalMatched) break;
            $orderSql = ($catName === 'أجبان وألبان') ? $cheesePriorityOrder : $defaultPriorityOrder;
            $catStmt = $pdo->prepare("SELECT p.id, p.name, p.price, p.old_price, p.category, p.is_weight_based, p.stock
                    FROM products p
                    WHERE " . storefrontVisibleProductSql('p') . " AND p.category = ?
                    ORDER BY {$orderSql}
                    LIMIT {$perCatLimit}");
            $catStmt->execute([$catName]);
            $catRows = $catStmt->fetchAll(PDO::FETCH_ASSOC);

            if (empty($catRows)) {
                $cntStmt = $pdo->prepare("SELECT COUNT(*) FROM products WHERE category = ?");
                $cntStmt->execute([$catName]);
                $inStoreCnt = (int)$cntStmt->fetchColumn();
                if ($inStoreCnt > 0) {
                    $zeroPhotoCatsNote[] = "{$catName} ({$inStoreCnt} صنف متاح في المحل وقيد التصوير للرفع على الموقع)";
                }
            } else {
                foreach ($catRows as $row) {
                    if (!isset($seen_ids[$row['id']])) {
                        $seen_ids[$row['id']] = true;
                        $matched_prods[] = $row;
                        if (count($matched_prods) >= $maxTotalMatched) break;
                    }
                }
            }
        }
    } catch (Throwable $e) {}
}

// Step B: Direct keyword search for specific items (e.g. "بن الحموي", "زيت عفرين", "مكدوس")
if (!empty($searchTerms) && count($matched_prods) < $maxTotalMatched) {
    $perTermLimit = empty($detectedCategories) ? 10 : 6;
    try {
        $stmt = $pdo->prepare("SELECT p.id, p.name, p.price, p.old_price, p.category, p.is_weight_based, p.stock
                FROM products p
                WHERE " . storefrontVisibleProductSql('p') . " AND (p.name LIKE ? OR p.category LIKE ? OR COALESCE(p.description,'') LIKE ?)
                ORDER BY {$cheesePriorityOrder}
                LIMIT {$perTermLimit}");
        foreach ($searchTerms as $term) {
            if (count($matched_prods) >= $maxTotalMatched) break;
            $like = '%' . $term . '%';
            $stmt->execute([$like, $like, $like]);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                if (!isset($seen_ids[$row['id']])) {
                    $seen_ids[$row['id']] = true;
                    $matched_prods[] = $row;
                    if (count($matched_prods) >= $maxTotalMatched) break;
                }
            }
        }
    } catch (Throwable $e) {}
}

// Featured products prioritize real photographed Syrian staples (not just highest ID)
$featured_prods = [];
try {
    $featured_prods = $pdo->query("SELECT p.id, p.name, p.price, p.old_price, p.category, p.is_weight_based, p.stock
        FROM products p
        WHERE " . storefrontVisibleProductSql('p') . "
        ORDER BY
            CASE
                WHEN p.name LIKE '%مشلل%' OR p.name LIKE '%مسنر%' OR p.name LIKE '%حلوم%' OR p.name LIKE '%قشقوان%' OR p.name LIKE '%عفرين%' OR p.name LIKE '%حموي%' THEN 0
                ELSE 1
            END ASC,
            p.is_weight_based DESC,
            p.id DESC
        LIMIT 10")->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {}

$formatProdLine = function (array $p) use ($currency): string {
    $unit = !empty($p['is_weight_based']) ? '/ كيلو (يباع بالوزن: ربع/نص/كيلو)' : '/ قطعة';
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
- ردودك ذكية ومرتّبة (2 إلى 5 أسطر للأسئلة السريعة، أما إذا سأل عن قسم كامل متل الأجبان أو الزيوت أو فطور شامي فاعرضله قائمة نقاط أنيقة وشاملة بأغلب الأصناف الشامية الأصيلة المتوفرة).
- لا تستخدم كلاماً آلياً رسمياً بارداً أبداً — خليك متل صاحب الدكانة الشامية الأصيلة اللي بيستقبل ضيوفه بابتسامة.

بيانات المتجر الحقيقية (التزم فيها حرفياً وممنوع تأليف أسعار أو منتجات أو أسماء غير موجودة):
- اسم المتجر: {$store_name}
- نبذة: {$store_desc}
- الأقسام المتوفرة (بعد التحديث وإعادة الترتيب): " . implode('، ', $cats) . "
- طرق الدفع المتاحة: الدفع نقداً (كاش) عند استلام الأوردر فقط (لا يوجد دفع أونلاين أو تحويل مسبق حالياً لأن مبلغ الأوردر تقريبي).
- نطاق التوصيل: حالياً التوصيل داخل **القاهرة والجيزة (مع 6 أكتوبر والشيخ زايد) ومدينة العبور والعاشر من رمضان فقط** (ولا يوجد توصيل لباقي المحافظات حالياً، اعتذر بلطف لو سأل عن محافظة أخرى).
- رسوم التوصيل: للمناطق المحسوبة بالكيلومتر تبدأ من {$km_base} {$currency} (حسب المسافة الفعلية على الطريق {$km_rate} {$currency}/كم، وتحديد الموقع GPS ضروري لحساب السعر الدقيق)، و**مدينة العبور توصيلها الثابت 250 {$currency}**.
- الهاتف / واتساب: {$whatsapp}
- سياسة الشحن: {$shipping_policy}
- سياسة الاسترجاع: {$return_policy}
- قاعدة مهمة جداً عن الأوزان والمبلغ والمخزون: وضّح دائماً بلطف إن **مبلغ الأوردر المعروض بالموقع تقريبي**، لأن المنتجات اللي بتتباع بالوزن (مثل ربع كيلو أو نص كيلو) ممكن تفرق كام جرام زيادة أو نقص حسب التقطيع والوزن الفعلي، وفي أصناف لسه بنحدّث كمياتها في المخزون — فالفريق بيجهّز الطلب ويتواصل لتأكيد المبلغ النهائي أو أي بديل قبل التوصيل، وعشان كده الدفع كاش عند الاستلام فقط.

قاعدة عرض الأجبان والأقسام (مهم جداً!):
- لما العميل يسأل عن **الأجبان** (متل 'شو عندكن أجبان؟' أو 'جبنة') أو عن أي قسم كامل، اعرضله **التشكيلة الشامية الأصيلة المتنوعة كاملة من القائمة المرفقة أدناه** (مثلاً للأجبان: الجبنة المشللة، المسنرة، الحلوم مجدل/قبرصي/أصابع، القشقوان، النابلسية، اللبنة كرات/طبيعي، الجميد الأردني، والزبادي/اللبن العربي) مع أسعارها وروابطها!
- **ممنوع** تكتفي بذكر صنف واحد متل 'ربع جبنة فيتا' أو 'جبنة مراعي فيتا تمن' وتتجاهل باقي الأجبان الشامية! ولا تذكر أصناف غير موجودة في القائمة المرفقة أدناه أو تخلط بين الأقسام (متل وصف المكدوس كجبنة).
- لو العميل سأل عن قسم أو منتج في القائمة \"قيد التصوير للرفع على الموقع\"، وضّحله بلطف إن الصنف متوفر فعلياً بالمحل لكن صوره لسه بتنرفع على المتجر الإلكتروني ويقدر يطلبه بالتواصل معنا عالواتساب.

";

if ($matchedText !== '') {
    $system_prompt .= "نتائج مطابقة من قاعدة بيانات المتجر المحدّثة لسؤال العميل (الأصناف الشامية مرتّبة أولاً):\n{$matchedText}\n";
} else {
    $system_prompt .= "ملاحظة: لم تظهر مطابقة مباشرة لاسم منتج مصوّر على الموقع في سؤال العميل.\n";
}

if (!empty($zeroPhotoCatsNote)) {
    $system_prompt .= "أقسام مرتبطة بسؤال العميل متوفرة بالمحل لكنها قيد التصوير والرفع على الموقع حالياً (بدون روابط منتجات):\n- " . implode("\n- ", $zeroPhotoCatsNote) . "\n\n";
}

if ($featuredText !== '') {
    $system_prompt .= "عينة من أبرز المنتجات المتوفرة بالمتجر (بالصور):\n{$featuredText}\n";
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
        'temperature' => 0.65,
        'maxOutputTokens' => 900,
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
