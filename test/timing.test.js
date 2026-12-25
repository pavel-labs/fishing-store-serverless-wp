const test = require('node:test');
const assert = require('node:assert/strict');
const { addTiming, tell } = require('../util/timing.js');

test('the first answer of an instance tells its start, later ones only their own time', () => {
    tell('load', 12.34);
    tell('php', 5);
    const response = { statusCode: 200, headers: { 'content-type': 'application/json' }, body: '[]' };

    const first = addTiming(response, performance.now());
    assert.match(first.headers['server-timing'], /^load;dur=12\.3, php;dur=5\.0, function;dur=[\d.]+$/);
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
