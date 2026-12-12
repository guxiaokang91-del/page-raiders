<?php
declare(strict_types=1);

const MAX_WEBP_UPLOAD = 921600;
const MAX_ACTIVE_WEBP_BYTES = 33554432;

function validate_webp_upload(array $file): string {
 $path=$file['tmp_name']??null;
 if (($file['error']??null)!==UPLOAD_ERR_OK || !is_string($path) || !is_uploaded_file($path)) {
  fail('没有收到图片，或上传已超过上限。',400);
 }
 $size=filesize($path);
 if (!$size || $size>MAX_WEBP_UPLOAD) fail('处理后的图片不能超过 900 KiB。',413);
 $dimensions=@getimagesize($path);
 if (!$dimensions || $dimensions[2]!==IMAGETYPE_WEBP) fail('请通过载入栏转换成 WebP 图片后再上传。',415);
 [$width,$height]=$dimensions;
 if ($width<1 || $height<1 || max($width,$height)>1600 || $width*$height>1600000) {
  fail('图片尺寸超出限制。',413);
 }
 if (!function_exists('imagecreatefromwebp') || !function_exists('imagewebp')) fail('服务器尚未启用 WebP 支持。',503);
 $image=@imagecreatefromwebp($path);
 if (!$image) fail('无法读取这张 WebP 图片。',422);
 imagealphablending($image,false);
 imagesavealpha($image,true);
 ob_start();
 try {
  $written=imagewebp($image,null,83);
  $webp=ob_get_contents();
 } finally {
  ob_end_clean();
  imagedestroy($image);
 }
 if (!$written || !$webp) fail('图片转换失败。',422);
 if (strlen($webp)>1048576) fail('图片细节太多，请缩小图片后重试。',413);
 return $webp;
}

function uploaded_scene(string $asset,int $sourceWidth,int $sourceHeight,bool $mobile): array {
 $width=$mobile?460:1200;
 $top=205;
 $imageScale=min(($width-120)/$sourceWidth,($mobile?950:1050)/$sourceHeight);
 $imageWidth=$sourceWidth*$imageScale;
 $imageHeight=$sourceHeight*$imageScale;
 $left=($width-$imageWidth)/2;
 $columns=max(1,(int)ceil($imageWidth/($mobile?60:68)));
 $rows=max(1,(int)ceil($imageHeight/55));
 $tileWidth=$imageWidth/$columns;
 $tileHeight=$imageHeight/$rows;
 $nodes=[];
 for ($row=0;$row<$rows;$row++) {
  for ($column=0;$column<$columns;$column++) {
   $nodes[]=['id'=>count($nodes),'type'=>'image','asset'=>$asset,'imageUrl'=>'image.php?asset='.$asset,
    'x'=>$left+$column*$tileWidth,'y'=>$top+$row*$tileHeight,'w'=>$tileWidth,'h'=>$tileHeight,
    'sx'=>$column/$columns,'sy'=>$row/$rows,'sw'=>1/$columns,'sh'=>1/$rows,'hp'=>1];
  }
 }
 $spawn=['x'=>max(50,min($width-50,$left+45)),'y'=>95];
 $candidates=[];
 for ($x=$left+22;$x<$left+$imageWidth;$x+=90) $candidates[]=['x'=>$x,'y'=>$top-34];
 for ($y=$top+44;$y<$top+$imageHeight+70;$y+=90) {
  $candidates[]=['x'=>$left-30,'y'=>$y];
  $candidates[]=['x'=>$left+$imageWidth+30,'y'=>$y];
 }
 shuffle($candidates);
 $bombs=[];
 $density=min(6,max(2,1+intdiv(count($nodes),24)));
 foreach ($candidates as $candidate) {
  if (hypot($candidate['x']-$spawn['x'],$candidate['y']-$spawn['y'])<85) continue;
  $blocked=false;
  foreach ($bombs as $bomb) if (hypot($candidate['x']-$bomb['x'],$candidate['y']-$bomb['y'])<64) {$blocked=true;break;}
  if ($blocked) continue;
  $id=count($nodes);
  $radius=14;
  $bombs[]=['id'=>$id,'x'=>$candidate['x'],'y'=>$candidate['y'],'radius'=>$radius];
  $nodes[]=['id'=>$id,'type'=>'bomb','solid'=>false,'hp'=>1,'x'=>$candidate['x']-$radius,
   'y'=>$candidate['y']-$radius,'w'=>$radius*2,'h'=>$radius*2];
  if (count($bombs)>=$density) break;
 }
 return ['mode'=>'uploaded-image','width'=>$width,'height'=>(int)max(590,ceil($top+$imageHeight+160)),
  'title'=>'图片战场','source'=>'本机图片 · WebP','spawn'=>$spawn,'nodes'=>$nodes,'bombs'=>$bombs];
}

