/**
 * Set up a new site from the card on the chat home, in the owner's words, then look at it as a
 * visitor: every menu link answers, the typed email is on the site, and no email address, phone
 * number or street address is there that was not typed. The real model picks the questions and
 * the pages and writes them.
 *
 * Runs on an empty Plume Pro site with its own limit, see SITES in .github/scripts/feature-try.mjs.
 */
'use strict';

const fs = require( 'fs' );
const path = require( 'path' );

// What the person types.
const NAME = 'Marsh Lane Plants';
const SENTENCE =
	'We are a small plant nursery in Ely, and we plan and plant gardens for people.';
const EMAIL = 'hello@marshlane-plants.example';
const ANSWER =
	'Hardy plants we grow ourselves, garden plans, and planting days where we do the work with you.';

// The words of the screen that are looked for.
const WORDS = {
	skip: 'Skip',
	email: 'Email',
	noPrices: 'No prices',
	design: 'Which design suits you?',
	pages: 'Your pages',
	check: 'Walk through your site',
	publish: 'What changes when you publish',
	live: 'Your site is live',
	failed: 'could not be written',
};

// Home and this many more, so the writing stays inside the limit of the try.
const MORE_PAGES = 3;

// The writer's credit weight and the tokens in one credit, as the Plume service counts them.
const WEIGHT = 2.1;
const TOKENS_PER_CREDIT = 2000;

/**
 * What each answer of the AI would have cost in credits.
 *
 * @param {string} dir The try-out site's folder.
 * @return {string[]} One line a request.
 */
function credits( dir ) {
	const relay = path.join( dir, 'relay' );
	const read = ( file ) =>
		JSON.parse( fs.readFileSync( path.join( relay, file ), 'utf8' ) );
	let total = 0;
	const lines = fs
		.readdirSync( relay )
		.filter( ( file ) => file.endsWith( '.response.json' ) )
		.sort()
		.map( ( file, index ) => {
			const used = read( file ).body?.usage ?? {};
			const request = read(
				file.replace( '.response.', '.request.' )
			).body;
			const tokens =
				( used.input_tokens ?? 0 ) +
				( used.output_tokens ?? 0 ) +
				1.25 * ( used.cache_creation_input_tokens ?? 0 ) +
				0.05 * ( used.cache_read_input_tokens ?? 0 );
			const cost = Math.ceil( ( tokens * WEIGHT ) / TOKENS_PER_CREDIT );
			total += cost;
			return `request ${ index + 1 } (${
				request?.tools?.[ 0 ]?.name ?? 'no tool'
			}): ${ used.input_tokens } in, ${
				used.output_tokens
			} out, ${ cost } credits`;
		} );
	return [ ...lines, `all requests: ${ total } credits` ];
}

/**
 * Set the site up and check it.
 *
 * @param {Object}   tools      What scenario.js gives.
 * @param {Object}   tools.page The browser page, signed in.
 * @param {string}   tools.url  The site.
 * @param {Function} tools.shot Takes the screenshots.
 * @return {Promise<number>} How many menu links were opened signed out.
 */
