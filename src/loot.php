<?php
declare(strict_types=1);

const AMMO_LIMITS=['pistol'=>999999,'smg'=>999999,'shotgun'=>999999,'rocket'=>999999];

function initial_inventory(int $starterAmmo=DEFAULT_STARTER_PISTOL_AMMO):array{
 return ['inventoryVersion'=>1,'owned'=>['pistol'],'ammo'=>['pistol'=>$starterAmmo,'smg'=>0,'shotgun'=>0,'rocket'=>0],'bonusAmmo'=>$starterAmmo];
}
function ensure_inventory(array &$p):void{
 if(($p['inventoryVersion']??0)!==1){$p=array_replace($p,initial_inventory());$p['weapon']='pistol';}
 ensure_economy_inventory($p);
}
function ensure_economy_inventory(array &$p):void{
 $p+=['runCoins'=>0,'runGuns'=>array_fill_keys(array_keys(WEAPONS),0),'runAmmo'=>array_fill_keys(array_keys(WEAPONS),0)];if(($p['economyVersion']??0)===1)return;
 $p['bonusAmmo']??=min(DEFAULT_STARTER_PISTOL_AMMO,max(0,$p['ammo']['pistol']??DEFAULT_STARTER_PISTOL_AMMO));$p['stockAmmo']=$p['ammo'];$p['stockAmmo']['pistol']=max(0,($p['ammo']['pistol']??DEFAULT_STARTER_PISTOL_AMMO)-$p['bonusAmmo']);$p['gunCounts']=array_fill_keys(array_keys(WEAPONS),0);$p['loadout']=array_fill_keys(array_keys(WEAPONS),false);
 foreach($p['owned'] as $weapon)if($weapon!=='pistol'){$p['gunCounts'][$weapon]=1;$p['loadout'][$weapon]=true;}$p['coins']=$p['coins']??0;$p['economyVersion']=1;
}
function hydrate_player_account(PDO $db,array &$p,?array $account):void{
 ensure_economy_inventory($p);
 if(isset($p['userId'])&&!$account)fail('登录状态已过期，请先登录原账号。',401);if(isset($p['userId'])&&$p['userId']!==$account['id'])fail('这个角色属于其它账号，请登录原账号或新开一局。',403);
 if($account){
  $account=account_row($db,$account['id']);
  if(!isset($p['userId'])){
   foreach(array_keys(WEAPONS) as $w){$account['bag']['guns'][$w]=min(999999,$account['bag']['guns'][$w]+$p['gunCounts'][$w]);$account['bag']['ammo'][$w]=min(999999,$account['bag']['ammo'][$w]+$p['stockAmmo'][$w]);if($p['gunCounts'][$w])$account['loadout'][$w]=true;}
   $account['coins']=min(1000000000,$account['coins']+$p['coins']);write_account_bag($db,$account);$db->prepare('UPDATE accounts SET points=min(1000000000,points+?) WHERE id=?')->execute([$p['pointsEarned']??$p['score'],$account['id']]);$p['userId']=$account['id'];
  }
  $p['gunCounts']=$account['bag']['guns'];$p['stockAmmo']=$account['bag']['ammo'];$p['coins']=$account['coins'];$p['loadout']=$account['loadout'];$p['name']=nickname($account['name']);
 }
 $p['owned']=['pistol'];foreach(array_keys(WEAPONS) as $w)if($w!=='pistol'&&$p['gunCounts'][$w]>0&&(!$account||!empty($p['loadout'][$w])))$p['owned'][]=$w;
 $p['ammo']=$p['stockAmmo'];$p['ammo']['pistol']+=$p['bonusAmmo'];if(!in_array($p['weapon'],$p['owned'],true))$p['weapon']='pistol';
}
function save_player_account(PDO $db,array $p):void{
 if(!isset($p['userId']))return;$a=account_row($db,$p['userId']);$bag=['guns'=>$p['gunCounts'],'ammo'=>$p['stockAmmo']];
 if($a&&($a['bag']!==$bag||$a['coins']!==$p['coins']||$a['loadout']!==$p['loadout'])){$a['bag']=$bag;$a['coins']=$p['coins'];$a['loadout']=$p['loadout'];write_account_bag($db,$a);}
}
function loot_spec(int $roll, ?array $weights=null):?array{
 foreach(tuning_loot_defaults() as $id=>$item){
  $rule=$weights[$id]??$item;
  if($roll<$rule['weight'])return ['kind'=>$item['kind'],'weapon'=>$item['weapon'],'amount'=>$rule['amount']];
  $roll-=$rule['weight'];
 }
 return null;
}
function spawn_loot(array &$s,array $node,string $owner='',?array $weights=null):void{
 if(count($s['drops']??[])>=64)return;
 $spec=loot_spec(random_int(0,999),$weights);if(!$spec)return;
 $now=microtime(true);$s['drops'][]=$spec+['id'=>bin2hex(random_bytes(8)),'owner'=>$owner,'x'=>max(24,$node['x']+$node['w']/2),'y'=>$node['y']+$node['h']/2,'born'=>$now,'updated'=>$now];
}
function advance_loot(array &$s,array $scene,float $now):void{
 $active=[];
 foreach($s['drops']??[] as $drop){
  if($now-$drop['born']>300)continue;
  $floor=$scene['height']-38;
  $floorNodes=$scene['nodes'];if(isset($scene['_grid'])){$ids=[];foreach([(int)floor(($drop['x']-8)/128),(int)floor(($drop['x']+8)/128)] as $column)foreach($scene['_grid']['columns'][$column]??[] as $id)$ids[$id]=true;$floorNodes=array_map(fn($id)=>$scene['nodes'][$id],array_keys($ids));}
  foreach($floorNodes as $n)if(($n['solid']??true)!==false&&!isset($s['destroyed'][$n['id']])&&$drop['x']>=$n['x']-8&&$drop['x']<=$n['x']+$n['w']+8&&$n['y']>=$drop['y']+10)$floor=min($floor,$n['y']-12);
  $drop['y']=min($floor,$drop['y']+240*max(0,min(2,$now-$drop['updated'])));$drop['updated']=$now;$active[]=$drop;
 }
 $s['drops']=$active;
}
function pickup_distance_squared(array $from, array $to): float {
 return ($from['x']-$to['x'])**2+($from['y']-$to['y'])**2;
}

