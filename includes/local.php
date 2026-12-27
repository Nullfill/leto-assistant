<?php
/** Built-in engine: answers from shop data alone when AI is off, over quota or down. */
namespace LetoGuide;

defined('ABSPATH') || exit;

const COLOR_WORDS = ['قرمز', 'زرد', 'سبز', 'آبی', 'مشکی', 'سفید', 'صورتی', 'بنفش', 'یاسی', 'سرخابی', 'کرم', 'طوسی', 'قهوه‌ای', 'نارنجی', 'سرمه‌ای', 'زرشکی', 'بژ', 'خاکی', 'نسکافه‌ای', 'شیری', 'خاکستری', 'لیمویی', 'خردلی', 'گلبهی', 'کالباسی', 'فیروزه‌ای', 'یشمی', 'سدری', 'زیتونی', 'شتری', 'هلویی'];

const GARMENTS = 'کاپشن|شلوارک|شلوار|بلوز|هودی|بافت|دورس|پافر|پیراهن|کلاه|شال|سویشرت|بوفالو|دامن|جلیقه|تیشرت|سارافون|مانتو|ژاکت|(?<!\pL)کت(?: تک)?(?!\pL)|(?<!\pL)ست(?!\pL)|جوراب|کفش|پالتو|بارانی|لگینگ|تاپ|پیژامه|سرهمی';

function color_words($q, $colors)
{
    $found = [];
    $v = norm($q);
    $colors = array_unique($colors);
    usort($colors, static fn($a, $b) => mb_strlen($b) <=> mb_strlen($a));
    foreach ($colors as $color) {
        $key = norm($color);
        if ($key === '') {
            continue;
        }
        $re = '~(?<!\pL)' . preg_quote($key, '~') . '(?:ش|شو|ه|رو|م)?(?!\pL)~u';
        if (preg_match($re, $v, $m, PREG_OFFSET_CAPTURE)) {
            $found[$m[0][1]] = $color;
            $v = preg_replace_callback($re, static fn($x) => str_repeat(' ', strlen($x[0])), $v);
        }
    }
    ksort($found);
    return array_values($found);
}

function join_fa($items, $cap = 6)
{
    $items = array_slice(array_values(array_unique($items)), 0, $cap);
    $last = array_pop($items);
    return $items ? implode('، ', $items) . ' و ' . $last : (string) $last;
}

/** Color and size questions about one product, remembering what was asked just before. */
function variant_answer($q, $p, $recent)
{
    $v = norm($q);
    $stock = inventory($p);
    $colors_here = palette($p) ?: array_column($stock, 'color');
    $all = array_merge($colors_here, COLOR_WORDS);
    $colors = color_words($q, $all);
    $size = find_size($q);
    if (!$colors && !$size) {
        return '';
    }
    $followup = preg_match('/چی|چطور|همون|پس |به جاش|^.{1,14}$/u', $v);
    if ($followup && (!$colors || !$size)) {
        foreach (array_reverse($recent) as $r) {
            if ($r['sender'] !== 'user') {
                if ($r['sender'] === 'bot') {
                    continue;
                }
                break;
            }
            if ((int) $r['pid'] !== $p->get_id()) {
                break;
            }
            $old_colors = color_words($r['body'], $all);
            $old_size = find_size($r['body']);
            if (!$colors && count($old_colors) === 1) {
                $colors = $old_colors;
            }
            $size = $size ?: $old_size;
            if (($colors && $size) || (!$old_colors && !$old_size)) {
                break;
            }
        }
    }
    $has_sizes = (bool) array_filter(array_column($stock, 'size'), 'strlen');
    $size_text = $size !== '' ? ' سایز ' . size_label($size) : '';
    $in_size = array_filter($stock, static fn($x) => $size === '' || !$has_sizes || sizekey($x['size']) === sizekey($size));
    $price = static function ($rows) use ($v) {
        $prices = array_unique(array_column($rows, 'price'));
        return wants_price($v) && $prices ? ' قیمتش ' . (count($prices) > 1 ? 'از ' : '') . fa(reset($prices)) . ' هست.' : '';
    };
    if (!$colors) {
        if ($in_size) {
            $names = array_filter(array_column($in_size, 'color'));
            return 'بله،' . $size_text . ($names ? ' رو توی رنگ‌های ' . join_fa($names) : ' رو') . ' داریم.' . $price($in_size);
        }
        $sizes = array_map(__NAMESPACE__ . '\size_label', array_filter(array_column($stock, 'size')));
        return "نه متأسفانه،{$size_text} این مدل تموم شده." . ($sizes ? ' الان ' . join_fa($sizes) . ' رو داریم.' : '');
    }
    $lines = [];
    foreach (array_slice($colors, 0, 3) as $color) {
        $same = array_filter($stock, static fn($x) => norm($x['color']) === norm($color));
        $match = array_filter($in_size, static fn($x) => norm($x['color']) === norm($color));
        $sizes = array_map(__NAMESPACE__ . '\size_label', array_filter(array_column($same, 'size')));
        if ($match) {
            $lines[] = ($size === '' && $sizes ? "$color رو توی سایز " . join_fa($sizes) . ' داریم.' : "$color$size_text رو داریم.") . $price($match);
        } elseif ($same) {
            $other = array_filter(array_column($in_size, 'color'));
            $lines[] = "$color$size_text نداریم، ولی همین رنگ سایز " . join_fa($sizes) . ' رو داره.' . ($other ? ' اگه سایزش مهم‌تره،' . $size_text . ' رو توی ' . join_fa($other) . ' داریم.' : '');
        } else {
            $other = array_filter(array_column($in_size, 'color'));
            $lines[] = "$color این مدل رو الان نداریم." . ($other && count($colors) === 1 ? ' رنگ‌های موجودش ' . join_fa($other) . ' هستن.' : '');
        }
    }
    return implode("\n", $lines);
}

