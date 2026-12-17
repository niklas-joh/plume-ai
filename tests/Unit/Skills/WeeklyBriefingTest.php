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
use Plume\Providers\ProviderInterface;
use Plume\Settings\ProviderSettings;
use Plume\Skills\WeeklyBriefing;

/**
 * The money rule of the weekly briefing: it runs only on a route the site owner pays for.
 *
 * The steps themselves run on a real WordPress in tests/Integration/Runs/WeeklyBriefingTest.php.
 */
class WeeklyBriefingTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( '__' )->returnArg();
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

	public function test_it_needs_the_right_to_publish_because_it_proposes_a_scheduled_post(): void {
		$this->assertSame( 'publish_posts', ( new WeeklyBriefing() )->capability() );
	}

	public function test_a_keyless_bring_your_own_key_site_is_refused_and_the_skill_never_reads_the_plan(): void {
		// A Pro BYOK site with no key for Claude still reaches the managed service through Claude, so the
		// guard has to go by the key. Reading the plan here would reopen that hole.
		$skill = new WeeklyBriefing( null, $this->settings( [] ) );

		$this->assertFalse( $skill->uses_site_key( $this->provider( 'claude' ) ) );
		$source = (string) file_get_contents( dirname( __DIR__, 3 ) . '/includes/Skills/WeeklyBriefing.php' );
		$this->assertStringNotContainsString( 'TierManager', $source );
		$this->assertStringNotContainsString( 'pro_byok', $source );
	}

	public function test_a_provider_with_a_key_of_its_own_is_an_own_route(): void {
		$skill = new WeeklyBriefing( null, $this->settings( [ 'openai' ] ) );

		$this->assertTrue( $skill->uses_site_key( $this->provider( 'openai' ) ) );
	}

	public function test_a_provider_with_no_key_is_not_an_own_route_so_it_would_use_managed_credits(): void {
		$skill = new WeeklyBriefing( null, $this->settings( [ 'openai' ] ) );

		// A site with a key for OpenAI only, whose default is Claude. The plan does not matter, only the key does.
		$this->assertFalse( $skill->uses_site_key( $this->provider( 'claude' ) ) );
	}

	public function test_ollama_runs_on_the_owners_own_server(): void {
		$skill = new WeeklyBriefing( null, $this->settings( [] ) );

		$this->assertTrue( $skill->uses_site_key( $this->provider( 'ollama' ) ) );
	}

	public function test_the_no_provider_message_makes_no_promise_about_credits(): void {
		$message = WeeklyBriefing::no_provider_message();

		$this->assertStringContainsString( 'AI key of your own', $message );
		$this->assertStringContainsString( 'not used for background work yet', $message );
		$this->assertStringNotContainsString( '—', $message );
		$this->assertStringNotContainsString( '–', $message );
	}
}
