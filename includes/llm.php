<?php
/**
 * One small interface over four services:
 *  anthropic  Claude Messages API
 *  google     Gemini, through Google's own /chat/completions endpoint
 *  openai     any /chat/completions compatible service
 *  worker     the shop's own Cloudflare Worker (signed, no key on this site)
 *
 * WordPress plugins share one PHP process and WordPress ships its own HTTP client,
 * so these are plain wp_remote_post calls rather than bundled SDKs.
 */
namespace LetoGuide;

defined('ABSPATH') || exit;

// Google counts free usage per model, so a second light model is a real reserve.
const GOOGLE_RESERVE = 'gemini-3.1-flash-lite';
const GOOGLE_BASE = 'https://generativelanguage.googleapis.com/v1beta/openai';

/** The service in use. agent_reply() passes a name to move on to the backup. */
function provider($use = null)
{
    static $now = '';
    $now = $use ?? $now;
    return $now ?: (string) setting('provider');
}

function model_name()
{
    if (provider() === 'google2') {
        return GOOGLE_RESERVE;
    }
    // A Worker that is only the backup has its own model; the setting belongs to the main service.
    if (provider() !== (string) setting('provider')) {
        return '';
    }
    return (string) setting('model') ?: (MODELS[provider()] ?? '');
}

/** Usable services in order: the chosen one, Google's reserve model, then the shop's Worker. */
function ai_chain()
{
    $main = (string) setting('provider');
    $ok = match ($main) {
        'anthropic', 'google' => setting('api_key') !== '',
        'openai' => setting('base_url') !== '' && (string) setting('model') !== '',
        'worker' => worker_url() !== '',
        default => false,
    };
    $chain = $ok ? [$main] : [];
    if ($ok && $main === 'google' && model_name() !== GOOGLE_RESERVE) {
        $chain[] = 'google2';
    }
    if ($ok && $main !== 'worker' && worker_url() !== '') {
        $chain[] = 'worker';
    }
    return array_values(array_filter($chain, static fn($p) => !get_transient('ltg_ai_pause_' . $p)));
}

function ai_ready()
{
    return (bool) ai_chain();
}

/** How long to leave a failed service alone, by what went wrong. */
function ai_pause($error)
{
    if (str_starts_with($error, 'کد 402') || preg_match('/per ?day|daily/i', $error)) {
        return 15 * MINUTE_IN_SECONDS;
    }
    if (str_starts_with($error, 'کد 429')) {
        return preg_match('/retry in ([\d.]+)s/', $error, $m) ? max(2, min(60, (int) ceil((float) $m[1]))) : 30;
    }
    // Wrong key or model: retrying soon cannot help. Overload and timeouts usually pass quickly.
    return preg_match('/^کد 4/u', $error) ? 60 : 10;
}

function ai_resume()
{
    foreach (['anthropic', 'google', 'google2', 'openai', 'worker'] as $p) {
        delete_transient('ltg_ai_pause_' . $p);
    }
}

/* Neutral message constructors. llm_chat() turns them into the provider's shape. */

function msg_user($text, $images = [])
{
    return ['kind' => 'user', 'text' => $text, 'images' => $images];
}

function msg_assistant($text)
{
    return ['kind' => 'assistant', 'text' => $text];
}

/** $results: [['id','content','images'=>[]], ...] */
function msg_results($results)
{
    return ['kind' => 'results', 'results' => $results];
}

function anthropic_images($images)
{
    return array_map(static fn($data) => ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => 'image/jpeg', 'data' => $data]], $images);
}

function openai_images($images)
{
    return array_map(static fn($data) => ['type' => 'image_url', 'image_url' => ['url' => 'data:image/jpeg;base64,' . $data]], $images);
}

