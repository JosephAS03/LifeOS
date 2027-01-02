'use strict';

let calendarDay='', calendarFilter='all';
const dayDate = day => new Date(day+'T12:00:00Z');
const dayLabel = (day,fmt) => dayDate(day).toLocaleDateString('en-US',{...fmt,timeZone:'UTC'});
const itemTypes = {event:'LifeOS',google:'Google',task:'Task',reminder:'Reminder'};
function eventTime(ts){
  const parts=new Intl.DateTimeFormat('en-US',{timeZone:data.zone,month:'2-digit',year:'numeric',day:'2-digit',
    hour:'2-digit',minute:'2-digit',hourCycle:'h23'}).formatToParts(new Date(ts*1000));
  const p=Object.fromEntries(parts.map(({type,value})=>[type,value]));
  return p.year+'-'+p.month+'-'+p.day+'T'+p.hour+':'+p.minute;
}
let calendarMode='day',summaryPeriod='month',calScope='',customRange=null;
const dateKey=d=>d.toISOString().slice(0,10);
function shiftDay(day,n){
  const d=dayDate(day);d.setUTCDate(d.getUTCDate()+n);return dateKey(d);
}
function julian(day){
  return day.slice(2,4)+String(1+Math.round((dayDate(day)-dayDate(day.slice(0,4)+'-01-01'))/86400000)).padStart(3,'0');
}
function calendarBounds(){
  const mode=calendarMode==='summary'?summaryPeriod:calendarMode;
  if(mode==='custom')return customRange||{from:calendarDay,to:calendarDay};
  if(mode==='day')return {from:calendarDay,to:calendarDay};
  if(mode==='week'){
    const from=shiftDay(calendarDay,-dayDate(calendarDay).getUTCDay());
    return {from,to:shiftDay(from,6)};
  }
  const d=dayDate(calendarDay.slice(0,7)+'-01'),months=mode==='quarter'?3:mode==='year'?12:1;
  d.setUTCMonth(Math.floor(d.getUTCMonth()/months)*months);
  const from=dateKey(d);
  d.setUTCMonth(d.getUTCMonth()+months);d.setUTCDate(0);
  return {from,to:dateKey(d)};
}
function calendarHeading(){
  const {from,to}=calendarBounds(),mode=calendarMode==='summary'?summaryPeriod:calendarMode;
  if(mode==='day')return dayLabel(calendarDay,{month:'short',day:'numeric',year:'numeric'})+' / '+julian(calendarDay);
  if(mode==='month')return dayLabel(from,{month:'long',year:'numeric'});
  if(mode==='quarter')return 'Q'+(Math.floor(dayDate(from).getUTCMonth()/3)+1)+' '+from.slice(0,4);
  if(mode==='year')return from.slice(0,4);
  return dayLabel(from,{month:'short',day:'numeric',year:from.slice(0,4)===to.slice(0,4)?undefined:'numeric'})+' to '+dayLabel(to,{month:'short',day:'numeric',year:'numeric'});
}
function calMatches(id){
  return !calScope||(calScope==='none'?!id:lineage(id).some(s=>s.id===Number(calScope)));
}
function dayItems(){
  const days=new Map(),{from,to}=calendarBounds();
  for(const [index,t] of (data.calendar.items||[]).entries()){
    if(calendarFilter!=='all'&&t.kind!==calendarFilter||!calMatches(t.space_id))continue;
    if(t.expires!=null&&t.expires<=now())continue;
    const start=eventTime(t.due).slice(0,10),last=t.finish?eventTime(t.finish-1).slice(0,10):start;
    for(let key=start<from?from:start;key<=to&&key<=last;key=shiftDay(key,1)){
      if(!days.has(key))days.set(key,[]);
      days.get(key).push({...t,index});
    }
  }
  return days;
}
function segments(action,options,current){
  return `<div class="segments">${Object.entries(options).map(([key,name])=>`<button data-action="cal-${action}:${key}" aria-pressed="${current===key}">${name}</button>`).join('')}</div>`;
}
function calendarView(){
  const summary=calendarMode==='summary',custom=summary&&summaryPeriod==='custom';
  const filters=Object.entries({all:'All',event:'Events',...(data.google_connected?{google:'Google'}:{}),task:'Tasks',reminder:'Reminders'});
  const scope=`<select id="cal-scope" aria-label="Filter by project or organization"><option value="">All projects &amp; organizations</option><option value="none" ${calScope==='none'?'selected':''}>Unassigned</option>${spaceOptions(+calScope,false,0,true)}</select>`;
  const period=segments('period',{month:'Monthly',quarter:'Quarterly',year:'Yearly',custom:'Custom'},summaryPeriod);
  const {from,to}=calendarBounds();
  const nav=custom?`<form id="cal-custom">${field('From','from','date',from,'required min="1970-01-01" max="2999-12-31"')}${field('Through','to','date',to,'required min="1970-01-01" max="2999-12-31"')}<button>Apply</button></form>`:
    `<div class="actions">${btn('cal-prev','chevron-right','Previous period','plain')}<h2>${calendarHeading()}</h2>${btn('cal-next','chevron-right','Next period','plain')}</div>`;
  return title('Calendar',btn('cal-refresh','refresh-cw','Refresh calendar','plain')+btn('cal-new','plus','Add event','primary'))+
    `<div class="cal-bar">${segments('mode',{day:'Day',week:'Week',month:'Month',summary:'Summary'},calendarMode)}${summary?period:`<input aria-label="Jump to date" id="cal-date" type="date" value="${calendarDay}" min="1970-01-01" max="2999-12-31">`}</div>
    <div class="month-head">${nav}${custom?'':btn('cal-today','calendar-days','Today')}</div>
    <div class="cal-bar">${summary?'':`<div class="filters">${filters.map(([k,label])=>`<button data-kind="${k}" aria-pressed="${calendarFilter===k}">${k==='all'?'':'<i class="type-'+k+'"></i>'}${label}</button>`).join('')}</div>`}${scope}</div>
    ${data.calendar.warning?'<p role="alert">'+esc(data.calendar.warning)+'</p>':''}
    ${summary?calendarReport():calendarSchedule()}`;
}
function calendarSchedule(){
  if(calendarMode==='day'&&data.calendar.day!==calendarDay)return '<p role="status">Loading schedule...</p>';
  const days=dayItems(),{from,to}=calendarBounds(),rows=days.get(calendarDay)||[];
  const agenda=(day,entries,compact=false)=>`<section class="agenda">
    <h2>${dayLabel(day,{weekday:'long',month:'short',day:'numeric'})}<small>${julian(day)}</small></h2>
    <small>${esc(data.zone)} / ${entries.length} ${entries.length===1?'item':'items'}</small>
    ${entries.map(t=>agendaItem(t,day)).join('')||(compact?'<p class="muted">Nothing scheduled</p>':empty('calendar-days','Nothing scheduled'))}</section>`;
  if(calendarMode==='week')return '<div class="week-agenda">'+Array.from({length:7},(_,i)=>{
    const day=shiftDay(from,i);
    return `<div class="week-line"><button data-date="${day}" class="week-date ${day===data.today?'today':''}">${dayLabel(day,{weekday:'short',month:'short',day:'numeric'})}<small>${julian(day)}</small></button>
      <div>${(days.get(day)||[]).map(t=>agendaItem(t,day)).join('')||'<small>Nothing scheduled</small>'}</div></div>`;
  }).join('')+'</div>';
  if(calendarMode==='day'){
    const week=shiftDay(calendarDay,-dayDate(calendarDay).getUTCDay());
    return `<div class="week-strip">${Array.from({length:7},(_,i)=>{
      const key=shiftDay(week,i);
      return `<button data-date="${key}" aria-pressed="${key===calendarDay}" class="${key===data.today?'today':''}">${dayLabel(key,{weekday:'short'})}<strong>${dayDate(key).getUTCDate()}</strong><small>${julian(key)}</small></button>`;
    }).join('')}</div>${hourlyView(rows)}`;
  }
  const cells=Array.from({length:dayDate(from).getUTCDay()},()=>'<div class="off"></div>');
  for(let day=from;day<=to;day=shiftDay(day,1)){
    const entries=days.get(day)||[];
    const kinds=[...new Set(entries.map(r=>'type-'+r.kind))];
    cells.push(`<button data-date="${day}" aria-label="${dayLabel(day,{month:'long',day:'numeric'})}, ${julian(day)}, ${entries.length} items"
        aria-pressed="${day===calendarDay}" class="day ${day===data.today?'today':''}">
        <span class="date-pair"><b>${dayDate(day).getUTCDate()}</b><em>${julian(day)}</em></span><span class="dots">${kinds.map(k=>'<i class="'+k+'"></i>').join('')}</span>
        ${entries.slice(0,2).map(r=>`<span class="entry type-${r.kind}">${spaceMap.has(r.space_id)?swatch(spaceMap.get(r.space_id)):''}${esc(r.title)}</span>`).join('')}
        ${entries.length>2?'<small>+'+(entries.length-2)+' more</small>':''}</button>`);
  }
  while(cells.length%7)cells.push('<div class="off"></div>');
  return `<div class="calendar-body"><div class="month-grid">${['Sun','Mon','Tue','Wed','Thu','Fri','Sat'].map(day=>'<strong>'+day+'</strong>').join('')}${cells.join('')}</div>${agenda(calendarDay,rows)}</div>`;
}

