const physicsURL=new URL('./physics.js',import.meta.url);physicsURL.search=new URL(import.meta.url).search;
const {rayRect,movePlayer,PAGE_SIDE_MARGIN}=await import(physicsURL.href);
const arsenalURL=new URL('./arsenal.js',import.meta.url);arsenalURL.search=new URL(import.meta.url).search;
const {CombatEffects,drawWeapon,muzzlePoint,loadArsenal,ROCKET_SPEED}=await import(arsenalURL.href);
const combat=new CombatEffects();loadArsenal();
const lootURL=new URL('./loot.js',import.meta.url);lootURL.search=new URL(import.meta.url).search;
const {drawDrops,drawBombs,pickupCluster,weaponLabels,ammoLabels}=await import(lootURL.href);
const imageImportURL=new URL('./image-import.js',import.meta.url);imageImportURL.search=new URL(import.meta.url).search;
const {prepareLocalImage,uploadLocalImage}=await import(imageImportURL.href);
const ballisticsURL=new URL('./ballistics.js',import.meta.url);ballisticsURL.search=new URL(import.meta.url).search;
const {traceShot,ballisticPath,BALLISTICS}=await import(ballisticsURL.href);
const soundURL=new URL('./sound.js',import.meta.url);soundURL.search=new URL(import.meta.url).search;
const {GameSound}=await import(soundURL.href);const soundFX=new GameSound();
const economyURL=new URL('./economy.js',import.meta.url);economyURL.search=new URL(import.meta.url).search;
const {initEconomy}=await import(economyURL.href);
const pageURL=new URL('./page.js',import.meta.url);pageURL.search=new URL(import.meta.url).search;
const {OriginalPage}=await import(pageURL.href);
const collisionURL=new URL('./collision.js',import.meta.url);collisionURL.search=new URL(import.meta.url).search;
const {collisionGrid,collisionNodes}=await import(collisionURL.href);
const shareCardURL=new URL('./share-card.js',import.meta.url);shareCardURL.search=new URL(import.meta.url).search;
const {renderShareCard,buildShareSummary}=await import(shareCardURL.href);
function readAttribution(){
 const params=new URLSearchParams(location.search);
 let stored=null;
 try{stored=JSON.parse(sessionStorage.getItem('raiders:utm')||'null');}catch{}
 const urlSource=(params.get('utm_source')||'').trim().toLowerCase();
 const hasRoom=!!params.get('room');
 const info={
  source:urlSource||stored?.source||(hasRoom?'room_invite':'direct'),
  campaign:(params.get('utm_campaign')||'').trim().toLowerCase()||stored?.campaign||'',
  content:(params.get('utm_content')||'').trim().toLowerCase()||stored?.content||'',
 };
 try{sessionStorage.setItem('raiders:utm',JSON.stringify(info));}catch{}
 return info;
}
const attribution=readAttribution();
const trackedOnce=new Set();
function trackEvent(event,once=false){
 if(once&&trackedOnce.has(event))return;
 if(once)trackedOnce.add(event);
 fetch('api.php',{method:'POST',headers:{'Content-Type':'application/json'},keepalive:true,body:JSON.stringify({action:'track',event,...attribution})}).catch(()=>{});
}
trackEvent('visit',true);
const $=id=>document.getElementById(id),canvas=$('game'),ctx=canvas.getContext('2d');
const names=['pistol','smg','shotgun','rocket'],cooldown={pistol:220,smg:100,shotgun:650,rocket:950};
const keys={left:false,right:false,jump:false,down:false};
const p={x:120,y:100,vx:0,vy:0,angle:.15,weapon:'pistol',grounded:false};
let scene=null,auth=null,destroyed=new Set(),hp={},players=[],epoch=0,seq=0,host='',pending=[],effects=[],particles=[],images=new Map();
let drops=[],unpaintedDrops=new Set(),pickupSeq=0,owned=new Set(['pistol']),ammo={},emptyNoticeAt=0;
let playerDeaths=0,pendingFall=false,lastRoomStateAt=0;
let serverOwned=['pistol'],serverAmmo=null,syncingGeneration=-1,urgentSync=false;
let coins=0,serverCoins=0,ownScore=0,ownPoints=0,gunCounts={pistol:0,smg:0,shotgun:0,rocket:0},serverGunCounts={...gunCounts};
let settingsRevision=-1;
let lastSyncStartedAt=-Infinity;
let nextImpactAt=null,traceDestroyed=destroyed;
const hitPreviews=new Map();
let layoutBusy=false,layoutNextTryAt=0,sceneVersion=0,sceneRefreshBusy=false,manualCamera=null;
let roundFinished=false,shownResult='',lastResult=null,lastShareUrl='',touchPan=null;
let roomIsPublic=false,comboCount=0,comboUntil=0,comboPopTimer=0,comboMilestone=0;
const reduceMotion=()=>matchMedia('(prefers-reduced-motion: reduce)').matches;
function bumpCombo(added){
 if(!added||added<=0)return;
 const now=performance.now();
 if(now>comboUntil){comboCount=0;comboMilestone=0;}
 comboCount+=added;comboUntil=now+2400;
 if(!reduceMotion())combat.shake=Math.max(combat.shake,Math.min(12,2.5+added*1.2+(comboCount>=15?3:0)));
 const badge=$('comboBadge'),num=$('comboCount');
 if(badge&&num&&comboCount>=3){
  num.textContent=String(comboCount);
  badge.hidden=false;
  badge.classList.toggle('is-hot',comboCount>=15);
  badge.classList.remove('is-pop');void badge.offsetWidth;badge.classList.add('is-pop');
  clearTimeout(comboPopTimer);comboPopTimer=setTimeout(()=>badge.classList.remove('is-pop'),140);
 }
 for(const mark of [10,25,50,100]){
  if(comboCount>=mark&&comboMilestone<mark){
   comboMilestone=mark;
   toast(`🔥 ${mark} 连击！火力全开！`);
   break;
  }
 }
}
function resetCombo(){comboCount=0;comboUntil=0;comboMilestone=0;if($('comboBadge'))$('comboBadge').hidden=true;}
let pageError='';
let battleAccountBound=false,deferredEntry=null,loginRequired=false;
const predictedPickups=new Map(),pickupRetryAt=new Map(),announcedPickups=new Set(),ammoLimits={pistol:999999,smg:999999,shotgun:999999,rocket:999999};
let width=1,height=1,scale=1,cam={x:0,y:0},mouse={x:600,y:350,active:false},firing=false,lastShot=0,paused=false,online=false;
let sound=false,networkBusy=false,syncTimer=0,failures=0,networkGeneration=0,toastTimer=0,lastFrame=performance.now(),serverOffset=0;
combat.onImpact=event=>{if(event.weapon==='rocket'){const hit=event.impacts[0];soundFX.play('explosion',Math.max(.15,1-Math.hypot(hit.x-p.x,hit.y-p.y)/1500));}};
combat.onFlightComplete=previewImpact;
const economy=initEconomy({api,credentials,clearInput,toast,track:trackEvent,onAuthChange:async account=>{loginRequired=false;if(account&&deferredEntry){const destination=deferredEntry;deferredEntry=null;await enter(destination.code,destination.url,destination.image,destination.extra||{});return;}if(account&&auth){try{const data=await api('join',credentials());activate(data);return;}catch(error){if(![401,403,404].includes(error.status))throw error;}}if(scene?.customSpec){await enter('','',null,{custom:scene.customSpec,public:roomIsPublic});return;}const url=$('url').value.trim()||(scene?.preset&&scene.preset!=='custom'?`preset:${scene.preset}`:/^https?:/.test(scene?.source||'')?scene.source:'demo');await enter('',url);}});
const originalPage=new OriginalPage({layer:$('pageLayer'),onLayout:(layout,resources)=>{
 layout.resources=resources;
 pageError='';
 updatePageReadiness();
 if(online)$('connection').textContent=pageConnection();
 submitLayout(layout);
},onError:message=>{
 pageError=message;
 updatePageReadiness();
 toast(message);
 $('connection').textContent=pageConnection();
}});
function currentPageReady(){
 return !!scene&&scene.layoutReady!==false&&(scene.mode!=='original'||(!!originalPage.layout&&!pageError));
}
function updatePageReadiness(){
 const ready=currentPageReady(),note=$('importNote'),imported=scene?.importReport;
 canvas.dataset.pageReady=String(ready);
 note.hidden=!imported&&!pageError;
 note.title=imported?.warnings?.join(' ')||'';
 if(pageError)note.textContent=pageError;
 else if(imported&&!ready)note.textContent='正在排版整页…';
 else if(imported)note.textContent=imported.imagesLoaded
  ?`已载入 ${imported.imagesLoaded} 张图片${imported.mobileFallback?' · 公开移动版':''}`
  :'整页已完成排版';
}
function pageConnection(){return pageError?'整页载入未完成':currentPageReady()?'房间已连接':'正在载入整页';}
function hasModal(){return !!document.querySelector('dialog[open]');}
function setButtonLabel(id,text){const button=$(id),label=button.querySelector('.button-text');if(label)label.textContent=text;else button.textContent=text;button.setAttribute('aria-label',text);button.title=text;}
function pickupText(item){return item.kind==='coin'?`金币 +${item.amount}`:item.kind==='weapon'?`${weaponLabels[item.weapon]} ×${item.amount}`:`${ammoLabels[item.weapon]} +${item.amount}`;}
function pickupSummary(items){
 const totals=new Map();
 for(const item of items){const key=`${item.kind}:${item.weapon}`;const previous=totals.get(key);totals.set(key,{...item,amount:item.amount+(previous?.amount||0)});}
 const limit=width<650?2:3, types=[...totals.values()];
 const contents=types.slice(0,limit).map(pickupText).join(' · ');
 return items.length===1?contents:`拾取 ${items.length} 件 · ${contents}${types.length>limit?'…':''}`;
}
let storage;try{storage=window.sessionStorage;}catch{}
function saved(k){try{return storage?.getItem(k)||null;}catch{return null;}}
function save(k,v){try{storage?.setItem(k,v);}catch{}}
function toast(message){$('toast').textContent=message;$('toast').classList.add('show');clearTimeout(toastTimer);toastTimer=setTimeout(()=>$('toast').classList.remove('show'),4000);}
async function api(action,data={},signal){
 const controller=new AbortController(),timer=setTimeout(()=>controller.abort(),['create','layout'].includes(action)?35000:7000);
 if(signal)signal.addEventListener('abort',()=>controller.abort(),{once:true});
 try{const r=await fetch('api.php',{method:'POST',headers:{'Content-Type':'application/json',...(action==='layout'?{'X-Raiders-Layout':'1'}:{})},body:JSON.stringify({action,...data}),signal:controller.signal,credentials:'same-origin'});const d=await r.json();if(!r.ok||!d.ok){const e=new Error(d.error||'服务暂不可用');e.status=r.status;throw e;}return d;}finally{clearTimeout(timer);}
}
async function refreshStarterInfo(){
 try{
  const {settings}=await api('settings');
  if(!settings||settings.revision<settingsRevision||!Number.isInteger(settings.starterPistolAmmo))return;
  settingsRevision=settings.revision;
  const count=settings.starterPistolAmmo;
  $('starterInfo').textContent=count?`新角色配发手枪和 ${count} 发基础子弹。`:'新角色配发基础手枪。';
 }catch{/* The server's room state supplies the actual inventory independently. */}
}
function credentials(){return auth?{code:auth.code,id:auth.id,token:auth.token}:{};}
function horizontalCamera(){
 const viewWidth=width/scale,center=(scene.width-viewWidth)/2;
 if(scene.mode==='original'){
  if(manualCamera)return clampPageX(manualCamera.x);
  if(viewWidth+.01>=scene.width&&p.x>=0&&p.x<=scene.width)return center;
 }
 if(viewWidth>=scene.width+PAGE_SIDE_MARGIN*2)return center;
 return Math.max(-PAGE_SIDE_MARGIN,Math.min(scene.width+PAGE_SIDE_MARGIN-viewWidth,p.x-viewWidth*.45));
}
function resize(){width=canvas.clientWidth;height=canvas.clientHeight;const ratio=Math.min(devicePixelRatio||1,2);canvas.width=Math.round(width*ratio);canvas.height=Math.round(height*ratio);scale=scene?.mode==='original'&&scene.width<=650?Math.min(1,width/scene.width):width<650?.82:Math.min(1,(width-80)/1200);}
new ResizeObserver(resize).observe(canvas);
function preload(){images=new Map();for(const n of scene.nodes)if(n.asset&&!images.has(n.asset)){if(scene.mode==='original'&&!n.imageUrl)continue;const img=new Image();img.src=n.imageUrl||(/^[a-f0-9]{64}$/.test(n.asset)?`api.php?asset=${n.asset}`:`assets/${n.asset}.svg`);images.set(n.asset,img);}}
function useScene(next){const pendingLayout=scene?.layoutReady===false;if(scene?.pageToken!==next.pageToken)pageError='';scene=next;sceneVersion=next.version||0;if(scene.nodes.length>600)Object.defineProperty(scene,'_grid',{value:collisionGrid(scene.nodes),configurable:true});if(pendingLayout&&next.layoutReady&&next.spawn)Object.assign(p,{x:next.spawn.x,y:next.spawn.y,vx:0,vy:0});preload();originalPage.open(scene);updatePageReadiness();$('arena').classList.toggle('page-mode',scene.mode==='original');resize();originalPage.paintDestroyed(destroyed);}
function projectileTargets(shot){
 const targets=new Set();
 if(shot.weapon==='rocket'){
  const {x,y}=shot.impacts[0],radius=100;
  for(const node of collisionNodes(scene,x-radius,y-radius,x+radius,y+radius)){
   const dx=Math.max(node.x-x,0,x-node.x-node.w);
   const dy=Math.max(node.y-y,0,y-node.y-node.h);
   if(Math.hypot(dx,dy)<radius)targets.add(node.id);
  }
 }else{
  for(const path of shot.paths||[])if(path.hit!==null&&path.hit!==undefined)targets.add(path.hit);
 }
 return targets;
}
function updateTraceTargets(){
 traceDestroyed=destroyed;
 const pendingDamage=new Map();
 for(const preview of hitPreviews.values()){
  for(const target of preview.targets)pendingDamage.set(target,(pendingDamage.get(target)||0)+preview.damage);
 }
 for(const [id,damage] of pendingDamage){
  const health=hp[id]??scene.nodes[id]?.hp;
  if(destroyed.has(id)||damage<health||health===undefined)continue;
  if(traceDestroyed===destroyed)traceDestroyed=new Set(destroyed);
  traceDestroyed.add(id);
 }
}
function previewImpact(shot,now){
 if(!online||roundFinished||shot.player!==auth?.id)return;
 const targets=projectileTargets(shot);
 for(const id of targets)if(destroyed.has(id)||shot.damaged?.[id])targets.delete(id);
 if(targets.size>0){
  hitPreviews.set(shot.id,{targets,damage:shot.weapon==='rocket'?3:1,point:shot.impacts[0],started:now,expires:now+1200});
  updateTraceTargets();
 }
 if(nextImpactAt!==null&&syncingGeneration!==networkGeneration)schedule(250);
}
function reconcileHitPreviews(state){
 if(hitPreviews.size){
  const flights=new Map((state.projectiles||[]).map(shot=>[shot.id,shot]));
  const queued=new Set(pending.map(shot=>shot.id));
  const resolved=new Set(state.events.filter(event=>event.kind==='impact').map(event=>event.id));
  for(const [id,preview] of hitPreviews){
   const flight=flights.get(id);
   if(resolved.has(id)||(!flight&&!queued.has(id))){hitPreviews.delete(id);continue;}
   if(flight){
    const targets=projectileTargets(flight);
    for(const target of preview.targets)if(!targets.has(target)||destroyed.has(target)||flight.damaged?.[target])preview.targets.delete(target);
    if(!preview.targets.size)hitPreviews.delete(id);
   }
  }
 }
 updateTraceTargets();
}
function drawHitPreviews(now){
 let expired=false;
 for(const [id,preview] of hitPreviews){
  if(now>=preview.expires){hitPreviews.delete(id);expired=true;continue;}
  const opacity=Math.max(0,1-(now-preview.started)/160);
  if(!opacity)continue;
  const {x,y}=preview.point;
  ctx.save();ctx.globalAlpha=opacity;ctx.strokeStyle='#d3672d';ctx.lineWidth=2;ctx.beginPath();
  for(const dx of [-1,1])for(const dy of [-1,1]){ctx.moveTo(x+dx*4,y+dy*4);ctx.lineTo(x+dx*9,y+dy*9);}
  ctx.stroke();ctx.restore();
 }
 if(expired)updateTraceTargets();
}
async function submitLayout(layout){
 if(!auth||layoutBusy||pageError||performance.now()<layoutNextTryAt||scene?.mode!=='original'||scene.layoutReady||host!==auth.id)return;const generation=networkGeneration;layoutBusy=true;
 try{const data=await api('layout',{...credentials(),layout});if(generation!==networkGeneration)return;useScene(data.scene);economy.setAccount(data.account??null);applyState(data.state);$('connection').textContent=pageConnection();toast('整页已载入，滚动或滑动浏览，开火开始破坏。');}catch(error){if(generation===networkGeneration){layoutNextTryAt=performance.now()+2500;if(error.status&&error.status<500){pageError=error.message;updatePageReadiness();$('connection').textContent=pageConnection();$('importNote').hidden=false;$('importNote').textContent=error.message;}toast(error.message);}}finally{layoutBusy=false;}
}
async function refreshScene(){if(!auth||sceneRefreshBusy)return;sceneRefreshBusy=true;const generation=networkGeneration;try{const data=await api('scene',credentials());if(generation!==networkGeneration)return;useScene(data.scene);applyState(data.state);}catch(error){if(generation===networkGeneration)toast(error.message);}finally{sceneRefreshBusy=false;}}
function applyState(s,initial=false){
 if(!initial&&s.epoch<epoch)return;
 if(!initial&&s.epoch===epoch&&(s.seq<seq||(s.serverTime||0)<lastRoomStateAt))return;
 lastRoomStateAt=s.serverTime||0;
 const changed=epoch!==s.epoch;
 if(changed){destroyed.clear();particles=[];effects=[];pending=[];hitPreviews.clear();predictedPickups.clear();pickupRetryAt.clear();announcedPickups.clear();seq=0;pickupSeq=0;combat.clear();resetCombo();if(epoch&&!initial)toast('网页已恢复，武器和剩余弹药保留。');epoch=s.epoch;}
 const fresh=new Set(s.destroyed);
 let newlyBroken=0;
 if(!initial&&!changed)for(const id of fresh)if(!destroyed.has(id)&&scene.nodes[id]?.type!=='bomb'){debris(scene.nodes[id]);newlyBroken++;}
 if(newlyBroken>0)bumpCombo(newlyBroken);
 destroyed=fresh;hp=s.hp;players=s.players;host=s.host;roomIsPublic=!!s.isPublic;
 if($('roomPublicToggle')){$('roomPublicToggle').checked=roomIsPublic;$('roomPublicToggle').disabled=host!==auth?.id;}
 if(s.serverTime)serverOffset=s.serverTime-Date.now()/1000;
 nextImpactAt=Number.isFinite(s.nextImpactAt)?s.nextImpactAt:null;
 if(s.result)hitPreviews.clear();
 reconcileHitPreviews(s);
 combat.reconcile(s.projectiles,s.serverTime||Date.now()/1000);
 if(!initial)for(const e of s.events)if(e.seq>seq){if(e.kind==='impact'||e.kind==='bomb')combat.impact(e);else if(e.player!==auth?.id){combat.launch(e,performance.now(),Math.max(0,(s.serverTime||0)-(e.started||s.serverTime||0)));soundFX.play(e.weapon,.45);}}
 seq=s.seq;$('online').textContent=`${players.length} / 4 人`;
 const pct=Math.round(100*destroyed.size/Math.max(1,scene.nodes.length));$('percent').textContent=`${pct}%`;$('progress').style.width=`${pct}%`;
 const me=players.find(x=>x.id===auth?.id);
 const deaths=me?.deaths??0;
 if(me&&(initial||changed||deaths>playerDeaths)){
  const respawned=!initial&&deaths>playerDeaths;
  if(respawned||pendingFall){
   Object.assign(p,{x:me.x,y:me.y,vx:0,vy:0,grounded:false});
   clearInput();mouse.active=false;manualCamera=null;
   cam.x=horizontalCamera();cam.y=Math.max(-35,p.y-height/scale*.38);
  }
  pendingFall=false;
  if(respawned)toast(me.deathCause==='bomb'?'被炸弹炸中，已重生。':'坠落死亡，已重生。');
 }
 if(me){playerDeaths=deaths;canvas.dataset.deaths=String(playerDeaths);}
 $('score').textContent=`你拆了 ${me?.score||0} 块 · 全队 ${destroyed.size} 块${deaths?` · 死亡 ${deaths} 次`:''}`;
 if(me){serverOwned=me.owned||['pistol'];serverAmmo=me.ammo||{};serverCoins=me.coins||0;serverGunCounts=me.gunCounts||{pistol:0,smg:0,shotgun:0,rocket:0};battleAccountBound=!!me.accountBound;ownScore=me.score||0;ownPoints=me.pointsEarned??ownScore;if(initial)p.weapon=me.weapon||'pistol';}
 const knownDrops=new Set(changed?[]:drops.map(item=>item.id));
 drops=s.drops||[];
 const recentlyReceived=drops.filter(item=>!knownDrops.has(item.id)||unpaintedDrops.has(item.id));
 unpaintedDrops=new Set(recentlyReceived.map(item=>item.id));
 const collected=(s.pickups||[]).filter(item=>item.seq>pickupSeq&&item.player===auth?.id&&!announcedPickups.has(item.id));
 if(!initial&&collected.length)toast(pickupSummary(collected));roundFinished=!!s.result;if(roundFinished)predictedPickups.clear();
 pickupSeq=s.lootSeq||0;updateInventory();if(s.result)showResult(s.result);
 originalPage.paintDestroyed(destroyed);if((s.sceneVersion||0)>sceneVersion)refreshScene();else if(scene.mode==='original'&&!scene.layoutReady&&originalPage.layout)submitLayout(originalPage.layout);
 $('reset').disabled=host!==auth?.id;$('reset').title=host===auth?.id?'恢复本房间的所有文字和图片':'只有房主可以恢复网页';
}
function activate(data){
 auth={code:data.code,id:data.id,token:data.token};save(`raiders:${auth.code}`,JSON.stringify(auth));destroyed=new Set();epoch=0;seq=0;pending=[];players=[];manualCamera=null;layoutBusy=false;loginRequired=false;economy.setAccount(data.account??null);useScene(data.scene);applyState(data.state,true);$('urlForm').classList.remove('mobile-open');$('urlToggle').setAttribute('aria-expanded','false');
 const me=players.find(x=>x.id===auth.id);Object.assign(p,{x:me?.x??120,y:me?.y??100,vx:0,vy:0});cam={x:horizontalCamera(),y:Math.max(0,p.y-height/scale*.4)};
 $('pageTitle').textContent=scene.title;$('source').textContent=scene.source;$('roomCode').textContent=auth.code;
 history.replaceState(null,'',`${location.pathname}?room=${auth.code}`);online=true;failures=0;$('connection').textContent=pageConnection();schedule(100);
}
async function enter(code='',url='',image=null,extra={}){
 if(auth&&!battleAccountBound&&!economy.current()&&(coins>0||ownScore>0||Object.values(gunCounts).some(count=>count>0))){deferredEntry={code,url,image,extra};clearInput();$('resultDialog').close();$('roomDialog').close();$('customDialog')?.close();economy.openAccount();toast('先登录保存本局物资，再带着背包继续。');return;}
 if(networkBusy)return;networkBusy=true;networkGeneration++;urgentSync=false;predictedPickups.clear();clearTimeout(syncTimer);const old=auth;auth=null;online=false;pending=[];clearInput();resetCombo();$('load').disabled=true;$('connection').textContent=extra.quickJoin?'正在匹配公开房':code?'正在加入房间':'正在载入场景';
 try{
  const name=$('name').value||'突击队员',mobile=matchMedia('(max-width: 650px)').matches||/Android|iPhone|iPad|Mobile/i.test(navigator.userAgent);
  let data;
  if(extra.quickJoin){data=await api('quick_join',{name,exclude:old?.code||''});}
  else if(code){let previous={};try{previous=JSON.parse(saved(`raiders:${code}`)||'{}');}catch{}data=await api('join',{...previous,code,name});}
  else if(image){data=await uploadLocalImage(image,{name,mobile,signal:AbortSignal.timeout(35000)});}
  else data=await api('create',{url,name,mobile,...(extra.custom?{custom:extra.custom}:{}),...(extra.public?{public:true}:{})});
  activate(data);refreshStarterInfo();if(old&&old.code!==auth.code)api('leave',old).catch(()=>{});$('roomDialog').close();$('customDialog')?.close();
  toast(!currentPageReady()?'正在载入整页，请稍候。':extra.quickJoin?(data.matched?'已匹配到公开突击队！快一起开火！':'暂无人少公开房，已为你新开一间公开房，等待路人加入！'):code?'已加入突击队。一起开火！':image?'图片已载入。打碎图片，留意炸弹。':'网页已就位，瞄准后按住鼠标开火。');
 }catch(e){auth=old;if(old){online=true;schedule(500);}else{$('connection').textContent='进入失败';toast(`${e.message} 可点击“载入网页”重试示例。`);}if(old)toast(e.message);}
 finally{networkBusy=false;$('load').disabled=false;}
}
function schedule(ms){
 clearTimeout(syncTimer);
 if(nextImpactAt!==null&&!document.hidden){
  const untilImpact=(nextImpactAt-(Date.now()/1000+serverOffset))*1000;
  ms=Math.min(ms,Math.max(0,untilImpact));
 }
 ms=Math.max(ms,180-(performance.now()-lastSyncStartedAt));
 syncTimer=setTimeout(sync,ms);
}
async function sync(){
 if(!auth||networkBusy)return schedule(400);if(syncingGeneration===networkGeneration){urgentSync=true;return;}
 const generation=networkGeneration,identity=auth,batch=pending.slice(0,8),sentIds=new Set(batch.map(x=>x.id)),pickupBatch=[...predictedPickups.keys()],sentHazard=pendingFall;syncingGeneration=generation;urgentSync=false;lastSyncStartedAt=performance.now();
 try{const d=await api('sync',{...credentials(),epoch,state:{x:p.x,y:p.y,angle:p.angle,weapon:p.weapon,deaths:playerDeaths},shots:batch});if(generation!==networkGeneration||identity!==auth)return;pending=pending.filter(x=>!sentIds.has(x.id));
  const accepted=new Set((d.state.pickups||[]).filter(item=>item.player===auth.id).map(item=>item.id));let corrected=false;
  for(const id of [...predictedPickups.keys()])if(accepted.has(id)||pickupBatch.includes(id)){if(!accepted.has(id)){pickupRetryAt.set(id,performance.now()+700);corrected=true;}predictedPickups.delete(id);}
  economy.setAccount(d.account??null);applyState(d.state);
  // A teammate may have destroyed the bomb before our contact reached the server.
  if(sentHazard&&pendingFall){const me=d.state.players.find(player=>player.id===identity.id);if(me){Object.assign(p,{x:me.x,y:me.y,vx:0,vy:0});pendingFall=false;$('toast').classList.remove('show');}}
  if(corrected&&!sentHazard)toast('拾取结果已同步，库存以房间实际结果为准。');failures=0;online=true;$('connection').textContent=pageConnection();}
 catch(e){if(generation!==networkGeneration)return;nextImpactAt=null;hitPreviews.clear();traceDestroyed=destroyed;predictedPickups.clear();updateInventory();failures++;online=false;clearInput();$('connection').textContent=failures>3?'连接中断，正在重试':'重新连接中';if(e.status===401){loginRequired=true;economy.setAccount(null);$('connection').textContent='请重新登录';toast(e.message);return;}if(e.status===403||e.status===404){auth=null;pending=[];toast(e.message||'房间已失效，请新开一局。');return;}}
 finally{if(syncingGeneration===generation)syncingGeneration=-1;if(generation===networkGeneration&&auth&&!loginRequired)schedule(failures?Math.min(8000,500*2**failures):urgentSync?0:(document.hidden?1500:250));}
}
function availableAmmo(name){return Math.max(0,(ammo[name]||0)-pending.filter(shot=>shot.weapon===name).length);}
function updateInventory(){
 if(!serverAmmo)return;
 owned=new Set(serverOwned);ammo={...serverAmmo};coins=serverCoins;gunCounts={...serverGunCounts};for(const item of predictedPickups.values()){if(item.kind==='coin')coins+=item.amount;else if(item.kind==='weapon'){owned.add(item.weapon);gunCounts[item.weapon]=(gunCounts[item.weapon]||0)+item.amount;}else ammo[item.weapon]=Math.min(ammoLimits[item.weapon],(ammo[item.weapon]||0)+item.amount);}if(!owned.has(p.weapon))p.weapon='pistol';economy.setBattleInventory({coins,points:ownPoints});
 document.querySelectorAll('[data-weapon]').forEach(b=>{const name=b.dataset.weapon,unlocked=owned.has(name),count=availableAmmo(name),yes=p.weapon===name;b.disabled=!unlocked;b.classList.toggle('locked',!unlocked);b.classList.toggle('empty',unlocked&&!count);b.classList.toggle('selected',yes);b.dataset.ammo=unlocked?(count>=1000?`${(count/1000).toFixed(1)}k`:String(count)):'—';b.setAttribute('aria-pressed',String(yes));b.setAttribute('aria-label',`${weaponLabels[name]}，${unlocked?`${ammoLabels[name]} ${count} 发`:`尚未拾取，已存弹药 ${count} 发`}`);b.title=unlocked?`${ammoLabels[name]} ${count} 发`:'打碎网页，靠近掉落的武器箱拾取';const label=b.querySelector('.ammo-count');if(label)label.textContent=unlocked?`${count} 发`:(count?`未拾取 · 存 ${count}`:'未拾取');const badge=b.querySelector('.gun-count');if(badge){badge.hidden=(gunCounts[name]||0)<2;badge.textContent=`×${gunCounts[name]||0}`;}});
 const hud=$('ammoHud');if(hud){const count=availableAmmo(p.weapon);$('currentWeapon').textContent=weaponLabels[p.weapon];$('currentAmmo').textContent=`${ammoLabels[p.weapon]} · ${count} 发`;$('ammoHint').textContent=count?'打碎网页掉落物资 · 靠近自动拾取':'弹药耗尽，寻找对应弹药或请队友开火';hud.classList.toggle('empty',!count);}
}
function predictPickups(now){
 if(!online||!auth||pendingFall||paused||hasModal())return;
 const eligible=drops.filter(item=>!predictedPickups.has(item.id)&&(pickupRetryAt.get(item.id)||0)<=now);
 const found=pickupCluster(eligible,p).slice(0,Math.max(0,64-predictedPickups.size));
 if(!found.length||found.some(item=>unpaintedDrops.has(item.id)))return;
 for(const item of found){predictedPickups.set(item.id,item);announcedPickups.add(item.id);}
 updateInventory();
 while(announcedPickups.size>128)announcedPickups.delete(announcedPickups.values().next().value);while(pickupRetryAt.size>128)pickupRetryAt.delete(pickupRetryAt.keys().next().value);
 toast(pickupSummary(found));urgentSync=true;if(syncingGeneration!==networkGeneration)schedule(0);
}
function selectWeapon(name){if(!owned.has(name))return toast('这把枪还没有拾取，先打碎网页寻找武器箱。');p.weapon=name;updateInventory();}
document.querySelectorAll('[data-weapon]').forEach(b=>b.addEventListener('click',()=>selectWeapon(b.dataset.weapon)));
function drawNode(n,alpha=1){
 ctx.globalAlpha=alpha;if(n.type==='image'){const img=images.get(n.asset);if(img?.complete&&img.naturalWidth)ctx.drawImage(img,n.sx*img.naturalWidth,n.sy*img.naturalHeight,n.sw*img.naturalWidth,n.sh*img.naturalHeight,n.x,n.y,n.w+.3,n.h+.3);else{ctx.fillStyle='#a7c3b5';ctx.fillRect(n.x,n.y,n.w,n.h);}}
 else{ctx.font=`${n.font>=30?700:400} ${n.font}px "Microsoft YaHei",system-ui,sans-serif`;ctx.fillStyle=n.color;ctx.textBaseline='top';ctx.fillText(n.text,n.x,n.y);}ctx.globalAlpha=1;
 if(hp[n.id]){ctx.strokeStyle='#b65f39';ctx.lineWidth=2;ctx.beginPath();ctx.moveTo(n.x+4,n.y+3);ctx.lineTo(n.x+n.w*.6,n.y+n.h*.7);ctx.lineTo(n.x+n.w-5,n.y+5);ctx.stroke();}
}
function debris(n){if(!n)return;particles.push({node:n,x:n.x,y:n.y,vx:(Math.random()-.5)*210,vy:-80-Math.random()*140,life:1.4,max:1.4,angle:0,spin:(Math.random()-.5)*5});burst(n.x+n.w/2,n.y+n.h/2,3);if(particles.length>240)particles.splice(0,particles.length-240);}
function burst(x,y,count){for(let i=0;i<count;i++)particles.push({x,y,vx:(Math.random()-.5)*500,vy:(Math.random()-.5)*420,life:.3+Math.random()*.35,max:.65,color:i%2?'#e9b45c':'#95b66e',size:2+Math.random()*4});if(particles.length>300)particles.splice(0,particles.length-300);}
function shotSound(){soundFX.play(p.weapon);trackEvent('shot_first',true);}
function fire(now){
 if(!online||!scene||!auth||pendingFall||roundFinished||!currentPageReady()||paused||hasModal()||now-lastShot<cooldown[p.weapon]||pending.length>=24)return;
 if(!owned.has(p.weapon)||availableAmmo(p.weapon)<=0){
  const fallback=names.find(w=>w!==p.weapon&&owned.has(w)&&availableAmmo(w)>0);
  if(fallback){p.weapon=fallback;updateInventory();toast(`当前弹药已空，已自动切换至${weaponLabels[fallback]}！`);}
  else{if(now-emptyNoticeAt>3500){toast(`${ammoLabels[p.weapon]}已用完，靠近对应弹药箱补充。`);emptyNoticeAt=now;}return;}
 }lastShot=now;
 const id=Array.from(crypto.getRandomValues(new Uint8Array(8)),x=>x.toString(16).padStart(2,'0')).join(''),muzzle=muzzlePoint(p);const shot={id,x:Math.max(0,Math.min(scene.width,muzzle.x)),y:Math.max(0,Math.min(scene.height,muzzle.y)),angle:p.angle,weapon:p.weapon,at:Date.now()/1000+serverOffset};pending.push(shot);
 const paths=traceShot(scene,traceDestroyed,shot),impacts=paths.map(path=>path.end);
 combat.launch({...shot,player:auth.id,paths,impacts,duration:Math.max(...paths.map(path=>path.duration))});updateInventory();shotSound();urgentSync=true;if(syncingGeneration!==networkGeneration)schedule(0);
}
function drawAimGuide(){
 if(!online||paused||hasModal()||(!mouse.active&&!fireTouch&&!matchMedia('(pointer: coarse)').matches)){canvas.dataset.aimGuide='';return;}
 const muzzle=muzzlePoint(p),path=ballisticPath(scene,traceDestroyed,muzzle.x,muzzle.y,p.angle,p.weapon),duration=Math.min(path.duration,850/BALLISTICS[p.weapon][0]);
 ctx.save();ctx.strokeStyle='#365f4980';ctx.lineWidth=1.3;ctx.setLineDash([4,7]);ctx.beginPath();for(let i=0;i<=30;i++){const t=duration*i/30,x=muzzle.x+path.vx*t,y=muzzle.y+path.vy*t+path.gravity*t*t/2;if(i)ctx.lineTo(x,y);else ctx.moveTo(x,y);}ctx.stroke();ctx.setLineDash([]);
 if(path.hit!==null&&duration===path.duration){ctx.strokeStyle='#365f49a0';ctx.beginPath();ctx.arc(path.end.x,path.end.y,4,0,Math.PI*2);ctx.stroke();}ctx.restore();canvas.dataset.aimGuide='parabolic';
}
const squadColors=['#b7e971','#65ddeb','#ffad6c','#c8a9fb'];
function drawPlayer(player,color,local=false){
 const x=player.x,y=player.y,a=player.angle||0,walk=local&&Math.abs(p.vx)>1?Math.sin(performance.now()/75)*6:0;
 ctx.save();ctx.translate(x,y);ctx.strokeStyle='#16352b';ctx.lineWidth=5;ctx.lineCap='round';ctx.beginPath();ctx.moveTo(0,-4);ctx.lineTo(0,9);ctx.moveTo(0,8);ctx.lineTo(-7-walk*.5,20);ctx.moveTo(0,8);ctx.lineTo(7+walk*.5,20);ctx.stroke();ctx.fillStyle=color;ctx.fillRect(-6,-8,12,16);ctx.fillStyle='#16352b';ctx.beginPath();ctx.arc(0,-15,8,0,Math.PI*2);ctx.fill();ctx.fillStyle=color;ctx.fillRect(-8,-21,16,6);ctx.fillStyle='#f9d99d';ctx.fillRect(Math.cos(a)>=0?2:-7,-16,5,4);
 drawWeapon(ctx,player.weapon||'pistol',a,combat.recoil(local?auth?.id:player.id,performance.now()));
 if(local&&keys.jump&&!p.grounded){ctx.fillStyle='#edb763';ctx.beginPath();ctx.moveTo(-7,5);ctx.lineTo(-15,25+Math.random()*10);ctx.lineTo(-2,10);ctx.fill();}
 const health=player.health??100;
 if(health<100){ctx.fillStyle='#112a25';ctx.fillRect(-12,-30,24,5);ctx.fillStyle=health<35?'#ff917b':color;ctx.fillRect(-11,-29,22*Math.max(0,health/100),3);}
 ctx.restore();
}
function reportHazard(cause){
 if(pendingFall||!auth||!online)return;
 pendingFall=true;
 clearInput();
 for(const shot of pending){combat.rockets.delete(shot.id);hitPreviews.delete(shot.id);}
 pending=[];
 updateTraceTargets();updateInventory();
 toast(cause==='bomb'?'碰到了炸弹，正在重生…':'坠落，正在重生…');
 urgentSync=true;
 if(syncingGeneration!==networkGeneration)schedule(0);
}
function render(now){
 if(comboCount>0&&now>comboUntil)resetCombo();
 const dt=Math.min(.033,(now-lastFrame)/1000);lastFrame=now;const ratio=Math.min(devicePixelRatio||1,2);ctx.setTransform(ratio,0,0,ratio,0,0);if(scene?.mode==='original')ctx.clearRect(0,0,width,height);else{ctx.fillStyle='#dce4dc';ctx.fillRect(0,0,width,height);}
 if(scene){
  const interacting=online&&!pendingFall&&!roundFinished&&!paused&&!document.hidden&&!hasModal()&&currentPageReady();
  if(interacting){const hazard=movePlayer(p,keys,dt,scene,destroyed);if(hazard)reportHazard(hazard);else predictPickups(now);}
  const targetX=horizontalCamera();const followY=Math.max(-35,Math.min(Math.max(0,scene.height-height/scale+60),p.y-height/scale*.38)),targetY=manualCamera===null?followY:clampPageY(manualCamera.y);cam.x+=(targetX-cam.x)*Math.min(1,dt*6);cam.y+=(targetY-cam.y)*Math.min(1,dt*6);originalPage.camera(cam,scale);
  if(interacting){if(mouse.active)p.angle=Math.atan2(mouse.y/scale+cam.y-(p.y-3),mouse.x/scale+cam.x-p.x);if(firing)fire(now);}
  ctx.save();ctx.scale(scale,scale);ctx.translate(-cam.x+(Math.random()-.5)*combat.shake,-cam.y);if(scene.mode!=='original'){ctx.fillStyle='#fafbf7';ctx.shadowColor='#24453120';ctx.shadowBlur=30;ctx.fillRect(0,0,scene.width,scene.height);ctx.shadowBlur=0;ctx.strokeStyle='#dce4d9';ctx.lineWidth=1;ctx.beginPath();ctx.moveTo(80,112);ctx.lineTo(Math.min(1120,scene.width-30),112);ctx.stroke();for(const n of scene.nodes)if(n.type!=='bomb'&&!destroyed.has(n.id)&&n.y+n.h>cam.y-70&&n.y<cam.y+height/scale+70)drawNode(n);}
  for(const pt of particles){pt.life-=dt;pt.vy+=650*dt;pt.x+=pt.vx*dt;pt.y+=pt.vy*dt;ctx.globalAlpha=Math.max(0,pt.life/pt.max);if(pt.node){ctx.save();ctx.translate(pt.x+pt.node.w/2,pt.y+pt.node.h/2);pt.angle+=pt.spin*dt;ctx.rotate(pt.angle);ctx.translate(-pt.node.x-pt.node.w/2,-pt.node.y-pt.node.h/2);drawNode(pt.node,Math.max(0,pt.life/pt.max));ctx.restore();}else{ctx.fillStyle=pt.color;ctx.fillRect(pt.x,pt.y,pt.size,pt.size);}ctx.globalAlpha=1;}particles=particles.filter(pt=>pt.life>0);
  if(scene.bombs)drawBombs(ctx,scene.bombs.filter(bomb=>!destroyed.has(bomb.id)));
  combat.draw(ctx,dt,now);
  drawHitPreviews(now);
  const visibleDrops=drops.filter(item=>unpaintedDrops.has(item.id)||!predictedPickups.has(item.id));
  drawDrops(ctx,visibleDrops,now,p);unpaintedDrops.clear();canvas.dataset.drops=String(visibleDrops.length);
  drawAimGuide();
  canvas.dataset.rockets=String([...combat.rockets.values()].filter(shot=>shot.weapon==='rocket').length);canvas.dataset.bullets=String([...combat.rockets.values()].filter(shot=>shot.weapon!=='rocket').length);canvas.dataset.blasts=String(combat.explosions.length);
  for(const [index,other] of players.entries()){
   const color=squadColors[other.colorIndex??index]||squadColors[0];
   if(other.id!==auth?.id)drawPlayer(other,color);
   else if(!pendingFall)drawPlayer({...p,health:other.health},color,true);
  }
  ctx.fillStyle='#874c43';ctx.fillRect(0,scene.height-25,scene.width,25);ctx.restore();
  if(mouse.active&&!paused){ctx.strokeStyle='#284d35';ctx.lineWidth=1.5;ctx.beginPath();ctx.arc(mouse.x,mouse.y,9,0,Math.PI*2);ctx.moveTo(mouse.x-14,mouse.y);ctx.lineTo(mouse.x-5,mouse.y);ctx.moveTo(mouse.x+5,mouse.y);ctx.lineTo(mouse.x+14,mouse.y);ctx.moveTo(mouse.x,mouse.y-14);ctx.lineTo(mouse.x,mouse.y-5);ctx.moveTo(mouse.x,mouse.y+5);ctx.lineTo(mouse.x,mouse.y+14);ctx.stroke();}
 }else{ctx.fillStyle='#32583b';ctx.font='20px system-ui';ctx.textAlign='center';ctx.fillText('正在把网页变成游乐场……',width/2,height/2);ctx.textAlign='left';}requestAnimationFrame(render);
}
function clearInput(){for(const k of Object.keys(keys))keys[k]=false;firing=false;}
function showResult(result){
 const key=`${auth?.code}:${result.epoch}`;if(shownResult===key||saved('raiders:result:'+key))return;shownResult=key;lastResult=result;lastShareUrl='';save('raiders:result:'+key,'shown');clearInput();const root=$('resultSummary');root.replaceChildren();
 const intro=document.createElement('p');intro.textContent=`已清空 ${result.targets} 个网页目标，自动回收 ${result.autoCollected} 份剩余物资。`;root.append(intro);
 for(const player of result.participants){const row=document.createElement('div');row.className='result-player';const name=document.createElement('strong');name.textContent=player.name;const stats=document.createElement('span');stats.textContent=`${player.pointsEarned??player.score??0} 积分 · ${player.runCoins||0} 金币`;row.append(name,stats);root.append(row);}
 if($('sharePreviewWrap'))$('sharePreviewWrap').hidden=true;
 if($('saveShareCard'))$('saveShareCard').hidden=true;
 const guestOffer=$('resultGuestOffer');
 if(!economy.current()){
  const own=result.participants.find(pl=>pl.id===auth?.id);
  const earnedCoins=own?.runCoins||coins||0,earnedPoints=own?.pointsEarned??own?.score??ownScore??0;
  if(guestOffer&&$('resultGuestText')){
   $('resultGuestText').textContent=earnedCoins>0||earnedPoints>0?`本局已收获 ${earnedPoints} 积分、${earnedCoins} 金币及战利品！游客物资仅留当前房间，2 秒注册即可永久入库。`:'游客物资仅留当前房间，2 秒一键注册即可跨设备永久保存金币与背包。';
   guestOffer.hidden=false;
  }
 }else if(guestOffer){guestOffer.hidden=true;}
 $('resultDialog').showModal();
}
function pause(value=!paused){paused=value;clearInput();$('paused').hidden=!paused;setButtonLabel('pause',paused?'继续':'暂停');$('pause').setAttribute('aria-pressed',String(paused));}
window.addEventListener('blur',clearInput);document.addEventListener('visibilitychange',clearInput);
const keyMap={KeyA:'left',ArrowLeft:'left',KeyD:'right',ArrowRight:'right',Space:'jump',ArrowUp:'jump',KeyW:'jump',KeyS:'down',ArrowDown:'down'};
window.addEventListener('keydown',e=>{if(e.target.matches('input,textarea')||hasModal())return;if(e.code==='Escape'){e.preventDefault();pause();return;}if(keyMap[e.code]){e.preventDefault();keys[keyMap[e.code]]=true;manualCamera=null;}if(/Digit[1-4]/.test(e.code))selectWeapon(names[Number(e.code.slice(-1))-1]);});
window.addEventListener('keyup',e=>{if(keyMap[e.code]){keys[keyMap[e.code]]=false;if(!e.target.matches('input'))e.preventDefault();}});
function clampPageX(x){
 const viewWidth=width/scale;
 if(viewWidth+.01>=scene.width)return (scene.width-viewWidth)/2;
 return Math.max(0,Math.min(scene.width-viewWidth,x));
}
function clampPageY(y){return Math.max(0,Math.min(Math.max(0,scene.height-height/scale),y));}
function scrollPage(dx,dy){
 if(scene?.mode!=='original'||!currentPageReady())return;
 manualCamera={x:clampPageX((manualCamera?.x??cam.x)+dx),y:clampPageY((manualCamera?.y??cam.y)+dy)};
}
canvas.addEventListener('pointermove',e=>{const r=canvas.getBoundingClientRect();mouse={x:e.clientX-r.left,y:e.clientY-r.top,active:true};if(touchPan&&e.pointerId===touchPan.id){scrollPage((touchPan.x-e.clientX)/scale,(touchPan.y-e.clientY)/scale);touchPan.x=e.clientX;touchPan.y=e.clientY;}});
canvas.addEventListener('pointerdown',e=>{if(e.button!==0)return;canvas.focus();canvas.setPointerCapture(e.pointerId);const r=canvas.getBoundingClientRect();mouse={x:e.clientX-r.left,y:e.clientY-r.top,active:true};if(e.pointerType==='touch'&&scene?.mode==='original'){touchPan={id:e.pointerId,x:e.clientX,y:e.clientY};firing=false;}else firing=true;});
canvas.addEventListener('pointerup',()=>{firing=false;touchPan=null;});canvas.addEventListener('pointercancel',()=>{firing=false;touchPan=null;});canvas.addEventListener('contextmenu',e=>e.preventDefault());canvas.addEventListener('wheel',e=>{if(scene?.mode==='original'&&!hasModal()){e.preventDefault();const pixels=e.deltaMode===1?16:e.deltaMode===2?height:1;
 if(e.shiftKey&&!e.deltaX)scrollPage(e.deltaY*pixels/scale,0);
 else scrollPage(e.deltaX*pixels/scale,e.deltaY*pixels/scale);}},{passive:false});
