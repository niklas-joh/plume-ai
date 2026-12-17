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

// The Plan line: the second signal, between a tag on the line and the files.
test( 'a Plan decides where an untagged line goes, and the summary names the signal', () => {
	for ( const [ plan, where ] of [
		[ 'free', /goes to Plume AI:/ ],
		[ 'pro', /goes to Plume Pro:/ ],
		[ 'both', /goes to Plume AI and Plume Pro:/ ],
	] ) {
		const r = check(
			'feat: x',
			`Changelog: A note.\nPlan: ${ plan }`,
			plan === 'free' ? FREE_FILES : BOTH_FILES
		);
		assert.deepEqual( r.errors, [], plan );
		assert.match( r.lines.join( '\n' ), where, plan );
		assert.match( r.lines.join( '\n' ), /decided by the Plan line/, plan );
	}
} );

test( 'the summary says a tag decided it, and the files decided it when there is no Plan', () => {
	const tagged = check(
		'feat: x',
		'Changelog (pro): A note.\nPlan: free',
		FREE_FILES
	);
	assert.match( tagged.lines.join( '\n' ), /goes to Plume Pro:/ );
	assert.match( tagged.lines.join( '\n' ), /decided by the line tag/ );
	const files = check( 'feat: x', 'Changelog: A note.', PRO_FILES );
	assert.match( files.lines.join( '\n' ), /goes to Plume Pro:/ );
	assert.match( files.lines.join( '\n' ), /decided by the changed files/ );
} );

test( 'a Plan makes a PR that changes both plugins clear, so it passes with no tag', () => {
	const r = check( 'feat: x', 'Changelog: A note.\nPlan: both', BOTH_FILES );
	assert.deepEqual( r.errors, [] );
	// The old rule still holds with no Plan, and its message now names the Plan too.
	const old = check( 'feat: x', 'Changelog: A note.', BOTH_FILES );
	assert.equal( old.errors.length, 1 );
	assert.equal(
		old.errors[ 0 ],
		'This PR changes files that ship in both Plume AI and Plume Pro. Set `Plan:` to free, pro or both, or start the line with `Changelog (free):`, `Changelog (pro):` or `Changelog (both):`.'
	);
	// A blank Plan is no Plan.
	assert.equal(
		check( 'feat: x', 'Changelog: A note.\nPlan:', BOTH_FILES ).errors
			.length,
		1
	);
} );

test( 'a Plan or a tag never asks for the files, unless a warning needs them', () => {
	for ( const body of [
		'Changelog: A note.\nPlan: pro',
		'Changelog: A note.\nPlan: both',
		'Changelog: A note.\nPlan: internal',
		'Changelog (free): A note.\nPlan: free',
	] ) {
		let asked = 0;
		checkPr( {
			title: 'feat: x',
			body,
			files: () => {
				asked++;
				return null;
			},
		} );
		assert.equal( asked, 0, body );
	}
} );

test( 'an invalid Plan fails and names the four allowed values', () => {
	for ( const plan of [ 'paid', 'free or pro', 'free, pro', 'none' ] ) {
		const r = check( 'docs: x', `Plan: ${ plan }`, null );
		assert.equal( r.errors.length, 1, plan );
		assert.match( r.errors[ 0 ], /Plan value/, plan );
		assert.match(
			r.errors[ 0 ],
			/exactly one of free, pro, both or internal/,
			plan
		);
	}
	// It fails whatever else the PR says, and the older rules still describe the rest.
	const r = check(
		'feat: x',
		'Changelog: A note.\nPlan: sometimes',
		PRO_FILES
	);
	assert.equal( r.errors.length, 1 );
	assert.match( r.lines.join( '\n' ), /goes to Plume Pro:/ );
	assert.match( r.lines.join( '\n' ), /decided by the changed files/ );
} );