function anthropic_request($stable, $live, $messages, $tools, $use_tools)
{
    $out = [];
    foreach ($messages as $m) {
        if ($m['kind'] === 'raw') {
            // Unmodified, including thinking blocks: the API checks them.
            $out[] = ['role' => 'assistant', 'content' => $m['raw']];
        } elseif ($m['kind'] === 'results') {
            $out[] = ['role' => 'user', 'content' => array_map(static fn($r) => [
                'type' => 'tool_result', 'tool_use_id' => $r['id'],
                'content' => array_merge([['type' => 'text', 'text' => $r['content']]], anthropic_images($r['images'] ?? [])),
            ], $m['results'])];
        } elseif ($m['kind'] === 'assistant') {
            $out[] = ['role' => 'assistant', 'content' => $m['text']];
        } else {
            $out[] = ['role' => 'user', 'content' => array_merge(anthropic_images($m['images']), [['type' => 'text', 'text' => $m['text']]])];
        }
    }
    $model = model_name();
    $system = [['type' => 'text', 'text' => $stable, 'cache_control' => ['type' => 'ephemeral']]];
    if ($live !== '') {
        $system[] = ['type' => 'text', 'text' => $live];
    }
    $body = ['model' => $model, 'max_tokens' => 8000, 'system' => $system, 'messages' => $out, 'cache_control' => ['type' => 'ephemeral']];
    if ($tools) {
        $body['tools'] = array_map(static fn($t) => ['name' => $t['name'], 'description' => $t['description'], 'input_schema' => $t['schema']], $tools);
        $body['tool_choice'] = ['type' => $use_tools ? 'auto' : 'none'];
    }
    $headers = ['Content-Type' => 'application/json', 'x-api-key' => setting('api_key'), 'anthropic-version' => '2026-10-21'];
    if (preg_match('/^claude-(?:opus|sonnet|haiku|fable)-5/', $model)) {
        // Shopping chat wants a quick answer more than a deep one.
        $body['output_config'] = ['effort' => 'low'];
    }
    if (preg_match('/^claude-(?:opus-5|sonnet-5-[56]|fable-5-[12])/', $model)) {
        $body['fallbacks'] = 'default';
        $headers['anthropic-beta'] = 'server-side-fallback-2026-07-01';
    }
    return ['https://api.anthropic.com/v1/messages', $headers, $body];
}

function openai_body($stable, $live, $messages, $tools, $use_tools)
{
    $out = [['role' => 'system', 'content' => $stable . ($live !== '' ? "\n\n" . $live : '')]];
    foreach ($messages as $m) {
        if ($m['kind'] === 'raw') {
            $out[] = $m['raw'];
        } elseif ($m['kind'] === 'results') {
            $images = [];
            foreach ($m['results'] as $r) {
                $out[] = ['role' => 'tool', 'tool_call_id' => $r['id'], 'content' => $r['content']];
                $images = array_merge($images, $r['images'] ?? []);
            }
            if ($images) {
                // Tool messages are text-only here, so pictures follow as a user turn.
                $out[] = ['role' => 'user', 'content' => array_merge([['type' => 'text', 'text' => '(عکس‌های خروجی ابزار، به همان ترتیب فهرست بالا)']], openai_images($images))];
            }
        } elseif ($m['kind'] === 'assistant') {
            $out[] = ['role' => 'assistant', 'content' => $m['text']];
        } else {
            $out[] = ['role' => 'user', 'content' => $m['images'] ? array_merge([['type' => 'text', 'text' => $m['text']]], openai_images($m['images'])) : $m['text']];
        }
    }
    $body = ['messages' => $out, 'max_tokens' => 3000];
    if (model_name() !== '') {
        $body['model'] = model_name();
        if (preg_match('/^(?:models\/)?gemini-/', model_name())) {
            $body['reasoning_effort'] = 'low';
        }
    }
    if ($tools) {
        $body['tools'] = array_map(static fn($t) => ['type' => 'function', 'function' => ['name' => $t['name'], 'description' => $t['description'], 'parameters' => $t['schema']]], $tools);
        $body['tool_choice'] = $use_tools ? 'auto' : 'none';
    }
    return $body;
}

function llm_fail($text)
{
    return ['error' => $text ?: 'خطای نامشخص', 'text' => '', 'calls' => [], 'raw' => null];
}

