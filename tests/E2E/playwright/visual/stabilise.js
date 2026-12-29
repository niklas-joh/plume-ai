/**
 * Determinism and isolation helpers for the PR screenshot capture.
 *
 * `prepare()` installs, before the first navigation:
 *  - a fixed clock (Date only; timers keep running so React and apiFetch work),
 *  - `plumeData` overrides (see SERVER_STATE in fixtures.js),
 *  - a freeze stylesheet (no motion, no environment-driven notices, no dashboard
 *    widget content),
 *  - a default-deny network router.
 *
 * `shoot()` waits for fonts and images, removes focus rings, fails with a
 * named message if any Plume route was left unmocked, and writes the PNG.
 */

'use strict';

const path = require( 'path' );
const { expect } = require( '@playwright/test' );
const { FIXED_NOW, PLUME_DATA } = require( './fixtures' );

const OUT = path.resolve( __dirname, '../../../../.artifacts/screenshots/ci' );

// Kept well inside the per-test timeout (`timeout` in playwright.config.visual.js),
// so a network-idle stall fails with the pending list below instead of a bare
// test timeout. Keep this comfortably under that figure if the config changes.
const NETWORK_IDLE_TIMEOUT = 20000;

const FREEZE_CSS = `
*, *::before, *::after {
	transition: none !important;
	animation: none !important;
	caret-color: transparent !important;
}
/* A WordPress modal is the box its header is placed in only while its opening
   animation is kept, which the rule above switches off. */
.components-modal__frame {
	position: relative;
}
/* Environment-driven notices (core nags; Plume's site-level
   SiteUnreachable/TierSyncBackfill/Activation notices, whose state depends on
   whether wp-env reached the Worker). Inline notices inside a screen stay. */
#wpbody-content .notice:not(.inline),
#wpbody-content .update-nag,
#wpbody-content > .updated,
#wpbody-content > .error,
#wp-admin-bar-updates,
#adminmenu .update-plugins {
	display: none !important;
}
/* Dashboard widget bodies (core and Plume Usage) change between runs (Events
   and News feeds, Activity post times, At a Glance counts, Quick Draft's recent
   drafts). Only the command-palette screen sits over the dashboard. Collapsing
   them to their title bars keeps the layout fixed whatever they held, and
   nothing is drawn over the palette itself. */
#dashboard-widgets .postbox .inside {
	display: none !important;
}
`;

/**
 * Returns the REST route of a request URL, or null for non-REST requests.
 *
 * Handles both pretty (`/wp-json/plume/v1/x`) and plain (`?rest_route=/plume/v1/x`)
 * permalinks, so the router does not depend on the permalink setting.
 *
 * @param {URL} url Request URL.
 * @return {?string} Route such as `/plume/v1/conversations`, without query string.
 */
function restRoute( url ) {
	const at = url.pathname.indexOf( '/wp-json/' );
	if ( at !== -1 ) {
		return url.pathname
			.slice( at + '/wp-json'.length )
			.replace( /\/$/, '' );
	}
	const param = url.searchParams.get( 'rest_route' );
	return param ? param.replace( /\/$/, '' ) : null;
}

/**
 * Builds a JSON response descriptor for a mock handler.
 *
 * @param {number} status  HTTP status.
 * @param {unknown} body    JSON-serialisable body.
 * @param {Object} headers Extra response headers.
 * @return {{status: number, body: string, headers: Object}} Response descriptor.
 */
function json( status, body, headers = {} ) {
	return {
		status,
		body: JSON.stringify( body ),
		headers: { 'content-type': 'application/json', ...headers },
	};
}

/**
 * One server-sent event frame, as the plugin writes it.
 *
 * @param {string} event Event name, e.g. `run.open`.
 * @param {Object} data  Payload.
 * @param {number} [id]  Frame id.
 * @return {string} Frame text.
 */
function sseFrame( event, data, id = 1 ) {
	return `id: ${ id }\nevent: ${ event }\ndata: ${ JSON.stringify(
		data
	) }\n\n`;
}

