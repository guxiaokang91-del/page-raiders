<?php
declare(strict_types=1);
function participant_result(array $p):array{return array_intersect_key($p,array_flip(['id','name','score','pointsEarned','runCoins','runGuns','runAmmo','userId']));}
function settle_finished_room(PDO $db,array &$s,array $scene,float $now):void{
 if(!empty($s['result'])||($scene['layoutReady']??true)===false||count($scene['nodes'])===0||count($s['destroyed'])<count($scene['nodes']))return;
 $groups=[];foreach($s['drops']??[] as $drop){$owner=$drop['owner']??'';if(!isset($s['players'][$owner])&&!isset($s['departed'][$owner]['userId']))$owner=$s['host'];if($owner!=='')$groups[$owner][]=$drop;}
 foreach($groups as $id=>$items){
  if(isset($s['players'][$id]))$p=&$s['players'][$id];else{$record=$s['departed'][$id];$ghost=new_player($record['name']);$ghost=array_replace($ghost,['pointsEarned'=>$record['score']],$record);$p=&$ghost;}
  $account=isset($p['userId'])?account_row($db,$p['userId']):null;hydrate_player_account($db,$p,$account);foreach($items as $drop){$amount=grant_loot($p,$drop);$s['lootSeq']=($s['lootSeq']??0)+1;$s['pickups'][]=['seq'=>$s['lootSeq'],'id'=>$drop['id'],'player'=>$id,'kind'=>$drop['kind'],'weapon'=>$drop['weapon'],'amount'=>$amount];}save_player_account($db,$p);if(!isset($s['players'][$id]))$s['departed'][$id]=participant_result($p);unset($p);
 }
 $s['drops']=[];$s['pickups']=array_slice($s['pickups']??[],-128);$participants=$s['departed']??[];foreach($s['players'] as $id=>$p)$participants[$id]=participant_result($p);foreach($participants as &$p)unset($p['userId']);unset($p);
 $s['result']=['epoch'=>$s['epoch'],'finishedAt'=>$now,'targets'=>count($scene['nodes']),'participants'=>array_values($participants),'autoCollected'=>array_sum(array_map('count',$groups))];$s['projectiles']=[];
}
