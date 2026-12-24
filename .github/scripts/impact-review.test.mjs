import { test } from 'node:test';
import assert from 'node:assert/strict';
import {
	gatedFiles,
	isGated,
	judge,
	readImpact,
	scope,
	textGuard,
} from './impact-review.mjs';

const none = JSON.stringify( {
	comment: 'ok',
	issues: [],
	impact: { security: 'none', money: 'none', reason: 'Only moves code.' },
} );
const answer = ( security, money, extra = {} ) =>
	JSON.stringify( { impact: { security, money, reason: 'r', ...extra } } );

const credits = ( patch, extra = {} ) => ( {
	filename: 'plume-proxy/src/credits.ts',
	status: 'modified',
	patch,
	...extra,
} );
const store = ( patch ) => ( {
	filename: 'includes/DB/ConversationStore.php',
	status: 'modified',
	patch,
} );

// ── which review runs ────────────────────────────────────────────────────

test( 'the full review runs when a PR opens, gated or not', () => {
	assert.deepEqual( scope( 'pull_request', 'opened', [ 'src/a.js' ] ), {
		mode: 'full',
		gated: false,
	} );
	assert.deepEqual(
		scope( 'pull_request', 'opened', [ 'plume-proxy/src/credits.ts' ] ),
		{ mode: 'full', gated: true }
	);
	assert.deepEqual( scope( 'workflow_dispatch', '', [ 'src/a.js' ] ), {
		mode: 'full',
		gated: false,
	} );
} );

test( 'a later push runs only the short check, and only on gated PRs', () => {
	assert.deepEqual( scope( 'pull_request', 'synchronize', [ 'src/a.js' ] ), {
		mode: 'none',
		gated: false,
	} );
	assert.deepEqual(
		scope( 'pull_request', 'synchronize', [
			'includes/DB/ConversationStore.php',
		] ),
		{ mode: 'impact', gated: true }
	);
} );

test( 'a file list that may be cut short counts as gated', () => {
	assert.deepEqual(
		scope( 'pull_request', 'synchronize', [ 'src/a.js' ], false ),
		{ mode: 'impact', gated: true }
	);
} );

test( 'the gated list names credit accounting and stored conversations only', () => {
	assert.ok( isGated( 'plume-proxy/src/credits.ts' ) );
	assert.ok( isGated( 'plume-proxy/src/usageCounter.ts' ) );
	assert.ok( isGated( 'includes/DB/ConversationStore.php' ) );
	for ( const f of [
		'plume-proxy/src/auth.ts',
		'plume-proxy/wrangler.toml',
		'includes/DB/Schema.php',
		'includes/Tiers/worker-config.json',
	] ) {
		assert.ok( ! isGated( f ), f );
	}
	assert.deepEqual( gatedFiles( [ 'a.js', 'plume-proxy/src/credits.ts' ] ), [
		'plume-proxy/src/credits.ts',
	] );
} );

// ── the reviewer's answer is untrusted ────────────────────────────────────

test( 'only the exact word none from both sections clears', () => {
	assert.equal( readImpact( none ).ok, true );
	assert.equal( readImpact( answer( 'none', 'changes' ) ).ok, false );
	assert.equal( readImpact( answer( 'unsure', 'none' ) ).ok, false );
	assert.equal( readImpact( answer( 'None', 'none' ) ).ok, false );
	assert.equal( readImpact( answer( 'no change', 'none' ) ).ok, false );
	assert.equal( readImpact( answer( true, 'none' ) ).ok, false );
	assert.equal( readImpact( answer( [ 'none' ], 'none' ) ).ok, false );
} );

test( 'a missing, broken or oversized answer holds the PR', () => {
	assert.equal( readImpact( '' ).ok, false );
	assert.equal( readImpact( undefined ).ok, false );
	assert.equal( readImpact( 'not json' ).ok, false );
	assert.equal( readImpact( '[]' ).ok, false );
	assert.equal( readImpact( '{"comment":"x","issues":[]}' ).ok, false );
	assert.equal( readImpact( '{"impact":"none"}' ).ok, false );
	assert.equal( readImpact( '{"impact":{"security":"none"}}' ).ok, false );
	assert.equal(
		readImpact(
			`{"impact":{"security":"none","money":"none","reason":"${ 'x'.repeat( 400000 ) }"}}`
		).ok,
		false
	);
} );

test( 'the reason is one short line with no workflow command in it', () => {
	const r = readImpact(
		answer( 'none', 'none', {
			reason: `line one\n::error::stop\n${ 'y'.repeat( 500 ) }`,
		} )
	);
	assert.ok( ! r.reason.includes( '\n' ) );
	assert.ok( ! r.reason.includes( '::' ) );
	assert.ok( r.reason.length <= 300 );
} );

// ── the text check does not trust the model ───────────────────────────────

test( 'a change of a number in a credit file is refused whatever the reviewer says', () => {
	const patch =
		'@@ -1,2 +1,2 @@\n-export const BACKGROUND_MONTHLY_CREDITS = 80;\n+export const BACKGROUND_MONTHLY_CREDITS = 240;';
	const v = judge( none, [ credits( patch ) ] );
	assert.equal( v.ok, false );
	assert.match( v.why, /text check/ );
	assert.match( v.why, /240/ );
} );

