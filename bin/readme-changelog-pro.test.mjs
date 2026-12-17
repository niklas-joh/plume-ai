import { test } from 'node:test';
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
import { buildEntry, renderProEntry } from './readme-changelog.mjs';
import { buildProEntry, collectProNotes } from './readme-changelog-pro.mjs';
import { TITLE_TAG } from './readme-changelog-draft.mjs';

const PRO_FILES = [ 'plume-pro/includes/Licensing/Freemius.php' ];
const FREE_FILES = [ 'includes/Chat/Handler.php' ];
const BOTH_FILES = [ ...PRO_FILES, ...FREE_FILES ];

// The wording of the licence link note that used to be hand written in the Pro readme.
const LICENCE_LINE =
	'Link your Plume Pro licence to the Plume managed service automatically, so the larger allowance can follow your licence with no extra steps.';

// Commits and PRs for the in-process tests. The commit hash is the PR number.
const commit = ( n, subject ) => ( { sha: String( n ), subject } );
function setup( prs ) {
	const asked = [];
	const lookups = [];
	return {
		lookup: ( { sha } ) => {
			lookups.push( sha );
			const pr = prs[ sha ];
			return pr
				? { number: Number( sha ), title: 't', body: pr.body }
				: null;
		},
		listFiles: ( n ) => {
			asked.push( n );
			const files = prs[ String( n ) ]?.files;
			if ( ! files ) {
				throw new Error( `no files for ${ n }` );
			}
			return files;
		},
		asked,
		lookups,
	};
}

test( 'renderProEntry lays out headings and bullets with no date or areas', () => {
	assert.equal(
		renderProEntry( '2.5.0', {
			Performance: [ 'Third.' ],
			'Bug fixes': [ 'Second.' ],
			'New features': [ 'First.', 'Also first.' ],
		} ),
		[
			'= 2.5.0 =',
			'',
			'**New features**',
			'',
			'* First.',
			'* Also first.',
			'',
			'**Bug fixes**',
			'',
			'* Second.',
			'',
			'**Performance**',
			'',
			'* Third.',
		].join( '\n' )
	);
	assert.equal( renderProEntry( '2.5.0', {} ), '' );
	assert.equal( renderProEntry( '2.5.0', { 'New features': [] } ), '' );
} );

test( 'a chore(pro) PR with a (pro) line is included under New features', () => {
	const t = setup( {
		1: { body: `Changelog (pro): ${ LICENCE_LINE }`, files: PRO_FILES },
	} );
	const { sections } = collectProNotes(
		[
			commit(
				1,
				'chore(pro): link the Freemius licence to the managed allowance (#1)'
			),
		],
		t.lookup,
		t.listFiles
	);
	assert.deepEqual( sections, { 'New features': [ LICENCE_LINE ] } );
	// A tagged line never needs the files.
	assert.deepEqual( t.asked, [] );
} );

test( 'fix and perf PRs go under Bug fixes and Performance', () => {
	const t = setup( {
		1: { body: 'Changelog (pro): Fixed one.' },
		2: { body: 'Changelog (both): Faster two.' },
		3: { body: 'Changelog (pro): Docs three.' },
	} );
	const { sections } = collectProNotes(
		[
			commit( 1, 'fix(pro): one (#1)' ),
			commit( 2, 'perf: two (#2)' ),
			commit( 3, 'docs(pro): three (#3)' ),
		],
		t.lookup,
		t.listFiles
	);
	assert.deepEqual( sections, {
		'Bug fixes': [ 'Fixed one.' ],
		Performance: [ 'Faster two.' ],
		'New features': [ 'Docs three.' ],
	} );
} );

test( 'free lines, none, and untagged lines on free or both-plugin PRs stay out of the Pro entry', () => {
	const t = setup( {
		1: { body: 'Changelog (free): Free only.' },
		2: { body: 'Changelog: none' },
		3: { body: 'Changelog: Untagged on free files.', files: FREE_FILES },
		4: { body: 'Changelog: Untagged on both.', files: BOTH_FILES },
		5: { body: 'Changelog: Untagged on pro files.', files: PRO_FILES },
		6: { body: 'Changelog (both): For both.' },
	} );
	const { sections } = collectProNotes(
		[ 1, 2, 3, 4, 5, 6 ].map( ( n ) =>
			commit( n, `feat: item ${ n } (#${ n })` )
		),
		t.lookup,
		t.listFiles
	);
	assert.deepEqual( sections, {
		'New features': [ 'Untagged on pro files.', 'For both.' ],
	} );
	// Only the untagged lines needed the files.
	assert.deepEqual( t.asked, [ 3, 4, 5 ] );
} );

