import { test } from 'node:test';
import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import { mkdtempSync, readFileSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';
import {
	buildEntry,
	cleanBullet,
	insertEntry,
	MAX_ENTRIES,
} from './readme-changelog.mjs';

const CHANGELOG = `## [1.2.0](https://example.com/compare/v1.1.0...v1.2.0) (2026-11-27)

### New Features

* **chat:** suggest next steps ([#1146](https://example.com/issues/1146)) ([ecff3a6](https://example.com/commit/ecff3a6)), closes [#1119](https://example.com/issues/1119)
* **telemetry:** record which screen a request came from ([#1099](https://example.com/issues/1099)) ([6452972](https://example.com/commit/6452972))
* plain item without a scope ([abc1234](https://example.com/commit/abc1234))

### Bug Fixes

* **ci:** stop sub-pixel noise ([#1131](https://example.com/issues/1131)) ([165be0b](https://example.com/commit/165be0b))
* **seo:** keep the [focus keyword](https://example.com/docs) field ([#1](https://example.com/issues/1)) ([aaa1111](https://example.com/commit/aaa1111))

### Documentation

* **streaming:** add the design spec ([#1094](https://example.com/issues/1094)) ([b364bff](https://example.com/commit/b364bff))

## [1.1.0](https://example.com/compare/v1.0.0...v1.1.0) (2026-11-20)

### Bug Fixes

* **ci:** only internal ([#2](https://example.com/issues/2)) ([bbb2222](https://example.com/commit/bbb2222))
`;

const README = `=== Plume ===
Stable tag: 1.1.0

== Changelog ==

= 1.0.0 =
First release.

* One thing.

Earlier development history: [CHANGELOG.md](https://example.com).

== Upgrade Notice ==

= 1.0.0 =
First release.
`;

test( 'cleanBullet strips scope, links, hashes and closes trailer', () => {
	assert.equal(
		cleanBullet(
			'* **chat:** suggest next steps ([#1](https://x/1)) ([abc](https://x/c)), closes [#2](https://x/2) [#3](https://x/3)'
		),
		'Suggest next steps'
	);
} );

test( 'cleanBullet skips internal scopes', () => {
	assert.equal(
		cleanBullet( '* **ci:** anything ([#1](https://x/1))' ),
		null
	);
	assert.equal( cleanBullet( '* **telemetry:** anything' ), null );
} );

test( 'buildEntry keeps user-facing sections and drops internal items', () => {
	assert.equal(
		buildEntry( CHANGELOG, '1.2.0' ),
		[
			'= 1.2.0 =',
			'',
			'**New features**',
			'',
			'* Suggest next steps',
			'* Plain item without a scope',
			'',
			'**Bug fixes**',
			'',
			'* Keep the focus keyword field',
		].join( '\n' )
	);
} );

test( 'buildEntry returns null when nothing is user-facing or version is missing', () => {
	assert.equal( buildEntry( CHANGELOG, '1.1.0' ), null );
	assert.equal( buildEntry( CHANGELOG, '9.9.9' ), null );
} );

test( 'insertEntry adds the entry above older ones and keeps the footer and next section', () => {
	const out = insertEntry( README, '= 1.2.0 =\n\n* New.', '1.2.0' );
	assert.match(
		out,
		/== Changelog ==\n\n= 1\.2\.0 =\n\n\* New\.\n\n= 1\.0\.0 =\nFirst release\.\n\n\* One thing\.\n\nEarlier development history: \[CHANGELOG\.md\]\(https:\/\/example\.com\)\.\n\n== Upgrade Notice ==\n\n= 1\.0\.0 =/
	);
} );

test( 'insertEntry is a no-op when the version or a NEXT_VERSION entry exists', () => {
	const once = insertEntry( README, '= 1.2.0 =\n\n* New.', '1.2.0' );
	assert.equal( insertEntry( once, '= 1.2.0 =\n\n* Other.', '1.2.0' ), once );

	const manual = README.replace(
		'== Changelog ==\n\n',
		'== Changelog ==\n\n= NEXT_VERSION =\nHand-written notes.\n\n'
	);
	assert.equal(
		insertEntry( manual, '= 1.2.0 =\n\n* New.', '1.2.0' ),
		manual
	);
} );

test( 'insertEntry ignores version headings outside the Changelog section', () => {
	// "= 1.0.0 =" also appears under Upgrade Notice; 1.0.0 is already in the
	// Changelog, but a version only in Upgrade Notice must still be added.
	const readme = README.replace(
		'= 1.0.0 =\nFirst release.\n',
		'= 0.9.0 =\nOld.\n'
	).replace(
		'== Upgrade Notice ==\n\n= 1.0.0 =',
		'== Upgrade Notice ==\n\n= 1.3.0 ='
	);
	const out = insertEntry( readme, '= 1.3.0 =\n\n* New.', '1.3.0' );
	assert.notEqual( out, readme );
} );

test( `insertEntry keeps at most ${ MAX_ENTRIES } entries`, () => {
	let readme = README;
	for ( let i = 1; i <= MAX_ENTRIES + 3; i++ ) {
		readme = insertEntry(
			readme,
			`= 1.${ i }.0 =\n\n* Item ${ i }.`,
			`1.${ i }.0`
		);
	}
	const changelog = readme
		.split( '== Changelog ==' )[ 1 ]
		.split( '== Upgrade Notice ==' )[ 0 ];
	assert.equal( ( changelog.match( /^= /gm ) || [] ).length, MAX_ENTRIES );
	assert.match( changelog, /^= 1\.13\.0 =/m );
	assert.doesNotMatch( changelog, /^= 1\.0\.0 =/m );
	assert.match( changelog, /Earlier development history/ );
} );

test( 'insertEntry throws without a Changelog section', () => {
	assert.throws( () =>
		insertEntry( '=== Plume ===\n', '= 1.0.0 =', '1.0.0' )
	);
} );

test( 'cleanBullet keeps titles that use the word "closes"', () => {
	assert.equal(
		cleanBullet(
			'* **editor:** ensure the modal closes cleanly on save ([#1](https://x/1)) ([abc](https://x/c))'
		),
		'Ensure the modal closes cleanly on save'
	);
} );

test( 'buildEntry publishes Performance Improvements as Performance', () => {
	const changelog =
		'## [1.3.0](https://x) (2026-12-01)\n\n### Performance Improvements\n\n* **seo:** load the overview faster ([#5](https://x/5)) ([ccc](https://x/c))\n';
	assert.equal(
		buildEntry( changelog, '1.3.0' ),
		'= 1.3.0 =\n\n**Performance**\n\n* Load the overview faster'
	);
} );

const SCRIPT = fileURLToPath(
	new URL( './readme-changelog.mjs', import.meta.url )
);
const run = ( ...args ) =>
	spawnSync( process.execPath, [ SCRIPT, ...args ], { encoding: 'utf8' } );

test( 'CLI rejects a missing or invalid version', () => {
	assert.equal( run().status, 1 );
	assert.equal( run( 'next' ).status, 1 );
} );

test( 'CLI writes the entry once, then leaves readme.txt alone', () => {
	const dir = mkdtempSync( join( tmpdir(), 'readme-changelog-' ) );
	const readme = join( dir, 'readme.txt' );
	const changelog = join( dir, 'CHANGELOG.md' );
	writeFileSync( readme, README );
	writeFileSync( changelog, CHANGELOG );

	const first = run( '1.2.0', readme, changelog );
	assert.equal( first.status, 0 );
	assert.match( first.stdout, /added 1\.2\.0/ );
	const written = readFileSync( readme, 'utf8' );
	assert.match( written, /== Changelog ==\n\n= 1\.2\.0 =/ );

	const second = run( '1.2.0', readme, changelog );
	assert.equal( second.status, 0 );
	assert.match( second.stdout, /already has an entry/ );
	assert.equal( readFileSync( readme, 'utf8' ), written );

	const internalOnly = run( '1.1.0', readme, changelog );
	assert.equal( internalOnly.status, 0 );
	assert.match( internalOnly.stdout, /no user-facing notes/ );
	assert.equal( readFileSync( readme, 'utf8' ), written );
} );
