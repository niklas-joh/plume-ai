# Contributing to Plume

## Prerequisites

- Docker Desktop (running)
- Node.js 20+
- PHP 8.2+
- Composer 2+

## First-time Setup

```bash
composer install
composer install --working-dir=plume-pro
npm install
npx playwright install chromium
```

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

The repository holds two plugins: the free plugin at the root (slug `plume`, on WordPress.org) and the Plume Pro add-on in `plume-pro/` (slug `plume-pro`, sold and updated through Freemius). The free plugin also carries the Freemius SDK for its own Freemius product (see "Freemius SDK in the free plugin" below). Pro has the header `Requires Plugins: plume`, which WordPress matches against folder names, so locally the free plugin must sit in `plugins/plume`, not `plugins/plume-ai`. Map both with `.wp-env.override.json` (CI writes the same file):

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
- Changing the Extension API: an addition adds a capability to `Api::CAPABILITIES` and the manifest; removing or changing anything needs a new `Api::VERSION_MAJOR`. `tests/Unit/Extension/ManifestTest.php` compares with the manifest at the latest release tag.
- Pro has its own text domain (`plume-pro`), prefixes (`plume_pro`, `Plume\Pro`, `PLUME_PRO`) and PHPCS ruleset: run `cd plume-pro && ../vendor/bin/phpcs`.
- The free plugin ships the Freemius SDK only at `vendor/freemius/` (committed by hand, not through Composer) and the Freemius snippet in `plume.php`. `bin/check-wporg-zip.sh` fails the WordPress.org zip if it contains Plume Pro code or a Freemius secret, or Freemius code anywhere else.

Freemius settings are read from `wp-config.php` until the live product exists. Use the sandbox product while developing, and never commit these values:

```php
define( 'PLUME_PRO_FS_ID', '12345' );
define( 'PLUME_PRO_FS_PUBLIC_KEY', 'pk_...' );
define( 'PLUME_PRO_FS_SECRET_KEY', 'sk_...' ); // Development only; turns on sandbox mode.
```

Without them, Plume Pro still boots next to Plume AI but does not start the Freemius SDK. With them, the licence activation screen opens at `wp-admin/admin.php?page=plume-pro` (a page without a menu item), and after activation the Account page appears under the Plume AI menu.

### Freemius SDK in the free plugin

The free plugin starts the Freemius SDK from `plume.php`, using the snippet Freemius generated for the product. The SDK itself is committed at `vendor/freemius/`:

- Provenance: Freemius SDK 2.13.5, tag `2.13.5`, commit `0875c4e`, with `README.md` removed (it contains a sample secret key, which the zip guard and secret scanners would flag). No SDK file is edited.
- It is not a Composer dependency, so `composer audit` and Dependabot cannot see it. The root `.gitignore` ignores the children of `vendor/` and re-includes `vendor/freemius`, so `git status` shows every file of an upgrade. The SDK also exists in `plume-pro/composer.json` (the same pin) because Plume Pro installs its own copy; the free plugin needs the committed one because the snippet requires `vendor/freemius/start.php`.
- CI caches of `vendor` exclude `vendor/freemius` (`!vendor/freemius`), so a restored cache never puts an old SDK over the checkout. Keep that line in every `actions/cache` step that caches `vendor`.
- The repo copy of `plume.php` is the premium flavoured variant (`is_premium` and `is_premium_only` are true, plus the `wp_org_gatekeeper` line), so the premium flow can be tested from this branch. The WordPress.org zip is built from it: `bin/build-wporg.sh` rewrites only the shipped copy through `bin/apply-free-freemius-flavour.sh` (it removes the gatekeeper line, turns both flags off and passes `false` to `set_basename`), and `bin/check-wporg-zip.sh` fails the zip if any of those reach it, or if the free settings are missing from it, whatever the quote style or line breaks. The premium zip for `plume-ai-pro` is not built by anything in this repository yet (owner decision pending).
- CI test jobs run against the free flavour. Every job that starts wp-env from the checkout (PHP integration, Real Integration, end-to-end, screenshots) first runs `bin/apply-free-freemius-flavour.sh plume.php`, the same rewrite the WordPress.org build applies, so the tests cover what ships and the SDK's licence screen never replaces the Plume admin pages. Jobs that use the built `dist/` already get it from `bin/build-wporg.sh`. Do not add constants, filters or bootstrap changes to quiet the SDK in CI.
- To try the premium flow locally, use the repo `plume.php` as it is and put your own Freemius settings in your own `wp-config.php` (never commit them). Do not run the rewrite script on your working copy of `plume.php` unless you intend to commit the free flavour; `git checkout plume.php` undoes it.
- `plume.php` defines `FS_SDK__SSLVERIFY` as true before the SDK loads, because the SDK defaults to not verifying TLS. A `wp-config.php` definition still wins.

To upgrade the SDK:

