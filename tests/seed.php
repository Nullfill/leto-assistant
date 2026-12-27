<?php
// Sample shop for a throwaway site: wp eval-file tests/seed.php
update_option('woocommerce_currency','IRT');update_option('woocommerce_currency_pos','right_space');update_option('woocommerce_price_num_decimals',0);update_option('woocommerce_coming_soon','no');update_option('timezone_string','Asia/Tehran');
require_once ABSPATH.'wp-admin/includes/image.php';
function pic($rgb,$label,$print=''){$im=imagecreatetruecolor(900,980);imagefill($im,0,0,imagecolorallocate($im,238,236,230));$c=imagecolorallocate($im,...$rgb);
 imagefilledpolygon($im,[250,260,360,190,540,190,650,260,780,430,690,500,630,430,630,820,270,820,270,430,210,500,120,430],$c);imagefilledarc($im,450,190,150,90,0,180,imagecolorallocate($im,238,236,230),IMG_ARC_PIE);
 if($print!==''){$t=imagecreatetruecolor(90,16);imagefill($t,0,0,$c);imagestring($t,5,2,0,$print,imagecolorallocate($t,255,255,255));imagecopyresized($im,$t,290,430,0,0,330,90,strlen($print)*9+4,16);}
 $f=wp_upload_dir()['path'].'/'.$label.'.jpg';imagejpeg($im,$f,88);$id=wp_insert_attachment(['post_mime_type'=>'image/jpeg','post_title'=>$label,'post_status'=>'inherit'],$f);wp_update_attachment_metadata($id,wp_generate_attachment_metadata($id,$f));return $id;}
$rgb=['بنفش'=>[125,84,150],'کرم'=>[222,203,170],'قرمز'=>[190,52,50],'سبز'=>[74,120,86],'مشکی'=>[45,45,48],'آبی'=>[70,110,170],'زرد'=>[232,190,40],'صورتی'=>[230,140,170]];
$chart='<p>جنس دورس پنبه، مناسب پاییز و زمستان.</p><table><tr><th>سایز</th><th>پهنا</th><th>قد</th></tr><tr><td>۳۵</td><td>۳۳</td><td>۴۲</td></tr><tr><td>۴۰</td><td>۳۶</td><td>۴۷</td></tr><tr><td>۴۵</td><td>۳۹</td><td>۵۱</td></tr></table>';
$mk=function($name,$cat,$vars,$price,$desc,$stock=null)use($rgb){
 $t=term_exists($cat,'product_cat')?:wp_insert_term($cat,'product_cat');
 $p=new WC_Product_Variable();$p->set_name($name);$p->set_status('publish');$p->set_description($desc);$p->set_category_ids([(int)$t['term_id']]);
 $colors=array_values(array_unique(array_filter(array_column($vars,0))));$sizes=array_values(array_unique(array_filter(array_column($vars,1))));
 if($name==='هودی دخترانه ستاره')$colors=['قرمز','آبی'];
 $as=[];foreach(['رنگ'=>$colors,'سایز'=>$sizes] as $n=>$o){$a=new WC_Product_Attribute();$a->set_name($n);$a->set_options($o);$a->set_visible(true);$a->set_variation(true);$as[]=$a;}
 $p->set_attributes($as);$imgs=[];foreach($colors as $c)$imgs[$c]=pic($rgb[$c],'p'.wp_rand(),preg_match('/[A-Z]{3,}/',$name,$w)?$w[0]:'');$p->set_image_id(reset($imgs));$p->set_gallery_image_ids(array_slice(array_values($imgs),1));$id=$p->save();
 foreach($vars as $v){$x=new WC_Product_Variation();$x->set_parent_id($id);$x->set_attributes([sanitize_title('رنگ')=>$v[0],sanitize_title('سایز')=>$v[1]]);$x->set_regular_price($v[2]??$price);$x->set_stock_status(($v[3]??1)?'instock':'outofstock');if($v[0])$x->set_image_id($imgs[$v[0]]);if(isset($v[4])){$x->set_manage_stock(true);$x->set_stock_quantity($v[4]);}$x->save();}
 WC_Product_Variable::sync($id);return $id;};
$ids=[];
$ids['blouse']=$mk('بلوز بافت لیتو','بلوز',[['بنفش','35'],['کرم','40',null,1,2],['سبز','35',null,0]],485000,$chart);
$ids['hoodie']=$mk('هودی دخترانه ستاره','هودی',[['','110'],['','120']],650000,'هودی گرم');
$ids['jacket']=$mk('کاپشن دخترانه پافر','کاپشن',[['قرمز','XL'],['قرمز','3XL',1350000],['مشکی','L']],1250000,'کاپشن پافر سبک و گرم');
$ids['jacket2']=$mk('کاپشن پسرانه بوفالو','کاپشن',[['مشکی','40'],['سبز','45']],1480000,'کاپشن');
$ids['out']=$mk('شلوار پسرانه کتان','شلوار',[['مشکی','40',null,0]],420000,'شلوار');
// The three products behind the wrong answers reported from the live shop.
$ids['tiny']=$mk('دورس دخترانه TINY','دورس',[['بنفش','45'],['صورتی','50']],604800,'دورس پنبه');
$ids['fur']=$mk('سویشرت خزدار دخترانه','سویشرت',[['بنفش','45'],['بنفش','50'],['کرم','55']],1336500,'سویشرت داخل خز، گرم');
$ids['california']=$mk('هودی CALIFORNIA','هودی',[['زرد','65'],['صورتی','60'],['زرد','60',null,0]],790000,'هودی پنبه');
$ids['zara']=$mk('ست بلوز شلوار ZARA','ست',[['سبز','40'],['کرم','45']],890000,'ست دو تکه');
$h=new WC_Product_Simple();$h->set_name('کلاه بافت زمستانی');$h->set_regular_price(180000);$h->set_sale_price(145000);$h->set_status('publish');$h->set_image_id(pic($rgb['آبی'],'hat'));$ids['hat']=$h->save();
$o=wc_create_order();$o->add_product(wc_get_product($ids['hat']),2);$o->set_billing_phone('0912 123 4567');$o->set_status('processing');$ids['order']=$o->save();
LetoGuide\save_settings(['enabled'=>'1','vision'=>'1','photos'=>'1','provider'=>'off','daily_limit'=>'1000','wait_minutes'=>'20','store'=>'لیتو','persona'=>'لیلی','color'=>'#215747','greeting'=>'سلام، خوش اومدین 🌷 دنبال چی می‌گردین؟','phone'=>'02112345678','shipping'=>'ارسال با پست پیشتاز، ۲ تا ۴ روز کاری. هزینهٔ ارسال ۵۵ هزار تومان است و خرید بالای ۲ میلیون تومان ارسال رایگان دارد.','returns'=>'تا ۷ روز تعویض سایز، با برچسب سالم.','canned'=>"سلام، الان بررسی می‌کنم.\nممنون از صبرتون."]);
update_option('t_ids',$ids);flush_rewrite_rules();echo json_encode($ids);
