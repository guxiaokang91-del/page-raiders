<?php
declare(strict_types=1);

const BOMB_BLAST_RADIUS = 110;
const PLAYER_MAX_HEALTH = 100;

function contact_bomb_id(array $state, array $scene, float $x, float $y): ?int {
 foreach ($scene['bombs']??[] as $bomb) {
  if (!isset($state['destroyed'][$bomb['id']]) && hypot($x-$bomb['x'],$y-$bomb['y']) <= $bomb['radius']+10) {
   return $bomb['id'];
  }
 }
 return null;
}

function respawn_room_player(array &$player, array $scene, string $cause): void {
 $player['deaths']=($player['deaths']??0)+1;
 $player['deathCause']=$cause;
 $player['health']=PLAYER_MAX_HEALTH;
 $player['x']=$scene['spawn']['x']??120;
 $player['y']=$scene['spawn']['y']??100;
}

function nearest_rect_distance(array $node, float $x, float $y): float {
 return hypot(max($node['x']-$x,0,$x-$node['x']-$node['w']), max($node['y']-$y,0,$y-$node['y']-$node['h']));
}

function damage_room_target(array &$state, array $node, int $damage, string $playerId, ?string $accountId, ?PDO $db, ?array &$settings): void {
 $id=$node['id'];
 if (isset($state['destroyed'][$id])) return;
 $health=($state['hp'][$id]??$node['hp'])-$damage;
 if ($health>0) {
  $state['hp'][$id]=$health;
  return;
 }
 $state['destroyed'][$id]=true;
 unset($state['hp'][$id]);
 $settings??=$db ? tuning_current($db) : tuning_defaults();
 $points=$settings['pointsPerTarget'];
 spawn_loot($state,$node,$playerId,$settings['loot']);
 $group=isset($state['players'][$playerId])?'players':'departed';
 if (isset($state[$group][$playerId])) {
  $owner=&$state[$group][$playerId];
  $owner['pointsEarned']=($owner['pointsEarned']??$owner['score'])+$points;
  $owner['score']++;
  $accountId??=$owner['userId']??null;
  unset($owner);
 }
 if ($db && $accountId && $points>0) {
  $db->prepare('UPDATE accounts SET points=min(1000000000,points+?) WHERE id=?')->execute([$points,$accountId]);
 }
}

function in_bomb_blast(array $point, array $centers): bool {
 foreach ($centers as $center) if (hypot($point['x']-$center['x'],$point['y']-$center['y']) <= BOMB_BLAST_RADIUS) return true;
 return false;
}

function detonate_scene_bomb(array &$state, array $scene, int $firstId, string $instigator, ?string $accountId, ?PDO $db, ?array &$settings, ?string $contactPlayer=null): void {
 if (isset($state['destroyed'][$firstId])) return;
 $bombs=array_column($scene['bombs']??[],null,'id');
 if (!isset($bombs[$firstId])) return;

 // Mark each bomb while discovering its chain so overlapping blasts never revisit it.
 $queue=[$bombs[$firstId]];
 $state['destroyed'][$firstId]=true;
 for ($index=0; $index<count($queue); $index++) {
  $center=$queue[$index];
  foreach ($bombs as $id=>$bomb) {
   if (isset($state['destroyed'][$id]) || hypot($center['x']-$bomb['x'],$center['y']-$bomb['y']) > BOMB_BLAST_RADIUS) continue;
   $state['destroyed'][$id]=true;
   $queue[]=$bomb;
  }
 }

 // Clear previously dropped items before generating rewards from newly damaged tiles.
 $state['drops']=array_values(array_filter($state['drops']??[],fn(array $drop):bool => !in_bomb_blast($drop,$queue)));
 foreach ($state['players'] as $playerId=>&$player) {
  $damage=0;
  foreach ($queue as $center) {
   $distance=hypot($player['x']-$center['x'],$player['y']-$center['y']);
   if ($distance<BOMB_BLAST_RADIUS) $damage+=max(1,(int)round(135*(1-$distance/BOMB_BLAST_RADIUS)));
  }
  $health=($player['health']??PLAYER_MAX_HEALTH)-$damage;
  if ($playerId===$contactPlayer || $health<=0) respawn_room_player($player,$scene,'bomb');
  elseif ($damage>0) $player['health']=$health;
 }
 unset($player);

 $tiles=[];
 foreach ($queue as $bomb) {
  ['id'=>$id,'x'=>$x,'y'=>$y]=$bomb;
  unset($state['hp'][$id]);
  $state['events'][]=['seq'=>++$state['seq'],'kind'=>'bomb','id'=>'bomb:'.$id,'x'=>$x,'y'=>$y,'radius'=>BOMB_BLAST_RADIUS,
   'weapon'=>'rocket','impacts'=>[['x'=>$x,'y'=>$y]]];
  $r=BOMB_BLAST_RADIUS;
  foreach (collision_nodes($scene,$x-$r,$y-$r,$x+$r,$y+$r) as $node) {
   $distance=nearest_rect_distance($node,$x,$y);
   if ($node['type']!=='bomb' && !isset($state['destroyed'][$node['id']]) && $distance<$r) {
    $tileId=$node['id'];
    $tiles[$tileId]??=['node'=>$node,'damage'=>0];
    $tiles[$tileId]['damage']+=max(1,(int)round(WEAPONS['rocket'][1]*(1-$distance/$r)));
   }
  }
 }
 foreach ($tiles as $tile) damage_room_target($state,$tile['node'],$tile['damage'],$instigator,$accountId,$db,$settings);
 $state['events']=array_slice($state['events'],-60);
}
