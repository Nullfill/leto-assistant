(()=>{
'use strict';
if(!window.letoGuide||!window.HTMLDialogElement||document.querySelector('#ltg'))return;
const cfg=window.letoGuide;
const make=(tag,text,cls)=>{const e=document.createElement(tag);if(cls)e.className=cls;if(text)e.textContent=text;return e};
const button=(s,fn,cls)=>{const e=make('button',s,cls);e.type='button';e.onclick=fn;return e};
const box=make('dialog');box.id='ltg';box.dir='rtl';box.setAttribute('aria-label','راهنمای خرید لیتو');
box.innerHTML='<header><strong>پشتیبانی لیتو</strong><button type="button" aria-label="بستن">×</button></header><section role="log" aria-live="polite"></section><nav aria-label="پیشنهادها"></nav><form><input aria-label="سؤال شما" placeholder="مثلاً قهوه‌ای ۳XL دارید؟" maxlength="160" autocomplete="off" required><button>ارسال</button></form>';
let log=box.querySelector('section');const nav=box.querySelector('nav'),form=box.querySelector('form'),input=form.querySelector('input');
const scroll=()=>log.scrollTop=log.scrollHeight;
const bubble=(s,cls='')=>{let e=make('div',s,cls);log.append(e);scroll();return e};
function link(e,s,href){try{let u=new URL(href,location.href);if(u.origin!==location.origin&&!href.startsWith('tel:'))return;const a=make('a',s);a.href=u.href;e.append(a)}catch{}}
function help(e){if(cfg.phone)link(e,'تماس با لیتو','tel:'+cfg.phone)}
const norm=s=>String(s).toLowerCase().replace(/[۰-۹]/g,c=>'۰۱۲۳۴۵۶۷۸۹'.indexOf(c)).replace(/[٠-٩]/g,c=>'٠١٢٣٤٥٦٧٨٩'.indexOf(c)).replace(/ي/g,'ی').replace(/ك/g,'ک').replace(/[\u200c_-]/g,' ').replace(/سه ایکس|۳ ایکس|3 ایکس|3\s*xl/g,'xxxl').replace(/دو ایکس|2 ایکس|2\s*xl/g,'xxl').trim();
const fa=n=>Number(n).toLocaleString('fa-IR');
function fit(e,d){
 const chart=d.chart;
 if(!chart?.rows){e.textContent='برای این مدل جدول اندازهٔ قابل مقایسه نداریم. برای راهنمایی دقیق با ما تماس بگیرید.';help(e);return}
 e.textContent='اندازه‌های خود لباس به سانتی‌متر';
 const rows=chart.rows,cols=chart.cols;
 const table=make('table'),h=table.insertRow();for(const c of ['سایز',...cols])h.append(make('th',c));
 for(const row of rows){const tr=table.insertRow();tr.append(make('td',row.size));for(const v of row.values)tr.append(make('td',fa(v)))}
 const wrap=make('div','','ltg-table');wrap.append(table);e.append(wrap);
 if(cols.length<2){e.append(make('p','برای پیشنهاد دقیق به اندازه‌های بیشتری نیاز داریم.'));help(e);return}
 e.append(make('p','یه لباس مشابه که الان اندازه‌ست رو صاف پهن کنید. اندازه‌های خود لباس رو وارد کنید. پهنا یعنی از زیر بغل تا زیر بغل.'));
 const grid=make('div','','ltg-grid');
 const fields=cols.map(c=>{const label=make('label',c),f=make('input');f.inputMode='decimal';f.maxLength=5;f.placeholder='سانتی‌متر';label.append(f);grid.append(label);return f});
 const result=make('p');
 e.append(grid,button('مقایسه با این مدل',()=>{
 const values=fields.map(f=>Number(norm(f.value).replace('٫','.')));
 if(values.some(v=>!Number.isFinite(v)||v<5||v>200))result.textContent='همهٔ اندازه‌ها رو به سانتی‌متر وارد کنید.';
 else{
 const ranked=rows.map(r=>({...r,diff:r.values.map((v,i)=>v-values[i])})).filter(r=>r.diff.every(v=>v>=0&&v<=5)).sort((a,b)=>Math.max(...a.diff)-Math.max(...b.diff));
 const r=ranked[0];
 if(!r)result.textContent='سایزی که در همهٔ اندازه‌ها نزدیک و هم‌اندازه یا بزرگ‌تر باشه پیدا نشد. برای انتخاب مطمئن با ما تماس بگیرید.';
 else{
 const colors=d.stock.filter(x=>norm(x.size)===norm(r.size)).map(x=>x.color||'موجود');
 result.textContent='نزدیک‌ترین سایز با این اندازه‌ها '+r.size+' است. تفاوت با لباس شما به سانتی‌متر 👇\n'+cols.map((c,i)=>c+' '+(r.diff[i]?fa(r.diff[i])+' بیشتر':'برابر')).join('، ')+'\n'+(colors.length?'موجودی این سایز · '+colors.join('، '):'این سایز در فهرست موجودی نیست. صرفاً برای مقایسه نشونش دادیم.')+'\nاین مقایسه برای اندازهٔ فعلیه. ضخامت و برش لباس هم روی تن‌خور اثر داره.';
 }}
 scroll();
 }),result);help(e)
}
function render(e,d,q){
 e.dataset.route=d.source;
 if(d.action==='message'){
  e.textContent=d.text;
  if(d.offer_human)e.append(button('پشتیبان انسانی',()=>ask('پشتیبان انسانی','human'),'ltg-human-offer'));
  if(d.product_url)link(e,d.name,d.product_url);
  scroll();return
 }
 if(d.action==='welcome')e.textContent=d.text||'سلام، خوش اومدین! دنبال چه لباسی هستین؟ می‌تونین بنویسین «کاپشن چی دارین؟» یا «سفارشم چی شد؟»';
 else if(d.action==='clarify')e.textContent='دارین دربارهٔ سایز می‌پرسین یا موجودی؟ اسم لباس یا رنگش رو هم بگین.';
 else if(d.action==='orders'){
 e.textContent=d.orders?.length?d.orders.join('\n'):'برای دیدن سفارش‌هاتون وارد حساب خریدتون بشید. برای خرید مهمان با پشتیبانی تماس بگیرید.';
 e.append(make('p','برای دیدن آخرین وضعیت پستی، بارکد روی رسید یا پیامک پست رو همین‌جا بفرستین. تکمیل سفارش به‌تنهایی تحویل به مشتری رو تأیید نمی‌کنه.'));
 link(e,'سفارش‌های من',cfg.account);help(e);
 }else if(d.action==='search'){
 e.textContent=d.items.length?'این مدل‌ها رو پیدا کردم. برای انتخاب سایز، مدل دلخواهتون رو باز کنید.':'اسم لباس رو کوتاه‌تر بنویسید، مثلاً «کاپشن بوفالو».';
 for(const item of d.items){
 const a=make('a',item.name+' · '+item.price,'ltg-card');
 try{const u=new URL(item.link,location.href);if(u.origin!==location.origin)continue;a.href=u.href;
 if(item.photo&&new URL(item.photo,location.href).origin===location.origin){const img=make('img');img.src=item.photo;img.alt='';img.loading='lazy';a.prepend(img)}e.append(a)}catch{}
 }
 link(e,'دیدن فروشگاه',cfg.shop);
 }else if(d.action==='fit')fit(e,d);
 else if(d.action==='inventory'){
 const s=norm(q),size=s.match(/(?:^|[^a-z0-9])(x{1,3}l|xs|s|m|l)(?![a-z])/i)?.[1]||s.match(/سایز\s*(\d{1,3})(?!\d)/)?.[1];
 const squeeze=v=>norm(v).replace(/\s/g,'');
 const color=(d.colors||[]).filter(Boolean).sort((a,b)=>b.length-a.length).find(v=>squeeze(s).includes(squeeze(v)));
 const available=d.stock.filter(x=>!size||norm(x.size)===size);
 const matches=available.filter(x=>!color||squeeze(x.color)===squeeze(color));
 const otherSizes=color&&size&&!available.length?d.stock.filter(x=>squeeze(x.color)===squeeze(color)):[];
 const list=matches.length?matches:available.length?available:otherSizes;
 const groups=new Map();
 for(const x of list){
 const k=[x.size,x.other,x.price].filter(Boolean).join(' · ');
 if(!groups.has(k))groups.set(k,new Set());if(x.color)groups.get(k).add(x.color)
 }
 e.textContent=d.name+'\n'+(list.length?'گزینه‌های موجود در حال حاضر':'موجودی قابل خرید برای این انتخاب پیدا نشد.');
 if(color)e.textContent=d.name+'\n'+color+(size?' در سایز '+size.toUpperCase():'')+(matches.length?' موجوده.':' در فهرست موجودی نیست.'+(available.length?' این گزینه‌ها موجودن 👇':''));
 if(otherSizes.length)e.textContent+=' این رنگ در سایزهای زیر موجوده. قبل از خرید اندازه‌ها رو مقایسه کنید 👇';
 for(const [k,v] of groups)e.append(make('p',k+'\n'+[...v].join('، ')));
 if(!list.length)help(e);
 }else{e.textContent='برای مشاوره، تعویض یا پیگیری خرید مهمان با پشتیبانی لیتو تماس بگیرید.';help(e)}
 if(d.text&&d.action!=='welcome'){
 if(d.action==='help'){scroll();return;}
 if(d.action==='search'&&e.firstChild?.nodeType===3)e.firstChild.textContent=d.text;
 else if(d.action==='inventory'&&e.firstChild?.nodeType===3){if(d.source==='cloudflare')e.firstChild.textContent=d.text}
 else e.prepend(make('div',d.text));
 }
 if(d.product_url)link(e,d.name,d.product_url);
 if(e.parentNode===log){
  scroll();
  if(d.product_url&&d.action==='fit')log.scrollTop-=Math.max(0,log.getBoundingClientRect().top-e.getBoundingClientRect().top+8);
 }
}

const share=make('div','','ltg-share');
share.textContent='نگهداری سایت ۷ روز · ارسال نام و پیام به تلگرام پشتیبان در حالت انسانی';
form.before(share);
const send=form.querySelector('button');
const active={log,intro:'سلام، من لیلی‌ام، دستیار هوشمند لیتو 🌷',topic:'chat',key:'ltg3-'+cfg.scope};
function showMode(r){
 if(r.manual)r.log.querySelectorAll('.ltg-human-offer').forEach(el=>el.remove());
 nav.style.display=r.manual?'none':'';
 box.querySelector('header strong').textContent=r.manual?'گفت‌وگو با پشتیبان لیتو':'پشتیبانی لیتو';
 input.placeholder=r.manual?'پیام برای پشتیبان…':'سؤالتون رو اینجا بنویسید…';
}
function resetRoom(r,restore=false){
 r.id=Array.from(crypto.getRandomValues(new Uint8Array(24)),v=>v.toString(16).padStart(2,'0')).join('');
 r.manual=false;showMode(r);r.cursor=0;r.used=false;r.seen=new Set();
 try{const saved=restore&&sessionStorage.getItem(r.key);if(saved&&/^[a-f0-9]{48}$/.test(saved)){r.id=saved;r.used=true}else sessionStorage.removeItem(r.key)}catch{}
 r.log.replaceChildren(make('div',r.intro));
 r.draft='';r.top=0;r.last='';
}
resetRoom(active,true);
input.placeholder='سؤالتون رو اینجا بنویسید…';
const chip=(label,mode)=>nav.append(button(label,()=>ask(label,mode)));
if(cfg.pid){chip('انتخاب سایز','fit');chip('موجودی','inventory')}
else {chip('کاپشن','search');chip('هودی','search')}
chip('پیگیری بسته','orders');chip('پشتیبان انسانی','human');chip('تماس','help');
const fresh=button('＋',()=>{if(!active.busy){pendingPost?.cancel();resetRoom(active);input.value='';input.focus({preventScroll:true})}});
fresh.setAttribute('aria-label','شروع دوبارهٔ همین گفت‌وگو');fresh.title='شروع دوبارهٔ همین گفت‌وگو';
box.querySelector('header button').before(fresh);
function barcode(q){
 const t=norm(q).toUpperCase();
 const found=t.match(/(?:^|[^A-Z0-9])([A-Z]{2}\d{9}[A-Z]{2}|\d{24}|\d{14}|\d{13})(?![A-Z0-9])/);
 if(found)return found[1];
 const flat=t.replace(/^(مرسوله|بارکد|کد رهگیری)/,'').replace(/\s/g,'');
 return /^(?:\d{13,14}|\d{24})$/.test(flat)?flat:'';
}
let pendingPost;
async function postCheck(e,code,refreshed=false,rejected=false){
 if(pendingPost)pendingPost.cancel();
 const ticket=Array.from(crypto.getRandomValues(new Uint8Array(16)),v=>v.toString(16).padStart(2,'0')).join('');
 const thread=active.id;
 const request=async(step,digits='')=>{
  const res=await fetch(cfg.url,{method:'POST',credentials:'same-origin',cache:'no-store',keepalive:step==='cancel',
   signal:AbortSignal.timeout(step==='run'?68000:12000),
   body:new URLSearchParams({action:'ltg_parcel',thread,code,step,digits,ticket,nonce:cfg.nonce})});
  if(!res.ok)throw Error(String(res.status));
  const result=await res.json();if(!result.success)throw Error();
  return result.data;
 };
 const site=make('a','بررسی در سایت رسمی پست ↗');site.href='https://tracking.post.ir/?id='+encodeURIComponent(code);site.target='_blank';site.rel='noopener noreferrer';
 const paint=(...nodes)=>{e.replaceChildren(...nodes,site);scroll()};
 let done=false,submitted=false;
 const finish=()=>{done=true;if(pendingPost===task)pendingPost=null;e.removeAttribute('aria-busy')};
 const task={cancel(){
  if(done||submitted)return;
  finish();request('cancel').catch(()=>{});
  paint('پیگیری متوقف شد.',button('دریافت تصویر تازه',()=>postCheck(e,code,true)));
 }};
 pendingPost=task;
 const fail=err=>{
  if(done)return;
  finish();
  if(err.message==='409'&&submitted&&e.isConnected&&thread===active.id&&!pendingPost){
   postCheck(e,code,true,true);return;
  }
  const msg={'429':'سامانه مشغوله. لطفاً یک دقیقه دیگه امتحان کنین.','410':'زمان تصویر تموم شد. برای ادامه تصویر تازه بگیرین.','422':'نتیجهٔ معتبر برنگشت. لطفاً بارکد رو بررسی کنین.'};
  paint(msg[err.message]||'ارتباط با پست برقرار نشد. دوباره امتحان کنین.',button('تلاش دوباره',()=>postCheck(e,code,true)));
 };
 e.setAttribute('aria-busy','true');paint('در حال ارتباط با سامانهٔ پست…');
 const run=request('run').then(({summary})=>{
  if(done)return;
  if(!summary)throw Error();
  finish();
  const [head,body,when]=summary.split('\n');
  paint(make('strong','📦 '+head),...(body?[make('p',body)]:[]),...(when?[make('small',when)]:[]));
 }).catch(fail);
 try{
  let pic;
  for(let i=0;i<9&&!done&&!pic;i++){
   await new Promise(resolve=>setTimeout(resolve,i?1150:950));
   if(done)return;
   ({pic}=await request('pic'));
  }
  if(done)return;
  if(!pic)throw Error();
  const img=make('img'),f=make('input');
  img.alt='کد امنیتی پست';img.src=pic;f.autocomplete='off';f.inputMode='numeric';f.maxLength=6;f.placeholder='کد تصویر';f.setAttribute('aria-label','کد تصویر پست');
  const submit=async()=>{
   if(done||submitted)return;
   const digits=norm(f.value);
   if(!/^\d{4,6}$/.test(digits)){f.focus();f.setCustomValidity('کد روی تصویر رو وارد کنید.');f.reportValidity();return}
   submitted=true;e.setAttribute('aria-busy','true');paint('دارم وضعیت بسته‌تون رو بررسی می‌کنم…');
   try{await request('answer',digits);await run}catch(err){fail(err)}
  };
  f.oninput=()=>f.setCustomValidity('');
  f.onkeydown=ev=>{if(ev.key==='Enter'){ev.preventDefault();submit()}};
  const row=make('div','','ltg-challenge');
  const refresh=button('↻ تغییر تصویر',()=>postCheck(e,code,true));
  refresh.setAttribute('aria-label','تغییر تصویر کد امنیتی');row.append(img,refresh);
  e.removeAttribute('aria-busy');
  paint(rejected?'پست کد قبلی رو نپذیرفت. لطفاً عدد تصویر تازه رو بنویسین.':'برای استعلام، کد تصویر پست رو اینجا بنویسین.',row,f,button('استعلام پست',submit));
  if(refreshed)f.focus({preventScroll:true});
 }catch(err){if(!done){request('cancel').catch(()=>{});fail(err)}}
}
window.addEventListener('pagehide',()=>pendingPost?.cancel());
box.addEventListener('close',()=>pendingPost?.cancel());

async function ask(q,mode='chat'){
 if(!q)return;
 const t=norm(q);
 if(active.busy||active.manual&&mode!=='chat')return;
 if(mode==='chat')input.value='';
 const r=active;r.busy=true;send.disabled=true;
 const postal=barcode(q);
 if(postal){
 bubble('رهگیری مرسوله · …'+postal.slice(-4),'ltg-me');
 const panel=bubble('','ltg-post');
 try{await postCheck(panel,postal)}finally{r.busy=false;send.disabled=false}return;
 }
 let query=q;
 if(!r.manual&&mode==='chat'){
 const found=t.match(/کاپشن|شلوار|بلوز|هودی|دورس|بافت|پافر|پیراهن|بوفالو|سویشرت|کلاه|شال|(?:^| )ست(?= |$)/);
 if(found)r.last=found[0].trim();
 else if(r.last&&/^(دخترونه|دخترانه|پسرونه|پسرانه)/.test(t)){query=r.last+' '+(/دختر/.test(t)?'دخترانه':'پسرانه');mode='search'}
 }
 bubble(q,'ltg-me');const e=bubble('دارم بررسی می‌کنم…');
 const controller=new AbortController(),timer=setTimeout(()=>controller.abort(),23000);
 try{
 const response=await fetch(cfg.url,{method:'POST',credentials:'same-origin',cache:'no-store',signal:controller.signal,body:new URLSearchParams({action:'leto_guide',q:query,mode,thread:r.id,topic:r.topic,pid:cfg.pid||0,nonce:cfg.nonce})});
 if(!response.ok)throw Error(String(response.status));const j=await response.json();if(!j.success)throw Error();if(j.data.mid){
 r.seen.add(Number(j.data.mid));if(j.data.aid)r.seen.add(Number(j.data.aid));
 r.used=true;try{sessionStorage.setItem(r.key,r.id)}catch{}
 }
 if(j.data.manual!==undefined)r.manual=j.data.manual;showMode(r);render(e,j.data,q)
 }catch(err){e.textContent=err.message==='429'?'یه دقیقه دیگه دوباره امتحان کنید.':'الان نتونستم بررسی کنم. دوباره امتحان کنید یا با ما تماس بگیرید.';help(e);scroll()}
 finally{r.busy=false;clearTimeout(timer);if(active===r)send.disabled=false;else r.top=100000}
}
async function poll(r){
 if(!r.used||r.busy||r.loading||document.hidden||!box.open)return;
 const token=r.id;r.loading=true;
 try{
 const res=await fetch(cfg.url,{method:'POST',credentials:'same-origin',cache:'no-store',signal:AbortSignal.timeout(11000),body:new URLSearchParams({action:'ltg_inbox',op:'poll',thread:token,after:r.cursor,nonce:cfg.nonce})});
 const j=await res.json();if(!j.success||token!==r.id||r.busy)return;
 const bottom=r.log.scrollHeight-r.log.scrollTop-r.log.clientHeight<70;
 for(const m of j.data){
 const id=Number(m.id);r.cursor=Math.max(r.cursor,id);
 const staff=m.sender==='staff';if(staff||m.sender==='request')r.manual=true;if(m.sender==='resume')r.manual=false;
 if(r.seen.has(id))continue;r.seen.add(id);
 const msg=make('div',(staff?'پشتیبانی لیتو · ':'')+m.body,m.sender==='user'?'ltg-me':staff?'ltg-staff':'');
 r.log.append(msg);
 
 }
 if(r===active)showMode(r);
 if(r===active&&bottom)scroll();
 }catch{}finally{r.loading=false}
}
function open(){if(!box.open){box.showModal();document.documentElement.classList.add("ltg-open");launch.setAttribute("aria-expanded","true")}viewport();scroll();poll(active)}
setInterval(()=>poll(active),9000);
box.querySelector('header button:last-child').onclick=()=>box.close();
box.addEventListener('click',ev=>{if(ev.target===box){let r=box.getBoundingClientRect();if(ev.clientX<r.left||ev.clientX>r.right||ev.clientY<r.top||ev.clientY>r.bottom)box.close()}});

form.onsubmit=ev=>{ev.preventDefault();if(!active.busy)ask(input.value.trim())};

if(cfg.pid){
 const line=document.querySelector('.summary .fit-line');
 if(line)line.after(button('✳ مقایسه با لباس کودک',()=>{open();if(!active.busy)ask('انتخاب سایز','fit')},'ltg-fit'))
}
let frame,settle,fullHeight=0,lastWidth=0;
function viewport(){
 if(!box.open)return;
 const v=window.visualViewport,h=Math.floor(v?.height||innerHeight),w=innerWidth;
 if(!h||v&&v.scale>1.05)return;
 if(lastWidth!==w){lastWidth=w;fullHeight=0}
 fullHeight=Math.max(fullHeight,h,innerHeight);
 const field=document.activeElement,inside=log.contains(field)&&field.matches('input');
 const oldHeight=log.clientHeight;
 const pinned=log.scrollHeight-log.scrollTop-oldHeight<5;
 const keyboard=fullHeight-h>115||h<430&&(field===input||inside);
 box.classList.toggle('ltg-typing',keyboard);
 box.style.setProperty('--ltg-vh',h+'px');
 box.style.setProperty('--ltg-y',Math.ceil(v?.offsetTop||0)+'px');
 if(inside){
  const r=field.getBoundingClientRect(),area=log.getBoundingClientRect();
  if(r.bottom>area.bottom-8)log.scrollTop+=r.bottom-area.bottom+8;
  else if(r.top<area.top+8)log.scrollTop+=r.top-area.top-8;
 }else if(pinned&&oldHeight!==log.clientHeight)scroll();
}
function updateViewport(){
 if(!box.open)return;
 cancelAnimationFrame(frame);frame=requestAnimationFrame(viewport);
 clearTimeout(settle);settle=setTimeout(viewport,300);
}
window.visualViewport?.addEventListener('resize',updateViewport);
window.visualViewport?.addEventListener('scroll',updateViewport);
window.addEventListener('resize',updateViewport);
box.addEventListener('focusin',updateViewport);
box.addEventListener('focusout',updateViewport);
box.addEventListener('close',()=>{
 if(box.open)return;
 document.documentElement.classList.remove('ltg-open');
 launch.setAttribute('aria-expanded','false');
 fullHeight=0;clearTimeout(settle);cancelAnimationFrame(frame);
});
const portrait='<svg class="ltg-face" aria-hidden="true" width="42" height="42" viewBox="0 0 48 48"><circle cx="24" cy="24" r="24" fill="#ffdbbd"/><path fill="#4a302c" d="M8 36Q10 30 10 21C10 1 38 1 38 21Q38 32 41 36Q24 47 8 36"/><path fill="#c25839" d="M9 42Q24 28 39 42Q24 54 9 42"/><path fill="#ffcb9f" d="M13 21Q22 20 26 13Q29 19 35 20V25C35 41 13 41 13 25Z"/><g stroke="#452b26" stroke-width="2.3" stroke-linecap="round" fill="none"><path d="M19 24v1m10-1v1M21 30q3 3 6 0"/><path stroke="#fff9ef" d="M8 25V20a16 16 0 1 1 32 0v5m0 1q0 9-10 9"/></g><path stroke="#77b39c" stroke-width="5" stroke-linecap="round" d="M9 22v6m30-6v6"/><circle cx="30" cy="35" r="2" fill="#fff"/></svg>';
box.querySelector('header').insertAdjacentHTML('afterbegin',portrait);
const launch=button('پشتیبانی',open,'ltg-launch');
launch.dir='rtl';
launch.insertAdjacentHTML('afterbegin',portrait);
launch.setAttribute('aria-controls','ltg');
launch.setAttribute('aria-expanded','false');
launch.setAttribute('aria-haspopup','dialog');
launch.setAttribute('aria-label','پشتیبانی، باز کردن راهنمای خرید لیتو');
document.body.append(launch,box);
})();
