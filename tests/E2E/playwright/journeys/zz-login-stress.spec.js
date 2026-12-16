// @ts-check
// TEMPORARY: repeats the login many times, 8 at once, to catch the rare hang.
const { test } = require( '@playwright/test' );
const { wpLogin } = require( '../helpers/login' );

test( 'login stress (temporary)', async ( { browser } ) => {
	test.setTimeout( 600_000 );
	const baseURL = test.info().project.use.baseURL;
	let ok = 0;
	let hung = 0;
	const t0 = Date.now();
	for ( let batch = 0; batch < 12; batch++ ) {
		await Promise.all(
			Array.from( { length: 8 }, async () => {
				const ctx = await browser.newContext( { baseURL } );
				const page = await ctx.newPage();
				try {
					await wpLogin( page );
					ok++;
				} catch {
					hung++;
				} finally {
					await ctx.close();
				}
			} )
		);
	}
	console.log( `[STRESS] ok=${ ok } hung=${ hung } in ${ Math.round( ( Date.now() - t0 ) / 1000 ) }s` );
} );
