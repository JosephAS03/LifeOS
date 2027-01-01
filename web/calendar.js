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
function dayItems(){
  const days=new Map(),month=calendarDay.slice(0,7);
  const first=dayDate(month+'-01');
  const end=new Date(first);end.setUTCMonth(end.getUTCMonth()+1);
  for(const [index,t] of data.calendar.items.entries()){
    if(calendarFilter!=='all'&&t.kind!==calendarFilter)continue;
    if(t.expires!=null&&t.expires<=now())continue;
    const start=eventTime(t.due).slice(0,10),last=t.finish?eventTime(t.finish-1).slice(0,10):start;
    const day=start<month+'-01'?new Date(first):dayDate(start);
    for(;day<end && day.toISOString().slice(0,10)<=last;day.setUTCDate(day.getUTCDate()+1)){
      const key=day.toISOString().slice(0,10);
      if(!days.has(key))days.set(key,[]);
      days.get(key).push({...t,index});
    }
  }
  return days;
}
function calendarView(){
  const month=calendarDay.slice(0,7),first=dayDate(month+'-01'),days=dayItems();
  const calendarTitle=dayLabel(calendarDay,{month:'long',year:'numeric'});
  const filters=Object.entries({all:'All',event:'Events',...(data.google_connected?{google:'Google'}:{}),task:'Tasks',reminder:'Reminders'});
  const cells=Array.from({length:first.getUTCDay()},()=>'<div class="off"></div>');
  for(let date=new Date(first);date.getUTCMonth()===first.getUTCMonth();date.setUTCDate(date.getUTCDate()+1)){
    const day=date.toISOString().slice(0,10),rows=days.get(day)||[];
    const kinds=[...new Set(rows.map(r=>'type-'+r.kind))];
    cells.push(`<button data-date="${day}" aria-label="${dayLabel(day,{month:'long',day:'numeric'})}, ${rows.length} items"
        aria-pressed="${day===calendarDay}" class="day ${day===data.today?'today':''}">
        <b>${date.getUTCDate()}</b><span class="dots">${kinds.map(k=>'<i class="'+k+'"></i>').join('')}</span>
        ${rows.slice(0,2).map(r=>`<span class="entry type-${r.kind}">${esc(r.title)}</span>`).join('')}
        ${rows.length>2?'<small>+'+(rows.length-2)+' more</small>':''}</button>`);
  }
  while(cells.length%7)cells.push('<div class="off"></div>');
  return title('Calendar',btn('cal-refresh','refresh-cw','Refresh calendar','plain')+btn('cal-new','plus','Add event','primary'))+
    `<div class="month-head"><div class="actions">${btn('cal-prev','chevron-right','Previous month','plain')}
       <h2>${calendarTitle}</h2>${btn('cal-next','chevron-right','Next month','plain')}</div>
       ${btn('cal-today','calendar-days','Today')}</div>
     <div class="filters">${filters.map(([k,label])=>`<button data-kind="${k}" aria-pressed="${calendarFilter===k}">
       ${k==='all'?'':'<i class="type-'+k+'"></i>'}${label}</button>`).join('')}</div>
     ${data.calendar.warning?'<p role="alert">'+esc(data.calendar.warning)+'</p>':''}
     <div class="calendar-body">
       <div class="month-grid">${['Sun','Mon','Tue','Wed','Thu','Fri','Sat'].map(day=>'<strong>'+day+'</strong>').join('')}${cells.join('')}</div>
       <section class="agenda"><h2>${dayLabel(calendarDay,{weekday:'long',month:'short',day:'numeric'})}</h2><small>${esc(data.zone)}</small>
         ${(days.get(calendarDay)||[]).map(agendaItem).join('')||empty('calendar-days','Nothing scheduled')}
       </section>
     </div>`;
}
function agendaItem(item){
  const clock=ts=>stamp(ts,{timeZone:data.zone,hour:'numeric',minute:'2-digit'});
  const start=eventTime(item.due).slice(0,10);
  const finish=item.finish&&eventTime(item.finish).slice(0,10);
  const time=item.all_day?'All day':(start<calendarDay?'Ongoing':clock(item.due))+
    (finish?' to '+(finish===calendarDay?clock(item.finish):dayLabel(finish,{month:'short',day:'numeric'})+' '+clock(item.finish)):'');
  const edit=['google','event'].includes(item.kind)&&!item.readonly;
  const task=item.kind==='task'&&data.tasks.find(t=>t.id===item.id&&isVisible(t));
  return `<div class="agenda-item"><i class="type-${item.kind}"></i><div>
    <small>${itemTypes[item.kind]} ${item.category?' / '+esc(item.category):''}</small>
    <strong>${esc(item.title)}</strong><time>${esc(time)}</time>
    ${item.location?'<small>'+esc(item.location)+'</small>':''}</div>
    ${edit?btn('cal-edit:'+item.index,'pencil','Edit event','plain'):task?
      `<button class="plain ${task.completed?'positive':''}" data-check="${task.id}" role="checkbox"
       aria-label="${esc(task.title)}" aria-checked="${!!task.completed}">${icon(task.completed?'circle-check':'circle-dashed')}</button>`:''}</div>`;
}
async function calendarAction(action){
  if(action==='cal-new')return eventEditor();
  if(action.startsWith('cal-edit:'))return eventEditor(data.calendar.items[Number(action.split(':')[1])]);
  if(action==='cal-today')calendarDay=data.today;
  if(action==='cal-prev'||action==='cal-next'){
    const d=dayDate(calendarDay.slice(0,7)+'-01');
    d.setUTCMonth(d.getUTCMonth()+(action==='cal-next'?1:-1));
    if(d.getUTCFullYear()<1970||d.getUTCFullYear()>2999)return;
    calendarDay=d.toISOString().slice(0,10);
  }
  try{await refresh();}catch(e){toast(e.message);}
}
function eventEditor(item){
  const form=$('#editor'),all=!!item?.all_day;
  const when=(key,hour)=>item?eventTime(item[key]-(all&&key==='finish'?1:0)).slice(0,all?10:16):calendarDay+'T'+hour;
  const destination=item?item.kind:'event';
  form.innerHTML=`<div class="heading"><h2>${item?'Edit':'Add'} event</h2>${btn('close','x','Close','plain')}</div>
    ${field('Title','title','text',item?.title||'','required maxlength="240"')}
    ${data.google_connected&&!item?'<label>Calendar<select name="destination"><option value="event">LifeOS</option><option value="google">Google Calendar</option></select></label>':'<p class="event-source">'+itemTypes[destination]+' calendar</p>'}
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
    if(item){input.id=item.id;input.etag=item.etag;}
    save.disabled=true;err.hidden=true;
    try{
      if(remove)await api('calendar/remove',{id:Number(item.id)});
      else await api('calendar/'+(google?'google':'save'),input);
      if(!remove)calendarDay=input.start.slice(0,10);
      calendarFilter='all';$('dialog').close();await refresh();
    }catch(e){if(err.isConnected){err.textContent=e.message;err.hidden=false;}else toast(e.message);}
    finally{save.disabled=false;}
  };
  form.onsubmit=e=>{e.preventDefault();submit(false);};
  if($('#remove-event'))$('#remove-event').onclick=()=>{if(confirm('Delete this LifeOS event?'))submit(true);};
  $('dialog').showModal();fields.title.focus();
}
