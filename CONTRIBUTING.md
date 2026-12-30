# Contributing to Plume

## Prerequisites

- Docker Desktop (running)
- Node.js 24.18+ (the local WordPress environment needs 22.13 or newer, and its helper packages ask for 24.18)
- PHP 8.2+
- Composer 2+

## First-time Setup

```bash
composer install
composer install --working-dir=plume-pro
npm install
npm run build              # compiles src/ into assets/ (not committed, see below)
npx playwright install chromium
```

### The compiled admin bundles are not committed

`assets/` holds the compiled JavaScript and CSS (`assets/*/index.js`, `index.css` and so on). They
are build output, so git ignores them and they never appear in a pull request. This also means two
pull requests that touch the same screen no longer conflict in files nobody wrote by hand.

- After cloning, run `npm run build`. After that the post-merge git hook (installed by `npm install`) rebuilds for you when a pull changes `src/`. Run `npm run build` yourself if you skipped the hook, and use `npm start` to rebuild as you edit.
- Until you build, the plugin still loads but its admin screens have no scripts or styles.
- The one hand-written file in `assets/`, `assets/admin/plume-admin-widgets.css`, is still committed.
- CI builds the bundles before the end-to-end tests and the WordPress.org zip check. `release.yml` builds
  them when it packages a release, so the WordPress.org zip always matches `src/`, and the zip check fails if a bundle is missing.

> `npm install` also installs the pre-commit and pre-push git hooks automatically via the `prepare` script.

## Local WordPress Environment (wp-env)

Start a local WordPress instance with the plugin installed:

```bash
npm run env:start
# WordPress: http://localhost:8888
# Admin:     http://localhost:8888/wp-admin  (admin / password)
```

Stop it when done:

```bash
npm run env:stop
```

### Local overrides

Create a `.wp-env.override.json` in the repository root to change the committed `.wp-env.json` settings on your machine only. wp-env merges it over `.wp-env.json`, and the file is gitignored, so it is never committed. For example, to turn off debug output:

```json
{
  "config": { "WP_DEBUG": false, "SCRIPT_DEBUG": false }
}
```

CI writes its own copy of this file in `.github/workflows/pr-checks.yml`, so a local override never affects CI.

#### `DISALLOW_FILE_MODS` is intentionally enabled

`.wp-env.json` sets `DISALLOW_FILE_MODS: true` on purpose. wp-env bind-mounts this repo directly into the container, and the WordPress admin updater once deleted the mounted working tree while "updating" the plugin. The constant blocks all file modifications from the admin, so the repo can no longer be wiped from the UI.

The trade-off is that your local wp-env (`localhost:8888`) shows **no Add New / Update buttons** on the Plugins and Themes screens, the plugin/theme file editor is disabled, and auto-updates are off. If you need to install another plugin locally (for example to test an integration), override the constant in `.wp-env.override.json`:

```json
{
  "config": { "DISALLOW_FILE_MODS": false }
}
```

> To use your existing blog Docker environment instead, set `WP_BASE_URL=http://localhost:8080` when running Playwright tests.

### Plume Pro (`plume-pro/`)

The repository holds two plugins: the free plugin at the root (slug `plume`, on WordPress.org) and the Plume Pro add-on in `plume-pro/` (slug `plume-pro`, sold and updated through Freemius). Pro has the header `Requires Plugins: plume`, which WordPress matches against folder names, so locally the free plugin must sit in `plugins/plume`, not `plugins/plume-ai`. Map both with `.wp-env.override.json` (CI writes the same file):

```json
{
  "plugins": [],
  "mappings": {
    "wp-content/plugins/plume": ".",
    "wp-content/plugins/plume-pro": "./plume-pro"
  }
}
```

Then install Pro's own dependencies (the Freemius SDK, pinned to 2.13.5) and activate both:

```bash
composer install --working-dir=plume-pro
```

```bash
npx wp-env run cli wp plugin activate plume plume-pro
```

Rules for Pro code:

