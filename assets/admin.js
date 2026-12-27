(() => {
const run = document.querySelector('#ltga-test'), out = document.querySelector('#ltga-result');
if (!run) return;
const shop = document.querySelector('#ltga-shop-test'), copy = document.querySelector('#ltga-shop-copy'), state = document.querySelector('#ltga-shop-state'), list = document.querySelector('#ltga-shop-rows');
const fa = n => Number(n).toLocaleString('fa-IR');
let report = [];
const step = async n => {
  const res = await fetch(ltgAdmin.url, { method: 'POST', body: new URLSearchParams({ action: 'ltg_shop_test', nonce: ltgAdmin.nonce, step: n }) });
  return (await res.json()).data;
};
shop.onclick = async () => {
  shop.disabled = run.disabled = true;
  copy.hidden = true;
  list.replaceChildren();
  report = [];
  let good = 0;
  for (let n = 0, total = 1; n < total; n++) {
    state.textContent = n ? `سؤال ${fa(n + 1)} از ${fa(total)}…` : 'در حال انتخاب محصول…';
    let row;
    try {
      const data = await step(n);
      total = data.total;
      if (!total) { state.textContent = 'محصولی با رنگ و سایزِ هم موجود و هم ناموجود پیدا نشد.'; break; }
      row = data.row;
    } catch { row = { ok: false, product: '', q: '', text: '', why: 'پاسخی از سایت نرسید.', seconds: 0 }; }
    if (!row) break;
    good += row.ok ? 1 : 0;
    const item = document.createElement('li'), head = document.createElement('strong');
    item.className = row.ok ? 'is-ok' : 'is-bad';
    head.textContent = `${row.ok ? '✓ درست' : '✗ نادرست'} · ${row.product}`;
    const lines = [`مشتری${row.photo ? ' (با عکس)' : ''}: ${row.q}`, `دستیار: ${row.text}`, `${row.why} (${fa(row.seconds)} ثانیه)`];
    item.append(head, ...lines.map(t => Object.assign(document.createElement('p'), { textContent: t })));
    list.append(item);
    report.push([head.textContent, ...lines].join('\n'));
    state.textContent = `${fa(good)} درست از ${fa(n + 1)}`;
    // The free Google plan allows about 15 requests a minute.
    if (n + 1 < total) await new Promise(r => setTimeout(r, 7000));
  }
  copy.hidden = !report.length;
  shop.disabled = run.disabled = false;
};
copy.onclick = async () => {
  await navigator.clipboard.writeText(`${state.textContent}\n\n${report.join('\n\n')}`);
  copy.textContent = 'کپی شد';
};
document.querySelector('.ltga form').addEventListener('input', () => { run.disabled = shop.disabled = true; out.textContent = 'اول تغییرات را ذخیره کنید.'; });
run.onclick = async () => {
  run.disabled = true;
  out.textContent = 'در حال آزمایش…';
  try {
    const res = await fetch(ltgAdmin.url, { method: 'POST', body: new URLSearchParams({ action: 'ltg_test_ai', nonce: ltgAdmin.nonce }) });
    out.textContent = (await res.json()).data.text;
  } catch { out.textContent = 'پاسخی نرسید. دوباره امتحان کنید.'; }
  run.disabled = false;
};
})();
