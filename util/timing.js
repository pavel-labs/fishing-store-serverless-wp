// Tells where the time of an answer went, in its Server-Timing header. Browsers
// show it in the network panel; `curl -sD - -o /dev/null <url>` prints it.

// What starting this instance took, told once, in its first answer.
let start = [];

function tell(name, ms) {
    start.push([name, ms]);
}

function addTiming(response, from) {
    const own = [...start, ['function', performance.now() - from]]
        .map(([name, ms]) => `${name};dur=${ms.toFixed(1)}`);
    start = [];
    const wordpress = response.headers?.['server-timing'];
    return {
        ...response,
        headers: {
            ...response.headers,
            'server-timing': [...own, ...(wordpress ? [wordpress] : [])].join(', '),
        },
    };
}

module.exports = { addTiming, tell };
