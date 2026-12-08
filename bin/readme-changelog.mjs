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
 * Each CHANGELOG.md item links to its squash commit, whose body is the PR
 * description. `Changelog:` lines there (see .github/pull_request_template.md)
 * replace the PR title with plain notes for site owners, one item per line;
 * `Changelog: none` leaves the PR out. Without such a line the cleaned-up
 * title is used.
 *
 * If readme.txt already has an entry for the version, or a hand-written
 * `= NEXT_VERSION =` entry, nothing is changed.
 *
 * Usage: node bin/readme-changelog.mjs <version> [readme.txt] [CHANGELOG.md]
 */

import { execFileSync } from 'node:child_process';
import { readFileSync, writeFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';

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
 * Start of the paragraph after the last Changelog entry in readme.txt. It must
 * match the readme wording, or the paragraph is treated as part of the oldest
 * entry and dropped when that entry is trimmed.
 */
export const FOOTER_PREFIX = 'Earlier development history:';

/** How many versions to keep in readme.txt; older ones stay in CHANGELOG.md. */
export const MAX_ENTRIES = 10;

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

/** A wrapped note never grows past this many characters. */
const MAX_NOTE = 400;

/**
 * Reads the `Changelog:` lines from a commit message (the squashed PR description).
 *
 * @param {string} message Full commit message.
 * @return {string[]|null} Notes to publish ([] for "none"), or null when the
 *                         message has no filled-in Changelog line.
 */
export function parseChangelogLines( message ) {
	const encode = ( t ) =>
		t
			.replace( /&/g, '&amp;' )
			.replace( /</g, '&lt;' )
			.replace( />/g, '&gt;' );
	const notes = [];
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
		if (
			open &&
			/^\s*\S/.test( line ) &&
			! CONTINUATION_STOP.test( line ) &&
			notes[ notes.length - 1 ].length < MAX_NOTE
		) {
			// Control, invisible and line separator characters (a lone CR, NEL,
			// U+2028) become spaces, so a note can never carry a line break.
			const text = encode( line.trim() ).replace(
				/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]+/gu,
				' '
			);
			notes[ notes.length - 1 ] =
				`${ notes[ notes.length - 1 ] } ${ text }`
					.slice( 0, MAX_NOTE )
					.trim();
			continue;
		}
		open = false;
		const match = line.match(
			/^\s*(?:[-*]\s+)?changelog:[ \t]*(.*?)\s*$/i
		);
		if ( match && match[ 1 ] ) {
			// Notes are plain text: encode < and > rather than trying to strip
			// tags, which a crafted note can always slip past. "Credits < 10"
			// still reads correctly on the plugin page, and no markup survives.
			const note = encode( match[ 1 ] ).trim();
			if ( note ) {
				notes.push( note );
				// "none" never continues, so text after it cannot hide it.
				open = ! /^(none|n\/a|-)\.?$/i.test( note );
			}
		}
	}
	if ( ! notes.length ) {
		return null;
	}
	if ( notes.every( ( n ) => /^(none|n\/a|-)\.?$/i.test( n ) ) ) {
		return [];
	}
	return notes
		.filter( ( n ) => ! /^(none|n\/a|-)\.?$/i.test( n ) )
		.map( capitalise );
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
 * Reads a commit message from git, or null if git cannot find the commit.
 *
 * @param {string} hash Commit hash.
 * @return {string|null} Commit message.
 */
export function gitCommitMessage( hash ) {
	try {
		return execFileSync( 'git', [ 'log', '-1', '--format=%B', hash ], {
			encoding: 'utf8',
			stdio: [ 'ignore', 'pipe', 'ignore' ],
		} );
	} catch {
		return null;
	}
}

/**
 * Builds the readme.txt entry for a version from CHANGELOG.md.
 *
 * @param {string}                         changelog     Full CHANGELOG.md contents.
 * @param {string}                         version       Release version, e.g. "2.3.0".
 * @param {(hash: string) => string|null} [readMessage] Returns a commit message; defaults to git.
 * @return {string|null} Entry text (starting "= x.y.z ="), or null if nothing user-facing.
 */
export function buildEntry(
	changelog,
	version,
	readMessage = gitCommitMessage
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

	const parts = [];
	let label = null;
	let bullets = [];
	const flush = () => {
		if ( label && bullets.length ) {
			parts.push( `**${ label }**\n\n${ bullets.join( '\n' ) }` );
		}
		bullets = [];
	};
	for ( const line of lines ) {
		const section = line.match( /^###\s+(.+?)\s*$/ );
		if ( section ) {
			flush();
			label = SECTIONS[ section[ 1 ] ] || null;
			continue;
		}
		if ( label && line.startsWith( '* ' ) ) {
			const hash = bulletCommit( line );
			const message = hash ? readMessage( hash ) : null;
			const notes = message ? parseChangelogLines( message ) : null;
			if ( notes ) {
				// The author's own notes win, even under an internal scope.
				bullets.push( ...notes.map( ( n ) => `* ${ n }` ) );
				continue;
			}
			const text = cleanBullet( line );
			if ( text ) {
				bullets.push( `* ${ text }` );
			}
		}
	}
	flush();

	return parts.length
		? `= ${ version } =\n\n${ parts.join( '\n\n' ) }`
		: null;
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
	const entry = buildEntry( readFileSync( changelogPath, 'utf8' ), version );
	if ( ! entry ) {
		console.log(
			`readme-changelog: no user-facing notes for ${ version }, readme.txt unchanged`
		);
		return 0;
	}
	const readme = readFileSync( readmePath, 'utf8' );
	const updated = insertEntry( readme, entry, version );
	if ( updated === readme ) {
		console.log(
			`readme-changelog: readme.txt already has an entry for ${ version }`
		);
		return 0;
	}
	writeFileSync( readmePath, updated );
	console.log( `readme-changelog: added ${ version } to readme.txt` );
	return 0;
}

if ( process.argv[ 1 ] === fileURLToPath( import.meta.url ) ) {
	process.exitCode = main( process.argv.slice( 2 ) );
}
