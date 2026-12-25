<?php
/**
 * Integration tests for a site whose own key or Ollama stops being available.
 *
 * Real WordPress, options and REST routes. Every outside request is blocked and recorded, so
 * "nothing is sent" is proven rather than assumed.
 *
 * @package Plume\Tests\Integration\Core
 */

declare( strict_types=1 );

namespace Plume\Tests\Integration\Core;

use Plume\Admin\ChatPage;
use Plume\Background\BackgroundRoute;
use Plume\Telemetry\Consent;
use Plume\Core\Connection;
use Plume\DB\Schema;
use Plume\DB\ConversationStore;
use Plume\Extension\Hooks;
use Plume\Providers\ProviderException;
use Plume\Providers\ProviderFactory;
use Plume\Proxy\LicenceLink;
use Plume\Proxy\SiteRegistration;
use Plume\Settings\ProviderSettings;
use Plume\Tests\Helpers\SavedKey;
use Plume\Telemetry\Telemetry;
use Plume\Tests\Integration\IntegrationTestCase;
use Plume\Tiers\TierManager;
use Plume\Tiers\TierSync;
use Plume\Tiers\WorkerConfig;

/**
 * One test for each kind of site in the plan.
 *
 * @since NEXT_VERSION
 */
class OwnKeyGoneTest extends IntegrationTestCase {

	/**
	 * Addresses of the outside requests that were attempted.
	 *
	 * @var string[]
	 */
	private array $sent = [];

	/**
	 * Whether registering with Plume's service succeeds.
	 *
	 * @var bool
	 */
	private bool $registers = true;

	/**
	 * Options these tests write. A REST request commits the test's transaction, so each
	 * one is removed, and the removal committed, or it would reach the next test.
	 */
	private const OPTIONS = [
		Connection::OPTION,
		Connection::OWN_WRITER_OPTION,
		Connection::UNUSED_KEY_OPTION,
		ProviderFactory::TEXT_ROUTE_OPTION,
		'plume_provider_keys',
		'plume_default_provider',
		'plume_chat_model',
		'plume_image_provider',
		'plume_ollama_url',
		'plume_site_tier',
		SiteRegistration::OPTION_TOKEN,
		SiteRegistration::OPTION_SECRET,
		'plume_reg_permanent_failure',
		Telemetry::OPTION_CONSENT,
	];

	public function setUp(): void {
		parent::setUp();
		Schema::create_tables();
		$this->sent      = [];
		$this->registers = true;
		$this->forget_options();
		update_option( SiteRegistration::OPTION_TOKEN, 'test-site-token' );
		add_filter( 'pre_http_request', [ $this, 'block' ], 10, 3 );
	}

	public function tearDown(): void {
		remove_filter( 'pre_http_request', [ $this, 'block' ], 10 );
		foreach ( [ 'CLAUDE_API_KEY', 'OPENAI_API_KEY' ] as $name ) {
			putenv( $name );
		}
		$this->forget_options();
		self::commit_transaction();
		parent::tearDown();
	}

	private function forget_options(): void {
		foreach ( self::OPTIONS as $option ) {
			delete_option( $option );
		}
		delete_transient( 'plume_reg_backoff' );
	}

	/**
	 * Record an outside request and answer it without sending anything.
	 *
	 * @param mixed                $result Unused.
	 * @param array<string, mixed> $args   Request arguments.
	 * @param string               $url    Address.
	 * @return array<string, mixed>|\WP_Error
	 */
	public function block( $result, array $args, string $url ) {
		$this->sent[] = $url;
		if ( $this->registers && ( str_contains( $url, '/register' ) || str_contains( $url, '/activation-challenge' ) ) ) {
			return [
				'response' => [ 'code' => 200 ],
				'headers'  => [],
				'body'     => (string) wp_json_encode(
					[
						'challenge'        => 'c',
						'token'            => 'new-token',
						'tier'             => 'free',
						'tier_sync_secret' => str_repeat( 'a', 64 ),
					]
				),
				'cookies'  => [],
			];
		}
		return new \WP_Error( 'blocked', 'No outside requests in this test.' );
	}

	// ── Helpers ────────────────────────────────────────────────────────────────

	/**
	 * One request on the site: what `init` records, as the next page load would.
	 */
	private function page_load(): void {
		Connection::adopt_existing();
		Connection::remember_own_route();
	}

	private function save_key( string $provider, string $key = 'not-a-real-key' ): void {
		SavedKey::store( $provider, $key );
	}

	private function remove_key( string $provider ): void {
		( new ProviderSettings() )->delete_api_key( $provider );
	}