test( 'a missing or blank Plan is never an error or a warning of its own', () => {
	for ( const body of [
		'Changelog: A note.',
		'Changelog: A note.\nPlan:',
	] ) {
		const r = check( 'feat: x', body, FREE_FILES );
		assert.deepEqual( r.errors, [] );
		assert.deepEqual( r.warnings, [] );
	}
	// The template's own comment, with its examples, is ignored.
	const r = check(
		'feat: x',
		'Changelog: A note.\n## Plan and social\n<!-- Plan: pro\nPlan: nonsense -->\nPlan:\n',
		FREE_FILES
	);
	assert.deepEqual( r.errors, [] );
	assert.deepEqual( r.warnings, [] );
} );

test( 'Plan: internal with a filled Changelog line warns that it is not published', () => {
	const r = check(
		'fix: x',
		'Changelog: A note.\nPlan: internal',
		FREE_FILES
	);
	assert.deepEqual( r.errors, [] );
	assert.equal( r.warnings.length, 1 );
	assert.match(
		r.warnings[ 0 ],
		/Plan says internal, so this Changelog line is not published/
	);
	assert.match( r.lines.join( '\n' ), /not published: A note\./ );
	assert.match( r.lines.join( '\n' ), /Plan line, which says internal/ );
	// Changelog: none and no line say the same thing, so they do not warn.
	for ( const body of [
		'Changelog: none\nPlan: internal',
		'Plan: internal',
	] ) {
		const quiet = check( 'docs: x', body, FREE_FILES );
		assert.deepEqual( quiet.errors, [], body );
		assert.deepEqual( quiet.warnings, [], body );
	}
	// A tag on the line wins over an internal Plan, so there is nothing to warn about.
	const tagged = check(
		'fix: x',
		'Changelog (free): A note.\nPlan: internal',
		FREE_FILES
	);
	assert.deepEqual( tagged.warnings, [] );
} );

test( 'a feat PR with Plan: internal and no line warns that nothing is published', () => {
	const r = check( 'feat: x', 'Plan: internal', FREE_FILES );
	assert.deepEqual( r.errors, [] );
	assert.equal( r.warnings.length, 1 );
	assert.match(
		r.warnings[ 0 ],
		/Plan says internal, so nothing is published/
	);
} );

test( 'Plan: free warns when the PR changes Plume Pro files and no line has a tag', () => {
	for ( const files of [ PRO_FILES, BOTH_FILES ] ) {
		const r = check( 'feat: x', 'Changelog: A note.\nPlan: free', files );
		assert.deepEqual( r.errors, [] );
		assert.equal( r.warnings.length, 1 );
		assert.match(
			r.warnings[ 0 ],
			/Plan says free.*Plume Pro.*Plan: both/
		);
	}
	// Also with no line at all, since the title would go to Plume AI only.
	assert.equal(
		check( 'feat: x', 'Plan: free', PRO_FILES ).warnings.length,
		2
	);
	// Not with free files, a tag, files that cannot be read, or files that Pro does not ship.
	for ( const [ body, files ] of [
		[ 'Changelog: A note.\nPlan: free', FREE_FILES ],
		[ 'Changelog (free): A note.\nPlan: free', BOTH_FILES ],
		[ 'Changelog: A note.\nPlan: free', null ],
		[ 'Changelog: A note.\nPlan: free', [ 'plume-pro/tests/ATest.php' ] ],
	] ) {
		const r = check( 'feat: x', body, files );
		assert.deepEqual( r.warnings, [], body );
	}
	// The other Plans never warn about files: the owner has said what the PR is.
	for ( const plan of [ 'pro', 'both', 'internal' ] ) {
		const r = check(
			'feat: x',
			`Changelog: none\nPlan: ${ plan }`,
			BOTH_FILES
		);
		assert.deepEqual( r.warnings, [], plan );
	}
} );

