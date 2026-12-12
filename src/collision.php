<?php
declare(strict_types=1);
function collision_grid(array $nodes):array{
 $cells=[];$columns=[];$large=[];
 foreach($nodes as $node){$id=$node['id'];$left=(int)floor($node['x']/128);$right=(int)floor(($node['x']+$node['w'])/128);$top=(int)floor($node['y']/128);$bottom=(int)floor(($node['y']+$node['h'])/128);
  for($x=$left;$x<=$right;$x++)if(($node['solid']??true)!==false)$columns[$x][]=$id;
  if(($right-$left+1)*($bottom-$top+1)>256){$large[]=$id;continue;}
  for($x=$left;$x<=$right;$x++)for($y=$top;$y<=$bottom;$y++)$cells[$x.':'.$y][]=$id;
 }
 return ['cells'=>$cells,'columns'=>$columns,'large'=>$large];
}
function collision_nodes(array $scene,float $left,float $top,float $right,float $bottom):array{
 if(!isset($scene['_grid']))return $scene['nodes'];$ids=array_fill_keys($scene['_grid']['large'],true);
 for($x=(int)floor($left/128);$x<=(int)floor($right/128);$x++)for($y=(int)floor($top/128);$y<=(int)floor($bottom/128);$y++)foreach($scene['_grid']['cells'][$x.':'.$y]??[] as $id)$ids[$id]=true;
 $indices=array_keys($ids);sort($indices,SORT_NUMERIC);return array_map(fn($id)=>$scene['nodes'][$id],$indices);
}
