const {chromium}=require('playwright-core');
const assert=require('node:assert/strict');
(async()=>{
 const browser=await chromium.launch({channel:'chrome',headless:true});
 try {
 const p=await browser.newPage();
 p.setDefaultTimeout(3000);
 await p.route('**/*',r=>{
 const url=new URL(r.request().url());
 if(url.pathname==='/api')return r.fulfill({json:[{id:7,name:'PLA',sku:'P7',views:0,entries:0,adds:0,orders:0}]});
 if(url.pathname==='/traffic.js')return r.fulfill({path:'assets/product-traffic.js'});
 return r.fulfill({contentType:'text/html',body:'<meta charset=utf-8><section id="si-product-traffic"></section><script>window.SI_TRAFFIC={url:"https://shop.test/api",locale:"bg_BG",today:"2026-03-01",user:3}</script><script src="/traffic.js"></script>'});
 });
 await p.goto('https://shop.test/');
 await p.fill('input[type=search]','P7');
 await p.click('.it-results button');
 await p.click('.it-run');
 await p.waitForSelector('tfoot');
 assert.deepEqual(await p.locator('tbody td').allTextContents(),['PLA · P7','0','0','0','0']);
 assert.equal(await p.locator('input[type=date]').first().inputValue(),'2026-01-31');
 console.log('Desktop product traffic passed');
 }finally{await browser.close()}
})().catch(err=>{console.error(err);process.exitCode=1});
