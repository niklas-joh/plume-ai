/**
 * Guards the rule behind the two-job shape of the bot workflows: a job that runs a model
 * over PR content can write nothing and holds no credential beyond the model token.
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';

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
