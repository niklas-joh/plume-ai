/**
 * Putting a worked-out change into the open page: what it keeps, what it
 * refuses, and what the store remembers.
 *
 * @see src/editor/page/applyChange.js
 * @see src/editor/page/store.js
 */
import apiFetch from '@wordpress/api-fetch';
import {
	applySections,
	pageRoot,
	readSections,
} from '../../src/editor/page/applyChange';
import { actions, reducer } from '../../src/editor/page/store';

// A block is its own markup here; `bad` marks one the editor cannot read.
const block = ( id, words, inner = [] ) => ( {
	clientId: id,
	words,
	isValid: true,
	innerBlocks: inner,
} );
const serialize = ( blocks ) => blocks.map( ( b ) => b.words ).join( '' );
const parse = ( markup ) => [
	{ ...block( `new-${ markup }`, markup ), isValid: 'bad' !== markup },
];

jest.mock(
	'@wordpress/blocks',
	() => ( {
		serialize: ( blocks ) => blocks.map( ( b ) => b.words ).join( '' ),
		// A bar parts the blocks of a whole body.
		parse: ( markup ) =>
			markup.split( '|' ).map( ( words ) => ( {
				clientId: `new-${ words }`,
				words,
				isValid: 'bad' !== words,
				innerBlocks: [],
			} ) ),
	} ),
	{ virtual: true }
);
jest.mock(
	'@wordpress/data',
	() => ( { createReduxStore: jest.fn(), register: jest.fn() } ),
	{ virtual: true }
);

const PAGE = () => [
	block( 'a', 'Welcome' ),
	block( 'b', 'Hours' ),
	block( 'c', 'Contact' ),
];
const tools = { parse, serialize };

describe( 'applySections', () => {
	const sent = () => readSections( PAGE(), serialize );

	it( 'keeps untouched sections as they are, typing and all', () => {
		const now = PAGE();
		now[ 0 ].words = 'Welcome, typed since';

		const { blocks } = applySections(
			sent(),
			now,
			[
				{ from: 2, markup: null },
				{ from: 0, markup: null },
				{ from: 1, markup: 'Hours 9 to 5' },
			],
			tools
		);

		expect( blocks[ 0 ] ).toBe( now[ 2 ] );
		expect( blocks[ 1 ] ).toBe( now[ 0 ] );
		expect( blocks[ 2 ].words ).toBe( 'Hours 9 to 5' );
	} );

	it.each( [
		[
			'a section it would replace was edited',
			( now ) => {
				now[ 1 ].words = 'Hours, typed since';
			},
			[
				{ from: 0, markup: null },
				{ from: 1, markup: 'Hours 9 to 5' },
				{ from: 2, markup: null },
			],
			'touched',
		],
		[
			'a section it would remove was edited',
			( now ) => {
				now[ 2 ].words = 'Contact, typed since';
			},
			[
				{ from: 0, markup: null },
				{ from: 1, markup: null },
			],
			'touched',
		],
		[
			'a section was added since',
			( now ) => now.push( block( 'd', 'More' ) ),
			[ { from: 0, markup: null } ],
			'moved',
		],
		[
			'the editor cannot read the new markup',
			() => {},
			[ { from: 0, markup: 'bad' } ],
			'invalid',
		],
	] )( 'changes nothing when %s', ( _, edit, reply, problem ) => {
		const before = sent();
		const now = PAGE();
		edit( now );

		expect( applySections( before, now, reply, tools ) ).toEqual( {
			problem,
		} );
	} );

	it( 'puts a new section where the reply has it', () => {
		const now = PAGE();

		const { blocks } = applySections(
			sent(),
			now,
			[
				{ from: 0, markup: null },
				{ from: null, markup: 'Prices' },
				{ from: 1, markup: null },
				{ from: 2, markup: null },
			],
			tools
		);

		expect( serialize( blocks ) ).toBe( 'WelcomePricesHoursContact' );
		expect( blocks[ 2 ] ).toBe( now[ 1 ] );
	} );

	it( 'swaps a section, unless it was edited meanwhile', () => {
		const reply = [
			{ from: 0, markup: null },
			{ from: null, markup: 'Opening times' },
			{ from: 2, markup: null },
		];
		const before = sent();
		const now = PAGE();

		expect(
			serialize( applySections( before, now, reply, tools ).blocks )
		).toBe( 'WelcomeOpening timesContact' );

		now[ 1 ].words = 'Hours, typed since';
		expect( applySections( before, now, reply, tools ) ).toEqual( {
			problem: 'touched',
		} );
	} );

	it( 'locks only the sections holding a block the editor could not read', () => {
		const page = PAGE();
		page[ 1 ].innerBlocks = [ { ...block( 'x', 'old' ), isValid: false } ];
		// A block added in this session says nothing about being valid.
		delete page[ 2 ].isValid;

		expect( readSections( page, serialize ).locked ).toEqual( [ 1 ] );
	} );

	it( 'works inside the post content block, but not the one in a query loop', () => {
		const editor = ( inQuery ) => ( {
			getBlocksByName: () => [ 'listed', 'page' ],
			getBlockParentsByBlockName: ( id ) =>
				id === 'listed' || inQuery ? [ 'query' ] : [],
		} );
		expect( pageRoot( editor( false ) ) ).toBe( 'page' );
		expect( pageRoot( editor( true ) ) ).toBe( '' );
	} );
} );

