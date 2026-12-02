import { test } from 'node:test';
import assert from 'node:assert/strict';
import { evaluate, REQUIRED_CHECKS } from './merge-gate.mjs';

const base = {
	draft: false,
	author: 'niklas-joh',
	labels: [ 'risk:t1' ],
	files: [ 'includes/Modules/Seo/SeoModule.php' ],
	review: 'success',
	blocking: [],
	ci: Object.fromEntries( REQUIRED_CHECKS.map( ( c ) => [ c, 'success' ] ) ),
};
const run = ( over ) => evaluate( { ...base, ...over } );

test( 'T1 with completed review and no blockers passes and auto-merges', () => {
	const v = run( {} );
	assert.equal( v.state, 'success' );
	assert.equal( v.autoMerge, true );
	assert.equal( v.tier, 't1' );
} );

test( 'draft is pending', () => {
	assert.equal( run( { draft: true } ).state, 'pending' );
} );

test( 'missing or duplicate risk label fails', () => {
	assert.equal( run( { labels: [] } ).state, 'failure' );
	assert.equal(
		run( { labels: [ 'risk:t0', 'risk:t1' ] } ).state,
		'failure'
	);
} );

test( 'dependabot defaults to T0', () => {
	const v = run( {
		author: 'dependabot[bot]',
		labels: [],
		files: [ 'composer.lock' ],
		review: 'missing',
	} );
	assert.equal( v.state, 'success' );
	assert.equal( v.tier, 't0' );
} );

test( 'sensitive paths require T2', () => {
	for ( const f of [
		'plume-proxy/src/http.ts',
		'plume-proxy/wrangler.toml',
		'includes/Payments/Checkout.php',
		'includes/DB/Schema.php',
		'.github/workflows/ci.yml',
		'.github/scripts/merge-gate.mjs',
		'uninstall.php',
		'.releaserc.json',
		'plume-pro/includes/Licensing/Freemius.php',
		'plume-pro/composer.json',
		'includes/Licensing/LicenceCheck.php',
		'plume-proxy/src/webhooks/freemius.ts',
		'.claude/CLAUDE.md',
		'CLAUDE.md',
		'.claude/rules/autonomy-policy.md',
		'.claude/personas/engineering-manager.md',
		'.claude/settings.json',
	] ) {
		const v = run( { files: [ f ] } );
		assert.equal( v.state, 'failure', f );
		assert.match( v.description, /T2 required/, f );
	}
} );

test( 'embedded agent roles and docs outside the gate rules stay T1', () => {
	for ( const f of [
		'.claude/agents/wordpress-coder.md',
		'.claude/commands/brainstorming.md',
		'docs/CLAUDE.md',
		'GEMINI.md',
	] ) {
		assert.equal( run( { files: [ f ] } ).state, 'success', f );
	}
} );

test( 'T2 and needs-owner are held, never auto-merged', () => {
	for ( const labels of [ [ 'risk:t2' ], [ 'risk:t1', 'needs-owner' ] ] ) {
		const v = run( { labels, files: [ 'plume-proxy/src/credits.ts' ] } );
		assert.equal( v.state, 'failure' );
		assert.equal( v.autoMerge, false );
	}
	assert.match(
		run( { labels: [ 'risk:t2' ] } ).description,
		/Held for the owner/
	);
} );

test( 'agent:blocked is held', () => {
	assert.equal(
		run( { labels: [ 'risk:t0', 'agent:blocked' ] } ).state,
		'failure'
	);
} );

test( 'review missing is pending, review failed is failure', () => {
	assert.equal( run( { review: 'missing' } ).state, 'pending' );
	assert.equal( run( { review: 'failure' } ).state, 'failure' );
} );

test( 'lockfile-only PR does not need the review', () => {
	assert.equal(
		run( {
			labels: [ 'risk:t0' ],
			files: [ 'package-lock.json' ],
			review: 'missing',
		} ).state,
		'success'
	);
} );

test( 'open blocking review issues fail', () => {
	const v = run( { blocking: [ 12, 13 ] } );
	assert.equal( v.state, 'failure' );
	assert.match( v.description, /#12, #13/ );
} );

test( 'description fits the 140-char status limit', () => {
	const v = run( {
		blocking: Array.from( { length: 60 }, ( _, i ) => 1000 + i ),
	} );
	assert.ok( v.description.length <= 140 );
} );

test( 'CI failure fails, CI still running is pending', () => {
	const failed = run( { ci: { ...base.ci, PHPUnit: 'failure' } } );
	assert.equal( failed.state, 'failure' );
	assert.match( failed.description, /PHPUnit/ );
	assert.equal(
		run( { ci: { ...base.ci, PHPCS: 'pending' } } ).state,
		'pending'
	);
	assert.equal( run( { ci: {} } ).state, 'pending' );
} );
