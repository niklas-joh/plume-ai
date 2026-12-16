/**
 * Rules for the home screen: which next moves to offer, which set up steps are
 * done, which actions to list as favourites and what a move will cost.
 *
 * Pure and rules only. There is no model call and no network request here: the
 * inputs are the signals the server localised, the content gap counts the screen
 * already reads, and the person's own preferences. Every figure shown is either
 * counted from the site or measured from the site's own credit use; none is a
 * guess, and a figure that cannot be measured is left out.
 */
import { __, _n, sprintf } from '@wordpress/i18n';

/** Most next moves shown at once. */
export const MAX_MOVES = 5;

/** Days a hidden move stays hidden. Mirrors HomePrefs::SNOOZE_DAYS in PHP. */
export const SNOOZE_DAYS = 14;

/** Days since the last post after which "write again" is offered. */
export const STALE_POST_DAYS = 14;

/**
 * Rank of each move. Only the order matters, and a higher number is shown first.
 * Kept in one place so the rules can be read at a glance.
 */
const PRIORITY = Object.freeze( {
	FIRST_POST: 90,
	SET_VOICE: 85,
	FIX_SEO: 80,
	SCHEDULE_DRAFTS: 70,
	ADD_IMAGES: 60,
	WRITE_AGAIN: 50,
} );

/** Most favourites listed. */
export const MAX_FAVOURITES = 5;

/** Actions offered as "our pick" until the person has used or pinned something. */
const STARTING_POINTS = Object.freeze( [
	'write-post',
	'fill-seo-fields',
	'create-image',
] );

const DAY = 24 * 60 * 60;

/**
 * Turn a stored value into the full preferences shape.
 *
 * PHP encodes an empty map as `[]`, so maps are accepted as arrays too.
 *
 * @param {unknown} raw Value from the server or the users route.
 * @return {{pinned: string[], uses: Object, dismissed: Object, setupHidden: boolean, proDismissed: boolean}} Preferences.
 *
 * @example
 * normalisePrefs( { pinned: [ 'write-post' ], uses: [] } ).uses; // {}
 */
export function normalisePrefs( raw ) {
	const source = raw && typeof raw === 'object' ? raw : {};
	const map = ( value ) => {
		const out = {};
		if ( value && typeof value === 'object' && ! Array.isArray( value ) ) {
			Object.entries( value ).forEach( ( [ key, count ] ) => {
				if (
					Number.isFinite( Number( count ) ) &&
					Number( count ) > 0
				) {
					out[ key ] = Math.floor( Number( count ) );
				}
			} );
		}
		return out;
	};
	return {
		pinned: Array.isArray( source.pinned )
			? source.pinned.filter( ( id ) => typeof id === 'string' )
			: [],
		uses: map( source.uses ),
		dismissed: map( source.dismissed ),
		setupHidden: source.setupHidden === true,
		proDismissed: source.proDismissed === true,
	};
}

/**
 * Number of posts missing something, from the content gaps data.
 *
 * @param {?Object} gaps useContentGaps() `data`, or null while unknown.
 * @param {string}  key  Gap key, such as `seo_fields`.
 * @return {?number} The count, or null when it is not known yet.
 */
function gapCount( gaps, key ) {
	const count = gaps?.gaps?.[ key ]?.count;
	return Number.isFinite( count ) ? count : null;
}

/**
 * What a move costs the person, as the card shows it.
 *
 * - `free`: no AI credits are used.
 * - `own`: the site runs on its own key, so no Plume credits are spent.
 * - `connected`: the post is written through a provider connected in WordPress,
 *   so no Plume credits are spent. Only for writing a post: SEO fields can also
 *   read an image through the Plume service, and images use their own route.
 * - `estimate`: `credits` is the count times the credits per action this site
 *   has actually been charged for that feature.
 * - `unknown`: credits are used but this site has not been charged enough yet to
 *   say how many, so no number is shown.
 *
 * @param {Object}  signals       Server signals (`meter`, `connected`, `averages`).
 * @param {?Object} cost          `{ feature, units }`, or null for a step that uses no credits.
 * @return {{kind: string, credits?: number}} Cost to show.
 *
 * @example
 * costOf( { meter: 'managed', averages: { seo: 4 } }, { feature: 'seo', units: 14 } );
 * // { kind: 'estimate', credits: 56 }
 */
