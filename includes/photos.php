<?php
/** Customer and staff photos: every upload is decoded and re-encoded, never stored as sent. */
namespace LetoGuide;

defined('ABSPATH') || exit;

const PHOTO_BYTES = 8 * 1048576;
const PHOTO_EDGE = 1400;

function photo_dir()
{
    $dir = wp_upload_dir(null, false)['basedir'] . '/leto-chat';
    if (!is_dir($dir)) {
        wp_mkdir_p($dir);
        @file_put_contents($dir . '/index.php', "<?php // silence\n");
        @file_put_contents($dir . '/.htaccess', "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n");
    }
    return $dir;
}

function photo_path($name)
{
    return preg_match('/^[a-f0-9]{40}\.jpg$/D', (string) $name) ? photo_dir() . '/' . $name : '';
}

/** Returns [name, error]. */
function photo_accept($file)
{
    if (!is_array($file) || !is_string($file['tmp_name'] ?? null) || ($file['error'] ?? 1) !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
        $big = in_array($file['error'] ?? 0, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true);
        return ['', $big ? 'حجم عکس زیاده. یه عکس سبک‌تر بفرستین.' : 'عکس کامل نرسید. دوباره امتحان کنین.'];
    }
    return photo_store($file['tmp_name']);
}

function photo_store($path)
{
    $size = @filesize($path);
    $info = $size && $size <= PHOTO_BYTES ? @getimagesize($path) : false;
    $allowed = [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP];
    if (!$info || !in_array($info[2], $allowed, true)) {
        return ['', 'این فایل عکس قابل‌قبولی نیست. لطفاً JPG یا PNG یا WebP تا ۸ مگابایت بفرستین.'];
    }
    // Reject decompression bombs before any pixel is decoded.
    if ($info[0] < 16 || $info[1] < 16 || $info[0] * $info[1] > 40000000) {
        return ['', 'ابعاد این عکس مناسب نیست. یه عکس معمولی‌تر بفرستین.'];
    }
    require_once ABSPATH . 'wp-admin/includes/image.php';
    require_once ABSPATH . 'wp-admin/includes/file.php';
    wp_raise_memory_limit('image');
    $editor = wp_get_image_editor($path, ['mime_type' => $info['mime']]);
    if (is_wp_error($editor)) {
        return ['', 'این عکس باز نشد. یه عکس دیگه امتحان کنین.'];
    }
    if (method_exists($editor, 'maybe_exif_rotate')) {
        $editor->maybe_exif_rotate();
    }
    $editor->resize(PHOTO_EDGE, PHOTO_EDGE);
    $editor->set_quality(82);
    $name = bin2hex(random_bytes(20)) . '.jpg';
    $saved = $editor->save(photo_path($name), 'image/jpeg');
    if (is_wp_error($saved) || !is_file(photo_path($name))) {
        return ['', 'ذخیرهٔ عکس ممکن نشد. کمی بعد دوباره امتحان کنین.'];
    }
    photo_clean_metadata(photo_path($name));
    return [$name, ''];
}

/** Imagick can keep EXIF (location, device). A GD pass always drops it. */
function photo_clean_metadata($path)
{
    if (!function_exists('imagecreatefromjpeg') || !($im = @imagecreatefromjpeg($path))) {
        return;
    }
    imagejpeg($im, $path, 84);
}

function photo_token($name, $expires)
{
    return substr(hash_hmac('sha256', "photo|$name|$expires", wp_salt('auth')), 0, 32);
}

function photo_url($name, $ttl = 0)
{
    // A stable daily expiry keeps the URL cacheable between polls.
    $expires = $ttl ? time() + $ttl : (intdiv(time(), 86400) + 2) * 86400;
    return add_query_arg(['action' => 'ltg_photo', 'n' => $name, 'e' => $expires, 't' => photo_token($name, $expires)], admin_url('admin-ajax.php'));
}

function photo_serve()
{
    $name = is_string($_GET['n'] ?? null) ? $_GET['n'] : '';
    $expires = absint($_GET['e'] ?? 0);
    $token = is_string($_GET['t'] ?? null) ? $_GET['t'] : '';
    $path = photo_path($name);
    if (!$path || $expires < time() || !hash_equals(photo_token($name, $expires), $token) || !is_file($path)) {
        status_header(404);
        exit;
    }
    while (ob_get_level()) {
        ob_end_clean();
    }
    header('Content-Type: image/jpeg');
    header('Content-Length: ' . filesize($path));
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, max-age=86400');
    header('X-Robots-Tag: noindex');
    readfile($path);
    exit;
}
add_action('wp_ajax_ltg_photo', __NAMESPACE__ . '\photo_serve');
add_action('wp_ajax_nopriv_ltg_photo', __NAMESPACE__ . '\photo_serve');

function photo_delete($name)
{
    $path = photo_path($name);
    if ($path && is_file($path)) {
        wp_delete_file($path);
    }
}

/** Files whose row vanished. */
function photo_sweep()
{
    foreach (glob(photo_dir() . '/*.jpg') ?: [] as $path) {
        if (filemtime($path) < time() - RETENTION - 86400) {
            photo_delete(basename($path));
        }
    }
}

/** Base64 JPEG for a vision model, at most $edge pixels wide or tall. */
function image_for_model($path, $edge = 768)
{
    if (!is_file($path) || !($info = @getimagesize($path)) || $info[0] * $info[1] > 40000000) {
        return '';
    }
    if ($info[2] === IMAGETYPE_JPEG && max($info[0], $info[1]) <= $edge && filesize($path) < 150000) {
        return base64_encode(file_get_contents($path));
    }
    require_once ABSPATH . 'wp-admin/includes/file.php';
    $editor = wp_get_image_editor($path);
    if (is_wp_error($editor)) {
        return '';
    }
    $editor->resize($edge, $edge);
    $editor->set_quality(78);
    $tmp = wp_tempnam('ltg') . '.jpg';
    $saved = $editor->save($tmp, 'image/jpeg');
    $data = is_wp_error($saved) ? '' : base64_encode((string) @file_get_contents($saved['path']));
    @unlink($tmp);
    @unlink(substr($tmp, 0, -4));
    return $data;
}