	/**
	 * Call a route as an administrator.
	 *
	 * @param string               $route  Route under plume/v1.
	 * @param array<string, mixed> $params Body parameters.
	 * @return \WP_REST_Response
	 */
	private function post( string $route, array $params ): \WP_REST_Response {
		$this->as_admin();
		$request = new \WP_REST_Request( 'POST', '/plume/v1' . $route );
		foreach ( $params as $name => $value ) {
			$request->set_param( $name, $value );
		}
		return rest_get_server()->dispatch( $request );
	}

	private function as_admin(): int {
		$id = self::factory()->user->create( [ 'role' => 'administrator' ] );
		wp_set_current_user( $id );
		return $id;
	}

	/**
	 * Choose a connection on the screen.
	 *
	 * @param string $route 'managed' or 'own_key'.
	 * @return array<string, mixed>
	 */
	private function choose( string $route ): array {
		return $this->post( '/connection', [ 'route' => $route ] )->get_data();
	}

	/**
	 * Send a chat message, or start "Write a post".
	 *
	 * @param string $starter  Starter slug, or ''.
	 * @param string $provider Provider the screen names, or ''.
	 * @return \WP_REST_Response
	 */
	private function chat( string $starter = '', string $provider = '' ): \WP_REST_Response {
		$this->as_admin();
		$id   = ( new ConversationStore() )->create();
		$body = [ 'content' => 'Write about lighthouses.' ];
		if ( '' !== $provider ) {
			$body['provider'] = $provider;
		}
		if ( '' !== $starter ) {
			$body['starter'] = $starter;
		}
		$request = new \WP_REST_Request( 'POST', "/plume/v1/conversations/{$id}/messages" );
		foreach ( $body as $name => $value ) {
			$request->set_param( $name, $value );
		}
		return rest_get_server()->dispatch( $request );
	}

	private function assert_waits(): void {
		$this->assertTrue( Connection::must_choose() );
		$this->assertSame( '', SiteRegistration::get_site_token() );
		try {
			( new ProviderFactory( new ProviderSettings() ) )->make_default();
			$this->fail( 'A waiting site must not be given a text provider.' );
		} catch ( ProviderException $e ) {
			$this->assertSame( 'connection_not_chosen', $e->get_error_code() );
		}
	}

	private function text_provider(): string {
		return ( new ProviderFactory( new ProviderSettings() ) )->make_default()->get_slug();
	}

	// ── While the site waits ───────────────────────────────────────────────────

	public function test_no_request_leaves_the_site_while_it_waits(): void {
		update_option( 'plume_site_tier', 'pro_managed' );
		update_option( 'plume_connection', 'managed' );
		$this->save_key( 'claude' );
		$this->page_load();
		$this->remove_key( 'claude' );
		$this->page_load();
		$post_id     = self::factory()->post->create( [ 'post_content' => 'Lighthouses guide ships.' ] );
		$this->sent  = [];

		$chat = $this->chat();
		$this->assertSame( 422, $chat->get_status() );
		$this->assertSame( 'connection_not_chosen', $chat->get_data()['code'] );

		$starter = $this->chat( 'write_post' );
		$this->assertSame( 'connection_not_chosen', $starter->get_data()['code'] );

		$seo = $this->post( '/seo/generate', [ 'post_id' => $post_id ] );
		$this->assertSame( 'connection_not_chosen', $seo->get_data()['code'] );

		// The site has a key for images, and still no AI service is contacted.
		$this->save_key( 'openai' );
		update_option( 'plume_image_provider', 'openai' );
		$image = $this->post( '/images/generate', [ 'prompt' => 'A lighthouse' ] );
		$this->assertSame( 'connection_not_chosen', $image->get_data()['code'] );

		$this->assertSame( BackgroundRoute::NO_PROVIDER, ( new BackgroundRoute() )->resolve()['skip'] );
		$this->assertNull( WorkerConfig::fetch_current() );
		WorkerConfig::get( 'pro_managed' );
		$this->assertInstanceOf( \WP_Error::class, TierSync::sync() );
		$this->assertInstanceOf( \WP_Error::class, LicenceLink::link( 'install' ) );
		$this->assertInstanceOf( \WP_Error::class, SiteRegistration::ensure_registered() );
		SiteRegistration::maybe_register();

		$this->assertSame( [], $this->sent );
	}

	// ── What the screens are told ──────────────────────────────────────────────

	/**
	 * How the site connects, as the screens read it.
	 *
	 * @return array<string, mixed>
	 */
	private function screen(): array {
		$this->as_admin();
		return rest_get_server()->dispatch( new \WP_REST_Request( 'GET', '/plume/v1/connection' ) )->get_data();
	}

