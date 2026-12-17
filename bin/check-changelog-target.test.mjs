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
import { checkPr } from './check-changelog-target.mjs';

const PRO_FILES = [ 'plume-pro/includes/Licensing/Freemius.php' ];
const FREE_FILES = [ 'includes/Chat/Handler.php' ];
const BOTH_FILES = [ ...PRO_FILES, ...FREE_FILES ];

const check = ( title, body, files = null ) =>
	checkPr( { title, body, files: () => files } );

test( 'no Changelog line on a docs PR passes quietly', () => {
	const r = check( 'docs: explain x', 'Nothing here.', [ 'docs/a.md' ] );
	assert.deepEqual( r.errors, [] );
	assert.deepEqual( r.warnings, [] );
	assert.match( r.lines.join( '\n' ), /No readme notes from this PR/ );
} );

test( 'Changelog: none passes with no notes', () => {
	const r = check( 'feat: x', 'Changelog: none', FREE_FILES );
	assert.deepEqual( r.errors, [] );
	assert.deepEqual( r.warnings, [] );
	assert.match( r.lines.join( '\n' ), /No readme notes from this PR/ );
} );

test( 'a tagged line passes and the summary says where it goes', () => {
	for ( const [ tag, where ] of [
		[ 'free', /Plume AI/ ],
		[ 'pro', /Plume Pro/ ],
		[ 'both', /Plume AI and Plume Pro/ ],
	] ) {
		const r = check(
			'feat(pro): x',
			`Changelog (${ tag }): A note.`,
			BOTH_FILES
		);
		assert.deepEqual( r.errors, [], tag );
		assert.match( r.lines.join( '\n' ), where, tag );
	}
} );

test( 'a tagged line never asks for the files', () => {
	let asked = 0;
	checkPr( {
		title: 'feat: x',
		body: 'Changelog (pro): A note.',
		files: () => {
			asked++;
			return null;
		},
	} );
	assert.equal( asked, 0 );
} );

test( 'an invalid tag fails', () => {
	for ( const tag of [ 'paid', 'pro, free', '' ] ) {
		const r = check( 'feat: x', `Changelog (${ tag }): A note.` );
		assert.equal( r.errors.length, 1, tag );
		assert.match( r.errors[ 0 ], /free, pro or both/ );
	}
} );

test( 'a line with no colon, and a tagged none, fail', () => {
	const noColon = check( 'feat: x', 'Changelog (pro) A note.' );
	assert.equal( noColon.errors.length, 1 );
	const none = check( 'feat: x', 'Changelog (pro): none' );
	assert.equal( none.errors.length, 1 );
	assert.match( none.errors[ 0 ], /Changelog: none/ );
} );

test( 'an untagged line on a PR that changes both plugins fails', () => {
	const r = check( 'feat: x', 'Changelog: A note.', BOTH_FILES );
	assert.equal( r.errors.length, 1 );
	assert.match( r.errors[ 0 ], /both Plume AI and Plume Pro/ );
	assert.match( r.errors[ 0 ], /Changelog \(free\)/ );
} );

test( 'an untagged line passes when the files make the target clear', () => {
	const free = check( 'feat: x', 'Changelog: A note.', FREE_FILES );
	assert.deepEqual( free.errors, [] );
	assert.match( free.lines.join( '\n' ), /Plume AI/ );
	const pro = check( 'chore(pro): x', 'Changelog: A note.', PRO_FILES );
	assert.deepEqual( pro.errors, [] );
	assert.deepEqual( pro.warnings, [] );
	assert.match( pro.lines.join( '\n' ), /Plume Pro/ );
	// Files that could not be read: Plume AI, as before targets existed.
	const unknown = check( 'feat: x', 'Changelog: A note.', null );
	assert.deepEqual( unknown.errors, [] );
} );

test( 'a feat, fix or perf PR with no line warns where its title goes, and never fails', () => {
	const free = check( 'feat(chat): x', 'No line.', FREE_FILES );
	assert.deepEqual( free.errors, [] );
	assert.equal( free.warnings.length, 1 );
	assert.match( free.warnings[ 0 ], /Plume AI/ );
	const ambiguous = check( 'fix: x', 'No line.', BOTH_FILES );
	assert.deepEqual( ambiguous.errors, [] );
	assert.match( ambiguous.warnings.join( ' ' ), /Plume AI/ );
	assert.match( ambiguous.warnings.join( ' ' ), /both/ );
	const pro = check( 'perf(pro): x', 'No line.', PRO_FILES );
	assert.deepEqual( pro.errors, [] );
	assert.match( pro.warnings.join( ' ' ), /Plume Pro/ );
} );

