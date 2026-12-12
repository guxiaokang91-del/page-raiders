// Original vector weapon artwork and bounded Canvas combat effects.
export const ROCKET_SPEED=700;
export const GUNS={pistol:{width:34,pivot:80,kick:2},smg:{width:46,pivot:108,kick:2.5},shotgun:{width:61,pivot:109,kick:5},rocket:{width:66,pivot:99,kick:4}};
const art=new Map();
export function loadArsenal(){
 return Promise.all([...Object.keys(GUNS),'rocket-projectile'].map(name=>new Promise(resolve=>{
  const img=new Image();art.set(name,img);img.onload=()=>resolve(true);img.onerror=()=>resolve(false);const url=new URL(`./weapons/${name}.svg`,import.meta.url);url.search=new URL(import.meta.url).search;img.src=url.href;
 })));
}
export function muzzlePoint(player){const g=GUNS[player.weapon]||GUNS.pistol,r=6+(235-g.pivot)*g.width/240;return {x:player.x+Math.cos(player.angle)*r,y:player.y-3+Math.sin(player.angle)*r};}
export function drawWeapon(ctx,weapon,angle=0,recoil=0){
 const g=GUNS[weapon]||GUNS.pistol,img=art.get(weapon),s=g.width/240;
 ctx.save();ctx.translate(0,-3);ctx.rotate(angle-recoil*.055);ctx.translate(6-recoil*g.kick,0);if(Math.cos(angle)<0)ctx.scale(1,-1);
 if(img?.complete&&img.naturalWidth)ctx.drawImage(img,-g.pivot*s,-37*s,g.width,96*s);
 // Both hands wrap the grip/fore-end; the silhouette remains the actual gun.
 ctx.strokeStyle='#1e342d';ctx.lineWidth=3.3;ctx.lineCap='round';ctx.beginPath();ctx.moveTo(-7,4);ctx.lineTo(0,6);ctx.lineTo(2,2);if(weapon!=='pistol'){ctx.moveTo(-5,6);ctx.lineTo(10,9);ctx.lineTo(17,3);}ctx.stroke();ctx.fillStyle='#e2bb87';ctx.fillRect(-1,0,5,4);if(weapon!=='pistol')ctx.fillRect(15,1,5,4);ctx.restore();
}
function seeded(key){let n=2166136261;for(const c of key)n=Math.imul(n^c.charCodeAt(0),16777619);return()=>{n^=n<<13;n^=n>>>17;n^=n<<5;return(n>>>0)/4294967296;};}
function puffSprite(stops){const c=document.createElement('canvas');c.width=c.height=96;const x=c.getContext('2d'),g=x.createRadialGradient(48,48,0,48,48,48);for(const [at,color] of stops)g.addColorStop(at,color);x.fillStyle=g;x.fillRect(0,0,96,96);return c;}
const sprites={};
function initSprites(){if(sprites.fire)return;sprites.fire=puffSprite([[0,'#fffde5'],[.18,'#ffef9e'],[.4,'#ffb62e'],[.67,'#ed601c'],[1,'#c23d0900']]);sprites.smoke=puffSprite([[0,'#3b403ce0'],[.45,'#66665b80'],[1,'#565b5100']]);sprites.glow=puffSprite([[0,'#fffef5ff'],[.15,'#fffbc9ef'],[.5,'#ffc85a65'],[1,'#ff952000']]);}
export class CombatEffects{
 constructor(){initSprites();this.rockets=new Map();this.traces=[];this.flashes=[];this.particles=[];this.explosions=[];this.exploded=new Map();this.fired=new Map();this.shake=0;this.reduced=matchMedia('(prefers-reduced-motion: reduce)').matches;}
 clear(){this.rockets.clear();this.traces=[];this.flashes=[];this.particles=[];this.explosions=[];this.exploded.clear();this.fired.clear();this.shake=0;}
 recoil(id,now){return Math.max(0,1-(now-(this.fired.get(id)??-10000))/150);}
 launch(event,now=performance.now(),age=0){
  if(event.kind==='impact'){this.impact(event,now);return;}
  if(this.exploded.has(event.id))return;
  const launchTime=now-Math.max(0,age)*1000;
  let projectile=this.rockets.get(event.id);
  if(!projectile){
   const target=event.impacts[0];
   const duration=event.duration??Math.max(.02,Math.hypot(target.x-event.x,target.y-event.y)/ROCKET_SPEED);
   projectile={...event,target,duration,born:launchTime,lastTrail:0};
   this.rockets.set(event.id,projectile);
  }
  if(projectile.launchShown)return;
  projectile.launchShown=true;

  // A late launch event may arrive alongside a rocket already far from the muzzle.
  const firer=event.player||'self';
  if(now-launchTime<150&&launchTime>(this.fired.get(firer)??-Infinity))this.fired.set(firer,launchTime);
  if(now-launchTime<80){
   this.flashes.push({x:event.x,y:event.y,angle:event.angle,weapon:event.weapon,born:launchTime});
   if(this.flashes.length>40)this.flashes.shift();
   if(event.weapon!=='rocket'&&!this.reduced){
    const rng=seeded(event.id);
    this.particles.push({kind:'case',x:event.x-Math.cos(event.angle)*17,y:event.y-3,vx:-Math.cos(event.angle)*60+(rng()-.5)*60,vy:-90-rng()*70,life:.65,max:.65,size:3,angle:rng()*6,spin:10});
   }
  }
  this.bound();
 }
 reconcile(projectiles,serverTime,now=performance.now()){
  for(const e of projectiles||[]){
   if(this.exploded.has(e.id))continue;
   const existing=this.rockets.get(e.id);
   const serverBorn=now-Math.max(0,serverTime-e.started)*1000;
   if(existing){
    // A snapshot's age excludes the time the response spent on the network.
    // Keep displayed flight time moving forward even if that snapshot is older.
    const born=Math.min(existing.born,serverBorn);
    Object.assign(existing,e,{target:e.impacts[0],born});
   }else this.rockets.set(e.id,{...e,target:e.impacts[0],born:serverBorn,lastTrail:0});
  }
  this.bound();
 }
 impact(event,now=performance.now()){
  this.rockets.delete(event.id);if(this.exploded.has(event.id))return;this.exploded.set(event.id,now);
  this.onImpact?.(event);
  if(event.weapon!=='rocket'){
   const rng=seeded(event.id);for(const hit of event.impacts)for(let i=0;i<(this.reduced?2:5);i++){const a=rng()*Math.PI*2,v=50+rng()*160;this.particles.push({kind:'spark',x:hit.x,y:hit.y,vx:Math.cos(a)*v,vy:Math.sin(a)*v-30,life:.15+rng()*.16,max:.32,size:1+rng()*2});}
   this.bound();return;
  }
  const hit=event.impacts[0],rng=seeded(event.id);this.explosions.push({x:hit.x,y:hit.y,born:now,seed:rng(),radius:event.radius});if(this.explosions.length>14)this.explosions.shift();
  this.shake=this.reduced?0:Math.max(this.shake,7);
  for(let i=0;i<(this.reduced?5:18);i++){const a=rng()*Math.PI*2,v=70+rng()*230;this.particles.push({kind:i<9?'smoke':'spark',x:hit.x+Math.cos(a)*15,y:hit.y+Math.sin(a)*15,vx:Math.cos(a)*v*.6,vy:Math.sin(a)*v*.6-45,life:i<9?1+rng()*.5:.3+rng()*.4,max:i<9?1.5:.7,size:i<9?35+rng()*35:2+rng()*3});}
  for(const [id,at] of this.exploded)if(now-at>8000)this.exploded.delete(id);this.bound();
 }
 bound(){while(this.rockets.size>64)this.rockets.delete(this.rockets.keys().next().value);if(this.particles.length>220)this.particles.splice(0,this.particles.length-220);if(this.traces.length>45)this.traces.splice(0,this.traces.length-45);while(this.exploded.size>256)this.exploded.delete(this.exploded.keys().next().value);}
 draw(ctx,dt,now=performance.now()){
  this.shake=Math.max(0,this.shake-dt*24);
  // Smoke belongs behind the luminous fireball, so the impact stays readable.
  for(const pt of this.particles)if(pt.kind==='smoke'){pt.life-=dt;pt.x+=pt.vx*dt;pt.y+=pt.vy*dt;pt.size+=dt*24;pt.vx*=Math.max(0,1-dt*1.8);ctx.globalAlpha=Math.max(0,pt.life/pt.max);ctx.drawImage(sprites.smoke,pt.x-pt.size/2,pt.y-pt.size/2,pt.size,pt.size);}ctx.globalAlpha=1;
  for(const r of this.rockets.values()){
   const elapsed=Math.max(0,(now-r.born)/1000);
   if(elapsed>=r.duration){this.onFlightComplete?.(r,now);this.impact(r,now);continue;}
   const paths=r.paths||[{vx:(r.target.x-r.x)/r.duration,vy:(r.target.y-r.y)/r.duration,gravity:0,duration:r.duration}];
   for(const path of paths){
    if(elapsed>=path.duration)continue;const t=Math.min(elapsed,path.duration),at=time=>({x:r.x+path.vx*time,y:r.y+path.vy*time+path.gravity*time*time/2}),{x,y}=at(t),angle=Math.atan2(path.vy+path.gravity*t,path.vx);
    ctx.save();ctx.globalAlpha=r.weapon==='rocket'?.32:.62;ctx.strokeStyle=r.weapon==='rocket'?'#d6ac70':r.weapon==='shotgun'?'#de8c36':'#c58d29';ctx.lineWidth=r.weapon==='rocket'?2.4:1.8;ctx.beginPath();const from=Math.max(0,t-(r.weapon==='rocket'?.65:.24));for(let i=0;i<=12;i++){const point=at(from+(t-from)*i/12);if(i)ctx.lineTo(point.x,point.y);else ctx.moveTo(point.x,point.y);}ctx.stroke();ctx.restore();
    if(r.weapon!=='rocket'){ctx.save();ctx.translate(x,y);ctx.rotate(angle);ctx.shadowColor='#ffcc65';ctx.shadowBlur=7;ctx.fillStyle='#fff4bb';ctx.fillRect(-7,-1.7,9,3.4);ctx.restore();continue;}
    if(now-r.lastTrail>45&&!this.reduced){r.lastTrail=now;this.particles.push({kind:'smoke',x:x-Math.cos(angle)*22,y:y-Math.sin(angle)*22,vx:-Math.cos(angle)*12,vy:-15,life:.65,max:.65,size:17});}
    ctx.save();ctx.translate(x,y);ctx.rotate(angle);const flicker=4+Math.sin(now*.075)*3;
    ctx.drawImage(sprites.glow,-42,-14,50,28);ctx.fillStyle='#fb751f';ctx.beginPath();ctx.moveTo(-21,-4);ctx.lineTo(-43-flicker,0);ctx.lineTo(-21,4);ctx.fill();ctx.fillStyle='#fff4ae';ctx.beginPath();ctx.moveTo(-20,-2);ctx.lineTo(-33-flicker,0);ctx.lineTo(-20,2);ctx.fill();
    const img=art.get('rocket-projectile');if(img?.complete&&img.naturalWidth)ctx.drawImage(img,-24,-9,48,18);ctx.restore();
   }
  }
  for(const tr of this.traces){const a=Math.max(0,1-(now-tr.born)/tr.life);ctx.globalAlpha=a;for(const hit of tr.impacts){ctx.strokeStyle=tr.weapon==='shotgun'?'#ce8a2f':'#ebbe64';ctx.lineWidth=tr.weapon==='shotgun'?1.5:1.8;ctx.beginPath();ctx.moveTo(tr.x,tr.y);ctx.lineTo(hit.x,hit.y);ctx.stroke();}}ctx.globalAlpha=1;this.traces=this.traces.filter(e=>now-e.born<e.life);
  for(const f of this.flashes){const age=Math.max(0,(now-f.born)/1000);if(age>.08)continue;ctx.save();ctx.translate(f.x,f.y);ctx.rotate(f.angle);ctx.globalAlpha=1-age/.08;const len=f.weapon==='shotgun'?25:f.weapon==='rocket'?15:17;ctx.drawImage(sprites.glow,-12,-16,45,32);ctx.fillStyle='#ffb22b';ctx.beginPath();ctx.moveTo(0,-3);ctx.lineTo(len*.5,-7);ctx.lineTo(len*.4,-2);ctx.lineTo(len,0);ctx.lineTo(len*.4,2);ctx.lineTo(len*.5,7);ctx.lineTo(0,3);ctx.fill();ctx.fillStyle='#fffbd0';ctx.fillRect(0,-1.5,len*.6,3);ctx.restore();}this.flashes=this.flashes.filter(f=>now-f.born<80);
  for(const ex of this.explosions){const age=Math.max(0,(now-ex.born)/1000),t=age/.7;if(t>1)continue;ctx.save();ctx.translate(ex.x,ex.y);
   if(age<.16){ctx.globalAlpha=(1-age/.16)*.95;ctx.drawImage(sprites.glow,-145,-145,290,290);}
   if(age<.5){const wave=ex.radius===undefined?null:Math.min(ex.radius,18+age*260);ctx.globalAlpha=(1-age/.5)*.7;ctx.strokeStyle='#fbc46f';ctx.lineWidth=4*(1-age/.5)+1;ctx.beginPath();ctx.ellipse(0,0,wave??22+age*260,wave??15+age*190,0,0,Math.PI*2);ctx.stroke();}
   ctx.globalAlpha=Math.max(0,1-t);const grow=Math.min(1,age/.14),fade=1-t*.45;
   for(let i=0;i<7;i++){const a=i*Math.PI*2/7+ex.seed*6,r=(15+Math.sin(i*3+ex.seed)*10)*grow,size=(65+(i%3)*18)*grow*fade;ctx.drawImage(sprites.fire,Math.cos(a)*r-size/2,Math.sin(a)*r-size/2,size,size);}
   if(age<.13){ctx.globalAlpha=1-age/.13;ctx.fillStyle='#fff9dc';ctx.beginPath();ctx.arc(0,0,30*grow,0,Math.PI*2);ctx.fill();}ctx.restore();}
  this.explosions=this.explosions.filter(e=>now-e.born<700);
  for(const pt of this.particles){if(pt.kind==='smoke')continue;pt.life-=dt;pt.x+=pt.vx*dt;pt.y+=pt.vy*dt;const alpha=Math.max(0,pt.life/pt.max);ctx.globalAlpha=alpha;
   if(pt.kind==='case'){pt.vy+=380*dt;pt.angle+=pt.spin*dt;ctx.save();ctx.translate(pt.x,pt.y);ctx.rotate(pt.angle);ctx.fillStyle='#bc8b34';ctx.fillRect(-3,-1.5,6,3);ctx.fillStyle='#f0ce6e';ctx.fillRect(-3,-1.5,5,1);ctx.restore();}
   else{pt.vy+=160*dt;ctx.strokeStyle='#f7bf59';ctx.lineWidth=pt.size;ctx.beginPath();ctx.moveTo(pt.x,pt.y);ctx.lineTo(pt.x-pt.vx*.025,pt.y-pt.vy*.025);ctx.stroke();}}
  ctx.globalAlpha=1;this.particles=this.particles.filter(pt=>pt.life>0);this.bound();
 }
}
