#!/usr/bin/env node
/* eslint-disable no-console -- CLI script: its log lines show in the workflow run. */
/**
 * Prepares and applies the AI-written release summary (the readme.txt
 * Changelog entry that the owner reviews before a release).
 *
 *   node bin/readme-changelog-draft.mjs input [since-tag]
 *       Prints what changed since the last release, one `Changelog:` note per
 *       item, grouped like the readme (New features, Bug fixes, Performance).
 *       The notes are read from each merged PR's description on GitHub, because
 *       the squash commit keeps only the PR title. Prints nothing when no release
 *       would be cut. A PR that would ship but has no `Changelog:` line is listed
 *       under its PR title, tagged so the model rewords it, and named in a warning.
 *       Its number also goes to the file in GAPS_FILE, when that is set, so the
 *       review PR can name it. Write `Changelog: none` if site owners will not
 *       notice the change.
 *   node bin/readme-changelog-draft.mjs apply <draft.md> [readme.txt]
 *       Checks the AI's draft and inserts it as a `= NEXT_VERSION =` entry in
 *       readme.txt, with a "Release Date" line and `New:` or `Fix:` in front of
 *       features and fixes. The release leaves a hand-written NEXT_VERSION entry alone
 *       and renames it to the real version and date (see bin/readme-changelog.mjs).
 *
 * Commit bodies and PR text are untrusted input to the model, and its output is
 * untrusted text for the plugin page, so `apply` accepts only a fixed layout.
 */

