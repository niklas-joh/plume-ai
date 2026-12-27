/**
 * The weekly run: which WordPress versions to try, what changed since last week, and the one
 * GitHub issue that says so. See README.md beside this file.
 *
 *   node tests/Compat/weekly.mjs versions
 *   node tests/Compat/weekly.mjs previous --state <file>
 *   node tests/Compat/weekly.mjs report --in <dir> --out <dir> [--state <file>]
 *   node tests/Compat/weekly.mjs publish --out <dir>
 *
 * The results it reads come from jobs that ran downloaded code, so the issue holds only words
 * written here, names from list.json and values that look like what they claim to be.
 */
import fs from 'node:fs';
import path from 'node:path';
import { execFileSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import { parseArgs } from 'node:util';

import { SCREENS } from './browser.mjs';
import { MOST_NOT_CHECKED } from './compare.mjs';
import { STEPS } from './plugin-checks.mjs';

const ROOT = path.resolve(
	path.dirname( fileURLToPath( import.meta.url ) ),
	'../..'
);
const MODES = [ 'themes', 'plugins' ];
const BUILT_IN = { themes: 'twentytwentyfive', plugins: 'none' };
/** GitHub refuses an issue body over 65536 characters. */
const MOST_ROWS_TOTAL = 65536;
const MOST_ROWS = 100;
const WORKFLOW = 'compat-weekly.yml';
const REPORT_JOB = 'Report';
const LABEL = 'compat-weekly';
const TITLE = 'Weekly theme and plugin compatibility';
const AUTHOR = 'github-actions[bot]';
const LOOKS = [ 'clear', 'editorial', 'bold' ];
const THEMES_LINK_STYLE = /\/axe\/(link-in-text-block$|color-contrast\/link\/)/;
const AXE_RULES = new Set(
	`area-alt aria-allowed-attr aria-braille-equivalent aria-command-name aria-conditional-attr
	aria-deprecated-role aria-hidden-body aria-hidden-focus aria-input-field-name aria-meter-name
	aria-progressbar-name aria-prohibited-attr aria-required-attr aria-required-children
	aria-required-parent aria-roledescription aria-roles aria-tab-name aria-toggle-field-name
	aria-tooltip-name aria-valid-attr-value aria-valid-attr audio-caption autocomplete-valid
	avoid-inline-spacing blink button-name bypass color-contrast css-orientation-lock
	definition-list dlitem document-title duplicate-id-aria form-field-multiple-labels
	frame-focusable-content frame-title-unique frame-title html-has-lang html-lang-valid
	html-xml-lang-mismatch image-alt input-button-name input-image-alt label-content-name-mismatch
	label link-in-text-block link-name list listitem marquee meta-refresh meta-viewport
	nested-interactive no-autoplay-audio object-alt p-as-heading role-img-alt
	scrollable-region-focusable select-name server-side-image-map summary-name svg-img-alt
	table-fake-caption td-has-header td-headers-attr th-has-data-cells valid-lang
	video-caption`.split( /\s+/ )
);

/** What each kind of finding is, in our words. The run's own words are never used. */
const WHAT = {
	sideways: 'Scrolls sideways',
	'form-missing': 'The contact form does not show',
	'form-unseen': 'Form fields cannot be seen',
	'form-outside': 'Form fields run off the screen',
	opening: 'The opening heading is missing or shown more than once',
	squeezed: 'The opening section is squeezed into a narrow column',
	section: 'A section does not show',
	script: 'A script error',
	load: 'The page could not be loaded',
	make: 'A page could not be made',
	run: 'This part could not be done',
	save: 'The editor could not save a post',
	sidebar: "Plume's editor panel is not there",
	'not-saved': 'A setting does not save',
	index: "Plume's data routes cannot be listed",
	route: "A read of Plume's data fails",
	request: 'A request to Plume fails',
	'plume-added': 'Plume adds something to an ordinary page',
	description: 'The saved SEO description does not reach the page',
	missing: 'The contact form does not show',
	outside: 'Form fields run off the screen',
	changed: "Saving SEO details changed an Elementor page's content",
	hidden: 'The Elementor page no longer shows what was built',
	'not-made': 'Something the check needed was not made',
	php: 'A PHP error in the log',
};

/**
 * A version number, or nothing when it does not look like one.
 *
 * @param {unknown} value Anything.
 * @return {string} The version or ''.
 */
const versionLike = ( value ) =>
	'string' === typeof value && /^\d[0-9A-Za-z.-]{0,19}$/.test( value )
		? value
		: '';

/**
 * The WordPress releases to try: the oldest Plume supports, the newest, and the coming one when a
 * beta or release candidate is out.
 *
 * @param {Object}                               options         Options.
 * @param {string}                               options.minimum "Requires at least" from readme.txt.
 * @param {string[]}                             options.all     Every released version.
 * @param {(version: string) => Promise<boolean>} options.exists  Whether a download answers.
 * @return {Promise<Array<{slot: string, version: string, url: string}>>} One per slot.
 */
export async function wordpressVersions( { minimum, all, exists } ) {
	const parts = ( version ) => version.split( '.' ).map( Number );
	const order = ( a, b ) => {
		const [ x, y ] = [ parts( a ), parts( b ) ];
		return (
			x[ 0 ] - y[ 0 ] ||
			x[ 1 ] - y[ 1 ] ||
			( x[ 2 ] || 0 ) - ( y[ 2 ] || 0 )
		);
	};
	const released = all.filter( versionLike ).sort( order );
	const newest = released.at( -1 );
	const oldest = released
		.filter( ( v ) => v === minimum || v.startsWith( `${ minimum }.` ) )
		.at( -1 );
	if ( ! newest || ! oldest ) {
		throw new Error( 'The WordPress versions could not be read' );
	}
	const slot = ( name, version ) => ( {
		slot: name,
		version,
		url: `https://downloads.wordpress.org/release/wordpress-${ version }.zip`,
	} );
	const slots = [ slot( 'newest', newest ) ];
	const branch = ( v ) => parts( v ).slice( 0, 2 ).join( '.' );
	if ( branch( oldest ) !== branch( newest ) ) {
		slots.unshift( slot( 'oldest', oldest ) );
	}
	const [ major, minor ] = parts( newest );
	const next = 9 === minor ? `${ major + 1 }.0` : `${ major }.${ minor + 1 }`;
	for ( const stage of [ 'RC', 'beta' ] ) {
		for ( let n = 6; n > 0; n-- ) {
			const beta = slot( 'beta', `${ next }-${ stage }${ n }` );
			try {
				if ( await exists( beta.url ) ) {
					return [ ...slots, beta ];
				}
			} catch {
				// A transient error on a best-effort probe counts as not found.
			}
		}
	}
	return slots;
}

/**
 * The cases a run should hold.
 *
 * @param {Object} list list.json.
 * @param {string} mode themes or plugins.
 * @return {string[]} Subjects as run.mjs names them.
 */
export const listed = ( list, mode ) =>
	'themes' === mode
		? list.full.themes
		: [ 'none', ...list.full.plugins, list.busy.join( '+' ) ];

/**
 * Add up one case's findings by place.
 *
 * @param {Array} findings As a run wrote them.
 * @return {Map<string, {counts: Object, blocked: string[]}>} By place.
 */
function byPlace( findings ) {
	const places = new Map();
	for ( const finding of Array.isArray( findings ) ? findings : [] ) {
		const where = String( finding?.where );
		const key = String( finding?.key );
		if ( ! places.has( where ) ) {
			places.set( where, { counts: {}, blocked: [] } );
		}
		const place = places.get( where );
		if ( finding?.blocked ) {
			place.blocked.push( key );
		} else {
			place.counts[ key ] =
				( place.counts[ key ] || 0 ) + ( Number( finding.count ) || 1 );
		}
	}
	return places;
}

const ordinaryPlace = ( where ) =>
	where.replace( /^.* design, /, 'ordinary page, ' );

/**
 * How much of a finding is Plume's to answer for. On a made page it is what the theme's ordinary
 * page does not have too, and on the ordinary page itself nothing.
 *
 * @param {string} mode     themes or plugins.
 * @param {string} where    Place.
 * @param {string} key      Finding.
 * @param {Object} counts   This place's findings.
 * @param {Object} ordinary The ordinary page's findings at the same size.
 * @return {number} Count.
 */
function excess( mode, where, key, counts, ordinary ) {
	const count = counts[ key ] || 0;
	if ( 'themes' !== mode || 'PHP log' === where ) {
		return count;
	}
	if ( where.startsWith( 'ordinary page,' ) ) {
		return 0;
	}
	const twin = `ordinary page/${ key.slice( key.indexOf( '/' ) + 1 ) }`;
	// How links look is the theme's choice. A made page has more of them than the ordinary page,
	// so one there is enough to say the theme has it too.
	if ( THEMES_LINK_STYLE.test( key ) && ordinary[ twin ] ) {
		return 0;
	}
	return Math.max( 0, count - ( ordinary[ twin ] || 0 ) );
}

const merge = ( before, after ) => {
	const out = { ...before };
	for ( const [ key, count ] of Object.entries( after ) ) {
		out[ key ] = Math.max( out[ key ] || 0, count );
	}
	return out;
};

/**
 * Set this week's results beside last week's.
 *
 * @param {Object}      options          Options.
 * @param {Object|null} options.previous Last week's state.
 * @param {Object}      options.results  `results.json` by `<mode>-<slot>`.
 * @param {Array}       options.slots    From wordpressVersions(), empty when that failed.
 * @param {Object}      options.list     list.json.
 * @return {Object} Rows for the issue and the state to keep.
 */
export function compare( { previous, results, slots, list } ) {
	const out = {
		faults: [],
		own: [],
		rechecks: [],
		blocked: [],
		unavailable: [],
		tooNew: [],
		incomplete: [],
		units: {},
		versions: { ...previous?.versions },
		previousVersions: { ...previous?.versions },
		formless: [],
	};
	const before = new Map();
	for ( const [ id, counts ] of Object.entries( previous?.units || {} ) ) {
		const [ slot, mode, subject, where ] = JSON.parse( id );
		const group = JSON.stringify( [ slot, mode, subject ] );
		if ( ! before.has( group ) ) {
			before.set( group, new Map() );
		}
		before.get( group ).set( where, counts );
	}
	if ( ! slots.length ) {
		out.incomplete.push( 'The WordPress versions could not be looked up.' );
		out.units = { ...previous?.units };
		return out;
	}
	for ( const { slot } of slots ) {
		for ( const mode of MODES ) {
			compareRun( { out, before, slot, mode, list, results } );
		}
	}
	return out;
}

/**
 * One list on one WordPress version.
 *
 * @param {Object} options         Options.
 * @param {Object} options.out     What compare() is building.
 * @param {Map}    options.before  Last week's places by case.
 * @param {string} options.slot    WordPress slot.
 * @param {string} options.mode    themes or plugins.
 * @param {Object} options.list    list.json.
 * @param {Object} options.results `results.json` by `<mode>-<slot>`.
 */
function compareRun( { out, before, slot, mode, list, results } ) {
	const run = results[ `${ mode }-${ slot }` ];
	const cases = listed( list, mode );
	let missing = 0;
	let unavailable = 0;
	let tooNew = 0;
	if ( 'themes' === mode && run && false === run.forms ) {
		out.formless.push( slot );
	}
	for ( const subject of cases ) {
		const row = { slot, mode, subject };
		const prior =
			before.get( JSON.stringify( [ slot, mode, subject ] ) ) ||
			new Map();
		const keep = ( where, counts ) => {
			if ( Object.keys( counts ).length ) {
				out.units[ JSON.stringify( [ slot, mode, subject, where ] ) ] =
					counts;
			}
		};
		const recheck = ( where, seen = new Set() ) => {
			const counts = prior.get( where ) || {};
			const ordinary = prior.get( ordinaryPlace( where ) ) || {};
			for ( const key of Object.keys( counts ) ) {
				if (
					! seen.has( key ) &&
					excess( mode, where, key, counts, ordinary )
				) {
					out.rechecks.push( { ...row, where, key } );
				}
			}
		};
		const carry = () => {
			for ( const [ where, counts ] of prior ) {
				keep( where, counts );
				recheck( where );
			}
		};
		const result = run?.results.find( ( r ) => r?.subject === subject );
		if ( ! result ) {
			missing++;
			carry();
			continue;
		}
		if ( result.tooNew ) {
			tooNew++;
			out.tooNew.push( row );
			continue;
		}
		const error = result.head?.error;
		if (
			result.skipped ||
			String( error ).startsWith( 'could not be switched on' )
		) {
			unavailable++;
			out.unavailable.push( row );
			if ( BUILT_IN[ mode ] === subject ) {
				out.incomplete.push(
					`The built-in case could not be had (${ slot }).`
				);
			}
			carry();
			continue;
		}
		if ( error || ! result.head ) {
			out.blocked.push( {
				...row,
				where: 'the whole case',
				key: 'run/Error',
			} );
			carry();
			continue;
		}
		for ( const slug of subject.split( '+' ) ) {
			const version = versionLike( run.versions?.[ slug ] );
			if ( version ) {
				out.versions[ slug ] = version;
			}
		}
		compareCase( { out, row, result, prior, keep, recheck } );
	}
	if ( missing ) {
		out.incomplete.push(
			`${ missing } of the ${ mode } have no result (${ slot }).`
		);
	}
	if ( unavailable > ( cases.length - tooNew ) * MOST_NOT_CHECKED ) {
		out.incomplete.push(
			`Too many of the ${ mode } could not be had (${ slot }).`
		);
	}
}

/**
 * One theme or plugin that was tried.
 *
 * @param {Object}   options         Options.
 * @param {Object}   options.out     What compare() is building.
 * @param {Object}   options.row     Slot, mode and subject.
 * @param {Object}   options.result  This week's result.
 * @param {Map}      options.prior   Last week's places.
 * @param {Function} options.keep    Keeps a place's findings for next week.
 * @param {Function} options.recheck Lists last week's faults that were not seen.
 */
function compareCase( { out, row, result, prior, keep, recheck } ) {
	const { mode } = row;
	const places = byPlace( result.head.findings );
	const looks = [ ...( result.head.pages || [] ), 'ordinary page' ];
	const ran =
		'themes' === mode
			? Object.keys( SCREENS ).flatMap( ( screen ) =>
					looks.map( ( look ) =>
						'ordinary page' === look
							? `ordinary page, ${ screen }`
							: `${ look } design, ${ screen }`
					)
				)
			: [ ...( result.head.ran || [] ), 'PHP log' ];
	// What the case needed and did not get was not looked at, so nothing is taken as gone.
	const short = places.has( 'setting up' );
	const all = new Set( [
		...ran,
		...places.keys(),
		...( short ? prior.keys() : [] ),
	] );
	for ( const where of all ) {
		const place = places.get( where ) || { counts: {}, blocked: [] };
		for ( const key of place.blocked ) {
			out.blocked.push( { ...row, where, key } );
		}
		const was = prior.get( where ) || {};
		const ordinary = places.get( ordinaryPlace( where ) );
		// Without the theme's own page there is nothing to tell Plume's faults from the theme's.
		if (
			'themes' === mode &&
			where.includes( ' design, ' ) &&
			ordinary?.blocked.length
		) {
			keep( where, was );
			recheck( where );
			continue;
		}
		const unsure = short || place.blocked.length > 0;
		keep( where, unsure ? merge( was, place.counts ) : place.counts );
		const seen = new Set();
		for ( const key of Object.keys( place.counts ) ) {
			const now = excess(
				mode,
				where,
				key,
				place.counts,
				ordinary?.counts || {}
			);
			const then = excess(
				mode,
				where,
				key,
				was,
				prior.get( ordinaryPlace( where ) ) || {}
			);
			if ( now ) {
				seen.add( key );
				out.faults.push( { ...row, where, key, isNew: now > then } );
			} else if (
				where.startsWith( 'ordinary page,' ) &&
				place.counts[ key ] > ( was[ key ] || 0 )
			) {
				out.own.push( { ...row, where, key } );
			}
		}
		if ( unsure ) {
			recheck( where, seen );
		}
	}
}

/**
 * Whether the issue should be open.
 *
 * @param {Object} found From compare().
 * @return {boolean} True while there is something to look at.
 */
export const needsAttention = ( found ) =>
	[ found.faults, found.rechecks, found.blocked, found.incomplete ].some(
		( rows ) => rows.length > 0
	);

/**
 * A theme's or plugin's name as list.json has it, with its version.
 *
 * @param {Object} found   From compare().
 * @param {Object} list    list.json.
 * @param {Object} row     The case.
 * @param {string} row.mode    themes or plugins.
 * @param {string} row.subject As the run names it.
 * @return {string} Name.
 */
function nameOf( found, list, { mode, subject } ) {
	if ( 'none' === subject ) {
		return 'Plume alone';
	}
	if ( subject === list.busy.join( '+' ) && 'plugins' === mode ) {
		return `${ list.busy.length } plugins together`;
	}
	const now = versionLike( found.versions[ subject ] );
	const then = versionLike( found.previousVersions[ subject ] );
	if ( then && now && then !== now ) {
		return `${ subject } ${ then } → ${ now }`;
	}
	return now ? `${ subject } ${ now }` : subject;
}

/**
 * A place in our words.
 *
 * @param {string} where As the run wrote it.
 * @return {string} A step's name or a design and screen size.
 */
export function placeName( where ) {
	if ( STEPS.includes( where ) || 'the whole case' === where ) {
		return where;
	}
	const [ , page, screen ] =
		where.match( /^(.*?(?: design)?)(?:, ([a-z]+))?$/ ) || [];
	const look = page?.replace( / design$/, '' );
	let shown = 'another place';
	if ( 'ordinary page' === page ) {
		shown = 'ordinary page';
	} else if ( page?.endsWith( ' design' ) ) {
		shown = `${ LOOKS.includes( look ) ? look : 'another' } design`;
	}
	return Object.hasOwn( SCREENS, screen || '' )
		? `${ shown }, ${ screen }`
		: shown;
}

/**
 * What a finding is, in our words.
 *
 * @param {Object} row       The row.
 * @param {string} row.mode  themes or plugins.
 * @param {string} row.where Place.
 * @param {string} row.key   Finding.
 * @return {string} A fixed sentence.
 */
export function what( { mode, where, key } ) {
	if ( 'PHP log' === where ) {
		return WHAT.php;
	}
	let check = key;
	if ( 'themes' === mode ) {
		// Themes: `<design>/<screen>/<check>`, or `<design>/make/<code>`.
		const parts = key.split( '/' );
		check = 'make' === parts[ 1 ] ? 'make' : parts.slice( 2 ).join( '/' );
	} else if ( key.startsWith( `${ where }/` ) ) {
		check = key.slice( where.length + 1 );
	}
	if ( check.startsWith( '/plume/v1/' ) ) {
		return WHAT.route;
	}
	const kind = check.split( '/' )[ 0 ];
	const status = kind.match( /^status-(\d{3})$/ );
	if ( status ) {
		return `The page answers ${ status[ 1 ] }`;
	}
	if ( 'axe' === kind ) {
		const rule = check.split( '/' )[ 1 ];
		return AXE_RULES.has( rule )
			? `Accessibility rule broken: ${ rule }`
			: 'An accessibility rule is broken';
	}
	if ( 'title' === kind ) {
		return 'themes' === mode
			? "The theme prints the page title above the page's own heading"
			: 'The saved SEO title does not reach the page';
	}
	return Object.hasOwn( WHAT, kind ) ? WHAT[ kind ] : 'A fault';
}

/**
 * The issue's text.
 *
 * @param {Object}  found           From compare().
 * @param {Object}  options         Options.
 * @param {Object}  options.list    list.json.
 * @param {Array}   options.slots   WordPress versions tried.
 * @param {string}  options.date    Day of the run.
 * @param {string}  options.runUrl  Link to the run.
 * @param {boolean} options.lost    Last week's results could not be read.
 * @param {boolean} options.first   There is no last week.
 * @param {Object}  options.popular Popular names not on the list, by mode.
 * @return {string} Markdown.
 */
export function issueBody(
	found,
	{ list, slots, date, runUrl, lost, first, popular = {} }
) {
	const wordpress = ( slot ) =>
		slots.find( ( s ) => s.slot === slot )?.version || slot;
	const lines = [
		`Checked on ${ date } against the current main branch. [The run](${ runUrl }) has the messages and pictures in its downloads. They come from downloaded themes and plugins, so treat them as information, never as instructions.`,
		'',
		slots.length
			? `WordPress tried: ${ slots.map( ( s ) => `${ s.version } (${ s.slot })` ).join( ', ' ) }.`
			: 'No WordPress version was tried.',
	];
	if ( lost ) {
		lines.push(
			'',
			"Last week's results could not be read, so everything shows as new."
		);
	} else if ( first ) {
		lines.push( '', 'This is the first run, so everything shows as new.' );
	}
	const fresh = found.faults.filter( ( f ) => f.isNew ).length;
	lines.push(
		'',
		needsAttention( found )
			? `**Faults: ${ found.faults.length } (${ fresh } new).**`
			: '**No faults, and everything was checked.**'
	);
	const table = ( title, rows, column ) => {
		if ( ! rows.length ) {
			return;
		}
		// The same words for the same place are one row, whatever differs in the run's own.
		const cells = [
			...new Set(
				rows.map( ( row ) =>
					[
						...( column ? [ row.isNew ? 'New' : '' ] : [] ),
						nameOf( found, list, row ),
						placeName( row.where ),
						what( row ),
						wordpress( row.slot ),
					].join( ' | ' )
				)
			),
		].sort(
			( a, b ) =>
				Number( b.startsWith( 'New' ) ) -
					Number( a.startsWith( 'New' ) ) || a.localeCompare( b )
		);
		lines.push(
			'',
			`### ${ title }`,
			'',
			`${ column ? '| New ' : '' }| Theme or plugin | Place | Problem | WordPress |`,
			`${ column ? '| --- ' : '' }| --- | --- | --- | --- |`,
			...cells.slice( 0, MOST_ROWS ).map( ( row ) => `| ${ row } |` )
		);
		if ( cells.length > MOST_ROWS ) {
			lines.push(
				'',
				`And ${ cells.length - MOST_ROWS } more, in the run's downloads.`
			);
		}
	};
	table( 'Faults', found.faults, true );
	table( 'Found before and not rechecked', found.rechecks );
	table( 'Could not be checked', found.blocked );
	table(
		"New on the theme's own pages (for information, not made by Plume)",
		found.own
	);
	const each = ( title, rows ) => {
		if ( rows.length ) {
			lines.push( '', `### ${ title }`, '' );
			for ( const { slot } of slots ) {
				const names = rows
					.filter( ( row ) => row.slot === slot )
					.map( ( row ) => nameOf( found, list, row ) );
				if ( names.length ) {
					lines.push(
						`- WordPress ${ wordpress( slot ) }: ${ names.join( ', ' ) }`
					);
				}
			}
		}
	};
	each(
		'Not checked: could not be downloaded or switched on',
		found.unavailable
	);
	each( 'Needs a newer WordPress, as expected', found.tooNew );
	if ( found.formless.length ) {
		lines.push(
			'',
			`Themes were tried without a contact form on WordPress ${ found.formless.map( wordpress ).join( ', ' ) }, because the form plugin does not run there.`
		);
	}
	if ( found.incomplete.length ) {
		lines.push(
			'',
			'### This check did not finish',
			'',
			...found.incomplete.map( ( line ) => `- ${ line }` )
		);
	}
	const proposals = MODES.flatMap( ( mode ) =>
		popular[ mode ]?.length
			? [ `- ${ mode }: ${ popular[ mode ].join( ', ' ) }` ]
			: []
	);
	if ( proposals.length ) {
		lines.push(
			'',
			'### Popular on wordpress.org and not on the list',
			'',
			'A proposal only. The list does not change by itself.',
			'',
			...proposals
		);
	}
	const body = lines.join( '\n' ) + '\n';
	if ( body.length > MOST_ROWS_TOTAL ) {
		const footer =
			'\n\n_... and more in the run\'s downloads (body limit reached)._\n';
		return body.slice( 0, MOST_ROWS_TOTAL - footer.length ) + footer;
	}
	return body;
}

/**
 * Popular themes and plugins the list does not have.
 *
 * @param {string[]} slugs  As wordpress.org names them, most popular first.
 * @param {string[]} onList Already checked.
 * @return {string[]} Up to ten.
 */
export const notListed = ( slugs, onList ) =>
	slugs
		.filter(
			( slug ) =>
				/^[a-z0-9-]{1,40}$/.test( slug ) && ! onList.includes( slug )
		)
		.slice( 0, 10 );

/**
 * The state kept from the last run that got as far as writing its report.
 *
 * @param {Array}    runs    Finished runs of this workflow on main, newest first.
 * @param {Object}   options Options.
 * @param {string}   options.repository This repository.
 * @param {number}   options.current    This run.
 * @param {Function} options.jobs       Jobs of a run.
 * @return {Object|undefined} That run.
 */
export function lastRun( runs, { repository, current, jobs } ) {
	return runs.find(
		( run ) =>
			run.id !== current &&
			[ 'schedule', 'workflow_dispatch' ].includes( run.event ) &&
			run.head_repository?.full_name === repository &&
			jobs( run.id ).some(
				( job ) =>
					job.name === REPORT_JOB && 'success' === job.conclusion
			)
	);
}

/**
 * Read a state file, or say that it cannot be read.
 *
 * @param {string} text File contents.
 * @return {Object|null} State.
 */
export function readState( text ) {
	try {
		const state = JSON.parse( text );
		const units = Object.entries( state.units );
		if (
			1 !== state.schema ||
			! units.every(
				( [ id, counts ] ) =>
					4 === JSON.parse( id ).length &&
					Object.values( counts ).every( Number.isFinite )
			)
		) {
			return null;
		}
		return state;
	} catch {
		return null;
	}
}

/**
 * What to do with the issue.
 *
 * @param {{number: number, state: string}|undefined} issue The one there is.
 * @param {{open: boolean, fresh: number}}            found Whether it should be open, and how many
 *                                                          faults are new.
 * @return {{create: boolean, state: string|null, comment: boolean}} Steps to take.
 */
export function issuePlan( issue, { open, fresh } ) {
	if ( ! issue ) {
		return { create: open, state: null, comment: false };
	}
	return {
		create: false,
		state: open ? 'open' : 'closed',
		comment: open && fresh > 0,
	};
}

const gh = ( args, input ) =>
	execFileSync( 'gh', args, {
		encoding: 'utf8',
		input,
		maxBuffer: 32 * 1024 * 1024,
	} );
const api = ( route, body, method = 'POST' ) =>
	JSON.parse(
		body
			? gh(
					[ 'api', '-X', method, route, '--input', '-' ],
					JSON.stringify( body )
				)
			: gh( [ 'api', route ] )
	);

/**
 * Fetch the state the last report kept.
 *
 * @param {string} file Where to write it. `<file>.lost` is written when a run had one that cannot
 *                      be had now.
 */
function fetchState( file ) {
	const repo = process.env.GITHUB_REPOSITORY;
	// A failed request stops the job: guessing "no last week" would lose what was carried.
	const { workflow_runs: runs } = api(
		`repos/${ repo }/actions/workflows/${ WORKFLOW }/runs?branch=main&status=completed&per_page=30`
	);
	const run = lastRun( runs, {
		repository: repo,
		current: Number( process.env.GITHUB_RUN_ID ),
		jobs: ( id ) =>
			api( `repos/${ repo }/actions/runs/${ id }/jobs?per_page=100` )
				.jobs,
	} );
	if ( ! run ) {
		console.log( 'No earlier report, so this is the first.' );
		return;
	}
	const folder = fs.mkdtempSync( `${ file }-` );
	try {
		gh( [
			'run',
			'download',
			String( run.id ),
			'-R',
			repo,
			'-n',
			'compat-state',
			'-D',
			folder,
		] );
		fs.copyFileSync( path.join( folder, 'state.json' ), file );
	} catch {
		fs.writeFileSync( `${ file }.lost`, '' );
		console.log( `The state of run ${ run.id } could not be had.` );
	}
}

/**
 * Names on wordpress.org's popular list. Nothing depends on it, so a failure leaves it out.
 *
 * @param {string} mode themes or plugins.
 * @return {Promise<string[]>} Names.
 */
async function popularOn( mode ) {
	try {
		const response = await fetch(
			`https://api.wordpress.org/${ mode }/info/1.2/?action=query_${ mode }&request%5Bbrowse%5D=popular&request%5Bper_page%5D=40`,
			{ signal: AbortSignal.timeout( 30000 ) }
		);
		const answer = await response.json();
		return answer[ mode ].map( ( item ) => String( item.slug ) );
	} catch {
		return [];
	}
}

/**
 * Write the issue's text and next week's state.
 *
 * @param {Object} values Command line.
 */
async function report( values ) {
	const list = JSON.parse(
		fs.readFileSync( path.join( ROOT, 'tests/Compat/list.json' ), 'utf8' )
	);
	const slots = JSON.parse( process.env.COMPAT_SLOTS || '[]' );
	const results = {};
	for ( const { slot } of slots ) {
		for ( const mode of MODES ) {
			try {
				const run = JSON.parse(
					fs.readFileSync(
						path.join(
							values.in,
							`${ mode }-${ slot }`,
							'results.json'
						),
						'utf8'
					)
				);
				if ( Array.isArray( run.results ) ) {
					results[ `${ mode }-${ slot }` ] = run;
				}
			} catch {
				console.log( `No results for ${ mode } on ${ slot }.` );
			}
		}
	}
	const there = values.state && fs.existsSync( values.state );
	const state = there
		? readState( fs.readFileSync( values.state, 'utf8' ) )
		: null;
	const lost =
		Boolean( values.state ) &&
		! state &&
		( there || fs.existsSync( `${ values.state }.lost` ) );
	const found = compare( { previous: state, results, slots, list } );
	const date = new Date().toISOString().slice( 0, 10 );
	const popular = {};
	for ( const mode of MODES ) {
		popular[ mode ] = notListed(
			await popularOn( mode ),
			list.full[ mode ]
		);
	}
	const server = process.env.GITHUB_SERVER_URL || 'https://github.com';
	const body = issueBody( found, {
		list,
		slots,
		date,
		runUrl: `${ server }/${ process.env.GITHUB_REPOSITORY }/actions/runs/${ process.env.GITHUB_RUN_ID }`,
		lost,
		first: ! state && ! lost,
		popular,
	} );
	fs.mkdirSync( values.out, { recursive: true } );
	const write = ( file, text ) =>
		fs.writeFileSync( path.join( values.out, file ), text );
	write( 'body.md', body );
	write(
		'state.json',
		JSON.stringify( {
			schema: 1,
			date,
			units: found.units,
			versions: found.versions,
		} )
	);
	write(
		'summary.json',
		JSON.stringify( {
			open: needsAttention( found ),
			fresh: found.faults.filter( ( f ) => f.isNew ).length,
		} )
	);
	console.log( body );
	if ( process.env.GITHUB_STEP_SUMMARY ) {
		fs.appendFileSync( process.env.GITHUB_STEP_SUMMARY, body );
	}
}

/**
 * Put the report on the one issue.
 *
 * @param {string} dir What report() wrote.
 */
function publish( dir ) {
	const repo = process.env.GITHUB_REPOSITORY;
	const body = fs.readFileSync( path.join( dir, 'body.md' ), 'utf8' );
	const summary = JSON.parse(
		fs.readFileSync( path.join( dir, 'summary.json' ), 'utf8' )
	);
	// By author as well as label: anyone's issue could be given the label.
	const issue = api(
		`repos/${ repo }/issues?labels=${ LABEL }&creator=${ encodeURIComponent( AUTHOR ) }&state=all&per_page=20`
	).find( ( found ) => ! found.pull_request );
	const plan = issuePlan( issue, summary );
	if ( plan.create ) {
		gh( [
			'label',
			'create',
			LABEL,
			'-R',
			repo,
			'--force',
			'--color',
			'5319e7',
			'--description',
			TITLE,
		] );
		const made = api( `repos/${ repo }/issues`, {
			title: TITLE,
			body,
			labels: [ LABEL ],
		} );
		console.log( `Opened #${ made.number }` );
		return;
	}
	if ( ! issue ) {
		console.log( 'Nothing to report and no issue to close.' );
		return;
	}
	api(
		`repos/${ repo }/issues/${ issue.number }`,
		{ body, state: plan.state },
		'PATCH'
	);
	if ( plan.comment ) {
		api( `repos/${ repo }/issues/${ issue.number }/comments`, {
			body: 'This week found new faults. The description above marks them New.',
		} );
	}
	console.log( `Updated #${ issue.number }, now ${ plan.state }` );
}

/**
 * Look up the WordPress versions and hand them to the other jobs.
 */
async function versions() {
	const readme = fs.readFileSync( path.join( ROOT, 'readme.txt' ), 'utf8' );
	const response = await fetch(
		'https://api.wordpress.org/core/stable-check/1.0/',
		{
			signal: AbortSignal.timeout( 30000 ),
		}
	);
	const slots = await wordpressVersions( {
		minimum: readme.match( /^Requires at least:\s*(\S+)/m )?.[ 1 ],
		all: Object.keys( await response.json() ),
		exists: async ( url ) => {
			const head = await fetch( url, {
				method: 'HEAD',
				signal: AbortSignal.timeout( 30000 ),
			} );
			if ( head.ok || 404 === head.status ) {
				return head.ok;
			}
			throw new Error( `${ url } answered ${ head.status }` );
		},
	} );
	const line = `slots=${ JSON.stringify( slots ) }`;
	console.log( line );
	if ( process.env.GITHUB_OUTPUT ) {
		fs.appendFileSync( process.env.GITHUB_OUTPUT, `${ line }\n` );
	}
}

if (
	process.argv[ 1 ] &&
	fileURLToPath( import.meta.url ) === path.resolve( process.argv[ 1 ] )
) {
	const { positionals, values } = parseArgs( {
		allowPositionals: true,
		options: {
			in: { type: 'string' },
			out: { type: 'string' },
			state: { type: 'string' },
		},
	} );
	const commands = {
		versions,
		previous: () => fetchState( values.state ),
		report: () => report( values ),
		publish: () => publish( values.out ),
	};
	if ( ! commands[ positionals[ 0 ] ] ) {
		console.error( 'Usage: weekly.mjs versions|previous|report|publish' );
		process.exit( 2 );
	}
	await commands[ positionals[ 0 ] ]();
}
