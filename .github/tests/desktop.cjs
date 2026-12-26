// Run from the repository root with playwright-core and Chrome.
const {chromium}=require('playwright-core');
const fs=require('node:fs'),assert=require('node:assert/strict');
const wp=process.env.SI_WP_STYLES;
const labels=['Преглед','Графики','На живо','Продажби','Колички','Продукти','Аудитория','Страници','Източници','Ключови думи','AI видимост','Блокиране','Прехвърляне','Настройки'];
const icons=['chart-area','chart-line','visibility','chart-bar','cart','products','groups','media-document','share','search','lightbulb','shield','migrate','admin-generic'];
const content=active=>`<meta charset="utf-8">
${wp?['wp-includes/css/dashicons.min','wp-admin/css/common.min','wp-admin/css/forms.min','wp-includes/css/buttons.min','wp-admin/css/list-tables.min'].map(path=>'<link rel="stylesheet" href="/wp/'+path+'.css">').join(''):''}
<link rel="stylesheet" href="/assets/graphs.css"><link rel="stylesheet" href="/assets/admin.css">
<style>body{background:#f3f4f7;margin:0;padding:0 20px} .wrap{margin:0} ul{list-style:none} *{box-sizing:border-box}</style>
<body class="wp-admin"><div class="wrap si-wrap si-app">
<header class="si-header"><h1 class="si-brand"><span class="dashicons dashicons-chart-area"></span><span><b>IZOT</b> Insights</span><span class="si-version">v3.6.8</span></h1>
<div class="si-header-actions"><a class="si-pill-link si-online" href="#"><span class="si-live-dot"></span>12 онлайн</a><a class="si-pill-link" href="#">Какво ново</a><a class="si-pill-link" href="#"><span class="dashicons dashicons-smartphone"></span>Приложение</a></div></header>
<nav class="si-nav" data-more="Още"><ul>${labels.map((label,i)=>'<li><a href="/'+i+'" '+(i===active?'aria-current="page" class="is-current"':'')+'><span class="dashicons dashicons-'+icons[i]+'"></span><span class="si-nav-label">'+label+'</span>'+(i===2?'<span class="si-nav-badge is-live">12</span>':i===4?'<span class="si-nav-badge">5</span>':'')+'</a></li>').join('')}</ul></nav>
<div class="si-report-head"><h2>${labels[active]}</h2><div class="si-toolbar">${active===1?'':'<div class="si-segment">'+['Днес','24 часа','7 дни','30 дни','90 дни','365 дни'].map((l,i)=>'<a href="#" class="'+(i===3?'is-current':'')+'">'+l+'</a>').join('')+'</div>'}<details class="si-cc"><summary class="si-cc-btn">Всички държави ▾</summary></details></div></div>
<main class="si-main">${active===1?'<div class="si-panel"><div id="iz-graphs" class="iz-graphs"></div></div>':`
<div class="si-cards" style="--si-n:4">${['Посетители','Преглеждания','Поръчки','Приходи'].map((l,i)=>'<div class="si-card"><span class="si-card-label">'+l+'</span><span class="si-card-row"><span class="si-card-value">'+['1 289','5 168','76','4 811,32 €'][i]+'</span></span><span class="si-card-note">За избрания период</span></div>').join('')}</div>
<h2>Продукти</h2><div class="si-table-wrap"><table class="widefat si-table striped"><thead><tr><th>Продукт</th><th class="si-num">Преглеждания</th><th class="si-num">Добавяния</th><th class="si-num">Поръчки</th></tr></thead><tbody>${['Bambu Lab A1','Bambu Lab P2S','PLA Basic Black','PLA Matte White'].map((l,i)=>'<tr><td>'+l+'</td><td class="si-num">' +[345,298,114,89][i]+'</td><td class="si-num">' +[71,45,21,14][i]+'</td><td class="si-num">' +[32,24,12,8][i]+'</td></tr>').join('')}</tbody></table></div>`}</main></div>
<script src="/nav.js"></script><script src="/assets/graphs.js"></script>`;
(async()=>{
 const browser=await chromium.launch({channel:'chrome',headless:true});
 try {
 const p=await browser.newPage({viewport:{width:1240,height:740}});
 const errors=[];p.on('pageerror',e=>errors.push(e.message));p.setDefaultTimeout(2500);
 await p.route('**/*',r=>{
 const path=new URL(r.request().url()).pathname;
 if(path.startsWith('/wp/')&&wp)return r.fulfill({path:wp+path.slice(3)});
 if(path.startsWith('/assets/'))return r.fulfill({path:'.'+path});
 if(path==='/nav.js')return r.fulfill({contentType:'text/javascript',body:fs.readFileSync('assets/admin.js','utf8').match(/\/\* Keep the current report[^]*?\n\}\)\(\);/)[0]});
 return r.fulfill({contentType:'text/html',body:content(+path.slice(1))});
 });
 await p.goto('https://shop.test/0');
 await p.evaluate(()=>document.fonts.ready);
 if(wp)await p.screenshot({path:'../desktop-overview.png'});
 await p.click('.si-overflow summary');
 if(wp)await p.screenshot({path:'../desktop-menu.png'});
 await p.locator('.si-overflow a').last().focus();
 await p.keyboard.press('Escape');
 assert.equal(await p.locator('.si-overflow[open]').count(),0);
 await p.click('.si-overflow summary');
 await p.locator('.si-overflow a').last().click();
 await p.waitForURL('**/13');
 for(const width of [810,390,1440,1920,1024]){
 await p.setViewportSize({width,height:760});
 await p.evaluate(()=>new Promise(resolve=>requestAnimationFrame(()=>requestAnimationFrame(()=>resolve()))));
 assert.equal(await p.locator('.si-nav a').count(),14);
 assert(await p.locator('.si-nav>ul [aria-current]').isVisible());
 assert(await p.locator('.si-nav').evaluate(n=>n.scrollWidth<=n.clientWidth+1));
 }
 await p.setViewportSize({width:1240,height:830});
 await p.goto('https://shop.test/1');
 await p.evaluate(()=>{
 const labels=Array.from({length:16},(_,i)=>(i+1)+' дек.');
 const views=[265,287,100,159,165,148,205,158,246,226,240,312,347,206,190,224];
 const render=data=>window.IZOTGraphs(document.querySelector('.iz-graphs'),{locale:'bg-BG',period:'month',state:{view:'traffic'},data});
 const data={
 sales:{chart:{labels,tips:labels,currency:'EUR'}},traffic:{views,visitors:views.map(n=>Math.round(n/3)),orders:[1,4,4,1,1,3,2,2,6,0,3,2,4,3,5,4],revenue:[540,149,220,23,58,224,70,169,670,0,411,26,287,74,516,238],totals:{}}};
 const t=data.traffic;
 for(const k of ['visitors','views','orders','revenue']) t.totals[k]=t[k].reduce((a,b)=>a+b,0);
 t.totals.revenue=t.totals.revenue.toLocaleString('bg-BG',{minimumFractionDigits:2})+' €';
 render(data);
 });
 await p.waitForSelector('.iz-order-axis');
 if(wp)await p.screenshot({path:'../desktop-graphs.png'});
 assert.deepEqual(errors,[]);
 console.log('Desktop navigation and charts passed');
 }finally{await browser.close()}
})().catch(err=>{console.error(err);process.exitCode=1});
