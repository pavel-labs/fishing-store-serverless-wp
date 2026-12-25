const { performance } = require('node:perf_hooks');

const { missingSettings, settingsPage } = require('./install.js');
const { addTiming, step } = require('./timing.js');

function unavailable(statusCode, headers) {
    return {
        statusCode,
        headers: {
            'content-type': 'text/plain; charset=utf-8',
            'cache-control': 'no-store',
            'cdn-cache-control': 'no-store',
            'vercel-cdn-cache-control': 'no-store',
            ...headers,
        },
        body: 'Service temporarily unavailable. Please try again later.',
        isBase64Encoded: false,
    };
}

/**
 * Turns a request, as Vercel describes it, into the answer of WordPress.
 *
 * @param {object} parts
 * @param {{ start: Function, send: Function }} parts.php See util/php.js.
 * @param {Function} parts.prepare Makes the files ready, once per instance.
 */
function createHandler({ php, prepare, env = process.env }) {
    let prepared = false;

    return async function handler(event) {
        const from = performance.now();
        const missing = missingSettings(env);
        if (missing.length) return settingsPage(missing);

        if (!prepared) {
            step('files', prepare);
            prepared = true;
        }
        try {
            await php.start();
        } catch (error) {
            console.error(error);
            return unavailable(503, { 'retry-after': '300' });
        }
        try {
            return addTiming(await php.send(event), from);
        } catch (error) {
            console.error(error);
            return unavailable(502);
        }
    };
}

module.exports = { createHandler };
