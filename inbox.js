(()=>{
const cfg=window.ltgStaff,box=document.querySelector('#ltgi'),get=s=>box.querySelector(s),list=get('aside div'),log=get('section'),form=get('form'),input=get('textarea'),filter=get('input'),status=document.querySelector('#ltgi-status');
const el=(tag,text,cls='')=>{let e=document.createElement(tag);e.className=cls;e.textContent=text;return e};
const topics={chat:'گفت‌وگو',shop:'فروشگاه',item:'محصول',orders:'سفارش'},roles={user:'مشتری',bot:'دستیار',staff:'پشتیبانی لیتو',request:'درخواست پشتیبان',resume:'سیستم'};
const time=ts=>new Date(ts*1000).toLocaleString('fa-IR',{hour:'2-digit',minute:'2-digit',month:'numeric',day:'numeric',timeZone:'Asia/Tehran'});
let depth=80,rooms=100,more=false,pending=false,folder=0,latest=0,room='',seq=0,busy=false,cache=[],stamp='',draft={};
const manage=get('.manage'),folders=[...box.querySelectorAll('aside nav button')];
function clearRoom(){
 draft[room]=input.value;input.value='';room='';latest=0;stamp='';log.replaceChildren();form.hidden=true;manage.hidden=true;get('.resume').hidden=true;get('header strong').textContent='یک گفت‌وگو انتخاب کنید';box.classList.remove('opened');
}
folders.forEach((b,i)=>b.onclick=()=>{
 if(busy)return;clearRoom();rooms=100;more=false;folder=i;cache=[];list.replaceChildren();filter.value='';
 folders.forEach((v,j)=>v.setAttribute('aria-pressed',String(i===j)));sync()
});
manage.onclick=ev=>{
 const op=ev.target.dataset.op;if(!op||busy||!room||!latest)return;
 if(op==='erase'&&!confirm('همهٔ پیام‌های گفت‌وگوی '+room.slice(0,6)+' برای همیشه حذف بشه؟ این کار برگشت‌پذیر نیست.'))return;
 sync(op);
};
function draw(){
 const frag=document.createDocumentFragment();
 for(const x of cache){
 const name=topics[x.topic]+' · '+x.room.slice(0,6);
 if(![name,x.preview,x.question].join(' ').includes(filter.value.trim()))continue;
 const b=el('button','',x.room===room?'selected':'');b.append(el('strong',name+' · '+x.total+' پیام'),el('small',time(x.ts)),el('span',roles[x.sender]+' · '+x.preview));
 if(x.question&&x.sender!=='user')b.append(el('span','مشتری · '+x.question));if(['user','request'].includes(x.sender))b.classList.add('waiting');
 b.onclick=()=>{if(busy)return;draft[room]=input.value;room=x.room;depth=80;latest=0;manage.hidden=true;input.value=draft[room]||'';box.classList.add('opened');form.hidden=true;log.replaceChildren();stamp='';get('header strong').textContent=name;get('.resume').hidden=true;sync()};frag.append(b);
 }
 if(more){const b=el('button','گفت‌وگوهای بیشتر');b.onclick=()=>{rooms+=100;sync()};frag.append(b)}
 list.replaceChildren(frag.childNodes.length?frag:el('p','پیامی برای نمایش نیست.'));
}
async function sync(op='list'){
 if(busy)return;
 pending=true;const n=++seq;busy=op!=='list';input.readOnly=busy;get('form button').disabled=busy;
 try{
 const res=await fetch(cfg.url,{method:'POST',body:new URLSearchParams({action:'ltg_inbox',nonce:cfg.nonce,room,op,folder,latest,depth,rooms,body:op==='reply'?input.value.trim():''}),signal:AbortSignal.timeout(14000)});
 const j=await res.json();if(n!==seq)return;if(!j.success)throw Error();
 const d=j.data;more=d.more;
 if(room&&!d.messages.length){const old=room;clearRoom();if(op==='erase')delete draft[old]}
 if(op==='reply'){input.value='';draft[room]=''}
 if(JSON.stringify(cache)!==JSON.stringify(d.list)||!stamp){cache=d.list;draw()}
 status.textContent='';if(!room)return;
 const mark=room+'-'+d.messages[0]?.id+'-'+d.messages.at(-1)?.id;
 if(stamp!==mark){
 const h=log.scrollHeight,top=log.scrollTop,expanding=stamp&&Number(d.messages.at(-1)?.id)===latest;const bottom=!stamp||log.scrollHeight-log.scrollTop-log.clientHeight<70||op==='reply';
 stamp=mark;latest=Number(d.messages.at(-1)?.id||0);form.hidden=!latest||folder!==0;get('.resume').hidden=!d.manual||folder!==0;
 manage.hidden=!latest;
 for(const b of manage.querySelectorAll('button'))b.hidden=!([['archive','trash'],['restore','trash'],['restore','erase']][folder].includes(b.dataset.op));
 get('header strong').textContent=(d.title||topics[d.messages[0]?.topic]||'پایان گفتگو')+' · '+room.slice(0,6)+(d.manual?' · پاسخ دستی':' · دستیار فعال');
 log.replaceChildren(...d.messages.map(m=>{const e=el('article','',m.sender);e.append(el('small',roles[m.sender]+' · '+time(m.ts)),el('div',m.body));return e}));
 if(d.older){const b=el('button','پیام‌های قبلی');b.onclick=()=>{depth+=80;sync()};log.prepend(b)}
 if(expanding)log.scrollTop=top+log.scrollHeight-h;else if(bottom)log.scrollTop=log.scrollHeight;else log.scrollTop=top;
 }
 }catch{if(n===seq)status.textContent=op==='list'?'دریافت گفتگو ممکن نشد. ورود به پیشخوان را بررسی کنید.':'نتیجه ارسال مشخص نیست. قبل از تکرار، گفتگو را بررسی کنید.'}
 finally{if(n===seq){pending=false;busy=false;input.readOnly=false;get('form button').disabled=false}}
}
get('.back').onclick=()=>box.classList.remove('opened');
get('.resume').onclick=()=>sync('resume');filter.oninput=draw;
form.onsubmit=e=>{e.preventDefault();if(room&&input.value.trim())sync('reply')};
const purge=document.querySelector('#ltgi-clear');
if(purge)purge.onclick=async()=>{
 if(busy||!confirm(purge.textContent+'؟ گفتگوهایی که پیام تازه گرفته‌اند حفظ می‌شوند. این کار برگشت‌پذیر نیست.'))return;
 purge.disabled=true;busy=true;seq++;
 try{
 const res=await fetch(cfg.url,{method:'POST',body:new URLSearchParams({action:'ltg_inbox',op:'purge',nonce:cfg.nonce,cut:cfg.cut,permit:cfg.permit})});
 const data=await res.json();if(!data.success)throw Error();
 location.reload();
 }catch{status.textContent='برای بررسی نتیجهٔ حذف صفحه را دوباره باز کنید.';busy=false}
};
sync();setInterval(()=>{if(!pending&&!document.hidden)sync()},12000);
})();
