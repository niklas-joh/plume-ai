// @ts-check
/**
 * Shared Playwright login helpers.
 *
 * Credentials come from the WP_TEST_USER / WP_TEST_PASS environment variables
 * (see .env.example). They fall back to the test-only account that
 * global-setup.js creates inside the throwaway wp-env site.
 */

const DEFAULT_USER = 'nj_agent';
const DEFAULT_PASS = 'C8IcqAWJu8F3dOw6E4ndWhIe';

/**
 * Types the credentials into the WordPress login form and checks they stuck.
 *
 * Why this waits first: wp-login.php moves focus to the username box, and
 * selects it, from a timer about 200ms after the page loads. Playwright types
 * into whichever box has focus at that instant, so a password typed in the
 * few milliseconds around the timer landed in the username box. The password
 * box stayed empty, the browser refused to submit a form with an empty
 * required field, and with no request sent the test sat on the login page for
 * its whole timeout. Waiting for that focus move means nothing is left that
 * can take focus away. Checking the values afterwards covers any other way a
 * box could end up wrong.
 *
 * Call this on a page that has already opened wp-login.php.
 *
 * @param {import('@playwright/test').Page} page
 * @param {string} [user] Login name. Defaults to WP_TEST_USER.
 * @param {string} [pass] Password. Defaults to WP_TEST_PASS.
 */
async function fillLoginForm( page, user, pass ) {
	const login = user ?? process.env.WP_TEST_USER ?? DEFAULT_USER;
	const password = pass ?? process.env.WP_TEST_PASS ?? DEFAULT_PASS;

	await page.waitForSelector( '#user_login', { state: 'visible' } );

	// A page without the focus script has nothing to wait for, so carry on.
	await page
		.waitForFunction(
			() => document.activeElement?.id === 'user_login',
			undefined,
			{ timeout: 5_000 }
		)
		.catch( () => {} );

	for ( let attempt = 1; attempt <= 3; attempt++ ) {
		await page.fill( '#user_login', login );
		await page.fill( '#user_pass', password );
		const stuck = await page.evaluate(
			( [ u, p ] ) =>
				/** @type {HTMLInputElement} */ ( document.getElementById( 'user_login' ) ).value === u &&
				/** @type {HTMLInputElement} */ ( document.getElementById( 'user_pass' ) ).value === p,
			[ login, password ]
		);
		if ( stuck ) {
			return;
		}
		// Not expected once the focus move has been waited for. Say so, so a
		// new cause shows in the log instead of passing quietly.
		console.warn( `[login] form lost the typed credentials (try ${ attempt } of 3).` );
	}
	throw new Error( 'The login form did not keep the typed credentials after 3 tries.' );
}

/**
 * Logs in through wp-login.php and waits for wp-admin to load.
 *
 * @param {import('@playwright/test').Page} page
 * @param {{ user?: string, pass?: string }} [credentials] Overrides for the
 *        WP_TEST_USER / WP_TEST_PASS defaults.
 */
async function wpLogin( page, credentials = {} ) {
	await page.goto( '/wp-login.php' );
	await fillLoginForm( page, credentials.user, credentials.pass );
	await Promise.all( [
		page.waitForURL( '**/wp-admin/**' ),
		page.click( '#wp-submit' ),
	] );
}

module.exports = { wpLogin, fillLoginForm };
