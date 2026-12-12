<?php
declare(strict_types=1);
$data=getenv('WEB_BLASTER_DATA_DIR');if(!$data||!str_contains(str_replace('\\','/',$data),'isolation'))throw new RuntimeException('Isolated test directory required');
require getenv('RAIDERS_CANDIDATE')?:dirname(__DIR__).'/src/game.php';
$_SERVER['REMOTE_ADDR']='127.0.0.1';$db=store();$db->exec('DELETE FROM limits');$rows=[];$vectors=[];
function verify_loot(string $scenario,bool $ok,mixed $actual=null):void{global $rows;$rows[]=['scenario'=>$scenario,'input'=>'isolated synthetic room/scene; credentials omitted','expected'=>'PASS','actual'=>$actual,'status'=>$ok?'PASS':'FAIL'];echo ($ok?'PASS ':'FAIL ').$scenario,PHP_EOL;}
function identity_loot(array $p):array{return array_intersect_key($p,array_flip(['code','id','token']));}
function act_loot(string $action,array $p,array $extra=[]):array{global $db;return handle_action($db,['action'=>$action]+$extra+identity_loot($p));}
function own_loot(array $r,array $p):array{return array_values(array_filter($r['state']['players'],fn($pl)=>$pl['id']===$p['id']))[0];}
function edit_loot(array $a,callable $edit):void{global $db;$q=$db->prepare('SELECT state,scene FROM rooms WHERE code=?');$q->execute([$a['code']]);$r=$q->fetch(PDO::FETCH_ASSOC);$s=json_decode($r['state'],true);$scene=json_decode($r['scene'],true);$edit($s,$scene);$db->prepare('UPDATE rooms SET state=?,scene=? WHERE code=?')->execute([json_encode($s),json_encode($scene),$a['code']]);}
function drop_loot(array $a,string $kind,string $weapon,int $amount,float $x=400,float $y=600):void{edit_loot($a,function(&$s)use($kind,$weapon,$amount,$x,$y){$now=microtime(true);$s['drops'][]=['id'=>bin2hex(random_bytes(8)),'kind'=>$kind,'weapon'=>$weapon,'amount'=>$amount,'x'=>$x,'y'=>$y,'born'=>$now,'updated'=>$now];});}
function sync_loot(array $a,float $x=400,float $y=600,string $weapon='pistol',array $shots=[],int $epoch=1,array $extra=[]):array{return act_loot('sync',$a,['epoch'=>$epoch,'state'=>['x'=>$x,'y'=>$y,'angle'=>0,'weapon'=>$weapon]+$extra,'shots'=>$shots]);}
try{
 $a=handle_action($db,['action'=>'create','url'=>'demo']);$me=own_loot($a,$a);
 verify_loot('new player starts pistol plus exactly 50 pistol rounds',$me['owned']===['pistol']&&$me['ammo']===['pistol'=>50,'smg'=>0,'shotgun'=>0,'rocket'=>0],$me['ammo']);
 edit_loot($a,function(&$s,&$scene){$scene=['width'=>1200,'height'=>1100,'title'=>'Synthetic','source'=>'isolated','nodes'=>[]];});
 foreach(['smg','shotgun','rocket'] as $i=>$weapon){$r=sync_loot($a,400,600,$weapon,[['id'=>str_repeat((string)($i+1),16),'x'=>400,'y'=>600,'angle'=>0,'weapon'=>$weapon]]);$me=own_loot($r,$a);verify_loot('locked weapon rejected '.$weapon,$me['weapon']==='pistol'&&$r['state']['seq']===0&&$me['ammo']['pistol']===50);}
 $r=sync_loot($a,400,600,'rocket',[],1,['owned'=>array_keys(WEAPONS),'ammo'=>array_fill_keys(array_keys(WEAPONS),999)]);$me=own_loot($r,$a);verify_loot('client cannot forge inventory',$me['owned']===['pistol']&&$me['ammo']['rocket']===0&&$me['ammo']['pistol']===50);
 foreach(['pistol'=>12,'smg'=>30,'shotgun'=>6,'rocket'=>2] as $weapon=>$amount){
  drop_loot($a,'ammo',$weapon,$amount);$before=$me['ammo'];$r=sync_loot($a);$me=own_loot($r,$a);$expected=$before;$expected[$weapon]+=$amount;verify_loot('pickup adds only matching ammunition '.$weapon,$me['ammo']===$expected,$me['ammo']);
 }
 verify_loot('ammo can be stored before weapon unlock',$me['owned']===['pistol']&&$me['ammo']['smg']===30&&$me['ammo']['rocket']===2);
 foreach(['smg','shotgun','rocket'] as $weapon){drop_loot($a,'weapon',$weapon,1);$before=$me['ammo'];$r=sync_loot($a);$me=own_loot($r,$a);verify_loot('weapon pickup unlocks without adding ammunition '.$weapon,in_array($weapon,$me['owned'],true)&&$before===$me['ammo']);}
 drop_loot($a,'ammo','pistol',12,1000,900);$r=sync_loot($a);verify_loot('remote pickup not allowed',count($r['state']['drops'])===1&&own_loot($r,$a)['ammo']['pistol']===$me['ammo']['pistol']);
 $r=sync_loot($a,1000,900);$me=own_loot($r,$a);verify_loot('nearby pickup removes shared object',count($r['state']['drops'])===0&&$me['ammo']['pistol']===74);
 $before=$me['ammo'];edit_loot($a,function(&$s)use($a){$s['players'][$a['id']]['credit']=1.2;});
 $shot=['id'=>'abababababababab','x'=>1000,'y'=>900,'angle'=>-1,'weapon'=>'shotgun'];$r=sync_loot($a,1000,900,'shotgun',[$shot]);$me=own_loot($r,$a);verify_loot('five shotgun pellets consume one shell',$me['ammo']['shotgun']===$before['shotgun']-1&&$me['ammo']['pistol']===$before['pistol']&&count($r['state']['projectiles'][0]['paths'])===5);
 $r=sync_loot($a,1000,900,'shotgun',[$shot]);verify_loot('shot retry never spends ammunition twice',own_loot($r,$a)['ammo']===$me['ammo']);
 $resumed=act_loot('join',$a);verify_loot('refresh keeps owned weapons and all ammunition',own_loot($resumed,$a)['ammo']===$me['ammo']&&own_loot($resumed,$a)['owned']===$me['owned']);
 drop_loot($a,'weapon','smg',1,1000,900);$r=sync_loot($a,1000,900);verify_loot('duplicate weapon stacks and disappears',count($r['state']['drops'])===0&&own_loot($r,$a)['gunCounts']['smg']===2);drop_loot($a,'weapon','smg',1,1000,900);
 $b=handle_action($db,['action'=>'join','code'=>$a['code']]);$r=sync_loot($b,1000,900);verify_loot('teammate receives independent inventory and same pickup disappears',own_loot($r,$b)['owned']===['pistol','smg']&&own_loot($r,$b)['ammo']['pistol']===50&&own_loot($r,$b)['ammo']['smg']===0&&!$r['state']['drops']);
 $r=act_loot('reset',$a);verify_loot('reset clears drops but never refills inventory',own_loot($r,$a)['ammo']===$me['ammo']&&!$r['state']['drops']&&!$r['state']['projectiles']);
 // Exhaust all 50 starter rounds through the real authoritative action handler.
 $c=handle_action($db,['action'=>'create','url'=>'demo']);edit_loot($c,function(&$s,&$scene){$scene=['width'=>1200,'height'=>1100,'title'=>'Empty','source'=>'isolated','nodes'=>[]];});
 for($i=0;$i<50;$i++){
  edit_loot($c,function(&$s)use($c){$s['players'][$c['id']]['credit']=1.2;});
  $r=sync_loot($c,400,600,'pistol',[['id'=>sprintf('%016x',1000+$i),'x'=>400,'y'=>600,'angle'=>0,'weapon'=>'pistol']]);
 }
 $last=$r['state']['seq'];verify_loot('exactly fifty starter shots then zero',own_loot($r,$c)['ammo']['pistol']===0&&$last===50&&$r['state']['drops']===[],$last);
 $r=sync_loot($c,400,600,'pistol',[['id'=>'ffffffffffffffff','x'=>400,'y'=>600,'angle'=>0,'weapon'=>'pistol']]);verify_loot('fifty-first shot creates no projectile or launch',own_loot($r,$c)['ammo']['pistol']===0&&$r['state']['seq']===$last);
 $r=act_loot('reset',$c);$r=act_loot('join',$c);verify_loot('zero rounds stays zero after reset and reconnect',own_loot($r,$c)['ammo']['pistol']===0);
 drop_loot($c,'ammo','smg',30);$r=sync_loot($c,400,600,'pistol',[],2);verify_loot('other ammunition cannot refill empty pistol',own_loot($r,$c)['ammo']['pistol']===0&&own_loot($r,$c)['ammo']['smg']===30);
 drop_loot($c,'ammo','pistol',12);$r=sync_loot($c,400,600,'pistol',[],2);verify_loot('only pistol ammo pickup restores pistol shots',own_loot($r,$c)['ammo']['pistol']===12);
 edit_loot($c,function(&$s)use($c){unset($s['players'][$c['id']]['inventoryVersion'],$s['players'][$c['id']]['owned'],$s['players'][$c['id']]['ammo']);unset($s['players'][$c['id']]['economyVersion']);$s['players'][$c['id']]['weapon']='rocket';});
 $r=act_loot('join',$c);verify_loot('old player migrates once to starter inventory',own_loot($r,$c)['owned']===['pistol']&&own_loot($r,$c)['ammo']['pistol']===50&&own_loot($r,$c)['weapon']==='pistol');
 $r=sync_loot($c,400,600,'pistol',[['id'=>'ababffffababffff','x'=>400,'y'=>600,'angle'=>0,'weapon'=>'pistol']],2);$r=act_loot('join',$c);verify_loot('migration is not repeated on next request',own_loot($r,$c)['ammo']['pistol']===49);
 $specs=[];for($i=0;$i<1000;$i++){if($spec=loot_spec($i))$specs[$spec['kind'].':'.$spec['weapon']]=($specs[$spec['kind'].':'.$spec['weapon']]??0)+1;}
 verify_loot('random table includes all three weapons four ammo types and coins',count($specs)===8&&array_sum($specs)===390,$specs);
 $empty=['width'=>1200,'height'=>2000,'nodes'=>[]];$bounds=['width'=>1200,'height'=>2000,'nodes'=>[['id'=>0,'x'=>600,'y'=>120,'w'=>25,'h'=>40,'hp'=>1,'type'=>'text','text'=>'Target','font'=>20,'color'=>'#123']]];
 foreach(array_keys(BALLISTICS) as $weapon)foreach([0,-.25,2.9] as $angle){$scene=$angle===0?$bounds:$empty;$path=ballistic_path($scene,[],100,100,$angle,$weapon);$vectors[]=['scene'=>$scene,'destroyed'=>[],'x'=>100,'y'=>100,'angle'=>$angle,'weapon'=>$weapon,'expected'=>$path];verify_loot('parabolic path '.$weapon.' angle '.$angle,$path['gravity']>0&&$path['duration']>0&&$path['duration']<=2&&is_finite($path['end']['y']));}
 $path=ballistic_path($bounds,[],100,100,0,'pistol');verify_loot('curve hits a target missed by a straight ray',$path['hit']===0&&ray_rect(100,100,1,0,$bounds['nodes'][0])===null&&$path['end']['y']>120,$path['end']);
 $r=act_loot('reset',$a);edit_loot($a,function(&$s,&$scene)use($bounds,$a){$scene=$bounds+['title'=>'Curved collision','source'=>'isolated'];$s['players'][$a['id']]['credit']=1.2;});
 $r=sync_loot($a,100,100,'pistol',[['id'=>'fedcfedcfedcfedc','x'=>100,'y'=>100,'angle'=>0,'weapon'=>'pistol']],3);verify_loot('damage waits for ballistic arrival',!$r['state']['destroyed']&&count($r['state']['projectiles'])===1);
 edit_loot($a,function(&$s){foreach($s['projectiles'] as &$shot)$shot['started']-=3;});$r=sync_loot($a,100,100,'pistol',[],3);verify_loot('curved collision settles damage exactly once',$r['state']['destroyed']===[0]&&own_loot($r,$a)['score']===1);
 $state=['drops'=>array_fill(0,64,['id'=>'synthetic'])];spawn_loot($state,['x'=>100,'y'=>100,'w'=>30,'h'=>30]);verify_loot('drop cache has hard active count bound',count($state['drops'])===64);
 $now=microtime(true);$state=['drops'=>[['born'=>$now-301]],'destroyed'=>[]];advance_loot($state,$empty,$now);verify_loot('old unclaimed drops expire',!$state['drops']);
 $state=['drops'=>[],'destroyed'=>[]];for($i=0;$i<500;$i++)spawn_loot($state,['x'=>100,'y'=>100,'w'=>30,'h'=>30]);verify_loot('actual random generation produces bounded public pickups',count($state['drops'])>0&&count($state['drops'])<=64,count($state['drops']));
}catch(Throwable $e){verify_loot('runner exception',false,get_class($e).': '.$e->getMessage());}
$report=['php'=>PHP_VERSION,'sqlite'=>$db->query('SELECT sqlite_version()')->fetchColumn(),'rows'=>$rows,'passed'=>count(array_filter($rows,fn($r)=>$r['status']==='PASS')),'failed'=>count(array_filter($rows,fn($r)=>$r['status']!=='PASS'))];file_put_contents(getenv('RAIDERS_RESULT'),json_encode($report,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE));file_put_contents(dirname(getenv('RAIDERS_RESULT')).'/ballistics-vectors.json',json_encode($vectors));echo json_encode(['passed'=>$report['passed'],'failed'=>$report['failed']]),PHP_EOL;exit($report['failed']?1:0);
