<?php
/**
 * Unit tests for the route a background text request takes.
 *
 * @package Plume\Tests\Unit\Runs
 */

declare( strict_types=1 );

namespace Plume\Tests\Unit\Runs;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Mockery;
use PHPUnit\Framework\TestCase;
use Plume\Providers\ClaudeProvider;
use Plume\Providers\ManagedCatalogue;
use Plume\Providers\ProviderException;
use Plume\Providers\ProviderFactory;
use Plume\Providers\ProviderInterface;
use Plume\Providers\WordPressAiProvider;
use Plume\Runs\BackgroundRoute;
use Plume\Settings\ProviderSettings;

/**
 * Where a background skill's text goes, and when it may go there.
 *
 * The calls themselves run on a real WordPress in tests/Integration/Runs/BackgroundDraftingTest.php.
 */
class BackgroundRouteTest extends TestCase {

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

	public function test_a_provider_with_a_key_of_its_own_is_an_own_route_that_costs_plume_nothing(): void {
		$skill = new BackgroundRoute( $this->factory( $this->provider( 'openai' ) ), $this->settings( [ 'openai' ] ) );

		$route = $skill->resolve();

		$this->assertNotNull( $route['provider'] );
		$this->assertFalse( $route['managed'] );
		$this->assertSame( '', $route['skip'] );
	}

	public function test_ollama_runs_on_the_owners_own_server(): void {
		$skill = new BackgroundRoute( $this->factory( $this->provider( 'ollama' ) ), $this->settings( [] ) );

		$route = $skill->resolve();

		$this->assertNotNull( $route['provider'] );
		$this->assertFalse( $route['managed'] );
	}

	public function test_a_provider_connected_in_wordpress_is_an_own_route(): void {
		// The class is final, and the check needs only its type and its slug.
		$connected = ( new \ReflectionClass( WordPressAiProvider::class ) )->newInstanceWithoutConstructor();
		$skill = new BackgroundRoute( $this->factory( $connected ), $this->settings( [] ) );

		$route = $skill->resolve();

		$this->assertSame( $connected, $route['provider'] );
		$this->assertFalse( $route['managed'] );
	}

	public function test_a_site_with_no_key_runs_on_plumes_service_when_the_lane_is_on(): void {
		$this->lane( true );
		$skill = new BackgroundRoute( $this->factory( $this->provider( 'claude' ), [ 'claude' ] ), $this->settings( [] ) );

		$route = $skill->resolve();

		$this->assertNotNull( $route['provider'] );
		$this->assertTrue( $route['managed'] );
		$this->assertSame( '', $route['skip'] );
	}

	public function test_a_site_with_no_key_is_skipped_with_a_plain_sentence_when_the_lane_is_off(): void {
		$this->lane( false );
		$skill = new BackgroundRoute( $this->factory( $this->provider( 'claude' ), [ 'claude' ] ), $this->settings( [] ) );

		$route = $skill->resolve();

		$this->assertNull( $route['provider'] );
		$this->assertSame( BackgroundRoute::lane_unavailable_message(), $route['skip'] );
	}

	public function test_an_old_worker_or_an_unreachable_one_means_no_lane(): void {
		// The default in setUp(): no cached catalogue, no token, so the fallback entry reads false.
		$skill = new BackgroundRoute( $this->factory( $this->provider( 'claude' ), [ 'claude' ] ), $this->settings( [] ) );

		$this->assertNull( $skill->resolve()['provider'] );
	}

	public function test_the_lane_serves_claude_only(): void {
		$this->lane( true );
		$skill = new BackgroundRoute( $this->factory( $this->provider( 'openai' ), [ 'openai' ] ), $this->settings( [] ) );

		$route = $skill->resolve();

		$this->assertNull( $route['provider'] );
		$this->assertSame( BackgroundRoute::lane_unavailable_message(), $route['skip'] );
	}

	public function test_a_bring_your_own_key_site_with_no_key_is_told_to_add_one_and_never_reaches_plume(): void {
		// The Worker refuses a Pro BYOK site, so this is not a managed route and no lane is asked about.
		$this->lane( true );
		$skill = new BackgroundRoute( $this->factory( $this->provider( 'claude' ), [] ), $this->settings( [] ) );

		$route = $skill->resolve();

		$this->assertNull( $route['provider'] );
		$this->assertSame( BackgroundRoute::no_provider_message(), $route['skip'] );
	}

	public function test_a_missing_key_error_is_the_same_skip(): void {
		$skill = new BackgroundRoute( $this->factory( null ), $this->settings( [] ) );

		$route = $skill->resolve();

		$this->assertNull( $route['provider'] );
		$this->assertSame( BackgroundRoute::no_provider_message(), $route['skip'] );
	}

