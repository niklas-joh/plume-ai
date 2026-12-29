<?php
/**
 * Unit tests for ManagedCatalogue.
 *
 * @package Plume\Tests\Unit\Providers
 */

declare( strict_types=1 );

namespace Plume\Tests\Unit\Providers;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use Plume\Providers\ManagedCatalogue;
use Plume\Tests\Helpers\WorkerAnswers;

/**
 * The providers, models and switches the rest of the plugin reads from WorkerConfig.
 *
 * @since NEXT_VERSION
 */
class ManagedCatalogueTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		\Plume\Tiers\WorkerConfig::reset_memo();
		Functions\when( 'sanitize_text_field' )->alias( static fn( $v ) => $v );
		Functions\expect( 'wp_remote_get' )->never();
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * A registered site with a fresh remembered answer for the free plan.
	 *
	 * @param array<string, mixed> $facts    Remembered facts.
	 * @param array<string, bool>  $switches Remembered switches.
	 */
	private function remember( array $facts = [], array $switches = [] ): void {
		$stored = WorkerAnswers::remembered( 'free', $switches, $facts );
		Functions\when( 'get_option' )->alias(
			static fn( $key, $fallback = false ) => match ( $key ) {
				'plume_site_token'     => 'sometoken',
				'plume_worker_config'  => $stored,
				default                => $fallback,
			}
		);
	}

	public function test_with_no_answer_a_site_is_offered_its_plans_own_models(): void {
		Functions\when( 'get_option' )->alias( static fn( $key, $fallback = false ) => $fallback );

		$this->assertSame( WorkerAnswers::contract( 'free' )['models']['claude'], ManagedCatalogue::models( 'claude', 'free' ) );
		$this->assertTrue( ManagedCatalogue::is_enabled( 'claude', 'bogus' ) );
		$this->assertFalse( ManagedCatalogue::is_enabled( 'openai', 'free' ) );
		$this->assertFalse( ManagedCatalogue::streaming( 'free' ) );
		$this->assertFalse( ManagedCatalogue::background( 'free' ) );
		$this->assertFalse( ManagedCatalogue::batch( 'free' ) );
	}

	public function test_the_catalogue_and_switches_are_the_remembered_ones(): void {
		$this->remember(
			[ 'models' => [ 'claude' => [ 'claude-haiku-4-5-20251001' ] ] ],
			[
				'streaming'  => true,
				'background' => true,
				'batch'      => true,
			]
		);

		$this->assertSame( [ 'claude-haiku-4-5-20251001' ], ManagedCatalogue::models( 'claude', 'free' ) );
		$this->assertNull( ManagedCatalogue::models( 'gemini', 'free' ), 'No Worker list means null.' );
		$this->assertTrue( ManagedCatalogue::streaming( 'free' ) );
		$this->assertTrue( ManagedCatalogue::background( 'free' ) );
		$this->assertTrue( ManagedCatalogue::batch( 'free' ) );
	}

	public function test_pro_byok_enables_every_provider_and_switches_nothing_on(): void {
		Functions\when( 'get_option' )->alias( static fn( $key, $fallback = false ) => $fallback );

		$this->assertSame(
			[
				'enabled_providers' => [ 'claude', 'openai', 'gemini' ],
				'models'            => [],
				'streaming'         => false,
				'background'        => false,
				'batch'             => false,
				'pictures'          => false,
			],
			ManagedCatalogue::get( 'pro_byok' )
		);
	}

	public function test_labelled_models_prefers_the_providers_label_then_a_readable_name(): void {
		Functions\when( '__' )->returnArg();
		$this->remember( [ 'models' => [ 'claude' => [ 'claude-haiku-4-5-20251001', 'claude-unknown-9', '1234' ] ] ] );

		$this->assertSame(
			[
				'claude-haiku-4-5-20251001' => 'Provider Haiku',
				'claude-unknown-9'          => 'Claude Unknown 9',
				'1234'                      => 'AI model',
			],
			ManagedCatalogue::labelled_models( 'claude', 'free', [ 'claude-haiku-4-5-20251001' => 'Provider Haiku' ] )
		);
	}

	public function test_labelled_models_returns_provider_models_when_the_worker_gave_no_list(): void {
		$this->remember( [ 'models' => [] ] );

		$own = [ 'gpt-6-sol' => 'GPT-6 Sol' ];
		$this->assertSame( $own, ManagedCatalogue::labelled_models( 'claude', 'free', $own ) );
	}
}
