<?php
namespace LetoGuide;
defined('ABSPATH')||exit;
const POST_SLOTS=['ltg_post_a','ltg_post_b','ltg_post_c','ltg_post_d'];
function parcel_code($raw){
 $s=strtoupper(norm($raw));
 if(preg_match('/(?<![A-Z0-9])([A-Z]{2}\d{9}[A-Z]{2}|\d{24}|\d{14}|\d{13})(?![A-Z0-9])/D',$s,$m))return $m[1];
 if(preg_match('/^(?:مرسوله|بارکد|کد رهگیری)?\s*([\d ]+)$/u',$s,$m)){
 $s=str_replace(' ','',$m[1]);if(in_array(strlen($s),[13,14,24],true))return $s;
 }
 return '';
}
function post_text($node){
 return $node?trim(preg_replace('/\s+/u',' ',sanitize_text_field($node->textContent))):'';
}
// RoshdSanj's barcode binding, bounded parsing and legacy event layout.
// New portal marks a latest event in every group, only read the selected group.
function latest_post($html,$code){
 if(!class_exists('DOMDocument')||!$code||strlen($html)>524288||!preg_match('/(?<![a-z0-9])'.preg_quote($code,'/').'(?![a-z0-9])/i',$html))return '';
 $doc=new \DOMDocument();
 if(!@$doc->loadHTML('<?xml encoding="UTF-8">'.$html,LIBXML_NONET|LIBXML_NOERROR|LIBXML_NOWARNING))return '';
 $xp=new \DOMXPath($doc);
 $cls=static function($v){return "contains(concat(' ',normalize-space(@class),' '),' $v ')";};
 $radio=$xp->query("//input[@checked and starts-with(@id,'step-radio-')]");
 if($radio->length===1&&preg_match('/^step-radio-(\d)$/D',$radio->item(0)->getAttribute('id'),$m)){
 $nodes=$xp->query("//*[@data-step-detail='".$m[1]."']//*[".$cls('event-item')." and .//*[".$cls('latest')."]]");
 if($nodes->length!==1)return '';
 $row=$nodes->item(0);
 $title=post_text($xp->query(".//*[".$cls('event-title')."]",$row)->item(0));
 $meta=$xp->query(".//*[".$cls('event-meta')."]/span",$row);
 $date=post_text($meta->item(0));$place=post_text($meta->item(1));
 }else{
 $rows=$xp->query("//*[".$cls('newrowdata')."]");if(!$rows->length||$rows->length>100)return '';
 $max=-1;
 foreach($rows as $row){
 $cells=$xp->query(".//*[".$cls('newtddata')."]",$row);
 $seq=norm(post_text($cells->item(0)));
 if($cells->length<4||!ctype_digit($seq)||(int)$seq<=$max)continue;
 $max=(int)$seq;$title=post_text($cells->item(1));$place=post_text($cells->item(2));$date=post_text($cells->item(3));
 }
 }
 if(empty($title)||empty($date)||!preg_match('/\pN/u',$date))return '';
 $title=preg_replace('/\s*\((?:مشاهده|اطلاعات نامه|جزئیات).*$/u','',$title);
 $raw=$title.' '.$place.' '.$date;
 if(mb_strlen($raw)>520||preg_match('/(?:\pN[\- ]*){9,}|شماره تماس|نشانی گیرنده|نام گیرنده|کد ملی/u',$raw))return '';
 return postal_story($title,$place,$date);
}
function postal_story($title,$place,$date){
 $clean=static function($s){return trim(strtr($s,['ي'=>'ی','ك'=>'ک','‌'=>' '])," .");};
 $city=static function($s)use($clean){
 $bits=preg_split('/[،,]/u',$clean($s));
 $v=trim($bits[1]??$bits[0]);return preg_match('/^[آ-یء ]{2,32}$/u',$v)?$v:'';
 };
 $t=$clean($title);$from=$city($place);
 $at=$from?" در $from":'';
 $head='آخرین خبر از بسته‌تون';$body=$t.($from?" (ثبت در $from)":'');
 if(preg_match('/عدم توزیع|عدم حضور|تحویل نشد|توزیع نشد|ناموفق|مراجعه و عدم|عدم تحویل/u',$t)){
 $head='تحویل انجام نشده';$body="پست$at گزارش داده که تحویل بسته‌تون انجام نشده. جزئیات رو می‌تونین در سایت پست ببینین.";
 }elseif(preg_match('/برگشت|عودت|مرجوع/u',$t)){
 $head='گزارش برگشت بسته';$body="آخرین پیام پست$at دربارهٔ برگشت بسته‌تونه. برای پیگیری با پشتیبانی لیتو در تماس باشین.";
 }elseif(preg_match('/^(?:مرسوله )?(?:به )?گیرنده(?: محترم)? تحویل (?:شد|گردید|داده شد)$|^مرسوله تحویل گیرنده (?:شد|گردید)$/u',$t)){
 $head='تحویل به گیرنده';$body="پست تحویل بسته‌تون به گیرنده رو$at ثبت کرده.";
 }elseif(preg_match('/(?:^| )به (?:منطقه پستی )?(.+?) رهسپار شد$|^ارسال به (.+)$/u',$t,$m)&&($to=$city($m[1]?:$m[2]))){
 $head="در مسیر $to";$origin=$from&&$from!==$to?" از $from":'';
 $body="بسته‌تون$origin به سمت $to فرستاده شده. هنوز خبر رسیدنش به مقصد توی این گزارش نیست.";
 }elseif(preg_match('/تحویل (?:به )?(?:نامه رسان|موزع)|به (?:نامه رسان|موزع) تحویل|خروج برای توزیع/u',$t)){
 $head='در مرحلهٔ توزیع';$body="طبق گزارش پست، بسته‌تون$at وارد مرحلهٔ توزیع شده. هنوز تحویل به گیرنده ثبت نشده.";
 }elseif(preg_match('/^آماده سازی مرسوله جهت ارسال به (.+)$/u',$t,$m)&&($to=$city($m[1]))){
 $head='آماده‌سازی برای ارسال';$body="پست$at داره بسته‌تون رو برای ارسال به $to آماده می‌کنه. هنوز حرکت بسته ثبت نشده.";
 }elseif(preg_match('/وارد .* شد|ورود به|به .* رسید$/u',$t)){
 $head='ورود به مرکز پستی';$body="ورود بسته‌تون به مرکز پستی$at ثبت شده.";
 }elseif(preg_match('/^قبول|^پذیرش|مرسوله .*پذیرش شد/u',$t)){
 $head='پست بسته رو تحویل گرفته';$body="پذیرش بسته‌تون$at ثبت شده.";
 }elseif(preg_match('/تجزیه و مبادله شد|تفکیک شد|در حال تفکیک/u',$t)){
 $head='تفکیک در مرکز پستی';$body="آخرین مرحله‌ای که برای بسته‌تون$at ثبت شده، تفکیک برای مسیر بعدیه.";
 }
 $when=preg_replace('/\s*-\s*(\d{1,2}:\d{2})/u','، ساعت $1',$date);
 return $head."\n".$body."\nآخرین ثبت پست · ".strtr($when,array_combine(range(0,9),preg_split('//u','۰۱۲۳۴۵۶۷۸۹',-1,PREG_SPLIT_NO_EMPTY)));
}

