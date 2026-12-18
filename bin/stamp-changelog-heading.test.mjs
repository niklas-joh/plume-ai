import { test } from 'node:test';
import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import { mkdirSync, mkdtempSync, readFileSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { isoDate, main, stampHeading } from './stamp-changelog-heading.mjs';

const SCRIPT = fileURLToPath(
	new URL( './stamp-changelog-heading.mjs', import.meta.url )
);
const RELEASERC = fileURLToPath(
	new URL( '../.releaserc.json', import.meta.url )
);
const DASHES = /[\u2013\u2014]/;

const FREE = `=== Plume AI ===
Stable tag: 2.5.0

== Changelog ==

= NEXT_VERSION =

* **Chat**: *New*: A note.

= 2.4.0 =

* **General**: *Fix*: Old note.

== Upgrade Notice ==

= NEXT_VERSION =

Upgrade sample.

= 2.4.0 =

Older notice.
`;

const PRO = `=== Plume Pro ===
Stable tag: 2.5.0

== Changelog ==

= NEXT_VERSION =

**New features**

* A note.

= 2.4.0 =

**Bug fixes**

* Old note.
`;

const run = ( args ) =>
	spawnSync( process.execPath, [ SCRIPT, ...args ], { encoding: 'utf8' } );

function fixture() {
	const dir = mkdtempSync( join( tmpdir(), 'stamp-heading-' ) );
	mkdirSync( join( dir, 'plume-pro' ) );
	writeFileSync( join( dir, 'readme.txt' ), FREE );
	writeFileSync( join( dir, 'plume-pro', 'readme.txt' ), PRO );
	return dir;
}

test( 'isoDate writes the UTC day as YYYY-MM-DD', () => {
	assert.equal( isoDate( new Date( '2026-12-18T23:59:59Z' ) ), '2026-12-18' );
	assert.equal( isoDate( new Date( '2027-01-01T00:00:00Z' ) ), '2027-01-01' );
	// A local-time trap: 23:30 in UTC-5 is already the next day in UTC.
	assert.equal(
		isoDate( new Date( '2026-12-18T23:30:00-05:00' ) ),
		'2026-12-19'
	);
} );

test( 'a Plume AI readme gets a dated Changelog heading and older entries stay', () => {
	const { text, changed } = stampHeading( FREE, '2.5.0', '2026-12-18' );
	assert.equal( changed, true );
	assert.match( text, /^= 2\.5\.0 - 2026-12-18 =$/m );
	assert.match( text, /^= 2\.4\.0 =$/m );
	assert.equal( text.match( /^= 2\.4\.0 =$/gm ).length, 2 );
} );

test( 'a Plume Pro readme gets a dated Changelog heading', () => {
	const { text, changed } = stampHeading( PRO, '2.5.0', '2026-12-18' );
	assert.equal( changed, true );
	assert.equal(
		text,
		PRO.replace( '= NEXT_VERSION =', '= 2.5.0 - 2026-12-18 =' )
	);
} );

test( 'an Upgrade Notice heading becomes the plain version with no date', () => {
	const { text } = stampHeading( FREE, '2.5.0', '2026-12-18' );
	const [ changelog, notice ] = text.split( '== Upgrade Notice ==' );
	assert.match( changelog, /^= 2\.5\.0 - 2026-12-18 =$/m );
	assert.match( notice, /^= 2\.5\.0 =$/m );
	assert.doesNotMatch( notice, /2026-12-18/ );
	assert.doesNotMatch( text, /NEXT_VERSION/ );
} );

test( 'a file with no Changelog section is renamed to the plain version', () => {
	const { text, changed } = stampHeading(
		'== Other ==\n\n= NEXT_VERSION =\n\nText.\n',
		'2.5.0',
		'2026-12-18'
	);
	assert.equal( changed, true );
	assert.equal( text, '== Other ==\n\n= 2.5.0 =\n\nText.\n' );
} );

test( 'a heading with trailing whitespace or CRLF is renamed and the line ending kept', () => {
	const crlf = '== Changelog ==\r\n\r\n= NEXT_VERSION =\r\n\r\n* Note.\r\n';
	assert.equal(
		stampHeading( crlf, '2.5.0', '2026-12-18' ).text,
		'== Changelog ==\r\n\r\n= 2.5.0 - 2026-12-18 =\r\n\r\n* Note.\r\n'
	);
	const spaced = '== Changelog ==\n\n= NEXT_VERSION = \t\n\n* Note.\n';
	assert.equal(
		stampHeading( spaced, '2.5.0', '2026-12-18' ).text,
		'== Changelog ==\n\n= 2.5.0 - 2026-12-18 =\n\n* Note.\n'
	);
} );

test( 'an inline mention of the placeholder is not touched', () => {
	const text = '== Changelog ==\n\nsee = NEXT_VERSION = here\n';
	const result = stampHeading( text, '2.5.0', '2026-12-18' );
	assert.equal( result.changed, false );
	assert.equal( result.text, text );
} );

test( 'a heading the release wrote with the real version is dated in the Changelog only', () => {
	const generated = FREE.replaceAll( '= NEXT_VERSION =', '= 2.5.0 =' );
	const { text, changed } = stampHeading( generated, '2.5.0', '2026-12-18' );
	assert.equal( changed, true );
	const [ changelog, notice ] = text.split( '== Upgrade Notice ==' );
	assert.match( changelog, /^= 2\.5\.0 - 2026-12-18 =$/m );
	// An Upgrade Notice heading that is already the plain version stays as it is.
	assert.match( notice, /^= 2\.5\.0 =$/m );
	assert.doesNotMatch( notice, /2026-12-18/ );
} );

test( 'with no heading to stamp the text is identical and nothing changed', () => {
	const text = FREE.replaceAll( '= NEXT_VERSION =', '= 2.4.1 =' );
	const result = stampHeading( text, '2.5.0', '2026-12-18' );
	assert.equal( result.changed, false );
	assert.equal( result.text, text );
} );

test( 'running twice changes nothing the second time, whatever the date', () => {
	const first = stampHeading( FREE, '2.5.0', '2026-12-18' );
	const second = stampHeading( first.text, '2.5.0', '2026-12-18' );
	assert.equal( second.changed, false );
	assert.equal( second.text, first.text );
	const other = stampHeading( first.text, '2.5.0', '2027-02-02' );
	assert.equal( other.changed, false );
	assert.match( other.text, /^= 2\.5\.0 - 2026-12-18 =$/m );
} );

test( 'a legacy Release Date placeholder is removed wherever it sits', () => {
	const legacy =
		'== Changelog ==\n\n= NEXT_VERSION =\nRelease Date: NEXT_DATE\n\n* **Chat**: *New*: A note.\n\n= 2.4.0 =\nRelease Date: NEXT_DATE\n\n* Old.\n';
	const { text } = stampHeading( legacy, '2.5.0', '2026-12-18' );
	// The placeholder never survives, wherever it sits.
	assert.equal(
		text,
		'== Changelog ==\n\n= 2.5.0 - 2026-12-18 =\n\n* **Chat**: *New*: A note.\n\n= 2.4.0 =\n\n* Old.\n'
	);
	const spaced =
		'== Changelog ==\n\n= NEXT_VERSION =\n\nRelease Date: NEXT_DATE\n\n* A note.\n';
	assert.equal(
		stampHeading( spaced, '2.5.0', '2026-12-18' ).text,
		'== Changelog ==\n\n= 2.5.0 - 2026-12-18 =\n\n* A note.\n'
	);
	// Any other Release Date line, such as one in prose, stays.
	const prose = '== Changelog ==\n\n= NEXT_VERSION =\n\nRelease Date: soon\n';
	assert.match(
		stampHeading( prose, '2.5.0', '2026-12-18' ).text,
		/Release Date: soon/
	);
} );

test( 'main stamps both files with the same date and writes only changed files', () => {
	const files = {
		'readme.txt': FREE,
		'plume-pro/readme.txt': PRO,
		'clean.txt': '== Changelog ==\n\n= 2.4.1 =\n',
	};
	const written = {};
	const lines = [];
	const code = main(
		[ '2.5.0', 'readme.txt', 'plume-pro/readme.txt', 'clean.txt' ],
		{
			now: new Date( '2026-12-18T10:00:00Z' ),
			read: ( p ) => files[ p ],
			write: ( p, t ) => ( written[ p ] = t ),
			log: ( m ) => lines.push( m ),
			warn: () => {},
		}
	);
	assert.equal( code, 0 );
	assert.deepEqual( Object.keys( written ).sort(), [
		'plume-pro/readme.txt',
		'readme.txt',
	] );
	assert.match( written[ 'readme.txt' ], /^= 2\.5\.0 - 2026-12-18 =$/m );
	assert.match(
		written[ 'plume-pro/readme.txt' ],
		/^= 2\.5\.0 - 2026-12-18 =$/m
	);
	assert.ok( lines.some( ( l ) => /clean\.txt/.test( l ) ) );
} );

test( 'the CLI stamps the files it can read, then exits 1 when one is missing', () => {
	const dir = fixture();
	const free = join( dir, 'readme.txt' );
	const pro = join( dir, 'plume-pro', 'readme.txt' );
	const r = run( [
		'--date',
		'2026-12-18',
		'2.5.0',
		join( dir, 'missing.txt' ),
		pro,
		free,
	] );
	assert.equal( r.status, 1, r.stderr );
	assert.match( r.stderr, /missing\.txt/ );
	assert.match( readFileSync( pro, 'utf8' ), /^= 2\.5\.0 - 2026-12-18 =$/m );
	assert.match( readFileSync( free, 'utf8' ), /^= 2\.5\.0 - 2026-12-18 =$/m );
} );

test( 'the CLI leaves a file with no heading to stamp byte for byte and exits 0', () => {
	const dir = fixture();
	const free = join( dir, 'readme.txt' );
	const plain = FREE.replaceAll( '= NEXT_VERSION =', '= 2.4.1 =' );
	writeFileSync( free, plain );
	const r = run( [ '--date', '2026-12-18', '2.5.0', free ] );
	assert.equal( r.status, 0, r.stderr );
	assert.match( r.stdout, /no NEXT_VERSION or 2\.5\.0 heading/ );
	assert.equal( readFileSync( free, 'utf8' ), plain );
} );

test( 'the CLI exits 1 when a placeholder it cannot match is still in a readme', () => {
	const dir = fixture();
	const free = join( dir, 'readme.txt' );
	const odd = FREE.replace( '= NEXT_VERSION =', '= NEXT_VERSION  - Dec =' );
	writeFileSync( free, odd );
	const r = run( [ '--date', '2026-12-18', '2.5.0', free ] );
	assert.equal( r.status, 1 );
	assert.match( r.stderr, /placeholder is still in the file/ );
} );

test( 'the CLI date defaults to today in UTC', () => {
	const dir = fixture();
	const pro = join( dir, 'plume-pro', 'readme.txt' );
	const before = isoDate();
	const r = run( [ '2.5.0', pro ] );
	const after = isoDate();
	assert.equal( r.status, 0, r.stderr );
	const got = readFileSync( pro, 'utf8' ).match(
		/^= 2\.5\.0 - (\d{4}-\d{2}-\d{2}) =$/m
	);
	assert.ok( got, 'dated heading written' );
	assert.ok( [ before, after ].includes( got[ 1 ] ) );
} );

test( 'the CLI exits 1 with usage for a missing or malformed version or date', () => {
	const dir = fixture();
	const free = join( dir, 'readme.txt' );
	for ( const args of [
		[],
		[ 'next', free ],
		[ '2.5.0; echo hacked', free ],
		[ '--date', '2026-12-18' ],
		[ '--date', '2026-13-40', '2.5.0', free ],
		[ '--date', 'today', '2.5.0', free ],
	] ) {
		const r = run( args );
		assert.equal( r.status, 1, JSON.stringify( args ) );
		assert.match( r.stderr, /Usage/ );
	}
	assert.equal( readFileSync( free, 'utf8' ), FREE );
} );

test( 'nothing the script writes or prints has an en or em dash', () => {
	const { text } = stampHeading( FREE, '2.5.0', '2026-12-18' );
	assert.doesNotMatch( text, DASHES );
	const dir = fixture();
	const r = run( [
		'--date',
		'2026-12-18',
		'2.5.0',
		join( dir, 'readme.txt' ),
	] );
	assert.doesNotMatch( r.stdout + r.stderr, DASHES );
	assert.doesNotMatch( r.stderr + r.stdout, /undefined/ );
} );

test( '.releaserc.json stamps both headings with this script and has no heading sed', () => {
	const config = JSON.parse( readFileSync( RELEASERC, 'utf8' ) );
	const exec = config.plugins.find(
		( p ) => p[ 0 ] === '@semantic-release/exec'
	);
	const cmd = exec[ 1 ].prepareCmd;
	assert.ok(
		cmd.includes(
			'node bin/stamp-changelog-heading.mjs ${nextRelease.version} readme.txt plume-pro/readme.txt'
		)
	);
	for ( const part of cmd.split( '&&' ) ) {
		if ( /\bsed\b/.test( part ) ) {
			assert.doesNotMatch( part, /NEXT_VERSION =/ );
		}
	}
} );