export function costOf( signals, cost ) {
	if ( ! cost ) {
		return { kind: 'free' };
	}
	if ( cost.feature === 'generator' && signals?.connected === true ) {
		return { kind: 'connected' };
	}
	if ( signals?.meter !== 'managed' ) {
		return { kind: 'own' };
	}
	const average = signals?.averages?.[ cost.feature ];
	if ( ! Number.isFinite( average ) || average <= 0 ) {
		return { kind: 'unknown' };
	}
	return {
		kind: 'estimate',
		credits: Math.max( 1, Math.ceil( average * cost.units ) ),
	};
}

/**
 * Every move the rules allow, before hiding and cutting to five.
 *
 * @param {Object}   input
 * @param {Object}   input.signals Server signals.
 * @param {?Object}  input.gaps    Content gap data, or null while unknown or unavailable.
 * @param {Map}      input.byId    Visible actions by id (the server already applied capability and module checks).
 * @return {Object[]} Candidates with `priority`.
 */
function candidates( { signals, gaps, byId } ) {
	const posts = signals?.posts ?? {};
	const total =
		( posts.publish ?? 0 ) + ( posts.draft ?? 0 ) + ( posts.future ?? 0 );
	const list = [];

	const write = byId.get( 'write-post' );
	if ( write && total === 0 ) {
		list.push( {
			id: 'first-post',
			priority: PRIORITY.FIRST_POST,
			title: __( 'Write your first post', 'plume' ),
			body: __(
				'Describe it in a sentence and get a full draft to review.',
				'plume'
			),
			button: __( 'Start writing', 'plume' ),
			actionId: 'write-post',
			cost: { feature: 'generator', units: 1 },
		} );
	}

	if ( signals?.voiceUrl && ! signals?.voiceSet ) {
		list.push( {
			id: 'set-voice',
			priority: PRIORITY.SET_VOICE,
			title: __( 'Teach Plume how you write', 'plume' ),
			body: __(
				'Describe your tone and style once, and every draft will sound like you.',
				'plume'
			),
			button: __( 'Set my voice', 'plume' ),
			url: signals.voiceUrl,
			step: 'settings',
			cost: null,
		} );
	}

	const seoCount = gapCount( gaps, 'seo_fields' );
	if ( byId.has( 'fill-seo-fields' ) && seoCount > 0 ) {
		list.push( {
			id: 'fix-seo',
			priority: PRIORITY.FIX_SEO,
			title: sprintf(
				/* translators: %s: number of posts, e.g. "14". */
				_n(
					'Fix the %s post with no search listing',
					'Fix the %s posts with no search listing',
					seoCount,
					'plume'
				),
				seoCount.toLocaleString()
			),
			body: __(
				'They show a default title and description in search results.',
				'plume'
			),
			button: __( 'Fix them', 'plume' ),
			actionId: 'fill-seo-fields',
			cost: { feature: 'seo', units: seoCount },
		} );
	}

	if (
		byId.has( 'plan-calendar' ) &&
		( posts.draft ?? 0 ) > 0 &&
		( posts.future ?? 0 ) === 0
	) {
		list.push( {
			id: 'schedule-drafts',
			priority: PRIORITY.SCHEDULE_DRAFTS,
			title: __( 'Schedule your drafts', 'plume' ),
			body: sprintf(
				/* translators: %s: number of drafts, e.g. "3". */
				_n(
					'You have %s draft and nothing is scheduled.',
					'You have %s drafts and nothing is scheduled.',
					posts.draft,
					'plume'
				),
				posts.draft.toLocaleString()
			),
			button: __( 'Open the calendar', 'plume' ),
			actionId: 'plan-calendar',
			cost: null,
		} );
	}

	const imageCount = gapCount( gaps, 'featured_image' );
	if ( byId.has( 'create-image' ) && imageCount > 0 ) {
		list.push( {
			id: 'add-images',
			priority: PRIORITY.ADD_IMAGES,
			title: sprintf(
				/* translators: %s: number of posts, e.g. "6". */
				_n(
					'Add a picture to %s post without one',
					'Add pictures to %s posts without one',
					imageCount,
					'plume'
				),
				imageCount.toLocaleString()
			),
			body: __( 'They have no featured image yet.', 'plume' ),
			button: __( 'Add images', 'plume' ),
			actionId: 'create-image',
			cost: { feature: 'images', units: imageCount },
		} );
	}

	if (
		write &&
		( posts.publish ?? 0 ) > 0 &&
		Number.isFinite( posts.daysSincePublished ) &&
		posts.daysSincePublished > STALE_POST_DAYS
	) {
		list.push( {
			id: 'write-again',
			priority: PRIORITY.WRITE_AGAIN,
			title: __( 'Time for a new post', 'plume' ),
			body: sprintf(
				/* translators: %s: number of days, e.g. "21". */
				_n(
					'Your last post went live %s day ago.',
					'Your last post went live %s days ago.',
					posts.daysSincePublished,
					'plume'
				),
				posts.daysSincePublished.toLocaleString()
			),
			button: __( 'Write a post', 'plume' ),
			actionId: 'write-post',
			cost: { feature: 'generator', units: 1 },
		} );
	}

	return list;
}

