// @ts-check
/**
 * Real-API chat E2E journey — zero mocking.
 *
 * Chat on Claude connected in WordPress, in a real browser. It needs CLAUDE_API_KEY and
 * PLUME_LIVE_E2E=true, because it spends API credit, and the pinned provider plugin
 * (.github/actions/live-tests/get-anthropic-provider.sh). CI sets PLUME_LIVE_E2E only for
 * changes to providers, the proxy client, chat or tools, or with the `run-live-tests` label.
 *
 * The suite connects Claude before its tests and takes the key and the choice away again
 * afterwards, also when a test fails. The key is handed over in a file that is deleted at
 * once, so it is never on a command line, in a report or in the browser.
 *
 * Three short turns in two chats, on the cheapest model.
 */
const fs = require( 'fs' );
const path = require( 'path' );
const { execFileSync } = require( 'child_process' );
const { test, expect } = require( '@playwright/test' );
const { wpLogin } = require( '../helpers/login' );

const KEY_FILE = path.resolve( __dirname, '../../../../.artifacts/live-e2e-key' );
const BASE_URL = process.env.WP_BASE_URL || 'http://localhost:8888';

// The set-up and clean-up run through wp-env's cli container, which works on port 8888.
const canRun = () =>
	!! process.env.CLAUDE_API_KEY &&
	'true' === process.env.PLUME_LIVE_E2E &&
	/:8888\b/.test( BASE_URL );

test.skip(
	() => ! canRun(),
	'Real-API E2E needs wp-env, CLAUDE_API_KEY and PLUME_LIVE_E2E=true.'
);

// Real LLM calls can take up to 30 s; increase timeout for this suite.
test.setTimeout( 90_000 );

/**
 * Runs one stage of helpers/connected-claude.php inside the test site.
 *
 * @param {'load'|'connect'|'restore'} stage What to do.
 */
function connectedClaude( stage ) {
	execFileSync(
		'npx',
		[
			'wp-env',
			'run',
			'cli',
			'--',
			'wp',
			'eval',
			`define( "PLUME_E2E_STAGE", "${ stage }" ); require PLUME_DIR . "tests/E2E/playwright/helpers/connected-claude.php";`,
		],
		{ stdio: 'inherit' }
	);
}

test.describe( 'Real-API chat (no mocking)', () => {
	test.beforeAll( () => {
		if ( ! canRun() ) {
			return;
		}
		connectedClaude( 'load' );
		fs.mkdirSync( path.dirname( KEY_FILE ), { recursive: true } );
		try {
			fs.writeFileSync( KEY_FILE, process.env.CLAUDE_API_KEY ?? '' );
			connectedClaude( 'connect' );
		} finally {
			fs.rmSync( KEY_FILE, { force: true } );
		}
	} );

	test.afterAll( () => {
		if ( canRun() ) {
			connectedClaude( 'restore' );
		}
	} );

	test.beforeEach( async ( { page } ) => {
		await wpLogin( page );
	} );

	test( 'sends a real message and receives a non-empty AI response', async ( { page } ) => {
		// Zero mocking. ChatApp creates the conversation inline on first send.
		await page.goto( '/wp-admin/admin.php?page=plume' );
		await page.waitForSelector( '.plume-chat', { timeout: 15_000 } );

		await page.fill( '.plume-composer__input', 'Reply with only the word "pong".' );
		await page.locator( '.plume-composer__input' ).press( 'Enter' );

		const aiBubble = page.locator( '.plume-bubble--ai .plume-bubble__content' ).last();
		await expect( aiBubble ).not.toBeEmpty( { timeout: 60_000 } );

		const text = await aiBubble.innerText();
		expect( text.trim().length ).toBeGreaterThan( 0 );
	} );

	test( 'consecutive messages maintain conversation context', async ( { page } ) => {
		await page.goto( '/wp-admin/admin.php?page=plume' );
		await page.waitForSelector( '.plume-chat', { timeout: 15_000 } );

		await page.fill( '.plume-composer__input', 'My secret number is 42. Acknowledge with just "ack".' );
		await page.locator( '.plume-composer__input' ).press( 'Enter' );
		await expect(
			page.locator( '.plume-bubble--ai .plume-bubble__content' ).last()
		).not.toBeEmpty( { timeout: 60_000 } );

		await page.fill( '.plume-composer__input', 'What was my secret number? Reply with just the number.' );
		await page.locator( '.plume-composer__input' ).press( 'Enter' );

		const bubbles = page.locator( '.plume-bubble--ai .plume-bubble__content' );
		await expect( bubbles ).toHaveCount( 2, { timeout: 60_000 } );
		// Wait for the second bubble to have content before asserting on it.
		await expect( bubbles.last() ).not.toBeEmpty( { timeout: 60_000 } );
		expect( await bubbles.last().innerText() ).toContain( '42' );
	} );
} );
