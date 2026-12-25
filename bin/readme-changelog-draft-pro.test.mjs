import { mock, test } from 'node:test';
import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import {
	chmodSync,
	mkdirSync,
	mkdtempSync,
	readFileSync,
	writeFileSync,
} from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { routeNotes } from './readme-changelog.mjs';
import {
	checkAndCleanDraft,
	collectItems,
	formatItems,
	listCommits,
	report,
	TITLE_TAG,
} from './readme-changelog-draft.mjs';

const PRO_FILES = [ 'plume-pro/includes/Licensing/Freemius.php' ];
const FREE_FILES = [ 'includes/Chat/Handler.php' ];
const BOTH_FILES = [ ...PRO_FILES, ...FREE_FILES ];

// Commits and PRs for the in-process tests. The commit hash is the PR number.
const commit = ( n, subject ) => ( { sha: String( n ), subject } );

/**
 * Runs collectItems() over PRs described as `{ body, files }`, keyed by number.
 *
 * @param {string} side    free or pro.
 * @param {Array}  commits Commits, see commit().
 * @param {Object} prs     PR number to `{ body, files }`.
 * @return {Object} The result of collectItems(), with the warnings and the PR numbers whose files were asked for.
 */
function collect( side, commits, prs ) {
	const warnings = [];
	const asked = [];
	const result = collectItems(
		commits,
		( { sha } ) => {
			const pr = prs[ sha ];
			return pr
				? { number: Number( sha ), title: 't', body: pr.body }
				: null;
		},
		{
			side,
			filesOf: ( n ) => {
				asked.push( n );
				return prs[ n ]?.files ?? null;
			},
			warn: ( m ) => warnings.push( m ),
		}
	);
	return { ...result, warnings, asked };
}

const flat = ( groups ) =>
	Object.fromEntries(
		Object.entries( groups ).map( ( [ h, byArea ] ) => [
			h,
			Object.values( byArea ).flat(),
		] )
	);

test( 'Plume AI side: a (pro) line is left out, and its PR is not reported or given a title', () => {
	const r = collect(
		'free',
		[
			commit( 1, 'feat(chat): one (#1)' ),
			commit( 2, 'feat(chat): two (#2)' ),
			commit( 3, 'fix(chat): three (#3)' ),
		],
		{
			1: { body: 'Changelog (pro): For Pro only.' },
			2: { body: 'Changelog (both): For everyone.' },
			3: { body: 'Changelog (free): A free fix.' },
		}
	);
	assert.deepEqual( flat( r.groups ), {
		'New features': [ 'For everyone.' ],
		'Bug fixes': [ 'A free fix.' ],
	} );
	assert.deepEqual( r.missing, [] );
	assert.deepEqual( r.asked, [], 'a tagged line never asks for the files' );
} );

test( 'Plume AI side: the Plan line routes untagged lines and titles', () => {
	const r = collect(
		'free',
		[
			commit( 1, 'feat(chat): free plan (#1)' ),
			commit( 2, 'feat(chat): pro plan (#2)' ),
			commit( 3, 'feat(chat): both plan (#3)' ),
			commit( 4, 'feat(chat): internal plan (#4)' ),
			commit( 5, 'feat(chat): pro plan no line (#5)' ),
			commit( 6, 'feat(chat): free plan no line (#6)' ),
			commit( 7, 'fix(chat): internal plan no line (#7)' ),
		],
		{
			1: { body: 'Changelog: Line one.\nPlan: free' },
			2: { body: 'Changelog: Line two.\nPlan: pro' },
			3: { body: 'Changelog: Line three.\nPlan: both' },
			4: { body: 'Changelog: Line four.\nPlan: internal' },
			5: { body: 'No line.\nPlan: pro' },
			6: { body: 'No line.\nPlan: free' },
			7: { body: 'No line.\nPlan: internal' },
		}
	);
	assert.deepEqual( flat( r.groups ), {
		'New features': [
			'Line one.',
			'Line three.',
			`Free plan no line ${ TITLE_TAG }`,
		],
	} );
	assert.deepEqual( r.missing, [
		{ number: 6, subject: 'feat(chat): free plan no line (#6)' },
	] );
	assert.deepEqual( r.asked, [], 'a Plan line means no file lookups' );
} );

