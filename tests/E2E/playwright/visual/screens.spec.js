// @ts-check
/**
 * PR screenshot capture — one test per screen in screens.json, run once per
 * viewport project (desktop, phone) that the screen lists (all, by default).
 * Each screen is its own test, so one broken screen never blocks the others;
 * the test title is the screen id, which the publish script reads back from results.json.
 *
 * This is a review aid: it asserts only what is needed to know the screen is
 * in the intended state before the shot. Run: npm run test:e2e:screens
 */
const { test, expect } = require( '@playwright/test' );
const { prepare, shoot, json, sseFrame } = require( './stabilise' );
const fx = require( './fixtures' );
const { screens, viewports: allViewports } = require( './screens.json' );

const ADMIN = '/wp-admin/admin.php?page=';
const READY_TIMEOUT = 15_000;

/**
 * GET /usage mock. The Usage screen, the dashboard usage widget and the
 * out-of-credits notice all read it (the last two for the produced line).
 *
 * @param {Object} body Response body.
 * @return {Object} Router handler for prepare().
 */
const usageHandler = ( body = fx.USAGE_WITH_BREAKDOWN ) => ( {
	method: 'GET',
	route: /^\/usage$/,
	reply: json( 200, body ),
} );

/**
 * Captures the Usage screen with the given GET /usage body.
 *
 * @param {Object}                                    args
 * @param {import('@playwright/test').Page}           args.page
 * @param {string}                                    args.baseURL
 * @param {import('@playwright/test').TestInfo}       args.testInfo
 * @param {string}                                    id   Screen id.
 * @param {Object}                                    body Response body.
 * @param {(page: import('@playwright/test').Page) => Promise<void>} ready Waits for the state.
 * @return {Promise<void>}
 */
async function captureUsage( { page, baseURL, testInfo }, id, body, ready ) {
	// UsageDashboard fetches only GET /usage; it has no other REST calls.
	const log = await prepare( page, {
		baseURL,
		handlers: [ usageHandler( body ) ],
	} );
	await page.goto( `${ ADMIN }plume-usage` );
	await expect( page.locator( '.plume-usage__stats' ) ).toBeVisible( {
		timeout: READY_TIMEOUT,
	} );
	await ready( page );
	await shoot( page, testInfo, log, { id } );
}

/**
 * Captures the PHP-rendered Upgrade page in a state pinned server-side by the
 * visual-state mu-plugin (the screen id is the state name). The page makes no
 * Plume REST calls, so no handlers are needed.
 *
 * @param {Object}                                    args
 * @param {import('@playwright/test').Page}           args.page
 * @param {string}                                    args.baseURL
 * @param {import('@playwright/test').TestInfo}       args.testInfo
 * @param {string}                                    id    Screen id and server state.
 * @param {(page: import('@playwright/test').Page) => Promise<void>} ready Waits for the state.
 * @return {Promise<void>}
 */
async function captureUpgrade( { page, baseURL, testInfo }, id, ready ) {
	const log = await prepare( page, { baseURL, serverState: id } );
	await page.goto( `${ ADMIN }plume-upgrade` );
	// The page can hold more than one card (the licence card sits beside the
	// upgrade card), and a locator that matches several fails in strict mode.
	// Waiting for the first one is enough: `ready()` checks the rest.
	await expect(
		page.locator( '#plume-upgrade .plume-upgrade-card' ).first()
	).toBeVisible( { timeout: READY_TIMEOUT } );
	await ready( page );
	await shoot( page, testInfo, log, { id } );
}

/**
 * Turns on background runs: sets the cookie that makes the visual-state
 * mu-plugin register a background skill, which is what puts Activity in the menu and
 * switches on the Calendar's proposals. Call after prepare(), before the first navigation.
 *
 * @param {import('@playwright/test').Page} page
 * @param {string}                          baseURL Site origin.
 * @return {Promise<void>}
 */
async function enableBackgroundRuns( page, baseURL ) {
	await page.context().addCookies( [
		{
			name: 'plume_visual_runs',
			value: '1',
			url: new URL( baseURL ).origin,
		},
	] );
}

/**
 * GET /plume/v1/inbox/proposals mock, read by Activity and by the Calendar's proposals.
 *
 * @param {Object} body Response body.
 * @return {Object} Router handler for prepare().
 */
const inboxHandler = ( body ) => ( {
	method: 'GET',
	route: /^\/inbox\/proposals$/,
	reply: json( 200, body ),
} );

/**
 * Captures one Activity tab. The tab is chosen by the address, so only that tab asks for runs.
 *
 * @param {Object}                                    args
 * @param {import('@playwright/test').Page}           args.page
 * @param {string}                                    args.baseURL
 * @param {import('@playwright/test').TestInfo}       args.testInfo
 * @param {string}                                    id       Screen id.
 * @param {string}                                    tab      review, upcoming, running or history.
 * @param {Object}                                    inbox    Body for the review inbox.
 * @param {?Object}                                   runs     Body for the runs route, or null for the review tab.
 * @param {(page: import('@playwright/test').Page) => Promise<void>} ready Waits for the state.
 * @return {Promise<void>}
 */
async function captureActivity(
	{ page, baseURL, testInfo },
	id,
	tab,
	inbox,
	runs,
	ready
) {
	const handlers = [ inboxHandler( inbox ) ];
	if ( runs ) {
		handlers.push( {
			method: 'GET',
			route: /^\/activity\/runs$/,
			reply: json( 200, runs ),
		} );
	}
	const log = await prepare( page, { baseURL, handlers } );
	await enableBackgroundRuns( page, baseURL );
	await page.goto( `${ ADMIN }plume-activity&tab=${ tab }` );
	await ready( page );
	await shoot( page, testInfo, log, { id } );
}

/**
 * Captures the Calendar for January 2026 (the visual clock stands at the 15th).
 *
 * @param {Object}                                    args
 * @param {import('@playwright/test').Page}           args.page
 * @param {string}                                    args.baseURL
 * @param {import('@playwright/test').TestInfo}       args.testInfo
 * @param {string}                                    id        Screen id.
 * @param {boolean}                                   proposals Whether background runs propose posts.
 * @return {Promise<void>}
 */
async function captureCalendar( { page, baseURL, testInfo }, id, proposals ) {
	const log = await prepare( page, {
		baseURL,
		handlers: proposals ? [ inboxHandler( fx.INBOX_PROPOSALS ) ] : [],
		postLists: { posts: fx.CALENDAR_POSTS, pages: [] },
	} );
	if ( proposals ) {
		await enableBackgroundRuns( page, baseURL );
	}
	await page.goto( `${ ADMIN }plume-calendar` );
	// The phone opens the list view, the desktop the month grid.
	await expect(
		page.locator( '.plume-calendar__grid, .plume-calendar__list' ).first()
	).toBeVisible( { timeout: READY_TIMEOUT } );
	await expect(
		page.getByText( 'Twelve weeknight recipes' ).first()
	).toBeVisible( { timeout: READY_TIMEOUT } );
	if ( proposals ) {
		await expect(
			page.getByText( 'Five winter soups worth making twice' ).first()
		).toBeVisible( { timeout: READY_TIMEOUT } );
	}
	await shoot( page, testInfo, log, { id } );
}

