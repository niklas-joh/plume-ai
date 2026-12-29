/**
 * Unit tests for the Usage screen's breakdown by feature.
 *
 * @see src/admin/settings/UsageBreakdown.jsx
 */
import React from 'react';
import { act } from 'react';
import UsageBreakdown from '../../src/admin/settings/UsageBreakdown';
import mountRoot from './helpers/mountRoot';

/**
 * Build a month entry as `/plume/v1/usage` sends it.
 *
 * @param {string}  month    `YYYY-MM`.
 * @param {Object}  counts   Map of feature to `[ actions, credits ]`.
 * @param {boolean} recorded Whether the month was recorded.
 * @return {Object} Month entry.
 */
function month( month, counts = {}, recorded = true ) {
	const features = {};
	[ 'chat', 'generator', 'seo', 'images' ].forEach( ( feature ) => {
		const [ actions, credits ] = counts[ feature ] ?? [ 0, 0 ];
		features[ feature ] = { actions, credits };
	} );
	return { month, recorded, features, total: { credits: 0, actions: 0 } };
}

const BREAKDOWN = {
	months: [
		month( '2026-11', {
			generator: [ 12, 120 ],
			seo: [ 30, 60 ],
			chat: [ 5, 10 ],
			images: [ 7, 70 ],
		} ),
		month( '2026-10', { generator: [ 1, 10 ] } ),
		month( '2026-09', {}, false ),
	],
};

describe( 'UsageBreakdown', () => {
	let container;
	let root;

	mountRoot( ( view ) => ( { container, root } = view ) );

	function render( props ) {
		act( () => {
			root.render( <UsageBreakdown { ...props } /> );
		} );
	}

	it( 'shows the months newest first and marks only the first as this month', () => {
		render( { breakdown: BREAKDOWN, isByok: false } );

		const headings = [ ...container.querySelectorAll( 'h3' ) ].map(
			( h ) => h.textContent
		);
		expect( headings ).toEqual( [
			'November 2026 (this month)',
			'October 2026',
			'September 2026',
		] );
		expect( container.querySelector( 'h2' ).textContent ).toBe(
			'What your credits produced'
		);
		expect( container.textContent ).toContain( 'Figures are approximate.' );
		// Since #1107 the headline is site-wide too: no per-user claim.
		expect( container.textContent ).not.toContain( 'per user' );
	} );

	it( 'renders a table with row and column headers and a credits total', () => {
		render( { breakdown: BREAKDOWN, isByok: false } );

		const table = container.querySelector( 'table' );
		expect( table.querySelector( 'caption' ).textContent ).toBe(
			'November 2026 (this month)'
		);
		expect(
			[ ...table.querySelectorAll( 'th[scope="col"]' ) ].map(
				( th ) => th.textContent
			)
		).toEqual( [ 'Feature', 'Actions', 'Credits' ] );
		const rows = [ ...table.querySelectorAll( 'tbody tr' ) ].map( ( tr ) =>
			[ ...tr.children ].map( ( cell ) => cell.textContent )
		);
		expect( rows ).toEqual( [
			[ 'Post drafts', '12', '120' ],
			[ 'SEO', '30', '60' ],
			[ 'Chat', '5', '10' ],
		] );
		// Credits total of the shown rows only; actions are not added up.
		const total = table.querySelector( 'tfoot tr' );
		expect( total.children[ 2 ].textContent ).toBe( '190' );
		expect( total.children[ 1 ].textContent ).toContain( 'Not added up' );
	} );

	it( 'hides images from every table', () => {
		render( { breakdown: BREAKDOWN, isByok: false } );

		expect( container.textContent ).not.toContain( 'Images' );
		expect( container.textContent ).not.toContain( 'Not counted yet' );
	} );

	it( 'counts pictures only in the months that made some', () => {
		const january = month( '2027-01', { generator: [ 1, 8 ] } );
		january.features.picture = { actions: 3, credits: 6 };
		const december = month( '2026-12', { generator: [ 1, 8 ] } );
		december.features.picture = { actions: 0, credits: 0 };
		render( {
			breakdown: { months: [ january, december ] },
			isByok: false,
		} );

		const rows = [ ...container.querySelectorAll( 'tbody tr' ) ].map(
			( tr ) => [ ...tr.children ].map( ( cell ) => cell.textContent )
		);
		expect( rows.filter( ( [ name ] ) => 'Pictures' === name ) ).toEqual( [
			[ 'Pictures', '3', '6' ],
		] );
	} );

	it( 'explains an unrecorded month instead of a table', () => {
		render( { breakdown: BREAKDOWN, isByok: false } );

		const cards = container.querySelectorAll( '.plume-usage__month' );
		expect( cards ).toHaveLength( 3 );
		expect( cards[ 2 ].querySelector( 'table' ) ).toBeNull();
		expect( cards[ 2 ].textContent ).toContain( 'Not recorded.' );
		expect( container.querySelectorAll( 'table' ) ).toHaveLength( 2 );
	} );

	it( 'says nothing has been used yet in an empty current month', () => {
		render( {
			breakdown: { months: [ month( '2026-11', { images: [ 3, 30 ] } ) ] },
			isByok: false,
		} );

		expect( container.querySelector( 'table' ) ).toBeNull();
		expect( container.textContent ).toContain(
			'Nothing used yet this month.'
		);
	} );

	it( 'says the breakdown is unavailable when it is null', () => {
		render( { breakdown: null, isByok: false } );

		expect( container.textContent ).toContain(
			'A breakdown by feature isn’t available right now.'
		);
		expect( container.querySelector( 'table' ) ).toBeNull();
	} );

	it( 'renders nothing on a site using its own API key', () => {
		render( { breakdown: null, isByok: true } );

		expect( container.innerHTML ).toBe( '' );
	} );
} );
