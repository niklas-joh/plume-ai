/**
 * Unit tests for the shared HTML-to-text helper.
 *
 * @see src/shared/diff/htmlToText.js
 */
import { htmlToText } from '../../src/shared/diff/htmlToText';

describe( 'htmlToText', () => {
	it( 'flattens nested markup to its text content', () => {
		expect( htmlToText( '<p>a <b>b</b></p>' ) ).toBe( 'a b' );
	} );

	it( 'returns an empty string for empty input', () => {
		expect( htmlToText( '' ) ).toBe( '' );
	} );
} );
