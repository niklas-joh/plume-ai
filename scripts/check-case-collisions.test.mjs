// Unit tests for check-case-collisions.mjs. Run: npm run test:scripts
import { after, test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { execFileSync, spawnSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';

import { findCaseCollisions } from './check-case-collisions.mjs';

const SCRIPT = fileURLToPath(
	new URL( './check-case-collisions.mjs', import.meta.url )
);
const REPO_ROOT = fileURLToPath( new URL( '..', import.meta.url ) );

/**
 * The environment without any GIT_* variables.
 *
 * Git hooks export GIT_DIR / GIT_INDEX_FILE, which would point the temp-repo
 * commands at the real repository if these tests ever ran inside a hook.
 *
 * @param {Object} extra Variables to add.
 * @return {Object} Environment for child processes.
 */
function cleanEnv( extra = {} ) {
	const env = {};
	for ( const [ key, value ] of Object.entries( process.env ) ) {
		if ( ! key.startsWith( 'GIT_' ) ) {
			env[ key ] = value;
		}
	}
	return { ...env, ...extra };
}

/**
 * Creates an empty temporary directory (symlinks resolved).
 *
 * @return {string} Absolute path.
 */
const tempDirs = [];

after( () => {
	for ( const dir of tempDirs ) {
		fs.rmSync( dir, { recursive: true, force: true } );
	}
} );

function tempDir() {
	const dir = fs.realpathSync(
		fs.mkdtempSync( path.join( os.tmpdir(), 'plume-case-' ) )
	);
	tempDirs.push( dir );
	return dir;
}

/**
 * Creates a temp git repo whose index holds the given paths.
 *
 * Entries are written to the index only, so colliding names can be staged
 * even on a case-insensitive filesystem.
 *
 * @param {string[]} paths Paths to add to the index.
 * @return {string} Repository directory.
 */
function tempRepo( paths ) {
	const dir = tempDir();
	const git = ( args, input ) =>
		execFileSync( 'git', args, {
			cwd: dir,
			env: cleanEnv(),
			input,
			encoding: 'utf8',
		} ).trim();
	git( [ 'init', '-q' ] );
	const blob = git( [ 'hash-object', '-w', '--stdin' ], 'x\n' );
	for ( const p of paths ) {
		git( [
			'update-index',
			'--add',
			'--cacheinfo',
			`100644,${ blob },${ p }`,
		] );
	}
	return dir;
}

/**
 * Runs the CLI in a directory.
 *
 * @param {string} cwd Working directory.
 * @param {Object} env Environment.
 * @return {{status: number, stderr: string}} Result.
 */
function runCli( cwd, env = cleanEnv() ) {
	const res = spawnSync( process.execPath, [ SCRIPT ], {
		cwd,
		env,
		encoding: 'utf8',
	} );
	return { status: res.status, stderr: res.stderr };
}

const kinds = ( groups ) => groups.map( ( g ) => g.kind );

test( '1. exact path duplicate that differs only in case', () => {
	const groups = findCaseCollisions( [ 'src/a/Foo.js', 'src/a/foo.js' ] );
	assert.equal( groups.length, 1 );
	assert.equal( groups[ 0 ].kind, 'path' );
	assert.deepEqual( groups[ 0 ].paths, [ 'src/a/Foo.js', 'src/a/foo.js' ] );
} );

test( '2. stem collision across extensions (the FirstResult bug)', () => {
	const groups = findCaseCollisions( [
		'src/a/FirstResult.jsx',
		'src/a/firstResult.js',
	] );
	assert.equal( groups.length, 1 );
	assert.equal( groups[ 0 ].kind, 'module' );
	assert.equal( groups[ 0 ].key, 'src/a/firstresult' );
	assert.deepEqual( groups[ 0 ].paths, [
		'src/a/FirstResult.jsx',
		'src/a/firstResult.js',
	] );
} );

test( '3. stem collisions for .ts, .tsx, .mjs, .cjs and .json', () => {
	for ( const [ a, b ] of [
		[ 'src/Foo.ts', 'src/foo.tsx' ],
		[ 'src/Foo.mjs', 'src/foo.js' ],
		[ 'src/Foo.cjs', 'src/foo.ts' ],
		[ 'src/Foo.json', 'src/foo.jsx' ],
	] ) {
		assert.deepEqual(
			kinds( findCaseCollisions( [ a, b ] ) ),
			[ 'module' ],
			`${ a } + ${ b }`
		);
	}
} );

test( '4. directory collision is reported once, as a directory group', () => {
	const groups = findCaseCollisions( [ 'src/Admin/a.js', 'src/admin/b.js' ] );
	assert.equal( groups.length, 1 );
	assert.equal( groups[ 0 ].kind, 'directory' );
	assert.deepEqual( groups[ 0 ].paths, [ 'src/Admin', 'src/admin' ] );
} );

test( '5. directory against module (./foo resolves to either)', () => {
	const groups = findCaseCollisions( [
		'src/a/Foo/index.js',
		'src/a/foo.js',
	] );
	assert.equal( groups.length, 1 );
	assert.equal( groups[ 0 ].kind, 'module' );
	assert.deepEqual( groups[ 0 ].paths, [ 'src/a/Foo/', 'src/a/foo.js' ] );
} );

test( '6. README.md and readme.txt are not flagged', () => {
	assert.deepEqual( findCaseCollisions( [ 'README.md', 'readme.txt' ] ), [] );
} );

test( '7. same stem and same case with different extensions is not flagged', () => {
	assert.deepEqual(
		findCaseCollisions( [ 'src/a/foo.js', 'src/a/foo.jsx' ] ),
		[]
	);
} );

test( '8. same stem in different directories is not flagged', () => {
	assert.deepEqual(
		findCaseCollisions( [
			'src/shared/usageBreakdown.js',
			'src/usage/components/UsageBreakdown.jsx',
		] ),
		[]
	);
} );

test( '9. test files: only one trailing extension is stripped', () => {
	assert.deepEqual(
		kinds(
			findCaseCollisions( [
				'tests/js/Foo.test.jsx',
				'tests/js/foo.test.js',
			] )
		),
		[ 'module' ]
	);
	assert.deepEqual(
		findCaseCollisions( [ 'tests/js/foo.test.js', 'tests/js/foo.jsx' ] ),
		[]
	);
} );

test( '10. empty input, and output is sorted', () => {
	assert.deepEqual( findCaseCollisions( [] ), [] );
	const input = [
		'b/Foo.js',
		'b/foo.jsx',
		'a/X.js',
		'a/x.js',
		'C/q.js',
		'c/r.js',
	];
	const one = findCaseCollisions( input );
	const two = findCaseCollisions( [ ...input ].reverse() );
	assert.deepEqual( one, two );
	assert.deepEqual(
		one.map( ( g ) => `${ g.kind }:${ g.key }` ),
		[ 'directory:c', 'module:b/foo', 'path:a/x.js' ]
	);
} );

test( '11. CLI fails on a repo whose index has colliding names', () => {
	const dir = tempRepo( [ 'src/Foo.jsx', 'src/foo.js', 'README.md' ] );
	const { status, stderr } = runCli( dir );
	assert.equal( status, 1 );
	assert.match( stderr, /src\/Foo\.jsx/ );
	assert.match( stderr, /src\/foo\.js/ );
} );

test( '12. CLI passes on a clean repo', () => {
	const dir = tempRepo( [
		'src/Foo.jsx',
		'src/bar.js',
		'README.md',
		'readme.txt',
	] );
	assert.equal( runCli( dir ).status, 0 );
} );

test( '13. CLI outside a git work tree warns and exits 0', () => {
	const dir = tempDir();
	for ( const ci of [ undefined, 'true' ] ) {
		const env = cleanEnv( {
			// Stops git finding an enclosing work tree if TMPDIR is inside one.
			GIT_CEILING_DIRECTORIES: path.dirname( dir ),
		} );
		if ( ci ) {
			env.CI = ci;
		} else {
			delete env.CI;
		}
		const { status, stderr } = runCli( dir, env );
		assert.equal( status, 0 );
		assert.match( stderr, /case-collision check skipped/ );
	}
} );

test( '13b. CLI without git installed warns and exits 0', () => {
	const dir = tempDir();
	const { status, stderr } = runCli( dir, cleanEnv( { PATH: '' } ) );
	assert.equal( status, 0 );
	assert.match( stderr, /case-collision check skipped/ );
} );

test( '14. the real repository has no collisions', () => {
	const { status, stderr } = runCli( REPO_ROOT );
	assert.equal( status, 0, stderr );
} );