	public function test_the_sentences_make_no_promise_about_credits_and_use_no_dashes_or_figures(): void {
		foreach ( [ BackgroundRoute::no_provider_message(), BackgroundRoute::lane_unavailable_message() ] as $message ) {
			$this->assertStringNotContainsString( "\u{2014}", $message );
			$this->assertStringNotContainsString( "\u{2013}", $message );
			$this->assertStringNotContainsString( 'briefing', strtolower( $message ) );
			$this->assertSame( 0, preg_match( '/\d/', $message ) );
		}
		$this->assertStringContainsString( 'AI key of your own', BackgroundRoute::no_provider_message() );
	}

	/**
	 * Make the cached catalogue say whether the Worker's lane and batch are on.
	 *
	 * @param bool $lane  Whether `/v1/config` reported the lane.
	 * @param bool $batch Whether it reported batch.
	 * @return void
	 */
	private function lane_and_batch( bool $lane, bool $batch ): void {
		Functions\when( 'get_transient' )->alias(
			static fn( $key ) => 0 === strpos( (string) $key, ManagedCatalogue::TRANSIENT_PREFIX )
				? [
					'enabled_providers' => [ 'claude', 'openai' ],
					'models'            => [],
					'default_models'    => [],
					'streaming'         => false,
					'background'        => $lane,
					'batch'             => $batch,
				]
				: false
		);
	}

	/**
	 * A Claude provider with a slug.
	 *
	 * @return ClaudeProvider
	 */
	private function claude(): ClaudeProvider {
		$claude = Mockery::mock( ClaudeProvider::class );
		$claude->shouldReceive( 'get_slug' )->andReturn( 'claude' );

		return $claude;
	}

	public function test_batch_is_available_on_the_managed_claude_route_when_the_worker_says_so(): void {
		$this->lane_and_batch( true, true );
		$route = new BackgroundRoute( $this->factory( $this->claude(), [ 'claude' ] ), $this->settings( [] ) );

		$this->assertTrue( $route->batch_available() );
	}

	public function test_batch_is_not_available_while_the_worker_has_it_off(): void {
		$this->lane_and_batch( true, false );
		$route = new BackgroundRoute( $this->factory( $this->claude(), [ 'claude' ] ), $this->settings( [] ) );

		$this->assertFalse( $route->batch_available() );
	}

	public function test_batch_is_never_available_on_a_route_that_is_not_plumes_service(): void {
		$this->lane_and_batch( true, true );

		$own_key = new BackgroundRoute( $this->factory( $this->claude(), [] ), $this->settings( [ 'claude' ] ) );
		$ollama  = new BackgroundRoute( $this->factory( $this->provider( 'ollama' ), [] ), $this->settings( [] ) );
		$other   = new BackgroundRoute( $this->factory( $this->provider( 'openai' ), [ 'openai' ] ), $this->settings( [] ) );

		$this->assertFalse( $own_key->batch_available() );
		$this->assertFalse( $ollama->batch_available() );
		$this->assertFalse( $other->batch_available() );
	}

	public function test_the_collecting_provider_is_the_managed_claude_one_even_when_the_default_provider_has_changed(): void {
		$this->lane_and_batch( false, false );
		$claude  = $this->claude();
		$factory = Mockery::mock( ProviderFactory::class );
		$factory->shouldReceive( 'is_managed_route' )->with( 'claude', Mockery::any() )->andReturn( true );
		$factory->shouldReceive( 'make' )->with( 'claude' )->andReturn( $claude );
		$factory->shouldNotReceive( 'make_default' );

		$this->assertSame( $claude, ( new BackgroundRoute( $factory, $this->settings( [] ) ) )->managed_claude() );
	}

	public function test_a_site_that_holds_a_key_of_its_own_has_no_collecting_provider(): void {
		$factory = Mockery::mock( ProviderFactory::class );
		$factory->shouldReceive( 'is_managed_route' )->andReturn( false );
		$factory->shouldNotReceive( 'make' );

		$this->assertNull( ( new BackgroundRoute( $factory, $this->settings( [ 'claude' ] ) ) )->managed_claude() );
	}

	public function test_a_factory_that_does_not_return_claude_gives_no_collecting_provider(): void {
		$factory = Mockery::mock( ProviderFactory::class );
		$factory->shouldReceive( 'is_managed_route' )->andReturn( true );
		$factory->shouldReceive( 'make' )->andReturn( $this->provider( 'openai' ) );

		$this->assertNull( ( new BackgroundRoute( $factory, $this->settings( [] ) ) )->managed_claude() );
	}
}
