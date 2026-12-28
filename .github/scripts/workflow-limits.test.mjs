/**
 * Guards the rule behind the two-job shape of the bot workflows: a job that runs a model
 * over PR content can write nothing and holds no credential beyond the model token.
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { spawnSync } from 'node:child_process';
import { parseReview } from './review-publish.mjs';

const read = ( name ) =>
	fs.readFileSync(
		new URL( `../workflows/${ name }`, import.meta.url ),
		'utf8'
	);

// claude.yml is left out on purpose: it only answers people with write access.
const BOT_WORKFLOWS = [
	'claude-code-review.yml',
	'batch-auto-fix.yml',
	'auto-fix-ci.yml',
	'release-summary.yml',
];

/**
 * Jobs of one workflow, by their two-space indented keys.
 *
 * @param {string} text Workflow file.
 * @return {string[]} One block per job.
 */
const jobs = ( text ) =>
	text
		.slice( text.indexOf( '\njobs:' ) )
		.split( /\n(?= {2}[a-zA-Z0-9_-]+:\n)/ )
		.slice( 1 );

for ( const name of BOT_WORKFLOWS ) {
	test( `${ name }: the model job cannot write and has no PAT`, () => {
		const modelJobs = jobs( read( name ) ).filter( ( job ) =>
			job.includes( 'anthropics/claude-code-action@' )
		);
		assert.ok( modelJobs.length > 0 );
		for ( const job of modelJobs ) {
			assert.ok( ! job.includes( 'GH_PAT' ) );
			assert.ok( ! /^\s+[a-z-]+: write$/m.test( job ) );
			assert.ok( job.includes( '\n    permissions:\n' ) );
			assert.ok( job.includes( 'github_token: ${{ github.token }}' ) );
			assert.ok( ! job.includes( 'actions/cache@' ) );
			// The release summary session has no shell, so it cannot write a cache.
			if ( name !== 'release-summary.yml' ) {
				assert.ok( job.includes( '\n    cache-mode: none\n' ) );
			}
		}
	} );
}

test( 'the label workflow runs no model and no PR code', () => {
	const text = read( 'auto-fix-review-issue.yml' );
	assert.ok( ! text.includes( 'anthropics/claude-code-action@' ) );
	assert.ok( ! text.includes( 'actions/checkout' ) );
} );

// The publish jobs hold write tokens, so the branch's files never reach their disk.
for ( const name of [ 'batch-auto-fix.yml', 'auto-fix-ci.yml' ] ) {
	test( `${ name }: the publish job never checks the PR branch out`, () => {
		const publish = jobs( read( name ) ).find( ( job ) =>
			job.startsWith( '  publish:' )
		);
		assert.ok( publish );
		assert.ok(
			! /git (checkout (?!--detach\n)|switch|reset|pull)/.test( publish )
		);
		assert.ok( ! /^\s+ref: /m.test( publish ) );
	} );
}

// The action reads claude_args like a shell command line, so tool rules have to be quoted
// to reach the session as written.
for ( const name of BOT_WORKFLOWS ) {
	test( `${ name }: tool rules reach the session as written`, () => {
		const args = read( name ).match( /^ +claude_args: ".*"$/gm ) ?? [];
		assert.ok( args.length > 0 );
		for ( const line of args ) {
			const unquoted = line
				.replace( /\$\{\{.*?\}\}/g, '' )
				.replace( /'[^']*'/g, '' );
			assert.ok( ! /[()*|&;<>]/.test( unquoted ), line );
		}
	} );
}

// The pull request's own code runs beside the AI key here.
test( 'feature-try.yml: the job that holds the AI key can write nothing', () => {
	const text = read( 'feature-try.yml' );
	const found = jobs( text );
	assert.equal( found.length, 1 );
	const [ job ] = found;
	assert.ok( ! /^\s+[a-z-]+: write$/m.test( text ) );
	assert.ok( job.includes( '\n    permissions:\n' ) );
	assert.ok( job.includes( '\n    cache-mode: none\n' ) );
	assert.ok( job.includes( 'persist-credentials: false' ) );
	assert.ok( job.includes( 'package-manager-cache: false' ) );
	assert.ok( ! job.includes( 'actions/cache@' ) );
	assert.deepEqual(
		[ ...new Set( text.match( /secrets\.[A-Z0-9_]+/g ) ) ],
		[ 'secrets.CLAUDE_API_KEY' ]
	);
	// The step that downloads and builds is not given the key.
	const build = job
		.split( '\n      - name: ' )
		.find( ( step ) => step.startsWith( 'Build the try-out site' ) );
	assert.ok( build && ! build.includes( 'secrets.' ) );
} );

const reviewJob = () =>
	jobs( read( 'claude-code-review.yml' ) ).find( ( job ) =>
		job.startsWith( '  review-session:' )
	);

