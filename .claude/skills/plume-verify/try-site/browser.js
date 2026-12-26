/**
 * Open the try-out site as the administrator, at laptop or phone size.
 *
 * Console errors are collected in `errors`. Waits are long, because each AI answer is written by
 * hand while the page waits, so wait for the thing you expect to see rather than a fixed time.
 */
'use strict';

// eslint-disable-next-line import/no-extraneous-dependencies -- installed on the machine, not by the project.
const { chromium, devices } = require( 'playwright' );

const url = `http://127.0.0.1:${ process.env.TRY_PORT || 8899 }`;

/**
 * Start a browser and sign in.
 *
 * @param {Object}  [options]       Options.
 * @param {boolean} [options.phone] Use a phone sized screen.
 * @return {Promise<Object>} `browser`, `context`, `page`, `errors` and the site `url`.
 */
async function open( { phone = false } = {} ) {
	const browser = await chromium.launch( { args: [ '--no-proxy-server' ] } );
	const context = await browser.newContext(
		phone
			? devices[ 'iPhone 13' ]
			: { viewport: { width: 1280, height: 800 } }
	);
	context.setDefaultTimeout( 600000 );
	const page = await context.newPage();
	const errors = [];
	page.on( 'pageerror', ( error ) => errors.push( error.message ) );
	page.on( 'console', ( message ) => {
		if ( message.type() === 'error' ) {
			errors.push( message.text() );
		}
	} );
	await page.goto( `${ url }/wp-login.php` );
	// WordPress moves focus to the user name box shortly after load, so wait for that first.
	await page.waitForTimeout( 500 );
	await page.fill( '#user_login', 'admin' );
	await page.fill( '#user_pass', 'password' );
	await Promise.all( [
		page.waitForURL( /wp-admin/ ),
		page.click( '#wp-submit' ),
	] );
	return { browser, context, page, errors, url };
}

module.exports = { open, url };
