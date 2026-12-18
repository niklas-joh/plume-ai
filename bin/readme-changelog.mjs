#!/usr/bin/env node
/* eslint-disable no-console -- CLI script: its log lines show in the release job output. */
/**
 * Writes a WordPress.org changelog entry into readme.txt for a release.
 *
 * WordPress shows the "Changelog" tab from readme.txt, not CHANGELOG.md, so
 * without this step the plugin page falls behind on every release. The entry is
 * built from the release's section in CHANGELOG.md (written by
 * `@semantic-release/changelog` just before this runs): only user-facing
 * sections are kept, links and commit hashes are removed, and internal scopes
 * are skipped.
 *
 * Each CHANGELOG.md item links to its squash commit. The commit holds only the
 * PR title, so the PR description is read from GitHub (see bin/pr-changelog.mjs).
 * `Changelog:` lines there (see .github/pull_request_template.md) replace the
 * PR title with plain notes for site owners, one item per line;
 * `Changelog: none` leaves the PR out. Without such a line the cleaned-up
 * title is used. A line may name the plugin page it is for
 * (`Changelog (pro): ...`); this readme takes the Plume AI lines, and
 * bin/readme-changelog-pro.mjs writes plume-pro/readme.txt. Without a tag
 * the PR's `Plan:` line decides, and without one the files the PR changes
 * decide (see bin/changelog-targets.mjs).
 *
 * If readme.txt already has an entry for the version, or a hand-written
 * `= NEXT_VERSION =` entry, nothing is changed.
 *
 * Usage: node bin/readme-changelog.mjs <version> [readme.txt] [CHANGELOG.md]
 */

