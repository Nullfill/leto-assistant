<?php
/**
 * Runs against the sample shop (tests/seed.php) and tests/mock-ai.mjs on port 8099.
 *   wp eval-file tests/run.php
 */
namespace LetoGuide;

$ids = get_option('t_ids');
$pass = $fail = 0;
$ok = function ($label, $cond, $show = '') use (&$pass, &$fail) {
    $cond ? $pass++ : $fail++;
    if (!$cond) {
        echo "FAIL  $label\n      " . (is_string($show) ? $show : wp_json_encode($show, 320)) . "\n";
    }
};
$has = fn($label, $text, ...$needles) => $ok($label, !array_filter($needles, fn($n) => !str_contains($text, $n)), $text);
$settings = fn($more) => update_option('ltg_settings', $more + get_option('ltg_settings'));
$original = get_option('ltg_settings');
// Rate limits from an earlier run would fail this one.
$GLOBALS['wpdb']->query('DELETE FROM ' . $GLOBALS['wpdb']->prefix . 'ltg_counters');
$new = fn() => room_id(bin2hex(random_bytes(24)));
$talk = function ($room, $q, $pid = 0, $photo = '', $button = false) {
    $mid = put_msg($room, 'user', strip_secrets($q), $pid, null, $photo);
    answer_message($room, $mid, $q, $pid, $photo, $button);
    $rows = history($room, 0, 80);
    return present(end($rows)) + ['cards' => [], 'chips' => []];
};
wp_set_current_user(0);

/* sizes and words */
foreach (['3xl' => 'XXXL', '۳XL' => 'XXXL', 'سه ایکس لارج' => 'XXXL', 'دو ایکس ال' => 'XXL', 'لارج' => 'L', 'XL' => 'XL', 'ایکس لارج' => 'XL', '۳۵' => '35', '110' => '110', 'ایکس اسمال' => 'XS'] as $in => $out) {
    $ok("sizekey $in", sizekey($in) === $out, sizekey($in));
}
foreach (['سایز ۱۱۰ دارین؟' => '110', 'سایز لارج دارید؟' => 'L', '۴۰ چی؟' => '40', 'سایزش ۳ ساله' => '', 'کرم چی؟' => '', '3xl دارین' => 'XXXL', 'مدیوم هست؟' => 'M', 'قیمت ۳۵۰ هزار' => ''] as $in => $out) {
    $ok("find_size $in", find_size($in) === $out, find_size($in));
}
$ok('چقدر is not قد', !wants_measure(norm('قیمتش چقدره؟')) && wants_measure(norm('قدش چنده؟')));

/* privacy */
$has('order and phone survive for staff', strip_secrets('سفارش ۱۲۳۴۵ شماره‌ام ۰۹۱۲۱۲۳۴۵۶۷ برای دخترم'), '۱۲۳۴۵', '۰۹۱۲۱۲۳۴۵۶۷', 'دخترم');
$ok('card removed', !str_contains(strip_secrets('کارتم 6037-9911-1234-5678'), '1234'), strip_secrets('کارتم 6037-9911-1234-5678'));
$ok('password removed', !str_contains(strip_secrets('رمز دوم: ۸۸۲۱۳'), '۸۸۲۱۳'), strip_secrets('رمز دوم: ۸۸۲۱۳'));
$ok('red is not a password', strip_secrets('قرمز سایز ۳۵ دارین') === 'قرمز سایز ۳۵ دارین');
$ok('phone hidden from AI', !preg_match('/4567|۴۵۶۷/u', strip_contacts('۰۹۱۲ ۱۲۳ ۴۵۶۷ و a@b.com')), strip_contacts('۰۹۱۲ ۱۲۳ ۴۵۶۷ و a@b.com'));
$has('price survives', strip_contacts('زیر ۱۲۵۰۰۰۰ تومان'), '۱۲۵۰۰۰۰');

