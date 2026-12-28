/**
 * Frozen fixtures for the PR screenshot capture.
 *
 * Every value is fixed (no `new Date()`, no random ids) so two captures of the
 * same code give byte-identical PNGs.
 *
 * SERVER_STATE — server-rendered values that depend on the site tier or on a
 * stored API key, and how each is pinned so PR and baseline runs agree:
 *
 * | Value                                   | Source                              | Pinned by |
 * |-----------------------------------------|-------------------------------------|-----------|
 * | Plan and usage, free plan               | TierStatusPage.php (tier)           | visual-setup.js: plume_site_tier = pro_managed, except the two plan shots, where the cookie-gated mu-plugin forces free |
 * | Plan section tier, token, used, limit   | TierStatusPage.php, UsageTracker, SiteRegistration | mu-plugins/plume-visual-state.php (cookie plume_visual_state) |
 * | Plan section "Credits reset on …"       | server clock                        | not pinned: changes on the 1st of each month |
 * | Plan section produced line              | UsageBreakdown::get_cached() (plume_usage_breakdown_last) | mu-plugins/plume-visual-state.php (pre_transient_plume_usage_breakdown_last); month from the server clock |
 * | plumeData.isPaid (every screen)         | TierManager::is_paid()              | site tier + PLUME_DATA override |
 * | plumeData.tier (Settings only)          | TierManager::get_user_tier()        | site tier |
 * | plumeData.defaultProvider (Chat)                     | ChatPage.php, own key vs managed | PLUME_DATA override |
 * | plumeData.siteTitle                     | get_bloginfo( 'name' )              | PLUME_DATA override |
 * | plumeData.imageProvider (Images)        | ImagesModule.php, chosen AI set up? | PLUME_DATA override (ready: false)  |
 * | plumeData.creditStatus, /usage reset_at | CreditStatus.php (reset date follows the clock) | PLUME_DATA / USAGE override |
 * | plumeData.connection, credits, links, voice (chat home) | ChatPage.php, site options and posts | PLUME_DATA override |
 * | Site-level admin notices                | SiteUnreachableNotice, TierSyncBackfillNotice, core nags | hidden by stabilise.js CSS |
 * | TierSyncBackfill / SiteUnreachable notices on the Upgrade shots | may render under the faked token | hidden by stabilise.js CSS |
 * | WordPress version in the footer         | #footer-upgrade                     | masked by stabilise.js |
 * | Dashboard widget bodies (core + Plume Usage) | #dashboard-widgets .postbox .inside | hidden by stabilise.js CSS |
 * | /settings, /providers, /usage, posts…   | REST                                | fixtures below (router) |
 * | GET /design-choice (the designer)       | real PHP: its sample addresses carry a nonce | passed through by the router; theme and site title are the wp-env ones |
 * | The page the editor shots open          | a draft with a fixed ID             | visual-setup.js (draftPageCommand) |
 * | The new site set-up and its frames      | plume-pro/, fixed pages             | SETUP_STATES (router) + mu-plugin (cookie plume_visual_setup); no licence, no stored state |
 */

'use strict';

const FIXED_NOW = '2026-01-15T10:00:00Z';
const UPDATED = '2026-01-12T09:30:00';

const USAGE = {
	tier: 'pro_managed',
	tier_label: 'Pro',
	used: 1240,
	limit: 5000,
	remaining: 3760,
	// For the /usage REST fixture; the first of the month after FIXED_NOW.
	reset_at: '2026-02-01T00:00:00Z',
	is_low: false,
};

/**
 * One breakdown month as GET /plume/v1/usage sends it.
 *
 * @param {string}  month    `YYYY-MM`.
 * @param {Object}  counts   Feature => [ actions, credits ].
 * @param {boolean} recorded Whether the Worker recorded this month.
 * @return {Object} Month entry.
 */
const breakdownMonth = ( month, counts, recorded = true ) => {
	const features = {};
	let credits = 0;
	let actions = 0;
	[ 'chat', 'generator', 'seo', 'images' ].forEach( ( feature ) => {
		const [ a, c ] = recorded
			? ( counts[ feature ] ?? [ 0, 0 ] )
			: [ 0, 0 ];
		features[ feature ] = { credits: c, actions: a };
		credits += c;
		actions += a;
	} );
	return { month, recorded, features, total: { credits, actions } };
};

// Newest first, relative to FIXED_NOW (January 2026); the oldest month
// predates the breakdown. Images are non-zero to show they stay hidden.
const USAGE_BREAKDOWN = {
	months: [
		breakdownMonth( '2026-01', {
			generator: [ 12, 360 ],
			seo: [ 30, 300 ],
			chat: [ 58, 580 ],
			images: [ 2, 40 ],
		} ),
		breakdownMonth( '2025-12', {
			generator: [ 20, 600 ],
			seo: [ 41, 410 ],
			chat: [ 112, 1120 ],
		} ),
		breakdownMonth( '2025-11', {}, false ),
	],
};

const USAGE_WITH_BREAKDOWN = { ...USAGE, breakdown: USAGE_BREAKDOWN };

const USAGE_UNAVAILABLE = { ...USAGE, breakdown: null };

