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
import {
	issueBody,
	MODES,
	needsAttention,
	versionLike,
} from './weekly-issue.mjs';

const ROOT = path.resolve(
	path.dirname( fileURLToPath( import.meta.url ) ),
	'../..'
);
const BUILT_IN = { themes: 'twentytwentyfive', plugins: 'none' };
const WORKFLOW = 'compat-weekly.yml';
const REPORT_JOB = 'Report';
const LABEL = 'compat-weekly';
const TITLE = 'Weekly theme and plugin compatibility';
const AUTHOR = 'github-actions[bot]';
const THEMES_LINK_STYLE = /\/axe\/(link-in-text-block$|color-contrast\/link\/)/;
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
			// A probe that fails stops the run: with no beta slot its faults would be dropped unseen.
			if ( await exists( beta.url ) ) {
				return [ ...slots, beta ];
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
export const listed = ( list, mode ) => {
	const names = [ ...list[ mode ], ...list.more[ mode ] ];
	return 'themes' === mode
		? names
		: [ 'none', ...names, list.busy.join( '+' ) ];
};

/** No page has this many of one fault, so a larger count is not believed. */
const MOST_OF_ONE = 1e6;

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
		// Every real one has a slash, and a name without one could be a property of every object.
		if ( ! key.includes( '/' ) ) {
			continue;
		}
		if ( ! places.has( where ) ) {
			places.set( where, { counts: {}, blocked: [] } );
		}
		const place = places.get( where );
		if ( finding?.blocked ) {
			place.blocked.push( key );
		} else {
			const count = Number( finding.count );
			place.counts[ key ] =
				( place.counts[ key ] || 0 ) +
				( count > 0 && count < MOST_OF_ONE ? count : 1 );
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
 * List last week's faults in one place as not looked at this time, but for those seen again.
 *
 * @param {Array}       rechecks Rows to add to.
 * @param {Object}      row      Slot, mode and subject.
 * @param {Map}         prior    Last week's places.
 * @param {string}      where    Place.
 * @param {Set<string>} [seen]   Findings that were seen.
 */
function recheck( rechecks, row, prior, where, seen = new Set() ) {
	const counts = prior.get( where ) || {};
	const ordinary = prior.get( ordinaryPlace( where ) ) || {};
	for ( const key of Object.keys( counts ) ) {
		if (
			! seen.has( key ) &&
			excess( row.mode, where, key, counts, ordinary )
		) {
			rechecks.push( { ...row, where, key } );
		}
	}
}

/**
 * Set this week's results beside last week's.
 *
 * @param {Object}      options          Options.
 * @param {Object|null} options.previous Last week's state.
 * @param {Object}      options.results  `results.json` by `<mode>-<slot>`.
 * @param {Array}       options.slots    From wordpressVersions(), empty when that failed.
 * @param {Object}      options.list     list.json.
 * @param {boolean}     [options.lost]   There was a last week, but it could not be read.
 * @return {Object} Rows for the issue and the state to keep.
 */
export function compare( { previous, results, slots, list, lost } ) {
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
	if ( lost ) {
		out.incomplete.push(
			"Last week's results could not be read, so everything shows as new and nothing is carried over."
		);
	}
	if ( ! slots.length ) {
		out.incomplete.push( 'The WordPress versions could not be looked up.' );
		out.units = { ...previous?.units };
		for ( const [ group, places ] of before ) {
			const [ slot, mode, subject ] = JSON.parse( group );
			for ( const where of places.keys() ) {
				recheck( out.rechecks, { slot, mode, subject }, places, where );
			}
		}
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
	// What a case lists when it got as far as being checked.
	const tried = 'themes' === mode ? 'pages' : 'ran';
	const triedSomewhere = ( subject ) =>
		Object.entries( results ).some(
			( [ name, other ] ) =>
				name.startsWith( `${ mode }-` ) &&
				other.results.some(
					( r ) =>
						r?.subject === subject &&
						Array.isArray( r.head?.[ tried ] )
				)
		);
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
		const carry = () => {
			for ( const [ where, counts ] of prior ) {
				keep( where, counts );
				recheck( out.rechecks, row, prior, where );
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
			// A newer WordPress that did try it speaks for it. If none did, nothing has looked.
			if ( ! triedSomewhere( subject ) ) {
				carry();
			}
			continue;
		}
		const error = result.head?.error;
		if (
			result.skipped ||
			( 'string' === typeof error &&
				error.startsWith( 'could not be switched on' ) )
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
		if ( error || ! Array.isArray( result.head?.[ tried ] ) ) {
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
		const formless = 'themes' === mode && false === run.forms;
		compareCase( { out, row, result, prior, keep, formless } );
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
 * @param {Function} options.keep     Keeps a place's findings for next week.
 * @param {boolean}  options.formless Whether the themes were tried without a contact form.
 */
function compareCase( { out, row, result, prior, keep, formless } ) {
	const { mode } = row;
	const places = byPlace( result.head.findings );
	const looks = [
		...( Array.isArray( result.head.pages ) ? result.head.pages : [] ),
		'ordinary page',
	];
	// A design that could not be made has no pages this week, so theirs are not looked at.
	const refused = ( where ) =>
		[ ...places.keys() ].some(
			( made ) =>
				made.endsWith( ' design' ) && where.startsWith( `${ made }, ` )
		);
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
		...[ ...prior.keys() ].filter( ( where ) => short || refused( where ) ),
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
			recheck( out.rechecks, row, prior, where );
			continue;
		}
		const unsure = short || place.blocked.length > 0 || refused( where );
		// With no form on the page, last week's form faults were not looked at.
		const unseen = Object.keys( was ).filter(
			( key ) => formless && key.includes( '/form-' )
		);
		keep(
			where,
			unsure
				? merge( was, place.counts )
				: merge(
						Object.fromEntries(
							unseen.map( ( key ) => [ key, was[ key ] ] )
						),
						place.counts
					)
		);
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
			recheck( out.rechecks, row, prior, where, seen );
		} else if ( unseen.length ) {
			const looked = Object.keys( was ).filter(
				( key ) => ! unseen.includes( key )
			);
			recheck(
				out.rechecks,
				row,
				prior,
				where,
				new Set( [ ...seen, ...looked ] )
			);
		}
	}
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
	const { artifacts } = api(
		`repos/${ repo }/actions/runs/${ run.id }/artifacts?name=compat-state`
	);
	if ( ! artifacts.some( ( artifact ) => ! artifact.expired ) ) {
		fs.writeFileSync( `${ file }.lost`, '' );
		console.log( `Run ${ run.id } no longer has its state.` );
		return;
	}
	// A download that fails stops the job, so that the state is not written over with less.
	const folder = fs.mkdtempSync( `${ file }-` );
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
	const found = compare( { previous: state, results, slots, list, lost } );
	const date = new Date().toISOString().slice( 0, 10 );
	const popular = {};
	for ( const mode of MODES ) {
		popular[ mode ] = notListed(
			await popularOn( mode ),
			listed( list, mode )
		);
	}
	const server = process.env.GITHUB_SERVER_URL || 'https://github.com';
	const body = issueBody( found, {
		list,
		slots,
		date,
		runUrl: `${ server }/${ process.env.GITHUB_REPOSITORY }/actions/runs/${ process.env.GITHUB_RUN_ID }`,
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
