<?php
/** Live WooCommerce facts: products, stock, size charts, search. */
namespace LetoGuide;

defined('ABSPATH') || exit;

function product($id)
{
    $p = $id ? wc_get_product($id) : false;
    return $p && $p->get_status() === 'publish' && $p->get_catalog_visibility() !== 'hidden' && !get_post_field('post_password', $p->get_id()) && $p->is_type(['simple', 'variable']) ? $p : null;
}

function plain_price($v)
{
    return trim(preg_replace('/\s+/u', ' ', str_replace("\u{a0}", ' ', html_entity_decode(wp_strip_all_tags(wc_price(wc_get_price_to_display($v))), ENT_QUOTES, 'UTF-8'))));
}

function attribute_role($label)
{
    $label = norm($label);
    if (preg_match('/سایز|اندازه|size/u', $label)) {
        return 'size';
    }
    return preg_match('/رنگ|color|colour/u', $label) ? 'color' : 'other';
}

function option_name($taxonomy, $value)
{
    $term = taxonomy_exists($taxonomy) ? get_term_by('slug', $value, $taxonomy) : false;
    return $term ? $term->name : slug_label($value);
}

/** Every buyable combination: size, color, other, price, and how many are left when few. */
function inventory($p)
{
    static $memo = [];
    $pid = $p->get_id();
    if (isset($memo[$pid])) {
        return $memo[$pid];
    }
    $out = [];
    $variable = $p->is_type('variable');
    $parent = $variable ? $p->get_variation_attributes() : [];
    if ($variable) {
        _prime_post_caches($p->get_children(), false, true);
    }
    foreach ($variable ? $p->get_children() : [$pid] as $id) {
        $v = $id === $pid ? $p : wc_get_product($id);
        if (!$v || $v->get_status() !== 'publish' || !$v->is_purchasable() || $v->get_stock_status() !== 'instock' || !$v->has_enough_stock(1) || $v->is_on_backorder(1)) {
            continue;
        }
        $combos = [['size' => '', 'color' => '', 'other' => []]];
        foreach ($v->is_type('variation') ? $v->get_attributes() : [] as $key => $value) {
            $role = attribute_role(wc_attribute_label($key, $p));
            // An empty value means "any": the customer may pick every option of the parent.
            $options = [$value];
            if ($value === '') {
                $options = [];
                foreach ($parent as $name => $list) {
                    if (sanitize_title($name) === sanitize_title($key)) {
                        $options = $list;
                    }
                }
            }
            $next = [];
            foreach ($combos as $combo) {
                foreach ($options as $option) {
                    $label = option_name($key, $option);
                    $copy = $combo;
                    if ($role === 'other') {
                        $copy['other'][] = $label;
                    } else {
                        $copy[$role] = $label;
                    }
                    $next[] = $copy;
                }
            }
            $combos = array_slice($next, 0, 120);
        }
        $left = $v->managing_stock() ? (int) $v->get_stock_quantity() : 0;
        foreach ($combos as $combo) {
            $out[] = ['size' => $combo['size'], 'color' => $combo['color'], 'other' => implode('، ', $combo['other']), 'price' => plain_price($v), 'left' => $left > 0 && $left <= 3 ? $left : 0];
        }
    }
    return $memo[$pid] = $out;
}

function palette($p)
{
    $colors = [];
    foreach ($p->is_type('variable') ? $p->get_variation_attributes() : [] as $attr => $options) {
        if (attribute_role(wc_attribute_label($attr, $p)) === 'color') {
            foreach ($options as $option) {
                $colors[] = option_name($attr, $option);
            }
        }
    }
    return array_values(array_unique($colors));
}

