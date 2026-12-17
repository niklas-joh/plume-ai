import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { ApiError } from './pr-changelog.mjs';
import {
	PLANS,
	TARGETS,
	defaultTarget,
	parsePlan,
	reaches,
	resolveTarget,
	safeFiles,
	shipsInFree,
	shipsInPro,
	titleReaches,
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

test( 'PLANS lists the four values a Plan line may hold', () => {
	assert.deepEqual( PLANS, [ 'free', 'pro', 'both', 'internal' ] );
} );

test( 'parsePlan reads each value, in any case, with a bullet, spaces or a full stop', () => {
	for ( const [ body, plan ] of [
		[ 'Plan: free', 'free' ],
		[ 'Plan: pro', 'pro' ],
		[ 'Plan: both', 'both' ],
		[ 'Plan: internal', 'internal' ],
		[ 'PLAN: Free', 'free' ],
		[ 'plan:PRO', 'pro' ],
		[ '- Plan: both', 'both' ],
		[ '* Plan: internal', 'internal' ],
		[ '   Plan :   free   ', 'free' ],
		[ 'Plan: free.', 'free' ],
		[ 'Plan: Internal. ', 'internal' ],
		[ '## Plan and social\n\nPlan: pro\nSocial: none', 'pro' ],
		[ 'Plan: free\r\nSocial: none', 'free' ],
	] ) {
		assert.deepEqual(
			parsePlan( body ),
			{ plan, invalid: null },
			JSON.stringify( body )
		);
	}
} );

test( 'parsePlan finds nothing when the line is absent or blank', () => {
	for ( const body of [
		'',
		null,
		undefined,
		'No plan here.',
		'Plan:',
		'Plan:   ',
		'- Plan:',
		'Test plan: run it',
		'The Plan: free is in the middle',
	] ) {
		assert.deepEqual(
			parsePlan( body ),
			{ plan: null, invalid: null },
			String( body )
		);
	}
} );

test( 'parsePlan skips HTML comments, so the template examples never count', () => {
	const template = [
		'## Plan and social',
		'<!-- Plan: free, pro, both or internal.',
		'Plan: pro',
		'-->',
		'Plan:',
		'<!-- one line comment, Plan: both -->',
		'Social:',
	].join( '\n' );
	assert.deepEqual( parsePlan( template ), { plan: null, invalid: null } );
	assert.deepEqual( parsePlan( `${ template }\nPlan: internal` ), {
		plan: 'internal',
		invalid: null,
	} );
	// A line that touches a comment is skipped whole, as for Changelog lines.
	assert.deepEqual( parsePlan( 'Plan: free <!-- note -->' ), {
		plan: null,
		invalid: null,
	} );
	// An unclosed comment hides the rest of the description.
	assert.deepEqual( parsePlan( '<!-- never closed\nPlan: free' ), {
		plan: null,
		invalid: null,
	} );
} );

test( 'parsePlan reports any other text as invalid, two values included', () => {
	for ( const [ body, invalid ] of [
		[ 'Plan: paid', 'paid' ],
		[ 'Plan: free or pro', 'free or pro' ],
		[ 'Plan: free, pro', 'free, pro' ],
		[ 'Plan: free pro', 'free pro' ],
		[ 'Plan: free/pro', 'free/pro' ],
		[ 'Plan: none', 'none' ],
		[ 'Plan: [free]', '[free]' ],
		[ 'Plan: free..', 'free..' ],
	] ) {
		assert.deepEqual( parsePlan( body ), { plan: null, invalid }, body );
	}
} );

test( 'parsePlan: the first filled line wins, blank lines before it are skipped', () => {
	assert.equal( parsePlan( 'Plan: free\nPlan: pro' ).plan, 'free' );
	assert.equal( parsePlan( 'Plan:\nPlan: pro\nPlan: free' ).plan, 'pro' );
	// A first filled line that is invalid is not rescued by a later valid one.
	assert.deepEqual( parsePlan( 'Plan: nope\nPlan: free' ), {
		plan: null,
		invalid: 'nope',
	} );
	assert.deepEqual( parsePlan( 'Plan: free\nPlan: nope' ), {
		plan: 'free',
		invalid: null,
	} );
} );

test( 'parsePlan cuts invalid text to 40 characters and removes control characters', () => {
	const r = parsePlan(
		`Plan: ::error::bo\u0007om\u001b[31m\u202e ${ 'x'.repeat( 100 ) }`
	);
	assert.equal( r.plan, null );
	assert.ok( r.invalid.length <= 40, r.invalid );
	assert.doesNotMatch(
		r.invalid,
		/[\u0000-\u0009\u000b-\u001f\u007f\u202e]/
	);
	assert.equal(
		parsePlan( `Plan: ${ 'y'.repeat( 500 ) }` ).invalid.length,
		40
	);
} );

test( 'resolveTarget: a tag beats the Plan, the Plan beats the files, the files come last', () => {
	const proFiles = [ 'plume-pro/includes/A.php' ];
	const mixed = [ 'includes/A.php', 'plume-pro/includes/B.php' ];
	assert.deepEqual( resolveTarget( 'free', proFiles, 'pro' ), {
		target: 'free',
		explicit: true,
	} );
	assert.deepEqual( resolveTarget( 'pro', null, 'internal' ), {
		target: 'pro',
		explicit: true,
	} );
	for ( const [ plan, target ] of [
		[ 'free', 'free' ],
		[ 'pro', 'pro' ],
		[ 'both', 'both' ],
		[ 'internal', 'none' ],
	] ) {
		// The files are ignored, even ones that would be ambiguous.
		assert.deepEqual( resolveTarget( null, mixed, plan ), {
			target,
			explicit: false,
		} );
		assert.deepEqual( resolveTarget( null, proFiles, plan ), {
			target,
			explicit: false,
		} );
	}
	assert.deepEqual( resolveTarget( null, proFiles, null ), {
		target: 'pro',
		explicit: false,
	} );
	assert.deepEqual( resolveTarget( null, mixed, null ), {
		target: 'ambiguous',
		explicit: false,
	} );
} );

test( 'reaches: none (an internal PR) reaches neither page', () => {
	assert.equal( reaches( 'none', 'free' ), false );
	assert.equal( reaches( 'none', 'pro' ), false );
} );

test( 'titleReaches follows the Plan, and the files only without one', () => {
	const noFiles = () => {
		throw new Error( 'files must not be read when there is a Plan' );
	};
	for ( const [ plan, free, pro ] of [
		[ 'free', true, false ],
		[ 'pro', false, true ],
		[ 'both', true, true ],
		[ 'internal', false, false ],
	] ) {
		assert.equal( titleReaches( 'free', plan, noFiles ), free, plan );
		assert.equal( titleReaches( 'pro', plan, noFiles ), pro, plan );
	}
	const files = ( list ) => () => list;
	assert.equal(
		titleReaches( 'pro', null, files( [ 'plume-pro/includes/A.php' ] ) ),
		true
	);
	assert.equal(
		titleReaches( 'free', null, files( [ 'plume-pro/includes/A.php' ] ) ),
		false
	);
	assert.equal( titleReaches( 'free', null, files( null ) ), true );
	assert.equal( titleReaches( 'pro', null, files( null ) ), false );
	const mixed = files( [ 'includes/A.php', 'plume-pro/includes/B.php' ] );
	assert.equal( titleReaches( 'free', null, mixed ), true );
	assert.equal( titleReaches( 'pro', null, mixed ), false );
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

test( 'parsePlan skips a Plan line that points at a plan file', () => {
	assert.deepEqual(
		parsePlan( '- Plan: /mnt/project-files/wave-plans/x/PLAN.md' ),
		{ plan: null, invalid: null }
	);
	assert.deepEqual( parsePlan( 'Plan: docs/plan.md\nPlan: pro' ), {
		plan: 'pro',
		invalid: null,
	} );
	assert.deepEqual( parsePlan( 'Plan: paid' ), {
		plan: null,
		invalid: 'paid',
	} );
} );