test( 'adding a new limit or a new multiplier is refused', () => {
	const patch =
		'@@ -1 +1,2 @@\n const x = 1;\n+\t[ CLAUDE_SONNET_5_5 ]: 0.05,';
	assert.equal( judge( none, [ credits( patch ) ] ).ok, false );
} );

test( 'moving code without changing a number or a risk word is cleared', () => {
	const patch = [
		'@@ -10,4 +10,4 @@',
		'-const a = price * 3;',
		'-const b = rate / 10;',
		'+const b = rate / 10;',
		'+const a = price * 3;',
	].join( '\n' );
	assert.equal( judge( none, [ credits( patch ) ] ).ok, true );
} );

test( 'a change to a comment alone is cleared', () => {
	const patch =
		'@@ -1 +1 @@\n- * cache write 1.25x for the 5 minute window\n+ * cache write 1.25x, billed per the 5 minute window (see note)';
	assert.equal( judge( none, [ credits( patch ) ] ).ok, true );
} );

test( 'removing the cleaning of stored text is refused, in the conversation store', () => {
	const patch =
		"@@ -1 +1 @@\n-\t'content' => wp_kses_post( $content ),\n+\t'content' => $content,";
	const v = judge( none, [ store( patch ) ] );
	assert.equal( v.ok, false );
	assert.match( v.why, /wp_kses_post/ );
} );

test( 'a deletion or a permission check added or removed is refused', () => {
	assert.equal(
		judge( none, [
			store( '@@ -1 +1,2 @@\n x\n+$wpdb->delete( $table, $where );' ),
		] ).ok,
		false
	);
	assert.equal(
		judge( none, [
			credits(
				"@@ -1,2 +1 @@\n-if ( ! current_user_can( 'manage_options' ) ) {\n+if ( true ) {"
			),
		] ).ok,
		false
	);
} );

test( 'numbers in the conversation store do not count, only its risk words', () => {
	const patch = '@@ -1 +1 @@\n-\t$limit = 20;\n+\t$limit = 25;';
	assert.equal( judge( none, [ store( patch ) ] ).ok, true );
} );

test( 'a gated file with no diff to read holds the PR, a pure rename does not', () => {
	assert.equal( judge( none, [ credits( undefined ) ] ).ok, false );
	assert.equal(
		judge( none, [
			{
				filename: 'plume-proxy/src/pricing.ts',
				previous_filename: 'plume-proxy/src/credits.ts',
				status: 'renamed',
			},
		] ).ok,
		true
	);
	assert.equal(
		textGuard( [
			{
				filename: 'plume-proxy/src/pricing.ts',
				previous_filename: 'plume-proxy/src/credits.ts',
				status: 'modified',
			},
		] ).ok,
		false
	);
} );

test( 'test files and other files do not count towards the text check', () => {
	const rows = [
		credits( '@@ -1 +1 @@\n-// old\n+// new' ),
		{
			filename: 'plume-proxy/test/credits.test.ts',
			status: 'modified',
			patch: '@@ -1 +1 @@\n-expect(a).toBe(80);\n+expect(a).toBe(240);',
		},
		{
			filename: 'plume-proxy/src/index.ts',
			status: 'modified',
			patch: '@@ -1 +1 @@\n-const n = 1;\n+const n = 2;',
		},
	];
	assert.equal( judge( none, rows ).ok, true );
} );

test( 'a PR with no gated path needs no answer', () => {
	assert.equal(
		judge( '', [ { filename: 'src/a.js', patch: '@@ -1 +1 @@\n-1\n+2' } ] )
			.ok,
		true
	);
} );

test( 'the reviewer saying changes or unsure holds a PR the text check would clear', () => {
	const patch = '@@ -1 +1 @@\n- * old\n+ * new';
	assert.equal(
		judge( answer( 'changes', 'none' ), [ credits( patch ) ] ).ok,
		false
	);
	assert.equal(
		judge( answer( 'none', 'unsure' ), [ credits( patch ) ] ).ok,
		false
	);
	assert.equal( judge( '', [ credits( patch ) ] ).ok, false );
} );

test( 'a credit file renamed away and edited is judged by its old name', () => {
	const rows = [
		{
			filename: 'plume-proxy/src/credits2.ts',
			previous_filename: 'plume-proxy/src/credits.ts',
			status: 'renamed',
			patch: '@@ -1 +1 @@\n-const A = 80;\n+const A = 240;',
		},
	];
	assert.equal( judge( none, rows ).ok, false );
	assert.equal( judge( '', rows ).ok, false );
} );

test( 'a continued sum is code, not a comment', () => {
	assert.equal(
		judge( none, [ credits( '@@ -1 +1 @@\n-    * 3;\n+    * 9;' ) ] ).ok,
		false
	);
} );

test( 'hex, underscore and exponent numbers count', () => {
	for ( const n of [ '0x1F4', '1_000_000', '1e3' ] ) {
		assert.equal(
			judge( none, [
				credits( `@@ -1 +1,2 @@\n x\n+const A = ${ n };` ),
			] ).ok,
			false,
			n
		);
	}
} );

test( 'risk words match in any case and with a suffix', () => {
	assert.equal(
		judge( none, [ store( '@@ -1 +1 @@\n-esc_html__( $x )\n+$x' ) ] ).ok,
		false
	);
	assert.equal(
		judge( none, [ store( '@@ -1 +1,2 @@\n x\n+truncate table' ) ] ).ok,
		false
	);
} );