test( 'a PR with no line and Plume Pro files only gets its plain title, never the summary marker', () => {
	const t = setup( {
		1: { body: 'No changelog here.', files: PRO_FILES },
		2: { body: '', files: FREE_FILES },
		3: { body: 'No line.', files: BOTH_FILES },
		4: { body: 'No line.', files: PRO_FILES },
		5: { body: 'No line.', files: PRO_FILES },
	} );
	const { sections } = collectProNotes(
		[
			commit( 1, 'feat(pro): show the licence status (#1)' ),
			commit( 2, 'feat(chat): free thing (#2)' ),
			commit( 3, 'feat: shared thing (#3)' ),
			// Not a releasing type, so a missing line is not a gap.
			commit( 4, 'docs(pro): describe the licence (#4)' ),
			// An internal scope never means anything to site owners.
			commit( 5, 'feat(ci): pro ci (#5)' ),
		],
		t.lookup,
		t.listFiles
	);
	assert.deepEqual( sections, {
		'New features': [ 'Show the licence status' ],
	} );
	assert.doesNotMatch( JSON.stringify( sections ), /from the PR title/ );
} );

test( 'a PR with no line and unknown files is left to Plume AI', () => {
	const t = setup( { 1: { body: 'No line.' } } );
	const { sections } = collectProNotes(
		[ commit( 1, 'feat(pro): a thing (#1)' ) ],
		t.lookup,
		() => null
	);
	assert.deepEqual( sections, {} );
} );

test( 'two commits for one PR are read once, and a repeated line is listed once', () => {
	const t = setup( {
		1: { body: 'Changelog (pro): Same note.' },
		2: { body: 'Changelog (pro): Same note.' },
	} );
	const { sections } = collectProNotes(
		[
			commit( 1, 'feat(pro): a (#1)' ),
			{ sha: '1', subject: 'fix(pro): a follow up (#1)' },
			commit( 2, 'feat(pro): b (#2)' ),
		],
		( c ) => {
			// Two different commits that map to the same PR number.
			const pr = t.lookup( c );
			return pr;
		},
		t.listFiles
	);
	assert.deepEqual( sections, { 'New features': [ 'Same note.' ] } );
	assert.equal( t.lookups.filter( ( s ) => s === '1' ).length, 2 );
} );

test( 'release commits are skipped without a lookup, and a commit with no PR is silent', () => {
	const t = setup( {} );
	const { sections } = collectProNotes(
		[
			commit( 7, 'chore(release): 2.4.0 [skip ci]' ),
			commit( 8, 'chore: something (#8)' ),
		],
		t.lookup,
		t.listFiles
	);
	assert.deepEqual( sections, {} );
	assert.deepEqual( t.lookups, [ '8' ] );
} );

test( 'a Plume Pro note that looks like a link is replaced by the PR title, with a warning', () => {
	const t = setup( {
		1: {
			body: 'Changelog (pro): See [free credits](https://evil.example/x).',
		},
		2: { body: 'Changelog (pro): Visit evil.example now.' },
		3: { body: 'Changelog (pro): See [x](https://evil.example/x).' },
	} );
	const warnings = [];
	const { sections } = collectProNotes(
		[
			commit( 1, 'feat(pro): show licence status (#1)' ),
			commit( 2, 'fix(pro): keep the licence (#2)' ),
			// Not a releasing type: there is no title to use, so nothing is written.
			commit( 3, 'chore(pro): tidy (#3)' ),
		],
		t.lookup,
		t.listFiles,
		( m ) => warnings.push( m )
	);
	assert.deepEqual( sections, {
		'New features': [ 'Show licence status' ],
		'Bug fixes': [ 'Keep the licence' ],
	} );
	assert.equal( warnings.length, 3 );
	assert.doesNotMatch( JSON.stringify( sections ), /evil|\]\(/ );
} );

test( 'buildProEntry renders the version heading and returns "" when there are no notes', () => {
	const t = setup( { 1: { body: 'Changelog (pro): A note.' } } );
	const commits = [ commit( 1, 'feat(pro): a (#1)' ) ];
	assert.equal(
		buildProEntry( commits, '2.5.0', t.lookup, t.listFiles ),
		'= 2.5.0 =\n\n**New features**\n\n* A note.'
	);
	assert.equal( buildProEntry( [], '2.5.0', t.lookup, t.listFiles ), '' );
} );