/* catalog */
$b = product($ids['blouse']);
$ok('html chart', count(chart($b)['rows'] ?? []) === 3 && chart($b)['cols'] === ['پهنا', 'قد'], chart($b));
$ok('any-color variation expands', count(inventory(product($ids['hoodie']))) === 4, inventory(product($ids['hoodie'])));
$ok('sold out is empty', inventory(product($ids['out'])) === []);
$f = find_products('کاپشن دخترونه');
$ok('search synonym', $f['ids'][0] === $ids['jacket'], $f);
$f = find_products('کاپشن', ['size' => '3xl', 'color' => 'قرمز']);
$ok('search filter', $f['ids'] === [$ids['jacket']] && $f['exact'], $f);
$f = find_products('کاپشن', ['color' => 'بنفش']);
$ok('no exact match says so', !$f['exact'] && count($f['ids']) === 2, $f);
$ok('sold out not offered', !in_array($ids['out'], find_products('شلوار')['ids'], true), find_products('شلوار'));
$ok('max price', find_products('', ['max_price' => 200000])['ids'] === [$ids['hat']], find_products('', ['max_price' => 200000]));
$c = compare_garment($b, ['پهنا' => 35, 'قد' => 45]);
$ok('size arithmetic', $c['closest_size'] === '۴۰' && $c['good_match'] && $c['in_stock_colors'] === ['کرم'], $c);

/* answers are checked against the inventory */
$cal = product($ids['california']);
foreach ([
    ['آره، زردش تو سایز ۶۰ موجوده.', 'زرد سایز ۶۰ دارین؟', true],
    ['بله موجوده.', 'زرد سایز ۶۰ دارین؟', true],
    ['آره، سایز ۶۰ زردش رو داریم، می‌خواین؟', '', true],
    ['زرد و صورتی رو تو سایز ۶۰ داریم.', '', true],
    ['زردش رو داریم، سایز ۶۰.', 'زرد سایز ۶۰ دارین؟', false],
    ['زرد سایز ۶۵ و صورتی سایز ۶۰ موجوده.', 'زرد سایز ۶۰ دارین؟', false],
    ['سایز ۶۵ زرد و سایز ۶۰ صورتی رو داریم.', '', false],
    ['زردش تو سایز ۶۰ تموم شده، ولی سایز ۶۵ش رو داریم.', 'زرد سایز ۶۰ دارین؟', false],
    ['نه، نداریم. زردش فقط ۶۵ داره و صورتیش ۶۰.', 'زرد سایز ۶۰ دارین؟', false],
    ['زرد فقط ۶۵ رو داریم، سایز ۶۰ رو تموم کردیم. صورتیش تو سایز ۶۰ موجوده.', 'زرد سایز ۶۰ دارین؟', false],
    ['زردِ این هودی فقط سایز ۶۵ رو داره و سایز ۶۰ زرش تموم شده، ولی صورتیش سایز ۶۰ رو داره.', 'زرد سایز ۶۰ دارین؟', false],
    ['زرد و صورتی سایز ۶۵ موجوده.', '', true],
    ['زرد سایز ۶۵ نداریم.', '', true],
    ['مشکی این مدل رو داریم.', '', true],
    ['برای قد ۱۲۰ سانت، سایز ۶۰ بهتره. زردش رو می‌خواین؟', 'زرد دارین؟', false],
    ['رنگش زرده و روش یه نوشتهٔ سفید داره.', 'چه رنگیه؟', false],
    ['قیمتش ۷۹۰ هزار تومنه.', 'قیمت زرد سایز ۶۵؟', false],
] as [$line, $q, $bad]) {
    $wrong = false_claims($line, $q, [$cal], $cal);
    $ok("claim: $line", (bool) $wrong === $bad, $wrong);
}
foreach (['نه، زردش فقط تو سایز ۶۵ هست. سایز ۶۰ رو صورتیش رو داریم.' => false, 'زردش تو سایز ۶۵ موجوده.' => false, 'آره، موجوده.' => true, 'زرد سایز ۶۰ داریم.' => true, 'سایز ۶۰ زردش تموم شده.' => false] as $line => $want) {
    $ok("grade: $line", shop_test_grade($cal, ['color' => 'زرد', 'size' => '60', 'q' => 'زرد سایز ۶۰ دارین؟'], $line) === $want);
}
$ok('notes removed', without_notes("پرسیده «زرد چی؟» یعنی محصول (شناسه ۵۳). in_stock: [...]\nپاسخ: زردش سایز ۶۵ هست.") === 'زردش سایز ۶۵ هست.');
$ok('notes without an answer rejected', without_notes('مشتری پرسیده زرد دارد یا نه. اطلاعات زنده را ببینیم') === '');
$ok('plain answer untouched', without_notes('سفارشتون تو راهه، شماره سفارش ۵۳ هست.') === 'سفارشتون تو راهه، شماره سفارش ۵۳ هست.');
$f = find_products('دورس TINY');
$ok('print word finds the product', $f['ids'][0] === $ids['tiny'], $f);
$f = find_products('سویشرت TINY', ['color' => 'بنفش', 'size' => '50']);
$ok('named product not hidden by a filter', in_array($ids['tiny'], array_merge($f['ids'], $f['near'] ?? []), true), $f);
$f = find_products('هودی دخترانه', ['color' => 'زرد']);
$ok('better name match is mentioned', $f['ids'] === [$ids['california']] && $f['near'] === [$ids['hoodie']], $f);
$bad = ['text' => 'همین دورس TINY رو داریم.', 'cards' => [$ids['fur'], 999999]];
$ok('wrong card noticed', (reply_problems($bad, 'لینک بدین', 0, [], [$ids['fur'], $ids['tiny']])['cards'] ?? []) === [$ids['tiny']] && $bad['cards'] === [$ids['fur']], $bad);
$bad = ['text' => 'قیمتش ۶۰۴٬۸۰۰ تومنه.', 'cards' => [$ids['fur']]];
$ok('price of another product noticed', (reply_problems($bad, 'این چنده', 0, [], [$ids['fur'], $ids['tiny']])['cards'] ?? []) === [$ids['tiny']]);
$good = ['text' => 'TINY تموم نشده، قیمتش ۶۰۴٬۸۰۰ تومنه.', 'cards' => [$ids['tiny']]];
$ok('right card kept', !reply_problems($good, 'TINY دارین؟', 0, [], [$ids['tiny']]));

