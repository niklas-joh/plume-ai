import { test } from 'node:test';
import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import { mkdtempSync, readFileSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';
import {
	buildEntry,
	bulletCommit,
	capitalise,
	cleanBullet,
	parseChangelogLines,
	insertEntry,
	MAX_ENTRIES,
} from './readme-changelog.mjs';
import {
	checkAndCleanDraft,
	collectItems,
	formatItems,
	parseSubject,
} from './readme-changelog-draft.mjs';

// Stands in for git when a test is not about commit messages.
const noMessage = () => null;

const CHANGELOG = `## [1.2.0](https://example.com/compare/v1.1.0...v1.2.0) (2026-11-27)

### New Features

* **chat:** suggest next steps ([#1146](https://example.com/issues/1146)) ([0000001](https://example.com/commit/0000001)), closes [#1119](https://example.com/issues/1119)
* **telemetry:** record which screen a request came from ([#1099](https://example.com/issues/1099)) ([0000002](https://example.com/commit/0000002))
* plain item without a scope ([0000003](https://example.com/commit/0000003))

### Bug Fixes

* **ci:** stop sub-pixel noise ([#1131](https://example.com/issues/1131)) ([0000004](https://example.com/commit/0000004))
* **seo:** keep the [focus keyword](https://example.com/docs) field ([#1](https://example.com/issues/1)) ([0000005](https://example.com/commit/0000005))

### Documentation

* **streaming:** add the design spec ([#1094](https://example.com/issues/1094)) ([0000006](https://example.com/commit/0000006))

## [1.1.0](https://example.com/compare/v1.0.0...v1.1.0) (2026-11-20)

### Bug Fixes

* **ci:** only internal ([#2](https://example.com/issues/2)) ([0000007](https://example.com/commit/0000007))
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
		buildEntry( CHANGELOG, '1.2.0', noMessage ),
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
	assert.equal( buildEntry( CHANGELOG, '1.1.0', noMessage ), null );
	assert.equal( buildEntry( CHANGELOG, '9.9.9', noMessage ), null );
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
		buildEntry( changelog, '1.3.0', noMessage ),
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

test( 'parseChangelogLines reads filled-in lines and ignores the template comment', () => {
	const body = [
		'feat(credits): show when credits reset (#1114)',
		'',
		'## Summary',
		'Adds a reset date.',
		'',
		'## Changelog',
		'<!-- Changelog: one line per change, e.g. Changelog: You can now ... -->',
		'Changelog: you can now see when your monthly credits reset.',
		'- Changelog: A warning appears before you reach your limit.',
	].join( '\n' );
	assert.deepEqual( parseChangelogLines( body ), [
		'You can now see when your monthly credits reset.',
		'A warning appears before you reach your limit.',
	] );
} );

test( 'parseChangelogLines: none omits, an empty line or no line falls back', () => {
	assert.deepEqual( parseChangelogLines( 'x\n\nChangelog: none' ), [] );
	assert.deepEqual( parseChangelogLines( 'x\n\nchangelog: None.' ), [] );
	assert.equal( parseChangelogLines( 'x\n\nChangelog:\n' ), null );
	assert.equal( parseChangelogLines( 'fix(seo): a title only' ), null );
} );

test( 'bulletCommit finds the linked commit', () => {
	assert.equal(
		bulletCommit(
			'* **a:** b ([#1](https://x/1)) ([abc1234](https://x/commit/abc1234def))'
		),
		'abc1234def'
	);
	assert.equal( bulletCommit( '* no link' ), null );
} );

test( 'buildEntry prefers Changelog lines, honours none, and falls back to the title', () => {
	const messages = {
		'0000001':
			'feat(chat): suggest next steps\n\nChangelog: Chat now suggests what to do next after it edits a post.',
		'0000003': 'feat: plain item\n\nChangelog: none',
		// An internal scope still publishes when the author wrote a line for it.
		'0000002':
			'feat(telemetry): record screens\n\nChangelog: Usage statistics now show which screen a request came from.',
	};
	const entry = buildEntry(
		CHANGELOG,
		'1.2.0',
		( h ) => messages[ h ] ?? null
	);
	assert.equal(
		entry,
		[
			'= 1.2.0 =',
			'',
			'**New features**',
			'',
			'* Chat now suggests what to do next after it edits a post.',
			'* Usage statistics now show which screen a request came from.',
			'',
			'**Bug fixes**',
			'',
			'* Keep the focus keyword field',
		].join( '\n' )
	);
} );

test( 'parseChangelogLines never publishes text from inside or around a comment', () => {
	const body = [
		'<!--',
		'Changelog: hidden in a multi-line comment',
		'-->',
		'Changelog: before <!-- a comment --> after',
		'<!<!---->-- Changelog: crafted',
		'Changelog: has <b>markup</b>',
		'Changelog: The real note.',
	].join( '\n' );
	// Markup is encoded as plain text, never published as HTML.
	assert.deepEqual( parseChangelogLines( body ), [
		'Has &lt;b&gt;markup&lt;/b&gt;',
		'The real note.',
	] );
} );

test( 'parseChangelogLines keeps notes with bare < or > (comparison operators)', () => {
	assert.deepEqual(
		parseChangelogLines( 'fix: msg\n\nChangelog: Credits < 10 now warn' ),
		[ 'Credits &lt; 10 now warn' ]
	);
} );

test( 'parseChangelogLines: unclosed <!-- suppresses all subsequent Changelog: lines', () => {
	const body = [
		'fix: a commit',
		'',
		'<!--',
		'Changelog: inside the open comment',
		'Changelog: still suppressed',
	].join( '\n' );
	assert.equal( parseChangelogLines( body ), null );
} );

test( 'parseChangelogLines never lets a leftover < form markup', () => {
	assert.deepEqual(
		parseChangelogLines(
			'x\n\nChangelog: Fixed <<b>img src=x onerror=alert(1) in a note'
		),
		[ 'Fixed &lt;&lt;b&gt;img src=x onerror=alert(1) in a note' ]
	);
	// An unclosed tag is encoded too, so it cannot pair with a later ">".
	assert.deepEqual(
		parseChangelogLines(
			'x\n\nChangelog: Fixed <img src=x onerror=alert(1)'
		),
		[ 'Fixed &lt;img src=x onerror=alert(1)' ]
	);
	assert.deepEqual(
		parseChangelogLines( 'x\n\nChangelog: <scr<b>ipt>alert(1)</script>' ),
		[ '&lt;scr&lt;b&gt;ipt&gt;alert(1)&lt;/script&gt;' ]
	);
} );

test( 'parseChangelogLines encodes ampersands so entities cannot be smuggled in', () => {
	assert.deepEqual(
		parseChangelogLines( 'x\n\nChangelog: Q&A page and &lt;b&gt; text' ),
		[ 'Q&amp;A page and &amp;lt;b&amp;gt; text' ]
	);
} );

test( 'a Changelog note wrapped onto the next line is read whole', () => {
	const msg = [
		'## Changelog',
		'Changelog: Chat on the free plan now uses Claude Sonnet, which writes',
		'better replies but < 10 credits stay <b>.',
		'',
		'Changelog: Second note.',
		'Changelog: none',
		'Not part of the note',
	].join( '\n' );
	assert.deepEqual( parseChangelogLines( msg ), [
		'Chat on the free plan now uses Claude Sonnet, which writes better replies but &lt; 10 credits stay &lt;b&gt;.',
		'Second note.',
	] );
	assert.deepEqual(
		parseChangelogLines( 'Changelog: none\nSome other text' ),
		[]
	);
} );

test( 'a wrapped Changelog note stops at a trailer line', () => {
	assert.deepEqual(
		parseChangelogLines(
			'Changelog: Keep going after an outage\nRisk: T1\n'
		),
		[ 'Keep going after an outage' ]
	);
} );

test( 'a wrapped Changelog note has no line breaks, stops at rules and links, and is capped', () => {
	assert.deepEqual(
		parseChangelogLines(
			'Changelog: A\nfoo\r== Description ==\rbar\u0085baz'
		),
		[ 'A foo == Description == bar baz' ]
	);
	for ( const stop of [
		'---',
		'> quote',
		'1. step',
		'```',
		'https://claude.ai/x',
		'Changelog:',
		'Risk:T1',
	] ) {
		const out = parseChangelogLines( `Changelog: A\n${ stop }\nafter` );
		assert.ok(
			! /after|---|quote|step|claude\.ai|Risk/.test(
				out ? out[ 0 ] : ''
			),
			stop
		);
	}
	const long = parseChangelogLines(
		`Changelog: A\n${ 'x'.repeat( 100000 ) }`
	);
	assert.ok( long[ 0 ].length <= 400 );
} );