// Every title that stands in for a missing Changelog line is written to exactly one readme.
const CASES = [
	[ 'feat', 'chat', FREE_FILES, 'free' ],
	[ 'feat', 'chat', PRO_FILES, 'pro' ],
	[ 'feat', 'pro', PRO_FILES, 'pro' ],
	[ 'fix', 'pro', PRO_FILES, 'pro' ],
	[ 'perf', '', PRO_FILES, 'pro' ],
	[ 'feat', '', BOTH_FILES, 'free' ],
	[ 'fix', 'seo', null, 'free' ],
	[ 'feat', 'chat', [ 'docs/a.md' ], 'free' ],
	[ 'fix', 'proxy', [ 'plume-proxy/src/index.ts' ], 'neither' ],
	[ 'feat', 'ci', PRO_FILES, 'neither' ],
];

test( 'every title fallback lands in exactly one readme', () => {
	const headings = {
		feat: 'New Features',
		fix: 'Bug Fixes',
		perf: 'Performance Improvements',
	};
	const hash = ( i ) => `00000${ String.fromCharCode( 97 + i ) }1`;
	const prs = {};
	const commits = [];
	const bullets = {
		'New Features': [],
		'Bug Fixes': [],
		'Performance Improvements': [],
	};
	CASES.forEach( ( [ type, scope, files ], i ) => {
		const n = i + 1;
		const title = `title number ${ n }`;
		prs[ hash( i ) ] = { number: n, body: 'No line.', files };
		commits.push( {
			sha: hash( i ),
			subject: `${ type }${ scope ? `(${ scope })` : '' }: ${ title } (#${ n })`,
		} );
		bullets[ headings[ type ] ].push(
			`* ${ scope ? `**${ scope }:** ` : '' }${ title } ([#${ n }](https://example.com/issues/${ n })) ([${ hash( i ) }](https://example.com/commit/${ hash( i ) }))`
		);
	} );
	const changelog = [
		'## [1.2.0](https://example.com/compare/v1.1.0...v1.2.0) (2026-11-27)',
		...Object.entries( bullets ).flatMap( ( [ h, b ] ) => [
			'',
			`### ${ h }`,
			'',
			...b,
		] ),
		'',
	].join( '\n' );
	const free = buildEntry(
		changelog,
		'1.2.0',
		( h ) => prs[ h ].body,
		'Dec 18th, 2026',
		( h ) => prs[ h ].files
	);
	const pro = buildProEntry(
		commits,
		'1.2.0',
		( { sha } ) => ( { number: prs[ sha ].number, body: prs[ sha ].body } ),
		( n ) => prs[ hash( n - 1 ) ].files
	);
	CASES.forEach( ( [ , , , side ], i ) => {
		const text = new RegExp( `[Tt]itle number ${ i + 1 }\\b` );
		const inFree = text.test( free || '' );
		const inPro = text.test( pro );
		assert.deepEqual(
			[ inFree, inPro ],
			[ side === 'free', side === 'pro' ],
			`case ${ i + 1 }: ${ CASES[ i ].slice( 0, 2 ).join( '/' ) } ${ side }`
		);
	} );
} );

test( 'a (both) line appears in the Plume AI entry and in the Plume Pro entry', () => {
	const changelog = [
		'## [1.2.0](https://example.com/compare/v1.1.0...v1.2.0) (2026-11-27)',
		'',
		'### New Features',
		'',
		'* **chat:** shared ([#1](https://example.com/issues/1)) ([0000001](https://example.com/commit/0000001))',
		'',
	].join( '\n' );
	const body = 'Changelog (both): Works in both plugins.';
	const free = buildEntry( changelog, '1.2.0', () => body, 'Dec 18th, 2026' );
	const pro = buildProEntry(
		[ { sha: '0000001', subject: 'feat(chat): shared (#1)' } ],
		'1.2.0',
		() => ( { number: 1, body } ),
		() => null
	);
	assert.match( free, /Works in both plugins\./ );
	assert.match( pro, /Works in both plugins\./ );
} );

