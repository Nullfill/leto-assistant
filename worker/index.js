/**
 * The shop's bridge to AI. WordPress talks only to this Worker; the Worker talks to
 * Google AI Studio first and to Cloudflare's own models when Google cannot answer.
 * Requests are accepted only when signed by your own site.
 *
 * LETO_PUBLIC_KEY  variable: the site's public key, shown in the plugin settings (several: comma-separated)
 * GEMINI_KEY       secret, optional: Google AI Studio key. Without it only Cloudflare models are used
 * GEMINI_MODELS    variable, optional: comma-separated, tried in order
 * MODEL            variable, optional: the Workers AI model
 * BLOBS            Durable Object: holds photos that arrive in small pieces, for one hour
 *
 * Some hosts cannot push more than a few kilobytes per connection to the outside. So text comes
 * gzipped, and anything still large comes first as signed pieces, named by its SHA-256.
 */
const GEMINI = 'https://generativelanguage.googleapis.com/v1beta/openai/chat/completions';
const GEMINI_MODELS = 'gemini-3.5-flash-lite,gemini-3.1-flash-lite';
const DEFAULT_MODEL = '@cf/google/gemma-4-26b-a4b-it';
const MAX_BODY = 8 * 1024 * 1024;
const MAX_AGE = 120;
const GEMINI_WAIT = 9000;
const MAX_PIECES = 400;
const BLOB_TTL = 3600e3;
const BLOB = 'ltg-blob:';

const bytes = b64 => Uint8Array.from(atob(b64), c => c.charCodeAt(0));
const reply = (data, status = 200) => Response.json(data, { status, headers: { 'Cache-Control': 'no-store' } });
const paused = new Map(); // model -> time it may be tried again; per instance, which is enough to skip a busy model

async function verify(raw, signature, publicKey) {
  try {
    const key = await crypto.subtle.importKey('raw', bytes(publicKey), { name: 'Ed25519' }, false, ['verify']);
    return await crypto.subtle.verify({ name: 'Ed25519' }, key, bytes(signature), raw);
  } catch {
    return false;
  }
}

/** LETO_PUBLIC_KEY may list several sites, separated by commas. */
const signedByShop = async (raw, signature, keys) => (await Promise.all(keys.split(',').map(k => verify(raw, signature, k.trim())))).includes(true);

const hex = buf => [...new Uint8Array(buf)].map(b => b.toString(16).padStart(2, '0')).join('');
const isHash = h => /^[0-9a-f]{64}$/.test(h);

function base64(buf) {
  const b = new Uint8Array(buf);
  let s = '';
  for (let i = 0; i < b.length; i += 8192) s += String.fromCharCode(...b.subarray(i, i + 8192));
  return btoa(s);
}

/** One blob per object: pieces come in any order and vanish after an hour. */
export class BlobStore {
  constructor(ctx) { this.store = ctx.storage; }

  async fetch(request) {
    if (request.method === 'PUT') {
      const [i, n] = new URL(request.url).pathname.slice(1).split('/').map(Number);
      await this.store.put({ n, ['p' + i]: await request.arrayBuffer() });
      await this.store.setAlarm(Date.now() + BLOB_TTL);
      return new Response('ok');
    }
    const n = await this.store.get('n');
    const parts = [];
    for (let i = 0; i < n; i++) parts.push(await this.store.get('p' + i));
    return !n || parts.includes(undefined) ? new Response(null, { status: 404 }) : new Response(new Blob(parts));
  }

  alarm() { return this.store.deleteAll(); }
}

const blobStub = (env, hash) => env.BLOBS.get(env.BLOBS.idFromName(hash));

/** Body: "LTG1", a JSON line {time,put,i,n}, then the bytes. */
async function savePiece(raw, env) {
  const all = new Uint8Array(raw);
  const end = all.indexOf(10);
  let head;
  try { head = JSON.parse(new TextDecoder().decode(all.subarray(4, end))); } catch { return reply({ error: 'piece' }, 400); }
  const { time, put, i, n } = head;
  if (Math.abs(Date.now() / 1000 - time) > MAX_AGE) return reply({ error: 'expired' }, 401);
  if (!isHash(put) || !Number.isInteger(i) || !Number.isInteger(n) || i < 0 || i >= n || n > MAX_PIECES) return reply({ error: 'piece' }, 400);
  await blobStub(env, put).fetch(`https://blob/${i}/${n}`, { method: 'PUT', body: all.slice(end + 1) });
  return reply({ ok: true });
}

/** The bytes, or null when a piece is missing or damaged. */
async function loadBlob(hash, env) {
  if (!env.BLOBS || !isHash(hash)) return null;
  const res = await blobStub(env, hash).fetch('https://blob/');
  if (!res.ok) return null;
  const data = await res.arrayBuffer();
  return hex(await crypto.subtle.digest('SHA-256', data)) === hash ? data : null;
}

async function parse(raw) {
  const zipped = new Uint8Array(raw)[0] === 0x1f;
  const text = zipped ? await new Response(new Blob([raw]).stream().pipeThrough(new DecompressionStream('gzip'))).text() : new TextDecoder().decode(raw);
  return JSON.parse(text);
}

/** Puts photos back in place of their names. Returns the names that never arrived. */
async function fillPhotos(messages, env) {
  const missing = new Set();
  await Promise.all(messages.flatMap(m => Array.isArray(m.content) ? m.content : []).map(async part => {
    const url = part?.image_url?.url;
    if (typeof url !== 'string' || !url.startsWith(BLOB)) return;
    const hash = url.slice(BLOB.length);
    const data = await loadBlob(hash, env);
    if (data) part.image_url.url = 'data:image/jpeg;base64,' + base64(data);
    else missing.add(hash);
  }));
  return [...missing];
}

