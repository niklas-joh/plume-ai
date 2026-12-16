// @ts-check
// TEMPORARY: measures how often the login form loses a typed password, by
// typing at every point around WordPress's 200ms focus timer. No submit.
const { test } = require( '@playwright/test' );
const { fillLoginForm } = require( '../helpers/login' );

const USER = 'nj_agent';
const PASS = process.env.WP_TEST_PASS ?? 'C8IcqAWJu8F3dOw6E4ndWhIe';

test( 'login race probe (temporary)', async ( { page } ) => {
	test.setTimeout( 900_000 );
	/** @type {Record<string, { ok: number, bad: number, badAt: string[] }>} */
	const res = {
		legacy: { ok: 0, bad: 0, badAt: [] },
		fixed: { ok: 0, bad: 0, badAt: [] },
	};
	const t0 = Date.now();
	for ( const mode of [ 'legacy', 'fixed' ] ) {
		const from = 100;
		const step = mode === 'legacy' ? 1 : 2;
		const count = mode === 'legacy' ? 160 : 80;
		for ( let i = 0; i < count; i++ ) {
			const delay = from + i * step;
			await page.goto( '/wp-login.php', { waitUntil: 'domcontentloaded' } );
			await page.waitForSelector( '#user_login', { state: 'visible' } );
			await page.waitForTimeout( delay );
			if ( mode === 'legacy' ) {
				await page.fill( '#user_login', USER );
				await page.fill( '#user_pass', PASS );
			} else {
				await fillLoginForm( page, USER, PASS );
			}
			await page.waitForTimeout( 350 );
			const got = await page.evaluate( () => ( {
				u: /** @type {HTMLInputElement} */ ( document.getElementById( 'user_login' ) ).value.length,
				p: /** @type {HTMLInputElement} */ ( document.getElementById( 'user_pass' ) ).value.length,
			} ) );
			if ( got.u === USER.length && got.p === PASS.length ) {
				res[ mode ].ok++;
			} else {
				res[ mode ].bad++;
				res[ mode ].badAt.push( `${ delay }ms(u=${ got.u },p=${ got.p })` );
			}
		}
	}
	console.log( '[PROBE] ' + JSON.stringify( res ) + ` in ${ Math.round( ( Date.now() - t0 ) / 1000 ) }s` );
} );
