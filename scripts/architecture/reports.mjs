// Build standalone documentation from bounded metadata. No source code or raw expressions.
import fs from 'node:fs';
import {gzipSync} from 'node:zlib';
import {execFileSync} from 'node:child_process';
const dir='scripts/architecture/';
const read=name=>JSON.parse(fs.readFileSync(dir+'review/'+name+'.json','utf8'));
const revision=execFileSync('git',['rev-parse','HEAD'],{encoding:'utf8'}).trim();
const schema=read('schema'),php=read('php');
const docs={};
const encode=data=>gzipSync(data).toString('base64');
const esc=text=>String(text).replaceAll('&','&amp;').replaceAll('<','&lt;').replaceAll('>','&gt;');
const style=`
*{box-sizing:border-box}body{margin:0;background:#f3f7fa;color:#19354a;font:15px/1.5 system-ui,sans-serif}
header{padding:22px 4%;background:#103448;color:white;border-top:4px solid #21b6a3}
h1{margin:.25rem 0;font-size:clamp(24px,3vw,34px);letter-spacing:-.04em}
header p{margin:0;color:#d0e6ef}header small{font:600 12px system-ui;letter-spacing:.09em;color:#84e4d5}
main{max-width:1450px;margin:auto;padding:20px 4% 48px}
h2,h3{margin:0 0 10px;overflow-wrap:anywhere}h2{font-size:21px;letter-spacing:-.02em}
h3{font-size:16px}p{margin:6px 0 14px}section,article,details{background:white;padding:18px;border:1px solid #cedce6;border-radius:12px;min-width:0;margin-bottom:14px}
a,button{color:#00695e;font-weight:600;overflow-wrap:anywhere}button,select,input{border:1px solid #b4cbd4;border-radius:7px;padding:9px;background:white;font:inherit;max-width:100%}button,summary{cursor:pointer}
g[data-name]{cursor:pointer}g[data-name]:hover,g[data-name]:focus{filter:brightness(.9)}button:hover,button[aria-current]{background:#dff3ef;border-color:#0b8278}button:focus-visible,a:focus-visible{outline:3px solid #268bdb}
.cols{display:grid;grid-template-columns:minmax(210px,24%) minmax(0,1fr);gap:18px}
aside input,aside select,aside button{display:block;text-align:left;width:100%;margin:0 0 5px;font-size:13px}
#list{max-height:65vh;overflow:auto;padding:2px}
.graph{display:grid;gap:12px;grid-template-columns:repeat(2,minmax(0,1fr))}
.graph button{width:100%;text-align:left;font-size:13px;margin:4px 0}
.graph b{display:block;font-size:14px}small,summary{color:#48657a}summary{font-weight:650}
.tag{display:inline-block;background:#def3ef;color:#075f58;border-radius:5px;font:600 12px system-ui;padding:4px 8px;margin-bottom:9px}
table{border-collapse:collapse;width:100%;font-size:14px;text-align:left}th,td{padding:7px 10px;border-bottom:1px solid #e3ebef;overflow-wrap:anywhere}th{background:#edf4f8}
code{overflow-wrap:anywhere}li{margin:6px 0}details{overflow:auto}details[open] summary{margin-bottom:10px}
.rel{display:grid;grid-template-columns:minmax(0,1fr) 44px minmax(0,1fr);align-items:center;gap:4px;margin:10px 0}
.rel button{font-size:13px;text-align:left}.rel span{text-align:center;color:#0a7165;font-size:25px}
@media(max-width:760px){.cols,.graph{grid-template-columns:1fr}#list{max-height:160px}section,article,details{padding:12px}th,td{padding:5px}main{padding:12px}}
`;
function report(key,title,summary,body,data,app){
 const html='<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>'+esc(title)+'</title><style>'+style+'</style><header><small>DENTATRAK &nbsp; / &nbsp; '+revision.slice(0,10)+'</small><h1>'+esc(title)+'</h1><p>'+esc(summary)+'</p></header><main>'+body+'</main>'+(app?'<script>('+app.toString()+')('+JSON.stringify(data).replaceAll('<','\\u003c')+')</script>':'')+'</html>';
 docs[key]={title,summary,data:encode(html),json:encode(JSON.stringify(data,null,2))};
}
const groups=[
 ['Cases and labs',/^case/],['Integration and scans',/^(integration|scanner|medit|dscore)/],
 ['Accounts and practices',/^(practice|user|gmail|agreement|team)/],['Billing',/^(billing|subscriptions|stripe)/],
 ['Authentication',/^(login|mcp|password|php_|session|two_factor|remember|email_verification|rate_limit)/],
 ['Marketing',/^marketing/],['Surveys',/^survey/],['Operations',/.*/]];