// Use elapsed time from local midnight, including 23- and 25-hour days.
const hourPixels=76;
const clockLabel=ts=>new Date(ts*1000).toLocaleTimeString('en-US',{timeZone:data.zone,hour:'numeric',minute:'2-digit'});
let hourTimer,scrollToTime=null;
let activeDayLayout;
function hourSlots(bounds){
  const [start,end]=bounds,slots=[];
  for(let ts=start;ts<end;ts+=3600){
    const label=clockLabel(ts).replace(':00 ',' ');
    slots.push({ts,label});
  }
  for(const slot of slots){
    if(slots.some(other=>other!==slot&&other.label===slot.label)){
      for(const other of slots.filter(x=>x.label===slot.label)){
        const zone=new Intl.DateTimeFormat('en-US',{timeZone:data.zone,timeZoneName:'short'}).formatToParts(new Date(other.ts*1000)).find(p=>p.type==='timeZoneName');
        other.label+=' '+zone.value;
      }
    }
  }
  return slots;
}
// Partition intersecting intervals into columns. A separate group can reuse
// the entire timeline width once every event in the previous group ends.
function timedLayout(rows,[start,end]){
  const gridHeight=(end-start)/3600*hourPixels;
  const blocks=rows.filter(t=>!t.all_day&&t.due<end&&(t.finish||t.due+1)>start).map(item=>{
    const top=Math.min(gridHeight-28,Math.max(0,(item.due-start)/3600*hourPixels));
    const bottom=item.finish?(Math.min(item.finish,end)-start)/3600*hourPixels:top+28;
    return {item,top,bottom:Math.max(top+28,bottom)};
  }).sort((a,b)=>a.top-b.top||b.bottom-a.bottom);
  let lanes=[],last=0,group;
  for(const block of blocks){
    if(!group||last<=block.top){group={columns:0};lanes=[];}
    const free=lanes.findIndex(end=>end<=block.top);
    block.lane=free<0?lanes.length:free;
    lanes[block.lane]=block.bottom;
    group.columns=lanes.length;
    block.group=group;
    last=Math.max(last,block.bottom);
  }
  return blocks;
}
function scheduleBlock(item,compact=false){
  const space=spaceMap.get(item.space_id);
  const task=item.kind==='task'&&data.tasks.find(t=>t.id===item.id&&isVisible(t));
  const timed=!item.all_day;
  const time=timed?clockLabel(item.due)+(item.finish?' to '+clockLabel(item.finish):''):'All day';
  const info=[time,space?.name,item.location].filter(Boolean).join(' / ');
  const label=esc([itemTypes[item.kind],item.title,info].join(' / '));
  const action=task?`data-check="${task.id}" role="checkbox" aria-checked="${!!task.completed}"`:
    `data-action="cal-${item.finish&&!item.readonly?'edit':'detail'}:${item.index}"`;
  const symbol=task?(task.completed?'circle-check':'circle-dashed'):item.kind==='reminder'?'bell':item.kind==='task'?'repeat-2':'calendar-days';
  return `<button class="time-block type-${item.kind} ${compact?'compact':''}" ${action} aria-label="${label}" title="${label}" data-block="${item.index}">
    ${icon(symbol)}<span><strong>${esc(item.title)}</strong><small>${esc(info)}</small></span></button>`;
}
function hourlyView(rows){
  const bounds=data.calendar.bounds,slots=hourSlots(bounds);
  const all=rows.filter(t=>t.all_day);
  const blocks=timedLayout(rows,bounds);
  activeDayLayout={blocks,byIndex:new Map(rows.map(t=>[t.index,t]))};
  return `<section class="hourly">
    <div class="hour-top"><small>${esc(data.zone)}</small><span>${rows.length} ${rows.length===1?'item':'items'}</span>
    ${calendarDay===data.today?btn('cal-now','clock','Now'):''}</div>
    ${all.length?`<div class="all-day"><small>All day</small><div>${all.map(t=>scheduleBlock(t,true)).join('')}</div></div>`:''}
    <div class="hour-scroll" data-day="${calendarDay}" tabindex="0" aria-label="Hourly calendar">
      <div class="hour-grid">
        ${slots.map(({ts,label})=>`<div class="hour-row"><time>${esc(label)}</time><button class="hour-slot" data-action="cal-slot:${ts}" aria-label="Add event at ${esc(label)}" title="Add event at ${esc(label)}"></button></div>`).join('')}
        <div class="hour-lanes">${blocks.map(b=>scheduleBlock(b.item,b.bottom-b.top<52)).join('')}</div>
        <div class="now-marker" hidden></div>
      </div>
    </div></section>`;
}
function positionHours(previous){
  clearInterval(hourTimer);
  const pane=$('.hour-scroll');
  if(!pane){activeDayLayout=null;return;}
  const [start,end]=data.calendar.bounds;
  const grid=pane.querySelector('.hour-grid');
  grid.style.setProperty('--hour-height',hourPixels+'px');
  grid.style.height=(end-start)/3600*hourPixels+'px';
  const {blocks:layout,byIndex}=activeDayLayout;
  const columnCount=Math.max(1,...layout.map(b=>b.group.columns));
  grid.style.minWidth=(60+columnCount*84)+'px';
  for(const block of document.querySelectorAll('.time-block')){
    const space=spaceMap.get(byIndex.get(+block.dataset.block)?.space_id);
    if(space)block.style.setProperty('--accent',space.color);
  }
  for(const [i,el] of [...grid.querySelectorAll('.time-block')].entries()){
    const b=layout[i];
    if(!b)continue;
    el.style.top=b.top+'px';
    el.style.height=(b.bottom-b.top-2)+'px';
    el.style.left=(100*b.lane/b.group.columns)+'%';
    el.style.width='calc('+(100/b.group.columns)+'% - 4px)';
  }
  const marker=grid.querySelector('.now-marker');
  function mark(){
    const current=now();
    marker.hidden=current<start||current>=end;
    if(!marker.hidden)marker.style.top=(current-start)/3600*hourPixels+'px';
  }
  mark();hourTimer=setInterval(mark,30000);
  if(previous?.day===calendarDay&&scrollToTime==null){
    pane.scrollTop=previous.top;pane.scrollLeft=previous.left;
  }else{
    const initial=scrollToTime??(layout.length?start+layout[0].top/hourPixels*3600:calendarDay===data.today?now():start+9*3600);
    pane.scrollTop=Math.max(0,(initial-start)/3600*hourPixels-hourPixels);
  }
  scrollToTime=null;
}
function calendarDetail(item){
  const form=$('#editor');
  form.innerHTML=`<div class="heading"><h2>${itemTypes[item.kind]}</h2>${btn('close','x','Close','plain')}</div>
    <div class="time-detail"><strong>${esc(item.title)}</strong>
    <time>${esc(stamp(item.due,{timeZone:data.zone,dateStyle:'medium',timeStyle:'short'}))}</time>
    ${item.location?'<p>'+esc(item.location)+'</p>':''}${spaceTag(item.space_id)}${item.category?'<small>'+esc(item.category)+'</small>':''}</div>`;
  form.onsubmit=e=>e.preventDefault();$('dialog').showModal();
}

