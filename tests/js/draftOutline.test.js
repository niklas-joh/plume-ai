import { changedRuns } from '../../src/admin/components/Chat/draftOutline';

describe( 'the parts of a new draft that changed', () => {
	it( 'marks each run of new or rewritten parts', () => {
		expect(
			changedRuns(
				[ 'a', 'b', 'c', 'd', 'e', 'f' ],
				[ 'a', 'B', 'c', 'd', 'e', 'f', 'g' ]
			)
		).toEqual( [
			[ 1, 1 ],
			[ 6, 6 ],
		] );
	} );

	it( 'marks nothing when nothing changed', () => {
		expect( changedRuns( [ 'a', 'b' ], [ 'a', 'b' ] ) ).toEqual( [] );
	} );

	it( 'marks nothing when most of the draft is new', () => {
		expect( changedRuns( [ 'a', 'b', 'c' ], [ 'a', 'x', 'y' ] ) ).toEqual(
			[]
		);
	} );
} );
