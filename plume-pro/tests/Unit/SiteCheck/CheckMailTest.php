<?php
/**
 * Unit tests for the site's own text in the monthly email.
 *
 * @package Plume\Pro\Tests\Unit\SiteCheck
 */

declare( strict_types=1 );

namespace Plume\Pro\Tests\Unit\SiteCheck;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use Plume\Pro\SiteCheck\CheckMail;

/**
 * Covers that nothing quoted from the site can become a link or a number to call in a mail program.
 */
class CheckMailTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\stubTranslationFunctions();
		Functions\when( 'wp_strip_all_tags' )->alias( static fn( string $text ): string => trim( strip_tags( $text ) ) );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * @dataProvider texts
	 *
	 * @param string $text As the site holds it.
	 * @param string $safe As the email shows it.
	 */
	public function test_quoted_text_holds_no_tag_and_no_address( string $text, string $safe ): void {
		$this->assertSame( $safe, CheckMail::safe( $text ) );
	}

	/**
	 * @return array<string,array{0:string,1:string}>
	 */
	public static function texts(): array {
		return [
			'tags'                    => [ '<b>Our</b> <a href="https://evil.example">cakes</a>', 'Our cakes' ],
			'a web address'           => [ 'See https://evil.example/pay?x=1 now', 'See a link now' ],
			'another kind of address' => [ 'ftp://evil.example and mailto:me@evil.example', 'a link and a link' ],
			'a bare domain'           => [ 'Go to evil-shop.co.uk/pay today', 'Go to a link today' ],
			'www'                     => [ 'www.evil', 'a link' ],
			'an email address'        => [ 'Write to me@evil.example', 'Write to a link' ],
			'an IP address'           => [ 'Router 192.168.0.1:8080', 'Router a link' ],
			'full width dots'         => [ 'evil．com and evil。com', 'a link and a link' ],
			'encoded dots'            => [ 'evil&#46;com', 'a link' ],
			'encoded twice over'      => [ 'https&amp;#58;&amp;#47;&amp;#47;evil&amp;amp;#46;com', 'a link' ],
			'a phone number'          => [ 'Call +44 (0) 1234 567890 today', 'Call a number today' ],
			'a number with dashes'    => [ "070\u{2013}123 45 67", 'a number' ],
			'a number with a slash'   => [ '0170/1234567', 'a number' ],
			'a span of years'         => [ 'Prices 2025-2026', 'Prices 2025-2026' ],
			'digits ending a domain'  => [ 'evil.c123456789', 'a link number' ],
			'a cut that ends one'     => [ str_repeat( 'x', 50 ) . ' evil.com1abcdefgh', str_repeat( 'x', 50 ) . ' a link…' ],
			'invisible characters'    => [ "ev\u{200B}il.\u{2060}com", 'a link' ],
			'marks that do not show'  => [ "evil.\u{FE0F}com and ev\u{034F}il.com", 'a link and a link' ],
			'letters of any language' => [ 'пример.рф', 'a link' ],
			'ordinary numbers'        => [ 'Open 9.30 to 5.00, version 2.5', 'Open 9.30 to 5.00, version 2.5' ],
			'ordinary writing'        => [ "Cakes, e.g. sponge.\nThen tea", 'Cakes, e.g. sponge. Then tea' ],
			'very long'               => [ str_repeat( 'cake ', 40 ), rtrim( substr( str_repeat( 'cake ', 40 ), 0, 59 ) ) . '…' ],
			'not text at all'         => [ "\xB1\x31", '' ],
		];
	}
}