test( 'a PR that changes Plume Pro files but has no line warns that nothing is written for Plume Pro', () => {
	const r = check( 'chore(pro): x', 'No line.', PRO_FILES );
	assert.deepEqual( r.errors, [] );
	assert.equal( r.warnings.length, 1 );
	assert.match( r.warnings[ 0 ], /Plume Pro/ );
	assert.match( r.warnings[ 0 ], /Changelog \(pro\)/ );
	// Files that do not ship in Plume Pro (tests, docs) do not.
	const tests = check( 'test(pro): x', 'No line.', [
		'plume-pro/tests/A.php',
	] );
	assert.deepEqual( tests.warnings, [] );
} );

test( 'a free line on a PR that is not feat, fix or perf warns that it will not be published', () => {
	const r = check( 'chore: x', 'Changelog: A note.', FREE_FILES );
	assert.deepEqual( r.errors, [] );
	assert.equal( r.warnings.length, 1 );
	assert.match( r.warnings[ 0 ], /feat, fix and perf/ );
	const tagged = check( 'docs: x', 'Changelog (free): A note.' );
	assert.equal( tagged.warnings.length, 1 );
	// A Plume Pro line is read from any PR type.
	const pro = check( 'chore(pro): x', 'Changelog (pro): A note.' );
	assert.deepEqual( pro.warnings, [] );
} );

test( 'a note that looks like a link warns that the title will be used instead', () => {
	const r = check(
		'feat(pro): x',
		'Changelog (pro): See [it](https://evil.example/x).'
	);
	assert.deepEqual( r.errors, [] );
	assert.equal( r.warnings.length, 1 );
	assert.match( r.warnings[ 0 ], /link/ );
} );

test( 'unknown files pass with no warning of their own', () => {
	const r = check( 'chore: x', 'No line.', null );
	assert.deepEqual( r.errors, [] );
	assert.deepEqual( r.warnings, [] );
} );

