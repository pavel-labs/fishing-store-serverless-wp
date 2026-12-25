const path = require('node:path');
const { execFileSync } = require('node:child_process');

// Where util/install-php-runtime.js unpacks PHP.
const directory = path.resolve(__dirname, '../node_modules/.php');

// First fixed releases for CVE-2026-109618 and CVE-2026-109619.
// https://www.php.net/archive/2026.php
const minimumPatch = { '8.2': 35, '8.3': 36, '8.4': 27, '8.5': 12 };

function isPatched(version) {
    const match = /^(8)\.(\d+)\.(\d+)$/.exec(version);
    if (!match) return false;
    const minimum = minimumPatch[`${match[1]}.${match[2]}`];
    return minimum !== undefined && Number(match[3]) >= minimum;
}

// PHP comes with the libraries it was built with.
function environment(from = directory) {
    const libraries = [path.join(from, 'lib'), process.env.LD_LIBRARY_PATH].filter(Boolean).join(':');
    return { ...process.env, LD_LIBRARY_PATH: libraries };
}

// Asks the program itself, without configuration or application code.
function inspectRuntime(from = directory) {
    try {
        const version = execFileSync(path.join(from, 'php'), ['-n', '-r', 'echo PHP_VERSION;'], {
            cwd: from,
            env: environment(from),
            encoding: 'utf8',
            timeout: 5000,
            maxBuffer: 4096,
            stdio: ['ignore', 'pipe', 'pipe'],
        }).trim();
        return { ok: isPatched(version), version };
    } catch {
        return { ok: false, version: 'unverified' };
    }
}

module.exports = { directory, environment, inspectRuntime, isPatched };