	public function test_the_screens_follow_a_site_from_its_key_to_credits_and_back(): void {
		$this->save_key( 'claude' );
		$this->page_load();
		$on_key = $this->screen();
		$this->assertSame( 'claude', $on_key['ownWriter'] );
		$this->assertFalse( $on_key['mustChoose'] );
		$this->assertSame( '', $on_key['keySetAside'] );
		$this->assertFalse( $on_key['textOnCredits'] );

		$this->choose( 'managed' );
		$on_credits = $this->screen();
		$this->assertSame( '', $on_credits['ownWriter'] );
		$this->assertSame( 'claude', $on_credits['keySetAside'] );
		$this->assertTrue( $on_credits['usesPlume'] );
		$this->assertTrue( $on_credits['textOnCredits'] );
		$this->assertFalse( $on_credits['textToProvider'] );

		$this->choose( 'own_key' );
		$this->assertSame( 'claude', $this->screen()['ownWriter'] );
	}

	public function test_the_screens_are_told_that_a_site_waits(): void {
		$this->save_key( 'claude' );
		$this->page_load();
		$this->remove_key( 'claude' );

		$data = $this->screen();

		$this->assertTrue( $data['mustChoose'] );
		$this->assertTrue( $data['showCard'] );
		$this->assertFalse( $data['usesPlume'] );
		$this->assertSame( '', $data['ownWriter'] );
		$this->assertFalse( $data['textOnCredits'] );
		$this->assertFalse( $data['textToProvider'] );
	}

	public function test_a_site_without_keys_is_told_that_a_connected_provider_may_write_its_text(): void {
		update_option( 'plume_connection', 'managed' );
		$this->page_load();

		$data = $this->screen();

		$this->assertTrue( $data['textToProvider'] );
		$this->assertFalse( $data['textOnCredits'] );
		$this->assertFalse( $data['creditsRefused'] );
	}

	// ── Each kind of site ──────────────────────────────────────────────────────

	public function test_a_claude_key_site_with_openai_connected_for_images_does_not_send_text_there(): void {
		update_option( 'plume_image_provider', 'auto' );
		$this->save_key( 'claude' );
		$this->page_load();

		$this->remove_key( 'claude' );

		$this->assert_waits();
		$this->assertNull( ( new ProviderFactory( new ProviderSettings() ) )->connected_text_provider() );
	}

	public function test_a_claude_key_site_with_an_openai_image_key_waits_whichever_goes_first(): void {
		$this->save_key( 'claude' );
		$this->save_key( 'openai' );
		$this->page_load();

		$this->remove_key( 'openai' );
		$this->page_load();
		$this->assertFalse( Connection::must_choose() );

		$this->save_key( 'openai' );
		$this->remove_key( 'claude' );
		$this->assert_waits();

		$this->remove_key( 'openai' );
		$this->assert_waits();
	}

	public function test_an_ollama_site_waits_and_can_go_back_to_ollama(): void {
		update_option( 'plume_default_provider', 'ollama' );
		update_option( 'plume_ollama_url', 'http://ollama.invalid:11434' );
		$this->page_load();

		update_option( 'plume_default_provider', 'claude' );
		$this->assert_waits();

		update_option( 'plume_default_provider', 'ollama' );
		$this->assertFalse( Connection::must_choose() );

		update_option( 'plume_ollama_url', '' );
		$this->assert_waits();

		update_option( 'plume_ollama_url', 'http://ollama.invalid:11434' );
		$this->assertFalse( Connection::must_choose() );

		$this->assertSame( 'ready', $this->choose( 'managed' )['status'] );
		$this->assertSame( 'claude', $this->text_provider() );
		$this->assertSame( 'http://ollama.invalid:11434', get_option( 'plume_ollama_url' ) );
		// An Ollama address that is only kept is not reported as set up.
		$this->assertStringNotContainsString( 'ollama', Telemetry::heartbeat_props( [] )['providers'] );

		$this->assertSame( 'ready', $this->choose( 'own_key' )['status'] );
		$this->assertSame( 'ollama', $this->text_provider() );
		$this->assertStringContainsString( 'ollama', Telemetry::heartbeat_props( [] )['providers'] );
	}

	public function test_a_credits_site_that_loses_an_image_key_is_asked_nothing(): void {
		update_option( 'plume_connection', 'managed' );
		$this->save_key( 'openai' );
		$this->page_load();

		$this->remove_key( 'openai' );
		$this->page_load();

		$this->assertFalse( Connection::must_choose() );
		$this->assertSame( 'native', get_option( 'plume_text_route' ) );
		$this->assertSame( 'claude', $this->text_provider() );
	}

