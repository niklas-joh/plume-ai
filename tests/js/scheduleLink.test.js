/**
 * Unit tests for the schedule link from the Calendar to chat.
 *
 * @see src/shared/scheduleLink.js
 */
import {
	SCHEDULE_PARAM,
	buildScheduleUrl,
	readScheduleParam,
} from '../../src/shared/scheduleLink';

const BASE =
	'https://example.test/wp-admin/admin.php?page=plume&plume_starter=write_post';

describe( 'scheduleLink', () => {
	it( 'names the parameter schedule_at', () => {
		expect( SCHEDULE_PARAM ).toBe( 'schedule_at' );
	} );

	describe( 'buildScheduleUrl', () => {
		it( 'appends the encoded date and time to a URL that has a query', () => {
			expect( buildScheduleUrl( BASE, '2026-12-24T09:00' ) ).toBe(
				`${ BASE }&schedule_at=2026-12-24T09%3A00`
			);
		} );

		it( 'starts a query when the URL has none', () => {
			expect(
				buildScheduleUrl( 'https://example.test/gen', '2026-12-24T09:00' )
			).toBe( 'https://example.test/gen?schedule_at=2026-12-24T09%3A00' );
		} );

		it( 'returns the URL unchanged for a value that is not a local date and time', () => {
			expect( buildScheduleUrl( BASE, '2026-12-24' ) ).toBe( BASE );
			expect( buildScheduleUrl( BASE, '<script>' ) ).toBe( BASE );
		} );

		it( 'returns an empty URL as it is', () => {
			expect( buildScheduleUrl( '', '2026-12-24T09:00' ) ).toBe( '' );
		} );

		it( 'round-trips through readScheduleParam', () => {
			const url = new URL( buildScheduleUrl( BASE, '2026-12-24T09:15' ) );
			expect( readScheduleParam( url.search ) ).toBe( '2026-12-24T09:15' );
		} );
	} );

	describe( 'readScheduleParam', () => {
		it( 'returns a valid value', () => {
			expect(
				readScheduleParam( '?page=plume&schedule_at=2026-12-24T09%3A00' )
			).toBe( '2026-12-24T09:00' );
		} );

		it( 'returns an empty string when the parameter is absent', () => {
			expect( readScheduleParam( '?page=plume' ) ).toBe( '' );
			expect( readScheduleParam( '' ) ).toBe( '' );
		} );

		it.each( [
			[ 'a date without a time', '2026-12-24' ],
			[ 'seconds', '2026-12-24T09:00:00' ],
			[ 'a zone suffix', '2026-12-24T09:00Z' ],
			[ 'a month that does not exist', '2026-13-40T09:00' ],
			[ 'a day that does not exist', '2026-02-30T09:00' ],
			[ 'an hour that does not exist', '2026-12-24T25:00' ],
			[ 'text around a valid value', 'x2026-12-24T09:00' ],
			[ 'markup', '"><script>alert(1)</script>' ],
			[ 'a trailing newline', '2026-12-24T09:00\n' ],
		] )( 'rejects %s', ( _, value ) => {
			expect(
				readScheduleParam( `?schedule_at=${ encodeURIComponent( value ) }` )
			).toBe( '' );
		} );

		it( 'reads window.location.search by default', () => {
			window.history.pushState( {}, '', '/?schedule_at=2026-12-24T09:00' );
			try {
				expect( readScheduleParam() ).toBe( '2026-12-24T09:00' );
			} finally {
				window.history.pushState( {}, '', '/' );
			}
		} );
	} );
} );