- Pro uses only the free plugin's Extension API (`Plume\Extension\Api`, `Plume\Extension\Hooks` and `includes/Extension/manifest.json`), never other free classes. `plume-pro/tests/Contract/UsesOnlyManifestTest.php` enforces this.
- Changing the Extension API: an addition adds a capability to `Api::CAPABILITIES` and the manifest; changing a signature or removing a method needs a new `Api::VERSION_MAJOR`. A capability can be withdrawn without one: an add-on asks `Api::supports()` before it uses anything behind a capability, while released add-ons compare the major exactly and would switch off everything if it changed. A method that goes with a withdrawn capability stays as a stub for two releases. `tests/Unit/Extension/ManifestTest.php` compares with the manifest at the latest release tag.
- What Pro builds on, each behind its own capability: `Plume\Extension\BackgroundText` (`background.text`) writes text outside a page view on the route the site uses, and owns the prices and limits. Its `uses_allowance()` (`background.allowance`) says whether that text would use the allowance that comes with Plume. `Plume\Extension\ScheduledPosts` (`posts.schedule`) checks and creates a scheduled post, and (`posts.draft`) a draft that keeps its date. `Plume\Extension\Pages` (`pages.make`) writes, drafts and publishes single pages, and its `publish_refusal()` says whether publishing is switched off. `Hooks::HOME_LINKS` (`home.links`) puts a notice, a card and starter rows on the chat home. `Plume\Extension\Content` (`content.words`) reads, changes, asks about and previews the words of posts, pages and what a theme is made of. It also lets a chat tool answer with a card that leads to a Plume screen, and `Hooks::HOME_LINKS` takes starter rows. The rules for callers are in each class's docblock. The run engine, the Calendar and the Activity screen are Pro's own code in `plume-pro/includes/Runs` and `plume-pro/src`.
- Pro has its own text domain (`plume-pro`), prefixes (`plume_pro`, `Plume\Pro`, `PLUME_PRO`) and PHPCS ruleset: run `cd plume-pro && ../vendor/bin/phpcs`.
- Freemius never goes into the free plugin. `bin/check-wporg-zip.sh` fails the WordPress.org zip if it contains Pro or Freemius code. The free plugin may only link to `checkout.freemius.com` (checkout), `customers.freemius.com` (customer portal) and `dashboard.freemius.com` (licence recovery), and the guard allows those links. Each is disclosed in `readme.txt` under External services. The free plugin finds out whether Pro is active only through the `plume_licence_account_url` filter.

The Pro build stamps the Freemius product id and public key into the release zip (`bin/build-pro.sh`). Both values are public by design. `plume-pro/includes/Licensing/Freemius.php` keeps them empty on purpose, so that no CI job or development site starts the SDK. To try the licence flow from source, put the product id and public key in your own `wp-config.php` and never commit them:

```php
define( 'PLUME_PRO_FS_ID', '12345' );
define( 'PLUME_PRO_FS_PUBLIC_KEY', 'your public key' );
```

Freemius sandbox mode needs developer settings from the Freemius dashboard. They live only in your own `wp-config.php`. Never commit them, and never put them in an issue, a pull request or a commit message.

Without these settings, Plume Pro still boots next to Plume AI but does not start the Freemius SDK. With them, the licence activation screen opens at `wp-admin/admin.php?page=plume-pro` (a page without a menu item), and after activation the Account page appears under the Plume AI menu.

## Running Checks Locally

### PHP linting (PHPCS)
```bash
./vendor/bin/phpcs --standard=phpcs.xml.dist
# Auto-fix safe issues:
./vendor/bin/phpcbf --standard=phpcs.xml.dist
```

### PHP static analysis (PHPStan)
```bash
composer run phpstan
```

### PHP compatibility check
```bash
./vendor/bin/phpcs --standard=PHPCompatibilityWP --runtime-set testVersion 8.1 --extensions=php --ignore=*/vendor/*,*/tests/* .
```

### JavaScript / CSS linting
```bash
npm run lint:js
npm run lint:css
```

### File names that differ only in case
Never give two files in one directory names that differ only in case, even with different extensions (`Foo.jsx` next to `foo.js`): macOS and Windows filesystems ignore case, so webpack, Jest and ESLint resolve `./foo` to the wrong file there while Linux CI stays green. `scripts/check-case-collisions.mjs` blocks this and runs before `build`, `start`, `lint:js` and `test:unit-js` (its own tests: `npm run test:scripts`). To fix a collision, rename one file to a different word, not a different case.

### Unit tests (PHPUnit)
```bash
./vendor/bin/phpunit tests/Unit/ --colors=always
```

### Plume Pro tests and zips

```bash
./vendor/bin/phpunit -c plume-pro/phpunit.xml.dist
```

