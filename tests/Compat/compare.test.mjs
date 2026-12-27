import { test } from 'node:test';
import assert from 'node:assert/strict';
import { judge, newFindings, normalise } from './compare.mjs';

const side = ( ...findings ) => ( { findings } );
const fault = ( key, count = 1 ) => ( { key, count, text: key } );
const clean = ( subject ) => ( { subject, base: side(), head: side() } );

test( 'a fault the theme has on both sides does not fail', () => {
	const both = side( fault( 'clear/phone/sideways' ) );
	const verdict = judge(
		[ { subject: 'own', base: both, head: both } ],
		'own'
	);
	assert.deepEqual( verdict.failed, [] );
} );

test( 'only what there is more of with the change is a fault', () => {
	const found = newFindings(
		[ fault( 'axe/contrast', 11 ), fault( 'sideways' ) ],
		[ fault( 'axe/contrast', 12 ), fault( 'title' ) ]
	);
	assert.deepEqual(
		found.map( ( f ) => [ f.key, f.before, f.count ] ),
		[
			[ 'axe/contrast', 11, 12 ],
			[ 'title', 0, 1 ],
		]
	);
} );

test( 'what could not be run on the base is not checked, never a fault', () => {
	const verdict = judge(
		[
			clean( 'own' ),
			clean( 'a' ),
			clean( 'b' ),
			{
				subject: 'stuck',
				base: { error: 'timeout' },
				head: { error: 'timeout' },
			},
		],
		'own'
	);
	assert.deepEqual( verdict.failed, [] );
	assert.deepEqual( verdict.faults, [] );
	assert.equal( verdict.notChecked[ 0 ].subject, 'stuck' );
	assert.ok( ! verdict.checked.includes( 'stuck' ) );
} );

test( 'what runs on the base but not with the change fails', () => {
	const verdict = judge(
		[ { subject: 'own', base: side(), head: { error: 'fatal' } } ],
		'own'
	);
	assert.equal( verdict.faults.length, 1 );
	assert.equal( verdict.failed.length, 1 );
} );

test( 'a run that checked too little does not pass', () => {
	const gone = ( subject ) => ( { subject, skipped: 'download failed' } );
	assert.ok(
		judge( [ clean( 'own' ), clean( 'a' ), gone( 'b' ) ], 'own' ).failed
			.length
	);
	assert.ok(
		judge(
			[ gone( 'own' ), clean( 'a' ), clean( 'b' ), clean( 'c' ) ],
			'own'
		).failed.length
	);
} );

test( 'a message reads the same from either checkout and port', () => {
	const read = ( folder, port, line ) =>
		normalise(
			`[27-Dec-2026 10:00:00 UTC] PHP Warning: x in ${ folder }/includes/A.php on line ${ line } (http://127.0.0.1:${ port }/a.js?ver=${ line }:2:5)`,
			[ folder ]
		);
	assert.equal( read( '/w/base', 8901, 4 ), read( '/w/head', 8902, 9 ) );
} );

test( 'what stops a check on both versions is not a pass', () => {
	const stuck = side( {
		...fault( 'run/TimeoutError' ),
		where: 'Editor',
		blocked: true,
	} );
	const one = { subject: 'a', base: stuck, head: stuck };
	const other = judge( [ clean( 'own' ), one ], 'own' );
	assert.deepEqual( other.faults, [] );
	assert.equal( other.partly[ 0 ].subject, 'a' );
	assert.deepEqual( other.failed, [] );
	assert.equal(
		judge( [ { ...one, subject: 'own' } ], 'own' ).failed.length,
		1
	);
} );

test( "a new design is not blamed for the theme's own fault", () => {
	const on = ( page ) => ( {
		...fault( `${ page }/phone/sideways` ),
		page,
		check: 'phone/sideways',
	} );
	const judged = ( ...head ) =>
		judge(
			[
				{
					subject: 'own',
					base: { pages: [ 'clear' ], findings: [] },
					head: { pages: [ 'clear', 'new' ], findings: head },
				},
			],
			'own'
		).faults.map( ( f ) => f.page );
	assert.deepEqual( judged( on( 'new' ) ), [ 'new' ] );
	assert.ok(
		! judged( on( 'new' ), on( 'ordinary page' ) ).includes( 'new' )
	);
	assert.ok(
		judged( on( 'clear' ), on( 'ordinary page' ) ).includes( 'clear' )
	);
} );

test( 'a new fault on the ordinary page is not suppressed by judge()', () => {
	const on = ( page ) => ( {
		...fault( `${ page }/phone/sideways` ),
		page,
		check: 'phone/sideways',
	} );
	const judged = ( ...head ) =>
		judge(
			[
				{
					subject: 'own',
					base: { pages: [ 'clear' ], findings: [] },
					head: { pages: [ 'clear', 'new' ], findings: head },
				},
			],
			'own'
		).faults.map( ( f ) => f.page );
	assert.ok( judged( on( 'ordinary page' ) ).includes( 'ordinary page' ) );
} );
