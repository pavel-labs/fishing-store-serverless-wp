// Everything that is not a static file comes here, see vercel.json.
const { setup } = require('../util/directory.js');
const { createHandler } = require('../util/handler.js');
const { createPhp } = require('../util/php.js');
const { mark } = require('../util/timing.js');

exports.handler = createHandler({ php: createPhp({ documentRoot: '/tmp/wp' }), prepare: setup });

mark('load');
