// Unit tests for pr-screenshots.mjs. Run: node --test .github/scripts/pr-screenshots.test.mjs
/* eslint-disable no-bitwise -- PNG encoding: filter arithmetic and test patterns. */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { spawnSync } from 'node:child_process';
import { createHash } from 'node:crypto';
import { fileURLToPath } from 'node:url';
import zlib from 'node:zlib';

import {
	normaliseScreens,
	parseShotPath,
	isPng,
	diffShots,
	isChangedRow,
	countMissing,
	filesToPush,
	rawUrl,
	escapeText,
	envDifferences,
	renderComment,
	buildSlides,
	foldersToPrune,
	touchesScreens,
	main,
	galleryPageUrl,
	installGalleryViewer,
	normaliseEnv,
	normaliseManifest,
	readResults,
	renderSummary,
	collectShots,
	openStore,
	crc32,
	decodePng,
	pixelDiff,
	compareImages,
	coversViewport,
	EDGE_BUDGET,
	SPECKLE_BUDGET,
	MAX_BOXES,
	readVerifiedPng,
	makeShotComparer,
	MAX_PNG_BYTES,
	STORE_BRANCH,
} from './pr-screenshots.mjs';

const here = path.dirname( fileURLToPath( import.meta.url ) );
const REAL_DEF = normaliseScreens(
	JSON.parse(
		fs.readFileSync(
			path.join( here, '../../tests/E2E/playwright/visual/screens.json' ),
			'utf8'
		)
	)
);
const DEF = normaliseScreens( {
	viewports: [
		{ id: 'desktop', title: 'Desktop', label: '1440×900' },
		{ id: 'phone', title: 'Phone', label: '390×844 @2×' },
	],
	screens: [
		{ id: 'dashboard', title: 'Dashboard' },
		{ id: 'chat', title: 'Chat' },
		{ id: 'chat-reply', title: 'Chat — reply' },
	],
} );
const SHA_A = 'a'.repeat( 40 );
const SHA_B = 'b'.repeat( 40 );
const HEAD = 'c'.repeat( 40 );
const H1 = '1'.repeat( 64 );
const H2 = '2'.repeat( 64 );
const PNG = Buffer.concat( [
	Buffer.from( [ 0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a ] ),
	Buffer.from( 'rest-of-png' ),
] );
const RUN = 'https://github.com/o/r/actions/runs/1';

const tmp = () => fs.mkdtempSync( path.join( os.tmpdir(), 'pr-shots-' ) );

const MIN_SCREENS = 2;

test( 'the committed screens.json is valid and lists unique screens', () => {
	// Not a pinned list: every new screen would otherwise break this test, which
	// skips the publish step and silences the PR comment.
	const ids = REAL_DEF.screens.map( ( s ) => s.id );
	assert.ok(
		ids.length >= MIN_SCREENS,
		`screens.json must define at least ${ MIN_SCREENS } screens, got ${ ids.length }`
	);
	assert.equal( new Set( ids ).size, ids.length );
	assert.deepEqual(
		REAL_DEF.viewports.map( ( v ) => v.id ),
		[ 'desktop', 'phone' ]
	);
} );

test( 'normaliseScreens rejects bad ids and duplicates', () => {
	assert.throws( () => normaliseScreens( { screens: [], viewports: null } ) );
	assert.throws( () =>
		normaliseScreens( {
			viewports: [],
			screens: [ { id: '../x', title: 'X' } ],
		} )
	);
	assert.throws( () =>
		normaliseScreens( {
			viewports: [],
			screens: [
				{ id: 'a', title: 'A' },
				{ id: 'a', title: 'A again' },
			],
		} )
	);
} );

test( 'parseShotPath accepts only allow-listed viewport/screen PNGs', () => {
	assert.deepEqual( parseShotPath( 'phone/chat.png', DEF ), {
		viewport: 'phone',
		id: 'chat',
		key: 'phone/chat.png',
	} );
	for ( const bad of [
		'../phone/chat.png',
		'phone/../chat.png',
		'/phone/chat.png',
		'phone/chat.PNG',
		'phone/chat.png.exe',
		'phone/unknown.png',
		'tablet/chat.png',
		'.auth.json',
		'results.json',
		'phone/sub/chat.png',
		'phone\\chat.png',
	] ) {
		assert.equal( parseShotPath( bad, DEF ), null, bad );
	}
} );

test( 'isPng checks the signature', () => {
	assert.equal( isPng( PNG ), true );
	assert.equal( isPng( Buffer.from( 'GIF89a....' ) ), false );
	assert.equal( isPng( Buffer.alloc( 3 ) ), false );
} );

test( 'diffShots classifies changed, new, unchanged and missing', () => {
	const rows = diffShots(
		{
			'desktop/dashboard.png': H1,
			'phone/dashboard.png': H1,
			'desktop/chat.png': H2,
			'phone/chat.png': H1,
			'desktop/chat-reply.png': H1,
		},
		{
			'desktop/dashboard.png': H1,
			'phone/dashboard.png': H1,
			'desktop/chat.png': H1,
			'phone/chat.png': H1,
		},
		DEF
	);
	assert.deepEqual(
		rows.map( ( r ) => [ r.id, r.cells ] ),
		[
			[ 'dashboard', { desktop: 'unchanged', phone: 'unchanged' } ],
			[ 'chat', { desktop: 'changed', phone: 'unchanged' } ],
			[ 'chat-reply', { desktop: 'new', phone: 'missing' } ],
		]
	);
	assert.deepEqual( rows.map( isChangedRow ), [ false, true, true ] );
	assert.deepEqual( filesToPush( rows ), [
		'desktop/chat.png',
		'desktop/chat-reply.png',
	] );
} );

test( 'countMissing counts every shot the capture failed to produce', () => {
	assert.equal( countMissing( [] ), 0 );
	assert.equal(
		countMissing( [
			{ cells: { desktop: 'unchanged', phone: 'unchanged' } },
			{ cells: { desktop: 'changed', phone: 'missing' } },
			{ cells: { desktop: 'missing', phone: 'missing' } },
			{ cells: { desktop: 'new' } },
		] ),
		3
	);
} );

test( 'diffShots without a baseline marks every captured screen new', () => {
	const rows = diffShots( { 'desktop/chat.png': H1 }, null, DEF );
	assert.equal( rows[ 1 ].cells.desktop, 'new' );
	assert.equal( rows[ 1 ].cells.phone, 'missing' );
} );

test( 'rawUrl pins to a commit and validates input', () => {
	assert.equal(
		rawUrl( 'o/r', SHA_A, 'main/phone/chat.png' ),
		`https://github.com/o/r/blob/${ SHA_A }/screenshots/main/phone/chat.png?raw=true`
	);
	assert.throws( () => rawUrl( 'o/r', 'main', 'main/phone/chat.png' ) );
	assert.throws( () => rawUrl( 'o/r"x', SHA_A, 'main/phone/chat.png' ) );
	assert.throws( () => rawUrl( 'o/r', SHA_A, '../main/phone/chat.png' ) );
	assert.throws( () => rawUrl( 'o/r', SHA_A, 'main/phone/chat.png?x' ) );
} );

test( 'escapeText neutralises HTML and markdown', () => {
	assert.equal(
		escapeText( '<img src=x> | [a](b) *c*' ),
		'&lt;img src=x&gt; &#124; \\[a\\](b) \\*c\\*'
	);
} );

test( 'normaliseEnv and envDifferences', () => {
	const a = normaliseEnv( {
		runnerImage: 'ubuntu24-20260101.1',
		fonts: 'abc',
		playwright: '1.63.0',
	} );
	const b = normaliseEnv( {
		runnerImage: 'ubuntu24-20260201.1',
		fonts: 'abc',
		playwright: '1.63.0',
		extra: 'x',
	} );
	assert.deepEqual( Object.keys( b ), [
		'runnerImage',
		'fonts',
		'playwright',
		'cpu',
	] );
	assert.equal(
		normaliseEnv( { runnerImage: '<script>' } ).runnerImage,
		'unknown'
	);
	assert.deepEqual( envDifferences( a, b ), [ 'runnerImage' ] );
	assert.deepEqual( envDifferences( null, b ), [] );
	// A baseline from before the processor was recorded has nothing to compare.
	const withCpu = ( cpu ) => ( { ...a, cpu } );
	assert.deepEqual( envDifferences( a, withCpu( 'abc123' ) ), [] );
	assert.deepEqual( envDifferences( withCpu( 'aaa' ), withCpu( 'bbb' ) ), [
		'cpu',
	] );
} );

