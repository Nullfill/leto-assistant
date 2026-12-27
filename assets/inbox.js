(() => {
'use strict';
const cfg = window.ltgStaff, root = document.querySelector('#ltgi');
if (!cfg || !root) return;
const el = (tag, cls, text) => { const e = document.createElement(tag); if (cls) e.className = cls; if (text) e.textContent = text; return e; };
const button = (text, fn, cls) => { const b = el('button', cls, text); b.type = 'button'; b.onclick = fn; return b; };
const time = ts => new Date(ts * 1000).toLocaleString('fa-IR', { hour: '2-digit', minute: '2-digit', month: 'numeric', day: 'numeric', timeZone: 'Asia/Tehran' });
const fa = n => Number(n).toLocaleString('fa-IR');
const roles = { user: 'مشتری', bot: 'دستیار', staff: 'پشتیبان', request: 'درخواست پشتیبان', resume: 'برگشت به دستیار' };

/* layout */
const side = el('aside'), main = el('main'), folders = el('nav'), search = el('input'), list = el('div', 'list');
search.type = 'search';
search.placeholder = 'جست‌وجو در گفت‌وگوها';
search.setAttribute('aria-label', 'جست‌وجو در گفت‌وگوها');
const tabs = ['صندوق', 'آرشیو', 'زباله‌دان'].map((t, i) => { const b = button(t, () => pickFolder(i)); b.setAttribute('aria-pressed', String(!i)); return b; });
folders.append(...tabs);
side.append(folders, search, list);
const head = el('header'), heading = el('div', 'heading'), title = el('strong', '', 'یک گفت‌وگو انتخاب کنید'), sub = el('span');
heading.append(title, sub);
const back = button('بازگشت', () => root.classList.remove('opened'), 'back');
const ops = el('div', 'ops');
const op = (key, text, cls) => { const b = button(text, () => run(key), cls); b.dataset.op = key; b.hidden = true; ops.append(b); return b; };
op('resume', 'سپردن به دستیار', 'strong');
op('archive', 'آرشیو');
op('restore', 'بازگردانی');
op('trash', 'حذف');
op('erase', 'حذف دائمی', 'danger');
head.append(back, heading, ops);
const brief = el('p', 'brief');
brief.hidden = true;
const log = el('section');
log.setAttribute('role', 'log');
const form = el('form'), canned = el('div', 'canned'), tray = el('div', 'tray'), row = el('div', 'row'), input = el('textarea'), file = el('input');
input.rows = 2;
input.maxLength = 1500;
input.placeholder = 'پاسخ شما… (Ctrl+Enter برای ارسال)';
input.setAttribute('aria-label', 'پاسخ');
file.type = 'file';
file.accept = 'image/jpeg,image/png,image/webp';
file.hidden = true;
const submit = el('button', 'strong', 'ارسال');
canned.append(...cfg.canned.map(t => button(t.length > 34 ? t.slice(0, 33) + '…' : t, () => { input.value = t; input.focus(); })));
row.append(button('عکس', () => file.click()), file, input, submit);
tray.hidden = true;
form.append(canned, tray, row);
form.hidden = true;
const status = el('p', 'status');
status.setAttribute('role', 'status');
main.append(head, brief, log, form);
root.append(side, main);
root.after(status);

/* state */
let folder = 0, room = '', latest = 0, depth = 80, rooms = 60, cache = [], more = false, busy = false, seq = 0, stamp = '', drafts = {}, shot = null, waiting = null;
const pageTitle = document.title;

function clear() {
  if (room) drafts[room] = input.value;
  room = ''; latest = 0; stamp = ''; input.value = '';
  log.replaceChildren(); form.hidden = true; brief.hidden = true; sub.textContent = '';
  title.textContent = 'یک گفت‌وگو انتخاب کنید';
  ops.querySelectorAll('button').forEach(b => { b.hidden = true; });
  dropShot();
  root.classList.remove('opened');
}
function pickFolder(i) {
  if (busy) return;
  clear(); folder = i; rooms = 60; cache = [];
  tabs.forEach((b, j) => b.setAttribute('aria-pressed', String(i === j)));
  list.replaceChildren();
  sync();
}
function pick(x) {
  if (busy) return;
  if (room) drafts[room] = input.value;
  dropShot();
  room = x.room; depth = 80; latest = 0; stamp = '';
  input.value = drafts[room] || '';
  title.textContent = 'مشتری ' + room.slice(0, 5);
  sub.textContent = '';
  brief.hidden = true;
  log.replaceChildren(el('p', 'empty', 'در حال دریافت…'));
  form.hidden = true;
  root.classList.add('opened');
  draw();
  sync();
}
function run(key) {
  if (busy || !room || !latest) return;
  if (key === 'erase' && !confirm('همهٔ پیام‌ها و عکس‌های این گفت‌وگو برای همیشه حذف شود؟')) return;
  sync(key);
}
function draw() {
  const term = search.value.trim(), out = [];
  for (const x of cache) {
    if (term && !(x.preview + ' ' + x.title + ' ' + x.room.slice(0, 5)).includes(term)) continue;
    const b = button('', () => pick(x), x.room === room ? 'selected' : '');
    const top = el('span', 'top');
    top.append(el('strong', '', 'مشتری ' + x.room.slice(0, 5)), el('small', '', time(x.ts)));
    b.append(top);
    if (x.title) b.append(el('span', 'about', x.title));
    b.append(el('span', 'preview', roles[x.sender] + ': ' + x.preview));
    if (x.waiting || x.unanswered) b.append(el('em', x.waiting ? 'flag' : 'flag soft', x.waiting ? 'منتظر پشتیبان' : 'پیام تازه'));
    out.push(b);
  }
  if (more && !term) out.push(button('گفت‌وگوهای بیشتر', () => { rooms += 60; sync(); }, 'morebtn'));
  list.replaceChildren(...(out.length ? out : [el('p', 'empty', term ? 'چیزی پیدا نشد.' : 'اینجا خالی است.')]));
}
function message(m) {
  const e = el('article', m.sender);
  e.append(el('small', '', roles[m.sender] + ' · ' + time(m.ts)));
  if (m.photo) {
    const a = el('a'), img = el('img');
    a.href = m.photo; a.target = '_blank'; a.rel = 'noopener';
    img.src = m.photo; img.alt = 'عکس';
    a.append(img); e.append(a);
  }
  if (m.text) e.append(el('div', '', m.text));
  if (m.cards?.length) {
    const c = el('div', 'cards');
    for (const x of m.cards) { const a = el('a', '', x.name); a.href = x.link; a.target = '_blank'; a.rel = 'noopener'; c.append(a); }
    e.append(c);
  }
  return e;
}
async function sync(key = 'list') {
  if (busy) return;
  const n = ++seq, acting = key !== 'list';
  if (acting) { busy = true; submit.disabled = true; }
  try {
    const data = new FormData();
    const fields = { action: 'ltg_inbox', nonce: cfg.nonce, op: key, room, folder, latest, depth, rooms };
    if (key === 'reply') fields.body = input.value.trim();
    for (const k in fields) data.append(k, fields[k]);
    if (key === 'reply' && shot) data.append('photo', shot);
    const res = await fetch(cfg.url, { method: 'POST', body: data, signal: AbortSignal.timeout(30000) });
    const json = await res.json().catch(() => null);
    if (n !== seq) return;
    if (!json?.success) throw Object.assign(Error(res.status), { say: json?.data?.text });
    const d = json.data;
    status.textContent = '';
    more = d.more;
    if (waiting !== null && d.waiting > waiting) ping();
    waiting = d.waiting;
    document.title = (waiting ? `(${fa(waiting)}) ` : '') + pageTitle;
    if (key === 'reply') { input.value = ''; drafts[room] = ''; dropShot(); }
    if (room && !d.messages.length) clear();
    cache = d.list;
    draw();
    if (!room) return;
    sub.textContent = [d.page?.name, d.desk === 'staff' ? 'پاسخ با شماست' : d.desk === 'waiting' ? 'منتظر پشتیبان' : 'دستیار پاسخ می‌دهد'].filter(Boolean).join(' · ');
    brief.hidden = !d.summary || !d.desk;
    brief.textContent = 'خلاصهٔ دستیار: ' + d.summary;
    const last = d.messages.at(-1).id, mark = [room, d.messages[0].id, last, d.desk].join('-');
    const shown = folder ? ['restore', folder === 1 ? 'trash' : 'erase'] : ['archive', 'trash', ...(d.desk ? ['resume'] : [])];
    ops.querySelectorAll('button').forEach(b => { b.hidden = !shown.includes(b.dataset.op); });
    form.hidden = !!folder;
    if (mark === stamp) return;
    const grew = stamp && last === latest, from = log.scrollHeight - log.scrollTop, end = !stamp || from - log.clientHeight < 80 || key === 'reply';
    stamp = mark;
    latest = last;
    log.replaceChildren(...(d.older ? [button('پیام‌های قبلی', () => { depth += 80; sync(); }, 'morebtn')] : []), ...d.messages.map(message));
    log.scrollTop = grew ? log.scrollHeight - from : end ? log.scrollHeight : log.scrollHeight - from;
    if (end) log.querySelectorAll('img').forEach(i => { i.onload = () => { log.scrollTop = log.scrollHeight; }; });
  } catch (err) {
    if (n === seq) status.textContent = err.say || (acting ? 'نتیجه مشخص نیست. قبل از تکرار، گفت‌وگو را بررسی کنید.' : 'دریافت گفت‌وگوها ممکن نشد. ورود به پیشخوان را بررسی کنید.');
  } finally {
    if (n === seq) { busy = false; submit.disabled = false; }
  }
}
function ping() {
  try {
    const a = new AudioContext(), o = a.createOscillator(), g = a.createGain();
    o.frequency.value = 660;
    g.gain.setValueAtTime(.08, a.currentTime);
    g.gain.exponentialRampToValueAtTime(.001, a.currentTime + .5);
    o.connect(g).connect(a.destination);
    o.start(); o.stop(a.currentTime + .5);
  } catch {}
}
function dropShot() { shot = null; file.value = ''; tray.hidden = true; }
file.onchange = () => {
  shot = file.files[0] || null;
  if (!shot) return;
  tray.replaceChildren(el('span', '', 'عکس: ' + shot.name), button('برداشتن', dropShot));
  tray.hidden = false;
};
search.oninput = draw;
input.onkeydown = ev => { if (ev.key === 'Enter' && (ev.ctrlKey || ev.metaKey)) { ev.preventDefault(); form.requestSubmit(); } };
form.onsubmit = ev => { ev.preventDefault(); if (room && (input.value.trim() || shot)) sync('reply'); };

const purge = document.querySelector('#ltgi-clear');
if (purge) purge.onclick = async () => {
  if (busy || !confirm(purge.textContent + '؟ گفت‌وگوهایی که پیام تازه گرفته‌اند می‌مانند. این کار برگشت ندارد.')) return;
  purge.disabled = true;
  try {
    const res = await fetch(cfg.url, { method: 'POST', body: new URLSearchParams({ action: 'ltg_inbox', op: 'purge', nonce: cfg.nonce, cut: cfg.cut, permit: cfg.permit }) });
    if (!(await res.json()).success) throw Error();
    location.reload();
  } catch { status.textContent = 'حذف کامل نشد. صفحه را دوباره باز کنید.'; purge.disabled = false; }
};
sync();
setInterval(() => { if (!busy && !document.hidden) sync(); }, 9000);
})();
