const { performance } = require('node:perf_hooks');
const serverlesswp = require('serverlesswp');

const { missingSettings, settingsPage } = require('../util/install.js');
const { setup } = require('../util/directory.js');
const { protect } = require('../util/phpRuntime.js');
const { addTiming, mark, step } = require('../util/timing.js');

const pathToWP = '/tmp/wp';

let initDone = false;

// Everything that is not a static file comes here, see vercel.json.
exports.handler = protect(async function (event) {
    const from = performance.now();
    const missing = missingSettings();
    if (missing.length) {
        return settingsPage(missing);
    }
    if (!initDone) {
        step('files', setup);
        initDone = true;
    }
    return addTiming(await serverlesswp({ docRoot: pathToWP, event }), from);
});

mark('load');
