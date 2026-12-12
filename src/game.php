<?php
declare(strict_types=1);
const MAX_PLAYERS=4;
const PAGE_SIDE_MARGIN=96;
const WEAPONS=['pistol'=>[0.22,1],'smg'=>[0.10,1],'shotgun'=>[0.65,1],'rocket'=>[0.95,3]];
class GameError extends RuntimeException {}
function fail(string $s,int $code=400):never{throw new GameError($s,$code);}
function cut(string $s,int $n):string{return mb_substr(preg_replace('/[\x00-\x1f\x7f]/u','',$s)??'',0,$n);}
function nickname(mixed $s):string{return trim(cut(is_string($s)?$s:'',12))?:'突击队员';}
function num(mixed $n,float $min,float $max):float{return (is_int($n)||is_float($n))&&is_finite((float)$n)?max($min,min($max,(float)$n)):$min;}
function data_dir():string{return getenv('WEB_BLASTER_DATA_DIR')?:dirname(__DIR__).'/var';}
function store():PDO{
 if(!class_exists('PDO')||!in_array('sqlite',PDO::getAvailableDrivers(),true))fail('当前网站 PHP 未启用 pdo_sqlite 扩展，请启用后重启对应 PHP 服务。',503);
 if(!extension_loaded('mbstring'))fail('当前网站 PHP 未启用 mbstring 扩展。',503);
 $dir=data_dir();if(!is_dir($dir)&&!@mkdir($dir,0700,true))fail('无法创建 var 数据目录，请给网站 PHP 用户写入权限。',503);
 if(!is_writable($dir)||(is_file($dir.'/game.sqlite')&&!is_writable($dir.'/game.sqlite')))fail('var 目录或 game.sqlite 不可写，请检查网站 PHP 用户权限。',503);
 $db=new PDO('sqlite:'.$dir.'/game.sqlite',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
 // Rooms are short-lived game state, not financial records. WAL NORMAL retains
 // atomic transactions while avoiding a disk flush for each movement packet.
 $db->exec('PRAGMA busy_timeout=3000; PRAGMA journal_mode=WAL; PRAGMA synchronous=NORMAL; CREATE TABLE IF NOT EXISTS rooms(code TEXT PRIMARY KEY,scene TEXT NOT NULL,state TEXT NOT NULL,updated REAL NOT NULL); CREATE TABLE IF NOT EXISTS limits(k TEXT PRIMARY KEY,n INTEGER NOT NULL,until REAL NOT NULL);');economy_store($db);page_store($db);tuning_store($db);analytics_store($db);return $db;
}
function rate(PDO $db,string $kind,int $limit,array $input):void{
 $now=microtime(true);$who=$kind==='sync'?($input['token']??''):($_SERVER['REMOTE_ADDR']??'local');$key=hash('sha256',$who.'|'.$kind.'|'.floor($now/60));
 // BaoTa may link PHP 8.2 to SQLite 3.7.17. Keep the whole counter update
 // atomic without requiring SQLite's newer UPSERT or RETURNING syntax.
 $db->exec('BEGIN IMMEDIATE');
 try{
  $db->prepare('INSERT OR IGNORE INTO limits(k,n,until) VALUES(?,0,?)')->execute([$key,$now+120]);
  $db->prepare('UPDATE limits SET n=n+1 WHERE k=?')->execute([$key]);
  $q=$db->prepare('SELECT n FROM limits WHERE k=?');$q->execute([$key]);$count=(int)$q->fetchColumn();
  $db->prepare('DELETE FROM limits WHERE until < ?')->execute([$now]);$db->prepare('DELETE FROM rooms WHERE updated < ?')->execute([$now-7200]);
  $db->exec('COMMIT');
 }catch(Throwable $e){$db->exec('ROLLBACK');throw $e;}
 if($count>$limit)fail('操作太频繁，请稍后重试。',429);
}
function url_parts(string $url):array{
 if(strlen($url)>2048||preg_match('/[\x00-\x20\\\\]/',$url))fail('网址格式不正确。');$a=parse_url($url);
 if(!$a||!in_array(strtolower($a['scheme']??''),['http','https'],true)||empty($a['host'])||isset($a['user'])||isset($a['pass']))fail('仅支持公开 HTTP 或 HTTPS 网址。');
 $a['scheme']=strtolower($a['scheme']);$host=strtolower($a['host']);$port=$a['port']??($a['scheme']==='https'?443:80);
 if(!in_array($port,[80,443],true)||!preg_match('/^[a-z0-9.-]+$/D',$host)||str_ends_with($host,'.local')||!str_contains($host,'.'))fail('仅支持公开网站的标准端口。');$a['host']=$host;$a['port']=$port;return $a;
}
function public_ips(string $host):array{
 $ips=filter_var($host,FILTER_VALIDATE_IP)?[$host]:gethostbynamel($host);if(!$ips)fail('无法解析网站。');
 foreach($ips as $ip)if(!filter_var($ip,FILTER_VALIDATE_IP,FILTER_FLAG_NO_PRIV_RANGE|FILTER_FLAG_NO_RES_RANGE)||preg_match('/^(0\.|127\.|169\.254\.|100\.(6[4-9]|[7-9][0-9]|1[01][0-9]|12[0-7])\.|192\.0\.0\.|198\.(18|19)\.)/',$ip))fail('不能载入本机、内网或保留地址。');return $ips;
}
function absolute_url(string $base,string $ref):string{
 $ref=trim(html_entity_decode($ref,ENT_QUOTES|ENT_HTML5,'UTF-8'));if(preg_match('~^https?://~i',$ref))return $ref;$a=url_parts($base);$origin=$a['scheme'].'://'.$a['host'].(($a['scheme']==='https'&&$a['port']===443)||($a['scheme']==='http'&&$a['port']===80)?'':':'.$a['port']);
 if(str_starts_with($ref,'//'))return $a['scheme'].':'.$ref;if(preg_match('/^[a-z][a-z0-9+.-]*:/i',$ref))fail('不支持的网址类型。');if(str_starts_with($ref,'?'))return $origin.($a['path']??'/').$ref;if($ref===''||$ref[0]==='#')return preg_replace('/#.*$/','',$base);
 $path=$ref[0]==='/'?$ref:preg_replace('~[^/]*$~','',$a['path']??'/').$ref;$parts=[];foreach(explode('/',$path) as $part){if($part==='..')array_pop($parts);elseif($part!=='.'&&$part!=='')$parts[]=$part;}return $origin.'/'.implode('/',$parts);
}
require_once __DIR__.'/import.php';
require_once __DIR__.'/loot.php';
require_once __DIR__.'/ballistics.php';
require_once __DIR__.'/economy.php';
require_once __DIR__.'/settings.php';
require_once __DIR__.'/page.php';
require_once __DIR__.'/result.php';
require_once __DIR__.'/collision.php';
require_once __DIR__.'/hazards.php';
require_once __DIR__.'/analytics.php';
function make_scene(array $blocks,string $title,string $source):array{
 $nodes=[];$add=function(array $n)use(&$nodes){if(count($nodes)<1100){$n['id']=count($nodes);$n['hp']=$n['type']==='image'?2:1;$nodes[]=$n;}};
 $text=function(string $s,float $x,float $y,int $font,int $width,string $color='#243c32')use($add):float{
  $start=$x;$line=$font*1.5;foreach(mb_str_split(cut($s,300)) as $char){$cw=preg_match('/[\x{2e80}-\x{ffff}]/u',$char)?$font:$font*.61;if($x+$cw>$start+$width){$x=$start;$y+=$line;}if(trim($char)!=='')$add(['type'=>'text','text'=>$char,'x'=>round($x,1),'y'=>$y,'w'=>round($cw,1),'h'=>$font*1.2,'font'=>$font,'color'=>$color]);$x+=$cw;}return $y+$line;
 };
 $text('FIELDNOTES / 网络观察站',80,52,20,1040,'#42534d');$text('探索   图像   灵感   关于我们',730,56,16,400,'#6b7280');$y=$text($title,80,150,48,1030,'#172d28')+28;$text('一页灵感，无限可能。',82,$y,20,1000,'#6b7280');$y+=70;
 $placeImage=function(array $b,float $left,float $top,float $maxWidth,float $maxHeight)use($add):float{
  $ratio=isset($b['width'],$b['height'])&&$b['height']>0?$b['width']/$b['height']:4;$width=min($maxWidth,$maxHeight*$ratio);$height=$width/$ratio;$left+=($maxWidth-$width)/2;$cols=max(1,(int)ceil($width/80));$rows=max(1,(int)ceil($height/52));
  for($r=0;$r<$rows;$r++)for($c=0;$c<$cols;$c++)$add(['type'=>'image','x'=>$left+$c*$width/$cols,'y'=>$top+$r*$height/$rows,'w'=>$width/$cols,'h'=>$height/$rows,'asset'=>$b['asset'],'sx'=>$c/$cols,'sy'=>$r/$rows,'sw'=>1/$cols,'sh'=>1/$rows]);return $height;
 };
 foreach($blocks as $b){if($y>2500||count($nodes)>940)break;
  if($b['type']==='image')$y+=$placeImage($b,80,$y,1040,300)+36;
  elseif($b['type']==='image-row'){$items=array_slice($b['items'],0,3);$slot=1040/max(1,count($items));$rowHeight=0;foreach($items as $i=>$item)$rowHeight=max($rowHeight,$placeImage($item,80+$i*$slot,$y,$slot-16,300));$y+=$rowHeight+36;}
  else{$size=$b['type']==='heading'?30:22;$y=$text($b['text'],80,$y,$size,1030)+24;}
 }
 return ['width'=>1200,'height'=>(int)max(1100,$y+180),'title'=>$title,'source'=>$source,'nodes'=>$nodes];
}
function demo_scene():array{return make_scene([['type'=>'image','asset'=>'orbit'],['type'=>'heading','text'=>'把日常，打成另一种可能。'],['type'=>'text','text'=>'欢迎来到一张可以打碎的网页。跳上文字，飞过图片，瞄准那些一本正经的标题。你的每一枪，朋友都看得见。'],['type'=>'heading','text'=>'今日灵感 / 城市的另一面'],['type'=>'image','asset'=>'city'],['type'=>'text','text'=>'不必赶路，今天只管痛快。选择一把喜欢的武器，和朋友一起，把这一页重新想象。'],['type'=>'heading','text'=>'留一点空白，给新的故事。']],'今天，给互联网松松绑。','内置示例 · 灵感观察站');}
function preset_scene(string $key):?array{
 $presets=[
  'work'=>[
   'title'=>'周一晨会 · KPI 终极复盘周报',
   'source'=>'解压靶场 · 职场周报',
   'blocks'=>[
    ['type'=>'heading','text'=>'【紧急】本周核心抓手与颗粒度对齐'],
    ['type'=>'text','text'=>'请各位在今晚 22:00 前把底层逻辑、顶层设计、闭环打法、赋能路径全部拆解到人。周五需求临时变更，周末麻烦同步响应一下，收到请回复 1。'],
    ['type'=>'image','asset'=>'city'],
    ['type'=>'heading','text'=>'未读群消息 (99+) · 老板正在输入…'],
    ['type'=>'text','text'=>'这个方案再出三版，第一版要大气，第二版要低调奢华，第三版还是改回第一版吧。预算减半，上线时间提前三天，辛苦大家冲刺一下！'],
    ['type'=>'heading','text'=>'今日待办：把这页周报彻底炸掉！'],
   ],
  ],
  'exam'=>[
   'title'=>'高数与英语 · 期末必考压轴真题卷',
   'source'=>'解压靶场 · 期末试卷',
   'blocks'=>[
    ['type'=>'heading','text'=>'一、选择题（每题 5 分，选错倒扣心态）'],
    ['type'=>'text','text'=>'设函数 f(x) 在闭区间 [0, 1] 上连续且可导，求其极限与泰勒展开余项。提示：这道题老师上课明明讲过，但你当时正好低头看了一眼手机。'],
    ['type'=>'image','asset'=>'orbit'],
    ['type'=>'heading','text'=>'二、听力与背诵（以下内容全部要求全文默写）'],
    ['type'=>'text','text'=>'abandon, ability, abnormal, abolish... 距离交卷还有 5 分钟，还有两道证明题和一篇 800 字作文空白。别算了，掏出火箭筒直接交卷！'],
    ['type'=>'heading','text'=>'参考答案：全部清空，满分通过！'],
   ],
  ],
  'ads'=>[
   'title'=>'全网弹窗与账单 · 999+ 待办清理台',
   'source'=>'解压靶场 · 弹窗账单',
   'blocks'=>[
    ['type'=>'heading','text'=>'【限时弹窗】恭喜您获得 0.01 元满减券！'],
    ['type'=>'text','text'=>'仅差 0.001% 即可提现！再邀请 88 位好友助力，或连续签到 365 天。找不到关闭按钮？那个 2 像素的假叉号点下去就会跳去下载 App。'],
    ['type'=>'image','asset'=>'city'],
    ['type'=>'heading','text'=>'本月账单提醒：自动续费已扣款'],
    ['type'=>'text','text'=>'您开通的超级黄金白金至尊会员已自动续费，退订入口藏在设置—隐私—关于—更多—联系人工客服的第六层菜单里。今天不用找了，一炮全轰平！'],
    ['type'=>'heading','text'=>'清净世界，从炸掉广告开始。'],
   ],
  ],
 ];
 if(!isset($presets[$key]))return null;
 $p=$presets[$key];
 $scene=make_scene($p['blocks'],$p['title'],$p['source']);
 $scene['preset']=$key;
 return $scene;
}
function custom_scene(array $spec):array{
 $style=is_string($spec['style']??null)?trim($spec['style']):'banner';
 $templates=[
  'chat'=>[
   'source'=>'自定义靶场 · 聊天记录',
   'defaultTitle'=>'工作群 (99+) · 收到请回复 1',
   'header'=>'【置顶群公告】刚才那版不错，我们再微调 18 个细节',
   'defaultBody'=>'“在吗？周末顺手改一下，周一早八开会要看。” 别回复了，直接把这条聊天记录炸成碎片！',
   'footer'=>'对方正在撤回一条消息……已经晚了！',
   'asset'=>'city',
  ],
  'banner'=>[
   'source'=>'自定义靶场 · 红色大字报',
   'defaultTitle'=>'今日头号目标：把一切烦恼清空！',
   'header'=>'【全员通告】以下内容今日必须彻底物理粉碎',
   'defaultBody'=>'拖延症、焦虑感、画不完的大饼、没完没了的待办清单——今天通通摆上靶场，一发火箭筒解决！',
   'footer'=>'清空之后，世界清净了。',
   'asset'=>'orbit',
  ],
  'exam'=>[
   'source'=>'自定义靶场 · 吐槽试卷',
   'defaultTitle'=>'人生难题终极模拟卷（满分 100）',
   'header'=>'一、送命题（本题占总分 99%，不会也必须硬答）',
   'defaultBody'=>'已知时间不够、精力见底、DDL 就在明天早上八点，求此刻心理阴影面积。解法：拿出霰弹枪直接轰平！',
   'footer'=>'阅卷评语：炸得干脆，直接满分！',
   'asset'=>'orbit',
  ],
  'bill'=>[
   'source'=>'自定义靶场 · 账单清理台',
   'defaultTitle'=>'本月待办与账单 · 999+ 催缴通知',
   'header'=>'【重要提醒】您有一笔“不开心余额”待清零',
   'defaultBody'=>'自动续费、临时加价、隐藏条款、永远点不到的 2 像素关闭按钮……不用找叉号了，直接开火清场！',
   'footer'=>'已全部物理核销。',
   'asset'=>'city',
  ],
 ];
 $tpl=$templates[$style]??$templates['banner'];
 $title=trim(cut(is_string($spec['title']??null)?$spec['title']:'',36));
 if($title==='')$title=$tpl['defaultTitle'];
 $body=trim(cut(is_string($spec['body']??null)?$spec['body']:'',240));
 if($body==='')$body=$tpl['defaultBody'];
 $blocks=[
  ['type'=>'heading','text'=>$tpl['header']],
  ['type'=>'text','text'=>$body],
  ['type'=>'image','asset'=>$tpl['asset']],
  ['type'=>'heading','text'=>$title],
  ['type'=>'text','text'=>'支持最多 4 人联机一起开轰！复制房间链接发给朋友，同屏抢枪、一起把这个目标炸得稀巴烂。'],
  ['type'=>'heading','text'=>$tpl['footer']],
 ];
 $scene=make_scene($blocks,$title,$tpl['source']);
 $scene['preset']='custom';
 $scene['customSpec']=['style'=>isset($templates[$style])?$style:'banner','title'=>$title,'body'=>$body];
 return $scene;
}
function new_player(string $name,int $starterAmmo=DEFAULT_STARTER_PISTOL_AMMO):array{$p=['id'=>bin2hex(random_bytes(4)),'token'=>bin2hex(random_bytes(24)),'name'=>nickname($name),'x'=>120,'y'=>100,'angle'=>0,'weapon'=>'pistol','score'=>0,'pointsEarned'=>0,'deaths'=>0,'health'=>PLAYER_MAX_HEALTH,'colorIndex'=>0,'last'=>microtime(true),'credit'=>1.2,'shotAt'=>microtime(true),'seen'=>[]]+initial_inventory($starterAmmo);ensure_economy_inventory($p);return $p;}

function assign_room_colors(array &$players): void {
 $available=array_fill(0,MAX_PLAYERS,true);
 foreach ($players as &$player) {
  $color=$player['colorIndex']??null;
  if (is_int($color) && isset($available[$color])) unset($available[$color]);
  else unset($player['colorIndex']);
 }
 unset($player);
 foreach ($players as &$player) {
  if (isset($player['colorIndex'])) continue;
  $color=array_key_first($available);
  if ($color===null) break;
  $player['colorIndex']=$color;
  unset($available[$color]);
 }
 unset($player);
}

function public_state(array $s,string $self=''):array{
 $now=microtime(true);$players=[];foreach($s['players'] as $p)if($now-$p['last']<20){$p['accountBound']=isset($p['userId']);$p+=['deaths'=>0,'deathCause'=>null,'health'=>PLAYER_MAX_HEALTH];unset($p['token'],$p['credit'],$p['seen'],$p['shotAt'],$p['userId'],$p['stockAmmo'],$p['loadout'],$p['activityRecorded']);if($p['id']!==$self)unset($p['coins'],$p['gunCounts'],$p['bonusAmmo'],$p['accountBound']);$players[]=$p;}
 $drops=array_values($s['drops']??[]);foreach($drops as &$drop)unset($drop['updated']);unset($drop);$projectiles=array_values($s['projectiles']??[]);
 $nextImpactAt=null;
 foreach ($projectiles as &$projectile) {
  unset($projectile['accountId']);
  foreach ($projectile['paths']??[['duration'=>$projectile['duration'],'done'=>false]] as $path) {
   if ($path['done']) continue;
   $arrives=$projectile['started']+$path['duration'];
   $nextImpactAt=$nextImpactAt===null?$arrives:min($nextImpactAt,$arrives);
  }
 }
 unset($projectile);
 return ['epoch'=>$s['epoch'],'destroyed'=>array_map('intval',array_keys($s['destroyed'])),'hp'=>$s['hp'],'players'=>$players,'events'=>$s['events'],'seq'=>$s['seq'],'host'=>$s['host'],'isPublic'=>!empty($s['public']),'projectiles'=>$projectiles,'nextImpactAt'=>$nextImpactAt,'drops'=>$drops,'pickups'=>$s['pickups']??[],'lootSeq'=>$s['lootSeq']??0,'sceneVersion'=>$s['sceneVersion']??0,'result'=>$s['result']??null,'serverTime'=>$now];
}
function ray_rect(float $x,float $y,float $dx,float $dy,array $n):?float{
 $near=0.0;$far=1400.0;foreach([[$x,$dx,$n['x'],$n['w']],[$y,$dy,$n['y'],$n['h']]] as [$o,$d,$v,$len]){if(abs($d)<.00001){if($o<$v||$o>$v+$len)return null;continue;}$a=($v-$o)/$d;$b=($v+$len-$o)/$d;if($a>$b)[$a,$b]=[$b,$a];$near=max($near,$a);$far=min($far,$b);if($near>$far)return null;}return $near;
}
function settle_projectiles(array &$s,array $scene,float $now,?PDO $db=null):void{
 $flying=[];
 $settings=null;
 foreach($s['projectiles']??[] as $projectile){
  // Finish an already launched pre-update rocket without charging ammunition twice.
  if(!isset($projectile['paths']))$projectile['paths']=[['duration'=>$projectile['duration'],'end'=>$projectile['impacts'][0],'hit'=>null,'done'=>false]];
  foreach($projectile['paths'] as &$path){
   if($path['done']||$now<$projectile['started']+$path['duration'])continue;
   if ($path['hit']!==null && isset($s['destroyed'][$path['hit']],$path['vx'],$path['vy'])) {
    $angle=atan2($path['vy'],$path['vx']);
    $path=ballistic_path($scene,$s['destroyed'],$projectile['x'],$projectile['y'],$angle,$projectile['weapon']);
    if ($now<$projectile['started']+$path['duration']) continue;
   }
   $path['done']=true;
   $hitIds=[];
   if($projectile['weapon']==='rocket')foreach(collision_nodes($scene,$path['end']['x']-100,$path['end']['y']-100,$path['end']['x']+100,$path['end']['y']+100) as $n){$hit=$path['end'];if(nearest_rect_distance($n,$hit['x'],$hit['y'])<100)$hitIds[]=$n['id'];}
   elseif($path['hit']!==null)$hitIds[]=$path['hit'];
   foreach($hitIds as $i){
    if(isset($s['destroyed'][$i])||isset($projectile['damaged'][$i]))continue;
    $projectile['damaged'][$i]=true;
    $node=$scene['nodes'][$i];
    $playerId=$projectile['player'];
    $accountId=$projectile['accountId']??null;
    if ($node['type']==='bomb') detonate_scene_bomb($s,$scene,$i,$playerId,$accountId,$db,$settings);
    else damage_room_target($s,$node,WEAPONS[$projectile['weapon']][1],$playerId,$accountId,$db,$settings);
   }
  }unset($path);
  $projectile['impacts']=array_column($projectile['paths'],'end');
  $projectile['duration']=max(array_column($projectile['paths'],'duration'));
  if(count(array_filter($projectile['paths'],fn($path)=>!$path['done']))){$flying[]=$projectile;continue;}
  $s['seq']++;$s['events'][]=['seq'=>$s['seq'],'kind'=>'impact','id'=>$projectile['id'],'player'=>$projectile['player'],'weapon'=>$projectile['weapon'],'x'=>$projectile['x'],'y'=>$projectile['y'],'angle'=>$projectile['angle'],'impacts'=>$projectile['impacts']];
 }
 $s['projectiles']=$flying;$s['events']=array_slice($s['events'],-60);
}
function apply_shot(array &$s,array $scene,array &$p,array $shot):void{
 $id=$shot['id']??'';$weapon=$shot['weapon']??'';if(!is_string($id)||!preg_match('/^[a-f0-9]{16}$/D',$id)||isset($p['seen'][$id])||!is_string($weapon)||!isset(WEAPONS[$weapon]))return;$p['seen'][$id]=true;if(count($p['seen'])>128)$p['seen']=array_slice($p['seen'],-96,null,true);if(!in_array($weapon,$p['owned'],true)||$p['ammo'][$weapon]<=0||$p['credit']<WEAPONS[$weapon][0])return;
 if(($scene['layoutReady']??true)===false||!empty($s['result'])||(count($scene['nodes'])>0&&count($s['destroyed'])>=count($scene['nodes'])))return;$x=num($shot['x']??0,0,$scene['width']);$y=num($shot['y']??0,0,$scene['height']);if(hypot($x-$p['x'],$y-$p['y'])>180)return;$angle=num($shot['angle']??0,-10,10);
 if(count($s['projectiles']??[])>=64)return;
 $p['credit']-=WEAPONS[$weapon][0];$p['ammo'][$weapon]--;
 if($weapon==='pistol'&&$p['bonusAmmo']>0)$p['bonusAmmo']--;else $p['stockAmmo'][$weapon]--;
 $paths=[];foreach($weapon==='shotgun'?[-.12,-.06,0,.06,.12]:[0] as $spread)$paths[]=ballistic_path($scene,$s['destroyed'],$x,$y,$angle+$spread,$weapon);
 $impacts=array_column($paths,'end');$duration=max(array_column($paths,'duration'));$now=microtime(true);
 $clientTime=$shot['at']??null;
 $started=is_numeric($clientTime)&&is_finite((float)$clientTime)?max($now-.18,min($now,(float)$clientTime)):$now;
 $projectile=['id'=>$id,'player'=>$p['id'],'accountId'=>$p['userId']??null,'weapon'=>$weapon,'x'=>$x,'y'=>$y,'angle'=>$angle,'impacts'=>$impacts,'paths'=>$paths,'started'=>$started,'duration'=>$duration];
 $s['projectiles'][]=$projectile;$s['seq']++;unset($projectile['accountId']);$s['events'][]=['seq'=>$s['seq'],'kind'=>'launch']+$projectile;$s['events']=array_slice($s['events'],-60);
}

function handle_action(PDO $db,array $in):array{
 foreach(['action','url','name','code','id','token'] as $key)if(isset($in[$key])&&!is_string($in[$key]))fail('请求参数类型错误。');
 if(strlen($in['token']??'')>100)fail('身份格式错误。');
 if(isset($in['mobile'])&&!is_bool($in['mobile']))fail('手机模式参数类型错误。');
 $action=$in['action']??'';$now=microtime(true);
 if ($action==='settings') {
  $settings=tuning_current($db);
  return ['settings'=>$settings]+tuning_catalog($settings);
 }
 if ($action==='track') {
  rate($db,'track',60,$in);
  return record_channel_event($db,$in);
 }
 if(in_array($action,['account','register','login','logout','shop','buy','sell','loadout'],true))return handle_account_action($db,$in);$account=current_account($db);
 if($action==='create'){
  rate($db,'create',6,$in);if((int)$db->query('SELECT count(*) FROM rooms')->fetchColumn()>=80)fail('房间已满，请稍后再来。',503);
  $mobile=($in['mobile']??false)||preg_match('/Android|iPhone|iPad|Mobile/i',$_SERVER['HTTP_USER_AGENT']??'')===1;$url=cut(is_string($in['url']??null)?$in['url']:'',2048);$trimmedUrl=trim($url);
  if(is_array($in['custom']??null))$scene=custom_scene($in['custom']);
  elseif($trimmedUrl===''||$trimmedUrl==='demo')$scene=demo_scene();
  elseif(str_starts_with($trimmedUrl,'preset:')){$scene=preset_scene(substr($trimmedUrl,7))??fail('未知预设靶场。');}
  else $scene=original_page_scene($url,$mobile);$p=new_player($account?$account['name']:nickname($in['name']??''),tuning_current($db)['starterPistolAmmo']);if($account){$p['userId']=$account['id'];hydrate_player_account($db,$p,$account);}$code=strtoupper(substr(bin2hex(random_bytes(6)),0,6));
  $s=['epoch'=>1,'host'=>$p['id'],'public'=>!empty($in['public']),'players'=>[$p['id']=>$p],'destroyed'=>[],'hp'=>[],'events'=>[],'seq'=>0,'projectiles'=>[],'drops'=>[],'pickups'=>[],'lootSeq'=>0];
  $db->prepare('INSERT INTO rooms VALUES(?,?,?,?)')->execute([$code,json_encode($scene,JSON_UNESCAPED_UNICODE),json_encode($s),$now]);return ['code'=>$code,'id'=>$p['id'],'token'=>$p['token'],'scene'=>$scene,'state'=>public_state($s,$p['id']),'account'=>account_public($account)];
 }
 if($action==='quick_join'){
  rate($db,'quick_join',20,$in);
  $exclude=strtoupper(is_string($in['exclude']??null)?$in['exclude']:'');
  $db->exec('BEGIN IMMEDIATE');
  try{
   $stmt=$db->prepare('SELECT code,scene,state,updated FROM rooms WHERE updated>=? ORDER BY updated DESC LIMIT 40');
   $stmt->execute([$now-600]);
   $best=null;$bestCount=-1;
   foreach($stmt as $row){
    if($row['code']===$exclude)continue;
    $candState=json_decode($row['state'],true);
    if(!is_array($candState)||empty($candState['public'])||!empty($candState['result']))continue;
    $candScene=json_decode($row['scene'],true);
    if(!is_array($candScene)||($candScene['layoutReady']??true)===false)continue;
    $activeCount=0;
    foreach($candState['players']??[] as $pl){if($now-($pl['last']??0)<=45)$activeCount++;}
    if($activeCount>=MAX_PLAYERS)continue;
    if($activeCount>$bestCount){$bestCount=$activeCount;$best=['code'=>$row['code'],'scene'=>$candScene,'state'=>$candState];}
   }
   if($best!==null){
    $code=$best['code'];$scene=$best['scene'];$s=$best['state'];
    assign_room_colors($s['players']);
    foreach($s['players'] as $pid=>$old)if($now-$old['last']>45){$s['departed'][$pid]=participant_result($old);unset($s['players'][$pid]);}
    foreach($s['players'] as &$existing)ensure_inventory($existing);unset($existing);
    $p=new_player($account?$account['name']:nickname($in['name']??''),tuning_current($db)['starterPistolAmmo']);
    if(isset($scene['spawn'])){$p['x']=$scene['spawn']['x'];$p['y']=$scene['spawn']['y'];}
    if($account){$p['userId']=$account['id'];hydrate_player_account($db,$p,$account);}
    $id=$p['id'];$s['players'][$id]=$p;assign_room_colors($s['players']);
    if(!isset($s['players'][$s['host']]))$s['host']=$id;
    $db->prepare('UPDATE rooms SET state=?,updated=? WHERE code=?')->execute([json_encode($s),$now,$code]);
    $db->exec('COMMIT');
    return ['code'=>$code,'id'=>$id,'token'=>$s['players'][$id]['token'],'scene'=>$scene,'state'=>public_state($s,$id),'account'=>account_public($account),'matched'=>true];
   }
   if((int)$db->query('SELECT count(*) FROM rooms')->fetchColumn()>=80){$db->exec('ROLLBACK');fail('房间已满，请稍后再来。',503);}
   $keys=['work','exam','ads'];$pick=$keys[random_int(0,count($keys)-1)];
   $scene=preset_scene($pick)??demo_scene();
   $p=new_player($account?$account['name']:nickname($in['name']??''),tuning_current($db)['starterPistolAmmo']);
   if($account){$p['userId']=$account['id'];hydrate_player_account($db,$p,$account);}
   $code=strtoupper(substr(bin2hex(random_bytes(6)),0,6));
   $s=['epoch'=>1,'host'=>$p['id'],'public'=>true,'players'=>[$p['id']=>$p],'destroyed'=>[],'hp'=>[],'events'=>[],'seq'=>0,'projectiles'=>[],'drops'=>[],'pickups'=>[],'lootSeq'=>0];
   $db->prepare('INSERT INTO rooms VALUES(?,?,?,?)')->execute([$code,json_encode($scene,JSON_UNESCAPED_UNICODE),json_encode($s),$now]);
   $db->exec('COMMIT');
   return ['code'=>$code,'id'=>$p['id'],'token'=>$p['token'],'scene'=>$scene,'state'=>public_state($s,$p['id']),'account'=>account_public($account),'matched'=>false];
  }catch(Throwable $e){if($db->inTransaction())$db->exec('ROLLBACK');throw $e;}
 }
 if(!in_array($action,['join','sync','reset','leave','layout','scene','visibility'],true))fail('未知操作。',404);
 $code=strtoupper(is_string($in['code']??null)?$in['code']:'');if(!preg_match('/^[A-F0-9]{6}$/D',$code))fail('请输入六位房间码。');rate($db,$action,$action==='sync'?400:60,$in);$db->exec('BEGIN IMMEDIATE');
 try{
  $q=$db->prepare('SELECT * FROM rooms WHERE code=?');$q->execute([$code]);$row=$q->fetch(PDO::FETCH_ASSOC);if(!$row)fail('房间不存在或已过期。',404);
  $s=json_decode($row['state'],true);assign_room_colors($s['players']);$scene=json_decode($row['scene'],true);$physicsScene=$scene;if(count($scene['nodes'])>600)$physicsScene['_grid']=collision_grid($scene['nodes']);foreach($s['players'] as &$existing)ensure_inventory($existing);unset($existing);settle_projectiles($s,$physicsScene,$now,$db);advance_loot($s,$physicsScene,$now);$id=is_string($in['id']??null)?$in['id']:'';$p=$s['players'][$id]??null;$valid=$p&&is_string($in['token']??null)&&hash_equals($p['token'],$in['token']);
  if($action==='join'&&!$valid){foreach($s['players'] as $pid=>$old)if($now-$old['last']>45){$s['departed'][$pid]=participant_result($old);unset($s['players'][$pid]);}if(count($s['players'])>=MAX_PLAYERS)fail('房间已满（最多四人）。',409);$p=new_player(nickname($in['name']??''),tuning_current($db)['starterPistolAmmo']);if(isset($scene['spawn'])){$p['x']=$scene['spawn']['x'];$p['y']=$scene['spawn']['y'];}$id=$p['id'];$s['players'][$id]=$p;assign_room_colors($s['players']);if(!isset($s['players'][$s['host']]))$s['host']=$id;}
  elseif(!$valid)fail('身份已失效，请重新加入房间。',403);
  if($action==='leave'){$s['departed'][$id]=participant_result($s['players'][$id]);unset($s['players'][$id]);if($s['host']===$id)$s['host']=array_key_first($s['players'])??'';}
  else{
   $p=&$s['players'][$id];$p['last']=$now;hydrate_player_account($db,$p,$account);
   if ($account && $now-($p['activityRecorded']??0)>=60) {
    record_account_activity($db,$account['id'],$now);
    $p['activityRecorded']=$now;
   }
   if ($action==='sync' && ($in['epoch']??0)===$s['epoch']) {
    $state=is_array($in['state']??null)?$in['state']:[];
    $deaths=$p['deaths']??0;
    // A repeated packet from before a respawn cannot move, fire, or collect again.
    if (($state['deaths']??0)===$deaths) {
     $p['credit']=min(1.2,$p['credit']+max(0,$now-$p['shotAt']));
     $p['shotAt']=$now;
     $hasLifeCounter=isset($state['deaths']);
     $minX=$hasLifeCounter ? -PAGE_SIDE_MARGIN : 12;
     $reportedX=$state['x']??$p['x'];
     if ((!is_int($reportedX) && !is_float($reportedX)) || !is_finite((float)$reportedX)) $reportedX=$p['x'];
     $x=num($reportedX,$minX,$scene['width']-$minX);
     $beyondPage=$x<0 || $x>$scene['width'];
     // The player's feet extend 20 px below their center, and the page floor is 25 px deep.
     $floorY=$scene['height']-45;
     $maxY=$hasLifeCounter && !$beyondPage ? $floorY : $scene['height']-20;
     $y=num($state['y']??$p['y'],0,$maxY);
     $hazards=$hasLifeCounter && ($scene['layoutReady']??true) && empty($s['result']);
     $contact=$hazards ? contact_bomb_id($s,$scene,$x,$y) : null;
     if ($hazards && $beyondPage && $y >= $floorY) {
      respawn_room_player($p,$scene,'fall');
      ++$s['seq'];
     } elseif ($contact!==null) {
      $p['x']=$x;
      $p['y']=$y;
      $settings=null;
      detonate_scene_bomb($s,$physicsScene,$contact,$id,$p['userId']??null,$db,$settings,$id);
     } else {
      $p['x']=$x;
      $p['y']=$y;
      $p['angle']=num($state['angle']??0,-10,10);
      collect_loot($s,$p,$now);
      $weapon=$state['weapon']??'';
      $p['weapon']=is_string($weapon)&&in_array($weapon,$p['owned'],true)?$weapon:'pistol';
      if (is_array($in['shots']??null) && $in['shots']) {
       foreach (array_slice($in['shots'],0,8) as $shot) if (is_array($shot)) apply_shot($s,$physicsScene,$p,$shot);
       // Nearby hits which already arrived while the packet travelled can be
       // confirmed alongside the launch. Their drop is visible in this response.
       settle_projectiles($s,$physicsScene,microtime(true),$db);
      }
     }
    }
   }
   if($action==='layout'){if($s['host']!==$id)fail('只有房主可以确定网页布局。',403);$wasPending=($scene['layoutReady']??true)===false;$scene=accept_page_layout($db,$scene,is_array($in['layout']??null)?$in['layout']:[]);if($wasPending)foreach($s['players'] as &$spawnPlayer){$spawnPlayer['x']=$scene['spawn']['x'];$spawnPlayer['y']=$scene['spawn']['y'];}unset($spawnPlayer);$s['sceneVersion']=$scene['version'];$db->prepare('UPDATE rooms SET scene=? WHERE code=?')->execute([json_encode($scene,JSON_UNESCAPED_UNICODE),$code]);}
   if($action==='visibility'){if($s['host']!==$id)fail('只有房主可以切换房间公开状态。',403);$s['public']=!empty($in['public']);}
   if($action==='reset'){if($s['host']!==$id)fail('只有房主可以恢复网页。',403);$s['epoch']++;$s['destroyed']=[];$s['hp']=[];$s['events']=[];$s['projectiles']=[];$s['drops']=[];$s['pickups']=[];$s['lootSeq']=0;$s['result']=null;$s['departed']=[];foreach($s['players'] as &$pl){$pl['health']=PLAYER_MAX_HEALTH;$pl['score']=0;$pl['pointsEarned']=0;$pl['runCoins']=0;$pl['runGuns']=array_fill_keys(array_keys(WEAPONS),0);$pl['runAmmo']=array_fill_keys(array_keys(WEAPONS),0);}unset($pl);}
   save_player_account($db,$p);
  }
  settle_finished_room($db,$s,$scene,$now);if(($scene['mode']??'')==='original')page_record($db,$scene['pageToken']);$db->prepare('UPDATE rooms SET state=?,updated=? WHERE code=?')->execute([json_encode($s),$now,$code]);$db->exec('COMMIT');$out=['code'=>$code,'state'=>public_state($s,$id),'account'=>account_public($account?account_row($db,$account['id']):null)];if($action==='join')$out+=['id'=>$id,'token'=>$s['players'][$id]['token'],'scene'=>$scene];if(in_array($action,['layout','scene'],true))$out['scene']=$scene;return $out;
 }catch(Throwable $e){$db->exec('ROLLBACK');throw $e;}
}
