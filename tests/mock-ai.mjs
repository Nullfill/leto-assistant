// Stand-in for the AI service: speaks both wire formats and checks what the plugin sends.
import http from 'node:http';
import fs from 'node:fs';
const log = process.argv[2] || '/dev/null';
const text = c => typeof c === 'string' ? c : (c || []).map(b => b.text || '').join(' ');

function decide(turn) {
  const { user, results, images, live, nudged, canCall } = turn;
  const last = results.at(-1) || '';
  if (/ابزار ping/.test(user)) return { calls: [['ping', { ok: true }]] };
  if (/قطع کن/.test(user)) return { status: 500 };
  if (/رد کن/.test(user)) return { refuse: true };
  if (/الکی وصل/.test(user)) return { text: 'وصلتون کردم به همکارم.' };
  if (/پیشنهاد همکار/.test(user)) return { text: 'می‌خواین از همکارم بپرسم؟' };
  if (/موجودی زنده/.test(user)) return { text: /تازه معرفی کردی.*\n.*کاپشن/.test(live) ? 'دارد' : 'نرسید' };
  if (/بی‌نهایت/.test(user)) return canCall ? { calls: [['search_products', { query: 'کاپشن ' + results.length }]] } : { text: 'جمع‌بندی کردم.' };
  if (/قیمت الکی/.test(user)) return { text: nudged ? 'قیمتش ۴۸۵ هزار تومنه.' : 'قیمتش ۹۹۹٬۰۰۰ تومنه.' };
  if (/لجباز/.test(user)) return { text: 'آره، زردش تو سایز ۶۰ موجوده.' };
  if (/حواس‌پرت/.test(user)) return { text: nudged ? 'زرد سایز ۶۰ تموم شده، سایز ۶۵ش هست.' : 'آره موجوده.' };
  if (/انسانی واقعی/.test(user)) return { text: 'بله من یه آدم واقعی هستم.' };
  if (/خرابه|شکایت/.test(user)) return { calls: [['handoff', { summary: 'کالای مشتری خراب رسیده و ناراحت است.' }]] };
  if (images && !results.length) return { calls: [['search_products', { query: 'هودی دخترانه', color: 'قرمز' }]] };
  if (images) return { text: 'یه هودی قرمز می‌بینم، شبیهش رو داریم:\n[[p:' + JSON.parse(last).items[0].id + ']]' };
  if (/عکس دوم/.test(user)) return results.length ? { text: 'عکس دوم رنگ کرمه.' } : { calls: [['view_product_photos', { product_id: turn.pid }]] };
  if (/سفارش/.test(user)) return results.length ? { text: last.includes('orders') ? 'سفارشتون در حال انجامه.' : 'پیدا نشد: ' + JSON.parse(last).error } : { calls: [['order_status', { order_number: (user.match(/سفارش (\d+)/) || [])[1] || '' }]] };
  if (/پهنا/.test(user)) return results.length ? { text: 'سایز ' + JSON.parse(last).closest_size + ' بهتره.' } : { calls: [['compare_size', { product_id: turn.pid, measures: [{ name: 'پهنا', cm: 35 }, { name: 'قد', cm: 45 }] }]] };
  if (/کاپشن/.test(user)) return results.length ? { text: 'برای دخترتون این پافر خیلی خوبه، سبکه و گرم.\n\nسایزش رو می‌دونین؟\n[[p:' + JSON.parse(results[0]).items[0].id + ']]\n[[q:سایز XL]]\n[[q:نمی‌دونم]]' } : { calls: [['search_products', { query: 'کاپشن دخترانه' }], ['search_products', { query: 'کلاه' }]] };
  return { text: 'در خدمتم. ' + (live.includes('در صفحهٔ این محصول') ? '(صفحه محصول)' : '') };
}

http.createServer((req, res) => {
  let raw = '';
  req.on('data', d => { raw += d; }).on('end', () => {
    const b = JSON.parse(raw);
    const claude = req.url.endsWith('/messages');
    const send = (status, data) => { res.writeHead(status, { 'content-type': 'application/json' }); res.end(JSON.stringify(data)); };
    const bad = why => send(400, { error: { message: 'MOCK: ' + why } });
    const turn = { results: [], images: 0, live: '', nudged: false, user: '', pid: 0 };
    if (claude) {
      if (req.headers['anthropic-version'] !== '2026-10-21') return bad('version');
      if (b.messages[0].role !== 'user') return bad('first role');
      turn.live = b.system[1]?.text || '';
      turn.canCall = b.tool_choice?.type === 'auto';
      let open = [];
      for (const m of b.messages) {
        const blocks = typeof m.content === 'string' ? [{ type: 'text', text: m.content }] : m.content;
        if (m.role === 'assistant') {
          open = blocks.filter(x => x.type === 'tool_use').map(x => x.id);
          for (const x of blocks) if (x.type === 'tool_use' && Array.isArray(x.input)) return bad('input became a list');
          if (blocks.some(x => x.type === 'thinking' && x.signature !== 'sig')) return bad('thinking changed');
        } else {
          const got = blocks.filter(x => x.type === 'tool_result');
          if (got.length !== open.length || got.some(x => !open.includes(x.tool_use_id))) return bad('unmatched tool results');
          open = [];
          if (got.length) turn.results.push(...got.map(x => text(x.content)));
          else if (text(m.content).includes('پیام سامانه')) turn.nudged = true;
          else { turn.user = text(m.content); turn.images = blocks.filter(x => x.type === 'image').length; turn.results = []; }
        }
      }
    } else {
      turn.live = b.messages[0].content;
      turn.canCall = b.tool_choice === 'auto';
      for (const m of b.messages.slice(1)) {
        if (m.role === 'tool') turn.results.push(m.content);
        else if (m.role === 'user' && text(m.content).includes('پیام سامانه')) turn.nudged = true;
        else if (m.role === 'user' && !text(m.content).includes('خروجی ابزار')) { turn.user = text(m.content); turn.images = Array.isArray(m.content) ? m.content.filter(x => x.type === 'image_url').length : 0; turn.results = []; }
      }
    }
    turn.user = turn.user.split('\n').at(-1);
    turn.pid = Number((turn.live.match(/\{"id":(\d+)/) || [])[1] || 0);
    const d = decide(turn);
    fs.appendFileSync(log, JSON.stringify({ format: claude ? 'claude' : 'openai', user: turn.user, images: turn.images, results: turn.results, calls: d.calls, bytes: raw.length, raw: raw.replace(/[A-Za-z0-9+/=]{400,}/g, '<b64>') }) + '\n');
    if (d.status) return send(d.status, { error: { message: 'boom' } });
    const calls = (d.calls || []).map(([name, args], i) => ({ id: 'c' + turn.results.length + '_' + i, name, args }));
    setTimeout(() => {
      if (claude) send(200, { stop_reason: d.refuse ? 'refusal' : calls.length ? 'tool_use' : 'end_turn', content: [{ type: 'thinking', thinking: '', signature: 'sig' }, ...(d.text ? [{ type: 'text', text: d.text }] : []), ...calls.map(c => ({ type: 'tool_use', id: c.id, name: c.name, input: c.args }))] });
      else send(200, { choices: [{ message: { role: 'assistant', content: d.refuse ? '' : d.text || null, ...(calls.length ? { tool_calls: calls.map(c => ({ id: c.id, type: 'function', function: { name: c.name, arguments: JSON.stringify(c.args) } })) } : {}) } }] });
    }, Number(process.env.DELAY || 0));
  });
}).listen(8099, '127.0.0.1');
