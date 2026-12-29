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
const path = require( 'path' );
const { test, expect } = require( '@playwright/test' );
const { prepare, shoot, json, sseFrame } = require( './stabilise' );
const fx = require( './fixtures' );
const { screens, viewports: allViewports } = require( './screens.json' );

const ADMIN = '/wp-admin/admin.php?page=';
const READY_TIMEOUT = 15_000;

/**
 * GET /usage mock. Plan and usage and the out-of-credits notice read it (the
 * notice for the produced line).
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
 * GET /settings mock. The Settings screen reads it whichever tab is open.
 */
const settingsHandler = {
	method: 'GET',
	route: /^\/settings$/,
	reply: json( 200, fx.SETTINGS ),
};

/**
 * Captures Settings, Plan and usage with the given GET /usage body.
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
	const log = await prepare( page, {
		baseURL,
		handlers: [ settingsHandler, usageHandler( body ) ],
	} );
	await page.goto( `${ ADMIN }plume-settings&tab=usage` );
	await expect( page.locator( '.plume-usage__stats' ) ).toBeVisible( {
		timeout: READY_TIMEOUT,
	} );
	await ready( page );
	await shoot( page, testInfo, log, { id } );
}

/**
 * A Settings tab that saves with one button, opened by its address.
 *
 * @param {Object} args          Screen arguments.
 * @param {string} id            Screen id from screens.json.
 * @param {string} tab           Tab name in the address.
 * @param {string} readyOnScreen Text that shows the tab has drawn.
 */
async function captureSettingsTab(
	{ page, baseURL, testInfo },
	id,
	tab,
	readyOnScreen
) {
	const log = await prepare( page, {
		baseURL,
		handlers: [ settingsHandler ],
	} );
	await page.goto( `${ ADMIN }plume-settings&tab=${ tab }` );
	await expect( page.getByText( readyOnScreen ) ).toBeVisible( {
		timeout: READY_TIMEOUT,
	} );
	await shoot( page, testInfo, log, { id } );
}

/**
 * Captures the Settings "Providers" tab.
 *
 * @param {Object}  args                 Screen arguments.
 * @param {string}  id                   Screen id from screens.json.
 * @param {Object}  [state]              The state to show; the default is a site on Plume credits.
 * @param {?Object} [state.connection]   Replaces `plumeData.connection`, with Claude set up in Connectors.
 * @param {Object}  [state.settings]     Body for GET /settings.
 * @param {?RegExp} [state.chosen]       Name of the connection that must show as picked.
 */
