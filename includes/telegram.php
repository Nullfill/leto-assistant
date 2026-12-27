<?php
namespace LetoGuide;
defined('ABSPATH')||exit;
define(__NAMESPACE__ . '\TELEGRAM_BRIDGE', trim((string)setting('telegram_bridge')));
function tg_ticket($room,$start){
 return substr(hash_hmac('sha256','telegram|'.$room.'|'.$start,wp_salt('auth')),0,32);
}
function tg_session($room){
 global $wpdb;$t=table();
 return (int)$wpdb->get_var($wpdb->prepare("SELECT id FROM $t WHERE room=%s AND ts>=%d AND sender='request' AND id>COALESCE((SELECT MAX(id) FROM $t WHERE room=%s AND sender='resume'),0) ORDER BY id DESC LIMIT 1",$room,time()-604800,$room));
}
function tg_call($payload){
 if(!TELEGRAM_BRIDGE)return false;
 try{
 $body=wp_json_encode(['time'=>time()]+$payload,JSON_UNESCAPED_UNICODE);
 $sig=base64_encode(sodium_crypto_sign_detached($body,sodium_crypto_sign_secretkey(keys())));
 $res=wp_remote_post(TELEGRAM_BRIDGE,['timeout'=>$payload['op']==='push'?9:4,'redirection'=>0,'headers'=>['Content-Type'=>'application/json','X-Leto-Signature'=>$sig],'body'=>$body]);
 if(wp_remote_retrieve_response_code($res)!==200)return false;
 $data=json_decode(wp_remote_retrieve_body($res),true);
 return ($data['ok']??false)===true?$data:false;
 }catch(\Throwable $e){return false;}
}
function tg_ready(){
 $cached=get_transient('ltg_tg_ready');
 if($cached!==false)return $cached==='yes';
 // Do not transmit customer data to an unconfigured endpoint.
 $probe=tg_call(['op'=>'pull','ticket'=>bin2hex(random_bytes(16))]);
 $ok=isset($probe['items'])&&$probe['items']===[];
 set_transient('ltg_tg_ready',$ok?'yes':'no',$ok?300:30);
 return $ok;
}
function tg_notify($room,$start,$mid,$pid,$body,$photo=''){
 if(!TELEGRAM_BRIDGE||!tg_ready())return false;
 $uid=get_current_user_id();
 $name=$uid?trim(get_user_meta($uid,'first_name',true).' '.get_user_meta($uid,'last_name',true)):'';
 $name=mb_substr(sanitize_text_field($name),0,65);
 $who=$uid?'مشتری #'.$uid.' · '.preg_replace('/\pN{5,}/u','…',$name):'مهمان';
 $title=$pid?mb_substr(sanitize_text_field(get_the_title($pid)),0,110):'';
 $text=$who.($title?"\nمحصول · ".$title:'')."\nپیام مشتری\n".$body.($photo?"\nعکس مشتری · ".photo_url($photo,2*DAY_IN_SECONDS):'');
 return tg_call(['op'=>'push','ticket'=>tg_ticket($room,$start),'ref'=>$mid,'text'=>$text]);
}
function tg_sync($room){
 if(!TELEGRAM_BRIDGE)return;
 global $wpdb;$t=table();$start=tg_session($room);
 if(!$start)return;
 $ticket=tg_ticket($room,$start);
 $lock='ltg_poll_'.$ticket;
 if(get_transient($lock))return;
 set_transient($lock,1,6);
 $result=tg_call(['op'=>'pull','ticket'=>$ticket]);
 if(empty($result['items'])||!is_array($result['items']))return;
 $ack=[];
 foreach(array_slice($result['items'],0,10) as $item){
 $ref=$item['ref']??0;$reply=$item['reply']??0;
 if(!is_int($ref)||!is_int($reply)||$reply<=0||!is_string($item['body']??null))continue;
 $body=sanitize_textarea_field($item['body']);
 if($body===''||mb_strlen($body)>900)continue;
 // Only copy an actual customer message's room; never accept a destination from the bridge.
 $insert=$wpdb->query($wpdb->prepare("INSERT INTO $t (room,ts,sender,body,topic,pid,tg_reply)
 SELECT src.room,%d,'staff',%s,src.topic,src.pid,%d FROM $t src
 JOIN $t firstmsg ON firstmsg.id=%d AND firstmsg.room=src.room AND firstmsg.sender='request'
 JOIN $t latest ON latest.room=src.room AND latest.id=(SELECT MAX(id) FROM $t WHERE room=%s)
 WHERE src.room=%s AND src.sender='user' AND src.id=%d
 AND firstmsg.ts>=%d AND latest.folder=0 AND NOT EXISTS (SELECT 1 FROM $t WHERE room=%s AND sender IN ('resume','request') AND id>%d)
 ON DUPLICATE KEY UPDATE tg_reply=VALUES(tg_reply)",time(),$body,$reply,$start,$room,$room,$ref,time()-604800,$room,$start));
 if($insert!==false&&($insert||$wpdb->get_var($wpdb->prepare("SELECT id FROM $t WHERE tg_reply=%d AND room=%s",$reply,$room))))$ack[]=$reply;
 }
 if($ack)tg_call(['op'=>'ack','ticket'=>$ticket,'ack'=>$ack]);
}