test( 'Plume AI side: with no Plan the files decide, and a PR for Plume Pro only is not reported missing', () => {
	const r = collect(
		'free',
		[
			commit( 1, 'feat(chat): pro files untagged (#1)' ),
			commit( 2, 'feat(chat): free files untagged (#2)' ),
			commit( 3, 'feat(chat): both files untagged (#3)' ),
			commit( 4, 'feat(chat): pro files no line (#4)' ),
			commit( 5, 'feat(chat): both files no line (#5)' ),
			commit( 6, 'feat(chat): unknown files (#6)' ),
		],
		{
			1: { body: 'Changelog: Line one.', files: PRO_FILES },
			2: { body: 'Changelog: Line two.', files: FREE_FILES },
			3: { body: 'Changelog: Line three.', files: BOTH_FILES },
			4: { body: 'No line.', files: PRO_FILES },
			5: { body: 'No line.', files: BOTH_FILES },
			6: { body: 'Changelog: Line six.' },
		}
	);
	assert.deepEqual( flat( r.groups ), {
		'New features': [
			'Line two.',
			'Line three.',
			`Both files no line ${ TITLE_TAG }`,
			'Line six.',
		],
	} );
	assert.deepEqual(
		r.missing.map( ( m ) => m.number ),
		[ 5 ]
	);
	assert.deepEqual( r.ambiguous, [
		{ number: 3, subject: 'feat(chat): both files untagged (#3)' },
	] );
	assert.ok(
		r.warnings.some( ( w ) =>
			/^#3 .*both Plume AI and Plume Pro/.test( w )
		)
	);
} );

test( 'Plan: internal publishes nowhere, on either side', () => {
	const prs = {
		1: { body: 'Changelog: A note.\nPlan: internal' },
		2: { body: 'No line.\nPlan: internal' },
	};
	const commits = [
		commit( 1, 'feat(chat): one (#1)' ),
		commit( 2, 'fix(pro): two (#2)' ),
	];
	for ( const side of [ 'free', 'pro' ] ) {
		const r = collect( side, commits, prs );
		assert.deepEqual( r.groups, {}, side );
		assert.deepEqual( r.missing, [], side );
	}
	// The same notes without the Plan do publish, so the Plan is what stopped them.
	assert.notDeepEqual(
		collect( 'free', commits, {
			1: { body: 'Changelog: A note.' },
			2: prs[ 2 ],
		} ).groups,
		{}
	);
} );

test( 'Plume Pro side: the heading follows the commit type, and any type may carry a line', () => {
	const r = collect(
		'pro',
		[
			commit( 1, 'feat(pro): a feature (#1)' ),
			commit( 2, 'fix(pro): a fix (#2)' ),
			commit( 3, 'perf(pro): a speed up (#3)' ),
			commit( 4, 'chore(pro): a chore (#4)' ),
			commit( 5, 'docs(pro): a doc (#5)' ),
			commit( 6, 'Merge branch main' ),
		],
		{
			1: { body: 'Changelog (pro): Feature note.' },
			2: { body: 'Changelog (pro): Fix note.' },
			3: { body: 'Changelog (both): Speed note.' },
			4: { body: 'Changelog (pro): Chore note.' },
			5: { body: 'Changelog: Doc note.\nPlan: pro' },
			6: { body: 'Changelog (pro): Merge note.' },
		}
	);
	assert.deepEqual( r.groups, {
		'New features': {
			General: [
				'Feature note.',
				'Chore note.',
				'Doc note.',
				'Merge note.',
			],
		},
		'Bug fixes': { General: [ 'Fix note.' ] },
		Performance: { General: [ 'Speed note.' ] },
	} );
	assert.deepEqual( r.missing, [] );
} );

test( 'Plume Pro side: a line for Plume AI only, or none, is left out', () => {
	const r = collect(
		'pro',
		[
			commit( 1, 'feat(chat): free only (#1)' ),
			commit( 2, 'feat(chat): none (#2)' ),
			commit( 3, 'feat(chat): untagged on free files (#3)' ),
			commit( 4, 'feat(chat): untagged on both files (#4)' ),
			commit( 5, 'chore(pro): untagged on pro files (#5)' ),
		],
		{
			1: { body: 'Changelog (free): For everyone.' },
			2: { body: 'Changelog: none' },
			3: { body: 'Changelog: Free note.', files: FREE_FILES },
			4: { body: 'Changelog: Both note.', files: BOTH_FILES },
			5: { body: 'Changelog: Pro files note.', files: PRO_FILES },
		}
	);
	assert.deepEqual( flat( r.groups ), {
		'New features': [ 'Pro files note.' ],
	} );
} );

