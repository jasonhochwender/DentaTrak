<?php
/** Consolidated super-admin platform overview. Read-only; page-local auth. */
require_once __DIR__ . '/api/session.php';
require_once __DIR__ . '/api/appConfig.php';
require_once __DIR__ . '/api/csrf.php';
require_once __DIR__ . '/api/security-headers.php';
setSecurityHeaders();
$csrfToken = generateCsrfToken();
if (empty($_SESSION['db_user_id'])) { header('Location: login.php'); exit; }
require_once __DIR__ . '/api/dev-tools-access.php';
require_once __DIR__ . '/api/feature-flags.php';
require_once __DIR__ . '/api/asset-url.php';
require_once __DIR__ . '/admin-layout.php';
$userEmail = $_SESSION['user_email'] ?? '';
$isDev = ($appConfig['current_environment'] ?? '') === 'development';
if (!isSuperUser($appConfig, $userEmail) && !$isDev) { header('Location: main.php'); exit; }
function h($v) { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
?>
<!DOCTYPE html><html lang="<?php echo getHtmlLang(); ?>"><head>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0"><meta name="robots" content="noindex, nofollow"><meta name="csrf-token" content="<?php echo h($csrfToken); ?>">
<title>Overview - <?php echo h($appConfig['appName']); ?></title>
<?php require __DIR__ . '/partials/brand-icons.php'; ?>
<link rel="stylesheet" href="<?= appAssetUrl('css/app.css') ?>"><link rel="stylesheet" href="<?= appAssetUrl('css/admin.css') ?>">
<style>
.ov-hero{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:14px;margin-bottom:20px}.ov-primary{display:block;color:inherit;text-decoration:none;background:#fff;border:1px solid #e5e7eb;border-radius:10px;padding:14px 16px;box-shadow:0 1px 2px rgba(0,0,0,.04)}.ov-primary:hover{border-color:#93c5fd}.ov-label{font-size:.78rem;font-weight:650;color:#6b7280;text-transform:uppercase;letter-spacing:.04em}.ov-value{font-size:1.75rem;line-height:1.15;font-weight:700;color:#111827;margin-top:5px}.ov-sub{font-size:.8rem;color:#6b7280;margin-top:5px;line-height:1.35}.ov-layout{display:grid;grid-template-columns:minmax(0,1.55fr) minmax(320px,.8fr);gap:18px;align-items:start}.ov-card{background:#fff;border:1px solid #e5e7eb;border-radius:10px;padding:14px 16px;box-shadow:0 1px 2px rgba(0,0,0,.04)}.ov-card h2{font-size:1rem;margin:0 0 10px}.ov-card h3{font-size:.86rem;margin:14px 0 7px}.ov-list{display:grid;gap:6px}.ov-row{display:flex;justify-content:space-between;gap:12px;padding:7px 0;border-bottom:1px solid #f3f4f6;font-size:.86rem}.ov-row:last-child{border-bottom:0}.ov-row .k{color:#6b7280}.ov-row .v{font-weight:600;color:#111827;text-align:right}.pa-table{width:100%;border-collapse:collapse;font-size:.85rem}.pa-table th,.pa-table td{padding:7px 5px;border-bottom:1px solid #f3f4f6;text-align:left}.pa-table th{color:#6b7280;font-size:.75rem;font-weight:650}.pa-table td:last-child,.pa-table th:last-child{text-align:right}.ov-attention a{display:flex;justify-content:space-between;gap:10px;padding:9px 0;border-bottom:1px solid #f3f4f6;color:#1d4ed8;text-decoration:none}.ov-attention a:last-child{border-bottom:0}.ov-attention a:hover{text-decoration:underline}.ov-note{font-size:.76rem;color:#9ca3af;margin-top:8px}.pa-scope-actions{display:inline-flex;gap:14px;align-items:center;margin-left:auto}.ov-viz-grid{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:12px;margin-top:16px}.ov-viz{min-width:0}.ov-viz h3{font-size:.84rem;margin:0 0 8px;color:#374151}.stacked-bar{display:flex;height:12px;border-radius:999px;overflow:hidden;background:#f3f4f6}.stacked-bar span{min-width:0}.bar-active{background:#2563eb}.bar-delivered{background:#16a34a}.bar-archived{background:#9ca3af}.donut-wrap{display:flex;align-items:center;gap:12px}.donut{width:58px;height:58px;border-radius:50%;position:relative;flex:0 0 auto}.donut:after{content:'';position:absolute;inset:10px;background:#fff;border-radius:50%}.viz-legend{display:grid;gap:4px;font-size:.78rem;color:#4b5563}.legend-dot{display:inline-block;width:8px;height:8px;border-radius:50%;margin-right:5px}.storage-bar-row{display:grid;grid-template-columns:minmax(90px,1fr) minmax(90px,2fr) auto;gap:8px;align-items:center;font-size:.76rem;margin-top:6px}.storage-bar-track{height:8px;background:#f3f4f6;border-radius:999px;overflow:hidden}.storage-bar-fill{height:100%;background:#2563eb}.storage-status{font-size:.7rem;color:#92400e}.ov-viz-empty{font-size:.78rem;color:#9ca3af}@media(max-width:1100px){.ov-viz-grid{grid-template-columns:1fr}}@media(max-width:1100px){.ov-hero{grid-template-columns:repeat(2,minmax(0,1fr))}.ov-layout{grid-template-columns:1fr}}@media(max-width:640px){.ov-hero{grid-template-columns:1fr}}
</style>
</head>
<?php paAdminChrome('overview', 'Overview', 'Business performance, adoption, attention items, and platform operations'); ?>
<?php if ($isDev && !isSuperUser($appConfig, $userEmail)): ?><div class="pa-alert">Development environment: admin tools are open locally.</div><?php endif; ?>
<div class="pa-scope-bar"><span class="pa-scope-text" id="scopeText">Loading scope…</span><span class="pa-scope-actions"><label class="pa-scope-toggle"><input type="checkbox" id="includeHidden"><span>Include hidden</span></label><label class="pa-scope-toggle"><input type="checkbox" id="includeDemo"><span>Include demo/test in business metrics</span></label></span></div>
<div id="loadError" class="pa-alert" hidden>Failed to load overview.</div>

<div class="ov-hero">
<a class="ov-primary" data-dirlink="admin-practices.php?subscription=paying" href="admin-practices.php?subscription=paying&demo=exclude"><div class="ov-label">Paying customers</div><div class="ov-value" id="mPaying">–</div><div class="ov-sub" id="mPayingSub">Active paid and past-due owner subscriptions</div></a>
<a class="ov-primary" data-dirlink="admin-practices.php?subscription=trialing" href="admin-practices.php?subscription=trialing&demo=exclude"><div class="ov-label">Active trials</div><div class="ov-value" id="mTrials">–</div><div class="ov-sub" id="mTrialsSub">Owner-deduplicated trial pipeline</div></a>
<a class="ov-primary" data-dirlink="admin-practices.php?activity=active30" href="admin-practices.php?activity=active30&demo=exclude"><div class="ov-label">Active practices · 30d</div><div class="ov-value" id="mActivePractices">–</div><div class="ov-sub" id="mActiveUsersSub">Practice-specific case activity</div></a>
<div class="ov-primary"><div class="ov-label">Case activity · 30d</div><div class="ov-value" id="mCreated">–</div><div class="ov-sub" id="mCaseMix">Canonical cases created</div></div>
</div>

<div class="ov-layout">
<div>
<section class="ov-card ov-attention"><h2>Practices requiring attention</h2><div id="attention"><div class="pa-empty">Loading…</div></div></section>
<section class="ov-card"><h2>Operational snapshot</h2><div class="ov-viz-grid"><div class="ov-viz"><h3>Case inventory</h3><div class="stacked-bar" id="caseInventoryBar"></div><div class="viz-legend" id="caseInventoryLegend"></div></div><div class="ov-viz"><h3>Practice adoption · 30d</h3><div class="donut-wrap"><div class="donut" id="adoptionDonut"></div><div class="viz-legend" id="adoptionLegend"></div></div></div><div class="ov-viz"><h3>Largest measured storage consumers</h3><div id="storageBars"><div class="ov-viz-empty">Loading…</div></div></div></div></section>
<section class="ov-card" style="margin-top:16px"><h2>Recent registrations</h2><div id="recent"><div class="pa-empty">Loading…</div></div><div class="ov-note">Newly created practices in the last 30 days. <a data-dirlink="admin-practices.php?registered=30d&sort=created&dir=desc" href="admin-practices.php?registered=30d&sort=created&dir=desc&demo=exclude">View filtered directory</a></div></section>
</div>
<aside>
<section class="ov-card"><h2>Practice scope</h2><div class="ov-list">
<div class="ov-row"><span class="k">Total practices in scope</span><span class="v" id="mTotal">–</span></div>
<div class="ov-row"><span class="k">Administratively active</span><span class="v" id="mAdminActive">–</span></div>
<div class="ov-row"><span class="k">Administratively inactive</span><span class="v" id="mAdminInactive">–</span></div>
<div class="ov-row"><span class="k">Demo/test practices</span><span class="v" id="mDemo">–</span></div>
</div><div class="ov-note">Administrative status is separate from observed customer activity.</div></section>
<section class="ov-card" style="margin-top:16px"><h2>Usage & storage</h2><div class="ov-list">
<div class="ov-row"><span class="k">Active / delivered / archived cases</span><span class="v" id="mCases">–</span></div>
<div class="ov-row"><span class="k">Cached storage total</span><span class="v" id="mStorage">–</span></div>
<div class="ov-row"><span class="k">Cached measurements</span><span class="v" id="mStorageCalculated">–</span></div>
<div class="ov-row"><span class="k">Complete / partial / errors</span><span class="v" id="mStorageStates">–</span></div>
<div class="ov-row"><span class="k">Integration issues</span><span class="v" id="mIntegration">–</span></div>
</div><div id="storageReport"></div></section>
</aside>
</div>
<?php require_once __DIR__ . '/api/auth-timeout-script.php'; ?>
<script>
(function(){
function esc(s){const d=document.createElement('div');d.textContent=s==null?'':String(s);return d.innerHTML}
function plural(n,one,many){return n+' '+(n===1?one:many)}
function bytes(n){if(n==null)return'—';if(n===0)return'0 B';const u=['B','KB','MB','GB','TB'];let i=0,v=n;while(v>=1024&&i<u.length-1){v/=1024;i++}return(v>=100||i===0?Math.round(v):v.toFixed(1))+' '+u[i]}
function fmtDate(v){if(!v)return'—';const d=new Date(String(v).replace(' ','T')+'Z');return isNaN(d.getTime())?esc(v):d.toLocaleDateString('en-US',{month:'short',day:'numeric',year:'numeric'})}
function qs(){const p=new URLSearchParams();if(document.getElementById('includeHidden').checked)p.set('include_hidden','1');if(document.getElementById('includeDemo').checked)p.set('include_demo','1');const q=p.toString();return q?'?'+q:''}
function dirLink(base){const parts=[];if(!document.getElementById('includeDemo').checked)parts.push('demo=exclude');if(document.getElementById('includeHidden').checked)parts.push('include_hidden=1');if(!parts.length)return base;return base+(base.indexOf('?')>=0?'&':'?')+parts.join('&')}
function refreshLinks(){document.querySelectorAll('[data-dirlink]').forEach(a=>{a.setAttribute('href',dirLink(a.getAttribute('data-dirlink')))})}
function load(){fetch('api/platform-admin-overview.php'+qs(),{credentials:'same-origin'}).then(r=>r.json()).then(data=>{if(!data||!data.success)throw new Error('load');document.getElementById('loadError').hidden=true;refreshLinks();const m=data.metrics||{},scope=data.scope||{},subs=m.subscriptions||{},cases=m.cases||{},st=m.storage||{};
document.getElementById('scopeText').textContent=plural(scope.visible||0,'practice','practices')+' in scope'+(scope.demo_excluded?' · business/adoption metrics exclude '+plural(scope.demo_excluded,'demo/test practice','demo/test practices'):'')+(scope.hidden?' · '+plural(scope.hidden,'hidden practice','hidden practices'):'');
const paying=(subs.active_paid||0)+(subs.past_due||0);document.getElementById('mPaying').textContent=paying;document.getElementById('mPayingSub').textContent=plural(subs.active_paid||0,'active paid subscription','active paid subscriptions')+' · '+plural(subs.past_due||0,'past due','past due');
document.getElementById('mTrials').textContent=subs.trialing||0;document.getElementById('mTrialsSub').textContent=(subs.trial_ending_14d||0)+' ending ≤14 days · '+(subs.trial_expired||0)+' expired';
document.getElementById('mActivePractices').textContent=m.active_practices_30d||0;document.getElementById('mActiveUsersSub').textContent=plural(m.active_users_30d||0,'active user','active users')+' · account-wide sign-ins';
document.getElementById('mCreated').textContent=cases.created_30d||0;document.getElementById('mCaseMix').textContent='Current inventory: '+(cases.active||0)+' active · '+(cases.delivered||0)+' delivered · '+(cases.archived||0)+' archived';
document.getElementById('mTotal').textContent=m.practices_total??'–';document.getElementById('mAdminActive').textContent=m.practices_active||0;document.getElementById('mAdminInactive').textContent=m.practices_inactive||0;document.getElementById('mDemo').textContent=m.practices_demo||0;
document.getElementById('mCases').textContent=(cases.active||0)+' / '+(cases.delivered||0)+' / '+(cases.archived||0);document.getElementById('mStorage').textContent=bytes(st.total_bytes||0);document.getElementById('mStorageCalculated').textContent=(st.calculated||0)+' of '+(st.practices||0);document.getElementById('mStorageStates').textContent=(st.measured||0)+' / '+(st.partial||0)+' / '+(st.error||0);document.getElementById('mIntegration').textContent=plural(m.integration_issues||0,'practice with integration errors','practices with integration errors')+' · '+plural(m.integration_degraded||0,'practice needing integration attention','practices needing integration attention');
const invTotal=(cases.active||0)+(cases.delivered||0)+(cases.archived||0),bar=document.getElementById('caseInventoryBar'),leg=document.getElementById('caseInventoryLegend');
if(invTotal){bar.innerHTML=['active','delivered','archived'].map(k=>'<span class="bar-'+k+'" style="width:'+((cases[k]||0)/invTotal*100)+'%"></span>').join('');leg.innerHTML='<span><span class="legend-dot" style="background:#2563eb"></span>'+(cases.active||0)+' active</span><span><span class="legend-dot" style="background:#16a34a"></span>'+(cases.delivered||0)+' delivered</span><span><span class="legend-dot" style="background:#9ca3af"></span>'+(cases.archived||0)+' archived</span>'}else{bar.innerHTML='';leg.innerHTML='<span class="ov-viz-empty">No cases in scope</span>'}
const businessTotal=scope.business_practices||m.business_practices||0,act=m.active_practices_30d||0,inact=Math.max(0,businessTotal-act),donut=document.getElementById('adoptionDonut'),aleg=document.getElementById('adoptionLegend');
if(businessTotal){donut.style.background='conic-gradient(#2563eb 0 '+(act/businessTotal*100)+'%,#e5e7eb '+(act/businessTotal*100)+'% 100%)';aleg.innerHTML='<span><span class="legend-dot" style="background:#2563eb"></span>'+act+' with practice activity</span><span><span class="legend-dot" style="background:#e5e7eb"></span>'+inact+' without practice activity</span>'}else{donut.style.background='#f3f4f6';aleg.innerHTML='<span class="ov-viz-empty">No business practices in scope</span>'}
const att=m.attention||[];document.getElementById('attention').innerHTML=att.length?att.map(a=>'<a href="'+esc(dirLink(a.link||'admin-practices.php'))+'"><span><strong>'+esc(a.count)+'</strong> '+esc(a.label)+'</span><span>→</span></a>').join(''):'<div class="pa-empty">No attention items.</div>';
const top=st.top_practices||[];const maxBytes=top.reduce((a,x)=>Math.max(a,x.bytes||0),0);document.getElementById('storageBars').innerHTML=top.length?top.slice(0,5).map(x=>'<div class="storage-bar-row"><a href="admin-practices.php?practice_id='+x.id+'">'+esc(x.name)+'</a><div class="storage-bar-track"><div class="storage-bar-fill" style="width:'+(maxBytes?((x.bytes||0)/maxBytes*100):0)+'%"></div></div><span>'+bytes(x.bytes)+(x.status!=='measured'?'<br><span class="storage-status">'+esc(x.status)+'</span>':'')+'</span></div>').join('')+((st.uncalculated||0)>0?'<div class="ov-viz-empty">'+(st.uncalculated||0)+' unmeasured practice(s) excluded from storage totals.</div>':''):'<div class="ov-viz-empty">No measured storage consumers yet.</div>';document.getElementById('storageReport').innerHTML=top.length?'<h3>Largest cached consumers</h3><table class="pa-table"><tbody>'+top.map(x=>'<tr><td><a href="admin-practices.php?practice_id='+x.id+'">'+esc(x.name)+'</a></td><td>'+bytes(x.bytes)+(x.status==='error'?'<br><small style="color:#b45309">stale</small>':(x.status==='partial'?'<br><small style="color:#b45309">partial</small>':''))+'</td></tr>').join('')+'</tbody></table><div class="ov-note">Errored rows show their last successful cached measurement as stale; uncalculated practices are never treated as zero.</div>':'<div class="ov-note">No non-zero cached storage consumers yet.</div>';
const rec=m.recent_registrations||[];document.getElementById('recent').innerHTML=rec.length?'<table class="pa-table"><thead><tr><th>Practice</th><th>Registered</th><th>Owner</th></tr></thead><tbody>'+rec.map(r=>'<tr><td><a href="admin-practices.php?practice_id='+r.id+'">'+esc(r.name)+'</a></td><td>'+esc(fmtDate(r.created_at))+'</td><td>'+esc(r.owner_email||'—')+'</td></tr>').join('')+'</tbody></table>':'<div class="pa-empty">No registrations in the last 30 days.</div>';
}).catch(()=>{document.getElementById('loadError').hidden=false})}
document.getElementById('includeHidden').addEventListener('change',load);document.getElementById('includeDemo').addEventListener('change',load);load();
})();
</script>
<?php paAdminChromeEnd(); ?></html>
