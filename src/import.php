<?php
declare(strict_types=1);
function import_user_agent(bool $mobile):string{return $mobile?'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.0 Mobile/15E148 Safari/604.1':'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0.0.0 Safari/537.36 WebBlaster/1.1';}
function same_mobile_site(string $a,string $b):bool{
 $core=fn($url)=>preg_replace('/^(?:www|m|mobile|h5)\./','',url_parts($url)['host']);return $core($a)===$core($b);
}
function mobile_page_url(string $base,DOMXPath $xp):string{
 $candidates=[];$agent=$xp->evaluate('string(//meta[@name="mobile-agent"]/@content)');if(preg_match('~url=(https?://[^\s;]+)~i',$agent,$m))$candidates[]=$m[1];
 foreach($xp->query('//link[@rel="alternate" and @href]') as $link)if(preg_match('/handheld|max-width|mobile/i',$link->getAttribute('media'))||preg_match('~//(?:m|h5|mobile)\.~',$link->getAttribute('href')))$candidates[]=$link->getAttribute('href');
 foreach($candidates as $candidate){try{$url=absolute_url($base,$candidate);if($url!==$base&&same_mobile_site($base,$url))return $url;}catch(Throwable $e){}}
 $parts=url_parts($base);return str_starts_with($parts['host'],'www.')?$parts['scheme'].'://m.'.substr($parts['host'],4).($parts['path']??'/').(isset($parts['query'])?'?'.$parts['query']:''):'';
}
function fetch_public(string $url,int $max=2000000,int $timeout=6,string $referer='',float $deadline=0,bool $mobile=false):array{
 if(!extension_loaded('curl'))fail('请启用 PHP curl 扩展。',503);
 for($redirect=0;$redirect<4;$redirect++){
  if($deadline&&microtime(true)>=$deadline)fail('网页读取超时，请稍后重试。');
  $a=url_parts($url);$ips=public_ips($a['host']);$body='';$headers=[];$overflow=false;$ch=curl_init($url);
  $seconds=$deadline?max(1,min($timeout,(int)ceil($deadline-microtime(true)))):$timeout;
  $options=[CURLOPT_RESOLVE=>[$a['host'].':'.$a['port'].':'.$ips[0]],CURLOPT_PROXY=>'',CURLOPT_PROTOCOLS=>CURLPROTO_HTTP|CURLPROTO_HTTPS,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_CONNECTTIMEOUT=>min(3,$seconds),CURLOPT_TIMEOUT=>$seconds,CURLOPT_ENCODING=>'',CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_USERAGENT=>import_user_agent($mobile),CURLOPT_HTTPHEADER=>['Accept: text/html,application/xhtml+xml,image/jpeg,image/png,image/webp,image/gif;q=0.9,*/*;q=0.5','Accept-Language: zh-CN,zh;q=0.9,en;q=0.6'],
   CURLOPT_HEADERFUNCTION=>function($c,$line)use(&$headers){if(str_contains($line,':')){[$k,$v]=explode(':',$line,2);$headers[strtolower(trim($k))]=trim($v);}return strlen($line);},
   CURLOPT_WRITEFUNCTION=>function($c,$data)use(&$body,&$overflow,$max){if(strlen($body)+strlen($data)>$max){$overflow=true;return 0;}$body.=$data;return strlen($data);}];
  if($referer!==''){$r=url_parts($referer);$options[CURLOPT_REFERER]=$r['scheme'].'://'.$r['host'].'/';}
  curl_setopt_array($ch,$options);$ok=curl_exec($ch);$status=(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE);$errno=curl_errno($ch);curl_close($ch);
  if($overflow)fail('网页或图片超过读取大小上限。');if($ok===false)fail($errno===60?'目标网站的 HTTPS 证书无法验证。':($errno===28?'目标网站读取超时。':'目标网站暂时无法连接。'));
  if(in_array($status,[301,302,303,307,308],true)&&isset($headers['location'])){$url=absolute_url($url,$headers['location']);continue;}
  if($status<200||$status>=300)fail('目标网站拒绝读取（HTTP '.$status.'）。');return [$body,strtolower($headers['content-type']??''),$url];
 }fail('网页重定向过多。');
}
function cache_image(string $url,string $referer='',?array &$info=null,float $deadline=0):?string{
 $info=['status'=>'unavailable'];
 try{
  $dir=data_dir().'/images';$key=hash('sha256',$url);$ref=$dir.'/url-'.$key.'.json';
  if(is_file($ref)&&filemtime($ref)>time()-3600){$entry=json_decode(file_get_contents($ref),true);if(is_array($entry)&&preg_match('/^[a-f0-9]{64}$/D',$entry['id']??'')&&is_file($dir.'/'.$entry['id'].'.jpg')){$info=['status'=>'cached','width'=>$entry['width'],'height'=>$entry['height']];return $entry['id'];}}
  $cache=glob($dir.'/*.jpg')?:[];$total=0;$count=0;$active='';if($cache){$q=store()->prepare('SELECT scene FROM rooms WHERE updated > ?');$q->execute([microtime(true)-7200]);foreach($q as $row)$active.=$row['scene'];}
  foreach($cache as $file){if(!is_link($file)&&filemtime($file)<time()-7200&&!str_contains($active,basename($file,'.jpg'))){unlink($file);continue;}$total+=filesize($file);$count++;}
  foreach(glob($dir.'/url-*.json')?:[] as $file)if(!is_link($file)&&filemtime($file)<time()-7200)unlink($file);
  if($count>=200||$total>32000000){$info['status']='cache_full';return null;}
  [$bytes,$type]=fetch_public($url,1000000,4,$referer,$deadline);$size=@getimagesizefromstring($bytes);
  if(!$size||$size[0]>12000||$size[1]>12000||$size[0]*$size[1]>4000000){$info['status']='invalid_or_large';return null;}
  if($size[0]<16||$size[1]<16||$size[0]*$size[1]<1024){$info['status']='placeholder';return null;}
  $im=@imagecreatefromstring($bytes);if(!$im){$info['status']='unsupported_format';return null;}
  $w=min(1000,imagesx($im));$h=(int)max(1,imagesy($im)*$w/imagesx($im));$small=imagecreatetruecolor($w,$h);imagefill($small,0,0,imagecolorallocate($small,255,255,255));imagecopyresampled($small,$im,0,0,0,0,$w,$h,imagesx($im),imagesy($im));ob_start();imagejpeg($small,null,78);$data=ob_get_clean();imagedestroy($im);imagedestroy($small);
  $id=hash('sha256',$data);if(!is_dir($dir)&&!@mkdir($dir,0700,true)){$info['status']='write_failed';return null;}
  if(!is_file($dir.'/'.$id.'.jpg')){$temporary=$dir.'/.image-'.bin2hex(random_bytes(8)).'.tmp';if(@file_put_contents($temporary,$data,LOCK_EX)===false){$info['status']='write_failed';return null;}if(!@rename($temporary,$dir.'/'.$id.'.jpg')){@unlink($temporary);$info['status']='write_failed';return null;}}
  @file_put_contents($ref,json_encode(['id'=>$id,'width'=>$w,'height'=>$h]),LOCK_EX);$info=['status'=>'loaded','width'=>$w,'height'=>$h];return $id;
 }catch(Throwable $e){if(isset($temporary)&&is_file($temporary))@unlink($temporary);$info['status']='fetch_failed';return null;}
}
function import_document(string $html,string $type):array{
 if(!str_contains($type,'text/html')&&!str_contains($type,'application/xhtml+xml'))fail('这个地址不是 HTML 网页。');
 if(preg_match('/charset\s*=\s*["\x27]?([a-z0-9-]+)/i',$type.' '.substr($html,0,1500),$m)&&!in_array(strtolower($m[1]),['utf-8','utf8'])){try{$html=mb_convert_encoding($html,'UTF-8',$m[1]);}catch(Throwable $e){}}
 $doc=new DOMDocument();$prev=libxml_use_internal_errors(true);$doc->loadHTML('<?xml encoding="UTF-8">'.$html,LIBXML_NONET|LIBXML_NOERROR|LIBXML_NOWARNING);libxml_clear_errors();libxml_use_internal_errors($prev);return [$doc,new DOMXPath($doc),$html];
}
function import_texts(DOMXPath $xp):array{
 $blocks=[];$seen=[];$chars=0;
 foreach($xp->query('//body//*[self::h1 or self::h2 or self::h3 or self::p or self::li][not(ancestor::script or ancestor::style or ancestor::noscript or ancestor::nav or ancestor::footer)]') as $n){
  $s=trim(preg_replace('/\s+/u',' ',$n->textContent)??'');if(mb_strlen($s)<8||isset($seen[$s]))continue;$seen[$s]=true;$s=cut($s,180);$blocks[]=['type'=>in_array($n->nodeName,['h1','h2','h3'])?'heading':'text','text'=>$s];$chars+=mb_strlen($s);if(count($blocks)>=7||$chars>700)break;
 }return $blocks;
}
function image_candidates(DOMXPath $xp,string $html,string $base):array{
 $found=[];$add=function(string $ref)use(&$found,$base){$ref=trim(html_entity_decode($ref,ENT_QUOTES|ENT_HTML5,'UTF-8'));if($ref===''||preg_match('~^(data:|javascript:|blob:|#)~i',$ref))return;try{$url=absolute_url($base,str_replace(' ','%20',$ref));url_parts($url);if(count($found)<80)$found[$url]=true;}catch(Throwable $e){}};
 foreach($xp->query('//img') as $img){
  foreach(['data-original','data-src','data-lazy-src','data-lazy','data-url','data-image','data-echo','src'] as $a)if($img->hasAttribute($a))$add($img->getAttribute($a));
  foreach(['data-srcset','srcset'] as $a){$set=$img->getAttribute($a);if(!$set)continue;$choices=[];foreach(explode(',',$set) as $choice)if(preg_match('/^\s*(\S+)\s*(\d+(?:\.\d+)?[wx])?\s*$/',$choice,$m))$choices[]=['url'=>$m[1],'size'=>isset($m[2])?(float)$m[2]:1];usort($choices,fn($a,$b)=>$b['size']<=>$a['size']);foreach($choices as $c)$add($c['url']);}
 }
 foreach($xp->query('//picture/source[@srcset]') as $source){foreach(explode(',',$source->getAttribute('srcset')) as $part)if(preg_match('/^\s*(\S+)/',$part,$m))$add($m[1]);}
 foreach($xp->query('//meta[@property="og:image" or @name="twitter:image" or @itemprop="image"]') as $meta)$add($meta->getAttribute('content'));
 // Static CSS backgrounds and public embedded image strings, never scripts.
 preg_match_all('~url\(\s*["\x27]?([^\)"\x27]+)~i',$html,$matches);foreach(array_slice($matches[1],0,20) as $url)$add($url);
 if(count($found)<8){$normalized=str_replace(['\\/','\\u002F','\\u003A'],['/','/',':'],$html);preg_match_all('~(?:https?:)?//[^"\x27<>\s\\\\]{5,400}\.(?:jpe?g|png|webp|gif)(?:\?[^"\x27<>\s\\\\]{0,300})?~i',$normalized,$matches);foreach(array_slice($matches[0],0,24) as $url)$add($url);}
 return array_keys($found);
}
function load_scene(string $url,bool $preferMobile=false):array{
 if(trim($url)===''||$url==='demo')return demo_scene();if(!extension_loaded('dom'))fail('请启用 PHP dom 扩展。',503);if(!preg_match('~^[a-z]+://~i',$url))$url='https://'.$url;
 $requested=$url;$deadline=microtime(true)+24;[$html,$type,$final]=fetch_public($url,2000000,6,'',$deadline,$preferMobile);[$doc,$xp,$html]=import_document($html,$type);$texts=import_texts($xp);$warnings=[];$fallback=$preferMobile&&$final!==$requested&&same_mobile_site($requested,$final)&&preg_match('~//(?:m|h5|mobile)\.~',$final)===1;
 if($preferMobile||!$texts){
  $alternate=mobile_page_url($final,$xp);
  if($alternate&&microtime(true)<$deadline-8){try{[$mobile,$mt,$mf]=fetch_public($alternate,2000000,5,'',$deadline,true);[$md,$mx,$mobile]=import_document($mobile,$mt);$mb=import_texts($mx);$description=trim($mx->evaluate('string(//meta[@name="description"]/@content)'));if(same_mobile_site($requested,$mf)&&($mb||$description!=='')){[$doc,$xp,$html,$texts,$final]=[$md,$mx,$mobile,$mb,$mf];$fallback=true;$warnings[]=$preferMobile?'已优先使用同站公开手机版/H5内容。':'原首页依赖脚本，已使用同站公开移动版内容。';}}catch(Throwable $e){if($preferMobile)$warnings[]='未读到可用的独立手机页，已保留原站公开内容。';}}
 }
 $title=cut(trim($xp->evaluate('string(//title)')),60)?:url_parts($final)['host'];
 if(!$texts){$description=trim($xp->evaluate('string(//meta[@name="description"]/@content)'));if($description!==''){$texts=[['type'=>'text','text'=>cut($description,220)]];$warnings[]='该页面依赖脚本，目前只能载入公开标题、简介和可读取的配图。';}else fail('没有读到公开页面内容；此网站可能需要登录或依赖脚本。');}
 $candidates=image_candidates($xp,$html,$final);$images=[];$seen=[];$failed=0;$attempts=0;$imageDeadline=min($deadline,microtime(true)+9);
 if(extension_loaded('gd'))foreach($candidates as $candidate){
  if(count($images)>=8||$attempts>=16||microtime(true)>=$imageDeadline)break;$attempts++;$details=[];$asset=cache_image($candidate,$final,$details,$imageDeadline);
  if($asset&&!isset($seen[$asset])){$seen[$asset]=true;$images[]=['type'=>'image','asset'=>$asset,'width'=>$details['width'],'height'=>$details['height']];}elseif(!$asset)$failed++;
 }
 elseif($candidates)$warnings[]='服务器暂不支持图片处理，目前只载入文字。';
 $blocks=[];$groups=array_chunk($images,3);if($groups)$blocks[]=['type'=>'image-row','items'=>array_shift($groups)];
 foreach($texts as $i=>$text){$blocks[]=$text;if(($i%2)===1&&$groups)$blocks[]=['type'=>'image-row','items'=>array_shift($groups)];}
 foreach($groups as $group)$blocks[]=['type'=>'image-row','items'=>$group];
 $scene=make_scene($blocks,$title,$final);$actual=[];foreach($scene['nodes'] as $node)if($node['type']==='image')$actual[$node['asset']]=true;
 if(!$actual&&$candidates)$warnings[]='该页图片未能读取，已保留可读取的文字。';elseif(!$candidates)$warnings[]='当前首页没有独立照片文件，已载入实际存在的文字内容。';
 $scene['importReport']=['requested'=>$requested,'resolved'=>$final,'mobileRequested'=>$preferMobile,'mobileFallback'=>$fallback,'imageCandidates'=>count($candidates),'imagesLoaded'=>count($actual),'attempted'=>$attempts,'failed'=>$failed,'warnings'=>$warnings];return $scene;
}