document.querySelectorAll('[data-key]').forEach(b=>{b.addEventListener('pointerdown',e=>{e.preventDefault();b.setPointerCapture(e.pointerId);keys[b.dataset.key]=true;manualCamera=null;});for(const name of ['pointerup','pointercancel','lostpointercapture'])b.addEventListener(name,()=>keys[b.dataset.key]=false);});
let fireTouch=null;$('fire').addEventListener('pointerdown',e=>{e.preventDefault();$('fire').setPointerCapture(e.pointerId);fireTouch={x:e.clientX,y:e.clientY,angle:p.angle};mouse.active=false;firing=true;$('fire').dataset.aiming='true';});$('fire').addEventListener('pointermove',e=>{if(fireTouch){const dx=e.clientX-fireTouch.x,dy=e.clientY-fireTouch.y;if(Math.hypot(dx,dy)>5)p.angle=Math.atan2(dy,dx);}});for(const name of ['pointerup','pointercancel','lostpointercapture'])$('fire').addEventListener(name,()=>{fireTouch=null;firing=false;$('fire').dataset.aiming='false';});
$('urlForm').addEventListener('submit',e=>{e.preventDefault();enter('',$('url').value.trim());});
$('loadImage')?.addEventListener('click',()=>$('imagePicker').click());
$('imagePicker')?.addEventListener('change',async event=>{
 const file=event.target.files?.[0];
 event.target.value='';
 if(!file||networkBusy||$('loadImage').disabled)return;
 $('loadImage').disabled=true;clearInput();toast('正在把图片转换为 WebP…');
 try {const image=await prepareLocalImage(file,AbortSignal.timeout(15000));await enter('','',image);}
 catch(error){toast(error.message||'这张图片无法载入，请换一张重试。');}
 finally {$('loadImage').disabled=false;}
});
$('joinForm').addEventListener('submit',e=>{e.preventDefault();const code=$('joinCode').value.trim().toUpperCase();if(/^[A-F0-9]{6}$/.test(code)){save('raiders:name',$('name').value);enter(code);}});
$('roomBtn').onclick=()=>{clearInput();$('roomDialog').showModal();};
$('copy').onclick=async()=>{if(!auth)return toast('请先进入一个房间。');const link=`${location.origin}${location.pathname}?room=${auth.code}&utm_source=room_invite`;trackEvent('invite_copy');try{await navigator.clipboard.writeText(link);toast('邀请链接已复制，发给朋友就能加入。');}catch{$('copyFallback').hidden=false;$('copyFallback').textContent=link;toast('请长按或选中下面的链接复制。');}};
$('reset').onclick=async()=>{if(!auth||networkBusy)return;try{const d=await api('reset',credentials());applyState(d.state);}catch(e){toast(e.message);}};
async function ensureAutoSound(){
 if(sound||saved('raiders:sound-muted')==='1'||$('sound').disabled)return;
 $('sound').disabled=true;
 try{await soundFX.enable();sound=true;setButtonLabel('sound','声音：开');$('sound').setAttribute('aria-pressed','true');$('sound').dataset.audioReady='true';}
 catch{soundFX.disable();sound=false;}
 finally{$('sound').disabled=false;}
}
$('pause').onclick=()=>pause();$('resume').onclick=()=>pause(false);$('sound').onclick=async()=>{if($('sound').disabled)return;$('sound').disabled=true;try{if(sound){soundFX.disable();sound=false;save('raiders:sound-muted','1');}else{await soundFX.enable();sound=true;save('raiders:sound-muted','0');}setButtonLabel('sound',`声音：${sound?'开':'关'}`);$('sound').setAttribute('aria-pressed',String(sound));$('sound').dataset.audioReady=String(sound);}catch(error){soundFX.disable();sound=false;toast(error.message||'暂时无法开启声音');}finally{$('sound').disabled=false;}};
function closeWelcome(autoSound=false){$('welcome').hidden=true;canvas.focus();save('raiders:help','seen');if(autoSound)ensureAutoSound();}
$('start').onclick=()=>closeWelcome(true);$('closeWelcome').onclick=()=>closeWelcome(false);$('help').onclick=()=>{$('welcome').hidden=!$('welcome').hidden;if(!$('welcome').hidden)refreshStarterInfo();};
document.querySelectorAll('[data-preset]').forEach(btn=>btn.addEventListener('click',()=>{
 const key=btn.dataset.preset;if(!key)return;
 closeWelcome(true);trackEvent('scene_preset');enter('',`preset:${key}`);
}));
$('welcomeUpload')?.addEventListener('click',()=>{closeWelcome(true);$('imagePicker')?.click();});
$('welcomeCustom')?.addEventListener('click',()=>{closeWelcome(true);$('customDialog')?.showModal();$('customTitle')?.focus();});
$('customBtn')?.addEventListener('click',()=>{clearInput();$('customDialog')?.showModal();$('customTitle')?.focus();});
$('customForm')?.addEventListener('submit',e=>{
 e.preventDefault();
 const custom={style:$('customStyle')?.value||'banner',title:$('customTitle')?.value.trim()||'',body:$('customBody')?.value.trim()||''};
 const isPub=!!$('customPublic')?.checked;
 closeWelcome(true);
 trackEvent('custom_scene');
 enter('','',null,{custom,public:isPub});
});
$('quickJoinBtn')?.addEventListener('click',()=>{closeWelcome(true);trackEvent('quick_join');enter('','',null,{quickJoin:true});});
$('welcomeQuickJoin')?.addEventListener('click',()=>{closeWelcome(true);trackEvent('quick_join');enter('','',null,{quickJoin:true});});
$('roomPublicToggle')?.addEventListener('change',async e=>{
 if(!auth||host!==auth.id)return;
 const next=!!e.target.checked;
 try{const d=await api('visibility',{...credentials(),public:next});applyState(d.state);toast(next?'房间已公开，其他玩家可随机匹配加入！':'房间已设为私密，仅凭邀请链接进入。');}
 catch(err){e.target.checked=roomIsPublic;toast(err.message);}
});
$('resultQuickSave')?.addEventListener('click',()=>{
 trackEvent('register_from_result');
 $('resultDialog').close();
 economy.openAccount('register',true);
});
$('makeShareCard')?.addEventListener('click',()=>{
 if(!lastResult)return;
 try{
  lastShareUrl=renderShareCard({result:lastResult,scene,roomCode:auth?.code||''});
  if($('sharePreviewImg'))$('sharePreviewImg').src=lastShareUrl;
  if($('sharePreviewWrap'))$('sharePreviewWrap').hidden=false;
  if($('saveShareCard'))$('saveShareCard').hidden=false;
  trackEvent('share_card');
  toast('战报图已生成，可长按或点“保存战报 PNG”发朋友圈/小红书！');
 }catch(error){toast(error.message||'战报图生成失败');}
});
$('saveShareCard')?.addEventListener('click',()=>{
 if(!lastShareUrl)return;
 const a=document.createElement('a');
 a.href=lastShareUrl;
 a.download=`page-raiders-${auth?.code||'battle'}.png`;
 a.click();
});
$('copyShareText')?.addEventListener('click',async()=>{
 if(!lastResult)return;
 const {text}=buildShareSummary({result:lastResult,scene,roomCode:auth?.code||''});
 trackEvent('invite_copy');
 try{await navigator.clipboard.writeText(text);toast('炫耀文案和邀友链接已复制，快发群里开黑！');}
 catch{toast(text);}
});
$('urlToggle').onclick=()=>{const open=$('urlForm').classList.toggle('mobile-open');$('urlToggle').setAttribute('aria-expanded',String(open));clearInput();if(open)$('url').focus();};
$('menuToggle').onclick=()=>{const open=$('arena').classList.toggle('menu-open');$('menuToggle').setAttribute('aria-expanded',String(open));clearInput();};
$('infoBtn').onclick=()=>{clearInput();$('infoTitle').textContent=scene?.title||'网页信息';$('infoSource').textContent=scene?.source||'';$('infoDetails').textContent=scene?.importReport?.warnings?.join(' ')||'当前房间共享同一份网页与破坏进度。';$('pageInfoDialog').showModal();};
$('focusPlayer').onclick=()=>{manualCamera=null;$('pageInfoDialog').close();canvas.focus();};
$('nextRound').onclick=()=>{
 $('resultDialog').close();
 if(scene?.mode==='uploaded-image'){
  if(host===auth?.id)$('reset').click();
  else $('imagePicker')?.click();
  return;
 }
 if(scene?.customSpec){enter('','',null,{custom:scene.customSpec,public:roomIsPublic});return;}
 const url=$('url').value.trim()||(scene?.preset&&scene.preset!=='custom'?`preset:${scene.preset}`:scene?.requestedSource||(/^https?:/.test(scene?.source||'')?scene.source:'demo'));enter('',url);
};
$('name').value=saved('raiders:name')||'突击队员';if(saved('raiders:help'))$('welcome').hidden=true;
selectWeapon('pistol');resize();requestAnimationFrame(render);
const startParams=new URLSearchParams(location.search);
const startRoom=startParams.get('room')?.toUpperCase()||'';
const startScene=(startParams.get('scene')||'').trim().toLowerCase();
const initialPreset=['work','exam','ads'].includes(startScene)?`preset:${startScene}`:'';
if(initialPreset)trackEvent('scene_preset');
enter(startRoom,startRoom?'':initialPreset);