```bash
PLUME_FREE_DIR=/path/to/released/plume ./vendor/bin/phpunit -c plume-pro/phpunit.xml.dist
```

The second form runs Pro's tests against another copy of the free plugin, as the second run in the CI job "PHPUnit (Plume Pro)" does with the latest release tag.

```bash
bash bin/build-wporg.sh && bash bin/check-wporg-zip.sh dist/plume-*.zip
```

```bash
bash bin/build-pro.sh
```

`build-pro.sh` writes only to `dist-pro/`, so the Pro zip can never be attached to a GitHub release (whose asset glob is `dist/plume-*.zip`). It stamps the Freemius product id and public key into the copy of `Freemius.php` that goes into the zip, and it fails if the stamp points moved, the SDK is missing from the zip, or a secret is present (anything that looks like a Freemius secret key). `tests/shell/build-pro.bats` covers this with a fake `composer`, so it needs no network:

```bash
bats tests/shell/build-pro.bats
```

### Install and upgrade check

`tests/InstallCheck/run.sh` checks the two built zips on a throwaway wp-env site: it installs the released
Plume AI and Plume Pro, puts data in the site, upgrades to your zips, uninstalls, and installs them again on an
empty site. Every Plume screen linked from the dashboard or the Plume home page must load with its files and
without PHP errors, the previous release's screens must still answer, Plume Pro must still start, stored data
and the table structure must survive the upgrade, and uninstall must remove Plume AI's data and leave Plume Pro's.

It has two cells: `minimum` (the lowest PHP and WordPress named in `plume.php`, Plume AI upgraded first) and
`current` (the ones in `.wp-env.json`, Plume Pro upgraded first). Build the zips, then run either:

```bash
npm ci
composer install --no-dev
npm run build
bash bin/build-wporg.sh --skip-build
bash bin/build-pro.sh --skip-build
bash tests/InstallCheck/run.sh minimum
bash tests/InstallCheck/run.sh current
```

It needs Docker, a network connection and port 8888, so stop `npm run env:start` first. Run it as a normal
user, because WP-CLI refuses to run as root. Its site, downloads and logs go to `.artifacts/install-check/`.

| Variable | Meaning |
|---|---|
| `PREV_VERSION` | Release to upgrade from, for example `2.4.0`. Default: the one WordPress.org offers |
| `CANDIDATE_FREE`, `CANDIDATE_PRO` | Zips to check instead of the ones in `dist/` and `dist-pro/` |

**When a difference is intended** (an option that is removed on purpose, say), the failure prints a key such as
`removed:option:plume_ollama_url`. Add it to `tests/InstallCheck/intentional-changes.php` with the reason. Keep
the entry until the change is released. After that the check reports it as unused, so remove it then.

A change to `tests/InstallCheck/` or to `release-checks.yml` is `risk:t2`, because it can weaken the check. To
avoid a review just for tidying up, remove unused entries in another `risk:t2` pull request where you can.

CI runs the check from `.github/workflows/release-checks.yml` on pull requests that touch what goes into the
zips. `release.yml` also runs it, and a failure stops the release, including the Worker deploy. That run builds its zips before the version
number is stamped, so they are not byte for byte the published ones. If the check itself is at fault, set
`report-only: true` on the `install-check` job and take it out of the `release` job's `needs`.

### Comparison with the last release

Before a release that has something to release, and when `release-checks.yml` is started by hand, every theme and plugin in
`tests/Compat/list.json` is tried with the release WordPress.org offers and with the built zip. Only what is
new fails. For the first two releases after 2.7.0 it only reports, and from the third it stops the release.
Plume 2.7.0 and earlier cannot make pages, so themes are first compared on the second release after 2.7.0.
The report is on the run's summary page. It does not run on pull requests, and Plume Pro is not covered.
See `tests/Compat/README.md`.

A one-off failure, such as a slow download, only needs **Re-run failed jobs** on the Release run. If a
difference it finds is intended, change the check or `list.json` in a pull request. To stop it blocking while
it is at fault, set the `2` in its `trial` job above the count that job's log shows, and lower it again after.

### E2E tests (Playwright)
```bash
npm run env:start          # start wp-env if not running
npm run test:e2e           # run all specs
npm run test:e2e:ui        # interactive UI mode
npm run test:e2e:debug     # step-through debug mode
npm run test:e2e:report    # open the last HTML report
```

