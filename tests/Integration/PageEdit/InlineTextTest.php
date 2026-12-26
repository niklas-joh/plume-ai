<?php
/**
 * The marks a model writes text in, and the HTML they become.
 *
 * @package Plume\Tests\Integration
 */

declare( strict_types=1 );

namespace Plume\Tests\Integration\PageEdit;

use Plume\PageEdit\InlineText;
use Plume\Tests\Integration\IntegrationTestCase;

/**
 * Real WordPress, because the parser relies on its HTML and shortcode functions.
 *
 * @group integration
 */
class InlineTextTest extends IntegrationTestCase {

	/**
	 * @dataProvider stored_text
	 */
	public function test_stored_formatting_survives_the_trip_through_marks( string $html, string $marks, string $written ): void {
		$this->assertSame( $marks, InlineText::to_marks( $html ) );
		$this->assertSame( $written, InlineText::to_html( $marks, $html ) );
	}

	public static function stored_text(): array {
		return [
			'bold, italic, code and breaks' => [ '<strong>Big</strong> and <em>small</em><br><code>a*b</code>', "**Big** and *small*\n`a*b`", '<strong>Big</strong> and <em>small</em><br><code>a*b</code>' ],
			'older bold and italic tags'    => [ '<b>Big</b> <i>news</i>', '**Big** *news*', '<strong>Big</strong> <em>news</em>' ],
			'space left inside bold'        => [ '<strong>Big </strong>news', '**Big** news', '<strong>Big</strong> news' ],
			'characters that look like marks' => [ '2 * 3 [each]', '2 \* 3 \[each\]', '2 * 3 [each]' ],
			'a link keeps its own tag'      => [ '<a href="https://example.org/a" rel="noopener" target="_blank">here</a>', '[here](https://example.org/a)', '<a href="https://example.org/a" rel="noopener" target="_blank">here</a>' ],
		];
	}

	public function test_formatting_the_marks_cannot_carry_is_not_offered_for_rewriting(): void {
		$this->assertNull( InlineText::to_marks( 'A <span style="color:red">red</span> word' ) );
		$this->assertNull( InlineText::to_marks( 'H<sub>2</sub>O' ) );
	}

	public function test_new_text_is_shown_as_typed_never_as_markup(): void {
		$this->assertSame( '&lt;script&gt;x()&lt;/script&gt; **', InlineText::to_html( '<script>x()</script> **' ) );
		$this->assertSame( 'one<br>two', InlineText::to_html( "one\r\ntw\x07o" ) );
	}

	/**
	 * @dataProvider refused_text
	 */
	public function test_text_that_would_do_more_than_show_words_is_refused( string $marks, string $code ): void {
		$result = InlineText::to_html( $marks );

		$this->assertWPError( $result );
		$this->assertSame( $code, $result->get_error_code() );
	}

	public static function refused_text(): array {
		return [
			'nothing visible'        => [ " \n ", 'plume_page_empty_text' ],
			'a shortcode'            => [ 'See [gallery ids="1"]', 'plume_page_shortcode' ],
			'half a shortcode'       => [ 'See [gallery', 'plume_page_shortcode' ],
			'another shortcode form' => [ 'See [gallery-- ids="1"]', 'plume_page_shortcode' ],
			'an address on its own'  => [ "Watch this:\nhttps://example.org/video", 'plume_page_bare_address' ],
			'another address form'   => [ "https://example.org/vid\xC2\xA0eo", 'plume_page_bare_address' ],
			'a script link'          => [ '[go](javascript:alert)', 'plume_page_link' ],
		];
	}

	public function test_a_shortcode_whose_name_ends_in_a_number_is_refused_in_every_form(): void {
		add_shortcode( 'plume-form-7', '__return_empty_string' );

		try {
			$result = InlineText::to_html( 'See [plume-form-7x1]' );
		} finally {
			remove_shortcode( 'plume-form-7' );
		}

		$this->assertWPError( $result );
		$this->assertSame( 'plume_page_shortcode', $result->get_error_code() );
	}

	public function test_a_longer_name_that_starts_like_a_shortcode_is_allowed(): void {
		$this->assertSame( 'See [gallery-x]', InlineText::to_html( 'See [gallery-x]' ) );
	}

	public function test_only_web_mail_phone_and_local_addresses_can_be_linked(): void {
		foreach ( [ 'https://example.org/a', 'http://example.org', 'mailto:a@example.org', 'tel:+3521234', '/contact', '#top', '?page=2' ] as $url ) {
			$this->assertTrue( InlineText::is_allowed_link( $url ), $url );
		}
		foreach ( [ '', 'javascript:alert(1)', 'data:text/html,x', '//example.org', 'contact', 'https:example.org', "https://example.org/\n", "https://example.org/\u{202E}moc.live" ] as $url ) {
			$this->assertFalse( InlineText::is_allowed_link( $url ), $url );
		}
	}
}
