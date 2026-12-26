/**
 * Unit tests for the Plan and usage tab of Settings.
 *
 * @see src/admin/settings/PlanTab.jsx
 */
import React from 'react';
import { act } from 'react';
import apiFetch from '@wordpress/api-fetch';
import PlanTab, {
	forgetPlanLink,
} from '../../src/admin/settings/PlanTab';
import mountRoot from './helpers/mountRoot';

describe( 'PlanTab', () => {
	let container;
	let root;
	let page;
	let section;

	mountRoot( ( view ) => ( { container, root } = view ) );

	beforeEach( () => {
		apiFetch.mockReset();
		apiFetch.mockResolvedValue( {
			tier: 'free',
			used: 10,
			limit: 100,
			remaining: 90,
		} );
		window.plumeData = {
			hasUsage: '1',
			settingsUrl: '/wp-admin/admin.php?page=plume-settings',
			connection: { usesConnected: false },
		};
		page = document.createElement( 'div' );
		page.innerHTML =
			'<section id="plume-plan" tabindex="-1" hidden>Current plan</section><i></i>';
		document.body.append( page );
		section = page.firstChild;
		section.scrollIntoView = jest.fn();
	} );

	afterEach( () => {
		page.remove();
		delete window.plumeData;
		window.history.replaceState( null, '', '/' );
	} );

	const show = ( element ) =>
		act( async () => {
			root.render( element );
		} );

	it( 'shows the credits above the plan, and gives the plan back when it closes', async () => {
		await show( <PlanTab outdated={ false } /> );

		expect( container.textContent ).toMatch(
			/10 of 100 credits used[\s\S]*Current plan/
		);
		expect( section.hidden ).toBe( false );

		await show( null );

		expect( page.firstChild ).toBe( section );
		expect( section.hidden ).toBe( true );

		await show( <PlanTab outdated={ false } /> );
		expect( container.contains( section ) ).toBe( true );
	} );

	it.each( [
		[ 'the Usage feature is off', { hasUsage: '' } ],
		[
			'Claude is connected in WordPress',
			{ connection: { usesConnected: true } },
		],
	] )( 'asks for no figures while %s', async ( _label, data ) => {
		Object.assign( window.plumeData, data );

		await show( <PlanTab outdated={ false } /> );

		expect( apiFetch ).not.toHaveBeenCalled();
		expect( container.textContent ).toBe( 'Current plan' );
	} );

	it( 'leads to the plan, again once the figures above it have loaded, until another tab is chosen', async () => {
		window.history.replaceState( null, '', '/?tab=usage#plume-plan' );

		await show( <PlanTab outdated={ false } /> );

		expect( section.scrollIntoView ).toHaveBeenCalledTimes( 2 );
		expect( document.activeElement ).toBe( section );

		// WordPress's tabs open a panel twice when the page loads.
		await show( null );
		await show( <PlanTab outdated={ false } /> );
		expect( document.activeElement ).toBe( section );

		await show( null );
		forgetPlanLink();
		expect( window.location.href ).toMatch( /\?tab=usage$/ );
		section.scrollIntoView.mockClear();
		await show( <PlanTab outdated={ false } /> );
		expect( section.scrollIntoView ).not.toHaveBeenCalled();
	} );

	it( 'stays where it is without the link to the plan', async () => {
		await show( <PlanTab outdated={ false } /> );

		expect( section.scrollIntoView ).not.toHaveBeenCalled();
		expect( document.activeElement ).not.toBe( section );
	} );

	it( 'loads the page again rather than show a plan that is out of date', async () => {
		const navigate = jest.fn();
		const address = '/wp-admin/admin.php?page=plume-settings&tab=usage';

		await show( <PlanTab outdated navigate={ navigate } /> );

		expect( navigate.mock.calls ).toEqual( [ [ address ] ] );
		expect( apiFetch ).not.toHaveBeenCalled();
		expect( container.contains( section ) ).toBe( false );

		// Someone who stayed for an unsaved change can still ask for it.
		await act( async () => {
			container.querySelector( 'button' ).click();
		} );
		expect( navigate ).toHaveBeenCalledTimes( 2 );
	} );
} );
