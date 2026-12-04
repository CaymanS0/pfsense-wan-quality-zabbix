<?php
declare(strict_types=1);
require_once __DIR__ . '/lib.php';

$err = null;
if (isset($_GET['logout'])) { unset($_SESSION['zbx']); header('Location: ./'); exit; }
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        $sid = zapi('user.login', ['username' => (string)($_POST['u'] ?? ''), 'password' => (string)($_POST['p'] ?? '')]);
        session_regenerate_id(true);
        $_SESSION['zbx'] = $sid;
        header('Location: ./'); exit;
    } catch (Throwable $e) { $err = 'Invalid username or password'; }
}
$demo = !empty($_GET['demo']) && !empty($CFG['allow_demo']);
if (!$demo && !auth()): ?>
<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>WAN Quality Board - login</title>
<style>
body{margin:0;height:100vh;display:grid;place-items:center;background:#0b1020;color:#e6e9f2;font-family:system-ui,Segoe UI,Roboto,sans-serif}
form{background:#141a2e;padding:32px 36px;border-radius:14px;width:320px;box-shadow:0 10px 40px #0008}
h1{margin:0 0 4px;font-size:22px}p{margin:0 0 20px;color:#8a93ad;font-size:14px}
input{width:100%;box-sizing:border-box;margin:6px 0 14px;padding:11px;border-radius:8px;border:1px solid #2a3352;background:#0e1426;color:#fff;font-size:15px}
button{width:100%;padding:12px;border:0;border-radius:8px;background:#3b82f6;color:#fff;font-size:15px;font-weight:600;cursor:pointer}
.e{color:#f87171;font-size:14px;margin-bottom:10px}
</style></head><body>
<form method="post"><h1>WAN Quality Board</h1><p>Sign in with your Zabbix user</p>
<?php if ($err): ?><div class="e"><?= htmlspecialchars($err) ?></div><?php endif; ?>
<label>Username<input name="u" autocomplete="username" required autofocus></label>
<label>Password<input name="p" type="password" autocomplete="current-password" required></label>
<button>Sign in</button></form></body></html>
<?php exit; endif; ?>
<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>WAN Quality Board</title>
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.1/dist/chart.umd.min.js"></script>
<style>
:root{--bg:#0b1020;--card:#141a2e;--line:#232b47;--txt:#e6e9f2;--mut:#8a93ad;--g:#22c55e;--y:#eab308;--r:#ef4444;--a:#3b82f6}
*{box-sizing:border-box}html,body{margin:0;height:100%;background:var(--bg);color:var(--txt);font-family:system-ui,Segoe UI,Roboto,sans-serif;overflow:hidden}
#strip{display:flex;gap:8px;flex-wrap:nowrap;align-items:center;padding:10px 16px;border-bottom:1px solid var(--line);height:58px;overflow:hidden}
#strip .brand{font-weight:700;margin-right:10px;letter-spacing:.5px}
.pill{flex:none;display:flex;align-items:center;gap:6px;padding:5px 11px;border-radius:999px;background:var(--card);font-size:14px;border:1px solid var(--line)}
.pill.on{border-color:var(--a)}
.dot{width:10px;height:10px;border-radius:50%}.green{background:var(--g)}.yellow{background:var(--y)}.red{background:var(--r)}
#meta{margin-left:12px;flex:none;color:var(--mut);font-size:13px;white-space:nowrap}#meta a{color:var(--mut)}
#grid{display:grid;gap:14px;padding:14px;height:calc(100% - 58px)}
.tile{background:var(--card);border-radius:14px;padding:14px 16px;display:flex;flex-direction:column;border:2px solid var(--line);min-height:0}
.tile.red{border-color:var(--r);box-shadow:0 0 24px #ef444455}.tile.yellow{border-color:var(--y)}
.th{display:flex;align-items:center;gap:10px}.th h2{margin:0;font-size:24px;text-transform:uppercase;letter-spacing:.5px}
.warn{margin-left:auto;font-size:15px;max-width:70%;line-height:1.35;color:var(--y);text-align:right}.tile.red .warn{color:#fca5a5}
.links{display:grid;gap:10px;margin:10px 0}
.lk{background:#0e1426;border-radius:10px;padding:10px 12px;display:grid;grid-template-columns:1fr auto;gap:4px 12px;border:1px solid var(--line)}
.lk.act{border-color:var(--a)}
.ln{font-weight:600;font-size:16px;display:flex;align-items:center;gap:8px}
.badge{font-size:11px;padding:2px 7px;border-radius:6px;background:var(--a);font-weight:700}
.badge.bk{background:#334155}.badge.best{background:#15803d}
.sc{grid-row:span 2;font-size:34px;font-weight:800;text-align:right;align-self:center}
.mx{color:var(--mut);font-size:13px;display:flex;gap:12px;flex-wrap:wrap}.mx b{color:var(--txt);font-weight:600}
.why{color:var(--y);font-size:12px}
.charts{flex:1;display:grid;grid-template-columns:1fr 1fr;gap:10px;min-height:0}
.ch{position:relative;min-height:0}.ch span{position:absolute;top:-2px;left:40px;font-size:12px;color:var(--mut)}
</style></head><body>
<div id="strip"><span class="brand">WAN QUALITY</span><span id="pills" style="display:flex;gap:8px;flex-wrap:nowrap;overflow:hidden;flex:1;min-width:0"></span>
<span id="meta"></span></div>
<div id="grid"></div>
<script>
const C=['#60a5fa','#f472b6','#34d399','#fbbf24'];
let data=null,page=0,charts=[],cfg={tiles:4,rotate:20,refresh:60};
const fmt=(v,d=1)=>v==null?'–':(+v).toFixed(d);
const bps=v=>v==null?'–':v>=1e6?(v/1e6).toFixed(1)+' Mb/s':(v/1e3).toFixed(0)+' kb/s';
const col=s=>s>=80?'var(--g)':s>=50?'var(--y)':'var(--r)';
const DEMO=<?= $demo ? 'true' : 'false' ?>;
async function j(u){if(DEMO)u+='&demo=1';const r=await fetch(u,{cache:'no-store'});if(r.status===401){location.reload();throw 0}return r.json()}
async function load(){try{data=await j('api.php?mode=summary');cfg=data.cfg||cfg;pills();}catch(e){}}
function pills(){
  document.getElementById('pills').innerHTML=data.clients.map(c=>`<span class="pill" data-h="${c.hostid}"><span class="dot ${c.level}"></span>${c.name}</span>`).join('');
  document.getElementById('meta').innerHTML=`updated ${new Date(data.ts*1000).toLocaleTimeString()} ${DEMO?'· demo data':'· <a href="?logout">logout</a>'}`;
}
function pages(){
  // problem clients stay pinned; the rest rotate through the remaining tiles
  const prob=data.clients.filter(c=>c.level!=='green'), ok=data.clients.filter(c=>c.level==='green');
  const n=cfg.tiles, fixed=prob.slice(0,n), free=n-fixed.length;
  if(free<=0||!ok.length) return [fixed.length?fixed:ok.slice(0,n)];
  const out=[];for(let i=0;i<ok.length;i+=free) out.push(fixed.concat(ok.slice(i,i+free)));return out;
}
function linkHtml(l,c){
  const tag=l.is_active?`<span class="badge" title="${l.active_inferred?'inferred from traffic':''}">ACTIVE${l.active_inferred?' ~':''}</span>`
    :(c.links.length>1&&c.active_known?'<span class="badge bk">backup</span>':'');
  const best=c.links.length>1&&c.best===l.name?'<span class="badge best">BEST</span>':'';
  return `<div class="lk ${l.is_active?'act':''}"><div class="ln" data-gw="${l.name}">${l.label||l.name} ${tag} ${best}</div>
  <div class="sc" style="color:${col(l.score)}">${l.score}</div>
  <div class="mx"><span>lat <b>${fmt(l.rtt)} ms</b></span><span>jitter <b>${fmt(l.jitter)} ms</b></span><span>loss <b>${fmt(l.loss)}%</b></span>
  <span>throughput <b>${fmt(l.speed,0)} Mb/s</b></span><span>HTTPS <b>${l.https_rate==null?'–':Math.round(l.https_rate*100)+'%'}</b></span>
  <span>now <b>↓ ${bps(l.rx_bps)}${l.bw_down_mbps?' / '+l.bw_down_mbps+'M':''} ↑ ${bps(l.tx_bps)}${l.bw_up_mbps?' / '+l.bw_up_mbps+'M':''}</b></span>${l.why.length?`<span class="why">${l.why.join(', ')}</span>`:''}</div></div>`;
}
async function render(){
  if(!data||!data.clients.length) return;
  const ps=pages(); if(page>=ps.length) page=0; const list=ps[page];
  const n=list.length, cols=n<=1?1:2, rows=Math.ceil(n/cols);
  const g=document.getElementById('grid'); g.style.gridTemplateColumns=`repeat(${cols},1fr)`;g.style.gridTemplateRows=`repeat(${rows},1fr)`;
  charts.forEach(c=>c.destroy());charts=[];
  g.innerHTML=list.map((c,i)=>`<div class="tile ${c.level}"><div class="th"><span class="dot ${c.level}" style="width:14px;height:14px"></span><h2>${c.name}</h2>
   <div class="warn">${(c.tips||[]).slice(0,2).map(t=>'➜ '+t).join('<br>')}</div></div>
   <div class="links" style="grid-template-columns:repeat(${Math.min(c.links.length,2)},1fr)">${c.links.map(l=>linkHtml(l,c)).join('')}</div>
   <div class="charts"><div class="ch"><span>latency 24h (ms)</span><canvas id="r${i}"></canvas></div><div class="ch"><span>loss 24h (%)</span><canvas id="l${i}"></canvas></div></div></div>`).join('');
  document.querySelectorAll('.pill').forEach(p=>p.classList.toggle('on',list.some(c=>c.hostid===p.dataset.h)));
  list.forEach(async(c,i)=>{
    try{const d=await j('api.php?mode=detail&hostid='+c.hostid);
      const lb=Object.fromEntries(c.links.map(l=>[l.name,l.label||l.name]));const rn=s=>Object.fromEntries(Object.entries(s||{}).map(([k,v])=>[lb[k]||k,v]));chart('r'+i,rn(d.series.rtt));chart('l'+i,rn(d.series.loss));
      c.links.forEach(l=>{const a=d.availability[l.name];if(a!=null){/* availability next to the name */
        document.querySelectorAll('.tile')[i]?.querySelectorAll('.ln').forEach(e=>{if(e.dataset.gw===l.name&&!e.querySelector('.av'))e.insertAdjacentHTML('beforeend',`<span class="av" style="color:var(--mut);font-size:12px;font-weight:400">${a}% 24h</span>`)})}});
    }catch(e){}
  });
}
function chart(id,s){
  const el=document.getElementById(id);if(!el)return;
  charts.push(new Chart(el,{type:'line',data:{datasets:Object.entries(s).map(([k,v],n)=>({label:k,data:v.map(p=>({x:p[0],y:p[1]})),borderColor:C[n%4],borderWidth:1.6,pointRadius:0,tension:.25}))},
   options:{animation:false,maintainAspectRatio:false,parsing:false,layout:{padding:{top:18}},
    plugins:{legend:{display:true,position:'bottom',labels:{color:'#8a93ad',boxWidth:10,font:{size:11}}}},
    scales:{x:{type:'linear',ticks:{color:'#5b6482',maxTicksLimit:6,callback:v=>new Date(v).getHours()+'h'},grid:{color:'#1b2238'}},
            y:{beginAtZero:true,ticks:{color:'#5b6482',maxTicksLimit:4},grid:{color:'#1b2238'}}}}}));
}
(async()=>{await load();render();
  setInterval(async()=>{await load();},cfg.refresh*1000);
  setInterval(()=>{page++;render();},cfg.rotate*1000);})();
</script></body></html>