	public function test_a_site_chatting_on_openai_asks_nothing_when_its_spare_claude_key_goes(): void {
		update_option( 'plume_default_provider', 'openai' );
		$this->save_key( 'openai' );
		$this->save_key( 'claude' );
		$this->page_load();

		$this->remove_key( 'claude' );
		$this->assertFalse( Connection::must_choose() );

		$this->remove_key( 'openai' );
		$this->assert_waits();
	}

	public function test_a_site_that_lost_its_openai_key_moves_to_credits_and_leaves_the_spare_claude_key_unused(): void {
		update_option( 'plume_default_provider', 'openai' );
		update_option( 'plume_image_provider', 'openai' );
		$this->save_key( 'openai' );
		$this->save_key( 'claude' );
		$this->page_load();
		$this->remove_key( 'openai' );
		$this->assert_waits();

		$this->assertSame( 'ready', $this->choose( 'managed' )['status'] );

		$this->assertFalse( Connection::must_choose() );
		$this->assertSame( 'claude', $this->text_provider() );
		$this->assertFalse( ( new ProviderSettings() )->has_key( 'claude' ) );
		$this->assertSame( 'native', get_option( 'plume_text_route' ) );
		// The saved key is not the one text goes with now.
		$this->assertTrue( ( new ProviderFactory( new ProviderSettings() ) )->is_managed_route( 'claude', 'free' ) );
	}

	public function test_an_ollama_site_with_a_spare_claude_key_does_not_start_using_it(): void {
		update_option( 'plume_default_provider', 'ollama' );
		$this->save_key( 'claude' );
		$this->page_load();

		$this->choose( 'managed' );
		$this->page_load();

		$this->assertFalse( ( new ProviderSettings() )->has_key( 'claude' ) );
		$this->assertFalse( Connection::must_choose() );
	}

	public function test_a_first_claude_key_saved_after_leaving_ollama_is_used(): void {
		update_option( 'plume_default_provider', 'ollama' );
		$this->page_load();
		$this->choose( 'managed' );

		// Saved as the settings screen saves it, which is what this test is about.
		( new ProviderSettings() )->set_api_key( 'claude', 'not-a-real-key' );

		$this->assertSame( '', Connection::unused_key() );
		$this->assertTrue( ( new ProviderSettings() )->has_key( 'claude' ) );
	}

	public function test_a_replaced_spare_key_stays_unused_after_leaving_ollama(): void {
		update_option( 'plume_default_provider', 'ollama' );
		$this->save_key( 'claude' );
		$this->page_load();
		$this->choose( 'managed' );

		( new ProviderSettings() )->set_api_key( 'claude', 'another-fake-key' );

		$this->assertFalse( ( new ProviderSettings() )->has_key( 'claude' ) );
	}

	public function test_a_spare_key_can_be_picked_up_once_the_ollama_address_is_gone(): void {
		update_option( 'plume_default_provider', 'ollama' );
		update_option( 'plume_ollama_url', 'http://ollama.invalid:11434' );
		$this->save_key( 'claude' );
		$this->page_load();
		update_option( 'plume_ollama_url', '' );
		$this->choose( 'managed' );

		// Not used until it is asked for.
		$this->assertFalse( ( new ProviderSettings() )->has_key( 'claude' ) );
		$this->assertSame( 'claude', ChatPage::connection_data()['keySetAside'] );

		$this->assertSame( 'ready', $this->choose( 'own_key' )['status'] );
		$this->assertTrue( ( new ProviderSettings() )->has_key( 'claude' ) );
	}

	public function test_emptying_the_address_after_the_choice_does_not_start_using_a_spare_key(): void {
		update_option( 'plume_default_provider', 'ollama' );
		$this->save_key( 'claude' );
		$this->page_load();
		$this->choose( 'managed' );

		$this->post( '/settings', [ 'api_keys' => [ 'ollama_url' => '' ] ] );

		$this->assertFalse( ( new ProviderSettings() )->has_key( 'claude' ) );
		$this->assertSame( 'claude', ChatPage::connection_data()['keySetAside'] );
	}

	public function test_a_pro_licence_counts_as_a_paid_plan_only_once_the_plan_is_raised(): void {
		add_filter( Hooks::LICENCE_ACCOUNT_URL, static fn () => admin_url( 'admin.php?page=plume-pro-account' ) );
		$this->assertFalse( ChatPage::connection_data()['paidPlan'] );

		update_option( TierManager::SITE_OPTION, 'pro_managed' );

		$this->assertTrue( ChatPage::connection_data()['paidPlan'] );
		remove_all_filters( Hooks::LICENCE_ACCOUNT_URL );
	}

