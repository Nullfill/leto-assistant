<?php
/** Conversations: schema, reading, writing, retention. */
namespace LetoGuide;

defined('ABSPATH') || exit;

function table()
{
    global $wpdb;
    return $wpdb->prefix . 'ltg_messages';
}

function setup_store()
{
    if (get_option('ltg_schema') === '6') {
        return;
    }
    global $wpdb;
    $t = table();
    $charset = $wpdb->get_charset_collate();
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    dbDelta("CREATE TABLE $t (
 id bigint unsigned NOT NULL AUTO_INCREMENT,
 room char(64) NOT NULL,
 ts bigint unsigned NOT NULL,
 sender varchar(12) NOT NULL,
 body text NOT NULL,
 topic varchar(12) NOT NULL,
 pid bigint unsigned NOT NULL,
 folder tinyint unsigned NOT NULL DEFAULT 0,
 tg_reply bigint unsigned DEFAULT NULL,
 photo varchar(64) NOT NULL DEFAULT '',
 meta text DEFAULT NULL,
 PRIMARY KEY  (id),
 UNIQUE KEY tg_reply (tg_reply),
 KEY room_idx (room,id),
 KEY by_time (ts)
 ) $charset;");
    dbDelta("CREATE TABLE {$wpdb->prefix}ltg_counters (
 k char(40) NOT NULL,
 n int unsigned NOT NULL,
 expires bigint unsigned NOT NULL,
 PRIMARY KEY  (k),
 KEY expires (expires)
 ) $charset;");
    if ($wpdb->get_var("SHOW COLUMNS FROM $t LIKE 'meta'") === 'meta') {
        update_option('ltg_schema', '6', true);
        // Left over from 1.x: per-message option rows.
        $wpdb->query("DELETE FROM {$wpdb->options} WHERE option_name LIKE 'ltg\\_chat\\_%' OR option_name LIKE 'ltg\\_limit\\_%'");
    }
}
add_action('init', __NAMESPACE__ . '\setup_store', 1);

/** The browser holds the token; the database only ever sees this hash. */
function room_id($token)
{
    if (!is_string($token) || !preg_match('/^[a-f0-9]{48}$/D', $token)) {
        return '';
    }
    return hash_hmac('sha256', get_current_user_id() . '|' . $token, wp_salt('auth'));
}

function put_msg($room, $sender, $body, $pid = 0, $meta = null, $photo = '')
{
    global $wpdb;
    if (!$room) {
        return 0;
    }
    $ok = $wpdb->insert(table(), [
        'room' => $room, 'ts' => time(), 'sender' => $sender, 'body' => mb_substr($body, 0, 6000), 'topic' => 'chat',
        'pid' => (int) $pid, 'photo' => $photo, 'meta' => $meta ? wp_json_encode($meta, JSON_UNESCAPED_UNICODE) : null,
    ]);
    return $ok ? (int) $wpdb->insert_id : 0;
}

/** Newest $limit rows, or the first $limit rows after an id. Always oldest first. */
function history($room, $after = 0, $limit = 80)
{
    global $wpdb;
    $t = table();
    $dir = $after ? 'ASC' : 'DESC';
    $rows = $wpdb->get_results($wpdb->prepare("SELECT id,ts,sender,body,pid,photo,meta FROM $t WHERE room=%s AND id>%d AND ts>=%d ORDER BY id $dir LIMIT %d", $room, $after, time() - RETENTION, $limit), ARRAY_A) ?: [];
    return $after ? $rows : array_reverse($rows);
}

/**
 * Who is answering: 'staff', 'waiting' (asked for a person, none came yet) or ''.
 * Neither state lasts forever, so nobody is left talking to an empty room.
 */
function desk($room)
{
    global $wpdb;
    $t = table();
    $row = $wpdb->get_row($wpdb->prepare("SELECT sender,ts FROM $t WHERE room=%s AND sender IN ('staff','resume','request') AND ts>=%d ORDER BY id DESC LIMIT 1", $room, time() - RETENTION));
    if (!$row || $row->sender === 'resume') {
        return '';
    }
    $age = time() - (int) $row->ts;
    if ($row->sender === 'staff') {
        return $age < 12 * 3600 ? 'staff' : '';
    }
    return $age < 60 * (int) setting('wait_minutes') ? 'waiting' : '';
}

/** An open request is one no person has answered or closed. */
function open_request($room)
{
    global $wpdb;
    $t = table();
    return $wpdb->get_var($wpdb->prepare("SELECT sender FROM $t WHERE room=%s AND sender IN ('staff','resume','request') AND ts>=%d ORDER BY id DESC LIMIT 1", $room, time() - RETENTION)) === 'request';
}

/** What both the shop widget and the inbox receive. */
function present($row, $staff = false)
{
    $meta = json_decode((string) ($row['meta'] ?? ''), true) ?: [];
    $out = ['id' => (int) $row['id'], 'ts' => (int) $row['ts'], 'sender' => $row['sender'], 'text' => $row['body']];
    if (($row['photo'] ?? '') !== '') {
        $out['photo'] = photo_url($row['photo']);
    }
    if (!empty($meta['cards'])) {
        $out['cards'] = array_values(array_filter(array_map(__NAMESPACE__ . '\product_card', array_slice($meta['cards'], 0, 6))));
    }
    if (!$staff) {
        if (!empty($meta['chips'])) {
            $out['chips'] = $meta['chips'];
        }
        if (!empty($meta['human'])) {
            $out['human'] = true;
        }
        if (!empty($meta['fit']) && ($p = product($meta['fit'])) && ($chart = chart($p))) {
            $out['fit'] = ['name' => $p->get_name(), 'pid' => $p->get_id()] + $chart;
        }
    }
    return $out;
}

function delete_photos_where($where, ...$args)
{
    global $wpdb;
    $t = table();
    $sql = "SELECT photo FROM $t WHERE photo<>'' AND $where";
    foreach ($wpdb->get_col($args ? $wpdb->prepare($sql, ...$args) : $sql) as $name) {
        photo_delete($name);
    }
}

function cleanup()
{
    global $wpdb;
    $t = table();
    $old = time() - RETENTION;
    delete_photos_where('ts<%d', $old);
    $wpdb->query($wpdb->prepare("DELETE FROM $t WHERE ts<%d", $old));
    $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->prefix}ltg_counters WHERE expires<%d", time()));
    photo_sweep();
}
add_action('ltg_daily_cleanup', __NAMESPACE__ . '\cleanup');
