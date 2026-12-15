/**
 * Unit tests for the usePostMoves hook.
 *
 * @see src/calendar/usePostMoves.js
 */
import React from 'react';
import { act } from 'react';
import { createRoot } from 'react-dom/client';
import apiFetch from '@wordpress/api-fetch';
import { setSettings } from '@wordpress/date';
import { usePostMoves } from '../../src/calendar/usePostMoves';

jest.mock( '@wordpress/api-fetch' );

const LEAD = 5;
// Sunday 15 March 2026, 12:00 UTC.
const NOW = Date.UTC( 2026, 2, 15, 12 );

const future = {
	id: 1,
	status: 'future',
	date: '2026-03-20T10:30:00',
	modified: '2026-03-01T08:00:00',
};
const draft = {
	id: 2,
	status: 'draft',
	date: '2026-03-18T09:00:00',
	modified: '2026-03-01T08:00:00',
};

/**
 * Mount the hook and return a ref to its latest return value.
 * Updates are synchronous inside act().
 */
function mountHook( container, root, options ) {
	let captured;
	function HookCapture() {
		captured = usePostMoves( options );
		return null;
	}
	// captured is populated synchronously on render.
	act( () => root.render( React.createElement( HookCapture ) ) );
	// Return a getter so callers always see the latest render.
	return () => captured;
}

