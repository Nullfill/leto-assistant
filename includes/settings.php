<?php
namespace LetoGuide;

defined('ABSPATH') || exit;

const MODELS = ['anthropic' => 'claude-opus-5-6', 'google' => 'gemini-3.5-flash-lite', 'openai' => '', 'worker' => ''];

function defaults()
{
    return [
        'enabled' => 1, 'store' => 'لیتو', 'persona' => 'لیلی', 'color' => '#215747', 'phone' => '',
        'greeting' => 'سلام، خوش اومدین 🌷 دنبال چی می‌گردین؟',
        'provider' => 'off', 'api_key' => '', 'model' => '', 'base_url' => '', 'worker_url' => '', 'vision' => 1, 'daily_limit' => 1000,
        'about' => '', 'shipping' => '', 'returns' => '', 'payment' => '', 'hours' => '', 'extra' => '',
        'photos' => 1, 'wait_minutes' => 20, 'notify_email' => '', 'telegram_bridge' => '', 'canned' => "سلام، من از پشتیبانی هستم. الان بررسی می‌کنم.\nممنون از صبرتون، سفارشتون رو چک کردم.\nخواهش می‌کنم، کار دیگه‌ای هم بود در خدمتم 🌷",
    ];
}

/** wp-config.php constants win over the settings page. */
const CONSTANTS = ['api_key' => 'LETO_AI_KEY', 'telegram_bridge' => 'LETO_TELEGRAM_BRIDGE', 'phone' => 'LETO_SUPPORT_PHONE', 'worker_url' => 'LETO_AI_ENDPOINT'];

function setting($key)
{
    $const = CONSTANTS[$key] ?? '';
    if ($const && defined($const) && constant($const) !== '') {
        return constant($const);
    }
    $all = get_option('ltg_settings');
    $value = (is_array($all) ? $all : [])[$key] ?? defaults()[$key];
    // A 1.x site configured its Worker with this constant only.
    if ($key === 'provider' && $value === 'off' && !is_array($all) && worker_url()) {
        return 'worker';
    }
    return $value;
}

function worker_url()
{
    return trim((string) setting('worker_url'));
}

function https_url($url)
{
    $url = esc_url_raw(trim((string) $url), ['https', 'http']);
    $local = in_array(wp_parse_url($url, PHP_URL_HOST), ['127.0.0.1', 'localhost'], true);
    return str_starts_with($url, 'https://') || $local ? untrailingslashit($url) : '';
}

function save_settings($in)
{
    $old = get_option('ltg_settings');
    $old = is_array($old) ? $old : [];
    $out = [];
    foreach (defaults() as $key => $default) {
        $v = $in[$key] ?? '';
        $v = is_string($v) ? $v : '';
        $out[$key] = match ($key) {
            'enabled', 'vision', 'photos' => $v ? 1 : 0,
            'daily_limit' => min(100000, max(0, (int) norm($v))),
            'wait_minutes' => min(1440, max(3, (int) norm($v))),
            'provider' => in_array($v, ['off', 'google', 'anthropic', 'openai', 'worker'], true) ? $v : 'off',
            'color' => sanitize_hex_color($v) ?: $default,
            'phone' => preg_replace('/[^0-9+]/', '', norm($v)),
            'base_url', 'worker_url', 'telegram_bridge' => https_url($v),
            'notify_email' => sanitize_email($v),
            // An empty box means "keep the saved key"; a dash clears it.
            'api_key' => trim($v) === '' ? ($old['api_key'] ?? '') : (trim($v) === '-' ? '' : preg_replace('/\s+/', '', $v)),
            'store', 'persona', 'model' => sanitize_text_field($v) ?: $default,
            default => mb_substr(sanitize_textarea_field($v), 0, 4000),
        };
    }
    update_option('ltg_settings', $out, true);
    ai_resume();
    delete_transient('ltg_tg_ready');
}

add_action('admin_menu', static function () {
    add_menu_page('پشتیبانی لیتو', 'پشتیبانی لیتو' . waiting_badge(), 'manage_woocommerce', 'ltg-threads', __NAMESPACE__ . '\inbox_page', 'dashicons-format-chat', 56);
    add_submenu_page('ltg-threads', 'صندوق گفت‌وگوها', 'گفت‌وگوها', 'manage_woocommerce', 'ltg-threads', __NAMESPACE__ . '\inbox_page');
    add_submenu_page('ltg-threads', 'تنظیمات دستیار', 'تنظیمات', 'manage_options', 'ltg-settings', __NAMESPACE__ . '\settings_page');
});