// Own API key: no limit and no breakdown, so the section is hidden.
const USAGE_BYOK = {
	...USAGE,
	tier: 'pro_byok',
	tier_label: 'Pro BYOK', // TierConfig::tier_label( 'pro_byok' )
	used: 0,
	limit: null,
	remaining: null,
	is_low: false,
	breakdown: null,
};

/** Localised credit status: pinned, because the reset date follows the clock. */
const CREDIT_STATUS = {
	percent_used: 25,
	is_low: false,
	reset_at: '2026-02-01T00:00:00Z',
};

/** Merged over PHP's localised `plumeData` on every screen. */
const PLUME_DATA = {
	isPaid: true,
	siteTitle: 'Plume Demo',
	defaultProvider: 'claude',
	creditStatus: CREDIT_STATUS,
	// Off by default, so the JSON chat screens keep their exact requests;
	// the streaming screens turn it on (STREAMING_ON).
	streaming: { enabled: false, mode: 'auto', probe: false },
	chatEnabled: true,
	chatModel: '',
	settingsUrl: '/wp-admin/admin.php?page=plume-settings',
	connection: {
		route: 'managed',
		showCard: false,
		canChoose: true,
		usesPlume: true,
		hasOwnKey: false,
		hasAiClient: false,
		askUsage: false,
		freeCredits: 100,
		problem: '',
		regionBlocked: false,
		regionMessage: '',
	},
	credits: { left: 3760, limit: 5000 },
	links: {
		usage: '/wp-admin/admin.php?page=plume-settings&tab=usage',
		// What Plume Pro adds: its links, and the line for work that waits.
		extra: [
			{
				label: 'Calendar',
				url: '/wp-admin/admin.php?page=plume-calendar',
			},
		],
		notice: null,
	},
	voice: { saved: false, language: '', locale: 'en_GB' },
};

/** `plumeData.connection` for the first card. */
const CONNECT = {
	...PLUME_DATA.connection,
	route: '',
	showCard: true,
	askUsage: true,
};

/** Extra `plumeData` for the home with this month's credits used up. */
const OUT_OF_CREDITS_DATA = {
	credits: { left: 0, limit: 5000 },
	creditStatus: { ...CREDIT_STATUS, percent_used: 100, is_low: true },
};

/** Extra `plumeData` for the home when the service cannot reach the site. */
const UNREACHABLE_DATA = {
	connection: {
		...PLUME_DATA.connection,
		problem:
			'Plume could not reach this site from the internet, so it cannot connect yet.',
	},
	credits: null,
};

/** `plumeData` override for the streamed chat screens. */
const STREAMING_ON = {
	streaming: { enabled: true, mode: 'auto', probe: false },
};

/** Run id of the streamed chat screens. */
const RUN_ID = '0b7e3c1a-1111-4222-8333-944455556666';

/** Extra `plumeData` for the Images screen: the "no key yet" notice. */
const IMAGES_DATA = {
	imageProvider: {
		label: 'Google Gemini',
		ready: false,
		viaWordPress: false,
		recommended: true,
		others: [],
	},
};

const CONVERSATIONS = [
	{
		id: 3,
		title: 'Spring newsletter ideas',
		created_at: '2026-01-12T09:30:00',
		updated_at: '2026-01-12T09:30:00',
	},
	{
		id: 2,
		title: 'Rewrite the About page',
		created_at: '2026-01-09T14:00:00',
		updated_at: '2026-01-10T16:45:00',
	},
	{
		id: 1,
		title: 'SEO checklist for product posts',
		created_at: '2026-01-05T08:15:00',
		updated_at: '2026-01-05T08:15:00',
	},
];

const USER_PROMPT = 'Plan a launch post for the new recipe collection';

// ChatApp renames an inline-created conversation after the first reply,
// cutting the prompt at the last whole word (useConversations.js updateTitle()).
const RENAMED_TITLE = 'Plan a launch post for the new recipe';

const NEW_CONVERSATION = {
	id: 101,
	title: USER_PROMPT,
	created_at: '2026-01-15T10:00:00',
	updated_at: '2026-01-15T10:00:00',
};

const REPLY = {
	content: [
		'## Launch post outline',
		'',
		'A short, friendly post works best for a collection launch:',
		'',
		'1. **Hook** — one sentence on why these recipes exist.',
		'2. **Highlights** — three favourite dishes with a photo each.',
		'3. **Call to action** — link to the collection page.',
		'',
		'Suggested excerpt:',
		'',
		'```',
		'Twelve weeknight recipes, tested in a real kitchen.',
		'```',
	].join( '\n' ),
	model: 'claude-sonnet-4-5',
	model_label: 'Claude Sonnet 4.5',
	tokens: 120,
	credits: 2,
};

/** A reply after Chat saved SEO fields: the server's post_actions drive the next steps. */
const REPLY_SEO_APPLIED = {
	content:
		'I\'ve written the SEO title and description for “Twelve weeknight recipes”.',
	model: 'claude-sonnet-4-5',
	model_label: 'Claude Sonnet 4.5',
	tokens: 80,
	credits: 1,
	tools_called: [ 'generate_seo_meta' ],
	steps: [
		{
			tool: 'get_post_content',
			label: 'Reading “Twelve weeknight recipes”',
			ok: true,
		},
		{
			tool: 'generate_seo_meta',
			label: 'Writing SEO details for “Twelve weeknight recipes”',
			ok: true,
		},
	],
	post_actions: [
		{
			action: 'seo_applied',
			post_id: 11,
			post_type: 'post',
			title: 'Twelve weeknight recipes',
			edit_url: '/wp-admin/post.php?post=11&action=edit',
		},
	],
};

