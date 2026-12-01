<?php
namespace Plume\Tests\Unit\Providers;

use Plume\Providers\CompletionResponse;
use PHPUnit\Framework\TestCase;

class CompletionResponsePartialTest extends TestCase {

	public function test_partial_defaults_to_false(): void {
		$this->assertFalse( ( new CompletionResponse( 'a', 'm', 1, 2 ) )->partial );
	}

	public function test_with_partial_copies_every_field(): void {
		$r = new CompletionResponse( 'a', 'm', 1, 2, [ 'x' => 1 ], [ 'id' => 't' ], 3, 4, 5 );
		$p = $r->with_partial();
		$this->assertTrue( $p->partial );
		$this->assertFalse( $r->partial );
		$this->assertSame(
			[ 'a', 'm', 1, 2, [ 'x' => 1 ], [ 'id' => 't' ], 3, 4, 5, 3 ],
			[ $p->content, $p->model, $p->prompt_tokens, $p->completion_tokens, $p->raw, $p->tool_call, $p->cache_read_tokens, $p->cache_write_tokens, $p->credits_charged, $p->total_tokens ]
		);
		$this->assertFalse( $p->with_partial( false )->partial );
	}

	public function test_with_text_keeps_partial(): void {
		$r = ( new CompletionResponse( 'a', 'm', 1, 2 ) )->with_partial();
		$this->assertTrue( $r->with_text( 'b' )->partial );
	}
}
