/**
 * Unit tests for the shared NextSteps row.
 *
 * @see src/shared/NextSteps.jsx
 */
import React from 'react';
import { act } from 'react';
import { createRoot } from 'react-dom/client';
import NextSteps from '../../src/shared/NextSteps';

describe( 'NextSteps', () => {
	let container;
	let root;

	beforeEach( () => {
		container = document.createElement( 'div' );
		document.body.appendChild( container );
		root = createRoot( container );
	} );

	afterEach( () => {
		act( () => {
			root.unmount();
		} );
		document.body.removeChild( container );
	} );

	const render = ( props ) =>
		act( () => {
			root.render( <NextSteps { ...props } /> );
		} );

	it( 'drops steps without an href or onClick', () => {
		render( {
			steps: [
				{ key: 'a', label: 'Kept link', href: '/a' },
				{ key: 'b', label: 'Dropped', href: null },
				{ key: 'c', label: 'Kept button', onClick: () => {} },
				{ key: 'd', label: 'Also dropped' },
			],
		} );
		expect( container.textContent ).toContain( 'Kept link' );
		expect( container.textContent ).toContain( 'Kept button' );
		expect( container.textContent ).not.toContain( 'Dropped' );
	} );

	it( 'renders links as anchors and actions as buttons', () => {
		const onClick = jest.fn();
		render( {
			steps: [
				{ key: 'a', label: 'Link', href: '/a' },
				{ key: 'b', label: 'Action', onClick },
			],
		} );
		const link = container.querySelector( 'a' );
		expect( link.getAttribute( 'href' ) ).toBe( '/a' );
		expect( link.hasAttribute( 'target' ) ).toBe( false );
		const button = container.querySelector( 'button' );
		expect( button.getAttribute( 'type' ) ).toBe( 'button' );
		act( () => {
			button.click();
		} );
		expect( onClick ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'marks new-tab links for sighted and screen-reader users', () => {
		render( {
			steps: [ { key: 'a', label: 'Link', href: '/a', newTab: true } ],
		} );
		const link = container.querySelector( 'a' );
		expect( link.getAttribute( 'target' ) ).toBe( '_blank' );
		expect( link.getAttribute( 'rel' ) ).toBe( 'noreferrer' );
		expect( link.querySelector( '.screen-reader-text' ).textContent ).toBe(
			'(opens in a new tab)'
		);
	} );

	it( 'applies the primary and secondary classes', () => {
		render( {
			primaryClassName: 'components-button is-primary',
			steps: [
				{ key: 'a', label: 'Main', href: '/a', primary: true },
				{ key: 'b', label: 'Other', href: '/b' },
			],
		} );
		const [ main, other ] = container.querySelectorAll( 'a' );
		expect( main.className ).toBe( 'components-button is-primary' );
		expect( other.className ).toBe( 'button' );
	} );

	it( 'uses the default classes when none are given', () => {
		render( {
			steps: [
				{ key: 'a', label: 'Main', href: '/a', primary: true },
				{ key: 'b', label: 'Other', href: '/b' },
			],
		} );
		const [ main, other ] = container.querySelectorAll( 'a' );
		expect( main.className ).toBe( 'button button-primary' );
		expect( other.className ).toBe( 'button' );
	} );

	it( 'labels the group and shows the message without a live region', () => {
		render( {
			message: 'SEO fields applied.',
			className: 'extra',
			steps: [ { key: 'a', label: 'Link', href: '/a' } ],
		} );
		const group = container.querySelector( '[role="group"]' );
		expect( group.getAttribute( 'aria-label' ) ).toBe( 'Next steps' );
		expect( group.className ).toBe( 'plume-next-steps extra' );
		expect(
			container.querySelector( '.plume-next-steps__message' ).textContent
		).toBe( 'SEO fields applied.' );
		expect( container.querySelector( '[role="status"]' ) ).toBeNull();
		expect( container.querySelector( '[aria-live]' ) ).toBeNull();
	} );

	it( 'renders nothing when no step survives and there is no message', () => {
		render( { steps: [ { key: 'a', label: 'Gone', href: '' } ] } );
		expect( container.innerHTML ).toBe( '' );
	} );

	it( 'renders a message alone when every step is dropped', () => {
		render( { message: 'Done.', steps: [] } );
		expect( container.textContent ).toBe( 'Done.' );
		expect( container.querySelector( '.plume-next-steps__actions' ) ).toBeNull();
	} );

	it( 'adds no inline styles', () => {
		render( {
			message: 'Done.',
			steps: [
				{ key: 'a', label: 'Link', href: '/a', newTab: true },
				{ key: 'b', label: 'Action', onClick: () => {} },
			],
		} );
		expect( container.querySelector( '[style]' ) ).toBeNull();
	} );
} );