add_action('admin_post_ltg_save', static function () {
    if (!current_user_can('manage_options')) {
        wp_die('', 403);
    }
    check_admin_referer('ltg_save');
    save_settings(wp_unslash($_POST));
    wp_safe_redirect(add_query_arg('saved', 1, admin_url('admin.php?page=ltg-settings')));
    exit;
});

add_action('wp_ajax_ltg_test_ai', static function () {
    if (!current_user_can('manage_options')) {
        wp_send_json_error(null, 403);
    }
    check_ajax_referer('ltg_test_ai', 'nonce');
    ai_resume();
    $tool = [['name' => 'ping', 'description' => 'اتصال را آزمایش می‌کند. حتماً همین حالا صدایش بزن.', 'schema' => ['type' => 'object', 'properties' => ['ok' => ['type' => 'boolean']], 'required' => ['ok']]]];
    $chain = ai_chain();
    $names = ['google' => 'Google', 'google2' => 'Google، مدل ذخیره', 'anthropic' => 'Claude', 'openai' => 'سرویس سازگار با OpenAI', 'worker' => 'Cloudflare Worker'];
    $lines = [];
    foreach ($chain as $i => $service) {
        provider($service);
        $r = llm_chat('You are a connection test.', '', [msg_user('ابزار ping را با ok=true صدا بزن.')], $tool, true, 10, false);
        $lines[] = $names[$service] . ($i ? ' (پشتیبان)' : '') . (!empty($r['model']) ? ' [' . sanitize_text_field($r['model']) . ']' : '') . ': ' . ($r['error'] ? 'وصل نشد، ' . $r['error'] : ($r['calls'] ? 'اتصال برقرار است و مدل از ابزارها درست استفاده می‌کند.' : 'وصل است، ولی مدل ابزار را صدا نزد. مدلی با Function Calling انتخاب کنید.'));
    }
    if ($chain && setting('vision') && function_exists('imagecreatetruecolor')) {
        // A real-sized photo, because some hosts pass small requests and lose large ones.
        $im = imagecreatetruecolor(640, 640);
        for ($i = 0; $i < 6000; $i++) {
            $g = wp_rand(190, 255);
            $x = wp_rand(0, 630);
            $y = wp_rand(0, 630);
            imagefilledrectangle($im, $x, $y, $x + 9, $y + 9, imagecolorallocate($im, $g, $g, $g));
        }
        imagefilledellipse($im, 320, 320, 380, 380, imagecolorallocate($im, 210, 20, 30));
        ob_start();
        imagejpeg($im, null, 80);
        $photo = ob_get_clean();
        provider($chain[0]);
        $r = llm_chat('You are a vision test.', '', [msg_user('دایرهٔ وسط عکس چه رنگی است؟ فقط نام رنگ را به فارسی بنویس.', [base64_encode($photo)])], [], false, 25, false);
        $lines[] = 'عکس ' . size_format(strlen($photo)) . ': ' . ($r['error'] ? 'نرسید، ' . $r['error'] : (str_contains($r['text'], 'قرمز') ? 'مدل عکس را درست دید.' : 'رسید، ولی جواب مدل درست نبود: ' . mb_substr(sanitize_text_field($r['text']), 0, 60)));
    }
    provider('');
    wp_send_json_success(['text' => $lines ? implode(' | ', $lines) : 'سرویس، کلید یا آدرس کامل نیست.']);
});

