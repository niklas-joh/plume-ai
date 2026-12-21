/**
 * @see src/admin/components/Chat/StepList.jsx
 */
import { act } from 'react';
import { createRoot } from 'react-dom/client';
import StepList from '../../src/admin/components/Chat/StepList';

jest.mock( '@wordpress/element', () => ( {
	...jest.requireActual( 'react' ),
} ) );
jest.mock(
	'lucide-react',
	() => new Proxy( {}, { get: () => () => <span /> } )
);

describe( 'StepList', () => {
	let container;
	let root;

	beforeEach( () => {
		container = document.createElement( 'div' );
		document.body.appendChild( container );
		root = createRoot( container );
	} );

	afterEach( () => {
		act( () => root.unmount() );
		document.body.removeChild( container );
	} );

	const render = ( props ) =>
		act( () => {
			root.render( <StepList { ...props } /> );
		} );

	it( 'renders nothing without steps', () => {
		render( { steps: [] } );
		expect( container.innerHTML ).toBe( '' );
		render( { steps: undefined } );
		expect( container.innerHTML ).toBe( '' );
	} );

	it( 'folds a finished reply’s steps into a closed disclosure with a count', () => {
		render( {
			steps: [
				{
					tool: 'get_post_content',
					label: 'Reading “Spring”',
					ok: true,
				},
				{
					tool: 'search_posts',
					label: 'Searching your posts',
					ok: false,
				},
				{ tool: 'plan_post', label: 'Drafting “Ten tips”', ok: true },
			],
		} );
		const details = container.querySelector( 'details.plume-steps' );
		expect( details ).not.toBeNull();
		expect( details.open ).toBe( false );
		expect( details.querySelector( 'summary' ).textContent ).toBe(
			'Finished 3 steps'
		);
		const rows = details.querySelectorAll( 'li' );
		expect( rows ).toHaveLength( 3 );
		expect( rows[ 0 ].className ).toContain( 'is-done' );
		expect( rows[ 1 ].className ).toContain( 'is-error' );
		expect( rows[ 1 ].textContent ).toBe(
			'Searching your posts(did not work)'
		);
	} );

	it( 'uses the singular for one step', () => {
		render( {
			steps: [ { tool: 'get_pages', label: 'Looking', ok: true } ],
		} );
		expect( container.querySelector( 'summary' ).textContent ).toBe(
			'Finished 1 step'
		);
	} );

	it( 'shows a live run as an open list, not a disclosure or a live region', () => {
		render( {
			live: true,
			steps: [
				{ key: 'a', label: 'Reading “Spring”', status: 'done' },
				{ key: 'b', label: 'Drafting a new post', status: 'running' },
			],
		} );
		expect( container.querySelector( 'details' ) ).toBeNull();
		const list = container.querySelector( 'ul.plume-steps--live' );
		expect( list.hasAttribute( 'aria-live' ) ).toBe( false );
		expect( list.querySelectorAll( 'li' )[ 1 ].className ).toContain(
			'is-running'
		);
	} );
} );
