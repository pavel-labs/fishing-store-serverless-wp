const test = require('node:test');
const assert = require('node:assert/strict');
const { missingSettings, settingsPage } = require('../util/install.js');

const settings = { DATABASE: 'shop', USERNAME: 'user', PASSWORD: 'secret', HOST: 'db.example.test:4000' };

test('a deployment with all database settings goes on to WordPress', () => {
    assert.deepEqual(missingSettings(settings), []);
});

test('a deployment without them says which to set, and is not cached or taken for an answer', () => {
    const missing = missingSettings({ ...settings, PASSWORD: '', HOST: undefined });
    assert.deepEqual(missing, ['PASSWORD', 'HOST']);
    const page = settingsPage(missing);
    assert.equal(page.statusCode, 503);
    assert.equal(page.headers['cache-control'], 'no-store');
    assert.match(page.body, /<code>PASSWORD<\/code>/);
    assert.match(page.body, /<code>HOST<\/code>/);
    assert.doesNotMatch(page.body, /<code>DATABASE<\/code>/);
});