test( 'with no line, the title warning names where the Plan sends the title', () => {
	for ( const [ plan, where ] of [
		[ 'free', /in the Plume AI readme/ ],
		[ 'pro', /in the Plume Pro readme/ ],
		[ 'both', /in the Plume AI and Plume Pro readme/ ],
	] ) {
		const r = check( 'feat: x', `Plan: ${ plan }`, FREE_FILES );
		assert.match( r.warnings.join( '\n' ), where, plan );
	}
	// Without a Plan the files decide, as before.
	assert.match(
		check( 'feat: x', '', PRO_FILES ).warnings.join( '\n' ),
		/in the Plume Pro readme/
	);
} );

test( 'a Plan of pro or both on a chore PR with no line warns that Plume Pro gets nothing', () => {
	for ( const plan of [ 'pro', 'both' ] ) {
		const r = check( 'chore(pro): x', `Plan: ${ plan }`, PRO_FILES );
		assert.deepEqual( r.errors, [] );
		assert.equal( r.warnings.length, 1, plan );
		assert.match( r.warnings[ 0 ], /Plan says this PR is for Plume Pro/ );
	}
	assert.deepEqual(
		check( 'chore: x', 'Plan: free', PRO_FILES ).warnings.length,
		1 // Only the free-on-Pro-files warning.
	);
} );

test( 'hostile Plan text is sanitised in every message', () => {
	const body = [
		'Plan: ::error::boom\u0007\u001b[31m [x](https://evil.example) `code` <img src=x>',
		'Changelog: A note.',
	].join( '\n' );
	const r = check( 'feat: x', body, FREE_FILES );
	const all = [ ...r.errors, ...r.warnings, ...r.lines ].join( '\n' );
	assert.equal( r.errors.length, 1 );
	assert.doesNotMatch( all, /[\u0000-\u0009\u000b-\u001f\u007f]/ );
	assert.doesNotMatch( all, /^::/m );
	assert.doesNotMatch( all, /\[x\]|<img|`code`|https:/ );
	assert.ok( r.errors[ 0 ].length < 200, r.errors[ 0 ] );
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

test( 'CLI fails for an invalid Plan, naming the four values, and keeps hostile text out', () => {
	const r = runCli(
		{
			5: {
				title: 'feat: x',
				body: 'Changelog: A note.\nPlan: ::error::boom\u0007 [x](https://evil.example)',
				files: FREE_FILES,
			},
		},
		{ env: { PR_NUMBER: '5' } }
	);
	assert.equal( r.status, 1 );
	assert.match( r.stderr, /^::error::The Plan value/m );
	assert.match( r.stderr, /free, pro, both or internal/ );
	assert.doesNotMatch( r.stderr, /[\u0000-\u0009\u000b-\u001f\u007f]/ );
	assert.doesNotMatch( r.stderr, /^::error::boom/m );
	assert.doesNotMatch( r.stderr + r.summary, /\]\(|https:|[`<>]/ );
} );

test( 'CLI passes a Plan: both PR that changes both plugins and says which signal decided', () => {
	const r = runCli(
		{
			5: {
				title: 'feat: x',
				body: 'Changelog: A note.\nPlan: both',
				files: BOTH_FILES,
			},
		},
		{ env: { PR_NUMBER: '5' } }
	);
	assert.equal( r.status, 0, r.stderr );
	assert.match( r.summary, /goes to Plume AI and Plume Pro: A note\./ );
	assert.match( r.summary, /decided by the Plan line/ );
} );

test( 'CLI warns, and still passes, for Plan: internal with a Changelog line', () => {
	const r = runCli(
		{
			5: {
				title: 'fix: x',
				body: 'Changelog: A note.\nPlan: internal',
				files: FREE_FILES,
			},
		},
		{ env: { PR_NUMBER: '5' } }
	);
	assert.equal( r.status, 0, r.stderr );
	assert.match( r.stderr, /^::warning::Plan says internal/m );
	assert.match( r.summary, /not published: A note\./ );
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
