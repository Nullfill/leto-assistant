<?php
/**
 * Talking to the shop's Cloudflare Worker in small requests.
 *
 * On some hosts an outgoing request of more than about 15 KB never arrives. Text is
 * gzipped; photos, and anything still too large, go ahead as signed pieces named by their SHA-256,
 * and the question then refers to them by name. A photo is sent once, not again with every message.
 */
namespace LetoGuide;

defined('ABSPATH') || exit;

const BRIDGE_PIECE = 10000;

function bridge_post($raw, $timeout)
{
    return wp_remote_post(worker_url(), ['timeout' => max(3, $timeout), 'redirection' => 0, 'headers' => ['Content-Type' => 'application/octet-stream', 'X-Leto-Signature' => sign_body($raw)], 'body' => $raw]);
}

/** Uploads blobs [hash => bytes]. True, or the WP_Error of what went wrong. */
function bridge_upload($blobs, $deadline)
{
    $todo = [];
    foreach ($blobs as $hash => $bytes) {
        $parts = str_split($bytes, BRIDGE_PIECE);
        foreach ($parts as $i => $part) {
            $todo[] = [$hash, $i, count($parts), $part];
        }
    }
    $options = ['timeout' => 10, 'connect_timeout' => 6, 'follow_redirects' => false, 'verify' => ABSPATH . WPINC . '/certificates/ca-bundle.crt'];
    $proxy = new \WP_HTTP_Proxy();
    if ($proxy->is_enabled() && $proxy->send_through_proxy(worker_url())) {
        $address = $proxy->host() . ':' . $proxy->port();
        $options['proxy'] = $proxy->use_authentication() ? [$address, $proxy->username(), $proxy->password()] : $address;
    }
    $why = 'ارسال عکس کامل نشد';
    // Three passes over whatever is still missing: a lost piece should not cost the whole photo.
    for ($pass = 0; $todo && $pass < 3; $pass++) {
        $failed = [];
        foreach (array_chunk($todo, 6) as $batch) {
            if (microtime(true) > $deadline - 4) {
                return new \WP_Error('bridge_time', 'ارسال عکس طول کشید');
            }
            $requests = array_map(static function ($t) {
                $raw = 'LTG1' . wp_json_encode(['time' => time(), 'put' => $t[0], 'i' => $t[1], 'n' => $t[2]]) . "\n" . $t[3];
                return ['url' => worker_url(), 'type' => 'POST', 'headers' => ['Content-Type' => 'application/octet-stream', 'X-Leto-Signature' => sign_body($raw)], 'data' => $raw];
            }, $batch);
            try {
                $answers = \WpOrg\Requests\Requests::request_multiple($requests, $options);
            } catch (\Throwable $e) {
                $answers = [];
                $why = $e->getMessage();
            }
            foreach ($batch as $k => $piece) {
                $a = $answers[$k] ?? null;
                if (!($a instanceof \WpOrg\Requests\Response) || (int) $a->status_code !== 200) {
                    $failed[] = $piece;
                    $why = $a instanceof \Throwable ? $a->getMessage() : ($a ? 'کد ' . $a->status_code . ' ' . substr((string) $a->body, 0, 100) : $why);
                }
            }
        }
        $todo = $failed;
    }
    if ($todo) {
        return new \WP_Error('bridge_upload', 'ارسال تکه‌ها: ' . $why);
    }
    foreach ($blobs as $hash => $_) {
        set_transient('ltg_sent_' . substr($hash, 0, 40), 1, 40 * MINUTE_IN_SECONDS);
    }
    return true;
}

/** Same result as wp_remote_post. */
function bridge_call($chat, $timeout)
{
    $deadline = microtime(true) + $timeout;
    $blobs = [];
    foreach ($chat['messages'] as &$m) {
        if (is_array($m) && is_array($m['content'] ?? null)) {
            foreach ($m['content'] as &$part) {
                $url = is_array($part) ? ($part['image_url']['url'] ?? '') : '';
                if (preg_match('~^data:image/jpeg;base64,~', $url)) {
                    $bytes = base64_decode(substr($url, 23));
                    $hash = hash('sha256', $bytes);
                    $blobs[$hash] = $bytes;
                    $part['image_url']['url'] = 'ltg-blob:' . $hash;
                }
            }
            unset($part);
        }
    }
    unset($m);
    $pack = static function ($data) {
        $json = wp_json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return function_exists('gzencode') ? gzencode($json, 6) : $json;
    };
    $raw = $pack(['time' => time(), 'chat' => $chat]);
    $main = '';
    if (strlen($raw) > BRIDGE_PIECE) {
        $main = hash('sha256', $raw);
        $blobs[$main] = $raw;
    }
    $send = array_filter($blobs, static fn($hash) => !get_transient('ltg_sent_' . substr($hash, 0, 40)), ARRAY_FILTER_USE_KEY);
    for ($try = 0; ; $try++) {
        if ($send && is_wp_error($sent = bridge_upload($send, $deadline))) {
            return $sent;
        }
        // Signed afresh: the time is part of what is signed.
        $res = bridge_post($pack($main ? ['time' => time(), 'blob' => $main] : ['time' => time(), 'chat' => $chat]), $deadline - microtime(true));
        if ($try || is_wp_error($res) || (int) wp_remote_retrieve_response_code($res) !== 409) {
            return $res;
        }
        $missing = json_decode(wp_remote_retrieve_body($res), true)['missing'] ?? [];
        $send = array_intersect_key($blobs, array_flip(array_filter((array) $missing, 'is_string')));
        if (!$send) {
            return $res;
        }
    }
}
