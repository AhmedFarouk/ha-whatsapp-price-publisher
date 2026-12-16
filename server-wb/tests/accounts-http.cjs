const assert = require('node:assert/strict');

const base = 'http://127.0.0.1:43817/';
const setupKey = process.env.HA_TEST_SETUP_KEY;
const password = 'isolated-test-password-330';

function session() {
    let cookie, csrf;
    return {
        async request(action, expected, body = undefined, token = undefined, boundAccount = undefined) {
            const headers = {};
            if (cookie) headers.Cookie = cookie;
            if (csrf) headers['X-CSRF-Token'] = csrf;
            if (token) {headers['X-HA-Token'] = token;headers['X-HA-Protocol']='334';headers['X-HA-Device']='aabbccdd-1234-4321-abcd-123456789abc';if(boundAccount!==undefined)headers['X-HA-Account']=String(boundAccount);}
            if (body !== undefined) headers['Content-Type'] = 'application/json';
            const response = await fetch(base + '?action=' + action, {
                headers, method: body === undefined ? 'GET' : 'POST',
                body: body === undefined ? undefined : JSON.stringify(body)
            });
            const result = await response.json();
            assert.equal(response.status, expected, action + ': ' + (result.error || ''));
            if (response.headers.has('set-cookie')) cookie = response.headers.get('set-cookie').split(';')[0];
            if (result.csrf) csrf = result.csrf;
            return result;
        }
    };
}

(async () => {
    const owner = session(), member = session(), worker = session(), guest = session();
    assert.equal((await owner.request('session', 200)).setup, true);
    assert.equal((await owner.request('setup', 200, { key: setupKey, username: 'test-owner', password })).account.id, 1);
    assert.equal((await owner.request('account_create', 201, { username: 'test-member', password })).account.id, 2);
    await member.request('session', 200);
    assert.equal((await member.request('login', 200, { username: 'test-member', password })).account.id, 2);
    await member.request('accounts', 403);
    await member.request('account_create', 403, { username: 'test-denied', password });
    await guest.request('state', 401);
    await guest.request('bridge_pair', 403, {});
    const first = (await owner.request('bridge_pair', 200, {})).token;
    const second = (await member.request('bridge_pair', 200, {})).token;
    assert.notEqual(first, second);
    assert.equal((await worker.request('worker_status', 200, { accountId: 2 }, first)).accountId, 1);
    assert.equal((await worker.request('worker_status', 200, { accountId: 1 }, second)).accountId, 2);
    await worker.request('worker_status', 401, {}, 'f'.repeat(64));
    await worker.request('worker_chats', 200, { names: ['Owner-only test'], accountId: 2 }, first,1);
    await worker.request('worker_chats',403,{names:['wrong account']},first,2);
    await worker.request('worker_chats',403,{names:['missing account']},first);
    assert.deepEqual((await owner.request('bridge_state', 200)).chats, ['Owner-only test']);
    assert.deepEqual((await member.request('bridge_state', 200)).chats, []);
    const rotated = (await member.request('bridge_pair', 200, {})).token;
    await worker.request('worker_status', 401, {}, second);
    assert.equal((await worker.request('worker_status', 200, {}, rotated)).accountId, 2);
    assert.equal((await worker.request('worker_status', 200, {}, first)).accountId, 1);
    await member.request('logout', 200, {});
    await member.request('state', 401);
    console.log('PASS fresh setup, independent login sessions, manager authorization, CSRF, worker ownership, isolated chats, per-account rotation, logout');
})().catch(error => { console.error(error); process.exitCode = 1; });