function calendarReport(){
  const projects=new Map(),orgs=new Map(),all=new Map();
  function add(map,id,row){
    const total=map.get(id)||{events:0,seconds:0,all_day:0,tasks:0,done:0,planned:0,reminders:0};
    for(const key in total)total[key]+=row[key];
    map.set(id,total);
  }
  for(const row of data.calendar.rows||[]){
    if(!calMatches(row.space_id))continue;
    add(all,0,row);
    const chain=lineage(row.space_id);
    const project=chain[0]?.kind==='project'?chain.shift():null;
    add(projects,project?.id||0,row);
    if(!chain.length)add(orgs,0,row);
    for(const org of chain)add(orgs,org.id,row);
  }
  if(!all.size)return empty('chart-no-axes-column','No activity in this range');
  const hours=s=>(s/3600).toLocaleString('en-US',{maximumFractionDigits:2})+' h';
  const total=all.get(0);
  function report(title,groups,none){
    const ordered=[...groups].sort(([a,x],[b,y])=>y.events-x.events||y.seconds-x.seconds||a-b);
    return `<section class="report"><h2>${title}</h2><div class="scroll"><table><thead><tr>
    ${['Name','Events','All-day','Timed hours','Tasks done','Planned tasks','Reminders'].map(k=>'<th>'+k+'</th>').join('')}</tr></thead><tbody>
    ${ordered.map(([id,t])=>`<tr><td>${id?`<a href="${spaceLink(spaceMap.get(id))}">${spaceTag(id)}${spaceMap.get(id).archived?' (archived)':''}</a>`:none}</td>
    <td>${t.events}</td><td>${t.all_day}</td><td>${hours(t.seconds)}</td><td>${t.done} / ${t.tasks}</td><td>${t.planned}</td><td>${t.reminders}</td></tr>`).join('')}</tbody></table></div></section>`;
  }
  return `<div class="report-totals">${[['Events',total.events],['All-day',total.all_day],['Timed hours',hours(total.seconds)],['Tasks done',total.done+' / '+total.tasks],['Planned tasks',total.planned],['Reminders',total.reminders]].map(([k,v])=>`<div><small>${k}</small><strong>${v}</strong></div>`).join('')}</div>`+
    report('Projects',projects,'No project')+report('Organizations including descendants',orgs,'No organization');
}
async function selectCalendarDay(key){
  if(!key||key<'1970-01-01'||key>'2999-12-31')return;
  const month=calendarDay.slice(0,7);calendarDay=key;
  if(calendarMode==='month'&&key.startsWith(month))return render();
  if(calendarMode==='week')calendarMode='day';
  return calendarAction('cal-refresh');
}
document.addEventListener('change',e=>{
  if(e.target.id==='cal-date')selectCalendarDay(e.target.value);
  if(e.target.id==='cal-scope'){calScope=e.target.value;render();}
});
document.addEventListener('submit',e=>{
  if(e.target.id!=='cal-custom')return;
  e.preventDefault();
  const range=Object.fromEntries(new FormData(e.target));
  if(range.from>range.to||dayDate(range.to)-dayDate(range.from)>=3660*86400000)return toast('Choose a valid range of up to ten years.');
  customRange=range;calendarDay=range.from;calendarAction('cal-refresh');
});