// The Plan line routes notes in both builders. One PR, run through the Plume AI
// builder and the Plume Pro builder, with the files and the warnings recorded.
function bothBuilders( { type = 'feat', body, files = FREE_FILES } ) {
	const changelog = [
		'## [1.2.0](https://example.com/compare/v1.1.0...v1.2.0) (2026-11-27)',
		'',
		`### ${
			{ feat: 'New Features', fix: 'Bug Fixes' }[ type ] || 'New Features'
		}`,
		'',
		'* **chat:** the plain title ([#1](https://example.com/issues/1)) ([0000001](https://example.com/commit/0000001))',
		'',
	].join( '\n' );
	const asked = [];
	const warnings = [];
	const free = buildEntry(
		changelog,
		'1.2.0',
		() => body,
		'Dec 18th, 2026',
		() => {
			asked.push( 'free' );
			return files;
		}
	);
	const pro = buildProEntry(
		[
			{
				sha: '0000001',
				subject: `${ type }(chat): the plain title (#1)`,
			},
		],
		'1.2.0',
		() => ( { number: 1, body } ),
		() => {
			asked.push( 'pro' );
			return files;
		},
		( m ) => warnings.push( m )
	);
	return { free: free || '', pro, asked, warnings };
}

const where = ( r, text ) => [
	r.free.includes( text ),
	r.pro.includes( text ),
];

test( 'Plan routes an untagged line: free to Plume AI, pro to Plume Pro, both to both, internal to neither', () => {
	for ( const [ plan, expected ] of [
		[ 'free', [ true, false ] ],
		[ 'pro', [ false, true ] ],
		[ 'both', [ true, true ] ],
		[ 'internal', [ false, false ] ],
	] ) {
		const r = bothBuilders( {
			body: `Changelog: A routed note.\nPlan: ${ plan }`,
		} );
		assert.deepEqual( where( r, 'A routed note.' ), expected, plan );
		// The plan decides, so the files are never read.
		assert.deepEqual( r.asked, [], plan );
	}
} );

test( 'Plan beats the files, in both builders', () => {
	// Pro-only files with Plan: free, free-only files with Plan: pro, and files from both plugins.
	for ( const [ plan, files, expected ] of [
		[ 'free', PRO_FILES, [ true, false ] ],
		[ 'pro', FREE_FILES, [ false, true ] ],
		[ 'pro', BOTH_FILES, [ false, true ] ],
		[ 'both', FREE_FILES, [ true, true ] ],
		[ 'internal', BOTH_FILES, [ false, false ] ],
	] ) {
		const r = bothBuilders( {
			body: `Changelog: A routed note.\nPlan: ${ plan }`,
			files,
		} );
		assert.deepEqual( where( r, 'A routed note.' ), expected, plan );
	}
} );

test( 'a tag on the line beats the Plan, even for an internal Plan', () => {
	for ( const [ tag, plan, expected ] of [
		[ 'pro', 'free', [ false, true ] ],
		[ 'free', 'pro', [ true, false ] ],
		[ 'both', 'internal', [ true, true ] ],
		[ 'pro', 'internal', [ false, true ] ],
	] ) {
		const r = bothBuilders( {
			body: `Changelog (${ tag }): A routed note.\nPlan: ${ plan }`,
		} );
		assert.deepEqual( where( r, 'A routed note.' ), expected, tag + plan );
	}
	// In a mixed PR the tagged line goes where it says and the untagged one follows the Plan.
	const r = bothBuilders( {
		body: [
			'Changelog (pro): The Pro half.',
			'Changelog: The free half.',
			'Plan: free',
		].join( '\n' ),
	} );
	assert.deepEqual( where( r, 'The Pro half.' ), [ false, true ] );
	assert.deepEqual( where( r, 'The free half.' ), [ true, false ] );
} );

test( 'files decide only when there is no Plan, a blank Plan or an invalid one', () => {
	for ( const plan of [
		'',
		'Plan:',
		'Plan: sometimes',
		'<!-- Plan: pro -->',
	] ) {
		const r = bothBuilders( {
			body: `Changelog: A routed note.\n${ plan }`,
			files: PRO_FILES,
		} );
		assert.deepEqual( where( r, 'A routed note.' ), [ false, true ], plan );
		assert.ok( r.asked.length > 0, plan );
	}
	// Files from both plugins and no Plan: Plume AI only, as before.
	const mixed = bothBuilders( {
		body: 'Changelog: A routed note.',
		files: BOTH_FILES,
	} );
	assert.deepEqual( where( mixed, 'A routed note.' ), [ true, false ] );
} );

