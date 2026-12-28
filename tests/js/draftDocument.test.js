/**
 * Unit tests for the draftDocument helpers.
 *
 * @see src/admin/components/Chat/draftDocument.js
 */
jest.mock( '../../src/admin/components/Design/SampleFrame', () => ( {
	isShown: jest.fn( () => true ),
} ) );

import {
	isGoodDraft,
	prepareDraft,
	markChanges,
} from '../../src/admin/components/Chat/draftDocument';
import { isShown } from '../../src/admin/components/Design/SampleFrame';

function makeDoc( html ) {
	const doc = document.implementation.createHTMLDocument();
	doc.body.innerHTML = html;
	return doc;
}

describe( 'isGoodDraft', () => {
	beforeEach( () => isShown.mockReturnValue( true ) );

	it( 'returns false for a null document', () => {
		expect( isGoodDraft( null, 800 ) ).toBe( false );
	} );

	it( 'returns false when the plume-draft meta tag is absent', () => {
		const doc = makeDoc( '<div data-plume-part="0">Content</div>' );
		expect( isGoodDraft( doc, 800 ) ).toBe( false );
	} );

	it( 'returns false when the first part is absent', () => {
		const doc = makeDoc( '<meta name="plume-draft" />' );
		expect( isGoodDraft( doc, 800 ) ).toBe( false );
	} );

	it( 'returns false when the content is wider than the frame', () => {
		const doc = makeDoc(
			'<meta name="plume-draft" /><div data-plume-part="0">Content</div>'
		);
		// A negative width causes scrollWidth (0 in jsdom) to exceed the allowed limit.
		expect( isGoodDraft( doc, -2 ) ).toBe( false );
	} );

	it( 'returns false when the first part is not visible', () => {
		isShown.mockReturnValue( false );
		const doc = makeDoc(
			'<meta name="plume-draft" /><div data-plume-part="0">Content</div>'
		);
		expect( isGoodDraft( doc, 800 ) ).toBe( false );
	} );

	it( 'returns true when meta, first part and visibility are all present', () => {
		const doc = makeDoc(
			'<meta name="plume-draft" /><div data-plume-part="0">Content</div>'
		);
		expect( isGoodDraft( doc, 800 ) ).toBe( true );
	} );
} );

describe( 'prepareDraft', () => {
	let testRoot;

	beforeEach( () => {
		testRoot = document.createElement( 'div' );
		document.body.appendChild( testRoot );
	} );

	afterEach( () => testRoot.remove() );

	it( 'sets tabindex and pointer-events on interactive elements in the draft', () => {
		testRoot.innerHTML =
			'<div data-plume-part="0">Content</div>' +
			'<a href="https://example.com">Link</a>' +
			'<button>Button</button>';

		prepareDraft( document, 'Draft Title' );

		const link = testRoot.querySelector( 'a' );
		const btn = testRoot.querySelector( 'button' );
		expect( link.getAttribute( 'tabindex' ) ).toBe( '-1' );
		expect( link.style.pointerEvents ).toBe( 'none' );
		expect( btn.getAttribute( 'tabindex' ) ).toBe( '-1' );
		expect( btn.style.pointerEvents ).toBe( 'none' );
	} );
} );

describe( 'markChanges', () => {
	it( 'removes existing marks and returns null when runs is empty', () => {
		const doc = makeDoc(
			'<div class="plume-draft-outline"></div>' +
				'<div class="plume-draft-outline"></div>'
		);

		const result = markChanges( doc, [] );

		expect( doc.querySelectorAll( '.plume-draft-outline' ) ).toHaveLength( 0 );
		expect( result ).toBeNull();
	} );
} );
