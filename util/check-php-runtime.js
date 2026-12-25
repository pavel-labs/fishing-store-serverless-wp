const { inspectRuntime } = require('./phpRuntime.js');

if (process.platform !== 'linux' || process.arch !== 'x64') {
    console.warn('PHP was not checked: it is built for Linux x86_64, where the deployment runs.');
} else {
    const runtime = inspectRuntime();
    if (runtime.ok) {
        console.log(`Bundled PHP ${runtime.version} meets the PHP RCE security minimum.`);
    } else {
        console.error(`Bundled PHP ${runtime.version} is not a verified fixed release. WordPress requests will return 503. See docs/PHP-SECURITY.md.`);
        process.exitCode = 1;
    }
}
