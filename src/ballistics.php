<?php
declare(strict_types=1);
const BALLISTICS=['pistol'=>[1800,600],'smg'=>[2100,660],'shotgun'=>[1500,720],'rocket'=>[700,320]];
function ballistic_path(array $scene,array $destroyed,float $x,float $y,float $angle,string $weapon):array{
 [$speed,$gravity]=BALLISTICS[$weapon];$vx=cos($angle)*$speed;$vy=sin($angle)*$speed;$dt=1/90;$limit=min(2,1400/$speed);$px=$x;$py=$y;$previous=0;$hit=null;$time=$limit;
 for($t=$dt;;$t+=$dt){
  $t=min($t,$limit);$nx=$x+$vx*$t;$ny=$y+$vy*$t+$gravity*$t*$t/2;$dx=$nx-$px;$dy=$ny-$py;$length=hypot($dx,$dy);$best=$length;
  if($length>0)foreach(collision_nodes($scene,min($px,$nx),min($py,$ny),max($px,$nx),max($py,$ny)) as $node){
   if(isset($destroyed[$node['id']])||(!empty($node['background'])&&$t<.13)||max($px,$nx)<$node['x']||min($px,$nx)>$node['x']+$node['w']||max($py,$ny)<$node['y']||min($py,$ny)>$node['y']+$node['h'])continue;
   $d=ray_rect($px,$py,$dx/$length,$dy/$length,$node);if($d!==null&&$d<=$best){$best=$d;$hit=$node['id'];}
  }
  if($hit!==null){$time=$previous+($t-$previous)*($length?$best/$length:0);break;}
  if($nx<0||$nx>$scene['width']||$ny>$scene['height']-25||$ny< -400||$t>=$limit){$time=$t;break;}
  $px=$nx;$py=$ny;$previous=$t;
 }
 $time=max(.02,$time);return ['vx'=>$vx,'vy'=>$vy,'gravity'=>$gravity,'duration'=>$time,'hit'=>$hit,'done'=>false,'end'=>['x'=>$x+$vx*$time,'y'=>$y+$vy*$time+$gravity*$time*$time/2]];
}
