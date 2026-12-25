const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const { compile, copySite } = require('../util/build-wordpress.js');
const { createPhp } = require('../util/php.js');
const { directory } = require('../util/phpRuntime.js');

const withPhp = { skip: !fs.existsSync(path.join(directory, 'php')) && 'the bundled PHP is not installed' };

function folder(t, files = {}) {
    const root = fs.mkdtempSync(path.join(os.tmpdir(), 'build-test-'));
    t.after(() => fs.rmSync(root, { recursive: true, force: true }));
    for (const [name, content] of Object.entries(files)) {
        fs.mkdirSync(path.dirname(path.join(root, name)), { recursive: true });
        fs.writeFileSync(path.join(root, name), content);
    }
    return root;
}

test('the copy has everything that PHP reads, and is light', t => {
    const big = 'x'.repeat(30_000);
    const from = folder(t, {
        'index.php': `<?php // ${big}`,
        'wp-admin/css/big.css': big, 'wp-admin/css/small.css': 'a{}', 'wp-admin/images/big.svg': big,
        'wp-content/uploads/2026/photo.jpg': big, 'wp-content/plugins/one/uploads/readme.txt': big,
        'wp-content/plugins/one/languages/one.pot': big, 'wp-content/plugins/one/app.js': big,
    });
    const to = path.join(folder(t, { 'site/left-over.php': '' }), 'site');
    copySite(from, to);
    const sizes = fs.readdirSync(to, { recursive: true, withFileTypes: true }).filter(entry => entry.isFile())
        .map(entry => path.join(entry.parentPath, entry.name)).map(file => [path.relative(to, file), fs.statSync(file).size]);
    assert.deepEqual(Object.fromEntries(sizes), {
        'index.php': 30_009,
        'wp-admin/css/big.css': 0, 'wp-admin/css/small.css': 3, 'wp-admin/images/big.svg': 30_000,
        'wp-content/plugins/one/uploads/readme.txt': 30_000, 'wp-content/plugins/one/app.js': 0,
    });
});

test('PHP uses the code that was compiled before it started', withPhp, async t => {
    const site = folder(t, {
        'index.php': '<?php require "early.php"; require "one.php"; require "two.php"; echo Early::NAME, who(), " ", __DIR__;',
        // Including a file declares its classes even when it returns before them.
        'early.php': '<?php if (!defined("NEVER")) { return; } class Early { const NAME = "class, "; }',
        // The same function in two files, of which only one is used at a time.
        'one.php': '<?php if (true) { function who() { return "one"; } }',
        'two.php': '<?php if (!function_exists("who")) { function who() { return "two"; } }',
        'other/noop.php': '<?php function who() {}',
    });
    const runtime = folder(t);
    for (const name of fs.readdirSync(directory).filter(name => name !== 'compiled')) {
        fs.symlinkSync(path.join(directory, name), path.join(runtime, name));
    }
    assert.equal(compile(site, path.join(runtime, 'compiled')), 5);

    const readable = fs.readdirSync(path.join(runtime, 'compiled'), { recursive: true })
        .every(name => (fs.statSync(path.join(runtime, 'compiled', name)).mode & 0o004) !== 0);
    assert.ok(readable, 'another user can read the compiled code');

    // Whatever is in the files now, PHP does not look.
    for (const name of ['index.php', 'early.php', 'one.php', 'two.php']) fs.writeFileSync(path.join(site, name), 'not compiled');
    const php = createPhp({ documentRoot: site, directory: runtime });
    t.after(async () => (await php.start()).stop());
    await php.start();
    const response = await php.send({ httpMethod: 'GET', path: '/', headers: {} });
    assert.equal(response.body, `class, one ${site}`);
});

test('code with a mistake does not get online', withPhp, t => {
    const site = folder(t, { 'good.php': '<?php echo 1;', 'wp-content/mu-plugins/broken.php': '<?php function {' });
    assert.throws(() => compile(site, path.join(folder(t), 'compiled')), /syntax error.*broken\.php/s);
});
