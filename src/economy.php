<?php
declare(strict_types=1);

const MARKET=[
 'gun:pistol'=>['name'=>'手枪','kind'=>'gun','weapon'=>'pistol','buy'=>60,'sell'=>15,'pack'=>1],
 'gun:smg'=>['name'=>'冲锋枪','kind'=>'gun','weapon'=>'smg','buy'=>180,'sell'=>60,'pack'=>1],
 'gun:shotgun'=>['name'=>'霰弹枪','kind'=>'gun','weapon'=>'shotgun','buy'=>260,'sell'=>90,'pack'=>1],
 'gun:rocket'=>['name'=>'火箭筒','kind'=>'gun','weapon'=>'rocket','buy'=>420,'sell'=>140,'pack'=>1],
 'ammo:pistol'=>['name'=>'手枪弹','kind'=>'ammo','weapon'=>'pistol','buy'=>2,'sell'=>1,'pack'=>12],
 'ammo:smg'=>['name'=>'冲锋枪弹','kind'=>'ammo','weapon'=>'smg','buy'=>3,'sell'=>1,'pack'=>30],
 'ammo:shotgun'=>['name'=>'霰弹','kind'=>'ammo','weapon'=>'shotgun','buy'=>10,'sell'=>4,'pack'=>6],
 'ammo:rocket'=>['name'=>'火箭弹','kind'=>'ammo','weapon'=>'rocket','buy'=>35,'sell'=>12,'pack'=>2],
];
function empty_bag():array{return ['guns'=>array_fill_keys(array_keys(WEAPONS),0),'ammo'=>array_fill_keys(array_keys(WEAPONS),0)];}
function economy_store(PDO $db):void{
 $db->exec('CREATE TABLE IF NOT EXISTS accounts(id TEXT PRIMARY KEY,name TEXT NOT NULL,name_key TEXT NOT NULL UNIQUE,password_hash TEXT NOT NULL,coins INTEGER NOT NULL DEFAULT 0,points INTEGER NOT NULL DEFAULT 0,bag TEXT NOT NULL,loadout TEXT NOT NULL,revision INTEGER NOT NULL DEFAULT 0,created REAL NOT NULL);CREATE TABLE IF NOT EXISTS account_sessions(token_hash TEXT PRIMARY KEY,account_id TEXT NOT NULL,created REAL NOT NULL,expires REAL NOT NULL);CREATE INDEX IF NOT EXISTS account_sessions_user ON account_sessions(account_id);CREATE TABLE IF NOT EXISTS market_orders(account_id TEXT NOT NULL,request_id TEXT NOT NULL,fingerprint TEXT NOT NULL,receipt TEXT NOT NULL,created REAL NOT NULL,PRIMARY KEY(account_id,request_id));');
 $db->exec('CREATE TABLE IF NOT EXISTS account_activity(account_id TEXT PRIMARY KEY,last_login REAL,last_seen REAL NOT NULL)');
}
function record_account_activity(PDO $db, string $id, float $now, bool $login=false): void {
 if ($login) {
  $db->prepare('INSERT OR REPLACE INTO account_activity(account_id,last_login,last_seen) VALUES (?,?,?)')->execute([$id,$now,$now]);
  return;
 }
 $statement = $db->prepare('SELECT last_seen FROM account_activity WHERE account_id=?');
 $statement->execute([$id]);
 $seen = $statement->fetchColumn();
 if ($seen === false) $db->prepare('INSERT INTO account_activity(account_id,last_seen) VALUES (?,?)')->execute([$id,$now]);
 elseif ($now-(float)$seen>=60) $db->prepare('UPDATE account_activity SET last_seen=? WHERE account_id=?')->execute([$now,$id]);
}
function account_row(PDO $db,string $id):?array{
 $q=$db->prepare('SELECT id,name,coins,points,bag,loadout,revision FROM accounts WHERE id=?');$q->execute([$id]);$a=$q->fetch(PDO::FETCH_ASSOC);if(!$a)return null;
 $a['bag']=json_decode($a['bag'],true);$a['loadout']=json_decode($a['loadout'],true);foreach(['coins','points','revision'] as $key)$a[$key]=(int)$a[$key];return $a;
}
function current_account(PDO $db):?array{
 $token=$_COOKIE['raiders_session']??'';if(!is_string($token)||!preg_match('/^[a-f0-9]{64}$/D',$token))return null;
 $q=$db->prepare('SELECT account_id FROM account_sessions WHERE token_hash=? AND expires>?');$q->execute([hash('sha256',$token),microtime(true)]);$id=$q->fetchColumn();return $id?account_row($db,$id):null;
}
function account_public(?array $a):?array{
 if(!$a)return null;unset($a['id']);return $a;
}
function write_account_bag(PDO $db,array $a):void{
 $db->prepare('UPDATE accounts SET coins=?,bag=?,loadout=?,revision=revision+1 WHERE id=?')->execute([$a['coins'],json_encode($a['bag']),json_encode($a['loadout']),$a['id']]);
}
function session_cookie(string $token):void{
 $_COOKIE['raiders_session']=$token;if(PHP_SAPI==='cli')return;
 $secure=(!empty($_SERVER['HTTPS'])&&$_SERVER['HTTPS']!=='off')||($_SERVER['SERVER_PORT']??'')==='443';
 setcookie('raiders_session',$token,['expires'=>$token===''?time()-3600:time()+2592000,'path'=>'/','secure'=>$secure,'httponly'=>true,'samesite'=>'Strict']);
}
function issue_session(PDO $db,string $id):void{
 $token=bin2hex(random_bytes(32));$now=microtime(true);$db->prepare('DELETE FROM account_sessions WHERE expires<?')->execute([$now]);
 $db->prepare('INSERT INTO account_sessions VALUES(?,?,?,?)')->execute([hash('sha256',$token),$id,$now,$now+2592000]);
 $q=$db->prepare('SELECT token_hash FROM account_sessions WHERE account_id=? ORDER BY created DESC');$q->execute([$id]);$old=array_slice($q->fetchAll(PDO::FETCH_COLUMN),5);foreach($old as $hash)$db->prepare('DELETE FROM account_sessions WHERE token_hash=?')->execute([$hash]);session_cookie($token);
}
function claim_guest_bag(PDO $db,array &$account,array $in):void{
 if(!preg_match('/^[A-Fa-f0-9]{6}$/D',$in['code']??'')||empty($in['id'])||empty($in['token']))return;
 $q=$db->prepare('SELECT state FROM rooms WHERE code=?');$q->execute([strtoupper($in['code'])]);$raw=$q->fetchColumn();if(!$raw)return;$s=json_decode($raw,true);$p=&$s['players'][$in['id']];
 if(!$p||isset($p['userId'])||!hash_equals($p['token'],$in['token']))return;ensure_economy_inventory($p);
 foreach(array_keys(WEAPONS) as $weapon){$account['bag']['guns'][$weapon]=min(999999,$account['bag']['guns'][$weapon]+$p['gunCounts'][$weapon]);$account['bag']['ammo'][$weapon]=min(999999,$account['bag']['ammo'][$weapon]+$p['stockAmmo'][$weapon]);if($p['gunCounts'][$weapon]>0)$account['loadout'][$weapon]=true;}
 $account['coins']=min(1000000000,$account['coins']+($p['coins']??0));write_account_bag($db,$account);$db->prepare('UPDATE accounts SET points=min(1000000000,points+?) WHERE id=?')->execute([$p['pointsEarned']??$p['score'],$account['id']]);$p['userId']=$account['id'];$db->prepare('UPDATE rooms SET state=? WHERE code=?')->execute([json_encode($s),strtoupper($in['code'])]);
}
function handle_account_action(PDO $db,array $in):array{
 $action=$in['action'];$account=current_account($db);
 if($action==='account'||$action==='shop')return ['account'=>account_public($account)]+tuning_catalog(tuning_current($db));
 if($action==='register'||$action==='login'){
  rate($db,$action,$action==='register'?5:15,$in);$name=$in['username']??null;$password=$in['password']??null;
  if(!is_string($name)||!preg_match('/^[\p{L}\p{N}_]{3,18}$/uD',$name)||!is_string($password)||strlen($password)<8||strlen($password)>72||str_contains($password,"\0"))fail('账号需3–18位文字、数字或下划线；密码需8–72字节。');$key=mb_strtolower($name,'UTF-8');
  $q=$db->prepare('SELECT id,password_hash FROM accounts WHERE name_key=?');$q->execute([$key]);$existing=$q->fetch(PDO::FETCH_ASSOC);
  if($action==='register'&&$existing)fail('这个账号名已被使用。',409);
  if($action==='login'&&(!$existing||!password_verify($password,$existing['password_hash'])))fail('账号或密码不正确。',401);
  $hash=$action==='register'?password_hash($password,PASSWORD_DEFAULT):'';$password='';$db->exec('BEGIN IMMEDIATE');
  try{
   if($action==='register'){if((int)$db->query('SELECT count(*) FROM accounts')->fetchColumn()>=50000)fail('账号容量已满，请稍后再试。',503);$id=bin2hex(random_bytes(12));$db->prepare('INSERT INTO accounts(id,name,name_key,password_hash,bag,loadout,created) VALUES(?,?,?,?,?,?,?)')->execute([$id,$name,$key,$hash,json_encode(empty_bag()),json_encode(array_fill_keys(array_keys(WEAPONS),false)),microtime(true)]);}else $id=$existing['id'];
   $account=account_row($db,$id);claim_guest_bag($db,$account,$in);issue_session($db,$id);record_account_activity($db,$id,microtime(true),true);$db->exec('COMMIT');return ['account'=>account_public(account_row($db,$id))]+tuning_catalog(tuning_current($db));
  }catch(Throwable $e){$db->exec('ROLLBACK');if($e instanceof PDOException&&($e->getCode()==='23000'||str_contains($e->getMessage(),'UNIQUE constraint failed')))fail('这个账号名已被使用。',409);throw $e;}
 }
 if($action==='logout'){$token=$_COOKIE['raiders_session']??'';if(is_string($token))$db->prepare('DELETE FROM account_sessions WHERE token_hash=?')->execute([hash('sha256',$token)]);session_cookie('');return ['account'=>null];}
 if(!$account)fail('请先登录账号，金币和背包会随账号保存。',401);rate($db,'market',90,$in);$db->exec('BEGIN IMMEDIATE');
 try{
  $account=account_row($db,$account['id']);
  if($action==='loadout'){
   if(!is_array($in['weapons']??null))fail('请选择要携带的枪械。');$selected=array_fill_keys(array_keys(WEAPONS),false);foreach($in['weapons'] as $weapon){if(!is_string($weapon)||!isset(WEAPONS[$weapon])||($weapon!=='pistol'&&$account['bag']['guns'][$weapon]<1))fail('背包中没有这把枪。');$selected[$weapon]=true;}$account['loadout']=$selected;write_account_bag($db,$account);$db->exec('COMMIT');return ['account'=>account_public(account_row($db,$account['id']))];
  }
  if(!in_array($action,['buy','sell'],true))fail('未知商城操作。',404);$item=$in['item']??null;$quantity=$in['quantity']??null;$request=$in['requestId']??null;
  if(!is_string($item)||!isset(MARKET[$item])||!is_int($quantity)||$quantity<1||$quantity>1000||!is_string($request)||!preg_match('/^[a-f0-9]{32}$/D',$request))fail('商品、数量或交易编号不正确。');
  $catalog = tuning_catalog(tuning_current($db));
  $product = $catalog['catalog'][$item];
  $fingerprint=hash('sha256',json_encode([$action,$item,$quantity]));
  $q=$db->prepare('SELECT fingerprint,receipt FROM market_orders WHERE account_id=? AND request_id=?');$q->execute([$account['id'],$request]);$old=$q->fetch(PDO::FETCH_ASSOC);
  if($old){if(!hash_equals($old['fingerprint'],$fingerprint))fail('交易编号已用于其它操作。',409);$receipt=json_decode($old['receipt'],true);$db->exec('COMMIT');return ['receipt'=>$receipt,'account'=>account_public($account)]+$catalog;}
  if ((array_key_exists('expectedUnitPrice',$in) || $catalog['catalogRevision']>0) && ($in['expectedUnitPrice']??null)!==$product[$action]) {
   fail('商城价格已更新，请核对新价格后再交易。',409);
  }
  $db->prepare('DELETE FROM market_orders WHERE created<?')->execute([microtime(true)-2592000]);if((int)$db->query('SELECT count(*) FROM market_orders')->fetchColumn()>=200000)fail('交易记录容量暂满，请稍后再试。',503);
  $group=$product['kind']==='gun'?'guns':'ammo';$weapon=$product['weapon'];$owned=$account['bag'][$group][$weapon];$total=$quantity*$product[$action];
  if($action==='buy'){if($account['coins']<$total)fail('金币不足。',409);if($owned+$quantity>999999)fail('该物品库存已达上限。',409);$account['coins']-=$total;$account['bag'][$group][$weapon]+=$quantity;if($group==='guns')$account['loadout'][$weapon]=true;}
  else{if($owned<$quantity)fail('可出售的物品数量不足，开局赠送物资不能出售。',409);if($account['coins']+$total>1000000000)fail('金币已达上限。',409);$account['coins']+=$total;$account['bag'][$group][$weapon]-=$quantity;if($group==='guns'&&$account['bag'][$group][$weapon]===0)$account['loadout'][$weapon]=false;}
  write_account_bag($db,$account);$receipt=['requestId'=>$request,'action'=>$action,'item'=>$item,'quantity'=>$quantity,'unitPrice'=>$product[$action],'catalogRevision'=>$catalog['catalogRevision'],'coinsDelta'=>$action==='buy'?-$total:$total];$db->prepare('INSERT INTO market_orders VALUES(?,?,?,?,?)')->execute([$account['id'],$request,$fingerprint,json_encode($receipt),microtime(true)]);$db->prepare('DELETE FROM market_orders WHERE created<?')->execute([microtime(true)-2592000]);$db->exec('COMMIT');return ['receipt'=>$receipt,'account'=>account_public(account_row($db,$account['id']))]+$catalog;
 }catch(Throwable $e){$db->exec('ROLLBACK');throw $e;}
}
