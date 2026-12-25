const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const { createPhp } = require('../util/php.js');
const { createHandler } = require('../util/handler.js');
const { directory } = require('../util/phpRuntime.js');

const settings = { DATABASE: 'shop', USERNAME: 'user', PASSWORD: 'secret', HOST: 'db.example.test' };
const withPhp = { skip: !fs.existsSync(path.join(directory, 'php')) && 'the bundled PHP is not installed' };
const wait = ms => new Promise(resolve => setTimeout(resolve, ms));

function folder(t, files) {
    const root = fs.mkdtempSync(path.join(os.tmpdir(), 'php-test-'));
    t.after(() => fs.rmSync(root, { recursive: true, force: true }));
    for (const [name, content] of Object.entries(files)) {
        fs.writeFileSync(path.join(root, name), content, { mode: 0o755 });
    }
    return root;
}

// The real PHP with a site made of these files.
function site(t, files) {
    const php = createPhp({ documentRoot: folder(t, files) });
    t.after(async () => (await php.start()).stop());
    const handler = createHandler({ php, prepare() {}, env: settings });
    return { php, handler, get: (url, event) => handler({ httpMethod: 'GET', path: url, headers: { host: 'shop.example.test' }, ...event }) };
}

// A program in place of PHP.
function pretend(t, script) {
    return createPhp({ documentRoot: '/', directory: folder(t, { php: `#!/bin/sh\n${script}\n` }) });
}

test('a request reaches PHP the way it was sent', withPhp, async t => {
    const { get } = site(t, { 'index.php': `<?php
        header('Content-Type: application/json');
        echo json_encode([$_SERVER['REQUEST_METHOD'], $_SERVER['REQUEST_URI'], $_SERVER['HTTP_HOST'], $_GET,
            file_get_contents('php://input'), $_SERVER['HTTP_CART_TOKEN'] ?? null, $_SERVER['HTTP_ACCEPT_ENCODING'] ?? null]);` });
    const response = await get('/wp-json/products?search=%C5%82%C3%B3d%C5%BA&page=2', {
        httpMethod: 'POST',
        headers: { host: 'shop.example.test', 'cart-token': 'abc', 'accept-encoding': 'gzip', connection: 'keep-alive', 'transfer-encoding': 'chunked' },
        body: Buffer.from('{"name":"łódź"}').toString('base64'),
        isBase64Encoded: true,
    });
    assert.equal(response.statusCode, 200);
    assert.deepEqual(JSON.parse(response.body), ['POST', '/wp-json/products?search=%C5%82%C3%B3d%C5%BA&page=2',
        'shop.example.test', { search: 'łódź', page: '2' }, '{"name":"łódź"}', 'abc', null]);
    const plain = JSON.parse((await get('/', { httpMethod: 'PUT', body: 'as it is' })).body);
    assert.deepEqual([plain[0], plain[4]], ['PUT', 'as it is']);
});

test('an address cannot lead anywhere but to PHP', withPhp, async t => {
    const { get } = site(t, { 'index.php': '<?php echo $_SERVER["REQUEST_URI"];' });
    for (const [address, expected] of [['//evil/x', '//evil/x'], ['@evil/x', '/@evil/x'], ['http://evil/x', '/http://evil/x'], ['/a/../b', '/b']]) {
        assert.equal((await get(address)).body, expected);
    }
});

test('the answer comes back with its status, headers and every cookie', withPhp, async t => {
    const { get } = site(t, { 'index.php': `<?php http_response_code(404); header('X-Own: yes');
        setcookie('one', '1'); setcookie('two', '2'); echo 'zażółć gęślą jaźń';` });
    const response = await get('/');
    assert.equal(response.statusCode, 404);
    assert.equal(response.headers['x-own'], 'yes');
    assert.deepEqual(response.headers['set-cookie'], ['one=1', 'two=2']);
    assert.equal(response.isBase64Encoded, false);
    assert.equal(response.body, 'zażółć gęślą jaźń');
    for (const name of ['connection', 'host', 'cache-control']) assert.ok(!(name in response.headers), name);
});

