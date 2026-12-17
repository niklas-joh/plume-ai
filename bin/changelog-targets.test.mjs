import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { ApiError } from './pr-changelog.mjs';
import {
	TARGETS,
	defaultTarget,
	reaches,
	resolveTarget,
	safeFiles,
	shipsInFree,
	shipsInPro,
} from './changelog-targets.mjs';

test( 'TARGETS lists the three tags an author can write', () => {
	assert.deepEqual( TARGETS, [ 'free', 'pro', 'both' ] );
} );

test( 'shipsInPro is true only for what the Plume Pro zip carries', () => {
	for ( const path of [
		'plume-pro/includes/Licensing/Freemius.php',
		'plume-pro/assets/admin/x.css',
		'plume-pro/src/index.js',
		'plume-pro/languages/plume-pro.pot',
		'plume-pro/plume-pro.php',
	] ) {
		assert.equal( shipsInPro( path ), true, path );
	}
	for ( const path of [
		'plume-pro/tests/Unit/FooTest.php',
		'plume-pro/readme.txt',
		'plume-pro/composer.json',
		'plume-pro/composer.lock',
		'plume-pro/phpunit.xml.dist',
		'plume-pro/phpcs.xml.dist',
		'plume-pro/plume-pro.php.bak',
		'includes/Foo.php',
		'plume.php',
		'xplume-pro/includes/a.php',
	] ) {
		assert.equal( shipsInPro( path ), false, path );
	}
} );

test( 'shipsInFree is true only for what the Plume AI zip carries', () => {
	for ( const path of [
		'includes/Chat/Handler.php',
		'languages/plume.pot',
		'assets/admin/plume-admin-widgets.css',
		'src/chat/index.js',
		'plume.php',
		'uninstall.php',
		'composer.json',
		'composer.lock',
	] ) {
		assert.equal( shipsInFree( path ), true, path );
	}
	for ( const path of [
		'readme.txt',
		'plume-pro/includes/Licensing/Freemius.php',
		'plume-pro/plume-pro.php',
		'plume-proxy/src/index.ts',
		'docs/guide.md',
		'.github/workflows/ci.yml',
		'bin/readme-changelog.mjs',
		'tests/Unit/FooTest.php',
		'CHANGELOG.md',
		'includes-extra/a.php',
	] ) {
		assert.equal( shipsInFree( path ), false, path );
	}
} );

test( 'a Plume Pro source file is never counted as shipped in the free plugin', () => {
	assert.equal( shipsInFree( 'plume-pro/includes/x.php' ), false );
	assert.equal( shipsInFree( 'plume-pro/src/x.js' ), false );
} );

test( 'defaultTarget follows the files a PR changes', () => {
	assert.equal( defaultTarget( [ 'plume-pro/includes/A.php' ] ), 'pro' );
	assert.equal(
		defaultTarget( [
			'plume-pro/includes/A.php',
			'plume-pro/tests/ATest.php',
			'docs/pro.md',
		] ),
		'pro'
	);
	assert.equal( defaultTarget( [ 'includes/A.php' ] ), 'free' );
	assert.equal( defaultTarget( [ 'includes/A.php', 'docs/a.md' ] ), 'free' );
	// Neither plugin: the Worker, docs and CI keep today's behaviour.
	assert.equal( defaultTarget( [ 'docs/a.md' ] ), 'free' );
	assert.equal( defaultTarget( [ 'plume-proxy/src/index.ts' ] ), 'free' );
	assert.equal( defaultTarget( [ '.github/workflows/ci.yml' ] ), 'free' );
	assert.equal( defaultTarget( [ 'plume-pro/tests/ATest.php' ] ), 'free' );
	assert.equal( defaultTarget( [] ), 'free' );
	assert.equal(
		defaultTarget( [ 'includes/A.php', 'plume-pro/includes/B.php' ] ),
		'ambiguous'
	);
} );

test( 'defaultTarget treats an unknown file list as free', () => {
	assert.equal( defaultTarget( null ), 'free' );
	assert.equal( defaultTarget( undefined ), 'free' );
} );

test( 'defaultTarget counts the old name of a renamed file', () => {
	assert.equal(
		defaultTarget( [
			{
				filename: 'plume-pro/tests/New.php',
				previous_filename: 'plume-pro/includes/Old.php',
			},
		] ),
		'pro'
	);
	assert.equal(
		defaultTarget( [
			{
				filename: 'plume-pro/includes/New.php',
				previous_filename: 'includes/Old.php',
			},
		] ),
		'ambiguous'
	);
} );

