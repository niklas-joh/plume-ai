#!/usr/bin/env node
/* eslint-disable no-console -- CLI script: its log lines show in the workflow run. */
/**
 * Prepares and applies the AI-written release summary (the readme.txt
 * Changelog entry that the owner reviews before a release).
 *
 *   node bin/readme-changelog-draft.mjs input [since-tag] [--pro]
 *       Prints what changed since the last release, one `Changelog:` note per
 *       item, grouped like the readme (New features, Bug fixes, Performance).
 *       The notes are read from each merged PR's description on GitHub, because
 *       the squash commit keeps only the PR title. Prints nothing when no release
 *       would be cut. A PR that would ship but has no `Changelog:` line is listed
 *       under its PR title, tagged so the model rewords it, and named in a warning.
 *       Its number also goes to the file in GAPS_FILE, when that is set, so the
 *       review PR can name it. Write `Changelog: none` if site owners will not
 *       notice the change.
 *       Where a note goes follows the release: the tag on the line, then the PR's
 *       `Plan:` line, then the files the PR changes (see "Which readme" in
 *       .claude/CLAUDE.md). Without `--pro` the notes are the Plume AI ones
 *       (readme.txt), grouped by area. With `--pro` they are the Plume Pro ones
 *       (plume-pro/readme.txt) from a PR of any type, in a flat list.
 *   node bin/readme-changelog-draft.mjs apply [--pro] <draft.md> [readme.txt]
 *       Checks the AI's draft and inserts it as a `= NEXT_VERSION =` entry in
 *       readme.txt, grouped by area, with New or Fix on each line. The release
 *       leaves a hand-written NEXT_VERSION entry alone and renames its heading
 *       to the real version and date (see bin/stamp-changelog-heading.mjs).
 *       With `--pro` the draft must have no area lines, and the entry goes into
 *       plume-pro/readme.txt in its own layout (no labels). When that
 *       readme already has a `= NEXT_VERSION =` entry it is left alone and the
 *       command exits 0.
 *
 * Commit bodies and PR text are untrusted input to the model, and its output is
 * untrusted text for the plugin page, so `apply` accepts only a fixed layout.
 */