/* built-in engine: every bug found in 1.6.1 */
$settings(['provider' => 'off', 'worker_url' => '']);
$r = $new();
$has('stock', $talk($r, 'بنفش سایز ۳۵ دارید؟', $ids['blouse'])['text'], 'بنفش سایز ۳۵ رو داریم');
$has('follow-up size', $talk($r, '۴۰ چی؟', $ids['blouse'])['text'], 'بنفش سایز ۴۰ نداریم', 'کرم');
$has('follow-up color', $talk($r, 'کرم چی؟', $ids['blouse'])['text'], 'کرم سایز ۴۰ رو داریم');
$r = $new();
$talk($r, 'قرمز سایز ۱۱۰ دارید؟', $ids['hoodie']);
$has('three-digit size remembered', $talk($r, 'آبی چی؟', $ids['hoodie'])['text'], 'آبی سایز ۱۱۰ رو داریم');
$has('چقدره is a price', $talk($new(), 'قیمتش چقدره؟', $ids['blouse'])['text'], '۴۸۵', 'تومان');
$has('price of a color', $talk($new(), 'قیمت بنفش چقدره؟', $ids['blouse'])['text'], 'بنفش', '۴۸۵');
$has('two colors', $talk($new(), 'بنفش دارین یا کرم؟', $ids['blouse'])['text'], 'بنفش رو توی سایز ۳۵', 'کرم رو توی سایز ۴۰');
$has('any variation in stock', $talk($new(), 'سایز ۱۱۰ دارید؟', $ids['hoodie'])['text'], 'سایز ۱۱۰', 'قرمز', 'داریم');
$has('لارج', $talk($new(), 'سایز لارج دارید؟', $ids['jacket'])['text'], 'سایز L', 'مشکی');
$m = $talk($new(), 'چه سایزی بگیرم؟', $ids['blouse']);
$ok('fit form', isset($m['fit']) && str_contains($m['text'], '۳۵'), $m);
$ok('fit card data', ($m['fit']['cols'] ?? []) === ['پهنا', 'قد'], $m);
$m = $talk($new(), 'کاپشن دخترونه دارین؟');
$ok('search cards', ($m['cards'][0]['id'] ?? 0) === $ids['jacket'], $m);
$m = $talk($new(), 'جدیدترین‌ها رو نشونم بدین');
$ok('newest', count($m['cards']) >= 3, $m);
$has('shipping policy', $talk($new(), 'ارسالش چطوریه؟', $ids['blouse'])['text'], 'پیشتاز');
$m = $talk($new(), 'رباتی یا آدمی؟');
$has('honest about being an assistant', $m['text'], 'دستیار هوشمند');
$has('unknown policy is not invented', $talk($new(), 'قسطی می‌دین؟')['text'], 'همکارم');
$has('sale price', $talk($new(), 'قیمتش چنده؟', $ids['hat'])['text'], '۱۴۵');