/**
 * Prepares a fresh page for a deterministic, offline-safe capture.
 *
 * Default-deny is the safety guarantee: any cross-origin request is aborted,
 * and any `plume/v1` or `plume-pro/v1` request without a matching fixture gets a 599 and is
 * recorded, which makes `shoot()` fail with a named message. No Plume REST
 * call reaches PHP unless its handler says `pass`, which is for reads only,
 * so the capture cannot trigger an AI provider or Worker call server-side.
 *
 * @param {import('@playwright/test').Page} page
 * @param {Object}  opts
 * @param {string}  opts.baseURL      Site origin; every other origin is aborted.
 * @param {Array<{method: string, route: RegExp, reply?: ?Object, pass?: boolean}>} [opts.handlers] Plume
 *        mocks; `route` is matched against the part after `/plume/v1` or `/plume-pro/v1`. A `null`
 *        reply never answers, for loading states (shoot with networkIdle: false).
 *        A handler may carry `replies: []` instead of `reply`: they are served
 *        in order, one per request (the last repeats), and a `null` entry stays
 *        pending. The counter lives inside this prepare() call, so screens do
 *        not leak state into each other. A reply may carry `after`, a promise
 *        it waits for before being sent, so that requests made together can be
 *        answered in a set order. A GET handler with `pass: true` lets the request
 *        through to PHP, for an answer no fixture can give (such as addresses
 *        signed with a nonce). Use it only for a route that changes nothing.
 * @param {Object}  [opts.plumeData]  Extra `plumeData` overrides for this screen.
 * @param {?Object} [opts.postLists]  `{ posts, pages }` to serve for the shared post list.
 * @param {?string} [opts.serverState] State name pinned server-side by the
 *        visual-state mu-plugin (sent as the `plume_visual_state` cookie, on
 *        this browser context only).
 * @param {Array<function(URL): boolean>} [opts.block] Same-origin requests to abort,
 *        for core screens whose widgets fetch from wordpress.org server-side.
 * @param {Array<{method: string, route: RegExp, chunks: string[], hold?: boolean}>} [opts.streams]
 *        Streamed `plume/v1` replies (server-sent events). `route.fulfill()` can only
 *        deliver a whole body, so a mid-stream state needs a `window.fetch` override
 *        installed before the page loads: a matching request gets a `text/event-stream`
 *        Response whose body yields `chunks` (see `sseFrame()`) and, with `hold`, never
 *        ends. Matched requests are recorded in `log.seen`; every other request still
 *        goes through the default-deny router below.
 * @return {Promise<{seen: string[], violations: string[], aborted: string[], pending: Map<string, number>}>}
 *         Live request log used by `shoot()` and by screen-specific waits.
 */