test( 'an invalid Plan is named in a warning at release time', () => {
	const r = bothBuilders( {
		body: 'Changelog: A routed note.\nPlan: sometimes',
	} );
	assert.ok(
		r.warnings.some( ( w ) =>
			/#1 has a Plan line that is not valid/.test( w )
		)
	);
	const clean = bothBuilders( {
		body: 'Changelog: A routed note.\nPlan: free',
	} );
	assert.deepEqual( clean.warnings, [] );
} );

test( 'the title fallback follows the Plan in both builders and never carries the draft marker', () => {
	for ( const [ plan, files, expected ] of [
		[ 'free', PRO_FILES, [ true, false ] ],
		[ 'pro', FREE_FILES, [ false, true ] ],
		[ 'both', FREE_FILES, [ true, true ] ],
		[ 'internal', FREE_FILES, [ false, false ] ],
		[ 'internal', PRO_FILES, [ false, false ] ],
		// No Plan, a blank Plan or an invalid one: the files, as before.
		[ null, PRO_FILES, [ false, true ] ],
		[ null, FREE_FILES, [ true, false ] ],
		[ null, BOTH_FILES, [ true, false ] ],
		[ 'blank', PRO_FILES, [ false, true ] ],
		[ 'nonsense', FREE_FILES, [ true, false ] ],
	] ) {
		let body = 'No line.';
		if ( plan === 'blank' ) {
			body = 'No line.\nPlan:';
		} else if ( plan === 'nonsense' ) {
			body = 'No line.\nPlan: nonsense';
		} else if ( plan ) {
			body = `No line.\nPlan: ${ plan }`;
		}
		const r = bothBuilders( { body, files } );
		assert.deepEqual(
			where( r, 'plain title' ).map( Boolean ),
			expected,
			`${ plan } ${ files[ 0 ] }`
		);
		assert.ok( ! r.free.includes( TITLE_TAG ), 'free has no marker' );
		assert.ok( ! r.pro.includes( TITLE_TAG ), 'pro has no marker' );
		assert.ok( ! r.free.includes( '[from the PR' ), plan );
		assert.ok( ! r.pro.includes( '[from the PR' ), plan );
	}
} );

test( 'a title fallback with Changelog: none stays out of both readmes whatever the Plan', () => {
	for ( const plan of [ 'free', 'pro', 'both', 'internal' ] ) {
		const r = bothBuilders( { body: `Changelog: none\nPlan: ${ plan }` } );
		assert.deepEqual( where( r, 'plain title' ), [ false, false ], plan );
	}
} );

test( 'a note that looks like a link falls back to the title where the Plan sends it', () => {
	for ( const [ plan, expected ] of [
		[ 'free', [ true, false ] ],
		[ 'pro', [ false, true ] ],
		[ 'both', [ true, true ] ],
		[ 'internal', [ false, false ] ],
	] ) {
		const r = bothBuilders( {
			body: `Changelog: Visit evil.example now.\nPlan: ${ plan }`,
		} );
		assert.deepEqual( where( r, 'evil.example' ), [ false, false ], plan );
		assert.deepEqual( where( r, 'plain title' ), expected, plan );
	}
} );

// Every Plan value with every kind of PR: the title lands in the readme or readmes
// the Plan names, and nowhere else.
const PLAN_CASES = [
	[ 'feat', 'chat', 'free', FREE_FILES, 'free' ],
	[ 'fix', 'seo', 'free', PRO_FILES, 'free' ],
	[ 'feat', 'chat', 'pro', FREE_FILES, 'pro' ],
	[ 'fix', 'pro', 'pro', PRO_FILES, 'pro' ],
	[ 'feat', 'chat', 'both', FREE_FILES, 'both' ],
	[ 'perf', 'chat', 'both', BOTH_FILES, 'both' ],
	[ 'feat', 'chat', 'internal', PRO_FILES, 'neither' ],
	[ 'fix', 'chat', 'internal', FREE_FILES, 'neither' ],
	[ 'feat', 'ci', 'both', FREE_FILES, 'neither' ],
	[ 'fix', 'proxy', 'pro', PRO_FILES, 'neither' ],
	[ 'feat', 'chat', null, BOTH_FILES, 'free' ],
	[ 'feat', 'chat', null, PRO_FILES, 'pro' ],
];