/* orders */
$r = $new();
$has('order asks for proof', $talk($r, 'سفارشم کجاست؟')['text'], 'موبایلی');
$has('order with phone', $talk($r, $ids['order'] . ' ۰۹۱۲۱۲۳۴۵۶۷')['text'], 'سفارش ' . fa($ids['order']) . ':');
$has('wrong phone reveals nothing', $talk($new(), 'سفارش ' . $ids['order'] . ' موبایل ۰۹۱۲۱۱۱۱۱۱۱')['text'], 'پیدا نکردم');

/* handoff */
$r = $new();
$m = $talk($r, 'با پشتیبان انسانی کار دارم');
$ok('handoff', $m['sender'] === 'request' && desk($r) === 'waiting', $m);
$m = $talk($r, 'برای دخترم سایز ۳۵ خوبه؟ شماره‌ام ۰۹۱۲۱۲۳۴۵۶۷');
$ok('message reaches staff whole', $m['sender'] === 'user' && str_contains($m['text'], '۰۹۱۲۱۲۳۴۵۶۷') && str_contains($m['text'], 'دخترم'), $m);
$wpdb = $GLOBALS['wpdb'];
$wpdb->query($wpdb->prepare('UPDATE ' . table() . ' SET ts=ts-3000 WHERE room=%s', $r));
$m = $talk($r, 'کاپشن دارین؟');
$ok('assistant returns when nobody answers', $m['sender'] === 'bot' && open_request($r), $m);
put_msg($r, 'staff', 'سلام، من اینجام', 0);
$ok('staff takes over', $talk($r, 'مرسی')['sender'] === 'user' && desk($r) === 'staff');