/** Size chart as ['cols'=>[...], 'rows'=>[['size','values'=>[float]]]] or []. */
function chart($p)
{
    static $memo = [];
    $pid = $p->get_id();
    if (isset($memo[$pid])) {
        return $memo[$pid];
    }
    $source = (string) ($p->get_meta('_leto_measurements') ?: $p->get_description() . $p->get_short_description());
    $data = [];
    if (function_exists('leto_fit_rows')) {
        // The theme's own parser, when present, wins.
        $fixed = preg_replace_callback('/(?<![\pL\pN])([23۲۳٢٣])\s*xl/iu', static fn($m) => sizekey($m[0]), $source);
        $data = \leto_fit_rows($fixed) ?: [];
    }
    $out = [];
    if ($data) {
        [$cols, $rows] = $data;
        foreach ($rows as $name => $values) {
            $out['rows'][] = ['size' => size_label((string) $name), 'values' => array_map(static fn($v) => (float) str_replace('٫', '.', norm($v)), array_values($values))];
        }
        $out = $out ? ['cols' => array_values($cols)] + $out : [];
    } else {
        $out = chart_from_html($source);
    }
    return $memo[$pid] = $out;
}

function chart_from_html($html)
{
    if (stripos($html, '<table') === false || !class_exists('DOMDocument')) {
        return [];
    }
    $doc = new \DOMDocument();
    if (!@$doc->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
        return [];
    }
    foreach ($doc->getElementsByTagName('table') as $table) {
        $grid = [];
        foreach ($table->getElementsByTagName('tr') as $tr) {
            $row = [];
            foreach ($tr->childNodes as $cell) {
                if (in_array($cell->nodeName, ['td', 'th'], true)) {
                    $row[] = trim(preg_replace('/\s+/u', ' ', $cell->textContent));
                }
            }
            if ($row) {
                $grid[] = $row;
            }
        }
        if (count($grid) < 2 || !preg_match('/سایز|size/iu', $grid[0][0] ?? '')) {
            continue;
        }
        // Sizes across the top: turn the table round.
        if (find_size('سایز ' . ($grid[0][1] ?? '')) !== '') {
            $width = min(array_map('count', $grid));
            $grid = array_map(static fn($i) => array_column($grid, $i), range(0, $width - 1));
        }
        $cols = array_slice($grid[0], 1);
        $rows = [];
        foreach (array_slice($grid, 1) as $row) {
            $values = [];
            foreach (array_slice($row, 1) as $cell) {
                if (preg_match('/\d+(?:\.\d+)?/', strtr(norm($cell), ['٫' => '.', '/' => '.']), $m)) {
                    $values[] = (float) $m[0];
                }
            }
            if ($cols && count($values) === count($cols) && $row[0] !== '') {
                $rows[] = ['size' => size_label($row[0]), 'values' => $values];
            }
        }
        if ($rows) {
            return ['cols' => $cols, 'rows' => $rows];
        }
    }
    return [];
}

function product_card($id)
{
    $p = product($id);
    if (!$p) {
        return null;
    }
    $stock = inventory($p);
    $sizes = array_values(array_unique(array_filter(array_map(static fn($v) => $v['size'] === '' ? '' : size_label($v['size']), $stock))));
    $image = $p->get_image_id() ? wp_get_attachment_image_url($p->get_image_id(), 'woocommerce_thumbnail') : '';
    $prices = array_unique(array_column($stock, 'price'));
    $price = $stock ? (count($prices) > 1 ? 'از ' : '') . plain_price($p) : 'ناموجود';
    $was = $stock && $p->is_type('simple') && $p->is_on_sale() ? trim(html_entity_decode(wp_strip_all_tags(wc_price(wc_get_price_to_display($p, ['price' => $p->get_regular_price()]))), ENT_QUOTES, 'UTF-8')) : '';
    return ['id' => $p->get_id(), 'name' => $p->get_name(), 'link' => get_permalink($p->get_id()), 'photo' => $image ?: '', 'price' => $price, 'was' => $was, 'sizes' => array_slice($sizes, 0, 8), 'available' => (bool) $stock];
}

/* ---------- search ---------- */