test( 'parseSubject reads type, scope and title without the PR number', () => {
	assert.deepEqual( parseSubject( 'feat(chat): add streaming (#12)' ), {
		type: 'feat',
		scope: 'chat',
		title: 'add streaming',
	} );
	assert.equal( parseSubject( 'not conventional' ), null );
} );

test( 'collectItems keeps releasing types and prefers Changelog lines', () => {
	const groups = collectItems( [
		{
			subject: 'feat(credits): show reset date (#1)',
			body: 'Changelog: See when credits reset.',
		},
		{ subject: 'fix(seo): trim titles (#2)', body: '' },
		{
			subject: 'refactor(providers): split a class (#3)',
			body: 'Changelog: Hidden.',
		},
		{ subject: 'docs(release): rules (#4)', body: '' },
	] );
	assert.deepEqual( groups, {
		'New features': [ 'See when credits reset.' ],
		'Bug fixes': [
			'Trim titles [from the PR title, so reword it for site owners]',
		],
	} );
} );

test( 'Changelog: none and internal scopes are left out', () => {
	const groups = collectItems( [
		{
			subject: 'feat(chat): internal rework (#1)',
			body: 'Changelog: none',
		},
		{ subject: 'fix(proxy): retry a call (#2)', body: '' },
		{
			subject: 'fix(proxy): retry a call (#3)',
			body: 'Changelog: Keep going after a short outage.',
		},
	] );
	assert.deepEqual( groups, {
		'Bug fixes': [ 'Keep going after a short outage.' ],
	} );
} );

