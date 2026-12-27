/**
 * Unit tests for the screen that changes a detail across the site. The preview
 * is a stub: jsdom lays nothing out.
 *
 * @see plume-pro/src/site-words/SiteWordsApp.jsx
 */
import React from 'react';
import { act } from 'react';
import apiFetch from '@wordpress/api-fetch';
import SiteWordsApp from '../../src/site-words/SiteWordsApp';
import mountRoot from '../../../tests/js/helpers/mountRoot';

jest.mock( '@wordpress/api-fetch', () => jest.fn() );
jest.mock( '@wordpress/components', () => {
	const ReactStub = jest.requireActual( 'react' );
	const stubs = jest.requireActual( '@wordpress/components' );
	return {
		...stubs,
		Button: ( { type = 'button', ...props } ) =>
			ReactStub.createElement( stubs.Button, { type, ...props } ),
		VisuallyHidden: ( { children } ) =>
			ReactStub.createElement( 'span', null, children ),
		CheckboxControl: ( { 'aria-label': label, checked, onChange } ) =>
			ReactStub.createElement( 'input', {
				type: 'checkbox',
				'aria-label': label,
				checked: !! checked,
				onChange: ( e ) => onChange( e.target.checked ),
			} ),
	};
} );
jest.mock( '../../src/site-words/Preview', () => ( { row, ticks } ) => (
	<span data-preview={ `${ row.item }:${ ticks.join( ',' ) }` } />
) );

const row = ( key, title, group, more = {} ) => ( {
	key,
	item: `p${ key }`,
	title,
	note: 'Page',
	url: `/edit-${ key }`,
	view: 1,
	parts: [ { t: 'Find us at ' }, { o: '14 Mill Lane', n: '3 Station Road' } ],
	rewritten: false,
	group,
	tickable: 'you' !== group,
	done: false,
	reason: '',
	...more,
} );

const review = ( more = {} ) => ( {
	step: 'review',
	version: 4,
	kind: 'address',
	from: '14 Mill Lane',
	to: '3 Station Road',
	rows: [
		row( 'n1', 'Orders', 'change' ),
		row( 'n2', 'Opening times', 'change' ),
		row( 'n3', 'Parking', 'you' ),
		row( 'n4', 'Our history', 'left' ),
	],
	notes: [],
	judging: false,
	unjudged: 0,
	estimate: 0,
	balance: null,
	stopped: '',
	preview: '/?preview=1',
	blocked: null,
	record: null,
	chat: '/chat',
	...more,
} );

let container;
let root;
mountRoot( ( view ) => ( { container, root } = view ) );

beforeEach( () => {
	apiFetch.mockReset();
} );

const flush = () => act( async () => {} );

async function show( view ) {
	apiFetch.mockResolvedValueOnce( view );
	await act( async () => root.render( <SiteWordsApp /> ) );
	await flush();
}

const button = ( text ) =>
	[ ...container.querySelectorAll( 'button' ) ].find(
		( one ) => one.textContent === text
	);

const press = async ( element ) => {
	await act( async () => element.click() );
	await flush();
};

const posts = () =>
	apiFetch.mock.calls
		.map( ( [ options ] ) => options )
		.filter( ( options ) => 'POST' === options.method );

describe( 'SiteWordsApp', () => {
	it( 'sends only what is ticked, and counts it', async () => {
		await show( review() );
		expect( container.querySelector( 'h1' ).textContent ).toBe(
			'2 places to change'
		);

		const boxes = container.querySelectorAll( 'input[type="checkbox"]' );
		expect( boxes ).toHaveLength( 3 );
		await press( boxes[ 1 ] );
		await press( boxes[ 2 ] );
		apiFetch.mockResolvedValueOnce( {
			step: 'done',
			...review( { step: 'done', rows: [] } ),
		} );
		await press( button( 'Change 2 places' ) );

		expect( posts()[ 0 ] ).toMatchObject( {
			path: '/plume-pro/v1/site-words/change',
			data: { version: 4, ticks: [ 'n1', 'n4' ] },
		} );
	} );

	it( 'asks before sending sentences to the AI, then goes on until all are checked', async () => {
		await show( review( { unjudged: 2, estimate: 5, balance: 90 } ) );
		expect( container.textContent ).toContain(
			'About 5 credits. You have 90.'
		);
		expect( posts() ).toHaveLength( 0 );

		apiFetch
			.mockResolvedValueOnce( review( { unjudged: 1, version: 5 } ) )
			.mockResolvedValueOnce( review( { version: 6 } ) );
		await press( button( 'Check the sentences' ) );

		expect( posts().map( ( one ) => one.data ) ).toEqual( [
			{ version: 4 },
			{ version: 5 },
		] );
		expect( container.querySelector( 'h1' ).textContent ).toBe(
			'2 places to change'
		);
	} );

	it( 'carries on a change until every item is done', async () => {
		const half = ( version ) =>
			review( {
				step: 'changing',
				version,
				record: {
					id: 'r',
					from: '14 Mill Lane',
					to: '3 Station Road',
					back: false,
					unfinished: true,
					canUndo: true,
					kept: [],
				},
			} );
		await show( half( 7 ) );

		apiFetch
			.mockResolvedValueOnce( half( 7 ) )
			.mockResolvedValueOnce( review( { step: 'done', rows: [] } ) );
		await press( button( 'Carry on' ) );

		expect( posts().map( ( one ) => one.path ) ).toEqual( [
			'/plume-pro/v1/site-words/change',
			'/plume-pro/v1/site-words/change',
		] );
	} );

	it( 'says what could not be put back and offers to try again', async () => {
		await show( {
			step: 'none',
			blocked: null,
			chat: '',
			record: {
				id: 'r',
				from: '14 Mill Lane',
				to: '3 Station Road',
				back: true,
				unfinished: false,
				canUndo: true,
				kept: [],
				held: [
					{ title: 'Sourdough', reason: 'Somebody has it open' },
				],
			},
		} );
		apiFetch.mockResolvedValueOnce( review() );

		expect( container.textContent ).toContain( 'Only partly put back' );
		expect( container.textContent ).toContain(
			'Sourdough: Somebody has it open'
		);
		await press( button( 'Try again' ) );

		expect( posts()[ 0 ].data ).toEqual( { id: 'r' } );
	} );

	it( 'shows a failure and what the server now has', async () => {
		await show( review() );
		apiFetch
			.mockRejectedValueOnce( { message: 'It did not work.' } )
			.mockResolvedValueOnce( review() );

		await press( button( 'Change 2 places' ) );

		expect( container.textContent ).toContain( 'It did not work.' );
	} );
} );