const SYNONYMS = [
    'دخترونه' => 'دخترانه', 'پسرونه' => 'پسرانه', 'زنونه' => 'زنانه', 'مردونه' => 'مردانه', 'بچه گانه' => 'بچگانه', 'بچگونه' => 'بچگانه',
    'سوییشرت' => 'سویشرت', 'سوئیشرت' => 'سویشرت', 'سوئی شرت' => 'سویشرت', 'سویی شرت' => 'سویشرت', 'تی شرت' => 'تیشرت', 'تیشرتو' => 'تیشرت',
    'پیرهن' => 'پیراهن', 'کاپشنا' => 'کاپشن', 'شلوارک' => 'شلوارک', 'خاکستری' => 'طوسی', 'سیاه' => 'مشکی', 'سورمه ای' => 'سرمه ای', 'قهوه یی' => 'قهوه ای',
];

const STOP_WORDS = ['یه', 'یک', 'رو', 'را', 'از', 'به', 'با', 'در', 'تو', 'توی', 'که', 'این', 'اون', 'آن', 'هم', 'و', 'یا', 'برای', 'واسه', 'چی', 'چیا', 'چه', 'چند', 'هست', 'هستش', 'است', 'دارین', 'دارید', 'دارید؟', 'داری', 'داره', 'میخوام', 'می', 'خوام', 'میخواهم', 'خواهم', 'لطفا', 'لطفاً', 'سلام', 'مدل', 'مدلی', 'محصول', 'لباس', 'قیمت', 'موجود', 'موجوده', 'نشون', 'نشونم', 'بده', 'بدین', 'دنبال', 'میگردم', 'گردم', 'سایز', 'رنگ', 'ها', 'های', 'ای', 'تا', 'زیر', 'ارزون', 'خوب', 'جدید', 'من', 'مال', 'جدیدترین', 'پیشنهاد', 'محصولات', 'کمک', 'کمکم', 'انتخاب', 'کنم', 'کنین', 'کنید', 'چیزی', 'یکی', 'همه', 'ام', 'هاتون', 'تون'];

function search_words($q)
{
    $v = ' ' . preg_replace('/[^\pL\pN ]+/u', ' ', norm($q)) . ' ';
    foreach (SYNONYMS as $from => $to) {
        $v = str_replace(" $from ", " $to ", $v);
    }
    $words = array_filter(preg_split('/ +/', trim($v)), static fn($w) => mb_strlen($w) > 1 && !in_array($w, STOP_WORDS, true));
    return array_values(array_unique($words));
}

/** Compact searchable text for the whole shop, rebuilt after product edits. */
function catalog_index()
{
    $key = 'ltg_index_' . (int) get_option('ltg_index_rev');
    $index = get_transient($key);
    if (is_array($index)) {
        return $index;
    }
    $index = [];
    $ids = get_posts(['post_type' => 'product', 'post_status' => 'publish', 'has_password' => false, 'posts_per_page' => 3000, 'orderby' => 'date', 'order' => 'DESC', 'fields' => 'ids', 'no_found_rows' => true]);
    foreach (array_chunk($ids, 200) as $chunk) {
        _prime_post_caches($chunk, true, true);
        foreach ($chunk as $id) {
            $terms = [];
            foreach (get_object_taxonomies('product') as $tax) {
                if (in_array($tax, ['product_type', 'product_visibility', 'product_shipping_class'], true)) {
                    continue;
                }
                foreach (get_the_terms($id, $tax) ?: [] as $term) {
                    $terms[] = $term->name;
                }
            }
            foreach ((array) get_post_meta($id, '_product_attributes', true) as $attr) {
                if (is_array($attr) && empty($attr['is_taxonomy'])) {
                    $terms[] = str_replace('|', ' ', (string) ($attr['value'] ?? ''));
                }
            }
            $post = get_post($id);
            $clean = static fn($s) => ' ' . implode(' ', search_words($s)) . ' ';
            $index[$id] = [$clean($post->post_title), $clean(implode(' ', array_unique($terms))), $clean(mb_substr(wp_strip_all_tags($post->post_excerpt . ' ' . $post->post_content), 0, 400))];
        }
    }
    set_transient($key, $index, 12 * HOUR_IN_SECONDS);
    return $index;
}

