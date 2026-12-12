export class OriginalPage{
 constructor({layer,onLayout,onError}){this.layer=layer;this.onLayout=onLayout;this.onError=onError;this.frame=null;this.scene=null;this.layout=null;this.layoutTimer=null;this.destroyed=[];this.listener=event=>this.receive(event);addEventListener('message',this.listener);}
 open(scene){
  if(scene.mode!=='original'){this.close();return;}
  if(this.scene?.pageToken===scene.pageToken){this.scene=scene;this.resizeDocument();this.paintDestroyed(this.destroyed);return;}
  this.close();
  this.scene=scene;
  this.layer.hidden=false;
  const frame=document.createElement('iframe');
  frame.setAttribute('sandbox','allow-scripts');
  frame.setAttribute('referrerpolicy','no-referrer');
  frame.title='原网页快照';
  const viewportWidth=scene.viewportWidth||(scene.viewportHeight===680?390:Math.min(1200,scene.width));
  frame.width=String(viewportWidth);
  frame.height=String(scene.viewportHeight||800);
  frame.src='api.php?view='+scene.pageToken;
  this.frame=frame;
  this.layoutTimer=setTimeout(()=>this.onError('浏览器未完成整页排版，请重新载入网址。'),50000);
  this.layer.append(frame);
 }
 receive(event){
  if(!this.frame||event.source!==this.frame.contentWindow||event.origin!=='null'||event.data?.token!==this.scene?.pageToken)return;
  const data=event.data;
  if(data.type!=='raiders-layout'&&data.type!=='raiders-page-error')return;
  clearTimeout(this.layoutTimer);
  if(data.type==='raiders-page-error')return this.onError(data.message);
  if(!Array.isArray(data.nodes)||!data.nodes.length||!Number.isFinite(data.width)||!Number.isFinite(data.height))
   return this.onError('整页没有可用的排版和破坏目标，请重新载入网址。');
  if(data.nodes.length>8000)return this.onError('网页目标数量超出整页模式上限。');
  this.layout={nodes:data.nodes,width:data.width,height:data.height};
  this.resizeDocument();
  this.onLayout(this.layout,data.resources);
  this.paintDestroyed(this.destroyed);
 }
 resizeDocument(){
  // Every viewer measures at the authored viewport before expanding the frozen document.
  if(!this.frame||!this.layout||!this.scene?.layoutReady)return;
  const width=String(this.scene.width),height=String(this.scene.height);
  if(this.frame.width!==width)this.frame.width=width;
  if(this.frame.height!==height)this.frame.height=height;
 }
 paintDestroyed(ids){this.destroyed=[...ids];if(!this.frame||!this.scene?.nodes)return;const set=new Set(ids),keys=this.scene.nodes.filter(node=>set.has(node.id)).map(node=>node.key),complete=this.scene.nodes.length>0&&keys.length>=this.scene.nodes.length;this.frame.style.visibility=complete?'hidden':'visible';this.frame.contentWindow?.postMessage({type:'raiders-destroy',token:this.scene.pageToken,keys,complete},'*');}
 camera(cam,scale){if(this.frame)this.frame.style.transform=`matrix(${scale},0,0,${scale},${-cam.x*scale},${-cam.y*scale})`;}
 close(){clearTimeout(this.layoutTimer);this.frame?.remove();this.frame=null;this.scene=null;this.layout=null;this.layer.hidden=true;this.destroyed=[];}
}
