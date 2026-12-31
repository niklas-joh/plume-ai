import {
	CONVERSATION_PARAM,
	editorLink,
	noteOpenChat,
} from '../../src/admin/components/Chat/chatAddress';

const EDIT_URL = 'https://example.test/wp-admin/post.php?post=7&action=edit';

describe( 'the link into the editor', () => {
	afterEach( () => {
		noteOpenChat( null );
		window.history.replaceState( null, '', '/' );
	} );

	it.each( [
		[
			'on Plume’s screen',
			() => window.history.replaceState( null, '', '?chat=42' ),
		],
		[ 'beside a post', () => noteOpenChat( 42 ) ],
	] )( 'asks for the chat and names the one in view %s', ( _, view ) => {
		view();

		const link = new URL( editorLink( EDIT_URL ) );

		expect( link.searchParams.get( 'post' ) ).toBe( '7' );
		expect( link.searchParams.get( 'plume_chat' ) ).toBe( '1' );
		expect( link.searchParams.get( CONVERSATION_PARAM ) ).toBe( '42' );
	} );

	it( 'names no chat when none is saved yet', () => {
		const link = new URL( editorLink( EDIT_URL ) );

		expect( link.searchParams.get( 'plume_chat' ) ).toBe( '1' );
		expect( link.searchParams.has( CONVERSATION_PARAM ) ).toBe( false );
	} );

	it( 'stays empty for a person who may not edit the post', () => {
		expect( editorLink( '' ) ).toBe( '' );
	} );
} );
