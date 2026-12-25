const { performance } = require('node:perf_hooks');
const serverlesswp = require('serverlesswp');

const { validate } = require('../util/install.js');
const { setup } = require('../util/directory.js');
const storage = require('../util/storage.js');
const sandbox = require('../util/sandbox.js');
const readOnly = require('../util/readOnly.js');
const { protect } = require('../util/phpRuntime.js');
const { addTiming, mark, step } = require('../util/timing.js');

const pathToWP = '/tmp/wp';
const wpContentPath = pathToWP + '/wp-content';
const sqlitePluginPath = wpContentPath + '/plugins/sqlite-database-integration';

let database;

const readOnlyActive = !!process.env['SERVERLESSWP_READ_ONLY_MODE']
    && !['false', '0', 'no'].includes(process.env['SERVERLESSWP_READ_ONLY_MODE'].toLowerCase());

let initDone = false;

// This is where all requests to WordPress are routed through.
// See vercel.json, netlify.toml, or serverless.yml for the redirection rules.
exports.handler = protect(async function (event, context, callback) {
    const from = performance.now();
    if (!initDone) {
        step('files', setup);
        database = storage.resolve();
        // Register readOnly first so blocked mutations short-circuit before the
        // sqlite plugin tries to hit storage.
        if (readOnlyActive) {
            serverlesswp.registerPlugin(readOnly);
        }
        if (database.plugin) {
            await database.plugin.prepPlugin(wpContentPath, sqlitePluginPath);
            database.plugin.config(database.config);
            serverlesswp.registerPlugin(database.plugin);
        }
        if (process.env['SERVERLESSWP_DATA_SECRET']) {
            serverlesswp.registerPlugin(sandbox);
        }
        initDone = true;
    }

    const response = await serverlesswp({ docRoot: pathToWP, event: event });
    const checkInstall = validate(response);
    return checkInstall || addTiming(response, from);
});

mark('load');
