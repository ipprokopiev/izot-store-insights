const {chromium}=require('playwright-core');
const assert=require('node:assert/strict');
(async()=>{
 const browser=await chromium.launch({channel:'chrome',headless:true});
 try {
 const p=await browser.newPage();
 p.setDefaultTimeout(3000);
 await p.route('**/*',r=>{
 const url=new URL(r.request().url());
 if(url.pathname==='/vendor/exceljs.min.js')return r.fulfill({path:'assets/vendor/exceljs.min.js'});
 if(url.pathname==='/api/product-groups')return r.fulfill({json:r.request().method()==='POST'?[{name:'Test',ids:[7]}]:[]});
 if(url.pathname==='/api/product-traffic' && url.searchParams.get('mode')==='options')return r.fulfill({json:{brands:[],categories:[]}});
 if(url.pathname==='/api/product-traffic')return r.fulfill({json:[{id:7,name:'PLA',sku:'P7',views:200,entries:0,adds:20,orders:1,revenue:45,currency:'EUR',buyers:1,adders:4,series:{'2026-02-01':{views:200}}}]});
 if(url.pathname==='/traffic.js')return r.fulfill({path:'assets/product-traffic.js'});
 return r.fulfill({contentType:'text/html',body:'<meta charset=utf-8><section id="si-product-traffic"></section><script>window.SI_TRAFFIC={url:"https://shop.test/api/product-traffic",locale:"bg_BG",today:"2026-03-01",user:3}</script><script src="/traffic.js"></script>'});
 });
 await p.goto('https://shop.test/');
 await p.fill('input[type=search]','P7');
 await p.click('.it-results button');
 await p.click('summary');
 await p.fill('.it-name','Test');
 await p.click('.it-save');
 await p.waitForSelector('.it-groups option[value=Test]',{state:'attached'});
 await p.selectOption('.it-groups','');
 assert.equal(await p.locator('.it-picked button').count(),0);
 await p.selectOption('.it-groups','Test');
 await p.waitForSelector('.it-picked button');
 await p.check('.it-compare');
 await p.click('.it-run');
 await p.waitForSelector('tfoot');
 assert.equal(await p.locator('tbody .it-weak').count(),2);
 assert.equal(await p.locator('.it-bars button').count(),1);
 const pending=p.waitForEvent('download');
 await p.click('.it-export');
 const download=await pending;
 const book=new (require('exceljs').Workbook)();
 await book.xlsx.readFile(await download.path());
 const sheet=book.worksheets[0];
 assert.equal(sheet.rowCount,3);
 assert.deepEqual(sheet.getRow(2).values.slice(7,11),[45,.005,.1,.25]);
 assert.equal(await p.locator('input[type=date]').first().inputValue(),'2026-01-31');
 console.log('Desktop product traffic passed');
 }finally{await browser.close()}
})().catch(err=>{console.error(err);process.exitCode=1});