function settings_page()
{
    if (!current_user_can('manage_options')) {
        return;
    }
    wp_enqueue_style('ltg-admin', plugins_url('assets/admin.css', FILE), [], VERSION);
    wp_enqueue_script('ltg-admin', plugins_url('assets/admin.js', FILE), [], VERSION, true);
    wp_localize_script('ltg-admin', 'ltgAdmin', ['url' => admin_url('admin-ajax.php'), 'nonce' => wp_create_nonce('ltg_test_ai')]);
    $all = get_option('ltg_settings');
    $s = array_merge(defaults(), is_array($all) ? $all : ['provider' => setting('provider')]);
    $input = static function ($key, $label, $hint = '', $attrs = '') use ($s) {
        $locked = isset(CONSTANTS[$key]) && defined(CONSTANTS[$key]) && constant(CONSTANTS[$key]) !== '';
        printf('<label class="ltga-field"><span>%s</span><input name="%s" value="%s" %s%s>%s</label>', esc_html($label), esc_attr($key), esc_attr($locked ? '' : $s[$key]), $attrs, $locked ? ' disabled placeholder="در wp-config.php تنظیم شده"' : '', $hint ? '<small>' . esc_html($hint) . '</small>' : '');
    };
    $area = static function ($key, $label, $hint = '', $rows = 3) use ($s) {
        printf('<label class="ltga-field ltga-wide"><span>%s</span><textarea name="%s" rows="%d">%s</textarea>%s</label>', esc_html($label), esc_attr($key), $rows, esc_textarea($s[$key]), $hint ? '<small>' . esc_html($hint) . '</small>' : '');
    };
    $check = static function ($key, $label) use ($s) {
        printf('<label class="ltga-check"><input type="checkbox" name="%s" value="1"%s> %s</label>', esc_attr($key), checked($s[$key], 1, false), esc_html($label));
    };
    $error = get_option('ltg_last_error');
    $has_key = setting('api_key') !== '';
    echo '<div class="wrap ltga" dir="rtl"><h1>تنظیمات دستیار</h1>';
    if (isset($_GET['saved'])) {
        echo '<div class="notice notice-success is-dismissible"><p>تنظیمات ذخیره شد.</p></div>';
    }
    if (is_array($error) && $error['ts'] > time() - DAY_IN_SECONDS) {
        echo '<div class="notice notice-warning"><p>آخرین خطای هوش مصنوعی، ' . esc_html(human_time_diff($error['ts'])) . ' پیش: ' . esc_html($error['text']) . '. تا رفع خطا، موتور داخلی به مشتری جواب می‌دهد.</p></div>';
    }
    echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="ltg_save">';
    wp_nonce_field('ltg_save');

    echo '<section><h2>ظاهر و لحن</h2><div class="ltga-grid">';
    $check('enabled', 'نمایش دستیار در سایت');
    $check('photos', 'مشتری بتواند عکس بفرستد');
    $input('store', 'نام فروشگاه');
    $input('persona', 'نام دستیار');
    $input('color', 'رنگ اصلی', '', 'type="color"');
    $input('phone', 'تلفن پشتیبانی', 'خالی بماند، دکمهٔ تماس نشان داده نمی‌شود.', 'dir="ltr" inputmode="tel"');
    $area('greeting', 'پیام شروع', '', 2);
    echo '</div></section>';

    echo '<section><h2>هوش مصنوعی</h2><p>بدون هوش مصنوعی هم موجودی، قیمت، سایز و سفارش جواب داده می‌شود، ولی گفت‌وگوی آزاد و فهم عکس فقط با آن کار می‌کند.</p><div class="ltga-grid"><label class="ltga-field"><span>سرویس</span><select name="provider">';
    foreach (['off' => 'خاموش (فقط موتور داخلی)', 'google' => 'Google AI Studio، مستقیم از هاست', 'anthropic' => 'Claude (Anthropic)', 'openai' => 'سرویس سازگار با OpenAI', 'worker' => 'پل Cloudflare (Google + پشتیبان)'] as $value => $label) {
        printf('<option value="%s"%s>%s</option>', esc_attr($value), selected($s['provider'], $value, false), esc_html($label));
    }
    echo '</select></label>';
    $input('model', 'نام مدل', 'اگر خالی بماند، Google: ' . MODELS['google'] . ' و Claude: ' . MODELS['anthropic'] . '. مدل باید Function Calling داشته باشد.', 'dir="ltr"');
    printf('<label class="ltga-field"><span>کلید API</span><input type="password" name="api_key" value="" autocomplete="new-password" dir="ltr" placeholder="%s"><small>کلید ذخیره‌شده نمایش داده نمی‌شود. برای پاک کردن، یک خط تیره بنویسید. امن‌تر: تعریف LETO_AI_KEY در wp-config.php.</small></label>', $has_key ? 'کلید ذخیره شده است' : 'هنوز کلیدی ثبت نشده');
    $input('base_url', 'آدرس پایهٔ سرویس', 'فقط برای «سازگار با OpenAI»؛ تا قبل از ‎/chat/completions.', 'dir="ltr" type="url"');
    $input('worker_url', 'آدرس پل (Cloudflare Worker)', 'سایت فقط با این آدرس حرف می‌زند و کلید Google داخل Worker می‌ماند. اگر سرویس اصلی چیز دیگری باشد، پل پشتیبان خودکار آن است.', 'dir="ltr" type="url"');
    printf('<label class="ltga-field"><span>کلید عمومی این سایت</span><input value="%s" readonly dir="ltr" onfocus="this.select()"><small>در Worker به‌عنوان LETO_PUBLIC_KEY ثبت شود تا فقط درخواست همین سایت را بپذیرد. این کلید محرمانه نیست.</small></label>', esc_attr(base64_encode(sodium_crypto_sign_publickey(keys()))));
    $input('daily_limit', 'سقف پاسخ هوشمند در روز', 'بعد از سقف، موتور داخلی جواب می‌دهد. امروز: ' . fa(used('ai', DAY_IN_SECONDS)), 'inputmode="numeric"');
    $check('vision', 'مدل عکس را می‌بیند (Vision)');
    echo '</div><p><button type="button" class="button" id="ltga-test">آزمایش اتصال</button> <span id="ltga-result" role="status"></span></p>'
        . '<h3>آزمون با محصولات واقعی</h3><p>سه محصول تصادفی فروشگاه انتخاب می‌شود. دربارهٔ هرکدام مثل مشتری یک رنگ و سایز ناموجود، یک رنگ و سایز موجود و یک عکس پرسیده و جواب با انبار مقایسه می‌شود. چیزی به صندوق پیام‌ها نمی‌رود. حدود دو دقیقه طول می‌کشد و از سهمیهٔ روزانه کم می‌کند.</p>'
        . '<p><button type="button" class="button" id="ltga-shop-test">شروع آزمون</button> <button type="button" class="button" id="ltga-shop-copy" hidden>کپی گزارش</button> <span id="ltga-shop-state" role="status"></span></p><ol id="ltga-shop-rows"></ol></section>';

    echo '<section><h2>اطلاعات فروشگاه</h2><p>دستیار فقط از همین متن‌ها دربارهٔ قوانین فروشگاه حرف می‌زند. اگر چیزی اینجا نباشد، حدس نمی‌زند و به پشتیبان ارجاع می‌دهد.</p><div class="ltga-grid">';
    $area('shipping', 'ارسال', 'مثلاً: هزینه، زمان، روش ارسال، ارسال رایگان از چه مبلغی');
    $area('returns', 'تعویض و مرجوعی');
    $area('payment', 'روش‌های پرداخت');
    $area('hours', 'ساعت کاری و نشانی');
    $area('about', 'معرفی کوتاه فروشگاه');
    $area('extra', 'پرسش‌های پرتکرار و نکته‌های دیگر', '', 5);
    echo '</div></section>';

    echo '<section><h2>پشتیبان انسانی</h2><div class="ltga-grid">';
    $input('wait_minutes', 'مدت انتظار برای پشتیبان (دقیقه)', 'اگر تا این مدت کسی جواب ندهد، دستیار دوباره کمک می‌کند و درخواست در صندوق باز می‌ماند.', 'inputmode="numeric"');
    $input('notify_email', 'ایمیل اعلان', 'برای هر درخواست تازهٔ پشتیبان یک ایمیل می‌رود.', 'type="email" dir="ltr"');
    $input('telegram_bridge', 'آدرس پل تلگرام', 'همان سرویس امضاشدهٔ قبلی.', 'type="url" dir="ltr"');
    $area('canned', 'پاسخ‌های آماده', 'هر خط یک پاسخ در صندوق گفت‌وگوها.', 5);
    echo '</div></section><p><button class="button button-primary button-hero">ذخیرهٔ تنظیمات</button></p></form></div>';
}
