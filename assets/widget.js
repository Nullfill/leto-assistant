(() => {
'use strict';
const cfg = window.letoGuide;
if (!cfg || !window.HTMLDialogElement || document.querySelector('#ltg')) return;

/* ---------- helpers ---------- */
const el = (tag, cls, text) => {
  const e = document.createElement(tag);
  if (cls) e.className = cls;
  if (text !== undefined && text !== '') e.textContent = text;
  return e;
};
const button = (text, fn, cls) => {
  const b = el('button', cls, text);
  b.type = 'button';
  b.onclick = fn;
  return b;
};
const icon = path => `<svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">${path}</svg>`;
const icons = {
  close: icon('<path d="m6 9 6 6 6-6"/>'),
  fresh: icon('<path d="M20 11a8 8 0 1 0-2.3 6.2M20 5v6h-6"/>'),
  photo: icon('<path d="M4 8a2 2 0 0 1 2-2h2l1.4-2h5.2L16 6h2a2 2 0 0 1 2 2v9a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2z"/><circle cx="12" cy="12.5" r="3.4"/>'),
  send: icon('<path d="M20 12H5m6-6-6 6 6 6"/>'),
  person: icon('<circle cx="12" cy="8" r="3.6"/><path d="M5 20c.6-4 3.4-6 7-6s6.400 2 7 6"/>'),
  phone: icon('<path d="M6 3h3l2 5-2.500 1.500a11 11 0 0 0 6 6L16 13l5 2v3a3 3 0 0 1-3 3A15 15 0 0 1 3 6a3 3 0 0 1 3-3z"/>'),
};
const face = '<svg class="ltg-face" aria-hidden="true" width="42" height="42" viewBox="0 0 48 48"><circle cx="24" cy="24" r="24" fill="#ffdbbd"/><path fill="#4a302c" d="M8 36Q10 30 10 21C10 1 38 1 38 21Q38 32 41 36Q24 47 8 36"/><path fill="#c25839" d="M9 42Q24 28 39 42Q24 54 9 42"/><path fill="#ffcb9f" d="M13 21Q22 20 26 13Q29 19 35 20V25C35 41 13 41 13 25Z"/><g stroke="#452b26" stroke-width="2.3" stroke-linecap="round" fill="none"><path d="M19 24v1m10-1v1M21 30q3 3 6 0"/><path stroke="#fff9ef" d="M8 25V20a16 16 0 1 1 32 0v5m0 1q0 9-10 9"/></g><path stroke="#77b39c" stroke-width="5" stroke-linecap="round" d="M9 22v6m30-6v6"/><circle cx="30" cy="35" r="2" fill="#fff"/></svg>';
const latin = s => String(s).replace(/[۰-۹]/g, c => '۰۱۲۳۴۵۶۷۸۹'.indexOf(c)).replace(/[٠-٩]/g, c => '٠١٢٣٤٥٦٧٨٩'.indexOf(c));
const fa = n => Number(n).toLocaleString('fa-IR', { maximumFractionDigits: 1 });
const random = n => Array.from(crypto.getRandomValues(new Uint8Array(n)), v => v.toString(16).padStart(2, '0')).join('');
const wait = ms => new Promise(r => setTimeout(r, ms));
const sameSite = href => { try { const u = new URL(href, location.href); return u.origin === location.origin ? u.href : ''; } catch { return ''; } };
const clock = ts => new Date(ts * 1000).toLocaleTimeString('fa-IR', { hour: '2-digit', minute: '2-digit' });
const calm = matchMedia('(prefers-reduced-motion: reduce)').matches;
const phone = matchMedia('(max-width:600px),(max-height:520px)');
const store = {
  get(k) { try { return JSON.parse(localStorage.getItem(k)); } catch { return null; } },
  set(k, v) { try { localStorage.setItem(k, JSON.stringify(v)); } catch {} },
  drop(k) { try { localStorage.removeItem(k); } catch {} },
};

/* ---------- frame ---------- */
const box = el('dialog');
box.id = 'ltg';
box.dir = 'rtl';
box.setAttribute('aria-label', 'پشتیبانی ' + cfg.store);
const head = el('header');
const title = el('div', 'ltg-title');
const name = el('strong');
const status = el('span');
title.append(name, status);
head.innerHTML = face;
const tools = el('div', 'ltg-tools');
const tool = (key, label, fn) => {
  const b = button('', fn, 'ltg-icon');
  b.innerHTML = icons[key];
  b.setAttribute('aria-label', label);
  b.title = label;
  tools.append(b);
  return b;
};
const personButton = tool('person', 'گفت‌وگو با پشتیبان', () => send('می‌خوام با پشتیبان صحبت کنم', { human: true }));
if (cfg.phone) {
  const a = el('a', 'ltg-icon');
  a.href = 'tel:' + cfg.phone;
  a.innerHTML = icons.phone;
  a.setAttribute('aria-label', 'تماس تلفنی');
  a.title = 'تماس تلفنی';
  tools.append(a);
}
tool('fresh', 'شروع گفت‌وگوی تازه', restart);
tool('close', 'بستن', () => close());
head.append(title, tools);
const log = el('section');
log.setAttribute('role', 'log');
log.setAttribute('aria-live', 'polite');
log.tabIndex = 0;
const chips = el('nav');
chips.setAttribute('aria-label', 'پیشنهادها');
const form = el('form');
const tray = el('div', 'ltg-tray');
tray.hidden = true;
const row = el('div', 'ltg-row');
const input = el('textarea');
input.rows = 1;
input.maxLength = 1000;
input.placeholder = 'پیامتون رو بنویسین…';
input.setAttribute('aria-label', 'پیام شما');
const sendButton = el('button', 'ltg-send');
sendButton.innerHTML = icons.send;
sendButton.setAttribute('aria-label', 'فرستادن');
const picker = el('input');
picker.type = 'file';
picker.accept = 'image/*';
picker.hidden = true;
const attach = button('', () => picker.click(), 'ltg-icon ltg-attach');
attach.innerHTML = icons.photo;
attach.setAttribute('aria-label', 'فرستادن عکس');
attach.title = 'فرستادن عکس';
if (cfg.photos) row.append(attach, picker);
row.append(input, sendButton);
form.append(tray, row, el('small', '', 'گفت‌وگو ۷ روز نگه داشته می‌شه. رمز و اطلاعات کارت نفرستین.'));
box.append(head, log, chips, form);

const launch = button('', () => (box.open ? close() : open(true)), 'ltg-launch');
launch.innerHTML = face;
const badge = el('i', 'ltg-badge');
badge.hidden = true;
launch.append(el('span', '', 'پشتیبانی'), badge);
launch.dir = 'rtl';
launch.setAttribute('aria-controls', 'ltg');
launch.setAttribute('aria-expanded', 'false');
launch.setAttribute('aria-label', 'پشتیبانی، باز کردن گفت‌وگو');
document.body.append(launch, box);

/* ---------- state ---------- */
const KEY = 'ltg4-' + cfg.scope;
let chat, desk = '', watch = false, busy = false, queue = [], photo = null, unread = 0, lastDay = '';

function begin(id) {
  chat = { id: id || random(24), cursor: 0, used: !!id, seen: new Set() };
  desk = '';
  watch = false;
  queue = [];
  lastDay = '';
  log.replaceChildren();
  bubble('bot', cfg.greeting);
  setChips(cfg.pid ? ['چه سایزی بگیرم؟', 'چه رنگ‌هایی دارین؟', 'ارسالش چطوریه؟'] : ['جدیدترین‌ها رو نشونم بدین', 'سفارشم کجاست؟', 'شرایط تعویض چیه؟']);
  showDesk();
}
function restart() {
  if (busy) return;
  post.cancel();
  if (chat.used && !confirm('این گفت‌وگو از صفحه‌تون پاک بشه و از اول شروع کنیم؟')) return;
  store.drop(KEY);
  begin();
  input.focus({ preventScroll: true });
}
function remember() {
  chat.used = true;
  store.set(KEY, { id: chat.id, ts: Date.now(), watch });
}
function showDesk() {
  const person = desk === 'staff';
  name.textContent = person ? 'پشتیبانی ' + cfg.store : cfg.persona;
  status.textContent = person ? 'همکارمون کنارتونه' : desk === 'waiting' ? 'در انتظار پشتیبان…' : 'دستیار هوشمند ' + cfg.store;
  box.dataset.desk = desk;
  personButton.hidden = !!desk;
  if (desk) setChips([]);
}

/* ---------- drawing ---------- */
const nearEnd = () => log.scrollHeight - log.scrollTop - log.clientHeight < 90;
const toEnd = smooth => log.scrollTo({ top: log.scrollHeight, behavior: smooth && !calm ? 'smooth' : 'auto' });
function setChips(list) {
  chips.replaceChildren(...list.map(t => button(t, () => send(t))));
  chips.hidden = !list.length;
}
function bubble(who, text, ts) {
  const e = el('div', 'ltg-msg ltg-' + who);
  if (text) e.append(el('p', '', text));
  if (ts) e.append(el('time', '', clock(ts)));
  log.append(e);
  return e;
}
function picture(src) {
  const b = button('', () => zoom(src), 'ltg-pic');
  b.setAttribute('aria-label', 'بزرگ‌نمایی عکس');
  const img = el('img');
  img.src = src;
  img.alt = 'عکس فرستاده‌شده';
  const stick = nearEnd();
  img.onload = () => stick && toEnd();
  b.append(img);
  return b;
}
function zoom(src) {
  const d = el('dialog', 'ltg-zoom');
  const img = el('img');
  img.src = src;
  img.alt = 'عکس';
  d.append(img);
  d.onclick = () => d.close();
  d.onclose = () => d.remove();
  document.body.append(d);
  d.showModal();
}
function cards(list) {
  const wrap = el('div', 'ltg-cards');
  for (const c of list) {
    const href = sameSite(c.link);
    if (!href) continue;
    const a = el('a', 'ltg-card');
    a.href = href;
    const shot = el('span', 'ltg-shot');
    if (c.photo) {
      const img = el('img');
      img.src = c.photo;
      img.alt = '';
      img.loading = 'lazy';
      shot.append(img);
    }
    const info = el('span', 'ltg-info');
    info.append(el('b', '', c.name));
    const price = el('span', 'ltg-price');
    if (c.was) price.append(el('s', '', c.was));
    price.append(el('em', '', c.price));
    info.append(price);
    if (c.sizes.length) info.append(el('small', '', 'سایز ' + c.sizes.join('، ')));
    a.append(shot, info);
    wrap.append(a);
  }
  return wrap;
}
function fitForm(d) {
  const wrap = el('div', 'ltg-msg ltg-bot ltg-fit-card');
  wrap.append(el('b', '', 'کدوم سایز بهتره؟'), el('p', '', 'یه لباس مشابه رو که الان اندازه‌ست صاف پهن کنین و به سانتی‌متر اندازه بگیرین. پهنا یعنی از زیر بغل تا زیر بغل.'));
  const grid = el('div', 'ltg-grid');
  const fields = d.cols.map(c => {
    const label = el('label', '', c), f = el('input');
    f.inputMode = 'decimal';
    f.maxLength = 5;
    f.placeholder = 'سانت';
    label.append(f);
    grid.append(label);
    return f;
  });
  const result = el('p', 'ltg-result');
  result.setAttribute('role', 'status');
  const check = button('نزدیک‌ترین سایز', () => {
    const values = fields.map(f => parseFloat(latin(f.value).replace('٫', '.').replace('/', '.')));
    const given = values.map((v, i) => [v, i]).filter(([v]) => v >= 5 && v <= 200);
    if (!given.length) { result.textContent = 'حداقل یکی از اندازه‌ها رو به سانتی‌متر بنویسین.'; return; }
    const ranked = d.rows.map(r => {
      const diff = given.map(([v, i]) => [d.cols[i], r.values[i] - v]);
      const worst = Math.max(...diff.map(x => Math.abs(x[1])));
      return { size: r.size, diff, worst, ok: diff.every(x => x[1] >= 0 && x[1] <= 5) };
    }).sort((a, b) => b.ok - a.ok || a.worst - b.worst);
    const best = ranked[0];
    const words = best.diff.map(([c, v]) => v ? `${c} ${fa(Math.abs(v))} سانت ${v > 0 ? 'بزرگ‌تر' : 'کوچک‌تر'}` : `${c} هم‌اندازه`).join('، ');
    result.textContent = best.ok
      ? `سایز ${best.size} از همه نزدیک‌تره. نسبت به لباس شما: ${words}.`
      : `سایز کاملاً جوری نداریم. نزدیک‌ترینش ${best.size} هست: ${words}. قبل از خرید با پشتیبان چک کنین.`;
    result.append(button(`سایز ${best.size} موجوده؟`, () => send(`سایز ${best.size} ${d.name} موجوده؟`), 'ltg-soft'));
    toEnd(true);
  }, 'ltg-main');
  wrap.append(grid, check, result);
  return wrap;
}
const split = text => text.split(/\n{2,}/).map(s => s.trim()).filter(Boolean).slice(0, 4);

/** Draws one stored message. With live=true, a reply arrives in natural pieces. */
async function draw(m, live) {
  if (chat.seen.has(m.id)) return;
  chat.seen.add(m.id);
  chat.cursor = Math.max(chat.cursor, m.id);
  const id = chat.id;
  const mine = m.sender === 'user';
  const who = mine ? 'me' : m.sender === 'staff' ? 'staff' : 'bot';
  const day = new Date(m.ts * 1000).toLocaleDateString('fa-IR', { weekday: 'long', day: 'numeric', month: 'long' });
  if (day !== lastDay) {
    if (lastDay || Date.now() / 1000 - m.ts > 64800) log.append(el('div', 'ltg-day', day));
    lastDay = day;
  }
  if (m.sender === 'request' || m.sender === 'resume') log.append(el('div', 'ltg-day', m.sender === 'request' ? 'درخواست پشتیبان ثبت شد' : 'دستیار برگشت'));
  const parts = mine ? [m.text] : split(m.text);
  if (m.photo) {
    const e = bubble(who, '', parts.join('') ? 0 : m.ts);
    e.classList.add('ltg-has-pic');
    e.prepend(picture(m.photo));
  }
  for (let i = 0; i < parts.length; i++) {
    if (!parts[i]) continue;
    if (live && i && !calm) {
      const dots = typing();
      await wait(Math.min(1400, 350 + parts[i].length * 9));
      dots.remove();
      if (id !== chat.id) return;
    }
    bubble(who, parts[i], i === parts.length - 1 ? m.ts : 0);
    if (live) toEnd(true);
  }
  if (m.cards?.length) log.append(cards(m.cards));
  if (m.fit) log.append(fitForm(m.fit));
  if (m.human && !desk) log.append(button('گفت‌وگو با پشتیبان', () => send('می‌خوام با پشتیبان صحبت کنم', { human: true }), 'ltg-soft ltg-human'));
}
function typing() {
  const e = el('div', 'ltg-msg ltg-bot ltg-dots');
  e.setAttribute('aria-label', 'در حال نوشتن');
  e.append(el('i'), el('i'), el('i'));
  log.append(e);
  toEnd(true);
  return e;
}

/* ---------- sending ---------- */
async function call(action, fields, ms) {
  const data = new FormData();
  for (const [k, v] of Object.entries({ action, nonce: cfg.nonce, thread: chat.id, ...fields })) {
    if (v instanceof Blob) data.append(k, v, 'photo.jpg');
    else if (v !== undefined && v !== null) data.append(k, v);
  }
  const res = await fetch(cfg.url, { method: 'POST', credentials: 'same-origin', cache: 'no-store', body: data, signal: AbortSignal.timeout(ms) });
  const json = await res.json().catch(() => null);
  if (!res.ok || !json?.success) throw Object.assign(Error(String(res.status)), { say: json?.data?.text });
  return json.data;
}
function send(text, opt = {}) {
  text = (text || '').trim();
  const shot = opt.photo || null;
  if (!text && !shot) return;
  const code = !desk && !shot ? barcode(text) : '';
  setChips([]);
  log.querySelectorAll('.ltg-human').forEach(e => e.remove());
  const e = bubble('me', code ? 'رهگیری مرسولهٔ …' + code.slice(-4) : text);
  if (shot) {
    e.classList.add('ltg-has-pic');
    e.prepend(picture(shot.url));
  }
  toEnd(true);
  if (code) { post.check(code); return; }
  e.classList.add('ltg-pending');
  queue.push({ text, shot, human: !!opt.human, e });
  pump();
}
async function pump() {
  if (busy || !queue.length) return;
  busy = true;
  const id = chat.id;
  // People often write one thought in several messages; give them a moment.
  if (!queue[0].shot && !queue[0].human) await wait(desk ? 50 : 650);
  const batch = [];
  while (queue.length && batch.length < 5) {
    if (batch.length && (queue[0].shot || queue[0].human || batch[0].human)) break;
    batch.push(queue.shift());
  }
  const dots = desk ? null : typing();
  try {
    const data = await call('leto_guide', {
      q: batch.map(b => b.text).filter(Boolean).join('\n'),
      pid: cfg.pid || 0,
      photo: batch[0].shot?.blob,
      intent: batch[0].human ? 'human' : '',
    }, 75000);
    if (id !== chat.id) return;
    dots?.remove();
    batch.forEach(b => b.e.classList.remove('ltg-pending'));
    desk = data.desk;
    watch = data.watch;
    remember();
    showDesk();
    let last = null;
    for (const m of data.messages) {
      if (m.sender === 'user') {
        chat.seen.add(m.id);
        chat.cursor = Math.max(chat.cursor, m.id);
        batch[batch.length - 1].e.append(el('time', '', clock(m.ts)));
      } else {
        await draw(m, true);
        last = m;
      }
    }
    if (id === chat.id && last?.chips && !desk) setChips(last.chips);
    if (!box.open && last) { unread++; showBadge(); }
  } catch (err) {
    if (id !== chat.id) return;
    dots?.remove();
    batch.forEach(b => { b.e.classList.remove('ltg-pending'); b.e.classList.add('ltg-failed'); });
    const note = el('div', 'ltg-note', err.say || (navigator.onLine === false ? 'اینترنتتون قطعه. وصل که شد دوباره بفرستین.' : 'پیام نرسید.'));
    if (!err.say || err.message === '429') note.append(button('دوباره بفرست', () => {
      note.remove();
      batch.forEach(b => b.e.classList.remove('ltg-failed'));
      batch.forEach(b => b.e.classList.add('ltg-pending'));
      queue.unshift(...batch);
      pump();
    }, 'ltg-soft'));
    log.append(note);
  } finally {
    busy = false;
    if (id === chat.id) toEnd(true);
    if (queue.length) pump();
  }
}

/* ---------- photo ---------- */
async function choose(file) {
  if (!file || !cfg.photos) return;
  if (!file.type.startsWith('image/')) { say('فقط عکس می‌تونین بفرستین.'); return; }
  let blob = file;
  try {
    const bmp = await createImageBitmap(file, { imageOrientation: 'from-image' });
    const k = Math.min(1, 1600 / Math.max(bmp.width, bmp.height));
    const c = el('canvas');
    c.width = Math.max(1, Math.round(bmp.width * k));
    c.height = Math.max(1, Math.round(bmp.height * k));
    const g = c.getContext('2d');
    g.fillStyle = '#fff';
    g.fillRect(0, 0, c.width, c.height);
    g.drawImage(bmp, 0, 0, c.width, c.height);
    blob = await new Promise(r => c.toBlob(r, 'image/jpeg', .86)) || file;
  } catch {}
  if (blob.size > 8 * 1048576) { say('حجم این عکس زیاده. یه عکس سبک‌تر انتخاب کنین.'); return; }
  dropPhoto();
  photo = { blob, url: URL.createObjectURL(blob) };
  const img = el('img');
  img.src = photo.url;
  img.alt = 'عکس آمادهٔ فرستادن';
  const x = button('×', () => { dropPhoto(true); input.focus(); });
  x.setAttribute('aria-label', 'برداشتن عکس');
  tray.replaceChildren(img, el('span', '', 'اگه توضیحی داره بنویسین و بفرستین.'), x);
  tray.hidden = false;
  input.focus({ preventScroll: true });
}
function dropPhoto(revoke) {
  if (photo && revoke) URL.revokeObjectURL(photo.url);
  photo = null;
  tray.hidden = true;
  tray.replaceChildren();
}
function say(text) {
  const n = el('div', 'ltg-note', text);
  log.append(n);
  toEnd(true);
}
picker.onchange = () => { choose(picker.files[0]); picker.value = ''; };
box.addEventListener('paste', ev => {
  const f = [...(ev.clipboardData?.files || [])].find(x => x.type.startsWith('image/'));
  if (f) { ev.preventDefault(); choose(f); }
});
box.addEventListener('dragover', ev => { if (cfg.photos) { ev.preventDefault(); box.classList.add('ltg-drop'); } });
box.addEventListener('dragleave', ev => { if (!box.contains(ev.relatedTarget)) box.classList.remove('ltg-drop'); });
box.addEventListener('drop', ev => { if (cfg.photos) { ev.preventDefault(); box.classList.remove('ltg-drop'); choose(ev.dataTransfer.files[0]); } });

const grow = () => { input.style.height = 'auto'; input.style.height = Math.min(input.scrollHeight + 2, 120) + 'px'; };
input.oninput = grow;
input.onkeydown = ev => {
  if (ev.key === 'Enter' && !ev.shiftKey && !ev.isComposing) { ev.preventDefault(); form.requestSubmit(); }
};
form.onsubmit = ev => {
  ev.preventDefault();
  const shot = photo, text = input.value;
  if (!text.trim() && !shot) return;
  input.value = '';
  grow();
  dropPhoto();
  send(text, { photo: shot });
  input.focus({ preventScroll: true });
};

/* ---------- parcel tracking: the customer reads the post office's own captcha ---------- */
function barcode(q) {
  const t = latin(q).toUpperCase().replace(/[\u200c_-]/g, ' ').trim();
  const found = t.match(/(?:^|[^A-Z0-9])([A-Z]{2}\d{9}[A-Z]{2}|\d{24}|\d{14}|\d{13})(?![A-Z0-9])/);
  if (found) return found[1];
  const flat = t.replace(/^(مرسوله|بارکد|کد رهگیری)/, '').replace(/\s/g, '');
  return /^(?:\d{13,14}|\d{24})$/.test(flat) ? flat : '';
}
const post = {
  task: null,
  cancel() { this.task?.cancel(); },
  async check(code, panel, rejected) {
    this.cancel();
    const ticket = random(16), id = chat.id;
    const e = panel || bubble('bot');
    e.classList.add('ltg-post');
    const ask = (step, digits = '') => call('ltg_parcel', { thread: id, code, step, digits, ticket }, step === 'run' ? 68000 : 12000);
    const site = el('a', '', 'دیدن در سایت پست');
    site.href = 'https://tracking.post.ir/?id=' + encodeURIComponent(code);
    site.target = '_blank';
    site.rel = 'noopener noreferrer';
    const paint = (...nodes) => { e.replaceChildren(...nodes, site); toEnd(true); };
    let done = false, submitted = false;
    const finish = () => { done = true; if (post.task === task) post.task = null; e.removeAttribute('aria-busy'); };
    const task = { cancel() {
      if (done || submitted) return;
      finish();
      ask('cancel').catch(() => {});
      paint(el('p', '', 'پیگیری متوقف شد.'), button('از سر بگیر', () => post.check(code, e), 'ltg-soft'));
    } };
    this.task = task;
    const fail = err => {
      if (done) return;
      finish();
      if (err.message === '409' && submitted && e.isConnected && id === chat.id) { post.check(code, e, true); return; }
      const msg = { 429: 'سامانه الان شلوغه. یه دقیقه دیگه امتحان کنین.', 410: 'زمان این کد تموم شد.', 422: 'پست برای این بارکد چیزی برنگردوند. یه بار بارکد رو چک کنین.' };
      paint(el('p', '', msg[err.message] || 'الان ارتباط با سایت پست برقرار نشد.'), button('دوباره امتحان کن', () => post.check(code, e), 'ltg-soft'));
    };
    e.setAttribute('aria-busy', 'true');
    paint(el('p', '', 'الان از پست می‌پرسم…'));
    const run = ask('run').then(({ summary }) => {
      if (done) return;
      if (!summary) throw Error();
      finish();
      const [h, body, when] = summary.split('\n');
      paint(el('b', '', '📦 ' + h), ...(body ? [el('p', '', body)] : []), ...(when ? [el('small', '', when)] : []));
    }).catch(fail);
    try {
      let pic;
      for (let i = 0; i < 10 && !done && !pic; i++) {
        await wait(i ? 1150 : 950);
        if (done) return;
        ({ pic } = await ask('pic'));
      }
      if (done) return;
      if (!pic) throw Error();
      const img = el('img'), f = el('input');
      img.alt = 'کد امنیتی پست';
      img.src = pic;
      f.autocomplete = 'off';
      f.inputMode = 'numeric';
      f.maxLength = 6;
      f.placeholder = 'کد تصویر';
      f.setAttribute('aria-label', 'کد تصویر پست');
      const submit = async () => {
        if (done || submitted) return;
        const digits = latin(f.value).trim();
        if (!/^\d{4,6}$/.test(digits)) { f.setCustomValidity('عدد روی تصویر رو بنویسین.'); f.reportValidity(); return; }
        submitted = true;
        e.setAttribute('aria-busy', 'true');
        paint(el('p', '', 'دارم وضعیت بسته رو می‌گیرم…'));
        try { await ask('answer', digits); await run; } catch (err) { fail(err); }
      };
      f.oninput = () => f.setCustomValidity('');
      f.onkeydown = ev => { if (ev.key === 'Enter') { ev.preventDefault(); submit(); } };
      e.removeAttribute('aria-busy');
      const line = el('div', 'ltg-row');
      line.append(f, button('بررسی', submit, 'ltg-main'));
      paint(el('p', '', rejected ? 'کد درست نبود. عدد تصویر تازه رو بنویسین.' : 'پست برای جواب دادن، عدد این تصویر رو می‌خواد:'), img, line, button('تصویر دیگه', () => post.check(code, e), 'ltg-soft'));
      f.focus({ preventScroll: true });
    } catch (err) {
      if (!done) { ask('cancel').catch(() => {}); fail(err); }
    }
  },
};
addEventListener('pagehide', () => post.cancel());

/* ---------- staying in touch ---------- */
let polling = false, lastPoll = 0;
async function poll() {
  if (!chat.used || busy || polling || document.hidden) return;
  if (!box.open && !watch) return;
  polling = true;
  lastPoll = Date.now();
  const id = chat.id;
  try {
    const first = !chat.cursor;
    const data = await call('ltg_poll', { after: chat.cursor }, 11000);
    if (id !== chat.id || busy) return;
    const stick = first || nearEnd();
    desk = data.desk;
    watch = data.watch;
    if (first && data.messages.length) setChips([]);
    let news = 0;
    for (const m of data.messages) {
      if (!first && m.sender === 'staff' && !chat.seen.has(m.id)) news++;
      await draw(m, false);
    }
    if (first && !data.messages.length) { store.drop(KEY); chat.used = false; }
    showDesk();
    if (stick) toEnd(!first);
    if (news && !box.open) { unread += news; showBadge(); }
  } catch {} finally { polling = false; }
}
setInterval(() => {
  const gap = desk && box.open ? 5000 : 18000;
  if (Date.now() - lastPoll > gap) poll();
}, 1500);
function showBadge() {
  badge.hidden = !unread;
  badge.textContent = fa(unread);
  launch.setAttribute('aria-label', unread ? `پشتیبانی، ${fa(unread)} پیام تازه` : 'پشتیبانی، باز کردن گفت‌وگو');
}

/* ---------- open and close ---------- */
function open(focus) {
  if (box.open) return;
  phone.matches ? box.showModal() : box.show();
  document.documentElement.classList.toggle('ltg-open', phone.matches);
  launch.setAttribute('aria-expanded', 'true');
  try { sessionStorage.setItem('ltg-open', '1'); } catch {}
  unread = 0;
  showBadge();
  viewport();
  toEnd();
  if (focus && !phone.matches) input.focus({ preventScroll: true });
  poll();
}
function close() { box.close(); }
box.addEventListener('close', () => {
  document.documentElement.classList.remove('ltg-open');
  launch.setAttribute('aria-expanded', 'false');
  try { sessionStorage.removeItem('ltg-open'); } catch {}
  post.cancel();
  launch.focus({ preventScroll: true });
});
box.addEventListener('keydown', ev => { if (ev.key === 'Escape') { ev.preventDefault(); close(); } });

/* Keep the composer above the on-screen keyboard. */
function viewport() {
  const v = window.visualViewport;
  if (!box.open || !v || v.scale > 1.05) return;
  const stick = nearEnd();
  box.style.setProperty('--ltg-vh', Math.floor(v.height) + 'px');
  box.style.setProperty('--ltg-y', Math.max(0, Math.floor(v.offsetTop)) + 'px');
  if (stick) toEnd();
}
window.visualViewport?.addEventListener('resize', viewport);
window.visualViewport?.addEventListener('scroll', viewport);

/* ---------- start ---------- */
const saved = store.get(KEY);
const fresh = saved && /^[a-f0-9]{48}$/.test(saved.id) && Date.now() - saved.ts < 7 * 864e5;
begin(fresh ? saved.id : '');
watch = !!(fresh && saved.watch);
let wasOpen = false;
try { wasOpen = sessionStorage.getItem('ltg-open') === '1'; } catch {}
if (wasOpen && !phone.matches) open(false);
if (cfg.pid && cfg.chart) {
  const line = document.querySelector('.summary .fit-line');
  if (line) line.after(button('مقایسه با لباسی که الان اندازه‌ست', () => { open(true); send('چه سایزی بگیرم؟'); }, 'ltg-fit'));
}
})();