function agendaItem(item,day){
  const clock=ts=>stamp(ts,{timeZone:data.zone,hour:'numeric',minute:'2-digit'});
  const start=eventTime(item.due).slice(0,10);
  const finish=item.finish&&eventTime(item.finish).slice(0,10);
  const time=item.all_day?'All day':(start<day?'Ongoing':clock(item.due))+
    (finish?' to '+(finish===day?clock(item.finish):dayLabel(finish,{month:'short',day:'numeric'})+' '+clock(item.finish)):'');
  const edit=['google','event'].includes(item.kind)&&!item.readonly;
  const task=item.kind==='task'&&data.tasks.find(t=>t.id===item.id&&isVisible(t));
  return `<div class="agenda-item"><i class="type-${item.kind}"></i><div>
    <small>${itemTypes[item.kind]} ${item.category?' / '+esc(item.category):''}</small>
    <strong>${esc(item.title)}</strong><time>${esc(time)}</time>${spaceTag(item.space_id)}
    ${item.location?'<small>'+esc(item.location)+'</small>':''}</div>
    ${edit?btn('cal-edit:'+item.index,'pencil','Edit event','plain'):task?
      `<button class="plain ${task.completed?'positive':''}" data-check="${task.id}" role="checkbox"
       aria-label="${esc(task.title)}" aria-checked="${!!task.completed}">${icon(task.completed?'circle-check':'circle-dashed')}</button>`:''}</div>`;
}
async function calendarAction(action){
  if(action==='cal-now'){scrollToTime=now();return render();}
  if(action.startsWith('cal-slot:'))return eventEditor(null,Number(calScope)||null,Number(action.split(':')[1]));
  if(action.startsWith('cal-detail:'))return calendarDetail(data.calendar.items[Number(action.split(':')[1])]);
  if(action==='cal-new')return eventEditor(null,Number(calScope)||null);
  if(action.startsWith('cal-edit:'))return eventEditor(data.calendar.items[Number(action.split(':')[1])]);
  if(action.startsWith('cal-mode:'))calendarMode=action.split(':')[1];
  if(action.startsWith('cal-period:')){
    summaryPeriod=action.split(':')[1];
    if(summaryPeriod==='custom')customRange||={from:calendarDay.slice(0,7)+'-01',to:calendarDay};
  }
  if(action==='cal-today'){calendarDay=data.today;if(calendarMode==='day')scrollToTime=now();}
  if(action==='cal-prev'||action==='cal-next'){
    const dir=action==='cal-next'?1:-1,mode=calendarMode==='summary'?summaryPeriod:calendarMode;
    const d=dayDate(calendarBounds().from);
    if(mode==='day'||mode==='week')d.setUTCDate(d.getUTCDate()+dir*(mode==='week'?7:1));
    else d.setUTCMonth(d.getUTCMonth()+dir*(mode==='quarter'?3:mode==='year'?12:1));
    if(d.getUTCFullYear()<1970||d.getUTCFullYear()>2999)return;
    calendarDay=dateKey(d);
  }
  try{await refresh();}catch(e){toast(e.message);}
}
function eventEditor(item,spaceId,slot){
  const form=$('#editor'),all=!!item?.all_day;
  const when=(key,hour)=>item?eventTime(item[key]-(all&&key==='finish'?1:0)).slice(0,all?10:16):
    slot!=null?eventTime(slot+(key==='finish'?3600:0)):calendarDay+'T'+hour;
  const destination=item?item.kind:'event';
  form.innerHTML=`<div class="heading"><h2>${item?'Edit':'Add'} event</h2>${btn('close','x','Close','plain')}</div>
    ${field('Title','title','text',item?.title||'','required maxlength="240"')}
    ${data.google_connected&&!item?'<label>Calendar<select name="destination"><option value="event">LifeOS</option><option value="google">Google Calendar</option></select></label>':'<p class="event-source">'+itemTypes[destination]+' calendar</p>'}
    ${assignmentField(item?.space_id||spaceId)}
    <label class="pick"><input type="checkbox" name="all_day" ${all?'checked':''}>All day</label>
    <p class="event-source">${esc(data.zone)}</p>
    ${field('Starts','start',all?'date':'datetime-local',when('due','09:00'),'required')}
    ${field('Ends','finish',all?'date':'datetime-local',when('finish','10:00'),'required')}
    ${field('Location','location','text',item?.location||'','maxlength="300"')}
    <div class="actions">${item&&destination==='event'?'<button type="button" class="danger" id="remove-event">Delete event</button>':''}
    <button class="primary">${destination==='google'?'Save to Google':'Save event'}</button></div><p role="alert" hidden></p>`;
  const fields=form.elements,save=form.querySelector('.primary'),err=form.querySelector('[role=alert]');
  if(fields.destination)fields.destination.onchange=()=>save.textContent=fields.destination.value==='google'?'Save to Google':'Save event';
  fields.all_day.onchange=()=>{
    if(fields.all_day.checked&&fields.finish.value.endsWith('T00:00')&&fields.finish.value>fields.start.value){
      fields.finish.value=shiftDay(fields.finish.value.slice(0,10),-1)+'T00:00';
    }
    for(const [key,time] of [['start','09:00'],['finish','10:00']]){
      const field=fields[key],date=field.value.slice(0,10);
      field.type=fields.all_day.checked?'date':'datetime-local';
      field.value=date+(fields.all_day.checked?'':'T'+time);
    }
  };
  const submit=async remove=>{
    const input=Object.fromEntries(new FormData(form));
    const google=(input.destination||destination)==='google';
    input.all_day=fields.all_day.checked;
    if(!input.all_day){
      if(slot!=null){input.start_at=slot;input.finish_at=slot+3600;}
      if(item){input.start_at=item.due;input.finish_at=item.finish;}
    }
    if(input.space_id && (item||input.space_id!=='0'))input.space_id=Number(input.space_id);else delete input.space_id;
    if(item){input.id=item.id;input.etag=item.etag;}
    save.disabled=true;err.hidden=true;
    try{
      if(remove)await api('calendar/remove',{id:Number(item.id)});
      else await api('calendar/'+(google?'google':'save'),input);
      if(!remove)calendarDay=input.start.slice(0,10);
      if(!remove&&slot!=null&&input.start===eventTime(slot))scrollToTime=slot;
      if(!remove&&!calMatches(input.space_id??item?.space_id))calScope='';
      calendarFilter='all';$('dialog').close();
      if(page!=='calendar'){calendarMode='day';calScope='';location.hash='#calendar';}
      else await refresh();
    }catch(e){if(err.isConnected){err.textContent=e.message;err.hidden=false;}else toast(e.message);}
    finally{save.disabled=false;}
  };
  form.onsubmit=e=>{e.preventDefault();submit(false);};
  if($('#remove-event'))$('#remove-event').onclick=()=>{if(confirm('Delete this LifeOS event?'))submit(true);};
  $('dialog').showModal();fields.title.focus();
}