// WordPress opens a new connection per HTTP request. Keep a single TLS
// connection and an in-memory cookie jar until this image has been answered.
function postal_http($ch,$path,$form=null){
 $body='';$headers=['Cache-Control: no-cache'];
 if($form!==null){
  $headers[]='X-Requested-With: XMLHttpRequest';
  $headers[]='RequestVerificationToken: '.$form['__RequestVerificationToken'];
  $headers[]='Origin: https://tracking.post.ir';
 }
 curl_setopt_array($ch,[
  CURLOPT_URL=>'https://tracking.post.ir/'.$path,CURLOPT_HTTPHEADER=>$headers,
  CURLOPT_REFERER=>'https://tracking.post.ir/',CURLOPT_USERAGENT=>'LetoGuide/'.VERSION,
  CURLOPT_HTTP_VERSION=>CURL_HTTP_VERSION_1_1,CURLOPT_FOLLOWLOCATION=>false,
  CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,
  CURLOPT_CAINFO=>ABSPATH.WPINC.'/certificates/ca-bundle.crt',
  CURLOPT_CONNECTTIMEOUT=>4,CURLOPT_TIMEOUT=>8,
  CURLOPT_WRITEFUNCTION=>static function($ch,$chunk)use(&$body){
   if(strlen($body)+strlen($chunk)>524288)return 0;
   $body.=$chunk;return strlen($chunk);
  }
 ]);
 if($form!==null)curl_setopt($ch,CURLOPT_POSTFIELDS,http_build_query($form));
 if(!curl_exec($ch))throw new \RuntimeException('post');
 $status=curl_getinfo($ch,CURLINFO_HTTP_CODE);
 if($status===400&&$form!==null&&strpos(json_decode($body,true)['message']??'','کد امنیتی')!==false)
  throw new \UnexpectedValueException('captcha');
 if($status!==200)throw new \RuntimeException('post');
 return $body;
}
function postal_session($ch){
 curl_setopt($ch,CURLOPT_COOKIEFILE,'');
 $html=postal_http($ch,'');
 if(!preg_match('/<input[^>]*name="__RequestVerificationToken"[^>]*value="([a-zA-Z0-9_\-]{16,512})"/i',$html,$match))throw new \RuntimeException('form');
 $img=postal_http($ch,'Site/CaptchaImage?v='.bin2hex(random_bytes(6)));
 $mime=explode(';',(string)curl_getinfo($ch,CURLINFO_CONTENT_TYPE))[0];
 if(!in_array($mime,['image/png','image/jpeg','image/svg+xml'],true)||!$img||strlen($img)>96000)throw new \RuntimeException('image');
 return [$match[1],'data:'.$mime.';base64,'.base64_encode($img)];
}
function postal_check($ch,$token,$code,$digits){
 $html=postal_http($ch,'New',['__RequestVerificationToken'=>$token,'ParcelCode'=>$code,'Captcha'=>$digits]);
 return latest_post($html,$code);
}