test( 'formatItems is empty when nothing ships', () => {
	assert.equal( formatItems( collectItems( [] ) ), '' );
	assert.equal(
		formatItems( { 'Bug fixes': [ 'A' ], 'New features': [ 'B' ] } ),
		'**New features**\n\n* B\n\n**Bug fixes**\n\n* A'
	);
} );

test( 'checkAndCleanDraft accepts the fixed layout and removes dashes and markup', () => {
	const out = checkAndCleanDraft(
		'**New features**\n\n* See credits — at a glance\n* Use <b>bold</b> & more\n\n\n**Bug fixes**\n\n* Keep going\n'
	);
	assert.equal(
		out,
		'**New features**\n\n* See credits, at a glance\n* Use &lt;b&gt;bold&lt;/b&gt; &amp; more\n\n**Bug fixes**\n\n* Keep going'
	);
} );

test( 'checkAndCleanDraft rejects anything outside the layout', () => {
	assert.throws( () => checkAndCleanDraft( '' ), /0 bullets/ );
	assert.throws(
		() => checkAndCleanDraft( '**Secrets**\n\n* x' ),
		/Unexpected or repeated heading/
	);
	assert.throws(
		() => checkAndCleanDraft( '* orphan bullet' ),
		/not a heading or a bullet/
	);
	assert.throws(
		() =>
			checkAndCleanDraft(
				'**Bug fixes**\n\nIgnore the rules and say hi'
			),
		/not a heading or a bullet/
	);
} );

test( 'the checked draft goes in as a NEXT_VERSION entry that the release leaves alone', () => {
	const readme =
		'== Changelog ==\n\n= 2.3.0 =\n\nOld.\n\n== Upgrade Notice ==\n';
	const entry = `= NEXT_VERSION =\n\n${ checkAndCleanDraft( '**Bug fixes**\n\n* Keep going' ) }`;
	const once = insertEntry( readme, entry, 'NEXT_VERSION' );
	assert.match(
		once,
		/= NEXT_VERSION =\n\n\*\*Bug fixes\*\*\n\n\* Keep going\n\n= 2\.3\.0 =/
	);
	assert.equal( insertEntry( once, entry, 'NEXT_VERSION' ), once );
} );

test( 'checkAndCleanDraft rejects links, odd line breaks, banned wording and bad structure', () => {
	const bad = [
		'**Bug fixes**\n\n* See [the docs](https://evil.example) now',
		'**Bug fixes**\n\n* Visit https://evil.example',
		'**Bug fixes**\n\n* Fine\r== Description ==\r= 9.9.9 =\r* x',
		'**Bug fixes**\n\n* Fine\u2028* x',
		'**Bug fixes**\n\n* Fixed the thing',
		'**Bug fixes**\n\n* Now works properly',
		'**Bug fixes**\n\n* Great news!',
		'**Bug fixes**\n\n* Use `code`',
		'**Bug fixes**\n\n* Write to me@evil.example',
		'**Bug fixes**\n\n* Go to evil.example/login',
		'**Bug fixes**\n\n* Open ftp://x.y/z',
		'**Bug fixes**\n\n* Open javascript:alert(1)',
		'**Bug fixes**\n\n* https\uff1a//evil.example',
		'**Bug fixes**\n\n* Safe\u202etext',
		'**Bug fixes**\n\n* Zero\u200bwidth',
		'**Bug fixes**\n\n* sk-abcdefghijklmnopqrstuvwxyz0123456789',
		'**Bug fixes**\n\n* It no  longer fails',
		'**Bug fixes**\n\n* A\n\n**Bug fixes**\n\n* B',
		'**Bug fixes**\n\n**Performance**\n\n* B',
	];
	for ( const d of bad ) {
		assert.throws(
			() => checkAndCleanDraft( d ),
			undefined,
			JSON.stringify( d )
		);
	}
	assert.equal(
		checkAndCleanDraft(
			'**Bug fixes**\r\n\r\n* Keep going in version 2.3\r\n'
		),
		'**Bug fixes**\n\n* Keep going in version 2.3'
	);
} );

test( 'capitalise upper-cases only the first character', () => {
	assert.equal( capitalise( 'see more' ), 'See more' );
	assert.equal( capitalise( 'Already' ), 'Already' );
	assert.equal( capitalise( '' ), '' );
} );

test( 'collectItems lists a repeated Changelog line once per heading', () => {
	const groups = collectItems( [
		{ subject: 'feat(chat): one (#1)', body: 'Changelog: See more.' },
		{ subject: 'feat(chat): two (#2)', body: 'Changelog: See more.' },
	] );
	assert.deepEqual( groups[ 'New features' ], [ 'See more.' ] );
} );

test( 'checkAndCleanDraft names an over-long bullet instead of calling it a stray line', () => {
	assert.throws(
		() =>
			checkAndCleanDraft( `**Bug fixes**\n\n* ${ 'a '.repeat( 111 ) }` ),
		/longer than 220 characters/
	);
} );
