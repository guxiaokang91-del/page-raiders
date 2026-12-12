// Pure Canvas battle report card generator (no external dependencies, CSP-safe).
export function buildShareSummary({result,scene,roomCode}){
 const title=scene?.title||'这一页网页';
 const players=(result?.participants||[]).slice().sort((a,b)=>(b.pointsEarned??b.score??0)-(a.pointsEarned??a.score??0));
 const top=players[0];
 const topText=top?`MVP「${top.name}」轰出 ${top.pointsEarned??top.score??0} 积分、收割 ${top.runCoins||0} 金币`:'全员联手清空';
 const link=roomCode?`${location.origin}${location.pathname}?room=${roomCode}&utm_source=room_invite&utm_content=result_share`:`${location.origin}${location.pathname}?utm_source=player_share`;
 return {
  link,
  text:`我刚在《网页突击队》把「${title}」全部炸成碎片（共 ${result?.targets||0} 个目标）！${topText}。点链接免下载开炸：${link}`
 };
}

export function renderShareCard({result,scene,roomCode,hostLabel}){
 const canvas=document.createElement('canvas');
 canvas.width=720;canvas.height=960;
 const ctx=canvas.getContext('2d');
 if(!ctx)throw new Error('当前浏览器不支持生成战报图');

 // Background gradient
 const bg=ctx.createLinearGradient(0,0,720,960);
 bg.addColorStop(0,'#0e221b');
 bg.addColorStop(0.55,'#153228');
 bg.addColorStop(1,'#0b1914');
 ctx.fillStyle=bg;ctx.fillRect(0,0,720,960);

 // Subtle grid
 ctx.strokeStyle='rgba(163,230,53,0.07)';ctx.lineWidth=1;
 for(let x=40;x<720;x+=48){ctx.beginPath();ctx.moveTo(x,0);ctx.lineTo(x,960);ctx.stroke();}
 for(let y=40;y<960;y+=48){ctx.beginPath();ctx.moveTo(0,y);ctx.lineTo(720,y);ctx.stroke();}

 // Outer frame
 ctx.strokeStyle='rgba(163,230,53,0.35)';ctx.lineWidth=2;
 roundRect(ctx,28,28,664,904,24);ctx.stroke();

 // Top brand badge
 ctx.fillStyle='#a3e635';
 roundRect(ctx,56,56,220,42,21);ctx.fill();
 ctx.fillStyle='#0f241c';ctx.font='bold 20px system-ui,-apple-system,sans-serif';
 ctx.fillText('✳ 网页突击队 · 战报',76,84);

 ctx.fillStyle='rgba(232,245,233,0.65)';ctx.font='600 18px system-ui,-apple-system,sans-serif';
 ctx.textAlign='right';ctx.fillText('PAGE RAIDERS',664,84);ctx.textAlign='left';

 // Headline
 ctx.fillStyle='#f4fce3';ctx.font='bold 46px system-ui,-apple-system,sans-serif';
 ctx.fillText('整页已彻底清空！',56,166);

 // Target title card
 ctx.fillStyle='rgba(255,255,255,0.06)';
 roundRect(ctx,56,196,608,118,16);ctx.fill();
 ctx.strokeStyle='rgba(163,230,53,0.22)';ctx.lineWidth=1.5;ctx.stroke();

 ctx.fillStyle='#94b5a6';ctx.font='600 17px system-ui,-apple-system,sans-serif';
 ctx.fillText('被轰碎的目标页面',78,228);
 ctx.fillStyle='#ffffff';ctx.font='bold 26px system-ui,-apple-system,sans-serif';
 const pageTitle=(scene?.title||'网页目标').slice(0,22);
 ctx.fillText(pageTitle,78,268);
 ctx.fillStyle='#a3e635';ctx.font='600 16px system-ui,-apple-system,sans-serif';
 ctx.fillText((scene?.source||'在线网页副本').slice(0,34),78,298);

 // Big stats row
 const stats=[
  ['破坏进度','100%','#a3e635'],
  ['击碎目标',String(result?.targets||0),'#f8fafc'],
  ['自动回收',`${result?.autoCollected||0} 份`,'#fde047'],
 ];
 stats.forEach(([label,val,color],idx)=>{
  const x=56+idx*208;
  ctx.fillStyle='rgba(0,0,0,0.28)';
  roundRect(ctx,x,340,192,116,16);ctx.fill();
  ctx.fillStyle='#94b5a6';ctx.font='600 17px system-ui,-apple-system,sans-serif';
  ctx.fillText(label,x+20,374);
  ctx.fillStyle=color;ctx.font='bold 38px system-ui,-apple-system,sans-serif';
  ctx.fillText(val,x+20,428);
 });

 // Progress bar
 ctx.fillStyle='rgba(255,255,255,0.1)';
 roundRect(ctx,56,480,608,18,9);ctx.fill();
 const bar=ctx.createLinearGradient(56,0,664,0);
 bar.addColorStop(0,'#84cc16');bar.addColorStop(1,'#bef264');
 ctx.fillStyle=bar;roundRect(ctx,56,480,608,18,9);ctx.fill();

 // Squad ranking
 ctx.fillStyle='#d9f99d';ctx.font='bold 22px system-ui,-apple-system,sans-serif';
 ctx.fillText('突击小队战绩',56,544);

 const participants=(result?.participants||[]).slice().sort((a,b)=>(b.pointsEarned??b.score??0)-(a.pointsEarned??a.score??0)).slice(0,4);
 participants.forEach((pl,idx)=>{
  const y=566+idx*66;
  ctx.fillStyle=idx===0?'rgba(163,230,53,0.16)':'rgba(255,255,255,0.05)';
  roundRect(ctx,56,y,608,54,12);ctx.fill();
  ctx.fillStyle=idx===0?'#a3e635':'#94b5a6';ctx.font='bold 20px system-ui,-apple-system,sans-serif';
  ctx.fillText(`#${idx+1}`,76,y+34);
  ctx.fillStyle='#ffffff';ctx.font='bold 22px system-ui,-apple-system,sans-serif';
  ctx.fillText(String(pl.name||'突击队员').slice(0,12),126,y+34);
  ctx.fillStyle='#fde047';ctx.font='600 19px system-ui,-apple-system,sans-serif';
  ctx.textAlign='right';
  ctx.fillText(`${pl.pointsEarned??pl.score??0} 积分 · ${pl.runCoins||0} 金币`,644,y+34);
  ctx.textAlign='left';
 });

 // Footer CTA
 ctx.fillStyle='rgba(163,230,53,0.12)';
 roundRect(ctx,56,838,608,74,16);ctx.fill();
 ctx.fillStyle='#ecfccb';ctx.font='bold 22px system-ui,-apple-system,sans-serif';
 ctx.fillText(roomCode?`房间码：${roomCode} · 最多 4 人联机开炸`:'免下载网页即玩 · 任意网页/照片都能炸',78,872);
 ctx.fillStyle='#a3e635';ctx.font='600 17px system-ui,-apple-system,sans-serif';
 ctx.fillText(hostLabel||`${location.host}${location.pathname}`,78,898);

 return canvas.toDataURL('image/png');
}

function roundRect(ctx,x,y,w,h,r){
 ctx.beginPath();
 ctx.moveTo(x+r,y);ctx.arcTo(x+w,y,x+w,y+h,r);ctx.arcTo(x+w,y+h,x,y+h,r);
 ctx.arcTo(x,y+h,x,y,r);ctx.arcTo(x,y,x+w,y,r);ctx.closePath();
}
