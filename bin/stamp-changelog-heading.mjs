#!/usr/bin/env node
/* eslint-disable no-console -- CLI script: its log lines show in the release job output. */
/**
 * Renames the `= NEXT_VERSION =` heading in the readmes to the release version
 * and, in the Changelog section, adds the release date:
 *
 *     = 2.5.0 - 2026-12-18 =
 *
 * The date is ISO (YYYY-MM-DD), the UTC day the release's prepare step runs, and
 * the same for every file in one run. A `= NEXT_VERSION =` heading in any other
 * section (Upgrade Notice) becomes the plain version, as before, because
 * WordPress.org reads versions there and a date could confuse it.
 *
 * The entry arrives under one of two headings: `= NEXT_VERSION =` when an
 * approved release summary wrote it, or `= <version> =` when the release wrote
 * it from the commits. Both become the dated heading in the Changelog section.
 *
 * This replaces the two `sed` calls that only renamed the heading. A readme with
 * no such heading is fine (a release with no Plume Pro notes has none), so that
 * is only logged. A readme that cannot be read or written is different: it
 * would leave the placeholder heading in a published file, so the script goes on
 * with the other readmes and then exits 1. The prepare step runs before anything
 * is published, so a failure here stops the release and nothing goes out. A bad
 * version or date argument also exits 1.
 *
 * Running it again changes nothing, because a dated heading matches neither.
 *
 * Usage: node bin/stamp-changelog-heading.mjs [--date YYYY-MM-DD] <version> <readme>...
 */

