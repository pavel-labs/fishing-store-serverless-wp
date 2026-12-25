// Without a database there is nothing WordPress could answer, so the function
// says what to set instead.
const required = ['DATABASE', 'USERNAME', 'PASSWORD', 'HOST'];

function missingSettings(env = process.env) {
    return required.filter(name => !env[name]);
}

function settingsPage(missing) {
    return {
        statusCode: 503,
        headers: { 'content-type': 'text/html; charset=utf-8', 'cache-control': 'no-store' },
        body: `<!doctype html>
<html lang="en">
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>WordPress needs a database</title>
<body style="font: 16px/1.5 system-ui, sans-serif; max-width: 40rem; margin: 3rem auto; padding: 0 1rem">
<h1>WordPress needs a database</h1>
<p>Set these environment variables in the Vercel project, then deploy it again: a deployment keeps the values it was made with.</p>
<ul>${missing.map(name => `<li><code>${name}</code></li>`).join('')}</ul>
<p>What goes into them is described in <code>docs/MIGRATION.md</code>, "Setting up from scratch".</p>
</body>
</html>
`,
        isBase64Encoded: false,
    };
}

module.exports = { missingSettings, settingsPage };
