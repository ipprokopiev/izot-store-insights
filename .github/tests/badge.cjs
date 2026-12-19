const fs = require('node:fs'), vm = require('node:vm'), assert = require('node:assert/strict');
const php = fs.readFileSync('includes/class-si-app.php', 'utf8');
const source = php.slice(php.indexOf('const CACHE ='), php.indexOf('<?php\n', php.indexOf("self.addEventListener('fetch'"))).split('<?php\r')[0]
    .replace(/<\?php echo .*?; \?>/g, '"https://shop.test/izot-app/"');
const values = new Map([['token','abc']]), seen = [], messages = [];
const cache = {
    match: async k => values.has(k) ? new Response(values.get(k)) : undefined,
    put: async (k,r) => values.set(k,await r.text()),
    delete: async k => values.delete(k)
};
let windows = [], batch = [];
function worker(supported = true) {
    const handlers = {};
    const self = {
        navigator: supported ? {setAppBadge:n=>seen.push(n),clearAppBadge:()=>seen.push(0)} : {},
        clients:{matchAll:async()=>windows},
        registration:{showNotification:title=>messages.push(title)},
        addEventListener:(key,handler)=>handlers[key]=handler
    };
    vm.runInNewContext(source,{self,Response,caches:{open:async()=>cache},fetch:async()=>({json:()=>batch})});
    return (event='push') => {
        let pending;
        handlers[event]({source:{url:'https://shop.test/izot-app/'},data:'izot-clear-badge',waitUntil:p=>{pending=p}});
        return pending;
    };
}
(async()=>{
    let run=worker();
    batch=Array(5).fill({title:'Order'});
    await run();
    assert.equal(messages.length,4);
    assert.deepEqual(seen,[5]);
    run=worker();
    batch=[{title:'Cart'}];
    await Promise.all([run(),run()]);
    assert.deepEqual(seen,[5,6,7]);
    await run('message');
    assert.equal(values.has('badge-count'),false);
    windows=[{url:'https://shop.test/izot-app/',visibilityState:'visible'}];
    await run();
    await worker(false)();
    assert.deepEqual(seen,[5,6,7,0,0]);
    assert.equal(messages.length,8);
    console.log('Badge tests passed');
})().catch(err=>{console.error(err);process.exitCode=1});
