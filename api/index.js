// Everything that is not a static file comes here, see vercel.json.
process.env.UV_THREADPOOL_SIZE = '16'; // for util/measure.js, temporary
const path = require('node:path');

const { createHandler } = require('../util/handler.js');
const { createPhp } = require('../util/php.js');
const { tell } = require('../util/timing.js');

const php = createPhp({ documentRoot: path.resolve(__dirname, '../node_modules/.wordpress') });

exports.handler = createHandler({ php });

// PHP gets ready while Vercel does. What goes wrong here is told by the first
// request, which asks for the same start.
php.start().catch(() => {});

tell('load', performance.now());
