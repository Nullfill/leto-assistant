<?php
namespace LetoGuide;
defined('ABSPATH')||exit;
require_once __DIR__.'/telegram.php';
function table(){global $wpdb;return $wpdb->prefix.'ltg_messages';}
function setup_chat(){
 if(get_option('ltg_schema')==='4')return;
 global $wpdb;$t=table();
 require_once ABSPATH.'wp-admin/includes/upgrade.php';
 dbDelta("CREATE TABLE $t (
 id bigint unsigned NOT NULL AUTO_INCREMENT,
 room char(64) NOT NULL,
 ts bigint unsigned NOT NULL,
 sender varchar(12) NOT NULL,
 body text NOT NULL,
 topic varchar(12) NOT NULL,
 pid bigint unsigned NOT NULL,
 folder tinyint unsigned NOT NULL DEFAULT 0,
 tg_reply bigint unsigned DEFAULT NULL,
 UNIQUE KEY tg_reply (tg_reply),
 PRIMARY KEY  (id),
 KEY room_idx (room,id),
 KEY by_time (ts)
 ) ".$wpdb->get_charset_collate().";");
 if($wpdb->get_var("SHOW COLUMNS FROM $t LIKE 'tg_reply'")==='tg_reply')update_option('ltg_schema','4',false);
}
add_action('init',__NAMESPACE__.'\setup_chat');
add_action('ltg_daily_cleanup',static function(){
 global $wpdb;$t=table();$wpdb->query($wpdb->prepare("DELETE FROM $t WHERE ts<%d",time()-7*DAY_IN_SECONDS));
});
function room_id($token){
 if(!is_string($token)||!preg_match('/^[a-f0-9]{48}$/D',$token))return '';
 return hash_hmac('sha256',get_current_user_id().'|'.$token,wp_salt('auth'));
}
function incoming($k){return is_string($_POST[$k]??null)?sanitize_text_field(wp_unslash($_POST[$k])):'';}
function put_msg($room,$sender,$body,$topic,$pid){
 global $wpdb;
 if(!$room||!$wpdb->insert(table(),['room'=>$room,'ts'=>time(),'sender'=>$sender,'body'=>mb_substr($body,0,12000),'topic'=>$topic,'pid'=>$pid]))return 0;
 return (int)$wpdb->insert_id;
}
function history($room,$after=0,$limit=80){
 global $wpdb;$t=table();
 if($after)return $wpdb->get_results($wpdb->prepare("SELECT id,ts,sender,body,topic,pid FROM $t WHERE room=%s AND id>%d AND ts>=%d ORDER BY id ASC LIMIT %d",$room,$after,time()-604800,$limit),ARRAY_A);
 return array_reverse($wpdb->get_results($wpdb->prepare("SELECT id,ts,sender,body,topic,pid FROM $t WHERE room=%s AND id>%d AND ts>=%d ORDER BY id DESC LIMIT %d",$room,$after,time()-604800,$limit),ARRAY_A));
}
function manual($room){
 global $wpdb;$t=table();
 return $wpdb->get_var($wpdb->prepare("SELECT sender FROM $t WHERE room=%s AND sender IN ('staff','resume','request') AND ts>=%d ORDER BY id DESC LIMIT 1",$room,time()-604800));
}
function redact($v){
 $v=preg_replace('~https?://\S+|\S+@\S+|(?:\pN[\s().+\-]*){5,}~iu','[حذف شد]',$v);
 if(preg_match('/شماره|کد پستی|آدرس|ادرس|خیابان|کوچه|پلاک|نام من|اسمم|کارت بانکی|(?<!ق)رمز|شبا|تلگرام|تلفن|موبایل|کدملی|سفارش|مرسوله|پیگیری|رهگیری|وزن|سالمه|سالشه|دور سین|قدش|دخترم|پسرم|فرزندم|[۰-۹٠-٩0-9]{3}/u',$v))return '[پیام خصوصی]';
 return $v;
}
function say($payload){
 if(!ENDPOINT)return '';
 if(get_transient('ltg_say_pause'))return '';
 global $wpdb;$k='ltg_limit_'.gmdate('Ymd');add_option($k,0,'','no');
 delete_option('ltg_limit_'.gmdate('Ymd',time()-86400));
 if(!$wpdb->query($wpdb->prepare("UPDATE {$wpdb->options} SET option_value=option_value+1 WHERE option_name=%s AND option_value+0<150",$k)))return '';
 try{
 $body=wp_json_encode(['time'=>time(),'dialog'=>$payload],JSON_UNESCAPED_UNICODE);
 if(strlen($body)>9000)return '';
 $sig=base64_encode(sodium_crypto_sign_detached($body,sodium_crypto_sign_secretkey(keys())));
 $res=wp_remote_post(ENDPOINT,['timeout'=>10,'redirection'=>0,'headers'=>['Content-Type'=>'application/json','X-Leto-Signature'=>$sig],'body'=>$body]);
 $s=json_decode(wp_remote_retrieve_body($res),true)['text']??'';
 if(is_string($s)&&$s!==''&&!preg_match('~https?://|www\.|@\w|[۰-۹٠-٩0-9]{7}|<[^>]+>~u',$s))return sanitize_textarea_field($s);
 }catch(\Throwable $e){}
 set_transient('ltg_say_pause',1,30);return '';
}
require_once __DIR__.'/dialogue.php';
require_once __DIR__.'/sizing.php';
function transcript($d){
 $lines=[$d['text']??''];
 if(!empty($d['name']))$lines[]=$d['name'];
 foreach($d['items']??[] as $item)$lines[]=$item['name'].' · '.($item['price']??'');
 if(in_array($d['action'],['fit','inventory'],true)){
 foreach($d['chart']['rows']??[] as $row){
 $line=['سایز '.$row['size']];
 foreach($row['values'] as $i=>$v)$line[]=($d['chart']['cols'][$i]??'').' '.$v;
 $lines[]=implode(' · ',$line);
 }
 foreach($d['stock']??[] as $v)$lines[]='موجود · '.implode(' · ',array_filter([$v['color'],$v['size'],$v['other'],$v['price']]));
 if(empty($d['stock']))$lines[]='فاقد گزینهٔ موجود';
 }
 if($d['action']==='help')$lines[]='تماس با لیتو';
 return implode("\n",$lines);
}
function local_question($q){
 $v=preg_replace('~https?://\S+|\S+@\S+|(?:\pN[\s().+\-]*){3,}~iu',' […] ',$q);
 if(preg_match('/آدرس|ادرس|خیابان|کوچه|پلاک|نام من|اسمم|کارت بانکی|(?<!ق)رمز|شبا|کد ملی|کدملی|وزن|قدش|دور سین|سالمه|سالشه|دخترم|پسرم|فرزندم/u',$v))return '[پیام خصوصی]';
 return trim($v);
}
function photo_help($q){
 $v=norm($q);
 $photo=preg_match('/عکس|تصویر|اسکرین|فایل|پیوست|فوتو/u',$v);
 $send=preg_match('/بفرست(?:م|یم)|بفرستونم|ارسال (?:کنم|کنیم|نمیشه|نمی شه)|آپلود|اپلود|ضمیمه|پیوست|فرستادن|می فرستم|میفرستم/u',$v);
 $color=preg_match('/رنگ|بنفش|یاسی|سفید|مشکی|سبز|قرمز|آبی|صورتی|کرم/u',$v);
 $identify=$color&&preg_match('/کدوم(?:ش|ه| یکی| رنگ| عکس| تصویر)|کدام (?:عکس|تصویر|رنگ)|چه رنگیه|چ رنگیه|تشخیص/u',$v);
 if($send&&($photo||($color&&preg_match('/برات|واست|کدوم رنگ/u',$v)))) {
  $text='اینجا فعلاً فقط می‌تونین متن بفرستین و امکان پیوست عکس نیست.';
  if(!$color)return $text.' برای هماهنگی ارسال عکس، «پشتیبان انسانی» رو بزنین و بگین عکس مربوط به چیه.';
 }elseif($identify&&!preg_match('/موجود|دارین|دارید|قیمت/u',$v)&&($photo||preg_match('/کدومشه|کدومه|کدوم یکیه|تشخیص/u',$v))) {
  $text='از روی اسم رنگ به‌تنهایی نمی‌تونم با اطمینان بگم کدوم عکسه.';
 }else return '';
 return $text.' برای تشخیص رنگ، «پشتیبان انسانی» رو بزنین و شمارهٔ عکس رو از اول گالری محصول همراه با اسم رنگ بنویسین. مثلاً «عکس دوم همین مدل چه رنگیه؟»';
}
function talk($q,$id,$mode,$room,$topic){
 $safe=redact($q);
 if($topic==='orders'&&$mode==='chat'&&!preg_match('/اپراتور|پشتیبان|مدیر/u',$q)&&!in_array(manual($room),['staff','request'],true))$mode='orders';
 $recent=history($room,0,10);
 $order=$mode==='orders'||parcel_question($q);
 $pid=!$order&&$id&&product($id)?$id:0;
 $mid=put_msg($room,'user',local_question($q),$topic,$pid);
 if(!$mid)return ['action'=>'message','text'=>'پیام ذخیره نشد. لطفاً دوباره تلاش کنید.'];
 $base=['mid'=>$mid,'action'=>'message','source'=>'local'];
 $request=$mode==='human'||preg_match('/اپراتور|پشتیبان انسانی|با مدیر|کارشناس انسانی|با (?:یه |یک )?(?:انسان|آدم واقعی)|^پشتیبان(?:ی)?(?: میخوام| می‌خوام)?$/u',$q);
 $human=in_array(manual($room),['staff','request'],true);
 if($request||$human){
 $start=tg_session($room);
 $base['manual']=true;
 $base['text']='پیامتون در صندوق پشتیبانی ثبت شد. پاسخ رو در همین گفت‌وگو می‌بینید.';
 if($request&&!$start){
 $base['text']='درخواستتون ثبت شد 🌷 پیامتون رو همین‌جا بنویسین تا پشتیبان لیتو جواب بده. لطفاً رمز یا اطلاعات بانکی نفرستین.';
 $start=$base['aid']=put_msg($room,'request',$base['text'],$topic,$pid);
 if(!$start)return ['action'=>'message','mid'=>$mid,'manual'=>false,'text'=>'درخواست ثبت نشد. دوباره امتحان کنید.'];
 }
 if($start){
 $message=$mode==='human'?'درخواست ارتباط با پشتیبان':$q;
 if(preg_match('/(?<!ق)رمز|شماره کارت|کد تایید|کد تأیید|کد ملی|شبا|(?:\pN[ -]*){12,}/u',$message))$message='[اطلاعات حساس حذف شد]';
 if(!tg_notify($room,$start,$mid,$pid,$message))$base['text']='پیام در صندوق سایت ثبت شد، ولی اعلان تلگرام تأیید نشد. ممکنه پاسخ کمی طول بکشه.';
 }
 return $base;
 }
 $prev=context_turns($recent,$pid);
 if($mode==='chat'&&!$order){
  $reply=function($text,$offer=false)use($base,$room,$topic,$pid){
   if(in_array(manual($room),['staff','request'],true))return $base+['manual'=>true,'text'=>'پیام به پشتیبانی رسید.'];
   return $base+['text'=>$text,'offer_human'=>$offer,'aid'=>put_msg($room,'bot',$text,$topic,$pid)];
  };
  if(preg_match('/رباتی|ربات هستی|آدمی یا|انسانی یا|هوش مصنوعی|واقعی هستی|کی هستی/u',$q))return $reply('من لیلی‌ام، دستیار هوشمند لیتو. اگه دوست دارین با یکی از بچه‌های فروشگاه حرف بزنین، از همین‌جا می‌تونین وصل بشین.',true);
  if($hint=photo_help($q)){
   $color=color_words($q,['بنفش','صورتی','کرم','یاسی','آبی','سبز','قرمز','مشکی','سفید'])[0]??'';
   $intro=str_contains($hint,'پیوست عکس')?'اینجا امکان پیوست عکس نیست، برای همین عکستون نمی‌ره.':'نمی‌خوام رنگ رو از روی اسمش حدس بزنم.';
   $next=str_contains($hint,'گالری')?'روی «پشتیبان انسانی» بزنین و بگین عکس چندم رو از اول گالری می‌بینین'.($color?" تا بررسی کنن همون $color هست یا نه.":' تا رنگش رو براتون چک کنن.'):'برای هماهنگی ارسال عکس، «پشتیبان انسانی» رو بزنین.';
   return $reply($intro.' '.$next,true);
  }
  $v=norm($q);
  $repair=preg_match('/منظورم این نبود|متوجه نشدی|نفهمیدی|اشتباه گفتی|جوابمو ندادی|ربطی نداشت|چرا تکرار/u',$v);
  $advice=preg_match('/به نظرت|نظرت چیه|قشنگ تر|قشنگتر|شیک تر|دودل|دو دل|موندم بین|بین .*موندم|ست کنم|خوشگل تر|کدومو بگیرم|می ترسم|میترسم|نگرانم|گیج شدم|ناامید|ناراحتم/u',$v);
  $occasion=preg_match('/روزمره|مهمونی|مهمانی|عروسی|تولد|مدرسه|مهدکودک|مهد کودک|مجلسی/u',$v);
  $prior='';
  foreach(array_reverse($prev) as [$actor,$turn])if($actor==='user'){$prior=$turn;break;}
  if($occasion&&$prior&&preg_match('/رنگ|موندم|به نظرت|دودل|ست کنم|قشنگ/u',$prior))$advice=true;
  if(($repair||$advice)&&!preg_match('/تعویض|مرجوع|تلفن|تماس|پشتیبان|موجود|دارین|دارید|قیمت/u',$q)){
   $facts=['action'=>'advice','task'=>'نظر سلیقه‌ای با دلیل کوتاه بده یا سوءتفاهم را بر اساس پیام قبلی برطرف کن. عکس را نمی‌بینی. درباره قیمت، موجودی، اندازه و سیاست فروشگاه ادعا نکن.'];
   if($pid)$facts['product']=product($pid)->get_name();
   $fallback=$repair?'ببخشین، بد برداشت کردم. کدوم قسمت سؤال‌تون رو جا انداختم؟':(preg_match('/تنگ|گشاد|کوچیک|کوچک|بزرگ|سایز/u',$v)?'حدس زدن سایز از روی سن سخته. پهنای یه لباس مشابه که الان خوب اندازه‌ست، از زیر بغل تا زیر بغل چقدره؟':'بیشتر برای استفادهٔ روزمره می‌خواین یا یه مناسبت خاص؟');
   $palette=color_words($v.($occasion?' '.$prior:''),['کرم','طوسی','مشکی','سفید','بنفش','آبی','سبز','صورتی','قرمز','یاسی','زرد','نارنجی','سرخابی']);
   $neutral=array_values(array_intersect($palette,['کرم','طوسی','سفید','مشکی']));
   $bright=array_values(array_diff($palette,$neutral));
   if(!$repair&&count($palette)===2&&$neutral&&$bright){
    $soft=$neutral[0];$pop=$bright[0];
    $fallback=$occasion?(preg_match('/روزمره|مدرسه|مهد/u',$v)?"برای هر روز من $soft رو انتخاب می‌کنم، چون با رنگ‌های بیشتری جور درمیاد.":"برای این مناسبت به نظرم $pop قشنگ‌تره، مخصوصاً اگه بقیهٔ لباس‌ها ساده باشن."):"اگه می‌خواین راحت با بقیهٔ لباس‌هاش ست بشه، من $soft رو پیشنهاد می‌کنم. $pop بیشتر به چشم میاد.";
   }
   $line=conversational($q,$prev,$facts,$fallback);
   return $reply(preg_match('/موجود|نداریم|داریم|تومان|تومن|[۰-۹0-9]|تو عکس|در عکس/u',$line)?$fallback:$line);
  }
 }
 if(preg_match('/سبد/u',$q)&&preg_match('/اضافه|بذار|بزار|افزودن/u',$q)){
 $base['text']='من امکان تغییر سبد رو ندارم. مدل رو باز کنین، رنگ و سایز موجود رو انتخاب کنین و «افزودن به سبد خرید» رو بزنین.';
 $base['aid']=put_msg($room,'bot',$base['text'],$topic,$pid);return $base;
 }
 $action=$order?'orders':$mode;
 if($action==='chat'){
 if(preg_match('/^(سلام|درود|مرسی|ممنون|وقت بخیر|سلام وقت بخیر)[!؟. ،]*$/u',$q))$action='welcome';
 elseif(preg_match('/مرجوع|تعویض|پشتیبان|تماس|تلفن/u',$q))$action='help';
 elseif(preg_match('/چی دار|چه مدل|دنبال|نشون بده|جستجو| یا /u',$q)||($pid&&preg_match('/کاپشن|هودی|پافر|شلوار|سویشرت|بلوز|پیراهن|بافت|دورس|کلاه|شال/u',$q,$match)&&mb_strpos(product($pid)->get_name(),$match[0])===false))$action='search';
 elseif($pid&&preg_match('/قد|پهنا|اندازه|میخوره|پوشه|راهنمای سایز|انتخاب سایز/u',$q))$action='fit';
 elseif($pid)$action='inventory';
 else $action='search';
 }
 [$size,$age]=size_intent($q);
 $sizing=$mode==='chat'&&in_array($action,['search','inventory','fit'],true)&&($age||$size!=='');
 $model=preg_match('/کاپشن|شلوار|بلوز|هودی|بافت|دورس|پافر|پیراهن|کلاه|شال|سویشرت|بوفالو|دامن|جلیقه|تیشرت|سارافون|مانتو|ژاکت|کت تک|(?<!\pL)ست\b/u',norm($q));
 if($model&&$pid&&preg_match('/بوفالو/u',$q)&&mb_strpos(product($pid)->get_name(),'بوفالو')===false)$action='search';
 if($sizing&&!$model&&!$pid){
  foreach(array_reverse($recent) as $last){
   if($last['sender']!=='bot')continue;
   if($last['pid']&&product($last['pid'])){$pid=(int)$last['pid'];$action='fit';}
   break;
  }
 }
 $d=$action==='welcome'?['action'=>'welcome']:answer($q,$pid,$action);
 if($mode==='chat'&&$d['action']==='inventory'&&!$age&&($choice=chosen_variant($q,$d,$recent,(int)$pid,$size)))return $reply($choice);
 if($d['action']==='search'){
  $pid=0;
  if($size!==''&&count($d['items'])>1){
   $eligible=[];
   foreach($d['items'] as $item){
    if(!($p=matched_item($item)))continue;
    foreach(inventory($p) as $v)if(sizekey($v['size'])===sizekey($size)){
     $item['price']=$v['price'];$eligible[]=$item;break;
    }
   }
   $d['items']=$eligible;
   $d['text']=$eligible?"این مدل‌ها سایز $size موجود دارن. رنگ رو در صفحهٔ محصول انتخاب کنین.":"بین نتایج فعلی سایز $size موجود پیدا نکردم. اسم مدل خاصی مدنظرتونه؟";
   $d['source']='local';$d['mid']=$mid;$d['aid']=put_msg($room,'bot',transcript($d),$topic,0);return $d;
  }
  if(count($d['items'])===1&&($match=matched_item($d['items'][0])))$pid=$match->get_id();
 }
 if($sizing&&($age||!preg_match('/رنگ|قرمز|سبز|قهوه|کرم|مشکی|سفید|آبی|قیمت/u',$q))){
  if($pid&&($match=product($pid))){
   $d=sizing_answer($match,$size,$age);
  }else{
   $d['text']=empty($d['items'])?'اسم دقیق مدل رو می‌گین تا موجودی و جدول سایزش رو بررسی کنم؟':'اندازه‌ها بین مدل‌ها فرق دارن. مدل موردنظرتون رو باز کنین تا جدول و موجودی همون رو بررسی کنم.';
   $d['source']='local';
  }
  if(in_array(manual($room),['staff','request'],true))return $base+['manual'=>true,'text'=>'پیام به پشتیبانی رسید.'];
  $d['mid']=$mid;$d['aid']=put_msg($room,'bot',transcript($d),$topic,$pid);
  return $d;
 }
 $d['mid']=$mid;$a=$d['action'];$facts=['action'=>$a];
 $fallback='سلام، به لیتو خوش اومدین 🌷 چطور می‌تونم کمکتون کنم؟';
 if($a==='orders'){$d['aid']=put_msg($room,'bot','راهنمای پیگیری سفارش در حساب مشتری',$topic,0);return $d;}
 if($a==='welcome'&&preg_match('/مرسی|ممنون/u',$q))$fallback='خواهش می‌کنم، خوشحالم که تونستم کمکتون کنم 🌷';
 if($a==='help')$fallback='برای مشاوره، تعویض یا پیگیری خرید مهمان با پشتیبانی لیتو تماس بگیرید.';
 if($a==='search'){
 $facts['items']=array_column($d['items'],'name');
 $fallback=$d['items']?'برای '.implode(' و ',$d['found']).' این مدل‌ها رو پیدا کردم.':'با این عبارت نتیجهٔ دقیقی پیدا نکردم. اسم کوتاه‌تر مدل رو می‌گین؟';
 if($d['items']&&$d['unverified'])$fallback.=' برای '.implode(' و ',$d['unverified']).' نتیجهٔ دقیقی پیدا نکردم.';
 }
 if(isset($d['stock'])){
 $facts['product']=$d['name'];$facts['stock']=array_slice($d['stock'],0,24);
 $facts['partial']=count($d['stock'])>24;
 $facts['chart']=$d['chart'];
 $fallback=$a==='fit'?'بیاین با یه لباس هم‌مدل که الان اندازه‌ست مقایسه کنیم.':($d['stock']?'گزینه‌های موجود · '.implode('، ',array_map(static function($x){return $x['color'].' '.$x['size'];},array_slice($d['stock'],0,12))):'فعلاً این مدل موجود نیست.');
 }
 $text='';
 if($topic!=='orders'&&$mode==='chat'&&$safe===$q&&$a!=='help'){
  if($a==='welcome'){
   $thanks=preg_match('/مرسی|ممنون/u',$q);
   $fallback=$thanks?'خواهش می‌کنم 🌷':($pid?'سلام، خوش اومدین! دربارهٔ همین مدل سؤالی دارین؟':'سلام، خوش اومدین! چه لباسی مدنظرتونه؟');
   $facts['task']=$thanks?'فقط کوتاه جواب تشکر را بده.':'خوشامد کوتاه بدون تکرار معرفی.';
  }
  if($a==='search')$facts['task']=$d['items']?'نتیجه‌ها پایین پیام هستند. برای انتخاب بین آن‌ها یک سؤال مرتبط بپرس.':'برای دقیق‌تر شدن جست‌وجو یک نکته مشخص بپرس، ناموجود اعلام نکن.';
  $text=conversational($q,$prev,$facts,'');
  if(in_array($a,['search','welcome'],true)&&preg_match('/ناموجود|ندار|موجود|تومان|تومن|[۰-۹0-9]/u',$text))$text='';
 }
 if(in_array(manual($room),['staff','request'],true))return $base+['manual'=>true,'text'=>'پیام به پشتیبانی رسید.'];
 if($text&&$a==='inventory'&&!preg_match('/موجود|دارین|دارید|قیمت|چند|رنگ|سایز|[xX]L|سبز|قهوه|مشکی|کرم|قرمز|آبی|سفید/u',$q))$d['action']='message';
 if($text&&$a==='search'&&!$d['items']){if(preg_match('/ناموجود|ندار|موجود|نیست|تمام شد/u',$text))$text='';else $d['action']='message';}
 $d['text']=$text?:$fallback;$d['source']=$text?'cloudflare':'local';
 $d['aid']=put_msg($room,'bot',transcript($d),$topic,$pid);
 return $d;
}
function move_chat($room,$op,$latest,$folder){
 global $wpdb;$t=table();
 if(!$room||!$latest||!preg_match('/^[a-f0-9]{64}$/D',$room))return false;
 $dest=['restore'=>0,'archive'=>1,'trash'=>2];
 if($op==='erase'&&$folder===2){
 // Delete only the reviewed history, never a later incoming message.
 return (bool)$wpdb->query($wpdb->prepare("DELETE FROM $t WHERE room=%s AND id<=%d AND EXISTS(SELECT 1 FROM (SELECT id,folder FROM $t WHERE room=%s ORDER BY id DESC LIMIT 1) recent WHERE recent.id=%d AND recent.folder=2)",$room,$latest,$room,$latest));
 }
 if(!isset($dest[$op])||$folder===$dest[$op])return false;
 return (bool)$wpdb->query($wpdb->prepare("UPDATE $t a LEFT JOIN $t b ON b.room=a.room AND b.id>a.id SET a.folder=%d WHERE a.room=%s AND a.id=%d AND a.folder=%d AND b.id IS NULL",$dest[$op],$room,$latest,$folder));
}
function inbox_api(){
 nocache_headers();
 $op=incoming('op');global $wpdb;$t=table();
 if($op==='poll'){
 if(is_user_logged_in())check_ajax_referer('leto_guide','nonce');
 $room=room_id(incoming('thread'));if(!$room)wp_send_json_error(null,400);
 tg_sync($room);
 wp_send_json_success(history($room,absint(incoming('after'))));
 }
 if(!current_user_can('manage_options'))wp_send_json_error(null,403);
 check_ajax_referer('ltg_staff','nonce');
 if($op==='purge'){
 $cut=absint(incoming('cut'));
 if(!$cut||!wp_verify_nonce(incoming('permit'),'ltg_clear_'.$cut))wp_send_json_error(null,403);
 $deleted=$wpdb->query($wpdb->prepare("DELETE a FROM $t a LEFT JOIN $t newer ON newer.room=a.room AND newer.id>%d WHERE a.id<=%d AND newer.id IS NULL",$cut,$cut));
 if($deleted===false)wp_send_json_error(null,500);
 wp_send_json_success(['deleted'=>$deleted]);
 }
 $room=incoming('room');
 if($room&&!preg_match('/^[a-f0-9]{64}$/D',$room))wp_send_json_error(null,400);
 $folder=absint(incoming('folder'));if($folder>2)wp_send_json_error(null,400);
 if(in_array($op,['archive','restore','trash','erase'],true)){
 if(!move_chat($room,$op,absint(incoming('latest')),$folder))wp_send_json_error(null,409);
 $room='';
 }
 if(in_array($op,['reply','resume'],true)){
 $last=history($room,0,1)[0]??null;
 $body=$op==='resume'?'راهنمای هوشمند دوباره فعاله.':incoming('body');
 if(!$last||!$body||mb_strlen($body)>900)wp_send_json_error(null,400);
 if(!put_msg($room,$op==='resume'?'resume':'staff',$body,$last['topic'],$last['pid']))wp_send_json_error(null,500);
 }
 $rooms=min(5000,max(100,absint(incoming('rooms'))));
 $depth=min(5000,max(80,absint(incoming('depth'))));
 if($room&&$folder!==(int)$wpdb->get_var($wpdb->prepare("SELECT folder FROM $t WHERE room=%s ORDER BY id DESC LIMIT 1",$room)))$room='';
 if($room&&!$folder)tg_sync($room);
 $list=$wpdb->get_results($wpdb->prepare("SELECT m.id,m.room,m.ts,m.topic,m.sender,LEFT(m.body,86) AS preview,x.total,LEFT(u.body,100) AS question FROM $t m JOIN (SELECT MAX(id) lastid,COUNT(*) total,MAX(IF(sender='user',id,NULL)) uid FROM $t WHERE ts>=%d GROUP BY room) x ON m.id=x.lastid LEFT JOIN $t u ON u.id=x.uid WHERE m.folder=%d ORDER BY m.id DESC LIMIT %d",time()-604800,$folder,$rooms+1),ARRAY_A);
 $more=count($list)>$rooms;if($more)array_pop($list);
 $msgs=$room?history($room,0,$depth+1):[];
 $older=count($msgs)>$depth;if($older)array_shift($msgs);
 $id=$msgs?end($msgs)['pid']:0;
 wp_send_json_success(['more'=>$more&&$rooms<5000,'older'=>$older&&$depth<5000,'list'=>$list,'messages'=>$msgs,'title'=>$id&&product($id)?get_the_title($id):'','manual'=>$room&&in_array(manual($room),['staff','request'],true)]);
}
add_action('wp_ajax_ltg_inbox',__NAMESPACE__.'\inbox_api');
add_action('wp_ajax_nopriv_ltg_inbox',__NAMESPACE__.'\inbox_api');
function inbox_page(){
 if(!current_user_can('manage_options'))return;
 wp_enqueue_style('ltg-inbox',plugins_url('inbox.css',__FILE__),[],'1.6.1');
 wp_enqueue_script('ltg-inbox',plugins_url('inbox.js',__FILE__),[],'1.6.1',true);
 global $wpdb;$t=table();
 $snapshot=$wpdb->get_row("SELECT MAX(id) cut,COUNT(*) total,COUNT(DISTINCT room) rooms FROM $t");
 wp_localize_script('ltg-inbox','ltgStaff',['cut'=>$snapshot->cut,'permit'=>wp_create_nonce('ltg_clear_'.$snapshot->cut),'nonce'=>wp_create_nonce('ltg_staff'),'url'=>admin_url('admin-ajax.php')]);
 echo '<div class="wrap"><h1>گفت‌وگوهای لیتو</h1><div id="ltgi" dir="rtl"><aside><strong>صندوق پشتیبانی</strong><nav aria-label="پوشه‌ها"><button aria-pressed="true">صندوق</button><button aria-pressed="false">آرشیو</button><button aria-pressed="false">زباله‌دان</button></nav><input type="search"  aria-label="جست‌وجو در فهرست" placeholder="جست‌وجو در آخرین پیام‌ها"><div></div></aside><main><header><button type="button" class="back">فهرست</button><strong>یک گفت‌وگو انتخاب کنید</strong><button type="button" class="resume" hidden>فعال کردن دستیار</button></header><nav class="manage" hidden><button data-op="archive">آرشیو</button><button data-op="restore">بازگردانی</button><button data-op="trash">حذف</button><button data-op="erase">حذف دائمی</button></nav><section role="log"></section><form hidden><textarea rows="2" maxlength="900" required placeholder="پاسخ شما با نام پشتیبانی لیتو ارسال می‌شود"></textarea><button>ارسال</button></form></main></div><p id="ltgi-status" role="status"></p><p>نگهداری ۷ روزه در همهٔ پوشه‌ها. پیام جدید، چت را به صندوق برمی‌گرداند. با ارسال پاسخ، دستیار این گفتگو تا فعال‌سازی دوباره مکث می‌کند. پاسخ در همان تب مشتری قابل مشاهده است.</p></div>';
 if($snapshot->cut)echo '<button class="button" id="ltgi-clear">پاک کردن دائمی '.(int)$snapshot->total.' پیام از '.(int)$snapshot->rooms.' گفتگو در همهٔ پوشه‌ها تا شناسهٔ '.(int)$snapshot->cut.'</button>';
}
