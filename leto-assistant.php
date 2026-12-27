<?php
/**
 * Plugin Name: راهنمای خرید لیتو
 * Version: 1.6.1
 * Requires PHP: 7.4
 */
namespace LetoGuide;
defined('ABSPATH') || exit;
define(__NAMESPACE__ . '\ENDPOINT', defined('LETO_AI_ENDPOINT') ? trim((string)constant('LETO_AI_ENDPOINT')) : '');
function keys(){
 if(!function_exists('sodium_crypto_sign_seed_keypair')) require_once ABSPATH.'wp-includes/sodium_compat/autoload.php';
 return sodium_crypto_sign_seed_keypair(hash_hmac('sha256','leto-guide-v1',wp_salt('auth'),true));
}
add_action('rest_api_init',function(){
 register_rest_route('leto-guide/v1','/public-key',['methods'=>'GET','permission_callback'=>'__return_true','callback'=>function(){
 return ['key'=>base64_encode(sodium_crypto_sign_publickey(keys()))];}]);
});
function norm($s){
 return trim(preg_replace('/[\s\x{200c}_-]+/u',' ',strtolower(strtr(rawurldecode($s),array_combine(preg_split('//u','۰۱۲۳۴۵۶۷۸۹٠١٢٣٤٥٦٧٨٩يك',-1,PREG_SPLIT_NO_EMPTY),str_split('01234567890123456789')+ [20=>'ی',21=>'ک'])))));
}
function sizekey($s){$s=strtoupper(str_replace(' ','',norm($s)));return ['3XL'=>'XXXL','2XL'=>'XXL','۳XL'=>'XXXL'][$s]??$s;}
function chart($p){
 if(!function_exists('leto_fit_rows'))return [];
 $s=$p->get_meta('_leto_measurements')?:$p->get_description();
 $s=preg_replace_callback('/(?<![\pL\pN])([23۲۳٢٣])\s*xl/iu',function($m){return sizekey($m[0]);},$s);
 $data=leto_fit_rows($s);
 if(!$data)return [];
 [$cols,$rows]=$data;$out=[];
 foreach($rows as $name=>$vals)$out[]=['size'=>str_replace(['XXXL','XXL'],['3XL','2XL'],(string)$name),'values'=>array_map(function($v){return (float)str_replace('٫','.',$v);},$vals)];
 return ['cols'=>$cols,'rows'=>$out];
}
function product($id){
 $p=$id?wc_get_product($id):false;
 return $p&&$p->get_status()==='publish'&&!get_post_field('post_password',$id)&&$p->get_catalog_visibility()==='visible'&&$p->is_type(['simple','variable'])?$p:null;
}
function inventory($p){
 $out=[];
 foreach($p->is_type('variable')?$p->get_children():[$p->get_id()] as $id){
 $v=$id===$p->get_id()?$p:wc_get_product($id);
 if(!$v||$v->get_status()!=='publish'||!$v->is_purchasable()||$v->get_stock_status()!=='instock'||!$v->has_enough_stock(1)||$v->is_on_backorder(1))continue;
 $size=$color='';$other=[];
 foreach($v->is_type('variation')?$v->get_attributes():[] as $k=>$val){
 if($val==='')continue 2;
 $term=taxonomy_exists($k)?get_term_by('slug',$val,$k):false;
 $label=norm(wc_attribute_label($k,$p));$val=$term?$term->name:rawurldecode($val);
 if(preg_match('/سایز|اندازه|size/u',$label))$size=$val;
 elseif(preg_match('/رنگ|color|colour/u',$label))$color=$val;
 else $other[]=$val;
 }
 $out[]=['size'=>$size,'color'=>$color,'other'=>implode('، ',$other),'price'=>html_entity_decode(wp_strip_all_tags(wc_price(wc_get_price_to_display($v))),ENT_QUOTES,'UTF-8')];
 }
 return $out;
}
function route($hints){
 if(!ENDPOINT)return '';
 $allowed=['inventory','fit','search','orders','help'];
 $key='ltg_'.md5($hints);
 $cached=get_transient($key);
 if(in_array($cached,$allowed,true))return $cached;
 if(!$hints||get_transient('ltg_pause'))return '';
 global $wpdb;
 $day=gmdate('Ymd');$budget='ltg_limit_'.$day;
 delete_option('ltg_limit_'.gmdate('Ymd',time()-86400));
 add_option($budget,0,'','no');
 if(!$wpdb->query($wpdb->prepare("UPDATE {$wpdb->options} SET option_value=option_value+1 WHERE option_name=%s AND option_value+0<150",$budget)))return '';
 try{
 $body=wp_json_encode(['time'=>time(),'hints'=>$hints],JSON_UNESCAPED_UNICODE);
 $sig=base64_encode(sodium_crypto_sign_detached($body,sodium_crypto_sign_secretkey(keys())));
 $r=wp_remote_post(ENDPOINT,['timeout'=>6,'redirection'=>0,'headers'=>['Content-Type'=>'application/json','X-Leto-Signature'=>$sig],'body'=>$body]);
 $tool=json_decode(wp_remote_retrieve_body($r),true)['tool']??'';
 if(in_array($tool,$allowed,true)){set_transient($key,$tool,DAY_IN_SECONDS);return $tool;}
 }catch(\Throwable $e){}
 set_transient('ltg_pause',1,60);return '';
}
function answer($q,$id,$mode){
 $q=norm($q);$p=product($id);
 if($mode==='chat'&&preg_match('/^(سلام|سلام علیکم|درود|وقت بخیر|سلام وقت بخیر|سلام خوبی|ممنون|مرسی|سلام خسته نباشید)[!؟. ،]*$/u',$q))return ['action'=>'welcome','source'=>'local'];
 // Only a fixed vocabulary leaves the store. No raw fields or identifiers.
 preg_match_all('/پیگیری|سفارشم|سفارش|مرسوله|ارسال|کجاست|بسته|رهگیری|موجود|دارین|دارید|دارین|مانده|مونده|رنگ|قیمت|چنده|تومان|سایز|اندازه|میخوره|مناسب|بپوشه|قد|پهنا|تنگ|گشاد|مشاوره|تماس|پشتیبانی|تلفن|خرید|میخوام|میخواهم|دنبال|نشون|مدل|محصول|لباس|کاپشن|شلوار|بلوز|هودی|ست|بافت|دورس|پافر|پیراهن|دخترانه|پسرانه|کلاه|شال|سویشرت|بوفالو|تخفیف|تعویض|مرجوعی/u',$q,$m);
 $hints=implode(' ',array_slice(array_unique($m[0]),0,18));
 $ai=$mode==='chat'?route($hints):'';
 $action=$mode==='chat'?($ai?:'help'):$mode;
 if($mode==='chat'){
 if(preg_match('/پیگیری|سفارش|مرسوله|رهگیری/u',$q))$action='orders';
 elseif(preg_match('/تماس|پشتیبان|تلفن|مرجوع|تعویض/u',$q))$action='help';
 elseif(preg_match('/چی دار|چه مدل|دنبال|نشون|جستجو|جست و جو/u',$q))$action='search';
 elseif(preg_match('/موجود|دارین|دارید|مونده|قیمت|چنده/u',$q))$action='inventory';
 elseif(preg_match('/سایز|اندازه|میخوره|قد |پهنا/u',$q))$action='fit';
 elseif(!$ai&&$q)$action=$p?'clarify':'search';
 if($action==='orders'&&!preg_match('/سفارش|مرسوله|پیگیری|بسته|رهگیری/u',$q))$action='help';
 }
 $data=['action'=>$action,'source'=>$ai?'cloudflare':'local'];
 if($action==='orders'){
 $uid=get_current_user_id();
 $data['account']=wc_get_account_endpoint_url('orders');
 if($uid){
 foreach(wc_get_orders(['type'=>'shop_order','customer_id'=>$uid,'limit'=>3,'orderby'=>'date','order'=>'DESC','status'=>array_keys(wc_get_order_statuses())]) as $o)
 if((int)$o->get_customer_id()===$uid)$data['orders'][]='#'.$o->get_order_number().' · '.wc_get_order_status_name($o->get_status());
 }
 return $data;
 }
 if($action==='help')return $data;
 preg_match_all('/کاپشن|شلوار|بلوز|هودی|بافت|دورس|پافر|پیراهن|کلاه|شال|سویشرت|بوفالو|دخترانه|پسرانه|(?<!\pL)ست\b/u',$q,$names);
 $terms=array_unique($names[0]);
 if($mode==='chat'&&$terms&&(!$p||array_filter($terms,function($s)use($p){return strpos(norm($p->get_name()),$s)===false;})))$action='search';
 if($action==='clarify'&&!$terms)return $data;
 if(!$p||$action==='search'){
 $data['action']='search';$data['items']=[];
 $queries=guide_queries($q);$seen=[];$data['found']=[];$data['unverified']=[];
 foreach($queries as $query){
 $hits=0;
 if(mb_strlen($query)>=2&&mb_strlen($query)<=80&&function_exists('leto_small_size')){
 $req=new \WP_REST_Request('GET','/leto/v1/suggestions');$req->set_param('q',$query);$res=rest_do_request($req);
 if($res->get_status()===200)foreach($res->get_data()['items']??[] as $item){
 if(empty($item['link']))continue;
 $hits++;
 if(!isset($seen[$item['link']])){$seen[$item['link']]=1;$data['items'][]=array_intersect_key($item,array_flip(['name','price','link','photo']));}
 if(count($queries)>1&&$hits>=2)break;
 }
 }
 if($hits)$data['found'][]=$query;else $data['unverified'][]=$query;
 }
 return $data;
 }
 $data['name']=$p->get_name();$data['chart']=chart($p);$data['stock']=inventory($p);
 $data['colors']=[];
 foreach($p->is_type('variable')?$p->get_variation_attributes():[] as $attr=>$options){
 if(!preg_match('/رنگ|color|colour/u',norm(wc_attribute_label($attr,$p))))continue;
 foreach($options as $option){
 $term=taxonomy_exists($attr)?get_term_by('slug',$option,$attr):false;
 $data['colors'][]=$term?$term->name:rawurldecode($option);
 }
 }
 return $data;
}
function handle(){
 nocache_headers();
 if(!function_exists('wc_get_product')||!is_string($_POST['q']??null)||strlen($_POST['q'])>640)wp_send_json_error(null,400);
 $mode=$_POST['mode']??'chat';
 if(!in_array($mode,['chat','fit','inventory','orders','search','help','human'],true))wp_send_json_error(null,400);
 $ip='ltg_ip_'.hash_hmac('sha256',($_SERVER['REMOTE_ADDR']??'').gmdate('YmdHi'),wp_salt());
 $n=(int)get_transient($ip);if($n>=24)wp_send_json_error(null,429);set_transient($ip,$n+1,70);
 if(is_user_logged_in())check_ajax_referer('leto_guide','nonce');
 $q=sanitize_text_field(wp_unslash($_POST['q']));
 $room=room_id(incoming('thread'));$topic=incoming('topic');
 if($room&&in_array($topic,['shop','orders','item','chat'],true)){
 wp_send_json_success(talk($q,absint($_POST['pid']??0),$mode,$room,$topic));
 }
 if($mode==='human')wp_send_json_error(null,400);
 wp_send_json_success(answer($q,absint($_POST['pid']??0),$mode));
}
add_action('wp_ajax_leto_guide',__NAMESPACE__.'\handle');
add_action('wp_ajax_nopriv_leto_guide',__NAMESPACE__.'\handle');
add_action('wp_enqueue_scripts',function(){
 if(!function_exists('is_product')||is_cart()||is_checkout()||is_account_page()||is_admin()||is_feed()||is_preview()||wp_is_json_request())return;
 wp_enqueue_style('leto-guide',plugins_url('guide.css',__FILE__),[],'1.6.1');
 wp_enqueue_script('leto-guide',plugins_url('guide.js',__FILE__),[],'1.6.1',true);
 wp_localize_script('leto-guide','letoGuide',['phone'=>defined('LETO_SUPPORT_PHONE')?preg_replace('/[^0-9+]/','',(string)LETO_SUPPORT_PHONE):'','scope'=>substr(hash_hmac('sha256',(string)get_current_user_id(),wp_salt()),0,12),'url'=>admin_url('admin-ajax.php','relative'),'nonce'=>is_user_logged_in()?wp_create_nonce('leto_guide'):'','title'=>is_product()?wp_strip_all_tags(get_the_title(get_queried_object_id())):'','pid'=>is_product()?get_queried_object_id():0,'shop'=>wc_get_page_permalink('shop'),'account'=>wc_get_account_endpoint_url('orders')]);
});
function record_chat($thread,$q,$reply){
 $action=$reply['action'];
 $labels=['welcome'=>'خوشامدگویی','help'=>'راهنمای تماس','orders'=>'پیگیری سفارش','inventory'=>'موجودی و قیمت','fit'=>'جدول اندازه‌ها','search'=>'جست‌وجو','clarify'=>'درخواست توضیح'];
 $brief=$labels[$action]??'راهنما';
 if($action==='search')$brief.=' · '.count($reply['items']).' نتیجه';
 if(in_array($action,['inventory','fit'],true))$brief.=' · '.($reply['name']??'');
 if($action==='orders'||preg_match('/سفارش|مرسوله|پیگیری|رهگیری|تلفن|تماس|آدرس|ادرس|موبایل|کد پستی|شماره|خیابان|کوچه|پلاک|پستال|@|https?:|(?:\pN.*){3}/iu',$q))$q='[پیام خصوصی]';
 $row=['ts'=>time(),'thread'=>substr(hash_hmac('sha256',$thread,wp_salt()),0,12),'q'=>$q,'brief'=>$brief];
 add_option('ltg_chat_'.bin2hex(random_bytes(12)),$row,'','no');
 if(random_int(1,10)===1)trim_chats();
}
function chat_rows(){
 global $wpdb;
 $rows=$wpdb->get_results($wpdb->prepare("SELECT option_name,option_value FROM {$wpdb->options} WHERE option_name LIKE %s",$wpdb->esc_like('ltg_chat_').'%'));
 $out=[];
 foreach($rows as $item){$r=maybe_unserialize($item->option_value);if(is_array($r)&&isset($r['ts']))$out[$item->option_name]=$r;}
 uasort($out,static function($a,$b){return $b['ts']<=>$a['ts'];});
 return $out;
}
function trim_chats(){
 $i=0;
 foreach(chat_rows() as $key=>$r)if(++$i>500||$r['ts']<time()-7*DAY_IN_SECONDS)delete_option($key);
}
add_action('ltg_daily_cleanup',__NAMESPACE__.'\trim_chats');
add_action('init',static function(){if(!wp_next_scheduled('ltg_daily_cleanup'))wp_schedule_event(time()+3600,'daily','ltg_daily_cleanup');});
register_deactivation_hook(__FILE__,static function(){wp_clear_scheduled_hook('ltg_daily_cleanup');});
add_action('admin_menu',static function(){
 add_menu_page('گفت‌وگوهای لیتو','گفت‌وگوهای لیتو','manage_options','ltg-threads',__NAMESPACE__.'\inbox_page','dashicons-format-chat',58);
});
function chat_page(){
 if(!current_user_can('manage_options'))return;
 $groups=[];
 foreach(array_slice(chat_rows(),0,500) as $r)if($r['ts']>=time()-7*DAY_IN_SECONDS)$groups[$r['thread']][]=$r;
 echo '<div class="wrap"><h1>گفت‌وگوهای لیتو</h1><p>تا ۵۰۰ پیام اخیر با رضایت مشتری در ۷ روز گذشته · هر گفت‌وگو شامل پرسش‌ها و خلاصهٔ پاسخ‌هاست. اطلاعات سفارش و فرم اندازه‌گیری ذخیره نمی‌شوند.</p>';
 if(!$groups)echo '<p>هنوز گفت‌وگویی برای نمایش ثبت نشده.</p>';
 foreach($groups as $rows){
 echo '<details style="background:white;border:1px solid #dee5dd;padding:15px;margin-bottom:10px;border-radius:12px"><summary style="cursor:pointer">'.esc_html(wp_date('Y/m/d H:i',$rows[0]['ts']).' · '.count($rows).' پیام · '.$rows[0]['brief']).'</summary>';
 foreach(array_reverse($rows) as $r)echo '<p style="overflow-wrap:anywhere;border-top:1px solid #eee;padding-top:10px">'.esc_html(wp_date('H:i',$r['ts']).' · '.$r['q']).'<br><strong>'.esc_html($r['brief']).'</strong></p>';
 echo '</details>';
 }
 echo '</div>';
}

