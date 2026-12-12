const labels={pistol:'手枪',smg:'冲锋枪',shotgun:'霰弹枪',rocket:'火箭筒'};
const icon=name=>`<svg class="icon" aria-hidden="true"><use href="assets/ui-icons.svg#${name}"></use></svg>`;
export function initEconomy({api,credentials,onAuthChange,clearInput,toast,track}){
 const $=id=>document.getElementById(id);
 let account=null,catalog={},catalogRevision=-1,mode='login',busy=false,unconfirmed=null,marketTab='buy';
 let refreshTimer,shopLoading=false,sessionGeneration=0;
 if(!$('marketDialog'))return {setAccount(){},setBattleInventory(){},current(){return null;}};
 function applyAuthMode(nextMode){
  mode=nextMode==='register'?'register':'login';
  $('authTitle').textContent=mode==='login'?'登录账号':'注册账号';
  $('authSubmit').textContent=mode==='login'?'登录':'注册并保存';
  $('authMode').textContent=mode==='login'?'没有账号？注册':'已有账号？登录';
  $('password').autocomplete=mode==='login'?'current-password':'new-password';
  if($('quickCredBar'))$('quickCredBar').hidden=mode!=='register';
  if($('copyCredBtn'))$('copyCredBtn').hidden=true;
  if(mode==='login')$('password').type='password';
 }
 function randomCredentials(){
  const chars='abcdefghjkmnpqrstuvwxyz23456789';
  const pick=len=>Array.from(crypto.getRandomValues(new Uint8Array(len)),b=>chars[b%chars.length]).join('');
  return {username:`raider_${pick(5)}`,password:`wb${pick(8)}`};
 }
 function setAccount(value){
  if(value&&account&&value.name===account.name&&value.revision<account.revision)return;account=value;$('accountLabel').textContent=account?.name||'登录';$('accountBtn').title=account?`账号：${account.name}`:'登录或注册';$('coinBalance').textContent=String(account?.coins||0);$('pointsBalance').textContent=String(account?.points||0);$('walletName').textContent=account?.name||'游客物资';$('authForm').hidden=!!account;$('accountSignedIn').hidden=!account;
  if(account){$('signedName').textContent=account.name;$('signedCoins').textContent=String(account.coins);$('signedPoints').textContent=String(account.points);}if($('marketDialog').open)updateCounts();
 }
 function setBattleInventory(info){if(!info)return;$('coinBalance').textContent=String(info.coins||0);if(!account)$('pointsBalance').textContent=String(info.points||0);}
 function openAccount(initialMode=null,autoFill=false){
  clearInput();
  if(initialMode)applyAuthMode(initialMode);
  $('accountDialog').showModal();
  if(!account){
   if(autoFill&&mode==='register'&&$('quickCredBtn'))$('quickCredBtn').click();
   else $('username').focus();
  }
 }
 function marketStatus(message=''){
  const status=$('marketStatus');
  status.textContent=message;
  status.hidden=!message;
 }
 function applyCatalog(data){
  if(!data.catalog)return false;
  const revision=data.catalogRevision??0;
  if(revision<catalogRevision)return false;
  const changed=revision!==catalogRevision;
  catalog=data.catalog;
  catalogRevision=revision;
  return changed;
 }
 function matchPending(action,item){
  return unconfirmed?.account===account?.name&&unconfirmed?.action===action&&unconfirmed?.item===item;
 }
 function inputAmount(item){
  return String(item.pack??1);
 }
 function updatePrices(){
  for(const price of $('marketGoods').querySelectorAll('[data-price]')){
   const key=price.dataset.price,item=catalog[key];
   price.textContent=`${item[marketTab]} / ${item.kind==='gun'?'把':'发'}`;
   const input=price.closest('.market-card').querySelector('[data-quantity]');
   const next=inputAmount(item);
   const value=input.value===input.defaultValue&&document.activeElement!==input?next:input.value;
   input.defaultValue=next;
   input.value=matchPending(marketTab,key)?String(unconfirmed.quantity):value;
  }
 }
 async function refreshMarket(initial=false){
  if(shopLoading)return;
  shopLoading=true;
  if(initial)updateCounts();
  const generation=sessionGeneration;
  try{
   const data=await api('shop');
   if(generation!==sessionGeneration)return;
   const hadCatalog=catalogRevision>=0,changed=applyCatalog(data);
   setAccount(data.account);
   if(initial)renderMarket();
   else if(changed)updatePrices();
   if(changed&&hadCatalog&&!unconfirmed)marketStatus('商城价格或默认数量已更新，请核对后操作。');
  }catch(error){
   if(initial)marketStatus(error.message);
  }finally{
   shopLoading=false;
   updateCounts();
  }
 }
 async function openMarket(){
  clearInput();
  $('marketDialog').showModal();
  marketStatus(unconfirmed?'上笔交易尚未确认，请按原商品和数量重试。':'');
  await refreshMarket(true);
  if(!$('marketDialog').open)return;
  clearInterval(refreshTimer);
  refreshTimer=setInterval(()=>{
   if($('marketDialog').open&&!busy&&!unconfirmed&&!document.hidden)refreshMarket();
  },12000);
 }
 $('marketDialog').addEventListener('close',()=>clearInterval(refreshTimer));
 function updateCounts(){
  $('marketCoins').textContent=String(account?.coins||0);$('marketPoints').textContent=String(account?.points||0);$('marketLoginNote').hidden=!!account;
  for(const button of $('marketGoods').querySelectorAll('[data-trade]'))button.disabled=!account||busy||shopLoading;
  for(const id of ['marketBuyTab','marketSellTab'])$(id).disabled=busy;
  for(const output of $('marketGoods').querySelectorAll('[data-stock]')){const p=catalog[output.dataset.stock];output.textContent=String(account?.bag[p.kind==='gun'?'guns':'ammo'][p.weapon]||0);}
 }
 function renderMarket(){
  $('marketTitle').textContent=marketTab==='buy'?'军火商城':'我的背包';$('marketBuyTab').setAttribute('aria-selected',String(marketTab==='buy'));$('marketSellTab').setAttribute('aria-selected',String(marketTab==='sell'));
  const root=$('marketGoods');root.replaceChildren();
  for(const [key,item] of Object.entries(catalog)){
   const card=document.createElement('article');card.className='market-card';const image=document.createElement('img');image.src=`assets/weapons/${item.weapon==='rocket'&&item.kind==='ammo'?'rocket-projectile':item.weapon}.svg`;image.alt='';card.append(image);
   const text=document.createElement('div');text.className='market-copy';const heading=document.createElement('h3');heading.textContent=item.name;const stock=document.createElement('p');stock.append('库存 ');const count=document.createElement('span');count.dataset.stock=key;stock.append(count);const price=document.createElement('p');price.className='market-price';price.innerHTML=icon('coin');const amount=document.createElement('span');amount.dataset.price=key;price.append(amount);text.append(heading,stock,price);card.append(text);
   const control=document.createElement('div');control.className='market-control';const input=document.createElement('input');input.type='number';input.min='1';input.max='1000';input.defaultValue=inputAmount(item);input.inputMode='numeric';input.setAttribute('aria-label',`${item.name}${marketTab==='buy'?'购买':'出售'}数量`);input.dataset.quantity=key;
   const button=document.createElement('button');button.className=marketTab==='buy'?'lime':'';button.dataset.trade=key;button.textContent=marketTab==='buy'?'购买':'出售';control.append(input,button);card.append(control);root.append(card);
  }
  const loadout=$('loadoutOptions');loadout.replaceChildren();for(const [weapon,name] of Object.entries(labels)){if(weapon==='pistol')continue;const label=document.createElement('label'),check=document.createElement('input');check.type='checkbox';check.value=weapon;check.checked=!!account?.loadout[weapon];check.disabled=!account||(account.bag.guns[weapon]||0)<1;label.append(check,name);loadout.append(label);}updatePrices();updateCounts();
 }
 $('accountBtn').onclick=openAccount;$('shopBtn').onclick=openMarket;$('walletBtn').onclick=openMarket;$('marketLogin').onclick=()=>{$('marketDialog').close();openAccount();};
 $('marketBuyTab').onclick=()=>{marketTab='buy';renderMarket();};$('marketSellTab').onclick=()=>{marketTab='sell';renderMarket();};
 document.querySelectorAll('[data-close-dialog]').forEach(button=>button.onclick=()=>$(button.dataset.closeDialog).close());
 $('authMode').onclick=()=>applyAuthMode(mode==='login'?'register':'login');
 if($('quickCredBtn'))$('quickCredBtn').onclick=()=>{
  const cred=randomCredentials();
  $('username').value=cred.username;
  $('password').type='text';
  $('password').value=cred.password;
  if($('copyCredBtn'))$('copyCredBtn').hidden=false;
  toast('已生成随机账号和密码，点“注册并保存”即可入库。');
 };
 if($('copyCredBtn'))$('copyCredBtn').onclick=async()=>{
  const text=`《网页突击队》账号：${$('username').value.trim()} 密码：${$('password').value}`;
  try{await navigator.clipboard.writeText(text);toast('账号和密码已复制，请妥善保存。');}
  catch{toast('请长按或手动复制输入框中的账号密码。');}
 };
 $('authForm').onsubmit=async event=>{
  event.preventDefault();if(busy)return;busy=true;$('authSubmit').disabled=true;$('authError').textContent='';
  try{const wasRegister=mode==='register';const data=await api(mode,{username:$('username').value.trim(),password:$('password').value,...credentials()});sessionGeneration++;if(unconfirmed&&unconfirmed.account!==data.account.name)unconfirmed=null;applyCatalog(data);setAccount(data.account);$('accountDialog').close();if(wasRegister)track?.('register');toast('账号已登录，金币、积分和背包会同步保存。');await onAuthChange(data.account);}
  catch(error){$('authError').textContent=error.message;}finally{$('password').value='';$('password').type='password';busy=false;$('authSubmit').disabled=false;}
 };
 $('logoutBtn').onclick=async()=>{try{await api('logout');sessionGeneration++;unconfirmed=null;setAccount(null);$('accountDialog').close();await onAuthChange(null);toast('已退出账号，当前可以游客试玩。');}catch(error){toast(error.message);}};
 $('marketGoods').onclick=async event=>{
  const button=event.target.closest('[data-trade]');
  if(!button||busy||shopLoading||!account)return;
  const action=marketTab,item=button.dataset.trade;
  const quantity=Number(button.closest('.market-card').querySelector('[data-quantity]').value);
  if(!Number.isInteger(quantity)||quantity<1||quantity>1000)return marketStatus('数量需为1–1000。');
  if(unconfirmed&&(!matchPending(action,item)||quantity!==unconfirmed.quantity))return marketStatus('上笔交易尚未确认，请先按原商品和数量重试。');
  unconfirmed??={
   action,item,quantity,account:account.name,expectedUnitPrice:catalog[item][action],
   requestId:Array.from(crypto.getRandomValues(new Uint8Array(16)),v=>v.toString(16).padStart(2,'0')).join('')
  };
  const {expectedUnitPrice,requestId}=unconfirmed;
  busy=true;
  updateCounts();
  try{
   const data=await api(action,{item,quantity,requestId,expectedUnitPrice});
   unconfirmed=null;
   applyCatalog(data);
   setAccount(data.account);
   renderMarket();
   marketStatus(action==='buy'?'购买成功，物资已放入背包。':'出售成功，金币已入账。');
  }catch(error){
   const resolved=error.status>=400&&error.status<500&&![401,429].includes(error.status);
   if(resolved)unconfirmed=null;
   if(error.status===409)await refreshMarket();
   marketStatus(resolved?error.message:'交易结果暂未确认，请按原商品和数量重试核对。');
  }finally{
   busy=false;
   updateCounts();
  }
 };
 $('saveLoadout').onclick=async()=>{if(!account)return openAccount();try{const weapons=[...$('loadoutOptions').querySelectorAll('input:checked')].map(input=>input.value);const data=await api('loadout',{weapons});setAccount(data.account);toast('已保存携带装备，下次开局自动使用。');}catch(error){toast(error.message);}};
 return {setAccount,setBattleInventory,current:()=>account,openMarket,openAccount};
}
