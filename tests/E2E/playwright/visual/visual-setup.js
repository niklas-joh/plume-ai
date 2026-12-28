/**
 * Global setup for the PR screenshot capture (playwright.config.visual.js).
 *
 * 1. Removes the previous run's PNGs, so a stale local shot is never published.
 * 2. Normalises the server-rendered state that would otherwise differ between
 *    a PR run (after the full suite) and a baseline run on `main` (no suite),
 *    in one WP-CLI call, and installs the cookie-gated visual-state mu-plugin
 *    (the two plan shots). See SERVER_STATE in fixtures.js for the full list.
 * 3. Logs in once and saves the session as storageState for every shot.
 *
 * Deliberately does NOT inject an API key or read CLAUDE_API_KEY: every Plume
 * REST call is answered by a fixture, so the capture never needs a provider.
 */

'use strict';

/* eslint-disable no-console -- setup progress is reported on the CI log. */

const fs = require( 'fs' );
const path = require( 'path' );
const { execFileSync } = require( 'child_process' );
const { chromium } = require( '@playwright/test' );
const { wpLogin } = require( '../helpers/login' );
const {
	DRAFT_PAGE_ID,
	DRAFT_PAGE_TITLE,
	DRAFT_PAGE_SECTIONS,
} = require( './fixtures' );

const OUT = path.resolve( __dirname, '../../../../.artifacts/screenshots/ci' );
const DEFAULT_PASS = 'C8IcqAWJu8F3dOw6E4ndWhIe'; // Same test-only value as global-setup.js.

/**
 * The WP-CLI command that makes the page the editor shots open, once. The ID is
 * fixed, so that the shots can name the page before the editor loads.
 *
 * @return {string} POSIX sh line.
 */
function draftPageCommand() {
	const quote = ( value ) => `'${ value.replace( /'/g, `'\\''` ) }'`;
	const content = quote( DRAFT_PAGE_SECTIONS.join( '\n\n' ) );
	return `wp post get ${ DRAFT_PAGE_ID } --field=ID >/dev/null 2>&1 || wp post create --import_id=${ DRAFT_PAGE_ID } --post_type=page --post_status=draft --post_title=${ quote(
		DRAFT_PAGE_TITLE
	) } --post_content=${ content } --post_date='2026-01-12 09:30:00' --post_date_gmt='2026-01-12 09:30:00' || echo "::warning::[screens setup] Could not make the draft page; the editor page shots will fail."`;
}

/**
 * Builds the shell script run once inside the wp-env CLI container.
 *
 * @param {string} user Test user login (validated by the caller).
 * @param {string} pass Test user password (validated by the caller).
 * @return {string} POSIX sh script.
 */
function buildCliScript( user, pass ) {
	return [
		'set -e',
		'wp() { command wp "$@" --allow-root; }',
		// Pretty permalinks: the route predicates read /wp-json/ paths first.
		'wp rewrite structure /%postname%/ --hard',
		'wp rewrite flush --hard',
		`wp user get ${ user } --field=login >/dev/null 2>&1 || wp user create ${ user } ${ user }@example.com --role=administrator --user_pass=${ pass }`,
		// The plan section of "Plan and usage" is PHP-rendered; the mu-plugin pins
		// its free-plan state per request, gated by a cookie only those shots set. Paths
		// come from WordPress constants (sh -c ignores wp-env's working dir), and
		// a failure only warns, so it costs the two plan shots, not the run.
		`wp eval '$d = WPMU_PLUGIN_DIR; $s = PLUME_DIR . "tests/E2E/playwright/visual/mu-plugins/plume-visual-state.php"; exit( wp_mkdir_p( $d ) && copy( $s, $d . "/plume-visual-state.php" ) ? 0 : 1 );' || echo "::warning::[screens setup] Could not install the visual-state mu-plugin; The plan shots will fail."`,
		// The baseline job runs no suite, so global-setup.js never sets the tier
		// there; without this every shot would differ by what the free tier shows.
		'wp option update plume_site_tier pro_managed',
		// Without a stored choice every chat shot would be the first card.
		'wp option update plume_connection managed',
		draftPageCommand(),
		// The dashboard Activity widget prints post dates from PHP ("Today, 6:34 am"),
		// which the browser clock cannot fake. The seeded posts take the install
		// time, so every run differed. A fixed past date renders as a stable
		// "Jan 12th, 9:30 am" instead of "Today".
		'fixed_date="2026-01-12 09:30:00"',
		'ids=$(wp post list --post_type=any --post_status=any --format=ids)',
		'[ -z "$ids" ] || wp post update $ids --post_date="$fixed_date" --post_date_gmt="$fixed_date" --quiet',
		'cids=$(wp comment list --format=ids)',
		'[ -z "$cids" ] || for c in $cids; do wp comment update "$c" --comment_date="$fixed_date" --comment_date_gmt="$fixed_date" --quiet; done',
		// Gravatar is cross-origin (aborted) and would leave a broken avatar.
		'wp option update show_avatars 0',
		`wp user meta update ${ user } admin_color fresh`,
	].join( '\n' );
}

/**
 * Playwright global setup entry point.
 *
 * @param {import('@playwright/test').FullConfig} config Resolved Playwright config.
 * @return {Promise<void>}
 */
async function visualSetup( config ) {
	const started = Date.now();
	const baseURL =
		config.projects[ 0 ]?.use?.baseURL ||
		process.env.WP_BASE_URL ||
		'http://localhost:8888';
	const user = process.env.WP_TEST_USER || 'nj_agent';
	const pass = process.env.WP_TEST_PASS || DEFAULT_PASS;

	// Interpolated into a shell script, so only plain tokens are accepted.
	if ( ! /^[a-z0-9_]+$/.test( user ) || ! /^[A-Za-z0-9]+$/.test( pass ) ) {
		throw new Error(
			'[screens setup] WP_TEST_USER/WP_TEST_PASS must be alphanumeric.'
		);
	}

	for ( const entry of [ 'desktop', 'phone', 'results.json', 'env.json' ] ) {
		fs.rmSync( path.join( OUT, entry ), { recursive: true, force: true } );
	}
	fs.mkdirSync( OUT, { recursive: true } );

	if ( /:(8888|8889)\b/.test( baseURL ) ) {
		execFileSync(
			'npx',
			[
				'wp-env',
				'run',
				'cli',
				'--',
				'sh',
				'-c',
				buildCliScript( user, pass ),
			],
			{ stdio: 'inherit' }
		);
	} else {
		// Never rewrite options on a non-wp-env site (e.g. the blog Docker).
		console.warn(
			`[screens setup] ${ baseURL } is not wp-env: skipping state normalisation. Shots will not match CI.`
		);
	}

	const browser = await chromium.launch();
	try {
		const page = await browser.newPage( { baseURL } );
		await wpLogin( page, { user, pass } );
		await page
			.context()
			.storageState( { path: path.join( OUT, '.auth.json' ) } );
	} finally {
		await browser.close();
	}

	console.log(
		`[screens setup] Ready in ${ Math.round(
			( Date.now() - started ) / 1000
		) }s.`
	);
}

module.exports = visualSetup;