const PROVIDER_ERROR = {
	code: 'provider_error',
	message: 'The AI provider did not respond. Please try again.',
	data: { status: 500 },
};

const OUT_OF_CREDITS = {
	code: 'rate_limit_exceeded',
	message: 'You have used all your credits for this billing period.',
	data: { status: 429 },
};

/** GET /plume/v1/providers: the models Settings offers for chat. */
const PROVIDERS = [
	{
		slug: 'claude',
		models: {
			'claude-sonnet-4-5': 'Claude Sonnet 4.5',
			'claude-haiku-4-5': 'Claude Haiku 4.5',
		},
		is_available: true,
	},
	{
		slug: 'openai',
		models: { 'gpt-5-mini': 'GPT-5 mini' },
		is_available: true,
	},
];

const SETTINGS = {
	default_provider: 'claude',
	image_provider: 'openai',
	site_voice: 'Warm, practical and concise. British English.',
	enabled_modules: [
		'chat',
		'seo',
		'images',
		'usage',
	],
	api_keys: { claude: '', openai: '', gemini: '', ollama_url: '' },
	allowed_post_types: [ 'post', 'page' ],
	available_post_types: [
		{ slug: 'post', label: 'Post' },
		{ slug: 'page', label: 'Page' },
	],
	enable_write_tools: true,
	tool_permissions: [
		{
			action: 'create_post',
			label: 'Create posts and pages',
			description: '',
			mode: 'ask',
		},
		{
			action: 'publish_post',
			label: 'Publish or schedule',
			description: 'Make a post public, now or later.',
			mode: 'never',
		},
	],
	share_usage_stats: true,
	telemetry_consent: 'unset',
	telemetry_available: true,
	is_paid: true,
	managed_providers: [ 'claude', 'openai', 'gemini' ],
};

/**
 * GET /plume/v1/settings/connectors: WordPress's Connectors screen has OpenAI
 * connected (its key stored in the database), so Settings shows the line under
 * that key. The URL is fixed, not built from the site's address, so it never
 * changes between runs.
 */
const CONNECTORS = {
	present: true,
	url: 'http://localhost:8888/wp-admin/options-connectors.php',
	providers: {
		claude: { connected: false, source: '' },
		openai: { connected: true, source: 'stored' },
		gemini: { connected: false, source: '' },
	},
};

/** WordPress 7.0 with Claude set up on the Connectors screen. */
const CLAUDE_READY = {
	...PLUME_DATA.connection,
	usesPlume: false,
	hasAiClient: true,
	providerReady: true,
	mustChoose: false,
	keySetAside: '',
	ownWriter: '',
	usesConnected: false,
};

/** `plumeData.connection` for a site writing with its own saved Claude key. */
const SAVED_KEY_CONNECTION = {
	...CLAUDE_READY,
	route: '',
	ownWriter: 'claude',
	hasOwnKey: true,
};

/** `plumeData.connection` for chat on the Claude account connected in WordPress. */
const CLAUDE_CONNECTION = {
	...CLAUDE_READY,
	route: 'connected',
	usesConnected: true,
};

/** GET /plume/v1/settings for the saved-key site. */
const SAVED_KEY_SETTINGS = {
	...SETTINGS,
	api_keys: { ...SETTINGS.api_keys, claude: '••••••' },
	api_key_sources: { claude: 'stored', openai: '', gemini: '' },
};

/** GET /plume/v1/settings/connectors where Claude is connected too. */
const CLAUDE_CONNECTORS = {
	...CONNECTORS,
	providers: {
		...CONNECTORS.providers,
		claude: { connected: true, source: 'stored' },
	},
};

// A 1×1 grey SVG: an <img src="data:…"> never reaches the network.
const THUMB =
	'data:image/svg+xml;utf8,' +
	encodeURIComponent(
		'<svg xmlns="http://www.w3.org/2000/svg" width="150" height="150"><rect width="150" height="150" fill="#c3c4c7"/></svg>'
	);

/**
 * A flat 16:9 picture standing in for a generated image.
 *
 * @param {string} fill Background colour.
 * @return {string} A data URL.
 */
const draftPicture = ( fill ) =>
	'data:image/svg+xml;utf8,' +
	encodeURIComponent(
		`<svg xmlns="http://www.w3.org/2000/svg" width="1280" height="720"><rect width="1280" height="720" fill="${ fill }"/><circle cx="640" cy="360" r="220" fill="#f0dcb4"/></svg>`
	);

/** Extra `plumeData` for the Images work area: an image key is saved. */
const IMAGES_READY_DATA = {
	imageProvider: {
		label: 'OpenAI',
		ready: true,
		viaWordPress: false,
		recommended: false,
		others: [],
	},
};

/** POST /images/generate replies, one per image asked for. */
const IMAGE_DRAFTS = [ '#286e5a', '#be6e3c' ].map( ( fill, index ) => ( {
	images: [
		{ draft_id: String( index + 1 ).repeat( 32 ), url: draftPicture( fill ) },
	],
} ) );