function collect_loot(array &$s, array &$p, ?float $spawnedBefore=null): void {
 $drops = $s['drops'] ?? [];
 $eligible = [];
 $nearby = [];
 foreach ($drops as $id => $drop) {
  if ($spawnedBefore !== null && $drop['born'] >= $spawnedBefore) continue;
  $distance = pickup_distance_squared($drop,$p);
  if ($distance > 76**2) continue;
  $eligible[$id] = $drop;
  if ($distance <= 52**2) $nearby[$id] = $drop;
 }
 if (!$nearby) return;

 // An overlapping pile is picked up together. Distant items cannot chain
 // this extra reach across the page.
 $selected = $nearby;
 foreach ($eligible as $id => $drop) {
  if (isset($selected[$id])) continue;
  foreach ($nearby as $anchor) {
   if (pickup_distance_squared($drop,$anchor) <= 24**2) {
    $selected[$id] = $drop;
    break;
   }
  }
 }
 foreach ($selected as $id => $drop) {
  $amount = grant_loot($p,$drop);
  $s['lootSeq'] = ($s['lootSeq']??0)+1;
  $s['pickups'][] = ['seq'=>$s['lootSeq'],'id'=>$drop['id'],'player'=>$p['id'],'kind'=>$drop['kind'],'weapon'=>$drop['weapon'],'amount'=>$amount];
  unset($drops[$id]);
 }
 $s['drops'] = array_values($drops);
 $s['pickups'] = array_slice($s['pickups']??[],-128);
}
function grant_loot(array &$p,array $drop):int{
 ensure_economy_inventory($p);$w=$drop['weapon'];
 if($drop['kind']==='coin'){$amount=min($drop['amount'],1000000000-$p['coins']);$p['coins']+=$amount;$p['runCoins']+=$amount;}
 elseif($drop['kind']==='weapon'){$amount=min($drop['amount'],999999-$p['gunCounts'][$w]);$p['gunCounts'][$w]+=$amount;$p['loadout'][$w]=true;if(!in_array($w,$p['owned'],true))$p['owned'][]=$w;$p['runGuns'][$w]+=$amount;}
 else{$amount=min($drop['amount'],AMMO_LIMITS[$w]-$p['stockAmmo'][$w]);$p['stockAmmo'][$w]+=$amount;$p['ammo'][$w]+=$amount;$p['runAmmo'][$w]+=$amount;}
 return $amount;
}