test('bytes that are no text arrive unchanged, static files may be cached', withPhp, async t => {
    const bytes = Buffer.from([0x89, 0x50, 0x4e, 0x47, 0x00, 0xff, 0xfe, 0x0a]);
    const { get } = site(t, { 'dot.png': bytes });
    const response = await get('/dot.png');
    assert.equal(response.isBase64Encoded, true);
    assert.deepEqual(Buffer.from(response.body, 'base64'), bytes);
    assert.match(response.headers['cache-control'], /s-maxage=86400/);
});

test('a slow request does not hold up the others', withPhp, async t => {
    const { get } = site(t, { 'slow.php': '<?php usleep(400000); echo "slow";' });
    await get('/slow.php');
    const from = Date.now();
    const responses = await Promise.all([1, 2, 3, 4, 5].map(() => get('/slow.php')));
    assert.ok(responses.every(response => response.body === 'slow'));
    assert.ok(Date.now() - from < 700, `took ${Date.now() - from} ms, one of them waited for another`);

    // More requests than PHP has processes: none is lost, and none waits twice.
    const more = await Promise.all(Array.from({ length: 10 }, () => get('/slow.php')));
    assert.ok(more.every(response => response.body === 'slow'));
    assert.ok(Date.now() - from < 1600, `took ${Date.now() - from} ms`);
});

test('after a crash the request fails, and the next one starts PHP again', withPhp, async t => {
    t.mock.method(console, 'error', () => {});
    const { php, get } = site(t, { 'index.php': '<?php echo "alive";', 'slow.php': '<?php sleep(5);' });
    assert.equal((await get('/')).body, 'alive');
    const lost = get('/slow.php');
    await wait(200);
    process.kill((await php.start()).pid, 'SIGKILL');
    const response = await lost;
    assert.equal(response.statusCode, 502);
    assert.equal(response.headers['cache-control'], 'no-store');
    await wait(100);
    assert.equal((await get('/')).body, 'alive');
});

test('what PHP complains about is logged, its talk about connections is not', withPhp, async t => {
    const log = t.mock.method(console, 'error', () => {});
    const { get } = site(t, { 'index.php': '<?php error_log("the shop has a problem"); echo "ok";' });
    await get('/');
    await get('/');
    await wait(100);
    const lines = log.mock.calls.flatMap(call => String(call.arguments[0]).split('\n'));
    assert.equal(lines.length, 2, lines.join('\n'));
    for (const line of lines) assert.match(line, /the shop has a problem/);
});

test('a PHP with known security holes gets no request', async t => {
    t.mock.method(console, 'error', () => {});
    for (const version of ['8.3.33', '8.3.36-dev', '7.4.33']) {
        const php = pretend(t, `echo "[Fri Dec 25 12:00:00 2026] PHP ${version} Development Server (http://127.0.0.1:8000) started" >&2; exec sleep 60`);
        let sent = 0;
        const handler = createHandler({ php: { ...php, send() { sent++; } }, prepare() {}, env: settings });
        for (const response of await Promise.all([handler({ path: '/wp-login.php' }), handler({ path: '/' })])) {
            assert.equal(response.statusCode, 503);
            assert.equal(response.headers['cache-control'], 'no-store');
            assert.equal(response.headers['vercel-cdn-cache-control'], 'no-store');
            assert.equal(response.headers['retry-after'], '300');
            assert.ok(!response.body.includes(version));
        }
        await assert.rejects(php.start(), /is not a verified fixed release/);
        assert.equal(sent, 0);
    }
});

test('a PHP that does not start says why', async t => {
    await assert.rejects(pretend(t, 'echo "Failed to listen" >&2; exit 1').start(), /did not start \(code 1\)\. Failed to listen/);
    await assert.rejects(createPhp({ documentRoot: '/', directory: '/nowhere' }).start(), /ENOENT/);
});

test('without the settings of the database neither files nor PHP are touched', async () => {
    const fail = () => { throw new Error('touched'); };
    const handler = createHandler({ php: { start: fail, send: fail }, prepare: fail, env: {} });
    assert.equal((await handler({ path: '/' })).statusCode, 503);
});
