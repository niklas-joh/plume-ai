/**
 * Run feature scenarios on a try-out site started with `site.sh start --real-ai`.
 *
 *   node scenario.js tests/FeatureTry/<name>.js [...]
 *
 * A scenario exports `async ( { page, url, ask, shot } ) => {}` and does what a site owner would.
 * `ask( text )` sends a chat message on the current screen and waits for the reply, and
 * `shot( name )` takes a laptop and a phone screenshot. Lines a scenario returns are added to the
 * summary. Screenshots go to `$TRY_DIR/shots` and
 * what happened to `$TRY_DIR/summary.md`. Exits with 1 when a scenario fails or the AI side did.
 */
'use strict';

const { execFileSync } = require( 'child_process' );
const fs = require( 'fs' );
const path = require( 'path' );
const { open } = require( './browser' );

const DIR = process.env.TRY_DIR || '/tmp/plume-try';
const SHOTS = path.join( DIR, 'shots' );
const LAPTOP = { width: 1280, height: 800 };
const PHONE = { width: 390, height: 844 };
const BUSY = '.plume-composer__stop, .plume-composer__send .plume-spinner';

/**
 * Remove anything shaped like a key, since the summary is public.
 *
 * @param {string} text Text.
 * @return {string} Text without keys.
 */
const redact = ( text ) => text.replace( /sk-[A-Za-z0-9_-]+/g, '[key]' );

/**
 * The last distinct PHP messages of the site, without their times.
 *
 * @return {string[]} At most 20 messages.
 */
function phpMessages() {
	const log = path.join( DIR, 'php.log' );
	if ( ! fs.existsSync( log ) ) {
		return [];
	}
	const lines = fs
		.readFileSync( log, 'utf8' )
		.split( '\n' )
		.filter( ( line ) => line.startsWith( '[' ) )
		.map( ( line ) =>
			redact( line.replace( /^\[[^\]]*\] /, '' ) ).slice( 0, 300 )
		);
	return [ ...new Set( lines ) ].slice( -20 );
}

async function main() {
	const files = process.argv.slice( 2 );
	if ( ! files.length ) {
		throw new Error( 'Name at least one scenario file.' );
	}
	fs.mkdirSync( SHOTS, { recursive: true } );

	const { browser, context, page, errors, url } = await open();
	context.setDefaultTimeout( 180000 );
	page.setDefaultTimeout( 180000 );

	let count = 0;
	const shot = async ( name ) => {
		const prefix = String( ++count ).padStart( 2, '0' );
		for ( const [ label, size ] of [
			[ 'laptop', LAPTOP ],
			[ 'phone', PHONE ],
		] ) {
			await page.setViewportSize( size );
			await page.waitForTimeout( 500 );
			await page.screenshot( {
				path: path.join(
					SHOTS,
					`${ prefix }-${ name }-${ label }.png`
				),
				fullPage: true,
			} );
		}
		await page.setViewportSize( LAPTOP );
	};
	const ask = async ( text ) => {
		await page.fill( '.plume-composer__input', text );
		await page.press( '.plume-composer__input', 'Enter' );
		const busy = page.locator( BUSY ).first();
		// A very quick reply can be over before the busy sign is seen.
		await busy
			.waitFor( { state: 'visible', timeout: 10000 } )
			.catch( () => {} );
		await busy.waitFor( { state: 'hidden' } );
		await page.waitForTimeout( 1500 );
	};

	const results = [];
	let failed = false;
	for ( const file of files ) {
		const name = path.basename( file, '.js' );
		try {
			const lines = await require( path.resolve( file ) )( {
				page,
				url,
				ask,
				shot,
			} );
			await shot( `${ name }-end` );
			results.push( `- ${ name }: ran to the end` );
			results.push(
				...( lines ?? [] ).map( ( line ) => `  - ${ redact( line ) }` )
			);
		} catch ( error ) {
			failed = true;
			results.push(
				`- ${ name }: failed, ${ redact( error.message ).slice(
					0,
					500
				) }`
			);
			await shot( `${ name }-failed` ).catch( () => {} );
			break;
		}
	}
	await browser.close();

	let spend;
	try {
		spend = execFileSync( path.join( __dirname, 'site.sh' ), [ 'spend' ], {
			encoding: 'utf8',
		} );
	} catch ( error ) {
		failed = true;
		spend = String( error.stdout || error.message );
	}

	const list = ( items ) =>
		items.length
			? items.map( ( item ) => `- ${ item }` ).join( '\n' )
			: '- none';
	const summary = [
		`## Feature try: ${ failed ? 'did not pass' : 'ran' }`,
		'',
		results.join( '\n' ),
		'',
		'### Spend',
		redact( spend.trim() ),
		'',
		'### Browser console errors',
		list( errors.map( ( error ) => redact( error ).slice( 0, 300 ) ) ),
		'',
		'### PHP messages (last 20)',
		list( phpMessages() ),
		'',
		'### Screenshots',
		list( fs.readdirSync( SHOTS ).sort() ),
		'',
	].join( '\n' );
	fs.writeFileSync( path.join( DIR, 'summary.md' ), summary );
	process.stdout.write( summary );
	process.exit( failed ? 1 : 0 );
}

main().catch( ( error ) => {
	process.stderr.write( `${ redact( error.stack || String( error ) ) }\n` );
	process.exit( 1 );
} );
