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

test( 'faultsOn reports sideways scroll when scroll exceeds 1', () => {
	assert.ok(
		faultsOn( seen( { sideways: 2 } ), false, false, 'laptop' ).some(
			( [ check ] ) => check === 'sideways'
		)
	);
} );

test( 'faultsOn does not report sideways when scroll is 1 or less', () => {
	assert.ok(
		! faultsOn( seen( { sideways: 1 } ), false, false, 'laptop' ).some(
			( [ check ] ) => check === 'sideways'
		)
	);
} );

test( 'faultsOn reports title count greater than zero on a made page', () => {
	assert.ok(
		faultsOn( seen( { titles: 2 } ), true, false, 'laptop' ).some(
			( [ check ] ) => check === 'title'
		)
	);
} );

test( 'faultsOn does not report title on an unmade page', () => {
	assert.ok(
		! faultsOn( seen( { titles: 2 } ), false, false, 'laptop' ).some(
			( [ check ] ) => check === 'title'
		)
	);
} );

test( 'faultsOn reports opening when not exactly one', () => {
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

test( 'faultsOn reports squeezed only on laptop', () => {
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

test( 'faultsOn form checks are gated on the form flag', () => {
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

test( 'faultsOn reports form-unseen and form-outside when form is present', () => {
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