/**
 * Builds a WordPress REST post object with only the fields the list uses.
 *
 * @param {Object}  args
 * @param {number}  args.id       Post ID.
 * @param {string}  args.type     'post' or 'page'.
 * @param {string}  args.title    Rendered title.
 * @param {string}  args.status   Post status.
 * @param {string}  args.modified ISO date without zone (as WordPress returns it).
 * @param {?Object} args.seo      Value for `plume_seo_status`, or null.
 * @param {boolean} args.image    Whether the post has a featured image.
 * @return {Object} REST post object.
 */
function makePost( { id, type, title, status, modified, seo, image } ) {
	return {
		id,
		type,
		status,
		modified,
		date: modified,
		link: `http://localhost:8888/?p=${ id }`,
		title: { rendered: title, raw: title },
		featured_media: image ? 900 + id : 0,
		plume_seo_status: seo,
		_embedded: image
			? {
					'wp:featuredmedia': [
						{
							id: 900 + id,
							source_url: THUMB,
							media_details: {
								sizes: { thumbnail: { source_url: THUMB } },
							},
						},
					],
				}
			: {},
	};
}

const filled = { status: 'filled', value: 'x' };
const empty = { status: 'missing', value: '' };

const POSTS = [
	makePost( {
		id: 11,
		type: 'post',
		title: 'Twelve weeknight recipes',
		status: 'publish',
		modified: '2026-01-10T09:00:00',
		seo: {
			meta_title: filled,
			meta_description: filled,
			excerpt: filled,
			alt_text: filled,
		},
		image: true,
	} ),
	makePost( {
		id: 12,
		type: 'post',
		title: 'How we test every recipe',
		status: 'draft',
		modified: '2026-01-08T09:00:00',
		seo: {
			meta_title: {
				status: 'filled',
				value: 'How we test every recipe',
			},
			meta_description: empty,
			excerpt: empty,
			alt_text: empty,
		},
		image: false,
	} ),
	makePost( {
		id: 13,
		type: 'post',
		title: 'Spring menu preview',
		status: 'future',
		modified: '2026-01-06T09:00:00',
		seo: null,
		image: false,
	} ),
];

const PAGES = [
	makePost( {
		id: 21,
		type: 'page',
		title: 'About',
		status: 'publish',
		modified: '2026-01-04T09:00:00',
		seo: null,
		image: true,
	} ),
];

// POST /plume/v1/seo/generate success for post 12: the saved meta title becomes
// the Before row, and the empty fields get no Before row.
const SEO_GENERATED = {
	meta_title: 'How we test every recipe, three times over',
	og_description:
		'Every recipe is cooked three times before it reaches the site. Here is how we do it.',
	excerpt:
		'Every recipe is cooked three times before it is published. Here is what we check each time.',
	alt_text: '',
	alt_text_source: 'post',
	has_featured_image: false,
	credits_used: 2,
};

/**
 * One post as the calendar reads it (`GET /wp/v2/posts?context=edit`). A draft whose
 * date equals its modified time counts as undated, so it sits in the drafts tray.
 *
 * @param {number} id       Post id.
 * @param {string} title    Title.
 * @param {string} status   publish, future or draft.
 * @param {string} date     Site-local `YYYY-MM-DDTHH:mm:ss`.
 * @param {string} modified Site-local modified time.
 * @return {Object} Post.
 */
const calendarPost = ( id, title, status, date, modified = UPDATED ) => ( {
	id,
	status,
	title: { raw: title, rendered: title },
	date,
	date_gmt: date,
	modified,
	link: `http://localhost:8888/?p=${ id }`,
} );

// The visual clock stands at 2026-01-15, so these fill January 2026.
const CALENDAR_POSTS = [
	calendarPost( 31, 'Twelve weeknight recipes', 'publish', '2026-01-06T09:00:00' ),
	calendarPost( 32, 'Our favourite pantry staples', 'publish', '2026-01-09T09:00:00' ),
	calendarPost( 33, 'How we test every recipe', 'draft', '2026-01-13T09:00:00' ),
	calendarPost( 34, 'Spring menu preview', 'future', '2026-01-20T09:00:00' ),
	calendarPost( 35, 'Meet the team', 'future', '2026-01-27T09:00:00' ),
	// Undated: date equals modified, so it is listed in the drafts tray and not on the grid.
	calendarPost( 36, 'Notes for a winter soup post', 'draft', '2026-01-12T08:00:00', '2026-01-12T08:00:00' ),
];

/**
 * One proposal as `GET /plume-pro/v1/inbox/proposals` presents it.
 *
 * @param {Object} over Fields to change.
 * @return {Object} Proposal.
 */
const inboxProposal = ( over ) => ( {
	id: 1,
	tool: 'plan_post',
	kind: 'new_post',
	summary: 'Write a post',
	title: '',
	scheduledFor: '',
	canSchedule: true,
	datePassed: false,
	status: 'waiting',
	createdAt: '2026-01-14T07:00:00Z',
	decidedAt: '',
	reason: '',
	run: {
		id: 5,
		skill: 'Weekly Briefing',
		status: 'done',
		spent: 0,
		tainted: false,
	},
	needsSingleReview: false,
	canApply: true,
	blockedReason: '',
	lastError: '',
	result: { postId: 0, editUrl: '', message: '' },
	...over,
} );

