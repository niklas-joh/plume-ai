/**
 * Unit tests for the hourly image limit notice.
 *
 * @see src/images/throttleMessage.js
 */
import { getThrottleMessage } from '../../src/images/throttleMessage';
import { isOutOfCreditsError } from '../../src/shared/credits';

const BODY = {
	error: 'You have reached your hourly limit for AI images. Please try again later.',
	message: 'You have reached your hourly limit for AI images. Please try again later.',
	code: 'ai_client_images_throttled',
};

describe( 'getThrottleMessage', () => {
	it( 'is null for any other error', () => {
		expect( getThrottleMessage( null ) ).toBeNull();
		expect( getThrottleMessage( { code: 'rate_limit_exceeded' } ) ).toBeNull();
		expect( getThrottleMessage( new Error( 'x' ) ) ).toBeNull();
	} );

	it( 'rounds the seconds up to whole minutes', () => {
		expect( getThrottleMessage( { ...BODY, retry_after: 61 } ) ).toContain(
			'in about 2 minutes.'
		);
		expect( getThrottleMessage( { ...BODY, retry_after: 3600 } ) ).toContain(
			'in about 60 minutes.'
		);
	} );

	it( 'says one minute in the singular, and never zero', () => {
		expect( getThrottleMessage( { ...BODY, retry_after: 1 } ) ).toContain(
			'in about 1 minute.'
		);
	} );

	it( 'drops the minutes when the server did not send a usable time', () => {
		for ( const retry_after of [ undefined, 0, -5, 'soon' ] ) {
			const text = getThrottleMessage( { ...BODY, retry_after } );
			expect( text ).toBe(
				'You have reached the hourly limit for AI images. This does not use your Plume credits.'
			);
		}
	} );

	it( 'says when it is the whole site that reached its limit', () => {
		const text = getThrottleMessage( {
			...BODY,
			scope: 'site',
			retry_after: 120,
		} );

		expect( text ).toContain( 'This site has reached its hourly limit' );
		expect( text ).toContain( 'in about 2 minutes.' );
	} );

	it( 'is not read as credit exhaustion by isOutOfCreditsError()', () => {
		// The body apiFetch rejects with carries no `status`, and the code is not the credit code.
		expect( isOutOfCreditsError( { ...BODY, retry_after: 120 } ) ).toBe(
			false
		);
	} );
} );