// Gemini signs its tool calls and wants the signature back; other models must not see it.
const withCalls = (messages, change) => messages.map(m => m.tool_calls ? { ...m, tool_calls: m.tool_calls.map(change) } : m);
const forGemini = c => c.extra_content ? c : { ...c, extra_content: { google: { thought_signature: 'skip_thought_signature_validator' } } };
const forOthers = ({ extra_content, ...c }) => c;

const failure = (message, status, pause) => Object.assign(new Error(String(message || 'no answer').slice(0, 300)), { status, pause });

async function askGemini(model, chat, env) {
  let res;
  try {
    res = await fetch(GEMINI, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', Authorization: `Bearer ${env.GEMINI_KEY}` },
      body: JSON.stringify({ ...chat, model, messages: withCalls(chat.messages, forGemini), reasoning_effort: 'low' }),
      signal: AbortSignal.timeout(GEMINI_WAIT),
    });
  } catch {
    throw failure('timeout', 504, 10);
  }
  const data = await res.json().catch(() => null);
  if (res.ok && data?.choices?.[0]?.message) return data;
  const why = (Array.isArray(data) ? data[0] : data)?.error?.message || 'bad answer';
  const retry = Number(why.match(/retry in ([\d.]+)s/)?.[1]);
  throw failure(why, res.status, res.status === 429 ? (/per ?day/i.test(why) ? 900 : Math.min(60, retry || 30)) : res.status >= 500 ? 10 : 60);
}

async function askCloudflare(model, chat, env) {
  let out;
  try {
    out = await env.AI.run(model, {
      ...chat,
      messages: withCalls(chat.messages, forOthers),
      // Shoppers wait for this: hidden reasoning doubles the delay for little gain.
      chat_template_kwargs: { enable_thinking: env.THINKING === '1' },
    });
  } catch (err) {
    // 402: out of the daily allowance or not in the plan, so retrying soon is pointless.
    const done = /neurons|allocation|free plan/i.test(err?.message);
    throw failure(err?.message, done ? 402 : 502, done ? 900 : 10);
  }
  if (out.choices) return out;
  // Older Workers AI models answer in their own shape.
  return { choices: [{ message: {
    role: 'assistant',
    content: out.response ?? '',
    tool_calls: (out.tool_calls || []).map((c, i) => c.function ? c : { id: c.id || `call_${i}`, type: 'function', function: { name: c.name, arguments: JSON.stringify(c.arguments ?? {}) } }),
  } }] };
}

export default {
  async fetch(request, env) {
    if (request.method !== 'POST') return reply({ error: 'method' }, 405);
    if (Number(request.headers.get('content-length') || 0) > MAX_BODY) return reply({ error: 'too large' }, 413);
    const raw = await request.arrayBuffer();
    if (raw.byteLength > MAX_BODY) return reply({ error: 'too large' }, 413);
    if (!env.LETO_PUBLIC_KEY || !(await signedByShop(raw, request.headers.get('x-leto-signature') || '', env.LETO_PUBLIC_KEY))) {
      return reply({ error: 'signature' }, 401);
    }
    if (new TextDecoder().decode(raw.slice(0, 4)) === 'LTG1') return env.BLOBS ? savePiece(raw, env) : reply({ error: 'no BLOBS binding' }, 501);
    let body;
    try { body = await parse(raw); } catch { return reply({ error: 'json' }, 400); }
    if (Math.abs(Date.now() / 1000 - body.time) > MAX_AGE) return reply({ error: 'expired' }, 401);
    if (body.blob) {
      const data = await loadBlob(body.blob, env);
      if (!data) return reply({ error: 'missing', missing: [body.blob] }, 409);
      try { body = await parse(data); } catch { return reply({ error: 'json' }, 400); }
    }
    const asked = body.chat;
    if (!asked || !Array.isArray(asked.messages)) return reply({ error: 'chat' }, 400);
    const missing = await fillPhotos(asked.messages, env);
    if (missing.length) return reply({ error: 'missing', missing }, 409);

    const chat = {
      messages: asked.messages,
      max_tokens: Math.min(Number(asked.max_tokens) || 2000, 4000),
      ...(asked.tools?.length ? { tools: asked.tools, tool_choice: asked.tool_choice || 'auto' } : {}),
    };
    // A model named in the plugin settings goes first; the rest stay as backup.
    const gemini = env.GEMINI_KEY ? (env.GEMINI_MODELS || GEMINI_MODELS).split(',').map(m => m.trim()).filter(Boolean) : [];
    const wanted = asked.model && (asked.model.startsWith('@cf/') || env.GEMINI_KEY) ? [asked.model] : [];
    const chain = [...new Set([...wanted, ...gemini, env.MODEL || DEFAULT_MODEL])];
    const ready = chain.filter(m => !(paused.get(m) > Date.now()));

    const errors = [];
    for (const model of ready.length ? ready : chain) {
      try {
        const out = await (model.startsWith('@cf/') ? askCloudflare : askGemini)(model, chat, env);
        paused.delete(model);
        return reply({ ...out, model });
      } catch (err) {
        console.error(model, err.status, err.message);
        paused.set(model, Date.now() + (err.pause || 10) * 1000);
        errors.push({ model, status: err.status || 502, message: err.message });
      }
    }
    // Report the failure that passes soonest, so the site knows when trying again makes sense.
    const status = errors.every(e => e.status === 402) ? 402 : errors.some(e => e.status === 429) ? 429 : 502;
    return reply({ error: errors.map(e => `${e.model}: ${e.message}`).join(' | ').slice(0, 900) }, status);
  },
};
