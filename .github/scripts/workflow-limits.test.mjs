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
		}
	} );
}

test( 'the label workflow runs no model and no PR code', () => {
	const text = read( 'auto-fix-review-issue.yml' );
	assert.ok( ! text.includes( 'anthropics/claude-code-action@' ) );
	assert.ok( ! text.includes( 'actions/checkout' ) );
} );

test( 'jobs that hold credentials restore no Actions cache', () => {
	for ( const name of [
		'release.yml',
		'deploy-proxy.yml',
		'freemius-upload.yml',
		'merge-gate.yml',
	] ) {
		assert.ok(
			! /actions\/cache@|^\s+cache: /m.test( read( name ) ),
			name
		);
	}
} );
