import { test } from 'node:test';
import assert from 'node:assert/strict';
import {
	ASK_STEP,
	JOB,
	SITES,
	decide,
	scenarios,
	siteOptions,
} from './feature-try.mjs';

const current = { runId: 9, attempt: 1 };
const job = ( runId, conclusion, ask = conclusion, attempt = 1 ) => ( {
	name: JOB,
	run_id: runId,
	run_attempt: attempt,
	conclusion,
	steps: [ { name: ASK_STEP, status: 'completed', conclusion: ask } ],
} );

test( 'a first try asks the AI', () => {
	assert.equal( decide( [], current ), 'run' );
} );

test( 'after a pass the AI is not asked again', () => {
	assert.equal( decide( [ job( 1, 'success' ) ], current ), 'done' );
} );

test( 'one failed try allows one more, two stop it', () => {
	assert.equal( decide( [ job( 1, 'failure' ) ], current ), 'run' );
	assert.equal(
		decide( [ job( 1, 'failure' ), job( 2, 'cancelled' ) ], current ),
		'spent'
	);
} );

test( 'a re-run of the same run counts its earlier attempts', () => {
	const earlier = [
		job( 9, 'failure', 'failure', 1 ),
		job( 9, 'failure', 'failure', 2 ),
	];
	assert.equal( decide( earlier, { runId: 9, attempt: 3 } ), 'spent' );
} );

test( 'a run that never reached the AI does not count', () => {
	const setUpFailed = job( 1, 'failure', 'skipped' );
	assert.equal(
		decide( [ setUpFailed, setUpFailed, setUpFailed ], current ),
		'run'
	);
} );

test( 'a try that asked the AI and then failed the key check did not pass', () => {
	assert.equal(
		decide( [ job( 1, 'failure', 'success' ) ], current ),
		'run'
	);
} );

test( 'a run that passed without asking is not the try', () => {
	assert.equal(
		decide( [ job( 1, 'success', 'skipped' ) ], current ),
		'run'
	);
} );

test( 'only added or changed scenarios are tried', () => {
	const files = [
		{ filename: 'tests/FeatureTry/add-section.js', status: 'added' },
		{ filename: 'tests/FeatureTry/old.js', status: 'removed' },
		{ filename: 'tests/FeatureTry/README.md', status: 'added' },
		{ filename: 'src/index.js', status: 'modified' },
	];
	assert.deepEqual( scenarios( files ), [
		'tests/FeatureTry/add-section.js',
	] );
} );

test( 'a scenario name that could break the command line is refused', () => {
	for ( const filename of [
		'tests/FeatureTry/a b.js',
		'tests/FeatureTry/deeper/a.js',
	] ) {
		assert.throws( () => scenarios( [ { filename, status: 'added' } ] ) );
	}
} );

test( 'a scenario keeps the usual site and limit unless it has its own', () => {
	assert.deepEqual( siteOptions( [ 'tests/FeatureTry/post-draft.js' ] ), [] );
	assert.deepEqual( siteOptions( [] ), [] );
} );

test( 'a scenario with a site of its own is tried alone', () => {
	const own = Object.keys( SITES )[ 0 ];
	assert.deepEqual( siteOptions( [ own ] ), SITES[ own ] );
	assert.throws( () =>
		siteOptions( [ own, 'tests/FeatureTry/post-draft.js' ] )
	);
} );