function llm_chat($stable, $live, $messages, $tools, $use_tools, $timeout, $retry = true)
{
    $kind = provider();
    if ($kind === 'anthropic') {
        [$url, $headers, $body] = anthropic_request($stable, $live, $messages, $tools, $use_tools);
    } else {
        $url = $kind === 'worker' ? worker_url() : (str_starts_with($kind, 'google') ? GOOGLE_BASE : setting('base_url')) . '/chat/completions';
        $headers = ['Content-Type' => 'application/json'];
        $body = openai_body($stable, $live, $messages, $tools, $use_tools);
        if ($kind !== 'worker' && setting('api_key') !== '') {
            $headers['Authorization'] = 'Bearer ' . setting('api_key');
        }
    }
    $deadline = microtime(true) + $timeout;
    for ($try = 0; $try < 3; $try++) {
        $left = $deadline - microtime(true);
        if ($left < 3) {
            return llm_fail('پاسخ سرویس طول کشید');
        }
        $res = $kind === 'worker' ? bridge_call($body, $left) : wp_remote_post($url, ['timeout' => $left, 'redirection' => 0, 'headers' => $headers, 'body' => wp_json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
        if (is_wp_error($res)) {
            return llm_fail('ارتباط با سرویس برقرار نشد (' . mb_substr(sanitize_text_field($res->get_error_message()), 0, 200) . ')');
        }
        $status = (int) wp_remote_retrieve_response_code($res);
        // Decoded as objects so that an empty {} survives being sent back.
        $data = json_decode(wp_remote_retrieve_body($res));
        if ($status === 200 && is_object($data)) {
            return $kind === 'anthropic' ? anthropic_parse($data) : openai_parse($data);
        }
        if (is_array($data)) {
            $data = $data[0] ?? null; // Google wraps errors in a list.
        }
        $detail = is_object($data) ? (is_object($data->error ?? null) ? ($data->error->message ?? '') : ($data->error ?? '')) : '';
        $detail = is_string($detail) ? $detail : '';
        if ($status === 400 && isset($body['max_tokens']) && str_contains($detail, 'max_completion_tokens')) {
            $body['max_completion_tokens'] = $body['max_tokens'];
            unset($body['max_tokens']);
            continue;
        }
        if (in_array($status, [429, 500, 502, 503, 504, 529], true) && $retry && $try < 1) {
            $wait = min(4, max(1, (int) wp_remote_retrieve_header($res, 'retry-after')));
            if ($deadline - microtime(true) > $wait + 5) {
                sleep($wait);
                continue;
            }
        }
        return llm_fail("کد $status" . ($detail !== '' ? '، ' . sanitize_text_field(mb_strlen($detail) > 700 ? mb_substr($detail, 0, 100) . '… ' . mb_substr($detail, -500) : $detail) : ''));
    }
    return llm_fail('سرویس جواب نداد');
}

function anthropic_parse($data)
{
    $stop = $data->stop_reason ?? '';
    if (in_array($stop, ['refusal', 'schema_enforcement_failed'], true)) {
        return llm_fail('مدل به این پیام جواب نداد (' . $stop . ')');
    }
    $text = '';
    $calls = [];
    foreach ($data->content ?? [] as $block) {
        if (($block->type ?? '') === 'text') {
            $text .= $block->text;
        } elseif (($block->type ?? '') === 'tool_use' && $stop === 'tool_use') {
            $calls[] = ['id' => $block->id, 'name' => $block->name, 'args' => json_decode(wp_json_encode($block->input), true) ?: []];
        }
    }
    return ['error' => '', 'text' => trim($text), 'calls' => $calls, 'raw' => $data->content ?? []];
}

function openai_parse($data)
{
    $message = $data->choices[0]->message ?? null;
    if (!is_object($message)) {
        return llm_fail('پاسخ سرویس قالب درستی نداشت');
    }
    $calls = [];
    foreach ($message->tool_calls ?? [] as $i => $call) {
        $raw = $call->function->arguments ?? '{}';
        $args = is_string($raw) ? json_decode($raw, true) : json_decode(wp_json_encode($raw), true);
        $calls[] = ['id' => $call->id ?? "call_$i", 'name' => $call->function->name ?? '', 'args' => is_array($args) ? $args : []];
    }
    // Some models print their reasoning inline.
    $text = trim(preg_replace('~<think>.*?(?:</think>|$)~su', '', is_string($message->content ?? null) ? $message->content : '') ?? '');
    $raw = ['role' => 'assistant', 'content' => $message->content ?? null];
    if ($calls) {
        // Sent back as received: Gemini signs its calls in extra_content and expects the signature again.
        $raw['tool_calls'] = array_map(static function ($call, $c) {
            $call = is_object($call) ? clone $call : new \stdClass();
            unset($call->index);
            $call->id = $c['id'];
            $call->type = 'function';
            $call->function = ['name' => $c['name'], 'arguments' => wp_json_encode((object) $c['args'], JSON_UNESCAPED_UNICODE)];
            return $call;
        }, array_values((array) $message->tool_calls), $calls);
    }
    return ['error' => '', 'text' => $text, 'calls' => $calls, 'raw' => $raw, 'model' => is_string($data->model ?? null) ? $data->model : ''];
}