import { execFileSync } from 'node:child_process';
import { readFileSync, writeFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { createPrFiles, createPrLookup, repoFromEnv } from './pr-changelog.mjs';
import {
	parsePlan,
	reaches,
	resolveTarget,
	safeFiles,
	titleReaches,
} from './changelog-targets.mjs';

/** CHANGELOG.md section headings to publish, and their readme labels. */
const SECTIONS = {
	'New Features': 'New features',
	'Bug Fixes': 'Bug fixes',
	'Performance Improvements': 'Performance',
};

/**
 * Commit scopes that never mean anything to site owners. `proxy` and
 * `telemetry` are the managed service's back end and internal statistics;
 * anything a site owner sees there ships under a UI scope as well.
 */
export const INTERNAL_SCOPES = new Set( [
	'analytics',
	'build',
	'ci',
	'deps',
	'docs',
	'proxy',
	'readme',
	'release',
	'telemetry',
	'test',
	'tests',
] );

/**
 * Site-owner label for each commit scope, so a section can be grouped by the
 * part of Plume it changes. A scope that is not listed, or no scope at all,
 * falls under `General`. Labels show in the order they are listed here.
 */
export const AREAS = [
	[ 'Chat', [ 'chat' ] ],
	[ 'Editor', [ 'editor' ] ],
	[ 'Post Generator', [ 'generator' ] ],
	[ 'Images', [ 'images' ] ],
	[ 'SEO', [ 'seo' ] ],
	[ 'Dashboard', [ 'dashboard', 'usage' ] ],
	[ 'AI services', [ 'providers', 'tools' ] ],
	[ 'Settings', [ 'settings', 'onboarding', 'registration' ] ],
	[ 'Plume Pro', [ 'pro', 'upgrade' ] ],
	[ 'Security', [ 'deps' ] ],
];

/** Area for anything not listed in AREAS; always shown last. */
export const GENERAL_AREA = 'General';

/** Every label a grouped entry may carry, in display order. */
export const AREA_LABELS = [
	...AREAS.map( ( [ label ] ) => label ),
	GENERAL_AREA,
];

/**
 * Maps a commit scope to its area label.
 *
 * @param {string} scope Commit scope, e.g. "chat" (may be empty).
 * @return {string} Area label, `General` when the scope is not listed.
 */
export function areaFor( scope ) {
	const key = ( scope || '' ).trim().toLowerCase();
	const hit = AREAS.find( ( [ , scopes ] ) => scopes.includes( key ) );
	return hit ? hit[ 0 ] : GENERAL_AREA;
}

/**
 * Lays out the notes of one readme section. Area lines (`*Chat*`) appear only
 * when the section covers two or more areas; one area stays a flat list.
 *
 * @param {Object<string,string[]>} byArea Notes (plain text, no bullet) by area label.
 * @param {boolean}                 [always] Show area lines even for a single area.
 * @return {string} Markdown for the section body, without its heading.
 */
export function renderByArea( byArea, always = false ) {
	const labels = AREA_LABELS.filter( ( l ) => byArea[ l ]?.length );
	const bullets = ( l ) =>
		byArea[ l ].map( ( n ) => `* ${ n }` ).join( '\n' );
	if ( ! always && labels.length < 2 ) {
		return labels.map( bullets ).join( '' );
	}
	return labels
		.map( ( l ) => `*${ l }*\n\n${ bullets( l ) }` )
		.join( '\n\n' );
}

/**
 * Start of the paragraph after the last Changelog entry in readme.txt. It must
 * match the readme wording, or the paragraph is treated as part of the oldest
 * entry and dropped when that entry is trimmed.
 */
export const FOOTER_PREFIX = 'Earlier development history:';

/** How many versions to keep in readme.txt; older ones stay in CHANGELOG.md. */
export const MAX_ENTRIES = 10;

/** Placeholder the summary draft carries; the release swaps it for the real date. */
export const DATE_PLACEHOLDER = 'NEXT_DATE';

/**
 * Writes a date the way the plugin page shows it, e.g. "Dec 18th, 2026" (UTC).
 *
 * @param {Date} [date] Day to write; defaults to today.
 * @return {string} Date text.
 */
export function releaseDate( date = new Date() ) {
	const months = [
		'Jan',
		'Feb',
		'Mar',
		'Apr',
		'May',
		'Jun',
		'Jul',
		'Aug',
		'Sep',
		'Oct',
		'Nov',
		'Dec',
	];
	const day = date.getUTCDate();
	const suffix =
		day % 100 >= 11 && day % 100 <= 13
			? 'th'
			: ( { 1: 'st', 2: 'nd', 3: 'rd' }[ day % 10 ] ?? 'th' );
	return `${ months[ date.getUTCMonth() ] } ${ day }${ suffix }, ${ date.getUTCFullYear() }`;
}

/** Italic label in front of each note; Performance notes carry none. */
const LABELS = {
	'New features': '*New*: ',
	'Bug fixes': '*Fix*: ',
	Performance: '',
};

/**
 * Lays out one readme entry: version line, release date, then the notes
 * area by area, one note per line, such as `**Chat**: *New*: Message`.
 * Areas follow AREA_LABELS (General last); within an area notes run New,
 * Fix, then improvements. A note with no known area goes under General.
 *
 * @param {string}                                         version  Version text, e.g. "2.5.0" or "NEXT_VERSION".
 * @param {string}                                         date     Release date text, or the placeholder.
 * @param {Object<string,Array<string|{note:string,area:?string}>>} sections Notes by readme heading (New features, Bug fixes, Performance); an area is optional.
 * @return {string} Entry text, or "" when there are no notes.
 */
export function renderEntry( version, date, sections ) {
	const notes = Object.keys( LABELS ).flatMap( ( heading ) =>
		( sections[ heading ] || [] ).map( ( n ) => {
			const area = typeof n === 'string' ? null : n.area;
			return {
				heading,
				note: typeof n === 'string' ? n : n.note,
				area: AREA_LABELS.includes( area ) ? area : GENERAL_AREA,
			};
		} )
	);
	if ( ! notes.length ) {
		return '';
	}
	const bullets = AREA_LABELS.flatMap( ( area ) =>
		notes
			.filter( ( n ) => n.area === area )
			.map(
				( n ) => `* **${ area }**: ${ LABELS[ n.heading ] }${ n.note }`
			)
	);
	return `= ${ version } =\nRelease Date: ${ date }\n\n${ bullets.join( '\n' ) }`;
}

/** Headings of a Plume Pro entry, in display order. */
const PRO_HEADINGS = [ 'New features', 'Bug fixes', 'Performance' ];

/**
 * Lays out one entry of the Plume Pro readme: version line, then the notes under
 * bold headings as flat bullets. Unlike the Plume AI readme it has no release
 * date, no area lines and no `*New*:` labels.
 *
 * @param {string}                  version  Version text, e.g. "2.5.0" or "NEXT_VERSION".
 * @param {Object<string,string[]>} sections Notes (plain text, no bullet) by heading (New features, Bug fixes, Performance).
 * @return {string} Entry text, or "" when there are no notes.
 */
export function renderProEntry( version, sections ) {
	const blocks = PRO_HEADINGS.filter( ( h ) => sections[ h ]?.length ).map(
		( h ) =>
			`**${ h }**\n\n${ sections[ h ].map( ( n ) => `* ${ n }` ).join( '\n' ) }`
	);
	return blocks.length
		? `= ${ version } =\n\n${ blocks.join( '\n\n' ) }`
		: '';
}

/**
 * Swaps the date placeholder in readme.txt for a real date.
 *
 * @param {string} readme Full readme.txt contents.
 * @param {string} date   Release date text.
 * @return {string} Updated contents (unchanged when there is no placeholder).
 */
export function stampReleaseDate( readme, date ) {
	return readme.replace(
		new RegExp( `^Release Date: ${ DATE_PLACEHOLDER }[ \\t]*$`, 'm' ),
		`Release Date: ${ date }`
	);
}

const escapeRegExp = ( s ) => s.replace( /[.*+?^${}()|[\]\\]/g, '\\$&' );

/**
 * Upper-cases the first character, so every note starts with a capital.
 *
 * @param {string} text Note text.
 * @return {string} The text with its first character in upper case.
 */
export function capitalise( text ) {
	return text.charAt( 0 ).toUpperCase() + text.slice( 1 );
}

/**
 * Reads the scope from a CHANGELOG.md bullet.
 *
 * @param {string} line Bullet line, e.g. "* **chat:** add x".
 * @return {string} Lower-case scope, or "" when the bullet has none.
 */
export function bulletScope( line ) {
	const match = line.match( /^\*\s+\*\*([^*:]+):\*\*/ );
	return match ? match[ 1 ].trim().toLowerCase() : '';
}

/**
 * Turns one CHANGELOG.md bullet into plain readme text, or null to skip it.
 *
 * @param {string} line Bullet line, e.g. "* **chat:** add x ([#1](...)) ([abc](...))".
 * @return {string|null} Cleaned text without the scope, e.g. "Add x".
 */
export function cleanBullet( line ) {
	const match = line.match( /^\*\s+(?:\*\*([^*:]+):\*\*\s+)?(.*)$/ );
	if ( ! match ) {
		return null;
	}
	const scope = ( match[ 1 ] || '' ).trim().toLowerCase();
	if ( INTERNAL_SCOPES.has( scope ) ) {
		return null;
	}
	const text = match[ 2 ]
		// The generator's ", closes [#1](url) [#2](url)" trailer. Requiring the
		// comma and the issue link keeps titles that use the word "closes".
		.replace( /,\s*closes\s+\[#.*$/i, '' )
		.replace( /\s*\(\[[^\]]*\]\([^)]*\)\)/g, '' ) // "([#123](url))" and "([abc1234](url))".
		.replace( /\[([^\]]*)\]\([^)]*\)/g, '$1' ) // Any remaining link keeps its text.
		.replace( /\s+/g, ' ' )
		.trim();
	if ( ! text ) {
		return null;
	}
	return capitalise( text );
}

