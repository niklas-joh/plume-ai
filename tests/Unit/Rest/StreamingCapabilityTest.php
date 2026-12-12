<?php

declare( strict_types=1 );

namespace Plume\Tests\Unit\Rest;

use Brain\Monkey;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use Plume\Rest\StreamingCapability;
use PHPUnit\Framework\TestCase;

/**
 * The remembered streaming verdict and the kill switches.
 */
class StreamingCapabilityTest extends TestCase {

	private mixed $option = false;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( 'get_option' )->alias( fn( $name, $default = false ) => false === $this->option ? $default : $this->option );
		Functions\when( 'update_option' )->alias(
			function ( $name, $value ) {
				$this->option = $value;
				return true;
			}
		);
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_a_new_site_streams(): void {
		$this->assertSame(
			[
				'enabled' => true,
				'mode'    => 'auto',
				'probe'   => false,
			],
			StreamingCapability::for_client()
		);
	}

	public function test_a_request_asks_for_a_stream_only_with_the_event_stream_accept_header(): void {
		$plain = new \WP_REST_Request( 'POST' );
		$this->assertFalse( StreamingCapability::requested( $plain ) );

		$asking = new \WP_REST_Request( 'POST' );
		$asking->set_header( 'accept', 'text/event-stream' );
		$this->assertTrue( StreamingCapability::requested( $asking ) );
	}

	public function test_a_request_never_gets_a_stream_when_streaming_is_switched_off(): void {
		Filters\expectApplied( 'plume_streaming_enabled' )->andReturn( false );
		$asking = new \WP_REST_Request( 'POST' );
		$asking->set_header( 'accept', 'text/event-stream' );
		$this->assertFalse( StreamingCapability::requested( $asking ) );
	}

	public function test_two_buffered_verdicts_in_a_row_switch_to_buffered(): void {
		$this->assertSame( 'auto', StreamingCapability::record( 'buffered' )['mode'] );
		$this->assertSame( 'buffered', StreamingCapability::record( 'buffered' )['mode'] );
		$this->assertSame( 'buffered', StreamingCapability::for_client()['mode'] );
	}

	public function test_a_streaming_verdict_resets_the_streak_and_the_mode(): void {
		StreamingCapability::record( 'buffered' );
		StreamingCapability::record( 'buffered' );
		$state = StreamingCapability::record( 'streaming' );
		$this->assertSame( 'auto', $state['mode'] );
		$this->assertSame( 0, $state['streak'] );
		$this->assertSame( 'auto', StreamingCapability::record( 'buffered' )['mode'] );
	}

	public function test_an_unknown_verdict_changes_nothing(): void {
		StreamingCapability::record( 'nonsense' );
		$this->assertFalse( $this->option );
	}

	public function test_a_buffered_site_probes_again_after_seven_days(): void {
		$this->option = [
			'mode'       => 'buffered',
			'streak'     => 2,
			'checked_at' => time() - StreamingCapability::PROBE_AFTER + 60,
		];
		$this->assertFalse( StreamingCapability::for_client()['probe'] );
		$this->option['checked_at'] = time() - StreamingCapability::PROBE_AFTER - 60;
		$this->assertTrue( StreamingCapability::for_client()['probe'] );
	}

	public function test_any_probe_postpones_the_next_one_by_seven_days(): void {
		$this->option = [
			'mode'       => 'buffered',
			'streak'     => 2,
			'checked_at' => time() - StreamingCapability::PROBE_AFTER - 60,
		];
		$this->assertTrue( StreamingCapability::for_client()['probe'] );
		StreamingCapability::note_probe();
		$this->assertFalse( StreamingCapability::for_client()['probe'] );
		$this->assertSame( 'buffered', $this->option['mode'] );
		$this->assertSame( 2, $this->option['streak'] );
	}

	public function test_a_probe_note_leaves_a_streaming_site_alone(): void {
		StreamingCapability::note_probe();
		$this->assertFalse( $this->option );
	}

	public function test_the_filter_switches_streaming_off(): void {
		Filters\expectApplied( 'plume_streaming_enabled' )->andReturn( false );
		$this->assertFalse( StreamingCapability::enabled() );
		$this->assertFalse( StreamingCapability::for_client()['enabled'] );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_the_constant_switches_streaming_off(): void {
		define( 'PLUME_DISABLE_STREAMING', true );
		$this->assertFalse( StreamingCapability::enabled() );
	}
}
