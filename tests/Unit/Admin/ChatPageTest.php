<?php
/**
 * Unit tests for ChatPage: the data localised for the chat screen.
 *
 * @package Plume\Tests\Unit\Admin
 */

declare( strict_types=1 );

namespace Plume\Tests\Unit\Admin;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use Plume\Tests\Helpers\WorkerAnswers;
use Plume\Admin\ChatPage;
use Plume\Tools\ToolPermissions;

if ( ! defined( 'PLUME_DIR' ) ) {
	define( 'PLUME_DIR', dirname( __DIR__, 3 ) . '/' );
}
if ( ! defined( 'PLUME_URL' ) ) {
	define( 'PLUME_URL', 'http://example.test/wp-content/plugins/plume/' );
}
if ( ! defined( 'PLUME_VERSION' ) ) {
	define( 'PLUME_VERSION', '0.0.0-test' );
}

/**
 * Exercised through render(), capturing the wp_localize_script() payload.
 *
 * @since NEXT_VERSION
 */
class ChatPageTest extends TestCase {

	/** @var array<string, mixed> Captured plumeData payload. */
	private array $localised = [];

	/** @var array<int, array<int, string>> Captured wp_set_script_translations() calls. */
	private array $translations = [];

	/** @var array<string, string|false> Original provider key environment values. */
	private array $original_env = [];

	/** @var array<int, string> Dependencies of the enqueued stylesheet. */
	private array $style_deps = [];

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		\Plume\Tiers\WorkerConfig::reset_memo();

		foreach ( [ 'CLAUDE_API_KEY', 'OPENAI_API_KEY' ] as $name ) {
			$this->original_env[ $name ] = getenv( $name );
			putenv( $name );
		}
		$_GET = [];