test( 'the review session is given no tool that writes a file', () => {
	const args = reviewJob().match( /^ +claude_args: ".*"$/m )[ 0 ];
	const [ , allowed ] = args.match( /--allowedTools '([^']*)'/ );
	const [ , refused ] = args.match( /--disallowedTools '([^']*)'/ );
	assert.deepEqual( allowed.split( ',' ), [ 'Read', 'Glob', 'Grep' ] );
	for ( const tool of [ 'Bash', 'Edit', 'Write', 'NotebookEdit' ] ) {
		assert.ok( refused.split( ',' ).includes( tool ), tool );
	}
} );

/**
 * Runs the workflow's own save step over an execution log, as the runner would.
 *
 * @param {Object[]} messages Messages of the session.
 * @return {{status: number, review: ?string}} Exit code and the file the step wrote.
 */
function saveReview( messages ) {
	const step = reviewJob()
		.split( '\n      - name: ' )
		.find( ( s ) => s.startsWith( 'Save the review result\n' ) );
	const script = step.split( '\n        run: |\n' )[ 1 ];
	const temp = fs.mkdtempSync( path.join( os.tmpdir(), 'review-' ) );
	const log = path.join( temp, 'execution.json' );
	fs.writeFileSync( log, JSON.stringify( messages ) );
	const { status } = spawnSync( 'bash', [ '-e', '-c', script ], {
		env: { ...process.env, EXECUTION_FILE: log, RUNNER_TEMP: temp },
	} );
	const file = path.join( temp, 'review-result', 'review.json' );
	const review = fs.existsSync( file )
		? fs.readFileSync( file, 'utf8' )
		: null;
	fs.rmSync( temp, { recursive: true, force: true } );
	return { status, review };
}

const result = ( fields ) => ( {
	type: 'result',
	subtype: 'success',
	is_error: false,
	...fields,
} );

test( 'a review that quotes code reaches the publish job readable', () => {
	const comment = 'Says "hi" and matches `(?<=\\d)`';
	const { status, review } = saveReview( [
		{ type: 'assistant' },
		result( { structured_output: { comment, issues: [] } } ),
	] );
	assert.equal( status, 0 );
	assert.equal( parseReview( review ).comment, comment );
} );

test( 'a session without a usable result fails the review', () => {
	const output = { comment: 'x', issues: [] };
	for ( const messages of [
		[],
		[ { type: 'assistant' } ],
		[ result( {} ) ],
		[ result( { structured_output: 'x' } ) ],
		[ result( { is_error: true, structured_output: output } ) ],
		[ result( { subtype: 'error_max_turns', structured_output: output } ) ],
		[ result( { structured_output: output } ), result( {} ) ],
	] ) {
		const { status } = saveReview( messages );
		assert.notEqual( status, 0, JSON.stringify( messages ) );
	}
} );

/**
 * The shell script of one workflow step, so the real text can be run against stand-ins.
 *
 * @param {string} workflow Workflow file name.
 * @param {string} id       The step's `id`.
 * @return {string} The script.
 */
function stepScript( workflow, id ) {
	const text = read( workflow );
	const from = text.indexOf( `\n        id: ${ id }\n` );
	const start = text.indexOf( '\n        run: |\n', from ) + 1;
	assert.ok( from > 0 && start > 0, `step ${ id } not found` );
	const lines = [];
	for ( const line of text.slice( start ).split( '\n' ).slice( 1 ) ) {
		if ( line !== '' && ! line.startsWith( '          ' ) ) {
			break;
		}
		lines.push( line.slice( 10 ) );
	}
	return lines.join( '\n' );
}

// Answers `gh api <url> ... --jq <filter>` from one JSON file per URL, through real jq.
const GH_STUB = `#!/usr/bin/env bash
url='' filter='.'
while [[ $# -gt 0 ]]; do
	case "$1" in
		repos/*) url="$1" ;;
		--jq) filter="$2"; shift ;;
	esac
	shift
done
case "$url" in
	*/releases\\?*) file=releases.json ;;
	*/pulls/*) file=commits.json ;;
	*/check-runs) sha="\${url%/check-runs}"; file="\${sha##*/}.json" ;;
esac
jq -r "$filter" "$STUB_DIR/$file"
`;

/**
 * Run a step script with a stand-in `gh`, and return the outputs it set.
 *
 * @param {string}                  script Shell script.
 * @param {string}                  dir    Working directory.
 * @param {Object<string, unknown>} files  JSON answers, by file name.
 * @param {Object<string, string>}  env    Extra environment.
 * @return {Object<string, string>} Step outputs.
 */
function runStep( script, dir, files, env ) {
	for ( const [ name, value ] of Object.entries( files ) ) {
		fs.writeFileSync( path.join( dir, name ), JSON.stringify( value ) );
	}
	fs.writeFileSync( path.join( dir, 'gh' ), GH_STUB, { mode: 0o755 } );
	const output = path.join( dir, 'output' );
	fs.writeFileSync( output, '' );
	const run = spawnSync( 'bash', [ '-e', '-c', script ], {
		cwd: dir,
		encoding: 'utf8',
		env: {
			...process.env,
			...env,
			PATH: `${ dir }:${ process.env.PATH }`,
			STUB_DIR: dir,
			GITHUB_OUTPUT: output,
			GITHUB_REPOSITORY: 'owner/repo',
		},
	} );
	assert.equal( run.status, 0, run.stdout + run.stderr );
	return Object.fromEntries(
		fs
			.readFileSync( output, 'utf8' )
			.split( '\n' )
			.filter( Boolean )
			.map( ( line ) => line.split( '=' ) )
	);
}

