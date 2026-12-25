const test = require('node:test');
const assert = require('node:assert/strict');
const { performance } = require('node:perf_hooks');
const { addTiming, mark, step } = require('../util/timing.js');

test('the first answer of an instance tells its start, later ones only their own time', () => {
    mark('load');
    assert.equal(step('files', () => 'copied'), 'copied');
    const response = { statusCode: 200, headers: { 'content-type': 'application/json' }, body: '[]' };

    const first = addTiming(response, performance.now());
    assert.match(first.headers['server-timing'], /^load;dur=[\d.]+, files;dur=[\d.]+, function;dur=[\d.]+$/);
    assert.equal(first.headers['content-type'], 'application/json');
    assert.equal(first.body, '[]');
    assert.deepEqual(response.headers, { 'content-type': 'application/json' });

    assert.match(addTiming(response, performance.now()).headers['server-timing'], /^function;dur=[\d.]+$/);
});

test('what WordPress measured is kept', () => {
    const headers = { 'server-timing': 'wordpress;dur=60.0, database;dur=25.0;desc="47 queries"' };
    const timing = addTiming({ statusCode: 200, headers }, performance.now()).headers['server-timing'];
    assert.match(timing, /^function;dur=[\d.]+, wordpress;dur=60\.0, database;dur=25\.0;desc="47 queries"$/);
});

test('a step that fails still fails', () => {
    assert.throws(() => step('files', () => { throw new Error('disk full'); }), /disk full/);
});
