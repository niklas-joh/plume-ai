<?php

declare( strict_types=1 );

namespace Plume\Tests\Unit\Modules\Chat;

use Plume\Modules\Chat\ToolArgumentTextExtractor;
use PHPUnit\Framework\TestCase;

/**
 * One top-level string field, decoded from JSON fragments cut at any byte.
 */
class ToolArgumentTextExtractorTest extends TestCase {

	/** Feed $json in pieces of the given sizes (repeating), and return the joined output. */
	private function run_in_pieces( string $field, string $json, int $size ): string {
		$extractor = new ToolArgumentTextExtractor( $field );
		$out       = '';
		foreach ( str_split( $json, $size ) as $piece ) {
			$chunk = $extractor->feed( $piece );
			$this->assertTrue( mb_check_encoding( $chunk, 'UTF-8' ), 'Every returned piece is valid UTF-8.' );
			$out .= $chunk;
		}
		return $out;
	}

	/** Feed $json split once at every byte position; every split must decode the same. */
	private function assert_every_split( string $field, string $json, string $expected ): void {
		for ( $at = 0; $at <= strlen( $json ); $at++ ) {
			$extractor = new ToolArgumentTextExtractor( $field );
			$first     = $extractor->feed( substr( $json, 0, $at ) );
			$second    = $extractor->feed( substr( $json, $at ) );
			$this->assertTrue( mb_check_encoding( $first, 'UTF-8' ) && mb_check_encoding( $second, 'UTF-8' ), "Split at {$at}" );
			$this->assertSame( $expected, $first . $second, "Split at {$at}" );
		}
	}

	public function test_escapes_split_at_every_byte_decode_the_same(): void {
		$value = "Say \"hi\" \\ to /them/\nthen\ttab é and 😀 and \u{2028}.";
		$json  = (string) json_encode( [ 'message' => $value ] );
		$this->assert_every_split( 'message', $json, $value );
		$this->assertStringContainsString( '\\ud83d\\ude00', $json );
	}

	public function test_raw_multibyte_characters_split_at_every_byte(): void {
		$value = 'Grüße 😀 – done';
		$json  = (string) json_encode( [ 'message' => $value ], JSON_UNESCAPED_UNICODE );
		$this->assert_every_split( 'message', $json, $value );
		for ( $size = 1; $size <= 5; $size++ ) {
			$this->assertSame( $value, $this->run_in_pieces( 'message', $json, $size ) );
		}
	}

	public function test_a_nested_key_of_the_same_name_is_ignored(): void {
		$json = '{"meta":{"message":"nested","list":["}","{"]},"skip":"a \\" quote","n":12,"ok":true,"message":"top"}';
		$this->assertSame( 'top', $this->run_in_pieces( 'message', $json, 3 ) );
	}

	public function test_field_order_does_not_matter(): void {
		$this->assertSame( 'An analysis', $this->run_in_pieces( 'analysis', '{"analysis":"An analysis","post_id":4,"changes":[]}', 2 ) );
		$this->assertSame( 'An analysis', $this->run_in_pieces( 'analysis', '{ "post_id" : 4 , "changes" : [ {"a":1} ] , "analysis" : "An analysis" }', 2 ) );
	}

	public function test_an_empty_or_missing_field_yields_nothing(): void {
		$this->assertSame( '', $this->run_in_pieces( 'message', '{"message":""}', 1 ) );
		$this->assertSame( '', $this->run_in_pieces( 'message', '{"other":"text"}', 1 ) );
	}

	public function test_a_lone_surrogate_becomes_a_replacement_character(): void {
		$this->assertSame( "a\u{FFFD}b", $this->run_in_pieces( 'message', '{"message":"a\\ud83db"}', 1 ) );
		$this->assertSame( "\u{FFFD}", $this->run_in_pieces( 'message', '{"message":"\\ude00"}', 1 ) );
	}

	public function test_words_are_counted(): void {
		$extractor = new ToolArgumentTextExtractor( 'content' );
		$extractor->feed( '{"post_id":1,"content":"One two' );
		$this->assertSame( 2, $extractor->words() );
		$extractor->feed( ' thr' );
		$extractor->feed( 'ee\\nfour  "}' );
		$this->assertSame( 4, $extractor->words() );
	}

	public function test_the_tool_map(): void {
		$this->assertSame( 'message', ToolArgumentTextExtractor::field_for( 'chat_response' ) );
		$this->assertSame( 'analysis', ToolArgumentTextExtractor::field_for( 'plan_post' ) );
		$this->assertSame( 'analysis', ToolArgumentTextExtractor::field_for( 'plan_update' ) );
		$this->assertNull( ToolArgumentTextExtractor::field_for( 'submit_post_content' ), 'No tool reports a word count any more.' );
		$this->assertNull( ToolArgumentTextExtractor::field_for( 'get_post_content' ) );
		$this->assertTrue( ToolArgumentTextExtractor::is_display_tool( 'plan_update' ) );
		$this->assertFalse( ToolArgumentTextExtractor::is_display_tool( 'submit_post_content' ) );
	}
}
