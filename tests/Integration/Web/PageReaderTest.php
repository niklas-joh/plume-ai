<?php
/**
 * Reading one page of another website.
 *
 * @package Plume\Tests\Integration
 */

declare( strict_types=1 );

namespace Plume\Tests\Integration\Web;

use Plume\Tests\Integration\IntegrationTestCase;
use Plume\Web\AddressGuard;
use Plume\Web\PageReader;
use Plume\Web\PageWords;
use Plume\Web\TiedRequest;

/**
 * Names are looked up and sites answer from the test, on real WordPress.
 *
 * @group integration
 */
class PageReaderTest extends IntegrationTestCase {

	/**
	 * What each address answers: status, headers and body.
	 *
	 * @var array<string, array{0: int, 1: array<string, string>, 2: string}>
	 */
	private array $sites = [];

	/**
	 * Addresses asked.
	 *
	 * @var string[]
	 */
	private array $asked = [];

	public function setUp(): void {
		parent::setUp();
		$this->sites = [];
		$this->asked = [];
		AddressGuard::resolve_with( static fn( string $host ): array => 'inside.example.com' === $host ? [ '93.184.216.34', '10.0.0.1' ] : [ '93.184.216.34' ] );
		TiedRequest::answers_from_tests( true );
		add_filter( 'pre_http_request', [ $this, 'answer' ], 10, 3 );
	}

	public function tearDown(): void {
		remove_filter( 'pre_http_request', [ $this, 'answer' ], 10 );
		TiedRequest::answers_from_tests( false );
		AddressGuard::resolve_with( null );
		parent::tearDown();
	}

	public function answer( $preempt, array $args, string $url ): array {
		$this->asked[]               = $url;
		[ $status, $headers, $body ] = $this->sites[ $url ] ?? [ 404, [], '' ];

		return [
			'headers'  => $headers + [ 'content-type' => 'text/html; charset=utf-8' ],
			'body'     => $body,
			'response' => [
				'code'    => $status,
				'message' => '',
			],
			'cookies'  => [],
		];
	}

	private static function page( string $words ): string {
		return '<!doctype html><html><head><title>T</title></head><body><main><p>' . $words . '</p></main></body></html>';
	}

	private static function long(): string {
		return str_repeat( 'We bake bread every morning. ', 12 );
	}

	public function test_a_page_is_read_as_headings_lists_and_rows_without_menus_or_hidden_words(): void {
		$html = '<html><head><title>Not this</title><style>.a{}</style></head><body>'
			. '<header><nav><a href="/x">Menu link</a></nav></header>'
			. '<main><header><h1>Hill Top Bakery</h1></header><p>Bread <a href="https://elsewhere.example/offer">every day</a>.</p>'
			. '<ul><li>Rye</li><li>Spelt</li></ul><table><tr><td>Monday</td><td>8:00</td></tr></table>'
			. '<p><a href="mailto:hello@hilltop.example?subject=Hi">Write to us</a></p>'
			. '<div style="display: none">Hidden offer<div>nested</div></div><p aria-hidden="true">Secret<p>Shown after</p>'
			. '<span class="screen-reader-text">Skip</span><script>var a = "<p>no</p>";</script><noscript><p>Turn scripts on</p></noscript>'
			. '<svg><title>Icon</title></svg><svg/><p>Last line</p></main><footer>All rights reserved</footer></body></html>';

		$words = PageWords::from_html( $html );

		$this->assertSame(
			"## Hill Top Bakery\nBread every day.\n- Rye\n- Spelt\nMonday | 8:00\nWrite to us (hello@hilltop.example)\nShown after\nLast line",
			$words
		);
	}

	public function test_a_tel_link_adds_the_phone_number(): void {
		$html  = '<html><body><main><p><a href="tel:+44%201234%20567890">Call us</a></p></main></body></html>';
		$words = PageWords::from_html( $html );
		$this->assertSame( 'Call us (+44 1234 567890)', $words );
	}

	public function test_a_number_is_not_said_twice_and_a_row_has_no_loose_marks(): void {
		$html = '<main><p><a href="tel:01353000000">01353 000000</a></p><table><tr><td>Bun</td><td>2.80</td></tr></table></main>';

		$this->assertSame( "01353 000000\nBun | 2.80", PageWords::from_html( $html ) );
	}

	public function test_cells_holding_paragraphs_share_the_line_of_their_row(): void {
		$html = '<table><tr><td><p>Mon</p></td><td><p>10:00</p></td><td></td></tr>'
			. '<tr><td></td><td><p>Closed Sunday</p></td></tr><tr><td><div>Tue</div></td><td><div>9:00</div></td></table>'
			. '<a class="skip-link visually-hidden" href="#main">Skip to content</a><div id="WIX_ADS">Built on Wix</div><p>After</p>';

		$this->assertSame( "Mon | 10:00\n| Closed Sunday\nTue | 9:00\nAfter", PageWords::from_html( $html ) );
	}

