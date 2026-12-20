import {createHash} from 'node:crypto';
// Run manually from the repository root. Archify is local development tooling.
import fs from 'node:fs';
import {execFileSync} from 'node:child_process';
import {gzipSync} from 'node:zlib';
const dir='scripts/architecture', review=dir+'/review', cli=dir+'/archify/bin/archify.mjs';
const revision=execFileSync('git',['rev-parse','HEAD'],{encoding:'utf8'}).trim();
fs.mkdirSync(review,{recursive:true});
const catalog={revision,version:JSON.parse(fs.readFileSync(dir+'/archify/package.json')).version,views:{}};
import path from 'node:path';
import {loadDiagramWithBrandMarks,renderDiagramHtml} from './archify/renderers/shared/cli.mjs';
import {compileArchitecture} from './archify/renderers/architecture/architecture-compiler.mjs';
import {validateWithRepairs} from './archify/renderers/architecture/architecture-repairs.mjs';
async function diagram(key,title,summary,rows,links,notes){
 const output=key+'.html';
 const components=rows.map(([id,type,label,sublabel,path,line,end_line])=>({id,type,label,sublabel,sources:[{path,line,end_line,label}]}));
 const connections=links.map(([from,to,label])=>({id:from+'-'+to,from,to,label}));
 const model={schema_version:1,diagram_type:'architecture',meta:{title,output,locale:'en',quality_profile:'showcase',feedback_links:false,repository:{url:'https://github.com/jasonhochwender/DentaTrak.git',provider:'github',revision,link_mode:'web'}},layout:{mode:'auto'},components,connections,cards:[{dot:'cyan',title:'Reading the diagram',items:notes}]};
 const file=review+'/'+key+'.json', html=review+'/'+output;
 fs.writeFileSync(file,JSON.stringify(model,null,2));
 let content;
 if(process.argv.includes('--embed')){
   process.env.ARCHIFY_REPO_ROOT=process.cwd();
   process.env.ARCHIFY_QUALITY_PROFILE='showcase';
   const {diagram:arch,template,sourceEvidence}=await loadDiagramWithBrandMarks({
     rendererDir:path.resolve(dir,'archify/renderers/architecture'),diagramType:'architecture',
     argv:[process.execPath,cli,file,html]
   });
   const compiled=compileArchitecture(arch);
   const svg=validateWithRepairs({arch,compiled,template,sourceEvidence,layoutJsonMode:false,compileArchitecture});
   content=renderDiagramHtml({template,diagramType:'architecture',meta:arch.meta,svg,cards:arch.cards,sourceEvidence,diagram:arch});
   console.log(key,content.length);
 } else {
 const result=execFileSync(process.execPath,[cli,'finalize','architecture',file,html,'--repo-root','.', '--quality','showcase','--out-dir',review+'/'+key,'--json'],{encoding:'utf8',env:{...process.env,ARCHIFY_UPDATE_CHECK_DISABLED:'1'},maxBuffer:12000000});
 const receipt=JSON.parse(result);
 if(!receipt.ok)throw Error('Validation failed for '+key);
 console.log(key,receipt.status);
 content=fs.readFileSync(html);
 }
 catalog.views[key]={model,title,summary,refs:components.map(c=>c.sources[0]),data:gzipSync(content).toString('base64')};
}
const worker='api/integration-event-worker.php', build='cloudbuild.yaml';
await diagram('platform','DentaTrak platform','Follow practice requests and scheduled work into Cloud SQL.',[
 ['staff','external','Practice team','Browser session','main.php',18,36],
 ['app','backend','Case workspace','PHP and JavaScript','main.php',5364,5366],
 ['api','backend','Case API','Practice scope','api/list-cases.php',29,57],
 ['sql','database','Cloud SQL','MySQL storage','api/appConfig.php',605,625],
 ['clock','cloud','Cloud Scheduler','Every minute','scripts/provision-integration-worker.sh',3,22],
 ['worker','backend','Integration worker','Token required',worker,39,74]
],[['staff','app','Open workspace'],['app','api','List cases'],['api','sql','Scoped query'],['clock','worker','POST'],['worker','sql','Process events']],['Case requests require a valid practice context.','The worker checks its own token and the integrations flag before processing events.']);
await diagram('cases','Case directory','Trace the practice filter from the browser to the stored case list.',[
 ['browser','external','Browser','Case filters','js/app.js',11345,11355],
 ['list','backend','List cases','Session context','api/list-cases.php',4,30],
 ['scope','security','Practice guard','Validate access','api/list-cases.php',29,32],
 ['reader','backend','Cache reader','Allowed practices','api/cases-cache.php',845,877],
 ['rows','database','cases_cache','Latest changes first','api/cases-cache.php',878,883]
],[['browser','list','GET'],['list','scope','Check context'],['list','reader','After validation'],['reader','rows','Filter by practice']],['The browser supplies filters. The server determines practice access.','The cache query restricts practice IDs before ordering cases by update time.']);
await diagram('integrations','Integration processing','See how scheduled jobs separate event processing, health checks and scanner access.',[
 ['timer','cloud','Cloud Scheduler','Minute interval','scripts/provision-integration-worker.sh',3,22],
 ['worker','backend','Event worker','Worker token',worker,39,57],
 ['events','backend','Sync queues','Inbound and outbound',worker,55,66],
 ['checks','backend','Health checks','Due connections',worker,67,76],
 ['medit','backend','Medit Link','Refresh and scans',worker,149,160],
 ['ds','backend','DS Core','Refresh and scans',worker,120,140]
],[['timer','worker','POST'],['worker','events','PMS enabled'],['worker','checks','When due'],['worker','medit','Medit enabled'],['worker','ds','DS Core enabled']],['The worker returns early when PMS integrations are off.','Each scanner has a separate feature flag. Token maintenance precedes scan polling.']);
await diagram('delivery','Production delivery','Trace a release from the image build through verification and traffic promotion.',[
 ['build','backend','Cloud Build','Build container',build,1,16],
 ['registry','cloud','Artifact Registry','Commit tag',build,17,24],
 ['stage','cloud','Candidate service','Cloud Run',build,26,52],
 ['verify','security','Release checks','Runtime and login',build,56,83],
 ['prod','cloud','Production','Cloud Run revision',build,96,123],
 ['traffic','external','Live traffic','Latest revision',build,125,144]
],[['build','registry','Push image'],['registry','stage','Deploy'],['stage','verify','Run checks'],['verify','prod','After checks pass'],['prod','traffic','Route requests']],['The candidate and production services use the same image with separate configuration.','Traffic shifts explicitly after deployment. Scheduled jobs are provisioned afterward.']);
const metrics='api/admin-practice-metrics.php',medit='api/integrations/medit/MeditAuthService.php';
await diagram('health','Practice health','See how connection history, registered subscriptions and alerts determine the admin label.',[
 ['admin','external','Practice admin','Directory and details','api/admin-practices.php',570,590],
 ['batch','backend','Provider metrics','Read-only queries',metrics,390,407],
 ['connections','database','Connections','Status and history',metrics,509,525],
 ['subscriptions','database','Remote health','Registered watches',metrics,427,442],
 ['alerts','database','Open alerts','Counts by severity',metrics,446,459],
 ['assessment','backend','Health assessment','Issues take priority',metrics,539,600]
],[['admin','batch','Request status'],['batch','connections','Read history'],['batch','subscriptions','Check watches'],['batch','alerts','Count open'],['admin','assessment','Assess metrics']],['Open alerts and unresolved failures take priority over unfinished setup.','The directory combines providers. Each detail view uses the same assessment for one provider.']);
await diagram('medit','Medit authorization','Follow a scheduled grant through the expiry check, credential storage and reconnect path.',[
 ['clock','external','Event worker','Medit enabled',worker,149,157],
 ['sweep','backend','Refresh sweep','Check deadlines',medit,520,570],
 ['lock','security','Connection lock','Recheck eligibility',medit,595,632],
 ['oauth','external','Medit OAuth','Token endpoint',medit,360,368],
 ['tokens','database','Credentials','Atomic update',medit,668,695],
 ['reconnect','backend','Reconnect alert','Admin action',medit,848,863]
],[['clock','sweep','When enabled'],['sweep','lock','When due'],['lock','oauth','Eligible grant'],['lock','tokens','On success'],['lock','reconnect','Invalid credentials']],['An unchanged refresh deadline suppresses redundant proactive requests.','A rejected refresh token requires interactive authorization.']);
catalog.generated=new Date().toISOString();
catalog.sources={};
for(const {refs} of Object.values(catalog.views))for(const {path:file} of refs){
 const text=execFileSync('git',['show',revision+':'+file],{encoding:'utf8',maxBuffer:12000000}).replaceAll('\r\n','\n');
 catalog.sources[file]={lines:text.split('\n').length,sha256:createHash('sha256').update(text).digest('hex')};
}
catalog.guide=fs.readFileSync(dir+'/README.md','utf8');
catalog.atlasGenerator=fs.readFileSync(dir+'/atlas.mjs','utf8');
catalog.generator=fs.readFileSync(dir+'/build.mjs','utf8');
fs.writeFileSync('api/architecture/catalog.php',"<?php\n// Generated by scripts/architecture/build.mjs. No direct output.\nreturn json_decode('"+JSON.stringify(catalog).replaceAll('\\','\\\\').replaceAll("'","\\'")+"', true, 512, JSON_THROW_ON_ERROR);\n");
