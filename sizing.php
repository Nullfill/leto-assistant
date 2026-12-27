<?php
namespace LetoGuide;
defined('ABSPATH')||exit;

function size_intent($q){
 $q=norm($q);
 $q=preg_replace('/(سه|3|دو|2|یک|1)\s*(?:ایکس|اِکس|اکس|x)\s*(?:ال|l)?/u','$1x',$q);
 preg_match('/(?<![a-z0-9])(3x|سهx|2x|دوx|1x|یکx|xxxl|xxl|xl|xs|s|m|l|ایکس\s*ال)(?![a-z0-9])/u',$q,$m);
 $size=strtr(strtoupper(str_replace(' ','',$m[1]??'')),['3X'=>'XXXL','سهX'=>'XXXL','2X'=>'XXL','دوX'=>'XXL','1X'=>'XL','یکX'=>'XL','ایکسال'=>'XL']);
 if(!$size&&preg_match('/سایز\s*([0-9]{1,3})(?![0-9]|\s*سال)/u',$q,$n))$size=$n[1];
 $age=preg_match('/چند\s*سال|[0-9]\s*سال|سنی|سالشه|سالگی|ده سال/u',$q);
 return [$size,$age];
}
function size_number($s){
 return strtr((string)$s,array_combine(range(0,9),preg_split('//u','۰۱۲۳۴۵۶۷۸۹',-1,PREG_SPLIT_NO_EMPTY)));
}
function sizing_answer($p,$size,$age){
 $chart=chart($p);$stock=inventory($p);
 $sizes=[];$colors=[];$measure=[];
 foreach($stock as $v){
  $k=sizekey($v['size']);if(!$k)continue;
  $sizes[$k]=$k;
  if($size===$k&&$v['color']!=='')$colors[]=$v['color'];
 }
 $label=$size==='XXXL'?'3XL':($size==='XXL'?'2XL':$size);
 $lines=[];
 if($age)$lines[]='برای این مدل سن مشخصی ثبت نشده، پس فقط از روی سن نمی‌تونم سایز مناسب رو بگم.';
 foreach($chart['rows']??[] as $row){
  if(sizekey($row['size'])!==$size)continue;
  foreach($row['values'] as $i=>$v)$measure[]=$chart['cols'][$i].' '.size_number($v);
 }
 if($size){
  if($measure)$lines[]="اندازه‌های سایز $label با ".implode(' و ',$measure).' سانتی‌متر ثبت شده.';
  elseif($age||$chart)$lines[]="برای سایز $label اندازه‌ای توی این جدول ندارم.";
  if(isset($sizes[$size]))$lines[]=$label.($colors?' در رنگ‌های '.implode('، ',array_unique(str_replace('-','‌',$colors))):'').' موجوده.';
  elseif($sizes)$lines[]="فعلاً $label موجود نیست. سایزهای موجود این مدل ".implode(' و ',array_map('LetoGuide\size_number',$sizes)).' هستن.';
  elseif(!$stock)$lines[]='فعلاً این مدل موجود نیست.';
  else $lines[]="موجودی $label رو نمی‌تونم تأیید کنم.";
 }elseif($sizes)$lines[]='الان سایزهای '.implode(' و ',array_map('LetoGuide\size_number',$sizes)).' موجودن.';
 if($age)$lines[]=$chart?'می‌تونین اندازه‌های یه لباس مشابه رو همین پایین مقایسه کنین 🌷':'برای انتخاب دقیق‌تر، از پشتیبان اندازه‌های همین مدل رو بپرسین.';
 return ['action'=>$age&&$chart?'fit':'message','source'=>'local','name'=>$p->get_name(),'chart'=>$chart,'stock'=>$stock,'text'=>implode("\n",$lines),'product_url'=>get_permalink($p->get_id())];
}
function matched_item($item){
 $id=url_to_postid($item['link']);
 if(!$id){
  parse_str((string)wp_parse_url($item['link'],PHP_URL_QUERY),$args);
  $slug=$args['product']??basename(untrailingslashit((string)wp_parse_url($item['link'],PHP_URL_PATH)));
  $post=get_page_by_path($slug,OBJECT,'product');$id=$post->ID??0;
 }
 $p=$id?product($id):false;
 return $p&&wp_strip_all_tags($p->get_name())===$item['name']&&in_array($p->get_catalog_visibility(),['visible','search'],true)?$p:false;
}