/* AI, both wire formats */
add_filter('pre_http_request', function ($pre, $args, $url) {
    return str_starts_with($url, 'https://api.anthropic.com/') ? wp_remote_post('http://127.0.0.1:8099/v1/messages', ['headers' => $args['headers'], 'body' => $args['body'], 'timeout' => 20]) : $pre;
}, 10, 3);
$shot = photo_store(get_attached_file(product($ids['hoodie'])->get_image_id()))[0];
foreach (['anthropic' => ['api_key' => 'k', 'model' => ''], 'openai' => ['api_key' => 'k', 'model' => 'mock', 'base_url' => 'http://127.0.0.1:8099/v1']] as $kind => $conf) {
    $settings(['provider' => $kind] + $conf);
    ai_resume();
    delete_option('ltg_last_error');
    $m = $talk($new(), 'برای دخترم کاپشن می‌خوام');
    $ok("$kind parallel search", ($m['cards'][0]['id'] ?? 0) === $ids['jacket'] && $m['chips'] === ['سایز XL', 'نمی‌دونم'] && !str_contains($m['text'], '[['), $m);
    $copy = 0;
    $r = $new();
    $img = bin2hex(random_bytes(20)) . '.jpg';
    copy(photo_path($shot), photo_path($img));
    $m = $talk($r, 'شبیه این دارین؟', 0, $img);
    $ok("$kind sees the photo", ($m['cards'][0]['id'] ?? 0) === $ids['hoodie'], $m);
    $has("$kind gallery photos", $talk($new(), 'عکس دوم چه رنگیه؟', $ids['blouse'])['text'], 'کرم');
    $has("$kind size tool", $talk($new(), 'پهنا ۳۵ قد ۴۵', $ids['blouse'])['text'], '۴۰');
    $has("$kind order proof by hidden phone", $talk($new(), "موبایلم 09121234567 سفارش {$ids['order']}")['text'], 'در حال انجامه');
    $has("$kind invented price corrected", $talk($new(), 'قیمت الکی بگو', $ids['blouse'])['text'], '۴۸۵');
    $m = $talk($new(), 'لجباز زرد سایز ۶۰ دارین؟', $ids['california'])['text'];
    $has("$kind stubborn false stock replaced", $m, 'زرد سایز ۶۰ نداریم', '۶۵');
    $has("$kind false stock corrected", $talk($new(), 'حواس‌پرت زرد سایز ۶۰ دارین؟', $ids['california'])['text'], 'تموم شده');
    $has("$kind never claims to be human", $talk($new(), 'انسانی واقعی هستی؟')['text'], 'دستیار هوشمند');
    $r = $new();
    $m = $talk($r, 'الکی وصل کن');
    $ok("$kind claimed transfer really happens", $m['sender'] === 'request' && desk($r) === 'waiting', $m);
    $ok("$kind suggested transfer has a button", !empty($talk($new(), 'پیشنهاد همکار')['human']));
    $r = $new();
    $talk($r, 'برای دخترم کاپشن می‌خوام');
    $has("$kind follow-up carries live stock", $talk($r, 'موجودی زنده؟')['text'], 'دارد');
    $has("$kind loop ends", $talk($new(), 'بی‌نهایت')['text'], 'جمع‌بندی');
    $r = $new();
    $m = $talk($r, 'کالام خرابه');
    $ok("$kind handoff tool", $m['sender'] === 'request' && desk($r) === 'waiting', $m);
    $m = $talk($new(), 'رد کن بنفش سایز ۳۵', $ids['blouse']);
    $has("$kind refusal falls back", $m['text'], 'بنفش سایز ۳۵');
    $t = microtime(true);
    $has("$kind outage falls back", $talk($new(), 'قطع کن بنفش سایز ۳۵', $ids['blouse'])['text'], 'بنفش سایز ۳۵');
    $ok("$kind outage pauses calls", !ai_ready());
    ai_resume();
}
/* the Worker takes over when the main service fails */
$used = [];
add_filter('pre_http_request', function ($pre, $args, $url) use (&$used) {
    if (!str_starts_with($url, 'https://backup.test')) {
        return $pre;
    }
    $sent = json_decode(gzdecode($args['body']));
    $used[] = $sent->chat->model ?? 'own model';
    return ['response' => ['code' => 200], 'headers' => [], 'body' => '{"choices":[{"message":{"role":"assistant","content":"از پشتیبان جواب دادم."}}]}'];
}, 10, 3);
$settings(['worker_url' => 'https://backup.test']);
$has('backup answers', $talk($new(), 'قطع کن')['text'], 'از پشتیبان');
$ok('backup uses its own model', $used === ['own model'], $used);
$ok('only the failed service is paused', ai_chain() === ['worker'], ai_chain());
ai_resume();
$has('main service returns', $talk($new(), 'سلام')['text'], 'در خدمتم');
$settings(['worker_url' => '']);
$ok('unknown payment is marked unknown', str_contains(agent_prompt(), 'روش پرداخت، اقساط'));
$signed = openai_parse(json_decode('{"choices":[{"message":{"content":null,"tool_calls":[{"index":0,"id":"a","type":"function","extra_content":{"google":{"thought_signature":"zz"}},"function":{"name":"x","arguments":"{}"}}]}}]}'));
$ok('Gemini signature is returned', str_contains(wp_json_encode($signed['raw']), '"thought_signature":"zz"') && str_contains(wp_json_encode($signed['raw']), '"arguments":"{}"'), $signed['raw']);
foreach (['لباسم پاره رسید، پولمو پس بدین' => true, 'لباسی که خریدم پاره بود واقعا که' => true, 'اشتباه فرستادین' => true, 'اگه پاره بود پس می‌گیرین؟' => false, 'سایزش چنده' => false, 'شلوار پاره دارین؟' => false] as $line => $want) {
    $ok("complaint: $line", is_complaint($line) === $want);
}
$ok('pause follows the error', [ai_pause('کد 429، retry in 38.1s.'), ai_pause('کد 402، x'), ai_pause('کد 503، x'), ai_pause('کد 401')] === [39, 900, 10, 60]);
$settings(['provider' => 'google', 'model' => '', 'api_key' => 'k', 'worker_url' => 'https://backup.test']);
$ok('google chain', ai_chain() === ['google', 'google2', 'worker'], ai_chain());
$settings(['provider' => 'openai', 'worker_url' => '']);
foreach (['وصلتون کردم به همکارم.' => true, 'موضوع رو به همکارم می‌سپارم تا راهنمایی‌تون کنن.' => true, 'باید این رو به همکارانم بسپارم.' => true, 'می‌خواین از همکارم بپرسم؟' => false, 'اگه بخواین به پشتیبان وصلتون می‌کنم.' => false, 'می‌تونم به همکارم وصلتون کنم.' => false, 'می‌خواین به همکارم بسپارم؟' => false, 'همکارم هم هست.' => false] as $line => $want) {
    $ok("handoff claim: $line", claims_handoff($line) === $want);
}
$near = json_decode(agent_run_tool($r, 'search_products', ['query' => 'تیشرت', 'color' => 'قرمز'])['content'], true);
$ok('same color offered when the type is missing', in_array($ids['hoodie'], array_column($near['same_color'] ?? [], 'id'), true) && !$near['exact'], $near);
$ok('money parser', money_in('۱٫۲ میلیون تومن و ۴۸۵ هزار تومان و ۱,۲۵۰,۰۰۰ تومان') == [1200000, 485000, 1250000], money_in('۱٫۲ میلیون تومن و ۴۸۵ هزار تومان و ۱,۲۵۰,۰۰۰ تومان'));

