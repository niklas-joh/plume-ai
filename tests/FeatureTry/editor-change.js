/**
 * Ask in the chat beside a post for a change to one paragraph, then for a new
 * one, and undo the second. The changes go into the open post for the person to
 * save; only WordPress's own autosave may store them first.
 */
'use strict';

const CONTENT = [
	'<!-- wp:paragraph -->\n<p>Thank you for a lovely year at the bakery.</p>\n<!-- /wp:paragraph -->',
	'<!-- wp:heading -->\n<h2 class="wp-block-heading">Over the holidays</h2>\n<!-- /wp:heading -->',
	'<!-- wp:paragraph -->\n<p>Please be advised that the premises will be closed to all customers from 24 December until 26 December inclusive, after which normal trading will be resumed.</p>\n<!-- /wp:paragraph -->',
	'<!-- wp:paragraph -->\n<p>Orders for collection can be placed until 20 December.</p>\n<!-- /wp:paragraph -->',
].join( '\n\n' );

module.exports = async ( { page, url, ask, shot } ) => {
	await page.goto( `${ url }/wp-admin/admin.php?page=plume` );
	const id = await page.evaluate( async ( content ) => {
		const post = await window.wp.apiFetch( {
			path: '/wp/v2/posts',
			method: 'POST',
			data: {
				title: 'Our holiday opening hours',
				status: 'draft',
				content,
			},
		} );
		return post.id;
	}, CONTENT );

	await page.goto( `${ url }/wp-admin/post.php?post=${ id }&action=edit` );
	await page.waitForFunction( () =>
		window.wp?.data?.select( 'core/editor' ).getCurrentPostId()
	);
	await page.evaluate( () =>
		window.wp.data
			.dispatch( 'core/preferences' )
			.set( 'core/edit-post', 'welcomeGuide', false )
	);
	const box = page.locator( '.plume-composer__input' );
	if ( ! ( await box.isVisible() ) ) {
		await page
			.getByRole( 'button', { name: 'Chat with Plume' } )
			.first()
			.click();
	}
	await box.waitFor();

	const canvas = page.frameLocator( 'iframe[name="editor-canvas"]' );
	const text = () =>
		page.evaluate( () =>
			window.wp.data.select( 'core/editor' ).getEditedPostContent()
		);
	const result = page.locator( '.plume-post-change' );
	const undo = result.getByRole( 'button', { name: 'Undo' } );

	await canvas.getByText( 'Please be advised' ).click();
	await page.getByText( /Only change:/ ).waitFor();
	await shot( 'selected' );

	await ask( 'Make this shorter and friendlier.' );
	await undo.waitFor();
	const changed = await text();
	await shot( 'changed' );
	if ( changed.includes( 'Please be advised' ) ) {
		throw new Error( 'The picked paragraph was not changed.' );
	}
	if ( ! changed.includes( 'Thank you for a lovely year at the bakery.' ) ) {
		throw new Error( 'A paragraph outside the selection changed.' );
	}

	const remove = page.getByRole( 'button', { name: 'Remove selection' } );
	if ( await remove.isVisible() ) {
		await remove.click();
	}
	await ask( 'Add a short line at the end wishing everyone a happy new year.' );
	await undo.waitFor();
	const added = await text();
	await shot( 'added' );
	if ( added === changed ) {
		throw new Error( 'Nothing was added.' );
	}

	await undo.click();
	const undone = await text();
	if ( undone !== changed ) {
		throw new Error( 'Undo did not take back just the last change.' );
	}

	const saved = await page.evaluate(
		( post ) =>
			window.wp.apiFetch( { path: `/wp/v2/posts/${ post }?context=edit` } ),
		id
	);
	if ( ! saved.content.raw.includes( 'Please be advised' ) ) {
		// WordPress's autosave can save a draft, as it does with typing.
		return [ 'the editor had saved the change to the draft' ];
	}
	return [ 'the saved draft is still as it was' ];
};
