/**
 * On a theme that prints the page title, ask for a page about one person. The
 * real model writes it. The scenario opens the page and says what the theme's
 * title and the first heading below it read, which should not be the same words.
 * It then makes the heading repeat the title, as a person might, asks in the
 * editor to have one of them removed, says what Plume answered and did, and
 * gives the site its own theme back.
 */
'use strict';

module.exports = async ( { page, url, ask, shot } ) => {
	const themes = `${ url }/wp-admin/themes.php`;
	const activate = async ( slug ) => {
		await page.goto( themes );
		const link = page.locator( `.theme[data-slug="${ slug }"] a.activate` );
		await page.goto(
			new URL( await link.getAttribute( 'href' ), themes ).href
		);
	};

	await page.goto( themes );
	const before = await page
		.locator( '.theme.active' )
		.getAttribute( 'data-slug' );
	await activate( 'twentytwentythree' );

	try {
		await page.goto( `${ url }/wp-admin/admin.php?page=plume` );
		await ask(
			'Please make me a new About page. I am Anna Berg, a piano teacher in Leeds. I teach children and adults at home, on weekdays after 3pm.'
		);
		const card = page.locator( '.plume-page-card' ).last();
		await card.waitFor();
		await shot( 'card' );

		await card.getByRole( 'button', { name: 'Open the page' } ).click();
		await page.waitForURL( /post\.php/ );
		await page.waitForFunction( () =>
			window.wp?.data?.select( 'core/editor' )?.getCurrentPostId()
		);
		const id = await page.evaluate( () =>
			window.wp.data.select( 'core/editor' ).getCurrentPostId()
		);
		await page.goto( `${ url }/?page_id=${ id }&preview=true` );
		await shot( 'page-draft' );

		const headings = () =>
			page.locator( 'main :is(h1, h2)' ).allInnerTexts();
		const made = await headings();

		await page.goto(
			`${ url }/wp-admin/post.php?post=${ id }&action=edit`
		);
		await page.waitForFunction( () =>
			window.wp?.data?.select( 'core/editor' )?.getCurrentPostId()
		);
		await page.evaluate( async () => {
			const { select, dispatch } = window.wp.data;
			dispatch( 'core/preferences' ).set(
				'core/edit-post',
				'welcomeGuide',
				false
			);
			const find = ( blocks ) =>
				blocks.reduce(
					( found, block ) =>
						found ??
						( block.name === 'core/heading'
							? block
							: find( block.innerBlocks ) ),
					undefined
				);
			const editor = select( 'core/block-editor' );
			dispatch( 'core/block-editor' ).updateBlockAttributes(
				find( editor.getBlocks() ).clientId,
				{
					content: select( 'core/editor' ).getEditedPostAttribute(
						'title'
					),
				}
			);
			await dispatch( 'core/editor' ).savePost();
		} );
		const box = page.locator( '.plume-composer__input' );
		if ( ! ( await box.isVisible() ) ) {
			await page
				.getByRole( 'button', { name: 'Chat with Plume' } )
				.first()
				.click();
		}
		await box.waitFor();

		// A reply with no change asked for sends no such request.
		const changed = page
			.waitForResponse(
				( response ) =>
					response.request().method() === 'POST' &&
					/page-changes\/\d+($|\?|&)/.test(
						decodeURIComponent( response.url() )
					)
			)
			.then( ( response ) => response.json() )
			.catch( () => null );
		await ask(
			'The title shows twice on this page. Please remove one of them, and add that lessons end at eight in the evening.'
		);
		const change = await changed;
		await page.waitForTimeout( 2000 );
		await shot( 'asked' );

		await page.evaluate( () =>
			window.wp.data.dispatch( 'core/editor' ).savePost()
		);
		await page.goto( `${ url }/?page_id=${ id }&preview=true` );
		await shot( 'page-changed' );
		const after = await headings();
		const times = ( await page.locator( 'main' ).innerText() )
			.split( '\n' )
			.filter( ( line ) => /\d|eight/i.test( line ) );

		return [
			`title the theme prints: ${ made[ 0 ] }`,
			`first heading of the page as made: ${ made[ 1 ] }`,
			`answer to the request: ${ change?.answer ?? 'no change was asked for' }`,
			`first heading after the request: ${ after[ 1 ] }`,
			`lines with a time: ${ times.join( ' / ' ) }`,
		];
	} finally {
		await activate( before );
	}
};
