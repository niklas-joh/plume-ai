/**
 * Unit tests for the per-block read/write adapters and reply sanitiser.
 *
 * @see src/editor/inline/blockAdapters.js
 */
import {
	ADAPTERS,
	hasInlineFormatting,
	sanitiseInline,
} from '../../src/editor/inline/blockAdapters';

jest.mock(
	'@wordpress/blocks',
	() => ( {
		createBlock: ( name, attributes, innerBlocks = [] ) => ( {
			name,
			attributes,
			innerBlocks,
		} ),
	} ),
	{ virtual: true }
);

const item = ( content, innerBlocks = [] ) => ( {
	name: 'core/list-item',
	attributes: { content },
	innerBlocks,
} );

describe( 'sanitiseInline', () => {
	it( 'strips scripts, handlers and block tags but keeps inline formatting', () => {
		const out = sanitiseInline(
			'<script>x()</script><img src=x onerror=y()><div>Block</div><strong>Bold</strong> <a href="https://e.test" onclick="z()">link</a>'
		);
		expect( out ).not.toMatch( /script|img|onerror|onclick|<div/ );
		expect( out ).toContain( '<strong>Bold</strong>' );
		expect( out ).toContain( '<a href="https://e.test">link</a>' );
	} );

	it( 'allows list tags only when asked to', () => {
		expect( sanitiseInline( '<ul><li>A</li></ul>' ) ).toBe( 'A' );
		expect( sanitiseInline( '<ul><li>A</li></ul>', true ) ).toBe(
			'<ul><li>A</li></ul>'
		);
	} );
} );

describe( 'hasInlineFormatting', () => {
	it( 'detects links and bold but not plain text or line breaks', () => {
		expect( hasInlineFormatting( 'a <strong>b</strong>' ) ).toBe( true );
		expect( hasInlineFormatting( '<a href="/x">b</a>' ) ).toBe( true );
		expect( hasInlineFormatting( 'plain<br>text' ) ).toBe( false );
	} );
} );

describe( 'text adapters', () => {
	it( 'read the content and write it with one attribute update', () => {
		const adapter = ADAPTERS[ 'core/paragraph' ];
		expect(
			adapter.read( { attributes: { content: { toString: () => 'Hi' } } } )
		).toBe( 'Hi' );
		const updateBlockAttributes = jest.fn();
		adapter.write( 'b1', 'New', { updateBlockAttributes } );
		expect( updateBlockAttributes ).toHaveBeenCalledTimes( 1 );
		expect( updateBlockAttributes ).toHaveBeenCalledWith( 'b1', {
			content: 'New',
		} );
		expect( ADAPTERS[ 'core/heading' ] ).toBe( adapter );
	} );
} );

describe( 'list adapter', () => {
	const adapter = ADAPTERS[ 'core/list' ];

	it( 'reads nested lists, ordered and unordered, recursively', () => {
		const block = {
			attributes: { ordered: false },
			innerBlocks: [
				item( 'One', [
					{
						name: 'core/list',
						attributes: { ordered: true },
						innerBlocks: [ item( 'One a' ) ],
					},
				] ),
				item( 'Two' ),
			],
		};
		expect( adapter.read( block ) ).toBe(
			'<ul><li>One<ol><li>One a</li></ol></li><li>Two</li></ul>'
		);
	} );

	it( 'writes items with a single replaceInnerBlocks call, keeping nesting', () => {
		const replaceInnerBlocks = jest.fn();
		adapter.write(
			'l1',
			'<ul><li>One<ol><li>One a</li></ol></li><li>Two <strong>b</strong></li></ul>',
			{ replaceInnerBlocks }
		);
		expect( replaceInnerBlocks ).toHaveBeenCalledTimes( 1 );
		const [ clientId, blocks, updateSelection ] =
			replaceInnerBlocks.mock.calls[ 0 ];
		expect( clientId ).toBe( 'l1' );
		expect( updateSelection ).toBe( false );
		expect( blocks ).toHaveLength( 2 );
		expect( blocks[ 0 ].attributes.content ).toBe( 'One' );
		expect( blocks[ 0 ].innerBlocks[ 0 ].name ).toBe( 'core/list' );
		expect( blocks[ 0 ].innerBlocks[ 0 ].attributes.ordered ).toBe( true );
		expect( blocks[ 0 ].innerBlocks[ 0 ].innerBlocks[ 0 ].attributes.content ).toBe(
			'One a'
		);
		expect( blocks[ 1 ].attributes.content ).toBe( 'Two <strong>b</strong>' );
	} );

	it( 'treats a reply without items as invalid and dispatches nothing', () => {
		const replaceInnerBlocks = jest.fn();
		expect( adapter.validate( 'Just a sentence.' ) ).toBe( false );
		expect( () =>
			adapter.write( 'l1', 'Just a sentence.', { replaceInnerBlocks } )
		).toThrow();
		expect( replaceInnerBlocks ).not.toHaveBeenCalled();
	} );
} );