async function prepare(
	page,
	{
		baseURL,
		handlers = [],
		plumeData = {},
		postLists = null,
		block = [],
		serverState = null,
		streams = [],
	}
) {
	const log = { seen: [], violations: [], aborted: [], pending: new Map() };
	const origin = new URL( baseURL ).origin;
	// Requests served so far per `replies` handler (see opts.handlers).
	const servedCounts = new Map();

	// In-flight requests, so a network-idle stall names what it waited on.
	// Keyed by URL with an in-flight count, since siblings can share a URL
	// (e.g. dashboard widgets POSTing to admin-ajax.php with the action in the
	// body): a Set would dedupe them and drop the whole URL on the first finish.
	const bump = ( r, delta ) => {
		const url = r.url();
		const next = ( log.pending.get( url ) || 0 ) + delta;
		if ( next > 0 ) {
			log.pending.set( url, next );
		} else {
			log.pending.delete( url );
		}
	};
	page.on( 'request', ( r ) => bump( r, 1 ) );
	page.on( 'requestfinished', ( r ) => bump( r, -1 ) );
	page.on( 'requestfailed', ( r ) => bump( r, -1 ) );
	if ( serverState ) {
		await page
			.context()
			.addCookies( [
				{ name: 'plume_visual_state', value: serverState, url: origin },
			] );
	}

	await page.clock.setFixedTime( new Date( FIXED_NOW ) );

	if ( streams.length > 0 ) {
		await page.exposeFunction( '__plumeStreamSeen', ( key ) =>
			log.seen.push( key )
		);
		await page.addInitScript(
			( specs ) => {
				const original = window.fetch.bind( window );
				const routeOf = ( url ) => {
					const at = url.pathname.indexOf( '/wp-json/' );
					if ( at !== -1 ) {
						return url.pathname
							.slice( at + '/wp-json'.length )
							.replace( /\/$/, '' );
					}
					const param = url.searchParams.get( 'rest_route' );
					return param ? param.replace( /\/$/, '' ) : null;
				};
				window.fetch = ( input, init = {} ) => {
					const url = new URL(
						typeof input === 'string' ? input : input.url,
						window.location.href
					);
					const rest = routeOf( url );
					const method = (
						init.headers?.[ 'X-HTTP-Method-Override' ] ||
						init.method ||
						'GET'
					).toUpperCase();
					const spec =
						rest && rest.startsWith( '/plume/v1/' )
							? specs.find(
									( s ) =>
										s.method === method &&
										new RegExp( s.route ).test(
											rest.slice( '/plume/v1'.length )
										)
							  )
							: null;
					if ( ! spec ) {
						return original( input, init );
					}
					window.__plumeStreamSeen( `${ method } ${ rest }` );
					const encoder = new TextEncoder();
					const body = new ReadableStream( {
						start( controller ) {
							for ( const chunk of spec.chunks ) {
								controller.enqueue( encoder.encode( chunk ) );
							}
							if ( ! spec.hold ) {
								controller.close();
							}
						},
					} );
					return Promise.resolve(
						new Response( body, {
							status: 200,
							headers: {
								'content-type':
									'text/event-stream; charset=utf-8',
							},
						} )
					);
				};
			},
			streams.map( ( s ) => ( {
				method: s.method,
				route: s.route.source,
				chunks: s.chunks,
				hold: !! s.hold,
			} ) )
		);
	}

	await page.addInitScript(
		( { data, css } ) => {
			// Getter/setter proxy (as in journeys/tier-gating.spec.js): PHP's
			// inline `var plumeData = …` still supplies restUrl and nonce.
			const proxy = ( name, extra ) => {
				let value;
				Object.defineProperty( window, name, {
					get() {
						return value;
					},
					set( next ) {
						value = { ...next, ...extra };
					},
					configurable: false,
				} );
			};
			proxy( 'plumeData', data );

			const addStyle = () => {
				const style = document.createElement( 'style' );
				style.setAttribute( 'data-screens-freeze', '' );
				style.textContent = css;
				document.head.appendChild( style );
			};
			if ( document.head ) {
				addStyle();
			} else {
				document.addEventListener( 'DOMContentLoaded', addStyle );
			}
		},
		{
			data: { ...PLUME_DATA, ...plumeData },
			css: FREEZE_CSS,
		}
	);

	await page.route( '**/*', async ( route ) => {
		const request = route.request();
		const url = new URL( request.url() );

		if ( url.origin !== origin ) {
			log.aborted.push( url.origin );
			return route.abort( 'blockedbyclient' );
		}

		if ( block.some( ( matches ) => matches( url ) ) ) {
			log.aborted.push( url.pathname + url.search );
			return route.abort( 'blockedbyclient' );
		}

		const rest = restRoute( url );
		if ( ! rest ) {
			return route.continue();
		}

		// apiFetch's http-v1 middleware sends PATCH/PUT/DELETE as POST.
		const method = (
			request.headers()[ 'x-http-method-override' ] || request.method()
		).toUpperCase();

		// Plume AI's routes and Plume Pro's.
		const namespace = rest.match( /^\/plume(-pro)?\/v1(?=\/)/ )?.[ 0 ];
		if ( namespace ) {
			const sub = rest.slice( namespace.length );
			const key = `${ method } ${ namespace }${ sub }`;
			log.seen.push( key );
			const handler = handlers.find(
				( h ) => h.method === method && h.route.test( sub )
			);
			if ( handler?.pass && method === 'GET' ) {
				return route.continue();
			}
			if ( handler ) {
				let reply = handler.reply;
				if ( handler.replies ) {
					const served = servedCounts.get( handler ) ?? 0;
					servedCounts.set( handler, served + 1 );
					reply =
						handler.replies[
							Math.min( served, handler.replies.length - 1 )
						];
				}
				// Left pending on purpose: the page stays in its loading state.
				if ( ! reply ) {
					return undefined;
				}
				const { after, ...response } = reply;
				await after;
				return route.fulfill( response );
			}
			log.violations.push( key );
			return route.fulfill(
				json( 599, {
					code: 'unmocked_route',
					message: `Screenshot capture: no fixture for ${ key }`,
				} )
			);
		}

		if (
			postLists &&
			method === 'GET' &&
			/^\/wp\/v2\/(posts|pages)$/.test( rest )
		) {
			const items = rest.endsWith( 'posts' )
				? postLists.posts
				: postLists.pages;
			return route.fulfill(
				json( 200, items, {
					'x-wp-total': String( items.length ),
					'x-wp-totalpages': '1',
				} )
			);
		}

		return route.continue();
	} );

	return log;
}

/**
 * Elements whose box must sit on whole CSS pixels (#1120). A fractional
 * header height (e.g. 11px × line-height 1.2 = 13.2px) puts every border
 * below it on a sub-pixel, and anti-aliasing of those borders flips between
 * runs, so untouched screens showed up as changed.
 */
