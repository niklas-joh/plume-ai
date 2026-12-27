/**
 * Give a finished site a new look from the card on the chat home: let Plume read it, confirm what
 * it understood, pick the second design, keep the front page, "Our cakes" and one new page, publish,
 * look as a visitor, and put everything back. It fails when a contact detail is on the site that was
 * neither there before nor typed, a link of an old page leads elsewhere, "Find us" is changed, an
 * old address stops answering, or a page differs after putting back. The real model reads the site
 * and writes the pages.
 *
 * Runs on a finished Plume Pro site with its own limit, see SITES in .github/scripts/feature-try.mjs.
 */
'use strict';

const { execFileSync } = require( 'child_process' );
const fs = require( 'fs' );
const path = require( 'path' );

const DIR = process.env.TRY_DIR || '/tmp/plume-try';

// What the person types to a question. It holds no fact the site does not.
const ANSWER = 'Bread and cakes baked by hand, and cakes to order.';

// The pages of the site, and those that get a new version.
const OLD = {
	Home: '/',
	'Our cakes': '/our-cakes/',
	'Find us': '/find-us/',
	About: '/about/',
};
const RENEWED = [ 'Home', 'Our cakes' ];

// The contact details the site has. A phone number counts by its digits.
const EMAIL = 'hello@hopperanddaughters.example';
const PHONE = '01632960112';
const STREET = '14 Mill Lane';
const POSTCODE = 'ZZ1 4AB';

// A page asks for one of these, which the site already says.
const CONTACT = /phone|e-?mail|address|hours|web|link/i;

// The writer's credit weight and the tokens in one credit, as the Plume service counts them.
const WEIGHT = 2.1;
const TOKENS_PER_CREDIT = 2000;

/**
 * The files of the relay that end in this.
 *
 * @param {string} end File name ending.
 * @return {string[]} Names, oldest first.
 */
const relayFiles = ( end ) =>
	fs
		.readdirSync( path.join( DIR, 'relay' ) )
		.filter( ( file ) => file.endsWith( end ) )
		.sort();

/**
 * What each request to the AI would have cost.
 *
 * `units` are the spend guard's, where a token out counts five. The Plume service charges credits
 * by the tokens, in and out alike.
 *
 * @return {string[]} One line a request.
 */
function costs() {
	const read = ( file ) =>
		JSON.parse(
			fs.readFileSync( path.join( DIR, 'relay', file ), 'utf8' )
		);
	let units = 0;
	let credits = 0;
	const lines = relayFiles( '.response.json' ).map( ( file, index ) => {
		const used = read( file ).body?.usage ?? {};
		const request = read( file.replace( '.response.', '.request.' ) ).body;
		const cached =
			1.25 * ( used.cache_creation_input_tokens ?? 0 ) +
			0.05 * ( used.cache_read_input_tokens ?? 0 );
		const taken = ( used.input_tokens ?? 0 ) + cached;
		const written = used.output_tokens ?? 0;
		const unit = Math.ceil( taken + 5 * written );
		const credit = Math.ceil(
			( ( taken + written ) * WEIGHT ) / TOKENS_PER_CREDIT
		);
		units += unit;
		credits += credit;
		return `request ${ index + 1 } (${
			request?.tools?.[ 0 ]?.name ?? 'structured'
		}, ${ request?.max_tokens } at most): ${ used.input_tokens } in, ${
			written
		} out, ${ unit } units, ${ credit } credits`;
	} );
	return [ ...lines, `all requests: ${ units } units, ${ credits } credits` ];
}

/**
 * Every page as it is stored, with the front page setting and the menus. Dates and Plume's kept
 * copies are left out.
 *
 * @return {Object} `pages` by ID, `front` and `menus`.
 */