test( 'normaliseManifest drops entries outside the allow-list', () => {
	const m = normaliseManifest(
		{
			sha: SHA_A,
			capturedAt: '2026-01-15T10:00:00.000Z',
			files: {
				'desktop/chat.png': H1,
				'../x.png': H1,
				'phone/chat.png': 'nothex',
			},
		},
		DEF
	);
	assert.deepEqual( m.files, { 'desktop/chat.png': H1 } );
	assert.equal( m.sha, SHA_A );
	assert.equal( normaliseManifest( null, DEF ), null );
} );

/**
 * Renders the comment for the standard test fixture.
 *
 * @param {Object} overrides renderComment() overrides.
 * @return {string} Markdown.
 */
function render( overrides = {} ) {
	const rows = diffShots(
		{
			'desktop/dashboard.png': H1,
			'phone/dashboard.png': H1,
			'desktop/chat.png': H2,
			'phone/chat.png': H1,
			'desktop/chat-reply.png': H1,
		},
		{
			'desktop/dashboard.png': H1,
			'phone/dashboard.png': H1,
			'desktop/chat.png': H1,
			'phone/chat.png': H1,
			'phone/chat-reply.png': H1,
		},
		DEF
	);
	return renderComment( {
		rows,
		def: DEF,
		repo: 'o/r',
		prNumber: '42',
		headSha: HEAD,
		prStoreSha: SHA_B,
		baseStoreSha: SHA_A,
		baseline: { sha: SHA_A, capturedAt: '2026-01-15T10:00:00.000Z' },
		envDiff: [],
		runUrl: RUN,
		...overrides,
	} );
}

