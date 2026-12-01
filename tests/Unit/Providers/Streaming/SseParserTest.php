<?php
namespace Plume\Tests\Unit\Providers\Streaming;

use Plume\Providers\Streaming\SseParser;
use PHPUnit\Framework\TestCase;

class SseParserTest extends TestCase {

	private function parse_all( array $chunks ): array {
		$parser = new SseParser();
		$events = [];
		foreach ( $chunks as $chunk ) {
			array_push( $events, ...$parser->feed( $chunk ) );
		}
		array_push( $events, ...$parser->finish() );
		return $events;
	}

	/**
	 * @dataProvider line_endings
	 */
	public function test_splits_events_on_every_line_ending( string $eol ): void {
		$bytes  = "event: a{$eol}data: one{$eol}{$eol}event: b{$eol}data: two{$eol}{$eol}";
		$events = $this->parse_all( [ $bytes ] );
		$this->assertSame(
			[
				[ 'event' => 'a', 'data' => 'one', 'id' => '' ],
				[ 'event' => 'b', 'data' => 'two', 'id' => '' ],
			],
			$events
		);
	}

	public static function line_endings(): array {
		return [ 'LF' => [ "\n" ], 'CRLF' => [ "\r\n" ], 'CR' => [ "\r" ] ];
	}

	public function test_same_events_whatever_the_split_offset(): void {
		$bytes    = "event: message_start\r\ndata: {\"t\":\"caf\u{e9} \u{1F600}\"}\r\n\r\n: comment\r\nevent: delta\r\ndata: a\r\ndata: b\r\nid: 7\r\n\r\n";
		$expected = $this->parse_all( [ $bytes ] );
		$this->assertCount( 2, $expected );
		for ( $i = 1; $i < strlen( $bytes ); $i++ ) {
			$this->assertSame( $expected, $this->parse_all( [ substr( $bytes, 0, $i ), substr( $bytes, $i ) ] ), "Split at byte {$i}" );
		}
		$this->assertSame( $expected, $this->parse_all( str_split( $bytes ) ), 'One byte at a time' );
	}

	public function test_cr_at_chunk_end_followed_by_lf_is_one_terminator(): void {
		$events = $this->parse_all( [ "data: x\r", "\n\r", "\n" ] );
		$this->assertSame( [ [ 'event' => 'message', 'data' => 'x', 'id' => '' ] ], $events );
	}

	public function test_multi_line_data_is_joined_with_lf(): void {
		$events = $this->parse_all( [ "data: one\ndata:two\ndata:  three\n\n" ] );
		$this->assertSame( "one\ntwo\n three", $events[0]['data'] );
	}

	public function test_comments_bom_and_unknown_fields_are_ignored(): void {
		$events = $this->parse_all( [ "\xEF\xBB", "\xBF: hello\nretry: 10\nfoo: bar\nnocolon\ndata: x\n\n" ] );
		$this->assertSame( [ [ 'event' => 'message', 'data' => 'x', 'id' => '' ] ], $events );
	}

	public function test_id_field_is_reported(): void {
		$events = $this->parse_all( [ "id: 42\ndata: x\n\n" ] );
		$this->assertSame( '42', $events[0]['id'] );
	}

	public function test_finish_flushes_an_event_without_a_final_blank_line(): void {
		$parser = new SseParser();
		$this->assertSame( [], $parser->feed( "event: e\ndata: last" ) );
		$this->assertSame( [ [ 'event' => 'e', 'data' => 'last', 'id' => '' ] ], $parser->finish() );
	}

	public function test_event_without_data_is_not_dispatched(): void {
		$this->assertSame( [], $this->parse_all( [ "event: ping\n\n: only a comment\n\n" ] ) );
	}

	public function test_empty_data_line_still_dispatches(): void {
		$this->assertSame( [ [ 'event' => 'message', 'data' => '', 'id' => '' ] ], $this->parse_all( [ "data:\n\n" ] ) );
	}

	public function test_json_error_body_yields_no_events(): void {
		$this->assertSame( [], $this->parse_all( [ '{"error":{"type":"invalid_request_error","message":"bad"}}' ] ) );
	}
}