function forget_index()
{
    static $done = false;
    if (!$done) {
        $done = true;
        $rev = (int) get_option('ltg_index_rev');
        delete_transient('ltg_index_' . $rev);
        update_option('ltg_index_rev', $rev + 1, true);
    }
}
foreach (['woocommerce_new_product', 'woocommerce_update_product', 'woocommerce_delete_product', 'woocommerce_trash_product', 'edited_product_cat', 'untrashed_post'] as $hook) {
    add_action($hook, __NAMESPACE__ . '\forget_index');
}

/**
 * Ranked product ids. Text match comes from the index, stock is always read live.
 * Filters: size, color, max_price. $exact is false when a filter had to be dropped.
 */
function find_products($query, $filters = [], $limit = 6)
{
    $words = search_words($query);
    $scores = $found = $seen = [];
    $index = catalog_index();
    foreach ($index as $id => [$title, $terms, $text]) {
        foreach ($words as $w) {
            $best = 0;
            foreach ([[$title, 10], [$terms, 6], [$text, 2]] as [$field, $weight]) {
                if (str_contains($field, " $w ")) {
                    $best = max($best, $weight);
                } elseif (mb_strlen($w) > 2 && str_contains($field, " $w")) {
                    $best = max($best, $weight * .8);
                } elseif (mb_strlen($w) > 4 && str_contains($field, ' ' . mb_substr($w, 0, -1))) {
                    $best = max($best, $weight * .5);
                }
            }
            if ($best > 0) {
                $found[$id][$w] = $best;
                $seen[$w] = ($seen[$w] ?? 0) + 1;
            }
        }
        if (!$words) {
            $scores[$id] = 0;
        }
    }
    // A word few products share says more than «دخترانه», and the print on a shirt (TINY) says most.
    $worth = [];
    foreach ($words as $w) {
        $worth[$w] = log(2 + count($index) / max(1, $seen[$w] ?? 0)) * (preg_match('/^[a-z]{3,}$/', $w) ? 2 : 1);
    }
    foreach ($found as $id => $hits) {
        $covered = array_sum(array_intersect_key($worth, $hits)) / array_sum($worth);
        // Covering every word matters more than matching one of them well.
        $scores[$id] = array_sum(array_map(static fn($w, $best) => $best * $worth[$w], array_keys($hits), $hits)) * $covered ** 2;
    }
    if (!$scores) {
        return ['ids' => [], 'exact' => false];
    }
    arsort($scores);
    $top = reset($scores);
    if ($words) {
        // With a colour or size to go by, a looser name match that has it is still worth showing.
        $floor = $top * (empty($filters['size']) && empty($filters['color']) ? .45 : .1);
        $scores = array_filter($scores, static fn($s) => $s >= $floor);
    }
    $size = !empty($filters['size']) ? sizekey($filters['size']) : '';
    $color = !empty($filters['color']) ? implode(' ', search_words($filters['color'])) : '';
    $max = (float) ($filters['max_price'] ?? 0);
    $match = $loose = [];
    foreach (array_slice(array_keys($scores), 0, 60) as $id) {
        $p = product($id);
        if (!$p || !($stock = inventory($p))) {
            continue;
        }
        if ($max > 0 && (float) wc_get_price_to_display($p) > $max) {
            continue;
        }
        $ok = array_filter($stock, static fn($v) => (!$size || sizekey($v['size']) === $size) && (!$color || str_contains(' ' . implode(' ', search_words($v['color'])), " $color") || ($v['color'] === '' && str_contains(norm($p->get_name()), $color))));
        if ($ok) {
            $match[] = $id;
        } else {
            $loose[] = $id;
        }
        if (count($match) >= $limit) {
            break;
        }
    }
    // Named exactly, but not in this colour or size: hiding it would pass off another product as the one asked for.
    $near = $match && $words && $loose && $scores[$loose[0]] > $scores[$match[0]] * 1.3 ? [$loose[0]] : [];
    return $match ? ['ids' => $match, 'exact' => true, 'near' => $near] : ['ids' => array_slice($loose, 0, $limit), 'exact' => false];
}

/* ---------- compact descriptions for the model ---------- */