import { execFileSync } from 'node:child_process';
import { appendFileSync, readFileSync, writeFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import {
	AREA_LABELS,
	capitalise,
	GENERAL_AREA,
	INTERNAL_SCOPES,
	LINKISH,
	FOOTER_PREFIX,
	areaFor,
	insertEntry,
	renderByArea,
	renderEntry,
	renderProEntry,
	routeNotes,
} from './readme-changelog.mjs';
import { createPrFiles, createPrLookup, repoFromEnv } from './pr-changelog.mjs';
import { safeFiles } from './changelog-targets.mjs';

/** Releasing commit types, and the readme heading each one lands under. */
const HEADINGS = {
	feat: 'New features',
	fix: 'Bug fixes',
	perf: 'Performance',
};

/** Heading for a Plume Pro note from any other commit type: the author wrote the line on purpose. */
const DEFAULT_HEADING = 'New features';

/** Marks a note that is only a PR title; the summary prompt tells the model to reword it. */
export const TITLE_TAG = '[from the PR title, so reword it for site owners]';

/**
 * Reads `type(scope)!: title (#123)` from a squash commit subject.
 *
 * @param {string} subject Commit subject.
 * @return {?{type: string, scope: string, title: string}} Parts, or null if not conventional.
 */
export function parseSubject( subject ) {
	const m = subject.match(
		/^(\w+)(?:\(([^)]*)\))?(!)?:\s*(.+?)(?:\s+\(#\d+\))?\s*$/
	);
	return m
		? { type: m[ 1 ].toLowerCase(), scope: m[ 2 ] || '', title: m[ 4 ] }
		: null;
}

/**
 * Items a release would carry, from commit subjects and the PRs behind them.
 *
 * Each note is routed as the release routes it (see routeNotes() in
 * bin/readme-changelog.mjs): the tag on the line, then the PR's Plan line, then the
 * files the PR changes. A note that looks like a link or address never reaches the
 * result as written: the PR title (tagged for rewording) takes its place when the
 * PR may have one, and otherwise it is left out, with a warning.
 *
 * @param {{sha: string, subject: string}[]} commits Commits since the last release, newest first.
 * @param {Function} lookup `( {sha, subject} ) => ?{number, title, body}`, see bin/pr-changelog.mjs.
 * @param {Object}   [options]
 * @param {'free'|'pro'} [options.side]   `free` (default) lists the Plume AI notes of feat, fix and perf PRs, by area.
 *                                        `pro` lists the Plume Pro notes of a PR of any type, with no areas.
 * @param {Function} [options.filesOf]    `( prNumber ) => ?string[]`, the files a PR changes; null when unknown (then
 *                                        Plume AI). Only called when a decision needs it.
 * @param {Function} [options.warn]       Receives one line per problem worth naming (an unreadable line, an unknown tag).
 * @return {{groups: Object<string,Object<string,string[]>>, missing: {number: number, subject: string}[], unmapped: {sha: string, subject: string}[], ambiguous: {number: number, subject: string}[]}}
 *         Notes by readme heading, then by area (empty when nothing ships); PRs that would ship
 *         with no `Changelog:` line, which are also in the groups under their title; releasing
 *         commits that belong to no PR; PRs whose untagged line went to Plume AI only because
 *         their files ship in both plugins.
 */
export function collectItems(
	commits,
	lookup,
	{ side = 'free', filesOf = () => null, warn = () => {} } = {}
) {
	const groups = {};
	const missing = [];
	const unmapped = [];
	const ambiguous = [];
	const seen = new Set();
	for ( const { sha, subject } of commits ) {
		const parsed = parseSubject( subject );
		const releasing = Boolean( parsed && HEADINGS[ parsed.type ] );
		// Plume AI reads only the releasing types, as CHANGELOG.md does. A Plume
		// Pro note can sit on a PR of any type (a chore(pro) PR, say), so every
		// commit is looked up there; the release commit never has a PR.
		if (
			side === 'free' ? ! releasing : /^chore\(release\)/.test( subject )
		) {
			continue;
		}
		const heading =
			( releasing && HEADINGS[ parsed.type ] ) || DEFAULT_HEADING;
		const pr = lookup( { sha, subject } );
		if ( ! pr ) {
			if ( releasing ) {
				unmapped.push( { sha, subject } );
			}
			continue;
		}
		// One PR can reach main as more than one commit; read it once.
		if ( seen.has( pr.number ) ) {
			continue;
		}
		seen.add( pr.number );
		const scope = parsed ? parsed.scope.toLowerCase() : '';
		const route = routeNotes( {
			body: pr.body,
			side,
			filesOf: () => filesOf( pr.number ),
			// The title is only the stand-in for a missing line, so the model is told to reword it.
			title: ( reason ) => {
				if (
					! parsed ||
					INTERNAL_SCOPES.has( scope ) ||
					( side === 'pro' && ! releasing )
				) {
					return null;
				}
				const text = capitalise( parsed.title );
				// A title that replaces a link-like note must not look like one itself.
				return reason === 'link' && LINKISH.test( text )
					? null
					: `${ text } ${ TITLE_TAG }`;
			},
			label: `#${ pr.number }`,
			warn,
		} );
		if ( route.ambiguous ) {
			ambiguous.push( { number: pr.number, subject } );
		}
		if ( route.fromTitle ) {
			missing.push( { number: pr.number, subject } );
		}
		if ( route.notes.length ) {
			const byArea = ( groups[ heading ] ||= {} );
			// Two PRs can carry the same line; list it once under the heading.
			const listed = new Set( Object.values( byArea ).flat() );
			const fresh = route.notes.filter( ( n ) => ! listed.has( n ) );
			if ( fresh.length ) {
				( byArea[
					side === 'pro' ? GENERAL_AREA : areaFor( parsed.scope )
				] ||= [] ).push( ...fresh );
			}
		}
	}
	return { groups, missing, unmapped, ambiguous };
}

/**
 * Markdown the model reads: headings, then area lines when a heading covers
 * two or more areas, with one note per bullet.
 *
 * @param {Object<string,Object<string,string[]>>} groups Notes by readme heading and area.
 * @param {Object}  [options]
 * @param {boolean} [options.flat] List each heading's notes as plain bullets, with no area lines (Plume Pro).
 * @return {string} Markdown, empty when there are no notes.
 */
export function formatItems( groups, { flat = false } = {} ) {
	return Object.values( HEADINGS )
		.filter( ( h ) => groups[ h ] )
		.map(
			( h ) =>
				`**${ h }**\n\n${
					flat
						? AREA_LABELS.flatMap( ( l ) => groups[ h ][ l ] || [] )
								.map( ( n ) => `* ${ n }` )
								.join( '\n' )
						: renderByArea( groups[ h ], true )
				}`
		)
		.join( '\n\n' );
}

/** Most bullets a release page entry should carry; more is pointed out. */
const MAX_BULLETS = 40;

/** Most flagged lines listed per readme, so the review PR description stays small. */
const MAX_FLAGGED = 20;

/** Longest bullet line, in characters, before it is pointed out. The summary prompt asks for 240; this gives the model a small buffer. */
const MAX_BULLET_LENGTH = 260;

/** Longest one line summary before it is pointed out. The summary prompt asks for 150. */
const MAX_SUMMARY_LENGTH = 180;

/**
 * Wording the writing rules advise against: exclamation marks, emoji, hype and
 * phrases that imply the plugin was poor before. A word list cannot judge tone
 * ("a fixed price" is fine), so a match is only shown to the owner, who reviews
 * the draft anyway. It never fails the run.
 */
const WORDING =
	/!|\p{Extended_Pictographic}|\b(?:fixed|finally|no[\s\p{Pd}]+longer|properly|amazing|incredible|stunning|revolutionary|game[\s\p{Pd}]+chang\w*|powerful|supercharge\w*|unleash\w*|ultimate|seamless\w*|effortless\w*)\b/iu;

/**
 * Notes the owner should read twice: questionable wording or an overlong line.
 *
 * @param {Object<string,{note: string}[]>} sections Output of draftSections().
 * @return {string[]} Those notes, in draft order.
 */
export function flaggedNotes( sections ) {
	return Object.values( sections )
		.flat()
		.map( ( n ) => n.note )
		.filter(
			( note ) =>
				note.length + 2 > MAX_BULLET_LENGTH || WORDING.test( note )
		);
}

/**
 * Checks the model's draft and returns the cleaned readme entry body (dashes
 * folded to commas, `&<>` encoded). Throws when the draft is not in the fixed layout.
 *
 * Plain text only: no links, images, code, line breaks other than "\n", or
 * anything that could pass for a readme heading. One `Summary: ...` line, the
 * entry's one line overview, may come before the first heading.
 *
 * @param {string} draft Text the model wrote.
 * @param {Object}  [options]
 * @param {boolean} [options.areas] Whether area lines (`*Chat*`) are allowed. The Plume Pro draft is flat, so it passes false.
 * @return {string} Clean entry body, without the version heading.
 */
export function checkAndCleanDraft(
	draft,
	{ areas: areasAllowed = true } = {}
) {
	// A lone CR must be seen before CRLF is folded; then compatibility forms
	// (fullwidth letters and the like) are folded so the checks below see them.
	const raw = draft.replace( /\r\n/g, '\n' );
	if ( /\r/.test( raw ) ) {
		throw new Error( 'The draft has unusual line breaks' );
	}
	const text = raw.normalize( 'NFKC' );
	// Control, invisible (zero width, bidi), private-use, unassigned and line separator characters.
	if (
		/[\p{Cc}\p{Cf}\p{Co}\p{Cn}\p{Zl}\p{Zp}]/u.test(
			text.replace( /\n/g, '' )
		)
	) {
		throw new Error( 'The draft has control or invisible characters' );
	}
	const allowed = new Set( Object.values( HEADINGS ) );
	const areas = new Set( AREA_LABELS );
	const seen = new Set();
	let seenAreas = new Set();
	const out = [];
	let heading = null;
	let area = null;
	let bulletsInArea = 0;
	let flatBullets = 0;
	let bulletsInHeading = 0;
	let bullets = 0;
	let summaries = 0;
	const closeArea = () => {
		if ( area && ! bulletsInArea ) {
			throw new Error( `Area with no bullets: ${ area }` );
		}
	};
	const closeHeading = () => {
		closeArea();
		if ( heading && ! bulletsInHeading ) {
			throw new Error( `Heading with no bullets: ${ heading }` );
		}
		if ( seenAreas.size && flatBullets ) {
			throw new Error( `Bullets outside an area under ${ heading }` );
		}
	};
	for ( const row of text.split( '\n' ) ) {
		const line = row
			// The owner's house style: no en or em dashes.
			.replace( /\s*[\u2013\u2014]\s*/g, ', ' )
			.replace( /&(?!(?:amp|lt|gt);)/g, '&amp;' )
			.replace( /</g, '&lt;' )
			.replace( />/g, '&gt;' )
			.trimEnd();
		if ( ! line.trim() ) {
			out.push( '' );
			continue;
		}
		const h = line.match( /^\*\*(.+)\*\*$/ );
		// It has to start with a letter or digit, so it can never read as a
		// heading or a bullet once it is in the readme.
		if ( ! heading && /^Summary: [\p{L}\p{N}]/u.test( line ) ) {
			if ( summaries++ ) {
				throw new Error( 'The draft has more than one Summary line' );
			}
			if ( LINKISH.test( line ) ) {
				throw new Error(
					`Summary has a link, image or code: ${ line.slice( 0, 80 ) }`
				);
			}
			// It would be read as the changelog's footer, and the entry under
			// it would be dropped at the next release.
			if ( line.startsWith( `Summary: ${ FOOTER_PREFIX }` ) ) {
				throw new Error( 'Summary reads as the changelog footer' );
			}
			out.push( line );
		} else if ( h ) {
			if ( ! allowed.has( h[ 1 ] ) || seen.has( h[ 1 ] ) ) {
				throw new Error( `Unexpected or repeated heading: ${ line }` );
			}
			closeHeading();
			heading = h[ 1 ];
			seen.add( heading );
			bulletsInHeading = 0;
			area = null;
			flatBullets = 0;
			seenAreas = new Set();
			out.push( line );
		} else if ( heading && /^\*[^*\s][^*]*\*$/.test( line ) ) {
			// An area line such as "*Chat*": known labels only, once per heading.
			if ( ! areasAllowed ) {
				throw new Error(
					`This draft has no area lines: ${ line.slice( 0, 80 ) }`
				);
			}
			const label = line.slice( 1, -1 );
			if ( ! areas.has( label ) || seenAreas.has( label ) ) {
				throw new Error( `Unexpected or repeated area: ${ line }` );
			}
			closeArea();
			area = label;
			seenAreas.add( label );
			bulletsInArea = 0;
			out.push( line );
		} else if ( heading && /^\* \S/.test( line ) ) {
			// The script adds these labels, so a draft that carries its own is wrong.
			if ( /^\* (?:New|Fix):/i.test( line ) ) {
				throw new Error(
					`Bullet carries its own New: or Fix: label: ${ line.slice( 0, 80 ) }`
				);
			}
			if ( LINKISH.test( line ) ) {
				throw new Error(
					`Bullet has a link, image or code: ${ line.slice( 0, 80 ) }`
				);
			}
			bullets++;
			bulletsInHeading++;
			bulletsInArea++;
			if ( ! area ) {
				flatBullets++;
			}
			out.push( line );
		} else {
			throw new Error(
				`Line is not a heading or a bullet: ${ line.slice( 0, 80 ) }`
			);
		}
	}
	closeHeading();
	if ( ! bullets ) {
		throw new Error( 'The draft has 0 bullets; expected at least 1' );
	}
	return out
		.join( '\n' )
		.replace( /\n{3,}/g, '\n\n' )
		.trim();
}

/**
 * Turns the checked draft (headings, optional area lines, bullets) into the
 * notes the plugin page layout is built from. The New and Fix labels
 * come from the heading the model used, not from its wording, so they cannot
 * be skipped or invented.
 *
 * @param {string} clean Output of checkAndCleanDraft().
 * @return {Object<string,{note: string, area: ?string}[]>} Notes (no bullet mark) by readme heading, with the area line each sat under.
 */
export function draftSections( clean ) {
	const sections = {};
	let heading = null;
	let area = null;
	for ( const line of clean.split( '\n' ) ) {
		const h = line.match( /^\*\*(.+)\*\*$/ );
		const a = line.match( /^\*([^*\s][^*]*)\*$/ );
		if ( h ) {
			heading = h[ 1 ];
			area = null;
		} else if ( heading && a ) {
			area = a[ 1 ];
		} else if ( heading && /^\* \S/.test( line ) ) {
			( sections[ heading ] ||= [] ).push( {
				note: line.slice( 2 ),
				area,
			} );
		}
	}
	return sections;
}

/**
 * Reads the one line overview of the entry from a checked draft.
 *
 * @param {string} clean Output of checkAndCleanDraft().
 * @return {string} The line without its `Summary:` mark, or "" when the draft has none.
 */
export function draftSummary( clean ) {
	return clean.match( /^Summary: (.+)$/m )?.[ 1 ] ?? '';
}

function git( ...args ) {
	return execFileSync( 'git', args, { encoding: 'utf8' } );
}

/**
 * Lists the commits since a tag, newest first.
 *
 * @param {string} tag Release tag to count from.
 * @return {{sha: string, subject: string}[]} Commits in `tag..HEAD`.
 */
export function listCommits( tag ) {
	const log = execFileSync(
		'git',
		[ 'log', '--format=%H%x1f%s%x1e', `${ tag }..HEAD`, '--' ],
		{ encoding: 'utf8', stdio: [ 'ignore', 'pipe', 'pipe' ] }
	);
	return log
		.split( '\x1e' )
		.map( ( c ) => c.trim() )
		.filter( Boolean )
		.map( ( c ) => {
			const [ sha, subject = '' ] = c.split( '\x1f' );
			return { sha, subject };
		} );
}

/**
 * Names the lines of a written readme that the owner should read twice, in the
 * log and, as `path:line`, in WORDING_FILE for the review PR. Only paths and
 * line numbers go there, so nothing written in a PR can reach its description.
 *
 * @param {string}                          readmePath Readme that was written.
 * @param {string}                          readme     Its new contents.
 * @param {Object<string,{note: string}[]>} sections   Output of draftSections().
 * @param {string}                          summary    Output of draftSummary().
 */
function pointOut( readmePath, readme, sections, summary ) {
	const total = Object.values( sections ).flat().length;
	if ( total > MAX_BULLETS ) {
		report(
			'warning',
			`${ readmePath } has ${ total } new bullets, more than ${ MAX_BULLETS }.`
		);
	}
	const lines = readme.split( '\n' );
	// Search from the new entry down, so an older line with the same ending is not picked.
	const start = lines.indexOf( '= NEXT_VERSION =' );
	const flagged = flaggedNotes( sections );
	if (
		summary.length > MAX_SUMMARY_LENGTH ||
		( summary && WORDING.test( summary ) )
	) {
		flagged.unshift( summary );
	}
	for ( const note of flagged.slice( 0, MAX_FLAGGED ) ) {
		const at =
			lines.findIndex( ( l, i ) => i > start && l.endsWith( note ) ) + 1;
		if ( ! at ) {
			continue;
		}
		report(
			'warning',
			`Check the wording or length of ${ readmePath } line ${ at }.`
		);
		if ( process.env.WORDING_FILE ) {
			appendFileSync(
				process.env.WORDING_FILE,
				`${ readmePath }:${ at }\n`
			);
		}
	}
}

/**
 * Prints a message the way the workflow log shows it: as an annotation in
 * Actions, as plain text elsewhere. Control characters are removed first, so
 * text from a PR title cannot start a workflow command of its own.
 *
 * @param {'error'|'warning'|'notice'} level   Annotation level.
 * @param {string}                     message One line.
 */
export function report( level, message ) {
	const line = message.replace( /[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]+/gu, ' ' );
	console.error(
		process.env.GITHUB_ACTIONS === 'true' ? `::${ level }::${ line }` : line
	);
}

function main( argv ) {
	// `--pro` picks the Plume Pro page (plume-pro/readme.txt) for both commands.
	const args = argv.filter( ( x ) => x !== '--pro' );
	const pro = args.length !== argv.length;
	const [ cmd, a, b ] = args;
	if ( cmd === 'input' ) {
		const tag =
			a ||
			git(
				'describe',
				'--tags',
				'--abbrev=0',
				'--match',
				'v[0-9]*'
			).trim();
		const repo = repoFromEnv();
		const { groups, missing, unmapped } = collectItems(
			listCommits( tag ),
			createPrLookup( { repo } ),
			{
				side: pro ? 'pro' : 'free',
				// The files are read like the PR descriptions: with PR_READ_TOKEN
				// when it is set, else the token `gh` finds (GH_TOKEN in Actions).
				filesOf: safeFiles( createPrFiles( { repo } ), ( m ) =>
					report( 'warning', m )
				),
				warn: ( m ) => report( 'warning', m ),
			}
		);
		for ( const { sha, subject } of unmapped ) {
			report(
				'warning',
				`${ sha.slice( 0, 7 ) } "${ subject }" belongs to no pull request, so it is left out of the summary.`
			);
		}
		for ( const { number, subject } of missing ) {
			report(
				'warning',
				`#${ number } "${ subject }" has no Changelog line in its description, so its PR title is used${ pro ? ' for Plume Pro' : '' }.`
			);
		}
		if ( missing.length ) {
			report(
				'warning',
				'Add "Changelog: <one line for site owners>" to each pull request above (or "Changelog: none" if site owners will not notice the change) and redraft the summary.'
			);
			if ( process.env.GAPS_FILE ) {
				writeFileSync(
					process.env.GAPS_FILE,
					missing.map( ( m ) => m.number ).join( ' ' )
				);
			}
		}
		const text = formatItems( groups, { flat: pro } );
		if ( text ) {
			console.log( text );
		}
		return 0;
	}
	if ( cmd === 'apply' && a ) {
		const readmePath = b || ( pro ? 'plume-pro/readme.txt' : 'readme.txt' );
		const readme = readFileSync( readmePath, 'utf8' );
		const clean = checkAndCleanDraft( readFileSync( a, 'utf8' ), {
			areas: ! pro,
		} );
		const sections = draftSections( clean );
		const summary = draftSummary( clean );
		if ( ! summary ) {
			// Advisory: a failed run would leave the release with no reviewed notes.
			report(
				'warning',
				`The draft for ${ readmePath } has no Summary line, so the entry has no one line overview. Add it by hand or redraft.`
			);
		}
		const entry = pro
			? renderProEntry(
					'NEXT_VERSION',
					Object.fromEntries(
						Object.entries( sections ).map( ( [ h, notes ] ) => [
							h,
							notes.map( ( n ) => n.note ),
						] )
					),
					summary
				)
			: renderEntry( 'NEXT_VERSION', sections, summary );
		const updated = insertEntry( readme, entry, 'NEXT_VERSION' );
		if ( updated === readme ) {
			// Plume Pro's readme has had a hand-written entry here before, so leaving
			// it is not a failure; the release keeps the file as it is either way.
			if ( pro ) {
				console.log(
					`${ readmePath } already has a summary for this release, leaving it`
				);
				return 0;
			}
			console.error( 'readme.txt already has an entry for this release' );
			return 1;
		}
		writeFileSync( readmePath, updated );
		pointOut( readmePath, updated, sections, summary );
		return 0;
	}
	console.error(
		'Usage: readme-changelog-draft.mjs input [tag] [--pro] | apply [--pro] <draft.md> [readme.txt]'
	);
	return 1;
}

if ( process.argv[ 1 ] === fileURLToPath( import.meta.url ) ) {
	try {
		process.exitCode = main( process.argv.slice( 2 ) );
	} catch ( e ) {
		console.error( e.message );
		process.exitCode = 1;
	}
}