/**
 * Chat mocks shared by every chat state; `messageReply` decides the state.
 *
 * @param {?Object} messageReply Response for POST …/messages, or null for none.
 * @return {Array<Object>} Router handlers for prepare().
 */
const chatHandlers = ( messageReply ) => [
	{
		method: 'GET',
		route: /^\/conversations$/,
		reply: json( 200, fx.CONVERSATIONS ),
	},
	{
		method: 'POST',
		route: /^\/conversations$/,
		reply: json( 201, fx.NEW_CONVERSATION ),
	},
	{
		method: 'PATCH',
		route: /^\/conversations\/\d+$/,
		reply: json( 200, { ...fx.NEW_CONVERSATION, title: fx.RENAMED_TITLE } ),
	},
	{
		method: 'GET',
		route: /^\/conversations\/\d+\/messages$/,
		reply: json( 200, [] ),
	},
	{
		method: 'GET',
		route: /^\/conversations\/\d+\/pending-plan$/,
		reply: json( 200, { pending_plan: null } ),
	},
	{ method: 'GET', route: /^\/providers$/, reply: json( 200, fx.PROVIDERS ) },
	// Site-aware starters read the content gaps when Chat opens.
	{
		method: 'GET',
		route: /^\/content-gaps$/,
		reply: json( 200, fx.CONTENT_GAPS ),
	},
	...( messageReply
		? [
				{
					method: 'POST',
					route: /^\/conversations\/\d+\/messages$/,
					reply: messageReply,
				},
			]
		: [] ),
];

/**
 * Opens Chat with the fixture conversations and sends the fixture prompt.
 *
 * @param {import('@playwright/test').Page} page
 * @return {Promise<void>}
 */
async function sendPrompt( page ) {
	await page.goto( `${ ADMIN }plume-chat` );
	await expect( page.locator( '.plume-conv-list' ) ).toContainText(
		fx.CONVERSATIONS[ 0 ].title,
		{ timeout: READY_TIMEOUT }
	);
	const input = page.locator( '.plume-composer__input' ).first();
	await input.fill( fx.USER_PROMPT );
	await input.press( 'Enter' );
}

/**
 * Streamed chat capture: the message POST answers with server-sent events.
 *
 * The verdict POST is mocked too: whether a run counts as conclusive depends
 * on timing, and an unmocked call would fail the shot.
 *
 * @param {string}  id      Screen id from screens.json.
 * @param {string[]} chunks SSE frames for POST …/messages (see sseFrame()).
 * @param {boolean} hold    Keep the stream open after the last frame.
 * @param {(page: import('@playwright/test').Page) => Promise<void>} ready Waits for the state.
 * @return {(args: {page: import('@playwright/test').Page, baseURL: string, testInfo: import('@playwright/test').TestInfo}) => Promise<void>} Capture step.
 */
const streamedChatCapture =
	( id, chunks, hold, ready ) =>
	async ( { page, baseURL, testInfo } ) => {
		const log = await prepare( page, {
			baseURL,
			plumeData: fx.STREAMING_ON,
			handlers: [
				...chatHandlers( null ),
				{
					method: 'POST',
					route: /^\/streaming-capability$/,
					reply: json( 200, fx.STREAMING_ON.streaming ),
				},
			],
			streams: [
				{
					method: 'POST',
					route: /^\/conversations\/\d+\/messages$/,
					chunks,
					hold,
				},
			],
		} );
		await sendPrompt( page );
		await ready( page );
		await shoot( page, testInfo, log, { id, fullPage: false } );
	};

/** `run.open` of the streamed chat screens (the new conversation, user message 501). */
const RUN_OPEN = sseFrame( 'run.open', {
	run_id: fx.RUN_ID,
	feature: 'chat',
	conversation_id: fx.NEW_CONVERSATION.id,
	user_message_id: 501,
	heartbeat_s: 10,
} );

/** Half of fx.REPLY, cut mid-list, as the bubble shows it while it streams. */
const PARTIAL_REPLY = fx.REPLY.content.split( '\n' ).slice( 0, 6 ).join( '\n' );

// ── Dashboard briefing ────────────────────────────────────────────────────────
/**
 * Dashboard capture with one GET /content-gaps reply; the reply decides which
 * briefing state is shown.
 *
 * @param {string}   id                  Screen id from screens.json.
 * @param {?Object}  reply               Response for GET …/content-gaps, or null to never answer.
 * @param {(page: import('@playwright/test').Page) => import('@playwright/test').Locator} ready
 *                                       Element that proves the briefing is in its state.
 * @param {Object}   [shotOptions]       Extra shoot() options.
 * @return {(args: {page: import('@playwright/test').Page, baseURL: string, testInfo: import('@playwright/test').TestInfo}) => Promise<void>} Capture step.
 */
const dashboardCapture =
	( id, reply, ready, shotOptions = {} ) =>
	async ( { page, baseURL, testInfo } ) => {
		const log = await prepare( page, {
			baseURL,
			// These captures cover the briefing, which only the classic home
			// layout shows (the `plume_home_action_led` switch turned off).
			dashboard: { home: { actionLed: false } },
			// The usage widget fetches GET /usage for its produced line (#1138).
			handlers: [
				usageHandler(),
				{ method: 'GET', route: /^\/content-gaps$/, reply },
			],
		} );
		await page.goto( `${ ADMIN }plume` );
		await expect( page.locator( '.plume-page-header__title' ) ).toBeVisible(
			{ timeout: READY_TIMEOUT }
		);
		await expect( page.locator( '.plume-usage-widget' ) ).toBeVisible();
		await expect(
			page.locator( '.plume-usage-widget__produced' )
		).toBeVisible( { timeout: READY_TIMEOUT } );
		await expect( ready( page ) ).toBeVisible( { timeout: READY_TIMEOUT } );
		await shoot( page, testInfo, log, { id, ...shotOptions } );
	};

/**
 * Opens onboarding (forced unseen) and, when `gapsReply` is set, finishes the
 * managed route so the first-result step loads with that reply.
 * `gapsReply: null` captures the welcome step.
 *
 * @param {Object}  args
 * @param {import('@playwright/test').Page}     args.page
 * @param {string}  args.baseURL
 * @param {import('@playwright/test').TestInfo} args.testInfo
 * @param {string}  args.id          Screen id.
 * @param {?Object} args.gapsReply   Reply for GET /content-gaps, or null for the welcome step.
 * @param {string}  [args.heading]   Result <h2> to wait for.
 * @param {Object}  [args.dashboard] Extra plumeDashboard overrides over ONBOARDING_DASHBOARD.
 * @return {Promise<void>}
 */
