/**
 * Ask for a long page in the owner's words, then have it designed for them in
 * one of the layouts and one of the looks, which brings its own colours and
 * fonts, and without the theme's header and footer. The real model writes the
 * page and its styling. The
 * scenario opens the draft, shows what a visitor would see and says how long
 * the design took, whether the editor accepts every block, whether anything is
 * wider than the screen, which fonts the words are in and whether the header
 * went. It also says which look was marked as suggested for a bakery.
 */
'use strict';

module.exports = async ( { page, url, ask, shot } ) => {
	await page.goto( `${ url }/wp-admin/admin.php?page=plume` );
	await ask(
		'Make me a page about our bakery. Say what we bake, how to order a celebration cake step by step, our prices (a sponge cake is £25), questions people often ask, our opening hours (Tuesday to Saturday, 9 to 5) and how to get in touch at /contact/.'
	);
	const card = page.locator( '.plume-page-card' );
	await card.locator( '.plume-design-button' ).click();
	const designer = page.locator( '.plume-designer' );
	await designer
		.locator( '.plume-designer__item', { hasText: 'Poster' } )
		.click();
	await designer
		.getByRole( 'button', { name: 'Designed for you: example' } )
		.click();
	// The model that wrote the page says which look suits the business.
	const marked = await designer
		.locator( '.plume-designer__suggested' )
		.locator( '..' )
		.allInnerTexts();
	await designer
		.locator( '.plume-designer__feels .plume-designer__item', {
			hasText: 'Painted',
		} )
		.click();
	await designer.getByRole( 'button', { name: 'Customise' } ).click();
	await designer.getByLabel( 'Header and footer' ).uncheck();
	await shot( 'designer' );

	const started = Date.now();
	await designer
		.getByRole( 'button', { name: 'Design it for me' } )
		.click();
	await designer.waitFor( { state: 'detached' } );
	const own = card
		.locator( '.plume-design-button' )
		.filter( { hasText: 'Designed for you' } );
	const problem = card.locator( '.plume-page-card__error' );
	// A long page can take a few minutes to design.
	await own.or( problem ).first().waitFor( { timeout: 600000 } );
	const seconds = Math.round( ( Date.now() - started ) / 1000 );
	await shot( 'designed-card' );
	if ( await problem.count() ) {
		throw new Error( await problem.innerText() );
	}

	await card.getByRole( 'button', { name: 'Open the page' } ).click();
	await page.waitForURL( /post\.php/ );
	await page.waitForFunction(
		() => window.wp?.data?.select( 'core/block-editor' )?.getBlockCount() > 0
	);
	await shot( 'page-in-editor' );
	const { id, invalid } = await page.evaluate( () => {
		const count = ( blocks ) =>
			blocks.reduce(
				( sum, block ) =>
					sum +
					( block.isValid ? 0 : 1 ) +
					count( block.innerBlocks ),
				0
			);
		return {
			id: window.wp.data.select( 'core/editor' ).getCurrentPostId(),
			invalid: count(
				window.wp.data.select( 'core/block-editor' ).getBlocks()
			),
		};
	} );

	await page.goto( `${ url }/?page_id=${ id }&preview=true` );
	await shot( 'page-draft' );
	const wider = [];
	for ( const width of [ 1280, 390 ] ) {
		await page.setViewportSize( { width, height: 800 } );
		const over = await page.evaluate(
			() =>
				document.documentElement.scrollWidth -
				document.documentElement.clientWidth
		);
		wider.push( `${ over }px at ${ width }` );
	}
	await page.setViewportSize( { width: 1280, height: 800 } );

	const words = await page.locator( 'main' ).innerText();
	const headers = await page.locator( 'header.wp-block-template-part' ).count();
	const fontOf = ( part ) =>
		page
			.locator( part )
			.first()
			.evaluate( ( node ) => window.getComputedStyle( node ).fontFamily );
	const fonts = `${ await fontOf( 'main h1' ) } for the heading, ${ await fontOf(
		'main p'
	) } for the words`;
	const found = ( yes ) => ( yes ? 'yes' : 'no' );
	return [
		`look marked as suggested: ${
			marked.join( ', ' ).replace( /\s+/g, ' ' ) || 'none'
		}`,
		`design took ${ seconds } seconds`,
		`blocks the editor rejects: ${ invalid }`,
		`wider than the screen by: ${ wider.join( ', ' ) }`,
		`price on the page: ${ found( words.includes( '£25' ) ) }`,
		`opening days on the page: ${ found( /Tuesday/i.test( words ) ) }`,
		`fonts: ${ fonts }`,
		`theme header on the page: ${ found( headers > 0 ) }`,
	];
};
