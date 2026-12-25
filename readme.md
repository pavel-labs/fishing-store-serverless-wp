# Angler's Paradise — WordPress backend

The WooCommerce backend for the [Angler's Paradise](https://fishing-store.vercel.app) storefront. WordPress runs inside a Vercel serverless function, with the database on TiDB Cloud. It started from [ServerlessWP](https://github.com/mitchmac/serverlesswp).

![WordPress 7.0.2](https://img.shields.io/badge/WordPress-7.0.2-blue?logo=wordpress&labelColor=white&logoColor=black) ![PHP 8.3](https://img.shields.io/badge/PHP-8.3.36-blue?logo=php&labelColor=white) ![WooCommerce 11.0.0](https://img.shields.io/badge/WooCommerce-11.0.0-7f54b3?labelColor=white)

**This is headless.** Public front-end requests are redirected to the storefront; the deployment exists to serve `wp-admin` and the REST/GraphQL API that the Next.js app consumes. The storefront lives in a separate repository.

📖 **[Full documentation → `docs/MIGRATION.md`](docs/MIGRATION.md)**

**PHP security:** `npm ci` installs the checksum-verified PHP **8.3.36** runtime built from official source for Amazon Linux 2023. Both the build and every start of PHP verify its version for CVE-2026-109618 and CVE-2026-109619. Run `npm run security:php`; see [the build and recovery runbook](docs/PHP-SECURITY.md).

---

## Layout

| Path | What it is |
|---|---|
| `wp/` | WordPress core, plus the plugins and themes that ship with the deployment |
| `wp/wp-config.php` | Reads database credentials from `$_ENV`; forces HTTPS and derives `WP_HOME` from the request host |
| `wp/wp-content/mu-plugins/headless-only.php` | Redirects public front-end requests to the storefront |
| `wp/wp-content/mu-plugins/contact-messages.php` | Keeps what customers send through the storefront's forms (**Messages** in wp-admin) and forwards it by e-mail |
| `wp/wp-content/mu-plugins/smtp-mail.php` | Sends all WordPress mail through an SMTP mailbox, once one is set up |
| `wp/wp-content/mu-plugins/demo-shop.php` | Fills the shop with demo content and takes it out again (**Demo shop** in wp-admin), see [Demo content](#demo-content) |
| `wp/wp-content/mu-plugins/category-order.php` | Gives the storefront the departments in the order set in wp-admin |
| `wp/wp-content/mu-plugins/product-search.php` | Finds products by every word of a search, also by department, brand, size and other attributes |
| `wp/wp-content/mu-plugins/read-only-files.php` | Sends uploads, logs and exports to the temporary folder, the only one that can be written to |
| `wp/wp-content/mu-plugins/server-timing.php`, `wp/wp-content/db.php` | Tell how long WordPress and the database took, see [Performance](docs/MIGRATION.md#performance) |
| `api/index.js` → `util/handler.js` | The function: everything that is not a static asset goes here |
| `util/php.js` | Starts the bundled PHP and passes the requests to it |
| `util/build-wordpress.js` | Prepares the function's copy of WordPress when Vercel builds a deployment: compiles its code, leaves out what browsers get from Vercel itself |
| `vercel.json` | Routing, caching and the function region |
| `docs/MIGRATION.md` | Setup, migration runbook, performance notes, troubleshooting |

## Plugins

Active: WooCommerce, WPGraphQL, Simple JWT Login, WooCommerce Stripe Gateway, TiDB Compatibility, and three custom plugins — `catalog-filter-config`, `product-questions`, `wishlist`.

Adding or updating one means committing it, not clicking in the dashboard — `DISALLOW_FILE_MODS` is set, because the filesystem is read-only at runtime. See [Constraints](docs/MIGRATION.md#constraints-you-cannot-design-around).

## Deploying

Push to `main`. Vercel runs `npm ci`, which unpacks and checks the bundled PHP and compiles WordPress with it; there are no npm packages to install.

Environment variables (`DATABASE`, `USERNAME`, `PASSWORD`, `HOST`) are set in the Vercel dashboard and **only take effect on a new deployment**. Setup details are in [Setting up from scratch](docs/MIGRATION.md#setting-up-from-scratch); the mailbox has [its own variables](docs/MIGRATION.md#3-mail).

## Demo content

**wp-admin → Demo shop → Fill the shop** adds 325 products with 1,066 variants, 3,509 reviews and 662 questions, 28 articles, promotions and banners, 500 customers and a year of orders (2,400), so that the shop looks the way it does in full swing. Delivery within the country of the shop becomes free from 100 zł, as the storefront says. It takes a minute or two, sends no e-mail, and goes on where it stopped if the page is closed. **Remove the demo content** takes everything out again; what was there before is untouched, or comes back if it was hidden.

- The brands, products, texts and people are made up. The pictures in `wp/wp-content/uploads/demo` were made for this shop, with no photos or logos of others.
- The pictures are served by Vercel as static files and are not part of the function.
- Coupons to try: `WELCOME10`, `BAIT15`, `TIGHTLINES`, `ICETIME`.
- From a script, with a WooCommerce REST key (read/write): `POST /wp-json/wc-demo/v1/fill` until `action` in the answer is empty, `GET …/status`, `POST …/remove`.

## Two things that will bite you

**Put the function in the same region as the database.** `vercel.json` pins `fra1` to match TiDB in `eu-central-1`. Getting this wrong cost 7 seconds per page — see [Performance](docs/MIGRATION.md#performance).

**There is no mail program and no writable filesystem.** WordPress sends nothing (password resets, order e-mails, copies of customers' messages) until a mailbox is [set up in Vercel](docs/MIGRATION.md#3-mail), and media uploaded through wp-admin disappears, see [Troubleshooting](docs/MIGRATION.md#troubleshooting).

## Migrating this site somewhere else

The [migration runbook](docs/MIGRATION.md#migration-runbook) covers it end to end: taking inventory of the source, verifying the export is not silently broken, rebuilding the plugin set, transforming the database without corrupting serialized data, and verifying locally before going live.

## License

GPL-3.0, see [LICENSE](LICENSE).

This is a modified version of [ServerlessWP](https://github.com/mitchmac/serverlesswp) by Mitch MacKenzie, which is GPL-3.0 as well. That is why this repository keeps the same licence: it can be used, changed and run commercially, but whoever receives a copy receives it under GPL-3.0, with the source. The storefront is a separate program that talks to this one over HTTP, so it has a licence of its own.

The starter was imported on 10 August 2026 and changed since; the git history has the date of every change:

- changed: `api/index.js`, `util/install.js`, `vercel.json`, `package.json`, `wp/wp-config.php`, `test/run-vercel-routing-test.sh`, this readme;
- added: `build/php`, `vendor/php`, `util/php.js`, `util/handler.js`, `util/build-wordpress.js`, `util/*php-runtime.js`, `util/phpRuntime.js`, `util/timing.js`, the other tests, `docs`, the plugins, and every must-use plugin except `serverlesswp.php`;
- removed: the npm package `serverlesswp`, which started PHP, `util/directory.js`, which copied WordPress to `/tmp`, SQLite on S3 or Vercel Blob, the sandbox and read-only modes, hosting on Netlify and AWS Lambda, `util/upgrade-wp.sh`.

| Part | Licence |
| --- | --- |
| WordPress, Twenty Twenty-Five | GPL-2.0-or-later (the theme's fonts: OFL-1.1) |
| WooCommerce, Stripe Gateway, WPGraphQL, Simple JWT Login, TiDB Compatibility | GPL-3.0 |
| `catalog-filter-config`, `product-questions`, `wishlist` | GPL-2.0-or-later |
| Must-use plugins and the pictures in `wp/wp-content/uploads/demo` | GPL-3.0, made for this shop |
| `vendor/php` | PHP License 3.01. A separate program, not linked with WordPress; the licences of its libraries are inside the archive |
