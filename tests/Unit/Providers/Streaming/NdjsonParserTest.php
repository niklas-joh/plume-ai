<?php
namespace Plume\Tests\Unit\Providers\Streaming;

use Plume\Providers\Streaming\NdjsonParser;
use PHPUnit\Framework\TestCase;

class NdjsonParserTest extends TestCase {

	public function test_object_split_mid_line_is_reassembled(): void {
		$parser = new NdjsonParser();
		$this->assertSame( [], $parser->feed( '{"a":' ) );
		$this->assertSame( [ [ 'a' => 1 ] ], $parser->feed( "1}\n{\"b\"" ) );
		$this->assertSame( [ [ 'b' => 2 ] ], $parser->feed( ":2}\r\n" ) );
		$this->assertSame( [], $parser->finish() );
	}

	public function test_blank_lines_and_non_objects_are_skipped(): void {
		$parser = new NdjsonParser();
		$this->assertSame( [ [ 'ok' => true ] ], $parser->feed( "\n  \nnot json\n[1,2]\n\"str\"\n{\"ok\":true}\n" ) );
	}

	public function test_finish_handles_a_final_line_without_newline(): void {
		$parser = new NdjsonParser();
		$this->assertSame( [], $parser->feed( '{"done":true}' ) );
		$this->assertSame( [ [ 'done' => true ] ], $parser->finish() );
		$this->assertSame( [], $parser->finish() );
	}

	public function test_empty_object_is_returned(): void {
		$this->assertSame( [ [] ], ( new NdjsonParser() )->feed( "{}\n" ) );
	}
}
