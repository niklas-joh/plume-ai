/**
 * What the theme and plugin checks share: pages that only reach the site under test, one retry for
 * a load that timed out or was dropped, pictures, and findings.
 */
import path from 'node:path';

export const SCREENS = {
	laptop: { width: 1280, height: 900 },
	phone: { width: 390, height: 844 },
};

const LOAD_TIMEOUT = 45000;
const STEP_TIMEOUT = 25000;
export const DROPPED = /ERR_EMPTY_RESPONSE|ERR_CONNECTION_(RESET|CLOSED)/;

/**
 * A browser context that reaches nothing but the site, so no run depends on the internet.
 *
 * @param {import('@playwright/test').Browser} browser Browser.
 * @param {string}                             url     The site.
 * @param {string}                             screen  A key of SCREENS.
 * @return {Promise<import('@playwright/test').BrowserContext>} Context.
 */
export async function context( browser, url, screen ) {
	const ctx = await browser.newContext( {
		viewport: SCREENS[ screen ],
		reducedMotion: 'reduce',
	} );
	ctx.setDefaultTimeout( STEP_TIMEOUT );
	await ctx.route(
		( target ) =>
			! target.href.startsWith( url + '/' ) &&
			! /^(data|blob|about):/.test( target.href ),
		( route ) => route.abort()
	);
	return ctx;
}

/**
 * Whether a script error comes from the check itself cutting the site off from the internet.
 *
 * @param {string} message Error message.
 * @return {boolean} True for a request the browser could not make.
 */
export const blockedRequest = ( message ) =>
	/Failed to fetch|NetworkError when attempting to fetch/.test( message );

/**
 * Open a page, trying a second time only when it timed out or the connection was dropped.
 *
 * @param {import('@playwright/test').Page} page   Page.
 * @param {string}                          target Address.
 * @return {Promise<number>} HTTP status.
 */
export async function goto( page, target ) {
	const load = () =>
		page.goto( target, { waitUntil: 'load', timeout: LOAD_TIMEOUT } );
	let response;
	try {
		response = await load();
	} catch ( error ) {
		// The small PHP server now and then drops a connection or is slow to answer. A change
		// that really breaks the page breaks it the second time too.
		if (
			error.name !== 'TimeoutError' &&
			! DROPPED.test( error.message )
		) {
			throw error;
		}
		// Said in the run's log, so that a server that often does this is noticed.
		console.log( `Loading again after ${ firstLine( error ) }` );
		await page.waitForTimeout( 1000 );
		response = await load();
	}
	await page.evaluate( () => document.fonts.ready.then( () => {} ) );
	return response ? response.status() : 0;
}

/**
 * Keep a picture of the page, to be uploaded only when a finding names it.
 *
 * @param {import('@playwright/test').Page} page Page.
 * @param {string}                          dir  Where this case keeps its pictures.
 * @param {string}                          name Picture name.
 * @return {Promise<string>} File, or '' when no picture could be taken.
 */
export async function shot( page, dir, name ) {
	const file = path.join( dir, `${ name }.jpg` );
	try {
		await page.screenshot( {
			path: file,
			type: 'jpeg',
			quality: 55,
			fullPage: true,
			timeout: 15000,
		} );
		return file;
	} catch {
		return '';
	}
}

/**
 * The first line of an error, without Playwright's call log.
 *
 * @param {Error|string} error Error.
 * @return {string} Message.
 */
export const firstLine = ( error ) =>
	String( error?.message ?? error ).split( '\n' )[ 0 ];