async function captureProviders(
	{ page, baseURL, testInfo },
	id,
	{ connection = null, settings = fx.SETTINGS, chosen = null } = {}
) {
	const log = await prepare( page, {
		baseURL,
		plumeData: connection ? { connection } : {},
		handlers: [
			{
				method: 'GET',
				route: /^\/settings$/,
				reply: json( 200, settings ),
			},
			// Loaded on its own after the settings; without a fixture the
			// capture failed on the unmocked route.
			{
				method: 'GET',
				route: /^\/settings\/connectors$/,
				reply: json(
					200,
					connection ? fx.CLAUDE_CONNECTORS : fx.CONNECTORS
				),
			},
			{
				method: 'GET',
				route: /^\/providers$/,
				reply: json( 200, fx.PROVIDERS ),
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
	await expect( page.locator( '.plume-settings-loading' ) ).toHaveCount( 0 );
	// The connectors answer arrives after the rest of the screen; wait for
	// the link it adds so the shot never catches it half-loaded.
	await expect(
		page.getByRole( 'link', { name: 'Open Connectors' } )
	).toBeVisible( { timeout: READY_TIMEOUT } );
	if ( chosen ) {
		await expect( page.getByRole( 'radio', { name: chosen } ) ).toBeChecked(
			{ timeout: READY_TIMEOUT }
		);
	}
	await shoot( page, testInfo, log, { id } );
}

/**
 * Captures "Plan and usage" in a state pinned server-side by the visual-state
 * mu-plugin (the screen id is the state name). The plan and connection are
 * printed in PHP; the credits above them come from GET /usage.
 *
 * @param {Object}                                    args
 * @param {import('@playwright/test').Page}           args.page
 * @param {string}                                    args.baseURL
 * @param {import('@playwright/test').TestInfo}       args.testInfo
 * @param {string}                                    id    Screen id and server state.
 * @param {Object}                                    usage Body for GET /usage.
 * @param {(page: import('@playwright/test').Page) => Promise<void>} ready Waits for the state.
 * @return {Promise<void>}
 */
async function captureUpgrade(
	{ page, baseURL, testInfo },
	id,
	usage,
	ready
) {
	const log = await prepare( page, {
		baseURL,
		serverState: id,
		handlers: [ settingsHandler, usageHandler( usage ) ],
	} );
	await page.goto( `${ ADMIN }plume-settings&tab=usage` );
	await expect( page.locator( '.plume-usage__stats' ) ).toBeVisible( {
		timeout: READY_TIMEOUT,
	} );
	// The page can hold more than one card (the licence card sits beside the
	// upgrade card), and a locator that matches several fails in strict mode.
	// Waiting for the first one is enough: `ready()` checks the rest.
	await expect(
		page.locator( '#plume-plan .plume-upgrade-card' ).first()
	).toBeVisible( { timeout: READY_TIMEOUT } );
	await ready( page );
	await shoot( page, testInfo, log, { id } );
}

/**
 * Loads Plume Pro's Calendar and Activity screens: sets the cookie that makes the
 * visual-state mu-plugin load them from the checkout with a background skill, which is
 * what switches on Activity and the Calendar's proposals. Call after prepare(), before
 * the first navigation.
 *
 * @param {import('@playwright/test').Page} page
 * @param {string}                          baseURL Site origin.
 * @return {Promise<void>}
 */
async function enableProScreens( page, baseURL ) {
	await page.context().addCookies( [
		{
			name: 'plume_visual_runs',
			value: '1',
			url: new URL( baseURL ).origin,
		},
	] );
}

/**
 * GET /plume-pro/v1/inbox/proposals mock, read by Activity and by the Calendar's proposals.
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
	await enableProScreens( page, baseURL );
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
 *                                                              The route is mocked either way.
 * @return {Promise<void>}
 */
async function captureCalendar( { page, baseURL, testInfo }, id, proposals ) {
	const log = await prepare( page, {
		baseURL,
		// Pro's Calendar always asks for proposals once its engine is on.
		handlers: [
			inboxHandler( proposals ? fx.INBOX_PROPOSALS : fx.INBOX_EMPTY ),
		],
		postLists: { posts: fx.CALENDAR_POSTS, pages: [] },
	} );
	await enableProScreens( page, baseURL );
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
 * Opens the chat home and waits for the recent chats.
 *
 * @param {import('@playwright/test').Page} page
 * @return {Promise<void>}
 */
async function openHome( page ) {
	await page.goto( `${ ADMIN }plume` );
	await expect( page.locator( '.plume-home-recent' ) ).toContainText(
		fx.CONVERSATIONS[ 0 ].title,
		{ timeout: READY_TIMEOUT }
	);
}

/**
 * Waits until the chat has been renamed after its first reply.
 *
 * @param {{seen: string[]}} log Request log from prepare().
 * @return {Promise<void>}
 */
async function expectRenamed( log ) {
	await expect
		.poll( () => log.seen.some( ( key ) => key.startsWith( 'PATCH ' ) ), {
			timeout: READY_TIMEOUT,
		} )
		.toBe( true );
}

/**
 * Fails when the page is wider than the window, which on a phone means the
 * person has to scroll sideways to reach a button.
 *
 * @param {import('@playwright/test').Page} page
 * @return {Promise<void>}
 */
async function expectNoSidewaysScroll( page ) {
	expect(
		await page.evaluate(
			() => document.documentElement.scrollWidth - window.innerWidth
		)
	).toBeLessThanOrEqual( 0 );
}

/**
 * Captures the chat home in one state.
 *
 * @param {Object}                                    args
 * @param {import('@playwright/test').Page}           args.page
 * @param {string}                                    args.baseURL
 * @param {import('@playwright/test').TestInfo}       args.testInfo
 * @param {string}                                    id             Screen id.
 * @param {Object}                                    [state]
 * @param {Object}                                    [state.plumeData] Extra `plumeData` overrides.
 * @param {Array<Object>}                             [state.handlers]  Handlers that win over chatHandlers().
 * @param {(page: import('@playwright/test').Page) => Promise<void>} [state.ready] Waits for the state.
 * @return {Promise<void>}
 */
async function captureHome(
	{ page, baseURL, testInfo },
	id,
	{ plumeData = {}, handlers = [], ready = async () => {} } = {}
) {
	const log = await prepare( page, {
		baseURL,
		plumeData,
		handlers: [ ...handlers, ...chatHandlers( null ) ],
	} );
	await openHome( page );
	await ready( page );
	// The 100dvh app layout has no document scroll: viewport shot.
	await shoot( page, testInfo, log, { id, fullPage: false } );
}

/**
 * Captures the first card. The site itself has made its choice (see
 * visual-setup.js); the card is asked for through `plumeData.connection`.
 *
 * @param {Object}                                    args
 * @param {import('@playwright/test').Page}           args.page
 * @param {string}                                    args.baseURL
 * @param {import('@playwright/test').TestInfo}       args.testInfo
 * @param {string}                                    id         Screen id.
 * @param {Object}                                    connection `plumeData.connection`.
 * @return {Promise<void>}
 */
async function captureConnect( { page, baseURL, testInfo }, id, connection ) {
	// The card requests nothing until a button is pressed.
	const log = await prepare( page, { baseURL, plumeData: { connection } } );
	await page.goto( `${ ADMIN }plume` );
	await expect(
		page.getByRole( 'heading', { name: 'Welcome to Plume' } )
	).toBeVisible( { timeout: READY_TIMEOUT } );
	await shoot( page, testInfo, log, { id } );
}

/**
 * Opens the chat home with the fixture conversations and sends the fixture prompt.
 *
 * @param {import('@playwright/test').Page} page
 * @return {Promise<void>}
 */
async function sendPrompt( page ) {
	await openHome( page );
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
 * @param {(page: import('@playwright/test').Page, log: {seen: string[]}) => Promise<void>} ready Waits for the state.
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
		await ready( page, log );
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
 * Opens the block editor with welcome modals off and the chat beside the post
 * closed, whatever an earlier capture left in the preferences.
 *
 * @param {import('@playwright/test').Page} page  Playwright page.
 * @param {string}                          [url] Editor address; a new post by default.
 * @return {Promise<void>}
 */
async function openEditor( page, url = '/wp-admin/post-new.php' ) {
	await page.goto( url );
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
		prefs?.set( 'plume', 'chatOpen', false );
		prefs?.set( 'plume', 'chatDocked', false );
	} );
	// Any modal still open (welcome guide, pattern chooser) is dismissed.
	const modal = page.locator( '.components-modal__frame' );
	if ( await modal.count() ) {
		await page.keyboard.press( 'Escape' );
		await expect( modal ).toHaveCount( 0 );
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
}

/**
 * Opens the Plume sidebar of a page that has the change box.
 *
 * @param {import('@playwright/test').Page} page Playwright page.
 * @param {string}                          url  Editor address of the page.
 * @return {Promise<import('@playwright/test').Locator>} The sidebar.
 */
async function openEditorSidebar( page, url ) {
	await openEditor( page, url );
	await page.evaluate( () => {
		// @ts-ignore -- wp is the block editor's global.
		const { dispatch } = window.wp.data;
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
	return sidebar;
}

/**
 * Captures a saved chat in one state.
 *
 * @param {Object}                                    args
 * @param {import('@playwright/test').Page}           args.page
 * @param {string}                                    args.baseURL
 * @param {import('@playwright/test').TestInfo}       args.testInfo
 * @param {string}                                    id       Screen id.
 * @param {Array<Object>}                             thread   The chat's messages.
 * @param {Array<Object>}                             handlers Handlers that win over chatHandlers().
 * @param {(page: import('@playwright/test').Page) => Promise<void>} ready Waits for the state.
 * @return {Promise<void>}
 */
async function captureThread(
	{ page, baseURL, testInfo },
	id,
	thread,
	handlers,
	ready,
	options = {}
) {
	const log = await prepare( page, {
		baseURL,
		handlers: [
			{
				method: 'GET',
				route: /^\/conversations\/\d+\/messages$/,
				reply: json( 200, thread ),
			},
			...handlers,
			...chatHandlers( null ),
		],
	} );
	await page.goto( `${ ADMIN }plume&chat=${ fx.CONVERSATIONS[ 0 ].id }` );
	await ready( page );
	await shoot( page, testInfo, log, { id, fullPage: false, ...options } );
}

/**
 * Captures the review drawer of a saved chat with a plan waiting.
 *
 * @param {Object}                                    args    As captureThread().
 * @param {string}                                    id      Screen id.
 * @param {Object}                                    plan    The pending plan.
 * @param {Object}                                    preview What applying it would save.
 * @param {(drawer: import('@playwright/test').Locator) => Promise<void>} ready Waits for the state.
 * @return {Promise<void>}
 */
async function captureReview( args, id, plan, preview, ready ) {
	await captureThread(
		args,
		id,
		fx.CHAT_THREAD,
		[
			{
				method: 'GET',
				route: /^\/conversations\/\d+\/pending-plan$/,
				reply: json( 200, { pending_plan: plan } ),
			},
			{
				method: 'GET',
				route: new RegExp( `^/plans/${ plan.id.replace( /[.*+?^${}()|[\]\\]/g, '\\$&' ) }/preview$` ),
				reply: json( 200, preview ),
			},
		],
		( page ) => ready( page.locator( '.plume-review-drawer' ) )
	);
}

/**
 * Captures a saved chat with a new post waiting beside it.
 *
 * @param {Object}                                                args   As captureThread().
 * @param {string}                                                id     Screen id.
 * @param {(page: import('@playwright/test').Page) => Promise<void>} [then] What to do once the draft shows.
 * @param {Object}                                                [options] Passed on to shoot().
 * @return {Promise<void>}
 */
async function captureDraft( args, id, then, options ) {
	await captureThread(
		args,
		id,
		fx.CHAT_THREAD,
		[
			{
				method: 'GET',
				route: /^\/conversations\/\d+\/pending-plan$/,
				reply: json( 200, { pending_plan: fx.PLAN_CREATE } ),
			},
			{
				method: 'GET',
				route: new RegExp( `^/plans/${ fx.PLAN_CREATE.id }/preview$` ),
				reply: json( 200, fx.PLAN_CREATE_PREVIEW ),
			},
		],
		async ( page ) => {
			await expect(
				page.getByRole( 'region', { name: 'Draft preview' } )
			).toContainText( 'every loaf is shaped by hand', {
				ignoreCase: true,
				timeout: READY_TIMEOUT,
			} );
			await then?.( page );
		},
		options
	);
}

/** Number of Plume designs shown as small thumbnails in the designer. */
const DESIGN_COUNT = 3;

/**
 * Waits until the designer's sample pages are drawn: one small one for each of
 * Plume's designs and the large one. A sample that cannot be shown is left out
 * by the designer, so a missing one fails the shot.
 *
 * @param {import('@playwright/test').Locator} dialog The designer.
 * @return {Promise<void>}
 */
async function expectSamples( dialog ) {
	const small = dialog.locator( '.plume-sample-thumb iframe' );
	await expect( small ).toHaveCount( DESIGN_COUNT, { timeout: READY_TIMEOUT } );
	// Each is hidden until its page has arrived and can be shown. No scrolling
	// to them: that moves the dialog's title out of the shot.
	for ( const frame of await small.all() ) {
		await expect( frame ).toBeVisible( { timeout: READY_TIMEOUT } );
	}
	await expect(
		dialog.locator( '.plume-sample__page iframe' ).first()
	).toBeVisible( { timeout: READY_TIMEOUT } );
	await expect
		.poll(
			() =>
				dialog.evaluate( ( element ) =>
					Array.from( element.querySelectorAll( 'iframe' ) ).every(
						( frame ) =>
							frame.contentDocument?.fonts.status === 'loaded'
					)
				),
			{ timeout: READY_TIMEOUT }
		)
		.toBe( true );
}

/**
 * Opens the fixed draft page in the editor, with its design, the change box and
 * the checks in the sidebar.
 *
 * @param {Object}                          args
 * @param {import('@playwright/test').Page} args.page
 * @param {string}                          args.baseURL
 * @param {Array<Object>}                   [handlers] Extra prepare() handlers.
 * @return {Promise<{log: Object, sidebar: import('@playwright/test').Locator}>}
 */
async function openDraftPage( { page, baseURL }, handlers = [] ) {
	const log = await prepare( page, {
		baseURL,
		plumeData: fx.EDITOR_PAGE_DATA,
		handlers: [
			{
				method: 'GET',
				route: /^\/page-changes\/\d+\/earlier$/,
				reply: json( 200, { content: null } ),
			},
			...handlers,
		],
	} );
	const sidebar = await openEditorSidebar(
		page,
		`/wp-admin/post.php?post=${ fx.DRAFT_PAGE_ID }&action=edit`
	);
	await expect(
		sidebar.getByRole( 'textbox', {
			name: 'Ask Plume to change this page',
		} )
	).toBeVisible( { timeout: READY_TIMEOUT } );
	await expect(
		sidebar.getByRole( 'button', { name: /Change design$/ } )
	).toBeVisible();
	await expect(
		page
			.frameLocator( 'iframe[name="editor-canvas"]' )
			.getByText( 'Fresh bread every weekend' )
	).toBeVisible( { timeout: READY_TIMEOUT } );
	return { log, sidebar };
}

/**
 * Mocks what the chat beside the post asks for: the site's chat data, the
 * post's conversations, then a thread.
 *
 * @param {Object}  replies
 * @param {?Object} [replies.screen]   Reply for GET /chat-screen instead of the server's own (null: never answers).
 * @param {Object}  replies.list       Reply for GET /conversations.
 * @param {?Object} [replies.messages] Reply for GET /conversations/{id}/messages.
 * @return {Array<Object>} prepare() handlers.
 */
const editorChatHandlers = ( { screen, list, messages = json( 200, [] ) } ) => [
	{
		method: 'GET',
		route: /^\/chat-screen$/,
		...( screen === undefined ? { pass: true } : { reply: screen } ),
	},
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
 * Builds a capture of the chat beside a new post: a column on a laptop, a box
 * under the post on a phone.
 *
 * @param {string}   id      Screen id.
 * @param {Object}   replies editorChatHandlers() replies.
 * @param {Function} ready   async ( column, page ) => brings up and waits for the state.
 * @return {Function} The capture.
 */
const editorChatCapture =
	( id, replies, ready ) =>
	async ( { page, baseURL, testInfo } ) => {
		const log = await prepare( page, {
			baseURL,
			handlers: editorChatHandlers( replies ),
		} );
		await openEditor( page );
		await page.evaluate( () => {
			// @ts-ignore -- wp is the block editor's global.
			const prefs = window.wp.data.dispatch( 'core/preferences' );
			prefs.set( 'plume', 'chatOpen', true );
			prefs.set( 'plume', 'chatDocked', true );
		} );
		await ready( page.locator( '#plume-chat-column' ), page );
		// The block editor rarely reaches network idle (autosave, heartbeat).
		await shoot( page, testInfo, log, {
			id,
			fullPage: false,
			networkIdle: false,
		} );
	};

/**
 * Waits for text in the chat beside the post.
 *
 * @param {import('@playwright/test').Locator} locator What must be visible.
 * @return {Promise<void>}
 */
const shown = ( locator ) =>
	expect( locator ).toBeVisible( { timeout: READY_TIMEOUT } );

/**
 * Mocks the throwaway conversation behind an Ask Plume request.
 *
 * @param {?Object|Array<?Object>} reply Reply for POST /conversations/7/messages
 *        (null: never answers; an array is served one entry per request).
 * @return {Array<Object>} prepare() handlers, with the post chat's own.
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
 * Builds on openEditor()'s post-new setup, then inserts the block with
 * fixed text so the diff is the same on every run.
 *
 * @param {import('@playwright/test').Page} page  Playwright page.
 * @param {string}                          name  Block name.
 * @param {Object}                          attrs Block attributes.
 * @param {Array<Object>}                   inner Inner blocks as [ name, attributes ] pairs.
 * @return {Promise<import('@playwright/test').Locator>} The popover.
 */
async function openInlineRewrite( page, name, attrs, inner = [] ) {
	await openEditor( page );
	// On a phone an open sidebar fills the screen and hides the canvas and its
	// block toolbar, so close it before selecting the block.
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
 * Waits until that many frames are shown and have their fonts.
 *
 * @param {import('@playwright/test').Page}    page
 * @param {import('@playwright/test').Locator} frames The iframes.
 * @param {number}                             count  How many.
 * @return {Promise<void>}
 */
async function expectFrames( page, frames, count ) {
	await expect( frames ).toHaveCount( count, { timeout: READY_TIMEOUT } );
	for ( const frame of await frames.all() ) {
		await expect( frame ).toBeVisible( { timeout: READY_TIMEOUT } );
	}
	await expect
		.poll(
			() =>
				page.evaluate( () =>
					Array.from( document.querySelectorAll( 'iframe' ) ).every(
						( frame ) =>
							'complete' === frame.contentDocument?.readyState &&
							'loaded' === frame.contentDocument.fonts.status
					)
				),
			{ timeout: READY_TIMEOUT }
		)
		.toBe( true );
}

/*
 * The set-up of a site that has pages, built on step 1's fixtures. "Today" is a
 * fixed page of the same kind in another look, so it reads as the old site.
 */
const todayUrl = ( slug ) =>
	`/?plume_visual_page=${ slug }&plume_look=editorial`;

const { pages: NEW_SITE_PAGES } = fx.SETUP_STATES.check;

/**
 * A page that gets a new version, from one of step 1's pages.
 *
 * @param {number} index Which of them.
 * @param {string} slug  Which fixed page shows it today.
 * @param {Object} more  Overrides.
 * @return {Object} As the state holds it.
 */
const newVersion = ( index, slug, more = {} ) => ( {
	...NEW_SITE_PAGES[ index ],
	to_check: [],
	contacts: [],
	mode: 'replace',
	loses: [],
	links_left: [],
	figures: [],
	problem: '',
	cost: { low: 4, high: 8 },
	today_url: todayUrl( slug ),
	...more,
} );

const VERSIONS = [
	newVersion( 0, 'home', { path: '/' } ),
	newVersion( 1, 'services', { loses: [ 'map' ] } ),
	newVersion( 2, 'about', { links_left: [ 'Price list' ] } ),
];

// Planned, so it has today's picture only.
const planned = ( page ) => ( {
	...page,
	state: 'planned',
	hash: '',
	frame_url: '',
	open_url: '',
	edit_url: '',
} );

const OLD_SITE = {
	...fx.SETUP_STATES.start,
	kind: 'existing',
	view_url: todayUrl( 'home' ),
	read: false,
	understood: false,
	found: [],
	lead: '',
	others: {},
	language: '',
	site: {
		can_read: true,
		home_note: '',
		pages: [ 'Home', 'Services', 'About' ].map( ( title ) => ( {
			title,
			url: todayUrl( title.toLowerCase() ),
		} ) ),
		estimate: { low: 3, high: 5 },
		plan_estimate: { low: 2, high: 2 },
	},
};

const OLD_SITE_READ = {
	...OLD_SITE,
	read: true,
	lead: 'p1',
	sentence: fx.SETUP_STATES.design.sentence,
};

const OLD_SITE_CHOSEN = { ...OLD_SITE_READ, understood: true, spent: 9 };

const OLD_SITE_WRITTEN = {
	...OLD_SITE_CHOSEN,
	step: 'check',
	spent: 31,
	front: { offer: false, ticked: false, warning: '' },
	menu: { status: 'none', reason: '', url: '', ticked: false },
	pages: VERSIONS,
};

const EXISTING_STATES = {
	read: OLD_SITE,
	understood: {
		...OLD_SITE_READ,
		pages: [ planned( VERSIONS[ 0 ] ) ],
		found: [
			[ 'story', 'How it started', 'A nursery on Marsh Lane.', 'about' ],
			[ 'phone', 'Phone', '01353 000000', 'services' ],
		].map( ( [ id, label, value, slug ] ) => ( {
			id,
			label,
			value,
			from: {
				title: slug === 'about' ? 'About' : 'Services',
				url: todayUrl( slug ),
			},
		} ) ),
	},
	design: { ...OLD_SITE_CHOSEN, step: 'design', pages: [ VERSIONS[ 0 ] ] },
	pages: {
		...OLD_SITE_CHOSEN,
		step: 'pages',
		estimate: { low: 6, high: 16 },
		others: {
			count: 2,
			builder: { title: 'Shop', count: 1, name: 'Elementor' },
		},
		pages: [
			VERSIONS[ 0 ],
			planned( VERSIONS[ 1 ] ),
			planned( { ...VERSIONS[ 2 ], loses: [ 'gallery' ] } ),
			{
				...planned( NEW_SITE_PAGES[ 3 ] ),
				mode: 'create',
				purpose: 'Address, opening hours and email',
				to_check: [],
				contacts: [],
				today_url: '',
			},
		],
	},
	check: {
		...OLD_SITE_WRITTEN,
		pages: [
			...VERSIONS.slice( 0, 2 ),
			// A new version with a detail missing is not drawn yet.
			{
				...VERSIONS[ 2 ],
				to_check: [
					{ label: 'Email address', text: '[email address]' },
				],
				hash: 'undrawn-p3',
				frame_url: '',
				open_url: '',
			},
		],
	},
	publish: OLD_SITE_WRITTEN,
};

/**
 * Captures the new site set-up at one step. The state is a fixture, and the
 * visual-state mu-plugin loads the screen and draws the pages in its frames.
 *
 * @param {Object}                                    args
 * @param {import('@playwright/test').Page}           args.page
 * @param {string}                                    args.baseURL
 * @param {import('@playwright/test').TestInfo}       args.testInfo
 * @param {string}                                    id    Screen id.
 * @param {string|Object}                             state Key of fx.SETUP_STATES, or a state.
 * @param {(page: import('@playwright/test').Page) => Promise<void>} ready Waits for the step.
 * @return {Promise<void>}
 */
async function captureSetup( { page, baseURL, testInfo }, id, state, ready ) {
	const log = await prepare( page, {
		baseURL,
		handlers: [
			{
				method: 'GET',
				route: /^\/site-setup$/,
				reply: json(
					200,
					'string' === typeof state
						? fx.SETUP_STATES[ state ]
						: state
				),
			},
		],
	} );
	await page.context().addCookies( [
		{
			name: 'plume_visual_setup',
			value: '1',
			url: new URL( baseURL ).origin,
		},
	] );
	await page.goto( `${ ADMIN }plume-site-setup` );
	await ready( page );
	// `ready` has waited for the pictures. Their frames are swapped as they load, after which
	// Playwright sometimes never reports the network as idle.
	await shoot( page, testInfo, log, {
		id,
		fullPage: false,
		networkIdle: false,
	} );
}

/**
 * Waits for a heading of the set-up's left side.
 *
 * @param {import('@playwright/test').Page} page
 * @param {string}                          name Heading.
 * @return {Promise<void>}
 */
const expectHeading = ( page, name ) =>
	expect( page.getByRole( 'heading', { level: 1, name } ) ).toBeVisible( {
		timeout: READY_TIMEOUT,
	} );

/**
 * Waits for the blurred example page beside the first questions.
 *
 * @param {import('@playwright/test').Page} page
 * @return {Promise<void>}
 */
async function expectExamplePage( page ) {
	await expect( page.locator( '.plume-setup-shape.is-sample' ) ).toBeVisible(
		{
			timeout: READY_TIMEOUT,
		}
	);
	await expectFrames( page, page.locator( '.plume-setup-shape__page' ), 1 );
}

/**
 * Waits for the large picture of the site.
 *
 * @param {import('@playwright/test').Page} page
 * @param {number}                          [pictures] Small pictures that must show too.
 * @return {Promise<void>}
 */
async function expectSite( page, pictures = 0 ) {
	await expectFrames(
		page,
		page.locator(
			'.plume-setup-frame__page iframe, .plume-setup-thumb iframe'
		),
		1 + pictures
	);
}

/**
 * Waits for today's page in the frame. Its footer sits at the lower edge of the
 * shot and was painted in some runs only, so it is left out.
 *
 * @param {import('@playwright/test').Page} page
 * @return {Promise<void>}
 */
async function expectToday( page ) {
	await expectSite( page );
	await page
		.frameLocator( '.plume-setup-frame__page iframe' )
		.locator( 'footer' )
		.evaluate( ( footer ) => {
			footer.style.visibility = 'hidden';
		} );
}

/**
 * Per-screen capture steps, keyed by screen id. Each returns after the
 * screenshot is written.
 *
 * @type {Record<string, (args: {page: import('@playwright/test').Page, baseURL: string, testInfo: import('@playwright/test').TestInfo}) => Promise<void>>}
 */
const CAPTURE = {
	// The card Plume Pro puts on the chat home of an empty site.
	async 'setup-home'( args ) {
		// wp-env maps the checkout to a plugin folder of the same name.
		const plugin = path.basename(
			path.resolve( __dirname, '../../../..' )
		);
		await captureHome( args, 'setup-home', {
			plumeData: {
				links: {
					...fx.PLUME_DATA.links,
					card: {
						title: 'Set up my new site',
						text: '',
						url: '/wp-admin/admin.php?page=plume-site-setup',
						image: `/wp-content/plugins/${ plugin }/plume-pro/assets/img/site-setup-card.webp`,
					},
				},
			},
			ready: async ( page ) => {
				await expect(
					page.locator( '.plume-home-card img' )
				).toBeVisible( { timeout: READY_TIMEOUT } );
			},
		} );
	},

	async 'setup-start'( args ) {
		await captureSetup( args, 'setup-start', 'start', async ( page ) => {
			await expectHeading( page, 'Tell me about your business' );
			await expectExamplePage( page );
		} );
	},

	async 'setup-question'( args ) {
		await captureSetup(
			args,
			'setup-question',
			'question',
			async ( page ) => {
				await expectHeading( page, 'What should visitors do first?' );
				await expectExamplePage( page );
			}
		);
	},

	async 'setup-design'( args ) {
		await captureSetup( args, 'setup-design', 'design', async ( page ) => {
			await expectHeading( page, 'Which design suits you?' );
			await expect(
				page.getByRole( 'button', { name: 'Adjust' } )
			).toBeVisible( { timeout: READY_TIMEOUT } );
			await expectSite( page, 3 );
		} );
	},

	async 'setup-pages'( args ) {
		await captureSetup( args, 'setup-pages', 'pages', async ( page ) => {
			await expectHeading( page, 'Your pages' );
			await expectFrames(
				page,
				page.locator( '.plume-setup-thumb iframe' ),
				1
			);
		} );
	},

	async 'setup-check'( args ) {
		await captureSetup( args, 'setup-check', 'check', async ( page ) => {
			await expectHeading( page, 'Walk through your site' );
			await expectSite( page );
		} );
	},

	async 'setup-publish'( args ) {
		await captureSetup( args, 'setup-publish', 'check', async ( page ) => {
			await page
				.getByRole( 'button', { name: 'Get ready to publish' } )
				.click();
			await expectHeading( page, 'What changes when you publish' );
			await expectSite( page );
		} );
	},

	async 'setup-live'( args ) {
		await captureSetup( args, 'setup-live', 'live', async ( page ) => {
			await expectHeading( page, 'Your site is live' );
			await expectSite( page );
		} );
	},

	// The set-up of a site that has pages.
	async 'setup-old-read'( args ) {
		await captureSetup(
			args,
			'setup-old-read',
			EXISTING_STATES.read,
			async ( page ) => {
				await expectHeading( page, 'Shall I read your site first?' );
				await expectToday( page );
			}
		);
	},

	async 'setup-old-understood'( args ) {
		await captureSetup(
			args,
			'setup-old-understood',
			EXISTING_STATES.understood,
			async ( page ) => {
				await expectHeading( page, 'Here is what I understood' );
				await expectToday( page );
			}
		);
	},

	async 'setup-old-design'( args ) {
		await captureSetup(
			args,
			'setup-old-design',
			EXISTING_STATES.design,
			async ( page ) => {
				await expectHeading( page, 'Which design suits you?' );
				await expect(
					page.getByRole( 'button', { name: 'Today' } )
				).toBeVisible( { timeout: READY_TIMEOUT } );
				await expectSite( page, 3 );
			}
		);
	},

	async 'setup-old-pages'( args ) {
		await captureSetup(
			args,
			'setup-old-pages',
			EXISTING_STATES.pages,
			async ( page ) => {
				await expectHeading( page, 'Your pages' );
				// The added page has no picture until it is written.
				await expectFrames(
					page,
					page.locator( '.plume-setup-thumb iframe' ),
					3
				);
			}
		);
	},

	async 'setup-old-check'( args ) {
		await captureSetup(
			args,
			'setup-old-check',
			EXISTING_STATES.check,
			async ( page ) => {
				await expectHeading( page, 'Walk through your site' );
				await expectSite( page );
			}
		);
	},

	async 'setup-old-publish'( args ) {
		await captureSetup(
			args,
			'setup-old-publish',
			EXISTING_STATES.publish,
			async ( page ) => {
				await page
					.getByRole( 'button', { name: 'Get ready to publish' } )
					.click();
				await expectHeading( page, 'What changes when you publish' );
				await expectSite( page );
			}
		);
	},

	async connect( args ) {
		await captureConnect( args, 'connect', fx.CONNECT );
	},

	async 'connect-not-admin'( args ) {
		await captureConnect( args, 'connect-not-admin', {
			...fx.CONNECT,
			canChoose: false,
		} );
	},

	async home( args ) {
		await captureHome( args, 'home' );
	},

	async 'home-write-open'( args ) {
		await captureHome( args, 'home-write-open', {
			ready: async ( page ) => {
				await page
					.getByRole( 'button', { name: 'Write', exact: true } )
					.click();
				await expect(
					page.getByRole( 'menuitem', { name: 'Draft an outline' } )
				).toBeVisible();
			},
		} );
	},

	// No posts: the first list is already open.
	async 'home-empty-site'( args ) {
		await captureHome( args, 'home-empty-site', {
			handlers: [
				{
					method: 'GET',
					route: /^\/content-gaps$/,
					reply: json( 200, fx.CONTENT_GAPS_NO_POSTS ),
				},
			],
			ready: async ( page ) => {
				await expect(
					page.getByRole( 'menuitem', { name: 'Draft an outline' } )
				).toBeVisible( { timeout: READY_TIMEOUT } );
			},
		} );
	},

	async 'home-out-of-credits'( args ) {
		await captureHome( args, 'home-out-of-credits', {
			plumeData: fx.OUT_OF_CREDITS_DATA,
			// The notice fetches GET /usage for its produced line (admin only).
			handlers: [ usageHandler() ],
			ready: async ( page ) => {
				await expect(
					page.locator( '.plume-out-of-credits-banner' )
				).toContainText( 'This month on this site:', {
					timeout: READY_TIMEOUT,
				} );
			},
		} );
	},

	async 'home-unreachable'( args ) {
		await captureHome( args, 'home-unreachable', {
			plumeData: fx.UNREACHABLE_DATA,
			ready: async ( page ) => {
				await expect(
					page.getByRole( 'button', { name: 'Try again' } )
				).toBeVisible();
			},
		} );
	},

	async history( args ) {
		await captureHome( args, 'history', {
			ready: async ( page ) => {
				await page
					.getByRole( 'button', { name: 'History', exact: true } )
					.click();
				await expect(
					page.locator( '.plume-conv-list' )
				).toContainText( fx.CONVERSATIONS[ 2 ].title );
			},
		} );
	},

	async chat( args ) {
		await captureThread( args, 'chat', fx.CHAT_THREAD, [], ( page ) =>
			expect(
				page.locator( '.plume-bubble--ai .plume-bubble__content' )
			).toContainText( 'Launch post outline', { timeout: READY_TIMEOUT } )
		);
	},

	async designer( { page, baseURL, testInfo } ) {
		const log = await prepare( page, {
			baseURL,
			handlers: [
				// The sample pages' addresses are signed, so PHP gives them.
				{ method: 'GET', route: /^\/design-choice$/, pass: true },
				...chatHandlers( null ),
			],
		} );
		await openHome( page );
		await page.getByRole( 'button', { name: /Change design$/ } ).click();
		const dialog = page.getByRole( 'dialog', { name: 'Choose a design' } );
		await expect( dialog ).toBeVisible( { timeout: READY_TIMEOUT } );
		await expectSamples( dialog );
		await shoot( page, testInfo, log, {
			id: 'designer',
			fullPage: false,
		} );
	},

	async 'chat-page'( args ) {
		await captureThread(
			args,
			'chat-page',
			fx.PAGE_CARD_THREAD,
			[
				{
					method: 'GET',
					route: /^\/pages\/[a-z0-9]{24}$/,
					reply: json( 200, fx.PAGE_CARD_STATE ),
				},
			],
			( page ) =>
				expect(
					page
						.frameLocator( '.plume-page-card__preview iframe' )
						.getByRole( 'heading' )
				).toBeVisible( { timeout: READY_TIMEOUT } )
		);
	},

	async 'chat-page-change'( args ) {
		await captureThread(
			args,
			'chat-page-change',
			fx.EDIT_CARD_THREAD,
			[],
			( page ) =>
				expect(
					page.getByRole( 'link', {
						name: 'Open the page and apply it',
					} )
				).toBeVisible( { timeout: READY_TIMEOUT } )
		);
	},

	async 'review-update'( args ) {
		await captureReview(
			args,
			'review-update',
			fx.PLAN_UPDATE,
			fx.PLAN_UPDATE_PREVIEW,
			( drawer ) =>
				expect(
					drawer.locator( '.plume-review-drawer__length' )
				).toContainText( 'after this change', {
					timeout: READY_TIMEOUT,
				} )
		);
	},

	async 'chat-draft'( args ) {
		await captureDraft( args, 'chat-draft' );
	},

	async 'chat-draft-menu'( args ) {
		await captureDraft(
			args,
			'chat-draft-menu',
			async ( page ) => {
				await page
					.getByRole( 'button', { name: 'More ways to save' } )
					.click();
				await expect(
					page.getByRole( 'menuitem', { name: 'Publish now' } )
				).toBeVisible( { timeout: READY_TIMEOUT } );
			},
			{ keepFocus: true }
		);
	},

	async 'chat-draft-tab'( args ) {
		await captureDraft( args, 'chat-draft-tab', async ( page ) => {
			await page.getByRole( 'tab', { name: 'Chat' } ).click();
			await expect(
				page.locator( '.plume-composer__input' )
			).toBeVisible( { timeout: READY_TIMEOUT } );
		} );
	},

	async 'editor-page'( args ) {
		const { log } = await openDraftPage( args );
		// The block editor rarely reaches network idle (autosave, heartbeat).
		await shoot( args.page, args.testInfo, log, {
			id: 'editor-page',
			fullPage: false,
			networkIdle: false,
		} );
	},

	async 'editor-page-changed'( args ) {
		const { log, sidebar } = await openDraftPage( args, [
			{
				method: 'POST',
				route: /^\/page-changes\/\d+$/,
				reply: json( 200, fx.PAGE_CHANGE_REPLY ),
			},
		] );
		await sidebar
			.getByRole( 'textbox', { name: 'Ask Plume to change this page' } )
			.fill( fx.PAGE_CHANGE_REQUEST );
		await sidebar
			.getByRole( 'button', { name: 'Make the change' } )
			.click();
		const result = sidebar.locator( '.plume-page-change__result' );
		await expect( result ).toContainText( 'What changed', {
			timeout: READY_TIMEOUT,
		} );
		// A change that could not be applied shows a warning instead.
		await expect( sidebar.locator( '.components-notice' ) ).toHaveCount(
			0
		);
		await result.scrollIntoViewIfNeeded();
		await shoot( args.page, args.testInfo, log, {
			id: 'editor-page-changed',
			fullPage: false,
			networkIdle: false,
		} );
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
		// The title PATCH follows the reply; shoot after the chat is renamed.
		await expectRenamed( log );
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
		// Two groups of steps share this box. The offer for another post is
		// drawn later, once the site has been counted again, so wait for both.
		const steps = page.locator( '.plume-bubble__next-steps' );
		for ( const text of [ 'SEO fields saved', 'Write SEO details for' ] ) {
			await expect( steps ).toContainText( text, {
				timeout: READY_TIMEOUT,
			} );
		}
		await expectRenamed( log );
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
		async ( page, log ) => {
			await expect( page.locator( '.plume-stream-note--stopped' ) ).toHaveText(
				'Stopped',
				{ timeout: READY_TIMEOUT }
			);
			await expectRenamed( log );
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
		await expectNoSidewaysScroll( page );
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
		await expectNoSidewaysScroll( page );
		await shoot( page, testInfo, log, { id: 'images' } );
	},

	// A post's work area with two images and one chosen. generate is mocked: no
	// model call.
	async 'images-work-area'( { page, baseURL, testInfo } ) {
		// The page asks for both pictures at once and lists them as they arrive,
		// so the second reply waits until the first picture is on screen.
		const [ first, second ] = fx.IMAGE_DRAFTS.map( ( body ) =>
			json( 200, body )
		);
		let sendSecond;
		const firstShown = new Promise( ( resolve ) => {
			sendSecond = resolve;
		} );
		const log = await prepare( page, {
			baseURL,
			plumeData: fx.IMAGES_READY_DATA,
			postLists: { posts: fx.POSTS, pages: fx.PAGES },
			handlers: [
				{
					method: 'POST',
					route: /^\/images\/generate$/,
					replies: [ first, { ...second, after: firstShown } ],
				},
			],
		} );
		await page.goto( `${ ADMIN }plume-images&post=12` );
		await page
			.getByRole( 'textbox', { name: 'What should the image show?' } )
			.fill( 'A kitchen table with a bowl of fresh herbs' );
		await page
			.getByRole( 'button', { name: 'Generate', exact: true } )
			.click();
		await expect(
			page.getByRole( 'radio', { name: 'Image 1' } )
		).toBeVisible( { timeout: READY_TIMEOUT } );
		sendSecond();
		await page.getByRole( 'radio', { name: 'Image 2' } ).waitFor();
		await page.getByRole( 'radio', { name: 'Image 1' } ).check();
		await expectNoSidewaysScroll( page );
		await shoot( page, testInfo, log, { id: 'images-work-area' } );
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

	// Post 12 has a saved meta title, so Generate asks before writing over it. The
	// empty fields show no saved value. generate is mocked: no model call.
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
		await page.getByRole( 'button', { name: 'Write new' } ).click();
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
		await captureUpgrade(
			args,
			'upgrade',
			{ ...fx.USAGE_WITH_BREAKDOWN, tier: 'free', tier_label: 'Free' },
			async ( page ) => {
				const plan = page.locator( '#plume-plan' );
				await expect( plan ).toContainText( 'Free' );
				await expect(
					plan
						.locator( 'tr' )
						.filter( { hasText: 'Service connection' } )
						.locator( '.plume-status--active' )
				).toContainText( 'Connected' );
			}
		);
	},

	async 'upgrade-out-of-credits'( args ) {
		await captureUpgrade(
			args,
			'upgrade-out-of-credits',
			{
				...fx.USAGE_WITH_BREAKDOWN,
				tier: 'free',
				tier_label: 'Free',
				used: 100,
				limit: 100,
				remaining: 0,
				is_low: true,
			},
			async ( page ) => {
				await expect(
					page.locator( '.plume-progress' )
				).toBeVisible();
			}
		);
	},

	async settings( args ) {
		await captureProviders( args, 'settings' );
	},

	// A site that writes with its own saved Claude key, with Claude also connected
	// in WordPress: the three-way choice of connection.
	async 'settings-saved-key'( args ) {
		await captureProviders( args, 'settings-saved-key', {
			connection: fx.SAVED_KEY_CONNECTION,
			settings: fx.SAVED_KEY_SETTINGS,
			chosen: /My saved key/,
		} );
	},

	// Chat on the Claude account connected in WordPress, with its model choice.
	async 'settings-claude'( args ) {
		await captureProviders( args, 'settings-claude', {
			connection: fx.CLAUDE_CONNECTION,
			chosen: /My own Claude account/,
		} );
	},

	async 'settings-voice'( args ) {
		await captureSettingsTab(
			args,
			'settings-voice',
			'voice',
			'Site Voice & Persona'
		);
	},

	async 'settings-features'( args ) {
		await captureSettingsTab(
			args,
			'settings-features',
			'features',
			'These two apply as soon as you change them.'
		);
	},

	'editor-chat': editorChatCapture(
		'editor-chat',
		{ list: json( 200, [] ) },
		( column ) => shown( column.locator( '.plume-composer__input' ) )
	),
	'editor-chat-resumed': editorChatCapture(
		'editor-chat-resumed',
		{
			list: json( 200, fx.EDITOR_CONVERSATIONS ),
			messages: json( 200, fx.EDITOR_MESSAGES ),
		},
		async ( column, page ) => {
			// On a phone only the box shows until it is pulled up.
			const handle = column.locator( '.plume-chat-handle' );
			await shown( column.locator( '.plume-composer__input' ) );
			if ( await handle.count() ) {
				await handle.click();
			}
			await shown( page.getByText( 'Twelve weeknight recipes' ) );
		}
	),
	'editor-chat-history': editorChatCapture(
		'editor-chat-history',
		{
			list: json( 200, fx.EDITOR_CONVERSATIONS ),
			messages: json( 200, fx.EDITOR_MESSAGES ),
		},
		async ( column ) => {
			await column.getByRole( 'button', { name: 'History' } ).click();
			await shown( column.locator( '.plume-history-panel' ) );
		}
	),
	'editor-chat-error': editorChatCapture(
		'editor-chat-error',
		{
			screen: json( 500, fx.EDITOR_CHAT_ERROR ),
			list: json( 200, [] ),
		},
		( column ) => shown( column.getByRole( 'alert' ) )
	),
	// Chat data that never answers keeps the loading wheel up.
	'editor-chat-loading': editorChatCapture(
		'editor-chat-loading',
		{ screen: null, list: json( 200, [] ) },
		( column ) => shown( column.locator( '.components-spinner' ) )
	),

	async 'editor-post-settings'( { page, baseURL, testInfo } ) {
		const log = await prepare( page, { baseURL } );
		await openEditor( page );
		await page.evaluate( () => {
			// @ts-ignore -- wp is the block editor's global.
			const { data } = window.wp;
			data.dispatch( 'core/interface' ).enableComplementaryArea(
				'core',
				'edit-post/document'
			);
			const panel = 'plume/plume-seo';
			if ( ! data.select( 'core/editor' ).isEditorPanelOpened( panel ) ) {
				data.dispatch( 'core/editor' ).toggleEditorPanelOpened( panel );
			}
		} );
		const seo = page.getByRole( 'button', { name: 'SEO', exact: true } );
		await shown( seo );
		await seo.evaluate( ( button ) =>
			button.closest( '.components-panel__body' ).scrollIntoView()
		);
		await shoot( page, testInfo, log, {
			id: 'editor-post-settings',
			fullPage: false,
			networkIdle: false,
		} );
	},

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
			page.getByRole( 'option', { name: 'Chat with Plume' } )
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
		// An earlier capture can leave the chat box docked on a phone.
		const log = await prepare( page, {
			baseURL,
			handlers: editorChatHandlers( { list: json( 200, [] ) } ),
		} );
		await openEditor( page );
		// Post commands are only offered once the post is saved (not an auto-draft).
		await page.evaluate( async () => {
			// @ts-ignore -- wp is the block editor's global.
			const { dispatch } = window.wp.data;
			dispatch( 'core/editor' ).editPost( {
				title: 'How we test every recipe',
			} );
			await dispatch( 'core/editor' ).savePost();
		} );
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