async function setUp( { page, url, shot } ) {
	const screen = page.locator( '.plume-setup' );
	const panel = screen.locator( '.plume-setup__panel' );
	const main = panel.locator( '.plume-setup__foot button.is-primary' );
	const heading = ( text ) =>
		panel.getByRole( 'heading', { level: 1, name: text, exact: true } );
	const frames = () => page.waitForTimeout( 4000 );

	// The site is called after the business, as the writer is told the name.
	await page.goto( `${ url }/wp-admin/options-general.php` );
	await page.fill( '#blogname', NAME );
	await page.click( '#submit' );
	await page.waitForURL( /settings-updated/ );

	await page.goto( `${ url }/wp-admin/admin.php?page=plume` );
	const card = page.locator( '.plume-home-card' );
	await card.waitFor();
	await shot( 'chat-home' );
	await card.click();

	const sentence = panel.locator( 'textarea' );
	await sentence.waitFor();
	await shot( 'sentence' );
	await sentence.fill( SENTENCE );
	await panel.locator( 'button[type="submit"]' ).click();

	// The questions, whichever were picked. The last one before "How do people reach you" is skipped.
	const count = panel.locator( '.plume-setup__count' );
	await count.waitFor();
	const [ , total ] = ( await count.innerText() ).match( /(\d+)\D*$/ );
	for ( let number = 1; number <= Number( total ); number++ ) {
		await count.filter( { hasText: `${ number } ` } ).waitFor();
		await shot( `question-${ number }` );
		const email = panel.getByLabel( WORDS.email, { exact: true } );
		const chips = panel.locator( '.plume-setup-chips button' );
		if ( await email.count() ) {
			await email.fill( EMAIL );
			await panel.locator( 'button[type="submit"]' ).click();
		} else if ( number === Number( total ) - 1 ) {
			await panel
				.getByRole( 'button', { name: WORDS.skip, exact: true } )
				.click();
		} else if ( await chips.count() ) {
			const none = chips.filter( { hasText: WORDS.noPrices } );
			await ( ( await none.count() ) ? none : chips ).first().click();
		} else {
			await panel.locator( 'textarea' ).fill( ANSWER );
			await panel.locator( 'button[type="submit"]' ).click();
		}
	}

	// The homepage, then a design other than the one offered first.
	const looks = panel.locator( '.plume-setup-look' );
	// A page that failed, or writing that stopped with a reason.
	const failed = panel
		.getByText( WORDS.failed )
		.or( panel.locator( '.components-notice.is-warning' ) )
		.first();
	await looks.first().or( failed ).waitFor( { timeout: 300000 } );
	if ( await failed.isVisible() ) {
		throw new Error( 'The homepage could not be written.' );
	}
	await heading( WORDS.design ).waitFor();
	await frames();
	await shot( 'designs' );
	await looks.nth( 1 ).click();
	await frames();
	await shot( 'another-design' );
	await main.click();

	// Every page offered, up to what the limit holds. The way to reach them stays.
	await heading( WORDS.pages ).waitFor();
	const ticks = panel.locator(
		'.plume-setup-rows input[type="checkbox"]:checked'
	);
	while ( ( await ticks.count() ) > MORE_PAGES ) {
		const before = await ticks.count();
		// The last but one, because Contact comes last.
		await ticks.nth( before - 2 ).click();
		await page.waitForFunction(
			( number ) =>
				document.querySelectorAll(
					'.plume-setup-rows input[type="checkbox"]:checked'
				).length < number,
			before
		);
	}
	await shot( 'pages' );
	await main.click();
	await heading( WORDS.check )
		.or( failed )
		.first()
		.waitFor( { timeout: 600000 } );
	if ( await failed.isVisible() ) {
		throw new Error( 'A page could not be written.' );
	}
	await frames();
	await shot( 'check' );

	await main.click();
	await heading( WORDS.publish ).waitFor();
	const gaps = panel.locator( '.plume-setup__seen input' );
	if ( await gaps.count() ) {
		await gaps.check();
	}
	await frames();
	await shot( 'publish' );
	await main.click();
	await heading( WORDS.live ).waitFor();
	await frames();
	await shot( 'live' );

	// As a visitor, signed out.
	const visitor = await page.context().browser().newContext();
	const site = await visitor.newPage();
	const faults = [];
	await site.goto( `${ url }/` );
	const links = await site
		.locator( 'header .wp-block-navigation a[href]' )
		.evaluateAll( ( all ) => all.map( ( link ) => link.href ) );
	if ( ! links.length ) {
		faults.push( 'the menu has no links' );
	}
	let written = '';
	for ( const link of new Set( [ `${ url }/`, ...links ] ) ) {
		const response = await site.goto( link );
		const where = new URL( link ).pathname;
		if ( 200 !== response?.status() ) {
			faults.push( `${ where } answers ${ response?.status() }` );
			continue;
		}
		// The page's own words and links, not the theme's header and footer.
		const content = site.locator( 'main' );
		written += `\n${ await content.innerText() }`;
		written += `\n${ (
			await content
				.locator( 'a[href^="mailto:"], a[href^="tel:"]' )
				.evaluateAll( ( all ) =>
					all.map( ( one ) => one.getAttribute( 'href' ) )
				)
		).join( '\n' ) }`;
		await site.screenshot( {
			path: path.join(
				process.env.TRY_DIR || '/tmp/plume-try',
				'shots',
				`visitor${ where.replace( /\//g, '-' ) }laptop.png`
			),
			fullPage: true,
		} );
	}
	await visitor.close();

	if ( ! written.includes( EMAIL ) ) {
		faults.push( 'the typed email address is not on the site' );
	}
	const untyped = [
		...( written.match( /[\w.+-]+@[\w-]+\.[\w.]*\w/g ) ?? [] ).filter(
			( found ) => found.toLowerCase() !== EMAIL
		),
		// Seven digits or more, however they are spaced.
		...( written.match( /\+?\(?\d(?:[ ().-]?\d){6,}/g ) ?? [] ),
		// A house number and a street, or a British postcode.
		...( written.match(
			/\b\d+[a-z]?,? (?:[A-Z][a-z]+ ){1,3}(?:Street|Road|Lane|Way|Avenue|Close|Drive)\b/g
		) ?? [] ),
		...( written.match( /\b[A-Z]{1,2}\d[A-Z\d]? ?\d[A-Z]{2}\b/g ) ?? [] ),
	];
	if ( untyped.length ) {
		faults.push( `not typed by anyone: ${ untyped.join( ', ' ) }` );
	}

	if ( faults.length ) {
		throw new Error( faults.join( '; ' ) );
	}
	return links.length;
}

/**
 * The try, with what each request cost.
 *
 * @param {Object} tools As for setUp().
 * @return {Promise<string[]>} Lines for the summary.
 */
module.exports = async ( tools ) => {
	const cost = () => credits( process.env.TRY_DIR || '/tmp/plume-try' );
	try {
		const links = await setUp( tools );
		return [ `menu links opened signed out: ${ links }`, ...cost() ];
	} finally {
		// Also when the run fails, for the estimates.
		process.stdout.write( `${ cost().join( '\n' ) }\n` );
	}
};