describe( 'usePostMoves', () => {
	let container;
	let root;
	let applyUpdate;

	const hook = () => null; // placeholder, replaced per test

	beforeEach( () => {
		jest.spyOn( Date, 'now' ).mockReturnValue( NOW );
		applyUpdate = jest.fn();
		apiFetch.mockReset();
		container = document.createElement( 'div' );
		document.body.appendChild( container );
		root = createRoot( container );
	} );

	afterEach( () => {
		act( () => root.unmount() );
		document.body.removeChild( container );
		setSettings( {} );
		jest.restoreAllMocks();
	} );

	it( 'starts idle with no result or error', () => {
		const get = mountHook( container, root, {
			minLeadMinutes: LEAD,
			applyUpdate,
		} );
		expect( get().busy ).toBe( false );
		expect( get().result ).toBeNull();
		expect( get().error ).toBeNull();
	} );

	it( 'runs a reschedule, sets busy while running and clears it on success', async () => {
		const saved = { ...future, date: '2026-03-25T10:30:00', modified: 'm2' };
		apiFetch.mockResolvedValue( saved );
		const get = mountHook( container, root, {
			minLeadMinutes: LEAD,
			applyUpdate,
		} );

		let runPromise;
		await act( async () => {
			runPromise = get().run( future, 'reschedule', '2026-03-25T10:30:00' );
		} );
		await act( async () => {
			await runPromise;
		} );

		expect( get().busy ).toBe( false );
		expect( applyUpdate ).toHaveBeenCalledWith( saved );
		expect( get().result ).toMatchObject( { action: 'reschedule', post: saved } );
		expect( get().result.record ).not.toBeNull();
	} );

	it( 'throws a user-facing error when the schedule time is not far enough ahead', async () => {
		const get = mountHook( container, root, {
			minLeadMinutes: LEAD,
			applyUpdate,
		} );

		// 12:03 is only 3 minutes ahead, less than LEAD=5.
		await act( async () => {
			await get().run( future, 'reschedule', '2026-03-15T12:03:00' );
		} );

		expect( apiFetch ).not.toHaveBeenCalled();
		expect( get().error?.message ).toMatch( /few minutes/i );
		expect( get().busy ).toBe( false );
	} );

	it( 'applies the NEEDS_LEAD check to schedule as well', async () => {
		const get = mountHook( container, root, {
			minLeadMinutes: LEAD,
			applyUpdate,
		} );

		await act( async () => {
			await get().run( draft, 'schedule', '2026-03-15T12:03:00' );
		} );

		expect( apiFetch ).not.toHaveBeenCalled();
		expect( get().error?.message ).toMatch( /few minutes/i );
	} );

	it( 'does not apply the NEEDS_LEAD check to saveDate or toDraft', async () => {
		apiFetch.mockResolvedValue( { ...draft, modified: 'm2' } );
		const get = mountHook( container, root, {
			minLeadMinutes: LEAD,
			applyUpdate,
		} );

		await act( async () => {
			await get().run( draft, 'saveDate', '2026-03-15T12:03:00' );
		} );

		expect( apiFetch ).toHaveBeenCalledTimes( 1 );
		expect( get().error ).toBeNull();
	} );

	it( 'ignores a second run() call while one is already in progress', async () => {
		let resolveFirst;
		apiFetch.mockReturnValueOnce(
			new Promise( ( r ) => ( resolveFirst = r ) )
		);
		apiFetch.mockResolvedValue( { ...future, modified: 'm3' } );
		const get = mountHook( container, root, {
			minLeadMinutes: LEAD,
			applyUpdate,
		} );

		await act( async () => {
			get().run( future, 'reschedule', '2026-03-25T10:30:00' );
		} );
		// Second call while first is still pending — should be silently ignored.
		await act( async () => {
			await get().run( future, 'reschedule', '2026-03-26T10:30:00' );
		} );

		expect( apiFetch ).toHaveBeenCalledTimes( 1 );

		// Resolve the first request so the hook can settle.
		await act( async () => {
			resolveFirst( { ...future, date: '2026-03-25T10:30:00', modified: 'm2' } );
		} );
	} );

	it( 'stores an undo record for all actions except publishNow', async () => {
		apiFetch.mockResolvedValue( { ...future, date: '2026-03-25T10:30:00', modified: 'm2' } );
		const get = mountHook( container, root, {
			minLeadMinutes: LEAD,
			applyUpdate,
		} );

		await act( async () => {
			await get().run( future, 'reschedule', '2026-03-25T10:30:00' );
		} );
		expect( get().result.record ).not.toBeNull();

		apiFetch.mockResolvedValue( { ...future, status: 'publish', modified: 'm3' } );
		await act( async () => {
			await get().run( future, 'publishNow', '' );
		} );
		expect( get().result.record ).toBeNull();
	} );

	it( 'puts a network error into error state and clears busy', async () => {
		apiFetch.mockRejectedValue( { message: 'Server Error' } );
		const get = mountHook( container, root, {
			minLeadMinutes: LEAD,
			applyUpdate,
		} );

		await act( async () => {
			await get().run( future, 'reschedule', '2026-03-25T10:30:00' );
		} );

		expect( get().error ).toMatchObject( { message: 'Server Error' } );
		expect( get().busy ).toBe( false );
		expect( get().result ).toBeNull();
	} );

	it( 'clearError resets the error state', async () => {
		apiFetch.mockRejectedValue( { message: 'Oops' } );
		const get = mountHook( container, root, {
			minLeadMinutes: LEAD,
			applyUpdate,
		} );

		await act( async () => {
			await get().run( future, 'reschedule', '2026-03-25T10:30:00' );
		} );
		expect( get().error ).not.toBeNull();

		await act( async () => get().clearError() );
		expect( get().error ).toBeNull();
	} );

	it( 'clearResult resets the result state', async () => {
		apiFetch.mockResolvedValue( { ...future, modified: 'm2' } );
		const get = mountHook( container, root, {
			minLeadMinutes: LEAD,
			applyUpdate,
		} );

		await act( async () => {
			await get().run( future, 'reschedule', '2026-03-25T10:30:00' );
		} );
		expect( get().result ).not.toBeNull();

		await act( async () => get().clearResult() );
		expect( get().result ).toBeNull();
	} );

	describe( 'undo', () => {
		it( 'calls the API with the undo patch and updates the post', async () => {
			const movedPost = { ...future, date: '2026-03-25T10:30:00', modified: 'm2' };
			const restoredPost = { ...future, modified: 'm3' };
			apiFetch
				.mockResolvedValueOnce( movedPost )
				.mockResolvedValueOnce( restoredPost );

			const get = mountHook( container, root, {
				minLeadMinutes: LEAD,
				applyUpdate,
			} );

			await act( async () => {
				await get().run( future, 'reschedule', '2026-03-25T10:30:00' );
			} );
			applyUpdate.mockClear();

			await act( async () => {
				await get().undo();
			} );

			expect( applyUpdate ).toHaveBeenCalledWith( restoredPost );
			expect( get().result ).toMatchObject( { action: 'undo', record: null } );
		} );

		it( 'does nothing when there is no result to undo', async () => {
			const get = mountHook( container, root, {
				minLeadMinutes: LEAD,
				applyUpdate,
			} );

			await act( async () => {
				await get().undo();
			} );

			expect( apiFetch ).not.toHaveBeenCalled();
		} );

		it( 'sets result to null and throws when the undo time has passed', async () => {
			// Move the post to a time that is now in the past.
			const movedPost = {
				...future,
				date: '2026-03-25T10:30:00',
				modified: 'm2',
			};
			apiFetch.mockResolvedValueOnce( movedPost );
			const get = mountHook( container, root, {
				minLeadMinutes: LEAD,
				applyUpdate,
			} );

			// Schedule back to a time that has already passed: 11:50 today.
			await act( async () => {
				await get().run(
					{ ...future, date: '2026-03-15T11:50:00' },
					'reschedule',
					'2026-03-25T10:30:00'
				);
			} );
			// At this point result.record.date is '2026-03-15T11:50:00', which is past.
			apiFetch.mockClear();

			await act( async () => {
				await get().undo();
			} );

			expect( apiFetch ).not.toHaveBeenCalled();
			expect( get().result ).toBeNull();
			expect( get().error?.message ).toMatch( /passed/i );
		} );
	} );
} );