import { readFileSync, writeFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';

const USAGE =
	'Usage: node bin/stamp-changelog-heading.mjs [--date YYYY-MM-DD] <version> <readme>...';

/**
 * Writes a day the way the changelog heading shows it, in UTC.
 *
 * UTC, not local time, so the date does not depend on the runner's time zone.
 *
 * @param {Date} [now] Moment to read the day from; defaults to now.
 * @return {string} Date as YYYY-MM-DD.
 */
export function isoDate( now = new Date() ) {
	return now.toISOString().slice( 0, 10 );
}

/**
 * Tells whether a string is a real calendar day in YYYY-MM-DD form.
 *
 * @param {string} value Text to check.
 * @return {boolean} True for a real day such as 2026-12-18.
 */
function isRealDate( value ) {
	if ( ! /^\d{4}-\d{2}-\d{2}$/.test( value ) ) {
		return false;
	}
	const parsed = new Date( `${ value }T00:00:00Z` );
	return ! Number.isNaN( parsed.getTime() ) && isoDate( parsed ) === value;
}

/**
 * Renames `= NEXT_VERSION =` headings to the release version, and dates the
 * Changelog entry.
 *
 * In the `== Changelog ==` section both `= NEXT_VERSION =` and `= <version> =`
 * (the heading the release writes when no summary was approved) become
 * `= <version> - <date> =`. A `= NEXT_VERSION =` heading in another section
 * (Upgrade Notice) becomes the plain version, and a `= <version> =` there is
 * left alone. A file with no Changelog section has its `NEXT_VERSION` headings
 * renamed to the plain version. Only whole heading lines match, and a trailing
 * space or carriage return is tolerated, as the gate's own check does. Line
 * endings are kept.
 *
 * @param {string} text    Full readme contents.
 * @param {string} version Release version, e.g. "2.5.0".
 * @param {string} date    Release date as YYYY-MM-DD.
 * @return {{text: string, changed: boolean}} Updated contents, and whether anything changed.
 */
export function stampHeading( text, version, date ) {
	const hasChangelog = /^== Changelog ==[ \t]*\r?$/m.test( text );
	const entryHeading = new RegExp(
		`^= (NEXT_VERSION|${ version.replace( /[.*+?^${}()|[\]\\]/g, '\\$&' ) }) =[ \\t\\r]*$`
	);
	const lines = text.split( '\n' );
	const out = [];
	let inChangelog = false;
	for ( let i = 0; i < lines.length; i++ ) {
		const line = lines[ i ];
		// `== Name ==` opens a section; `=== Title ===` and `= x =` do not.
		if ( /^==(?!=)/.test( line ) ) {
			inChangelog = /^== Changelog ==[ \t]*\r?$/.test( line );
		}
		// Legacy: remove once no open summary carries it. Drafts made before the
		// date moved into the heading hold a `Release Date: NEXT_DATE` line, and
		// the placeholder must never reach WordPress.org, wherever a hand edit
		// put it. A blank line left on both sides is collapsed.
		if ( /^Release Date: NEXT_DATE[ \t\r]*$/.test( line ) ) {
			if (
				/^[ \t\r]*$/.test( out[ out.length - 1 ] ?? 'x' ) &&
				/^[ \t\r]*$/.test( lines[ i + 1 ] ?? 'x' )
			) {
				i++;
			}
			continue;
		}
		const heading = line.match( entryHeading );
		if ( ! heading ) {
			out.push( line );
			continue;
		}
		const cr = line.endsWith( '\r' ) ? '\r' : '';
		const dated = hasChangelog && inChangelog;
		if ( heading[ 1 ] !== 'NEXT_VERSION' && ! dated ) {
			// A plain version heading outside the Changelog is not ours.
			out.push( line );
			continue;
		}
		out.push( `= ${ version }${ dated ? ` - ${ date }` : '' } =${ cr }` );
	}
	const stamped = out.join( '\n' );
	return { text: stamped, changed: stamped !== text };
}

/**
 * Removes control characters from text that goes to the workflow log, so a file
 * name cannot start a workflow command of its own.
 *
 * @param {string} message Text to clean.
 * @return {string} The text on one line.
 */
function clean( message ) {
	return String( message ).replace( /[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]+/gu, ' ' );
}

/**
 * Prints a warning the way the workflow log shows it: as an annotation in
 * Actions, as plain text elsewhere. Control characters are removed first, so a
 * file name cannot start a workflow command of its own.
 *
 * @param {string} message One line.
 */
function warnLine( message ) {
	const line = clean( message );
	console.error(
		process.env.GITHUB_ACTIONS === 'true' ? `::warning::${ line }` : line
	);
}

/**
 * Runs the command line.
 *
 * @param {string[]} argv Arguments after the script name.
 * @param {Object}   [io] Replaceable pieces, for tests.
 * @param {Date}     [io.now]   Moment to take the date from.
 * @param {(path: string) => string}         [io.read]  Reads a file as UTF-8.
 * @param {(path: string, text: string) => void} [io.write] Writes a file.
 * @param {(message: string) => void}        [io.log]   Prints a plain line.
 * @param {(message: string) => void}        [io.warn]  Prints a warning.
 * @return {number} Exit code: 0, or 1 when the arguments are wrong or a readme could not be updated.
 */
export function main( argv, io = {} ) {
	const {
		now = new Date(),
		read = ( path ) => readFileSync( path, 'utf8' ),
		write = ( path, text ) => writeFileSync( path, text ),
		log = ( message ) => console.log( message ),
		warn = warnLine,
	} = io;

	let date = null;
	const positional = [];
	for ( let i = 0; i < argv.length; i++ ) {
		if ( argv[ i ] === '--date' ) {
			date = argv[ ++i ] ?? '';
		} else if ( argv[ i ].startsWith( '--date=' ) ) {
			date = argv[ i ].slice( '--date='.length );
		} else {
			positional.push( argv[ i ] );
		}
	}
	const [ version, ...paths ] = positional;
	if (
		! version ||
		! /^\d+\.\d+\.\d+(?:-[0-9A-Za-z.-]+)?$/.test( version ) ||
		( date !== null && ! isRealDate( date ) ) ||
		! paths.length
	) {
		console.error( USAGE );
		return 1;
	}
	// One date for every file, so both readmes agree.
	const day = date ?? isoDate( now );

	let failed = false;
	for ( const path of paths ) {
		try {
			const { text, changed } = stampHeading(
				read( path ),
				version,
				day
			);
			if ( changed ) {
				write( path, text );
				log(
					`stamp-changelog-heading: stamped ${ clean( path ) } for ${ version } (${ day })`
				);
			} else {
				log(
					`stamp-changelog-heading: no NEXT_VERSION or ${ version } heading in ${ clean( path ) }, left as it is`
				);
			}
			// A hand-edited heading such as `= NEXT_VERSION  =` is not matched. Stop
			// the release rather than publish a placeholder.
			if ( /NEXT_VERSION|NEXT_DATE/.test( text ) ) {
				throw new Error(
					'a NEXT_VERSION or NEXT_DATE placeholder is still in the file'
				);
			}
		} catch ( error ) {
			// Go on with the other readmes, then fail: a readme left with its
			// placeholder heading must not be published. Nothing has been
			// published at this point of the release.
			failed = true;
			warn(
				`stamp-changelog-heading: could not update ${ clean( path ) }: ${ clean( error.message ) }`
			);
		}
	}
	return failed ? 1 : 0;
}

if ( process.argv[ 1 ] === fileURLToPath( import.meta.url ) ) {
	process.exitCode = main( process.argv.slice( 2 ) );
}
