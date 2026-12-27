<?php
/**
 * Checks an answer against the shop before a customer sees it.
 *
 * The model is given the right stock and still sometimes says "yes" to a colour and size that is sold
 * out, or attaches the wrong product. Both lose sales, so code compares every such claim with the
 * live inventory. The first miss goes back to the model; the second is replaced with plain facts.
 */
namespace LetoGuide;

defined('ABSPATH') || exit;

const SAYS_NO = '/نداریم|نداره|ندارن|ندارد|نیست|تموم ?شد|تمام ?شد|تموم کرد|ناموجود|نمونده|نمانده/u';
const SAYS_YES = '/(?<!\pL)(?:داریم|داریمش|موجود|موجوده|موجودن|مونده|مانده|داره|دارن|دارد|هست|هستش|هستن|هستند)(?!\pL)/u';
const SAYS_STOCK = '/داریم|موجود|مونده|مانده/u';

/** Every size a product was ever offered in, sold out or not. */
function known_sizes($p)
{
    $sizes = array_column(inventory($p), 'size');
    foreach ($p->is_type('variable') ? $p->get_variation_attributes() : [] as $attr => $options) {
        if (attribute_role(wc_attribute_label($attr, $p)) === 'size') {
            foreach ($options as $option) {
                $sizes[] = option_name($attr, $option);
            }
        }
    }
    return array_values(array_unique(array_map(__NAMESPACE__ . '\sizekey', array_filter($sizes))));
}

