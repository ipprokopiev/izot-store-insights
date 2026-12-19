const fs = require('node:fs'), vm = require('node:vm'), assert = require('node:assert/strict');
const source = fs.readFileSync('assets/app/app.js', 'utf8');
let calls = 0, fail = false, timer, renders = 0, now = 100000;
const app = {
    window: {addEventListener() {}}, document: {documentElement: {style:{}, classList:{toggle(){}}}, addEventListener() {}, getElementById: () => ({addEventListener(){}, querySelector: () => ({}), classList: {contains: () => false}})},
    history: {}, location: {hash: '#/live'}, Date: {now: () => now},
    fetch: async () => {
        calls++;
        if (fail) throw Error();
        return {ok:true, headers:{get: () => 'application/json'}, json: async () => ({online:0, list:[]})};
    },
    setTimeout: (fn, ms) => {timer = {fn, ms}},
    clearTimeout: () => {}, rendered: () => renders++
};
vm.runInNewContext(source.slice(0, source.indexOf('window.addEventListener(\'hashchange\'')) +
    'failed = () => {}; frame = rendered; load = () => {}; Object.assign(window, {api,live}); })();', app);
const {api, live} = app.window;
async function tick() {
    now += timer.ms;
    timer.fn();
    await new Promise(resolve => setImmediate(resolve));
}
(async () => {
    await Promise.all(Array.from({length:10}, () => api('/orders', {page:1})));
    assert.equal(calls, 1);
    await Promise.all([api('/orders', {page:1}), api('/orders', {page:2})]);
    assert.equal(calls, 3);
    await Promise.all([api('/action', null, {}), api('/action', null, {})]);
    assert.equal(calls, 5);
    fail = true;
    await assert.rejects(api('/live'));
    fail = false;
    await api('/live');
    assert.equal(calls, 7);
    live();
    assert.equal(timer.ms, 30000);
    await tick();
    assert.equal(timer.ms, 60000);
    await tick();
    assert.equal(renders, 1);
    app.document.hidden = true;
    await tick();
    assert.equal(calls, 9);
    app.document.hidden = false;
    fail = true;
    await tick();
    assert.equal(timer.ms, 120000);
    console.log('Request and polling tests passed');
})().catch(err => {console.error(err); process.exitCode = 1});
