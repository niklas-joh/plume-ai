/**
 * Unit tests for the text Chat takes from the address.
 *
 * @see src/admin/components/Chat/promptFromUrl.js
 */
import {
	PROMPT_MAX_LENGTH,
	cleanPrompt,
	consumePromptFromUrl,
} from '../../src/admin/components/Chat/promptFromUrl';

describe( 'cleanPrompt', () => {
	it( 'trims, caps and drops control characters but keeps text as it is', () => {
		expect( cleanPrompt( '  Plan next week  ' ) ).toBe( 'Plan next week' );
		expect( cleanPrompt( 'a\u0000b\u0007c\td' ) ).toBe( 'abcd' );
		expect( cleanPrompt( 'line one\nline two' ) ).toBe( 'line one\nline two' );
		expect( cleanPrompt( 'x'.repeat( 900 ) ) ).toHaveLength( PROMPT_MAX_LENGTH );
	} );

	it( 'leaves markup as text for the composer to show, never to run', () => {
		expect( cleanPrompt( '<script>alert(1)</script>' ) ).toBe( '<script>alert(1)</script>' );
	} );

	it( 'returns an empty string for anything that is not a string', () => {
		expect( cleanPrompt( null ) ).toBe( '' );
		expect( cleanPrompt( [ 'a' ] ) ).toBe( '' );
	} );
} );

describe( 'consumePromptFromUrl', () => {
	afterEach( () => window.history.replaceState( null, '', '/' ) );

	it( 'reads the text once and removes it from the address', () => {
		window.history.replaceState( null, '', '/wp-admin/admin.php?page=plume-chat&plume_prompt=Plan%20my%20week' );
		expect( consumePromptFromUrl() ).toBe( 'Plan my week' );
		expect( window.location.search ).toBe( '?page=plume-chat' );
		expect( consumePromptFromUrl() ).toBe( '' );
	} );

	it( 'returns nothing when the address has no prompt', () => {
		window.history.replaceState( null, '', '/wp-admin/admin.php?page=plume-chat' );
		expect( consumePromptFromUrl() ).toBe( '' );
		expect( window.location.search ).toBe( '?page=plume-chat' );
	} );

	it( 'caps an over long prompt', () => {
		window.history.replaceState( null, '', `/x?plume_prompt=${ 'a'.repeat( 2000 ) }` );
		expect( consumePromptFromUrl() ).toHaveLength( PROMPT_MAX_LENGTH );
	} );
} );
