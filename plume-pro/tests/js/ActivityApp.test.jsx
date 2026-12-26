/**
 * Unit tests for the Activity screen and its Upcoming, Running now and History tabs.
 *
 * The tab panel is a local stand-in that renders the real component's roles and calls onSelect, so
 * these tests prove our wiring. Arrow keys and roving focus belong to the core component.
 *
 * @see plume-pro/src/inbox/ActivityApp.jsx
 * @see plume-pro/src/inbox/RunsTab.jsx
 * @see plume-pro/src/inbox/RunRow.jsx
 */
import React from 'react';
import { act } from 'react';
import { createRoot } from 'react-dom/client';
import apiFetch from '@wordpress/api-fetch';
import { setSettings } from '@wordpress/date';
import ActivityApp from '../../src/inbox/ActivityApp';
import { POLL_MS } from '../../src/inbox/useRuns';

const mockSpeak = jest.fn();
jest.mock( '@wordpress/a11y', () => ( { speak: ( ...a ) => mockSpeak( ...a ) } ), {
	virtual: true,
} );

jest.mock( '@wordpress/components', () => {
	const R = require( 'react' );
	return {
		Spinner: () => R.createElement( 'span', { className: 'spinner' } ),
		Button: ( {
			children,
			onClick,
			disabled,
			isBusy,
			href,
			'aria-label': ariaLabel,
		} ) =>
			R.createElement(
				href ? 'a' : 'button',
				{
					onClick,
					disabled,
					href,
					'aria-label': ariaLabel,
					'data-busy': isBusy ? 'true' : undefined,
				},
				children
			),
		// spokenMessage is ignored on purpose: the real Notice would announce by itself.
		Notice: ( { children, status } ) =>
			R.createElement( 'div', { role: 'alert', 'data-status': status }, children ),
		TabPanel: ( { children, tabs, initialTabName, onSelect } ) => {
			const [ name, setName ] = R.useState( initialTabName ?? tabs[ 0 ].name );
			const tab = tabs.find( ( t ) => t.name === name ) ?? tabs[ 0 ];
			return R.createElement(
				'div',
				null,
				R.createElement(
					'div',
					{ role: 'tablist' },
					tabs.map( ( t ) =>
						R.createElement(
							'button',
							{
								key: t.name,
								role: 'tab',
								'aria-selected': t.name === tab.name,
								onClick: () => {
									setName( t.name );
									onSelect?.( t.name );
								},
							},
							t.title
						)
					)
				),
				R.createElement( 'div', { role: 'tabpanel' }, children( tab ) )
			);
		},
	};
} );

jest.mock( '@wordpress/api-fetch' );

const run = ( id, extra = {} ) => ( {
	id,
	skill: 'weekly_briefing',
	label: 'Weekly briefing',
	ownerName: '',
	status: 'queued',
	triggerType: 'at',
	createdAt: '2026-12-16T08:00:00Z',
	startedAt: '',
	finishedAt: '',
	nextRunAt: '',
	due: false,
	steps: 0,
	spent: 0,
	budget: 20,
	summary: '',
	outcome: '',
	errors: [],
	links: [],
	moreLinks: 0,
	canStop: true,
	...extra,
} );

const proposal = ( id ) => ( {
	id,
	tool: 'plan_post',
	kind: 'new_post',
	summary: `Draft ${ id }`,
	status: 'waiting',
	createdAt: '2026-12-16T09:30:00Z',
	decidedAt: '',
	reason: '',
	run: { id: 1, skill: 'Weekly briefing', status: 'done', spent: 4, tainted: false },
	needsSingleReview: false,
	canApply: true,
	blockedReason: '',
	lastError: '',
	result: { postId: 0, editUrl: '', message: '' },
} );

