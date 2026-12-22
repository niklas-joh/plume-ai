/**
 * Unit tests for isSafeHref().
 */
import { isSafeHref } from '../../src/shared/safeHref';

describe( 'isSafeHref', () => {
	it.each( [
		[ 'https://example.test/wp-admin/admin.php?page=x&filter=missing', true ],
		[ 'http://example.test/x', true ],
		[ '/wp-admin/edit.php', true ],
		[ '//evil.example', false ],
		[ '/\\evil.example', false ],
		[ '/\t/evil.example', false ],
		[ '/\n/evil.example', false ],
		[ 'javascript:alert(1)', false ],
		[ 'data:text/html,x', false ],
		[ 'admin.php?page=x', false ],
		[ '', false ],
		[ undefined, false ],
	] )( 'reads %j as safe: %s', ( url, expected ) => {
		expect( isSafeHref( url ) ).toBe( expected );
	} );
} );
