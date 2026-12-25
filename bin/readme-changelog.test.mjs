import { mock, test } from 'node:test';
import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import {
	chmodSync,
	mkdirSync,
	mkdtempSync,
	readFileSync,
	rmSync,
	writeFileSync,
} from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';
import {
	prDescriptionReader,
	prSource,
	buildEntry,
	bulletCommit,
	bulletScope,
	areaFor,
	capitalise,
	cleanBullet,
	parseChangelogEntries,
	parseChangelogLines,
	insertEntry,
	MAX_ENTRIES,
	renderEntry,
} from './readme-changelog.mjs';
import { ApiError } from './pr-changelog.mjs';
import {
	checkAndCleanDraft,
	collectItems,
	draftSections,
	draftSummary,
	flaggedNotes,
	formatItems,
	parseSubject,
	TITLE_TAG,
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
			'* **Chat**: *New*: Suggest next steps',
			'* **SEO**: *Fix*: Keep the focus keyword field',
			'* **General**: *New*: Plain item without a scope',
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
		`= 1.3.0 =\n\n* **SEO**: Load the overview faster`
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
	assert.match( first.stdout, /updated readme\.txt for 1\.2\.0/ );
	const written = readFileSync( readme, 'utf8' );
	assert.match(
		written,
		/== Changelog ==\n\n= 1\.2\.0 =\n\n\* \*\*[A-Za-z ]+\*\*: \*New\*: /
	);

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
			'* **Chat**: *New*: Chat now suggests what to do next after it edits a post.',
			'* **SEO**: *Fix*: Keep the focus keyword field',
			'* **General**: *New*: Usage statistics now show which screen a request came from.',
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
		'Plan: free',
		'Social: none',
	] ) {
		const out = parseChangelogLines( `Changelog: A\n${ stop }\nafter` );
		assert.ok(
			! /after|---|quote|step|claude\.ai|Risk|free|none/.test(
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

// Lookup for collectItems tests: PR number from "(#n)", body from a map.
const bodies =
	( map ) =>
	( { subject } ) => {
		const n = Number( ( subject.match( /\(#(\d+)\)$/ ) || [] )[ 1 ] );
		return n in map ? { number: n, title: subject, body: map[ n ] } : null;
	};

test( 'collectItems keeps releasing types and reads the Changelog lines from the PR', () => {
	const { groups, missing, unmapped } = collectItems(
		[
			{ sha: 'a1', subject: 'feat(credits): show reset date (#1)' },
			{ sha: 'a2', subject: 'fix(seo): trim titles (#2)' },
			{ sha: 'a3', subject: 'refactor(providers): split a class (#3)' },
			{ sha: 'a4', subject: 'docs(release): rules (#4)' },
		],
		bodies( {
			1: 'Changelog: See when credits reset.',
			2: 'Changelog: Keep SEO titles short.',
			3: 'Changelog: Hidden.',
		} )
	);
	assert.deepEqual( groups, {
		'New features': { General: [ 'See when credits reset.' ] },
		'Bug fixes': { SEO: [ 'Keep SEO titles short.' ] },
	} );
	assert.deepEqual( missing, [] );
	assert.deepEqual( unmapped, [] );
} );

test( 'collectItems lists a PR with no Changelog line under its title, tagged, and reports it', () => {
	const { groups, missing } = collectItems(
		[
			{ sha: 'a1', subject: 'fix(seo): trim titles (#2)' },
			// An empty line is the unfilled template, which counts as missing.
			{ sha: 'a2', subject: 'feat(chat): add a thing (#5)' },
		],
		bodies( { 2: 'No notes here.', 5: '## Changelog\n\nChangelog:\n' } )
	);
	assert.deepEqual( groups, {
		'Bug fixes': { SEO: [ `Trim titles ${ TITLE_TAG }` ] },
		'New features': { Chat: [ `Add a thing ${ TITLE_TAG }` ] },
	} );
	assert.deepEqual( missing, [
		{ number: 2, subject: 'fix(seo): trim titles (#2)' },
		{ number: 5, subject: 'feat(chat): add a thing (#5)' },
	] );
} );

test( 'Changelog: none and internal scopes are left out and never reported missing', () => {
	const { groups, missing } = collectItems(
		[
			{ sha: 'a1', subject: 'feat(chat): internal rework (#1)' },
			{ sha: 'a2', subject: 'fix(proxy): retry a call (#2)' },
			{ sha: 'a3', subject: 'fix(proxy): retry a call (#3)' },
		],
		bodies( {
			1: 'Changelog: none',
			2: '',
			3: 'Changelog: Keep going after a short outage.',
		} )
	);
	assert.deepEqual( groups, {
		'Bug fixes': { General: [ 'Keep going after a short outage.' ] },
	} );
	assert.deepEqual( missing, [] );
} );

test( 'collectItems reads a PR once even when two commits map to it, and reports commits with no PR', () => {
	const seen = [];
	const { groups, unmapped } = collectItems(
		[
			{ sha: 'a1', subject: 'feat(chat): one (#1)' },
			{ sha: 'a2', subject: 'feat(chat): one again (#1)' },
			{ sha: 'a3', subject: 'fix(chat): pushed straight to main' },
		],
		( commit ) => {
			seen.push( commit.sha );
			return commit.sha === 'a3'
				? null
				: { number: 1, title: 't', body: 'Changelog: See more.' };
		}
	);
	assert.deepEqual( groups, { 'New features': { Chat: [ 'See more.' ] } } );
	assert.deepEqual( unmapped, [
		{ sha: 'a3', subject: 'fix(chat): pushed straight to main' },
	] );
	assert.deepEqual( seen, [ 'a1', 'a2', 'a3' ] );
} );

test( 'collectItems does not look up PRs for commits that cannot ship', () => {
	const lookup = () => assert.fail( 'no lookup expected' );
	const { groups } = collectItems(
		[
			{ sha: 'a1', subject: 'chore(deps): bump (#1)' },
			{ sha: 'a2', subject: 'not conventional' },
		],
		lookup
	);
	assert.deepEqual( groups, {} );
} );

test( 'formatItems is empty when nothing ships', () => {
	assert.equal( formatItems( collectItems( [], () => null ).groups ), '' );
	assert.equal(
		formatItems( {
			'Bug fixes': { Chat: [ 'A' ] },
			'New features': { Images: [ 'B' ], Chat: [ 'C', 'D' ] },
		} ),
		'**New features**\n\n*Chat*\n\n* C\n* D\n\n*Images*\n\n* B\n\n**Bug fixes**\n\n*Chat*\n\n* A'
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

test( 'apply accepts questionable wording and writes down where it is', () => {
	const dir = mkdtempSync( join( tmpdir(), 'plume-wording-' ) );
	try {
		const readme = join( dir, 'readme.txt' );
		const draft = join( dir, 'draft.md' );
		const where = join( dir, 'wording.txt' );
		writeFileSync( readme, '== Changelog ==\n\n= 2.3.0 =\n\nOld.\n' );
		writeFileSync(
			draft,
			'**New features**\n\n* See more.\n* Post at a fixed price.\n'
		);
		const applied = spawnSync(
			process.execPath,
			[
				fileURLToPath(
					new URL( './readme-changelog-draft.mjs', import.meta.url )
				),
				'apply',
				draft,
				readme,
			],
			{ env: { ...process.env, WORDING_FILE: where } }
		);
		assert.equal( applied.status, 0 );
		const at = readFileSync( where, 'utf8' ).trim().split( ':' ).pop();
		assert.match(
			readFileSync( readme, 'utf8' ).split( '\n' )[ at - 1 ],
			/Post at a fixed price\./
		);
	} finally {
		rmSync( dir, { recursive: true, force: true } );
	}
} );

test( 'a Summary line opens the entry, above the notes', () => {
	const clean = checkAndCleanDraft(
		'Summary: Write more — and see it sooner.\n\n**Bug fixes**\n\n* Keep going\n'
	);
	assert.equal(
		renderEntry(
			'NEXT_VERSION',
			draftSections( clean ),
			draftSummary( clean )
		),
		'= NEXT_VERSION =\n\nWrite more, and see it sooner.\n\n* **General**: *Fix*: Keep going'
	);
} );

test( 'a Summary line cannot repeat, carry a link, look like markup or follow the notes', () => {
	for ( const draft of [
		'Summary: One.\nSummary: Two.\n\n**Bug fixes**\n\n* x',
		'Summary: See https://evil.example\n\n**Bug fixes**\n\n* x',
		'Summary: = 9.9.9 =\n\n**Bug fixes**\n\n* x',
		'**Bug fixes**\n\n* x\n\nSummary: Too late.',
		'Summary: Earlier development history: more.\n\n**Bug fixes**\n\n* x',
	] ) {
		assert.throws( () => checkAndCleanDraft( draft ), undefined, draft );
	}
} );

test( 'apply inserts the Summary line above the notes in the free readme', () => {
	const dir = mkdtempSync( join( tmpdir(), 'apply-free-summary-' ) );
	try {
		const readme = join( dir, 'readme.txt' );
		const draft = join( dir, 'draft.md' );
		writeFileSync( readme, '== Changelog ==\n\n= 2.3.0 =\n\nOld.\n' );
		writeFileSync(
			draft,
			'Summary: See more and do it faster.\n\n**Bug fixes**\n\n* Keep going.\n'
		);
		const r = spawnSync(
			process.execPath,
			[
				fileURLToPath(
					new URL( './readme-changelog-draft.mjs', import.meta.url )
				),
				'apply',
				draft,
				readme,
			],
			{ encoding: 'utf8' }
		);
		assert.equal( r.status, 0, r.stderr );
		assert.match(
			readFileSync( readme, 'utf8' ),
			/= NEXT_VERSION =\n\nSee more and do it faster\.\n\n\* \*\*General\*\*:/
		);
		assert.doesNotMatch( r.stderr, /no Summary line/ );
	} finally {
		rmSync( dir, { recursive: true, force: true } );
	}
} );

test( 'apply warns when the free draft has no Summary line', () => {
	const dir = mkdtempSync( join( tmpdir(), 'apply-free-nosummary-' ) );
	try {
		const readme = join( dir, 'readme.txt' );
		const draft = join( dir, 'draft.md' );
		writeFileSync( readme, '== Changelog ==\n\n= 2.3.0 =\n\nOld.\n' );
		writeFileSync( draft, '**Bug fixes**\n\n* Keep going.\n' );
		const r = spawnSync(
			process.execPath,
			[
				fileURLToPath(
					new URL( './readme-changelog-draft.mjs', import.meta.url )
				),
				'apply',
				draft,
				readme,
			],
			{ encoding: 'utf8' }
		);
		assert.equal( r.status, 0, r.stderr );
		assert.match( r.stderr, /no Summary line/ );
	} finally {
		rmSync( dir, { recursive: true, force: true } );
	}
} );

test( 'apply flags a Summary line longer than 180 characters in WORDING_FILE', () => {
	const dir = mkdtempSync( join( tmpdir(), 'apply-long-summary-' ) );
	try {
		const readme = join( dir, 'readme.txt' );
		const draft = join( dir, 'draft.md' );
		const where = join( dir, 'wording.txt' );
		writeFileSync( readme, '== Changelog ==\n\n= 2.3.0 =\n\nOld.\n' );
		writeFileSync(
			draft,
			`Summary: ${ 'See more. '.repeat( 20 ).trim() }\n\n**Bug fixes**\n\n* Keep going.\n`
		);
		const r = spawnSync(
			process.execPath,
			[
				fileURLToPath(
					new URL( './readme-changelog-draft.mjs', import.meta.url )
				),
				'apply',
				draft,
				readme,
			],
			{ env: { ...process.env, WORDING_FILE: where } }
		);
		assert.equal( r.status, 0 );
		assert.ok( readFileSync( where, 'utf8' ).includes( 'readme.txt:' ) );
	} finally {
		rmSync( dir, { recursive: true, force: true } );
	}
} );

test( 'apply flags a Summary line with banned wording in WORDING_FILE', () => {
	const dir = mkdtempSync( join( tmpdir(), 'apply-hype-summary-' ) );
	try {
		const readme = join( dir, 'readme.txt' );
		const draft = join( dir, 'draft.md' );
		const where = join( dir, 'wording.txt' );
		writeFileSync( readme, '== Changelog ==\n\n= 2.3.0 =\n\nOld.\n' );
		writeFileSync(
			draft,
			'Summary: See more of this amazing plugin.\n\n**Bug fixes**\n\n* Keep going.\n'
		);
		const r = spawnSync(
			process.execPath,
			[
				fileURLToPath(
					new URL( './readme-changelog-draft.mjs', import.meta.url )
				),
				'apply',
				draft,
				readme,
			],
			{ env: { ...process.env, WORDING_FILE: where } }
		);
		assert.equal( r.status, 0 );
		assert.ok( readFileSync( where, 'utf8' ).includes( 'readme.txt:' ) );
	} finally {
		rmSync( dir, { recursive: true, force: true } );
	}
} );

test( 'apply does not flag a clean Summary line', () => {
	const dir = mkdtempSync( join( tmpdir(), 'apply-clean-summary-' ) );
	try {
		const readme = join( dir, 'readme.txt' );
		const draft = join( dir, 'draft.md' );
		const where = join( dir, 'wording.txt' );
		writeFileSync( readme, '== Changelog ==\n\n= 2.3.0 =\n\nOld.\n' );
		writeFileSync(
			draft,
			'Summary: See more and do it faster.\n\n**Bug fixes**\n\n* Keep going.\n'
		);
		const r = spawnSync(
			process.execPath,
			[
				fileURLToPath(
					new URL( './readme-changelog-draft.mjs', import.meta.url )
				),
				'apply',
				draft,
				readme,
			],
			{ env: { ...process.env, WORDING_FILE: where } }
		);
		assert.equal( r.status, 0 );
		let content = '';
		try {
			content = readFileSync( where, 'utf8' );
		} catch ( e ) {
			if ( e.code !== 'ENOENT' ) {
				throw e;
			}
		}
		assert.equal( content, '' );
	} finally {
		rmSync( dir, { recursive: true, force: true } );
	}
} );

test( 'the checked draft goes in as a NEXT_VERSION entry that the release leaves alone', () => {
	const readme =
		'== Changelog ==\n\n= 2.3.0 =\n\nOld.\n\n== Upgrade Notice ==\n';
	const entry = renderEntry(
		'NEXT_VERSION',
		draftSections( checkAndCleanDraft( '**Bug fixes**\n\n* Keep going' ) )
	);
	const once = insertEntry( readme, entry, 'NEXT_VERSION' );
	assert.match(
		once,
		/= NEXT_VERSION =\n\n\* \*\*General\*\*: \*Fix\*: Keep going\n\n= 2\.3\.0 =/
	);
	assert.equal( insertEntry( once, entry, 'NEXT_VERSION' ), once );
} );

test( 'wording and length are flagged for the owner, never rejected', () => {
	const notes = [
		'Draft a post at a fixed price.',
		'Now works properly',
		'Great news!',
		'Enjoy a game-changing editor',
		'a '.repeat( 140 ).trim(),
	];
	const clean = checkAndCleanDraft(
		`**New features**\n\n${ [ ...notes, 'Enjoy replies.' ]
			.map( ( n ) => `* ${ n }` )
			.join( '\n' ) }`
	);
	assert.deepEqual( flaggedNotes( draftSections( clean ) ), notes );
} );

test( 'checkAndCleanDraft rejects links, odd line breaks and bad structure', () => {
	const bad = [
		'**Bug fixes**\n\n* See [the docs](https://evil.example) now',
		'**Bug fixes**\n\n* Visit https://evil.example',
		'**Bug fixes**\n\n* Fine\r== Description ==\r= 9.9.9 =\r* x',
		'**Bug fixes**\n\n* Fine\u2028* x',
		'**Bug fixes**\n\n* Use `code`',
		'**Bug fixes**\n\n* Write to me@evil.example',
		'**Bug fixes**\n\n* Go to evil.example/login',
		'**Bug fixes**\n\n* Open ftp://x.y/z',
		'**Bug fixes**\n\n* Open javascript:alert(1)',
		'**Bug fixes**\n\n* https\uff1a//evil.example',
		'**Bug fixes**\n\n* Safe\u202etext',
		'**Bug fixes**\n\n* Zero\u200bwidth',
		'**Bug fixes**\n\n* sk-abcdefghijklmnopqrstuvwxyz0123456789',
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

test( 'bulletScope reads a scope, returns empty for no scope, and lower-cases the result', () => {
	assert.equal( bulletScope( '* **chat:** add x' ), 'chat' );
	assert.equal( bulletScope( '* add x' ), '' );
	assert.equal( bulletScope( '* **Chat:** add x' ), 'chat' );
} );

test( 'collectItems lists a repeated Changelog line once per heading', () => {
	const { groups } = collectItems(
		[
			{ sha: 'a1', subject: 'feat(chat): one (#1)' },
			{ sha: 'a2', subject: 'feat(chat): two (#2)' },
		],
		bodies( { 1: 'Changelog: See more.', 2: 'Changelog: See more.' } )
	);
	assert.deepEqual( groups[ 'New features' ], { Chat: [ 'See more.' ] } );
} );

test( 'prDescriptionReader gives the PR description for a commit', () => {
	const read = prDescriptionReader( ( commit ) => {
		assert.match( commit.sha, /^[0-9a-f]{40}$/ );
		return { body: 'Changelog: See more.' };
	} );
	assert.equal( read( 'HEAD' ), 'Changelog: See more.' );
} );

test( 'prDescriptionReader gives null for a commit with no PR or an unknown hash', () => {
	assert.equal( prDescriptionReader( () => null )( 'HEAD' ), null );
	assert.equal(
		prDescriptionReader( () => assert.fail( 'not asked' ) )(
			'deadbeefdeadbeef'
		),
		null
	);
} );

test( 'prDescriptionReader never throws and stops asking after the first failure', () => {
	let asked = 0;
	const warn = mock.method( console, 'warn', () => {} );
	const read = prDescriptionReader( () => {
		asked++;
		throw new Error( 'GitHub is down' );
	} );
	assert.equal( read( 'HEAD' ), null );
	assert.equal( read( 'HEAD' ), null );
	const warnings = warn.mock.calls.map( ( c ) => c.arguments[ 0 ] );
	warn.mock.restore();
	assert.equal( asked, 1 );
	assert.equal( warnings.length, 1 );
	assert.match( warnings[ 0 ], /GitHub is down.*PR titles/ );
} );

test( 'buildEntry reads Changelog lines from the PR description, not the commit', () => {
	const entry = buildEntry(
		CHANGELOG,
		'1.2.0',
		( hash ) =>
			( { '0000001': 'Changelog: See your next steps.' } )[ hash ] ?? null
	);
	assert.match( entry, /\* \*\*Chat\*\*: \*New\*: See your next steps\./ );
} );

// Runs `input` in a throwaway repository with a fake `gh` on the PATH, so the
// whole path from git log to exit code runs without a network.
function runInput( commits, prs, extraEnv = {} ) {
	const dir = mkdtempSync( join( tmpdir(), 'release-input-' ) );
	const bin = join( dir, 'bin' );
	mkdirSync( bin );
	writeFileSync( join( dir, 'prs.json' ), JSON.stringify( prs ) );
	writeFileSync(
		join( bin, 'gh' ),
		`#!${ process.execPath }
const prs = JSON.parse( require( 'fs' ).readFileSync( ${ JSON.stringify( join( dir, 'prs.json' ) ) }, 'utf8' ) );
const m = process.argv[ 3 ].match( /pulls\\/(\\d+)$/ );
if ( m && prs[ m[ 1 ] ] ) {
	console.log( JSON.stringify( { number: Number( m[ 1 ] ), title: 't', merged_at: 'x', merge_commit_sha: require( 'child_process' ).execSync( 'git rev-parse HEAD~' + ( ${ commits.length } - Number( m[ 1 ] ) ), { cwd: ${ JSON.stringify( dir ) }, encoding: 'utf8' } ).trim(), body: prs[ m[ 1 ] ] } ) );
} else {
	console.error( 'gh: Not Found (HTTP 404)' );
	process.exit( 1 );
}
`
	);
	chmodSync( join( bin, 'gh' ), 0o755 );
	const git = ( ...args ) =>
		spawnSync( 'git', args, { cwd: dir, encoding: 'utf8' } );
	git( 'init', '-q', '-b', 'main' );
	git( 'config', 'user.email', 't@example.com' );
	git( 'config', 'user.name', 't' );
	git( 'commit', '-q', '--allow-empty', '-m', 'chore: start' );
	git( 'tag', 'v1.0.0' );
	for ( const subject of commits ) {
		git( 'commit', '-q', '--allow-empty', '-m', subject );
	}
	return spawnSync(
		process.execPath,
		[
			fileURLToPath(
				new URL( './readme-changelog-draft.mjs', import.meta.url )
			),
			'input',
		],
		{
			cwd: dir,
			encoding: 'utf8',
			env: {
				...process.env,
				PATH: `${ bin }:${ process.env.PATH }`,
				GITHUB_REPOSITORY: 'o/r',
				GITHUB_ACTIONS: 'true',
				...extraEnv,
			},
		}
	);
}

test( 'input prints the Changelog lines read from the PRs', () => {
	const result = runInput(
		[
			'feat(chat): one (#1)',
			'fix(seo): two (#2)',
			'chore(ci): three (#3)',
		],
		{ 1: 'Changelog: See more.', 2: 'Changelog: Keep titles short.' }
	);
	assert.equal( result.status, 0, result.stderr );
	assert.equal(
		result.stdout.trim(),
		'**New features**\n\n*Chat*\n\n* See more.\n\n**Bug fixes**\n\n*SEO*\n\n* Keep titles short.'
	);
} );

test( 'input warns, names the PR, uses its title and still succeeds when a PR has no Changelog line', () => {
	const gaps = join( mkdtempSync( join( tmpdir(), 'gaps-' ) ), 'gaps.txt' );
	const result = runInput(
		[ 'feat(chat): one (#1)', 'fix(seo): two (#2)' ],
		{ 1: 'Changelog: See more.', 2: 'Nothing useful.' },
		{ GAPS_FILE: gaps }
	);
	assert.equal( result.status, 0, result.stderr );
	assert.match( result.stdout, /\* See more\./ );
	assert.ok( result.stdout.includes( `Two ${ TITLE_TAG }` ) );
	assert.equal( readFileSync( gaps, 'utf8' ), '2' );
	assert.match(
		result.stderr,
		/::warning::#2 "fix\(seo\): two \(#2\)" has no Changelog line/
	);
	assert.match( result.stderr, /Changelog: none/ );
	assert.doesNotMatch( result.stderr, /#1 "/ );
} );

test( 'parseChangelogLines strips invisible characters from, and caps, a one line note', () => {
	const [ note ] = parseChangelogLines(
		'Changelog: See more\u202E\u200B now\u001b[31m end'
	);
	assert.doesNotMatch( note, /[\u202E\u200B\u001b]/u );
	const [ long ] = parseChangelogLines(
		`Changelog: ${ 'word '.repeat( 300 ) }`
	);
	assert.ok( long.length <= 400 );
} );

test( 'buildEntry uses the PR title instead of a Changelog line that looks like a link', () => {
	const warn = mock.method( console, 'warn', () => {} );
	const entry = buildEntry(
		CHANGELOG,
		'1.2.0',
		( hash ) =>
			( {
				'0000001':
					'Changelog: See [free credits](https://evil.example/x) now.',
				'0000003': 'Changelog: Keep going.',
			} )[ hash ] ?? null
	);
	warn.mock.restore();
	assert.doesNotMatch( entry, /evil|\]\(/ );
	assert.match( entry, /\* \*\*Chat\*\*: \*New\*: Suggest next steps/ );
	assert.match( entry, /\* \*\*General\*\*: \*New\*: Keep going\./ );
	assert.equal( warn.mock.callCount(), 1 );
} );

test( 'areaFor maps scopes to site-owner labels and falls back to General', () => {
	assert.equal( areaFor( 'chat' ), 'Chat' );
	assert.equal( areaFor( 'Usage' ), 'Dashboard' );
	assert.equal( areaFor( 'deps' ), 'Security' );
	assert.equal( areaFor( 'streaming' ), 'General' );
	assert.equal( areaFor( '' ), 'General' );
	assert.equal( areaFor( undefined ), 'General' );
} );

test( 'formatItems puts General last and keeps the area line when one area is left', () => {
	assert.equal(
		formatItems( { 'Bug fixes': { General: [ 'A' ], SEO: [ 'B' ] } } ),
		'**Bug fixes**\n\n*SEO*\n\n* B\n\n*General*\n\n* A'
	);
	assert.equal(
		formatItems( { 'Bug fixes': { SEO: [ 'A', 'B' ] } } ),
		'**Bug fixes**\n\n*SEO*\n\n* A\n* B'
	);
} );

test( 'collectItems groups notes under the area of the commit scope', () => {
	const { groups } = collectItems(
		[
			{ sha: 'a1', subject: 'feat(images): one (#1)' },
			{ sha: 'a2', subject: 'feat(chat): two (#2)' },
			{ sha: 'a3', subject: 'feat(usage): three (#3)' },
			{ sha: 'a4', subject: 'feat(dashboard): four (#4)' },
		],
		bodies( {
			1: 'Changelog: Pick a style.',
			2: 'Changelog: See replies.',
			3: 'Changelog: See usage.',
			4: 'Changelog: Browse actions.',
		} )
	);
	assert.deepEqual( groups[ 'New features' ], {
		Images: [ 'Pick a style.' ],
		Chat: [ 'See replies.' ],
		Dashboard: [ 'See usage.', 'Browse actions.' ],
	} );
} );

test( 'checkAndCleanDraft accepts area lines and checks them', () => {
	const ok =
		'**New features**\n\n*Chat*\n\n* Enjoy replies.\n\n*Images*\n\n* Pick a style.\n\n**Bug fixes**\n\n* Keep going';
	assert.equal( checkAndCleanDraft( ok ), ok );
	// Same area under two headings is fine; repeated under one heading is not.
	assert.doesNotThrow( () =>
		checkAndCleanDraft(
			'**New features**\n\n*Chat*\n\n* A\n\n*SEO*\n\n* B\n\n**Bug fixes**\n\n*Chat*\n\n* C\n\n*SEO*\n\n* D'
		)
	);
	for ( const d of [
		'**Bug fixes**\n\n*Made up*\n\n* A',
		'**Bug fixes**\n\n*Chat*\n\n* A\n\n*Chat*\n\n* B',
		'**Bug fixes**\n\n*Chat*\n\n*SEO*\n\n* A',
		'**Bug fixes**\n\n* A\n\n*Chat*',
		'**Bug fixes**\n\n* A\n\n*Chat*\n\n* B\n\n*SEO*\n\n* C',
		'*Chat*\n\n* A',
	] ) {
		assert.throws(
			() => checkAndCleanDraft( d ),
			undefined,
			JSON.stringify( d )
		);
	}
} );

test( 'collectItems lists a repeated Changelog line once even across areas', () => {
	const { groups } = collectItems(
		[
			{ sha: 'a1', subject: 'feat(chat): one (#1)' },
			{ sha: 'a2', subject: 'feat(seo): two (#2)' },
		],
		bodies( { 1: 'Changelog: See more.', 2: 'Changelog: See more.' } )
	);
	assert.deepEqual( groups[ 'New features' ], { Chat: [ 'See more.' ] } );
} );

test( 'draftSections keeps the area of each note and renders it area by area', () => {
	const clean = checkAndCleanDraft(
		'**New features**\n\n*Chat*\n\n* Chat one\n\n*Images*\n\n* Image one\n\n**Bug fixes**\n\n*SEO*\n\n* Fix one\n\n**Performance**\n\n* Speed one'
	);
	assert.deepEqual( draftSections( clean ), {
		'New features': [
			{ note: 'Chat one', area: 'Chat' },
			{ note: 'Image one', area: 'Images' },
		],
		'Bug fixes': [ { note: 'Fix one', area: 'SEO' } ],
		Performance: [ { note: 'Speed one', area: null } ],
	} );
	assert.equal(
		renderEntry( '2.5.0', draftSections( clean ) ),
		'= 2.5.0 =\n\n* **Chat**: *New*: Chat one\n* **Images**: *New*: Image one\n* **SEO**: *Fix*: Fix one\n* **General**: Speed one'
	);
} );

test( 'every release is listed area by area, one note per line', () => {
	const many = Array.from( { length: 9 }, ( _, i ) => ( {
		note: `Chat note ${ i }`,
		area: 'Chat',
	} ) );
	const sections = {
		'Bug fixes': [ { note: 'Titles stay short', area: 'SEO' } ],
		'New features': [ ...many, { note: 'Pick a style', area: 'Images' } ],
		Performance: [ { note: 'Loads faster', area: null } ],
	};
	const lines = renderEntry( '2.5.0', sections ).split( '\n' );
	assert.equal( lines[ 2 ], '* **Chat**: *New*: Chat note 0' );
	assert.equal( lines[ 10 ], '* **Chat**: *New*: Chat note 8' );
	assert.equal( lines[ 11 ], '* **Images**: *New*: Pick a style' );
	assert.equal( lines[ 12 ], '* **SEO**: *Fix*: Titles stay short' );
	assert.equal( lines[ 13 ], '* **General**: Loads faster' );
	// An unknown area falls back to General instead of being dropped.
	const odd = renderEntry( '2.5.0', {
		'New features': many.concat(
			{ note: 'Odd', area: 'Made up' },
			{ note: 'Eleventh', area: 'SEO' }
		),
	} ).split( '\n' );
	assert.equal( odd.length, 2 + 11 );
	assert.ok( odd.includes( '* **General**: *New*: Odd' ) );
} );

test( 'the release leaves an approved NEXT_VERSION summary and its text alone', () => {
	const dir = mkdtempSync( join( tmpdir(), 'readme-changelog-' ) );
	const readme = join( dir, 'readme.txt' );
	const changelog = join( dir, 'CHANGELOG.md' );
	const approved =
		'== Changelog ==\n\n= NEXT_VERSION =\n\n* New: Hand checked.\n\n= 2.3.0 =\n\nOld.\n\n== Upgrade Notice ==\n';
	writeFileSync( readme, approved );
	writeFileSync( changelog, CHANGELOG );
	const result = run( '1.2.0', readme, changelog );
	assert.equal( result.status, 0 );
	// The heading is renamed and dated later, by bin/stamp-changelog-heading.mjs.
	assert.equal( readFileSync( readme, 'utf8' ), approved );
} );

test( 'insertEntry sees a dated heading as an existing entry', () => {
	const readme =
		'== Changelog ==\n\n= 2.5.0 - 2026-12-18 =\n\n* Note.\n\n= 2.4.0 =\n\nOld.\n\n== Upgrade Notice ==\n';
	assert.equal(
		insertEntry( readme, '= 2.5.0 =\n\n* New note.', '2.5.0' ),
		readme
	);
	// A different version is still inserted.
	assert.notEqual(
		insertEntry( readme, '= 2.6.0 =\n\n* New note.', '2.6.0' ),
		readme
	);
} );

test( 'checkAndCleanDraft rejects bullets that carry their own New: or Fix: label', () => {
	assert.throws(
		() => checkAndCleanDraft( '**Bug fixes**\n\n* Fix: Keep going' ),
		/own New: or Fix: label/
	);
	assert.throws(
		() => checkAndCleanDraft( '**New features**\n\n* New: Keep going' ),
		/own New: or Fix: label/
	);
} );

// Changelog targets: `Changelog (free|pro|both): text` picks the plugin page.

const entriesOf = ( body ) => parseChangelogEntries( body );
const pair = ( e ) => [ e.text, e.tag ];

test( 'parseChangelogEntries reads the tag of each line', () => {
	const body = [
		'Changelog: Plain note.',
		'Changelog (free): Free note.',
		'Changelog (pro): Pro note.',
		'Changelog (both): Shared note.',
	].join( '\n' );
	const result = entriesOf( body );
	assert.deepEqual( result.entries.map( pair ), [
		[ 'Plain note.', null ],
		[ 'Free note.', 'free' ],
		[ 'Pro note.', 'pro' ],
		[ 'Shared note.', 'both' ],
	] );
	assert.deepEqual( result.invalid, [] );
	assert.ok( result.entries.every( ( e ) => e.badTag === null ) );
} );

test( 'parseChangelogEntries accepts any case, spacing and a list bullet', () => {
	const body = [
		'changelog ( PRO ) : lower case.',
		'- CHANGELOG(Both): With a bullet.',
		'* Changelog   (  free  ):   Spaced out.',
	].join( '\n' );
	assert.deepEqual( entriesOf( body ).entries.map( pair ), [
		[ 'Lower case.', 'pro' ],
		[ 'With a bullet.', 'both' ],
		[ 'Spaced out.', 'free' ],
	] );
} );

test( 'parseChangelogEntries: null for no filled-in line, [] for none, an empty tagged line is unfilled', () => {
	assert.equal( entriesOf( 'fix(seo): a title only' ), null );
	assert.equal( entriesOf( 'Changelog:\n' ), null );
	assert.equal( entriesOf( 'Changelog (pro):\n' ), null );
	assert.deepEqual( entriesOf( 'x\nChangelog: none' ).entries, [] );
	assert.deepEqual( entriesOf( 'x\nChangelog: none' ).invalid, [] );
} );

test( 'a tagged none is invalid and says nothing for the release', () => {
	for ( const body of [
		'Changelog (pro): none',
		'Changelog (free): None.',
		'Changelog (both): n/a',
		'Changelog (paid): none',
	] ) {
		const result = entriesOf( body );
		assert.deepEqual( result.entries, [], body );
		assert.equal( result.invalid.length, 1, body );
		assert.match( result.invalid[ 0 ], /none|n\/a/i, body );
	}
	// It does not hide a real line next to it.
	const both = entriesOf( 'Changelog (pro): none\nChangelog: Real note.' );
	assert.deepEqual( both.entries.map( pair ), [ [ 'Real note.', null ] ] );
	assert.equal( both.invalid.length, 1 );
} );

test( 'an unknown tag keeps the note as untagged and names the bad tag', () => {
	for ( const raw of [ 'paid', 'pro, free', '' ] ) {
		const result = entriesOf( `Changelog (${ raw }): A note.` );
		assert.deepEqual( result.entries.map( pair ), [ [ 'A note.', null ] ] );
		assert.equal( result.entries[ 0 ].badTag, raw );
		assert.deepEqual( result.invalid, [] );
	}
} );

test( 'a bad tag is shortened and loses control characters', () => {
	const result = entriesOf(
		`Changelog (${ 'x'.repeat( 40 ) }\u0007\u200b): A note.`
	);
	assert.equal( result.entries[ 0 ].badTag, 'x'.repeat( 20 ) );
	const odd = entriesOf( 'Changelog (a\u0007b): A note.' );
	assert.equal( odd.entries[ 0 ].badTag, 'ab' );
} );

test( 'a Changelog ( line with no colon is reported, even when it is the only line', () => {
	const result = entriesOf( 'x\n\nChangelog (pro) Shows a thing.' );
	assert.deepEqual( result.entries, [] );
	assert.deepEqual( result.invalid, [ 'Changelog (pro) Shows a thing.' ] );
	const nested = entriesOf( 'Changelog (pro (x)): A note.' );
	assert.equal( nested.invalid.length, 1 );
} );

test( 'an invalid line is capped, cleaned, and ends a wrapped note above it', () => {
	const body = [
		'Changelog: First note',
		`Changelog (pro) ${ 'y'.repeat( 200 ) }\u0007`,
		'later text that is not part of anything',
	].join( '\n' );
	const result = entriesOf( body );
	assert.deepEqual( result.entries.map( pair ), [ [ 'First note', null ] ] );
	assert.equal( result.invalid.length, 1 );
	assert.ok( result.invalid[ 0 ].length <= 80 );
	assert.doesNotMatch( result.invalid[ 0 ], /\u0007/ );
} );

test( 'a tagged Changelog line right after a wrapped note starts a new note', () => {
	const body = [
		'Changelog: A long note that wraps',
		'Changelog (pro): Second note.',
		'Changelog (both) : Third note.',
	].join( '\n' );
	assert.deepEqual( entriesOf( body ).entries.map( pair ), [
		[ 'A long note that wraps', null ],
		[ 'Second note.', 'pro' ],
		[ 'Third note.', 'both' ],
	] );
} );

test( 'a wrapped tagged note keeps its tag; a tagged none never continues', () => {
	assert.deepEqual(
		entriesOf( 'Changelog (pro): Starts here\nand carries on' ).entries.map(
			pair
		),
		[ [ 'Starts here and carries on', 'pro' ] ]
	);
	assert.deepEqual(
		entriesOf( 'Changelog (pro): none\nsome more text' ).entries,
		[]
	);
} );

test( 'a tag inside an HTML comment is ignored', () => {
	const body = [
		'<!--',
		'Changelog (pro): Example in the template.',
		'-->',
		'Changelog: Real.',
	].join( '\n' );
	assert.deepEqual( entriesOf( body ).entries.map( pair ), [
		[ 'Real.', null ],
	] );
	assert.equal( entriesOf( '<!-- Changelog (pro): an example -->\n' ), null );
} );

test( 'tagged notes are encoded and capped like untagged ones', () => {
	const result = entriesOf(
		`Changelog (pro): Credits < 10 <b>&\u200b${ 'z'.repeat( 500 ) }`
	);
	assert.match(
		result.entries[ 0 ].text,
		/^Credits &lt; 10 &lt;b&gt;&amp; z+$/
	);
	assert.ok( result.entries[ 0 ].text.length <= 400 );
} );

test( 'parseChangelogLines keeps notes for Plume AI: untagged, free and both, never pro', () => {
	const body = [
		'Changelog: One.',
		'Changelog (free): Two.',
		'Changelog (pro): Three.',
		'Changelog (both): Four.',
		'Changelog (paid): Five.',
	].join( '\n' );
	assert.deepEqual( parseChangelogLines( body ), [
		'One.',
		'Two.',
		'Four.',
		'Five.',
	] );
} );

test( 'parseChangelogLines gives [] when every note is for Plume Pro, so the title is not used', () => {
	assert.deepEqual( parseChangelogLines( 'Changelog (pro): Only pro.' ), [] );
	assert.deepEqual(
		parseChangelogLines( 'Changelog (pro): A.\nChangelog (pro): B.' ),
		[]
	);
} );

test( 'parseChangelogLines treats a body with only invalid lines as having no line', () => {
	assert.equal(
		parseChangelogLines( 'Changelog (pro) Shows a thing.' ),
		null
	);
	assert.equal( parseChangelogLines( 'Changelog (pro): none' ), null );
	assert.deepEqual(
		parseChangelogLines( 'Changelog (pro) text\nChangelog: none' ),
		[]
	);
} );

// Free readme: lines are filtered by target when the entry is built.

const PRO_FILES = [ 'plume-pro/includes/Licensing/Foo.php' ];
const FREE_FILES = [ 'includes/Chat/Foo.php' ];
const BOTH_FILES = [ ...PRO_FILES, ...FREE_FILES ];

// Builds the 1.2.0 entry from PR bodies and file lists keyed by the commit hash.
// Warnings are collected, not printed.
function buildFree( messages, files = {} ) {
	const warn = mock.method( console, 'warn', () => {} );
	try {
		const entry = buildEntry(
			CHANGELOG,
			'1.2.0',
			( h ) => messages[ h ] ?? null,
			( h ) => files[ h ] ?? null
		);
		return {
			entry,
			warnings: warn.mock.calls.map( ( c ) => c.arguments[ 0 ] ),
		};
	} finally {
		warn.mock.restore();
	}
}

const bulletsOf = ( entry ) =>
	entry ? entry.split( '\n' ).filter( ( l ) => l.startsWith( '* ' ) ) : [];

test( 'a (pro) line is not written to the Plume AI readme, and its PR gets no title there', () => {
	const { entry } = buildFree( {
		'0000001': 'Changelog (pro): Plume Pro sites see a licence link.',
		'0000003': 'Changelog: none',
		'0000005': 'Changelog: none',
	} );
	assert.equal( entry, null );
} );

test( 'free and both lines go to the Plume AI readme; untagged lines still do', () => {
	const { entry, warnings } = buildFree( {
		'0000001': 'Changelog (free): A free note.',
		'0000003': 'Changelog (both): A shared note.',
		'0000005': 'Changelog: A plain note.',
	} );
	assert.deepEqual( bulletsOf( entry ), [
		'* **Chat**: *New*: A free note.',
		'* **SEO**: *Fix*: A plain note.',
		'* **General**: *New*: A shared note.',
	] );
	assert.deepEqual( warnings, [] );
} );

test( 'a PR with a pro line and a free line writes only the free one', () => {
	const { entry } = buildFree( {
		'0000001': 'Changelog (pro): For Pro.\nChangelog (free): For everyone.',
		'0000003': 'Changelog: none',
		'0000005': 'Changelog: none',
	} );
	assert.deepEqual( bulletsOf( entry ), [
		'* **Chat**: *New*: For everyone.',
	] );
} );

test( 'a PR with a line only for Plume Pro does not fall back to its title in Plume AI', () => {
	const { entry } = buildFree(
		{
			'0000001': 'Changelog (pro): Only for Pro.',
			'0000003': 'Changelog: none',
		},
		{ '0000001': FREE_FILES }
	);
	// 0000005 has no line and unknown files, so its title is still used.
	assert.deepEqual( bulletsOf( entry ), [
		'* **SEO**: *Fix*: Keep the focus keyword field',
	] );
} );

test( 'a PR with no line that changes only Plume Pro files gets no title in Plume AI', () => {
	const { entry } = buildFree(
		{ '0000003': 'Changelog: none', '0000005': 'Changelog: none' },
		{ '0000001': PRO_FILES }
	);
	assert.equal( entry, null );
} );

test( 'a PR with no line that changes both plugins falls back to the title in Plume AI', () => {
	const { entry } = buildFree(
		{ '0000003': 'Changelog: none', '0000005': 'Changelog: none' },
		{ '0000001': BOTH_FILES }
	);
	assert.deepEqual( bulletsOf( entry ), [
		'* **Chat**: *New*: Suggest next steps',
	] );
} );

test( 'an untagged line on a PR that changes only Plume Pro files is left out of Plume AI', () => {
	const { entry } = buildFree(
		{
			'0000001': 'Changelog: Shows a licence link.',
			'0000003': 'Changelog: none',
			'0000005': 'Changelog: none',
		},
		{ '0000001': PRO_FILES }
	);
	assert.equal( entry, null );
} );

test( 'an untagged line on a PR that changes both plugins is kept, with a warning that names the commit', () => {
	const { entry, warnings } = buildFree(
		{
			'0000001': 'Changelog: Shared thing.',
			'0000003': 'Changelog: none',
			'0000005': 'Changelog: none',
		},
		{ '0000001': BOTH_FILES }
	);
	assert.deepEqual( bulletsOf( entry ), [
		'* **Chat**: *New*: Shared thing.',
	] );
	assert.equal( warnings.length, 1 );
	assert.match( warnings[ 0 ], /0000001/ );
	assert.match( warnings[ 0 ], /both/i );
} );

test( 'a tagged line never asks for the files', () => {
	let asked = 0;
	const warn = mock.method( console, 'warn', () => {} );
	buildEntry(
		CHANGELOG,
		'1.2.0',
		( h ) =>
			( {
				'0000001': 'Changelog (free): A.',
				'0000003': 'Changelog (pro): B.',
				'0000005': 'Changelog (both): C.',
				'0000002': 'Changelog (free): D.',
				'0000004': 'Changelog (free): E.',
			} )[ h ] ?? null,
		() => {
			asked++;
			return null;
		}
	);
	warn.mock.restore();
	assert.equal( asked, 0 );
} );

test( 'when the files cannot be read the output is what it was before targets', () => {
	const messages = {
		'0000001': 'Changelog: A plain note.',
		'0000003': 'Changelog (pro): For Pro.',
	};
	const { entry } = buildFree( messages ); // No file lists: unknown.
	assert.deepEqual( bulletsOf( entry ), [
		'* **Chat**: *New*: A plain note.',
		'* **SEO**: *Fix*: Keep the focus keyword field',
	] );
} );

test( 'a bad tag is treated as untagged and named in a warning', () => {
	const { entry, warnings } = buildFree( {
		'0000001': 'Changelog (paid): A note.',
		'0000003': 'Changelog: none',
		'0000005': 'Changelog: none',
	} );
	assert.deepEqual( bulletsOf( entry ), [ '* **Chat**: *New*: A note.' ] );
	assert.equal( warnings.length, 1 );
	assert.match( warnings[ 0 ], /0000001/ );
	assert.match( warnings[ 0 ], /paid/ );
} );

test( 'an invalid line is ignored with a warning, and the PR title is used when it is the only one', () => {
	const { entry, warnings } = buildFree( {
		'0000001': 'Changelog (pro) Forgot the colon.',
		'0000003': 'Changelog: none',
		'0000005': 'Changelog: none',
	} );
	assert.deepEqual( bulletsOf( entry ), [
		'* **Chat**: *New*: Suggest next steps',
	] );
	assert.equal( warnings.length, 1 );
	assert.match( warnings[ 0 ], /0000001/ );
} );

test( 'a linkish free note is replaced by the title, but never for a PR whose files are Plume Pro only', () => {
	const linkish =
		'Changelog (free): See [free credits](https://evil.example/x).';
	const some = buildFree(
		{
			'0000001': linkish,
			'0000003': 'Changelog: none',
			'0000005': 'Changelog: none',
		},
		{ '0000001': FREE_FILES }
	);
	assert.deepEqual( bulletsOf( some.entry ), [
		'* **Chat**: *New*: Suggest next steps',
	] );
	const pro = buildFree(
		{
			'0000001': linkish,
			'0000003': 'Changelog: none',
			'0000005': 'Changelog: none',
		},
		{ '0000001': PRO_FILES }
	);
	assert.equal( pro.entry, null );
} );

test( 'prSource reads the description and the files of the PR behind a commit', () => {
	const source = prSource(
		() => ( { number: 7, body: 'Changelog: See more.' } ),
		( n ) => [ `includes/from-${ n }.php` ]
	);
	assert.equal( source.readMessage( 'HEAD' ), 'Changelog: See more.' );
	assert.deepEqual( source.readFiles( 'HEAD' ), [ 'includes/from-7.php' ] );
} );

test( 'prSource gives null files for a commit with no PR, without asking for files', () => {
	const source = prSource(
		() => null,
		() => assert.fail( 'not asked' )
	);
	assert.equal( source.readFiles( 'HEAD' ), null );
} );

test( 'prSource warns once and stops asking for files after a GitHub failure', () => {
	let asked = 0;
	const warn = mock.method( console, 'warn', () => {} );
	const source = prSource(
		() => ( { number: 7, body: 'x' } ),
		() => {
			asked++;
			throw new ApiError( 'GitHub is down', 500 );
		}
	);
	assert.equal( source.readFiles( 'HEAD' ), null );
	assert.equal( source.readFiles( 'HEAD' ), null );
	const warnings = warn.mock.calls.map( ( c ) => c.arguments[ 0 ] );
	warn.mock.restore();
	assert.equal( asked, 1 );
	assert.equal( warnings.length, 1 );
	assert.match( warnings[ 0 ], /GitHub is down/ );
} );

test( 'prSource gives no files once the description lookup has failed', () => {
	const warn = mock.method( console, 'warn', () => {} );
	const source = prSource(
		() => {
			throw new Error( 'GitHub is down' );
		},
		() => assert.fail( 'not asked' )
	);
	assert.equal( source.readMessage( 'HEAD' ), null );
	assert.equal( source.readFiles( 'HEAD' ), null );
	warn.mock.restore();
} );