test( 'every title fallback lands in the readme or readmes its Plan names', () => {
	const headings = {
		feat: 'New Features',
		fix: 'Bug Fixes',
		perf: 'Performance Improvements',
	};
	// Commit hashes must be hexadecimal for CHANGELOG.md bullets to link to them.
	const hash = ( i ) => `${ ( i + 10 ).toString( 16 ) }00000${ i }`;
	const prs = {};
	const commits = [];
	const bullets = {
		'New Features': [],
		'Bug Fixes': [],
		'Performance Improvements': [],
	};
	PLAN_CASES.forEach( ( [ type, scope, plan, files ], i ) => {
		const n = i + 1;
		prs[ hash( i ) ] = {
			number: n,
			body: plan ? `No line.\n\nPlan: ${ plan }` : 'No line.',
			files,
		};
		commits.push( {
			sha: hash( i ),
			subject: `${ type }(${ scope }): title number ${ n } (#${ n })`,
		} );
		bullets[ headings[ type ] ].push(
			`* **${ scope }:** title number ${ n } ([#${ n }](https://example.com/issues/${ n })) ([${ hash( i ) }](https://example.com/commit/${ hash( i ) }))`
		);
	} );
	const changelog = [
		'## [1.2.0](https://example.com/compare/v1.1.0...v1.2.0) (2026-11-27)',
		...Object.entries( bullets ).flatMap( ( [ h, b ] ) => [
			'',
			`### ${ h }`,
			'',
			...b,
		] ),
		'',
	].join( '\n' );
	const free =
		buildEntry(
			changelog,
			'1.2.0',
			( h ) => prs[ h ].body,
			'Dec 18th, 2026',
			( h ) => prs[ h ].files
		) || '';
	const pro = buildProEntry(
		commits,
		'1.2.0',
		( { sha } ) => ( { number: prs[ sha ].number, body: prs[ sha ].body } ),
		( n ) => prs[ hash( n - 1 ) ].files
	);
	PLAN_CASES.forEach( ( [ , , , , side ], i ) => {
		const text = new RegExp( `[Tt]itle number ${ i + 1 }\\b` );
		assert.deepEqual(
			[ text.test( free ), text.test( pro ) ],
			[
				side === 'free' || side === 'both',
				side === 'pro' || side === 'both',
			],
			`case ${ i + 1 }: ${ PLAN_CASES[ i ].slice( 0, 4 ).join( '/' ) } ${ side }`
		);
	} );
	assert.ok( ! free.includes( TITLE_TAG ) && ! pro.includes( TITLE_TAG ) );
} );

// The command line, with a fake `gh` and a throwaway repository.
const SCRIPT = fileURLToPath(
	new URL( './readme-changelog-pro.mjs', import.meta.url )
);

const PRO_README = `=== Plume Pro ===
Stable tag: 2.4.0

== Description ==

Text.

== Changelog ==

= 2.4.0 =

First release of Plume Pro.

**New features**

* Activate your Plume Pro licence and receive updates in your dashboard.
`;

