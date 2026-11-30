/**
 * Unit tests for the Chat next-steps table.
 *
 * @see src/admin/components/Chat/chatPostActions.js
 */
import {
	CHAT_ACTIONS,
	stepsForAction,
} from '../../src/admin/components/Chat/chatPostActions';

const FLOW_URLS = {
	seo: 'https://example.test/wp-admin/admin.php?page=plume-seo',
	images: 'https://example.test/wp-admin/admin.php?page=plume-images',
};
const EDIT_URL = 'https://example.test/wp-admin/post.php?post=7&action=edit';

/**
 * Steps reduced to [key, href] pairs.
 *
 * @param {Object} action Post action.
 * @return {Array} Pairs.
 */
const pairs = ( action ) =>
	stepsForAction( action ).steps.map( ( s ) => [ s.key, s.href ] );

describe( 'stepsForAction', () => {
	beforeEach( () => {
		window.plumeData = { flowUrls: FLOW_URLS };
	} );
	afterEach( () => {
		delete window.plumeData;
	} );

	it( 'offers SEO review, then the editor, after SEO fields are saved', () => {
		const result = stepsForAction( {
			action: CHAT_ACTIONS.SEO_APPLIED,
			post_id: 7,
			post_type: 'post',
			title: 'Launch post',
			edit_url: EDIT_URL,
		} );

		expect( result.message ).toBe( 'SEO fields saved for ‘Launch post’.' );
		expect( result.steps.map( ( s ) => s.label ) ).toEqual( [
			'Review SEO fields',
			'Open in editor',
		] );
		expect( result.steps.map( ( s ) => s.href ) ).toEqual( [
			`${ FLOW_URLS.seo }&post=7`,
			EDIT_URL,
		] );
		result.steps.forEach( ( s ) => expect( s.newTab ).toBe( true ) );
	} );

	it( 'falls back to a status line without the title', () => {
		expect(
			stepsForAction( { action: CHAT_ACTIONS.SEO_APPLIED, post_id: 7 } )
				.message
		).toBe( 'SEO fields saved.' );
	} );

	it.each( [
		[ CHAT_ACTIONS.POST_CREATED, 'Post created.' ],
		[ CHAT_ACTIONS.POST_UPDATED, 'Post updated.' ],
	] )( 'offers the editor, then SEO, after %s', ( action, message ) => {
		const result = stepsForAction( {
			action,
			post_id: 7,
			edit_url: EDIT_URL,
		} );

		expect( result.message ).toBe( message );
		expect( result.steps.map( ( s ) => [ s.key, s.label ] ) ).toEqual( [
			[ 'open_editor', 'Open in editor' ],
			[ 'seo', 'Write SEO fields' ],
		] );
	} );

	it( 'never offers a featured image step', () => {
		Object.values( CHAT_ACTIONS ).forEach( ( action ) => {
			expect(
				pairs( { action, post_id: 7, edit_url: EDIT_URL } ).map(
					( [ key ] ) => key
				)
			).not.toContain( 'images' );
		} );
	} );

	it( 'gives no SEO link for a post type the SEO screen does not list', () => {
		expect(
			pairs( {
				action: CHAT_ACTIONS.POST_CREATED,
				post_id: 7,
				post_type: 'product',
				edit_url: EDIT_URL,
			} )
		).toEqual( [
			[ 'open_editor', EDIT_URL ],
			[ 'seo', null ],
		] );
	} );

	it( 'gives no SEO link without the flow screens', () => {
		window.plumeData = {};
		expect(
			pairs( { action: CHAT_ACTIONS.SEO_APPLIED, post_id: 7 } )
		).toEqual( [
			[ 'seo', null ],
			[ 'open_editor', null ],
		] );
	} );

	it( 'gives no editor link when the server sent none', () => {
		expect(
			pairs( {
				action: CHAT_ACTIONS.POST_UPDATED,
				post_id: 7,
				edit_url: '',
			} )[ 0 ]
		).toEqual( [ 'open_editor', null ] );
	} );

	it.each( [
		[ 'an unknown action', { action: 'image_set', post_id: 7 } ],
		[ 'an invalid post id', { action: CHAT_ACTIONS.SEO_APPLIED, post_id: '7x' } ],
		[ 'no action', undefined ],
	] )( 'offers nothing for %s', ( _label, action ) => {
		expect( stepsForAction( action ) ).toEqual( { message: '', steps: [] } );
	} );
} );