schema.groups=Object.fromEntries(Object.keys(schema.tables).map(t=>[t,groups.find(([,pattern])=>pattern.test(t))[0]]));
const columns=Object.values(schema.tables).flat().length;
const fkCount=new Set(schema.relations.map(row=>row[0]+'.'+row[4])).size;
const shell='<div class="cols"><aside><label>Group<select id="group"></select></label><label>Search<input id="search" type="search" autocomplete="off"></label><small id="count"></small><div id="list"></div></aside><div id="detail"></div></div>';
function explorer(d){
 const $=id=>document.getElementById(id);
 const esc=s=>String(s).replaceAll('&','&amp;').replaceAll('<','&lt;').replaceAll('>','&gt;').replaceAll('"','&quot;');
 const db=!!d.tables;
 const names=db?Object.keys(d.tables):Object.keys(d.fingerprints).filter(x=>/^(api\/.*|partials\/.*|[^/]+)\.php$/.test(x));
 const group=name=>db?d.groups[name]:name.includes('/')?name.slice(0,name.lastIndexOf('/')):'Pages';
 const link=(name,label=name)=>'<button data-name="'+esc(name)+'">'+esc(label)+'</button>';
 const table=(headers,rows)=>'<table><thead><tr>'+headers.map(h=>'<th>'+esc(h)+'</th>').join('')+'</tr></thead><tbody>'+rows.map(r=>'<tr>'+r.map(v=>'<td>'+esc(v)+'</td>').join('')+'</tr>').join('')+'</tbody></table>';
 const erd=(local,category)=>{
   const parents=[...new Set(local.map(r=>r[2]))].sort();
   const used=new Set(local.flatMap(r=>[r[0],r[2]]));
   const isolated=names.filter(n=>group(n)===category&&!used.has(n));
   let result='<p>Each branch ends at its referenced table. Select a table to inspect all of its columns.</p>';
   for(const parent of parents){
     const links=local.filter(r=>r[2]===parent);
     const children=[...new Set(links.map(r=>r[0]))].sort();
     const heading=(id,x,y,label,cols,fill)=>{
       const lines=cols.map((s,i)=>'<text x="'+(x+14)+'" y="'+(y+51+i*22)+'" fill="#284963" font-size="13">'+esc(s)+'</text>').join('');
       return '<g role="button" tabindex="0" data-name="'+esc(id)+'" aria-label="'+esc(label)+'"><rect x="'+x+'" y="'+y+'" width="306" height="'+(42+22*cols.length)+'" rx="8" fill="#f2f7fa" stroke="'+fill+'"/><rect x="'+x+'" y="'+y+'" width="306" height="31" rx="6" fill="'+fill+'"/><text x="'+(x+14)+'" y="'+(y+21)+'" fill="#fff" font-size="14" font-weight="600">'+esc(label)+'</text>'+lines+'</g>';
     };
     const targets=[...new Set(links.map(r=>r[3]))];
     let y=10,boxes='',lines='';
     const h=20+children.length*56+links.length*22;
     const top=(h-42-22*targets.length)/2;
     for(const child of children){
       const refs=links.filter(r=>r[0]===child);
       boxes+=heading(child,6,y,child,refs.map(r=>'FK   '+r[1]),'#24536b');
       refs.forEach((r,i)=>{
         const a=y+46+22*i,b=top+46+22*targets.indexOf(r[3]);
         lines+='<path d="M312 '+a+' C385 '+a+', 380 '+b+', 448 '+b+'" fill="none" stroke="#218777" stroke-width="1.6"/><circle cx="312" cy="'+a+'" r="3" fill="#218777"/><path d="M441 '+(b-4)+' l8 4 -8 4z" fill="#218777"/>';
       });
       y+=56+22*refs.length;
     }
     const right=heading(parent,450,top,parent,targets.map(col=>(d.tables[parent].find(r=>r[0]===col)?.[3]==='PRI'?'PK   ':'Key   ')+col),'#09695e');
     result+='<div style="overflow:auto"><svg viewBox="0 0 762 '+h+'" style="display:block;width:100%;min-width:660px" aria-label="References to '+esc(parent)+'">'+boxes+right+lines+'</svg></div>';
   }
   if(isolated.length)result+='<h3>Tables without declared links</h3>'+isolated.map(n=>link(n)).join(' ');
   return result;
 };
 const categories=[...new Set(names.map(group))].sort();
 $('group').innerHTML='<option value="">All groups</option>'+categories.map(g=>'<option>'+esc(g)+'</option>').join('');
 let selected=db?'integration_connections':'api/integrations/IntegrationEvents.php';
 function render(){
   const q=$('search').value.trim().toLowerCase(),category=$('group').value;
   const filtered=names.filter(n=>(!category||category===group(n))&&
     (n.toLowerCase().includes(q)||(db?d.tables[n].some(r=>r[0].toLowerCase().includes(q)):d.functions.some(f=>f.file===n&&f.name.toLowerCase().includes(q)))));
   $('count').textContent=filtered.length+' of '+names.length;
   $('list').innerHTML=filtered.map(n=>link(n)).join('');
   if(!filtered.length){$('detail').innerHTML='<section>No matches. Change the group or search term.</section>';return}
   if(!filtered.includes(selected))selected=filtered[0];
   const n=selected;
   for(const b of $('list').querySelectorAll('button'))if(b.dataset.name===n)b.setAttribute('aria-current','true');
   let text='<section><span class="tag">'+esc(group(n))+'</span><h2>'+esc(n)+'</h2>';
   if(db){
     const rel=d.relations.filter(r=>r[0]===n||r[2]===n);
     const row=r=>'<div class="rel">'+link(r[0],r[0]+'.'+r[1])+'<span aria-label="references">→</span>'+link(r[2],r[2]+'.'+r[3])+'</div>';
     const local=d.relations.filter(r=>group(r[0])===group(n)||group(r[2])===group(n));
     text+='<p>'+d.tables[n].length+' columns · '+rel.length+' foreign-key mappings</p><h3>Relationships</h3><small>Child column → referenced column. Select either end to follow it.</small>';
     text+=rel.map(row).join('')||'<p>No declared foreign keys touch this table. Application links may still exist.</p>';
     text+='</section><details><summary>Group ERD · '+esc(group(n))+' · '+local.length+' mappings</summary>'+erd(local,group(n))+'</details>';
     text+='<section><h3>Column inventory</h3>'+table(['Column','Type','Nullable','Index'],d.tables[n].map(r=>[r[0],r[1],r[2]?'Yes':'No',r[3]||'—']))+'</section>';
   }else{
     const paths=d.edges.filter(x=>x.from===n).map(x=>x.to),callers=d.edges.filter(x=>x.to===n).map(x=>x.from);
     const sites=d.include_sites_detail.filter(x=>x.from===n&&x.classification!=='resolved');
     const cycle=d.include_cycles.find(c=>c.files.includes(n));
     const methods=d.functions.filter(x=>x.file===n);
     text+='<p>'+paths.length+' direct dependencies · '+callers.length+' direct dependents</p>';
     if(cycle)text+='<p>In a circular include group with '+cycle.files.filter(x=>x!==n).map(esc).join(', ')+'. Conditional includes may only run in specific paths.</p>';
     text+='</section><div class="graph">'+[['Includes →',paths],['← Included by',callers]].map(([title,list])=>'<article><h3>'+title+'</h3>'+(list.map(v=>link(v)).join('')||'None resolved')+'</article>').join('')+'</div>';
     if(sites.length)text+='<section><h3>Other include sites</h3>'+table(['Line','Classification'],sites.map(x=>[x.line,x.classification]))+'</section>';
     if(methods.length)text+='<section><h3>Functions by branch count</h3>'+table(['Function','Line','Branches'],methods.map(f=>[f.name,f.line,f.branches]))+'</section>';
   }
   $('detail').innerHTML=text;
 }
 document.addEventListener('keydown',e=>{
   if(e.target.matches('g[data-name]') && (e.key==='Enter'||e.key===' ')){
     e.preventDefault();e.target.dispatchEvent(new MouseEvent('click',{bubbles:true}));
   }
 });
 $('group').onchange=render;$('search').oninput=render;
 document.addEventListener('click',e=>{
   const button=e.target.closest('[data-name]');if(!button)return;
   selected=button.dataset.name;
   if(!names.includes(selected))return;
   if(!button.closest('aside')){$('search').value='';$('group').value='';}
   render();$('detail').scrollIntoView({block:'start'});
 });
 render();
}
report('database','Database explorer',schema.environment+' · '+schema.captured.slice(0,10)+' · '+Object.keys(schema.tables).length+' tables · '+columns+' columns · '+fkCount+' declared foreign keys',shell,schema,explorer);
const cycleRows=php.include_cycles.map(c=>'<li>'+c.files.map(esc).join(' · ')+'</li>').join('');
const ranking=rows=>'<ol>'+rows.slice(0,8).map(x=>'<li>'+esc(x.file)+' · '+x.count+'</li>').join('')+'</ol>';
report('php','PHP dependencies',php.files_scanned+' files · '+php.resolved_edges+' unique include links · '+php.coverage_percent+'% of include statements resolved',
 '<details><summary>Coverage, cycles and high-impact files</summary><p>'+php.resolved_include_sites+' of '+php.include_sites+' include statements resolved. Counts include conditional paths. Dynamic dispatch and Composer autoloading are outside this graph. Branches count conditionals, loops, case arms, catches and logical operators per function.</p><h3>Circular include groups</h3><ul>'+cycleRows+'</ul><div class="graph"><div><h3>Most included</h3>'+ranking(php.top_fanin)+'</div><div><h3>Most dependencies</h3>'+ranking(php.top_fanout)+'</div></div></details>'+shell,php,explorer);

