/**
 * Which marked words the page preview brings into view.
 *
 * @see src/site-words/words.js
 */
import { markAt, markWords } from '../../src/site-words/words';

describe( 'markAt', () => {
	const page = () => {
		const doc = document.implementation.createHTMLDocument();
		doc.body.innerHTML =
			'<header>3 Station Road</header>' +
			'<div class="entry-content">We are at 3 Station Road.</div>' +
			'<footer>Visit 3 Station Road</footer>';
		markWords( doc, [ '3 Station Road' ] );
		return doc;
	};
	const found = ( spot ) => markAt( page(), spot ).parentElement.tagName;

	it( 'shows the chosen place, not the same words in the header', () => {
		expect( found( 'content' ) ).toBe( 'DIV' );
		expect( found( 'end' ) ).toBe( 'FOOTER' );
		expect( found( '' ) ).toBe( 'HEADER' );
	} );

	it( 'finds nothing where nothing is marked', () => {
		expect( markAt( document, 'end' ) ).toBeNull();
	} );
} );
