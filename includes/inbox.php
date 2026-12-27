<?php
/** Staff inbox. */
namespace LetoGuide;

defined('ABSPATH') || exit;

function waiting_count()
{
    global $wpdb;
    if (get_option('ltg_schema') !== '6') {
        return 0;
    }
    $t = table();
    return (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM (SELECT room, MAX(id) last, MAX(IF(sender IN ('staff','resume','request'),id,0)) mark FROM $t WHERE ts>=%d GROUP BY room) r JOIN $t m ON m.id=r.mark JOIN $t l ON l.id=r.last WHERE m.sender='request' AND l.folder=0", time() - RETENTION));
}

function waiting_badge()
{
    $n = current_user_can('manage_woocommerce') ? waiting_count() : 0;
    return $n ? ' <span class="awaiting-mod">' . $n . '</span>' : '';
}

function move_chat($room, $op, $latest, $folder)
{
    global $wpdb;
    $t = table();
    if (!$room || !$latest) {
        return false;
    }
    if ($op === 'erase' && $folder === 2) {
        // Only what was reviewed is deleted, never a message that arrived since.
        $still = (int) $wpdb->get_var($wpdb->prepare("SELECT id FROM $t WHERE room=%s AND folder=2 ORDER BY id DESC LIMIT 1", $room));
        if ($still !== $latest) {
            return false;
        }
        delete_photos_where('room=%s AND id<=%d', $room, $latest);
        return (bool) $wpdb->query($wpdb->prepare("DELETE FROM $t WHERE room=%s AND id<=%d", $room, $latest));
    }
    $dest = ['restore' => 0, 'archive' => 1, 'trash' => 2];
    if (!isset($dest[$op]) || $folder === $dest[$op]) {
        return false;
    }
    return (bool) $wpdb->query($wpdb->prepare("UPDATE $t a LEFT JOIN $t b ON b.room=a.room AND b.id>a.id SET a.folder=%d WHERE a.room=%s AND a.id=%d AND a.folder=%d AND b.id IS NULL", $dest[$op], $room, $latest, $folder));
}

function inbox_api()
{
    nocache_headers();
    if (!current_user_can('manage_woocommerce')) {
        wp_send_json_error(null, 403);
    }
    check_ajax_referer('ltg_staff', 'nonce');
    global $wpdb;
    $t = table();
    $op = incoming('op');
    if ($op === 'purge') {
        $cut = absint(incoming('cut'));
        if (!$cut || !current_user_can('manage_options') || !wp_verify_nonce(incoming('permit'), 'ltg_clear_' . $cut)) {
            wp_send_json_error(null, 403);
        }
        $rooms = "room NOT IN (SELECT room FROM (SELECT DISTINCT room FROM $t WHERE id>%d) fresh)";
        delete_photos_where("id<=%d AND $rooms", $cut, $cut);
        $deleted = $wpdb->query($wpdb->prepare("DELETE FROM $t WHERE id<=%d AND $rooms", $cut, $cut));
        $deleted === false ? wp_send_json_error(null, 500) : wp_send_json_success(['deleted' => $deleted]);
    }
    $room = incoming('room');
    $folder = absint(incoming('folder'));
    if (($room && !preg_match('/^[a-f0-9]{64}$/D', $room)) || $folder > 2) {
        wp_send_json_error(null, 400);
    }
    if (in_array($op, ['archive', 'restore', 'trash', 'erase'], true)) {
        if (!move_chat($room, $op, absint(incoming('latest')), $folder)) {
            wp_send_json_error(null, 409);
        }
        $room = '';
    }
    if (in_array($op, ['reply', 'resume'], true)) {
        $last = history($room, 0, 1)[0] ?? null;
        $body = $op === 'resume' ? 'همکارم گفت‌وگو رو به من برگردوند. اگه سؤال دیگه‌ای هم هست، همین‌جا بنویسین.' : mb_substr(incoming_text('body'), 0, 1500);
        $photo = '';
        if ($op === 'reply' && !empty($_FILES['photo']['name'])) {
            [$photo, $error] = photo_accept($_FILES['photo']);
            if ($error) {
                wp_send_json_error(['text' => $error], 400);
            }
        }
        if (!$last || ($body === '' && $photo === '')) {
            wp_send_json_error(null, 400);
        }
        if (!put_msg($room, $op === 'resume' ? 'resume' : 'staff', $body, $last['pid'], null, $photo)) {
            wp_send_json_error(null, 500);
        }
    }
    $limit = min(2000, max(60, absint(incoming('rooms'))));
    $depth = min(2000, max(80, absint(incoming('depth'))));
    if ($room && $folder !== (int) $wpdb->get_var($wpdb->prepare("SELECT folder FROM $t WHERE room=%s ORDER BY id DESC LIMIT 1", $room))) {
        $room = '';
    }
    if ($room && !$folder) {
        tg_sync($room);
    }
    $list = $wpdb->get_results($wpdb->prepare("SELECT m.id,m.room,m.ts,m.sender,m.pid,LEFT(m.body,110) preview,m.photo<>'' photo,x.total,d.sender desk FROM (SELECT room,MAX(id) last,COUNT(*) total,MAX(IF(sender IN ('staff','resume','request'),id,NULL)) mark FROM $t WHERE ts>=%d GROUP BY room) x JOIN $t m ON m.id=x.last LEFT JOIN $t d ON d.id=x.mark WHERE m.folder=%d ORDER BY (d.sender='request') DESC, m.id DESC LIMIT %d", time() - RETENTION, $folder, $limit + 1), ARRAY_A) ?: [];
    $more = count($list) > $limit;
    $list = array_map(static fn($r) => [
        'room' => $r['room'], 'ts' => (int) $r['ts'], 'sender' => $r['sender'], 'total' => (int) $r['total'], 'latest' => (int) $r['id'],
        'preview' => $r['preview'] !== '' ? $r['preview'] : ($r['photo'] ? 'عکس' : ''),
        'title' => $r['pid'] ? html_entity_decode(get_the_title($r['pid']), ENT_QUOTES, 'UTF-8') : '',
        'waiting' => $r['desk'] === 'request', 'unanswered' => $r['desk'] === 'staff' && $r['sender'] === 'user',
    ], array_slice($list, 0, $limit));
    $rows = $room ? history($room, 0, $depth + 1) : [];
    $older = count($rows) > $depth;
    if ($older) {
        array_shift($rows);
    }
    $page = $rows ? product(end($rows)['pid']) : null;
    $summary = '';
    foreach ($rows as $r) {
        if ($r['sender'] === 'request') {
            $summary = (json_decode((string) $r['meta'], true) ?: [])['summary'] ?? '';
        }
    }
    wp_send_json_success([
        'more' => $more, 'older' => $older, 'list' => $list, 'waiting' => waiting_count(),
        'messages' => array_map(static fn($r) => present($r, true), $rows),
        'page' => $page ? ['name' => $page->get_name(), 'link' => get_permalink($page->get_id())] : null,
        'summary' => $summary, 'desk' => $room ? desk($room) : '',
    ]);
}
add_action('wp_ajax_ltg_inbox', __NAMESPACE__ . '\inbox_api');

function inbox_page()
{
    if (!current_user_can('manage_woocommerce')) {
        return;
    }
    global $wpdb;
    $t = table();
    $snapshot = $wpdb->get_row("SELECT MAX(id) cut,COUNT(*) total,COUNT(DISTINCT room) rooms FROM $t");
    wp_enqueue_style('ltg-inbox', plugins_url('assets/inbox.css', FILE), [], VERSION);
    wp_enqueue_script('ltg-inbox', plugins_url('assets/inbox.js', FILE), [], VERSION, true);
    wp_localize_script('ltg-inbox', 'ltgStaff', [
        'url' => admin_url('admin-ajax.php'), 'nonce' => wp_create_nonce('ltg_staff'),
        'cut' => (int) $snapshot->cut, 'permit' => wp_create_nonce('ltg_clear_' . (int) $snapshot->cut),
        'canned' => array_values(array_filter(array_map('trim', explode("\n", (string) setting('canned'))))),
    ]);
    echo '<div class="wrap" dir="rtl"><h1>گفت‌وگوهای مشتریان</h1><div id="ltgi"></div>';
    if ($snapshot->cut && current_user_can('manage_options')) {
        echo '<p class="ltgi-foot"><button type="button" class="button-link button-link-delete" id="ltgi-clear">پاک کردن دائمی ' . esc_html(fa($snapshot->total)) . ' پیام از ' . esc_html(fa($snapshot->rooms)) . ' گفت‌وگو</button></p>';
    }
    echo '</div>';
}
