/**
 * Unit tests for findNextPost.
 *
 * @see src/shared/nextPost.js
 */
import { findNextPost } from '../../src/shared/nextPost';

const POSTS = [ 1, 2, 3, 4, 5 ].map( ( id ) => ( { id, todo: id % 2 === 1 } ) );
const needsWork = ( p ) => p.todo;

describe( 'findNextPost', () => {
	it( 'finds the next match after the current post', () => {
		expect( findNextPost( POSTS, 1, needsWork ).id ).toBe( 3 );
		expect( findNextPost( POSTS, 2, needsWork ).id ).toBe( 3 );
	} );

	it( 'wraps to the start of the list', () => {
		expect( findNextPost( POSTS, 5, needsWork ).id ).toBe( 1 );
	} );

	it( 'never returns the current post', () => {
		const only = [
			{ id: 1, todo: true },
			{ id: 2, todo: false },
		];
		expect( findNextPost( only, 1, needsWork ) ).toBeNull();
	} );

	it( 'returns null when nothing matches', () => {
		expect( findNextPost( POSTS, 1, () => false ) ).toBeNull();
		expect( findNextPost( [], 1, needsWork ) ).toBeNull();
	} );

	it( 'starts at the first post when the current id is not in the list', () => {
		expect( findNextPost( POSTS, 99, needsWork ).id ).toBe( 1 );
	} );
} );