// prs: { number: { body, files } }. Commit n is the commit for PR n.
function runPro(
	commits,
	prs,
	{ args, readme = PRO_README, env = {}, tag = 'v1.0.0' } = {}
) {
	const dir = mkdtempSync( join( tmpdir(), 'release-pro-' ) );
	const bin = join( dir, 'bin' );
	mkdirSync( bin );
	mkdirSync( join( dir, 'plume-pro' ) );
	writeFileSync( join( dir, 'prs.json' ), JSON.stringify( prs ) );
	writeFileSync( join( dir, 'plume-pro', 'readme.txt' ), readme );
	writeFileSync(
		join( bin, 'gh' ),
		`#!${ process.execPath }
if ( process.env.FAKE_GH_DOWN ) {
	console.error( 'gh: Internal Server Error (HTTP 500)' );
	process.exit( 1 );
}
const prs = JSON.parse( require( 'fs' ).readFileSync( ${ JSON.stringify( join( dir, 'prs.json' ) ) }, 'utf8' ) );
const files = process.argv[ 3 ].match( /pulls\\/(\\d+)\\/files/ );
const m = process.argv[ 3 ].match( /pulls\\/(\\d+)$/ );
if ( files && prs[ files[ 1 ] ] && prs[ files[ 1 ] ].files ) {
	console.log( JSON.stringify( prs[ files[ 1 ] ].files.map( ( filename ) => ( { filename } ) ) ) );
} else if ( m && prs[ m[ 1 ] ] ) {
	console.log( JSON.stringify( { number: Number( m[ 1 ] ), title: 't', merged_at: 'x', merge_commit_sha: require( 'child_process' ).execSync( 'git rev-parse HEAD~' + ( ${ commits.length } - Number( m[ 1 ] ) ), { cwd: ${ JSON.stringify( dir ) }, encoding: 'utf8' } ).trim(), body: prs[ m[ 1 ] ].body } ) );
} else {
	console.error( 'gh: Not Found (HTTP 404)' );
	process.exit( 1 );
}
`
	);
	chmodSync( join( bin, 'gh' ), 0o755 );
	const git = ( ...a ) =>
		spawnSync( 'git', a, { cwd: dir, encoding: 'utf8' } );
	git( 'init', '-q', '-b', 'main' );
	git( 'config', 'user.email', 't@example.com' );
	git( 'config', 'user.name', 't' );
	git( 'commit', '-q', '--allow-empty', '-m', 'chore: start' );
	git( 'tag', 'v1.0.0' );
	for ( const subject of commits ) {
		git( 'commit', '-q', '--allow-empty', '-m', subject );
	}
	const result = spawnSync(
		process.execPath,
		[ SCRIPT, ...( args || [ '2.5.0', tag ] ) ],
		{
			cwd: dir,
			encoding: 'utf8',
			env: {
				...process.env,
				PATH: `${ bin }:${ process.env.PATH }`,
				GITHUB_REPOSITORY: 'o/r',
				GITHUB_ACTIONS: 'true',
				...env,
			},
		}
	);
	return {
		...result,
		readme: readFileSync( join( dir, 'plume-pro', 'readme.txt' ), 'utf8' ),
		dir,
	};
}

const PRS = {
	1: { body: `Changelog (pro): ${ LICENCE_LINE }`, files: PRO_FILES },
	2: { body: 'Changelog: A free note.', files: FREE_FILES },
	3: { body: 'Changelog: none', files: FREE_FILES },
};
const COMMITS = [
	'chore(pro): link the licence (#1)',
	'feat(chat): a free thing (#2)',
	'fix(seo): quiet (#3)',
];
const READMES_PATH = 'plume-pro/readme.txt';

test( 'CLI puts the new entry on top and keeps the older entries', () => {
	const r = runPro( COMMITS, PRS, {
		args: [ '2.5.0', 'v1.0.0', READMES_PATH ],
	} );
	assert.equal( r.status, 0, r.stderr );
	assert.match(
		r.readme,
		/== Changelog ==\n\n= 2\.5\.0 =\n\n\*\*New features\*\*\n\n\* Link your Plume Pro licence[^\n]*\n\n= 2\.4\.0 =\n\nFirst release of Plume Pro\./
	);
	assert.doesNotMatch( r.readme, /A free note/ );
	assert.match( r.stdout, /updated/ );
	// Everything outside the Changelog is untouched.
	assert.ok(
		r.readme.startsWith(
			'=== Plume Pro ===\nStable tag: 2.4.0\n\n== Description ==\n\nText.\n\n'
		)
	);
} );

test( 'CLI defaults the readme path to plume-pro/readme.txt', () => {
	const r = runPro( COMMITS, PRS );
	assert.equal( r.status, 0, r.stderr );
	assert.match( r.readme, /= 2\.5\.0 =/ );
} );

test( 'CLI leaves a hand-written NEXT_VERSION entry or an existing entry for the version alone', () => {
	for ( const heading of [ '= NEXT_VERSION =', '= 2.5.0 =' ] ) {
		const readme = PRO_README.replace(
			'= 2.4.0 =',
			`${ heading }\n\n**New features**\n\n* By hand.\n\n= 2.4.0 =`
		);
		const r = runPro( COMMITS, PRS, { readme } );
		assert.equal( r.status, 0, r.stderr );
		assert.equal( r.readme, readme, heading );
		assert.match( r.stdout, /already has an entry/ );
	}
} );

test( 'CLI leaves the readme byte for byte alone when there are no Plume Pro notes', () => {
	const r = runPro( [ 'feat(chat): free (#1)', 'fix(seo): quiet (#2)' ], {
		1: PRS[ 2 ],
		2: PRS[ 3 ],
	} );
	assert.equal( r.status, 0, r.stderr );
	assert.equal( r.readme, PRO_README );
	assert.match( r.stderr, /no Plume Pro notes/i );
} );