describe( 'the change store', () => {
	const REPLY = {
		answer: 'Changed the hours.',
		changes: [ { op: 'text' } ],
		sections: [
			{ from: 0, markup: null },
			{ from: 1, markup: 'Hours 9 to 5' },
			{ from: 2, markup: null },
		],
		addresses: { added: [], removed: [] },
		credits: 3,
		credit_status: { remaining: 5 },
	};
	let state;
	let page;
	let postId;
	let replaced;
	let dirty;

	const dispatch = ( action ) => {
		state = reducer( state, action );
	};
	const registry = {
		select: ( name ) =>
			'core/editor' === name
				? {
						getCurrentPostId: () => postId,
						getEditedPostAttribute: () => 'Visit',
						getEditedPostContent: () => serialize( page ),
						isEditedPostDirty: () => dirty,
					}
				: { getBlocks: () => page },
		dispatch: () => ( {
			replaceInnerBlocks: ( root, blocks ) => {
				replaced = blocks;
				page = blocks;
			},
		} ),
	};
	const thunk = {
		dispatch,
		select: { getState: () => state },
		registry,
	};
	const ask = ( section = null ) =>
		actions.ask( 7, section, { request: 'New hours', tag: 'run-0' } )(
			thunk
		);

	beforeEach( () => {
		state = reducer( undefined, {} );
		page = PAGE();
		postId = 7;
		replaced = null;
		dirty = false;
		apiFetch.mockReset();
	} );

	it( 'sends the page as it is and puts the answer into it', async () => {
		apiFetch.mockResolvedValue( REPLY );

		await ask( 1 );

		expect( apiFetch.mock.calls[ 0 ][ 0 ] ).toMatchObject( {
			path: '/plume/v1/page-changes/7',
			method: 'POST',
			data: {
				sections: [ 'Welcome', 'Hours', 'Contact' ],
				locked: [],
				request: 'New hours',
				section: 1,
				history: [],
			},
		} );
		expect( replaced[ 1 ].words ).toBe( 'Hours 9 to 5' );
		expect( state.result ).toMatchObject( {
			answer: 'Changed the hours.',
			credits: 3,
			after: 'WelcomeHours 9 to 5Contact',
		} );
	} );

	it( 'carries what chat had said and marks the answer as its own', async () => {
		apiFetch.mockResolvedValue( REPLY );
		const history = [ { asked: 'Hello', answered: 'Hi' } ];

		await actions.ask( 7, null, {
			request: 'New hours',
			history,
			tag: 'run-1',
		} )( thunk );

		expect( apiFetch.mock.calls[ 0 ][ 0 ].data.history ).toEqual( history );
		expect( state.tag ).toBe( 'run-1' );
		expect( state.result.written ).toEqual( [ 'new-Hours 9 to 5' ] );
	} );

	it( 'says why a change asked for from chat was not sent', () => {
		dispatch( actions.refuse( 'run-2', 'The part has gone.' ) );

		expect( state ).toMatchObject( {
			tag: 'run-2',
			error: 'The part has gone.',
			isFinal: true,
			result: null,
		} );
	} );

	it( 'does not call a later refusal stopped', () => {
		dispatch( { type: 'CANCEL' } );
		dispatch( actions.refuse( 'run-2', 'The part has gone.' ) );

		expect( state.cancelled ).toBe( false );
	} );

	it( 'changes nothing when another page is open by then', async () => {
		apiFetch.mockImplementation( () => {
			postId = 8;
			return Promise.resolve( REPLY );
		} );

		await ask();

		expect( replaced ).toBeNull();
		expect( state.error ).toContain( 'uses credits' );
		expect( state.result ).toMatchObject( {
			answer: '',
			changes: [],
			after: null,
		} );
	} );

	it( 'drops an answer that arrives after Cancel', async () => {
		apiFetch.mockImplementation( () => {
			actions.cancel()( thunk );
			return Promise.resolve( REPLY );
		} );

		await ask();

		expect( replaced ).toBeNull();
		expect( state.cancelled ).toBe( true );
		expect( state.result ).toBeNull();
	} );

	it( 'keeps what a failed request had already cost', async () => {
		apiFetch.mockRejectedValue( {
			code: 'plume_page_bad_change',
			message: 'Plume could not make that change.',
			data: { status: 422, credits: 4 },
		} );

		await ask();

		expect( state.spent ).toBe( 4 );
	} );

	it( 'puts an earlier version into the editor in place of the page', () => {
		actions.putBack( 'WelcomeHours as beforeContact' )( thunk );

		expect( serialize( replaced ) ).toBe( 'WelcomeHours as beforeContact' );
	} );

	const applyKept = () => actions.applyKept( 7, 'kept-1' )( thunk );

	it( 'applies a change chat worked out, and lists the new details', async () => {
		apiFetch.mockResolvedValue( {
			...REPLY,
			credits: undefined,
			credit_status: undefined,
			to_check: [ { label: 'Price', text: '[price]' } ],
		} );

		await applyKept();

		expect( apiFetch.mock.calls[ 0 ][ 0 ] ).toMatchObject( {
			path: '/plume/v1/page-changes/7/apply',
			method: 'POST',
			data: {
				sections: [ 'Welcome', 'Hours', 'Contact' ],
				change: 'kept-1',
			},
		} );
		expect( replaced[ 1 ].words ).toBe( 'Hours 9 to 5' );
		expect( state.tag ).toBe( 'kept' );
		expect( state.result.credits ).toBeNull();
		expect( state.toCheck ).toEqual( [
			{ label: 'Price', text: '[price]' },
		] );
		// So that no card offers it again, however it was asked for.
		expect( state.used ).toEqual( [ 'kept-1' ] );
	} );

	it( 'sends nothing for a page with unsaved changes, and says so as the kept change', async () => {
		dirty = true;

		await applyKept();

		expect( apiFetch ).not.toHaveBeenCalled();
		expect( state ).toMatchObject( { tag: 'kept', isFinal: true } );
		expect( state.error ).toContain( 'not saved' );
		expect( state.used ).toEqual( [] );
	} );

	it( 'says so when the server can no longer apply the change', async () => {
		apiFetch.mockRejectedValue( {
			code: 'plume_page_moved_on',
			message: 'The page has changed since this was prepared.',
			data: { status: 409 },
		} );

		await applyKept();

		expect( replaced ).toBeNull();
		expect( state.tag ).toBe( 'kept' );
		expect( state.error ).toContain( 'has changed' );
		expect( state.used ).toEqual( [] );
	} );

	describe( 'a waiting change to a post', () => {
		const PREVIEW = {
			saves: 'Welcome|Hours 9 to 5|Contact',
			changes: [
				{ field: 'title', current: 'Visit', proposed: 'Come by' },
				{
					field: 'status',
					current: 'draft',
					proposed: 'publish',
					visibility: 'live',
				},
			],
			saves_title: 'Come by',
			skipped: [],
		};
		let edits;
		const withEditor = {
			...thunk,
			registry: {
				select: registry.select,
				dispatch: () => ( {
					...registry.dispatch(),
					editPost: ( ...args ) => edits.push( args ),
				} ),
			},
		};
		const applyPlan = () =>
			actions.applyPlan( 7, 'p1' )( withEditor );

		beforeEach( () => {
			edits = [];
		} );

		it( 'gives the post the title as saving would store it, not as it is read', async () => {
			apiFetch.mockResolvedValue( {
				...PREVIEW,
				changes: [
					{
						field: 'title',
						current: 'Visit',
						proposed: 'Come <img>',
					},
				],
				saves_title: 'Come &lt;img&gt;',
			} );

			await applyPlan();

			expect( edits[ 0 ][ 0 ] ).toEqual( { title: 'Come &lt;img&gt;' } );
		} );

		it( 'puts nothing in for a change to the status alone, and says so', async () => {
			apiFetch.mockResolvedValue( {
				...PREVIEW,
				changes: PREVIEW.changes.slice( 1 ),
				saves: 'Welcome|Hours|Contact',
			} );
			const before = page;

			await applyPlan();

			expect( page ).toBe( before );
			expect( edits ).toEqual( [] );
			expect( state.error ).toMatch( /nothing to put into the editor/ );
		} );

		it( 'lists the addresses a picture or a style loads', async () => {
			apiFetch.mockResolvedValue( {
				...PREVIEW,
				saves:
					'<img srcset="/a.png 1x, /b.png 2x">|<video poster="/c.png"></video>|<p style="background:url(\'/d.png\')">x</p>',
			} );

			await applyPlan();

			expect( state.result.addresses.added ).toEqual( [
				'/a.png',
				'/b.png',
				'/c.png',
				'/d.png',
			] );
		} );

		it( 'goes into the post unsaved, leaving the parts it does not touch', async () => {
			apiFetch.mockResolvedValue( PREVIEW );
			const before = page;

			await applyPlan();

			expect( apiFetch.mock.calls[ 0 ][ 0 ] ).toMatchObject( {
				path: '/plume/v1/plans/p1/preview',
				method: 'POST',
				data: { keep: true },
			} );
			expect( apiFetch ).toHaveBeenCalledTimes( 1 );
			expect( serialize( replaced ) ).toBe( 'WelcomeHours 9 to 5Contact' );
			expect( replaced[ 0 ] ).toBe( before[ 0 ] );
			expect( replaced[ 2 ] ).toBe( before[ 2 ] );
			expect( state.result ).toMatchObject( {
				answer: 'The change is in your post.',
				written: [ 'new-Hours 9 to 5' ],
				credits: null,
			} );
		} );

		it( 'takes the title into the same undo step, and leaves the status to the person', async () => {
			apiFetch.mockResolvedValue( PREVIEW );

			await applyPlan();

			expect( edits ).toEqual( [
				[ { title: 'Come by' }, { isCached: true } ],
			] );
			expect( state.result.fields.changes ).toEqual( [
				{
					field: 'status',
					current: 'draft',
					proposed: 'publish',
					visibility: '',
				},
			] );
		} );

		it( 'makes a step of its own for a change to the title alone', async () => {
			apiFetch.mockResolvedValue( {
				...PREVIEW,
				saves: 'Welcome|Hours|Contact',
			} );

			await applyPlan();

			expect( replaced ).toBeNull();
			expect( edits ).toEqual( [ [ { title: 'Come by' }, {} ] ] );
		} );

		it( 'lists every address that came or went', async () => {
			apiFetch.mockResolvedValue( {
				...PREVIEW,
				saves: 'Welcome|<a href="/new">Hours</a>|Contact',
			} );

			await applyPlan();

			expect( state.result.addresses ).toEqual( {
				added: [ '/new' ],
				removed: [],
			} );
		} );

		it( 'lists every address that was removed', async () => {
			page = [
				block( 'a', '<a href="/old">Old</a>' ),
				block( 'b', 'Hours' ),
				block( 'c', 'Contact' ),
			];
			apiFetch.mockResolvedValue( {
				...PREVIEW,
				saves: 'Welcome|Hours|Contact',
			} );

			await applyPlan();

			expect( state.result.addresses ).toEqual( {
				added: [],
				removed: [ '/old' ],
			} );
		} );

		it( 'goes into an empty post', async () => {
			page = [];
			apiFetch.mockResolvedValue( PREVIEW );

			await applyPlan();

			expect( serialize( replaced ) ).toBe( 'WelcomeHours 9 to 5Contact' );
		} );

		it.each( [
			[ 'would empty the post', { ...PREVIEW, saves: ' ' } ],
			[
				'the editor cannot read',
				{ ...PREVIEW, saves: 'Welcome|bad|Contact' },
			],
		] )( 'puts nothing in when the change %s', async ( _, preview ) => {
			apiFetch.mockResolvedValue( preview );

			await applyPlan();

			expect( replaced ).toBeNull();
			expect( edits ).toEqual( [] );
			expect( state.tag ).toBe( 'kept' );
			expect( state.error ).toContain( 'still waiting' );
		} );

		it( 'says why when the post has changed since', async () => {
			apiFetch.mockRejectedValue( {
				code: 'plan_stale',
				message: 'This post changed after the plan was made.',
				data: { status: 409 },
			} );

			await applyPlan();

			expect( replaced ).toBeNull();
			expect( state.error ).toContain( 'changed after the plan' );
		} );

		it( 'asks for nothing while the post has unsaved changes', async () => {
			dirty = true;

			await applyPlan();

			expect( apiFetch ).not.toHaveBeenCalled();
			expect( state.error ).toContain( 'not saved' );
		} );
	} );

	it( 'notes running out of credits', async () => {
		apiFetch.mockRejectedValue( {
			code: 'rate_limit_exceeded',
			message: 'No credits left.',
			data: { status: 429, credit_status: { remaining: 0 } },
		} );

		await ask();

		expect( state ).toMatchObject( {
			error: 'No credits left.',
			outOfCredits: true,
			creditStatus: { remaining: 0 },
			controller: null,
		} );
	} );
} );
