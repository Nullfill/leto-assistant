<?php
/** What the shop widget talks to: send a message, poll for new ones. */
namespace LetoGuide;

defined('ABSPATH') || exit;

function wants_person($q)
{
    $v = norm($q);
    return (bool) preg_match('/اپراتور|(?<!\pL)(?:با )?(?:پشتیبان انسانی|کارشناس|مدیر)(?!\pL).{0,20}(?:حرف|صحبت|وصل|میخوام|می خوام|بده|کنم)|پشتیبان انسانی|^(?:با )?پشتیبان(?:ی)?(?: صحبت| حرف| میخوام| می خوام| وصل)?|(?:با )(?:یه |یک )?(?:انسان|آدم(?: واقعی)?|نفر) (?:حرف|صحبت)|وصل(?:م)? کن(?:ین|ید)? به/u', $v);
}

/** Puts the conversation in the staff queue and tells them. */
function start_handoff($room, $mid, $pid, $question, $photo, $summary)
{
    $text = "وصلتون کردم به همکارم 🌷 همین‌جا جوابتون رو می‌ده.\n\nاگه نکته یا عکسی هست، تا اون موقع بفرستین.";
    $id = put_msg($room, 'request', $text, $pid, $summary !== '' ? ['summary' => $summary] : null);
    if (!$id) {
        return 0;
    }
    $note = ($summary !== '' ? "خلاصه: $summary\n" : '') . $question;
    tg_notify($room, $id, $mid, $pid, $note, $photo);
    $email = setting('notify_email');
    if ($email && allow('mail', 30, HOUR_IN_SECONDS)) {
        wp_mail($email, 'درخواست پشتیبان در ' . setting('store'), $note . "\n\n" . admin_url('admin.php?page=ltg-threads') . "\n");
    }
    return $id;
}

function chat_send()
{
    nocache_headers();
    if (is_user_logged_in()) {
        check_ajax_referer('leto_guide', 'nonce');
    }
    $room = room_id(incoming('thread'));
    $q = mb_substr(incoming_text('q'), 0, 1000);
    $has_file = !empty($_FILES['photo']['name']);
    if (!$room || ($q === '' && !$has_file) || !setting('enabled') || !function_exists('wc_get_product')) {
        wp_send_json_error(null, 400);
    }
    if (!allow('chat|' . ip_key(), 20, 60) || !allow('chat|' . ip_key(), 400, DAY_IN_SECONDS)) {
        wp_send_json_error(['text' => 'یه کم تند شد! یه دقیقه دیگه دوباره بنویسین.'], 429);
    }
    $photo = '';
    if ($has_file) {
        if (!setting('photos')) {
            wp_send_json_error(['text' => 'فعلاً امکان فرستادن عکس نیست.'], 400);
        }
        if (!allow('photo|' . ip_key(), 25, DAY_IN_SECONDS)) {
            wp_send_json_error(['text' => 'امروز عکس زیاد فرستادین؛ لطفاً با متن ادامه بدین.'], 429);
        }
        [$photo, $error] = photo_accept($_FILES['photo']);
        if ($error) {
            wp_send_json_error(['text' => $error], 400);
        }
    }
    $pid = absint(incoming('pid'));
    $pid = product($pid) ? $pid : 0;
    $q = strip_secrets($q);
    $mid = put_msg($room, 'user', $q, $pid, null, $photo);
    if (!$mid) {
        photo_delete($photo);
        wp_send_json_error(['text' => 'پیام ثبت نشد. دوباره امتحان کنین.'], 500);
    }
    // The answer may take a while; do not hold the visitor's session meanwhile.
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
    if (function_exists('set_time_limit')) {
        @set_time_limit(90);
    }
    answer_message($room, $mid, $q, $pid, $photo, incoming('intent') === 'human');
    $rows = array_values(array_filter(history($room, $mid - 1, 30), static fn($r) => (int) $r['id'] >= $mid));
    wp_send_json_success(['messages' => array_map(__NAMESPACE__ . '\present', $rows), 'desk' => desk($room), 'watch' => desk($room) !== '' || open_request($room)]);
}
add_action('wp_ajax_leto_guide', __NAMESPACE__ . '\chat_send');
add_action('wp_ajax_nopriv_leto_guide', __NAMESPACE__ . '\chat_send');

function answer_message($room, $mid, $q, $pid, $photo, $button)
{
    $desk = desk($room);
    if ($desk) {
        // A person has the conversation: deliver, and stay quiet.
        if ($start = tg_session($room)) {
            tg_notify($room, $start, $mid, $pid, $q, $photo);
        }
        return;
    }
    if ($button || wants_person($q)) {
        start_handoff($room, $mid, $pid, $button ? 'مشتری دکمهٔ پشتیبان را زد.' : $q, $photo, '');
        return;
    }
    $reply = agent_reply($room, $pid);
    if (isset($reply['handoff'])) {
        start_handoff($room, $mid, $pid, $q, $photo, $reply['handoff']);
        return;
    }
    $reply = $reply ?: local_reply($room, $q, $pid, $photo !== '');
    if (is_complaint($q) && !open_request($room)) {
        // Whoever answered, an upset customer always gets a way to a person.
        $reply['human'] = true;
        if (!preg_match('/همکار|پشتیبان/u', $reply['text'])) {
            $reply['text'] .= "\n\nبرای پیگیری‌اش می‌تونین همین الان با همکارم صحبت کنین.";
        }
    }
    if (desk($room)) {
        return; // Someone took over while the answer was being written.
    }
    put_msg($room, 'bot', $reply['text'], $pid, array_filter(['cards' => $reply['cards'], 'chips' => $reply['chips'], 'human' => $reply['human'], 'fit' => $reply['fit']]));
}

function chat_poll()
{
    nocache_headers();
    if (is_user_logged_in()) {
        check_ajax_referer('leto_guide', 'nonce');
    }
    $room = room_id(incoming('thread'));
    if (!$room) {
        wp_send_json_error(null, 400);
    }
    if (!allow('poll|' . ip_key(), 90, 60)) {
        wp_send_json_error(null, 429);
    }
    tg_sync($room);
    $rows = history($room, absint(incoming('after')), 80);
    wp_send_json_success(['messages' => array_map(__NAMESPACE__ . '\present', $rows), 'desk' => desk($room), 'watch' => desk($room) !== '' || open_request($room)]);
}
add_action('wp_ajax_ltg_poll', __NAMESPACE__ . '\chat_poll');
add_action('wp_ajax_nopriv_ltg_poll', __NAMESPACE__ . '\chat_poll');