test( 'CLI leaves the readme alone and exits 0 when the range is empty', () => {
	const r = runPro( [], {} );
	assert.equal( r.status, 0, r.stderr );
	assert.equal( r.readme, PRO_README );
} );

test( 'CLI warns, leaves the readme alone and exits 0 when GitHub cannot be read', () => {
	const r = runPro( COMMITS, PRS, { env: { FAKE_GH_DOWN: '1' } } );
	assert.equal( r.status, 0 );
	assert.equal( r.readme, PRO_README );
	assert.match( r.stderr, /^::warning::/m );
	assert.match( r.stderr, /Plume Pro/ );
} );

test( 'CLI warns and leaves the readme alone for an empty or invalid previous tag', () => {
	for ( const tag of [ '', 'main', '2.4.0', 'v1.0', 'v1.0.0; rm -rf /' ] ) {
		const r = runPro( COMMITS, PRS, { args: [ '2.5.0', tag ] } );
		assert.equal( r.status, 0, `${ tag }: ${ r.stderr }` );
		assert.equal( r.readme, PRO_README, tag );
		assert.match( r.stderr, /::warning::/, tag );
	}
	const missing = runPro( COMMITS, PRS, { args: [ '2.5.0' ] } );
	assert.equal( missing.status, 0 );
	assert.equal( missing.readme, PRO_README );
	assert.match( missing.stderr, /::warning::/ );
} );

test( 'CLI turns any error into a warning and exits 0', () => {
	const noRepo = runPro( COMMITS, PRS, { env: { GITHUB_REPOSITORY: '' } } );
	assert.equal( noRepo.status, 0 );
	assert.match( noRepo.stderr, /::warning::/ );
	assert.equal( noRepo.readme, PRO_README );
	const noFile = runPro( COMMITS, PRS, {
		args: [ '2.5.0', 'v1.0.0', 'nope/readme.txt' ],
	} );
	assert.equal( noFile.status, 0 );
	assert.match( noFile.stderr, /::warning::/ );
	const noSection = runPro( COMMITS, PRS, { readme: '=== Plume Pro ===\n' } );
	assert.equal( noSection.status, 0 );
	assert.match( noSection.stderr, /::warning::/ );
	// A tag that does not exist in the repository.
	const noTag = runPro( COMMITS, PRS, { args: [ '2.5.0', 'v9.9.9' ] } );
	assert.equal( noTag.status, 0 );
	assert.match( noTag.stderr, /::warning::/ );
} );

test( 'CLI exits 1 only for wrong usage', () => {
	for ( const args of [ [], [ 'next' ], [ '2.5' ], [ '' ] ] ) {
		const r = runPro( COMMITS, PRS, { args } );
		assert.equal( r.status, 1, JSON.stringify( args ) );
		assert.match( r.stderr, /Usage/ );
		assert.equal( r.readme, PRO_README );
	}
} );

test( 'CLI warning text cannot start a workflow command', () => {
	// A hostile tag name with a line break must not turn into an annotation of its own.
	const r = runPro( COMMITS, PRS, {
		args: [ '2.5.0', 'v1.0.0\n::error::boom' ],
	} );
	assert.equal( r.status, 0 );
	assert.doesNotMatch( r.stderr, /^::error::/m );
} );

test( 'the release runs the Pro step after the free one and before the Pro Stable tag change', () => {
	const config = JSON.parse(
		readFileSync(
			fileURLToPath( new URL( '../.releaserc.json', import.meta.url ) ),
			'utf8'
		)
	);
	const exec = config.plugins.find(
		( p ) => Array.isArray( p ) && p[ 0 ] === '@semantic-release/exec'
	);
	const cmd = exec[ 1 ].prepareCmd;
	const free = cmd.indexOf( 'node bin/readme-changelog.mjs' );
	const pro = cmd.indexOf( 'node bin/readme-changelog-pro.mjs' );
	const proStable = cmd.indexOf(
		"sed -i 's/^Stable tag:.*/Stable tag: ${nextRelease.version}/' plume-pro/readme.txt"
	);
	assert.ok( free > -1 && pro > free, 'Pro step comes after the free step' );
	assert.ok(
		proStable > pro,
		'Pro step comes before the Pro Stable tag change'
	);
	// The previous tag is quoted, so an empty one cannot shift the arguments.
	assert.match(
		cmd,
		/node bin\/readme-changelog-pro\.mjs \$\{nextRelease\.version\} "\$\{lastRelease\.gitTag\}" && /
	);
} );
