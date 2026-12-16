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
	const noisy = ( r ) => [ 'stylesheet', 'script', 'image', 'font' ].includes( r.resourceType() );
	page.on( 'request', ( r ) => {
		open.set( r, ms() );
		if ( ! noisy( r ) ) {
			log.push( `${ ms() } > ${ r.method() } ${ r.url().slice( 0, 140 ) }` );
		}
	} );
	page.on( 'requestfinished', ( r ) => {
		open.delete( r );
		if ( ! noisy( r ) ) {
			log.push( `${ ms() } < ${ r.url().slice( 0, 140 ) }` );
		}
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

	// In-page recorder: what happens to the form and to the click.
	await page.addInitScript( () => {
		if ( ! location.pathname.includes( 'wp-login.php' ) ) {
			return;
		}
		const w = /** @type {any} */ ( window );
		const t = performance.now.bind( performance );
		w.__d = [];
		const d = ( m ) => w.__d.push( Math.round( t() ) + ' ' + m );
		const desc = ( n ) => ( n && n.nodeType === 1 ? n.tagName + '#' + n.id + '.' + n.className : String( n && n.nodeName ) );
		document.addEventListener( 'DOMContentLoaded', () => {
			d( 'DOMContentLoaded' );
			const form = document.getElementById( 'loginform' );
			if ( form ) {
				w.__form = form;
				form.addEventListener( 'submit', ( e ) => d( 'submit dp=' + e.defaultPrevented ), true );
			}
			new MutationObserver( ( list ) => list.forEach( ( m ) => {
				const hit = [ ...m.addedNodes, ...m.removedNodes ].filter( ( n ) => n.nodeType === 1 );
				if ( hit.length || m.type === 'attributes' ) {
					d( 'mut ' + m.type + ' target=' + desc( m.target ) + ' attr=' + ( m.attributeName || '' ) + ' +' + m.addedNodes.length + ' -' + m.removedNodes.length );
				}
			} ) ).observe( document.body, { childList: true, subtree: true, attributes: true, attributeFilter: [ 'disabled', 'class', 'type' ] } );
		} );
		window.addEventListener( 'load', () => d( 'load' ) );
		[ 'input', 'change', 'focusin', 'reset', 'invalid' ].forEach( ( ev ) =>
			document.addEventListener( ev, ( e ) => {
				const el = /** @type {any} */ ( e.target );
				d( ev + ' #' + ( el && el.id ) + ' len=' + ( el && typeof el.value === 'string' ? el.value.length : '-' ) );
			}, true )
		);
		[ 'pointerdown', 'mousedown', 'mouseup', 'click' ].forEach( ( ev ) =>
			document.addEventListener( ev, ( e ) => {
				d( ev + ' target=' + desc( e.target ) );
				setTimeout( () => d( ev + ' after dp=' + e.defaultPrevented ), 0 );
			}, true )
		);
	} );

	await page.goto( '/wp-login.php' );
	await page.waitForSelector( '#user_login', { state: 'visible' } );
	log.push( `${ ms() } FILL-USER` );
	await page.fill( '#user_login', process.env.WP_TEST_USER ?? 'nj_agent' );
	log.push( `${ ms() } FILL-PASS` );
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
		let inPage = '';
		try {
			inPage = JSON.stringify( await page.evaluate( () => {
				const w = /** @type {any} */ ( window );
				const btn = document.getElementById( 'wp-submit' );
				const u = /** @type {HTMLInputElement|null} */ ( document.getElementById( 'user_login' ) );
				const p = /** @type {HTMLInputElement|null} */ ( document.getElementById( 'user_pass' ) );
				return {
					events: w.__d,
					sameForm: w.__form === document.getElementById( 'loginform' ),
					btnDisabled: btn ? btn.disabled : null,
					btnHtml: btn ? btn.outerHTML.slice( 0, 200 ) : null,
					userLen: u ? u.value.length : null,
					passLen: p ? p.value.length : null,
					inputs: [ ...document.querySelectorAll( '#loginform input, #loginform button' ) ].map(
						( i ) => ( /** @type {any} */ ( i ).id + ':' + ( /** @type {any} */ ( i ).type ) + ':len=' + ( /** @type {any} */ ( i ).value || '' ).length + ( /** @type {any} */ ( i ).required ? ':required' : '' ) + ( i.isConnected ? '' : ':DETACHED' ) )
					),
					valid: /** @type {HTMLFormElement|null} */ ( document.getElementById( 'loginform' ) )?.checkValidity(),
					pwdHtml: document.querySelector( '.wp-pwd' )?.outerHTML.slice( 0, 700 ),
					active: document.activeElement ? document.activeElement.id : null,
				};
			} ) );
		} catch {
			// Best effort only.
		}
		try {
			title = await page.title();
			err = ( await page.locator( '#login_error' ).first().textContent( { timeout: 1000 } ) ) ?? '';
			readyState = await page.evaluate( () => document.readyState );
		} catch {
			// Best effort only.
		}
		console.log(
			'[LOGIN-DIAG] timeout after ' + ms() + 'ms\n' +
			'inPage=' + inPage + '\nurl=' + page.url() + ' title=' + title + ' readyState=' + readyState + ' loginError=' + err.trim() + '\n' +
			'PENDING:\n' + pending.join( '\n' ) + '\nTIMELINE:\n' + log.join( '\n' )
		);
		throw e;
	}
}

module.exports = { wpLogin };
