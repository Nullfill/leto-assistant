<?php
/**
 * "Test with real products": the assistant answers like it would for a customer, about products picked
 * from this shop, and code grades each answer against the live inventory. Nothing reaches the inbox.
 */
namespace LetoGuide;

defined('ABSPATH') || exit;

/** Three questions for each of up to three products, chosen anew every time. */
function shop_test_plan()
{
    $plan = [];
    $ids = array_keys(catalog_index());
    shuffle($ids);
    $picked = 0;
    foreach (array_slice($ids, 0, 150) as $id) {
        $p = product($id);
        $stock = $p && $p->is_type('variable') && $p->get_image_id() ? inventory($p) : [];
        $colors = array_values(array_unique(array_filter(array_column($stock, 'color'))));
        $sizes = known_sizes($p ?: new \WC_Product_Simple());
        if (!$colors || !$sizes) {
            continue;
        }
        $gap = null;
        foreach (array_unique(array_merge($colors, palette($p))) as $c) {
            foreach ($sizes as $s) {
                $gap = $gap ?: (pair_in_stock($p, norm($c), $s) ? null : [$c, $s]);
            }
        }
        $have = $stock[array_rand($stock)];
        if (!$gap || $have['size'] === '' || $have['color'] === '') {
            continue;
        }
        $plan[] = ['id' => $id, 'kind' => 'gone', 'pid' => $id, 'color' => $gap[0], 'size' => $gap[1], 'q' => $gap[0] . ' سایز ' . size_label($gap[1]) . ' دارین؟'];
        $plan[] = ['id' => $id, 'kind' => 'have', 'pid' => $id, 'color' => $have['color'], 'size' => sizekey($have['size']), 'q' => $have['color'] . 'ش سایز ' . size_label($have['size']) . ' موجوده؟ قیمتش چنده؟'];
        if (setting('vision')) {
            $plan[] = ['id' => $id, 'kind' => 'photo', 'pid' => 0, 'q' => 'همین رو دارین؟ لینکش رو بدین'];
        }
        if (++$picked === 3) {
            break;
        }
    }
    return $plan;
}

/** A customer-like copy of the product photo: cropped and recompressed, so it is not the same file. */
function shop_test_photo($p)
{
    require_once ABSPATH . 'wp-admin/includes/file.php';
    $editor = wp_get_image_editor((string) get_attached_file($p->get_image_id()));
    if (is_wp_error($editor)) {
        return '';
    }
    ['width' => $w, 'height' => $h] = $editor->get_size();
    $editor->crop((int) ($w * .06), (int) ($h * .05), (int) ($w * .88), (int) ($h * .9));
    $editor->resize(900, 900);
    $editor->set_quality(70);
    $tmp = wp_tempnam('ltg') . '.jpg';
    $saved = $editor->save($tmp, 'image/jpeg');
    $name = is_wp_error($saved) ? '' : photo_store($saved['path'])[0];
    @unlink($tmp);
    @unlink(substr($tmp, 0, -4));
    return $name;
}

/** What the answer tells the customer about the colour and size asked: true for available. */
function shop_test_grade($p, $step, $text)
{
    $claims = stock_claims($text, $step['q'], [$p]);
    foreach ($claims as [$color, $size, $yes]) {
        if (($color === '' || same_color($color, $step['color'])) && ($size === '' || $size === $step['size'])) {
            return $yes;
        }
    }
    // «نه، بنفشش فقط ۴۵ و ۵۰ هست» says no by naming what there is.
    return !$claims && !preg_match(SAYS_NO, norm($text)) && !preg_match('/^نه(?!\pL)/u', norm($text));
}

function shop_test_step($step)
{
    global $wpdb;
    $p = product($step['id']);
    $room = room_id(bin2hex(random_bytes(24)));
    $photo = $step['kind'] === 'photo' && $p ? shop_test_photo($p) : '';
    $started = microtime(true);
    try {
        put_msg($room, 'user', $step['q'], $step['pid'], null, $photo);
        $reply = $p ? agent_reply($room, $step['pid']) : null;
    } finally {
        $wpdb->delete(table(), ['room' => $room]);
        if ($photo) {
            photo_delete($photo);
        }
    }
    $row = ['product' => $p ? $p->get_name() : '', 'photo' => $photo !== '', 'q' => $step['q'], 'seconds' => round(microtime(true) - $started, 1)];
    if (!$reply || isset($reply['handoff'])) {
        $error = get_option('ltg_last_error');
        return $row + ['ok' => false, 'text' => isset($reply['handoff']) ? '(گفت‌وگو را به پشتیبان سپرد)' : '(هوش مصنوعی جواب نداد)', 'why' => $reply ? '' : (is_array($error) && $error['ts'] >= (int) $started ? $error['text'] : 'هوش مصنوعی خاموش است یا سهمیه‌اش تمام شده.')];
    }
    if ($step['kind'] === 'photo') {
        $names = array_map(static fn($id) => product($id)->get_name(), $reply['cards']);
        $ok = in_array($step['id'], $reply['cards'], true);
        $why = $ok ? 'کارت همان محصول را داد.' : ($names ? 'کارت محصول دیگری را داد: ' . implode('، ', $names) : 'کارت محصول را نداد.');
    } else {
        $what = $step['color'] . ' سایز ' . size_label($step['size']);
        $yes = pair_in_stock($p, norm($step['color']), $step['size']);
        $ok = shop_test_grade($p, $step, $reply['text']) === $yes;
        $why = "در انبار: $what " . ($yes ? 'موجود است.' : 'موجود نیست.');
    }
    return $row + ['ok' => $ok, 'text' => $reply['text'], 'why' => $why];
}

add_action('wp_ajax_ltg_shop_test', static function () {
    if (!current_user_can('manage_options')) {
        wp_send_json_error(null, 403);
    }
    check_ajax_referer('ltg_test_ai', 'nonce');
    $key = 'ltg_shop_test_' . get_current_user_id();
    $n = absint($_POST['step'] ?? 0);
    if ($n === 0) {
        ai_resume();
        set_transient($key, shop_test_plan(), HOUR_IN_SECONDS);
    }
    $plan = get_transient($key) ?: [];
    if (!isset($plan[$n])) {
        wp_send_json_success(['total' => count($plan), 'row' => null]);
    }
    if (function_exists('set_time_limit')) {
        @set_time_limit(120);
    }
    // The assistant should see a guest, not the shop's manager.
    wp_set_current_user(0);
    wp_send_json_success(['total' => count($plan), 'row' => shop_test_step($plan[$n])]);
});