	public function test_an_unclosed_contact_link_is_flushed_when_a_new_one_opens(): void {
		$html  = '<html><body><main><p><a href="tel:+1">call us<a href="mailto:a@b.com">email us</a></p></main></body></html>';
		$words = PageWords::from_html( $html );
		$this->assertStringContainsString( '(+1)', $words );
		$this->assertStringContainsString( '(a@b.com)', $words );
	}

	public function test_a_redirect_is_followed_only_within_the_same_site(): void {
		$this->sites['https://hilltop.example.com/']          = [ 301, [ 'location' => 'https://www.hilltop.example.com/home' ], '' ];
		$this->sites['https://www.hilltop.example.com/home'] = [ 200, [], self::page( self::long() ) ];
		$this->assertSame( 'hilltop.example.com', PageReader::read( 'https://hilltop.example.com/' )['host'] );

		foreach ( [ 'https://other.example.com/', 'http://hilltop.example.com/plain', 'https://inside.example.com/' ] as $next ) {
			$this->asked                                = [];
			$this->sites['https://hilltop.example.com/'] = [ 302, [ 'location' => $next ], '' ];
			$this->assertSame( 'plume_read_failed', PageReader::read( 'https://hilltop.example.com/' )->get_error_code(), $next );
			$this->assertSame( [ 'https://hilltop.example.com/' ], $this->asked, $next );
		}
	}

	public function test_what_is_not_a_readable_page_says_so(): void {
		$this->sites['https://a.example.com/'] = [ 200, [], self::page( 'Too short.' ) ];
		$this->assertSame( 'plume_read_no_words', PageReader::read( 'https://a.example.com/' )->get_error_code() );

		$this->sites['https://b.example.com/'] = [ 429, [], self::page( self::long() ) ];
		$this->sites['https://c.example.com/'] = [ 200, [ 'content-type' => 'application/pdf' ], self::long() ];
		foreach ( [ 'https://b.example.com/', 'https://c.example.com/' ] as $url ) {
			$this->assertSame( 'plume_read_failed', PageReader::read( $url )->get_error_code(), $url );
		}
	}

	public function test_private_local_and_odd_addresses_are_never_asked(): void {
		foreach (
			[
				'https://inside.example.com/' => 'private',
				'http://localhost/'           => 'local',
				'http://127.0.0.1/'           => 'local',
				'http://[::1]/'               => 'local',
				'http://168.63.129.16/'       => 'local',
				'http://2130706433/'          => 'refused',
				'https://a@example.com/'      => 'refused',
				'https://example.com:22/'     => 'refused',
				'ftp://example.com/'          => 'refused',
			] as $url => $found
		) {
			$this->assertSame( $found, TiedRequest::send( $url )['found'], $url );
		}
		$this->assertSame( [], $this->asked );
	}

	public function test_a_page_in_an_older_character_set_keeps_its_letters(): void {
		$words                                 = mb_convert_encoding( str_repeat( 'Crème brûlée för alla. ', 20 ), 'ISO-8859-1', 'UTF-8' );
		$this->sites['https://a.example.com/'] = [ 200, [ 'content-type' => 'text/html; charset=ISO-8859-1' ], self::page( $words ) ];
		$this->sites['https://b.example.com/'] = [ 200, [ 'content-type' => 'text/html' ], self::page( $words ) ];
		foreach ( [ 'https://a.example.com/', 'https://b.example.com/' ] as $url ) {
			$this->assertStringContainsString( 'Crème brûlée för alla.', PageReader::read( $url )['words'], $url );
		}
	}

	public function test_the_request_goes_to_the_checked_address_even_when_wordpress_rewrites_it(): void {
		remove_filter( 'pre_http_request', [ $this, 'answer' ], 10 );
		$server = stream_socket_server( 'tcp://127.0.0.1:0' );
		$port   = (int) substr( strrchr( (string) stream_socket_get_name( $server, false ), ':' ), 1 );
		$short  = static fn( array $args ): array => [ 'timeout' => 1 ] + $args;
		add_filter( 'http_request_args', $short );

		$request = new \ReflectionMethod( TiedRequest::class, 'request' );
		$request->invoke( null, "HTTP://pin.plume.invalid:{$port}/a", '127.0.0.1', [ 'method' => 'HEAD' ] );

		$this->assertNotFalse( @stream_socket_accept( $server, 1 ), 'The name does not exist, so only the pin brings the request here.' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		remove_filter( 'http_request_args', $short );
		fclose( $server ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
	}
}
