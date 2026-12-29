
'use strict';
const $ = s => document.querySelector(s);
const esc = s => String(s ?? '').replace(/[&<>"']/g, ch => '&#'+ch.charCodeAt(0)+';');
const icon = id => '<svg aria-hidden="true"><use href="/icons.svg#'+id+'"/></svg>';
const btn = (action, id, label, cls='') => `<button type="button" data-action="${action}" class="${cls}" title="${label}" aria-label="${label}">${icon(id)}${cls.includes('plain')?'':label}</button>`;
const pages = {
  today:['Today','layout-dashboard'], tasks:['Tasks','list-checks'], reminders:['Reminders','bell'],
  health:['Health','heart-pulse'], mood:['Mood','smile'], finance:['Finance','wallet'], timeline:['Timeline','history'],
  manage:['Task manager','sliders-horizontal'], rules:['Recurring tasks','repeat-2'], settings:['System','settings-2']
};
const nav = () => Object.keys(pages).includes(location.hash.slice(1)) ? location.hash.slice(1) : 'today';
let data, page, seq=0, timer, busy=0, writes=Promise.resolve();
let selected=new Set(), sort='', direction=1;
const tests=new Map();
const now = () => Math.floor(Date.now()/1000);
const stamp = (ts,fmt={month:'short',day:'numeric',hour:'numeric',minute:'2-digit'}) =>
  ts ? new Date(ts*1000).toLocaleString('en-US',fmt) : 'None';
const local = ts => ts ? new Date((ts-new Date(ts*1000).getTimezoneOffset()*60)*1000).toISOString().slice(0,16) : '';
const usd = n => n.toLocaleString('en-US',{style:'currency',currency:'USD'});
const visible = () => data.tasks.filter(t=>t.visible && (!t.due||!t.decay||t.due+t.decay*3600>now()));
const focus = () => visible().filter(t=>!t.completed && (!t.due||t.due<=now()+86400));
function toast(msg){
  const o=$('output'); o.textContent=msg; o.hidden=false;
  clearTimeout(timer); timer=setTimeout(()=>o.hidden=true,5000);
}
function signedOut(){
  seq++; data=null; page=null; selected.clear();tests.clear();
  $('dialog').close(); $('main').replaceChildren(); $('#console').hidden=true;$('#editor').replaceChildren();
  $('#login').reset(); $('#auth').hidden=false; $('#change').hidden=true;
  $('#credentials').hidden=false; $('#loginError').hidden=true;
  $('#login h1').textContent='Sign in'; $('#login button').innerHTML='Sign in '+icon('move-right');
}
async function api(path,body){
  const res=await fetch('/api/'+path,{method:body?'POST':'GET',headers:{'Content-Type':'application/json','X-LifeOS':'console'},
    body:body?JSON.stringify(body):undefined});
  const out=await res.json().catch(()=>({error:'Request failed ('+res.status+')'}));
  if(!res.ok) {
    if(res.status===401 && path!=='login') signedOut();
    throw Error(out.error || 'Could not save changes');
  }
  return out;
}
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
      $('#login h1').textContent='Set a new password'; button.innerHTML='Save and sign in '+icon('check');
      form.elements[res.code?'code':'new_password'].focus();
    }else{form.reset();await refresh();}
  }catch(e){ err.hidden=false; err.textContent=e.message; }
  finally{button.disabled=false;}
};
async function refresh(){
  const id=++seq, view=nav();
  const next=await api('state?manage='+(view==='manage'));
  if(id!==seq || view!==nav())return;
  if(page!==view){selected.clear();sort='';direction=1;window.scrollTo(0,0);}
  page=view;data=next;
  $('#auth').hidden=true; $('#console').hidden=false;
  render();
}
function bg(){if(!busy && !$('dialog').open && !document.hidden) refresh().catch(e=>{if(data)toast(e.message)});}
setInterval(()=>{if(data)bg()},20000);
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
      (t.due?'<small class="'+(t.due<now()&&!done?'overdue':'')+'">'+stamp(t.due)+'</small>':'')}</button>`;
}
function dashboard(){
  const h=new Date().getHours(), list=visible(), queue=focus(),done=list.filter(t=>t.completed).length;
  const mood=data.moods[0],reminder=data.reminders.find(r=>!r.sent);
  return `<div class="welcome">
      <p>${icon('calendar-days')}${stamp(now(),{weekday:'long',month:'long',day:'numeric'})}</p>
      <h1>Good ${h<12?'morning':h<18?'afternoon':'evening'}, admin</h1>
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
    <section class="recent"><div class="heading"><h2>Recent activity</h2><a class="more" href="#timeline">Timeline ${icon('move-right')}</a></div>
    ${activity(data.timeline.slice(0,5))}</section>`;
}
function activity(items){
  return items.map(i=>`<div class="event"><time>${stamp(i.at)}</time><b>${esc(i.domain)}</b><div>${esc(i.title)} <span>${esc(i.note)}</span></div></div>`).join('')||empty('history','No activity yet');
}
function checklist(){
  const groups=new Map();
  for(const t of visible()){
    const key=t.category.toLowerCase();
    if(!groups.has(key))groups.set(key,[]);
    groups.get(key).push(t);
  }
  return title('Tasks',btn('add','plus','Add task','primary'))+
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
    <p class="update-note">LifeOS will download this release from ${esc(g.repo)}, restart, and sign you out. Your data and settings will be kept.</p>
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
    <h2>${icon('server')} Console</h2>
    <dl><dt>Time zone</dt><dd>${esc(data.zone)}</dd>
    <dt>Storage</dt><dd>SQLite${data.preview?' (local preview)':''}</dd><dt>SimpleFIN</dt><dd>${data.simplefin?'Configured':'Not configured'}</dd></dl></section>`;
}
const management = () => page==='manage'||page==='rules';
const collection = () => page==='rules'?'rules':'tasks';
const tables = {
  manage:{id:'ID',title:'Task',category:'Category',due:'Due',completed:'Completion',visible:'Visibility',decay:'Decay (h)'},
  rules:{title:'Task',category:'Category',frequency:'Frequency',every:'Interval',due:'Next due',lead:'Lead (h)',decay:'Decay (h)',active:'Status'},
  reminders:{message:'Message',due:'Scheduled for',sent:'Status'},
  mood:{at:'Date',title:'Mood',note:'Note'},
  health:{at:'Date',metric:'Metric',value:'Value',unit:'Unit'},
  finance:{date:'Date',name:'Transaction',account:'Account',amount:'Amount'}
};
const renderCell=(k,v)=>{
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
function table(){
  const cols=tables[page], bulk=management(), recurring=page==='rules';
  const rows=data[bulk?collection():page==='mood'?'moods':page].slice();
  for(const id of selected)if(!rows.some(r=>r.id===id))selected.delete(id);
  if(sort)rows.sort((a,b)=>direction*(typeof a[sort]==='number'&&typeof b[sort]==='number'?a[sort]-b[sort]:
    String(a[sort]??'').localeCompare(String(b[sort]??''),'en',{numeric:true,sensitivity:'base'})));
  const tools=(recurring&&rows.length?btn('clear','trash-2','Clear all','danger'):'')+
    (page==='finance'&&data.simplefin?btn('sync','refresh-cw','Sync'):'')+
    btn('add','plus',({manage:'Add tasks',rules:'Add schedules',reminders:'Schedule message',mood:'Log mood',health:'Log metric',finance:'Add transaction'})[page],'primary');
  let html=title(pages[page][0],tools);
  if(page==='finance')html+=financeStatus();
  if(!rows.length)return html+empty(pages[page][1],'No entries yet');
  if(bulk)html+=`<div class="actions toolbar"><strong>${selected.size} selected</strong>
    ${btn('edit','pencil','Edit')}${recurring?btn('pause','pause','Pause')+btn('resume','play','Resume'):btn('complete','check','Complete')+btn('reopen','circle-dashed','Reopen')}
    ${btn('delete','trash-2','Delete','danger')}</div>`;
  return html+`<div class="scroll"><table><thead><tr>
  ${bulk?'<th><input type="checkbox" id="all" aria-label="Select all" '+(selected.size===rows.length?'checked':'')+'></th>':''}
  ${Object.entries(cols).map(([k,v])=>`<th aria-sort="${sort===k?direction>0?'ascending':'descending':'none'}"><button class="plain" data-sort="${k}">${v} ${icon('arrow-up-down')}</button></th>`).join('')}
  ${page==='reminders'?'<th></th>':''}</tr></thead><tbody>
  ${rows.map(r=>`<tr>${bulk?`<td><input type="checkbox" aria-label="Select ${esc(r.title)}" data-select="${r.id}" ${selected.has(r.id)?'checked':''}></td>`:''}
    ${Object.keys(cols).map(k=>'<td>'+renderCell(k,r[k])+'</td>').join('')}
    ${page==='reminders'?'<td>'+(!r.sent?btn('cancel:'+r.id,'x','Cancel reminder','plain danger'):'')+'</td>':''}</tr>`).join('')}</tbody></table></div>`;
}
function render(){
  const g=data.github;
  $('nav').innerHTML=Object.entries(pages).map(([id,[label,i]])=>
    (id==='health'?'<small>Personal</small>':id==='manage'?'<small>Administration</small>':'')+
    `<a href="#${id}" class="${page===id?'current':''}">${icon(i)}${label}${id==='tasks'?'<small>'+visible().filter(t=>!t.completed).length+'</small>':''}</a>`).join('');
  $('#session').innerHTML='<b>A</b><div>admin<small>Administrator</small></div>'+btn('logout','log-out','Sign out','plain');
  $('#crumb').innerHTML='Console '+icon('chevron-right')+pages[page][0];
  $('#status').innerHTML=`<a href="#settings">${g.available?'Update available':'v'+esc(g.installed)} ${icon('settings-2')}</a>`;
  document.title=pages[page][0]+' | LifeOS';
  const offset=$('.scroll')?.scrollLeft || 0;
  $('main').innerHTML=({today:dashboard,tasks:checklist,settings:system,timeline:()=>title('Timeline')+activity(data.timeline)})[page]?.()??table();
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
function editor(editing){
  const r=page==='rules',bulk=editing&&selected.size>1;
  const t=editing&&!bulk?data[collection()].find(t=>selected.has(t.id)):{};
  const cat=field('Category','category','text',t.category||'',`list="categories" maxlength="80" placeholder="${bulk?'No change':'General'}"`)+
   '<datalist id="categories">'+[...new Set([...data.tasks,...data.rules].map(t=>t.category))].map(c=>'<option>'+esc(c)+'</option>').join('')+'</datalist>';
  const due=field(r?'Next due':'Due','due','datetime-local',local(t.due),r&&!bulk?'required':'');
  const decay=field('Decay after (hours)','decay','number',t.decay??(bulk?'':12),'min="0" step="any"');
  if(['tasks','today','manage','rules'].includes(page)){
    const name=bulk?'':management()&&!editing?'<label>Task titles, one per line<textarea name="title" rows="4" required></textarea></label>':field('Task title','title','text',t.title,'required maxlength="240"');
    return name+cat+due+(r?
      pair(choices('Frequency','frequency',[...(bulk?['']:[]),'hourly','daily','weekly','monthly','yearly'],t.frequency||(bulk?'':'daily')),
        field('Interval','every','number',t.every??(bulk?'':1),'min="1" max="365"'))+
      pair(field('Visible before (hours)','lead','number',t.lead??(bulk?'':4),'min="0" step="any"'),decay):decay);
  }
  if(page==='reminders')return field('Message','message','text','','required maxlength="1500"')+field('Send at','due','datetime-local',local(now()),'required');
  if(page==='mood')return field('Mood','category','text','','required maxlength="64"')+'<label>Note<textarea name="note" rows="3"></textarea></label>';
  if(page==='finance')return field('Description','name','text','','required')+field('Account','account')+
    pair(field('Amount','amount','number','','step="0.01" required'),field('Date','date','date',local(now()).slice(0,10),'required'));
  return choices('Metric','type',['step_count','sleep_hours','heart_rate','resting_heart_rate','weight'])+
    pair(field('Value','value','number','','min="0" step="any" required'),field('Unit','unit'))+field('Measured at','at','datetime-local',local(now()),'required');
}
function openEditor(editing,label){
  const form=$('#editor'), source=page, ids=editing?[...selected]:[];
  form.innerHTML=`<div class="heading"><h2>${editing?'Edit '+ids.length+' selected':label}</h2>${btn('close','x','Close','plain')}</div>`+
    editor(editing)+'<button class="primary">Save '+icon('check')+'</button><p role="alert" hidden></p>';
  form.onsubmit=async event=>{
    event.preventDefault();
    const p=Object.fromEntries([...new FormData(form)].filter(([,v])=>v!==''));
    for(const k of ['decay','every','lead','amount','value'])if(k in p)p[k]=Number(p[k]);
    for(const k of ['due','at'])if(k in p)p[k]=Math.floor(new Date(p[k]).getTime()/1000);
    let endpoint=source;
    if(['today','tasks','rules','manage'].includes(source)){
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
  const ids=button.dataset.check.split(',').map(Number);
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
  if(b.dataset.test)return testIntegration(b.dataset.test);
  if(b.dataset.check)return toggle(b);
  if(b.dataset.sort){direction=sort===b.dataset.sort?-direction:1;sort=b.dataset.sort;render();return;}
  const action=b.dataset.action;
  if(!action)return;
  if(action==='install')return confirmUpdate();
  if(action==='close')return $('dialog').close();
  if(['add','edit'].includes(action))return openEditor(action==='edit',b.title);
  const ids=[...selected];
  if(action==='clear'&&!confirm('Delete all recurring schedules? Existing tasks will be kept.'))return;
  if(action==='delete'&&!confirm('Delete '+ids.length+' selected items?'))return;
  if(action.startsWith('cancel:')&&!confirm('Cancel this scheduled reminder?'))return;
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
document.addEventListener('change',e=>{
  const input=e.target;
  if(input.id==='all')selected=new Set(input.checked?data[collection()].map(t=>t.id):[]);
  else if(input.dataset.select)selected[input.checked?'add':'delete'](Number(input.dataset.select));
  else return;
  render();
});
refresh().catch(e=>{if($('#auth').hidden){signedOut();toast(e.message)}});
