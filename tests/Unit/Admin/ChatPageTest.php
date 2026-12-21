<?php
/**
 * Unit tests for ChatPage: the model label and the data localised for the chat screen.
 *
 * @package Plume\Tests\Unit\Admin
 */

declare( strict_types=1 );

namespace Plume\Tests\Unit\Admin;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use Plume\Admin\ChatPage;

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
 * The label must describe the model a request with no explicit model really uses:
 * the managed default for the tier when there is no API key, the provider's own
 * default when the site calls the provider directly.
 *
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
				'current_user_can'   => true,
			]
		);
		Functions\when( 'sanitize_text_field' )->alias( static fn( $value ) => $value );
		Functions\when( 'wp_enqueue_style' )->alias(
			function ( string $handle, string $src = '', array $deps = [] ): void {
				$this->style_deps = $deps;
			}
		);
		// Nothing on this screen may reach a remote service while it is being printed.
		Functions\expect( 'wp_remote_get' )->never();
		Functions\expect( 'wp_remote_post' )->never();
		Functions\expect( 'wp_remote_request' )->never();
		Functions\when( 'get_locale' )->justReturn( 'en_GB' );
		Functions\when( 'wp_get_environment_type' )->justReturn( 'production' );
		Functions\when( 'sanitize_textarea_field' )->returnArg();
		Functions\when( '__' )->returnArg();
		// ManagedDefaults::model_id() checks its live-defaults transient first; a miss plus
		// no site token (get_option returns '') means constants are used and nothing is fetched.
		Functions\when( 'get_transient' )->justReturn( false );
		// CreditStatus::for_user() reads this month's counter and caches the credit limit.
		Functions\when( 'get_current_user_id' )->justReturn( 1 );
		Functions\when( 'get_user_meta' )->alias( static fn( int $user, string $key = '' ) => 'plume_voice' === $key ? '' : '85' );
		Functions\when( 'set_transient' )->justReturn( true );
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
	 * Run render() with the given options and return the localised label.
	 *
	 * @param string $tier     Stored site tier.
	 * @param string $provider Stored default provider slug.
	 * @return string
	 */
	private function label_for( string $tier, string $provider = 'claude' ): string {
		Functions\when( 'get_option' )->alias(
			static function ( string $name, $default = false ) use ( $tier, $provider ) {
				return match ( $name ) {
					'plume_site_tier'        => $tier,
					'plume_default_provider' => $provider,
					'plume_connection'       => 'managed',
					default                  => $default,
				};
			}
		);

		ob_start();
		ChatPage::render();
		ob_end_clean();

		return $this->localised['defaultModelLabel'];
	}

	/**
	 * @since NEXT_VERSION
	 */
	public function test_free_without_key_shows_sonnet(): void {
		$this->assertSame( 'Claude Sonnet 5.5', $this->label_for( 'free' ) );
	}

	/**
	 * @since NEXT_VERSION
	 */
	public function test_pro_managed_without_key_shows_sonnet(): void {
		$this->assertSame( 'Claude Sonnet 5.5', $this->label_for( 'pro_managed' ) );
	}

	/**
	 * @since NEXT_VERSION
	 */
	public function test_pro_byok_without_key_shows_sonnet(): void {
		$this->assertSame( 'Claude Sonnet 4.6', $this->label_for( 'pro_byok' ) );
	}

	/**
	 * @since NEXT_VERSION
	 */
	public function test_unknown_tier_is_treated_as_free(): void {
		$this->assertSame( 'Claude Sonnet 5.5', $this->label_for( 'bogus' ) );
	}

	/**
	 * @since NEXT_VERSION
	 */
	public function test_own_key_shows_provider_default_on_any_tier(): void {
		putenv( 'CLAUDE_API_KEY=sk-test' );
		$this->assertSame( 'Claude Sonnet 4.6', $this->label_for( 'free' ) );
	}

	/**
	 * Ollama has no proxy path, so it always shows its own default.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_ollama_shows_provider_default(): void {
		Functions\when( 'get_option' )->alias(
			static fn( string $name, $default = false ) => match ( $name ) {
				'plume_default_provider' => 'ollama',
				'plume_ollama_model'     => 'llama3.2',
				'plume_connection'       => 'managed',
				default                  => $default,
			}
		);

		ob_start();
		ChatPage::render();
		ob_end_clean();

		$this->assertSame( 'Llama3.2', $this->localised['defaultModelLabel'] );
	}

	/**
	 * @since NEXT_VERSION
	 */
	public function test_unknown_managed_model_id_is_never_shown_raw(): void {
		Functions\when( 'get_transient' )->justReturn(
			[
				'enabled_providers' => [ 'claude' ],
				'models'            => [],
				'default_models'    => [ 'claude' => 'claude-sonnet-4-5' ],
			]
		);
		$this->assertSame( 'Claude Sonnet 4.5', $this->label_for( 'free' ) );
	}

	/**
	 * @since NEXT_VERSION
	 */
	public function test_generic_fallback_is_translated(): void {
		Functions\when( '__' )->alias( static fn( string $text ): string => 'translated:' . $text );
		$this->assertSame( 'translated:AI', $this->label_for( 'free', 'not-a-provider' ) );
	}

	/**
	 * @since NEXT_VERSION
	 */
	public function test_factory_failure_falls_back_to_generic_label(): void {
		$this->assertSame( 'AI', $this->label_for( 'free', 'not-a-provider' ) );
	}

	// TEMPORARY(#1020): a stored default of a disabled managed provider resolves to Claude.
	// On removal: delete this test with the ChatPage $default_slug substitution.
	/**
	 * @since NEXT_VERSION
	 */
	public function test_temporary_1020_stored_openai_on_a_keyless_free_site_shows_claude(): void {
		$this->assertSame( 'Claude Sonnet 5.5', $this->label_for( 'free', 'openai' ) );
		$this->assertSame( 'claude', $this->localised['defaultProvider'] );
	}

	/**
	 * Mixed site (own Claude key, stored default openai): nothing is substituted, so the
	 * label shows the managed OpenAI default. Accepted as cosmetic (send_message() answers
	 * with provider_key_missing instead); pinned so a change is deliberate.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_mixed_site_keeps_the_stored_provider_and_its_managed_label(): void {
		putenv( 'CLAUDE_API_KEY=sk-test' );
		$this->assertSame( 'GPT-6 Luna', $this->label_for( 'free', 'openai' ) );
		$this->assertSame( 'openai', $this->localised['defaultProvider'] );
	}

	/**
	 * The Chat screen's script must load the plugin's JSON translations.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_render_loads_script_translations(): void {
		$this->label_for( 'free' );
		$this->assertContains( [ 'plume-admin', 'plume', PLUME_DIR . 'languages' ], $this->translations );
	}

	/**
	 * The Chat screen localises the low-credits status for the hint above the composer.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_render_localises_the_credit_status(): void {
		$this->label_for( 'free' );

		$this->assertSame( [ 'percent_used', 'is_low', 'reset_at' ], array_keys( $this->localised['creditStatus'] ) );
		$this->assertTrue( $this->localised['creditStatus']['is_low'] );
	}

	/**
	 * @since NEXT_VERSION
	 */
	public function test_render_localises_no_credit_status_without_a_limit(): void {
		$this->label_for( 'pro_byok' );

		$this->assertArrayHasKey( 'creditStatus', $this->localised );
		$this->assertNull( $this->localised['creditStatus'] );
	}

	/**
	 * Chat localises the SEO and Images screen URLs for its next-step links.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_render_localises_flow_urls(): void {
		$this->label_for( 'free' );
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
		Functions\when( 'get_option' )->alias(
			static fn( string $name, $default = false ) => array_key_exists( $name, $options ) ? $options[ $name ] : $default
		);

		ob_start();
		ChatPage::render();
		ob_end_clean();

		return $this->localised;
	}

	/**
	 * The badge on the chat home shows what is left, and only when chat spends Plume credits.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_credits_left_are_sent_only_when_chat_spends_them(): void {
		$chosen = [ 'plume_connection' => 'managed' ];

		$data = $this->data_for( $chosen );
		// 85 used this month, as stubbed above.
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
		// The label would ask the catalogue, so it is left out until a choice exists.
		$this->assertSame( '', $data['defaultModelLabel'] );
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
		$this->assertSame( '', $this->data_for( $options )['connection']['problem'] );
	}

	/**
	 * @since NEXT_VERSION
	 */
	public function test_links_cover_the_screens_the_person_can_open(): void {
		$links = $this->data_for( [ 'plume_connection' => 'managed' ] )['links'];

		$this->assertSame( 'https://example.test/wp-admin/admin.php?page=plume-generator', $links['generator'] );
		$this->assertSame( 'https://example.test/wp-admin/admin.php?page=plume-calendar', $links['calendar'] );
		$this->assertSame( 'https://example.test/wp-admin/admin.php?page=plume-usage', $links['usage'] );
		// Nothing has produced a run yet, so there is no Activity screen.
		$this->assertSame( '', $links['activity'] );
		$this->assertSame( 0, $links['waiting'] );
	}

	/**
	 * @since NEXT_VERSION
	 */
	public function test_a_module_that_is_off_has_no_link(): void {
		$links = $this->data_for( [ 'plume_modules' => [ 'generator' => false ] ] )['links'];

		$this->assertSame( '', $links['generator'] );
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
		$this->assertSame( 'Claude Haiku 4.5', $data['defaultModelLabel'] );

		$options['plume_chat_model'] = 'a-model-that-went-away';
		$data                        = $this->data_for( $options );
		$this->assertSame( '', $data['chatModel'] );
		$this->assertSame( 'Claude Sonnet 4.6', $data['defaultModelLabel'] );
	}
}