describe( 'ActivityApp', () => {
	let container;
	let root;
	let pages;
	let waiting;
	let stopError;
	let scheduleAfter;
	let hidden;

	const mount = async ( search = '' ) => {
		window.history.replaceState( null, '', `/wp-admin/admin.php${ search }` );
		await act( async () => {
			root.render( <ActivityApp /> );
		} );
	};
	const click = async ( el ) => {
		await act( async () => {
			el.dispatchEvent( new MouseEvent( 'click', { bubbles: true } ) );
		} );
	};
	const tab = ( text ) =>
		[ ...container.querySelectorAll( '[role="tab"]' ) ].find( ( t ) =>
			t.textContent.startsWith( text )
		);
	const button = ( text ) =>
		[ ...container.querySelectorAll( 'button' ) ].find( ( b ) =>
			b.textContent.startsWith( text )
		);
	const runReads = ( view ) =>
		apiFetch.mock.calls.filter(
			( [ args ] ) =>
				! args.method && args.path.includes( `activity/runs?view=${ view }` )
		);

	beforeEach( () => {
		jest.useFakeTimers();
		mockSpeak.mockClear();
		waiting = [];
		stopError = null;
		scheduleAfter = null;
		hidden = false;
		Object.defineProperty( document, 'hidden', {
			configurable: true,
			get: () => hidden,
		} );
		pages = {
			upcoming: { items: [], total: 0, queueAvailable: true },
			running: { items: [], total: 0, queueAvailable: true },
			history: { items: [], total: 0, queueAvailable: true },
		};
		window.plumeData = { inbox: { bulkLimit: 10 }, activity: { retentionDays: 90 } };
		setSettings( { formats: { date: 'j F Y', time: 'H:i' } } );
		apiFetch.mockReset();
		apiFetch.mockImplementation( async ( { path, method } ) => {
			if ( 'POST' === method ) {
				if ( stopError ) {
					throw stopError;
				}
				if ( path.endsWith( '/activity/schedule' ) ) {
					return { schedule: scheduleAfter };
				}
				return { stopped: true, id: Number( path.split( '/' ).at( -2 ) ) };
			}
			if ( path.includes( '/inbox/proposals' ) ) {
				return { items: waiting, total: waiting.length, totalPages: 1 };
			}
			const view = /view=(\w+)/.exec( path )[ 1 ];
			return pages[ view ];
		} );
		container = document.createElement( 'div' );
		document.body.appendChild( container );
		root = createRoot( container );
	} );

	afterEach( () => {
		act( () => root.unmount() );
		document.body.removeChild( container );
		jest.useRealTimers();
		delete window.plumeData;
		delete document.hidden;
		setSettings( {} );
		window.history.replaceState( null, '', '/' );
	} );

	describe( 'tabs', () => {
		it( 'shows four tabs with roles, the review tab first', async () => {
			await mount();
			expect( container.querySelector( '[role="tablist"]' ) ).not.toBeNull();
			expect(
				[ ...container.querySelectorAll( '[role="tab"]' ) ].map(
					( t ) => t.textContent
				)
			).toEqual( [ 'Needs your review', 'Upcoming', 'Running now', 'History' ] );
			expect( tab( 'Needs your review' ).getAttribute( 'aria-selected' ) ).toBe( 'true' );
			expect( container.querySelector( '[role="tabpanel"]' ) ).not.toBeNull();
		} );

		it( 'shows the number waiting in the review tab name', async () => {
			waiting = [ proposal( 1 ), proposal( 2 ) ];
			await mount();
			expect( tab( 'Needs your review' ).textContent ).toBe(
				'Needs your review (2)'
			);
		} );

		it( 'switches panel when a tab is clicked', async () => {
			await mount();
			await click( tab( 'History' ) );
			expect( container.querySelector( 'h2' ).textContent ).toBe( 'History' );
			await click( tab( 'Needs your review' ) );
			expect( container.querySelector( 'h2' ).textContent ).toContain(
				'Needs your review'
			);
		} );

		it( 'opens the tab named in the address', async () => {
			await mount( '?page=plume-activity&tab=history' );
			expect( tab( 'History' ).getAttribute( 'aria-selected' ) ).toBe( 'true' );
			expect( container.textContent ).toContain( 'No finished work yet' );
		} );

		it( 'opens the review tab for an unknown tab name', async () => {
			await mount( '?tab=nonsense' );
			expect( tab( 'Needs your review' ).getAttribute( 'aria-selected' ) ).toBe( 'true' );
		} );

		it( 'asks for no runs until a run tab is opened', async () => {
			await mount();
			expect( apiFetch.mock.calls.some( ( [ a ] ) => a.path.includes( 'activity/runs' ) ) ).toBe( false );
		} );
	} );

	describe( 'Upcoming', () => {
		beforeEach( () => {
			setSettings( {
				formats: { date: 'j F Y', time: 'H:i' },
				timezone: { offset: -8 },
			} );
		} );

		it( 'shows the run time in the site zone and who it is for', async () => {
			pages.upcoming.items = [
				run( 1, { nextRunAt: '2026-12-21T09:00:00Z', ownerName: 'Sam Editor' } ),
			];
			pages.upcoming.total = 1;
			await mount( '?tab=upcoming' );
			expect( container.textContent ).toContain( 'Weekly briefing' );
			expect( container.textContent ).toContain(
				'Runs on Monday 21 December 2026 at 01:00'
			);
			expect( container.textContent ).toContain( 'For Sam Editor' );
			expect( container.querySelector( 'time' ).getAttribute( 'datetime' ) ).toBe(
				'2026-12-21T09:00:00Z'
			);
		} );

		it( 'says Due now for a run that is due, even when it has a time', async () => {
			pages.upcoming.items = [
				run( 1, { due: true, nextRunAt: '2026-12-16T08:00:00Z' } ),
				run( 2, { due: true } ),
			];
			pages.upcoming.total = 2;
			await mount( '?tab=upcoming' );
			expect( container.textContent.match( /Due now/g ) ).toHaveLength( 2 );
		} );

		it( 'says the time is not available when there is none', async () => {
			pages.upcoming.items = [ run( 1 ) ];
			pages.upcoming.total = 1;
			await mount( '?tab=upcoming' );
			expect( container.textContent ).toContain( 'Time not available' );
		} );

		it( 'shows no credit figure on an upcoming run, whatever its limit', async () => {
			pages.upcoming.items = [ run( 1, { budget: 20 } ), run( 2, { budget: 0 } ) ];
			pages.upcoming.total = 2;
			await mount( '?tab=upcoming' );
			expect( container.textContent ).not.toContain( 'Credit limit' );
			expect( container.textContent ).not.toMatch( /\d+ credits?/ );
		} );

		it( 'shows one notice when the queue is not available', async () => {
			pages.upcoming = { items: [ run( 1 ) ], total: 1, queueAvailable: false };
			await mount( '?tab=upcoming' );
			expect( container.textContent ).toContain(
				'The job queue is not available, so Plume cannot tell when these will run.'
			);
			expect( container.querySelectorAll( '[role="alert"]' ) ).toHaveLength( 1 );
		} );

		it( 'cancels a run: posts, removes the row, announces politely and moves focus to the heading', async () => {
			pages.upcoming.items = [ run( 1 ), run( 2, { label: 'Other' } ) ];
			pages.upcoming.total = 2;
			await mount( '?tab=upcoming' );
			const cancel = container.querySelector( 'button[aria-label="Cancel Weekly briefing"]' );
			expect( cancel.textContent ).toBe( 'Cancel' );
			await click( cancel );

			const post = apiFetch.mock.calls.find( ( [ a ] ) => 'POST' === a.method )[ 0 ];
			expect( post.path ).toBe( '/plume-pro/v1/activity/runs/1/stop' );
			expect( container.textContent ).not.toContain( 'Weekly briefing' );
			expect( container.textContent ).toContain( 'Other' );
			expect( container.textContent ).toContain( 'Cancelled.' );
			expect( mockSpeak ).toHaveBeenCalledWith( 'Cancelled.', 'polite' );
			expect( document.activeElement ).toBe( container.querySelector( 'h2' ) );
		} );

		it( 'offers no Cancel when the server says the person may not', async () => {
			pages.upcoming.items = [ run( 1, { canStop: false } ) ];
			pages.upcoming.total = 1;
			await mount( '?tab=upcoming' );
			expect( button( 'Cancel' ) ).toBeUndefined();
		} );

		it( 'shows an empty state', async () => {
			await mount( '?tab=upcoming' );
			expect( container.textContent ).toContain( 'Nothing is scheduled.' );
		} );

		it( 'loads more and appends', async () => {
			const first = Array.from( { length: 20 }, ( _, i ) => run( i + 1, { label: `Run ${ i + 1 }` } ) );
			pages.upcoming = { items: first, total: 21, queueAvailable: true };
			await mount( '?tab=upcoming' );
			pages.upcoming = { items: [ run( 21, { label: 'Run 21' } ) ], total: 21, queueAvailable: true };
			await click( button( 'Load more' ) );
			expect( container.textContent ).toContain( 'Run 21' );
			expect( container.querySelectorAll( 'li.plume-activity__row' ) ).toHaveLength( 21 );
			expect( button( 'Load more' ) ).toBeUndefined();
		} );
	} );

	describe( 'the weekly plan on Upcoming', () => {
		const plan = ( extra = {} ) => ( {
			label: 'Plan my week',
			state: 'on',
			nextRunAt: '2030-12-21T09:00:00Z',
			skipped: false,
			running: false,
			notice: '',
			planChoices: [ 'overnight', 'now' ],
			canResume: false,
			editUrl: 'https://example.test/wp-admin/admin.php?page=plume-plan-week',
			...extra,
		} );
		const withPlan = ( schedule ) => {
			pages.upcoming = { items: [], total: 0, queueAvailable: true, schedule };
		};
		const sent = () =>
			apiFetch.mock.calls.filter( ( [ a ] ) => 'POST' === a.method ).map( ( [ a ] ) => a );
		const labels = () =>
			[ ...container.querySelectorAll( '.plume-activity__row--schedule .plume-activity__actions > *' ) ].map(
				( b ) => b.textContent
			);

		it( 'shows when it runs next and the buttons of a plan that is on, in place of the empty text', async () => {
			withPlan( plan() );
			await mount( '?tab=upcoming' );
			expect( container.textContent ).toContain( 'Runs on Saturday 21 December 2030' );
			expect( labels() ).toEqual( [ 'Plan overnight', 'Plan now', 'Skip next', 'Pause', 'Edit schedule' ] );
			expect( container.textContent ).not.toContain( 'Nothing is scheduled.' );
		} );

		it( 'sends the button, shows the plan as the server now has it and says so', async () => {
			withPlan( plan() );
			await mount( '?tab=upcoming' );
			scheduleAfter = plan( { skipped: true, nextRunAt: '2030-12-28T09:00:00Z' } );
			await click( button( 'Skip next' ) );

			expect( sent() ).toEqual( [
				{ path: '/plume-pro/v1/activity/schedule', method: 'POST', data: { action: 'skip' } },
			] );
			expect( container.textContent ).toContain( 'Runs on Saturday 28 December 2030' );
			expect( button( 'Undo skip' ) ).not.toBeUndefined();
			expect( mockSpeak ).toHaveBeenCalledWith( 'Skipped.', 'polite' );
		} );

		it( 'offers Resume only when the server says so, and shows why the plan is paused', async () => {
			withPlan( plan( { state: 'paused', nextRunAt: '', planChoices: [], canResume: true, notice: 'Planning is paused.' } ) );
			await mount( '?tab=upcoming' );
			expect( labels() ).toEqual( [ 'Resume', 'Edit schedule' ] );
			expect( container.textContent ).toContain( 'Paused' );
			expect( container.textContent ).toContain( 'Planning is paused.' );
			expect( container.textContent ).not.toContain( 'Runs on' );
		} );

		it( 'shows the server message and reads the plan again when a button no longer fits', async () => {
			withPlan( plan() );
			await mount( '?tab=upcoming' );
			stopError = { code: 'plan_week_changed', message: 'The weekly plan has changed.' };
			await click( button( 'Pause' ) );

			expect( container.textContent ).toContain( 'The weekly plan has changed.' );
			expect( runReads( 'upcoming' ) ).toHaveLength( 2 );
		} );
	} );

	describe( 'Running now', () => {
		const running = ( id, extra = {} ) =>
			run( id, {
				status: 'running',
				triggerType: 'now',
				startedAt: '2026-12-16T09:00:00Z',
				steps: 2,
				spent: 7,
				...extra,
			} );

		it( 'shows when it started, the step and the credits', async () => {
			pages.running = { items: [ running( 1 ) ], total: 1, queueAvailable: true };
			await mount( '?tab=running' );
			expect( container.textContent ).toContain( 'Started 16 December 2026 at 09:00' );
			expect( container.textContent ).toContain( 'Step 3' );
			expect( container.textContent ).toContain( "Used Plume's background allowance" );
			expect( container.textContent ).not.toContain( '7 of 20' );
			expect( container.querySelector( 'button[aria-label="Stop Weekly briefing"]' ) ).not.toBeNull();
		} );

		it( 'says what a queued run is waiting for', async () => {
			pages.running = {
				items: [
					running( 1, { status: 'queued', steps: 2, label: 'Between' } ),
					running( 2, { status: 'queued', steps: 0, startedAt: '', spent: 0, label: 'Fresh' } ),
				],
				total: 2,
				queueAvailable: true,
			};
			await mount( '?tab=running' );
			expect( container.textContent ).toContain( 'Waiting for step 3' );
			expect( container.textContent ).toContain( 'Waiting to start' );
		} );

		it( 'says a run that waits for results is waiting for them, in place of its step, and shows no figure', async () => {
			pages.running = {
				items: [
					running( 1, { status: 'queued', steps: 1, waiting: true, spent: 0, label: 'Waits' } ),
					running( 2, { status: 'queued', steps: 2, waiting: false, spent: 0, label: 'Between' } ),
				],
				total: 2,
				queueAvailable: true,
			};
			await mount( '?tab=running' );
			const [ first, second ] = container.querySelectorAll( '.plume-activity__row' );
			expect( first.textContent ).toContain(
				'Waiting for results, usually under an hour and at most about a day'
			);
			expect( first.textContent ).not.toContain( 'Waiting for step' );
			expect( first.textContent ).not.toMatch( /\d+ credits?/ );
			expect( second.textContent ).toContain( 'Waiting for step 3' );
			expect( second.textContent ).not.toContain( 'Waiting for results' );
		} );

		it( 'shows what a run with no credit limit has used', async () => {
			pages.running = { items: [ running( 1, { budget: 0, spent: 0 } ) ], total: 1, queueAvailable: true };
			await mount( '?tab=running' );
			expect( container.textContent ).toContain( 'No credits used' );
		} );

		it( 'polls every 15 seconds and never announces', async () => {
			pages.running = { items: [ running( 1 ) ], total: 1, queueAvailable: true };
			await mount( '?tab=running' );
			expect( runReads( 'running' ) ).toHaveLength( 1 );
			await act( async () => {
				jest.advanceTimersByTime( POLL_MS );
			} );
			expect( runReads( 'running' ) ).toHaveLength( 2 );
			expect( mockSpeak ).not.toHaveBeenCalled();
		} );

		it( 'keeps the rows, warns quietly and does not announce when a refresh fails', async () => {
			pages.running = { items: [ running( 1 ) ], total: 1, queueAvailable: true };
			await mount( '?tab=running' );
			apiFetch.mockImplementation( async () => {
				throw new Error( 'offline' );
			} );
			await act( async () => {
				jest.advanceTimersByTime( POLL_MS );
			} );
			expect( container.textContent ).toContain( 'Could not refresh. Showing the last result.' );
			expect( container.textContent ).toContain( 'Weekly briefing' );
			expect( mockSpeak ).not.toHaveBeenCalled();
		} );

		it( 'stops polling for good once the tab is left', async () => {
			pages.running = { items: [ running( 1 ) ], total: 1, queueAvailable: true };
			await mount( '?tab=running' );
			await click( tab( 'History' ) );
			const before = apiFetch.mock.calls.length;
			await act( async () => {
				jest.advanceTimersByTime( POLL_MS * 4 );
			} );
			expect( runReads( 'running' ) ).toHaveLength( 1 );
			expect( apiFetch.mock.calls.length ).toBe( before );
		} );

		it( 'stops: shows Stopping, disabled, then removes the row and says a step may finish', async () => {
			pages.running = { items: [ running( 1 ) ], total: 1, queueAvailable: true };
			await mount( '?tab=running' );
			let release;
			apiFetch.mockImplementation(
				( { method } ) =>
					'POST' === method
						? new Promise( ( resolve ) => {
								release = () => resolve( { stopped: true } );
						  } )
						: Promise.resolve( pages.running )
			);
			await click( button( 'Stop' ) );
			const busy = button( 'Stopping…' );
			expect( busy.disabled ).toBe( true );
			expect( busy.getAttribute( 'data-busy' ) ).toBe( 'true' );
			await act( async () => release() );
			expect( container.textContent ).not.toContain( 'Step 3' );
			expect( container.textContent ).toContain(
				'Stopped. A step already in progress may still finish.'
			);
			expect( mockSpeak ).toHaveBeenCalledWith(
				'Stopped. A step already in progress may still finish.',
				'polite'
			);
		} );

		it( 'sends one request for a double click', async () => {
			pages.running = { items: [ running( 1 ) ], total: 1, queueAvailable: true };
			await mount( '?tab=running' );
			apiFetch.mockImplementation(
				( { method } ) =>
					'POST' === method ? new Promise( () => {} ) : Promise.resolve( pages.running )
			);
			const stop = button( 'Stop' );
			await click( stop );
			await click( stop );
			expect( apiFetch.mock.calls.filter( ( [ a ] ) => 'POST' === a.method ) ).toHaveLength( 1 );
		} );

		it( 'reloads and says so on a 409', async () => {
			pages.running = { items: [ running( 1 ) ], total: 1, queueAvailable: true };
			await mount( '?tab=running' );
			stopError = { code: 'plume_run_ended', message: 'This run has already finished.', data: { status: 409 } };
			pages.running = { items: [], total: 0, queueAvailable: true };
			await click( button( 'Stop' ) );
			expect( container.textContent ).toContain( 'This run has already finished.' );
			expect( container.textContent ).not.toContain( 'Step 3' );
			expect( mockSpeak ).toHaveBeenCalledWith( 'This run has already finished.', 'assertive' );
		} );

		it.each( [
			[ 'a 404', { code: 'plume_run_not_found', message: 'That run does not exist.' } ],
			[ 'a 500', { code: 'internal_server_error', message: 'Server error.' } ],
		] )( 'keeps the row and shows the message on %s', async ( _label, error ) => {
			pages.running = { items: [ running( 1 ) ], total: 1, queueAvailable: true };
			await mount( '?tab=running' );
			stopError = error;
			await click( button( 'Stop' ) );
			expect( container.textContent ).toContain( error.message );
			expect( container.textContent ).toContain( 'Step 3' );
			expect( button( 'Stop' ).disabled ).toBe( false );
		} );

		it( 'falls back to a general message when the error has none', async () => {
			pages.running = { items: [ running( 1 ) ], total: 1, queueAvailable: true };
			await mount( '?tab=running' );
			stopError = {};
			await click( button( 'Stop' ) );
			expect( container.textContent ).toContain( 'Could not stop that run.' );
		} );

		it( 'shows how many are listed when there are more than a page', async () => {
			pages.running = {
				items: Array.from( { length: 20 }, ( _, i ) => running( i + 1 ) ),
				total: 25,
				queueAvailable: true,
			};
			await mount( '?tab=running' );
			expect( container.textContent ).toContain( 'Showing 20 of 25 runs.' );
			expect( button( 'Load more' ) ).toBeUndefined();
		} );

		it( 'shows an empty state', async () => {
			await mount( '?tab=running' );
			expect( container.textContent ).toContain( 'Nothing is running right now.' );
		} );
	} );

	describe( 'History', () => {
		const finished = ( id, extra = {} ) =>
			run( id, {
				status: 'done',
				triggerType: 'schedule',
				startedAt: '2026-12-16T09:00:00Z',
				finishedAt: '2026-12-16T09:05:00Z',
				steps: 4,
				spent: 7,
				canStop: false,
				...extra,
			} );

		it( 'shows the outcome, the summary, the time and the credits used', async () => {
			pages.history = {
				items: [
					finished( 1, {
						summary: 'Reviewed the site and left 3 suggestions.',
						outcome: 'Proposed 3 changes: 2 approved and 1 rejected.',
					} ),
				],
				total: 1,
				queueAvailable: true,
			};
			await mount( '?tab=history' );
			expect( container.textContent ).toContain( 'Finished 16 December 2026 at 09:05' );
			expect( container.textContent ).toContain( 'Reviewed the site and left 3 suggestions.' );
			expect( container.textContent ).toContain( 'Proposed 3 changes: 2 approved and 1 rejected.' );
			expect( container.textContent ).toContain( "Used Plume's background allowance" );
			expect( container.textContent ).not.toContain( '7 credits' );
			expect( container.querySelector( '.plume-badge--complete' ).textContent ).toBe( 'Finished' );
			expect( button( 'Stop' ) ).toBeUndefined();
			expect( button( 'Cancel' ) ).toBeUndefined();
		} );

		it( 'shows a muted badge and the error message with its next step', async () => {
			pages.history = {
				items: [
					finished( 1, {
						status: 'stopped',
						spent: 0,
						errors: [
							{
								code: 'budget_reached',
								message: 'It used up its credit limit and stopped.',
								next: 'Anything it prepared is under Needs your review.',
							},
						],
					} ),
				],
				total: 1,
				queueAvailable: true,
			};
			await mount( '?tab=history' );
			expect( container.querySelector( '.plume-badge--muted' ).textContent ).toBe( 'Reached its limit' );
			expect( container.textContent ).toContain(
				'It used up its credit limit and stopped. Anything it prepared is under Needs your review.'
			);
			expect( container.textContent ).toContain( 'No credits used' );
			// The raw code is never printed.
			expect( container.textContent ).not.toContain( 'budget_reached' );
		} );

		it( 'offers Undo only on a change the server says can be undone, sends it and says where the post went', async () => {
			pages.history = {
				items: [
					finished( 1, {
						links: [
							{ proposalId: 5, summary: 'Draft: Spring menu', url: '', canUndo: true },
							{ proposalId: 6, summary: 'Draft: Old', url: '', canUndo: false },
						],
					} ),
				],
				total: 1,
				queueAvailable: true,
			};
			await mount( '?tab=history' );
			const undos = container.querySelectorAll( 'button[aria-label^="Undo"]' );
			expect( undos ).toHaveLength( 1 );
			expect( undos[ 0 ].getAttribute( 'aria-label' ) ).toBe( 'Undo: Draft: Spring menu' );
			await click( undos[ 0 ] );

			expect(
				apiFetch.mock.calls.filter( ( [ a ] ) => 'POST' === a.method ).map( ( [ a ] ) => a.path )
			).toEqual( [ '/plume-pro/v1/inbox/proposals/5/undo' ] );
			expect( container.textContent ).toContain( 'Undone. The post is in the Trash' );
			expect( runReads( 'history' ) ).toHaveLength( 2 );
		} );

		it( 'links to a post only when the server sent a URL, and says how many more there are', async () => {
			pages.history = {
				items: [
					finished( 1, {
						links: [
							{ proposalId: 5, summary: 'Draft: Spring menu', url: 'https://example.test/wp-admin/post.php?post=9&action=edit' },
							{ proposalId: 6, summary: 'Draft: Gone', url: '' },
							{ proposalId: 7, summary: 'Draft: Unsafe', url: 'javascript:alert(1)' },
						],
						moreLinks: 3,
					} ),
				],
				total: 1,
				queueAvailable: true,
			};
			await mount( '?tab=history' );
			const links = [ ...container.querySelectorAll( '.plume-activity__applied a' ) ];
			expect( links ).toHaveLength( 1 );
			expect( links[ 0 ].getAttribute( 'href' ) ).toBe(
				'https://example.test/wp-admin/post.php?post=9&action=edit'
			);
			expect( links[ 0 ].getAttribute( 'aria-label' ) ).toBe( 'Open the post: Draft: Spring menu' );
			expect( container.textContent ).toContain( 'Applied changes' );
			expect( container.textContent ).toContain( 'Draft: Gone' );
			expect( container.textContent ).toContain( 'and 3 more' );
		} );

		it( 'shows text from a run as text, never as markup', async () => {
			pages.history = {
				items: [
					finished( 1, {
						summary: '<b>x</b> <img src="x" onerror="alert(1)">',
						label: '<script>alert(1)</script>',
					} ),
				],
				total: 1,
				queueAvailable: true,
			};
			await mount( '?tab=history' );
			expect( container.textContent ).toContain( '<b>x</b>' );
			expect( container.querySelector( 'b' ) ).toBeNull();
			expect( container.querySelector( 'img' ) ).toBeNull();
			expect( container.querySelector( 'script' ) ).toBeNull();
		} );

		it( 'says how long finished runs are kept, singular and plural', async () => {
			await mount( '?tab=history' );
			expect( container.textContent ).toContain( 'Finished runs are kept for about 90 days.' );

			act( () => root.unmount() );
			root = createRoot( container );
			window.plumeData.activity.retentionDays = 1;
			await mount( '?tab=history' );
			expect( container.textContent ).toContain( 'Finished runs are kept for about 1 day.' );
		} );

		it( 'shows an empty state', async () => {
			await mount( '?tab=history' );
			expect( container.textContent ).toContain( 'No finished work yet.' );
		} );

		it( 'shows an error with Try again, then the rows', async () => {
			apiFetch.mockImplementation( async ( { path } ) => {
				if ( path.includes( '/inbox/' ) ) {
					return { items: [], total: 0, totalPages: 1 };
				}
				throw { message: 'The server is down.' };
			} );
			await mount( '?tab=history' );
			expect( container.textContent ).toContain( 'The server is down.' );
			apiFetch.mockImplementation( async ( { path } ) =>
				path.includes( '/inbox/' )
					? { items: [], total: 0, totalPages: 1 }
					: { items: [ finished( 1 ) ], total: 1, queueAvailable: true }
			);
			await click( button( 'Try again' ) );
			expect( container.textContent ).toContain( 'Weekly briefing' );
			expect( container.textContent ).not.toContain( 'The server is down.' );
		} );

		it( 'shows a loading state while the first page is read', async () => {
			apiFetch.mockImplementation( ( { path } ) =>
				path.includes( '/inbox/' )
					? Promise.resolve( { items: [], total: 0, totalPages: 1 } )
					: new Promise( () => {} )
			);
			await mount( '?tab=history' );
			expect( container.querySelector( '.spinner' ) ).not.toBeNull();
			expect( container.textContent ).toContain( 'Loading' );
		} );

		it( 'names an administrator\'s view of another person\'s run', async () => {
			pages.history = { items: [ finished( 1, { ownerName: 'Sam Editor' } ) ], total: 1, queueAvailable: true };
			await mount( '?tab=history' );
			expect( container.textContent ).toContain( 'For Sam Editor' );
		} );
	} );
} );