test( 'renderComment: text overview, then before/after per changed screen, unchanged collapsed', () => {
	const md = render();
	const overview = md.indexOf(
		'**2 of 3 screens changed:** Chat, Chat — reply.'
	);
	const chat = md.indexOf( '### Chat\n' );
	const reply = md.indexOf( '### Chat — reply' );
	const details = md.indexOf(
		'<details><summary>Unchanged screens (1)</summary>'
	);
	assert.ok(
		overview > 0 && overview < chat && chat < reply && reply < details,
		md
	);
	// Changed desktop row: before from main, after from the PR folder.
	assert.match(
		md,
		new RegExp(
			`\\| Desktop \\| <img src="https://github.com/o/r/blob/${ SHA_A }/screenshots/main/desktop/chat.png\\?raw=true" width="420" alt="Chat, desktop, before"> \\| <img src="https://github.com/o/r/blob/${ SHA_B }/screenshots/pr-42/${ HEAD }/desktop/chat.png\\?raw=true" width="420"`
		)
	);
	// Unchanged phone row of a changed screen links to the baseline only.
	assert.match(
		md,
		/\| Phone \| _unchanged_ \| \[view\]\(https:\/\/github.com\/o\/r\/blob\/a+\/screenshots\/main\/phone\/chat.png\?raw=true\) \|/
	);
	// New screen and a failed capture.
	assert.match( md, /\| Desktop \| _no baseline_ \| <img/ );
	assert.match( md, /\| Phone \| \[view\]\(.*\) \| _not captured_ \|/ );
	assert.match( md, /Could not capture: Chat — reply \(phone\)/ );
	assert.match(
		md,
		/- Dashboard: \[desktop\]\(.*main\/desktop\/dashboard.png\?raw=true\) · \[phone\]\(/
	);
	assert.ok( ! md.includes( 'No baseline from' ) );
	assert.ok( md.length < 60000 );
} );

test( 'renderComment: no baseline note, env note, and no-change summary', () => {
	const rows = diffShots( { 'desktop/chat.png': H1 }, null, DEF );
	const md = renderComment( {
		rows,
		def: DEF,
		repo: 'o/r',
		prNumber: '42',
		headSha: HEAD,
		prStoreSha: SHA_B,
		baseStoreSha: null,
		baseline: null,
		envDiff: [],
		runUrl: RUN,
	} );
	assert.match( md, /No baseline from `main` yet/ );
	assert.match( md, /\| Phone \| — \| _not captured_ \|/ );

	assert.match(
		render( { envDiff: [ 'fonts', 'runnerImage' ] } ),
		/different installed fonts, runner image/
	);

	const same = diffShots(
		{ 'desktop/chat.png': H1 },
		{ 'desktop/chat.png': H1 },
		DEF
	);
	const quiet = renderComment( {
		rows: same,
		def: DEF,
		repo: 'o/r',
		prNumber: '42',
		headSha: HEAD,
		prStoreSha: null,
		baseStoreSha: SHA_A,
		baseline: { sha: SHA_A, capturedAt: '2026-01-15T10:00:00.000Z' },
		envDiff: [],
		runUrl: RUN,
	} );
	// The fixture above captured one shot of five, so the rest count as failed.
	assert.match(
		quiet,
		/No visual changes\*\* in the screens that were captured/
	);
	assert.match( quiet, /Could not capture/ );
	assert.ok( ! quiet.includes( '###' ) );
} );

test( 'renderComment: with nothing changed and nothing missing the comment is short', () => {
	const md = render( {
		rows: [
			{ id: 'chat', title: 'Chat', cells: { desktop: 'unchanged' } },
		],
		envDiff: [ 'cpu' ],
	} );
	assert.match(
		md,
		/\*\*No captured screen changed\*\* in `[0-9a-f]{7}` \(1 screens compared with `main@aaaaaaa`\)/
	);
	assert.match( md, /tests\/E2E\/playwright\/visual/ );
	assert.ok( ! md.includes( '<details>' ) && ! md.includes( 'processor' ) );
	assert.ok( md.length < 600 );
} );

test( 'touchesScreens: screen files open a comment, other files do not', () => {
	for ( const file of [
		'src/admin/settings/ProvidersTab.jsx',
		'includes/Admin/SettingsPage.php',
		'includes/Modules/Images/ImagesModule.php',
		'plume-pro/includes/Admin/CalendarPage.php',
		'tests/E2E/playwright/visual/screens.json',
	] ) {
		assert.equal( touchesScreens( [ 'readme.txt', file ] ), true, file );
	}
	assert.equal(
		touchesScreens( [
			'includes/Tools/PostTools.php',
			'plume-proxy/src/index.ts',
			'.github/scripts/pr-screenshots.mjs',
		] ),
		false
	);
} );

test( 'foldersToPrune: keeps open PRs and the newest self-contained galleries', () => {
	const names = [ 'main', 'pr-9', 'pr-10', 'pr-11', 'pr-12', 'gallery' ];
	assert.deepEqual(
		foldersToPrune(
			names,
			new Set( [ 'pr-12' ] ),
			( name ) => name !== 'pr-11',
			1
		),
		[ 'pr-11', 'pr-9' ]
	);
} );

test( 'prune: closing a PR keeps its gallery and drops one that relies on main', async ( t ) => {
	const root = tmp();
	const remote = path.join( root, 'remote.git' );
	spawnSync( 'git', [ 'init', '--bare', remote ] );
	const gallery = ( dir, name, before ) => {
		fs.mkdirSync( path.join( dir, name ), { recursive: true } );
		fs.writeFileSync(
			path.join( dir, name, 'slides.json' ),
			JSON.stringify( { slides: [ { before } ] } )
		);
	};
	await openStore( {
		dir: path.join( root, 'seed' ),
		remote,
	} ).commitAndPush( ( dir ) => {
		gallery( dir, 'pr-1', 'abc/before/desktop/chat.png' );
		gallery( dir, 'pr-2', '../main/desktop/chat.png' );
		gallery( dir, 'pr-3', '../main/desktop/chat.png' );
	}, 'seed' );

	const env = {
		REPO: 'o/r',
		GITHUB_TOKEN: 't',
		// The workflow sets this when a PR closes: it must not single that PR out.
		PR_NUMBER: '1',
		STORE_REMOTE: remote,
		STORE_DIR: path.join( root, 'prune' ),
	};
	const saved = { ...process.env };
	const realFetch = globalThis.fetch;
	t.after( () => {
		process.env = saved;
		globalThis.fetch = realFetch;
	} );
	Object.assign( process.env, env );
	globalThis.fetch = async () => new Response( '[{"number":3}]' );

	await main( 'prune' );

	const after = openStore( { dir: path.join( root, 'check' ), remote } );
	assert.deepEqual(
		fs.readdirSync( after.root ).filter( ( d ) => d.startsWith( 'pr-' ) ),
		[ 'pr-1', 'pr-3' ]
	);
} );

test( 'renderComment: falls back to one artefact line when over budget', () => {
	const md = render( { limit: 1700 } );
	assert.ok( md.length <= 1700 + 400, `length ${ md.length }` );
	assert.match(
		md,
		/_…and \d+ more changed screens\. Download the `pr-screenshots` artefact/
	);
	assert.ok( md.includes( '<details>' ) );
} );

test( 'renderComment: an untrusted run URL is not linked', () => {
	const md = render( { runUrl: 'javascript:alert(1)' } );
	assert.ok( ! md.includes( 'javascript:' ) );
} );

test( 'collectShots hashes only allow-listed PNGs and skips symlinks', () => {
	const dir = tmp();
	fs.mkdirSync( path.join( dir, 'desktop' ) );
	fs.mkdirSync( path.join( dir, 'phone' ) );
	fs.writeFileSync( path.join( dir, 'desktop/chat.png' ), PNG );
	fs.writeFileSync( path.join( dir, 'desktop/unknown.png' ), PNG );
	fs.writeFileSync( path.join( dir, 'phone/chat.png' ), 'not a png' );
	fs.writeFileSync(
		path.join( dir, 'phone/dashboard.png' ),
		Buffer.alloc( MAX_PNG_BYTES + 1 )
	);
	fs.writeFileSync( path.join( dir, '.auth.json' ), '{}' );
	fs.symlinkSync(
		path.join( dir, 'desktop/chat.png' ),
		path.join( dir, 'desktop/dashboard.png' )
	);
	const { hashes, rejected } = collectShots( dir, DEF );
	assert.deepEqual( Object.keys( hashes ), [ 'desktop/chat.png' ] );
	assert.match( hashes[ 'desktop/chat.png' ], /^[0-9a-f]{64}$/ );
	assert.equal( rejected, 3 );
} );

test( 'readResults and renderSummary report per-screen status and time', () => {
	const report = {
		suites: [
			{
				title: 'screens.spec.js',
				specs: [
					{
						title: 'chat',
						tests: [
							{
								projectName: 'desktop',
								results: [
									{ status: 'passed', duration: 2100 },
								],
							},
							{
								projectName: 'phone',
								results: [
									{
										status: 'failed',
										duration: 15000,
										error: {
											message:
												'\u001b[31mError: unmocked Plume route(s) on "chat": GET /plume/v1/x\u001b[39m\nstack',
										},
									},
								],
							},
						],
					},
				],
				suites: [],
			},
		],
	};
	const results = readResults( report );
	assert.deepEqual( results[ 1 ], {
		project: 'phone',
		id: 'chat',
		status: 'failed',
		durationMs: 15000,
		error: 'Error: unmocked Plume route(s) on "chat": GET /plume/v1/x',
	} );
	const md = renderSummary( results );
	assert.match( md, /1 of 2 shots captured; summed test time 17\.1s/ );
	assert.match( md, /\| desktop \| chat \| ok \| 2\.1s \|/ );
} );

// ── Store round-trip against a local bare repository ───────────────────────

/**
 * Runs git synchronously and returns stdout.
 *
 * @param {string}   cwd  Directory.
 * @param {string[]} args Arguments.
 * @return {string} stdout.
 */
function gitOut( cwd, args ) {
	const r = spawnSync( 'git', args, { cwd, encoding: 'utf8' } );
	assert.equal( r.status, 0, r.stderr );
	return r.stdout.trim();
}

test( 'openStore creates the orphan branch, pushes, skips no-op commits and re-applies after a race', async () => {
	const root = tmp();
	const remote = path.join( root, 'remote.git' );
	gitOut( root, [ 'init', '-q', '--bare', remote ] );

	// First writer: branch does not exist yet.
	const a = openStore( { dir: path.join( root, 'a' ), remote } );
	assert.equal( a.exists, false );
	const sha1 = await a.commitAndPush( ( dir ) => {
		fs.mkdirSync( path.join( dir, 'pr-1' ), { recursive: true } );
		fs.writeFileSync( path.join( dir, 'pr-1/x.png' ), PNG );
	}, 'first' );
	assert.match( sha1, /^[0-9a-f]{40}$/ );
	assert.equal(
		gitOut( remote, [ 'rev-parse', `refs/heads/${ STORE_BRANCH }` ] ),
		sha1
	);

	// Re-applying the same change makes no new commit.
	const again = openStore( { dir: path.join( root, 'a2' ), remote } );
	assert.equal( again.exists, true );
	assert.equal( again.head, sha1 );
	const same = await again.commitAndPush( ( dir ) => {
		fs.writeFileSync( path.join( dir, 'pr-1/x.png' ), PNG );
	}, 'noop' );
	assert.equal( same, sha1 );

	// Two writers open the same tip; the second push is rejected and re-applied.
	const b = openStore( { dir: path.join( root, 'b' ), remote } );
	const c = openStore( { dir: path.join( root, 'c' ), remote } );
	await b.commitAndPush( ( dir ) => {
		fs.mkdirSync( path.join( dir, 'pr-2' ), { recursive: true } );
		fs.writeFileSync( path.join( dir, 'pr-2/y.png' ), PNG );
	}, 'b' );
	let applies = 0;
	const shaC = await c.commitAndPush(
		( dir ) => {
			applies++;
			fs.rmSync( path.join( dir, 'pr-1' ), {
				recursive: true,
				force: true,
			} );
		},
		'c',
		{ baseDelayMs: 1 }
	);
	assert.equal( applies, 2 );
	const tree = gitOut( remote, [
		'ls-tree',
		'-r',
		'--name-only',
		shaC,
	] ).split( '\n' );
	assert.deepEqual( tree.sort(), [
		'.nojekyll',
		'screenshots/README.md',
		'screenshots/pr-2/y.png',
	] );
	// History is linear and never rewritten.
	assert.equal( gitOut( remote, [ 'rev-list', '--count', shaC ] ), '3' );
} );

test( 'openStore leaves everything outside screenshots/ untouched', async () => {
	const root = tmp();
	const remote = path.join( root, 'remote.git' );
	gitOut( root, [ 'init', '-q', '--bare', remote ] );
	// A branch that already hosts another site, as gh-pages may later.
	const seed = path.join( root, 'seed' );
	fs.mkdirSync( seed );
	gitOut( seed, [ 'init', '-q' ] );
	gitOut( seed, [ 'symbolic-ref', 'HEAD', `refs/heads/${ STORE_BRANCH }` ] );
	fs.writeFileSync( path.join( seed, 'index.html' ), '<p>site</p>' );
	fs.writeFileSync( path.join( seed, 'README.md' ), 'site readme' );
	gitOut( seed, [ 'add', '-A' ] );
	gitOut( seed, [
		'-c',
		'user.name=t',
		'-c',
		'user.email=t@e.x',
		'commit',
		'-q',
		'-m',
		'site',
	] );
	gitOut( seed, [
		'push',
		'-q',
		remote,
		`HEAD:refs/heads/${ STORE_BRANCH }`,
	] );

	const store = openStore( { dir: path.join( root, 's' ), remote } );
	const sha = await store.commitAndPush( ( dir ) => {
		fs.mkdirSync( path.join( dir, 'pr-1' ), { recursive: true } );
		fs.writeFileSync( path.join( dir, 'pr-1/x.png' ), PNG );
	}, 'shots' );
	assert.equal(
		gitOut( remote, [ 'show', `${ sha }:index.html` ] ),
		'<p>site</p>'
	);
	assert.equal(
		gitOut( remote, [ 'show', `${ sha }:README.md` ] ),
		'site readme'
	);
	assert.ok(
		gitOut( remote, [ 'ls-tree', '-r', '--name-only', sha ] )
			.split( '\n' )
			.includes( 'screenshots/pr-1/x.png' )
	);
} );

// ── Pixel comparison (#1120) ────────────────────────────────────────────────

/**
 * Builds one PNG chunk.
 *
 * @param {string} type Four-letter chunk type.
 * @param {Buffer} data Chunk data.
 * @return {Buffer} Chunk bytes with length and CRC.
 */
function chunk( type, data ) {
	const len = Buffer.alloc( 4 );
	len.writeUInt32BE( data.length );
	const body = Buffer.concat( [ Buffer.from( type, 'latin1' ), data ] );
	const crc = Buffer.alloc( 4 );
	crc.writeUInt32BE( crc32( body ) );
	return Buffer.concat( [ len, body, crc ] );
}

/**
 * Encodes an RGB(A) image as a PNG, filtering every row with `filter`.
 *
 * @param {number} width  Width.
 * @param {number} height Height.
 * @param {(x: number, y: number) => number[]} pixel RGB or RGBA at (x, y).
 * @param {Object} [opts]
 * @param {number} [opts.colourType] 2 (RGB) or 6 (RGBA).
 * @param {number|((y: number) => number)} [opts.filter] Filter type per row.
 * @param {Object} [opts.ihdr] IHDR overrides (bitDepth, interlace, width, height).
 * @param {Buffer} [opts.idat] Raw IDAT payload instead of the encoded pixels.
 * @return {Buffer} PNG.
 */
function encodePng( width, height, pixel, opts = {} ) {
	const colourType = opts.colourType ?? 2;
	const bpp = colourType === 6 ? 4 : 3;
	const stride = width * bpp;
	const raw = Buffer.alloc( height * ( stride + 1 ) );
	let prev = Buffer.alloc( stride );
	for ( let y = 0; y < height; y++ ) {
		const row = Buffer.alloc( stride );
		for ( let x = 0; x < width; x++ ) {
			const px = pixel( x, y );
			for ( let c = 0; c < bpp; c++ ) {
				row[ x * bpp + c ] = px[ c ] ?? 255;
			}
		}
		const f =
			typeof opts.filter === 'function'
				? opts.filter( y )
				: ( opts.filter ?? 0 );
		const out = raw.subarray( y * ( stride + 1 ) );
		out[ 0 ] = f;
		for ( let i = 0; i < stride; i++ ) {
			const a = i >= bpp ? row[ i - bpp ] : 0;
			const b = prev[ i ];
			const cc = i >= bpp ? prev[ i - bpp ] : 0;
			let pred = 0;
			if ( f === 1 ) {
				pred = a;
			} else if ( f === 2 ) {
				pred = b;
			} else if ( f === 3 ) {
				pred = ( a + b ) >> 1;
			} else if ( f === 4 ) {
				const p = a + b - cc;
				const pa = Math.abs( p - a );
				const pb = Math.abs( p - b );
				const pc = Math.abs( p - cc );
				if ( pa <= pb && pa <= pc ) {
					pred = a;
				} else {
					pred = pb <= pc ? b : cc;
				}
			}
			out[ 1 + i ] = ( row[ i ] - pred ) & 0xff;
		}
		prev = row;
	}
	const ihdr = Buffer.alloc( 13 );
	ihdr.writeUInt32BE( opts.ihdr?.width ?? width, 0 );
	ihdr.writeUInt32BE( opts.ihdr?.height ?? height, 4 );
	ihdr[ 8 ] = opts.ihdr?.bitDepth ?? 8;
	ihdr[ 9 ] = colourType;
	ihdr[ 12 ] = opts.ihdr?.interlace ?? 0;
	return Buffer.concat( [
		Buffer.from( [ 0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a ] ),
		chunk( 'IHDR', ihdr ),
		chunk( 'IDAT', opts.idat ?? zlib.deflateSync( raw ) ),
		chunk( 'IEND', Buffer.alloc( 0 ) ),
	] );
}

const BG = [ 246, 247, 247 ];
const LINE = [ 220, 220, 222 ];

/**
 * A 720×12 card edge: background with a 1px horizontal border whose top edge
 * sits at `top` (fractional values are anti-aliased as a browser does, by
 * coverage), plus a fixed text-like pattern far from the border.
 *
 * @param {number} top Border top in pixels.
 * @return {(x: number, y: number) => number[]} Pixel function.
 */
const border = ( top ) => ( x, y ) => {
	if ( y === 10 && x % 7 === 0 ) {
		return [ 30, 30, 30 ];
	}
	const cover = Math.max(
		0,
		Math.min( y + 1, top + 1 ) - Math.max( y, top )
	);
	return BG.map( ( b, c ) =>
		Math.round( b * ( 1 - cover ) + LINE[ c ] * cover )
	);
};

/**
 * Writes PR and baseline PNGs and returns a comparer plus the hashes.
 *
 * @param {Buffer}  pr   PR PNG.
 * @param {Buffer}  base Baseline PNG.
 * @param {Object}  [opts]
 * @param {string}  [opts.baseHash] Manifest hash to claim for the baseline.
 * @return {{state: string}} diffShots state for desktop/chat.png.
 */
function compareFiles( pr, base, opts = {} ) {
	const root = tmp();
	const prDir = path.join( root, 'pr' );
	const baseDir = path.join( root, 'main' );
	for ( const [ dir, buf ] of [
		[ prDir, pr ],
		[ baseDir, base ],
	] ) {
		fs.mkdirSync( path.join( dir, 'desktop' ), { recursive: true } );
		fs.writeFileSync( path.join( dir, 'desktop/chat.png' ), buf );
	}
	const sha = ( b ) => createHash( 'sha256' ).update( b ).digest( 'hex' );
	const prHashes = { 'desktop/chat.png': sha( pr ) };
	const baseHashes = { 'desktop/chat.png': opts.baseHash ?? sha( base ) };
	const same = makeShotComparer( {
		prDir,
		baseDir,
		prHashes,
		baseHashes,
		def: DEF,
	} );
	return {
		state: diffShots( prHashes, baseHashes, DEF, same )[ 1 ].cells.desktop,
	};
}

test( 'decodePng round-trips RGB and RGBA through all five filter types', () => {
	const px = ( x, y ) => [
		( x * 37 + y ) & 0xff,
		( y * 53 ) & 0xff,
		x ^ y,
		200,
	];
	for ( const colourType of [ 2, 6 ] ) {
		const img = decodePng(
			encodePng( 9, 10, px, { colourType, filter: ( y ) => y % 5 } )
		);
		assert.equal( img.width, 9 );
		assert.equal( img.height, 10 );
		for ( let y = 0; y < 10; y++ ) {
			for ( let x = 0; x < 9; x++ ) {
				const i = ( y * 9 + x ) * 4;
				const want = px( x, y );
				assert.deepEqual(
					[ ...img.data.subarray( i, i + 4 ) ],
					[
						want[ 0 ],
						want[ 1 ],
						want[ 2 ],
						colourType === 6 ? 200 : 255,
					],
					`type ${ colourType } at ${ x },${ y }`
				);
			}
		}
	}
} );

test( 'decodePng is strict about format, CRC and sizes', () => {
	const ok = ( x, y ) => [ x, y, 0 ];
	assert.throws( () =>
		decodePng( encodePng( 2, 2, ok, { ihdr: { bitDepth: 16 } } ) )
	);
	assert.throws( () =>
		decodePng( encodePng( 2, 2, ok, { ihdr: { interlace: 1 } } ) )
	);
	assert.throws( () =>
		decodePng( encodePng( 2, 2, ok, { colourType: 3 } ) )
	);
	assert.throws( () =>
		decodePng( encodePng( 2, 2, ok, { ihdr: { width: 0 } } ) )
	);
	assert.throws( () =>
		decodePng( encodePng( 2, 2, ok, { ihdr: { width: 100000 } } ) )
	);
	assert.throws( () => decodePng( encodePng( 2, 2, ok, { filter: 5 } ) ) );
	const bad = encodePng( 2, 2, ok );
	bad[ 30 ] ^= 1; // inside IHDR: CRC no longer matches
	assert.throws( () => decodePng( bad ) );
	assert.throws( () => decodePng( Buffer.from( 'not a png' ) ) );
	// Too little pixel data for the declared size.
	const short = encodePng( 2, 2, ok, { ihdr: { height: 3 } } );
	assert.throws( () => decodePng( short ) );
} );

test( 'pixel diff (a): a sub-pixel shift of a 720px border is unchanged', () => {
	const base = encodePng( 720, 12, border( 4 ) );
	const pr = encodePng( 720, 12, border( 4.2 ) );
	assert.notEqual(
		createHash( 'sha256' ).update( base ).digest( 'hex' ),
		createHash( 'sha256' ).update( pr ).digest( 'hex' )
	);
	assert.equal( pixelDiff( decodePng( base ), decodePng( pr ) ), false );
	assert.equal( compareFiles( pr, base ).state, 'unchanged' );
	// Also over two rows of coverage and with filtered rows.
	assert.equal(
		compareFiles(
			encodePng( 720, 12, border( 4.6 ), { filter: ( y ) => y % 5 } ),
			base
		).state,
		'unchanged'
	);
} );

test( 'pixel diff: delta <= 2 per channel is noise', () => {
	const base = encodePng( 40, 6, () => BG );
	const pr = encodePng( 40, 6, ( x ) => BG.map( ( v ) => v - ( x % 3 ) ) );
	assert.equal( compareFiles( pr, base ).state, 'unchanged' );
} );

test( 'pixel diff (b): removing a border is changed', () => {
	const base = encodePng( 720, 12, border( 4 ) );
	const pr = encodePng( 720, 12, border( 100 ) );
	assert.equal( compareFiles( pr, base ).state, 'changed' );
} );

test( 'pixel diff (c): a one-row colour change is changed', () => {
	const base = encodePng( 720, 12, border( 4 ) );
	const pr = encodePng( 720, 12, ( x, y ) =>
		y === 4 ? [ 200, 30, 30 ] : border( 4 )( x, y )
	);
	assert.equal( compareFiles( pr, base ).state, 'changed' );
	// A shift taller than three rows (e.g. a moved block of text) is changed too.
	const tall = ( top ) => ( x, y ) =>
		y >= top && y < top + 5 ? [ 30, 30, 30 ] : BG;
	assert.equal(
		compareFiles(
			encodePng( 50, 12, tall( 3 ) ),
			encodePng( 50, 12, tall( 4 ) )
		).state,
		'changed'
	);
} );

test( 'pixel diff (d): a decompression bomb is changed, not inflated', () => {
	const base = encodePng( 720, 3, border( 1 ) );
	const bomb = encodePng( 720, 3, border( 1 ), {
		idat: zlib.deflateSync( Buffer.alloc( 64 * 1024 * 1024 ) ),
	} );
	assert.throws( () => decodePng( bomb ) );
	assert.equal( compareFiles( bomb, base ).state, 'changed' );
} );

test( 'pixel diff (e): a baseline whose hash differs from the manifest is changed', () => {
	const base = encodePng( 720, 12, border( 4 ) );
	const pr = encodePng( 720, 12, border( 4.2 ) );
	assert.equal(
		compareFiles( pr, base, { baseHash: 'f'.repeat( 64 ) } ).state,
		'changed'
	);
} );

test( 'pixel diff (f): a size mismatch is changed', () => {
	const base = encodePng( 720, 12, border( 4 ) );
	const pr = encodePng( 720, 13, border( 4 ) );
	assert.equal( pixelDiff( decodePng( base ), decodePng( pr ) ), true );
	assert.equal( compareFiles( pr, base ).state, 'changed' );
} );

test( 'readVerifiedPng rejects keys outside the allow-list, symlinks, non-PNGs and oversize files', () => {
	const dir = tmp();
	fs.mkdirSync( path.join( dir, 'desktop' ) );
	const png = encodePng( 2, 2, () => BG );
	const sha = createHash( 'sha256' ).update( png ).digest( 'hex' );
	fs.writeFileSync( path.join( dir, 'desktop/chat.png' ), png );
	assert.ok( readVerifiedPng( dir, 'desktop/chat.png', sha, DEF ) );
	assert.equal(
		readVerifiedPng( dir, '../desktop/chat.png', sha, DEF ),
		null
	);
	assert.equal(
		readVerifiedPng( dir, 'desktop/unknown.png', sha, DEF ),
		null
	);
	assert.equal(
		readVerifiedPng( dir, 'desktop/chat.png', 'nothex', DEF ),
		null
	);
	fs.symlinkSync(
		path.join( dir, 'desktop/chat.png' ),
		path.join( dir, 'desktop/dashboard.png' )
	);
	assert.equal(
		readVerifiedPng( dir, 'desktop/dashboard.png', sha, DEF ),
		null
	);
	fs.writeFileSync( path.join( dir, 'desktop/chat-reply.png' ), 'not a png' );
	assert.equal(
		readVerifiedPng(
			dir,
			'desktop/chat-reply.png',
			createHash( 'sha256' ).update( 'not a png' ).digest( 'hex' ),
			DEF
		),
		null
	);
	const big = Buffer.concat( [ png, Buffer.alloc( MAX_PNG_BYTES ) ] );
	fs.writeFileSync( path.join( dir, 'desktop/chat-reply.png' ), big );
	assert.equal(
		readVerifiedPng(
			dir,
			'desktop/chat-reply.png',
			createHash( 'sha256' ).update( big ).digest( 'hex' ),
			DEF
		),
		null
	);
} );

test( 'pixel diff: a delta-5 colour change of a one-row border is changed', () => {
	const base = encodePng( 720, 12, border( 4 ) );
	const pr = encodePng( 720, 12, ( x, y ) =>
		y === 4 ? LINE.map( ( v ) => v + 5 ) : border( 4 )( x, y )
	);
	assert.equal( pixelDiff( decodePng( base ), decodePng( pr ) ), true );
	assert.equal( compareFiles( pr, base ).state, 'changed' );
} );

test( 'pixel diff: a faint (#fafafa) 1px border added on white is changed', () => {
	const white = () => [ 255, 255, 255 ];
	const base = encodePng( 720, 12, white );
	const pr = encodePng( 720, 12, ( x, y ) =>
		y === 6 ? [ 0xfa, 0xfa, 0xfa ] : white()
	);
	assert.equal( pixelDiff( decodePng( base ), decodePng( pr ) ), true );
	assert.equal( compareFiles( pr, base ).state, 'changed' );
} );

test( 'readVerifiedPng rejects a viewport directory that is a symlink', () => {
	const outside = tmp();
	const png = encodePng( 2, 2, () => BG );
	const sha = createHash( 'sha256' ).update( png ).digest( 'hex' );
	fs.writeFileSync( path.join( outside, 'chat.png' ), png );
	const dir = tmp();
	fs.symlinkSync( outside, path.join( dir, 'desktop' ) );
	assert.equal( readVerifiedPng( dir, 'desktop/chat.png', sha, DEF ), null );
} );

test( 'buildSlides: one slide per changed or new screen and viewport, relative paths', () => {
	const rows = diffShots(
		{
			'desktop/chat.png': H2,
			'phone/chat.png': H1,
			'desktop/chat-reply.png': H1,
		},
		{ 'desktop/chat.png': H1, 'phone/chat.png': H1 },
		DEF
	);
	const slides = buildSlides( {
		rows,
		def: DEF,
		headSha: HEAD,
		befores: new Set( [ 'desktop/chat.png' ] ),
	} );
	assert.deepEqual(
		slides.filter(
			( s ) =>
				s.title.startsWith( 'Chat —' ) && ! s.title.includes( 'reply' )
		),
		[
			{
				title: 'Chat — desktop',
				before: `${ HEAD }/before/desktop/chat.png`,
				after: `${ HEAD }/desktop/chat.png`,
			},
		]
	);
	assert.ok(
		slides.some( ( s ) => ! s.before ),
		'new screens have no before'
	);
} );

test( 'galleryPageUrl: needs a valid https base, otherwise no link', () => {
	assert.equal(
		galleryPageUrl( 'https://o.github.io/r/', '42' ),
		'https://o.github.io/r/screenshots/pr-42/'
	);
	assert.equal( galleryPageUrl( '', '42' ), '' );
	assert.equal( galleryPageUrl( 'http://o.github.io/r', '42' ), '' );
	assert.equal( galleryPageUrl( 'https://o.github.io/r', '4x' ), '' );
} );

test( 'renderComment: gallery link only when changed screens and a URL exist', () => {
	assert.ok(
		render( {
			galleryUrl: 'https://o.github.io/r/screenshots/pr-42/',
		} ).includes(
			'[Open the gallery](https://o.github.io/r/screenshots/pr-42/)'
		)
	);
	assert.ok( ! render().includes( 'Open the gallery' ) );
} );

test( 'installGalleryViewer copies the shared viewer once and is idempotent', () => {
	const dir = tmp();
	installGalleryViewer( dir );
	for ( const f of [ 'viewer.css', 'viewer.js' ] ) {
		assert.ok( fs.existsSync( path.join( dir, 'gallery', f ) ), f );
	}
	const file = path.join( dir, 'gallery', 'viewer.js' );
	const before = fs.statSync( file ).mtimeMs;
	installGalleryViewer( dir );
	assert.equal( fs.statSync( file ).mtimeMs, before );
} );

// ── Speckles and highlight boxes (#1534) ────────────────────────────────────

/** WordPress admin grey, as on the screens that were wrongly reported. */
const ADMIN_GREY = [ 240, 240, 241 ];

/**
 * Two flat images that differ only at the given pixels.
 *
 * @param {number} w Width.
 * @param {number} h Height.
 * @param {Array<[number, number, number[]]>} dots `[x, y, colour]` changes.
 * @return {{a: Object, b: Object}} Decoded baseline and capture.
 */
function flatWithDots( w, h, dots ) {
	const at = new Map( dots.map( ( [ x, y, c ] ) => [ `${ x },${ y }`, c ] ) );
	return {
		a: decodePng( encodePng( w, h, () => ADMIN_GREY ) ),
		b: decodePng(
			encodePng(
				w,
				h,
				( x, y ) => at.get( `${ x },${ y }` ) ?? ADMIN_GREY
			)
		),
	};
}

test( 'speckle: one pixel off by 7 levels, as seen on #1534, is unchanged', () => {
	const { a, b } = flatWithDots( 200, 100, [
		[ 129, 79, [ 240, 240, 234 ] ],
	] );
	assert.equal( pixelDiff( a, b ), false );
	assert.deepEqual( compareImages( a, b ).boxes, [] );
} );

test( 'speckle: up to four touching faint pixels are unchanged, five are changed', () => {
	const faint = [ 240, 240, 230 ];
	const row = ( n ) =>
		Array.from( { length: n }, ( _, i ) => [ 50 + i, 20, faint ] );
	assert.equal(
		pixelDiff( ...Object.values( flatWithDots( 200, 100, row( 4 ) ) ) ),
		false
	);
	assert.equal(
		pixelDiff( ...Object.values( flatWithDots( 200, 100, row( 5 ) ) ) ),
		true
	);
} );

test( 'speckle: a lone pixel that is clearly visible is changed', () => {
	// 40 levels: a dot in a different colour, which a person can see.
	const { a, b } = flatWithDots( 200, 100, [
		[ 10, 10, [ 200, 240, 241 ] ],
	] );
	assert.equal( pixelDiff( a, b ), true );
	assert.equal( compareImages( a, b ).boxes.length, 1 );
} );

test( 'speckle: too many faint dots together are a change, not noise', () => {
	const dots = ( n ) =>
		Array.from( { length: n }, ( _, i ) => [
			5 + ( i % 10 ) * 20,
			5 + Math.floor( i / 10 ) * 20,
			[ 240, 240, 234 ],
		] );
	assert.equal(
		pixelDiff(
			...Object.values( flatWithDots( 220, 100, dots( SPECKLE_BUDGET ) ) )
		),
		false
	);
	assert.equal(
		pixelDiff(
			...Object.values(
				flatWithDots( 220, 100, dots( SPECKLE_BUDGET + 1 ) )
			)
		),
		true
	);
} );

test( 'speckle: noise beside a real change does not hide or widen it', () => {
	const block = [];
	for ( let y = 40; y < 50; y++ ) {
		for ( let x = 100; x < 120; x++ ) {
			block.push( [ x, y, [ 30, 30, 30 ] ] );
		}
	}
	const { a, b } = flatWithDots( 400, 200, [
		...block,
		[ 350, 150, [ 240, 240, 234 ] ],
	] );
	const result = compareImages( a, b );
	assert.equal( result.same, false );
	// One box around the block (padded by 6), none for the speckle.
	assert.deepEqual( result.boxes, [ { x: 94, y: 34, w: 32, h: 22 } ] );
} );

test( 'boxes: nearby changes share a box, far ones do not, and a flood merges', () => {
	const rect = ( x0, y0, w, h ) => {
		const out = [];
		for ( let y = y0; y < y0 + h; y++ ) {
			for ( let x = x0; x < x0 + w; x++ ) {
				out.push( [ x, y, [ 30, 30, 30 ] ] );
			}
		}
		return out;
	};
	// Two blocks 8px apart become one; a third far away stays separate.
	let { a, b } = flatWithDots( 600, 400, [
		...rect( 100, 100, 20, 10 ),
		...rect( 128, 100, 20, 10 ),
		...rect( 400, 300, 20, 10 ),
	] );
	const boxes = compareImages( a, b ).boxes;
	assert.equal( boxes.length, 2 );
	assert.deepEqual( boxes[ 0 ], { x: 94, y: 94, w: 60, h: 22 } );
	// More than MAX_BOXES separate regions collapse into one covering box.
	const many = [];
	for ( let i = 0; i < MAX_BOXES + 1; i++ ) {
		many.push( ...rect( 10 + i * 60, 20, 8, 8 ) );
	}
	( { a, b } = flatWithDots( 800, 100, many ) );
	assert.equal( compareImages( a, b ).boxes.length, 1 );
	// Boxes stay inside the image.
	( { a, b } = flatWithDots( 50, 50, rect( 0, 0, 5, 5 ) ) );
	assert.deepEqual( compareImages( a, b ).boxes, [
		{ x: 0, y: 0, w: 11, h: 11 },
	] );
} );

test( 'compareImages: a size change is changed and carries no boxes', () => {
	const a = decodePng( encodePng( 20, 10, () => BG ) );
	const b = decodePng( encodePng( 20, 11, () => BG ) );
	assert.deepEqual( compareImages( a, b ), {
		same: false,
		sizeChanged: true,
		boxes: [],
	} );
} );

// ── Faint edges (#1538) ────────────────────────────────────────────────────

const DARK = 34;

/**
 * Two images of the same shapes on the admin bar's dark grey, drawn with
 * antialiasing (4 x 4 samples a pixel), the second one with every shape
 * changed by `change`.
 *
 * @param {number} w Width.
 * @param {number} h Height.
 * @param {Function} shapes ( dx ) => Array<( x: number, y: number ) => boolean>
 *   Shape tests in image coordinates; `dx` is the horizontal offset for the capture.
 * @param {number} ink Level of the shapes (0 to 255).
 * @param {Function} [otherShapes] Shapes for the capture instead of `shapes( 0 )`.
 * @return {{a: Object, b: Object}} Decoded baseline and capture.
 */
function drawn( w, h, shapes, ink, otherShapes = null ) {
	const paint = ( tests ) =>
		decodePng(
			encodePng( w, h, ( x, y ) => {
				let hit = 0;
				for ( let sy = 0; sy < 4; sy++ ) {
					for ( let sx = 0; sx < 4; sx++ ) {
						const px = x + ( sx + 0.5 ) / 4;
						const py = y + ( sy + 0.5 ) / 4;
						hit += tests.some( ( t ) => t( px, py ) ) ? 1 : 0;
					}
				}
				const level = Math.round(
					DARK + ( ( ink - DARK ) * hit ) / 16
				);
				return [ level, level, level ];
			} )
		);
	return {
		a: paint( shapes( 0 ) ),
		b: paint( otherShapes ? otherShapes() : shapes( 0.25 ) ),
	};
}

const ring = ( cx, cy, r, width ) => ( x, y ) => {
	const d = Math.hypot( x - cx, y - cy );
	return d >= r - width / 2 && d <= r + width / 2;
};
const FAINT = 80; // 46 levels above the dark grey.

test( 'faint edge: a ring that lands a quarter pixel away is unchanged (#1538)', () => {
	const { a, b } = drawn(
		80,
		80,
		( dx ) => [ ring( 40 + dx, 40, 10, 3 ) ],
		FAINT
	);
	assert.ok( Buffer.compare( a.data, b.data ) !== 0, 'the fixture differs' );
	assert.equal( pixelDiff( a, b ), false );
	assert.deepEqual( compareImages( a, b ).boxes, [] );
} );

test( 'faint edge: a strong edge that moves half a pixel is changed', () => {
	// 100 or more levels off at the edge: a person can see that.
	const { a, b } = drawn(
		80,
		80,
		( dx ) => [ ring( 40 + dx, 40, 10, 3 ) ],
		255,
		() => [ ring( 40.5, 40, 10, 3 ) ]
	);
	assert.equal( pixelDiff( a, b ), true );
} );

test( 'faint edge: a faint balanced change at the very corner of the image is changed', () => {
	// +30 and -30 blocks three pixels apart (one cluster that nets to zero). The
	// averaging window is cut off at the corner, so it is averaged over the
	// pixels that exist: 120 over 9 pixels is 13, above the limit of 12.
	const grey = ( x, y, shift ) => {
		const v =
			100 +
			( y < 2 && x < 2 ? shift : 0 ) -
			( y < 2 && x >= 4 && x < 6 ? shift : 0 );
		return [ v, v, v ];
	};
	const a = decodePng( encodePng( 60, 60, () => [ 100, 100, 100 ] ) );
	const b = decodePng( encodePng( 60, 60, ( x, y ) => grey( x, y, 30 ) ) );
	assert.equal( pixelDiff( a, b ), true );
} );

test( 'faint edge: a faint icon swapped for a different shape is changed', () => {
	const cross = ( x, y ) =>
		( Math.abs( x - 40 ) <= 1.5 && Math.abs( y - 40 ) <= 10 ) ||
		( Math.abs( y - 40 ) <= 1.5 && Math.abs( x - 40 ) <= 10 );
	const { a, b } = drawn(
		80,
		80,
		( dx ) => [ ring( 40 + dx, 40, 10, 3 ) ],
		FAINT,
		() => [ cross ]
	);
	assert.equal( pixelDiff( a, b ), true );
} );

test( 'faint edge: a faint dot that appears or moves ten pixels is changed', () => {
	const dot = ( cx ) => ( x, y ) =>
		Math.abs( x - cx ) <= 3 && Math.abs( y - 40 ) <= 3;
	const added = drawn(
		80,
		80,
		() => [],
		FAINT,
		() => [ dot( 40 ) ]
	);
	assert.equal( pixelDiff( added.a, added.b ), true, 'added' );
	const moved = drawn(
		80,
		80,
		() => [ dot( 30 ) ],
		FAINT,
		() => [ dot( 40 ) ]
	);
	assert.equal( pixelDiff( moved.a, moved.b ), true, 'moved' );
} );

test( 'faint edge: a small flat area that changes colour by a few levels is changed', () => {
	const rect = [];
	for ( let y = 30; y < 50; y++ ) {
		for ( let x = 30; x < 50; x++ ) {
			rect.push( [ x, y, [ 230, 230, 231 ] ] );
		}
	}
	const { a, b } = flatWithDots( 100, 100, rect );
	assert.equal( pixelDiff( a, b ), true );
} );

test( 'faint edge: a large strong change next to a shifted ring is still changed and keeps its own box', () => {
	const { a, b } = drawn(
		160,
		80,
		( dx ) => [ ring( 40 + dx, 40, 10, 3 ) ],
		FAINT
	);
	for ( let y = 20; y < 40; y++ ) {
		for ( let x = 100; x < 140; x++ ) {
			const o = ( y * 160 + x ) * 4;
			b.data[ o ] = b.data[ o + 1 ] = b.data[ o + 2 ] = 220;
		}
	}
	const { boxes } = compareImages( a, b );
	assert.equal( boxes.length, 1 );
	assert.ok( boxes[ 0 ].x >= 90, 'no box around the ring' );
} );

test( 'faint edge: too many shifted rings together are a real change', () => {
	const rings = ( dx ) =>
		Array.from( { length: 10 }, ( _, i ) =>
			ring( 20 + i * 28 + dx, 20, 10, 3 )
		);
	const one = drawn(
		80,
		40,
		( dx ) => [ ring( 20 + dx, 20, 10, 3 ) ],
		FAINT
	);
	assert.equal( pixelDiff( one.a, one.b ), false, 'one ring is noise' );
	const { a, b } = drawn( 300, 40, rings, FAINT );
	let differing = 0;
	for ( let o = 0; o < a.data.length; o += 4 ) {
		differing += a.data[ o ] !== b.data[ o ] ? 1 : 0;
	}
	assert.ok( differing > EDGE_BUDGET, `fixture has ${ differing } pixels` );
	assert.equal( pixelDiff( a, b ), true );
} );

// ── Screens captured at some viewports only ─────────────────────────────────

const VIEWPORTS = [
	{ id: 'desktop', title: 'Desktop', label: '1440×900' },
	{ id: 'phone', title: 'Phone', label: '390×844 @2×' },
];

test( 'normaliseScreens keeps a viewports list and rejects an unknown or empty one', () => {
	const def = normaliseScreens( {
		viewports: VIEWPORTS,
		screens: [
			{ id: 'a', title: 'A', viewports: [ 'desktop' ] },
			{ id: 'b', title: 'B' },
		],
	} );
	assert.deepEqual( def.screens[ 0 ].viewports, [ 'desktop' ] );
	assert.equal( 'viewports' in def.screens[ 1 ], false );
	assert.equal( coversViewport( def.screens[ 0 ], 'phone' ), false );
	assert.equal( coversViewport( def.screens[ 1 ], 'phone' ), true );
	for ( const bad of [ [ 'fablet' ], [], 'desktop' ] ) {
		assert.throws( () =>
			normaliseScreens( {
				viewports: VIEWPORTS,
				screens: [ { id: 'a', title: 'A', viewports: bad } ],
			} )
		);
	}
} );

test( 'a desktop-only screen is never missing, never a phone row, and never warned about', () => {
	const def = normaliseScreens( {
		viewports: VIEWPORTS,
		screens: [
			{ id: 'chat', title: 'Chat', viewports: [ 'desktop' ] },
			{ id: 'seo', title: 'SEO' },
		],
	} );
	const rows = diffShots(
		{
			'desktop/chat.png': H2,
			'desktop/seo.png': H1,
			'phone/seo.png': H1,
		},
		{
			'desktop/chat.png': H1,
			'desktop/seo.png': H1,
			'phone/seo.png': H1,
		},
		def
	);
	assert.deepEqual( rows[ 0 ].cells, { desktop: 'changed' } );
	assert.deepEqual( filesToPush( rows ), [ 'desktop/chat.png' ] );
	const md = renderComment( {
		rows,
		def,
		repo: 'o/r',
		prNumber: '42',
		headSha: HEAD,
		prStoreSha: SHA_B,
		baseStoreSha: SHA_A,
		baseline: { sha: SHA_A, capturedAt: '2026-01-15T10:00:00.000Z' },
		envDiff: [],
		runUrl: RUN,
	} );
	assert.ok( ! /not captured|Could not capture/i.test( md ), md );
	assert.equal( md.includes( 'phone/chat.png' ), false );
	assert.deepEqual(
		buildSlides( { rows, def, headSha: HEAD } ).map( ( s ) => s.title ),
		[ 'Chat — desktop' ]
	);
} );

test( 'the committed screens.json leaves phone on only for some screens, all of them valid', () => {
	const desktopOnly = REAL_DEF.screens.filter(
		( s ) => ! coversViewport( s, 'phone' )
	);
	assert.ok( desktopOnly.length > 0, 'phone coverage is trimmed' );
	assert.ok(
		REAL_DEF.screens.some( ( s ) => coversViewport( s, 'phone' ) ),
		'phone is not dropped entirely'
	);
} );

test( 'makeShotComparer records where a changed screen differs', () => {
	const base = encodePng( 100, 40, () => BG );
	const pr = encodePng( 100, 40, ( x, y ) =>
		x >= 40 && x < 50 && y >= 10 && y < 14 ? [ 20, 20, 20 ] : BG
	);
	const root = tmp();
	const prDir = path.join( root, 'pr' );
	const baseDir = path.join( root, 'main' );
	for ( const [ dir, buf ] of [
		[ prDir, pr ],
		[ baseDir, base ],
	] ) {
		fs.mkdirSync( path.join( dir, 'desktop' ), { recursive: true } );
		fs.writeFileSync( path.join( dir, 'desktop/chat.png' ), buf );
	}
	const sha = ( b ) => createHash( 'sha256' ).update( b ).digest( 'hex' );
	const same = makeShotComparer( {
		prDir,
		baseDir,
		prHashes: { 'desktop/chat.png': sha( pr ) },
		baseHashes: { 'desktop/chat.png': sha( base ) },
		def: DEF,
	} );
	assert.equal( same( 'desktop/chat.png' ), false );
	assert.deepEqual( same.details[ 'desktop/chat.png' ], {
		width: 100,
		height: 40,
		sizeChanged: false,
		boxes: [ { x: 34, y: 4, w: 22, h: 16 } ],
	} );
} );

test( 'buildSlides: carries the boxes of a changed screen and drops bad ones', () => {
	const rows = diffShots(
		{ 'desktop/chat.png': H2, 'desktop/chat-reply.png': H1 },
		{ 'desktop/chat.png': H1 },
		DEF
	);
	const slides = buildSlides( {
		rows,
		def: DEF,
		headSha: HEAD,
		details: {
			'desktop/chat.png': {
				width: 100,
				height: 40,
				sizeChanged: false,
				boxes: [
					{ x: 34, y: 4, w: 22, h: 16 },
					{ x: 90, y: 30, w: 50, h: 5 }, // runs off the image
					{ x: -1, y: 0, w: 5, h: 5 },
				],
			},
			'desktop/chat-reply.png': {
				width: 100,
				height: 40,
				sizeChanged: false,
				boxes: [ { x: 1, y: 1, w: 5, h: 5 } ],
			},
		},
	} );
	const chat = slides.find( ( s ) => s.title === 'Chat — desktop' );
	assert.equal( chat.w, 100 );
	assert.equal( chat.h, 40 );
	assert.deepEqual( chat.boxes, [ { x: 34, y: 4, w: 22, h: 16 } ] );
	// A new screen has no before, so nothing to outline.
	const fresh = slides.find( ( s ) => s.title === 'Chat — reply — desktop' );
	assert.equal( fresh.boxes, undefined );
} );

test( 'publish-pr: keeps the before image in the gallery, and comments on an unchanged screen PR', async ( t ) => {
	const root = tmp();
	const remote = path.join( root, 'remote.git' );
	spawnSync( 'git', [ 'init', '--bare', remote ] );
	const white = encodePng( 8, 8, () => [ 255, 255, 255 ] );
	const black = encodePng( 8, 8, () => [ 0, 0, 0 ] );
	const screens = path.join( root, 'screens.json' );
	fs.writeFileSync(
		screens,
		JSON.stringify( {
			viewports: [ { id: 'desktop', title: 'Desktop', label: '8×8' } ],
			screens: [ { id: 'chat', title: 'Chat' } ],
		} )
	);
	await openStore( {
		dir: path.join( root, 'seed' ),
		remote,
	} ).commitAndPush( ( dir ) => {
		fs.mkdirSync( path.join( dir, 'main/desktop' ), { recursive: true } );
		fs.writeFileSync( path.join( dir, 'main/desktop/chat.png' ), white );
		fs.writeFileSync(
			path.join( dir, 'main/manifest.json' ),
			JSON.stringify( {
				sha: SHA_A,
				capturedAt: '2026-01-15T10:00:00.000Z',
				files: {
					'desktop/chat.png': createHash( 'sha256' )
						.update( white )
						.digest( 'hex' ),
				},
			} )
		);
	}, 'seed' );

	const saved = { ...process.env };
	const realFetch = globalThis.fetch;
	t.after( () => {
		process.env = saved;
		globalThis.fetch = realFetch;
	} );
	let changedFile = 'src/a.js';
	globalThis.fetch = async ( url ) =>
		new Response(
			JSON.stringify(
				String( url ).includes( '/files' )
					? [ { filename: changedFile } ]
					: { head: { sha: HEAD } }
			)
		);

	/**
	 * Publishes one capture and returns the step outputs.
	 *
	 * @param {string} name Run name.
	 * @param {Buffer} shot Captured image.
	 * @return {Promise<string>} GITHUB_OUTPUT contents.
	 */
	const publish = async ( name, shot ) => {
		const dir = path.join( root, name );
		fs.mkdirSync( path.join( dir, 'shots/desktop' ), { recursive: true } );
		fs.writeFileSync( path.join( dir, 'shots/desktop/chat.png' ), shot );
		Object.assign( process.env, {
			REPO: 'o/r',
			PR_NUMBER: '7',
			HEAD_SHA: HEAD,
			GITHUB_TOKEN: 't',
			RUN_URL: RUN,
			SCREENS_FILE: screens,
			SHOTS_DIR: path.join( dir, 'shots' ),
			COMMENT_PATH: path.join( dir, 'comment.md' ),
			GALLERY_BASE_URL: 'https://o.github.io/r',
			GITHUB_OUTPUT: path.join( dir, 'output' ),
			STORE_REMOTE: remote,
			STORE_DIR: path.join( dir, 'store' ),
		} );
		await main( 'publish-pr' );
		return fs.readFileSync( path.join( dir, 'output' ), 'utf8' );
	};

	await publish( 'changed', black );
	const store = openStore( { dir: path.join( root, 'check' ), remote } );
	const { slides } = store.read( 'pr-7/slides.json' );
	assert.equal( slides[ 0 ].before, `${ HEAD }/before/desktop/chat.png` );
	assert.deepEqual(
		fs.readFileSync( path.join( store.root, 'pr-7', slides[ 0 ].before ) ),
		white
	);

	assert.match( await publish( 'screen-file', white ), /needs_comment=true/ );
	changedFile = 'readme.txt';
	assert.match( await publish( 'other-file', white ), /needs_comment=false/ );
} );
