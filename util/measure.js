// TEMPORARY, removed right after the measurement: how fast a new instance on
// Vercel reads its files, to choose the quickest way to load compiled code.
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const zlib = require('node:zlib');

const { directory } = require('./phpRuntime.js');

const site = path.resolve(__dirname, '../node_modules/.wordpress');
const compiled = path.join(directory, 'compiled');
const pack = path.join(directory, 'pack.zst');
let measured = false;

// One file with a part of the compiled code: the length of its index, the index, the files.
function writePack() {
    const files = fs.readdirSync(compiled, { recursive: true, withFileTypes: true }).filter(entry => entry.isFile())
        .map(entry => path.relative(compiled, path.join(entry.parentPath, entry.name))).filter(name => /wp-includes|woocommerce\/(src|includes)/.test(name));
    const contents = files.map(name => fs.readFileSync(path.join(compiled, name)));
    const index = Buffer.from(JSON.stringify(files.map((name, i) => [name, contents[i].length])));
    const length = Buffer.alloc(4);
    length.writeUInt32LE(index.length);
    const raw = Buffer.concat([length, index, ...contents]);
    const options = { params: { [zlib.constants.ZSTD_c_compressionLevel]: 12 } };
    fs.writeFileSync(pack, zlib.zstdCompressSync(raw, options));
    console.log(`Packed ${files.length} files, ${raw.length} bytes, into ${fs.statSync(pack).size}.`);
}

const real = target => { try { return fs.realpathSync(target); } catch (error) { return error.code; } };

async function measure(php, headers) {
    const result = { again: measured, uptime: process.uptime(), node: process.version, uid: process.getuid(), cpus: os.cpus().length, cpu: os.cpus()[0]?.model, memory: Math.round(os.totalmem() / 1e6), site: real(site) };
    measured = true;
    result.mounts = fs.readFileSync('/proc/mounts', 'utf8').split('\n').filter(line => / (\/|\/var\/task|\/tmp|\/var\/runtime|\/opt) /.test(line)).map(line => line.slice(0, 160));
    const timed = async (name, run) => { const from = performance.now(); const extra = await run(); result[name] = { ms: Math.round(performance.now() - from), ...extra }; };
    if (!fs.existsSync(compiled)) return { ...result, compiled: false };
    let inside = compiled;
    for (let names = fs.readdirSync(inside); names.length === 1; names = fs.readdirSync(inside)) inside = path.join(inside, names[0]);
    result.compiledFor = path.relative(compiled, inside);

    let files = [];
    await timed('list', () => { files = fs.readdirSync(compiled, { recursive: true, withFileTypes: true }).filter(entry => entry.isFile()).map(entry => path.join(entry.parentPath, entry.name)); return { files: files.length }; });
    // Every seventh file, so that the groups are alike.
    const group = n => files.filter((_, i) => i % 7 === n);
    const read = async (list, atOnce) => { let bytes = 0; const queue = [...list]; await Promise.all(Array.from({ length: atOnce }, async () => { while (queue.length) { const { length } = await fs.promises.readFile(queue.shift()); bytes += length; } })); return { files: list.length, MB: Math.round(bytes / 1e6) }; };
    await timed('sync', () => { let bytes = 0; for (const file of group(0)) bytes += fs.readFileSync(file).length; return { files: group(0).length, MB: Math.round(bytes / 1e6) }; });
    await timed('syncAgain', () => { for (const file of group(0)) fs.readFileSync(file); });
    await timed('at once 4', () => read(group(1), 4));
    await timed('at once 16', () => read(group(2), 16));
    let packed, raw;
    await timed('packRead', () => { packed = fs.readFileSync(pack); return { MB: Math.round(packed.length / 1e6) }; });
    await timed('packOpen', () => { raw = zlib.zstdDecompressSync(packed); return { MB: Math.round(raw.length / 1e6) }; });
    await timed('packWrite', () => {
        const to = fs.mkdtempSync(path.join(os.tmpdir(), 'measure-'));
        const start = 4 + raw.readUInt32LE(0);
        let at = start;
        const made = new Set();
        const index = JSON.parse(raw.subarray(4, start));
        for (const [name, length] of index) {
            const file = path.join(to, name), folder = path.dirname(file);
            if (!made.has(folder)) { fs.mkdirSync(folder, { recursive: true }); made.add(folder); }
            fs.writeFileSync(file, raw.subarray(at, at += length));
        }
        fs.rmSync(to, { recursive: true });
        return { files: index.length };
    });
    await timed('rest', () => read([3, 4, 5, 6].flatMap(group), 16));
    // The first answer of WordPress, now that all compiled code is in memory.
    for (const name of ['first', 'second']) {
        await timed(name, async () => ({ timing: (await php.send({ httpMethod: 'GET', path: '/wp-json/wc/store/v1/products?per_page=1', headers })).headers['server-timing'] }));
    }
    return result;
}

if (require.main === module) writePack();
module.exports = { measure };
