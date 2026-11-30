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
 * If readme.txt already has an entry for the version, or a hand-written
 * `= NEXT_VERSION =` entry, nothing is changed.
 *
 * Usage: node bin/readme-changelog.mjs <version> [readme.txt] [CHANGELOG.md]
 */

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
const INTERNAL_SCOPES = new Set( [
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
	return text.charAt( 0 ).toUpperCase() + text.slice( 1 );
}

/**
 * Builds the readme.txt entry for a version from CHANGELOG.md.
 *
 * @param {string} changelog Full CHANGELOG.md contents.
 * @param {string} version   Release version, e.g. "2.3.0".
 * @return {string|null} Entry text (starting "= x.y.z ="), or null if nothing user-facing.
 */
export function buildEntry( changelog, version ) {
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
