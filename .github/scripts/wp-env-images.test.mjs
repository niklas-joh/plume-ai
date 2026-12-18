// Tests for wp-env-images.sh with a pretend docker, so nothing is pulled or pushed.
// Run: node --test .github/scripts/wp-env-images.test.mjs
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import {
	mkdtempSync,
	writeFileSync,
	readFileSync,
	chmodSync,
	existsSync,
} from 'node:fs';
import { tmpdir } from 'node:os';
import { join, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';
import { createRequire } from 'node:module';

const HERE = dirname( fileURLToPath( import.meta.url ) );
const ROOT = join( HERE, '..', '..' );
const SCRIPT = join( HERE, 'wp-env-images.sh' );
const PHP = JSON.parse(
	readFileSync( join( ROOT, '.wp-env.json' ), 'utf8' )
).phpVersion;

// What the script must ask Docker for, as wp-env names them.
const WANTED = [
	'mariadb:lts',
	`wordpress:php${ PHP }`,
	`wordpress:cli-php${ PHP }`,
];

// A docker that records every call. FAIL_PULL is a regular expression: a pull of a matching
// image fails. FAIL_HUB_FIRST=n makes the first n pulls of a Docker Hub name fail, to show
// that a pause and another try gets through.
function fakeDocker( dir ) {
	const bin = join( dir, 'docker' );
	writeFileSync(
		bin,
		`#!/usr/bin/env bash
echo "$*" >> "$DOCKER_LOG"
case "$1" in
  pull)
    img="\${@: -1}"
    if [ -n "\${FAIL_PULL:-}" ] && [[ "$img" =~ $FAIL_PULL ]]; then
      echo "429 Too Many Requests" >&2; exit 1
    fi
    if [ -n "\${FAIL_HUB_FIRST:-}" ] && [[ "$img" != ghcr.io/* ]]; then
      f="$DOCKER_LOG.count.\${img//[:\\/]/_}"
      n=$(cat "$f" 2>/dev/null || echo 0)
      echo $((n + 1)) > "$f"
      if [ "$n" -lt "$FAIL_HUB_FIRST" ]; then echo "429" >&2; exit 1; fi
    fi
    ;;
  login) cat > "$DOCKER_LOG.stdin" ;;
  build) [ -z "\${FAIL_BUILD:-}" ] || exit 1 ;;
esac
exit 0
`
	);
	chmodSync( bin, 0o755 );
	return bin;
}

function run( mode, env = {} ) {
	const dir = mkdtempSync( join( tmpdir(), 'wp-env-images-' ) );
	const log = join( dir, 'log' );
	writeFileSync( log, '' );
	const result = spawnSync( 'bash', [ SCRIPT, mode ], {
		env: {
			PATH: process.env.PATH,
			DOCKER: fakeDocker( dir ),
			DOCKER_LOG: log,
			PULL_FIRST_PAUSE: '0',
			PUSH_FIRST_PAUSE: '0',
			GITHUB_REPOSITORY_OWNER: 'Niklas-Joh',
			GITHUB_REPOSITORY: 'niklas-joh/plume-ai',
			...env,
		},
		encoding: 'utf8',
	} );
	const calls = readFileSync( log, 'utf8' ).split( '\n' ).filter( Boolean );
	return { ...result, calls, dir, log };
}

test( 'pull takes every image from the mirror and tags it with the name wp-env expects', () => {
	const r = run( 'pull' );
	assert.equal( r.status, 0, r.stderr + r.stdout );
	for ( const name of WANTED ) {
		const copy = name.startsWith( 'mariadb' )
			? 'ghcr.io/niklas-joh/wp-env-mariadb:lts'
			: `ghcr.io/niklas-joh/wp-env-wordpress:${ name.split( ':' )[ 1 ] }`;
		assert.ok( r.calls.includes( `pull --quiet ${ copy }` ), copy );
		assert.ok( r.calls.includes( `tag ${ copy } ${ name }` ), name );
	}
	// Docker Hub is never contacted, so it cannot refuse anything.
	assert.equal(
		r.calls.filter(
			( c ) =>
				c.startsWith( 'pull' ) &&
				! c.startsWith( 'pull --quiet ghcr.io/' )
		).length,
		0
	);
} );

test( 'pull falls back to Docker Hub when the mirror does not have the image', () => {
	const r = run( 'pull', { FAIL_PULL: '^ghcr\\.io/' } );
	assert.equal( r.status, 0, r.stderr + r.stdout );
	for ( const name of WANTED ) {
		assert.ok( r.calls.includes( `pull --quiet ${ name }` ), name );
	}
	assert.match(
		r.stdout,
		/::notice::ghcr\.io\/niklas-joh\/wp-env-mariadb:lts is not available/
	);
} );

test( 'pull pauses and tries Docker Hub again after a refusal', () => {
	const r = run( 'pull', {
		FAIL_PULL: '^ghcr\\.io/',
		FAIL_HUB_FIRST: '2',
		PULL_ATTEMPTS: '4',
	} );
	assert.equal( r.status, 0, r.stderr + r.stdout );
	const mariadb = r.calls.filter( ( c ) => c === 'pull --quiet mariadb:lts' );
	assert.equal( mariadb.length, 3, 'two refusals, then success' );
	assert.match( r.stderr, /Try 1 of 4 failed/ );
	assert.match( r.stderr, /Try 2 of 4 failed/ );
} );

test( 'pull fails with a clear message once every try is used up', () => {
	const r = run( 'pull', { FAIL_PULL: '.', PULL_ATTEMPTS: '3' } );
	assert.equal( r.status, 1 );
	assert.match(
		r.stdout,
		/::error::Could not get mariadb:lts from ghcr\.io or Docker Hub after 3 tries/
	);
	// It still goes on to the other images, so one log shows everything that is missing.
	assert.match( r.stdout, /::error::Could not get wordpress:cli-php/ );
	assert.equal(
		r.calls.filter( ( c ) => c === 'pull --quiet mariadb:lts' ).length,
		3
	);
} );

test( 'pull never signs in or pushes', () => {
	const r = run( 'pull', { GITHUB_TOKEN: 'tok_SECRET_VALUE' } );
	assert.equal( r.status, 0 );
	assert.ok( ! r.calls.some( ( c ) => /^(login|push|build)/.test( c ) ) );
} );

test( 'mirror signs in with the token on stdin, never in the arguments', () => {
	const r = run( 'mirror', {
		GITHUB_TOKEN: 'tok_SECRET_VALUE',
		GITHUB_ACTOR: 'octocat',
	} );
	assert.equal( r.status, 0, r.stderr + r.stdout );
	assert.equal(
		readFileSync( `${ r.log }.stdin`, 'utf8' ),
		'tok_SECRET_VALUE'
	);
	assert.ok( ! r.calls.join( '\n' ).includes( 'tok_SECRET_VALUE' ) );
	assert.ok(
		r.calls.includes( 'login ghcr.io --username octocat --password-stdin' )
	);
} );

test( 'mirror pulls from Docker Hub, builds the linked copy and pushes it', () => {
	const r = run( 'mirror', { GITHUB_TOKEN: 'tok' } );
	assert.equal( r.status, 0, r.stderr + r.stdout );
	for ( const name of WANTED ) {
		assert.ok( r.calls.includes( `pull --quiet ${ name }` ), name );
	}
	const pushes = r.calls.filter( ( c ) => c.startsWith( 'push' ) );
	assert.deepEqual( pushes.map( ( c ) => c.split( ' ' ).pop() ).sort(), [
		'ghcr.io/niklas-joh/wp-env-mariadb:lts',
		`ghcr.io/niklas-joh/wp-env-wordpress:cli-php${ PHP }`,
		`ghcr.io/niklas-joh/wp-env-wordpress:php${ PHP }`,
	] );
} );

test( 'mirror keeps the old copy and reports failure when Docker Hub refuses', () => {
	const r = run( 'mirror', {
		GITHUB_TOKEN: 'tok',
		FAIL_PULL: '^mariadb',
		PULL_ATTEMPTS: '2',
	} );
	assert.equal( r.status, 1 );
	assert.match(
		r.stdout,
		/::error::Could not pull mariadb:lts from Docker Hub/
	);
	assert.ok(
		! r.calls.some(
			( c ) => c.startsWith( 'push' ) && c.includes( 'wp-env-mariadb' )
		)
	);
	// The other two are still refreshed.
	assert.equal( r.calls.filter( ( c ) => c.startsWith( 'push' ) ).length, 2 );
} );

test( 'mirror without a token stops before touching Docker', () => {
	const r = run( 'mirror' );
	assert.equal( r.status, 1 );
	assert.match( r.stdout, /GITHUB_TOKEN is not set/ );
	assert.deepEqual( r.calls, [] );
} );

test( 'without a phpVersion the default image tags are used', () => {
	const dir = mkdtempSync( join( tmpdir(), 'wp-env-config-' ) );
	const config = join( dir, 'wp-env.json' );
	writeFileSync( config, '{ "core": null }' );
	const r = run( 'pull', { WP_ENV_CONFIG: config } );
	assert.equal( r.status, 0, r.stderr + r.stdout );
	assert.ok(
		r.calls.includes(
			'tag ghcr.io/niklas-joh/wp-env-wordpress:latest wordpress:latest'
		)
	);
	assert.ok(
		r.calls.includes(
			'tag ghcr.io/niklas-joh/wp-env-wordpress:cli wordpress:cli'
		)
	);
} );

test( 'a phpVersion that is not a version number is refused before Docker is used', () => {
	const dir = mkdtempSync( join( tmpdir(), 'wp-env-config-' ) );
	const config = join( dir, 'wp-env.json' );
	writeFileSync( config, '{ "phpVersion": "8.3\\nRUN evil" }' );
	const r = run( 'mirror', { WP_ENV_CONFIG: config, GITHUB_TOKEN: 'tok' } );
	assert.equal( r.status, 1 );
	assert.match( r.stdout + r.stderr, /not a version like 8\.3/ );
	assert.deepEqual( r.calls, [] );
} );

test( 'an unknown mode prints the usage and fails', () => {
	const r = run( 'whatever' );
	assert.equal( r.status, 2 );
	assert.match( r.stderr, /Usage:/ );
} );

// The image list is copied from @wordpress/env, so check it against the installed copy.
// Skipped when dependencies are not installed (npm ci has not run).
const WP_ENV =
	process.env.WP_ENV_PKG || join( ROOT, 'node_modules/@wordpress/env' );
test(
	'the image list matches what @wordpress/env builds its containers from',
	{
		// Only skipped when nothing was pointed at (WP_ENV_PKG unset) and nothing is
		// installed. In CI WP_ENV_PKG is set, so a changed package layout fails the test.
		skip:
			! process.env.WP_ENV_PKG &&
			! existsSync(
				join( WP_ENV, 'lib/runtime/docker/docker-config.js' )
			),
	},
	() => {
		const compose = readFileSync(
			join( WP_ENV, 'lib/runtime/docker/build-docker-compose-config.js' ),
			'utf8'
		);
		const dockerfiles = readFileSync(
			join( WP_ENV, 'lib/runtime/docker/docker-config.js' ),
			'utf8'
		);

		// Every `image:` in the compose file is one of two kinds: a literal name, or the
		// database image, which wp-env works out from the `mariadbVersion` setting. Any
		// other form is an image this script knows nothing about, so it fails here.
		const all = [ ...compose.matchAll( /\bimage:\s*/g ) ].length;
		const literals = [ ...compose.matchAll( /\bimage:\s*'([^']+)'/g ) ].map(
			( m ) => m[ 1 ]
		);
		const database = [
			...compose.matchAll( /\bimage:\s*dbEnv\.getMariaDBImage\(/g ),
		].length;
		assert.equal(
			literals.length + database,
			all,
			'an image: line has a form this test does not know'
		);
		// One database image for the development site and one for the tests site.
		assert.equal( database, 2 );
		// phpMyAdmin is only started when it is switched on, and a failed pull of it is
		// tolerated, so the script does not copy it. Nothing else may be a literal.
		assert.deepEqual(
			literals.filter( ( name ) => name !== 'phpmyadmin' ),
			[]
		);

		// The database image is `mariadb:<version>`. The script copies `mariadb:lts`, which
		// is what wp-env uses unless `mariadbVersion` (or WP_ENV_MARIADB_VERSION) says
		// otherwise, so check both the default and that this repo sets none.
		const dbEnv = createRequire( import.meta.url )(
			join( WP_ENV, 'lib/config/db-env.js' )
		);
		assert.equal( dbEnv.getMariaDBImage( null ), 'mariadb:lts' );
		const config = JSON.parse(
			readFileSync( join( ROOT, '.wp-env.json' ), 'utf8' )
		);
		assert.equal(
			config.mariadbVersion,
			undefined,
			'.wp-env.json sets mariadbVersion, so wp-env no longer uses mariadb:lts'
		);
		assert.equal(
			Object.values( config.env ?? {} ).some(
				( e ) => e?.mariadbVersion
			),
			false,
			'an environment in .wp-env.json sets mariadbVersion'
		);

		assert.match( dockerfiles, /FROM wordpress\$\{ phpVersion \}/ );
		assert.match( dockerfiles, /FROM wordpress:cli\$\{ phpVersion \}/ );
		assert.match(
			dockerfiles,
			/':php' \+ config\.env\[ env \]\.phpVersion/
		);
		assert.match(
			dockerfiles,
			/'-php' \+ config\.env\[ env \]\.phpVersion/
		);
	}
);
