<?php
defined('WP_UNINSTALL_PLUGIN') || exit;

global $wpdb;
$wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}ltg_messages, {$wpdb->prefix}ltg_counters");
$wpdb->query("DELETE FROM {$wpdb->options} WHERE option_name LIKE 'ltg\\_%' OR option_name LIKE '\\_transient\\_ltg\\_%' OR option_name LIKE '\\_transient\\_timeout\\_ltg\\_%'");
$dir = wp_upload_dir(null, false)['basedir'] . '/leto-chat';
if (is_dir($dir)) {
    foreach (glob($dir . '/{*,.htaccess}', GLOB_BRACE) ?: [] as $file) {
        if (is_file($file)) {
            unlink($file);
        }
    }
    rmdir($dir);
}