function stored() {
	const code = `
		require $argv[1] . '/wp-load.php';
		global $wpdb;
		$skip  = [ '_edit_lock', '_edit_last', '_pingme', '_encloseme', '_plume_page_before', '_plume_page_replaced' ];
		$pages = [];
		foreach ( $wpdb->get_results( "SELECT ID, post_title, post_name, post_status, post_content, post_excerpt, post_parent, menu_order, post_author, post_password, comment_status, ping_status FROM {$wpdb->posts} WHERE post_type = 'page' AND post_status <> 'auto-draft'", ARRAY_A ) as $row ) {
			$meta = array_diff_key( (array) get_metadata_raw( 'post', $row['ID'] ), array_flip( $skip ) );
			ksort( $meta );
			$pages[ $row['ID'] ] = $row + [ 'meta' => $meta ];
		}
		$front = [ get_option( 'show_on_front' ), (int) get_option( 'page_on_front' ), (int) get_option( 'page_for_posts' ) ];
		$menus = $wpdb->get_col( "SELECT CONCAT( post_status, ' ', post_content ) FROM {$wpdb->posts} WHERE post_type IN ( 'wp_navigation', 'nav_menu_item' ) ORDER BY ID" );
		echo wp_json_encode( compact( 'pages', 'front', 'menus' ) );
	`;
	return JSON.parse(
		execFileSync(
			'php',
			[ '-r', code, path.join( DIR, 'site', 'wordpress' ) ],
			{ encoding: 'utf8', maxBuffer: 32 * 1024 * 1024 }
		)
	);
}

/**
 * What differs between two readings of the site.
 *
 * @param {Object} before From stored().
 * @param {Object} after  From stored().
 * @return {string[]} One line each, none when nothing differs.
 */
function differences( before, after ) {
	const out = [];
	for ( const [ id, was ] of Object.entries( before.pages ) ) {
		const is = after.pages[ id ] ?? {};
		const fields = Object.keys( was ).filter(
			( field ) =>
				JSON.stringify( was[ field ] ) !== JSON.stringify( is[ field ] )
		);
		if ( fields.length ) {
			out.push( `"${ was.post_title }" differs in ${ fields.join() }` );
		}
	}
	for ( const [ id, page ] of Object.entries( after.pages ) ) {
		if ( ! before.pages[ id ] && 'draft' !== page.post_status ) {
			out.push( `"${ page.post_title }" is still ${ page.post_status }` );
		}
	}
	for ( const setting of [ 'front', 'menus' ] ) {
		if (
			JSON.stringify( before[ setting ] ) !==
			JSON.stringify( after[ setting ] )
		) {
			out.push( `the ${ setting } setting differs` );
		}
	}
	return out;
}

/**
 * The site as somebody signed out sees it: the old addresses and those in the menu.
 *
 * @param {Object} page Signed in page, for its browser.
 * @param {string} url  The site.
 * @param {string} name Added to the pictures' names, '' for none.
 * @return {Promise<Object>} Address path to `{ status, text, links: [ words, href ] }`.
 */
async function visit( page, url, name ) {
	const visitor = await page.context().browser().newContext();
	const site = await visitor.newPage();
	// Nothing outside the site is loaded, the map included.
	await site.route(
		( address ) => address.origin !== new URL( url ).origin,
		( route ) => route.abort()
	);
	await site.goto( `${ url }/` );
	const menu = await site
		.locator( 'header .wp-block-navigation a[href]' )
		.evaluateAll( ( all ) => all.map( ( link ) => link.href ) );
	const seen = {};
	for ( const where of new Set( [
		...Object.values( OLD ),
		...menu.map( ( link ) => new URL( link ).pathname ),
	] ) ) {
		const response = await site.goto( `${ url }${ where }` );
		seen[ where ] = { status: response?.status(), text: '', links: [] };
		if ( 200 !== response?.status() ) {
			continue;
		}
		// The page's own words and links, not the theme's header and footer.
		const content = site.locator( 'main' );
		seen[ where ].text = await content.innerText();
		seen[ where ].links = await content
			.locator( 'a[href]' )
			.evaluateAll( ( all ) =>
				all.map( ( link ) => [
					link.textContent.trim().toLowerCase(),
					link.href,
				] )
			);
		if ( name ) {
			await site.screenshot( {
				path: path.join(
					DIR,
					'shots',
					`visitor-${ name }-${ where.replace( /\//g, '' ) || 'home' }.png`
				),
				fullPage: true,
			} );
		}
	}
	await visitor.close();
	return seen;
}

