const {chromium}=require('playwright-core'),assert=require('node:assert/strict');
(async()=>{
 const browser=await chromium.launch({channel:'chrome',headless:true});
 try {
 const p=await browser.newPage();
 p.setDefaultTimeout(3000);
 const errors=[];
 p.on('pageerror',e=>errors.push(e.message));
 let saved=null, fail=false;
 const data={sales:{orders:3,visitors:12,conversion:25,metrics:{total:{value:'45 €'}},chart:{labels:['A','B'],tips:['A','B'],series:{total:[10,35]},currency:'EUR'}},traffic:{orders:[1,2],visitors:[4,8],views:[347,110],revenue:[10,35],totals:{orders:3,visitors:12,views:16,revenue:'45 €'}}};
 await p.route('**/*',r=>{
  const path=new URL(r.request().url()).pathname;
  if(path==='/save'){
   if(fail)return r.fulfill({status:500,json:{}});
   saved=r.request().postDataJSON();return r.fulfill({json:saved});
  }
  if(path==='/charts')return r.fulfill({json:data});
  if(path==='/graphs.js'||path==='/graphs.css')return r.fulfill({path:'assets'+path});
  return r.fulfill({contentType:'text/html',body:'<meta charset=utf-8><link href="/graphs.css" rel="stylesheet"><div id="iz-graphs" class="iz-graphs"></div><script>window.IZOT_GRAPHS='+JSON.stringify({locale:'bg-BG',url:'/charts',settingsUrl:'/save',charts:saved})+'</script><script src="/graphs.js"></script>'});
 });
 const click=s=>p.locator(s).click();
 await p.goto('https://shop.test/');
 await click('[data-iz=traffic]');
 await p.waitForSelector('.iz-order-axis');
 assert.deepEqual(await p.locator('.iz-plot rect').evaluateAll(rs=>rs.map(r=>+r.getAttribute('height'))),[25,50]);
 assert((await p.locator('.iz-axis').textContent()).includes('347'));
 await click('[data-iz=sales]');
 await click('[data-settings]');
 await p.selectOption('dialog select','bar');
 for(const [k,i] of [['views',2],['sales',1],['summary',0],['traffic',1]])await click('input[name="'+k+'"][value="'+i+'"]');
 fail=true;
 await click('dialog [type=submit]');
 await p.getByText('Неуспешен запис.',{exact:false}).waitFor();
 fail=false;
 await click('dialog [type=submit]');
 await p.waitForSelector('.iz-plot rect');
 await p.reload();
 await p.waitForSelector('.iz-plot rect');
 assert.equal(await p.locator('[data-iz=audience],[data-iz=gross]').count(),0);
 assert.equal(await p.locator('.iz-summary div').count(),2);
 await click('[data-iz=traffic]');
 await p.waitForSelector('.iz-legend');
 assert.equal(await p.locator('.iz-plot rect').count(),6);
 assert.equal(await p.locator('.iz-order-axis').textContent(),'Поръчки · 0–4');
 assert.deepEqual(await p.locator('.iz-plot rect[fill="#d27a27"]').evaluateAll(rs=>rs.map(r=>+r.getAttribute('height'))),[25,50]);
 assert((await p.locator('.iz-tip').textContent()).includes('Поръчки 2'));
 await click('.iz-legend [data-iz="2"]');
 await p.waitForSelector('.iz-order-axis',{state:'detached'});
 await click('.iz-legend [data-iz="2"]');
 await p.waitForSelector('.iz-order-axis');
 assert.equal(await p.locator('.iz-tip span').count(),3);
 assert(!(await p.locator('.iz-body').innerText()).includes('Прегледи'));
 await p.setViewportSize({width:320,height:680});
 await click('[data-settings]');
 assert(await p.locator('dialog').evaluate(el=>el.scrollWidth<=el.clientWidth));
 await click('dialog [data-close]');
 assert.deepEqual(errors,[]);
 console.log('Chart preferences passed');
 }finally{await browser.close()}
})().catch(err=>{console.error(err);process.exitCode=1});
