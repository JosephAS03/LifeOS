'use strict';

let spaceMap=new Map(),spaceQuery='',showArchived=false;
const foldedOrgs={active:new Set(),archived:new Set(),search:new Set()};
const foldedBranches=()=>spaceQuery.trim()?foldedOrgs.search:showArchived?foldedOrgs.archived:foldedOrgs.active;
const spaceIcon=s=>s.kind==='project'?'folder-kanban':'building-2';
const spaceLink=s=>'#'+s.kind+'s/'+s.id;
function lineage(id){
  const path=[];
  for(let s=spaceMap.get(id);s;s=spaceMap.get(s.parent))path.push(s);
  return path;
}
function swatch(s){
  return `<svg class="swatch" aria-hidden="true" viewBox="0 0 12 12"><rect x="1" y="1" width="10" height="10" rx="3" fill="${esc(s.color)}"/></svg>`;
}
function spaceTag(id){
  const s=spaceMap.get(id);
  return s?`<span class="space-tag" title="${esc(lineage(id).reverse().map(x=>x.name).join(' / '))}">${swatch(s)}${esc(s.name)}</span>`:'';
}
function spaceOptions(current,parentsOnly=false,exclude=0,archives=false){
  return ['organization','project'].filter(k=>!parentsOnly||k==='organization').map(kind=>{
    const rows=data.spaces.filter(s=>s.kind===kind&&(archives||!s.archived||s.id===current)&&(!exclude||!lineage(s.id).some(a=>a.id===exclude)));
    const options=rows.map(s=>`<option value="${s.id}" ${s.id===current?'selected':''}>${esc(lineage(s.id).reverse().map(a=>a.name).join(' / '))}${s.archived?' (archived)':''}</option>`);
    return rows.length?`<optgroup label="${kind==='project'?'Projects':'Organizations'}">${options.join('')}</optgroup>`:'';
  }).join('');
}
function assignmentField(id,bulk=false){
  if(!data.spaces.length)return '';
  const archived=spaceMap.get(id)?.archived;
  return `<label>Project or organization<select name="space_id">${bulk||archived?'<option value="">'+(archived?'Keep '+esc(spaceMap.get(id).name)+' (archived)':'No change')+'</option>':''}
    <option value="0">Unassigned</option>${spaceOptions(archived?null:id)}</select></label>`;
}
function dashboardPosts(){
  const posts=data.posts.filter(p=>p.kind==='announcement'&&!spaceMap.get(p.space_id)?.archived).slice(0,3);
  return posts.length?`<section class="notices"><h2>${icon('megaphone')}Announcements</h2>${posts.map(p=>`<a href="${spaceLink(spaceMap.get(p.space_id))}">${spaceTag(p.space_id)}<span>${esc(p.title)}</span><time>${stamp(p.at)}</time></a>`).join('')}</section>`:'';
}
function spaceRow(s){
  const parent=spaceMap.get(s.parent);
  return `<a class="space-row" href="${spaceLink(s)}">${swatch(s)}<div><strong>${esc(s.name)}</strong>
    <small>${parent?esc(parent.name):s.kind==='project'?'Personal':'Top-level organization'}${s.archived?' / Archived':''}</small></div>${icon('chevron-right')}</a>`;
}
// Keep the complete path to each match, even when a parent has a different
// archive status. Build siblings in the alphabetical order supplied by LifeOS.
function organizationTree(rows){
  const included=new Set(),matches=new Set(rows.map(s=>s.id)),children=new Map();
  for(const org of rows){
    for(let s=org;s&&!included.has(s.id);s=spaceMap.get(s.parent))included.add(s.id);
  }
  for(const org of data.spaces){
    if(!included.has(org.id))continue;
    const parent=included.has(org.parent)?org.parent:null;
    if(!children.has(parent))children.set(parent,[]);
    children.get(parent).push(org);
  }
  const folded=foldedBranches();
  const html=['<ul class="org-tree" aria-label="Organizations">'];
  const pending=children.get(null).slice().reverse();
  // Iterative traversal keeps deep organization chains off the call stack.
  while(pending.length){
    const org=pending.pop();
    if(!org){html.push('</ul></li>');continue;}
    const {id,archived}=org,name=esc(org.name),branch=children.get(id),open=!folded.has(id);
    const label=(open?'Collapse ':'Expand ')+name;
    const toggle=branch?`<button class="plain org-toggle" data-action="space:branch:${id}" aria-expanded="${open}" aria-controls="org-${id}" title="${label}" aria-label="${label}">${icon('chevron-right')}</button>`:'<span class="org-leaf"></span>';
    const status=archived?'Archived':showArchived?'Active':'';
    html.push(`<li><div class="org-line${matches.has(id)?'':' context'}">${toggle}
      <a href="${spaceLink(org)}">${swatch(org)}<strong>${name}</strong>${status?'<small>'+status+'</small>':''}</a>
      ${archived?'':btn('space:child:'+id,'plus','New organization under '+name,'plain')}</div>`);
    if(branch){
      html.push(`<ul id="org-${id}"${open?'':' hidden'}>`);
      pending.push(null);
      for(let i=branch.length-1;i>=0;i--)pending.push(branch[i]);
    }else html.push('</li>');
  }
  html.push('</ul>');
  const expandable=[...children.keys()].filter(id=>id!==null);
  const controls=expandable.length?`<button class="plain org-all" data-action="space:branches">${expandable.some(id=>folded.has(id))?'Expand all':'Collapse all'}</button>`:'';
  return `<div class="org-tools"><small>${rows.length} ${rows.length===1?'organization':'organizations'}</small>${controls}</div><div class="scroll">${html.join('')}</div>`;
}
function toggleOrganizations(id){
  const folded=foldedBranches(),all=$('.org-all');
  const buttons=document.querySelectorAll('.org-toggle');
  const collapse=id?!folded.has(id):!$('.org-toggle[aria-expanded=false]');
  for(const b of buttons){
    const key=Number(b.dataset.action.split(':')[2]);
    if(id&&key!==id)continue;
    if(collapse)folded.add(key);else folded.delete(key);
    b.setAttribute('aria-expanded',String(!collapse));
    b.title=(collapse?'Expand ':'Collapse ')+spaceMap.get(key).name;
    b.setAttribute('aria-label',b.title);
    document.getElementById(b.getAttribute('aria-controls')).hidden=collapse;
  }
  all.textContent=$('.org-toggle[aria-expanded=false]')?'Expand all':'Collapse all';
}
function spacesView(){
  const project=page==='projects',kind=project?'project':'organization';
  const s=spaceMap.get(Number(location.hash.split('/')[1]));
  if(s?.kind===kind)return spaceDetail(s);
  const rows=data.spaces.filter(s=>s.kind===kind&&!!s.archived===showArchived&&s.name.toLowerCase().includes(spaceQuery.toLowerCase().trim()));
  const list=!rows.length?empty(spaceIcon({kind}),spaceQuery?'No matches':'No '+(showArchived?'archived ':'')+page):
    project?rows.map(spaceRow).join(''):organizationTree(rows);
  return title(pages[page][0],btn('space:new:'+kind,'plus','New '+kind,'primary'))+
    `<div class="space-bar"><div class="segments">${['Active','Archived'].map((text,i)=>`<button data-action="space:status:${i}" aria-pressed="${showArchived===!!i}">${text}</button>`).join('')}</div>
    <input value="${esc(spaceQuery)}" type="search" id="space-search" aria-label="Search ${page}" placeholder="Search ${page}"></div>
    <div class="space-list">${list}</div>`;
}
function spaceDetail(s){
  const active=!s.archived,org=s.kind==='organization',admin=data.role==='admin',id=s.id;
  const path=lineage(id).slice(1).reverse();
  const tasks=visible().filter(t=>t.space_id===id);
  const rules=data.rules.filter(r=>r.space_id===id);
  const children=data.spaces.filter(x=>x.parent===id),posts=data.posts.filter(p=>p.space_id===id);
  const cmd=(action,iconId,name,cls='')=>btn('space:'+action+':'+id,iconId,name,cls);
  const block=(heading,buttons,body)=>`<section class="space-block"><div class="heading"><h2>${heading}</h2><div class="actions">${active?buttons:''}</div></div>${body||'<p class="muted">None yet</p>'}</section>`;
  function post(p){
    const announcement=p.kind==='announcement';
    const content=announcement?`<div><small>${stamp(p.at)}</small><p>${esc(p.title)}</p></div>`:
      `<a href="${esc(p.url)}" target="_blank" rel="noopener noreferrer">${icon(p.kind==='document'?'file-text':'link-2')}<span>${esc(p.title)}<small>${p.kind==='document'?'Document':'Link'} / ${esc(new URL(p.url).host)}</small></span>${icon('arrow-up-right')}</a>`;
    return `<div class="space-post">${content}${active?btn('space:post:'+p.id,'pencil','Edit','plain')+btn('space:remove:'+p.id,'trash-2','Remove','plain danger'):''}</div>`;
  }
  return `<div class="crumbs"><a href="#${page}">${pages[page][0]}</a>${path.map(a=>icon('chevron-right')+`<a href="${spaceLink(a)}">${esc(a.name)}</a>`).join('')}</div>`+
    title(swatch(s)+esc(s.name)+(active?'':' <small>Archived</small>'),active?cmd('edit','pencil','Edit')+cmd('archive','archive','Archive'):admin?cmd('restore','archive-restore','Reactivate'):'')+
    `<div class="space-detail"><div>`+
    (org?block('Organizations & projects',cmd('child','building-2','New organization')+cmd('project','folder-kanban','New project'),children.map(spaceRow).join('')):'')+
    block('Tasks',cmd('task','plus','Add task')+cmd('assign','link-2','Assign tasks'),tasks.map(t=>`<div class="assigned-task">${check([t])}${active?btn('space:detach:'+t.id,'unlink','Unassign task','plain'):''}</div>`).join(''))+
    (admin?block('Recurring tasks',cmd('rule','plus','Add schedule'),rules.map(r=>`<a class="space-row" href="#rules">${icon('repeat-2')}<div>${esc(r.title)}<small>${esc(r.frequency)} / ${r.active?'Active':'Paused'}</small></div>${icon('chevron-right')}</a>`).join('')):'')+
    block('Calendar',cmd('event','plus','Add event')+cmd('remind','bell','Schedule message'),`<button class="plain more" data-action="space:calendar:${id}">${icon('calendar-days')}Open calendar</button>`)+
    '</div><div>'+block('Announcements',cmd('announce','megaphone','Post'),posts.filter(p=>p.kind==='announcement').map(post).join(''))+
    block('Resources',cmd('resource','plus','Add resource'),posts.filter(p=>p.kind!=='announcement').map(post).join(''))+'</div></div>';
}
function modal(label,fields,submit,save){
  const form=$('#editor');
  form.innerHTML=`<div class="heading"><h2>${esc(label)}</h2>${btn('close','x','Close','plain')}</div>${fields}<button class="primary">${submit}</button><p role="alert" hidden></p>`;
  form.onsubmit=async e=>{
    e.preventDefault();
    const b=form.querySelector('.primary'),error=form.querySelector('[role=alert]');
    b.disabled=true;busy++;
    try{
      const result=await save(Object.fromEntries(new FormData(form)),form);
      $('dialog').close();
      if(result)location.hash=result;
      if(data)await refresh();
    }catch(e){if(error.isConnected){error.textContent=e.message;error.hidden=false;}else toast(e.message);}
    finally{busy--;b.disabled=false;}
  };
  $('dialog').showModal();
  form.querySelector('input,textarea,select')?.focus();
  return form;
}
function spaceEditor(kind,s,parent){
  const project=kind==='project',color=s?.color||(project?'#2274b8':'#16825c');
  const form=modal((s?'Edit ':'New ')+kind,
    field('Name','name','text',s?.name||'','required maxlength="120"')+
    `<label>${project?'Owned by':'Parent organization'}<select name="parent"><option value="0">${project?'Personal':'No parent'}</option>
    ${spaceOptions(s?.parent||parent,true,s?.id)}</select></label>
    <div class="color-fields"><label>Color<input type="color" value="${color}" name="picker"></label>${field('Hex','color','text',color,'required pattern="#[a-fA-F0-9]{6}" maxlength="7"')}</div>`,
    'Save '+kind,async p=>{
      const r=await api('spaces',{action:'save',kind,id:s?.id,name:p.name,color:p.color,parent:+p.parent});
      if(!project)for(const ancestor of lineage(+p.parent))foldedOrgs.active.delete(ancestor.id);
      showArchived=false;spaceQuery='';
      return '#'+kind+'s/'+r.id;
    });
  const f=form.elements;
  f.picker.oninput=()=>f.color.value=f.picker.value;
  f.color.oninput=()=>{if(f.color.validity.valid)f.picker.value=f.color.value;};
}
function postEditor(id,announcement,p){
  modal(p?'Edit '+p.kind:announcement?'Post announcement':'Add resource',announcement?
    `<label>Announcement<textarea name="title" rows="5" required maxlength="2000">${esc(p?.title||'')}</textarea></label>`:
    choices('Type','kind',['document','link'],p?.kind)+field('Title','title','text',p?.title||'','required maxlength="180"')+
    field('URL','url','url',p?.url||'','required maxlength="2048" placeholder="https://"'),
    announcement?'Post announcement':'Save resource',async input=>{
      await api('spaces',{...input,action:'post',id:p?.id,space_id:id,kind:announcement?'announcement':input.kind});
    });
}
async function spaceAction(action){
  const [,command,key]=action.split(':'),id=Number(key),s=spaceMap.get(id);
  try{
    if(command==='status'){showArchived=!!id;foldedOrgs.search.clear();return render();}
    if(command==='branch'||command==='branches')return toggleOrganizations(command==='branch'?id:null);
    if(command==='new')return spaceEditor(key);
    if(command==='edit')return spaceEditor(s.kind,s);
    if(command==='child'||command==='project')return spaceEditor(command==='project'?'project':'organization',null,id);
    if(command==='task')return openEditor(false,'Add task','tasks',id);
    if(command==='rule')return openEditor(false,'Add schedule','rules',id);
    if(command==='remind')return openEditor(false,'Schedule message','reminders',id);
    if(command==='calendar'){calendarMode='month';calendarFilter='all';calScope=key;calendarDay=data.today;location.hash='#calendar';return;}
    if(command==='event'){calendarDay=data.today;return eventEditor(null,id);}
    if(command==='assign'){
      const list=visible().filter(t=>t.space_id!==id);
      if(!list.length)return toast('No other visible tasks to assign.');
      return modal('Assign tasks',`<div class="assign-list">${list.map(t=>`<label class="pick"><input type="checkbox" name="tasks" value="${t.id}"><span>${esc(t.title)}<small>${esc(t.category)} ${spaceTag(t.space_id)}</small></span></label>`).join('')}</div>`,'Assign selected',
        async (_,form)=>{await api('tasks/assign',{space_id:id,ids:new FormData(form).getAll('tasks').map(Number)});});
    }
    if(command==='announce'||command==='resource')return postEditor(id,command==='announce');
    if(command==='post'){
      const p=data.posts.find(x=>x.id===id);
      return postEditor(p.space_id,p.kind==='announcement',p);
    }
    if(command==='detach')await api('tasks/assign',{ids:[id],space_id:0});
    else{
      if(command==='archive'&&!confirm('Archive '+s.name+'? Existing schedules and child items stay active. Only Admin can reactivate it.'))return;
      if(command==='remove'&&!confirm('Remove this entry?'))return;
      await api('spaces',{action:command,id});
    }
    await refresh();
  }catch(e){toast(e.message);}
}
document.addEventListener('input',e=>{
  if(e.target.id!=='space-search')return;
  spaceQuery=e.target.value;
  foldedOrgs.search.clear();
  const cursor=e.target.selectionStart;render();
  $('#space-search').focus();$('#space-search').setSelectionRange(cursor,cursor);
});
async function accountAction(action){
  document.body.classList.remove('expanded');
  await writes;
  const admin=data.role==='admin';
  if((action==='switch'&&!data.linked)||action==='link-account'){
    if(admin&&!data.user_configured){location.hash='#settings';return toast('Set up the User account first.');}
    const target=admin?data.user_username:'admin';
    return modal('Switch to '+(admin?data.user_name:'Admin'),
      field('Username','username','text',target,'readonly autocomplete="username"')+
      field('Password','password','password','','required autocomplete="current-password"')+
      (admin?`<label class="pick"><input name="link" type="checkbox" ${action==='link-account'?'checked':''}>Link accounts on this browser</label>
      <p class="update-note">Anyone using this linked session can switch back to Admin without a password.</p>`:''),
      'Switch account',async p=>{
        if(p.link)await api('accounts',{action:'link',password:p.password});
        else await api('login',{username:target,password:p.password});
        resetWorkspace();
      }).elements.password.focus();
  }
  if(action==='unlink'&&!confirm('Unlink this browser and stay signed in to your current account?'))return;
  try{
    await api('accounts',{action});
    if(action==='switch')resetWorkspace();
    await refresh();
  }catch(e){toast(e.message);}
}
function resetWorkspace(){
  signedOut();
  history.replaceState(null,'','#today');
  location.reload();
}