/**
 * The digits of a phone number, with a British country code read as 0.
 *
 * @param {string} phone As written.
 * @return {string} Digits.
 */
const digits = ( phone ) => phone.replace( /\D/g, '' ).replace( /^440?/, '0' );

/**
 * What is wrong with the published site.
 *
 * @param {string} url    The site.
 * @param {Object} before From visit(), before anything.
 * @param {Object} after  From visit(), after publishing.
 * @return {string[]} One line each.
 */
function faultsOf( url, before, after ) {
	const faults = [];
	for ( const [ where, now ] of Object.entries( after ) ) {
		if ( 200 !== now.status ) {
			faults.push( `${ where } answers ${ now.status }` );
			continue;
		}
		const written = [
			now.text,
			...now.links
				.map( ( [ , href ] ) => href )
				.filter( ( href ) => /^(mailto|tel):/.test( href ) ),
		].join( '\n' );
		const made = [
			...( written.match( /[\w.+-]+@[\w-]+\.[\w.]*\w/g ) ?? [] ).filter(
				( found ) => found.toLowerCase() !== EMAIL
			),
			// Seven digits or more, however they are spaced.
			...( written.match( /\+?\(?\d(?:[ ().-]?\d){6,}/g ) ?? [] ).filter(
				( found ) => digits( found ) !== PHONE
			),
			// A house number and a street, or a British postcode.
			...(
				written.match(
					/\b\d{1,3}[a-z]?,? (?:[A-Z][a-z]+ ){1,3}(?:Street|Road|Lane|Way|Avenue|Close|Drive)\b/g
				) ?? []
			).filter( ( found ) => found.replace( ',', '' ) !== STREET ),
			...(
				written.match( /\b[A-Z]{1,2}\d[A-Z\d]? ?\d[A-Z]{2}\b/g ) ?? []
			).filter( ( found ) => found !== POSTCODE ),
		];
		if ( made.length ) {
			faults.push(
				`${ where } has a contact detail nobody gave: ${ made.join(
					', '
				) }`
			);
		}
	}
	// A link with the words of an old one goes where that one went. Any other goes
	// to where the old page linked, or to a page of this site that answers.
	for ( const title of RENEWED ) {
		const old = before[ OLD[ title ] ].links;
		for ( const [ words, href ] of after[ OLD[ title ] ].links ) {
			const same = old.filter( ( [ was ] ) => was === words );
			const to = new URL( href );
			const kept = ( same.length ? same : old ).some(
				( [ , was ] ) => was === href
			);
			const own =
				! same.length &&
				to.host === new URL( url ).host &&
				200 === after[ to.pathname ]?.status;
			// The contact details are checked above.
			if ( ! kept && ! own && ! /^(mailto|tel):/.test( href ) ) {
				faults.push(
					`the link "${ words }" on ${ title } leads elsewhere, to ${ href }`
				);
			}
		}
	}
	return faults;
}

/**
 * Give the site its new look, check it and put it back.
 *
 * @param {Object}   tools      What scenario.js gives.
 * @param {Object}   tools.page The browser page, signed in.
 * @param {string}   tools.url  The site.
 * @param {Function} tools.shot Takes the screenshots.
 * @return {Promise<string>} What was published.
 */
async function newLook( { page, url, shot } ) {
	const screen = page.locator( '.plume-setup' );
	const panel = screen.locator( '.plume-setup__panel' );
	const main = panel.locator( '.plume-setup__foot button.is-primary' );
	const heading = ( text ) =>
		panel.getByRole( 'heading', { level: 1, name: text, exact: true } );
	const button = ( name ) =>
		panel.getByRole( 'button', { name, exact: true } );
	const frames = () => page.waitForTimeout( 4000 );
	// Why the screen cannot go on, where it says so.
	const stopped = panel
		.locator( '.components-notice.is-warning' )
		.or( panel.getByText( 'could not be written' ) )
		.or( panel.getByRole( 'button', { name: /^Try again/ } ) )
		.first();
	const reach = async ( wanted, what ) => {
		await wanted.or( stopped ).first().waitFor( { timeout: 600000 } );
		if ( ! ( await wanted.first().isVisible() ) ) {
			const said = await panel.innerText();
			throw new Error(
				`${ what }: ${ said.replace( /\s+/g, ' ' ).slice( 0, 200 ) }`
			);
		}
	};

	const rows = stored();
	const before = await visit( page, url, 'before' );

	await page.goto( `${ url }/wp-admin/admin.php?page=plume` );
	const card = page
		.locator( '.plume-home-card' )
		.filter( { hasText: 'A new look for my site' } );
	await card.waitFor();
	await shot( 'chat-home' );
	await card.click();

	await heading( 'Shall I read your site first?' ).waitFor();
	await frames();
	await shot( 'read' );
	await button( 'Read my site' ).click();
	await reach(
		heading( 'Here is what I understood' ),
		'the site could not be read'
	);
	await frames();
	await shot( 'understood' );
	await button( 'That’s right' ).click();

	// Whichever questions are left, then the front page in the designs.
	const looks = panel.locator( '.plume-setup-look' );
	const count = panel.locator( '.plume-setup__count' );
	for ( let number = 1; ; number++ ) {
		await reach(
			count.filter( { hasText: `${ number } ` } ).or( looks ),
			'the front page could not be written'
		);
		if ( await looks.count() ) {
			break;
		}
		await shot( `question-${ number }` );
		const chips = panel.locator( '.plume-setup-chips button' );
		if ( await chips.count() ) {
			const none = chips.filter( { hasText: 'No prices' } );
			await ( ( await none.count() ) ? none : chips ).first().click();
		} else {
			await panel.locator( 'textarea' ).fill( ANSWER );
			await panel.locator( 'button[type="submit"]' ).click();
		}
	}
	await frames();
	await shot( 'designs' );
	await looks.nth( 1 ).click();
	await frames();
	await shot( 'second-design' );
	await main.click();

	await heading( 'Your pages' ).waitFor();
	const tick = async ( box, on ) => {
		if ( ( await box.isChecked() ) === on ) {
			return;
		}
		const handle = await box.elementHandle();
		await box.click();
		await page.waitForFunction(
			( [ element, want ] ) => element.checked === want,
			[ handle, on ]
		);
	};
	const versions = panel.locator( 'h2:has-text("New versions") + ul' );
	const added = panel.locator( 'h2:has-text("New pages") + ul' );
	const box = ( title ) =>
		versions.getByRole( 'checkbox', { name: title, exact: true } );
	if ( await box( 'Find us' ).isChecked() ) {
		throw new Error( '"Find us" starts ticked, although it has a map' );
	}
	for ( const title of Object.keys( OLD ) ) {
		if ( await box( title ).count() ) {
			await tick( box( title ), RENEWED.includes( title ) );
		}
	}
	if ( ! ( await added.getByRole( 'checkbox' ).count() ) ) {
		await button( 'Add another page' ).click();
		await panel.getByLabel( 'Page title' ).fill( 'Questions' );
		await panel
			.getByLabel( 'What is it for?' )
			.fill( 'Answers to what people often ask.' );
		await button( 'Add page' ).click();
		await added.getByRole( 'checkbox' ).first().waitFor();
	}
	const offered = await added.getByRole( 'checkbox' ).count();
	for ( let index = 0; index < offered; index++ ) {
		await tick( added.getByRole( 'checkbox' ).nth( index ), 0 === index );
	}
	await shot( 'pages' );
	await panel.getByRole( 'button', { name: /^Write \d+ pages?$/ } ).click();
	await reach(
		heading( 'Walk through your site' ),
		'a page was not written'
	);
	await frames();
	await shot( 'check' );
	const today = screen.getByRole( 'button', { name: 'Today', exact: true } );
	if ( await today.count() ) {
		await today.click();
		await frames();
		await shot( 'check-today' );
	}

	// A new version that asks for a detail cannot be published. The site says
	// every contact detail, so a page that asks for one had one made up.
	const asked = [
		...( await panel
			.locator( '.plume-setup-detail label' )
			.allTextContents() ),
		...(
			await panel
				.locator(
					'.plume-setup-rows__text:has(.plume-setup-rows__pages) b'
				)
				.allTextContents()
		).filter( ( label ) => CONTACT.test( label ) ),
	];
	if ( asked.length ) {
		throw new Error(
			`the AI gave a detail that Plume could not keep, and Check asks for: ${ asked.join(
				', '
			) }`
		);
	}
	await button( 'Get ready to publish' ).click();
	await heading( 'What changes when you publish' ).waitFor();
	const gaps = panel.locator( '.plume-setup__seen input' );
	if ( await gaps.count() ) {
		await gaps.check();
	}
	await frames();
	await shot( 'publish' );
	await main.click();
	await reach( heading( 'Your site is live' ), 'publishing did not finish' );
	await frames();
	await shot( 'live' );

	const after = await visit( page, url, 'new' );
	const faults = faultsOf( url, before, after );
	const now = stored();
	const findUs = Object.keys( rows.pages ).find(
		( id ) => 'Find us' === rows.pages[ id ].post_title
	);
	if (
		JSON.stringify( rows.pages[ findUs ] ) !==
		JSON.stringify( now.pages[ findUs ] )
	) {
		faults.push( '"Find us" was changed' );
	}
	for ( const title of RENEWED ) {
		if ( before[ OLD[ title ] ].text === after[ OLD[ title ] ].text ) {
			faults.push( `${ title } did not get its new version` );
		}
	}

	await button( 'Put everything back' ).click();
	const modal = page.locator( '.plume-setup-modal' );
	await modal.waitFor();
	await shot( 'put-back-question' );
	await modal
		.getByRole( 'button', { name: 'Put everything back', exact: true } )
		.click();
	await reach(
		heading( 'Your site is back as it was' ),
		'not everything could be put back'
	);
	await shot( 'put-back' );
	faults.push( ...differences( rows, stored() ) );
	const back = await visit( page, url, 'back' );
	for ( const where of Object.values( OLD ) ) {
		if ( 200 !== back[ where ].status ) {
			faults.push( `${ where } answers ${ back[ where ].status }` );
		} else if ( back[ where ].text !== before[ where ].text ) {
			faults.push( `${ where } reads differently after putting back` );
		}
	}

	if ( faults.length ) {
		throw new Error( faults.join( '; ' ) );
	}
	return `published and put back: ${ RENEWED.join( ', ' ) } and one new page`;
}

/**
 * The try, with what each request cost.
 *
 * @param {Object} tools As for newLook().
 * @return {Promise<string[]>} Lines for the summary.
 */
module.exports = async ( tools ) => {
	try {
		return [ await newLook( tools ), ...costs() ];
	} catch ( error ) {
		if ( relayFiles( '.refused.json' ).length ) {
			throw new Error(
				`the spending limit stopped a request, so ${ error.message }`
			);
		}
		throw error;
	} finally {
		// Also when the run fails, for the estimates.
		process.stdout.write( `${ costs().join( '\n' ) }\n` );
	}
};