async function captureOnboarding( {
	page,
	baseURL,
	testInfo,
	id,
	gapsReply,
	heading,
	dashboard = {},
} ) {
	const log = await prepare( page, {
		baseURL,
		dashboard: { ...fx.ONBOARDING_DASHBOARD, ...dashboard },
		handlers: [
			{
				method: 'POST',
				route: /^\/onboarding$/,
				reply: json( 200, fx.ONBOARDING_REPLY ),
			},
			...( gapsReply
				? [
						{
							method: 'GET',
							route: /^\/content-gaps$/,
							reply: gapsReply,
						},
					]
				: [] ),
		],
	} );
	await page.goto( `${ ADMIN }plume` );
	await expect( page.locator( '.plume-ob-consent' ) ).toBeVisible( {
		timeout: READY_TIMEOUT,
	} );
	if ( gapsReply ) {
		await page.getByRole( 'button', { name: 'Get started →' } ).click();
		await expect(
			page.getByRole( 'heading', { level: 2, name: heading } )
		).toBeVisible( { timeout: READY_TIMEOUT } );
		await expect( page.locator( '.plume-ob-result--loading' ) ).toHaveCount(
			0
		);
	}
	await shoot( page, testInfo, log, { id } );
}

/**
 * Opens the core command palette through its store (a keyboard shortcut is
 * not available on phones) and searches it.
 *
 * @param {import('@playwright/test').Page} page
 * @param {string}                          search Text typed into the palette.
 * @return {Promise<void>}
 */
async function openPalette( page, search ) {
	// Since 6.9 core mounts the palette from an inline script after its
	// bundles load, so wait for the store as well as the package global.
	await page.waitForFunction(
		() =>
			// @ts-ignore -- wp is the admin's global.
			!! window.wp?.commands && !! window.wp?.data?.select( 'core/commands' ),
		null,
		{ timeout: READY_TIMEOUT }
	);
	await page.evaluate( () => {
		// @ts-ignore -- wp is the admin's global.
		window.wp.data.dispatch( 'core/commands' ).open();
	} );
	const input = page.locator( '.commands-command-menu input' ).first();
	await expect( input ).toBeVisible( { timeout: READY_TIMEOUT } );
	await input.fill( search );
}

/**
 * Opens a new post in the block editor with the Plume sidebar showing.
 *
 * @param {import('@playwright/test').Page} page Playwright page.
 * @return {Promise<import('@playwright/test').Locator>} The sidebar.
 */
async function openEditorSidebar( page ) {
	await page.goto( '/wp-admin/post-new.php' );
	await page.waitForFunction(
		() =>
			// @ts-ignore -- wp is the block editor's global.
			!! window.wp?.data
				?.select( 'core/editor' )
				?.getCurrentPostId?.(),
		null,
		{ timeout: READY_TIMEOUT }
	);
	await page.evaluate( () => {
		// @ts-ignore -- wp is the block editor's global.
		const { dispatch } = window.wp.data;
		const prefs = dispatch( 'core/preferences' );
		prefs?.set( 'core/edit-post', 'welcomeGuide', false );
		prefs?.set( 'core', 'enableChoosePatternModal', false );
		// registerPlugin( 'plume' ) + PluginSidebar name="plume-sidebar".
		const target = 'plume/plume-sidebar';
		const editPost = dispatch( 'core/edit-post' );
		if ( editPost?.openGeneralSidebar ) {
			editPost.openGeneralSidebar( target );
		} else {
			dispatch( 'core/interface' ).enableComplementaryArea(
				'core',
				target
			);
		}
	} );
	const sidebar = page.locator( '.plume-editor-sidebar' );
	await expect( sidebar ).toBeVisible( { timeout: READY_TIMEOUT } );
	// Any modal still open (welcome guide, pattern chooser) is dismissed.
	const modal = page.locator( '.components-modal__frame' );
	if ( await modal.count() ) {
		await page.keyboard.press( 'Escape' );
		await expect( modal ).toHaveCount( 0 );
		await expect( sidebar ).toBeVisible();
	}
	// The post canvas is an iframe with its own fonts (block themes).
	const canvas = page.locator( 'iframe[name="editor-canvas"]' );
	if ( await canvas.count() ) {
		const frame = canvas.contentFrame();
		await expect( frame.locator( '.editor-post-title' ) ).toBeVisible( {
			timeout: READY_TIMEOUT,
		} );
		await frame
			.locator( 'body' )
			.evaluate( () => document.fonts.ready.then( () => true ) );
	}
	return sidebar;
}

/**
 * Mocks the sidebar chat's restore: the post's conversations, then a thread.
 *
 * @param {Object}  replies
 * @param {?Object} replies.list     Reply for GET /conversations (null: never answers).
 * @param {?Object} replies.messages Reply for GET /conversations/{id}/messages.
 * @return {Array<Object>} prepare() handlers.
 */
const editorChatHandlers = ( { list, messages = json( 200, [] ) } ) => [
	// restRoute() drops the ?post_id= query, so the bare route matches.
	{ method: 'GET', route: /^\/conversations$/, reply: list },
	{
		method: 'GET',
		route: /^\/conversations\/\d+\/messages$/,
		reply: messages,
	},
	{
		method: 'GET',
		route: /^\/conversations\/\d+\/pending-plan$/,
		reply: json( 200, { pending_plan: null } ),
	},
];

/**
 * Builds an editor-sidebar capture that waits for one chat state.
 *
 * @param {string}   id      Screen id.
 * @param {Object}   replies editorChatHandlers() replies.
 * @param {Function} ready   ( sidebar ) => Locator that must be visible.
 * @return {Function} The capture.
 */
const editorSidebarCapture =
	( id, replies, ready ) =>
	async ( { page, baseURL, testInfo } ) => {
		const log = await prepare( page, {
			baseURL,
			handlers: editorChatHandlers( replies ),
		} );
		const sidebar = await openEditorSidebar( page );
		await expect( ready( sidebar ) ).toBeVisible( {
			timeout: READY_TIMEOUT,
		} );
		// The block editor rarely reaches network idle (autosave, heartbeat).
		await shoot( page, testInfo, log, {
			id,
			fullPage: false,
			networkIdle: false,
		} );
	};

/**
 * Mocks the throwaway conversation behind an Ask Plume request.
 *
 * @param {?Object|Array<?Object>} reply Reply for POST /conversations/7/messages
 *        (null: never answers; an array is served one entry per request).
 * @return {Array<Object>} prepare() handlers, with the sidebar chat's own.
 */
const askPlumeHandlers = ( reply ) => [
	...editorChatHandlers( { list: json( 200, [] ) } ),
	// The out-of-credits notice fetches its produced line (admin only).
	usageHandler(),
	{
		method: 'POST',
		route: /^\/conversations$/,
		reply: json( 201, { id: 7, title: 'Make it shorter' } ),
	},
	{
		method: 'POST',
		route: /^\/conversations\/7\/messages$/,
		...( Array.isArray( reply ) ? { replies: reply } : { reply } ),
	},
	{
		method: 'DELETE',
		route: /^\/conversations\/7$/,
		reply: json( 200, { deleted: true } ),
	},
];