test( 'Plume Pro side: a PR with no line gets a tagged title only when it is a releasing type for Plume Pro', () => {
	const r = collect(
		'pro',
		[
			commit( 1, 'feat(chat): plan pro (#1)' ),
			commit( 2, 'fix(pro): pro files (#2)' ),
			commit( 3, 'chore(pro): chore with pro plan (#3)' ),
			commit( 4, 'docs(pro): doc with pro files (#4)' ),
			commit( 5, 'feat(chat): free files (#5)' ),
			commit( 6, 'feat(ci): internal scope plan pro (#6)' ),
			commit( 7, 'perf(chat): plan both (#7)' ),
		],
		{
			1: { body: 'Plan: pro' },
			2: { body: 'No line.', files: PRO_FILES },
			3: { body: 'Plan: pro' },
			4: { body: 'No line.', files: PRO_FILES },
			5: { body: 'No line.', files: FREE_FILES },
			6: { body: 'Plan: pro' },
			7: { body: 'Plan: both' },
		}
	);
	assert.deepEqual( r.groups, {
		'New features': { General: [ `Plan pro ${ TITLE_TAG }` ] },
		'Bug fixes': { General: [ `Pro files ${ TITLE_TAG }` ] },
		Performance: { General: [ `Plan both ${ TITLE_TAG }` ] },
	} );
	assert.deepEqual(
		r.missing.map( ( m ) => m.number ),
		[ 1, 2, 7 ]
	);
} );

test( 'Plume Pro side: unmapped is reported only for releasing types, and a PR read twice is listed once', () => {
	const lookups = [];
	const r = collectItems(
		[
			commit( 1, 'feat(pro): one (#1)' ),
			commit( 2, 'feat(pro): one again (#1)' ),
			commit( 3, 'fix(pro): pushed to main' ),
			commit( 4, 'chore(pro): pushed to main' ),
			commit( 5, 'chore(release): 2.4.0 [skip ci]' ),
		],
		( c ) => {
			lookups.push( c.sha );
			return [ '3', '4', '5' ].includes( c.sha )
				? null
				: { number: 1, title: 't', body: 'Changelog (pro): One note.' };
		},
		{ side: 'pro' }
	);
	assert.deepEqual( r.groups, {
		'New features': { General: [ 'One note.' ] },
	} );
	assert.deepEqual( r.unmapped, [
		{ sha: '3', subject: 'fix(pro): pushed to main' },
	] );
	assert.deepEqual(
		lookups,
		[ '1', '2', '3', '4' ],
		'the release commit is not looked up'
	);
} );

test( 'a link-like note never reaches the input: the title, tagged for rewording, takes its place', () => {
	const prs = {
		1: {
			body: 'Changelog (both): See [free credits](https://evil.example/x).',
		},
		2: { body: 'Changelog (both): Visit evil.example now.' },
	};
	const commits = [
		commit( 1, 'feat(chat): show credits (#1)' ),
		commit( 2, 'fix(chat): keep going (#2)' ),
	];
	for ( const side of [ 'free', 'pro' ] ) {
		const r = collect( side, commits, prs );
		assert.deepEqual(
			flat( r.groups ),
			{
				'New features': [ `Show credits ${ TITLE_TAG }` ],
				'Bug fixes': [ `Keep going ${ TITLE_TAG }` ],
			},
			side
		);
		assert.doesNotMatch( JSON.stringify( r.groups ), /evil|\]\(/, side );
		assert.equal(
			r.warnings.filter( ( w ) => /looks like a link/.test( w ) ).length,
			2,
			side
		);
		// A PR with a line is not a gap, so the review PR does not name it.
		assert.deepEqual( r.missing, [], side );
	}
} );

test( 'a link-like note is dropped when the PR has no title to give, and a title that is link-like is not used', () => {
	const pro = collect(
		'pro',
		[
			// A chore has no title note on the Plume Pro page.
			commit( 1, 'chore(pro): tidy (#1)' ),
			// An internal scope has none either.
			commit( 2, 'feat(ci): wire things (#2)' ),
			// The title itself looks like an address.
			commit( 3, 'feat(pro): add Handler.php support (#3)' ),
		],
		{
			1: { body: 'Changelog (pro): See [x](https://evil.example/x).' },
			2: { body: 'Changelog (pro): Visit evil.example now.' },
			3: { body: 'Changelog (pro): Visit evil.example now.' },
		}
	);
	assert.deepEqual( pro.groups, {} );
	assert.equal( pro.warnings.length, 3 );
	assert.ok(
		pro.warnings.every( ( w ) => /it is left out/.test( w ) ),
		pro.warnings.join( '|' )
	);
	// Plume AI keeps the title off a PR whose files are only Plume Pro's.
	const free = collect( 'free', [ commit( 1, 'feat(chat): one (#1)' ) ], {
		1: {
			body: 'Changelog (free): See [x](https://evil.example/x).',
			files: PRO_FILES,
		},
	} );
	assert.deepEqual( free.groups, {} );
} );

