const test = require('node:test');
const assert = require('node:assert/strict');
const { isPatched } = require('../util/phpRuntime.js');

// Cover each advisory boundary, including versions newer than those deployed.
test('only verified stable PHP releases pass the RCE minimum', () => {
    for (const version of ['8.2.35', '8.2.36', '8.3.36', '8.3.37', '8.4.27', '8.5.12']) {
        assert.equal(isPatched(version), true, version);
    }
    for (const version of ['8.2.34', '8.3.33', '8.3.35', '8.4.26', '8.5.11', '8.1.99',
        '7.4.99', '8.6.0', '8.3.36RC1', '8.3.36-dev', '8.3.36-custom', '', 'unverified']) {
        assert.equal(isPatched(version), false, version);
    }
});
