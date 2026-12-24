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

// The impact review decides whether the owner is taken out of a credit or conversation
// change, so the jobs that feed it must stay unable to write, run no model and no PR code,
// and read their scripts from the default branch.
test( 'claude-code-review.yml: the impact jobs run no model, no PR code and cannot write', () => {
	const text = read( 'claude-code-review.yml' );
	for ( const name of [ 'scope', 'impact-verdict' ] ) {
		const job = jobs( text ).find( ( j ) =>
			j.startsWith( `  ${ name }:` )
		);
		assert.ok( job, name );
		assert.ok( ! job.includes( 'anthropics/claude-code-action@' ), name );
		assert.ok( ! job.includes( 'GH_PAT' ), name );
		assert.ok( ! job.includes( 'secrets.' ), name );
		assert.ok( ! /^\s+[a-z-]+: write$/m.test( job ), name );
		assert.ok( job.includes( '\n    permissions:\n' ), name );
		assert.ok(
			job.includes(
				'ref: ${{ github.event.repository.default_branch }}'
			),
			name
		);
		assert.ok( job.includes( 'sparse-checkout: .github/scripts' ), name );
		assert.ok(
			! /run: .*\$\{\{ *github\.event\.pull_request\.(title|body)/.test(
				job
			),
			name
		);
	}
} );

test( 'claude-code-review.yml: only the full review files issues and queues auto-fix', () => {
	const text = read( 'claude-code-review.yml' );
	assert.match( text, /types: \[opened, synchronize\]/ );
	const publish = jobs( text ).find( ( j ) =>
		j.startsWith( '  claude-review:' )
	);
	assert.ok( publish.includes( "needs.scope.outputs.mode == 'full'" ) );
	const verdict = jobs( text ).find( ( j ) =>
		j.startsWith( '  impact-verdict:' )
	);
	assert.ok( ! verdict.includes( 'review-publish' ) );
	assert.ok( ! verdict.includes( 'repository_dispatch' ) );
	assert.ok( ! verdict.includes( 'dispatches' ) );
	// A missing review must fail this job, never make it look skipped.
	assert.ok( verdict.includes( "needs.scope.outputs.gated == 'true'" ) );
	assert.ok( ! verdict.includes( 'continue-on-error' ) );
} );