/**
 * Opens a new post with one fixed block selected and its Ask Plume popover open.
 *
 * Builds on openEditorSidebar()'s post-new setup, then inserts the block with
 * fixed text so the diff is the same on every run.
 *
 * @param {import('@playwright/test').Page} page  Playwright page.
 * @param {string}                          name  Block name.
 * @param {Object}                          attrs Block attributes.
 * @param {Array<Object>}                   inner Inner blocks as [ name, attributes ] pairs.
 * @return {Promise<import('@playwright/test').Locator>} The popover.
 */
async function openInlineRewrite( page, name, attrs, inner = [] ) {
	await openEditorSidebar( page );
	// On a phone the open plugin sidebar fills the screen and hides the canvas
	// and its block toolbar, so close it before selecting the block.
	await page.evaluate( () => {
		// @ts-ignore -- wp is the block editor's global.
		const { dispatch } = window.wp.data;
		const editPost = dispatch( 'core/edit-post' );
		if ( editPost?.closeGeneralSidebar ) {
			editPost.closeGeneralSidebar();
		} else {
			dispatch( 'core/interface' ).disableComplementaryArea( 'core' );
		}
	} );
	await expect( page.locator( '.plume-editor-sidebar' ) ).toHaveCount( 0 );
	await page.evaluate(
		( [ blockName, blockAttrs, innerBlocks ] ) => {
			// @ts-ignore -- wp is the block editor's global.
			const { data, blocks } = window.wp;
			const block = blocks.createBlock(
				blockName,
				blockAttrs,
				innerBlocks.map( ( [ n, a ] ) => blocks.createBlock( n, a ) )
			);
			data.dispatch( 'core/block-editor' ).insertBlock( block );
			data.dispatch( 'core/block-editor' ).selectBlock( block.clientId );
		},
		[ name, attrs, inner ]
	);
	await page
		.getByRole( 'button', { name: 'Ask Plume', exact: true } )
		.click();
	const popover = page.locator( '.plume-inline-rewrite' );
	await expect( popover ).toBeVisible( { timeout: READY_TIMEOUT } );
	return popover;
}

const PARAGRAPH = {
	content:
		'We tested every recipe in this collection at least three times, in three different kitchens, so that the timings hold up for you.',
};

/**
 * Builds an Ask Plume capture: asks "Make it shorter", then waits for one state.
 *
 * @param {string}         id     Screen id.
 * @param {?Object}        reply  Reply for the message request (null: never answers).
 * @param {Function}       ready  ( popover ) => Locator that must be visible.
 * @param {Object}         [block] Block to insert: { name, attrs, inner }.
 * @param {Function}       [after] ( popover, ready ) => Promise run once `ready` shows,
 *                                 for steps such as typing in the Refine field.
 * @return {Function} The capture.
 */
const askPlumeCapture =
	(
		id,
		reply,
		ready,
		block = { name: 'core/paragraph', attrs: PARAGRAPH },
		after = null
	) =>
	async ( { page, baseURL, testInfo } ) => {
		const log = await prepare( page, {
			baseURL,
			handlers: askPlumeHandlers( reply ),
		} );
		const popover = await openInlineRewrite(
			page,
			block.name,
			block.attrs,
			block.inner
		);
		await popover
			.getByRole( 'button', { name: 'Make it shorter' } )
			.click();
		await expect( ready( popover ) ).toBeVisible( {
			timeout: READY_TIMEOUT,
		} );
		if ( after ) {
			await after( popover );
		}
		// The Refine form shares the left edge of the button row above it, on
		// desktop and phone alike (the desktop grid once leaked a right-aligned column).
		const field = popover.getByRole( 'textbox', { name: 'Refine' } );
		if ( await field.count() ) {
			const edge = async ( locator ) =>
				( await locator.boundingBox() )?.x ?? Number.NaN;
			const rowEdge = await edge(
				popover.locator( '.plume-inline-rewrite__buttons button' ).first()
			);
			for ( const locator of [
				popover.locator( '.plume-inline-rewrite__refine label' ).first(),
				field,
			] ) {
				expect( Math.abs( ( await edge( locator ) ) - rowEdge ) ).toBeLessThanOrEqual( 1 );
			}
			if ( testInfo.project.name === 'phone' ) {
				// Stacked: field and Send fill the same width.
				const send = popover.getByRole( 'button', { name: 'Send refinement' } );
				expect( Math.abs( ( await edge( send ) ) - rowEdge ) ).toBeLessThanOrEqual( 1 );
				const widths = [ field, send ].map( async ( l ) => ( await l.boundingBox() )?.width ?? 0 );
				const [ fieldWidth, sendWidth ] = await Promise.all( widths );
				expect( Math.abs( fieldWidth - sendWidth ) ).toBeLessThanOrEqual( 1 );
			}
		}
		// A screenshot cannot prove tap targets, so the phone run measures them.
		if ( testInfo.project.name === 'phone' ) {
			const controls = popover.locator(
				'.components-button, .components-text-control__input'
			);
			const count = await controls.count();
			for ( let i = 0; i < count; i++ ) {
				const box = await controls.nth( i ).boundingBox();
				expect( box?.height ?? 0 ).toBeGreaterThanOrEqual( 44 );
			}
		}
		await shoot( page, testInfo, log, {
			id,
			fullPage: false,
			networkIdle: false,
		} );
	};

const MARKED_SHORTER = json( 200, {
	content:
		'[plume-rewrite]We tested every recipe three times, in three kitchens, so the timings hold up.[/plume-rewrite]',
} );

const LIST_BLOCK = {
	name: 'core/list',
	attrs: { ordered: false },
	inner: [
		[ 'core/list-item', { content: 'Two eggs, at room temperature' } ],
		[ 'core/list-item', { content: 'A cup of oat milk' } ],
	],
};

/**
 * Per-screen capture steps, keyed by screen id. Each returns after the
 * screenshot is written.
 *
 * @type {Record<string, (args: {page: import('@playwright/test').Page, baseURL: string, testInfo: import('@playwright/test').TestInfo}) => Promise<void>>}
 */
