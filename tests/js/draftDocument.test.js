/**
 * Unit tests for the draftDocument helpers.
 *
 * @see src/admin/components/Chat/draftDocument.js
 */
jest.mock( '../../src/admin/components/Design/SampleFrame', () => ( {
	isShown: jest.fn( () => true ),
} ) );

import {
	isGoodChange,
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

		expect( doc.querySelectorAll( '.plume-draft-outline' ) ).toHaveLength(
			0
		);
		expect( result ).toBeNull();
	} );
} );

describe( 'isGoodChange', () => {
	const shown = ( element, box = {} ) =>
		( element.getBoundingClientRect = () => ( {
			top: 0,
			left: 0,
			right: 100,
			bottom: 20,
			width: 100,
			height: 20,
			...box,
		} ) );
	const doc = ( html ) => {
		const made = makeDoc( `<meta name="plume-draft" />${ html }` );
		made.querySelectorAll( '[data-plume-part]' ).forEach( ( part ) =>
			shown( part )
		);
		return made;
	};

	beforeEach( () => isShown.mockReturnValue( true ) );

	it( 'accepts a page with every changed part on it once', () => {
		const made = doc(
			'<p data-plume-part="0">A</p><p data-plume-part="1">B</p>'
		);
		expect( isGoodChange( made, 800, 2 ) ).toBe( true );
		// A change that only removes something has no part to mark.
		expect( isGoodChange( doc( '<p>A</p>' ), 800, 0 ) ).toBe( true );
	} );

	it( 'refuses a missing part, or one the post carries twice', () => {
		expect(
			isGoodChange( doc( '<p data-plume-part="0">A</p>' ), 800, 2 )
		).toBe( false );
		expect(
			isGoodChange(
				doc(
					'<p data-plume-part="0">A</p><p data-plume-part="0">B</p>'
				),
				800,
				1
			)
		).toBe( false );
	} );

	it( 'refuses a part that cannot be seen or is cut off', () => {
		const made = doc(
			'<div style="overflow-x:hidden;overflow-y:hidden"><p data-plume-part="0">A</p></div>'
		);
		shown( made.querySelector( 'div' ), { bottom: 5, height: 5 } );
		made.defaultView ??
			Object.defineProperty( made, 'defaultView', { value: window } );
		expect( isGoodChange( made, 800, 1 ) ).toBe( false );

		isShown.mockReturnValue( false );
		expect(
			isGoodChange( doc( '<p data-plume-part="0">A</p>' ), 800, 1 )
		).toBe( false );
	} );

	it( 'refuses a part shrunk to the pixel that keeps words off the screen', () => {
		const made = doc( '<p data-plume-part="0">A</p>' );
		shown( made.querySelector( 'p' ), { width: 1, height: 1 } );
		expect( isGoodChange( made, 800, 1 ) ).toBe( false );
	} );

	it( 'refuses a page that is not ours, or wider than its frame', () => {
		expect( isGoodChange( makeDoc( '<p>A</p>' ), 800, 0 ) ).toBe( false );
		expect( isGoodChange( doc( '<p>A</p>' ), -2, 0 ) ).toBe( false );
	} );
} );