const INBOX_PROPOSALS = {
	items: [
		inboxProposal( {
			id: 41,
			summary: 'Write a post about winter soups',
			title: 'Five winter soups worth making twice',
			scheduledFor: '2026-01-22T09:00',
		} ),
		inboxProposal( {
			id: 42,
			summary: 'Write a post about pantry staples',
			title: 'The pantry staples we never run out of',
			scheduledFor: '2026-01-29T09:00',
		} ),
	],
	total: 2,
};

const INBOX_EMPTY = { items: [], total: 0 };

/**
 * One run as `GET /plume-pro/v1/activity/runs` presents it.
 *
 * @param {Object} over Fields to change.
 * @return {Object} Run.
 */
const activityRun = ( over ) => ( {
	id: 1,
	skill: 'weekly-briefing',
	label: 'Weekly Briefing',
	ownerName: '',
	status: 'done',
	triggerType: 'schedule',
	createdAt: '2026-01-12T07:00:00Z',
	startedAt: '2026-01-12T07:00:00Z',
	finishedAt: '',
	nextRunAt: '',
	due: false,
	steps: 0,
	spent: 0,
	budget: 0,
	summary: '',
	outcome: '',
	errors: [],
	links: [],
	moreLinks: 0,
	canStop: false,
	...over,
} );

const RUNS_UPCOMING = {
	items: [
		activityRun( {
			id: 51,
			status: 'queued',
			startedAt: '',
			nextRunAt: '2026-01-19T07:00:00Z',
		} ),
	],
	total: 1,
	queueAvailable: true,
	schedule: {
		label: 'Plan my week',
		state: 'on',
		nextRunAt: '2026-01-19T06:00:00Z',
		skipped: false,
		running: false,
		notice: '',
		planChoices: [ 'overnight', 'now' ],
		canResume: false,
		editUrl: '/wp-admin/admin.php?page=plume-plan-week',
	},
};

const RUNS_RUNNING = {
	items: [
		activityRun( {
			id: 52,
			status: 'running',
			startedAt: '2026-01-15T09:58:00Z',
			steps: 2,
			spent: 3,
			budget: 20,
			canStop: true,
		} ),
	],
	total: 1,
	queueAvailable: true,
};

const RUNS_HISTORY = {
	items: [
		activityRun( {
			id: 53,
			finishedAt: '2026-01-12T07:02:00Z',
			steps: 4,
			spent: 6,
			budget: 20,
			summary: 'Looked at 12 posts and found two worth a refresh.',
			outcome: 'Proposed 2 changes: 1 approved and 1 rejected.',
			links: [
				{
					proposalId: 301,
					summary: 'New post: Spring gift ideas',
					url: '/wp-admin/post.php?post=1&action=edit',
					canUndo: true,
				},
			],
		} ),
		activityRun( {
			id: 54,
			status: 'failed',
			createdAt: '2026-01-05T07:00:00Z',
			startedAt: '2026-01-05T07:00:00Z',
			finishedAt: '2026-01-05T07:01:00Z',
			steps: 1,
			outcome: 'Stopped by an error.',
		} ),
	],
	total: 2,
	queueAvailable: true,
};

// ── Pages ─────────────────────────────────────────────────────────────────────
// A draft made by visual-setup.js with a fixed ID, so that `plumeData` can name
// it before the editor loads.
const DRAFT_PAGE_ID = 990001;
const DRAFT_PAGE_TITLE = 'Our weekend bakery';
const PAGE_DETAIL = '[your street address]';
const PAGE_DETAIL_PHONE = '[your phone number]';
const PAGE_INTRO = 'We bake small batches on Friday night and open at eight.';
const PAGE_INTRO_WARMER =
	'Come in from the cold: we bake small batches on Friday night and open the doors at eight.';

/** The draft page, one string for each top-level block. */
const DRAFT_PAGE_SECTIONS = [
	'<!-- wp:heading --><h2 class="wp-block-heading">Fresh bread every weekend</h2><!-- /wp:heading -->',
	`<!-- wp:paragraph --><p>${ PAGE_INTRO }</p><!-- /wp:paragraph -->`,
	'<!-- wp:heading --><h2 class="wp-block-heading">Visit us</h2><!-- /wp:heading -->',
	`<!-- wp:paragraph --><p>Find us at ${ PAGE_DETAIL } and order ahead on ${ PAGE_DETAIL_PHONE }. <a href="/menu/">See the menu</a></p><!-- /wp:paragraph -->`,
];

/** `plumeData` of the editor on that page: its design, the change box and the checks. */
const EDITOR_PAGE_DATA = {
	pageDesign: {
		postId: DRAFT_PAGE_ID,
		kept: true,
		design: 'editorial',
		name: 'Editorial',
		swatch: '#8a3b12',
	},
	pageEdit: {
		postId: DRAFT_PAGE_ID,
		chatUrl: '/wp-admin/admin.php?page=plume',
	},
	pageCheck: {
		opened: true,
		details: [
			{ label: 'Street address', text: PAGE_DETAIL },
			{ label: 'Phone number', text: PAGE_DETAIL_PHONE },
		],
		links: [ { words: 'See the menu', url: '/menu/', found: false } ],
		leftOut: [ 'Opening hours were not given, so none are shown.' ],
		chatUrl: '/wp-admin/admin.php?page=plume',
		binUrl: '/wp-admin/edit.php?post_type=page',
	},
};