const CAPTURE = {
	dashboard: dashboardCapture(
		'dashboard',
		json( 200, fx.CONTENT_GAPS ),
		( page ) => page.locator( '.plume-briefing__item' )
	),
	'dashboard-briefing-all-clear': dashboardCapture(
		'dashboard-briefing-all-clear',
		json( 200, fx.CONTENT_GAPS_ALL_CLEAR ),
		( page ) =>
			page
				.locator( '.plume-briefing__message' )
				.filter( { hasText: 'all caught up' } )
	),
	'dashboard-briefing-no-posts': dashboardCapture(
		'dashboard-briefing-no-posts',
		json( 200, fx.CONTENT_GAPS_NO_POSTS ),
		( page ) =>
			page
				.locator( '.plume-briefing' )
				.getByRole( 'link', { name: 'Write your first post' } )
	),
	'dashboard-briefing-error': dashboardCapture(
		'dashboard-briefing-error',
		json( 500, fx.CONTENT_GAPS_ERROR ),
		( page ) =>
			page
				.locator( '.plume-briefing' )
				.getByRole( 'button', { name: 'Try again' } )
	),
	// A reply that never comes: no network idle to wait for.
	'dashboard-briefing-loading': dashboardCapture(
		'dashboard-briefing-loading',
		null,
		( page ) => page.locator( '.plume-briefing__status[aria-busy="true"]' ),
		{ networkIdle: false }
	),

	async 'onboarding-welcome'( args ) {
		await captureOnboarding( {
			...args,
			id: 'onboarding-welcome',
			gapsReply: null,
		} );
	},

	async 'onboarding-result-seo'( args ) {
		await captureOnboarding( {
			...args,
			id: 'onboarding-result-seo',
			gapsReply: json( 200, fx.onboardingGaps() ),
			heading: "Here's a first quick win",
		} );
	},

	async 'onboarding-result-out-of-credits'( args ) {
		await captureOnboarding( {
			...args,
			id: 'onboarding-result-out-of-credits',
			gapsReply: json( 200, fx.onboardingGaps() ),
			heading: "Here's a first quick win",
			dashboard: { creditStatus: fx.ONBOARDING_OUT_OF_CREDITS },
		} );
	},

	async 'onboarding-result-no-posts'( args ) {
		await captureOnboarding( {
			...args,
			id: 'onboarding-result-no-posts',
			gapsReply: json( 200, fx.onboardingGaps( { total: 0, seo: 0 } ) ),
			heading: "Let's write your first post",
		} );
	},

	async 'onboarding-result-unavailable'( args ) {
		await captureOnboarding( {
			...args,
			id: 'onboarding-result-unavailable',
			gapsReply: json( 500, {
				code: 'internal_server_error',
				message: 'Screenshot capture: content gaps unavailable',
			} ),
			heading: "You're all set",
		} );
	},

	async chat( { page, baseURL, testInfo } ) {
		const log = await prepare( page, {
			baseURL,
			handlers: chatHandlers( null ),
		} );
		await page.goto( `${ ADMIN }plume-chat` );
		await expect( page.locator( '.plume-conv-list' ) ).toContainText(
			fx.CONVERSATIONS[ 2 ].title,
			{ timeout: READY_TIMEOUT }
		);
		// The 100dvh app layout has no document scroll: viewport shot.
		await shoot( page, testInfo, log, { id: 'chat', fullPage: false } );
	},

	async 'chat-reply'( { page, baseURL, testInfo } ) {
		const log = await prepare( page, {
			baseURL,
			handlers: chatHandlers( json( 200, fx.REPLY ) ),
		} );
		await sendPrompt( page );
		await expect(
			page.locator( '.plume-bubble--ai .plume-bubble__content' ).last()
		).toContainText( 'Launch post outline', { timeout: READY_TIMEOUT } );
		// The title PATCH follows the reply; shoot after the list is renamed.
		await expect(
			page.locator( '.plume-conv-item__title' ).first()
		).toHaveText( fx.RENAMED_TITLE, { timeout: READY_TIMEOUT } );
		await shoot( page, testInfo, log, {
			id: 'chat-reply',
			fullPage: false,
		} );
	},

	// A mocked generate_seo_meta result: no real model call (#1119).
	async 'chat-next-steps'( { page, baseURL, testInfo } ) {
		const log = await prepare( page, {
			baseURL,
			handlers: chatHandlers( json( 200, fx.REPLY_SEO_APPLIED ) ),
		} );
		await sendPrompt( page );
		await expect(
			page
				.locator( '.plume-bubble__next-steps' )
				.getByRole( 'group', { name: 'Next steps' } )
		).toContainText( 'SEO fields saved', { timeout: READY_TIMEOUT } );
		await expect(
			page.locator( '.plume-conv-item__title' ).first()
		).toHaveText( fx.RENAMED_TITLE, { timeout: READY_TIMEOUT } );
		await shoot( page, testInfo, log, {
			id: 'chat-next-steps',
			fullPage: false,
		} );
	},

	async 'chat-error'( { page, baseURL, testInfo } ) {
		// provider_error: retryable, and not one of the codes ChatApp retries
		// silently (not_registered, auth_failed).
		const log = await prepare( page, {
			baseURL,
			handlers: chatHandlers( json( 500, fx.PROVIDER_ERROR ) ),
		} );
		await sendPrompt( page );
		await expect(
			page.getByRole( 'button', { name: 'Try again' } )
		).toBeVisible( {
			timeout: READY_TIMEOUT,
		} );
		await shoot( page, testInfo, log, {
			id: 'chat-error',
			fullPage: false,
		} );
	},

	async 'chat-out-of-credits'( { page, baseURL, testInfo } ) {
		const log = await prepare( page, {
			baseURL,
			// The banner fetches GET /usage for its produced line (admin only).
			handlers: [
				...chatHandlers( json( 429, fx.OUT_OF_CREDITS ) ),
				usageHandler(),
			],
		} );
		await sendPrompt( page );
		await expect(
			page.locator( '.plume-out-of-credits-banner' )
		).toContainText( 'This month on this site:', {
			timeout: READY_TIMEOUT,
		} );
		await shoot( page, testInfo, log, {
			id: 'chat-out-of-credits',
			fullPage: false,
		} );
	},

	'chat-streaming': streamedChatCapture(
		'chat-streaming',
		[
			RUN_OPEN,
			sseFrame(
				'text.delta',
				{ delta: PARTIAL_REPLY, part: 'reply', run_id: fx.RUN_ID },
				2
			),
		],
		true,
		async ( page ) => {
			await expect(
				page.locator( '.plume-bubble--streaming' )
			).toContainText( 'Hook', { timeout: READY_TIMEOUT } );
			await expect( page.locator( '.plume-composer__stop' ) ).toBeVisible();
		}
	),

	'chat-streaming-step': streamedChatCapture(
		'chat-streaming-step',
		[
			RUN_OPEN,
			sseFrame(
				'step.start',
				{
					step: 1,
					tool: 'get_post_content',
					label: 'Reading your post…',
					run_id: fx.RUN_ID,
				},
				2
			),
		],
		true,
		async ( page ) => {
			await expect( page.locator( '.plume-waiting__text' ) ).toHaveText(
				'Reading your post…',
				{ timeout: READY_TIMEOUT }
			);
			await expect( page.locator( '.plume-composer__stop' ) ).toBeVisible();
		}
	),

	'chat-stopped': streamedChatCapture(
		'chat-stopped',
		[
			RUN_OPEN,
			sseFrame(
				'done',
				{
					...fx.REPLY,
					content: PARTIAL_REPLY,
					status: 'stopped',
					pending_plan: null,
					tools_called: [],
					post_actions: [],
					run_id: fx.RUN_ID,
				},
				2
			),
		],
		false,
		async ( page ) => {
			await expect( page.locator( '.plume-stream-note--stopped' ) ).toHaveText(
				'Stopped',
				{ timeout: READY_TIMEOUT }
			);
			await expect(
				page.locator( '.plume-conv-item__title' ).first()
			).toHaveText( fx.RENAMED_TITLE, { timeout: READY_TIMEOUT } );
		}
	),

	// The stream ends without `done`. The stored-message polls start after 5 s
	// and get the empty list from chatHandlers, so the notice stays.
	'chat-connection-lost': streamedChatCapture(
		'chat-connection-lost',
		[
			RUN_OPEN,
			sseFrame(
				'text.delta',
				{ delta: PARTIAL_REPLY, part: 'reply', run_id: fx.RUN_ID },
				2
			),
		],
		false,
		async ( page ) => {
			await expect( page.locator( '.plume-stream-note--lost' ) ).toContainText(
				'Connection lost',
				{ timeout: READY_TIMEOUT }
			);
		}
	),

	async generator( { page, baseURL, testInfo } ) {
		const log = await prepare( page, { baseURL } );
		await page.goto( `${ ADMIN }plume-generator` );
		await expect( page.locator( '.plume-generator__card' ) ).toBeVisible( {
			timeout: READY_TIMEOUT,
		} );
		await shoot( page, testInfo, log, { id: 'generator' } );
	},

	async seo( { page, baseURL, testInfo } ) {
		const log = await prepare( page, {
			baseURL,
			postLists: { posts: fx.POSTS, pages: fx.PAGES },
		} );
		await page.goto( `${ ADMIN }plume-seo` );
		await expect( page.locator( '.plume-post-list' ) ).toBeVisible( {
			timeout: READY_TIMEOUT,
		} );
		await expect( page.locator( '.plume-list-loading' ) ).toHaveCount( 0 );
		await shoot( page, testInfo, log, { id: 'seo' } );
	},

	async images( { page, baseURL, testInfo } ) {
		const log = await prepare( page, {
			baseURL,
			plumeData: fx.IMAGES_DATA,
			postLists: { posts: fx.POSTS, pages: fx.PAGES },
		} );
		await page.goto( `${ ADMIN }plume-images` );
		await expect( page.locator( '.plume-images-key-notice' ) ).toBeVisible(
			{
				timeout: READY_TIMEOUT,
			}
		);
		await expect( page.locator( '.plume-post-list' ) ).toBeVisible( {
			timeout: READY_TIMEOUT,
		} );
		await expect( page.locator( '.plume-list-loading' ) ).toHaveCount( 0 );
		await shoot( page, testInfo, log, { id: 'images' } );
	},

	async 'generator-done'( { page, baseURL, testInfo } ) {
		const log = await prepare( page, {
			baseURL,
			handlers: [
				{
					method: 'POST',
					route: /^\/generate$/,
					reply: json( 200, fx.GENERATED ),
				},
			],
		} );
		await page.goto( `${ ADMIN }plume-generator` );
		const title = page.locator( '.plume-generator__card input' ).first();
		await expect( title ).toBeVisible( { timeout: READY_TIMEOUT } );
		await title.fill( 'How we test every recipe' );
		await page.getByRole( 'button', { name: 'Generate Post' } ).click();
		await expect(
			page.getByRole( 'group', { name: 'Next steps' } )
		).toBeVisible( {
			timeout: READY_TIMEOUT,
		} );
		await shoot( page, testInfo, log, { id: 'generator-done' } );
	},

	async 'seo-deep-link'( { page, baseURL, testInfo } ) {
		const log = await prepare( page, {
			baseURL,
			postLists: { posts: fx.POSTS, pages: fx.PAGES },
		} );
		await page.goto( `${ ADMIN }plume-seo&post=12` );
		await expect( page.locator( '.plume-work-area' ) ).toBeVisible( {
			timeout: READY_TIMEOUT,
		} );
		await shoot( page, testInfo, log, { id: 'seo-deep-link' } );
	},

	// Post 12 has a saved meta title, so Generate asks before replacing it. The
	// empty fields get no Before row. generate is mocked: no model call.
	async 'seo-before-after'( { page, baseURL, testInfo } ) {
		const log = await prepare( page, {
			baseURL,
			postLists: { posts: fx.POSTS, pages: fx.PAGES },
			handlers: [
				{
					method: 'POST',
					route: /^\/seo\/generate$/,
					reply: json( 200, fx.SEO_GENERATED ),
				},
			],
		} );
		await page.goto( `${ ADMIN }plume-seo&post=12` );
		await expect( page.locator( '.plume-work-area' ) ).toBeVisible( {
			timeout: READY_TIMEOUT,
		} );
		await page.getByRole( 'button', { name: 'Generate SEO' } ).click();
		await page.getByRole( 'button', { name: 'Yes, replace' } ).click();
		await expect( page.locator( '.plume-field-before' ) ).toContainText(
			'How we test every recipe',
			{ timeout: READY_TIMEOUT }
		);
		await shoot( page, testInfo, log, { id: 'seo-before-after' } );
	},

	async usage( args ) {
		await captureUsage(
			args,
			'usage',
			fx.USAGE_UNAVAILABLE,
			async ( page ) => {
				await expect( page.locator( '.plume-progress' ) ).toBeVisible();
				await expect(
					page.locator( '.plume-usage__breakdown-note' )
				).toBeVisible();
			}
		);
	},

	async 'usage-breakdown'( args ) {
		await captureUsage(
			args,
			'usage-breakdown',
			fx.USAGE_WITH_BREAKDOWN,
			async ( page ) => {
				await expect(
					page.locator( '.plume-usage__month' )
				).toHaveCount( 3 );
				await expect(
					page.locator( '.plume-usage__produced' )
				).toBeVisible();
			}
		);
	},

	async 'usage-byok'( args ) {
		await captureUsage(
			args,
			'usage-byok',
			fx.USAGE_BYOK,
			async ( page ) => {
				await expect(
					page.locator( '.plume-usage__breakdown' )
				).toHaveCount( 0 );
			}
		);
	},

	async upgrade( args ) {
		await captureUpgrade( args, 'upgrade', async ( page ) => {
			const table = page.locator( '#plume-upgrade .form-table' );
			await expect( table ).toContainText( 'Free' );
			await expect(
				table
					.locator( 'tr' )
					.filter( { hasText: 'Service connection' } )
					.locator( '.plume-status--active' )
			).toContainText( 'Connected' );
			await expect( table ).toContainText( '37 / 100' );
			await expect( table ).toContainText(
				'This month on this site: 4 drafts, 10 SEO suggestions, 3 chat messages.'
			);
		} );
	},

	async 'upgrade-out-of-credits'( args ) {
		await captureUpgrade(
			args,
			'upgrade-out-of-credits',
			async ( page ) => {
				const table = page.locator( '#plume-upgrade .form-table' );
				await expect( table ).toContainText( '100 / 100' );
				await expect(
					table
						.locator( 'tr' )
						.filter( { hasText: 'Credits remaining' } )
						.locator( 'td' )
				).toHaveText( '0' );
				await expect( table ).toContainText(
					'This month on this site: 10 drafts, 30 SEO suggestions, 10 chat messages.'
				);
			}
		);
	},

	async settings( { page, baseURL, testInfo } ) {
		const log = await prepare( page, {
			baseURL,
			handlers: [
				{
					method: 'GET',
					route: /^\/settings$/,
					reply: json( 200, fx.SETTINGS ),
				},
				// Loaded on its own after the settings; without a fixture the
				// capture failed on the unmocked route.
				{
					method: 'GET',
					route: /^\/settings\/connectors$/,
					reply: json( 200, fx.CONNECTORS ),
				},
			],
		} );
		await page.goto( `${ ADMIN }plume-settings` );
		await expect( page.locator( '.plume-settings-shell' ) ).toBeVisible( {
			timeout: READY_TIMEOUT,
		} );
		await expect( page.locator( '.plume-providers-tab' ) ).toBeVisible( {
			timeout: READY_TIMEOUT,
		} );
		await expect( page.locator( '.plume-settings-loading' ) ).toHaveCount(
			0
		);
		// The connectors answer arrives after the rest of the screen; wait for
		// the line it adds so the shot never catches it half-loaded.
		await expect(
			page.getByText( 'WordPress checks a key when you save it' )
		).toBeVisible( { timeout: READY_TIMEOUT } );
		await shoot( page, testInfo, log, { id: 'settings' } );
	},

	'editor-sidebar': editorSidebarCapture(
		'editor-sidebar',
		{ list: json( 200, [] ) },
		( sidebar ) =>
			sidebar.locator( '.plume-editor-mini-chat__empty', {
				hasText: 'Ask anything about this post',
			} )
	),
	'editor-sidebar-resumed': editorSidebarCapture(
		'editor-sidebar-resumed',
		{
			list: json( 200, fx.EDITOR_CONVERSATIONS ),
			messages: json( 200, fx.EDITOR_MESSAGES ),
		},
		( sidebar ) =>
			sidebar.locator( '.plume-editor-mini-chat__bubble--ai', {
				hasText: 'Twelve weeknight recipes',
			} )
	),
	'editor-sidebar-chat-error': editorSidebarCapture(
		'editor-sidebar-chat-error',
		{ list: json( 500, fx.EDITOR_CHAT_ERROR ) },
		( sidebar ) => sidebar.locator( '.plume-editor-mini-chat [role="alert"]' )
	),
	// A list that never answers keeps the loading line up.
	'editor-sidebar-chat-loading': editorSidebarCapture(
		'editor-sidebar-chat-loading',
		{ list: null },
		( sidebar ) =>
			sidebar.locator( '.plume-editor-mini-chat__empty', {
				hasText: 'Loading your earlier chat',
			} )
	),

	// Composing: the popover as it opens, before anything is asked.
	async 'editor-ask-plume'( { page, baseURL, testInfo } ) {
		const log = await prepare( page, {
			baseURL,
			handlers: askPlumeHandlers( null ),
		} );
		const popover = await openInlineRewrite(
			page,
			'core/paragraph',
			PARAGRAPH
		);
		await expect(
			popover.getByRole( 'button', { name: 'Elaborate' } )
		).toBeVisible();
		await shoot( page, testInfo, log, {
			id: 'editor-ask-plume',
			fullPage: false,
			networkIdle: false,
		} );
	},
	// A message that never answers keeps the working state up.
	'editor-ask-plume-loading': askPlumeCapture(
		'editor-ask-plume-loading',
		null,
		( popover ) => popover.locator( '[role="status"]' )
	),
	'editor-ask-plume-diff': askPlumeCapture(
		'editor-ask-plume-diff',
		json( 200, {
			content:
				'[plume-rewrite]We tested every recipe three times, in three kitchens, so the timings hold up.[/plume-rewrite]',
		} ),
		( popover ) => popover.locator( '.plume-inline-diff' )
	),
	'editor-ask-plume-diff-list': askPlumeCapture(
		'editor-ask-plume-diff-list',
		json( 200, {
			content:
				'[plume-rewrite]<ul><li>Two eggs</li><li>A cup of oat milk</li></ul>[/plume-rewrite]',
		} ),
		( popover ) => popover.locator( '.plume-inline-diff' ),
		LIST_BLOCK
	),
	// A list block whose reply has no <li> is refused rather than written (zero items).
	'editor-ask-plume-error': askPlumeCapture(
		'editor-ask-plume-error',
		json( 200, {
			content:
				'[plume-rewrite]Sorry, I could not make a list from that.[/plume-rewrite]',
		} ),
		( popover ) => popover.locator( '.plume-inline-rewrite__error' ),
		LIST_BLOCK
	),
	// A reply without the marker tags is shown as a message and never written;
	// the author can try again, close or refine.
	'editor-ask-plume-message': askPlumeCapture(
		'editor-ask-plume-message',
		json( 200, {
			content:
				'We tested every recipe three times, in three kitchens, so the timings hold up.',
		} ),
		( popover ) =>
			popover.locator( '[role="status"]', {
				hasText: 'We tested every recipe three times',
			} )
	),
	// A clarification reply: Markdown is rendered (list, bold), nothing to accept.
	'editor-ask-plume-message-clarification': askPlumeCapture(
		'editor-ask-plume-message-clarification',
		json( 200, {
			content:
				'I can shorten your text, but I need clarification on a couple of points:\n\n1. **Which post are you editing?** I do not have access to your posts.\n2. **What picture would you like to add?** I cannot add images.\n\nWhat I can do is shorten this paragraph.',
		} ),
		( popover ) =>
			popover.locator(
				'.plume-inline-rewrite__message-text li strong',
				{ hasText: 'Which post are you editing?' }
			)
	),
	// Preview with a refinement typed but not yet sent.
	'editor-ask-plume-refine': askPlumeCapture(
		'editor-ask-plume-refine',
		MARKED_SHORTER,
		( popover ) => popover.locator( '.plume-inline-diff' ),
		undefined,
		async ( popover ) => {
			await popover
				.getByRole( 'textbox', { name: 'Refine' } )
				.fill( 'Make it more formal' );
		}
	),
	// A refinement answered with a plain refusal: the reply goes under the
	// proposal, and the diff and Accept stay.
	'editor-ask-plume-refine-response': askPlumeCapture(
		'editor-ask-plume-refine-response',
		[
			MARKED_SHORTER,
			json( 200, {
				content:
					"I can't add a picture, but I can suggest a caption for one you add yourself.",
			} ),
		],
		( popover ) => popover.locator( '.plume-inline-diff' ),
		undefined,
		async ( popover ) => {
			await popover
				.getByRole( 'textbox', { name: 'Refine' } )
				.fill( 'Please add a picture.' );
			await popover
				.getByRole( 'button', { name: 'Send refinement' } )
				.click();
			await expect(
				popover.locator( '.plume-inline-rewrite__response', {
					hasText: "I can't add a picture",
				} )
			).toBeVisible( { timeout: READY_TIMEOUT } );
			await expect(
				popover.getByRole( 'button', { name: 'Accept' } )
			).toBeVisible();
		}
	),
	// Second request left pending: the refinement is working.
	'editor-ask-plume-refine-loading': askPlumeCapture(
		'editor-ask-plume-refine-loading',
		[ MARKED_SHORTER, null ],
		( popover ) => popover.locator( '.plume-inline-diff' ),
		undefined,
		async ( popover ) => {
			await popover
				.getByRole( 'textbox', { name: 'Refine' } )
				.fill( 'Make it more formal' );
			await popover
				.getByRole( 'button', { name: 'Send refinement' } )
				.click();
			await expect(
				popover.locator( '[role="status"]', { hasText: 'Working' } )
			).toBeVisible( { timeout: READY_TIMEOUT } );
		}
	),
	'editor-ask-plume-out-of-credits': askPlumeCapture(
		'editor-ask-plume-out-of-credits',
		json( 429, fx.OUT_OF_CREDITS ),
		( popover ) => popover.locator( '.plume-out-of-credits-banner' )
	),

	async calendar( args ) {
		await captureCalendar( args, 'calendar', false );
	},

	async 'calendar-proposals'( args ) {
		await captureCalendar( args, 'calendar-proposals', true );
	},

	async 'activity-review'( args ) {
		await captureActivity(
			args,
			'activity-review',
			'review',
			fx.INBOX_PROPOSALS,
			null,
			async ( page ) => {
				await expect( page.locator( '.plume-inbox__card' ) ).toHaveCount(
					2,
					{ timeout: READY_TIMEOUT }
				);
			}
		);
	},

	async 'activity-upcoming'( args ) {
		await captureActivity(
			args,
			'activity-upcoming',
			'upcoming',
			fx.INBOX_EMPTY,
			fx.RUNS_UPCOMING,
			async ( page ) => {
				await expect(
					page.locator( '.plume-activity__row' )
				).toHaveCount( 1, { timeout: READY_TIMEOUT } );
			}
		);
	},

	async 'activity-running'( args ) {
		await captureActivity(
			args,
			'activity-running',
			'running',
			fx.INBOX_EMPTY,
			fx.RUNS_RUNNING,
			async ( page ) => {
				await expect(
					page.locator( '.plume-activity__row' )
				).toHaveCount( 1, { timeout: READY_TIMEOUT } );
			}
		);
	},

	async 'activity-history'( args ) {
		await captureActivity(
			args,
			'activity-history',
			'history',
			fx.INBOX_EMPTY,
			fx.RUNS_HISTORY,
			async ( page ) => {
				await expect(
					page.locator( '.plume-activity__row' )
				).toHaveCount( 2, { timeout: READY_TIMEOUT } );
			}
		);
	},

	async 'palette-admin'( { page, baseURL, testInfo } ) {
		// Aborted so index.php reaches network idle:
		// - the palette's core search loaders for templates, template parts and
		//   patterns, which stayed pending on CI (none match "plume" anyway);
		// - the Events and News widget's admin-ajax load, which makes PHP fetch
		//   wordpress.org feeds when they are not cached yet.
		const log = await prepare( page, {
			baseURL,
			block: [
				( url ) =>
					/^\/wp-json\/wp\/v2\/(templates|template-parts|blocks)\/?$/.test(
						url.pathname
					),
				( url ) => url.pathname.endsWith( '/wp-admin/admin-ajax.php' ),
			],
		} );
		await page.goto( '/wp-admin/index.php' );
		await openPalette( page, 'plume' );
		await expect(
			page.getByRole( 'option', { name: 'Ask Plume' } )
		).toBeVisible( { timeout: READY_TIMEOUT } );
		await expect(
			page.getByRole( 'option', { name: 'Find posts with no SEO fields' } )
		).toBeVisible();
		await shoot( page, testInfo, log, {
			id: 'palette-admin',
			fullPage: false,
		} );
	},

	async 'palette-editor'( { page, baseURL, testInfo } ) {
		// The sidebar may come back open from saved preferences; its chat fetches on mount.
		const log = await prepare( page, {
			baseURL,
			handlers: editorChatHandlers( { list: json( 200, [] ) } ),
		} );
		await page.goto( '/wp-admin/post-new.php' );
		await page.waitForFunction(
			() =>
				// @ts-ignore -- wp is the block editor's global.
				!! window.wp?.data
					?.select( 'core/editor' )
					?.getCurrentPostId?.(),
			null,
			{ timeout: READY_TIMEOUT }
		);
		// Post commands are only offered once the post is saved (not an auto-draft).
		await page.evaluate( async () => {
			// @ts-ignore -- wp is the block editor's global.
			const { dispatch } = window.wp.data;
			const prefs = dispatch( 'core/preferences' );
			prefs?.set( 'core/edit-post', 'welcomeGuide', false );
			prefs?.set( 'core', 'enableChoosePatternModal', false );
			dispatch( 'core/editor' ).editPost( {
				title: 'How we test every recipe',
			} );
			await dispatch( 'core/editor' ).savePost();
		} );
		const modal = page.locator( '.components-modal__frame' );
		if ( await modal.count() ) {
			await page.keyboard.press( 'Escape' );
			await expect( modal ).toHaveCount( 0 );
		}
		await openPalette( page, 'SEO' );
		await expect(
			page.getByRole( 'option', {
				name: 'Write SEO fields for this post',
			} )
		).toBeVisible( { timeout: READY_TIMEOUT } );
		// The block editor rarely reaches network idle (autosave, heartbeat).
		await shoot( page, testInfo, log, {
			id: 'palette-editor',
			fullPage: false,
			networkIdle: false,
		} );
	},
};

for ( const { id, viewports: only } of screens ) {
	// Each viewport project runs only the tests tagged for it (grep in
	// playwright.config.visual.js), so a screen kept at desktop alone leaves
	// no skipped result behind. No list means every viewport.
	const tag = ( only || allViewports.map( ( v ) => v.id ) ).map(
		( v ) => `@${ v }`
	);
	test( id, { tag }, async ( { page, baseURL }, testInfo ) => {
		const capture = CAPTURE[ id ];
		if ( ! capture ) {
			throw new Error(
				`screens.json lists "${ id }" but screens.spec.js has no capture for it.`
			);
		}
		await capture( { page, baseURL: baseURL || '', testInfo } );
	} );
}
