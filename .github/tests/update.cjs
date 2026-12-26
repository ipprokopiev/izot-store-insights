const {chromium}=require('playwright-core');
const fs=require('node:fs'),assert=require('node:assert/strict');
const html=require('node:child_process').execFileSync(process.env.PHP_BINARY||'php',['.github/tests/update.php','--html'],{encoding:'utf8'});
const source=fs.readFileSync('assets/admin.js','utf8');
(async()=>{
 const browser=await chromium.launch({channel:'chrome',headless:true});
 try {
  const page=await browser.newPage();
  page.setDefaultTimeout(3000);
  const calls=[];
  await page.route('**/*',route=>{
   const request=route.request();
   if(request.method()==='POST'){
    const params=Object.fromEntries(new URLSearchParams(request.postData()));
    calls.push(params);
    return route.fulfill({json:calls.length===1?{success:false,data:{errorCode:'unable_to_connect_to_filesystem',errorMessage:'Retry'}}:{success:true,data:{plugin:params.plugin}}});
   }
   return route.fulfill({contentType:'text/html',body:'<meta charset=utf-8><div class="si-app">'+html+'</div><script>window.ajaxurl="/admin-ajax.php";'+source.slice(source.indexOf('/* Run the native WordPress updater'))+'</script>'});
  });
  await page.goto('https://shop.test/updates');
  const button=page.getByRole('button',{name:'Обнови сега'});
  await button.evaluate(b=>{b.click();b.click()});
  await page.waitForSelector('.si-update-fallback');
  assert.equal(calls.length,1);
  assert.deepEqual(calls[0],{action:'update-plugin',plugin:'store-insights/store-insights.php',slug:'store-insights',_ajax_nonce:'test-updates'});
  await button.click();
  await page.waitForURL('**/admin?tab=settings&section=changelog');
  assert.equal(calls.length,2);
  console.log('Update failure, retry and redirect passed');
 }finally{await browser.close()}
})().catch(err=>{console.error(err);process.exitCode=1});
