<?php
namespace LetoGuide;
defined('ABSPATH')||exit;

// Only the current uninterrupted automated exchange is relevant.
function context_turns($recent,$pid){
 $turns=[];
 foreach(array_reverse($recent) as $row){
  if(!in_array($row['sender'],['user','bot'],true)||$row['topic']==='orders'||($pid&&$row['pid']&&(int)$row['pid']!==$pid))break;
  $line=explode("\n",$row['body'])[0];
  if($line==='پیگیری سفارش'||str_contains($line,'خصوصی')||redact($line)!==$line)break;
  $turns[]=[$row['sender'],mb_substr($line,0,180)];
 }
 return array_reverse($turns);
}
function conversational($q,$previous,$facts,$fallback){
 if(redact($q)!==$q||local_question($q)!==$q)return $fallback;
 $facts['style']='جواب کوتاه و محاوره‌ای فارسی. اول به حرف همین آدم واکنش بده. اگر مردد است یک تفاوت کاربردی بگو، اگر بد فهمیدی کوتاه اصلاح کن. حرفش را عیناً تکرار نکن. سلام مجدد، تعارف، عزیزم، سؤال اجباری و فهرست ننویس. بعد از تشکر مکالمه را کش نده. اگر درباره هویتت پرسید بگو دستیار هوشمند لیتویی.';
 $opinion=$facts['action']==='advice'&&preg_match('/پیشنهاد|کدوم|دودل|دو دل|موندم|بین |به نظرت/u',$q);
 if($opinion)$facts['task'].=' مشتری از تو انتخاب خواسته. یک گزینه را اول پیشنهاد کن و دلیل کوتاه بیار. از خودش نپرس کدام را ترجیح می‌دهد. بدون ایموجی و سؤال پایانی.';
 $s=say(['previous'=>$previous,'question'=>$q,'facts'=>$facts]);
 $s=polish_turn($s,$opinion,$previous);
 if(!$s||mb_strlen($s)>300||preg_match('/من (?:انسان|آدم واقعی|پشتیبان انسانی)|ربات نیستم|سفارش.{0,12}ثبت شد|رزرو کردم|حتماً اندازه|ارسال کردم|پیام دادم/u',$s))return $fallback;
 foreach($previous as [$who,$line])if($who==='bot'&&norm($line)===norm($s))return $fallback;
 return $s;
}
function polish_turn($s,$opinion,$previous){
 if($opinion)$s=trim(preg_replace('/(?:^|(?<=[.!؟]))[^.!؟?]*[؟?]\s*(?:\p{So}|\x{fe0f}|\s)*$/u','',$s));
 if($previous&&preg_match('/\p{So}/u',implode(' ',array_column(array_slice($previous,-2),1))))$s=trim(preg_replace('/[\p{So}\x{fe0f}\s]+$/u','',$s));
 return $s;
}
function color_words($q,$colors){
 $found=[];$v=norm($q);
 usort($colors,static fn($a,$b)=>mb_strlen($b)<=>mb_strlen($a));
 foreach(array_unique($colors) as $color){
  $key=norm($color);if($key==='')continue;
  $re='~(?<!\pL)'.preg_quote($key,'~').'(?:ش|شو|ه|رو|م)?(?!\pL)~u';
  if(preg_match($re,$v)){$found[]=$color;$v=preg_replace($re,' ',$v);}
 }
 return $found;
}
function chosen_variant($q,$d,$recent,$pid,$size){
 $v=norm($q);
 if(preg_match('/قد|پهنا|اندازه|چند سال|قشنگ|بهتر|شیک|نظرت|بین |تردید|دو دل|دودل|ست کنم|عکس|تصویر|چه رنگ|کدوم رنگ|چه سایز|کدوم سایز|همه|دیگه|مقایسه| یا /u',$v))return '';
 $palette=array_unique(array_merge($d['colors']??[],array_column($d['stock'],'color'),explode(' ','قرمز زرد سبز آبی مشکی سفید صورتی بنفش یاسی سرخابی کرم طوسی قهوه‌ای نارنجی سرمه‌ای زرشکی')));
 $colors=color_words($q,$palette);
 if(count($colors)>1)return '';
 if(!$size&&preg_match('/^(?:پس |و )?(\d{2})(?: چی| چطور|ش| رو| هم| دارین| موجوده|[؟?!.\s])*$/u',$v,$m))$size=$m[1];
 if(!$colors&&!$size)return '';
 $color=$colors[0]??'';
 if(preg_match('/چی|چطور|همون|پس |^.{1,12}[؟?]?$| به جاش/u',$v)){
  foreach(array_reverse($recent) as $r){
   if((int)$r['pid']!==$pid||!in_array($r['sender'],['bot','user'],true))break;
   if($r['sender']!=='user')continue;
   $old=color_words($r['body'],$palette);
   if(count($old)>1||str_contains($r['body'],'خصوصی'))break;
   if(!$color&&count($old)===1)$color=$old[0];
   $oldSize=size_intent($r['body'])[0];
   if(!$oldSize&&preg_match('/^(\d{2})(?: چی| چطور|[؟?!.\s])*$/u',norm($r['body']),$n))$oldSize=$n[1];
   if(!$size)$size=$oldSize;
   if(($size&&$color)||(!$oldSize&&!$old))break;
  }
 }
 if(!$color)return '';
 $same=[];$other=[];$prices=[];
 foreach($d['stock'] as $x){
  $fits=!$size||sizekey($x['size'])===sizekey($size);
  if(norm($x['color'])===norm($color)){
   if($x['size']!=='')$same[]=size_number($x['size']);
   if($fits)$prices[]=$x['price'];
  }elseif($fits&&$x['color']!=='')$other[]=$x['color'];
 }
 $list=static fn($a)=>implode('، ',array_slice(array_unique($a),0,6));
 $label=$color.($size?' سایز '.size_number(strtr($size,['XXXL'=>'3XL','XXL'=>'2XL'])):'');
 if($prices){
  $price=count(array_unique($prices))===1&&preg_match('/قیمت|چند|چنده/u',$v)?' قیمتش '.$prices[0].'ه.':'';
  return (!$size&&$same?"$color رو توی سایز ".$list($same).' داریم.':"$label رو داریم.").$price;
 }
 if($same){
  $alt=$other?' اگه سایز '.size_number($size).' می‌خواین، '.$list($other).' رو داریم.':'';
  return "$label نداریم. $color توی سایز ".$list($same).' موجوده.'.$alt;
 }
 if($size&&$other)return "$label نداریم. اگه سایزش براتون مهم‌تره، همین سایز رو توی ".$list($other).' داریم.';
 return "الان $label رو بین گزینه‌های موجود این مدل نمی‌بینم.";
}
