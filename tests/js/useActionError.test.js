/**
 * Unit tests for the useActionError hook: routing between the out-of-credits
 * notice and the plain error message.
 *
 * @see src/shared/useActionError.js
 */
import React from 'react';
import { act } from 'react';
import { createRoot } from 'react-dom/client';
import { useActionError } from '../../src/shared/useActionError';

const creditsError = { code: 'rate_limit_exceeded' };
const plainError = { message: 'Server error' };

describe( 'useActionError', () => {
	let container;
	let root;
	let hook;

	function Probe() {
		hook = useActionError();
		return null;
	}

	beforeEach( () => {
		container = document.createElement( 'div' );
		document.body.appendChild( container );
		root = createRoot( container );
		act( () => {
			root.render( <Probe /> );
		} );
	} );

	afterEach( () => {
		act( () => {
			root.unmount();
		} );
		container.remove();
	} );

	it( 'starts with no error and credits not exhausted', () => {
		expect( hook.error ).toBeNull();
		expect( hook.outOfCredits ).toBe( false );
	} );

	it( 'sets outOfCredits for a credits error, leaves error null', () => {
		act( () => {
			hook.handle( creditsError, 'Fallback.' );
		} );
		expect( hook.outOfCredits ).toBe( true );
		expect( hook.error ).toBeNull();
	} );

	it( 'sets error for a plain error, leaves outOfCredits false', () => {
		act( () => {
			hook.handle( plainError, 'Fallback.' );
		} );
		expect( hook.error ).toBe( 'Server error' );
		expect( hook.outOfCredits ).toBe( false );
	} );

	it( 'uses the fallback when the error carries no message', () => {
		act( () => {
			hook.handle( {}, 'Fallback message.' );
		} );
		expect( hook.error ).toBe( 'Fallback message.' );
	} );

	it( 'clear resets both states after a credits error', () => {
		act( () => {
			hook.handle( creditsError, '' );
		} );
		act( () => {
			hook.clear();
		} );
		expect( hook.outOfCredits ).toBe( false );
		expect( hook.error ).toBeNull();
	} );

	it( 'clear resets both states after a plain error', () => {
		act( () => {
			hook.handle( plainError, '' );
		} );
		act( () => {
			hook.clear();
		} );
		expect( hook.error ).toBeNull();
		expect( hook.outOfCredits ).toBe( false );
	} );

	it( 'setError changes only error, leaves outOfCredits false', () => {
		act( () => {
			hook.setError( 'custom message' );
		} );
		expect( hook.error ).toBe( 'custom message' );
		expect( hook.outOfCredits ).toBe( false );
	} );
} );