/** Stock grouped by color, sizes and price: far fewer tokens than one line per variation. */
function stock_lines($p, $cap = 30)
{
    $groups = [];
    foreach (inventory($p) as $v) {
        $groups[$v['color'] . '|' . $v['other'] . '|' . $v['price']][] = ($v['size'] === '' ? '' : size_label($v['size'])) . ($v['left'] ? ' (فقط ' . $v['left'] . ' عدد)' : '');
    }
    $lines = [];
    foreach (array_slice($groups, 0, $cap, true) as $key => $sizes) {
        [$color, $other, $price] = explode('|', $key);
        $lines[] = implode(' · ', array_filter([$color, $other, implode('، ', array_filter(array_unique($sizes))), $price]));
    }
    if (count($groups) > $cap) {
        $lines[] = '(فهرست کامل نیست)';
    }
    return $lines;
}

function product_brief($p)
{
    $chart = chart($p);
    $facts = ['id' => $p->get_id(), 'name' => $p->get_name(), 'in_stock' => stock_lines($p) ?: 'ناموجود'];
    $missing = array_values(array_diff(palette($p), array_column(inventory($p), 'color')));
    if ($missing) {
        $facts['colors_sold_out'] = $missing;
    }
    if ($chart) {
        $facts['size_chart_cm'] = array_map(static fn($r) => $r['size'] . ': ' . implode('، ', array_map(static fn($c, $v) => "$c $v", $chart['cols'], $r['values'])), $chart['rows']);
    }
    $specs = [];
    foreach ($p->get_attributes() as $attr) {
        if (is_object($attr) && $attr->get_visible() && !$attr->get_variation()) {
            $specs[] = wc_attribute_label($attr->get_name()) . ': ' . implode('، ', $attr->is_taxonomy() ? wc_get_product_terms($p->get_id(), $attr->get_name(), ['fields' => 'names']) : $attr->get_options());
        }
    }
    if ($specs) {
        $facts['specs'] = array_slice($specs, 0, 12);
    }
    $html = preg_replace('~<table.*?</table>~isu', ' ', $p->get_short_description() . ' ' . $p->get_description());
    $text = trim(preg_replace('/\s+/u', ' ', wp_strip_all_tags(strip_shortcodes($html))));
    if ($text !== '') {
        $facts['description'] = mb_substr($text, 0, 700);
    }
    return $facts;
}

/** Closest size at or above a garment the customer already owns. Pure arithmetic, no guessing. */
function compare_garment($p, $measures)
{
    $chart = chart($p);
    if (!$chart) {
        return ['error' => 'این محصول جدول اندازه ندارد.'];
    }
    $given = [];
    foreach ($chart['cols'] as $i => $col) {
        foreach ($measures as $name => $value) {
            $a = norm($col);
            $b = norm($name);
            if (is_numeric($value) && $b !== '' && (str_contains($a, $b) || str_contains($b, $a))) {
                $given[$i] = (float) $value;
            }
        }
    }
    $given = array_filter($given, static fn($v) => $v >= 5 && $v <= 200);
    if (!$given) {
        return ['error' => 'هیچ اندازه‌ای با ستون‌های جدول جور نشد.', 'columns' => $chart['cols']];
    }
    $rows = [];
    foreach ($chart['rows'] as $row) {
        $diff = [];
        foreach ($given as $i => $v) {
            $diff[$chart['cols'][$i]] = round($row['values'][$i] - $v, 1);
        }
        $rows[] = ['size' => $row['size'], 'difference_cm' => $diff, 'ok' => min($diff) >= 0 && max($diff) <= 5, 'rank' => max(array_map('abs', $diff))];
    }
    usort($rows, static fn($a, $b) => [$b['ok'], $a['rank']] <=> [$a['ok'], $b['rank']]);
    $best = $rows[0];
    $colors = array_values(array_unique(array_column(array_filter(inventory($p), static fn($v) => sizekey($v['size']) === sizekey($best['size'])), 'color')));
    return ['closest_size' => $best['size'], 'good_match' => $best['ok'], 'difference_cm' => $best['difference_cm'], 'in_stock_colors' => $colors ?: 'ناموجود', 'missing_measures' => array_values(array_diff_key($chart['cols'], $given))];
}
