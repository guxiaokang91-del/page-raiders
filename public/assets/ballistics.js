const physicsURL=new URL('./physics.js',import.meta.url),collisionURL=new URL('./collision.js',import.meta.url);physicsURL.search=collisionURL.search=new URL(import.meta.url).search;
const {rayRect}=await import(physicsURL.href),{collisionNodes}=await import(collisionURL.href);
export const BALLISTICS={pistol:[1800,600],smg:[2100,660],shotgun:[1500,720],rocket:[700,320]};
export function ballisticPath(scene,destroyed,x,y,angle,weapon){
 const [speed,gravity]=BALLISTICS[weapon],vx=Math.cos(angle)*speed,vy=Math.sin(angle)*speed,dt=1/90,limit=Math.min(2,1400/speed);let px=x,py=y,previous=0,hit=null,time=limit;
 for(let t=dt;;t+=dt){
  t=Math.min(t,limit);const nx=x+vx*t,ny=y+vy*t+gravity*t*t/2,dx=nx-px,dy=ny-py,length=Math.hypot(dx,dy);let best=length;
  if(length>0)for(const node of collisionNodes(scene,Math.min(px,nx),Math.min(py,ny),Math.max(px,nx),Math.max(py,ny))){if(destroyed.has(node.id)||(node.background&&t<.13)||Math.max(px,nx)<node.x||Math.min(px,nx)>node.x+node.w||Math.max(py,ny)<node.y||Math.min(py,ny)>node.y+node.h)continue;const d=rayRect(px,py,dx/length,dy/length,node);if(d!==null&&d<=best){best=d;hit=node.id;}}
  if(hit!==null){time=previous+(t-previous)*(length?best/length:0);break;}
  if(nx<0||nx>scene.width||ny>scene.height-25||ny< -400||t>=limit){time=t;break;}
  px=nx;py=ny;previous=t;
 }
 time=Math.max(.02,time);return {vx,vy,gravity,duration:time,hit,done:false,end:{x:x+vx*time,y:y+vy*time+gravity*time*time/2}};
}
export function traceShot(scene,destroyed,shot){return (shot.weapon==='shotgun'?[-.12,-.06,0,.06,.12]:[0]).map(spread=>ballisticPath(scene,destroyed,shot.x,shot.y,shot.angle+spread,shot.weapon));}