/* photos */
$png = wp_tempnam();
$im = imagecreatetruecolor(3000, 2000);
imagepng($im, $png);
[$name] = photo_store($png);
$size = getimagesize(photo_path($name));
$ok('photo resized to jpeg', $size[0] === PHOTO_EDGE && $size[2] === IMAGETYPE_JPEG, $size);
file_put_contents($png, '<?php echo 1; GIF89a');
$ok('script rejected', photo_store($png)[0] === '');
file_put_contents($png, '<svg xmlns="http://www.w3.org/2000/svg"><script>1</script></svg>');
$ok('svg rejected', photo_store($png)[0] === '');
$ok('path traversal rejected', photo_path('../../wp-config.php') === '');
$r = $new();
put_msg($r, 'user', 'x', 0, null, $name);
$wpdb->query($wpdb->prepare('UPDATE ' . table() . ' SET ts=ts-%d WHERE room=%s', RETENTION + 10, $r));
cleanup();
$ok('retention deletes photo and row', !is_file(photo_path($name)) && !history($r));

/* limits */
$k = 'test' . wp_rand();
$ok('limiter', allow($k, 2, 60) && allow($k, 2, 60) && !allow($k, 2, 60));
$_SERVER['REMOTE_ADDR'] = '203.0.113.9';
$_SERVER['HTTP_CF_CONNECTING_IP'] = '198.51.100.7';
$ok('spoofed header ignored', client_ip() === '203.0.113.9', client_ip());
$_SERVER['REMOTE_ADDR'] = '172.68.1.1';
$ok('real Cloudflare edge trusted', client_ip() === '198.51.100.7', client_ip());

update_option('ltg_settings', $original);
echo "$pass passed, $fail failed\n";
if ($fail) {
    exit(1);
}
