<?php
namespace LetoGuide;

defined('ABSPATH') || exit;

/** Readable text color on the shop's own accent. */
function ink_on($hex)
{
    [$r, $g, $b] = array_map(static fn($h) => (hexdec($h) / 255) ** 2.2, str_split(ltrim(strlen($hex) === 4 ? preg_replace('/([0-9a-f])/i', '$1$1', $hex) : $hex, '#'), 2));
    return .2126 * $r + .7152 * $g + .0722 * $b > .4 ? '#1b2320' : '#ffffff';
}

add_action('wp_enqueue_scripts', static function () {
    if (!setting('enabled') || !function_exists('is_product') || is_checkout() || is_feed() || is_preview() || is_customize_preview()) {
        return;
    }
    $color = setting('color');
    $pid = is_product() ? get_queried_object_id() : 0;
    wp_enqueue_style('leto-guide', plugins_url('assets/widget.css', FILE), [], VERSION);
    wp_add_inline_style('leto-guide', sprintf(':root{--ltg-accent:%s;--ltg-on-accent:%s}', $color, ink_on($color)));
    wp_enqueue_script('leto-guide', plugins_url('assets/widget.js', FILE), [], VERSION, ['in_footer' => true, 'strategy' => 'defer']);
    $p = $pid ? product($pid) : null;
    // Not wp_localize_script: that turns 0 into the truthy string "0".
    wp_add_inline_script('leto-guide', 'window.letoGuide=' . wp_json_encode([
        'url' => admin_url('admin-ajax.php', 'relative'),
        'nonce' => is_user_logged_in() ? wp_create_nonce('leto_guide') : '',
        'scope' => substr(hash_hmac('sha256', (string) get_current_user_id(), wp_salt()), 0, 12),
        'pid' => $p ? $pid : 0,
        'chart' => $p && chart($p) ? 1 : 0,
        'store' => setting('store'),
        'persona' => setting('persona'),
        'greeting' => setting('greeting'),
        'phone' => preg_replace('/[^0-9+]/', '', (string) setting('phone')),
        'photos' => setting('photos') ? 1 : 0,
    ], JSON_HEX_TAG | JSON_HEX_AMP) . ';', 'before');
});