// These observations are reviewed against a specific commit, never re-dated automatically.
const findings=[
 ['First · Setup','Verify a clean database installation','README.md:57 still points to setup-db.php. Its POST path requires api/setup-practice-tables.php at line 36. That file is absent from this checkout. This affects the documented setup path.','Identify the supported baseline and migration sequence, then rehearse it against a disposable empty database. Replace the stale instructions and test that sequence.'],
 ['Next · Regression coverage','Protect case-board changes','Archify measured 18,105 of 45,092 analyzed JavaScript lines in js/app.js. The addCaseToKanban function starts at line 10324 and spans 475 lines. Complexity is a test-planning signal.','Capture card rendering, permissions, duplicate updates and status changes in tests before separating rendering from event handling.'],
 ['Next · Integration boundaries','Review the five-file include group','IntegrationManager, IntegrationEvents, IntegrationHealth, IntegrationOutbound and IntegrationDeleteReconcile reference one another. IntegrationEvents.php:36 and IntegrationHealth.php:50 are a reciprocal pair.','Test each worker entry point independently, then isolate shared registration and state reads if changes repeatedly cross these boundaries. No runtime failure was established.'],
 ['Planned · Entitlements','Check both load orders','api/plan-entitlements.php:213 loads plan-overrides.php inside a function. The reverse include at plan-overrides.php:23 is a static cycle with a conditional path.','Test owner limits with and without overrides under both entry points. Keep the current implementation if both paths remain reliable.'],
 ['Planned · Administration','Cover broad request handlers','The PHP branch scan counts 79 decision tokens in handleGetRequest and 75 in handlePostRequest in api/admin-practices.php. These are token counts, not Archify complexity scores.','Test authorization, scope and response shapes by action. Extract individual actions only where changes warrant it.']
];
const reviewed='a180719a18904cc912970718394edf5aa1a8dc8a';
report('review','Architecture review','Findings reviewed at '+reviewed.slice(0,10)+' · '+(revision===reviewed?'Source revision matches the review':'Review predates this snapshot. Recheck all findings.'),
 '<section><h2>Where to start</h2><p>Confirm that a new installation can be reproduced. Then add tests to frequently changed paths. The include graph describes possible dependencies, not the order of execution.</p></section>'+
 findings.map(([rank,title,fact,action])=>'<article><span class="tag">'+esc(rank)+'</span><h2>'+esc(title)+'</h2><p>'+esc(fact)+'</p><b>Recommended check</b><p>'+esc(action)+'</p></article>').join('')+
 '<section><h2>Limits of this snapshot</h2><p>Database metadata includes declared foreign keys only. For example, cases_cache has no declared foreign keys in the reviewed schema. PHP access checks and queries may still associate cases with practices. The JavaScript Atlas found no static import edges in the 40 analyzed files. Browser globals and PHP calls are outside its scope.</p></section>',{reviewed,findings});
const output={revision,reviewed,docs,tools:{},counts:{tables:Object.keys(schema.tables).length,columns,foreignKeys:fkCount,phpFiles:php.files_scanned,edges:php.resolved_edges,cycles:php.include_cycles.length},captured:schema.captured,environment:schema.environment};
for(const name of ['PhpDependencyAnalyzer.php','analyze.php','schema.php','reports.mjs','freshness.php']){
 output.tools[name]=encode(fs.readFileSync(dir+name));
}
fs.writeFileSync('api/architecture/reports.php',"<?php\n// Generated by scripts/architecture/reports.mjs. No direct output.\nreturn json_decode('"+JSON.stringify(output)+"',true,512,JSON_THROW_ON_ERROR);\n");
console.log(output.counts);
