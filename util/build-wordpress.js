// Prepares the function's own copy of WordPress when a deployment is built, so
// that a new instance can answer at once. Until then every instance copied all
// files to /tmp and compiled them while the first visitor waited.
//
// - Vercel serves scripts, styles and pictures itself, see vercel.json. PHP
//   mostly just looks whether they are there, so the big ones are empty here.
// - The PHP code is compiled. PHP finds compiled code by the full path of a
//   file, so this happens in the folder where the function will run.
const fs = require('node:fs');
const path = require('node:path');
const { spawnSync } = require('node:child_process');

const { directory, environment } = require('./phpRuntime.js');

const root = path.resolve(__dirname, '..');
const onVercel = '/var/task';

// Types that never reach PHP in a request. SVG is not among them, though Vercel
// serves it too: WordPress and WooCommerce put drawings into their pages.
const servedByVercel = /\.(css|js|png|gif|jpg|jpeg|webp|woff|woff2|ico|otf)$/;

// Small styles and scripts become part of a page as well.
const small = 20 * 1024;

// Uploads go to a folder that can be written to, see the must-use plugin
// read-only-files.php. The .pot files are for translators.
const leftOut = /^wp-content\/uploads$|\.pot$/;

// Big, and used neither by the storefront nor in everyday work in wp-admin.
// PHP compiles them when it needs them.
const rarelyUsed = new RegExp(`^(${[
    'wp-admin/network',
    'wp-includes/(ID3|PHPMailer|SimplePie|php-ai-client/third-party|sodium_compat/src)',
    'wp-content/plugins/woocommerce/(lib|templates)',
    'wp-content/plugins/woocommerce/packages/(blueprint|email-editor)',
    'wp-content/plugins/woocommerce/src/(Api|Internal/(Api|CLI|EmailEditor|PushNotifications|RestApi|StockNotifications))',
    'wp-content/plugins/woocommerce/vendor/(composer/installers|opis|wordpress)',
].join('|')})/`);

function copySite(from, to) {
    fs.rmSync(to, { recursive: true, force: true });
    fs.cpSync(from, to, {
        recursive: true,
        filter(file, copy) {
            if (leftOut.test(path.relative(from, file))) return false;
            if (!servedByVercel.test(file) || fs.statSync(file).size <= small) return true;
            fs.writeFileSync(copy, '');
            return false;
        },
    });
}

function everythingIn(folder) {
    return fs.readdirSync(folder, { recursive: true, withFileTypes: true })
        .map(entry => ({ file: path.join(entry.parentPath, entry.name), isDirectory: entry.isDirectory() }));
}

/**
 * Fails when a file has a syntax error, so that it does not get online.
 *
 * @param {string} site The folder with WordPress, where it is when the function runs.
 * @param {string} to The folder for the compiled code.
 * @returns {number} How many files were compiled.
 */
function compile(site, to) {
    fs.rmSync(to, { recursive: true, force: true });
    fs.mkdirSync(to, { recursive: true });
    const files = everythingIn(site).map(({ file }) => file)
        .filter(file => file.endsWith('.php') && !rarelyUsed.test(path.relative(site, file)));
    const enough = 1000;
    for (let i = 0; i < files.length; i += enough) {
        // Checking the syntax compiles a file the way including it does, each on
        // its own. opcache_compile_file() does not: it mixes up functions of the
        // same name, and puts off classes that are declared after a `return`.
        const { error, status, stderr } = spawnSync(path.join(directory, 'php'), [
            '-c', path.join(directory, 'php.ini'),
            '-d', `opcache.file_cache=${to}`,
            '-d', 'opcache.file_cache_only=1',
            '-d', 'display_errors=stderr',
            '-l', ...files.slice(i, i + enough),
        ], { cwd: directory, env: environment(directory), encoding: 'utf8' });
        if (error || status !== 0) throw error ?? new Error(`PHP could not compile WordPress. ${stderr.trim()}`);
    }
    // PHP lets only its own user read them, and the function runs as another one.
    for (const { file, isDirectory } of everythingIn(to)) fs.chmodSync(file, isDirectory ? 0o755 : 0o644);
    return files.length;
}

function build() {
    const site = path.join(root, 'node_modules/.wordpress');
    copySite(path.join(root, 'wp'), site);

    if (!fs.existsSync(path.join(directory, 'php'))) {
        console.warn('WordPress was not compiled: that takes the bundled PHP, which is for Linux x86_64.');
        return;
    }
    // Vercel builds in another folder than the one where the function will run.
    const elsewhere = process.env.VERCEL && root !== onVercel;
    const place = elsewhere ? path.join(onVercel, 'node_modules/.wordpress') : site;
    if (elsewhere) {
        try {
            fs.cpSync(site, place, { recursive: true });
        } catch (error) {
            console.warn(`WordPress was not compiled, so new instances will start slowly: ${error.message}`);
            return;
        }
    }
    try {
        console.log(`Compiled ${compile(place, path.join(directory, 'compiled'))} files of WordPress.`);
    } finally {
        if (elsewhere) fs.rmSync(place, { recursive: true });
    }
}

if (require.main === module) build();
module.exports = { compile, copySite };
