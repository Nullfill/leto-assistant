(() => {
const run = document.querySelector('#ltga-test'), out = document.querySelector('#ltga-result');
if (!run) return;
document.querySelector('.ltga form').addEventListener('input', () => { run.disabled = true; out.textContent = 'اول تغییرات را ذخیره کنید.'; });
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