function image_room_store(PDO $db): void {
 $db->exec('CREATE TABLE IF NOT EXISTS uploaded_images (
  asset TEXT PRIMARY KEY, room_code TEXT NOT NULL, webp BLOB NOT NULL, byte_count INTEGER NOT NULL
 )');
}

function create_uploaded_room(PDO $db,string $webp,string $name,bool $mobile): array {
 $asset=bin2hex(random_bytes(16));
 $info=getimagesizefromstring($webp);
 $scene=uploaded_scene($asset,$info[0],$info[1],$mobile);
 $account=current_account($db);
 $player=new_player($account?$account['name']:$name,tuning_current($db)['starterPistolAmmo']);
 if ($account) {
  $player['userId']=$account['id'];
  hydrate_player_account($db,$player,$account);
 }
 $player['x']=$scene['spawn']['x'];
 $player['y']=$scene['spawn']['y'];
 $state=['epoch'=>1,'host'=>$player['id'],'players'=>[$player['id']=>$player],'destroyed'=>[],'hp'=>[],
  'events'=>[],'seq'=>0,'projectiles'=>[],'drops'=>[],'pickups'=>[],'lootSeq'=>0];
 $db->exec('BEGIN IMMEDIATE');
 try {
  if ((int)$db->query('SELECT COUNT(*) FROM rooms')->fetchColumn()>=80) fail('房间已满，请稍后再试。',503);
  $db->exec('DELETE FROM uploaded_images WHERE NOT EXISTS (SELECT 1 FROM rooms WHERE rooms.code=uploaded_images.room_code)');
  $inUse=(int)$db->query('SELECT COALESCE(SUM(byte_count),0) FROM uploaded_images')->fetchColumn();
  if ($inUse+strlen($webp)>MAX_ACTIVE_WEBP_BYTES) fail('当前图片房间已满，请稍后再试。',503);
  $checkCode=$db->prepare('SELECT 1 FROM rooms WHERE code=?');
  do {
   $code=strtoupper(bin2hex(random_bytes(3)));
   $checkCode->execute([$code]);
   $used=$checkCode->fetchColumn();
   $checkCode->closeCursor();
  } while ($used);
  $db->prepare('INSERT INTO rooms VALUES(?,?,?,?)')->execute([
   $code,json_encode($scene,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),json_encode($state,JSON_THROW_ON_ERROR),microtime(true),
  ]);
  $insert=$db->prepare('INSERT INTO uploaded_images(asset,room_code,webp,byte_count) VALUES(?,?,?,?)');
  $insert->bindValue(1,$asset);
  $insert->bindValue(2,$code);
  $insert->bindValue(3,$webp,PDO::PARAM_LOB);
  $insert->bindValue(4,strlen($webp),PDO::PARAM_INT);
  $insert->execute();
  $db->exec('COMMIT');
 } catch (Throwable $error) {
  $db->exec('ROLLBACK');
  throw $error;
 }
 return ['code'=>$code,'id'=>$player['id'],'token'=>$player['token'],'scene'=>$scene,
  'state'=>public_state($state,$player['id']),'account'=>account_public($account)];
}

function read_uploaded_image(PDO $db,string $asset): string {
 if (!preg_match('/^[a-f0-9]{32}$/D',$asset)) fail('图片不存在。',404);
 $statement=$db->prepare('SELECT webp FROM uploaded_images JOIN rooms ON room_code=rooms.code WHERE asset=? AND updated>=?');
 $statement->execute([$asset,microtime(true)-7200]);
 $webp=$statement->fetchColumn();
 if (!is_string($webp)) fail('该图片房间已关闭或过期。',404);
 return $webp;
}