function stock_answer($p, $v)
{
    $stock = inventory($p);
    if (!$stock) {
        return 'این مدل فعلاً تموم شده.';
    }
    $colors = array_filter(array_column($stock, 'color'));
    $sizes = array_map(__NAMESPACE__ . '\size_label', array_filter(array_column($stock, 'size')));
    $prices = array_values(array_unique(array_column($stock, 'price')));
    if (wants_price($v)) {
        return count($prices) === 1 ? 'قیمتش ' . fa($prices[0]) . ' هست.' : 'بسته به رنگ و سایز، قیمتش از ' . fa(plain_price($p)) . ' شروع می‌شه.';
    }
    $text = 'بله، این مدل موجوده.';
    if ($colors) {
        $text .= ' رنگ‌هاش ' . join_fa($colors, 8);
    }
    if ($sizes) {
        $text .= ($colors ? ' و' : '') . ' سایزهاش ' . join_fa($sizes, 10);
    }
    return $text . ($colors || $sizes ? ' هستن.' : '');
}

/** $image is true when the message carries a photo. */
function local_reply($room, $q, $pid, $image)
{
    $v = norm($q);
    $say = static fn($text, $more = []) => $more + ['text' => $text, 'cards' => [], 'chips' => [], 'human' => false, 'fit' => 0];
    $recent = array_slice(history($room, 0, 14), 0, -1);
    $p = product($pid);
    if (!$p) {
        foreach (array_reverse($recent) as $r) {
            if ($r['sender'] === 'bot') {
                // "سایز ۳۵ش چی؟" right after a single suggestion is about that suggestion.
                $cards = (json_decode((string) $r['meta'], true) ?: [])['cards'] ?? [];
                $p = count($cards) === 1 && !preg_match('/' . GARMENTS . '/u', $v) ? product($cards[0]) : null;
                break;
            }
        }
    }
    if ($image) {
        return $say('عکستون رسید 🌷 برای اینکه دقیق جواب بگیرین، می‌تونم بدمش به همکارم. اگه دنبال مدل مشابهین، بگین چه لباسیه و چه رنگی تا بگردم.', ['human' => true]);
    }
    if (preg_match('/رباتی|ربات هستی|ربات هستین|آدمی|انسانی(?:د| یا|\?|؟|$)|هوش مصنوعی|واقعی هستی|کی هستی|با کی حرف/u', $v)) {
        return $say('من ' . setting('persona') . '‌ام، دستیار هوشمند ' . setting('store') . '. اگه دوست دارین با یکی از همکارهام حرف بزنین، از همین‌جا وصلتون می‌کنم.', ['human' => true]);
    }
    if (preg_match('/^(?:خیلی |واقعا )?(?:مرسی|ممنون|تشکر|دستت درد نکنه|دستتون درد نکنه|سپاس)[^؟?]{0,25}$/u', $v)) {
        return $say('خواهش می‌کنم 🌷');
    }
    if (preg_match('/^(?:سلام|درود|وقت بخیر|صبح بخیر|شب بخیر|عصر بخیر|خسته نباشید|خوبی(?:ن|د)?|خوبید|علیکم|[؟?!،,. ])+$/u', $v)) {
        return $say($p ? 'سلام، خوش اومدین! دربارهٔ همین مدل سؤالی دارین؟' : 'سلام، خوش اومدین! دنبال چه لباسی هستین؟');
    }
    if (preg_match('/سفارش|مرسوله|رهگیری|بارکد|کد پست(?!ی)|بسته(?:م|مون|ام)|پیگیری/u', $v) || phones_in($q) || asked_for_order($recent) && preg_match('/^\D{0,20}\d{2,8}\D{0,20}$/u', $v)) {
        return local_order($room, $v, $say);
    }
    if (is_complaint($q)) {
        return $say('ای وای، حق دارین ناراحت باشین. این رو همکارم باید پیگیری کنه، همین الان می‌تونین باهاش صحبت کنین.', ['human' => true]);
    }
    foreach (['returns' => 'تعویض|مرجوع|پس بدم|عوض کن|برگردون|خراب|پاره', 'payment' => 'پرداخت|درگاه|کارت به کارت|قسطی|اقساط|در محل', 'shipping' => 'ارسال|پست |تیپاکس|پیک|کی می ?رسه|چند روزه|هزینه پست', 'hours' => 'آدرس|ادرس|نشانی|ساعت کار|حضوری|شعبه|مغازه'] as $key => $words) {
        if (preg_match("/$words/u", $v)) {
            $info = trim(setting($key));
            return $info !== '' ? $say(mb_substr($info, 0, 700), ['human' => $key === 'returns']) : $say('این رو بهتره از همکارم بپرسین که دقیق بگه. وصلتون کنم؟', ['human' => true]);
        }
    }
    if (preg_match('/تماس|تلفن|شماره/u', $v)) {
        return $say(setting('phone') ? 'با ' . fa(setting('phone')) . ' می‌تونین تماس بگیرین، یا همین‌جا به همکارم وصلتون کنم.' : 'همین‌جا می‌تونم به همکارم وصلتون کنم.', ['human' => true]);
    }
    if (preg_match('/سبد/u', $v) && preg_match('/اضافه|بذار|بزار|افزودن/u', $v)) {
        return $say('سبد رو من نمی‌تونم عوض کنم. توی صفحهٔ محصول رنگ و سایز رو انتخاب کنین و «افزودن به سبد خرید» رو بزنین.', ['cards' => $p && !$pid ? [$p->get_id()] : []]);
    }
    $garment = preg_match('/' . GARMENTS . '/u', implode(' ', search_words($q)), $g) ? $g[0] : '';
    $other_item = $garment && $p && !str_contains(implode(' ', search_words($p->get_name())), $garment);
    if ($p && !$other_item && !preg_match('/چی دار|چه مدل|دیگه چی|مشابه|دنبال/u', $v)) {
        if (preg_match('/عکس|تصویر/u', $v)) {
            return $say('از روی اسم رنگ نمی‌تونم مطمئن بگم کدوم عکسه. همکارم می‌تونه عکس‌ها رو براتون چک کنه.', ['human' => true]);
        }
        if (preg_match('/سال|سن /u', $v) && wants_measure($v)) {
            $chart = chart($p);
            return $say('از روی سن نمی‌شه سایز رو دقیق گفت، بچه‌ها خیلی فرق دارن. ' . ($chart ? 'یه لباس مشابه رو که الان اندازه‌ست پهن کنین و اندازه‌ش رو این پایین بزنین تا نزدیک‌ترین سایز رو بگم.' : 'اندازهٔ همین مدل رو همکارم می‌تونه براتون دربیاره.'), ['fit' => $chart ? $p->get_id() : 0, 'human' => !$chart]);
        }
        if (!preg_match('/قشنگ|بهتر|شیک|به نظرت|ست کنم|چه رنگ|کدوم رنگ|چه سایز|کدوم سایز/u', $v) && ($text = variant_answer($q, $p, $recent))) {
            return $say($text);
        }
        if (wants_measure($v) && !wants_price($v)) {
            $sizes = join_fa(array_map(__NAMESPACE__ . '\size_label', array_filter(array_column(inventory($p), 'size'))), 10);
            if (chart($p)) {
                return $say(($sizes ? "سایزهای موجودش $sizes هستن. " : '') . 'یه لباس مشابه رو که الان اندازه‌ست پهن کنین و اندازه‌ش رو بزنین تا نزدیک‌ترین سایز رو بگم.', ['fit' => $p->get_id()]);
            }
            return $say(($sizes ? "سایزهای موجودش $sizes هستن. " : '') . 'جدول اندازه‌ش رو ندارم؛ همکارم می‌تونه دقیق بگه.', ['human' => true]);
        }
        if (preg_match('/موجود|دارین|دارید|مونده|رنگ|سایز/u', $v) || wants_price($v)) {
            return $say(stock_answer($p, $v));
        }
        if (!$garment) {
            return $say('دربارهٔ موجودی، قیمت یا سایز این مدل می‌تونم کمکتون کنم. برای سؤال‌های دیگه همکارم هست.', ['human' => true, 'chips' => ['چه رنگ‌هایی دارین؟', 'چه سایزی بگیرم؟']]);
        }
    }
    $words = search_words($q);
    if (!$words && preg_match('/جدید|پیشنهاد|محصولات|همه|چی دار|انتخاب/u', $v) && ($new = find_products('', [], 4)['ids'])) {
        return $say('این‌ها از جدیدترین‌هامون هستن. اگه بگین برای کیه و چه لباسی می‌خواین، دقیق‌تر پیدا می‌کنم.', ['cards' => $new]);
    }
    if (!$words) {
        return $say('دنبال چه لباسی هستین؟', ['chips' => []]);
    }
    $size = find_size($q);
    $color = color_words($q, COLOR_WORDS)[0] ?? '';
    // Two garments in one question are two searches.
    preg_match_all('/' . GARMENTS . '/u', implode(' ', $words), $names);
    $names = array_values(array_unique($names[0]));
    $gender = implode(' ', array_intersect($words, ['دخترانه', 'پسرانه', 'زنانه', 'مردانه', 'بچگانه']));
    $queries = count($names) > 1 && preg_match('/ یا | و |،/u', $v) ? array_map(static fn($n) => trim("$n $gender"), array_slice($names, 0, 3)) : [implode(' ', array_diff($words, $size !== '' ? [norm($size)] : []))];
    $ids = [];
    $exact = true;
    foreach ($queries as $query) {
        $found = find_products($query, ['size' => $size, 'color' => $color], count($queries) > 1 ? 2 : 4);
        $ids = array_merge($ids, $found['ids']);
        $exact = $exact && $found['exact'];
    }
    $ids = array_slice(array_values(array_unique($ids)), 0, 4);
    if (!$ids) {
        return $say('با این مشخصات چیزی پیدا نکردم. اسم لباس رو کوتاه‌تر بگین، مثلاً «کاپشن دخترانه».', ['human' => true]);
    }
    $want = trim(($color ? "رنگ $color " : '') . ($size !== '' ? 'سایز ' . size_label($size) : ''));
    if (!$exact && $want !== '') {
        return $say("دقیقاً با $want پیدا نکردم، ولی این‌ها نزدیکن:", ['cards' => $ids]);
    }
    return $say(count($ids) === 1 ? 'این رو داریم' . ($want ? "، $want هم موجوده" : '') . ':' : 'این‌ها رو داریم' . ($want ? " که $want هم موجوده" : '') . ':', ['cards' => $ids]);
}