/** POST /page-changes/{id}: the second section reworded, the rest kept. */
const PAGE_CHANGE_REQUEST = 'Make the introduction warmer';
const PAGE_CHANGE_REPLY = {
	answer: 'I made the introduction warmer.',
	changes: [ { op: 'text', before: PAGE_INTRO, after: PAGE_INTRO_WARMER } ],
	addresses: { added: [], removed: [] },
	sections: DRAFT_PAGE_SECTIONS.map( ( markup, from ) => ( {
		from,
		markup:
			from === 1 ? markup.replace( PAGE_INTRO, PAGE_INTRO_WARMER ) : null,
	} ) ),
	credits: 2,
	credit_status: CREDIT_STATUS,
	to_check: [],
};

/**
 * A chat thread whose reply carries a card.
 *
 * @param {string} prompt What the person asked.
 * @param {string} reply  What Plume said.
 * @param {Object} card   `{ page_card }` or `{ edit_card }`.
 * @return {Array<Object>} GET /conversations/{id}/messages.
 */
const cardThread = ( prompt, reply, card ) => [
	{
		id: 1,
		conversation_id: 3,
		role: 'user',
		content: prompt,
		model: '',
		tokens: 0,
		created_at: UPDATED,
	},
	{
		id: 2,
		conversation_id: 3,
		role: 'assistant',
		content: reply,
		model: '',
		tokens: 0,
		created_at: UPDATED,
		...card,
	},
];

/** A page chat has written, not yet saved. */
const PAGE_CARD = {
	id: 'aaaaaaaaaaaaaaaaaaaaaaaa',
	title: 'About our bakery',
	sections: 4,
};
const PAGE_CARD_THREAD = cardThread(
	'Write an About page for our bakery',
	'Here is your About page. Open it to save it as a draft.',
	{ page_card: PAGE_CARD }
);

/** GET /pages/{id}. The preview stands in for the one the site's theme draws. */
const PAGE_CARD_STATE = {
	...PAGE_CARD,
	state: 'ready',
	look: 'editorial',
	name: 'Editorial',
	swatch: '#8a3b12',
	preview:
		'<!DOCTYPE html><html><body style="margin:0;font-family:Georgia,serif;color:#1e1e1e;background:#fbf7f0">' +
		'<div style="padding:72px 96px;text-align:center">' +
		'<h1 style="font-size:56px;margin:0 0 24px">About our bakery</h1>' +
		'<p style="font-size:24px;margin:0 0 32px">Small batches, baked on Friday night, ready when you wake up.</p>' +
		'<span style="display:inline-block;padding:16px 32px;background:#8a3b12;color:#fff;font-size:20px">Visit us</span>' +
		'</div></body></html>',
};

/** A change to a page that chat has worked out and not yet applied. */
const EDIT_CARD_THREAD = cardThread(
	PAGE_CHANGE_REQUEST,
	'Here is what would change on your page.',
	{
		edit_card: {
			id: DRAFT_PAGE_ID,
			title: DRAFT_PAGE_TITLE,
			request: PAGE_CHANGE_REQUEST,
			edit_url: `/wp-admin/post.php?post=${ DRAFT_PAGE_ID }&action=edit`,
			change: 'fixture-change',
			preview: {
				answer: '',
				changes: [
					{
						op: 'text',
						before: PAGE_INTRO,
						after: PAGE_INTRO_WARMER,
					},
					{
						op: 'add_section',
						side: 'after',
						target_words: 'Visit us',
						after: 'Saturday market\nYou will also find us by the fountain.',
					},
				],
				addresses: { added: [], removed: [] },
			},
		},
	}
);

// ── Review drawer ─────────────────────────────────────────────────────────────

const paragraphs = ( list ) =>
	list
		.map(
			( text ) =>
				`<!-- wp:paragraph --><p>${ text }</p><!-- /wp:paragraph -->`
		)
		.join( '\n\n' );

const POST_BEFORE = paragraphs( [
	'Our sourdough takes two days from the first mix to the last bake.',
	'We use flour from a mill twelve miles away, milled the week it reaches us.',
	'Every loaf is shaped by hand, and no two look quite the same.',
	'Come early on Saturdays, because the seeded rye usually goes first.',
] );

const POST_AFTER = paragraphs( [
	'Our sourdough takes two days, from the first mix to the last bake.',
	'Every loaf is shaped by hand.',
] );

/** An update waiting for review, which drops text so the length line shows it. */
const PLAN_UPDATE = {
	id: 'plan-update-1',
	plan_type: 'update',
	post_id: 12,
	post_type: 'post',
	post_status: 'publish',
	changes:
		'- Tightened the opening.\n- Removed the notes on flour and Saturdays.',
	can_always_allow: true,
};
const PLAN_UPDATE_PREVIEW = {
	post: { content: POST_BEFORE, type: 'post' },
	proposed: POST_AFTER,
	changes: [],
	skipped: [],
};

