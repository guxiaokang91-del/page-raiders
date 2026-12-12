const names=['pistol','smg','shotgun','rocket','explosion'];
export class GameSound{
 constructor(){this.context=null;this.enabled=false;this.buffers=new Map();this.active=new Set();this.loading=null;}
 async enable(){
  const Audio=window.AudioContext||window.webkitAudioContext;if(!Audio)throw new Error('此浏览器暂不支持游戏声音');
  this.context??=new Audio();await this.context.resume();
  this.loading??=Promise.all(names.map(async name=>{const url=new URL(`./sounds/${name}.wav`,import.meta.url);url.search=new URL(import.meta.url).search;const response=await fetch(url);if(!response.ok)throw new Error('音效读取失败，请刷新后重试');const buffer=await this.context.decodeAudioData(await response.arrayBuffer());this.buffers.set(name,buffer);})).catch(error=>{this.loading=null;throw error;});
  await this.loading;this.enabled=true;
 }
 disable(){this.enabled=false;for(const source of this.active){try{source.stop();}catch{}}this.active.clear();}
 play(name,volume=1){
  if(!this.enabled||this.context?.state!=='running'||!this.buffers.has(name))return;
  while(this.active.size>=16){const first=this.active.values().next().value;try{first.stop();}catch{}this.active.delete(first);}
  const source=this.context.createBufferSource(),gain=this.context.createGain();source.buffer=this.buffers.get(name);gain.gain.value=Math.min(1,Math.max(0,volume))*.30;source.connect(gain);gain.connect(this.context.destination);this.active.add(source);source.onended=()=>{this.active.delete(source);source.disconnect();gain.disconnect();};source.start();
 }
}