function asked_for_order($recent)
{
    foreach (array_reverse($recent) as $r) {
        if ($r['sender'] === 'bot') {
            return str_contains($r['body'], 'شمارهٔ سفارش') || str_contains($r['body'], 'سفارشی با این شماره');
        }
    }
    return false;
}

function local_order($room, $v, $say)
{
    $phones = [];
    // A phone number written with spaces must not be read as an order number.
    $rest = preg_replace('/(?<!\d)(?:\+?98|0098|0)? ?9\d{2} ?\d{3} ?\d{2} ?\d{2}(?!\d)/', ' ', $v);
    $number = preg_match('/(?<!\d)(\d{2,8})(?!\d)/', $rest, $m) ? $m[1] : '';
    foreach (array_reverse(history($room, 0, 20)) as $r) {
        if ($r['sender'] === 'user') {
            $phones = array_merge($phones, phones_in($r['body']));
            if ($number === '' && preg_match('/سفارش\D{0,12}(?<!\d)(\d{2,8})(?!\d)/u', norm($r['body']), $m)) {
                $number = $m[1];
            }
        }
    }
    $found = lookup_order($number, $phones);
    $tail = "\n\nبرای اینکه ببینین بسته کجاست، بارکد پستی رو همین‌جا بفرستین.";
    if (!empty($found['orders'])) {
        return $say(implode("\n", array_map(static fn($o) => 'سفارش ' . fa($o['number']) . ': ' . $o['status'], $found['orders'])) . $tail);
    }
    return match ($found['error']) {
        'not_found_or_phone_mismatch' => $say('سفارشی با این شماره و موبایل پیدا نکردم. یه بار دیگه چکشون می‌کنین؟', ['human' => true]),
        'too_many_tries' => $say('چند بار امتحان شد. بهتره همکارم بررسی کنه.', ['human' => true]),
        'no_orders' => $say('توی حسابتون سفارشی نمی‌بینم. اگه مهمان خرید کردین، شمارهٔ سفارش و موبایلی که باهاش ثبت کردین رو بفرستین.'),
        default => $say('شمارهٔ سفارش و موبایلی که باهاش ثبت کردین رو بفرستین تا وضعیتش رو بگم.' . $tail),
    };
}