test( 'the summary line shows at most 60 characters of a note and no markdown', () => {
	const note = `Shows [a](b) *bold* \`code\` <b> | ${ 'long '.repeat( 40 ) }`;
	const r = check( 'feat: x', `Changelog (both): ${ note }`, null );
	const line = r.lines[ 0 ];
	assert.doesNotMatch( line, /[[\]()`*|<>]/ );
	assert.ok( line.length < 100, line );
	assert.doesNotMatch(
		line,
		/long long long long long long long long long long long long long long long/
	);
} );

test( 'hostile text produces only sanitised messages', () => {
	const body = [
		'Changelog (pro\u0007) ::error::boom\u001b[31m [x](https://evil.example)',
		'Changelog (::warning::x): note',
		'Changelog (pro): ::error::in the note `code` <img src=x>',
	].join( '\n' );
	const r = check( 'feat: x', body, null );
	const all = [ ...r.errors, ...r.warnings, ...r.lines ].join( '\n' );
	assert.ok( r.errors.length >= 2 );
	assert.doesNotMatch( all, /[\u0000-\u0009\u000b-\u001f\u007f]/ );
	assert.doesNotMatch( all, /^::/m );
	assert.doesNotMatch( all, /evil|boom|<img|\[x\]/ );
} );

// The command line, with a fake `gh`.
const SCRIPT = fileURLToPath(
	new URL( './check-changelog-target.mjs', import.meta.url )
);

function runCli( prs, { env = {} } = {} ) {
	const dir = mkdtempSync( join( tmpdir(), 'check-target-' ) );
	const bin = join( dir, 'bin' );
	mkdirSync( bin );
	writeFileSync( join( dir, 'prs.json' ), JSON.stringify( prs ) );
	writeFileSync(
		join( bin, 'gh' ),
		`#!${ process.execPath }
const prs = JSON.parse( require( 'fs' ).readFileSync( ${ JSON.stringify( join( dir, 'prs.json' ) ) }, 'utf8' ) );
const path = process.argv[ 3 ];
const files = path.match( /pulls\\/(\\d+)\\/files/ );
const pr = path.match( /pulls\\/(\\d+)$/ );
if ( files && prs[ files[ 1 ] ] && prs[ files[ 1 ] ].files ) {
	console.log( JSON.stringify( prs[ files[ 1 ] ].files.map( ( filename ) => ( { filename } ) ) ) );
} else if ( pr && prs[ pr[ 1 ] ] ) {
	console.log( JSON.stringify( { number: Number( pr[ 1 ] ), title: prs[ pr[ 1 ] ].title, body: prs[ pr[ 1 ] ].body } ) );
} else {
	console.error( 'gh: Not Found (HTTP 404)' );
	process.exit( 1 );
}
`
	);
	chmodSync( join( bin, 'gh' ), 0o755 );
	const summary = join( dir, 'summary.md' );
	writeFileSync( summary, '' );
	const result = spawnSync( process.execPath, [ SCRIPT ], {
		cwd: dir,
		encoding: 'utf8',
		env: {
			...process.env,
			PATH: `${ bin }:${ process.env.PATH }`,
			GITHUB_REPOSITORY: 'o/r',
			GITHUB_ACTIONS: 'true',
			GITHUB_STEP_SUMMARY: summary,
			...env,
		},
	} );
	return { ...result, summary: readFileSync( summary, 'utf8' ) };
}

test( 'CLI passes a PR with a clear target and writes the step summary', () => {
	const r = runCli(
		{
			5: {
				title: 'chore(pro): x',
				body: 'Changelog: A note.',
				files: PRO_FILES,
			},
		},
		{ env: { PR_NUMBER: '5' } }
	);
	assert.equal( r.status, 0, r.stderr );
	assert.match( r.summary, /Plume Pro/ );
	assert.match( r.summary, /A note\./ );
} );

test( 'CLI fails with an error annotation for an ambiguous untagged line', () => {
	const r = runCli(
		{
			5: {
				title: 'feat: x',
				body: 'Changelog: A note.',
				files: BOTH_FILES,
			},
		},
		{ env: { PR_NUMBER: '5' } }
	);
	assert.equal( r.status, 1 );
	assert.match( r.stderr, /^::error::/m );
	assert.match( r.stderr, /Changelog \(both\)/ );
} );

test( 'CLI warns for a missing line and still passes', () => {
	const r = runCli(
		{ 5: { title: 'feat: x', body: 'No line', files: FREE_FILES } },
		{ env: { PR_NUMBER: '5' } }
	);
	assert.equal( r.status, 0, r.stderr );
	assert.match( r.stderr, /^::warning::/m );
} );

test( 'CLI passes with a warning when the files cannot be read', () => {
	const r = runCli(
		{ 5: { title: 'feat: x', body: 'Changelog: A note.' } }, // No file list: the fake gh answers 404.
		{ env: { PR_NUMBER: '5' } }
	);
	assert.equal( r.status, 0, r.stderr );
	assert.match( r.stderr, /^::warning::.*files/m );
} );

test( 'CLI prints a notice and passes without a PR number, and fails for a bad one', () => {
	const none = runCli( {}, { env: { PR_NUMBER: '' } } );
	assert.equal( none.status, 0 );
	assert.match( none.stdout + none.stderr, /No pull request/ );
	for ( const bad of [ 'abc', '1; rm -rf /', '12 34', '-1' ] ) {
		const r = runCli( {}, { env: { PR_NUMBER: bad } } );
		assert.equal( r.status, 1, bad );
		assert.match( r.stderr, /^::error::/m );
	}
} );

test( 'CLI fails with an error when the PR cannot be read', () => {
	const r = runCli( {}, { env: { PR_NUMBER: '9' } } );
	assert.equal( r.status, 1 );
	assert.match( r.stderr, /^::error::/m );
} );

test( 'CLI keeps hostile PR text out of the annotations', () => {
	const r = runCli(
		{
			5: {
				title: 'feat: x',
				body: 'Changelog (pro) ::error::boom\u0007 `x` [y](https://evil.example)\nChangelog (a): ::warning::z',
				files: FREE_FILES,
			},
		},
		{ env: { PR_NUMBER: '5' } }
	);
	assert.equal( r.status, 1 );
	for ( const line of r.stderr.split( '\n' ).filter( Boolean ) ) {
		assert.match( line, /^::(error|warning)::/ );
		assert.doesNotMatch( line.slice( 10 ), /::(error|warning)::/ );
	}
	assert.doesNotMatch( r.stderr + r.summary, /[\u0000-\u0009\u000b-\u001f]/ );
} );

test( 'the PR title workflow runs the check on every PR event, with no skips', () => {
	const yml = readFileSync(
		fileURLToPath(
			new URL( '../.github/workflows/pr-title.yml', import.meta.url )
		),
		'utf8'
	)
		// The header comment names what must never be added.
		.replace( /^\s*#.*$/gm, '' );
	assert.match( yml, /changelog-target:\n\s+name: Changelog target/ );
	assert.match( yml, /pull-requests: read/ );
	assert.match( yml, /node bin\/check-changelog-target\.mjs/ );
	assert.doesNotMatch( yml, /^\s*if:/m );
	assert.doesNotMatch( yml, /paths-ignore/ );
} );
