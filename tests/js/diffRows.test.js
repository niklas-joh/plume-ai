/**
 * Unit tests for the shared diff row flattener.
 *
 * The blocks are built by hand (not via computeDiff) so these tests pin the
 * row contract — ids, kinds and order — that DiffView's comment anchors and
 * InlineDiff's screen-reader text rely on.
 *
 * @see src/shared/diff/diffRows.js
 */
import { toDiffRows } from '../../src/shared/diff/diffRows';

/**
 * Builds a DiffBlock with sensible empty defaults.
 *
 * @param {Object} overrides Fields to set on the block.
 * @return {Object} DiffBlock.
 */
const block = ( overrides ) => ( {
	id: 'diff-1',
	unchanged: [],
	removedText: null,
	addedText: null,
	inlineHtml: null,
	...overrides,
} );

describe( 'toDiffRows', () => {
	it( 'returns no rows for no blocks', () => {
		expect( toDiffRows( [] ) ).toEqual( [] );
	} );

	it( 'gives each unchanged paragraph its own indexed row', () => {
		const rows = toDiffRows( [
			block( { unchanged: [ '<p>A</p>', '<p>B</p>' ] } ),
		] );

		expect( rows ).toEqual( [
			{ id: 'diff-1-u0', kind: 'unchanged', html: '<p>A</p>' },
			{ id: 'diff-1-u1', kind: 'unchanged', html: '<p>B</p>' },
		] );
	} );

	it( 'emits a single inline row carrying both sides', () => {
		const rows = toDiffRows( [
			block( {
				removedText: '<p>old</p>',
				addedText: '<p>new</p>',
				inlineHtml: '<p><del>old</del><ins>new</ins></p>',
			} ),
		] );

		expect( rows ).toEqual( [
			{
				id: 'diff-1',
				kind: 'inline',
				html: '<p><del>old</del><ins>new</ins></p>',
				before: '<p>old</p>',
				after: '<p>new</p>',
			},
		] );
	} );

	it( 'emits a removed row for a pure removal', () => {
		const rows = toDiffRows( [ block( { removedText: '<p>gone</p>' } ) ] );

		expect( rows ).toEqual( [
			{ id: 'diff-1-r', kind: 'removed', html: '<p>gone</p>' },
		] );
	} );

	it( 'emits an added row for a pure addition', () => {
		const rows = toDiffRows( [ block( { addedText: '<p>new</p>' } ) ] );

		expect( rows ).toEqual( [
			{ id: 'diff-1', kind: 'added', html: '<p>new</p>' },
		] );
	} );

	it( 'orders a replacement as removed then added', () => {
		const rows = toDiffRows( [
			block( { removedText: '<p>A</p>', addedText: '<p>B</p>' } ),
		] );

		expect( rows.map( ( r ) => [ r.id, r.kind ] ) ).toEqual( [
			[ 'diff-1-r', 'removed' ],
			[ 'diff-1', 'added' ],
		] );
	} );

	it( 'puts leading context before the change rows of the same block', () => {
		const rows = toDiffRows( [
			block( {
				unchanged: [ '<p>Intro</p>' ],
				addedText: '<p>New</p>',
			} ),
			block( { id: 'diff-2', removedText: '<p>Old</p>' } ),
		] );

		expect( rows.map( ( r ) => r.id ) ).toEqual( [
			'diff-1-u0',
			'diff-1',
			'diff-2-r',
		] );
	} );

	const details = [ { type: 'formatting' } ];

	it( 'emits one markup row for a change that leaves the words alone', () => {
		const rows = toDiffRows( [
			block( {
				removedText: '<p>a</p>',
				addedText: '<p><em>a</em></p>',
				sameText: true,
				details,
			} ),
		] );

		expect( rows ).toEqual( [
			{
				id: 'diff-1',
				kind: 'markup',
				html: '<p><em>a</em></p>',
				details,
			},
		] );
	} );

	it( 'passes notes on inline and added rows', () => {
		const rows = toDiffRows( [
			block( {
				removedText: '<p>a</p>',
				addedText: '<p>b</p>',
				inlineHtml: '<p>ab</p>',
				details,
			} ),
			block( { id: 'diff-2', addedText: '<p>new</p>', details } ),
		] );

		expect( rows.map( ( r ) => r.details ) ).toEqual( [
			details,
			details,
		] );
	} );

	it( 'puts the notes of a replacement on the added row only', () => {
		const [ removed, added ] = toDiffRows( [
			block( {
				removedText: '<p>A</p>',
				addedText: '<p>B</p>',
				details,
			} ),
		] );

		expect( removed ).not.toHaveProperty( 'details' );
		expect( added.details ).toEqual( details );
	} );

	it( 'keeps the notes on a removed row with no added row', () => {
		const [ removed ] = toDiffRows( [
			block( { removedText: '<figure></figure>', details } ),
		] );

		expect( removed.details ).toEqual( details );
	} );

	it( 'leaves no notes key when there is nothing to note', () => {
		const rows = toDiffRows( [
			block( { addedText: '<p>new</p>', details: [] } ),
			block( { id: 'diff-2', removedText: '<p>old</p>', details: [] } ),
		] );

		rows.forEach( ( row ) =>
			expect( row ).not.toHaveProperty( 'details' )
		);
	} );
} );
