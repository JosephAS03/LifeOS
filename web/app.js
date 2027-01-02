
'use strict';
const $ = s => document.querySelector(s);
const esc = s => String(s ?? '').replace(/[&<>"']/g, ch => '&#'+ch.charCodeAt(0)+';');
const icon = id => '<svg aria-hidden="true"><use href="/icons.svg#'+id+'"/></svg>';
const btn = (action, id, label, cls='') => `<button type="button" data-action="${action}" class="${cls}" title="${label}" aria-label="${label}">${icon(id)}${cls.includes('plain')?'':label}</button>`;
const pages = {
  today:['Today','layout-dashboard'], tasks:['Tasks','list-checks'], calendar:['Calendar','calendar-days'], reminders:['Reminders','bell'],
  projects:['Projects','folder-kanban'],organizations:['Organizations','building-2'],
  health:['Health','heart-pulse'], mood:['Mood','smile'], finance:['Finance','wallet'], timeline:['Timeline','history'],
  manage:['Task manager','sliders-horizontal'], rules:['Recurring tasks','repeat-2'], override:['Override','calendar-clock'], settings:['System','settings-2']
};
const adminPage = name => ['manage','rules','override','settings'].includes(name);
function nav(){
  const name=location.hash.slice(1).split('/')[0];
  if(data?.role==='user'&&adminPage(name))return 'today';
  return name==='task-summary'||Object.hasOwn(pages,name)?name:'today';
}
let data, page, seq=0, timer, busy=0, writes=Promise.resolve();
let selected=new Set(), sort='', direction=1;
let serverOffset=0, expiryTimer, range=null, categoryFilter='';
let restoring=false;
let managerSearch='',managerStatus='',managerCategory='';
const tests=new Map();
const now = () => Math.floor((Date.now()+serverOffset)/1000);
const stamp = (ts,fmt={month:'short',day:'numeric',hour:'numeric',minute:'2-digit'}) =>
  ts ? new Date(ts*1000).toLocaleString('en-US',fmt) : 'None';
const local = ts => ts ? new Date((ts-new Date(ts*1000).getTimezoneOffset()*60)*1000).toISOString().slice(0,16) : '';
const usd = n => n.toLocaleString('en-US',{style:'currency',currency:'USD'});
const isVisible = t => t.visible && (t.expires==null||t.expires>now());
const visible = () => data.tasks.filter(isVisible);
function scheduleExpiry(){
  clearTimeout(expiryTimer);
  const current=Date.now()+serverOffset;
  let next=Infinity;
  for(const t of data.tasks)if(t.visible&&t.expires!=null&&t.expires*1000>current)next=Math.min(next,t.expires*1000);
  if(next!==Infinity)expiryTimer=setTimeout(()=>{
    if(data)render();
  },Math.min(2147483647,next-current+10));
}
const focus = () => visible().filter(t=>!t.completed && (!t.due||t.due<=now()+86400));
function toast(msg){
  const o=$('output'); o.textContent=msg; o.hidden=false;
  clearTimeout(timer); timer=setTimeout(()=>o.hidden=true,5000);
}
function signedOut(){
  clearInterval(hourTimer);activeDayLayout=null;scrollToTime=null;
  calendarDay='';calendarFilter='all';
  for(const folded of Object.values(foldedOrgs))folded.clear();
  calendarMode='day';calScope='';customRange=null;spaceQuery='';showArchived=false;
  clearTimeout(expiryTimer);range=null;categoryFilter='';
  seq++; data=null; page=null; selected.clear();tests.clear();
  $('dialog').close(); $('main').replaceChildren(); $('#console').hidden=true;$('#editor').replaceChildren();
  $('#login').reset(); $('#auth').hidden=false; $('#change').hidden=true;
  $('#back-login').hidden=true;
  $('#credentials').hidden=false; $('#loginError').hidden=true;
  $('#login h1').textContent='Sign in'; $('#login button').innerHTML='Sign in '+icon('move-right');
}
async function api(path,body){
  const res=await fetch('/api/'+path,{method:body?'POST':'GET',headers:{'Content-Type':'application/json','X-LifeOS':'console'},
    body:body?JSON.stringify(body):undefined});
  const out=await res.json().catch(()=>({error:'Request failed ('+res.status+')'}));
  if(!res.ok) {
    if(res.status===401 && path!=='login') signedOut();
    throw Object.assign(Error(out.error || 'Could not save changes'),{status:res.status});
  }
  return out;
}
$('#back-login').onclick=signedOut;
$('#login').onsubmit=async event=>{
  event.preventDefault();
  const form=event.target, button=$('#login button'), err=$('#loginError');
  const input=Object.fromEntries(new FormData(form));
  button.disabled=true;err.hidden=true;
  try {
    if($('#change').hidden) delete input.new_password;
    else if(input.new_password!==input.confirm) throw Error('Passwords do not match.');
    delete input.confirm;
    const res=await api('login',input);
    if(res.change){
      $('#credentials').hidden=true; $('#change').hidden=false; $('#code').hidden=!res.code;
      $('#profile').hidden=!res.profile;
      $('#back-login').hidden=false;
      $('#code span').textContent=res.profile?'Setup code from admin > System':'Server setup code';
      $('#login h1').textContent=res.profile?'Set up your account':'Set a new password';
      button.innerHTML='Save and sign in '+icon('check');
      form.elements[res.code?'code':'new_password'].focus();
    }else{form.reset();await refresh();}
  }catch(e){ err.hidden=false; err.textContent=e.message; }
  finally{button.disabled=false;}
};
async function refresh(){
  const id=++seq, view=nav();
  const query=new URLSearchParams({manage:view==='manage'});
  if(view==='task-summary'){
    query.set('task_summary','true');
    if(range){query.set('from',range.from);query.set('to',range.to);}
  }
  if(view==='finance')query.set('balances','true');
  if(['projects','organizations'].includes(view))query.set('spaces','true');
  if(view==='override')query.set('overrides','true');
  const started=Date.now();
  let next;
  try{next=await api('state?'+query);}catch(e){
    if(e.status===403 && adminPage(view)){location.replace('#today');return refresh();}
    throw e;
  }
  if(id!==seq || view!==nav())return;
  if(next.role==='user'&&adminPage(view)){location.replace('#today');return refresh();}
  serverOffset=next.server_ms-(started+Date.now())/2;
  if(view==='calendar'){
    calendarDay ||= next.today;
    next.calendar=await api('calendar/range',{...calendarBounds(),summary:calendarMode==='summary'});
    if(id!==seq||view!==nav())return;
    if(calendarMode==='day')next.calendar.day=calendarDay;
    if(!next.google_connected&&calendarFilter==='google')calendarFilter='all';
  }
  if(page!==view){
    selected.clear();sort='';direction=1;restoring=false;
    managerSearch=managerStatus=managerCategory=spaceQuery='';showArchived=false;window.scrollTo(0,0);
  }
  page=view;data=next;
  spaceMap=new Map(data.spaces.map(s=>[s.id,s]));
  $('#auth').hidden=true; $('#console').hidden=false;
  render();
}
function bg(){if(!busy && !$('dialog').open && !document.hidden && !$('#range:focus-within,.table-filter:focus-within,#space-search:focus,#cal-custom:focus-within')) refresh().catch(e=>{if(data)toast(e.message)});}
document.addEventListener('visibilitychange',()=>{
  if(!data||document.hidden)return;
  if(['today','tasks','manage'].includes(page))render();
  bg();
});
setInterval(()=>{if(data&&page!=='calendar')bg()},20000);
setInterval(()=>{if(data&&page==='calendar')bg()},300000);
window.onhashchange=()=>{document.body.classList.remove('expanded');if(data)refresh().catch(e=>toast(e.message))};
$('#menu').onclick=()=>document.body.classList.toggle('expanded');
function title(label,buttons=''){
  return `<div class="heading"><h1>${label}</h1><div class="actions">${buttons}</div></div>`;
}
const empty=(id,label)=>`<div class="empty">${icon(id)}${label}</div>`;
function check(tasks,category=false){
  const done=tasks.every(t=>t.completed);
  const t=tasks[0];
  const name=category?t.category:t.title;
  return `<button class="task ${category?'category':''}" role="checkbox" aria-checked="${done}" data-check="${tasks.map(t=>t.id).join(',')}">
    <i>${icon('check')}</i><span>${esc(name)}</span>${category?'<small>'+tasks.filter(t=>t.completed).length+' / '+tasks.length+'</small>':
      spaceTag(t.space_id)+(t.due?'<small class="'+(t.due<now()&&!done?'overdue':'')+'">'+stamp(t.due)+'</small>':'')}</button>`;
}
function dashboard(){
  const h=new Date().getHours(), list=visible(), queue=focus(),done=list.filter(t=>t.completed).length;
  const mood=data.moods[0],reminder=data.reminders.find(r=>r.frequency||!r.sent);
  return `<div class="welcome">
      <p>${icon('calendar-days')}${dayLabel(data.today,{weekday:'long',month:'long',day:'numeric'})} / ${julian(data.today)}</p>
      <h1>Good ${h<12?'morning':h<18?'afternoon':'evening'}, ${esc(data.role==='admin'?'admin':data.user_name||data.role)}</h1>
      <div>${done} of ${list.length} tasks complete</div>
      <progress value="${done}" max="${list.length||1}"></progress>
    </div>
    <div class="dash">
      <section><div class="heading"><h2>Focus queue <small>${queue.length}</small></h2>${btn('add','plus','Add task','primary')}</div>
        ${queue.map(t=>check([t])).join('')||empty('circle-check','Nothing due in the next 24 hours')}
        <a class="more" href="#tasks">All tasks ${icon('move-right')}</a>
      </section>
      <section><h2>Daily snapshot</h2>
        ${[['health','Steps',data.summary.steps.toLocaleString(),'footprints'],['health','Sleep',data.summary.sleep+' h','moon'],
           ['mood','Mood',mood&&local(mood.at).slice(0,10)===local(now()).slice(0,10)?mood.title:'Not logged','smile'],
           ['reminders','Next reminder',reminder?stamp(reminder.due):'None','bell']].map(([to,label,val,id])=>
           `<a href="#${to}" class="metric"><i class="${id}">${icon(id)}</i>${label}<b>${esc(val)}</b>${icon('chevron-right')}</a>`).join('')}
      </section>
    </div>
    ${dashboardPosts()}
    <section class="recent"><div class="heading"><h2>Recent activity</h2><a class="more" href="#timeline">Timeline ${icon('move-right')}</a></div>
    ${activity(data.timeline.slice(0,5))}</section>`;
}
function activity(items){
  return items.map(i=>`<div class="event"><time>${stamp(i.at)}</time><b>${esc(i.domain)}</b><div>${esc(i.title)} <span>${esc(i.note)}</span></div></div>`).join('')||empty('history','No activity yet');
}
function overrideView(){
  const items=data.overrides.filter(t=>!!t.skipped===restoring);
  const valid=new Set(items.map(t=>t.key));
  for(const key of selected)if(!valid.has(key))selected.delete(key);
  const removed=data.overrides.filter(t=>t.skipped).length;
  const groups=new Map();
  for(const t of items){
    const key=t.category.toLowerCase();
    if(!groups.has(key))groups.set(key,[]);
    groups.get(key).push(t);
  }
  const action=restoring?'Restore':'Remove for today';
  return title('Override')+`<div class="heading"><h2>Today, ${stamp(now(),{month:'short',day:'numeric',timeZone:data.zone})}</h2>
    <small>${esc(data.zone)}</small></div>
    <div class="presets"><button data-action="pending" aria-pressed="${!restoring}">Incomplete (${data.overrides.length-removed})</button>
      <button data-action="removed" aria-pressed="${restoring}">Removed (${removed})</button></div>`+
    (!items.length?empty('calendar-clock',restoring?'No tasks removed today':'No incomplete tasks due today'):`
    <div class="toolbar actions"><label class="pick"><input type="checkbox" data-pick="all" ${selected.size===items.length?'checked':''}>Select all</label>
      <strong>${selected.size} selected</strong>${btn('apply-override',restoring?'refresh-cw':'x',action,restoring?'':'danger')}</div>
    ${[...groups.values()].map(ts=>`<section class="override-group">
      <label class="pick"><input type="checkbox" data-pick="group" ${ts.every(t=>selected.has(t.key))?'checked':''}>${esc(ts[0].category)}</label>
      ${ts.map(t=>`<label class="pick"><input type="checkbox" data-key="${esc(t.key)}" ${selected.has(t.key)?'checked':''}>
        ${esc(t.title)}<time>${stamp(t.due,{hour:'numeric',minute:'2-digit',timeZone:data.zone})}</time></label>`).join('')}
    </section>`).join('')}`);
}
function taskHeading(){
  return title('Tasks',btn('add','plus','Add task','primary'))+
    '<div class="task-tabs"><a href="#tasks" class="'+(page==='tasks'?'current':'')+'">'+icon('list-checks')+'Checklist</a>'+
    '<a href="#task-summary" class="'+(page==='task-summary'?'current':'')+'">'+icon('chart-no-axes-column')+'Summary</a></div>';
}
function period(days){
  const end=new Date(data.today+'T00:00:00Z');
  end.setUTCDate(end.getUTCDate()-days+1);
  return {from:end.toISOString().slice(0,10),to:data.today};
}
function taskSummary(){
  const {from,to,all,categories}=data.task_summary;
  if(!categories.some(c=>c.category===categoryFilter))categoryFilter='';
  const results=categoryFilter?categories.filter(c=>c.category===categoryFilter):categories;
  const row=({category,total,completed})=>{
    const rate=Math.round(100*completed/total);
    return `<div class="summary-row ${category?'':'overall'}">
      <strong>${esc(category||'All categories')}</strong>
      <span>${completed} complete</span><span>${total-completed} incomplete</span>
      <div><progress max="${total}" value="${completed}" aria-label="${esc(category||'All categories')}"></progress>
        <b>${rate}%</b></div><small>${total} total</small></div>`;
  };
  return taskHeading()+`<section class="summary">
    <div class="heading"><h2>Completion by due date</h2><small>${esc(data.zone)}</small></div>
    <div class="presets">${[1,7,30].map(n=>{
      const p=period(n);
      return `<button type="button" data-days="${n}" aria-pressed="${from===p.from&&to===p.to}">${n===1?'Today':'Last '+n+' days'}</button>`;
    }).join('')}</div>
    <form id="range">
      ${field('From','from','date',from,'required')}${field('Through','to','date',to,'required')}
      <button class="primary">Apply</button>
      <label>Category<select id="category"><option value="">All categories</option>
        ${categories.map(c=>`<option ${categoryFilter===c.category?'selected':''}>${esc(c.category)}</option>`).join('')}
      </select></label>
    </form>
    ${all.total?row(all)+results.map(row).join(''):empty('calendar-days','No tasks due in this range')}
  </section>`;
}
async function changeRange(next){
  if(next&&next.from>next.to){toast('Start date must not be after end date.');return;}
  const previous=range;
  range=next;
  try{await refresh();}catch(e){if(range===next)range=previous;toast(e.message);}
}
document.addEventListener('submit',e=>{
  if(e.target.id!=='range')return;
  e.preventDefault();
  changeRange(Object.fromEntries(new FormData(e.target)));
});
function checklist(){
  const groups=new Map();
  for(const t of visible()){
    const key=t.category.toLowerCase();
    if(!groups.has(key))groups.set(key,[]);
    groups.get(key).push(t);
  }
  return taskHeading()+
    ([...groups.values()].map(ts=>`<section class="group">${check(ts,true)}${ts.map(t=>check([t])).join('')}</section>`).join('')||empty('list-checks','No visible tasks'));
}
function integration(id,name,symbol,status){
  const result=tests.get(id);
  const pending=result?.pending;
  return `<div class="integration">
    <div><strong>${name}</strong><small>${esc(data.preview?'Disabled in preview':status)}</small></div>
    <button type="button" data-test="${id}" ${pending||data.preview?'disabled':''} aria-busy="${!!pending}">
      ${icon(symbol)}${pending?'Sending...':'Test '+name}
    </button>
    <p role="status" class="${result?.error?'danger':'positive'}">${esc(result?.message)}</p>
  </div>`;
}
async function testIntegration(id){
  if(data.preview||tests.get(id)?.pending)return;
  const test={pending:true};
  tests.set(id,test);busy++;
  render();
  try {
    const response=await api('integrations/'+id+'/test',{});
    test.message=response.message;
  }catch(e){test.error=true;test.message=e.message;}
  finally{
    busy--;test.pending=false;
    if(page==='settings'&&data)render();
  }
}
function updateBlocker(g){
  if(data.preview)return 'Install is disabled in preview.';
  if(g.install_blocked)return g.install_blocked;
  if(g.available&&!g.package_ready)return 'The latest release has no verified Wispbyte package.';
  return '';
}
function confirmUpdate(){
  const g=data.github,version=g.latest;
  if(!g.available||!g.package_ready||g.error||g.checking||g.installing||updateBlocker(g))return;
  const form=$('#editor');
  form.innerHTML=`<h2>Install LifeOS v${esc(version)}?</h2>
    <p class="update-note">LifeOS will download this release from ${esc(g.repo)} and restart. Your data, settings and active sessions will be kept.</p>
    <div class="actions"><button type="button" data-action="close" autofocus>Cancel</button>
    <button class="primary">${icon('download')}Install and restart</button></div>`;
  form.onsubmit=e=>{e.preventDefault();installUpdate(version);};
  $('dialog').showModal();
}
async function installUpdate(version){
  busy++;seq++;
  const dialog=$('dialog'),form=$('#editor');
  form.onsubmit=e=>e.preventDefault();
  form.innerHTML='<h2>Installing LifeOS v'+esc(version)+'</h2><p role="status">Downloading and verifying the update...</p>';
  const keepOpen=e=>e.preventDefault();
  dialog.addEventListener('cancel',keepOpen);
  try{
    await api('updates/install',{version,confirm:true});
    $('#editor p').textContent='Restarting LifeOS...';
    for(let attempt=0;attempt<40;attempt++){
      await new Promise(done=>setTimeout(done,1000));
      try{
        const r=await fetch('/version',{cache:'no-store',signal:AbortSignal.timeout(2500)});
        if(r.ok&&(await r.text()).trim()===version){location.reload();return;}
      }catch{/* The server may be between processes. */}
    }
    throw Error('Restart not confirmed. Refresh the page and check the Wispbyte console.');
  }catch(error){
    dialog.close();
    if(data){
      toast(error.message);
      await refresh().catch(()=>{});
    }
  }finally{
    dialog.removeEventListener('cancel',keepOpen);
    busy--;
  }
}
async function userCode(){
  const form=$('#editor');
  try{
    const {code}=await api('admin/user/setup',{});
    if(!data||page!=='settings')return;
    form.innerHTML=`<h2>User setup code</h2><p class="update-note">Valid for 15 minutes. User access includes finances, health, mood and timeline.</p>
      ${field('One-time code','setup','text',code,'readonly')}
      <div class="actions">${btn('close','x','Close')}</div>`;
    form.onsubmit=e=>e.preventDefault();
    $('dialog').showModal();form.elements.setup.select();
  }catch(e){toast(e.message);}
}
function userPassword(){
  const form=$('#editor');
  form.innerHTML=`<h2>Reset password for ${esc(data.user_username)}</h2>
    <p class="update-note">Access includes finances, health, mood, timeline and everyday tasks.</p>
    ${field('New password','password','password','','required minlength="12" autocomplete="new-password"')}
    ${field('Confirm password','confirm','password','','required autocomplete="new-password"')}
    <div class="actions">${btn('close','x','Cancel')}<button class="primary">Save password</button></div><p role="alert" hidden></p>`;
  form.onsubmit=async e=>{
    e.preventDefault();
    const save=form.querySelector('.primary'),err=form.querySelector('[role=alert]');
    save.disabled=true;
    try{
      const {password,confirm}=Object.fromEntries(new FormData(form));
      if(password!==confirm)throw Error('Passwords do not match.');
      await api('admin/user',{password});
      $('dialog').close();toast('Password saved for user.');await refresh();
    }catch(e){err.textContent=e.message;err.hidden=false;}
    finally{save.disabled=false;}
  };
  $('dialog').showModal();
}
$('dialog').addEventListener('close',()=>{if(!$('dialog').open)$('#editor').replaceChildren();});
function system(){
  const g=data.github, url='https://github.com/'+esc(g.repo);
  const blocker=updateBlocker(g);
  const ready=g.available&&g.package_ready&&!blocker&&!g.error&&!g.checking&&!g.installing;
  return title('System')+`<section class="system">
    <h2>${icon('radio')} Notifications</h2>
    ${integration('discord','Discord','message-square',data.discord)}
    ${integration('voice-monkey','Voice Monkey','send',data.voice_monkey?'Configured':'Not configured')}
    <div class="heading"><h2>${icon('github')} GitHub updates</h2>
      <div class="actions">
        ${btn('check','refresh-cw',g.checking?'Checking...':'Check now')}
        <button type="button" class="primary" data-action="install" ${ready?'':'disabled'}>${icon('download')}${g.installing?'Installing...':'Install update'}</button>
      </div>
    </div>
    ${blocker?'<p class="muted">'+esc(blocker)+'</p>':''}
    <dl><dt>Repository</dt><dd><a href="${url}" target="_blank" rel="noopener">${esc(g.repo)} ${icon('arrow-up-right')}</a></dd>
    <dt>Installed</dt><dd>v${esc(g.installed)}</dd>
    <dt>Latest release</dt><dd><a href="${url}/releases/latest" target="_blank" rel="noopener">${g.latest?'v'+esc(g.latest):'View releases'} ${icon('arrow-up-right')}</a></dd>
    <dt>Automatic check</dt><dd>Every 5 minutes</dd><dt>Last checked</dt><dd>${g.checked?stamp(g.checked,{dateStyle:'medium',timeStyle:'medium'}):'Pending'}</dd>
    <dt>Status</dt><dd>${esc(g.error || (g.installing?'Installing...':g.checking?'Checking...':g.available?'Update available':g.latest?'Up to date':'Pending'))}</dd></dl>
    <h2>${icon('lock-keyhole')} User account</h2>
    ${data.user_configured?`<div class="integration"><div><strong>This browser</strong><small>${data.linked?'Admin and User linked':'Separate logins'}</small></div>${data.linked?btn('unlink','unlink','Unlink accounts'):btn('link-account','link-2','Link accounts')}</div>`:''}
    <div class="integration"><div><strong>${esc(data.user_name||'User')}</strong><small>${data.user_configured?esc(data.user_username):'First sign-in: User / user'}</small></div>
      ${data.user_configured?btn('user-password','lock-keyhole','Reset password'):btn('user-code','lock-keyhole','Generate setup code')}</div>
    <div class="integration"><div><strong>Active user sessions</strong><small>${data.user_sessions} signed in</small></div>
      <button data-action="end-sessions" ${data.user_sessions?'':'disabled'}>${icon('log-out')}Sign user out</button></div>
    <h2>${icon('cloud')} Connections</h2>
    <div class="integration"><div><strong>Google Calendar</strong>
      <small>${data.google_connected?'Primary calendar shared with both roles':data.google_configured?'Not connected':'OAuth client not configured'}</small></div>
      <button data-action="google-auth" ${data.google_configured?'':'disabled'}>${icon('calendar-days')}${data.google_connected?'Disconnect':'Connect Google'}</button></div>
    <div class="integration"><div><strong>Apple Health</strong>
      <small>Health Auto Export / ${data.apple_enabled?'Token active':'Not connected'}</small>
      <small>${data.apple_last?'Last upload '+stamp(data.apple_last):'No uploads yet'}</small></div>
      <div class="actions"><button data-action="health-key" ${data.preview?'disabled':''}>${icon('lock-keyhole')}${data.apple_enabled?'Replace token':'Generate token'}</button>
      ${data.apple_enabled?btn('revoke-health','x','Revoke token','danger'):''}</div></div>
    <h2>${icon('server')} Console</h2>
    <dl><dt>Time zone</dt><dd>${esc(data.zone)}</dd>
    <dt>Storage</dt><dd>SQLite${data.preview?' (local preview)':''}</dd><dt>SimpleFIN</dt><dd>${data.simplefin?'Configured':'Not configured'}</dd></dl></section>`;
}
const management = () => page==='manage'||page==='rules';
const collection = () => page==='rules'?'rules':'tasks';
const tables = {
  manage:{id:'ID',title:'Task',category:'Category',assignment:'Assigned to',due:'Due',completed:'Completion',visible:'Visibility',decay:'Decay (h)',expires:'Expires'},
  rules:{title:'Task',category:'Category',assignment:'Assigned to',frequency:'Frequency',every:'Interval',due:'Next due',lead:'Lead (h)',decay:'Decay (h)',active:'Status'},
  reminders:{message:'Message',assignment:'Assigned to',due:'Scheduled for',repeat:'Repeat',status:'Status'},
  mood:{at:'Date',title:'Mood',note:'Note'},
  health:{at:'Date',metric:'Metric',value:'Value',unit:'Unit'},
  finance:{date:'Date',name:'Transaction',account:'Account',amount:'Amount'}
};
const renderCell=(k,v)=>{
  if(k==='expires')return v==null?'Never':stamp(v);
  if(['at','due'].includes(k))return stamp(v);
  if(k==='amount')return usd(v);
  if(k==='metric')return esc(v.replaceAll('_',' '));
  const dictionary={completed:['Incomplete','Completed'],active:['Paused','Active'],sent:['Scheduled','Sent'],visible:['Decayed','Visible']};
  if(dictionary[k])return '<span class="'+(v?'positive':'muted')+'">'+dictionary[k][+!!v]+'</span>';
  return esc(v);
};
function financeStatus(){
  const s=data.finance_sync;
  if(!s)return '';
  const message=s.running?'Syncing...':s.error||
    `${s.accounts} accounts, ${s.posted} posted transactions, ${s.inserted} new.`;
  return `<div class="finance-status" role="status"><strong>SimpleFIN</strong>
    ${s.at?'<time>'+stamp(s.at)+'</time>':''}
    <p class="${s.error?'danger':''}">${esc(message)}</p>
    ${s.warning?'<p class="danger">'+esc(s.warning)+'</p>':''}</div>`;
}
function balanceList(){
  const {accounts,totals,manual}=data.balances;
  const amount=(value,currency)=>{
    if(!/^[A-Z]{3}$/.test(currency))return esc(value)+' '+esc(currency);
    return new Intl.NumberFormat('en-US',{style:'currency',currency,currencyDisplay:currency==='USD'?'symbol':'code'}).format(value);
  };
  const line=(a,total=false)=>`<div class="balance ${total?'overall':''}">
    <div><strong>${esc(a.name)}</strong>
      <small>${esc([a.institution,a.at?'As of '+stamp(a.at):''].filter(Boolean).join(' | '))}</small></div>
    <div><b class="${Number(a.balance)<0?'danger':''}">${amount(a.balance,a.currency)}</b>
      ${a.available!=null?'<small>Available '+amount(a.available,a.currency)+'</small>':''}</div>
  </div>`;
  return (accounts.length?`<section class="balances"><h2>${icon('wallet')} Account balances</h2>
    ${totals.map(t=>line({...t,name:'Total '+t.currency},true)+accounts.filter(a=>a.currency===t.currency).map(a=>line(a)).join('')).join('')}</section>`:'')+
    (manual.length?'<section class="balances"><h2>Manual transaction totals</h2>'+manual.map(a=>line({...a,currency:'USD'})).join('')+'</section>':'');
}
function managedRows(){
  return data[collection()].filter(r=>{
    const status=page==='rules'?(r.active?'Active':'Paused'):r.skipped?'Removed':isVisible(r)?'Visible':'Decayed';
    return (!managerStatus||managerStatus===status||page==='manage'&&managerStatus===(r.completed?'Complete':'Incomplete'))&&
      (!managerCategory||managerCategory===r.category)&&r.title.toLowerCase().includes(managerSearch.trim().toLowerCase());
  });
}
function managerFilters(count){
  const options=(values,chosen)=>values.map(s=>`<option ${chosen===s?'selected':''}>${esc(s)}</option>`).join('');
  const categories=[...new Set(data[collection()].map(r=>r.category))].sort();
  const states=page==='rules'?['Active','Paused']:['Visible','Decayed','Removed','Complete','Incomplete'];
  return `<div class="table-filter">${field('Task','search','search',managerSearch,'placeholder="Search titles" id="manager-search"')}
    <label>Category<select id="manager-category"><option value="">All categories</option>${options(categories,managerCategory)}</select></label>
    <label>Status<select id="manager-status"><option value="">All statuses</option>${options(states,managerStatus)}</select></label>
    ${btn('reset-filter','x','Reset filters','plain')}<small>${count} ${count===1?'match':'matches'}</small></div>`;
}
function healthOverview(){
  const stats=[['Steps',data.summary.steps.toLocaleString(),'footprints'],['Sleep',data.summary.sleep+' h','moon'],
    ['Average pulse',data.summary.pulse==null?'Not logged':data.summary.pulse+' bpm','heart-pulse'],
    ['Resting pulse',data.summary.resting_pulse==null?'Not logged':data.summary.resting_pulse+' bpm','heart-pulse']];
  return `<section class="health-overview">${stats.map(([title,val,symbol])=>`<div><small>${icon(symbol)}${title}</small><strong>${esc(val)}</strong></div>`).join('')}</section>
  <div class="heading health-heading"><h2>Measurements</h2><small>${data.apple_last?'Apple Health: '+stamp(data.apple_last)+' / '+data.apple_count+' updated':'Today / '+esc(data.zone)}</small></div>`;
}
function table(){
  const cols=tables[page], bulk=management(), recurring=page==='rules';
  const rows=bulk?managedRows():data[page==='mood'?'moods':page].slice();
  if(cols.assignment)for(const r of rows)r.assignment=spaceMap.get(r.space_id)?.name||'';
  if(page==='manage')for(const t of rows)t.visible=Number(isVisible(t));
  if(page==='reminders')for(const r of rows){
    const unit={hourly:'hour',daily:'day',weekly:'week',monthly:'month',yearly:'year'}[r.frequency];
    r.repeat=unit?'Every '+(r.every===1?unit:r.every+' '+unit+'s'):'Once';
    r.status=r.sent?(r.frequency?'Retrying':'Sent'):'Scheduled';
  }
  for(const id of selected)if(!rows.some(r=>r.id===id))selected.delete(id);
  if(sort)rows.sort((a,b)=>direction*(typeof a[sort]==='number'&&typeof b[sort]==='number'?a[sort]-b[sort]:
    String(a[sort]??'').localeCompare(String(b[sort]??''),'en',{numeric:true,sensitivity:'base'})));
  const tools=(page==='manage'?'<a class="more" href="#task-summary">'+icon('chart-no-axes-column')+'Summary</a>':'')+
    (recurring&&rows.length&&rows.length===data.rules.length?btn('clear','trash-2','Clear all','danger'):'')+
    (page==='finance'&&data.simplefin?btn('sync','refresh-cw','Sync'):'')+
    btn('add','plus',({manage:'Add tasks',rules:'Add schedules',reminders:'Schedule message',mood:'Log mood',health:'Log metric',finance:'Add transaction'})[page],'primary');
  let html=title(pages[page][0],tools);
  if(bulk)html+=managerFilters(rows.length);
  if(page==='health')html+=healthOverview();
  if(page==='finance')html+=financeStatus()+balanceList()+'<h2 class="transactions">Transactions</h2>';
  if(!rows.length)return html+empty(pages[page][1],'No entries yet');
  if(bulk)html+=`<div class="actions toolbar"><strong>${selected.size} selected</strong>
    ${btn('edit','pencil','Edit')}${recurring?btn('pause','pause','Pause')+btn('resume','play','Resume'):btn('complete','check','Complete')+btn('reopen','circle-dashed','Reopen')}
    ${btn('delete','trash-2','Delete','danger')}</div>`;
  return html+`<div class="scroll"><table><thead><tr>
  ${bulk?'<th><input type="checkbox" id="all" aria-label="Select all" '+(selected.size===rows.length?'checked':'')+'></th>':''}
  ${Object.entries(cols).map(([k,v])=>`<th aria-sort="${sort===k?direction>0?'ascending':'descending':'none'}"><button class="plain" data-sort="${k}">${v} ${icon('arrow-up-down')}</button></th>`).join('')}
  ${page==='reminders'?'<th></th>':''}</tr></thead><tbody>
  ${rows.map(r=>`<tr>${bulk?`<td><input type="checkbox" aria-label="Select ${esc(r.title)}" data-select="${r.id}" ${selected.has(r.id)?'checked':''}></td>`:''}
    ${Object.keys(cols).map(k=>'<td>'+(k==='assignment'?spaceTag(r.space_id):k==='visible'&&r.skipped?'Removed':renderCell(k,r[k]))+'</td>').join('')}
    ${page==='reminders'?'<td>'+(!r.sent||r.frequency?btn('cancel:'+r.id,'x',r.frequency?'Cancel series':'Cancel reminder','plain danger'):'')+'</td>':''}</tr>`).join('')}</tbody></table></div>`;
}
function render(){
  const g=data.github, section=page==='task-summary'?'tasks':page;
  scheduleExpiry();
  const admin=data.role==='admin';
  $('nav').innerHTML=Object.entries(pages).filter(([id])=>admin||!adminPage(id)).map(([id,[label,i]])=>
    (id==='health'?'<small>Personal</small>':id==='manage'?'<small>Administration</small>':'')+
    `<a href="#${id}" class="${section===id?'current':''}">${icon(i)}${label}${id==='tasks'?'<small>'+visible().filter(t=>!t.completed).length+'</small>':''}</a>`).join('');
  const display=admin?'admin':data.user_name||'User';
  $('#session').innerHTML='<b>'+esc([...display][0].toUpperCase())+'</b><div>'+esc(display)+'<small>'+(admin?'Administrator':'User')+'</small></div>'+btn('logout','log-out','Sign out','plain')+btn('switch','arrow-left-right','Switch account');
  $('#crumb').innerHTML='Console '+icon('chevron-right')+pages[section][0];
  $('#status').innerHTML=admin?`<a href="#settings">${g.available?'Update available':'v'+esc(g.installed)} ${icon('settings-2')}</a>`:'';
  document.title=pages[section][0]+' | LifeOS';
  const offset=$('.scroll')?.scrollLeft || 0;
  const pane=$('.hour-scroll');
  const previous=pane&&{day:pane.dataset.day,top:pane.scrollTop,left:pane.scrollLeft};
  $('main').innerHTML=({today:dashboard,tasks:checklist,calendar:calendarView,projects:spacesView,organizations:spacesView,override:overrideView,'task-summary':taskSummary,settings:system,timeline:()=>title('Timeline')+activity(data.timeline)})[page]?.()??table();
  positionHours(previous);
  for(const box of document.querySelectorAll('[data-pick]')){
    const scope=box.closest('section')||$('main');
    box.indeterminate=!box.checked&&!!scope.querySelector('[data-key]:checked');
  }
  if($('.scroll'))$('.scroll').scrollLeft=offset;
  document.querySelectorAll('.toolbar button').forEach(b=>b.disabled=!selected.size);
  if($('[data-action="sync"]'))$('[data-action="sync"]').disabled=!!data.finance_sync?.running;
  if($('#all'))$('#all').indeterminate=selected.size>0&&!$('#all').checked;
}
function field(label,name,type='text',value='',attrs=''){
  return `<label>${label}<input type="${type}" name="${name}" value="${esc(value)}" ${attrs}></label>`;
}
function choices(label,name,values,value){
  return `<label>${label}<select name="${name}">${values.map(v=>`<option value="${v}" ${v===value?'selected':''}>${v.replaceAll('_',' ')||'No change'}</option>`).join('')}</select></label>`;
}
const pair=(a,b)=>'<div class="pair">'+a+b+'</div>';
function editor(editing,source=page,spaceId){
  const r=source==='rules',bulk=editing&&selected.size>1;
  const t=editing&&!bulk?data[collection()].find(t=>selected.has(t.id)):{};
  const cat=field('Category','category','text',t.category||'',`list="categories" maxlength="80" placeholder="${bulk?'No change':'General'}"`)+
   '<datalist id="categories">'+[...new Set([...data.tasks,...data.rules].map(t=>t.category))].map(c=>'<option>'+esc(c)+'</option>').join('')+'</datalist>';
  const due=field(r?'Next due':'Due','due','datetime-local',local(t.due),r&&!bulk?'required':'');
  const decay=field('Decay after (hours)','decay','number',t.decay??(bulk?'':12),'min="0" step="any"');
  if(['tasks','today','manage','rules','task-summary'].includes(source)){
    const name=bulk?'':management()&&!editing?'<label>Task titles, one per line<textarea name="title" rows="4" required></textarea></label>':field('Task title','title','text',t.title,'required maxlength="240"');
    return name+cat+assignmentField(t.space_id||spaceId,bulk)+due+(r?
      pair(choices('Frequency','frequency',[...(bulk?['']:[]),'hourly','daily','weekly','monthly','yearly'],t.frequency||(bulk?'':'daily')),
        field('Interval','every','number',t.every??(bulk?'':1),'min="1" max="365"'))+
      pair(field('Visible before (hours)','lead','number',t.lead??(bulk?'':4),'min="0" step="any"'),decay):decay);
  }
  if(source==='reminders')return field('Message','message','text','','required maxlength="1500"')+assignmentField(spaceId)+
    field('Send at','due','datetime-local',local(now()),'required')+
    pair(choices('Repeat','frequency',['once','hourly','daily','weekly','monthly','yearly'],'once'),
      field('Interval','every','number',1,'min="1" max="365" required disabled'));
  if(page==='mood')return field('Mood','category','text','','required maxlength="64"')+'<label>Note<textarea name="note" rows="3"></textarea></label>';
  if(page==='finance')return field('Description','name','text','','required')+field('Account','account')+
    pair(field('Amount','amount','number','','step="0.01" required'),field('Date','date','date',local(now()).slice(0,10),'required'));
  return choices('Metric','type',['step_count','sleep_hours','heart_rate','resting_heart_rate','weight'])+
    pair(field('Value','value','number','','min="0" step="any" required'),field('Unit','unit'))+field('Measured at','at','datetime-local',local(now()),'required');
}
function openEditor(editing,label,source=page,spaceId){
  const form=$('#editor'), ids=editing?[...selected]:[];
  form.innerHTML=`<div class="heading"><h2>${editing?'Edit '+ids.length+' selected':label}</h2>${btn('close','x','Close','plain')}</div>`+
    editor(editing,source,spaceId)+'<button class="primary">Save '+icon('check')+'</button><p role="alert" hidden></p>';
  form.onsubmit=async event=>{
    event.preventDefault();
    const p=Object.fromEntries([...new FormData(form)].filter(([,v])=>v!==''));
    for(const k of ['decay','every','lead','amount','value','space_id'])if(k in p)p[k]=Number(p[k]);
    for(const k of ['due','at'])if(k in p)p[k]=Math.floor(new Date(p[k]).getTime()/1000);
    let endpoint=source;
    if(['today','tasks','rules','manage','task-summary'].includes(source)){
      endpoint=(source==='rules'?'rules':'tasks')+'/'+(editing?'edit':'create');
      if(p.title){p.titles=p.title.split('\n').map(v=>v.trim()).filter(Boolean);delete p.title;}
      if(editing){p.ids=ids;p.clear_due=ids.length===1&&!p.due;}
    }
    const save=$('#editor .primary');
    save.disabled=true;
    try{
      await api(endpoint,p);$('dialog').close();selected.clear();await refresh();
    }catch(e){const error=$('#editor p');error.textContent=e.message;error.hidden=false;}
    finally{save.disabled=false}
  };
  $('dialog').showModal();
  form.querySelector('input,textarea,select')?.focus();
}
function toggle(button){
  const live=new Set(visible().map(t=>t.id));
  const ids=button.dataset.check.split(',').map(Number).filter(id=>live.has(id));
  if(!ids.length)return render();
  const completed=button.getAttribute('aria-checked')!=='true';
  for(const t of data.tasks)if(ids.includes(t.id))t.completed=Number(completed);
  seq++;busy++;render();
  writes=writes.then(()=>api('tasks/'+(completed?'complete':'reopen'),{ids})).catch(e=>toast(e.message))
    .finally(()=>{busy--;if(!busy&&data)bg()});
}
document.addEventListener('click',async e=>{
  const b=e.target.closest('button');
  if(e.target.closest('nav a'))document.body.classList.remove('expanded');
  if(!b)return;
  if(b.dataset.date)return selectCalendarDay(b.dataset.date);
  if(b.dataset.kind){calendarFilter=b.dataset.kind;return render();}
  if(b.dataset.days)return changeRange(Number(b.dataset.days)===1?null:period(Number(b.dataset.days)));
  if(b.dataset.test)return testIntegration(b.dataset.test);
  if(b.dataset.check)return toggle(b);
  if(b.dataset.sort){direction=sort===b.dataset.sort?-direction:1;sort=b.dataset.sort;render();return;}
  const action=b.dataset.action;
  if(!action)return;
  if(['link-account','unlink','switch'].includes(action))return accountAction(action);
  if(action.startsWith('space:'))return spaceAction(action);
  if(action.startsWith('cal-'))return calendarAction(action);
  if(action==='reset-filter'){managerSearch=managerStatus=managerCategory='';selected.clear();return render();}
  if(['google-auth','health-key','revoke-health','end-sessions'].includes(action))return adminAction(action,b);
  if(action==='user-code')return userCode();
  if(action==='user-password')return userPassword();
  if(['pending','removed'].includes(action)){restoring=action==='removed';selected.clear();return render();}
  if(action==='apply-override'){
    busy++;b.disabled=true;
    try{
      const r=await api('tasks/override',{keys:[...selected],day:data.today,skip:!restoring});
      selected.clear();toast(r.count+(restoring?' restored':' removed for today'));
      await refresh();
    }catch(e){toast(e.message);bg();}
    finally{busy--;b.disabled=false;}
    return;
  }
  if(action==='install')return confirmUpdate();
  if(action==='close')return $('dialog').close();
  if(['add','edit'].includes(action))return openEditor(action==='edit',b.title);
  const ids=[...selected];
  if(action==='clear'&&!confirm('Delete all recurring schedules? Existing tasks will be kept.'))return;
  if(action==='delete'&&!confirm('Delete '+ids.length+' selected items?'))return;
  if(action.startsWith('cancel:')&&!confirm(b.title==='Cancel series'?'Cancel this reminder and all future repeats?':'Cancel this scheduled reminder?'))return;
  b.disabled=true;busy++;
  try{
    if(action==='logout'){await writes;await api('logout',{});signedOut();return;}
    if(action==='check'){
      b.textContent='Checking...';
      const g=await api('updates/check',{});
      toast(g.error|| (g.available?'Update available':'Release check complete'));
    }else if(action==='sync'){
      b.textContent='Syncing...';
      try{
        const result=await api('finance/sync',{});
        toast(result.warning||result.inserted+' transactions added');
      }finally{
        b.innerHTML=icon('refresh-cw')+'Sync';
        if(data)await refresh();
      }
      return;
    }else if(action.startsWith('cancel:'))await api('cancel',{id:Number(action.split(':')[1])});
    else{await api(collection()+'/'+action,{ids});selected.clear();}
    await refresh();
  }catch(e){toast(e.message)}
  finally{busy--;b.disabled=false}
});
document.addEventListener('input',e=>{
  if(e.target.id!=='manager-search')return;
  managerSearch=e.target.value;const cursor=e.target.selectionStart;
  selected.clear();render();
  $('#manager-search').focus();$('#manager-search').setSelectionRange(cursor,cursor);
});
document.addEventListener('change',e=>{
  const input=e.target;
  if(input.id==='manager-category'||input.id==='manager-status'){
    managerCategory=$('#manager-category').value;managerStatus=$('#manager-status').value;
    selected.clear();return render();
  }
  if(input.dataset.pick||input.dataset.key){
    const choices=input.dataset.key?[input]:(input.closest('section')||$('main')).querySelectorAll('[data-key]');
    for(const box of choices)selected[input.checked?'add':'delete'](box.dataset.key);
    return render();
  }
  if(input.name==='frequency'&&input.querySelector('[value="once"]')){
    $('#editor [name=every]').disabled=input.value==='once';
    return;
  }
  if(input.id==='category'){categoryFilter=input.value;render();return;}
  if(input.id==='all')selected=new Set(input.checked?managedRows().map(t=>t.id):[]);
  else if(input.dataset.select)selected[input.checked?'add':'delete'](Number(input.dataset.select));
  else return;
  render();
});
async function adminAction(action,b){
  b.disabled=true;busy++;
  try{
    if(action==='google-auth'){
      if(data.google_connected){
        if(!confirm('Disconnect Google Calendar for both roles? Google events will be kept.'))return;
        await api('admin/google/disconnect',{});
      }else{
        if(!confirm('Both LifeOS accounts will be able to view, create and edit events on the connected primary Google calendar. Continue?'))return;
        const result=await api('admin/google/connect',{});
        location.assign(result.url);return;
      }
    }else if(action==='end-sessions'){
      if(!confirm('Sign the user out on every device?'))return;
      await api('admin/sessions/end',{});toast('User sessions ended.');
    }else{
      if(data.apple_enabled&&!confirm('Invalidate the existing Health Auto Export token?'))return;
      const {token}=await api('admin/health/key',{action:action==='health-key'?'generate':'revoke'});
      if(token){
        const form=$('#editor');
        form.innerHTML=`<h2>Health Auto Export</h2><p class="update-note">Daily summaries / JSON v2</p>
          ${field('POST endpoint','endpoint','text',location.origin+'/health/auto-export','readonly')}
          ${field('Authorization (shown once)','header','text','Bearer '+token,'readonly')}
          <div class="actions">${btn('close','x','Close')}</div>`;
        form.onsubmit=e=>e.preventDefault();$('dialog').showModal();
        form.elements.header.select();
      }
    }
    await refresh();
  }catch(e){toast(e.message);}
  finally{busy--;b.disabled=false;}
}
async function start(){
  if(location.pathname==='/oauth/google/callback'){
    const params=new URLSearchParams(location.search);
    history.replaceState(null,'','/#settings');
    try{
      if(!params.has('code'))throw Error('Google connection cancelled.');
      await api('admin/google/finish',{code:params.get('code'),state:params.get('state')});
      toast('Google Calendar connected.');
    }catch(e){toast(e.message);}
  }
  await refresh();
}
start().catch(e=>{if($('#auth').hidden){signedOut();toast(e.message)}});
