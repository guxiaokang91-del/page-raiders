const collisionURL=new URL('./collision.js',import.meta.url);collisionURL.search=new URL(import.meta.url).search;
const {collisionNodes}=await import(collisionURL.href);
export function rayRect(x,y,dx,dy,n){
  let near=0,far=1400;
  for(const [o,d,v,len] of [[x,dx,n.x,n.w],[y,dy,n.y,n.h]]){
    if(Math.abs(d)<.00001){if(o<v||o>v+len)return null;continue;}
    let a=(v-o)/d,b=(v+len-o)/d;if(a>b)[a,b]=[b,a];near=Math.max(near,a);far=Math.min(far,b);if(near>far)return null;
  }return near;
}
export const PAGE_SIDE_MARGIN=96;
export function movePlayer(p,keys,dt,scene,destroyed){
  const oldY=p.y;p.vx=((keys.right?1:0)-(keys.left?1:0))*310;p.x=Math.max(-PAGE_SIDE_MARGIN,Math.min(scene.width+PAGE_SIDE_MARGIN,p.x+p.vx*dt));
  const beyondPage=p.x<0||p.x>scene.width;
  if(keys.jump){if(p.grounded)p.vy=-470;else p.vy=Math.max(-330,p.vy-1550*dt);}p.vy=Math.min(730,p.vy+1000*dt);p.y+=p.vy*dt;p.grounded=false;
  if(!beyondPage&&p.vy>=0&&!keys.down){let floor=Infinity;for(const n of collisionNodes(scene,p.x-10,Math.min(oldY,p.y)+15,p.x+10,Math.max(oldY,p.y)+25)){if(destroyed.has(n.id)||n.solid===false)continue;if(p.x+9>n.x&&p.x-9<n.x+n.w&&oldY+20<=n.y+5&&p.y+20>=n.y)floor=Math.min(floor,n.y);}if(p.y+20>=floor){p.y=floor-20;p.vy=0;p.grounded=true;}}
  if(p.y<20){p.y=20;p.vy=0;}
  const floorY=scene.height-45;
  if(p.y>=floorY){
    p.y=floorY;
    if(beyondPage)return 'fall';
    p.vy=0;
    p.grounded=true;
  }
  if((scene.bombs || []).some(bomb=>!destroyed.has(bomb.id)&&(bomb.x-p.x)**2+(bomb.y-p.y)**2<=(bomb.radius+10)**2))return 'bomb';
  return null;
}