### PR screenshots (review aid)

On every PR that touches the UI, CI captures each Plume screen at desktop size (1440×900), and the pages whose layout differs on a phone also at phone size (390×844 @2×), and posts a comment with a before/after table for the screens that changed against `main`. When a PR edits screen files but no captured screen changes, the comment says so in one paragraph: only the states set up in `screens.spec.js` are pictured, so add a screen for a new state. It is a review aid, not a pass/fail check: a failed capture only adds a warning. The capture runs in its own job beside the end-to-end tests, so it does not lengthen the slowest check.

Run the same capture locally against wp-env:

```bash
npm run env:start          # start wp-env if not running
npm run test:e2e:screens   # PNGs land in .artifacts/screenshots/ci/{desktop,phone}/
```

- The setup step sets the wp-env site tier to `pro_managed`, marks onboarding as seen and turns off avatars, so the shots match CI. It never stores an API key.
- Every `plume/v1` request is answered by a fixture and every other origin is blocked, so the capture never calls an AI provider. An unmocked Plume route fails that screen with `unmocked Plume route(s)` on purpose: add a fixture for it.
- To add a screen, add an entry to `tests/E2E/playwright/visual/screens.json` and a matching capture in `screens.spec.js`. A screen is captured at every viewport unless its entry has a `"viewports"` list (for example `[ "desktop" ]`); keep phone for screens whose layout really changes on a phone, because each extra image adds capture time.
- Site-level admin notices are hidden and the WordPress version is masked, so they never show up as changes.
- A screen counts as changed only when something a person could see differs. Differences of two levels or less, a sub-pixel shift of a thin border, a few touching pixels that are faintly off (the edge of a letter rounding the other way), and the faint, balanced edge of a small curve such as an icon's circle drawing slightly differently on another runner processor are treated as noise. The rules and limits are in `compareImages()` in `.github/scripts/pr-screenshots.mjs`.
- The gallery page linked from the comment outlines the changed areas on both images. Press `H` or use the Highlight button to hide the outlines. It stays online after the PR closes, for the 20 highest-numbered closed PRs that have one.
- Chromium runs with `--disable-skia-runtime-opts` and `--disable-lcd-text` (see `playwright.config.visual.js`), so text edges are drawn the same way on every runner processor and always in plain grey smoothing, never with coloured edges. The capture environment (runner image, fonts, Playwright, processor) is recorded with each baseline, and the comment says when it differs.
- Images are stored on the CI-only `gh-pages` branch, under its `screenshots/` folder. Never merge it or base work on it.

## Git Hooks

Hooks are installed automatically by `npm install`:

| Hook | When | What it does |
|---|---|---|
| pre-commit | Every commit | Runs PHPCS on staged PHP files |
| pre-push | Every push | Full PHPCS + PHPStan pass |
| post-merge, post-rewrite | After a pull | Runs `npm run build` when the pull changed `src/` or the build set-up; never fails the pull |

## Branch & PR Rules

