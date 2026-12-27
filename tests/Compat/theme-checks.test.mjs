import { test } from 'node:test';
import assert from 'node:assert/strict';
import { faultsOn } from './theme-checks.mjs';

const seen = ( overrides = {} ) => ( {
	titles: 0,
	openings: 1,
	openingWidth: 500,
	missing: [],
	sideways: 0,
	fields: 1,
	unseen: 0,
	outside: 0,
	...overrides,
} );

test( 'a page that scrolls sideways is a fault', () => {
	assert.ok(
		faultsOn( seen( { sideways: 2 } ), false, false, 'laptop' ).some(
			( [ check ] ) => check === 'sideways'
		)
	);
} );

test( 'a single pixel of sideways scroll is not a fault', () => {
	assert.ok(
		! faultsOn( seen( { sideways: 1 } ), false, false, 'laptop' ).some(
			( [ check ] ) => check === 'sideways'
		)
	);
} );

test( 'a made page that shows the theme title is a fault', () => {
	assert.ok(
		faultsOn( seen( { titles: 2 } ), true, false, 'laptop' ).some(
			( [ check ] ) => check === 'title'
		)
	);
} );

test( 'an ordinary page may show its title', () => {
	assert.ok(
		! faultsOn( seen( { titles: 2 } ), false, false, 'laptop' ).some(
			( [ check ] ) => check === 'title'
		)
	);
} );

test( 'a made page needs exactly one opening', () => {
	assert.ok(
		faultsOn( seen( { openings: 0 } ), true, false, 'laptop' ).some(
			( [ check ] ) => check === 'opening'
		)
	);
	assert.ok(
		faultsOn( seen( { openings: 2 } ), true, false, 'laptop' ).some(
			( [ check ] ) => check === 'opening'
		)
	);
	assert.ok(
		! faultsOn( seen(), true, false, 'laptop' ).some(
			( [ check ] ) => check === 'opening'
		)
	);
} );

test( 'a narrow opening is a fault on a laptop only', () => {
	const narrow = seen( { openings: 1, openingWidth: 100 } );
	assert.ok(
		faultsOn( narrow, true, false, 'laptop' ).some(
			( [ check ] ) => check === 'squeezed'
		)
	);
	assert.ok(
		! faultsOn( narrow, true, false, 'phone' ).some(
			( [ check ] ) => check === 'squeezed'
		)
	);
} );

test( 'form fields are only judged when the page has a form', () => {
	const noFields = seen( { fields: 0 } );
	assert.ok(
		! faultsOn( noFields, false, false, 'laptop' ).some(
			( [ check ] ) => check === 'form-missing'
		)
	);
	assert.ok(
		faultsOn( noFields, false, true, 'laptop' ).some(
			( [ check ] ) => check === 'form-missing'
		)
	);
} );

test( 'unreadable or overflowing form fields are faults', () => {
	assert.ok(
		faultsOn( seen( { unseen: 1 } ), false, true, 'laptop' ).some(
			( [ check ] ) => check === 'form-unseen'
		)
	);
	assert.ok(
		faultsOn( seen( { outside: 1 } ), false, true, 'laptop' ).some(
			( [ check ] ) => check === 'form-outside'
		)
	);
} );
