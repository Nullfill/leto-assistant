<?php
/**
 * Plugin Name: دستیار فروش و پشتیبانی لیتو
 * Description: پشتیبان هوشمند فروشگاه: گفت‌وگوی طبیعی، موجودی و سایز، تحلیل عکس، پیگیری سفارش و مرسوله، و تحویل به پشتیبان انسانی.
 * Version: 2.4.0
 * Requires at least: 6.2
 * Requires PHP: 8.0
 * Requires Plugins: woocommerce
 */
namespace LetoGuide;

defined('ABSPATH') || exit;

const VERSION = '2.4.0';
const RETENTION = 7 * 86400;
define(__NAMESPACE__ . '\DIR', __DIR__);
define(__NAMESPACE__ . '\FILE', __FILE__);

foreach (['util', 'settings', 'store', 'photos', 'catalog', 'orders', 'telegram', 'bridge', 'llm', 'check', 'agent', 'selftest', 'local', 'chat', 'parcel', 'inbox', 'widget'] as $part) {
    require_once __DIR__ . "/includes/$part.php";
}

add_action('before_woocommerce_init', static function () {
    if (class_exists('\Automattic\WooCommerce\Utilities\FeaturesUtil')) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', __FILE__, true);
    }
});
add_action('init', static function () {
    if (!wp_next_scheduled('ltg_daily_cleanup')) {
        wp_schedule_event(time() + 3600, 'daily', 'ltg_daily_cleanup');
    }
});
register_deactivation_hook(__FILE__, static function () {
    wp_clear_scheduled_hook('ltg_daily_cleanup');
});
add_filter('plugin_action_links_' . plugin_basename(__FILE__), static function ($links) {
    array_unshift($links, '<a href="' . esc_url(admin_url('admin.php?page=ltg-settings')) . '">تنظیمات</a>');
    return $links;
});
