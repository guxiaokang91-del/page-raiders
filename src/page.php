<?php
declare(strict_types=1);

function page_store(PDO $db):void{
 $db->exec('CREATE TABLE IF NOT EXISTS web_pages(token TEXT PRIMARY KEY,source TEXT NOT NULL,mobile INTEGER NOT NULL,html_file TEXT NOT NULL,targets_file TEXT NOT NULL,created REAL NOT NULL,resource_count INTEGER NOT NULL DEFAULT 0);CREATE TABLE IF NOT EXISTS web_resources(hash TEXT PRIMARY KEY,mime TEXT NOT NULL,size INTEGER NOT NULL,created REAL NOT NULL);CREATE TABLE IF NOT EXISTS web_page_resources(token TEXT NOT NULL,hash TEXT NOT NULL,PRIMARY KEY(token,hash));');
}
function page_api_url():string{
 $host=$_SERVER['HTTP_HOST']??'127.0.0.1:19761';if(!preg_match('/^[a-z0-9.-]+(?::[0-9]{1,5})?$/iD',$host))fail('主机地址不正确。');$https=(!empty($_SERVER['HTTPS'])&&$_SERVER['HTTPS']!=='off')||($_SERVER['SERVER_PORT']??'')==='443';$path=rtrim(str_replace('\\','/',dirname($_SERVER['SCRIPT_NAME']??'/api.php')),'/');return ($https?'https':'http').'://'.$host.$path.'/api.php';
}
function page_record(PDO $db,string $token):array{
 if(!preg_match('/^[a-f0-9]{32}$/D',$token))fail('网页快照不存在。',404);$now=microtime(true);$q=$db->prepare('SELECT * FROM web_pages WHERE token=? AND created>?');$q->execute([$token,$now-7200]);$page=$q->fetch(PDO::FETCH_ASSOC);if(!$page)fail('网页快照已过期，请重新载入。',404);if($page['created']<$now-60)$db->prepare('UPDATE web_pages SET created=? WHERE token=?')->execute([$now,$token]);return $page;
}
function page_resource_url(string $token,string $base,string $reference):string{
 $reference=trim(html_entity_decode($reference,ENT_QUOTES|ENT_HTML5,'UTF-8'));if(str_starts_with($reference,'data:image/')||str_starts_with($reference,'data:font/'))return $reference;if($reference===''||$reference[0]==='#')return $reference;
 try{$url=absolute_url($base,$reference);url_parts($url);return page_api_url().'?resource='.rawurlencode($url).'&view='.$token;}catch(Throwable $e){return '';}
}
function page_css(string $css,string $base,string $token):string{
 $css=preg_replace('/expression\s*\([^;}]*/i','',$css)??'';
 $css=preg_replace_callback('~url\(\s*(["\x27]?)(.*?)\1\s*\)~is',fn($m)=>'url("'.str_replace('"','%22',page_resource_url($token,$base,$m[2])).'")',$css)??'';
 return preg_replace_callback('~@import\s+(["\x27])([^"\x27]+)\1~i',fn($m)=>'@import "'.page_resource_url($token,$base,$m[2]).'"',$css)??'';
}
function original_page_scene(string $url,bool $mobile):array{
 if(!preg_match('~^https?://~i',$url))$url='https://'.$url;$requested=$url;$deadline=microtime(true)+18;[$html,$type,$final]=fetch_public($url,2000000,6,'',$deadline,$mobile);[$doc,$xp]=import_document($html,$type);$mobileUsed=false;$warnings=[];
 if($mobile){$alternate=mobile_page_url($final,$xp);if($alternate){try{[$candidate,$ct,$cf]=fetch_public($alternate,2000000,5,'',$deadline,true);[$cd,$cx]=import_document($candidate,$ct);if(same_mobile_site($requested,$cf)&&mb_strlen(trim($cx->evaluate('string(//body)')))>60){[$doc,$xp,$html,$final]=[$cd,$cx,$candidate,$cf];$mobileUsed=true;}}catch(Throwable $e){$warnings[]='独立手机页无法读取，保留原站公开页面。';}}}
 return cache_original_document($doc,$xp,$requested,$final,$mobile,$mobileUsed,$warnings);
}
function page_srcset(string $value,string $base,string $token):string{
 $items=[];foreach(explode(',',$value) as $part)if(preg_match('/^\s*(\S+)(?:\s+(\d+(?:\.\d+)?[wx]))?\s*$/',$part,$m)){$url=page_resource_url($token,$base,$m[1]);if($url!=='')$items[]=$url.(isset($m[2])?' '.$m[2]:'');}return implode(', ',$items);
}
function page_responsive_image(DOMElement $element,string $base,string $token):void{
 foreach(['data-srcset','data-lazy-srcset','data-original-srcset','srcset'] as $attribute){
  $srcset=page_srcset($element->getAttribute($attribute),$base,$token);
  if($srcset!=='')break;
 }
 if($srcset!=='')$element->setAttribute('srcset',$srcset);else $element->removeAttribute('srcset');
 $sizes=trim($element->getAttribute('data-sizes'));
 if($sizes!==''&&strtolower($sizes)!=='auto')$element->setAttribute('sizes',$sizes);
}
function cache_original_document(DOMDocument $doc,DOMXPath $xp,string $requested,string $final,bool $mobile,bool $mobileUsed=false,array $warnings=[]):array{
 $title=cut(trim($xp->evaluate('string(//title)')),80)?:url_parts($final)['host'];$scripts=$xp->query('//script')->length;
 if($xp->query('//*')->length>24000)fail('这个网页结构过大，暂不能完整载入。请选择较短的页面。');
 $resourceBase=$final;$baseHref=trim($xp->evaluate('string(//base/@href)'));if($baseHref!==''){try{$resourceBase=absolute_url($final,$baseHref);url_parts($resourceBase);}catch(Throwable $e){$resourceBase=$final;}}
 foreach(iterator_to_array($xp->query('//script|//base|//object|//embed|//iframe|//meta[@http-equiv]|//link[not(translate(@rel,"ABCDEFGHIJKLMNOPQRSTUVWXYZ","abcdefghijklmnopqrstuvwxyz")="stylesheet")]')) as $element)$element->parentNode?->removeChild($element);
 // Static, complete HTML snapshot: original scripts never run beside account data.
 foreach(iterator_to_array($xp->query('//*')) as $element){
  foreach(iterator_to_array($element->attributes) as $attribute){$name=strtolower($attribute->name);if(str_starts_with($name,'on')||str_starts_with($name,'data-raider-')||in_array($name,['nonce','srcdoc','action','formaction','integrity','autofocus'],true))$element->removeAttribute($attribute->name);}
  if($element->hasAttribute('style'))$element->setAttribute('style',page_css($element->getAttribute('style'),$resourceBase,'__PAGE_TOKEN__'));
  if($element->nodeName==='a'){$element->removeAttribute('href');$element->removeAttribute('target');}
  if($element->nodeName==='style'){$css=page_css($element->textContent,$resourceBase,'__PAGE_TOKEN__');while($element->firstChild)$element->removeChild($element->firstChild);$element->appendChild($doc->createTextNode($css));}
 }
 $token=bin2hex(random_bytes(16));$targets=[];$i=0;
 foreach(iterator_to_array($xp->query('//body//text()[normalize-space()!="" and not(ancestor::style or ancestor::script or ancestor::noscript or ancestor::textarea or ancestor::svg)]')) as $text){
  $parts=preg_split('/(\s+)/u',$text->nodeValue,32001,PREG_SPLIT_DELIM_CAPTURE);if(!$parts||count($parts)>=32001)fail('这个网页文字目标过多，暂不能完整载入。');$fragment=$doc->createDocumentFragment();
  foreach($parts as $part){if(trim($part)===''){$fragment->appendChild($doc->createTextNode($part));continue;}$ascii=preg_match('/^[\x20-\x7e]+$/D',$part);if($i+($ascii?1:mb_strlen($part))>16000)fail('这个网页文字目标过多，暂不能完整载入。');foreach($ascii?[$part]:mb_str_split($part) as $piece){$key='t'.($i++);$span=$doc->createElement('raider-text');$span->setAttribute('data-raider-target',$key);$span->appendChild($doc->createTextNode($piece));$fragment->appendChild($span);$targets[$key]=['type'=>'text','text'=>cut($piece,120)];}}
  $text->parentNode->replaceChild($fragment,$text);
 }
 foreach(iterator_to_array($xp->query('//body//img|//body//svg|//body//video')) as $element){
  $proxy='';
  if($element->nodeName==='img'){
   foreach(['data-original','data-src','data-lazy-src','data-lazy','data-url','data-image','data-echo','src'] as $attribute){
    $value=trim($element->getAttribute($attribute));
    if($value===''||str_starts_with($value,'data:'))continue;
    $proxy=page_resource_url($token,$resourceBase,$value);
    if($proxy!=='')break;
   }
   page_responsive_image($element,$resourceBase,$token);
  }
  if($element->nodeName==='video'){
   $proxy=page_resource_url($token,$resourceBase,$element->getAttribute('poster'));
   $element->removeAttribute('src');$element->removeAttribute('autoplay');$element->removeAttribute('controls');
  }
  $key='i'.($i++);$element->setAttribute('data-raider-target',$key);$element->removeAttribute('loading');$element->removeAttribute('decoding');
  if($proxy!=='')$element->setAttribute($element->nodeName==='video'?'poster':'src',$proxy);
  $targets[$key]=['type'=>'image','imageUrl'=>$proxy];
 }
 foreach(iterator_to_array($xp->query('//link[@rel="stylesheet"]')) as $link){$link->setAttribute('href',page_resource_url($token,$resourceBase,$link->getAttribute('href')));$link->setAttribute('crossorigin','anonymous');}
 foreach(iterator_to_array($xp->query('//picture/source')) as $source)page_responsive_image($source,$resourceBase,$token);
 foreach(iterator_to_array($xp->query('//body//*[not(@data-raider-target) and not(self::img or self::svg or self::video)]')) as $element){$key='b'.($i++);$element->setAttribute('data-raider-background',$key);$targets[$key]=['type'=>'background'];}
 $body=$doc->getElementsByTagName('body')->item(0);if(!$body)fail('没有读取到完整HTML正文。');$readable=implode('',array_map(fn($target)=>$target['text']??'',$targets));$imageCount=count(array_filter($targets,fn($target)=>$target['type']==='image'));
 if(mb_strlen(trim($readable))<60&&$scripts>3&&$imageCount<4)fail('此页正文依赖外站脚本生成，纯PHP暂不能生成完整网页。请换一个公开可读取的页面。');
 if(count($targets)>16000)fail('这个网页结构过大，暂不能完整载入。请选择较短的页面。');
 $html=str_replace('__PAGE_TOKEN__',$token,$doc->saveHTML());$dir=data_dir().'/pages';if(!is_dir($dir)&&!mkdir($dir,0700,true))fail('无法保存网页快照。',503);
 $db=store();$old=$db->prepare('SELECT token,html_file,targets_file FROM web_pages WHERE created<?');$old->execute([microtime(true)-7200]);foreach($old as $row){foreach(['html_file','targets_file'] as $field){$path=$dir.'/'.$row[$field];if(is_file($path)&&!is_link($path))unlink($path);}$db->prepare('DELETE FROM web_page_resources WHERE token=?')->execute([$row['token']]);$db->prepare('DELETE FROM web_pages WHERE token=?')->execute([$row['token']]);}
 $bytes=(int)$db->query('SELECT count(*) FROM web_pages')->fetchColumn();if($bytes>=80)fail('网页快照数量已满，请稍后重试。',503);$targetJson=json_encode($targets,JSON_UNESCAPED_UNICODE);$stored=0;foreach($db->query('SELECT html_file,targets_file FROM web_pages') as $row)foreach(['html_file','targets_file'] as $field){$path=$dir.'/'.$row[$field];if(is_file($path))$stored+=filesize($path);}if($stored+strlen($html)+strlen($targetJson)>64000000)fail('整页快照缓存已满，请稍后重试。',503);
 file_put_contents($dir.'/'.$token.'.html',$html,LOCK_EX);file_put_contents($dir.'/'.$token.'.json',$targetJson,LOCK_EX);$db->prepare('INSERT INTO web_pages(token,source,mobile,html_file,targets_file,created) VALUES(?,?,?,?,?,?)')->execute([$token,$final,(int)$mobile,$token.'.html',$token.'.json',microtime(true)]);
 $viewportWidth=$mobile?390:1200;
 $warnings[]='完整载入原站可读取的HTML与样式，外站脚本、登录和视频交互不执行。';return ['mode'=>'original','version'=>0,'layoutReady'=>false,'pageToken'=>$token,'requestedSource'=>$requested,'title'=>$title,'source'=>$final,'width'=>$viewportWidth,'viewportWidth'=>$viewportWidth,'viewportHeight'=>$mobile?680:800,'height'=>1100,'nodes'=>[],'targetCandidates'=>count($targets),'importReport'=>['requested'=>$requested,'resolved'=>$final,'mobileRequested'=>$mobile,'mobileFallback'=>$mobileUsed,'imagesLoaded'=>0,'imageCandidates'=>count(array_filter($targets,fn($t)=>$t['type']==='image')),'warnings'=>$warnings]];
}
function output_original_page(PDO $db,string $token):never{
 $page=page_record($db,$token);$file=data_dir().'/pages/'.$page['html_file'];if(!is_file($file))fail('网页快照文件不存在。',404);$origin=parse_url(page_api_url());$origin=$origin['scheme'].'://'.$origin['host'].(isset($origin['port'])?':'.$origin['port']:'');
 header('Content-Type: text/html; charset=utf-8');header("Content-Security-Policy: sandbox allow-scripts; default-src 'none'; script-src 'nonce-$token'; style-src $origin 'unsafe-inline'; img-src $origin data:; font-src $origin data:; connect-src $origin; object-src 'none'; frame-src 'none'; base-uri 'none'; form-action 'none'; frame-ancestors 'self'");header('Cache-Control: private,no-store');
 $html=file_get_contents($file);$config=json_encode(['token'=>$token,'origin'=>$origin],JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT);$bridge='<script nonce="'.$token.'">window.__RAIDERS_PAGE='.$config.';'.file_get_contents(dirname(__DIR__).'/public/assets/page-bridge.js').'</script>';$css='<style>html{scroll-behavior:auto!important}body{pointer-events:none!important}*{animation:none!important;transition:none!important}[data-raider-hidden]{visibility:hidden!important}</style>';
 $html=preg_replace('~</head>~i',$css.'</head>',$html,1)??$html;$at=strripos($html,'</body>');echo $at===false?$html.$bridge:substr_replace($html,$bridge,$at,0);exit;
}
function output_page_resource(PDO $db,string $token,string $url):never{
 $page=page_record($db,$token);url_parts($url);rate($db,'page-resource',1000,[]);$key=hash('sha256',$url.'|'.$page['mobile']);$dir=data_dir().'/page-resources';$q=$db->prepare('SELECT mime FROM web_resources WHERE hash=? AND created>?');$q->execute([$key,microtime(true)-7200]);$mime=$q->fetchColumn();$path=$dir.'/'.$key.'.bin';
 $db->exec('BEGIN IMMEDIATE');try{$q=$db->prepare('SELECT 1 FROM web_page_resources WHERE token=? AND hash=?');$q->execute([$token,$key]);if(!$q->fetchColumn()){$q=$db->prepare('UPDATE web_pages SET resource_count=resource_count+1 WHERE token=? AND resource_count<240');$q->execute([$token]);if(!$q->rowCount())fail('整页资源数量超出上限。',429);$db->prepare('INSERT OR IGNORE INTO web_page_resources VALUES(?,?)')->execute([$token,$key]);}$db->exec('COMMIT');}catch(Throwable $e){$db->exec('ROLLBACK');throw $e;}
 if(!$mime||!is_file($path)){
  [$body,$type,$final]=fetch_public($url,2500000,6,$page['source'],microtime(true)+8,(bool)$page['mobile']);$mime=explode(';',$type)[0]?:'application/octet-stream';
  if(!is_dir($dir)&&!mkdir($dir,0700,true))fail('资源缓存不可写。',503);
  $old=$db->prepare('SELECT hash FROM web_resources WHERE created<?');$old->execute([microtime(true)-7200]);foreach($old as $r){$p=$dir.'/'.$r['hash'].'.bin';if(is_file($p)&&!is_link($p))unlink($p);if(is_file($p.'.json')&&!is_link($p.'.json'))unlink($p.'.json');$db->prepare('DELETE FROM web_resources WHERE hash=?')->execute([$r['hash']]);}
  $db->exec('BEGIN IMMEDIATE');try{$usage=$db->query('SELECT count(*) AS n,coalesce(sum(size),0) AS bytes FROM web_resources')->fetch(PDO::FETCH_ASSOC);if((int)$usage['n']>=600||(int)$usage['bytes']+strlen($body)>96000000)fail('整页资源缓存已满，请稍后再试。',503);$db->prepare('INSERT OR REPLACE INTO web_resources VALUES(?,?,?,?)')->execute([$key,$mime,strlen($body),microtime(true)]);$db->exec('COMMIT');}catch(Throwable $e){$db->exec('ROLLBACK');throw $e;}
  $temp=$dir.'/.resource-'.bin2hex(random_bytes(8));file_put_contents($temp,$body,LOCK_EX);rename($temp,$path);file_put_contents($path.'.json',json_encode(['source'=>$final]),LOCK_EX);
 }
 if(!preg_match('~^[a-z0-9.+-]+/[a-z0-9.+-]+$~iD',$mime))$mime='application/octet-stream';header('Content-Type: '.$mime);header("Content-Security-Policy: sandbox; default-src 'none'; script-src 'none'; style-src 'unsafe-inline'; form-action 'none'");header('Access-Control-Allow-Origin: *');header('Cross-Origin-Resource-Policy: cross-origin');header('Cache-Control: public,max-age=3600');if($mime==='text/css'){$meta=is_file($path.'.json')?json_decode(file_get_contents($path.'.json'),true):[];echo page_css(file_get_contents($path),$meta['source']??$url,$token);}else readfile($path);exit;
}
function accept_page_layout(PDO $db,array $scene,array $layout):array{
 if(($scene['mode']??'')!=='original')fail('此场景不使用原网页布局。');if($scene['layoutReady'])return $scene;$page=page_record($db,$scene['pageToken']);$targets=json_decode(file_get_contents(data_dir().'/pages/'.$page['targets_file']),true);
 $rects=$layout['nodes']??null;$height=$layout['height']??null;$width=$layout['width']??null;if(!is_array($rects)||count($rects)<1||count($rects)>8000||!is_numeric($height)||$height<100||$height>100000||!is_numeric($width)||$width<$scene['width']||$width>3600)fail('整页布局尺寸不支持，未截取部分内容。');$nodes=[];$seen=[];
 foreach($rects as $r){if(!is_array($r))fail('网页目标格式不正确。');$key=$r['key']??null;if(!is_string($key)||isset($seen[$key])||!isset($targets[$key]))fail('网页目标不正确。');$target=$targets[$key];$seen[$key]=true;foreach(['x','y','w','h'] as $field)if(!isset($r[$field])||!is_numeric($r[$field])||!is_finite((float)$r[$field]))fail('网页坐标不正确。');
  if($r['x']< -100||$r['y']< -100||$r['w']<.5||$r['h']<.5||$r['x']+$r['w']>$width+200||$r['y']+$r['h']>$height+200)fail('网页目标超出布局。');
  $node=['id'=>count($nodes),'key'=>$key,'type'=>$target['type']==='text'?'text':'image','background'=>$target['type']==='background','solid'=>$target['type']!=='background','x'=>(float)$r['x'],'y'=>(float)$r['y'],'w'=>(float)$r['w'],'h'=>(float)$r['h'],'hp'=>$target['type']==='text'?1:2,'font'=>(int)num($r['font']??20,6,120),'color'=>is_string($r['color']??null)&&preg_match('/^#[a-f0-9]{6}$/iD',$r['color'])?$r['color']:'#233c31'];
  if($target['type']==='text')$node['text']=$target['text'];else{$node+=['asset'=>$key,'imageUrl'=>$target['imageUrl']??'','sx'=>0,'sy'=>0,'sw'=>1,'sh'=>1];}$nodes[]=$node;
 }
 $scene['nodes']=$nodes;$scene['width']=(int)ceil($width);$scene['height']=(int)ceil(max(500,$height+60));$scene['layoutReady']=true;$scene['version']=1;$scene['spawn']=['x'=>120,'y'=>40];foreach($nodes as $node)if($node['solid']&&$node['y']>=35&&$node['w']>20){$scene['spawn']=['x'=>max(14,min($width-14,$node['x']+min(50,$node['w']/2))),'y'=>max(20,min(120,$node['y']-24))];break;}$scene['importReport']['imagesLoaded']=count(array_filter($nodes,fn($n)=>$n['type']==='image'&&!$n['background']));return $scene;
}