// Only the image and the customer's single answer cross requests. No postal
// cookie or tracking number is written to the mailbox. Direct reads avoid
// stale per-request option caches. Fixed slots cap both workers and rows.
function postal_run($key,$code){
 global $wpdb;
 $slot='';
 // One person can hold one line at a time, so nobody can occupy all of them.
 $mine='ltg_'.md5(DB_NAME.$wpdb->prefix.ip_key());
 if((int)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,3)',$mine))!==1)return [429,null];
 foreach(POST_SLOTS as $name){
  $lock='ltg_'.md5(DB_NAME.$wpdb->prefix.$name);
  if((int)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,0)',$lock))===1){$slot=$name;break;}
 }
 if(!$slot){$wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$mine));return [429,null];}
 try{
  $ch=curl_init();
  [$token,$pic]=postal_session($ch);
  $until=microtime(true)+40;
  $prefix=$key.'|';
  if(!$wpdb->replace($wpdb->options,['option_name'=>$slot,'option_value'=>$prefix.$pic,'autoload'=>'no']))return [503,null];
  $sql=$wpdb->prepare("SELECT LEFT(option_value,72) FROM $wpdb->options WHERE option_name=%s",$slot);
  while(microtime(true)<$until){
   usleep(400000);
   $value=$wpdb->get_var($sql);
   if(!$value||strpos($value,$prefix)!==0)return [410,null];
   $digits=substr($value,65);
   if($digits==='cancel')return [410,null];
   if(!preg_match('/^\d{4,6}$/D',$digits))continue;
   $summary=postal_check($ch,$token,$code,$digits);
   return $summary?[200,['summary'=>$summary]]:[422,null];
  }
  return [410,null];
 }finally{
  unset($ch);
  $wpdb->query($wpdb->prepare("DELETE FROM $wpdb->options WHERE option_name=%s AND LEFT(option_value,64)=%s",$slot,$key));
  $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$lock));
  $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$mine));
 }
}
function postal_exchange($key,$mode,$digits){
 global $wpdb;
 $where=$wpdb->prepare("option_name IN ('".implode("','",POST_SLOTS)."') AND LEFT(option_value,70)=%s",$key.'|data:');
 if($mode==='pic'){
  $pic=$wpdb->get_var("SELECT SUBSTRING(option_value,66) FROM $wpdb->options WHERE $where");
  return [200,['pic'=>$pic?:'']];
 }
 if($mode==='cancel')$digits='cancel';
 elseif($mode!=='answer'||!preg_match('/^\d{4,6}$/D',$digits))return [400,null];
 $n=$wpdb->query($wpdb->prepare("UPDATE $wpdb->options SET option_value=%s",$key.'|'.$digits)." WHERE $where");
 return $n===1?[200,['accepted'=>true]]:[410,null];
}
function postal_ajax(){
 nocache_headers();
 if(is_user_logged_in())check_ajax_referer('leto_guide','nonce');
 $room=room_id(incoming('thread'));$code=parcel_code(incoming('code'));
 $ticket=incoming('ticket');$mode=incoming('step');
 if(!$room||!$code||!preg_match('/^[a-f0-9]{32}$/D',$ticket))wp_send_json_error(null,400);
 $key=hash_hmac('sha256',$room.'|'.$code.'|'.$ticket,wp_salt());
 if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
 try{
  if($mode==='run'){
   if(!allow('parcel|'.ip_key(),5,60))wp_send_json_error(null,429);
   [$status,$data]=postal_run($key,$code);
  }else [$status,$data]=postal_exchange($key,$mode,norm(incoming('digits')));
 }catch(\UnexpectedValueException $error){$status=409;}
 catch(\Throwable $error){$status=503;}
 if($status!==200)wp_send_json_error(null,$status);
 wp_send_json_success($data);
}
add_action('wp_ajax_ltg_parcel',__NAMESPACE__.'\postal_ajax');
add_action('wp_ajax_nopriv_ltg_parcel',__NAMESPACE__.'\postal_ajax');