/** A new post waiting for review. */
const PLAN_CREATE = {
	id: 'plan-create-1',
	plan_type: 'create',
	post_type: 'post',
	post_status: 'draft',
	title: 'What makes our sourdough different',
	outline: 'Two days, one mill, shaped by hand.',
	content: POST_BEFORE,
	can_always_allow: true,
};
const PLAN_CREATE_PREVIEW = {
	post: null,
	proposed: POST_BEFORE,
	changes: [],
	skipped: [],
};

/*
 * The new site set-up: what GET /plume-pro/v1/site-setup answers at each step. The frames show the
 * fixed pages of the visual-state mu-plugin.
 */
const setupFrame = ( name, look = 'clear' ) =>
	`/?plume_visual_page=${ name }&plume_look=${ look }`;

const SETUP_LOOKS = [
	[ 'clear', 'Clear', '#1d4ed8' ],
	[ 'editorial', 'Editorial', '#8a3b12' ],
	[ 'bold', 'Bold', '#111827' ],
];

const SETUP_GAP = {
	label: 'Add your email address',
	text: '[email address]',
};

/**
 * One page of the set.
 *
 * @param {string} name  p1 to p4.
 * @param {string} title Page title.
 * @param {string} slug  Which fixed page its frame shows.
 * @param {string} state planned or written.
 * @param {Object} more  Overrides.
 * @return {Object} As the state holds it.
 */
const setupPage = ( name, title, slug, state, more = {} ) => ( {
	name,
	title,
	purpose: '',
	added: false,
	wanted: true,
	state,
	note: '',
	credits: 0,
	path: `/${ slug }/`,
	edited: false,
	to_check: [],
	live: false,
	links: [],
	contacts: [],
	hash: 'written' === state ? name : '',
	frame_url: 'written' === state ? setupFrame( slug ) : '',
	open_url: 'written' === state ? setupFrame( slug ) : '',
	edit_url:
		'written' === state ? '/wp-admin/post.php?post=1&action=edit' : '',
	...more,
} );

const SETUP_PURPOSES = {
	services: 'Garden plans, planting days and seasonal care',
	about: 'How the nursery started',
	contact: 'Address, opening hours and email',
};

const SETUP_WRITTEN = [
	setupPage( 'p1', 'Home', 'home', 'written' ),
	setupPage( 'p2', 'Services', 'services', 'written' ),
	setupPage( 'p3', 'About', 'about', 'written' ),
	setupPage( 'p4', 'Contact', 'contact', 'written', {
		to_check: [ SETUP_GAP ],
		contacts: [ { words: 'Ring us', url: 'tel:01353000000' } ],
	} ),
];

const SETUP = {
	step: 'business',
	version: 1,
	mine: true,
	owner_name: '',
	sentence: '',
	business: '',
	summary: '',
	planning: false,
	note: '',
	questions: [],
	answers: {},
	design: 'clear',
	sample: setupFrame( 'home' ),
	designs: SETUP_LOOKS.map( ( [ id, name, swatch ] ) => ( {
		id,
		name,
		swatch,
		settings: { style: id },
		preview: setupFrame( 'home', id ),
	} ) ),
	pages: [],
	writing: [],
	asked: [],
	uses_credits: true,
	credits_left: 100,
	spent: 0,
	spent_at_least: false,
	estimate: { low: 2, high: 2 },
	page_estimate: { low: 4, high: 8 },
	previews: Object.fromEntries(
		SETUP_LOOKS.map( ( [ id ] ) => [ id, setupFrame( 'home', id ) ] )
	),
	frame_same_origin: true,
	drafts_stale: false,
	footer_examples: false,
	front: null,
	menu: null,
	record: null,
	view_url: '/',
	sample_page: { offer: false, ticked: false },
	can: {
		write: true,
		publish: true,
		front: true,
		menu: true,
		undo: true,
		restart: true,
	},
	refusal: null,
};

const SETUP_STARTED = {
	...SETUP,
	sentence: 'We are a plant nursery in Ely, and we plant gardens for people.',
};

const SETUP_CHECK = {
	...SETUP_STARTED,
	step: 'check',
	spent: 31,
	pages: SETUP_WRITTEN,
	footer_examples: true,
	front: { offer: true, ticked: true, warning: '' },
	menu: { status: 'adds', reason: '', url: '', ticked: true },
	sample_page: { offer: true, ticked: true },
};

const SETUP_STATES = {
	start: SETUP,
	question: {
		...SETUP_STARTED,
		questions: [
			{
				id: 'first_step',
				ask: 'What should visitors do first?',
				type: 'choice',
				choices: [
					{ id: 'call', label: 'Call or write to us' },
					{ id: 'book', label: 'Book a time' },
					{ id: 'buy', label: 'Buy something' },
					{ id: 'visit', label: 'Come by' },
				],
			},
			{ id: 'story', ask: 'How did it start?', type: 'box', example: '' },
		],
		pages: [ setupPage( 'p1', 'Home', 'home', 'planned' ) ],
	},
	design: {
		...SETUP_STARTED,
		step: 'design',
		spent: 9,
		pages: [ SETUP_WRITTEN[ 0 ] ],
	},
	pages: {
		...SETUP_STARTED,
		step: 'pages',
		spent: 9,
		estimate: { low: 12, high: 24 },
		pages: [
			SETUP_WRITTEN[ 0 ],
			...[
				[ 'p2', 'Services', 'services' ],
				[ 'p3', 'About', 'about' ],
				[ 'p4', 'Contact', 'contact' ],
			].map( ( [ name, title, slug ] ) =>
				setupPage( name, title, slug, 'planned', {
					purpose: SETUP_PURPOSES[ slug ],
				} )
			),
		],
	},
	check: SETUP_CHECK,
	live: {
		...SETUP_CHECK,
		step: 'live',
		record: {
			done: true,
			at: 1768471200,
			front: true,
			menu: true,
			sample: true,
			pages: SETUP_WRITTEN.map( ( page ) => ( {
				title: page.title,
				live: true,
				url: page.frame_url,
				edit_url: page.edit_url,
			} ) ),
		},
	},
};

