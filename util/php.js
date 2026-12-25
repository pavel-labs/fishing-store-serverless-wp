// Starts the bundled PHP once per instance and passes the requests to it.
const fs = require('node:fs');
const http = require('node:http');
const os = require('node:os');
const path = require('node:path');
const { isUtf8 } = require('node:buffer');
const { once } = require('node:events');
const { spawn } = require('node:child_process');

const runtime = require('./phpRuntime.js');
const { tell } = require('./timing.js');

const host = '127.0.0.1';

// PHP answers one request at a time in each process. WordPress mostly waits for
// the database, so a few of them share a processor well, and a slow request does
// not hold up the others that come to the same instance.
const processes = 5;

// Belong to one connection, not to the request or the answer. PHP is asked not
// to compress: Vercel does that on the way to the visitor.
const ofTheConnection = ['connection', 'keep-alive', 'proxy-connection', 'transfer-encoding', 'te',
    'trailer', 'upgrade', 'expect', 'content-length', 'accept-encoding'];

// What PHP's server says about every connection; Vercel logs the requests itself.
const chatter = /^(\[\d+\] )?\[[^\]]+\] (127\.0\.0\.1:\d+ (Accepted|Closing|\[\d{3}\]: \S+ \S+)|PHP \S+ Development Server \(.*\) started)$/;

function report(text) {
    const news = text.split('\n').filter(line => line.trim() && !chatter.test(line));
    if (news.length) console.error(news.join('\n'));
}

function without(names, headers = {}) {
    return Object.fromEntries(Object.entries(headers).filter(([name]) => !names.includes(name.toLowerCase())));
}

// The code that util/build-wordpress.js compiled when the deployment was built.
// PHP accepts a folder for compiled code only if it can write there, and nobody
// can write to a deployed function. So it gets one of its own that leads there.
function compiledCode(directory) {
    const compiled = path.join(directory, 'compiled');
    if (!fs.existsSync(compiled)) return [];
    const folder = fs.mkdtempSync(path.join(os.tmpdir(), 'php-compiled-'));
    for (const name of fs.readdirSync(compiled)) {
        fs.symlinkSync(path.join(compiled, name), path.join(folder, name));
    }
    return ['-d', `opcache.file_cache=${folder}`];
}

/**
 * @param {object} options
 * @param {string} options.documentRoot The folder with WordPress.
 * @param {string} [options.directory] The folder with PHP.
 */
function createPhp({ documentRoot, directory = runtime.directory }) {
    let started;

    // Resolves once PHP accepts connections, and starts it again after a crash.
    function start() {
        started ??= new Promise((resolve, reject) => {
            const from = performance.now();
            const settings = ['-c', path.join(directory, 'php.ini'), ...compiledCode(directory)];
            // Port 0 is any free one.
            const php = spawn(path.join(directory, 'php'), ['-S', `${host}:0`, '-t', documentRoot, ...settings], {
                cwd: directory,
                env: { ...runtime.environment(directory), PHP_CLI_SERVER_WORKERS: String(processes - 1) },
                // A group of its own, so that all its processes can be stopped together.
                detached: true,
                stdio: ['ignore', 'pipe', 'pipe'],
            });
            let said = '';
            let state = 'starting';

            function kill() {
                try {
                    process.kill(-php.pid, 'SIGKILL');
                } catch {
                    // None of its processes is left.
                }
            }

            function stop() {
                state = 'stopped';
                kill();
            }

            // PHP tells its version and its port as soon as it accepts connections.
            // One with known security holes gets no request, and no second chance.
            function check(text) {
                said += text;
                const [, version, port] = / PHP (\S+) Development Server \(http:\/\/[\d.]+:(\d+)\)/.exec(said) || [];
                if (!version) return;
                php.stderr.off('data', check);
                if (runtime.isPatched(version)) {
                    state = 'running';
                    tell('php', performance.now() - from);
                    resolve({ port, pid: php.pid, stop });
                } else {
                    state = 'refused';
                    kill();
                    reject(new Error(`PHP ${version} is not a verified fixed release, see docs/PHP-SECURITY.md.`));
                }
            }

            php.stderr.setEncoding('utf8').on('data', check).on('data', report);
            php.stdout.setEncoding('utf8').on('data', report);
            php.once('error', reject);
            // Its helpers do not end with the first process, nor PHP with Node.
            process.once('exit', kill);
            php.once('exit', kill);
            php.once('close', (code, signal) => {
                process.off('exit', kill);
                if (state === 'refused') return;
                started = undefined;
                const how = signal || `code ${code}`;
                if (state === 'starting') reject(new Error(`PHP did not start (${how}). ${said.trim()}`));
                if (state === 'running') console.error(`PHP crashed (${how}), the next request starts it again.`);
            });
        });
        return started;
    }

    // An idle process takes every connection that waits, and answers them one
    // after another while its neighbours have nothing to do. So requests wait
    // here for a free process, and are handed over one by one, a moment apart.
    const waiting = [];
    let free = processes;
    let turn = Promise.resolve();

    async function send(event) {
        if (free > 0) free--;
        else await new Promise(resolve => waiting.push(resolve));

        const previous = turn;
        let passOn;
        turn = new Promise(resolve => { passOn = resolve; });
        await previous;
        try {
            const { port } = await start();
            const { pathname, search } = new URL(`http://${host}${event.path.startsWith('/') ? '' : '/'}${event.path}`);
            const body = event.body ? Buffer.from(event.body, event.isBase64Encoded ? 'base64' : 'utf8') : undefined;
            const request = http.request({
                host,
                port,
                method: event.httpMethod,
                path: pathname + search,
                headers: {
                    ...without(ofTheConnection, event.headers),
                    ...(body && { 'content-length': body.length }),
                },
            });
            request.once('finish', () => setTimeout(passOn, 1));
            request.end(body);
            const [response] = await once(request, 'response');
            const chunks = await response.toArray();
            return answer(response, Buffer.concat(chunks), pathname);
        } finally {
            passOn();
            if (waiting.length) waiting.shift()();
            else free++;
        }
    }

    return { start, send };
}

function answer({ statusCode, headers }, body, pathname) {
    // Bytes that are no text would not survive being put into a string.
    const text = isUtf8(body);
    // The few static files that vercel.json leaves to PHP.
    const lasting = statusCode === 200 && !headers['cache-control'] &&
        /\.(js|css|svg|png|gif|txt|jpg|jpeg|webp|woff|woff2|ico|otf)$/i.test(pathname);
    return {
        statusCode,
        headers: {
            ...without([...ofTheConnection, 'host'], headers),
            ...(lasting && { 'cache-control': 'max-age=3600, s-maxage=86400' }),
        },
        body: body.toString(text ? 'utf8' : 'base64'),
        isBase64Encoded: !text,
        encoding: text ? 'utf8' : 'base64',
    };
}

module.exports = { createPhp };