1. Clone the new tag of `https://github.com/Freemius/wordpress-sdk`, then run `git archive HEAD | tar -x -C vendor/freemius` into an emptied `vendor/freemius`.
2. Delete `vendor/freemius/README.md`.
3. Bump the SDK pin in `plume-pro/composer.json` and its lock file to the same version, update the provenance line above, and run `bats tests/shell/check-wporg-zip.bats`, `bash bin/build-wporg.sh --skip-build`, `bash bin/check-wporg-zip.sh dist/plume-*.zip` and PHPStan.
4. Bump nothing else by hand.
5. Put the upstream tag, its commit and the SHA-256 of `git archive` of that tag (before README.md is removed) in the PR description, so a reviewer can reproduce the drop-in. `claude-code-review.yml` ignores `vendor/freemius/**`, so an SDK bump gets no automated code review and relies on the owner's review.

The Freemius secret key and the developer constants used for local testing live only in a developer's own `wp-config.php`. Never put them in a committed file, an issue, a pull request or a commit message.

## Running Checks Locally

### PHP linting (PHPCS)
```bash
composer run phpcs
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

The second form runs Pro's tests against another copy of the free plugin, as the CI job "Plume Pro against the released Plume AI" does with the latest release tag.

```bash
bash bin/build-wporg.sh && bash bin/check-wporg-zip.sh dist/plume-*.zip
```

```bash
bash bin/build-pro.sh
```

`build-pro.sh` writes only to `dist-pro/`, so the Pro zip can never be attached to a GitHub release (whose asset glob is `dist/plume-*.zip`), and it fails if the zip contains anything that looks like a Freemius secret key.

### E2E tests (Playwright)
```bash
npm run env:start          # start wp-env if not running
npm run test:e2e           # run all specs
npm run test:e2e:ui        # interactive UI mode
npm run test:e2e:debug     # step-through debug mode
npm run test:e2e:report    # open the last HTML report
```

### PR screenshots (review aid)

On every PR that touches the UI, CI captures each Plume screen at desktop (1440×900) and phone (390×844 @2×) size and posts a comment with a before/after table for the screens that changed against `main`. It is a review aid, not a pass/fail check: a failed capture only adds a warning.

Run the same capture locally against wp-env:

```bash
npm run env:start          # start wp-env if not running
npm run test:e2e:screens   # PNGs land in .artifacts/screenshots/ci/{desktop,phone}/
```

- The setup step sets the wp-env site tier to `pro_managed`, marks onboarding as seen and turns off avatars, so the shots match CI. It never stores an API key.
- Every `plume/v1` request is answered by a fixture and every other origin is blocked, so the capture never calls an AI provider. An unmocked Plume route fails that screen with `unmocked Plume route(s)` on purpose: add a fixture for it.
- To add a screen, add an entry to `tests/E2E/playwright/visual/screens.json` and a matching capture in `screens.spec.js`.
- Site-level admin notices are hidden and the WordPress version is masked, so they never show up as changes.
- Images are stored on the CI-only `gh-pages` branch, under its `screenshots/` folder. Never merge it or base work on it.

## Git Hooks

Hooks are installed automatically by `npm install`:

| Hook | When | What it does |
|---|---|---|
| pre-commit | Every commit | Builds assets if `src/` changed; runs PHPCS on staged PHP files |
| pre-push | Every push | Full PHPCS + PHPStan pass |

## Branch & PR Rules

- Never commit directly to `main` — always use a feature branch
- Branch naming: `feat/`, `fix/`, `chore/`, `refactor/`, `test/`
- PR titles must follow [Conventional Commits](https://www.conventionalcommits.org/): `feat(scope): description`
- All PRs target `main` directly

## CI Checks on PRs

When you open a PR against `main`, two workflows run:

**`ci.yml`** (existing):
- PHPCS coding standards
- PHPUnit unit tests
- JS/CSS linting
- Conventional commit lint

**`pr-checks.yml`** (new):
- PHPStan static analysis
- PHP compatibility matrix (8.1, 8.2, 8.3)
- Security audit (Composer + npm)
- Semgrep — security scan (PHP, OWASP Top 10); SARIF uploaded to Security tab
- WP Plugin Check — WordPress.org's plugin auditor (general/security/performance/accessibility)
- Lighthouse — front-end performance budget against a wp-env site
- E2E Playwright tests (runs on `ubuntu-latest` via wp-env)
- PR screenshots: desktop and phone screenshots of changed screens, posted as a PR comment (review aid, never fails the PR; see "PR screenshots (review aid)" above)
- PHP integration tests in two cells: `free` and `free+pro` (wp-env with the mappings above). The `free+pro` cell also checks that Plume Pro activates only next to Plume AI and that no Plume Pro string is in the free plugin
- WordPress.org zip guard: builds the free zip and fails if it contains Plume Pro code or a Freemius secret, or Freemius code outside `vendor/freemius`

`ci.yml` also runs Plume Pro's PHPCS, its unit and contract tests, and the same tests against the latest released Plume AI.

## Required GitHub Secrets

For the real-integration job in `pr-checks.yml` to run live API calls, these must be set in the repo settings:

| Secret | Description |
|---|---|
| `CLAUDE_API_KEY` | Anthropic API key for live API calls in the `real-integration` job |
| `PLUME_CI_SITE_TOKEN` | Site token for proxy authentication in the `real-integration` job |
| `PLUME_PROXY_URL` | Proxy endpoint URL used by the `real-integration` job |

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
