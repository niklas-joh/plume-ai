/**
 * Unit tests for the per-feature usage breakdown formatter.
 *
 * @see src/shared/usageBreakdown.js
 */
import { setSettings } from '@wordpress/date';
import {
	BREAKDOWN_FEATURES,
	HIDDEN_FEATURES,
	SHOWN_FEATURES,
	featureLabel,
	formatActions,
	formatMonthLabel,
	formatProducedLine,
	formatProducedList,
	getCurrentMonth,
	getFeatureUsage,
	getMonths,
	getShownCreditsTotal,
} from '../../src/shared/usageBreakdown';

/**
 * Build a recorded month with the given per-feature action counts.
 *
 * @param {string} month   `YYYY-MM`.
 * @param {Object} actions Map of feature to action count.
 * @return {Object} Month entry as `/plume/v1/usage` sends it.
 */
function month( month, actions = {} ) {
	const features = {};
	BREAKDOWN_FEATURES.forEach( ( feature ) => {
		const count = actions[ feature ] ?? 0;
		features[ feature ] = { credits: count * 2, actions: count };
	} );
	return { month, recorded: true, features, total: { credits: 0, actions: 0 } };
}

describe( 'usageBreakdown', () => {
	afterEach( () => {
		setSettings( {} );
	} );

	describe( 'null safety', () => {
		it.each( [ null, undefined, {}, { months: 'x' }, { months: [ null ] }, 'x', 5 ] )(
			'never throws for %p',
			( input ) => {
				expect( getMonths( input ) ).toEqual( [] );
				expect( getCurrentMonth( input ) ).toBeNull();
				expect( formatProducedLine( input ) ).toBe( '' );
				expect( formatProducedList( input ) ).toBe( '' );
				expect( getShownCreditsTotal( input ) ).toBe( 0 );
			}
		);

		it( 'reads a malformed feature entry as zero', () => {
			expect(
				getFeatureUsage( { features: { seo: { credits: 'x' } } }, 'seo' )
			).toEqual( { credits: 0, actions: 0 } );
			expect( getFeatureUsage( null, 'seo' ) ).toEqual( {
				credits: 0,
				actions: 0,
			} );
		} );

		it( 'returns an empty label for a malformed month key', () => {
			expect( formatMonthLabel( '' ) ).toBe( '' );
			expect( formatMonthLabel( 'November' ) ).toBe( '' );
			expect( formatMonthLabel( null ) ).toBe( '' );
		} );
	} );

	describe( 'features', () => {
		it( 'hides images behind the single HIDDEN_FEATURES constant', () => {
			expect( HIDDEN_FEATURES ).toEqual( [ 'images' ] );
			expect( SHOWN_FEATURES ).not.toContain( 'images' );
			expect( SHOWN_FEATURES ).toEqual( [
				'generator',
				'picture',
				'seo',
				'chat',
			] );
		} );

		it( 'labels each feature', () => {
			expect( featureLabel( 'generator' ) ).toBe( 'Post drafts' );
			expect( featureLabel( 'seo' ) ).toBe( 'SEO' );
			expect( featureLabel( 'chat' ) ).toBe( 'Chat' );
			expect( featureLabel( 'unknown' ) ).toBe( '' );
		} );
	} );

	describe( 'formatActions', () => {
		it( 'picks singular and plural forms by the raw count', () => {
			expect( formatActions( 'generator', 1 ) ).toBe( '1 draft' );
			expect( formatActions( 'generator', 2 ) ).toBe( '2 drafts' );
			expect( formatActions( 'seo', 1 ) ).toBe( '1 SEO suggestion' );
			expect( formatActions( 'chat', 3 ) ).toBe( '3 chat messages' );
		} );

		it( 'formats large numbers in the locale', () => {
			expect( formatActions( 'generator', 1234 ) ).toBe(
				`${ ( 1234 ).toLocaleString() } drafts`
			);
		} );

		it( 'returns an empty string for an unknown feature', () => {
			expect( formatActions( 'unknown', 3 ) ).toBe( '' );
		} );
	} );

	describe( 'formatProducedList', () => {
		it( 'lists the most tangible output first and omits zero features', () => {
			expect(
				formatProducedList(
					month( '2026-11', { chat: 4, seo: 30, generator: 12 } )
				)
			).toBe( '12 drafts, 30 SEO suggestions, 4 chat messages' );
			expect(
				formatProducedList( month( '2026-11', { seo: 1 } ) )
			).toBe( '1 SEO suggestion' );
		} );

		it( 'leaves images out even when the count is not zero', () => {
			expect(
				formatProducedList(
					month( '2026-11', { generator: 2, images: 9 } )
				)
			).toBe( '2 drafts' );
			expect(
				formatProducedList( month( '2026-11', { images: 9 } ) )
			).toBe( '' );
		} );

		it( 'returns an empty string for an all-zero or unrecorded month', () => {
			expect( formatProducedList( month( '2026-11' ) ) ).toBe( '' );
			expect(
				formatProducedList( {
					...month( '2026-11', { generator: 3 } ),
					recorded: false,
				} )
			).toBe( '' );
		} );
	} );

	describe( 'formatProducedLine', () => {
		it( 'describes the current month on this site', () => {
			const breakdown = {
				months: [
					month( '2026-11', { generator: 12, seo: 30 } ),
					month( '2026-10', { generator: 99 } ),
				],
			};
			expect( getCurrentMonth( breakdown ).month ).toBe( '2026-11' );
			expect( formatProducedLine( breakdown ) ).toBe(
				'This month on this site: 12 drafts, 30 SEO suggestions.'
			);
		} );

		it( 'says nothing when the current month is unrecorded or empty', () => {
			expect(
				formatProducedLine( {
					months: [
						{ ...month( '2026-11', { generator: 1 } ), recorded: false },
					],
				} )
			).toBe( '' );
			expect(
				formatProducedLine( { months: [ month( '2026-11' ) ] } )
			).toBe( '' );
			expect( formatProducedLine( { months: [] } ) ).toBe( '' );
		} );
	} );

	describe( 'getShownCreditsTotal', () => {
		it( 'adds up only the features that are shown, so the table sums', () => {
			// month() gives 2 credits per action.
			expect(
				getShownCreditsTotal(
					month( '2026-11', { generator: 1, seo: 2, chat: 3, images: 50 } )
				)
			).toBe( 12 );
		} );
	} );

	describe( 'formatMonthLabel', () => {
		it( 'names the month and year', () => {
			expect( formatMonthLabel( '2026-01' ) ).toBe( 'January 2026' );
			expect( formatMonthLabel( '2026-12' ) ).toBe( 'December 2026' );
		} );

		it.each( [ -12, 14 ] )(
			'keeps the same month at a UTC offset of %d hours',
			( offset ) => {
				setSettings( { timezone: { offset } } );
				expect( formatMonthLabel( '2026-01' ) ).toBe( 'January 2026' );
				expect( formatMonthLabel( '2026-12' ) ).toBe( 'December 2026' );
			}
		);
	} );
} );
