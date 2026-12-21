<?php

declare( strict_types=1 );

namespace Plume\Tests\Unit\Modules\Chat;

use Plume\Modules\Chat\NullTurnObserver;
use Plume\Modules\Chat\TurnObserver;
use PHPUnit\Framework\TestCase;

class NullTurnObserverTest extends TestCase {

	public function test_it_is_a_turn_observer(): void {
		$this->assertInstanceOf( TurnObserver::class, new NullTurnObserver() );
	}

	public function test_it_never_asks_the_turn_to_stop(): void {
		$this->assertFalse( ( new NullTurnObserver() )->should_stop() );
	}

	public function test_every_hook_returns_without_output(): void {
		$observer = new NullTurnObserver();
		$this->expectOutputString( '' );

		$observer->on_step_start( 1, 'get_post_content' );
		$observer->on_step_end( 1, 'get_post_content', true, 'Reading your post' );
		$observer->on_text_delta( 'Hi' );
		$observer->on_text_reset();
		$observer->on_done( [ 'content' => 'Hi' ], 'complete' );
		$observer->on_error( 'provider_error', 'Nope', 500, null );

		$this->assertTrue( true );
	}
}