/**
 * A line that ends a wrapped note: a heading, bullet, rule, quote, numbered
 * step, code fence, link, or a `Word:` trailer (including a bare `Changelog:`).
 */
const CONTINUATION_STOP =
	/^\s*(#|[-*]\s|-{3,}|>|\d+\.\s|```|https?:|[A-Za-z][\w-]*:)/;

/**
 * Anything that could render as a link, an address or a token: brackets, code
 * ticks, a scheme, "@", something that looks like a domain, or a 30 character
 * run with no spaces. Plain notes never need them; version numbers like "2.3" pass.
 */
export const LINKISH =
	/[[\]`@]|:\/\/|\b(?:mailto|javascript|data|ftp|https?):|www\.|[\p{L}\p{N}-]\.\p{L}{2,}|\S{30,}/iu;

/** A wrapped note never grows past this many characters. */
const MAX_NOTE = 400;

/** A line that starts a new Changelog line, tagged or not. Ends a wrapped note. */
const CHANGELOG_START = /^\s*(?:[-*]\s+)?changelog\s*[(:]/i;

/** A complete Changelog line: group 1 is the tag when there are brackets, group 2 the note. */
const CHANGELOG_LINE =
	/^\s*(?:[-*]\s+)?changelog(?:\s*\(\s*([^)]*?)\s*\))?\s*:[ \t]*(.*?)\s*$/i;

/** The words that mean "no note for this PR". */
const NONE = /^(none|n\/a|-)\.?$/i;

/** Control, invisible and line separator characters; see parseChangelogEntries(). */
const INVISIBLE = /[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]+/gu;

/**
 * @typedef {Object} ChangelogEntry
 * @property {string}  text   Encoded, capped note text, first letter in upper case.
 * @property {?('free'|'pro'|'both')} tag Explicit target, or null when untagged or when the tag is invalid.
 * @property {?string} badTag Raw tag text (invisible characters removed, 20 characters at most) when the
 *                            tag is not free, pro or both; null otherwise. The note is then treated as untagged.
 */

/**
 * Reads the `Changelog:` lines from a PR description, with the plugin page each
 * one is meant for (`Changelog (pro): ...`, see bin/changelog-targets.mjs).
 *
 * A line that starts `Changelog (` but does not fit (no colon, nested brackets),
 * and a tagged "none" (write `Changelog: none` instead), go to `invalid`, so the
 * PR check can name them. They never become notes, and they end a wrapped note.
 *
 * @param {string} message PR description.
 * @return {?{entries: ChangelogEntry[], invalid: string[], none: boolean}} null when the description has no
 *         filled-in Changelog line and nothing invalid. Otherwise `entries` holds the notes ([] when there
 *         are none left), `invalid` the offending lines (invisible characters removed, 80 characters at
 *         most) and `none` is true when a plain `Changelog: none` was seen.
 */
export function parseChangelogEntries( message ) {
	const encode = ( t ) =>
		t
			.replace( /&/g, '&amp;' )
			.replace( /</g, '&lt;' )
			.replace( />/g, '&gt;' );
	const notes = [];
	const invalid = [];
	let none = false;
	// HTML comments hold the PR template's instructions, never notes. Lines
	// inside or touching a comment are skipped whole rather than cut out of
	// the text, so no partial "<!--" can survive into readme.txt.
	// Note: a Changelog: note on the same line as a comment delimiter is also
	// skipped whole; the PR template keeps notes on their own lines.
	let inComment = false;
	let open = false; // The last line was a note that may continue.
	for ( const line of message.split( '\n' ) ) {
		const opens = line.lastIndexOf( '<!--' );
		const closes = line.lastIndexOf( '-->' );
		const touchesComment = inComment || opens !== -1 || closes !== -1;
		if ( opens !== -1 || closes !== -1 ) {
			inComment = opens > closes;
		}
		if ( touchesComment ) {
			open = false;
			continue;
		}
		// A note wrapped onto the next line (editors and tools wrap long PR
		// text) continues until a blank line, heading, bullet or new note.
		// CONTINUATION_STOP ends it at "Changelog:"; CHANGELOG_START also
		// ends it at "Changelog (pro):", which has a space before the bracket.
		if (
			open &&
			/^\s*\S/.test( line ) &&
			! CONTINUATION_STOP.test( line ) &&
			! CHANGELOG_START.test( line ) &&
			notes[ notes.length - 1 ].text.length < MAX_NOTE
		) {
			// Control, invisible and line separator characters (a lone CR, NEL,
			// U+2028) become spaces, so a note can never carry a line break.
			const text = encode( line.trim() ).replace( INVISIBLE, ' ' );
			const last = notes[ notes.length - 1 ];
			last.text = `${ last.text } ${ text }`.slice( 0, MAX_NOTE ).trim();
			continue;
		}
		open = false;
		const match = line.match( CHANGELOG_LINE );
		if ( ! match ) {
			if ( CHANGELOG_START.test( line ) ) {
				invalid.push(
					line.replace( INVISIBLE, '' ).trim().slice( 0, 80 )
				);
			}
			continue;
		}
		if ( match[ 2 ] ) {
			// Notes are plain text: encode < and > rather than trying to strip
			// tags, which a crafted note can always slip past. "Credits < 10"
			// still reads correctly on the plugin page, and no markup survives.
			// Invisible and line break characters become spaces and the length is
			// capped, as for a wrapped line: a PR description can be edited by its
			// author after it has merged, so it is untrusted text.
			const text = encode( match[ 2 ] )
				.replace( INVISIBLE, ' ' )
				.slice( 0, MAX_NOTE )
				.trim();
			if ( ! text ) {
				continue;
			}
			const isNone = NONE.test( text );
			if ( match[ 1 ] !== undefined && isNone ) {
				invalid.push(
					line.replace( INVISIBLE, '' ).trim().slice( 0, 80 )
				);
				continue;
			}
			if ( isNone ) {
				// "none" never continues, so text after it cannot hide it.
				none = true;
				continue;
			}
			const raw =
				match[ 1 ] === undefined ? null : match[ 1 ].toLowerCase();
			const valid = [ 'free', 'pro', 'both' ].includes( raw );
			notes.push( {
				text: capitalise( text ),
				tag: valid ? raw : null,
				badTag:
					raw === null || valid
						? null
						: match[ 1 ].replace( INVISIBLE, '' ).slice( 0, 20 ),
			} );
			open = true;
		}
	}
	if ( ! notes.length && ! invalid.length && ! none ) {
		return null;
	}
	return { entries: notes, invalid, none };
}

/**
 * Reads the `Changelog:` lines of a PR description that belong in the Plume AI
 * readme: untagged, `(free)` and `(both)` lines.
 *
 * This reader sees only the description, not the PR's `Plan:` line or its files,
 * so an untagged line counts as Plume AI here. The release (buildEntry()) and the
 * Thursday summary draft use routeNotes() instead, which also follows the Plan and
 * the files.
 *
 * @deprecated No longer called by production code; kept for its own test suite only.
 * @param {string} message PR description.
 * @return {string[]|null} Notes to publish ([] for "none", or when every note is
 *                         for Plume Pro), or null when the description has no
 *                         usable Changelog line.
 */
export function parseChangelogLines( message ) {
	// Only drops pro-tagged lines; the Plan line and the files are routeNotes()'s job.
	const parsed = parseChangelogEntries( message );
	if ( ! parsed ) {
		return null;
	}
	// Only invalid lines: the same as no line, so the PR title is used.
	if ( ! parsed.entries.length && ! parsed.none ) {
		return null;
	}
	return parsed.entries
		.filter( ( e ) => e.tag !== 'pro' )
		.map( ( e ) => e.text );
}

/**
 * Returns the full commit hash a CHANGELOG.md bullet links to, if any.
 *
 * @param {string} line CHANGELOG.md bullet line.
 * @return {string|null} Commit hash.
 */
export function bulletCommit( line ) {
	const match = line.match( /\/commit\/([0-9a-f]{7,40})\)/ );
	return match ? match[ 1 ] : null;
}

/**
 * Reads a commit's full hash and subject from git, or null if git cannot find it.
 *
 * @param {string} hash Commit hash, short or full.
 * @return {?{sha: string, subject: string}} Commit.
 */
export function gitCommit( hash ) {
	try {
		const [ sha, subject ] = execFileSync(
			'git',
			[ 'log', '-1', '--format=%H%x1f%s', hash ],
			{ encoding: 'utf8', stdio: [ 'ignore', 'pipe', 'ignore' ] }
		)
			.trim()
			.split( '\x1f' );
		return sha ? { sha, subject: subject || '' } : null;
	} catch {
		return null;
	}
}

/**
 * @typedef {Object} PrSource
 * @property {(hash: string) => ?string}   readMessage Gives the PR description behind a commit, or null.
 * @property {(hash: string) => ?string[]} readFiles   Gives the files that PR changes, or null when unknown.
 */

/**
 * Returns readers for the PR description and the changed files behind a commit.
 *
 * A release must never fail because GitHub could not be reached, so a failed
 * lookup logs a warning and returns null (the PR title is used instead). After
 * one failure it stops asking, so a broken connection cannot stall the release.
 * The files are only read when the caller asks, and the same breaker applies.
 *
 * @param {Function} [lookup]    `( {sha, subject} ) => ?{number, body}`; defaults to GitHub through `gh`.
 * @param {Function} [listFiles] `( prNumber ) => string[]`, may throw ApiError; defaults to GitHub through `gh`.
 * @return {PrSource} Readers that share one lookup and one breaker.
 */
export function prSource( lookup, listFiles ) {
	let find = lookup;
	let list = listFiles;
	let broken = false;
	let filesBroken = false;
	const found = new Map(); // Commit hash to PR, so the files need no second lookup.
	const warn = ( message ) =>
		console.warn( `readme-changelog: ${ message }` );
	let filesOf;
	const readPr = ( hash ) => {
		if ( found.has( hash ) ) {
			return found.get( hash );
		}
		const commit = gitCommit( hash );
		if ( ! commit ) {
			return null;
		}
		find ||= createPrLookup( { repo: repoFromEnv() } );
		const pr = find( commit );
		found.set( hash, pr );
		return pr;
	};
	return {
		readMessage( hash ) {
			if ( broken ) {
				return null;
			}
			try {
				const pr = readPr( hash );
				return pr ? pr.body : null;
			} catch ( e ) {
				broken = true;
				warn(
					`could not read pull requests (${ e.message }); using PR titles instead`
				);
				return null;
			}
		},
		readFiles( hash ) {
			if ( broken || filesBroken ) {
				return null;
			}
			try {
				const pr = readPr( hash );
				if ( ! pr ) {
					return null;
				}
				list ||= createPrFiles( { repo: repoFromEnv() } );
				filesOf ||= safeFiles( ( n ) => {
					try {
						return list( n );
					} catch ( e ) {
						filesBroken = true;
						throw e;
					}
				}, warn );
				return filesOf( pr.number );
			} catch ( e ) {
				filesBroken = true;
				warn(
					`could not read pull request files (${ e.message }); treating them as Plume AI`
				);
				return null;
			}
		},
	};
}

/**
 * Returns a reader that gives the PR description behind a commit, or null.
 *
 * @param {Function} [lookup] `( {sha, subject} ) => ?{body}`; defaults to GitHub through `gh`.
 * @return {(hash: string) => string|null} Reads a PR description from a commit hash.
 */
export function prDescriptionReader( lookup ) {
	return prSource( lookup ).readMessage;
}

/**
 * @typedef {Object} Route
 * @property {string[]} notes       Note text for the page asked for (may be empty).
 * @property {boolean}  line        True when the PR has a usable Changelog line, `Changelog: none` included.
 * @property {boolean}  fromTitle   True when the PR has no line and `notes` is its plain title.
 * @property {boolean}  linkReplaced True when a note that looks like a link was replaced by the title (or, with no
 *                                  usable title, left out).
 * @property {boolean}  ambiguous   True when an untagged note went to Plume AI only because the files ship in both plugins.
 */

/**
 * Decides which of a PR's notes belong on one plugin page. This is the one place
 * that turns a PR description, its Plan line and its files into notes, so the
 * release (readme.txt and plume-pro/readme.txt) and the Thursday summary route
 * a note the same way. The order is: the tag on the line, then the PR's `Plan:`
 * line, then the changed files (see bin/changelog-targets.mjs).
 *
 * - A line that is not for this page is left out, and so is its PR's title: a PR
 *   whose lines are all for the other page, or `internal`, writes nothing here.
 * - A PR with no usable line gets its plain title, when `title()` has one and the
 *   Plan or the files say the PR is for this page (titleReaches()).
 * - Nothing in a PR description is checked once the PR has merged, so a note that
 *   could render as a link or address is replaced by the title, or left out.
 *
 * The files are read through `filesOf`, once at most, and only when a decision
 * needs them: a tagged line never does.
 *
 * @param {Object}                          options
 * @param {string}                          options.body    PR description ("" when unknown).
 * @param {'free'|'pro'}                    options.side    The plugin page the notes are for.
 * @param {() => ?string[]}                 options.filesOf Reads the files the PR changes; null when unknown (then Plume AI).
 * @param {( reason: 'none'|'link' ) => ?string} [options.title] The plain title as a note, or null when the PR has none to
 *                                          give (internal scope, a type that is not described). `none` is asked for a PR with
 *                                          no line, `link` when it replaces a note that looks like a link.
 * @param {string}                          [options.label] How warnings name the PR, e.g. "#12" or a short hash.
 * @param {( message: string ) => void}     [options.warn]  Receives one line per problem worth naming.
 * @return {Route} What the page gets.
 */
export function routeNotes( {
	body,
	side,
	filesOf,
	title = () => null,
	label = 'a pull request',
	warn = () => {},
} ) {
	let files;
	const readFiles = () =>
		files === undefined ? ( files = filesOf() ) : files;
	const parsed = parseChangelogEntries( body || '' );
	const planResult = parsePlan( body || '' );
	const { plan } = planResult;
	if ( planResult.invalid !== null ) {
		warn(
			`${ label } has a Plan line that is not valid, so it is ignored and the changed files decide`
		);
	}
	if ( parsed ) {
		parsed.invalid.forEach( () =>
			warn(
				`${ label } has a Changelog line that is not valid, so it is ignored`
			)
		);
	}
	const route = {
		notes: [],
		line: Boolean( parsed && ( parsed.entries.length || parsed.none ) ),
		fromTitle: false,
		linkReplaced: false,
		ambiguous: false,
	};
	if ( route.line ) {
		// The author's own notes win, even under an internal scope.
		for ( const entry of parsed.entries ) {
			if ( entry.badTag !== null ) {
				warn(
					`${ label } has a Changelog line with the unknown tag "${ entry.badTag }", so it is treated as untagged`
				);
			}
			const { target } = resolveTarget(
				entry.tag,
				entry.tag || plan ? null : readFiles(),
				plan
			);
			// Plume AI's pass names these, so the release log does not say it twice.
			if ( side === 'free' && target === 'none' && ! entry.tag ) {
				warn(
					`${ label } has Plan: internal, so its Changelog line is not published`
				);
			}
			if ( ! reaches( target, side ) ) {
				continue;
			}
			if ( side === 'free' && ! entry.tag && target === 'ambiguous' ) {
				route.ambiguous = true;
				warn(
					`${ label } changes files that ship in both Plume AI and Plume Pro and its Changelog line has no tag, so it goes to Plume AI`
				);
			}
			route.notes.push( entry.text );
		}
		if ( route.notes.some( ( n ) => LINKISH.test( n ) ) ) {
			// Plume AI also keeps the title off a PR whose files are only Plume
			// Pro's, even for a line tagged (free). The Plume Pro page has always
			// taken the title for a note the author sent to it, so it skips that check.
			const text =
				( side === 'pro' || titleReaches( side, plan, readFiles ) ) &&
				title( 'link' );
			route.linkReplaced = true;
			warn(
				`${ label } has a Changelog line that looks like a link or address, so ${ text ? 'the PR title is used instead' : 'it is left out' }`
			);
			route.notes = text ? [ text ] : [];
		}
		return route;
	}
	// No usable line: the plain title, unless the PR is not for this page (its
	// Plan says so or, with no Plan, its files do). The cheap check comes first,
	// so the files are only read for a PR that could use its title.
	const text = title( 'none' );
	if ( text && titleReaches( side, plan, readFiles ) ) {
		route.notes = [ text ];
		route.fromTitle = true;
	}
	return route;
}

/**
 * Builds the readme.txt entry for a version from CHANGELOG.md.
 *
 * Only the lines meant for Plume AI are written. A tag on the line decides, then
 * the PR's `Plan:` line (`free` and `both` come here, `pro` and `internal` do not),
 * then, for a PR with no Plan, the files it changes (untagged lines unless the PR
 * changes only Plume Pro files). A PR whose lines are all for Plume Pro or internal
 * writes nothing here and does not fall back to its title, and neither does a PR
 * with no line whose Plan or files say it is not Plume AI's.
 *
 * @param {string}                         changelog     Full CHANGELOG.md contents.
 * @param {string}                         version       Release version, e.g. "2.3.0".
 * @param {(hash: string) => string|null} [readMessage] Returns the PR description for a commit; defaults to GitHub.
 * @param {string}                         [date]        Release date text; defaults to today.
 * @param {(hash: string) => ?string[]}   [readFiles]    Returns the files the PR changes, null when unknown (then Plume AI).
 * @return {string|null} Entry text (starting "= x.y.z ="), or null if nothing user-facing.
 */
export function buildEntry(
	changelog,
	version,
	readMessage = prDescriptionReader(),
	date = releaseDate(),
	readFiles = () => null
) {
	const heading = new RegExp(
		`^##+ \\[?${ escapeRegExp( version ) }\\]?[ (].*$`,
		'm'
	);
	const start = changelog.search( heading );
	if ( start === -1 ) {
		return null;
	}
	const rest = changelog.slice( start ).split( '\n' );
	const lines = [];
	for ( let i = 1; i < rest.length; i++ ) {
		if ( /^##?\s/.test( rest[ i ] ) ) {
			break; // Next version.
		}
		lines.push( rest[ i ] );
	}

	const sections = {};
	let label = null;
	const add = ( line, note ) => {
		( sections[ label ] ||= [] ).push( {
			note,
			area: areaFor( bulletScope( line ) ),
		} );
	};
	for ( const line of lines ) {
		const section = line.match( /^###\s+(.+?)\s*$/ );
		if ( section ) {
			label = SECTIONS[ section[ 1 ] ] || null;
			continue;
		}
		if ( label && line.startsWith( '* ' ) ) {
			const hash = bulletCommit( line );
			const message = hash ? readMessage( hash ) : null;
			const { notes } = routeNotes( {
				body: message || '',
				side: 'free',
				filesOf: () => ( hash ? readFiles( hash ) : null ),
				title: () => cleanBullet( line ),
				label: hash ? `commit ${ hash.slice( 0, 7 ) }` : 'a bullet',
				warn: ( m ) => console.warn( `readme-changelog: ${ m }` ),
			} );
			notes.forEach( ( n ) => add( line, n ) );
		}
	}

	return renderEntry( version, date, sections ) || null;
}

/**
 * Inserts the entry at the top of readme.txt's Changelog and trims old entries.
 *
 * @param {string} readme  Full readme.txt contents.
 * @param {string} entry   Entry from buildEntry().
 * @param {string} version Release version.
 * @return {string} Updated readme.txt contents (unchanged if an entry exists).
 */
export function insertEntry( readme, entry, version ) {
	const startMatch = readme.match( /^== Changelog ==[ \t]*\n/m );
	if ( ! startMatch ) {
		throw new Error( 'readme.txt has no "== Changelog ==" section' );
	}
	const bodyStart = startMatch.index + startMatch[ 0 ].length;
	const nextSection = readme.slice( bodyStart ).search( /^== /m );
	const bodyEnd =
		nextSection === -1 ? readme.length : bodyStart + nextSection;
	const body = readme.slice( bodyStart, bodyEnd );

	const existing = new RegExp(
		`^= (?:${ escapeRegExp( version ) }|NEXT_VERSION) =\\s*$`,
		'm'
	);
	if ( existing.test( body ) ) {
		return readme;
	}

	// Split the body into version entries and a trailing footer (e.g. the
	// "Earlier development history" link), so old entries can be trimmed
	// without losing the footer.
	const blocks = body.trim().split( /\n(?=^= )/m );
	const entries = [];
	let footer = '';
	for ( const block of blocks ) {
		if ( ! block.startsWith( '= ' ) ) {
			footer = block.trim();
			continue;
		}
		// A footer paragraph can trail the last entry; keep it separate.
		const footerMatch = block.match(
			new RegExp( `\\n\\n(${ escapeRegExp( FOOTER_PREFIX ) }.*)$`, 's' )
		);
		if ( footerMatch ) {
			footer = footerMatch[ 1 ].trim();
			entries.push( block.slice( 0, footerMatch.index ).trim() );
		} else {
			entries.push( block.trim() );
		}
	}
	const kept = [ entry, ...entries ].slice( 0, MAX_ENTRIES );
	const newBody =
		'\n' +
		kept.join( '\n\n' ) +
		( footer ? `\n\n${ footer }` : '' ) +
		'\n\n';

	return readme.slice( 0, bodyStart ) + newBody + readme.slice( bodyEnd );
}

function main( argv ) {
	const [
		version,
		readmePath = 'readme.txt',
		changelogPath = 'CHANGELOG.md',
	] = argv;
	if ( ! version || ! /^\d+\.\d+\.\d+/.test( version ) ) {
		console.error(
			'Usage: node bin/readme-changelog.mjs <version> [readme.txt] [CHANGELOG.md]'
		);
		return 1;
	}
	const date = releaseDate();
	const original = readFileSync( readmePath, 'utf8' );
	const source = prSource();
	// An approved summary carries a date placeholder; give it today's date first.
	let readme = stampReleaseDate( original, date );
	const entry = buildEntry(
		readFileSync( changelogPath, 'utf8' ),
		version,
		source.readMessage,
		date,
		source.readFiles
	);
	if ( entry ) {
		readme = insertEntry( readme, entry, version );
	}
	if ( readme === original ) {
		console.log(
			entry
				? `readme-changelog: readme.txt already has an entry for ${ version }`
				: `readme-changelog: no user-facing notes for ${ version }, readme.txt unchanged`
		);
		return 0;
	}
	writeFileSync( readmePath, readme );
	console.log( `readme-changelog: updated readme.txt for ${ version }` );
	return 0;
}

if ( process.argv[ 1 ] === fileURLToPath( import.meta.url ) ) {
	process.exitCode = main( process.argv.slice( 2 ) );
}