- Never commit directly to `main` — always use a feature branch
- Branch naming: `feat/`, `fix/`, `chore/`, `refactor/`, `test/`
- PR titles must follow [Conventional Commits](https://www.conventionalcommits.org/): `feat(scope): description`
- All PRs target `main` directly

## CI Checks on PRs

When you open a PR against `main`, these three workflows run the checks (the Claude review, the Merge Gate and, when shipped files change, `release-checks.yml` run beside them):

**`ci.yml`** (existing):
- PHPCS coding standards
- PHPUnit unit tests
- JS/CSS linting

**Docker images for wp-env.** Docker Hub refuses anonymous pulls from busy GitHub runner addresses (429), which used to fail a job before any test ran. Every job that starts wp-env first runs `.github/scripts/wp-env-images.sh pull`: it takes the images from copies in GitHub's own container registry (`ghcr.io/niklas-joh/wp-env-mariadb` and `wp-env-wordpress`), which do not count against Docker Hub, and falls back to Docker Hub with retries if a copy is missing. `mirror-wp-env-images.yml` refreshes the copies daily. Each package must be set to Public once under the owner's GitHub Packages; until then the jobs simply use Docker Hub. When `@wordpress/env` is updated, the script tests check that the image list still matches.

**`pr-title.yml`**: conventional commit lint of the PR title. It re-runs when the title or description is edited, and nothing else does.

**`pr-checks.yml`** (new). While a PR is a draft only the fast checks run here (PHPStan, PHP compatibility, PHP integration tests, Semgrep, the audit, the zip guard, the proxy tests and WP Plugin Check, so its report can be read before the PR is marked ready). WP Plugin Check also runs again once the PR is marked ready, and Lighthouse, E2E, the screenshots and the real integration tests run once the PR is marked ready, and again on each later push (the real integration tests only until one has passed, because they spend real credits). WP Plugin Check and Lighthouse report on every PR, but only do their work when a file that ships in the free plugin, or their own set-up, has changed (the `payload` filter):
- PHPStan static analysis
- PHP compatibility matrix (8.1, 8.2, 8.3)
- Security audit (Composer + npm)
- Semgrep — security scan (PHP, OWASP Top 10); SARIF uploaded to Security tab
- WP Plugin Check — WordPress.org's plugin auditor (general/security/performance/accessibility)
- Lighthouse — front-end performance budget against a wp-env site
- E2E Playwright tests (runs on `ubuntu-latest` via wp-env)
- PR screenshots: desktop and phone screenshots of changed screens, posted as a PR comment (review aid, never fails the PR; see "PR screenshots (review aid)" above)
- PHP integration tests in two cells (wp-env with the mappings above): `free` runs the free plugin's tests; `free+pro` runs Plume Pro's, and checks that Plume Pro activates only next to Plume AI and that no Plume Pro string is in the free plugin
- WordPress.org zip guard: builds the free zip and fails if it contains Plume Pro or Freemius code, runs the shell tests for both zip scripts, and builds the stamped Plume Pro zip

`ci.yml` also runs Plume Pro's PHPCS, its unit and contract tests, and the same tests against the latest released Plume AI.

## Required GitHub Secrets

Live tests spend API credit, so they come in three sets, chosen with `PLUME_LIVE_SET`: `core` (the default,
run on pull requests that change providers, the proxy client, chat or tools, or carry the `run-live-tests`
label), `full` (run once before every release) and `measure` (manual dispatch of **PR Quality Checks** only).

The chat, SEO and browser tests run on Claude connected in WordPress, through a pinned copy of the Anthropic
provider plugin (`.github/actions/live-tests/get-anthropic-provider.sh`), with no key saved in Plume. Before a
release, the first three questions of the connected check also run (see `tests/RealTasks/README.md`). The other
live tests call Anthropic or the Worker directly. The Worker they call is the test service (the dev Worker),
never production, and the proxy tests set the CI site's credits back to zero there before they start.

For the real-integration job in `pr-checks.yml` to run live API calls, these must be set in the repo settings:

| Secret | Description |
|---|---|
| `CLAUDE_API_KEY` | Anthropic API key for the live tests that call Anthropic themselves, in the `real-integration` job. The tests that go through the plugin hide it, so it is never the test site's own key |
| `PLUME_CI_SITE_TOKEN` | Token of the CI test site, which the live proxy tests use to write through the Worker on that site's credits |

### Analytics export

The daily BigQuery export (`.github/workflows/analytics-export.yml`) uses its own GitHub
environment `analytics` (limited to `main`) and does nothing until the repository variable
`ANALYTICS_EXPORT_ENABLED` is `true`. Only the owner can set it up; see
[docs/analytics-setup.md](docs/analytics-setup.md) for every value.

| Name | Kind | Where |
|---|---|---|
| `CLOUDFLARE_ANALYTICS_TOKEN` | Secret | Environment `analytics` (read-only Account Analytics token) |
| `CLOUDFLARE_ACCOUNT_ID` | Variable | Environment `analytics` |
| `GCP_WORKLOAD_IDENTITY_PROVIDER` | Variable | Environment `analytics` |
| `GCP_SERVICE_ACCOUNT` | Variable | Environment `analytics` |
| `ANALYTICS_EARLIEST_DATE` | Variable (required) | Environment `analytics` |
| `ANALYTICS_AE_TIME_BOUNDS` | Variable (optional) | Environment `analytics` |
| `ANALYTICS_EXPORT_ENABLED` | Variable | Repository |

## Release Process

Releases are fully automated via semantic-release. Never bump version numbers manually.
See [RELEASING.md](RELEASING.md) for details.
