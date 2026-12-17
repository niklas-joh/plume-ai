<?php
/**
 * Unit tests for the weekly briefing skill.
 *
 * @package Plume\Tests\Unit\Skills
 */

declare( strict_types=1 );

namespace Plume\Tests\Unit\Skills;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Mockery;
use PHPUnit\Framework\TestCase;
use Plume\Providers\ManagedCatalogue;
use Plume\Providers\ProviderException;
use Plume\Providers\ProviderFactory;
use Plume\Providers\ProviderInterface;
use Plume\Providers\WordPressAiProvider;
use Plume\Settings\ProviderSettings;
use Plume\Skills\WeeklyBriefing;

/**
 * Where the weekly briefing's text goes, and when it may run there.
 *
 * The steps themselves run on a real WordPress in tests/Integration/Runs/WeeklyBriefingTest.php.
 */
class WeeklyBriefingTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( '__' )->returnArg();
		Functions\when( 'get_option' )->alias( static fn( $key, $fallback = false ) => $fallback );
		Functions\when( 'get_transient' )->justReturn( false );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		Mockery::close();
		parent::tearDown();
	}

	/**
	 * A provider with a slug and nothing else.
	 *
	 * @param string $slug Provider slug.
	 * @return ProviderInterface
	 */
	private function provider( string $slug ): ProviderInterface {
		$provider = Mockery::mock( ProviderInterface::class );
		$provider->shouldReceive( 'get_slug' )->andReturn( $slug );

		return $provider;
	}

	/**
	 * Settings that have a key for the given providers only.
	 *
	 * @param string[] $with Provider slugs with a key.
	 * @return ProviderSettings
	 */
	private function settings( array $with ): ProviderSettings {
		$settings = Mockery::mock( ProviderSettings::class );
		$settings->shouldReceive( 'has_key' )->andReturnUsing( static fn( string $slug ): bool => in_array( $slug, $with, true ) );

		return $settings;
	}

	/**
	 * A factory that hands out one provider and says which slugs reach Plume's service.
	 *
	 * @param ProviderInterface|null $provider The default provider, or null to throw the missing key error.
	 * @param string[]               $managed  Slugs that are a managed route.
	 * @return ProviderFactory
	 */
	private function factory( ?ProviderInterface $provider, array $managed = [] ): ProviderFactory {
		$factory = Mockery::mock( ProviderFactory::class );
		if ( null === $provider ) {
			$factory->shouldReceive( 'make_default' )->andThrow( new ProviderException( 'No key', 'claude', 422, [], null, 'provider_key_missing' ) );
		} else {
			$factory->shouldReceive( 'make_default' )->andReturn( $provider );
		}
		$factory->shouldReceive( 'is_managed_route' )->andReturnUsing( static fn( string $slug ): bool => in_array( $slug, $managed, true ) );

		return $factory;
	}

	/**
	 * Make the cached catalogue say whether the Worker's lane is on.
	 *
	 * @param bool $lane Whether `/v1/config` reported the lane.
	 * @return void
	 */
	private function lane( bool $lane ): void {
		Functions\when( 'get_transient' )->alias(
			static fn( $key ) => 0 === strpos( (string) $key, ManagedCatalogue::TRANSIENT_PREFIX )
				? [
					'enabled_providers' => [ 'claude', 'openai' ],
					'models'            => [],
					'default_models'    => [],
					'streaming'         => false,
					'background'        => $lane,
				]
				: false
		);
	}

	public function test_it_needs_the_right_to_publish_because_it_proposes_a_scheduled_post(): void {
		$this->assertSame( 'publish_posts', ( new WeeklyBriefing() )->capability() );
	}

	public function test_a_provider_with_a_key_of_its_own_is_an_own_route_that_costs_plume_nothing(): void {
		$skill = new WeeklyBriefing( $this->factory( $this->provider( 'openai' ) ), $this->settings( [ 'openai' ] ) );

		$route = $skill->resolve();

		$this->assertNotNull( $route['provider'] );
		$this->assertFalse( $route['managed'] );
		$this->assertSame( '', $route['skip'] );
	}

	public function test_ollama_runs_on_the_owners_own_server(): void {
		$skill = new WeeklyBriefing( $this->factory( $this->provider( 'ollama' ) ), $this->settings( [] ) );

		$route = $skill->resolve();

		$this->assertNotNull( $route['provider'] );
		$this->assertFalse( $route['managed'] );
	}

	public function test_a_provider_connected_in_wordpress_is_an_own_route(): void {
		// The class is final, and the check needs only its type and its slug.
		$connected = ( new \ReflectionClass( WordPressAiProvider::class ) )->newInstanceWithoutConstructor();
		$skill = new WeeklyBriefing( $this->factory( $connected ), $this->settings( [] ) );

		$route = $skill->resolve();

		$this->assertSame( $connected, $route['provider'] );
		$this->assertFalse( $route['managed'] );
	}

	public function test_a_site_with_no_key_runs_on_plumes_service_when_the_lane_is_on(): void {
		$this->lane( true );
		$skill = new WeeklyBriefing( $this->factory( $this->provider( 'claude' ), [ 'claude' ] ), $this->settings( [] ) );

		$route = $skill->resolve();

		$this->assertNotNull( $route['provider'] );
		$this->assertTrue( $route['managed'] );
		$this->assertSame( '', $route['skip'] );
	}

	public function test_a_site_with_no_key_is_skipped_with_a_plain_sentence_when_the_lane_is_off(): void {
		$this->lane( false );
		$skill = new WeeklyBriefing( $this->factory( $this->provider( 'claude' ), [ 'claude' ] ), $this->settings( [] ) );

		$route = $skill->resolve();

		$this->assertNull( $route['provider'] );
		$this->assertSame( WeeklyBriefing::lane_unavailable_message(), $route['skip'] );
	}

	public function test_an_old_worker_or_an_unreachable_one_means_no_lane(): void {
		// The default in setUp(): no cached catalogue, no token, so the fallback entry reads false.
		$skill = new WeeklyBriefing( $this->factory( $this->provider( 'claude' ), [ 'claude' ] ), $this->settings( [] ) );

		$this->assertNull( $skill->resolve()['provider'] );
	}

	public function test_the_lane_serves_claude_only(): void {
		$this->lane( true );
		$skill = new WeeklyBriefing( $this->factory( $this->provider( 'openai' ), [ 'openai' ] ), $this->settings( [] ) );

		$route = $skill->resolve();

		$this->assertNull( $route['provider'] );
		$this->assertSame( WeeklyBriefing::lane_unavailable_message(), $route['skip'] );
	}

	public function test_a_bring_your_own_key_site_with_no_key_is_told_to_add_one_and_never_reaches_plume(): void {
		// The Worker refuses a Pro BYOK site, so this is not a managed route and no lane is asked about.
		$this->lane( true );
		$skill = new WeeklyBriefing( $this->factory( $this->provider( 'claude' ), [] ), $this->settings( [] ) );

		$route = $skill->resolve();

		$this->assertNull( $route['provider'] );
		$this->assertSame( WeeklyBriefing::no_provider_message(), $route['skip'] );
	}

	public function test_a_missing_key_error_is_the_same_skip(): void {
		$skill = new WeeklyBriefing( $this->factory( null ), $this->settings( [] ) );

		$route = $skill->resolve();

		$this->assertNull( $route['provider'] );
		$this->assertSame( WeeklyBriefing::no_provider_message(), $route['skip'] );
	}

	public function test_the_run_budget_is_the_workers_per_run_limit(): void {
		$worker = (string) file_get_contents( dirname( __DIR__, 3 ) . '/plume-proxy/src/credits.ts' );

		$this->assertSame( 1, preg_match( '/BACKGROUND_RUN_CREDITS\s*=\s*(\d+)/', $worker, $m ) );
		$this->assertSame( (int) $m[1], WeeklyBriefing::RUN_BUDGET );
	}

	public function test_the_sentences_make_no_promise_about_credits_and_use_no_dashes_or_figures(): void {
		foreach ( [ WeeklyBriefing::no_provider_message(), WeeklyBriefing::lane_unavailable_message(), WeeklyBriefing::lane_off_message() ] as $message ) {
			$this->assertStringNotContainsString( 'not used for background work yet', $message );
			$this->assertStringNotContainsString( "\u{2014}", $message );
			$this->assertStringNotContainsString( "\u{2013}", $message );
			$this->assertSame( 0, preg_match( '/\d/', $message ) );
		}
		$this->assertStringContainsString( 'AI key of your own', WeeklyBriefing::no_provider_message() );
	}
}