import { execFileSync } from 'node:child_process';
import { readFileSync, writeFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import {
	AREA_LABELS,
	capitalise,
	DATE_PLACEHOLDER,
	INTERNAL_SCOPES,
	LINKISH,
	areaFor,
	insertEntry,
	parseChangelogLines,
	renderByArea,
	renderEntry,
} from './readme-changelog.mjs';
import { createPrLookup, repoFromEnv } from './pr-changelog.mjs';

/** Releasing commit types, and the readme heading each one lands under. */
const HEADINGS = {
	feat: 'New features',
	fix: 'Bug fixes',
	perf: 'Performance',
};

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
 * @param {{sha: string, subject: string}[]} commits Commits since the last release, newest first.
 * @param {Function} lookup `( {sha, subject} ) => ?{number, title, body}`, see bin/pr-changelog.mjs.
 * @return {{groups: Object<string,Object<string,string[]>>, missing: {number: number, subject: string}[], unmapped: {sha: string, subject: string}[]}}
 *         Notes by readme heading, then by area (empty when nothing ships); PRs that would ship
 *         with no `Changelog:` line, which are also in the groups under their title;
 *         releasing commits that belong to no PR.
 */
export function collectItems( commits, lookup ) {
	const groups = {};
	const missing = [];
	const unmapped = [];
	const seen = new Set();
	for ( const { sha, subject } of commits ) {
		const parsed = parseSubject( subject );
		const heading = parsed && HEADINGS[ parsed.type ];
		if ( ! heading ) {
			continue;
		}
		const pr = lookup( { sha, subject } );
		if ( ! pr ) {
			unmapped.push( { sha, subject } );
			continue;
		}
		// One PR can reach main as more than one commit; read it once.
		if ( seen.has( pr.number ) ) {
			continue;
		}
		seen.add( pr.number );
		const notes = parseChangelogLines( pr.body );
		if ( ! notes ) {
			if ( ! INTERNAL_SCOPES.has( parsed.scope.toLowerCase() ) ) {
				missing.push( { number: pr.number, subject } );
				const byArea = ( groups[ heading ] ||= {} );
				const bullet = `${ capitalise( parsed.title ) } ${ TITLE_TAG }`;
				const listed = new Set( Object.values( byArea ).flat() );
				if ( ! listed.has( bullet ) ) {
					( byArea[ areaFor( parsed.scope ) ] ||= [] ).push( bullet );
				}
			}
			continue;
		}
		if ( notes.length ) {
			const byArea = ( groups[ heading ] ||= {} );
			// Two PRs can carry the same line; list it once under the heading.
			const listed = new Set( Object.values( byArea ).flat() );
			const fresh = notes.filter( ( n ) => ! listed.has( n ) );
			if ( fresh.length ) {
				( byArea[ areaFor( parsed.scope ) ] ||= [] ).push( ...fresh );
			}
		}
	}
	return { groups, missing, unmapped };
}

/**
 * Markdown the model reads: headings, then area lines when a heading covers
 * two or more areas, with one note per bullet.
 *
 * @param {Object<string,Object<string,string[]>>} groups Notes by readme heading and area.
 * @return {string} Markdown, empty when there are no notes.
 */
export function formatItems( groups ) {
	return Object.values( HEADINGS )
		.filter( ( h ) => groups[ h ] )
		.map( ( h ) => `**${ h }**\n\n${ renderByArea( groups[ h ], true ) }` )
		.join( '\n\n' );
}

/** Most bullets a release page entry may carry; a runaway draft is rejected. */
const MAX_BULLETS = 40;

/** Longest bullet line, in characters, a draft may carry. The summary prompt asks for 240; this limit gives the model a small buffer. */
const MAX_BULLET_LENGTH = 260;

/**
 * Wording the owner's brief rules out: exclamation marks, emoji, and phrases
 * that imply the plugin was poor before. The prompt asks for the same; this
 * makes the rule a check, so a draft that breaks it fails instead of shipping.
 */
const BANNED =
	/!|\p{Extended_Pictographic}|\b(?:fixed|finally|no[\s\p{Pd}]+longer|properly|amazing|incredible|stunning|revolutionary|game[\s\p{Pd}]+chang\w*|powerful|supercharge\w*|unleash\w*|ultimate|seamless\w*|effortless\w*)\b/iu;

/**
 * Checks the model's draft and returns the cleaned readme entry body (dashes
 * folded to commas, `&<>` encoded). Throws when the draft is not in the fixed layout.
 *
 * Plain text only: no links, images, code, line breaks other than "\n", or
 * anything that could pass for a readme heading.
 *
 * @param {string} draft Text the model wrote.
 * @return {string} Clean entry body, without the version heading.
 */
export function checkAndCleanDraft( draft ) {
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
		if ( h ) {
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
			if ( line.length > MAX_BULLET_LENGTH ) {
				throw new Error(
					`Bullet is longer than ${ MAX_BULLET_LENGTH } characters, shorten it: ${ line.slice( 0, 80 ) }`
				);
			}
			// The script adds these labels, so a draft that carries its own is wrong.
			if ( /^\* (?:New|Fix):/i.test( line ) ) {
				throw new Error(
					`Bullet carries its own New: or Fix: label: ${ line.slice( 0, 80 ) }`
				);
			}
			if ( LINKISH.test( line ) || BANNED.test( line ) ) {
				throw new Error(
					`Bullet breaks the writing rules: ${ line.slice( 0, 80 ) }`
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
	if ( ! bullets || bullets > MAX_BULLETS ) {
		throw new Error(
			`The draft has ${ bullets } bullets; expected 1 to ${ MAX_BULLETS }`
		);
	}
	return out
		.join( '\n' )
		.replace( /\n{3,}/g, '\n\n' )
		.trim();
}

/**
 * Turns the checked draft (headings, optional area lines, bullets) into the
 * notes the plugin page layout is built from. The `New:` and `Fix:` labels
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

function git( ...args ) {
	return execFileSync( 'git', args, { encoding: 'utf8' } );
}

/**
 * Prints a message the way the workflow log shows it: as an annotation in
 * Actions, as plain text elsewhere. Control characters are removed first, so
 * text from a PR title cannot start a workflow command of its own.
 *
 * @param {'error'|'warning'} level   Annotation level.
 * @param {string}            message One line.
 */
function report( level, message ) {
	const line = message.replace( /[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]+/gu, ' ' );
	console.error(
		process.env.GITHUB_ACTIONS === 'true' ? `::${ level }::${ line }` : line
	);
}

function main( [ cmd, a, b ] ) {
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
		const log = git(
			'log',
			'--format=%H%x1f%s%x1e',
			`${ tag }..HEAD`,
			'--'
		);
		const commits = log
			.split( '\x1e' )
			.map( ( c ) => c.trim() )
			.filter( Boolean )
			.map( ( c ) => {
				const [ sha, subject = '' ] = c.split( '\x1f' );
				return { sha, subject };
			} );
		const { groups, missing, unmapped } = collectItems(
			commits,
			createPrLookup( { repo: repoFromEnv() } )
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
				`#${ number } "${ subject }" has no Changelog line in its description, so its PR title is used.`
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
		const text = formatItems( groups );
		if ( text ) {
			console.log( text );
		}
		return 0;
	}
	if ( cmd === 'apply' && a ) {
		const readmePath = b || 'readme.txt';
		const readme = readFileSync( readmePath, 'utf8' );
		const entry = renderEntry(
			'NEXT_VERSION',
			DATE_PLACEHOLDER,
			draftSections( checkAndCleanDraft( readFileSync( a, 'utf8' ) ) )
		);
		const updated = insertEntry( readme, entry, 'NEXT_VERSION' );
		if ( updated === readme ) {
			console.error( 'readme.txt already has an entry for this release' );
			return 1;
		}
		writeFileSync( readmePath, updated );
		return 0;
	}
	console.error(
		'Usage: readme-changelog-draft.mjs input [tag] | apply <draft.md> [readme.txt]'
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
