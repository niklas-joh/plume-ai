import { scrollToChange } from '../../src/admin/components/Chat/draftDocument';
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

describe( 'bringing a changed part into view', () => {
	const frame = ( markBottom ) => {
		const view = { innerHeight: 600, scrollTo: jest.fn() };
		const mark = {
			getBoundingClientRect: () => ( { bottom: markBottom } ),
		};
		return { view, doc: { defaultView: view, querySelector: () => mark } };
	};

	it( 'stays at the top while the change is on screen there', () => {
		const { view, doc } = frame( 450 );

		scrollToChange( doc, 380 );

		expect( view.scrollTo ).not.toHaveBeenCalled();
	} );

	it( 'scrolls to a change further down', () => {
		const { view, doc } = frame( 900 );

		scrollToChange( doc, 820 );

		expect( view.scrollTo ).toHaveBeenCalledWith(
			expect.objectContaining( { top: 756 } )
		);
	} );
} );
