// Run from the repository root with playwright-core and Chrome installed.
const {chromium}=require('playwright-core'),assert=require('node:assert/strict');
(async()=>{
const browser=await chromium.launch({channel:'chrome',headless:true});
try {
const p=await browser.newPage({viewport:{width:375,height:812},isMobile:true,hasTouch:true});
p.setDefaultTimeout(2500);
const errors=[];
p.on('pageerror',e=>{errors.push(e.message);console.log(e.message)});
const data={generated:'15:36',sales:{title:'Днес',revenue:'1 234,56 €',orders:24,avg:'51,44 €',conversion:3.2,visitors:750,items:38,orders_d:-3,revenue_d:12,latest:[],metrics:{total:{value:'1 234,56 €',d:12}},chart:{currency:'EUR',labels:['10','11'],tips:['10','11'],series:{total:[500,734]}}},traffic:{views:[499,500],orders:[11,13],visitors:[300,450],revenue:[500,734],totals:{views:999,orders:24,visitors:750,revenue:'1 234,56 €'}},visitors:{sources:[],online:4},stock:[],carts:{list:[]}};
let reads=0, charts=null;
await p.route('**/*',r=>{
let path=new URL(r.request().url()).pathname;
if(path.startsWith('/assets/'))return r.fulfill({path:'.'+path});
if(path==='/api/chart-settings'){
    charts=r.request().postDataJSON();
    return r.fulfill({json:charts});
}
if(path.endsWith('/product-traffic')){
    const list=[{id:1,name:'PLA Black',sku:'P1',views:10,entries:3,adds:4,orders:2},{id:2,name:'PLA White',sku:'P2',views:7,entries:1,adds:3,orders:1}];
    return r.fulfill({json:list});
}
if(path.startsWith('/api')){
    reads++;
    const periods=new URL(r.request().url()).searchParams.get('widgets') || '';
    const widgets={};
    if(periods.includes('year'))widgets.year={orders:876,revenue:'45 678,90 €'};
    if(periods.includes('month'))widgets.month={orders:99,revenue:'4 567,89 €'};
    return r.fulfill({json:{...data,widgets}});
}
return r.fulfill({contentType:'text/html',body:`<meta charset=utf-8><meta name="viewport" content="width=device-width, initial-scale=1"><link rel="stylesheet" href="/assets/graphs.css"><link rel="stylesheet" href="/assets/app/app.css"><div id="app"></div><script>window.IZOT_APP={charts:${JSON.stringify(charts)},user:1,scope:'/',locale:'bg-BG',shop:'IZOT',api:'/api',ver:'3.6.0',i18n:{navHome:'Начало',navOrders:'Поръчки',navCarts:'Колички',navStock:'Стока',navMore:'Още',latest:'Последни поръчки',visitors:'Посетители',stock:'Наличности',carts:'Колички',updated:'Обновено',all:'Всички',today:'Днес'}};localStorage.setItem('izot_app_installHidden','1')</script><script src="/assets/graphs.js"></script><link rel="stylesheet" href="/assets/product-traffic.css"><script src="/assets/product-traffic.js"></script><script src="/assets/app/app.js"></script>`})
});
await p.goto('https://shop.test/#/home');
const click=s=>p.locator(s).first().click();
await p.waitForSelector('.dash-grid');
assert(await p.evaluate(()=>document.documentElement.scrollWidth<=innerWidth));
assert.deepEqual(await p.locator('.dash-grid dd').allTextContents(),['1 234,56 €','24','45 678,90 €','876']);
assert.deepEqual(await p.locator('.dash-grid small').allTextContents().then(a=>a.slice(2)),['Тази година','Тази година']);
assert.equal(await p.locator('.dash-stamp').textContent(),'Обновено 15:36');
await p.selectOption('.iz-view-picker','traffic');
await p.waitForSelector('.iz-order-axis');
await p.selectOption('.iz-view-picker','sales');
await p.waitForSelector('.iz-total');
await click('[data-act=customize]');
await p.selectOption('[data-widget="orders2"][data-part="1"]','month');
await p.selectOption('dialog .dash-theme select','dark');
await click('[data-group-toggle=panels]');
await click('[value="panels.graphs"]');
await click('[data-group-toggle=metrics]');
await click('[data-key=metrics][data-index="1"][data-step="-1"]');
await click('[value="metrics.items"]');
await click('[data-save]');
await p.reload();
await p.waitForSelector('.dash-grid');
assert.equal(await p.locator('.dash-grid dt').first().textContent(),'Поръчки');
assert.equal(await p.locator('.dash-grid dt').count(),5);
assert.equal(await p.locator('#iz-graphs').count(),0);
assert.deepEqual((await p.locator('.dash-grid dd').allTextContents()).slice(2,4),['45 678,90 €','99']);
assert.equal(await p.locator('.iz-dark').count(),1);
for(const width of [320,390,430]){
await p.setViewportSize({width,height:740});
assert(await p.evaluate(()=>document.documentElement.scrollWidth<=innerWidth));
}
await click('[data-act=customize]');
await click('[data-reset]');
await click('[data-cancel]');
assert.equal(await p.locator('.dash-grid dt').count(),5);
await click('[data-act=customize]');
await click('[data-reset]');
await click('[data-save]');
await p.waitForSelector('#iz-graphs');
assert.equal(await p.locator('.dash-grid dt').count(),4);
await p.waitForTimeout(300);
let n=reads;
await p.evaluate(()=>{let el=document.querySelector('dt');for(let [type,y] of [['touchstart',200],['touchmove',300],['touchend',300]])el.dispatchEvent(new TouchEvent(type,{bubbles:true,touches:[new Touch({identifier:1,target:el,clientX:80,clientY:y})]}))});
await p.waitForTimeout(300);
assert.equal(reads,n+1);
await p.evaluate(()=>{window.scrollTo(0,250); location.hash='#/visitor/test'});
await p.waitForTimeout(300);
await p.goBack();
await p.waitForTimeout(300);
assert.equal(await p.evaluate(()=>window.scrollY),250);
await p.emulateMedia({colorScheme:'dark'});
await p.waitForSelector('html.iz-dark');
await click('[data-act=customize]');
await p.selectOption('dialog select','light');
await click('[data-save]');
assert.equal(await p.locator('.iz-dark').count(),0);
await click('[data-settings]');
await p.selectOption('.iz-chart-settings select','line');
await click('input[name="views"][value="4"]');
await click('input[name="summary"][value="2"]');
await click('.iz-chart-settings [type=submit]');
await p.waitForSelector('.iz-chart-settings',{state:'detached'});
await p.reload();
await p.waitForSelector('.iz-plot svg');
assert.equal(await p.locator('[data-iz=seo]').count(),0);
assert.equal(await p.locator('.iz-summary div').count(),2);
assert.equal(await p.locator('.iz-plot path[opacity=".11"]').count(),0);
await click('a[href="#/more"]');
await click('a[href="#/productTraffic"]');
for(let i=0;i<2;i++){
    await p.fill('.iz-traffic input[type=search]','PLA');
    await click('.it-results button');
}
await click('.it-run');
await p.waitForSelector('.it-report tfoot');
assert.deepEqual(await p.locator('.it-report tfoot th').allTextContents().then(c=>c.slice(0,5)),['Общо','17','4','7','3']);
await p.setViewportSize({width:320,height:680});
assert(await p.evaluate(()=>document.documentElement.scrollWidth<=innerWidth));
await click('.it-picked button');
assert.equal(await p.locator('.it-report table').count(),0);
await p.reload();
await p.waitForSelector('.it-picked button');
assert.equal(await p.locator('.it-picked button').count(),1);
assert.deepEqual(errors,[]);
console.log('Mobile UI tests passed')
}finally{await browser.close()}
})().catch(e=>{console.error(e);process.exitCode=1})