const WHOLE_PIXEL = {
	height: [ '.plume-page-header' ],
	top: [
		'.plume-page-header',
		'.plume-usage__stat-card',
		'.plume-post-list',
	],
};

/**
 * Fails the shot when a header height or a key card top is not a whole pixel.
 *
 * Only elements present on the screen are checked.
 *
 * @param {import('@playwright/test').Page} page
 * @param {string} id Screen id, for the failure message.
 * @return {Promise<void>}
 */
async function assertWholePixelLayout( page, id ) {
	const problems = await page.evaluate( ( spec ) => {
		const out = [];
		// Device pixels: what the rasteriser snaps to (2 per CSS px on the phone).
		const dpr = window.devicePixelRatio || 1;
		const fractional = ( v ) =>
			Math.abs( v * dpr - Math.round( v * dpr ) ) > 0.01;
		for ( const [ edge, selectors ] of Object.entries( spec ) ) {
			for ( const selector of selectors ) {
				for ( const el of document.querySelectorAll( selector ) ) {
					const rect = el.getBoundingClientRect();
					const value =
						edge === 'top'
							? rect.top + window.scrollY
							: rect.height;
					if ( fractional( value ) ) {
						out.push( `${ selector } ${ edge } ${ value }px` );
					}
				}
			}
		}
		return out;
	}, WHOLE_PIXEL );
	expect(
		problems,
		`sub-pixel layout on "${ id }" (borders below it anti-alias differently between runs): ${ problems.join(
			', '
		) } — give the element above an integer line-height or size`
	).toEqual( [] );
}

/**
 * Waits until the page is visually settled and writes the screenshot.
 *
 * @param {import('@playwright/test').Page}     page
 * @param {import('@playwright/test').TestInfo} testInfo
 * @param {Object}  log                Request log returned by `prepare()`.
 * @param {Object}  opts
 * @param {string}  opts.id            Screen id from screens.json (file name).
 * @param {boolean} [opts.fullPage]    Whole document (true) or the viewport only.
 * @param {boolean} [opts.networkIdle] Wait for network idle first (off for the block editor, which rarely idles).
 * @param {boolean} [opts.keepFocus]   Leave the focus where it is, for a menu that closes without it.
 * @return {Promise<void>}
 */
async function shoot(
	page,
	testInfo,
	log,
	{ id, fullPage = true, networkIdle = true, keepFocus = false }
) {
	if ( networkIdle ) {
		try {
			await page.waitForLoadState( 'networkidle', {
				timeout: NETWORK_IDLE_TIMEOUT,
			} );
		} catch ( error ) {
			throw new Error(
				`"${ id }" never reached network idle; still pending: ${
					[ ...log.pending.keys() ].join( ', ' ) || '(none)'
				} — abort the request in prepare() or shoot with networkIdle: false`,
				{ cause: error }
			);
		}
	}
	await page.evaluate( async ( keep ) => {
		await document.fonts.ready;
		await Promise.all(
			Array.from( document.images )
				.filter( ( img ) => ! img.complete )
				.map(
					( img ) =>
						new Promise( ( resolve ) => {
							img.addEventListener( 'load', resolve );
							img.addEventListener( 'error', resolve );
						} )
				)
		);
		// Runs in the page, where there is no node ref to read ownerDocument from.
		// A popover menu closes when it loses focus, so its own shot keeps it.
		if ( ! keep ) {
			// eslint-disable-next-line @wordpress/no-global-active-element
			document.activeElement?.blur?.();
		}
		// Clicks and focus scroll the document; reset so every shot starts at
		// the top (inner app scrollers, e.g. the chat thread, are left alone).
		window.scrollTo( 0, 0 );
	}, keepFocus );

	expect(
		log.violations,
		`unmocked Plume route(s) on "${ id }": ${ log.violations.join(
			', '
		) } — add a fixture in screens.spec.js`
	).toEqual( [] );

	await assertWholePixelLayout( page, id );

	await page.screenshot( {
		path: path.join( OUT, testInfo.project.name, `${ id }.png` ),
		fullPage,
		animations: 'disabled',
		caret: 'hide',
		mask: [ page.locator( '#footer-upgrade, .plume-dash-version' ) ],
		maskColor: '#c3c4c7',
	} );
}

module.exports = {
	prepare,
	shoot,
	json,
	sseFrame,
	restRoute,
	assertWholePixelLayout,
	OUT,
};