/**
 * What release.yml decides when semantic-release made nothing new.
 *
 * @param {Array<[string, boolean]>} releases Tag and draft flag, newest first.
 * @return {Object<string, string>} Step outputs.
 */
function releaseOutcome( releases ) {
	const dir = fs.mkdtempSync( path.join( os.tmpdir(), 'release-' ) );
	const git = ( ...args ) =>
		assert.equal(
			spawnSync(
				'git',
				[ '-c', 'user.name=t', '-c', 'user.email=t@t', ...args ],
				{ cwd: dir }
			).status,
			0
		);
	git( 'init', '-q' );
	git( 'commit', '-q', '--allow-empty', '-m', 'x' );
	for ( const [ tag ] of releases ) {
		git( 'tag', tag );
	}
	fs.mkdirSync( path.join( dir, '.github/scripts' ), { recursive: true } );
	fs.copyFileSync(
		new URL( './latest-release.sh', import.meta.url ),
		path.join( dir, '.github/scripts/latest-release.sh' )
	);
	return runStep(
		stepScript( 'release.yml', 'outcome' ),
		dir,
		{
			'releases.json': releases.map( ( [ tag, draft ] ) => ( {
				tag_name: tag,
				draft,
			} ) ),
		},
		{ BEFORE: releases[ 0 ][ 0 ], RELEASE_OUTCOME: 'success' }
	);
}

test( 'a draft left by a failed release is finished by the next run', () => {
	assert.deepEqual(
		releaseOutcome( [
			[ 'v2.10.0', true ],
			[ 'v2.9.0', false ],
		] ),
		{ published: 'true', tag: 'v2.10.0' }
	);
} );

test( 'a draft older than a published release is never published', () => {
	assert.deepEqual(
		releaseOutcome( [
			[ 'v2.10.0', false ],
			[ 'v2.9.0', true ],
		] ),
		{ published: 'false' }
	);
} );

/**
 * Whether a push needs a new live test run.
 *
 * @param {Array<Array<string|null>>} commits Live test conclusions of each commit, oldest first.
 * @return {string} 'true' or 'false'.
 */
function liveRunNeeded( commits ) {
	const files = {
		'commits.json': commits.map( ( _, i ) => ( { sha: `c${ i }` } ) ),
	};
	commits.forEach( ( runs, i ) => {
		files[ `c${ i }.json` ] = {
			check_runs: runs.map( ( conclusion ) => ( { conclusion } ) ),
		};
	} );
	return runStep(
		stepScript( 'pr-checks.yml', 'look' ),
		fs.mkdtempSync( path.join( os.tmpdir(), 'live-' ) ),
		files,
		{ PR_NUMBER: '1', CHECK_NAME: 'Live', REPO: 'owner/repo' }
	).needed;
}

test( 'an earlier live test pass counts only while nothing newer finished otherwise', () => {
	assert.equal(
		liveRunNeeded( [ [ 'success' ], [ 'skipped' ], [] ] ),
		'false'
	);
	for ( const newest of [ 'failure', 'timed_out', 'cancelled' ] ) {
		assert.equal(
			liveRunNeeded( [ [ 'success' ], [ newest ] ] ),
			'true',
			newest
		);
	}
} );

test( 'release checks: the job that runs downloaded themes and plugins cannot reach the release', () => {
	const text = read( 'release-checks.yml' );
	const [ job ] = jobs( text ).filter( ( block ) =>
		block.includes( 'tests/Compat/run.mjs' )
	);
	assert.ok( job.includes( '\n    cache-mode: none\n' ) );
	assert.ok( job.includes( 'package-manager-cache: false' ) );
	assert.ok( job.includes( 'persist-credentials: false' ) );
	assert.ok( ! job.includes( 'actions/cache@' ) );
	assert.ok( ! job.includes( 'secrets.' ) );
	assert.ok( ! job.includes( 'permissions:' ) );
	assert.ok( text.includes( '\npermissions:\n  contents: read\n' ) );
} );

test( 'the Pro zip sent to Freemius is built in the upload run, never taken from a release run', () => {
	const upload = read( 'freemius-upload.yml' );
	assert.ok( ! upload.includes( 'run_id:' ) );
	assert.ok( ! upload.includes( 'release.yml/runs' ) );
	assert.ok( upload.includes( 'gh run download "$GITHUB_RUN_ID"' ) );
} );

test( 'release checks: no job is skipped when release.yml calls them', () => {
	// A skipped job here can skip the release and the Worker deploy that come after.
	const conditions = read( 'release-checks.yml' ).match( /^ {4}if: .*$/gm );
	for ( const condition of conditions ) {
		assert.equal(
			condition,
			"    if: github.event_name != 'pull_request'"
		);
	}
} );
