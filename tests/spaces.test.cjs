const test = require('node:test');
const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const vm = require('node:vm');

function org(id, name, parent = null, archived = false) {
  return {kind:'organization', id, name, parent, archived, color:'#123456'};
}

function view(spaces = [
  org(3, 'Design', 2),
  org(4, 'Events', 1),
  org(2, 'Former office', 1, true),
  {...org(5, 'Launch', 1), kind:'project'},
  org(6, 'Library'),
  org(1, 'Studio')
]) {
  const ctx = vm.createContext({
    document:{addEventListener(){}}, location:{hash:'#organizations'},
    data:{spaces}, page:'organizations', pages:{organizations:['Organizations']},
    btn:action=>action, empty:(_,message)=>message, title:()=>'', esc:String, icon:()=>''
  });
  vm.runInContext(readFileSync(require.resolve('../web/spaces.js'), 'utf8'), ctx);
  vm.runInContext('spaceMap=new Map(data.spaces.map(s=>[s.id,s]))', ctx);
  return (setup='')=>vm.runInContext(setup+';spacesView()',ctx);
}

test('organizations group under their parents in sibling order, excluding projects', () => {
  const html = view()();
  assert.deepEqual([...html.matchAll(/<strong>([^<]*)<\/strong>/g)].map(m=>m[1]),
    ['Library','Studio','Events','Former office','Design']);
  assert.match(html, /4 organizations/);
  assert.match(html, /Former office<\/strong><small>Archived/);
  assert.doesNotMatch(html, /space:child:2/);
  assert.match(html, /aria-controls="org-2"/);
});

test('search and archive reveal parent paths without losing collapsed branches', () => {
  const render = view();
  assert.match(render('foldedOrgs.active.add(1)'), /id="org-1" hidden/);
  const search = render('spaceQuery="DESIGN"');
  assert.match(search, /1 organization</);
  assert.match(search, /Studio[\s\S]*Former office[\s\S]*Design/);
  assert.doesNotMatch(search, / hidden|Events|Library/);
  assert.match(render('spaceQuery="unmatched"'), /No matches/);
  const archive = render('spaceQuery="";showArchived=true');
  assert.match(archive, /Studio[\s\S]*Former office/);
  assert.doesNotMatch(archive, / hidden|Design|Events|Library/);
  assert.match(render('showArchived=false'), /id="org-1" hidden/);
});

test('deep branches render without recursive calls or duplicate ancestors', () => {
  const rows = Array.from({length:5000}, (_,i)=>org(i+1,'Office '+(i+1),i||null));
  const html = view(rows)('spaceQuery="Office 5000"');
  assert.equal(html.match(/<li>/g).length, rows.length);
  assert.equal(html.match(/<\/li>/g).length, rows.length);
});
