<?php
namespace LetoGuide;

defined('ABSPATH') || exit;

const FA_DIGITS = ['۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹'];
const AR_DIGITS = ['٠', '١', '٢', '٣', '٤', '٥', '٦', '٧', '٨', '٩'];

/** Latin digits, unified Persian letters, single spaces, lower case. */
function norm($s)
{
    $s = strtr((string) $s, array_combine(FA_DIGITS, range(0, 9)) + array_combine(AR_DIGITS, range(0, 9)) + ['ي' => 'ی', 'ك' => 'ک', 'ۀ' => 'ه', 'ة' => 'ه', 'أ' => 'ا', 'إ' => 'ا']);
    $s = preg_replace('/[\x{064B}-\x{0652}\x{0640}]/u', '', $s) ?? $s;
    return trim(mb_strtolower(preg_replace('/[\s\x{200c}\x{200f}\x{200e}_-]+/u', ' ', $s) ?? $s));
}

function fa($s)
{
    return strtr((string) $s, array_combine(range(0, 9), FA_DIGITS));
}

/** Attribute slugs are stored percent-encoded; anything else is left alone. */
function slug_label($value)
{
    return preg_match('/%[0-9a-f]{2}/i', (string) $value) ? rawurldecode($value) : (string) $value;
}

/** Canonical size: "3xl", "سه ایکس لارج" and "XXXL" all become XXXL. */
function sizekey($s)
{
    $v = norm($s);
    $v = preg_replace('/(?:^|(?<=\s))(?:سایز)\s*/u', '', $v);
    $v = strtr($v, ['اکس' => 'ایکس', 'اسمال' => 's', 'مدیوم' => 'm', 'مدیم' => 'm', 'لارج' => 'l']);
    $v = preg_replace('/ایکس/u', 'x', $v);
    $v = preg_replace('/x\s*ال/u', 'xl', $v);
    $v = strtr($v, ['سه' => '3', 'دو' => '2', 'یک' => '1']);
    $v = strtoupper(str_replace(' ', '', $v));
    if (preg_match('/^([1-5])X(L?)$/', $v, $m)) {
        return str_repeat('X', (int) $m[1]) . 'L';
    }
    return $v;
}

function size_label($key)
{
    $key = sizekey($key);
    return preg_match('/^(X{2,5})L$/', $key, $m) ? strlen($m[1]) . 'XL' : fa($key);
}

/** The size a customer asks about, or ''. */
const SIZE_WORD = '(?:(?:سه|دو|یک|[1-5])\s*)?(?:ایکس|اکس|x)\s*(?:لارج|ال|l|اسمال|s)|(?:سه|دو|[2-5])\s*(?:ایکس|اکس|x)|x{1,5}l|xs|لارج|مدیوم|مدیم|اسمال|(?<![\'’])[sml]';

function find_size($q)
{
    $v = norm($q);
    if (preg_match('/(?<![\pL\pN])(' . SIZE_WORD . ')(?![\pL\pN])/u', $v, $m)) {
        return sizekey($m[1]);
    }
    if (preg_match('/سایز(?:ش|ه|ی)?\s*(\d{1,3})(?!\d|\s*(?:سال|تومان|تومن|هزار))/u', $v, $m)) {
        return $m[1];
    }
    if (preg_match('/^(?:پس |و |حالا )?(\d{2,3})(?: چی| چطور|ش| رو| هم| دارین| دارید| موجوده|[؟?!.\s])*$/u', $v, $m)) {
        return $m[1];
    }
    return '';
}

function wants_measure($v)
{
    // "چقدر" contains the letters of "قد", so the word needs real boundaries.
    return (bool) preg_match('/(?<!\pL)قد(?:ش|م|شون)?(?!\pL)|پهنا|اندازه|میخوره|می خوره|راهنمای سایز|انتخاب سایز|چه سایز|کدوم سایز|سایزبندی|تنگ|گشاد|چند سال|\d\s*سال|سالشه|سالگی/u', $v);
}

function wants_price($v)
{
    return (bool) preg_match('/قیمت|چنده|چقدره|چقدر (?:میشه|می شه|هست|درمیاد)|چند تومن|چند تومان|هزینه/u', $v);
}

/** Removed before anything is stored, in every mode. */
function strip_secrets($s)
{
    $d = '[0-9۰-۹٠-٩]';
    $s = preg_replace("/(?<!$d)(?:{$d}[ \\-]?){16}(?!$d)/u", '[شماره کارت حذف شد]', $s) ?? $s;
    $s = preg_replace("/\\bIR[ \\-]?(?:{$d}[ \\-]?){24}/iu", '[شبا حذف شد]', $s) ?? $s;
    return preg_replace("/((?<!\\pL)(?:رمز(?:\\s*(?:دوم|پویا|عبور|ورود))?|پسورد|password|cvv2?|کد\\s*(?:تایید|تأیید))(?:م|ش)?\\s*(?:من)?\\s*(?:[:=]|هست|اینه|میشه)?\\s*)(?=\\S*{$d})[\\w!@#\$%^&*۰-۹٠-٩]{3,}/iu", '$1[حذف شد]', $s) ?? $s;
}