		Functions\stubs(
			[
				'wp_enqueue_script'  => null,
				'wp_create_nonce'    => 'nonce',
				'rest_url'           => 'http://example.test/wp-json/plume/v1',
				'esc_url_raw'        => null,
				'get_bloginfo'       => 'Test site',
				'wp_get_word_count_type' => 'words',
				'current_user_can'   => true,
			]
		);
		Functions\when( 'sanitize_text_field' )->alias( static fn( $value ) => $value );
		Functions\when( 'wp_enqueue_style' )->alias(
			function ( string $handle, string $src = '', array $deps = [] ): void {
				$this->style_deps = $deps;
			}
		);
		Functions\when( 'wp_style_add_data' )->justReturn( true );
		// Nothing on this screen may reach a remote service while it is being printed.
		Functions\expect( 'wp_remote_get' )->never();
		Functions\expect( 'wp_remote_post' )->never();
		Functions\expect( 'wp_remote_request' )->never();
		Functions\when( 'get_locale' )->justReturn( 'en_GB' );
		Functions\when( 'wp_get_environment_type' )->justReturn( 'production' );
		Functions\when( 'sanitize_textarea_field' )->returnArg();
		Functions\when( '__' )->returnArg();
		Functions\when( 'wp_date' )->justReturn( 'January 2027' );
		Functions\when( 'sanitize_key' )->returnArg();
		// With no site token WorkerConfig answers from what it knows and fetches nothing.
		Functions\when( 'get_transient' )->justReturn( false );
		Functions\when( 'get_current_user_id' )->justReturn( 1 );
		Functions\when( 'get_user_meta' )->justReturn( '' );
		Functions\when( 'set_transient' )->justReturn( true );
		// Whether chat can write a page, which this screen offers as a starter.
		Functions\when( 'use_block_editor_for_post_type' )->justReturn( false );
		Functions\when( 'get_post_type_object' )->justReturn( (object) [ 'cap' => (object) [ 'publish_posts' => 'publish_posts' ] ] );
		// publish_caps() is irrelevant here; no post types means no capability lookups.
		Functions\when( 'apply_filters' )->alias( static fn( string $hook, $value ) => 'plume_allowed_post_types' === $hook ? [] : $value );
		Functions\when( 'wp_localize_script' )->alias(
			function ( string $handle, string $name, array $data ): void {
				$this->localised = $data;
			}
		);
		Functions\when( 'wp_set_script_translations' )->alias(
			function ( string $handle, string $domain, string $path ): bool {
				$this->translations[] = [ $handle, $domain, $path ];
				return true;
			}
		);
		// AdminMenu::settings_url() builds the Settings link localised for the credits notice.
		Functions\when( 'admin_url' )->alias( static fn( string $path = '' ): string => 'https://example.test/wp-admin/' . $path );
	}

	protected function tearDown(): void {
		foreach ( $this->original_env as $name => $value ) {
			putenv( false === $value ? $name : $name . '=' . $value );
		}
		$_GET = [];
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Run render() for a connected site and return the localised data.
	 *
	 * @param string $tier     Stored site tier.
	 * @param string $provider Stored default provider slug.
	 * @return array<string, mixed>
	 */
	private function connected_site( string $tier, string $provider = 'claude' ): array {
		return $this->data_for(
			[
				'plume_site_tier'        => $tier,
				'plume_default_provider' => $provider,
				'plume_connection'       => 'managed',
			]
		);
	}

	/**
	 * @since NEXT_VERSION
	 */
	public function test_stored_openai_on_a_keyless_free_site_shows_claude(): void {
		$this->assertSame( 'claude', $this->connected_site( 'free', 'openai' )['defaultProvider'] );
	}

	/**
	 * Mixed site (own Claude key, stored default openai): nothing is substituted
	 * (send_message() answers with provider_key_missing instead); pinned so a change
	 * is deliberate.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_mixed_site_keeps_the_stored_provider(): void {
		putenv( 'CLAUDE_API_KEY=sk-test' );
		$this->assertSame( 'openai', $this->connected_site( 'free', 'openai' )['defaultProvider'] );
	}

	/**
	 * @since NEXT_VERSION
	 */
	public function test_an_empty_default_provider_is_claude(): void {
		$this->assertSame( 'claude', $this->connected_site( 'free', '' )['defaultProvider'] );
	}

	/**
	 * The Chat screen's script must load the plugin's JSON translations.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_render_loads_script_translations(): void {
		$this->connected_site( 'free' );
		$this->assertContains( [ 'plume-admin', 'plume', PLUME_DIR . 'languages' ], $this->translations );
	}

	/**
	 * The Chat screen localises the low-credits status for the hint above the composer.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_render_localises_the_credit_status(): void {
		$this->connected_site( 'free' );

		$this->assertSame( [ 'percent_used', 'is_low', 'reset_at' ], array_keys( $this->localised['creditStatus'] ) );
		$this->assertTrue( $this->localised['creditStatus']['is_low'] );
	}

	/**
	 * @since NEXT_VERSION
	 */
	public function test_render_localises_no_credit_status_without_a_limit(): void {
		$this->connected_site( 'pro_byok' );

		$this->assertArrayHasKey( 'creditStatus', $this->localised );
		$this->assertNull( $this->localised['creditStatus'] );
	}

	/**
	 * The review counts a rewrite in the unit of the site language.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_render_localises_the_word_count_type(): void {
		Functions\when( 'wp_get_word_count_type' )->justReturn( 'characters_excluding_spaces' );
		$this->connected_site( 'free' );

		$this->assertSame( 'characters_excluding_spaces', $this->localised['wordCountType'] );
	}

	/**
	 * Chat localises the SEO and Images screen URLs for its next-step links.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_render_localises_flow_urls(): void {
		$this->connected_site( 'free' );
		$this->assertSame(
			[
				'seo'    => 'https://example.test/wp-admin/admin.php?page=plume-seo',
				'images' => 'https://example.test/wp-admin/admin.php?page=plume-images',
			],
			$this->localised['flowUrls']
		);
	}

	/**
	 * Run render() with a set of stored options and return the localised data.
	 *
	 * @param array<string, mixed> $options Option name => stored value.
	 * @return array<string, mixed>
	 */
	private function data_for( array $options = [] ): array {
		// The Worker has reported 85 credits used this month.
		$options += [
			'plume_site_used' => [
				'month' => gmdate( 'Y-m' ),
				'used'  => 85,
			],
		];
		Functions\when( 'get_option' )->alias(
			static fn( string $name, $default = false ) => array_key_exists( $name, $options ) ? $options[ $name ] : $default
		);

		ob_start();
		ChatPage::render();
		ob_end_clean();

		return $this->localised;
	}

	/**
	 * The draft beside the chat offers Publish only while publishing is allowed here.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_publishing_is_offered_only_while_the_site_allows_it(): void {
		$this->assertTrue( $this->data_for()['draftPublish'] );

		$off = $this->data_for( [ ToolPermissions::OPTION => [ ToolPermissions::PUBLISH_POST => ToolPermissions::MODE_NEVER ] ] );

		$this->assertFalse( $off['draftPublish'] );
	}

	/**
	 * The badge on the chat home shows what is left, and only when chat spends Plume credits.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_credits_left_are_sent_only_when_chat_spends_them(): void {
		$chosen = [ 'plume_connection' => 'managed' ];

		$data = $this->data_for( $chosen );
		// 85 used this month, as data_for() stores it.
		$this->assertSame(
			[
				'left'  => 15,
				'limit' => 100,
			],
			$data['credits']
		);

		// No badge behind the card.
		$this->assertNull( $this->data_for()['credits'] );

		// An own key as the default provider spends no credits.
		putenv( 'CLAUDE_API_KEY=sk-test' );
		$this->assertNull( $this->data_for( $chosen )['credits'] );
	}

	/**
	 * @since NEXT_VERSION
	 */
	public function test_the_connected_route_shows_no_credits_or_service_notices(): void {
		$data = $this->data_for(
			[
				'plume_connection'            => 'connected',
				'plume_site_token'            => 'token',
				'plume_reg_permanent_failure' => [
					'reason'  => 'network_error',
					'message' => 'Your site cannot be reached.',
				],
			]
		);

		$this->assertSame( 'connected', $data['connection']['route'] );
		$this->assertTrue( $data['connection']['usesConnected'] );
		$this->assertFalse( $data['connection']['usesPlume'] );
		$this->assertSame( '', $data['connection']['problem'] );
		$this->assertFalse( $data['connection']['showCard'] );
		// The unit suite has no AI Client, as WordPress 6.9 has none.
		$this->assertFalse( $data['connection']['providerReady'] );
		$this->assertSame( '', $data['connection']['connectorsUrl'] );
		$this->assertFalse( $data['connection']['isPro'] );
		$this->assertNull( $data['credits'] );
		$this->assertSame( '', $data['chatModel'] );
	}

	/**
	 * @since NEXT_VERSION
	 */
	public function test_with_only_openai_connected_the_second_choice_is_not_offered(): void {
		\Patchwork\redefine( 'Plume\Providers\ProviderFactory::ai_client_present', fn() => true );
		\Patchwork\redefine( 'Plume\Providers\WordPressAi\Connectors::registered', fn() => true );
		\Patchwork\redefine(
			'Plume\Providers\WordPressAi\Connectors::connectors',
			fn() => [
				'openai' => [
					'type'           => 'ai_provider',
					'authentication' => [ 'method' => 'none' ],
				],
			]
		);

		$data = $this->data_for( [ 'plume_connection' => 'managed' ] );

		$this->assertFalse( $data['connection']['providerReady'] );
	}

	/**
	 * @since NEXT_VERSION
	 */
	public function test_the_region_message_is_sent_only_when_flagged(): void {
		$data = $this->data_for( [ 'plume_connection' => 'managed' ] );

		$this->assertFalse( $data['connection']['regionBlocked'] );
		$this->assertSame( '', $data['connection']['regionMessage'] );
	}

	/**
	 * @since NEXT_VERSION
	 */
	public function test_nothing_chosen_shows_the_card(): void {
		$data = $this->data_for();

		$this->assertTrue( $data['connection']['showCard'] );
		$this->assertTrue( $data['connection']['canChoose'] );
		$this->assertTrue( $data['connection']['usesPlume'] );
		$this->assertFalse( $data['connection']['hasOwnKey'] );
		$this->assertSame( '', $data['connection']['route'] );
		$this->assertSame( 100, $data['connection']['freeCredits'] );
		$this->assertSame( '', $data['connection']['problem'] );
		$this->assertSame( 'claude', $data['defaultProvider'] );
	}

	/**
	 * @since NEXT_VERSION
	 */
	public function test_an_own_key_as_default_needs_no_card_until_an_administrator_asks(): void {
		putenv( 'CLAUDE_API_KEY=sk-test' );
		$this->assertFalse( $this->data_for()['connection']['showCard'] );

		$_GET['connect'] = '1';
		$this->assertTrue( $this->data_for()['connection']['showCard'] );
	}

	/**
	 * @since NEXT_VERSION
	 */
	public function test_connect_argument_does_nothing_for_a_non_administrator(): void {
		putenv( 'CLAUDE_API_KEY=sk-test' );
		$_GET['connect'] = '1';
		Functions\when( 'current_user_can' )->alias( static fn( string $cap ): bool => 'manage_options' !== $cap );

		$data = $this->data_for();

		$this->assertFalse( $data['connection']['showCard'] );
		$this->assertFalse( $data['connection']['canChoose'] );
		$this->assertSame( '', $data['links']['usage'] );
	}

	/**
	 * @since NEXT_VERSION
	 */
	public function test_connect_argument_does_nothing_once_managed(): void {
		$_GET['connect'] = '1';

		$this->assertFalse( $this->data_for( [ 'plume_connection' => 'managed' ] )['connection']['showCard'] );
	}

	/**
	 * A key for another provider only: chat would use Plume credits, so the card asks.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_a_key_for_another_provider_still_shows_the_card(): void {
		putenv( 'OPENAI_API_KEY=sk-test' );

		$data = $this->data_for();
		$this->assertTrue( $data['connection']['showCard'] );
		$this->assertTrue( $data['connection']['usesPlume'] );
		$this->assertTrue( $data['connection']['hasOwnKey'] );

		$this->assertFalse( $this->data_for( [ 'plume_connection' => 'managed' ] )['connection']['showCard'] );

		$data = $this->data_for( [ 'plume_default_provider' => 'openai' ] );
		$this->assertFalse( $data['connection']['usesPlume'] );
		$this->assertFalse( $data['connection']['showCard'] );
		$this->assertSame( 'openai', $data['defaultProvider'] );
	}

	/**
	 * @since NEXT_VERSION
	 */
	public function test_a_stored_permanent_failure_is_the_problem_until_registered(): void {
		$options = [
			'plume_connection'            => 'managed',
			'plume_reg_permanent_failure' => [
				'reason'  => 'private_host',
				'message' => 'Your site cannot be reached.',
			],
		];
		$this->assertSame( 'Your site cannot be reached.', $this->data_for( $options )['connection']['problem'] );

		$options['plume_site_token'] = 'token';
		$options['plume_worker_config'] = WorkerAnswers::remembered();
		$this->assertSame( '', $this->data_for( $options )['connection']['problem'] );
	}

	/**
	 * The card is shown before consent, so its number comes from what is already known. setUp()
	 * forbids every request.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_the_cards_free_credits_are_the_known_figure(): void {
		$this->assertSame( 100, $this->data_for()['connection']['freeCredits'] );

		$options = [ 'plume_worker_config' => WorkerAnswers::remembered( 'free', [], [ 'credit_limit' => 70 ] ) ];
		$this->assertSame( 70, $this->data_for( $options )['connection']['freeCredits'] );
	}

	/**
	 * @since NEXT_VERSION
	 */
	public function test_links_cover_the_screens_the_person_can_open(): void {
		$links = $this->data_for( [ 'plume_connection' => 'managed' ] )['links'];

		$this->assertSame( 'https://example.test/wp-admin/admin.php?page=plume-settings&tab=usage', $links['usage'] );
		// Anything more comes from an add-on.
		$this->assertSame( [], $links['extra'] );
		$this->assertNull( $links['notice'] );
	}

	/**
	 * @since NEXT_VERSION
	 */
	public function test_chat_switched_off_is_localised(): void {
		$this->assertTrue( $this->data_for()['chatEnabled'] );
		$this->assertFalse( $this->data_for( [ 'plume_modules' => [ 'chat' => false ] ] )['chatEnabled'] );
	}

	/**
	 * @since NEXT_VERSION
	 */
	public function test_voice_describes_what_the_owner_saved(): void {
		$this->assertSame(
			[
				'saved'    => false,
				'language' => '',
				'locale'   => 'en_GB',
			],
			$this->data_for()['voice']
		);

		$voice = $this->data_for( [ 'plume_site_voice' => [ 'language' => 'Swedish' ] ] )['voice'];
		$this->assertTrue( $voice['saved'] );
		$this->assertSame( 'Swedish', $voice['language'] );
	}

	/**
	 * @since NEXT_VERSION
	 */
	public function test_the_screen_loads_the_component_styles(): void {
		$this->data_for();

		$this->assertSame( [ 'wp-components' ], $this->style_deps );
	}

	/**
	 * @since NEXT_VERSION
	 */
	public function test_a_saved_chat_model_is_sent_only_while_it_is_offered(): void {
		$options = [
			'plume_connection' => 'managed',
			'plume_chat_model' => 'claude-haiku-4-5-20251001',
		];
		putenv( 'CLAUDE_API_KEY=sk-test' );

		$data = $this->data_for( $options );
		$this->assertSame( 'claude-haiku-4-5-20251001', $data['chatModel'] );

		$options['plume_chat_model'] = 'a-model-that-went-away';
		$data                        = $this->data_for( $options );
		$this->assertSame( '', $data['chatModel'] );
	}

	/**
	 * @since NEXT_VERSION
	 */
	public function test_a_connected_account_sends_the_saved_model_only_while_it_is_offered(): void {
		$options = [
			'plume_connection' => 'connected',
			'plume_chat_model' => 'claude-haiku-5-5',
		];
		$this->assertSame( 'claude-haiku-5-5', $this->data_for( $options )['chatModel'] );

		$options['plume_chat_model'] = 'claude-haiku-4-5-20251001';
		$this->assertSame( '', $this->data_for( $options )['chatModel'] );
	}

	/**
	 * The starter rows need to know whether a draft is allowed, and the price line what it costs.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_render_localises_what_the_write_a_post_starter_needs(): void {
		$data = $this->data_for();

		// No post type is allowed in this set-up, so no draft is offered.
		$this->assertFalse( $data['canDraftPosts'] );
		$this->assertSame( WorkerAnswers::contract()['prices']['generator'], $data['draftCredits'] );

		\Patchwork\redefine( 'Plume\Content\PostDrafting::is_allowed', fn() => true );
		$this->assertTrue( $this->data_for()['canDraftPosts'] );
	}

	/**
	 * @since NEXT_VERSION
	 */
	public function test_no_price_is_sent_for_a_draft_on_the_connected_route(): void {
		$this->assertSame( 0, $this->data_for( [ 'plume_connection' => 'connected' ] )['draftCredits'] );
	}
}