test( 'defaultTarget is ambiguous when GitHub hit its 3000 file cap', () => {
	const files = Array.from(
		{ length: 3000 },
		( _, i ) => `docs/file-${ i }.md`
	);
	assert.equal( defaultTarget( files ), 'ambiguous' );
	assert.equal( defaultTarget( files.slice( 0, 2999 ) ), 'free' );
} );

test( 'an explicit tag always wins over the files', () => {
	const proFiles = [ 'plume-pro/includes/A.php' ];
	assert.deepEqual( resolveTarget( 'free', proFiles ), {
		target: 'free',
		explicit: true,
	} );
	assert.deepEqual( resolveTarget( 'both', null ), {
		target: 'both',
		explicit: true,
	} );
	assert.deepEqual( resolveTarget( 'pro', [ 'includes/A.php' ] ), {
		target: 'pro',
		explicit: true,
	} );
} );

test( 'an untagged line takes the default target of the files', () => {
	assert.deepEqual( resolveTarget( null, [ 'plume-pro/includes/A.php' ] ), {
		target: 'pro',
		explicit: false,
	} );
	assert.deepEqual( resolveTarget( null, [ 'includes/A.php' ] ), {
		target: 'free',
		explicit: false,
	} );
	assert.deepEqual( resolveTarget( null, null ), {
		target: 'free',
		explicit: false,
	} );
	assert.deepEqual(
		resolveTarget( null, [ 'includes/A.php', 'plume-pro/includes/B.php' ] ),
		{ target: 'ambiguous', explicit: false }
	);
} );

test( 'reaches: both reaches both sides, ambiguous reaches free only', () => {
	assert.equal( reaches( 'free', 'free' ), true );
	assert.equal( reaches( 'free', 'pro' ), false );
	assert.equal( reaches( 'pro', 'free' ), false );
	assert.equal( reaches( 'pro', 'pro' ), true );
	assert.equal( reaches( 'both', 'free' ), true );
	assert.equal( reaches( 'both', 'pro' ), true );
	assert.equal( reaches( 'ambiguous', 'free' ), true );
	assert.equal( reaches( 'ambiguous', 'pro' ), false );
} );

test( 'safeFiles gives the files, and null with one warning per PR on an ApiError', () => {
	const warnings = [];
	const warn = ( m ) => warnings.push( m );
	const files = safeFiles( () => [ 'includes/A.php' ], warn );
	assert.deepEqual( files( 5 ), [ 'includes/A.php' ] );
	assert.deepEqual( warnings, [] );

	const broken = safeFiles( () => {
		throw new ApiError( 'boom', 500 );
	}, warn );
	assert.equal( broken( 7 ), null );
	assert.equal( broken( 7 ), null );
	assert.equal( broken( 8 ), null );
	assert.equal( warnings.length, 2 );
	assert.match( warnings[ 0 ], /#7/ );
	assert.match( warnings[ 1 ], /#8/ );
} );

test( 'safeFiles rethrows anything that is not an ApiError', () => {
	const files = safeFiles(
		() => {
			throw new TypeError( 'bug' );
		},
		() => {}
	);
	assert.throws( () => files( 1 ), TypeError );
} );

// The path table is a copy of what bin/build-wporg.sh and bin/build-pro.sh ship.
// Fail when either script ships a top-level folder or file the table has no rule for.
const read = ( name ) =>
	readFileSync( fileURLToPath( new URL( name, import.meta.url ) ), 'utf8' );
const includes = ( script ) =>
	[ ...script.matchAll( /--include='([^']+)'/g ) ].map( ( m ) => m[ 1 ] );
// vendor/ is build output and readme.txt, CHANGELOG.md are release notes: none is a source change.
const NOT_SOURCE = new Set( [ 'vendor/***', 'readme.txt', 'CHANGELOG.md' ] );

test( 'every top-level path the free zip ships has a rule', () => {
	for ( const item of includes( read( 'build-wporg.sh' ) ) ) {
		if ( NOT_SOURCE.has( item ) ) {
			continue;
		}
		const sample = item.endsWith( '/***' )
			? item.replace( '/***', '/x/y.txt' )
			: item;
		assert.equal( shipsInFree( sample ), true, item );
	}
} );

test( 'every top-level path the Pro zip ships has a rule', () => {
	for ( const item of includes( read( 'build-pro.sh' ) ) ) {
		if ( NOT_SOURCE.has( item ) ) {
			continue;
		}
		const sample = item.endsWith( '/***' )
			? item.replace( '/***', '/x/y.txt' )
			: item;
		assert.equal( shipsInPro( `plume-pro/${ sample }` ), true, item );
	}
} );
