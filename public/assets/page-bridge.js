(()=>{'use strict';const config=window.__RAIDERS_PAGE,targets=new Map(),backgrounds=new Map();let frozen=false;
const send=data=>parent.postMessage({...data,token:config.token},config.origin);
function color(value){const match=value.match(/\d+/g);return match?'#'+match.slice(0,3).map(v=>Math.min(255,Number(v)).toString(16).padStart(2,'0')).join(''):'#233c31';}
function expandDocumentPane(elements){
 const root=document.documentElement,body=document.body;
 const fillsViewport=rect=>rect.width>=innerWidth*.75&&rect.height>=innerHeight*.5&&
  rect.left<=innerWidth*.18&&rect.right>=innerWidth*.82&&
  rect.top>=-2&&rect.top<=innerHeight*.4&&rect.bottom>=innerHeight*.75;
 let pane=null,paneArea=0;
 for(const element of elements){
  if(element===root||element===body||element.scrollHeight<=element.clientHeight+2)continue;
  const rect=element.getBoundingClientRect();
  if(!fillsViewport(rect))continue;
  const style=getComputedStyle(element);
  if(!['auto','scroll'].includes(style.overflowY)||style.visibility!=='visible'||Number(style.opacity)===0||
   element.closest('aside,header,nav,footer,dialog,[role="dialog"],[aria-modal="true"]'))continue;
  const area=rect.width*rect.height;
  if(!pane||pane.contains(element)||(!element.contains(pane)&&area>paneArea)){pane=element;paneArea=area;}
 }
 if(!pane)return;
 // Remove the viewport lock from the page's scroller and its enclosing shell before measuring.
 const shell=[];
 for(let element=pane;element;element=element.parentElement){
  const rect=element.getBoundingClientRect();
  if(element!==pane&&element!==root&&element!==body&&(!fillsViewport(rect)||rect.height>innerHeight+2))continue;
  const style=getComputedStyle(element),parent=element.parentElement;
  const parentStyle=parent?getComputedStyle(parent):null;
  shell.push({element,rect,position:style.position,width:style.width,overflowX:style.overflowX,
   columnFlex:parentStyle?.display.includes('flex')&&parentStyle.flexDirection.startsWith('column'),
   keepsBlockContext:element!==root&&style.display==='block'&&
    [style.overflowX,style.overflowY].some(overflow=>['auto','hidden','scroll'].includes(overflow))});
 }
 for(const {element,rect,position,width,overflowX,columnFlex,keepsBlockContext} of shell){
  const style=element.style;
  style.setProperty('height','auto','important');
  style.setProperty('max-height','none','important');
  style.setProperty('overflow-y','visible','important');
  // 'clip' preserves an existing horizontal clip without creating another vertical scroller.
  if(overflowX!=='visible')style.setProperty('overflow-x','clip','important');
  if(keepsBlockContext)style.setProperty('display','flow-root','important');
  if(columnFlex){
   style.setProperty('flex-basis','auto','important');
   style.setProperty('flex-shrink','0','important');
  }
  if(position==='fixed'){
   style.setProperty('position','absolute','important');
   style.setProperty('top',rect.top+scrollY+'px','important');
   style.setProperty('left',rect.left+scrollX+'px','important');
   style.setProperty('width',width,'important');
  }
  if(position==='fixed'||position==='absolute')style.setProperty('bottom','auto','important');
 }
}
function freeze(){
 if(frozen)return;frozen=true;
 const elements=[document.documentElement,document.body,...document.body.querySelectorAll('*')];
 expandDocumentPane(elements);
 const properties=['display','position','box-sizing','width','height','min-width','max-width','min-height','max-height','margin-top','margin-right','margin-bottom','margin-left','padding-top','padding-right','padding-bottom','padding-left','font-family','font-size','font-weight','line-height','letter-spacing','white-space','text-align','flex-direction','flex-wrap','flex-grow','flex-shrink','flex-basis','align-items','justify-content','grid-template-columns','grid-template-rows','gap','float','clear','vertical-align','transform'];
 const layout=elements.map(element=>{const style=getComputedStyle(element),rect=element.getBoundingClientRect();return {element,position:style.position,rect,values:properties.map(name=>style.getPropertyValue(name))};});
 for(const item of layout){const {element,position,rect}=item;properties.forEach((name,index)=>element.style.setProperty(name,item.values[index],'important'));if(position==='fixed'){element.style.setProperty('position','absolute','important');element.style.setProperty('left',rect.left+'px','important');element.style.setProperty('top',(rect.top+scrollY)+'px','important');}else if(position==='sticky'){element.style.setProperty('position','relative','important');element.style.setProperty('top','auto','important');}}
 const nodes=[],height=Math.max(document.documentElement.scrollHeight,document.body.scrollHeight),width=Math.max(innerWidth,document.documentElement.scrollWidth,document.body.scrollWidth),paintInfo=new Map();
 function info(element){if(!paintInfo.has(element))paintInfo.set(element,{style:getComputedStyle(element),rect:element.getBoundingClientRect()});return paintInfo.get(element);}
 function visibleRect(element){const own=info(element);if(own.style.display==='none'||own.style.visibility==='hidden'||Number(own.style.opacity)===0)return null;let left=Math.max(0,own.rect.left+scrollX),top=Math.max(0,own.rect.top+scrollY),right=Math.min(width,own.rect.right+scrollX),bottom=Math.min(height,own.rect.bottom+scrollY);
  for(let ancestor=element;ancestor&&ancestor!==document.body&&ancestor!==document.documentElement;ancestor=ancestor.parentElement){const {style,rect}=info(ancestor);if(Number(style.opacity)===0)return null;const clip=style.clip.match(/-?[\d.]+/g);if(style.clip!=='auto'&&clip?.length===4&&(Number(clip[2])<=Number(clip[0])||Number(clip[1])<=Number(clip[3])))return null;if(ancestor===element)continue;if(/hidden|clip|scroll|auto/.test(style.overflowX)){left=Math.max(left,rect.left+scrollX);right=Math.min(right,rect.right+scrollX);}if(/hidden|clip|scroll|auto/.test(style.overflowY)){top=Math.max(top,rect.top+scrollY);bottom=Math.min(bottom,rect.bottom+scrollY);}}
  return right-left>=.5&&bottom-top>=.5?{x:left,y:top,w:right-left,h:bottom-top}:null;
 }
 for(const element of document.querySelectorAll('[data-raider-target]')){const style=info(element).style,rect=visibleRect(element);if(!rect)continue;const key=element.dataset.raiderTarget;targets.set(key,element);nodes.push({key,...rect,font:parseFloat(style.fontSize)||20,color:color(style.color)});}
 for(const element of document.querySelectorAll('[data-raider-background]')){const style=info(element).style;if(style.backgroundImage==='none')continue;const rect=visibleRect(element);if(!rect)continue;const key=element.dataset.raiderBackground;backgrounds.set(key,{element,value:element.style.backgroundImage});nodes.push({key,...rect,font:20,color:'#233c31'});}
 send({type:'raiders-layout',nodes,width,height,resources:{images:document.images.length,failedImages:[...document.images].filter(image=>!image.complete||!image.naturalWidth).length}});
}
addEventListener('message',event=>{if(event.source!==parent||event.origin!==config.origin||event.data?.token!==config.token)return;const data=event.data;if(data.type==='raiders-destroy'){document.body.style.visibility=data.complete?'hidden':'';const hidden=new Set(data.keys||[]);for(const [key,element] of targets){if(hidden.has(key))element.setAttribute('data-raider-hidden','');else element.removeAttribute('data-raider-hidden');}for(const [key,item] of backgrounds){if(hidden.has(key))item.element.style.setProperty('background-image','none','important');else if(item.value)item.element.style.backgroundImage=item.value;else item.element.style.removeProperty('background-image');}}});
Promise.race([Promise.all([document.fonts?.ready,...[...document.images].map(image=>image.complete?Promise.resolve():new Promise(resolve=>{image.addEventListener('load',resolve,{once:true});image.addEventListener('error',resolve,{once:true});}))]).then(()=>true),new Promise(resolve=>setTimeout(()=>resolve(false),45000))]).then(ready=>{if(!ready)return send({type:'raiders-page-error',message:'整页图片或字体未能完整读取，请重试或更换网址。'});if([...document.querySelectorAll('link[rel=stylesheet]')].some(link=>!link.sheet))return send({type:'raiders-page-error',message:'原网页样式未能完整读取，请重试或更换网址。'});const failed=[...document.images].filter(image=>{const rect=image.getBoundingClientRect();return !image.naturalWidth&&rect.width>=16&&rect.height>=16&&getComputedStyle(image).display!=='none';}).length;if(failed)return send({type:'raiders-page-error',message:`${failed}张可见原站图片无法读取，整页尚未完成。请重试或更换网址。`});setTimeout(freeze,100);});
})();
