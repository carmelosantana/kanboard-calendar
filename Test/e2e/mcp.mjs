// The agenda tool against the calendar page's own feed. Started by mcp.sh.
import {readFileSync} from 'node:fs';
import assert from 'node:assert/strict';

const seed = JSON.parse(readFileSync(process.argv[2], 'utf8'));
const origin = 'http://127.0.0.1:' + Number(process.env.MCP_TEST_PORT);
const [one, two] = seed.tasks;

async function rpc(as, method, params = {}) {
    const res = await fetch(origin + '/mcp', {
        method: 'POST', redirect: 'error', signal: AbortSignal.timeout(60000),
        headers: {'Content-Type': 'application/json', Authorization: 'Bearer ' + seed.tokens[as]},
        body: JSON.stringify({jsonrpc: '2.0', id: 1, method, params})
    });
    assert.equal(res.status, 200, method + ' HTTP ' + res.status);
    return res.json();
}
async function call(as, name, args) {
    const {result, error} = await rpc(as, 'tools/call', {name, arguments: args});
    if (error) return {error: error.message};
    return result.isError ? {error: result.content[0].text} : JSON.parse(result.content[0].text);
}

// A signed-in web session, without a browser.
async function signIn(name) {
    const jar = {};
    const go = async (url, options = {}) => {
        const res = await fetch(new URL(url, origin), {redirect: 'manual', ...options,
            headers: {...options.headers, Cookie: Object.entries(jar).map(pair => pair.join('=')).join('; ')}});
        for (const cookie of res.headers.getSetCookie()) {
            const [, key, value] = cookie.match(/^([^=]+)=([^;]*)/);
            jar[key] = value;
        }
        return res;
    };
    const login = await (await go('/?controller=AuthController&action=login')).text();
    const csrf_token = login.match(/name="csrf_token" value="([^"]+)"/)[1];
    const res = await go('/?controller=AuthController&action=check', {
        method: 'POST', body: new URLSearchParams({csrf_token, username: name, password: seed.users[name].password})
    });
    assert.equal(res.status, 302, name + ' did not sign in');
    return go;
}

const week = {from: '2031-07-14', to: '2031-07-20'};
const agenda = (as, args = {}) => call(as, 'calendar_agenda', {action: 'list', ...week, ...args});
const ids = reply => reply.tasks.map(({task_id}) => task_id);

for (const as of ['reader', 'both']) {
    const tool = (await rpc(as, 'tools/list')).result.tools.find(({name}) => name === 'calendar_agenda');
    assert.equal(tool.annotations.title, 'Calendar agenda of due tasks');
    assert.equal(tool.annotations.readOnlyHint, true);
    const bytes = JSON.stringify(tool.inputSchema).length;
    assert.ok(bytes < 5000);
    console.log('PASS', as, 'token sees calendar_agenda, schema', bytes, 'bytes');
}

const web = await signIn('both');
async function calendar() {
    const res = await web('/?' + new URLSearchParams({controller: 'CalendarController', action: 'events', plugin: 'CalendarPlugin', start: '2031-07-14', end: '2031-07-21'}));
    assert.equal(res.status, 200);
    return (await res.json()).map(({id}) => id);
}
const due = await agenda('reader');
assert.deepEqual(due, {tasks: [
    {task_id: one, title: 'Due in One', project_id: seed.projects[0], project: 'One', column: 'Backlog', assignee: null, due: '2031-07-14T23:30:00-04:00', is_open: true, overdue: false, estimated_hours: 0},
    {task_id: two, title: 'Due in Two', project_id: seed.projects[1], project: 'Two', column: 'Backlog', assignee: null, due: '2031-07-15T09:00:00-04:00', is_open: true, overdue: false, estimated_hours: 0},
], timezone: 'America/New_York', next_offset: null});
assert.deepEqual(await calendar(), ids(due));
assert.deepEqual(ids(await agenda('reader', {to: '2031-07-14'})), [one]);
assert.deepEqual(ids(await agenda('reader', {project_id: seed.projects[1]})), [two]);
const page = await agenda('reader', {limit: 1});
assert.deepEqual([ids(page), page.next_offset], [[one], 1]);
assert.deepEqual(ids(await agenda('reader', {limit: 1, offset: 1})), [two]);
console.log('PASS one call lists both projects in the caller\'s days, as the calendar does; project filter and pages work');

assert.deepEqual(ids(await agenda('one')), [one]);
assert.deepEqual(ids(await agenda('stranger')), []);
const denied = {error: 'Access denied'};
assert.deepEqual(await agenda('one', {project_id: seed.projects[1]}), denied);
assert.deepEqual(await agenda('stranger', {project_id: seed.projects[0]}), denied);
assert.deepEqual(await agenda('both', {project_id: 99999}), denied);
const bad = [{from: 'today'}, {from: '2031-02-31'}, {to: '2031-07-13'}, {to: '2032-07-15'}, {limit: 201}];
for (const args of bad) assert.ok((await agenda('both', args)).error, JSON.stringify(args));
console.log('PASS other projects are left out or denied, and', bad.length, 'bad ranges and limits are refused');

const moved = await call('both', 'task_write', {action: 'set_due', task_id: one, due_date: '2031-08-14'});
assert.ok(!moved?.error, JSON.stringify(moved));
assert.deepEqual(ids(await agenda('reader')), [two]);
assert.deepEqual(await calendar(), [two]);
assert.deepEqual(ids(await agenda('reader', {from: '2031-08-14', to: '2031-08-14'})), [one]);
const closed = await call('both', 'close_task', {task_id: two});
assert.ok(!closed?.error, JSON.stringify(closed));
assert.deepEqual(ids(await agenda('reader')), []);
assert.deepEqual(ids(await agenda('reader', {open_only: false})), [two]);
console.log('PASS a task moved with task_write leaves the week, and a closed one needs open_only false');