/**
 * Up to five ranked next moves.
 *
 * Highest priority first, ties in the order the rules are listed. A move the person
 * hid less than SNOOZE_DAYS ago is left out. Each move comes with its destination, the
 * tracking step to record, and its cost. When the estimate is more than the credits the
 * person has left (known to administrators only) the move says so and sends them to add
 * their own key instead.
 *
 * @param {Object}   input
 * @param {Object}   input.signals      Server signals.
 * @param {?Object}  input.gaps         Content gap data, or null while unknown or unavailable.
 * @param {Object[]} input.actions      Visible home actions.
 * @param {Object}   input.prefs        Normalised preferences.
 * @param {string}   [input.settingsUrl] Settings screen, '' when the person cannot open it.
 * @param {number}   [input.now]        Unix time in seconds.
 * @return {Object[]} Moves: `id`, `title`, `body`, `button`, `url`, `step`, `actionId`, `cost`, `short`.
 *
 * @example
 * buildMoves( { signals, gaps, actions, prefs: normalisePrefs( {} ), now: 1_800_000_000 } );
 */
export function buildMoves( {
	signals,
	gaps,
	actions,
	prefs,
	settingsUrl = '',
	now = Math.floor( Date.now() / 1000 ),
} ) {
	const byId = new Map( ( actions ?? [] ).map( ( a ) => [ a.id, a ] ) );

	return candidates( { signals, gaps, byId } )
		.filter( ( move ) => {
			const hidden = prefs?.dismissed?.[ move.id ];
			return ! ( hidden && now - hidden < SNOOZE_DAYS * DAY );
		} )
		.map( ( move, index ) => ( { move, index } ) )
		.sort(
			( a, b ) => b.move.priority - a.move.priority || a.index - b.index
		)
		.slice( 0, MAX_MOVES )
		.map( ( { move } ) => {
			const action = byId.get( move.actionId );
			const cost = costOf( signals, move.cost );
			const left = signals?.creditsLeft;
			const short =
				cost.kind === 'estimate' &&
				Number.isFinite( left ) &&
				cost.credits > left &&
				settingsUrl
					? { needs: cost.credits, left }
					: null;
			return {
				id: move.id,
				title: move.title,
				body: move.body,
				button: short ? __( 'Add my own key', 'plume' ) : move.button,
				url: short ? settingsUrl : ( action?.url ?? move.url ),
				step: short
					? 'settings'
					: ( action?.step ?? move.step ?? 'generic' ),
				actionId: short ? null : ( move.actionId ?? null ),
				cost,
				short,
			};
		} );
}

/**
 * The Get set up steps and whether each is done, read from the site.
 *
 * A step appears only when Plume can see whether it is done and the person can do it:
 * an action they cannot open is not listed, and the voice step is for administrators.
 * While the content gap counts are unknown, the two steps that need them are left out
 * rather than shown as undone.
 *
 * @param {Object}   input
 * @param {Object}   input.signals Server signals.
 * @param {?Object}  input.gaps    Content gap data, or null while unknown or unavailable.
 * @param {Object[]} input.actions Visible home actions.
 * @return {{id: string, label: string, done: boolean, url: string, step: string, actionId: ?string}[]} Steps in order.
 */