module.exports = {
	SETUP_STATES,
	DRAFT_PAGE_ID,
	DRAFT_PAGE_TITLE,
	DRAFT_PAGE_SECTIONS,
	EDITOR_PAGE_DATA,
	PAGE_CHANGE_REQUEST,
	PAGE_CHANGE_REPLY,
	PAGE_CARD_THREAD,
	PAGE_CARD_STATE,
	EDIT_CARD_THREAD,
	PLAN_UPDATE,
	PLAN_UPDATE_PREVIEW,
	PLAN_CREATE,
	PLAN_CREATE_PREVIEW,
	FIXED_NOW,
	CALENDAR_POSTS,
	INBOX_PROPOSALS,
	INBOX_EMPTY,
	RUNS_UPCOMING,
	RUNS_RUNNING,
	RUNS_HISTORY,
	SEO_GENERATED,
	UPDATED,
	USAGE,
	USAGE_BREAKDOWN,
	USAGE_WITH_BREAKDOWN,
	USAGE_UNAVAILABLE,
	USAGE_BYOK,
	PLUME_DATA,
	CONNECT,
	OUT_OF_CREDITS_DATA,
	UNREACHABLE_DATA,
	STREAMING_ON,
	RUN_ID,
	IMAGES_DATA,
	IMAGES_READY_DATA,
	IMAGE_DRAFTS,
	CONVERSATIONS,
	NEW_CONVERSATION,
	USER_PROMPT,
	RENAMED_TITLE,
	REPLY,
	REPLY_SEO_APPLIED,
	PROVIDER_ERROR,
	OUT_OF_CREDITS,
	PROVIDERS,
	SETTINGS,
	CONNECTORS,
	CLAUDE_CONNECTORS,
	SAVED_KEY_CONNECTION,
	SAVED_KEY_SETTINGS,
	CLAUDE_CONNECTION,
	POSTS,
	PAGES,
	makePost,
};

// ── Content gaps (chat starters) ──────────────────────────────────────────────
// GET /plume/v1/content-gaps. first_post 12 matches POSTS and the seo-deep-link shot.
const contentGaps = ( total, seoCount ) => ( {
	scope: 'site',
	post_types: [ 'post', 'page' ],
	total,
	gaps: {
		seo_fields: {
			count: seoCount,
			screen: 'seo',
			first_post: seoCount
				? {
						id: 12,
						type: 'post',
						title: 'How we test every recipe',
						edit_url: '/wp-admin/post.php?post=12&action=edit',
				  }
				: null,
		},
		meta_description: { count: seoCount, screen: 'seo', first_post: null },
		seo_title: { count: 0, screen: 'seo', first_post: null },
		featured_image: { count: 0, screen: 'images', first_post: null },
	},
	computed_at: FIXED_NOW,
} );

Object.assign( module.exports, {
	// The open chat of the `chat` screen.
	CHAT_THREAD: [
		{
			id: 1,
			conversation_id: 3,
			role: 'user',
			content: USER_PROMPT,
			model: '',
			tokens: 0,
			created_at: UPDATED,
		},
		{
			id: 2,
			conversation_id: 3,
			role: 'assistant',
			content: REPLY.content,
			model: '',
			tokens: 0,
			created_at: UPDATED,
		},
	],
	CONTENT_GAPS: contentGaps( 5, 3 ),
	CONTENT_GAPS_NO_POSTS: contentGaps( 0, 0 ),
} );

// ── Editor sidebar chat ───────────────────────────────────────────────────────
// GET /plume/v1/conversations?post_id= and GET /conversations/7/messages: the
// thread MiniChat resumes when the sidebar opens.
Object.assign( module.exports, {
	EDITOR_CONVERSATIONS: [
		{ id: 7, title: 'Tighten the intro', updated_at: UPDATED },
	],
	EDITOR_MESSAGES: [
		{
			id: 1,
			conversation_id: 7,
			role: 'user',
			content: 'Tighten the intro',
			model: '',
			tokens: 0,
			created_at: UPDATED,
		},
		{
			id: 2,
			conversation_id: 7,
			role: 'assistant',
			content:
				'Here is a tighter intro:\n\n**Twelve weeknight recipes, tested in a real kitchen.**',
			model: 'claude-sonnet-4-5',
			model_label: 'Claude Sonnet 4.5',
			tokens: 60,
			created_at: UPDATED,
			post_actions: [],
		},
	],
	EDITOR_CHAT_ERROR: {
		code: 'internal_server_error',
		message: 'Screenshot capture: chat unavailable',
		data: { status: 500 },
	},
} );