require_once __DIR__.'/support.php';

function guide_queries($q){
 $q=strtr(norm($q),['دخترونه'=>'دخترانه','پسرونه'=>'پسرانه','سوییشرت'=>'سویشرت','سوئیشرت'=>'سویشرت','هودى'=>'هودی']);
 preg_match_all('/کاپشن|شلوار|بلوز|هودی|بافت|دورس|پافر|پیراهن|کلاه|شال|سویشرت|بوفالو|دامن|جلیقه|تیشرت|سارافون|مانتو|ژاکت|(?<!\pL)کت(?: تک)?(?!\pL)|دخترانه|پسرانه|(?<!\pL)ست\b/u',$q,$m);
 $terms=array_unique($m[0]);
 if(!$terms)return [trim(preg_replace('/(قیمت|موجوده|موجود|میخوام|چی|دارین|دارید|لطفا|سلام|؟|چه مدل|نشون بده|دنبال)/u',' ',$q))];
 $gender=implode(' ',array_intersect($terms,['دخترانه','پسرانه']));
 $names=array_diff($terms,['دخترانه','پسرانه']);
 if(count($names)>1&&(preg_match('/(?:^|\s)(یا|و|هم)(?:\s|$)|[،,\/]/u',$q)||in_array('هودی',$names)&&in_array('پافر',$names))){
 $out=[];foreach($names as $n)if($n!=='ست')$out[]=trim($n.' '.$gender);
 if($out)return array_slice($out,0,4);
 }
 return [implode(' ',$terms)];
}
require_once __DIR__.'/parcel.php';