test( 'Plume AI side with no options reads like it always did', () => {
	const r = collectItems(
		[
			commit( 1, 'feat(chat): one (#1)' ),
			commit( 2, 'chore(pro): two (#2)' ),
		],
		( { sha } ) => ( {
			number: Number( sha ),
			title: 't',
			body: 'Changelog: See more.',
		} )
	);
	assert.deepEqual( r.groups, { 'New features': { Chat: [ 'See more.' ] } } );
} );

test( 'formatItems flat lists plain bullets with no area lines', () => {
	const groups = {
		'Bug fixes': { General: [ 'B' ] },
		'New features': { General: [ 'A', 'A2' ], Chat: [ 'C' ] },
	};
	// Notes keep the order the areas have elsewhere, so the list does not depend on how it was built.
	assert.equal(
		formatItems( groups, { flat: true } ),
		'**New features**\n\n* C\n* A\n* A2\n\n**Bug fixes**\n\n* B'
	);
	assert.equal(
		formatItems( { Performance: { General: [ 'P' ] } }, { flat: true } ),
		'**Performance**\n\n* P'
	);
	assert.equal( formatItems( {}, { flat: true } ), '' );
	// Not flat: the area lines stay.
	assert.match( formatItems( groups ), /\*Chat\*/ );
} );

test( 'checkAndCleanDraft with areas off rejects an area line and keeps every other rule', () => {
	const flatDraft =
		'**New features**\n\n* Enjoy a licence link.\n\n**Bug fixes**\n\n* Keep going';
	assert.equal(
		checkAndCleanDraft( flatDraft, { areas: false } ),
		flatDraft
	);
	assert.throws(
		() =>
			checkAndCleanDraft(
				'**New features**\n\n*Chat*\n\n* Enjoy replies.',
				{
					areas: false,
				}
			),
		/no area lines/
	);
	// The same text is fine for the Plume AI draft.
	assert.doesNotThrow( () =>
		checkAndCleanDraft( '**New features**\n\n*Chat*\n\n* Enjoy replies.' )
	);
	// The wording rules are identical for both drafts.
	for ( const bad of [
		'**New features**\n\n* See [x](https://evil.example)',
		'**New features**\n\n* New: Do a thing',
	] ) {
		assert.throws( () => checkAndCleanDraft( bad ), undefined, bad );
		assert.throws(
			() => checkAndCleanDraft( bad, { areas: false } ),
			undefined,
			bad
		);
	}
} );

test( 'report prints plain text outside Actions and an annotation inside, without control characters', () => {
	const error = mock.method( console, 'error', () => {} );
	const before = process.env.GITHUB_ACTIONS;
	try {
		process.env.GITHUB_ACTIONS = 'true';
		report( 'warning', 'Hello\n::error::injected\u001b[31m' );
		delete process.env.GITHUB_ACTIONS;
		report( 'error', 'Plain' );
	} finally {
		if ( before !== undefined ) {
			process.env.GITHUB_ACTIONS = before;
		}
	}
	const lines = error.mock.calls.map( ( c ) => c.arguments[ 0 ] );
	error.mock.restore();
	assert.equal( lines[ 0 ], '::warning::Hello ::error::injected [31m' );
	assert.equal( lines[ 1 ], 'Plain' );
} );

