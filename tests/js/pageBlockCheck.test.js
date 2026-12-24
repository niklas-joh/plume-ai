/**
 * The check that a change leaves a page the editor opens cleanly.
 *
 * @see src/admin/pages/blockCheck.js
 */
import { bringsNewFault } from '../../src/admin/pages/blockCheck';

// Page content stands for its own parsed blocks here.
jest.mock(
	'@wordpress/blocks',
	() => ( {
		getBlockTypes: () => [ 'registered' ],
		parse: ( content ) => JSON.parse( content ),
	} ),
	{ virtual: true }
);
jest.mock( '@wordpress/block-library', () => ( {} ), { virtual: true } );

const block = ( words, isValid = true, innerBlocks = [] ) => ( {
	name: 'core/paragraph',
	originalContent: words,
	isValid,
	innerBlocks,
} );

const content = ( ...blocks ) => JSON.stringify( blocks );

describe( 'bringsNewFault', () => {
	it( 'passes over a fault the page already had, wherever it moves to', () => {
		const current = content( block( 'broken', false ), block( 'fine' ) );
		const proposed = content( block( 'fine' ), block( 'broken', false ) );

		expect( bringsNewFault( current, proposed ) ).toBe( false );
	} );

	it( 'finds a new fault, also inside another block', () => {
		const current = content( block( 'group', true, [ block( 'a' ) ] ) );
		const proposed = content(
			block( 'group', true, [ block( 'b', false ) ] )
		);

		expect( bringsNewFault( current, proposed ) ).toBe( true );
	} );

	it( 'counts a second copy of an old fault as new', () => {
		const current = content( block( 'broken', false ) );
		const proposed = content(
			block( 'broken', false ),
			block( 'broken', false )
		);

		expect( bringsNewFault( current, proposed ) ).toBe( true );
	} );
} );