/** Colours and sizes in a normalised text, as [offset => ['color'|'size', value]]. */
function variant_mentions($v, $colors, $sizes)
{
    $out = [];
    $rest = $v;
    usort($colors, static fn($a, $b) => mb_strlen($b) <=> mb_strlen($a));
    foreach ($colors as $color) {
        $re = '~(?<!\pL)' . preg_quote($color, '~') . '(?:ش|شو|شون|ه|رو|م)?(?!\pL)~u';
        $rest = preg_replace_callback($re, static function ($m) use (&$out, $color) {
            $out[$m[0][1]] = ['color', $color];
            return str_repeat(' ', strlen($m[0][0]));
        }, $rest, -1, $n, PREG_OFFSET_CAPTURE);
    }
    preg_match_all('/(سایز\S*\s+)?(?<![\d.,٬\/])(\d{1,3})(?![\d\/]|[.,٬]\d)(?!\s*(?:تومان|تومن|هزار|میلیون|سانت|درصد|٪|%|عدد|تا(?!\pL)|سال|ماه|روز|ساعت|کیلو|گرم|cm))/u', $v, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
    foreach ($m as $x) {
        if (($x[1][0] ?? '') !== '' || in_array($x[2][0], $sizes, true)) {
            $out[$x[2][1]] = ['size', $x[2][0]];
        }
    }
    preg_match_all('/(?<![\pL\pN])(' . SIZE_WORD . ')(?![\pL\pN])/u', $v, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
    foreach ($m as $x) {
        $out[$x[1][1]] = ['size', sizekey($x[1][0])];
    }
    ksort($out);
    return array_values($out);
}

/** Pairs what was mentioned: "زرد ۶۵ و صورتی ۶۰" is two pairs, "زرد ۶۰ و ۶۵" as well. '' means not said. */
function variant_pairs($mentions)
{
    $colors = array_values(array_unique(array_column(array_filter($mentions, static fn($m) => $m[0] === 'color'), 1)));
    $sizes = array_values(array_unique(array_column(array_filter($mentions, static fn($m) => $m[0] === 'size'), 1)));
    $pairs = [];
    if (count($colors) < 2 || count($sizes) < 2) {
        foreach ($colors ?: [''] as $c) {
            foreach ($sizes ?: [''] as $s) {
                $pairs[] = [$c, $s];
            }
        }
        return $mentions ? $pairs : [];
    }
    // The dimension named first leads: each of its values owns what follows it.
    $lead = $mentions[0][0];
    $owner = '';
    foreach ($mentions as [$kind, $value]) {
        if ($kind === $lead) {
            $owner = $value;
        } else {
            $pairs[] = $lead === 'color' ? [$owner, $value] : [$value, $owner];
        }
    }
    return $pairs;
}

function same_color($a, $b)
{
    [$a, $b] = [' ' . implode(' ', search_words($a)) . ' ', ' ' . implode(' ', search_words($b)) . ' '];
    return str_contains($a, $b) || str_contains($b, $a);
}

/** Whether this colour and size can be bought now. A side that is unsaid, or that the product does not record, matches. */
function pair_in_stock($p, $color, $size)
{
    foreach (inventory($p) as $v) {
        if (($color === '' || $v['color'] === '' || same_color($color, $v['color'])) && ($size === '' || $v['size'] === '' || sizekey($v['size']) === $size)) {
            return true;
        }
    }
    return false;
}

function vocabulary($products)
{
    $colors = array_map(__NAMESPACE__ . '\norm', COLOR_WORDS);
    $sizes = [];
    foreach ($products as $p) {
        $colors = array_merge($colors, array_map(__NAMESPACE__ . '\norm', palette($p)));
        $sizes = array_merge($sizes, known_sizes($p));
    }
    return [array_values(array_unique(array_filter($colors))), array_values(array_unique($sizes))];
}

/** The one colour and size the customer is asking about; '' where unsaid or more than one. */
function asked_variant($asked, $products)
{
    [$colors, $sizes] = vocabulary($products);
    $found = ['color' => [], 'size' => []];
    foreach (variant_mentions(norm($asked), $colors, $sizes) as [$kind, $value]) {
        $found[$kind][$value] = 1;
    }
    return array_map(static fn($set) => count($set) === 1 ? (string) array_key_first($set) : '', $found);
}

/** What a reply says about stock: [[color, size, available], …]. */
function stock_claims($reply, $asked, $products)
{
    [$colors, $sizes] = vocabulary($products);
    $all = variant_mentions(norm($reply), $colors, $sizes);
    $want = asked_variant($asked, $products);
    // «آره، موجوده» answers for exactly what was asked.
    $color = in_array('color', array_column($all, 0), true) ? '' : $want['color'];
    $size = in_array('size', array_column($all, 0), true) ? '' : $want['size'];
    $claims = [];
    foreach (preg_split('/(?<=[.!؟?\n])/u', $reply) as $sentence) {
        if (preg_match('/[؟?]\s*$/u', $sentence)) {
            // Only its last part is the question: «زرد ۶۰ داریم، می‌خواین؟»
            $sentence = preg_match('/^(.*)[،؛]/us', $sentence, $m) ? $m[1] : '';
        }
        $open = [];
        foreach (preg_split('/[،؛]|(?<!\pL)(?:و|ولی|اما|فقط|بجاش|به جاش|در عوض|عوضش)(?!\pL)/u', norm($sentence)) as $part) {
            $open = array_merge($open, variant_mentions($part, $colors, $sizes));
            $no = (bool) preg_match(SAYS_NO, $part);
            if (!$no && !preg_match(SAYS_YES, $part)) {
                continue; // «زرد، سایز ۶۰، موجوده»: the verb is still to come.
            }
            foreach ($open ? variant_pairs($open) : ($all ? [] : [['', '']]) as [$c, $s]) {
                $c = $c ?: $color;
                $s = $s ?: $size;
                if ($no && (($c === '' && in_array('color', array_column($all, 0), true)) || ($s === '' && in_array('size', array_column($all, 0), true)))) {
                    continue; // «زردش ۶۵ داره، ۶۰ تموم شده» means yellow 60, not every 60.
                }
                // «یه دایرهٔ زرد داره» describes a print, not the stock.
                if (($c !== '' && $s !== '') || (($c !== '' || $s !== '') && ($no ? preg_match('/نداریم|موجود|تموم|تمام/u', $part) : preg_match(SAYS_STOCK, $part)))) {
                    $claims[] = [$c, $s, !$no];
                }
            }
            $open = [];
        }
    }
    return $claims;
}

/** Claims that contradict the inventory. $focus: products the reply is about; $single: the only one, if clear. */
function false_claims($reply, $asked, $focus, $single)
{
    return array_values(array_filter($focus ? stock_claims($reply, $asked, $focus) : [], static function ($claim) use ($focus, $single) {
        [$color, $size, $yes] = $claim;
        if (!$yes) {
            return $single && pair_in_stock($single, $color, $size);
        }
        foreach ($focus as $p) {
            if (pair_in_stock($p, $color, $size)) {
                return false;
            }
        }
        return true;
    }));
}

/**
 * Models now and then write their working notes into the answer. Keeps what follows «پاسخ:» when it is
 * there; returns '' when the notes cannot be separated from the answer.
 */
function without_notes($text)
{
    $leak = '/in_stock|same_color|best_name_match|search_products|get_product|compare_size|order_status|view_product_photos|handoff|اطلاعات زنده|پیام سامانه|(?:قوانین|راهنمای) (?:لحن|نگارش)|شناسه ?\(?\d|مشتری (?:پرسیده|می ?خواهد|گفته)|^پرسیده/u';
    if (!preg_match($leak, norm($text))) {
        return $text;
    }
    $parts = preg_split('/(?:پاسخ|جواب|متن)(?: نهایی)?\s*:\s*/u', $text);
    $last = trim(end($parts));
    return count($parts) > 1 && $last !== '' && !preg_match($leak, norm($last)) ? $last : '';
}

/** In-stock products whose name carries a print word (TINY, ZARA…) that appears in the text. */
function named_products($text)
{
    preg_match_all('/(?<![\pL\pN])[a-z][a-z0-9]{2,}(?![\pL\pN])/u', norm($text), $m);
    $words = array_filter(array_unique($m[0]), static fn($w) => !preg_match('/^(?:' . SIZE_WORD . ')$/u', $w));
    $ids = [];
    foreach ($words as $w) {
        $hits = array_keys(array_filter(catalog_index(), static fn($row) => str_contains($row[0], " $w ")));
        if (count($hits) <= 6) {
            $ids = array_merge($ids, $hits);
        }
    }
    return array_values(array_filter(array_unique($ids), static fn($id) => ($p = product($id)) && inventory($p)));
}

/**
 * Everything wrong with a reply: ['stock' => claims, 'cards' => ids that fit better].
 * $known: ids the model was really shown.
 */
function reply_problems(&$reply, $asked, $pid, $recent, $known)
{
    $reply['cards'] = array_values(array_intersect($reply['cards'], $known));
    $page = $pid ? product($pid) : null;
    $cards = array_filter(array_map(__NAMESPACE__ . '\product', $reply['cards']));
    $last = $recent ? product($recent[0]) : null;
    $focus = $cards || $page ? array_values(array_filter(array_merge($cards, [$page]))) : array_filter([$last]);
    $single = $cards ? null : ($page ?: $last);
    $problems = [];
    if ($wrong = false_claims($reply['text'], $asked, $focus, $single)) {
        $problems['stock'] = [$wrong, $focus];
    }
    $named = named_products($reply['text']) ?: named_products($asked);
    if ($reply['cards'] && $named && !array_intersect($reply['cards'], $named) && !in_array((int) $pid, $named, true)) {
        $problems['cards'] = array_slice($named, 0, 3);
    } elseif ($reply['cards'] && ($said = money_in($reply['text']))) {
        // A price that belongs to another product than the one whose card is attached.
        $has = static fn($id) => array_intersect(array_merge(...array_map(static fn($v) => money_in($v['price']), inventory(product($id)) ?: [['price' => '']])), $said);
        $mine = array_filter(array_merge($reply['cards'], $page ? [$pid] : []), $has);
        $theirs = $mine ? [] : array_values(array_filter(array_diff($known, $reply['cards']), static fn($id) => product($id) && $has($id)));
        if (count($theirs) === 1) {
            $problems['cards'] = $theirs;
        }
    }
    return $problems;
}

function problem_note($problems)
{
    $lines = [];
    if (isset($problems['stock'])) {
        [$wrong, $focus] = $problems['stock'];
        foreach ($wrong as [$color, $size, $yes]) {
            $lines[] = 'گفتی «' . trim($color . ($size !== '' ? ' سایز ' . size_label($size) : '')) . '» ' . ($yes ? 'موجود است، ولی در انبار نیست.' : 'موجود نیست، ولی در انبار هست.');
        }
        foreach (array_slice($focus, 0, 4) as $p) {
            $lines[] = 'موجودی واقعی «' . $p->get_name() . '»: ' . (implode(' | ', stock_lines($p)) ?: 'ناموجود');
        }
    }
    if (isset($problems['cards'])) {
        $lines[] = 'کارتی که گذاشتی مال محصول دیگری است. محصولی که به حرف و عکس مشتری می‌خورد: ' . implode('؛ ', array_map(static fn($id) => product($id)->get_name() . " [[p:$id]]، " . (implode(' | ', stock_lines(product($id), 6)) ?: 'ناموجود'), $problems['cards']));
    }
    return $lines;
}

/** The model did not fix it, so facts replace its words. */
function repair_reply($reply, $problems)
{
    if (isset($problems['cards'])) {
        $reply['cards'] = $problems['cards'];
    }
    if (isset($problems['stock'])) {
        [$wrong, $focus] = $problems['stock'];
        [$color, $size] = $wrong[0];
        $text = variant_answer(trim($color . ($size !== '' ? ' سایز ' . size_label($size) : '')), $focus[0], []);
        $reply['text'] = $text ?: stock_answer($focus[0], '');
        $reply['chips'] = [];
    }
    return $reply;
}
