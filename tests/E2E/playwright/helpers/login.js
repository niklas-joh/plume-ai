// @ts-check
/**
 * TEMPORARY DIAGNOSTIC VERSION: finds out what a hung login is waiting on.
 * Replaced by the real fix once the cause is known.
 *
 * Credentials come from WP_TEST_USER / WP_TEST_PASS environment variables
 * (see .env.example). Falls back to 'nj_agent' / '' when unset.
 *
 * @param {import('@playwright/test').Page} page
 */
async function wpLogin( page ) {
	const t0 = Date.now();
	/** @type {Map<import('@playwright/test').Request, number>} */
	const open = new Map();
	/** @type {string[]} */
	const log = [];
	const ms = () => Date.now() - t0;
	// Listeners are not torn down because each test gets a fresh page whose
	// lifetime is shorter than the test itself — no accumulation risk.
	page.on( 'request', ( r ) => {
		open.set( r, ms() );
		log.push( `${ ms() } > ${ r.method() } ${ r.url().slice( 0, 140 ) }` );
	} );
	page.on( 'requestfinished', ( r ) => {
		open.delete( r );
		log.push( `${ ms() } < ${ r.url().slice( 0, 140 ) }` );
	} );
	page.on( 'requestfailed', ( r ) => {
		open.delete( r );
		log.push( `${ ms() } x ${ r.url().slice( 0, 140 ) } ${ r.failure()?.errorText }` );
	} );
	page.on( 'framenavigated', ( f ) => {
		if ( f === page.mainFrame() ) {
			log.push( `${ ms() } NAV ${ f.url() }` );
		}
	} );
	page.on( 'load', () => log.push( `${ ms() } LOAD ${ page.url() }` ) );

	await page.goto( '/wp-login.php' );
	await page.waitForSelector( '#user_login', { state: 'visible' } );
	await page.fill( '#user_login', process.env.WP_TEST_USER ?? 'nj_agent' );
	await page.fill( '#user_pass', process.env.WP_TEST_PASS ?? '' );
	log.push( `${ ms() } CLICK` );
	await page.click( '#wp-submit' );
	try {
		await page.waitForURL( '**/wp-admin/**', { timeout: 20_000 } );
	} catch ( e ) {
		const pending = [ ...open.entries() ].map(
			( [ r, at ] ) => `${ at } ${ r.method() } ${ r.url().slice( 0, 140 ) } (${ r.resourceType() })`
		);
		let title = '';
		let err = '';
		let readyState = '';
		try {
			title = await page.title();
			err = ( await page.locator( '#login_error' ).first().textContent( { timeout: 1000 } ) ) ?? '';
			readyState = await page.evaluate( () => document.readyState );
		} catch {
			// Best effort only.
		}
		console.log(
			'[LOGIN-DIAG] timeout after ' + ms() + 'ms\n' +
			'url=' + page.url() + ' title=' + title + ' readyState=' + readyState + ' loginError=' + err.trim() + '\n' +
			'PENDING:\n' + pending.join( '\n' ) + '\nTIMELINE:\n' + log.join( '\n' )
		);
		throw e;
	}
}

module.exports = { wpLogin };