export function buildSteps( { signals, gaps, actions } ) {
	const byId = new Map( ( actions ?? [] ).map( ( a ) => [ a.id, a ] ) );
	const posts = signals?.posts ?? {};
	const total =
		( posts.publish ?? 0 ) + ( posts.draft ?? 0 ) + ( posts.future ?? 0 );
	const steps = [];

	const write = byId.get( 'write-post' );
	if ( write ) {
		steps.push( {
			id: 'first-post',
			label: __( 'Have a first post', 'plume' ),
			done: total > 0,
			url: write.url,
			step: write.step,
			actionId: write.id,
		} );
	}

	if ( signals?.voiceUrl ) {
		steps.push( {
			id: 'set-voice',
			label: __( 'Teach it your voice', 'plume' ),
			done: signals.voiceSet === true,
			url: signals.voiceUrl,
			step: 'settings',
			actionId: null,
		} );
	}

	const seoCount = gapCount( gaps, 'seo_fields' );
	const seo = byId.get( 'fill-seo-fields' );
	if ( seo && seoCount !== null ) {
		steps.push( {
			id: 'seo-listings',
			label: __( 'Give every post a search listing', 'plume' ),
			done: seoCount === 0 && gaps.total > 0,
			url: seo.url,
			step: seo.step,
			actionId: seo.id,
		} );
	}

	const imageCount = gapCount( gaps, 'featured_image' );
	const image = byId.get( 'create-image' );
	if ( image && imageCount !== null ) {
		steps.push( {
			id: 'add-images',
			label: __( 'Add featured images', 'plume' ),
			done: imageCount === 0 && gaps.total > 0,
			url: image.url,
			step: image.step,
			actionId: image.id,
		} );
	}

	const calendar = byId.get( 'plan-calendar' );
	if ( calendar ) {
		steps.push( {
			id: 'schedule-post',
			label: __( 'Schedule a post', 'plume' ),
			done: ( posts.future ?? 0 ) > 0,
			url: calendar.url,
			step: calendar.step,
			actionId: calendar.id,
		} );
	}

	return steps;
}

/**
 * The "Jump back in" rows.
 *
 * Pinned actions come first, in the order they were pinned, then the ones the person
 * opens most from Home. When there are none of either, three starting points are
 * offered and labelled as picks of ours, never as popular choices: Plume holds no
 * usage figures from other sites, so none are claimed.
 *
 * @param {Object}   input
 * @param {Object[]} input.actions Visible home actions.
 * @param {Object}   input.prefs   Normalised preferences.
 * @return {{kind: 'favourites'|'starting', rows: {action: Object, note: string}[]}} Rows to list.
 *
 * @example
 * favouriteRows( { actions, prefs } ).kind; // 'starting' until something is used or pinned
 */
export function favouriteRows( { actions, prefs } ) {
	const byId = new Map( ( actions ?? [] ).map( ( a ) => [ a.id, a ] ) );
	const rows = [];
	const seen = new Set();

	( prefs?.pinned ?? [] ).forEach( ( id ) => {
		if ( byId.has( id ) && ! seen.has( id ) ) {
			seen.add( id );
			rows.push( {
				action: byId.get( id ),
				note: __( 'pinned', 'plume' ),
			} );
		}
	} );

	Object.entries( prefs?.uses ?? {} )
		.filter( ( [ id ] ) => byId.has( id ) && ! seen.has( id ) )
		.sort( ( a, b ) => b[ 1 ] - a[ 1 ] )
		.forEach( ( [ id, count ] ) => {
			seen.add( id );
			rows.push( {
				action: byId.get( id ),
				note: sprintf(
					/* translators: %s: how many times, e.g. "18". */
					_n( 'used %s time', 'used %s times', count, 'plume' ),
					count.toLocaleString()
				),
			} );
		} );

	if ( rows.length > 0 ) {
		return { kind: 'favourites', rows: rows.slice( 0, MAX_FAVOURITES ) };
	}

	return {
		kind: 'starting',
		rows: STARTING_POINTS.filter( ( id ) => byId.has( id ) ).map(
			( id ) => ( {
				action: byId.get( id ),
				note: __( 'our pick', 'plume' ),
			} )
		),
	};
}