/** Additionally removed before anything leaves the site for an AI provider. */
function strip_contacts($s)
{
    $d = '[0-9۰-۹٠-٩]';
    $s = preg_replace('/[^\s@]+@[^\s@]+\.[^\s@]+/u', '[ایمیل]', strip_secrets($s)) ?? $s;
    $s = preg_replace("/(?<!$d)(?:\\+|00|۰۰)?(?:{$d}[ \\-]?){10,}(?!$d)/u", '[شماره]', $s) ?? $s;
    return preg_replace('/((?<!\pL)(?:آدرس|ادرس|نشانی)(?:م|مون|\s+من)?\s*(?:[:=]|هست|اینه)\s*).{6,}/u', '$1[آدرس]', $s) ?? $s;
}

function phones_in($s)
{
    preg_match_all('/(?<!\d)(?:\+?98|0098|0)? ?(9\d{2} ?\d{3} ?\d{2} ?\d{2})(?!\d)/', norm($s), $m);
    return array_values(array_unique(str_replace(' ', '', $m[1])));
}

function incoming($key)
{
    return is_string($_POST[$key] ?? null) ? sanitize_text_field(wp_unslash($_POST[$key])) : '';
}

function incoming_text($key)
{
    return is_string($_POST[$key] ?? null) ? trim(sanitize_textarea_field(wp_unslash($_POST[$key]))) : '';
}

function in_cidr($ip, $cidr)
{
    [$net, $bits] = explode('/', $cidr);
    $a = @inet_pton($ip);
    $b = @inet_pton($net);
    if (!$a || !$b || strlen($a) !== strlen($b)) {
        return false;
    }
    $bytes = intdiv((int) $bits, 8);
    $rest = (int) $bits % 8;
    if (substr($a, 0, $bytes) !== substr($b, 0, $bytes)) {
        return false;
    }
    return !$rest || (ord($a[$bytes]) >> (8 - $rest)) === (ord($b[$bytes]) >> (8 - $rest));
}

/** Trust CF-Connecting-IP only when the connection really comes from Cloudflare. */
function client_ip()
{
    $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    $forwarded = (string) ($_SERVER['HTTP_CF_CONNECTING_IP'] ?? '');
    if ($forwarded !== '' && filter_var($forwarded, FILTER_VALIDATE_IP)) {
        $edges = ['173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22', '141.101.64.0/18', '108.162.192.0/18', '190.93.240.0/20', '188.114.96.0/20', '197.234.240.0/22', '198.41.128.0/17', '162.158.0.0/15', '104.16.0.0/13', '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22', '2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32', '2405:8100::/32', '2a06:98c0::/29', '2c0f:f248::/32'];
        foreach ($edges as $edge) {
            if (in_cidr($ip, $edge)) {
                $ip = $forwarded;
                break;
            }
        }
    }
    return (string) apply_filters('leto_client_ip', $ip);
}

function ip_key()
{
    return substr(hash_hmac('sha256', client_ip(), wp_salt()), 0, 24);
}

/** Atomic counter. True while the caller is still within $limit for the window. */
function allow($name, $limit, $window)
{
    global $wpdb;
    $t = $wpdb->prefix . 'ltg_counters';
    $slot = intdiv(time(), $window);
    $key = substr(hash('sha256', "$name|$window|$slot"), 0, 40);
    $done = $wpdb->query($wpdb->prepare("INSERT INTO $t (k,n,expires) VALUES (%s,1,%d) ON DUPLICATE KEY UPDATE n=n+1", $key, ($slot + 2) * $window));
    if ($done === false) {
        return false;
    }
    return (int) $wpdb->get_var($wpdb->prepare("SELECT n FROM $t WHERE k=%s", $key)) <= $limit;
}

function used($name, $window)
{
    global $wpdb;
    $key = substr(hash('sha256', "$name|$window|" . intdiv(time(), $window)), 0, 40);
    return (int) $wpdb->get_var($wpdb->prepare("SELECT n FROM {$wpdb->prefix}ltg_counters WHERE k=%s", $key));
}

function keys()
{
    if (!function_exists('sodium_crypto_sign_seed_keypair')) {
        require_once ABSPATH . 'wp-includes/sodium_compat/autoload.php';
    }
    return sodium_crypto_sign_seed_keypair(hash_hmac('sha256', 'leto-guide-v1', wp_salt('auth'), true));
}

function sign_body($body)
{
    return base64_encode(sodium_crypto_sign_detached($body, sodium_crypto_sign_secretkey(keys())));
}

add_action('rest_api_init', static function () {
    register_rest_route('leto-guide/v1', '/public-key', [
        'methods' => 'GET',
        'permission_callback' => '__return_true',
        'callback' => static fn() => ['key' => base64_encode(sodium_crypto_sign_publickey(keys()))],
    ]);
});

/** Something already went wrong, as opposed to asking what happens if it does. */
function is_complaint($q)
{
    $v = norm($q);
    return !preg_match('/(?<!\pL)(?:اگه|اگر)(?!\pL)/u', $v) && (bool) preg_match('/(?:پاره|خراب|معیوب|شکسته|سوراخ|اشتباه|عوضی)\S*(?: \S+){0,3} (?:بود|رسید|اومد|فرستاد|دراومد|شده)|(?:خرابه|پاره ?ست)|پول\S* (?:رو |و )?(?:\S+ )?(?:پس|برگردون)|شکایت|کلاهبردار/u', $v);
}