// A throwaway repository with a fake `gh` that answers pulls/<n> and pulls/<n>/files.
function setUpRepo( commits, prs, files = {} ) {
	const dir = mkdtempSync( join( tmpdir(), 'release-pro-' ) );
	const bin = join( dir, 'bin' );
	mkdirSync( bin );
	writeFileSync( join( dir, 'prs.json' ), JSON.stringify( { prs, files } ) );
	writeFileSync(
		join( bin, 'gh' ),
		`#!${ process.execPath }
const { prs, files } = JSON.parse( require( 'fs' ).readFileSync( ${ JSON.stringify( join( dir, 'prs.json' ) ) }, 'utf8' ) );
const path = process.argv[ 3 ];
const list = path.match( /pulls\\/(\\d+)\\/files\\?/ );
const one = path.match( /pulls\\/(\\d+)$/ );
if ( list && files[ list[ 1 ] ] ) {
	console.log( JSON.stringify( files[ list[ 1 ] ].map( ( filename ) => ( { filename } ) ) ) );
} else if ( one && prs[ one[ 1 ] ] !== undefined ) {
	console.log( JSON.stringify( { number: Number( one[ 1 ] ), title: 't', merged_at: 'x', merge_commit_sha: require( 'child_process' ).execSync( 'git rev-parse HEAD~' + ( ${ commits.length } - Number( one[ 1 ] ) ), { cwd: ${ JSON.stringify( dir ) }, encoding: 'utf8' } ).trim(), body: prs[ one[ 1 ] ] } ) );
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
	return { dir, bin };
}

const DRAFT_SCRIPT = fileURLToPath(
	new URL( './readme-changelog-draft.mjs', import.meta.url )
);

function runDraft( { dir, bin }, args, extraEnv = {} ) {
	return spawnSync( process.execPath, [ DRAFT_SCRIPT, ...args ], {
		cwd: dir,
		encoding: 'utf8',
		env: {
			...process.env,
			PATH: `${ bin }:${ process.env.PATH }`,
			GITHUB_REPOSITORY: 'o/r',
			GITHUB_ACTIONS: 'true',
			...extraEnv,
		},
	} );
}

test( 'listCommits reads the commits after a tag, newest first', () => {
	const repo = setUpRepo( [ 'feat: a (#1)', 'fix: b (#2)' ], {} );
	const original = process.cwd();
	process.chdir( repo.dir );
	try {
		assert.deepEqual(
			listCommits( 'v1.0.0' ).map( ( c ) => c.subject ),
			[ 'fix: b (#2)', 'feat: a (#1)' ]
		);
	} finally {
		process.chdir( original );
	}
} );

test( 'CLI input --pro lists the Plume Pro notes flat, reading the files for untagged lines', () => {
	const gaps = join( mkdtempSync( join( tmpdir(), 'gaps-' ) ), 'gaps.txt' );
	const repo = setUpRepo(
		[
			'chore(pro): licence link (#1)',
			'feat(chat): free thing (#2)',
			'fix(pro): untagged on pro files (#3)',
			'feat(pro): no line on pro files (#4)',
			'chore(deps): bump (#5)',
		],
		{
			1: 'Changelog (pro): Link your licence automatically.',
			2: 'Changelog: Chat faster.',
			3: 'Changelog: Keep your licence status.',
			4: 'No line here.',
			5: 'Changelog: none',
		},
		{ 3: PRO_FILES, 4: PRO_FILES, 2: FREE_FILES }
	);
	const r = runDraft( repo, [ 'input', '--pro' ], { GAPS_FILE: gaps } );
	assert.equal( r.status, 0, r.stderr );
	assert.equal(
		r.stdout.trim(),
		[
			'**New features**',
			'',
			`* No line on pro files ${ TITLE_TAG }`,
			'* Link your licence automatically.',
			'',
			'**Bug fixes**',
			'',
			'* Keep your licence status.',
		].join( '\n' )
	);
	assert.equal( readFileSync( gaps, 'utf8' ), '4' );
	assert.match(
		r.stderr,
		/::warning::#4 .*has no Changelog line.*for Plume Pro/
	);
	assert.doesNotMatch( r.stdout, /Chat faster/ );
} );

test( 'CLI input without --pro leaves the Plume Pro notes out and takes the Plan into account', () => {
	const repo = setUpRepo(
		[
			'chore(pro): licence link (#1)',
			'feat(chat): free thing (#2)',
			'feat(pro): pro thing (#3)',
			'feat(chat): internal thing (#4)',
		],
		{
			1: 'Changelog (pro): Link your licence automatically.',
			2: 'Changelog: Chat faster.\nPlan: free',
			3: 'Changelog: Use the Pro thing.\nPlan: pro',
			4: 'Changelog: Quiet change.\nPlan: internal',
		}
	);
	const r = runDraft( repo, [ 'input' ] );
	assert.equal( r.status, 0, r.stderr );
	assert.equal(
		r.stdout.trim(),
		'**New features**\n\n*Chat*\n\n* Chat faster.'
	);
} );

test( 'CLI input --pro prints nothing and exits 0 when no PR has Plume Pro notes', () => {
	const repo = setUpRepo(
		[ 'feat(chat): one (#1)' ],
		{ 1: 'Changelog: See more.' },
		{ 1: FREE_FILES }
	);
	const r = runDraft( repo, [ 'input', '--pro' ] );
	assert.equal( r.status, 0, r.stderr );
	assert.equal( r.stdout, '' );
} );

test( 'CLI input --pro: a files lookup that fails is a warning, and the line goes to Plume AI', () => {
	// No file list for #1, so the fake answers 404.
	const repo = setUpRepo( [ 'feat(pro): one (#1)' ], {
		1: 'Changelog: An untagged note.',
	} );
	const r = runDraft( repo, [ 'input', '--pro' ] );
	assert.equal( r.status, 0, r.stderr );
	assert.equal( r.stdout, '' );
	assert.match( r.stderr, /::warning::could not read the files of #1/ );
} );

// A readme with a Changelog tab, for apply.
const README = `=== Plume Pro ===
Stable tag: 2.4.0

== Changelog ==

= 2.4.0 =

**New features**

* An older note.

== Upgrade Notice ==

= 2.4.0 =
Text.
`;

function applyPro( readme, draft, extra = [] ) {
	const dir = mkdtempSync( join( tmpdir(), 'apply-pro-' ) );
	writeFileSync( join( dir, 'readme.txt' ), readme );
	writeFileSync( join( dir, 'draft.md' ), draft );
	const r = spawnSync(
		process.execPath,
		[
			DRAFT_SCRIPT,
			'apply',
			'--pro',
			...extra,
			join( dir, 'draft.md' ),
			join( dir, 'readme.txt' ),
		],
		{ cwd: dir, encoding: 'utf8' }
	);
	return { r, readme: readFileSync( join( dir, 'readme.txt' ), 'utf8' ) };
}

test( 'apply --pro inserts a flat NEXT_VERSION entry with no date and no labels', () => {
	const { r, readme } = applyPro(
		README,
		'**New features**\n\n* Link your licence automatically.\n\n**Bug fixes**\n\n* Keep your licence status.\n'
	);
	assert.equal( r.status, 0, r.stderr );
	assert.match(
		readme,
		/== Changelog ==\n\n= NEXT_VERSION =\n\n\*\*New features\*\*\n\n\* Link your licence automatically\.\n\n\*\*Bug fixes\*\*\n\n\* Keep your licence status\.\n\n= 2\.4\.0 =/
	);
	assert.doesNotMatch( readme, /Release Date|NEXT_DATE|\*New\*|\*Fix\*/ );
	assert.match(
		readme,
		/= 2\.4\.0 =\n\n\*\*New features\*\*\n\n\* An older note\./
	);
} );

test( 'apply --pro puts the Summary line above the first heading', () => {
	const { r, readme } = applyPro(
		README,
		'Summary: Keep your licence close to hand.\n\n**Bug fixes**\n\n* Keep your licence status.\n'
	);
	assert.equal( r.status, 0, r.stderr );
	assert.match(
		readme,
		/= NEXT_VERSION =\n\nKeep your licence close to hand\.\n\n\*\*Bug fixes\*\*/
	);
	assert.doesNotMatch( r.stderr, /no Summary line/ );
} );

test( 'apply without a Summary line still succeeds and says one is missing', () => {
	const { r } = applyPro( README, '**Bug fixes**\n\n* Keep going.\n' );
	assert.equal( r.status, 0, r.stderr );
	assert.match( r.stderr, /no Summary line/ );
} );

test( 'apply --pro flags a Summary line longer than 180 characters in WORDING_FILE', () => {
	const dir = mkdtempSync( join( tmpdir(), 'apply-pro-long-summary-' ) );
	const readmePath = join( dir, 'readme.txt' );
	const draftPath = join( dir, 'draft.md' );
	const wordingPath = join( dir, 'wording.txt' );
	writeFileSync( readmePath, README );
	writeFileSync(
		draftPath,
		`Summary: ${ 'See more. '.repeat( 20 ).trim() }\n\n**Bug fixes**\n\n* Keep going.\n`
	);
	const r = spawnSync(
		process.execPath,
		[ DRAFT_SCRIPT, 'apply', '--pro', draftPath, readmePath ],
		{
			cwd: dir,
			encoding: 'utf8',
			env: { ...process.env, WORDING_FILE: wordingPath },
		}
	);
	assert.equal( r.status, 0, r.stderr );
	assert.ok( readFileSync( wordingPath, 'utf8' ).includes( 'readme.txt:' ) );
} );

test( 'apply --pro flags a Summary line with banned wording in WORDING_FILE', () => {
	const dir = mkdtempSync( join( tmpdir(), 'apply-pro-hype-summary-' ) );
	const readmePath = join( dir, 'readme.txt' );
	const draftPath = join( dir, 'draft.md' );
	const wordingPath = join( dir, 'wording.txt' );
	writeFileSync( readmePath, README );
	writeFileSync(
		draftPath,
		'Summary: See more of this amazing plugin.\n\n**Bug fixes**\n\n* Keep going.\n'
	);
	const r = spawnSync(
		process.execPath,
		[ DRAFT_SCRIPT, 'apply', '--pro', draftPath, readmePath ],
		{
			cwd: dir,
			encoding: 'utf8',
			env: { ...process.env, WORDING_FILE: wordingPath },
		}
	);
	assert.equal( r.status, 0, r.stderr );
	assert.ok( readFileSync( wordingPath, 'utf8' ).includes( 'readme.txt:' ) );
} );

test( 'apply --pro does not flag a clean Summary line', () => {
	const dir = mkdtempSync( join( tmpdir(), 'apply-pro-clean-summary-' ) );
	const readmePath = join( dir, 'readme.txt' );
	const draftPath = join( dir, 'draft.md' );
	const wordingPath = join( dir, 'wording.txt' );
	writeFileSync( readmePath, README );
	writeFileSync(
		draftPath,
		'Summary: See more and do it faster.\n\n**Bug fixes**\n\n* Keep going.\n'
	);
	const r = spawnSync(
		process.execPath,
		[ DRAFT_SCRIPT, 'apply', '--pro', draftPath, readmePath ],
		{
			cwd: dir,
			encoding: 'utf8',
			env: { ...process.env, WORDING_FILE: wordingPath },
		}
	);
	assert.equal( r.status, 0, r.stderr );
	let content = '';
	try {
		content = readFileSync( wordingPath, 'utf8' );
	} catch ( e ) {
		if ( e.code !== 'ENOENT' ) {
			throw e;
		}
	}
	assert.equal( content, '' );
} );

test( 'apply --pro leaves a readme that already has a NEXT_VERSION entry alone and exits 0', () => {
	const existing = README.replace(
		'= 2.4.0 =\n\n**New',
		'= NEXT_VERSION =\n\n**New features**\n\n* Hand written.\n\n= 2.4.0 =\n\n**New'
	);
	const { r, readme } = applyPro(
		existing,
		'**New features**\n\n* A new note.\n'
	);
	assert.equal( r.status, 0, r.stderr );
	assert.equal( readme, existing );
	assert.match(
		r.stdout,
		/already has a summary for this release, leaving it/
	);
} );

test( 'apply --pro rejects area lines and anything outside the layout, and changes nothing', () => {
	for ( const draft of [
		'**New features**\n\n*Chat*\n\n* Enjoy replies.\n',
		'**New features**\n\n* See [x](https://evil.example)\n',
		'**Whatever**\n\n* A note.\n',
		'* A note with no heading.\n',
	] ) {
		const { r, readme } = applyPro( README, draft );
		assert.equal( r.status, 1, draft );
		assert.equal( readme, README, draft );
	}
} );

test( 'apply still fails on a Plume AI readme that already has an entry, as before', () => {
	const dir = mkdtempSync( join( tmpdir(), 'apply-free-' ) );
	const existing = README.replace(
		'= 2.4.0 =\n\n**New',
		'= NEXT_VERSION =\n\n* **General**: *New*: x\n\n= 2.4.0 =\n\n**New'
	);
	writeFileSync( join( dir, 'readme.txt' ), existing );
	writeFileSync(
		join( dir, 'draft.md' ),
		'**New features**\n\n* A new note.\n'
	);
	const r = spawnSync(
		process.execPath,
		[
			DRAFT_SCRIPT,
			'apply',
			join( dir, 'draft.md' ),
			join( dir, 'readme.txt' ),
		],
		{ cwd: dir, encoding: 'utf8' }
	);
	assert.equal( r.status, 1 );
	assert.equal( readFileSync( join( dir, 'readme.txt' ), 'utf8' ), existing );
} );

// The workflow, the prompt and the script have to agree on the file names, or a
// draft is written where nothing reads it.
test( 'the Plume Pro draft file names agree in the workflow, the prompt and the script', () => {
	const read = ( p ) =>
		readFileSync( fileURLToPath( new URL( p, import.meta.url ) ), 'utf8' );
	const workflow = read( '../.github/workflows/release-summary.yml' );
	const prompt = read( '../.github/release-summary-prompt.md' );
	const script = read( './readme-changelog-draft.mjs' );
	for ( const name of [
		'release-summary-input.md',
		'release-summary-input-pro.md',
		'release-summary-draft.md',
		'release-summary-draft-pro.md',
	] ) {
		assert.ok( workflow.includes( name ), `workflow names ${ name }` );
		if (
			name.startsWith( 'release-summary-draft' ) ||
			name.includes( 'input' )
		) {
			assert.ok( prompt.includes( name ), `prompt names ${ name }` );
		}
	}
	// The prompt may only tell the model to write files the workflow passes on.
	const written = [
		...prompt.matchAll( /`(release-summary-draft[\w-]*\.md)`/g ),
	].map( ( m ) => m[ 1 ] );
	assert.deepEqual( [ ...new Set( written ) ].sort(), [
		'release-summary-draft-pro.md',
		'release-summary-draft.md',
	] );
	// The two inputs are produced by the two script commands the workflow runs.
	assert.match(
		workflow,
		/readme-changelog-draft\.mjs input > release-summary-input\.md/
	);
	assert.match(
		workflow,
		/readme-changelog-draft\.mjs input --pro > release-summary-input-pro\.md/
	);
	assert.match(
		workflow,
		/readme-changelog-draft\.mjs apply --pro "\$RUNNER_TEMP\/draft-pro\.md" plume-pro\/readme\.txt/
	);
	// Each output is handed on under the name the next job reads.
	assert.match(
		workflow,
		/draft_pro: \$\{\{ steps\.encode\.outputs\.draft_pro \}\}/
	);
	assert.match(
		workflow,
		/DRAFT_PRO: \$\{\{ needs\.draft\.outputs\.draft_pro \}\}/
	);
	assert.match( workflow, /pass_on release-summary-draft-pro\.md draft_pro/ );
	assert.match( workflow, /git add readme\.txt plume-pro\/readme\.txt/ );
	// Both drafts pass the same size limit and secret check: one function does both.
	assert.equal(
		( workflow.match( /grep -qF -- "\$TOKEN"/g ) || [] ).length,
		1
	);
	assert.equal(
		( workflow.match( /pass_on release-summary-draft/g ) || [] ).length,
		2
	);
	assert.match( workflow, /-le 65536/ );
	// The script supports the commands the workflow calls.
	assert.match( script, /--pro/ );
	// The model job gets no new token and no shell.
	assert.match( workflow, /--allowedTools Read,Write,Glob,Grep"/ );
	assert.deepEqual(
		[ ...new Set( workflow.match( /secrets\.\w+/g ) ) ].sort(),
		[ 'secrets.CLAUDE_CODE_OAUTH_TOKEN', 'secrets.GH_PAT' ]
	);
	// The Pro input is skipped while the Pro readme already has a NEXT_VERSION entry.
	assert.match( workflow, /plume-pro\/readme\.txt/ );
	assert.match(
		workflow,
		/grep -qE '\^= NEXT_VERSION =\[\[:space:\]\]\*\$' plume-pro\/readme\.txt/
	);
} );

test( 'routeNotes reads the files at most once, and never for a tagged line', () => {
	let asked = 0;
	const filesOf = () => {
		asked++;
		return BOTH_FILES;
	};
	const untagged = routeNotes( {
		body: 'Changelog: One.\nChangelog: Two.',
		side: 'free',
		filesOf,
	} );
	assert.deepEqual( untagged.notes, [ 'One.', 'Two.' ] );
	assert.equal( untagged.ambiguous, true );
	assert.equal( asked, 1 );
	asked = 0;
	routeNotes( {
		body: 'Changelog (pro): One.\nChangelog (free): Two.',
		side: 'pro',
		filesOf,
	} );
	assert.equal( asked, 0 );
} );

test( 'routeNotes names the PR in its warnings and keeps the free-only ones to the Plume AI side', () => {
	const body =
		'Changelog (paid): A note.\nChangelog (pro) forgot the colon.\nPlan: sometimes';
	for ( const side of [ 'free', 'pro' ] ) {
		const warnings = [];
		routeNotes( {
			body,
			side,
			filesOf: () => null,
			label: '#9',
			warn: ( m ) => warnings.push( m ),
		} );
		assert.ok(
			warnings.every( ( w ) => w.startsWith( '#9 ' ) ),
			side
		);
		assert.equal( warnings.length, 3, side );
	}
	const internal = [];
	routeNotes( {
		body: 'Changelog: A note.\nPlan: internal',
		side: 'pro',
		filesOf: () => null,
		warn: ( m ) => internal.push( m ),
	} );
	assert.deepEqual( internal, [] );
} );