	public function test_ollama_picked_again_from_the_list_is_no_longer_set_aside(): void {
		update_option( 'plume_default_provider', 'ollama' );
		$this->save_key( 'claude' );
		$this->page_load();
		$this->choose( 'managed' );

		update_option( 'plume_default_provider', 'ollama' );
		$this->page_load();
		update_option( 'plume_default_provider', 'claude' );

		$this->assertFalse( Connection::must_choose() );
		$this->assertSame( '', Connection::unused_key() );
	}

	public function test_a_request_arriving_during_the_choice_does_not_bring_a_spare_key_back(): void {
		update_option( 'plume_default_provider', 'ollama' );
		$this->save_key( 'claude' );
		$this->page_load();
		// Stands in for another request that loads while the choice is being saved.
		add_action( 'add_option_' . Connection::UNUSED_KEY_OPTION, [ Connection::class, 'remember_own_route' ] );

		$this->choose( 'managed' );

		remove_action( 'add_option_' . Connection::UNUSED_KEY_OPTION, [ Connection::class, 'remember_own_route' ] );
		$this->assertSame( 'ollama', Connection::unused_key() );
		$this->assertFalse( ( new ProviderSettings() )->has_key( 'claude' ) );
	}

	public function test_a_tab_still_naming_ollama_does_not_reach_it_after_the_choice(): void {
		update_option( 'plume_default_provider', 'ollama' );
		update_option( 'plume_ollama_url', 'http://ollama.invalid:11434' );
		$this->page_load();
		$this->choose( 'managed' );
		$this->sent = [];

		$this->chat( '', 'ollama' );

		$this->assertStringNotContainsString( 'ollama.invalid', implode( ' ', $this->sent ) );
	}

	public function test_picking_the_saved_key_where_nothing_was_set_aside_keeps_it(): void {
		delete_option( SiteRegistration::OPTION_TOKEN );
		$this->save_key( 'claude' );
		$this->page_load();

		$data = $this->post( '/connection', [ 'route' => 'own_key', 'share_usage' => false ] )->get_data();

		$this->assertSame( 'ready', $data['status'] );
		$this->assertSame( Consent::NO, Consent::get() );
		$this->assertSame( [], $this->sent );
	}

	public function test_a_key_taken_off_the_server_is_asked_about(): void {
		putenv( 'CLAUDE_API_KEY=not-a-real-key' );
		$this->page_load();

		putenv( 'CLAUDE_API_KEY' );

		$this->assert_waits();
		putenv( 'CLAUDE_API_KEY=not-a-real-key' );
		$this->assertFalse( Connection::must_choose() );
	}

	public function test_a_site_registered_for_credits_but_writing_with_its_key_is_asked(): void {
		// The test case stores a site token, so the site counts as registered.
		$this->save_key( 'claude' );
		$this->page_load();
		$this->assertSame( 'managed', Connection::get() );

		$this->remove_key( 'claude' );

		$this->assert_waits();
	}

	public function test_the_old_own_key_plan_is_asked_and_cannot_pick_credits(): void {
		update_option( 'plume_site_tier', 'pro_byok' );
		$this->save_key( 'claude' );
		$this->page_load();
		$this->remove_key( 'claude' );

		$this->assertSame( 'refused', $this->choose( 'managed' )['status'] );
		$this->assertTrue( Connection::must_choose() );
	}

	public function test_a_first_registration_takes_over_from_the_saved_key(): void {
		delete_option( SiteRegistration::OPTION_TOKEN );
		$this->save_key( 'claude' );
		$this->page_load();

		$this->assertSame( 'ready', $this->choose( 'managed' )['status'] );
		$this->assertSame( 'new-token', SiteRegistration::get_site_token() );
		$this->assertFalse( ( new ProviderSettings() )->has_key( 'claude' ) );
	}

	public function test_a_failed_registration_leaves_the_saved_key_writing(): void {
		delete_option( SiteRegistration::OPTION_TOKEN );
		$this->registers = false;
		$this->save_key( 'claude' );
		$this->page_load();
		$log = ini_set( 'error_log', '/dev/null' );

		$data = $this->choose( 'managed' );
		ini_set( 'error_log', (string) $log );

		$this->assertNotSame( 'ready', $data['status'] );
		$this->assertTrue( ( new ProviderSettings() )->has_key( 'claude' ) );
		$this->assertSame( '', Connection::get() );
		$this->assertFalse( Connection::must_choose() );
	}
}
