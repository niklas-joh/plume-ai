#!/usr/bin/env node
/* eslint-disable no-console -- CLI script: its log lines show in the workflow run. */
/**
 * Prepares and applies the AI-written release summary (the readme.txt
 * Changelog entry that the owner reviews before a release).
 *
 *   node bin/readme-changelog-draft.mjs input [since-tag]
 *       Prints what changed since the last release, one `Changelog:` note per
 *       item, grouped like the readme (New features, Bug fixes, Performance).
 *       Prints nothing when no release would be cut.
 *   node bin/readme-changelog-draft.mjs apply <draft.md> [readme.txt]
 *       Checks the AI's draft and inserts it as a `= NEXT_VERSION =` entry in
 *       readme.txt. The release leaves a hand-written NEXT_VERSION entry alone
 *       and renames it to the real version (see bin/readme-changelog.mjs).
 *
 * Commit bodies and PR text are untrusted input to the model, and its output is
 * untrusted text for the plugin page, so `apply` accepts only a fixed layout.
 */

import { execFileSync } from 'node:child_process';
import { readFileSync, writeFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import {
	capitalise,
	INTERNAL_SCOPES,
	insertEntry,
	parseChangelogLines,
} from './readme-changelog.mjs';

/** Releasing commit types, and the readme heading each one lands under. */
const HEADINGS = {
	feat: 'New features',
	fix: 'Bug fixes',
	perf: 'Performance',
};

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
 * Items a release would carry, from commit subjects and bodies.
 *
 * @param {{subject: string, body: string}[]} commits Commits since the last release.
 * @return {Object<string,string[]>} Notes by readme heading; empty when nothing ships.
 */
export function collectItems( commits ) {
	const groups = {};
	for ( const { subject, body } of commits ) {
		const parsed = parseSubject( subject );
		const heading = parsed && HEADINGS[ parsed.type ];
		if ( ! heading ) {
			continue;
		}
		const own = parseChangelogLines( body );
		let notes = own;
		if ( ! notes && ! INTERNAL_SCOPES.has( parsed.scope.toLowerCase() ) ) {
			notes = [
				`${ capitalise( parsed.title ) } [from the PR title, so reword it for site owners]`,
			];
		}
		if ( notes && notes.length ) {
			const group = ( groups[ heading ] ||= [] );
			// Two commits can carry the same line; list it once.
			group.push( ...notes.filter( ( n ) => ! group.includes( n ) ) );
		}
	}
	return groups;
}

/**
 * Markdown the model reads: headings with one note per bullet.
 *
 * @param {Object<string,string[]>} groups Notes by readme heading.
 * @return {string} Markdown, empty when there are no notes.
 */
export function formatItems( groups ) {
	return Object.values( HEADINGS )
		.filter( ( h ) => groups[ h ] )
		.map(
			( h ) =>
				`**${ h }**\n\n${ groups[ h ].map( ( n ) => `* ${ n }` ).join( '\n' ) }`
		)
		.join( '\n\n' );
}

/**
 * Anything that could render as a link, an address or a token: brackets, code
 * ticks, a scheme, "@", something that looks like a domain, or a 30 character
 * run with no spaces. Plain notes never need them; version numbers like "2.3" pass.
 */
const LINKISH =
	/[[\]`@]|:\/\/|\b(?:mailto|javascript|data|ftp|https?):|www\.|[\p{L}\p{N}-]\.\p{L}{2,}|\S{30,}/iu;

/** Most bullets a release page entry may carry; a runaway draft is rejected. */
const MAX_BULLETS = 40;

/** Longest bullet line, in characters, a draft may carry. */
const MAX_BULLET_LENGTH = 220;

/**
 * Wording the owner's brief rules out: exclamation marks, emoji, and phrases
 * that imply the plugin was poor before. The prompt asks for the same; this
 * makes the rule a check, so a draft that breaks it fails instead of shipping.
 */
const BANNED =
	/!|\p{Extended_Pictographic}|\b(?:fixed|finally|no[\s-]+longer|properly)\b/iu;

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
	const seen = new Set();
	const out = [];
	let heading = null;
	let bulletsInHeading = 0;
	let bullets = 0;
	const closeHeading = () => {
		if ( heading && ! bulletsInHeading ) {
			throw new Error( `Heading with no bullets: ${ heading }` );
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
			out.push( line );
		} else if ( heading && /^\* \S/.test( line ) ) {
			if ( line.length > MAX_BULLET_LENGTH ) {
				throw new Error(
					`Bullet is longer than ${ MAX_BULLET_LENGTH } characters, shorten it: ${ line.slice( 0, 80 ) }`
				);
			}
			if ( LINKISH.test( line ) || BANNED.test( line ) ) {
				throw new Error(
					`Bullet breaks the writing rules: ${ line.slice( 0, 80 ) }`
				);
			}
			bullets++;
			bulletsInHeading++;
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

function git( ...args ) {
	return execFileSync( 'git', args, { encoding: 'utf8' } );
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
			'--format=%s%x1f%b%x1e',
			`${ tag }..HEAD`,
			'--'
		);
		const commits = log
			.split( '\x1e' )
			.map( ( c ) => c.trim() )
			.filter( Boolean )
			.map( ( c ) => {
				const [ subject, body = '' ] = c.split( '\x1f' );
				return { subject, body };
			} );
		const text = formatItems( collectItems( commits ) );
		if ( text ) {
			console.log( text );
		}
		return 0;
	}
	if ( cmd === 'apply' && a ) {
		const readmePath = b || 'readme.txt';
		const readme = readFileSync( readmePath, 'utf8' );
		const entry = `= NEXT_VERSION =\n\n${ checkAndCleanDraft( readFileSync( a, 'utf8' ) ) }`;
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
