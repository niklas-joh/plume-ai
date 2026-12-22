<?php
declare( strict_types=1 );

namespace Plume\Tests\Unit\Admin;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Mockery;
use PHPUnit\Framework\TestCase;
use Plume\Admin\AdminMenu;
use Plume\Admin\CalendarPage;
use Plume\Admin\UsagePage;

class AdminMenuTest extends TestCase {

	/**
	 * The $wpdb global before a test replaced it, so it can be put back.
	 *
	 * @var mixed
	 */
	private mixed $original_wpdb = null;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		$this->original_wpdb = $GLOBALS['wpdb'] ?? null;
		Functions\when( '__' )->returnArg();
		// The menu asks whether the person manages the site before it lists Activity. Tests that care say otherwise.
		Functions\when( 'current_user_can' )->justReturn( false );
	}

	protected function tearDown(): void {
		if ( null === $this->original_wpdb ) {
			unset( $GLOBALS['wpdb'] );
		} else {
			$GLOBALS['wpdb'] = $this->original_wpdb;
		}
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Stand in for the database so the Activity badge can count waiting changes.
	 *
	 * @param int $waiting What the count query answers.
	 * @return void
	 */
	private function stub_waiting_count( int $waiting ): void {
		$wpdb         = Mockery::mock( 'stdClass' );
		$wpdb->prefix = 'wp_';
		$wpdb->shouldReceive( 'prepare' )->andReturnUsing( static fn( string $sql, ...$args ): string => $sql . ' [' . implode( ',', $args ) . ']' );
		$wpdb->shouldReceive( 'get_var' )->andReturn( (string) $waiting );
		Functions\when( 'update_option' )->justReturn( true ); // The count is cached once read.
		$GLOBALS['wpdb'] = $wpdb;
	}

	/**
	 * Run register() as a user with the engine in use, and record the Chat entry and the top-level title.
	 *
	 * @param int           $waiting Changes waiting for the user.
	 * @param callable|null $format  Stands in for number_format_i18n(), or null for a thousands separator.
	 * @return array{menu_title: string, page_title: string, top_title: string}
	 */
	private function register_with_waiting( int $waiting, ?callable $format = null ): array {
		$seen = [
			'menu_title' => '',
			'page_title' => '',
			'top_title'  => '',
		];
		Functions\when( 'get_current_user_id' )->justReturn( 1 );
		Functions\when( 'user_can' )->alias( static fn( $user, string $cap ): bool => 'edit_posts' === $cap );
		Functions\when( 'get_option' )->alias( fn( $key, $default = false ) => 'plume_inbox_used' === $key ? '1' : $default );
		Functions\when( 'get_user_meta' )->justReturn( '' );
		Functions\when( 'esc_html__' )->returnArg();
		Functions\when( 'esc_html' )->alias( static fn( string $text ): string => htmlspecialchars( $text, ENT_QUOTES ) );
		Functions\when( '_n' )->alias( static fn( $single, $plural, $number ) => 1 === $number ? $single : $plural );
		Functions\when( 'number_format_i18n' )->alias( $format ?? static fn( $number ): string => number_format( (float) $number ) );
		$this->stub_waiting_count( $waiting );
		Functions\when( 'add_menu_page' )->alias(
			function ( $page_title, $menu_title ) use ( &$seen ): void {
				$seen['top_title'] = $menu_title;
			}
		);
		Functions\when( 'add_submenu_page' )->alias(
			function ( $parent_slug, $page_title, $menu_title, $capability, $menu_slug ) use ( &$seen ): void {
				if ( 'plume' === $menu_slug ) {
					$seen['menu_title'] = $menu_title;
					$seen['page_title'] = $page_title;
				}
			}
		);

		AdminMenu::register();

		return $seen;
	}

	// ── Tier stub helpers ─────────────────────────────────────────────────────

	/**
	 * Stub TierManager-related WP functions so get_user_tier() returns 'free'.
	 */
	private function stub_free_tier(): void {
		Functions\when( 'get_current_user_id' )->justReturn( 1 );
		// Returning the default makes plume_site_tier resolve to 'free'.
		Functions\when( 'get_option' )->alias( fn( $key, $default = false ) => $default );
		Functions\when( 'get_user_meta' )->justReturn( '' );
	}

	/**
	 * Stub TierManager-related WP functions so get_user_tier() returns 'pro_managed'.
	 *
	 * No HMAC secret stored → is_site_tier_verified() returns true for unregistered sites,
	 * so the paid site-option value is honoured without a signature check.
	 */
	private function stub_pro_managed_tier(): void {
		Functions\when( 'get_current_user_id' )->justReturn( 1 );
		Functions\when( 'get_option' )->alias(
			function ( string $key, $default = false ) {
				if ( 'plume_site_tier' === $key ) {
					return 'pro_managed';
				}
				return $default; // plume_tier_sync_secret resolves to '' → unregistered path.
			}
		);
		Functions\when( 'get_user_meta' )->justReturn( '' );
	}

	/**
	 * Stub TierManager-related WP functions so get_user_tier() returns 'pro_byok'.
	 */
	private function stub_pro_byok_tier(): void {
		Functions\when( 'get_current_user_id' )->justReturn( 1 );
		Functions\when( 'get_option' )->alias(
			function ( string $key, $default = false ) {
				if ( 'plume_site_tier' === $key ) {
					return 'pro_byok';
				}
				return $default;
			}
		);
		Functions\when( 'get_user_meta' )->justReturn( '' );
	}

	// ── register() — top-level menu ───────────────────────────────────────────

	public function test_register_calls_add_menu_page_with_edit_posts_capability_and_plume_slug(): void {
		$captured_capability = null;
		$captured_slug       = null;

		$this->stub_free_tier();
		Functions\when( 'add_menu_page' )->alias(
			function ( $page_title, $menu_title, $capability, $menu_slug ) use ( &$captured_capability, &$captured_slug ): void {
				$captured_capability = $capability;
				$captured_slug       = $menu_slug;
			}
		);
		Functions\when( 'add_submenu_page' )->justReturn( '' );

		AdminMenu::register();

		$this->assertSame( 'edit_posts', $captured_capability );
		$this->assertSame( 'plume', $captured_slug );
	}

	public function test_register_uses_base64_svg_data_uri_as_menu_icon(): void {
		$captured_icon = null;

		$this->stub_free_tier();
		Functions\when( 'add_menu_page' )->alias(
			function ( $page_title, $menu_title, $capability, $menu_slug, $callback, $icon_url ) use ( &$captured_icon ): void {
				$captured_icon = $icon_url;
			}
		);
		Functions\when( 'add_submenu_page' )->justReturn( '' );

		AdminMenu::register();

		$this->assertStringStartsWith( 'data:image/svg+xml;base64,', $captured_icon );
	}

	// ── register() — Settings submenu ─────────────────────────────────────────

	public function test_register_adds_settings_submenu_with_manage_options_capability(): void {
		$settings_capability = null;

		$this->stub_free_tier();
		Functions\when( 'add_menu_page' )->justReturn( '' );
		Functions\when( 'add_submenu_page' )->alias(
			function ( $parent_slug, $page_title, $menu_title, $capability, $menu_slug ) use ( &$settings_capability ): void {
				if ( 'plume-settings' === $menu_slug ) {
					$settings_capability = $capability;
				}
			}
		);

		AdminMenu::register();

		$this->assertSame( 'manage_options', $settings_capability );
	}

	// ── register() — Calendar submenu ─────────────────────────────────────────

	/**
	 * The Calendar screen is open to everyone who can edit posts.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_register_adds_calendar_submenu_with_edit_posts_capability(): void {
		$calendar = null;

		$this->stub_free_tier();
		Functions\when( 'add_menu_page' )->justReturn( '' );
		Functions\when( 'add_submenu_page' )->alias(
			function ( $parent_slug, $page_title, $menu_title, $capability, $menu_slug, $callback = null ) use ( &$calendar ): void {
				if ( 'plume-calendar' === $menu_slug ) {
					$calendar = [ $parent_slug, $capability, $callback ];
				}
			}
		);

		AdminMenu::register();

		$this->assertSame( [ 'plume', 'edit_posts', [ CalendarPage::class, 'render' ] ], $calendar );
	}

	// ── register() — Activity submenu ─────────────────────────────────────────

	/**
	 * The Activity screen (the review inbox) is not listed while nothing can produce proposals.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_register_leaves_out_activity_until_the_engine_has_been_used(): void {
		$slugs = [];
		$this->stub_free_tier();
		Functions\when( 'current_user_can' )->justReturn( false );
		Functions\when( 'add_menu_page' )->justReturn( '' );
		Functions\when( 'add_submenu_page' )->alias(
			function ( $parent_slug, $page_title, $menu_title, $capability, $menu_slug ) use ( &$slugs ): void {
				$slugs[] = $menu_slug;
			}
		);

		AdminMenu::register();

		$this->assertNotContains( 'plume-activity', $slugs );
	}

	/**
	 * A skill that can run, before any run exists, is listed for an administrator, who can switch it on, and for nobody else.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_register_lists_activity_for_an_administrator_when_a_skill_can_run_but_not_for_an_editor(): void {
		$handler = Mockery::mock( \Plume\Runs\StepHandler::class );
		Functions\when( 'apply_filters' )->alias( static fn( string $hook, $value ) => 'plume_background_run_handlers' === $hook ? [ 'a-skill' => $handler ] : $value );
		$this->stub_free_tier();
		$this->stub_waiting_count( 0 );
		Functions\when( 'esc_html__' )->returnArg();
		Functions\when( 'add_menu_page' )->justReturn( '' );

		foreach ( [ true, false ] as $is_admin ) {
			$slugs = [];
			Functions\when( 'current_user_can' )->alias( static fn( string $cap ): bool => 'manage_options' === $cap && $is_admin );
			Functions\when( 'user_can' )->alias( static fn( $user, string $cap ): bool => 'edit_posts' === $cap );
			Functions\when( 'add_submenu_page' )->alias(
				function ( $parent_slug, $page_title, $menu_title, $capability, $menu_slug ) use ( &$slugs ): void {
					$slugs[] = $menu_slug;
				}
			);

			AdminMenu::register();

			$this->assertSame( $is_admin, in_array( 'plume-activity', $slugs, true ) );
		}
	}

	/**
	 * Once a run has been stored the entry is listed for everyone who can edit posts.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_register_lists_activity_once_the_engine_has_been_used(): void {
		$activity = null;
		Functions\when( 'get_current_user_id' )->justReturn( 1 );
		Functions\when( 'user_can' )->alias( static fn( $user, string $cap ): bool => 'edit_posts' === $cap );
		Functions\when( 'get_option' )->alias( fn( $key, $default = false ) => 'plume_inbox_used' === $key ? '1' : $default );
		Functions\when( 'get_user_meta' )->justReturn( '' );
		Functions\when( 'esc_html__' )->returnArg();
		$this->stub_waiting_count( 0 );
		Functions\when( 'add_menu_page' )->justReturn( '' );
		Functions\when( 'add_submenu_page' )->alias(
			function ( $parent_slug, $page_title, $menu_title, $capability, $menu_slug, $callback = null ) use ( &$activity ): void {
				if ( 'plume-activity' === $menu_slug ) {
					$activity = [ $parent_slug, $capability, $callback ];
				}
			}
		);

		AdminMenu::register();

		$this->assertSame( [ 'plume', 'edit_posts', [ \Plume\Admin\ActivityPage::class, 'render' ] ], $activity );
	}

	/**
	 * With nothing waiting the entry is a plain "Chat" and the page title matches it.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_the_activity_badge_is_absent_when_nothing_is_waiting(): void {
		$seen = $this->register_with_waiting( 0 );

		$this->assertSame( 'Chat', $seen['menu_title'] );
		$this->assertSame( 'Chat', $seen['page_title'] );
	}

	/**
	 * One waiting change gives the core "update-plugins" bubble with a screen reader sentence.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_the_activity_badge_shows_the_count_with_a_screen_reader_sentence(): void {
		$seen = $this->register_with_waiting( 1 );

		$this->assertSame(
			'Chat <span class="update-plugins count-1"><span class="plugin-count" aria-hidden="true">1</span><span class="screen-reader-text">1 change waiting for your review</span></span>',
			$seen['menu_title']
		);
	}

	/**
	 * A large count is formatted for the locale in the visible and the spoken text, and plural.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_the_activity_badge_formats_a_large_count_and_keeps_the_class_numeric(): void {
		$seen = $this->register_with_waiting( 1234 );

		$this->assertStringContainsString( 'count-1234"', $seen['menu_title'] );
		$this->assertStringContainsString( '<span class="plugin-count" aria-hidden="true">1,234</span>', $seen['menu_title'] );
		$this->assertStringContainsString( '1,234 changes waiting for your review', $seen['menu_title'] );
	}

	/**
	 * The badge is only on the Chat entry. The page title (the browser tab) and the top-level
	 * "Plume AI" title stay plain.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_the_badge_is_only_in_the_activity_menu_title(): void {
		$seen = $this->register_with_waiting( 5 );

		$this->assertStringContainsString( 'update-plugins', $seen['menu_title'] );
		$this->assertSame( 'Chat', $seen['page_title'] );
		$this->assertSame( 'Plume AI', $seen['top_title'] );
	}

	/**
	 * WordPress prints a menu title as it is, so what the count function returns is escaped.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_the_activity_badge_escapes_what_it_prints(): void {
		$seen = $this->register_with_waiting( 2, static fn( $number ): string => '<b>' . $number . '</b>' );

		$this->assertStringNotContainsString( '<b>', $seen['menu_title'] );
		$this->assertStringContainsString( '&lt;b&gt;2&lt;/b&gt;', $seen['menu_title'] );
	}

	/**
	 * While the entry is not listed nothing is counted, so a site that never runs a skill pays nothing.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_nothing_is_counted_while_activity_is_not_listed(): void {
		$wpdb         = Mockery::mock( 'stdClass' );
		$wpdb->prefix = 'wp_';
		$wpdb->shouldNotReceive( 'get_var' );
		$GLOBALS['wpdb'] = $wpdb;
		$this->stub_free_tier();
		Functions\when( 'add_menu_page' )->justReturn( '' );
		Functions\when( 'add_submenu_page' )->justReturn( '' );

		AdminMenu::register();

		$this->addToAssertionCount( 1 );
	}

	/**
	 * A user who cannot edit posts never sees the entry, so the count query is not run for them.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_nothing_is_counted_for_a_user_who_cannot_edit_posts(): void {
		$wpdb         = Mockery::mock( 'stdClass' );
		$wpdb->prefix = 'wp_';
		$wpdb->shouldNotReceive( 'get_var' );
		$GLOBALS['wpdb'] = $wpdb;
		Functions\when( 'get_current_user_id' )->justReturn( 1 );
		Functions\when( 'user_can' )->justReturn( false );
		Functions\when( 'get_option' )->alias( fn( $key, $default = false ) => 'plume_inbox_used' === $key ? '1' : $default );
		Functions\when( 'get_user_meta' )->justReturn( '' );
		Functions\when( 'esc_html__' )->returnArg();
		Functions\when( 'add_menu_page' )->justReturn( '' );
		Functions\when( 'add_submenu_page' )->justReturn( '' );

		AdminMenu::register();

		$this->addToAssertionCount( 1 );
	}

	// ── register() — Usage submenu ────────────────────────────────────────────

	/**
	 * The Usage screen is registered under the Plume menu with manage_options,
	 * matching its REST endpoint, so the dashboard link to it can be opened.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_register_adds_usage_submenu_with_manage_options_capability(): void {
		$usage = null;

		$this->stub_free_tier();
		Functions\when( 'add_menu_page' )->justReturn( '' );
		Functions\when( 'add_submenu_page' )->alias(
			function ( $parent_slug, $page_title, $menu_title, $capability, $menu_slug, $callback = null ) use ( &$usage ): void {
				if ( 'plume-usage' === $menu_slug ) {
					$usage = [ $parent_slug, $capability, $callback ];
				}
			}
		);

		AdminMenu::register();

		$this->assertSame( [ 'plume', 'manage_options', [ UsagePage::class, 'render' ] ], $usage );
	}

	/**
	 * Plan and usage is where a site is connected and a licence linked, so it stays
	 * while the Usage module is off.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_register_keeps_plan_and_usage_when_the_usage_module_is_disabled(): void {
		$slugs = $this->submenu_slugs_with_modules( [ 'usage' => false ] );

		$this->assertContains( 'plume-usage', $slugs );
	}

	/**
	 * The old Upgrade address is registered on every plan, so it redirects on a paid site too.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_register_keeps_the_old_upgrade_address_on_every_plan(): void {
		foreach ( [ 'stub_free_tier', 'stub_pro_managed_tier', 'stub_pro_byok_tier' ] as $tier ) {
			$capability = null;
			$this->$tier();
			Functions\when( 'add_menu_page' )->justReturn( '' );
			Functions\when( 'add_submenu_page' )->alias(
				function ( $parent_slug, $page_title, $menu_title, $cap, $menu_slug ) use ( &$capability ): void {
					if ( 'plume-upgrade' === $menu_slug ) {
						$capability = $cap;
					}
				}
			);

			AdminMenu::register();

			$this->assertSame( 'manage_options', $capability, $tier );
		}
	}

	// ── The visible menu ──────────────────────────────────────────────────────

	/**
	 * Register the menu and apply both hiding steps to a stand-in for $submenu.
	 *
	 * @return array{menu: array<string, string>, removed_early: string[]} Slug => capability of what is left.
	 */
	private function visible_menu(): array {
		$menu = [];
		$this->stub_free_tier();
		Functions\when( 'get_option' )->alias( fn( $key, $default = false ) => 'plume_inbox_used' === $key ? '1' : $default );
		Functions\when( 'user_can' )->justReturn( false );
		Functions\when( 'add_menu_page' )->justReturn( '' );
		Functions\when( 'add_submenu_page' )->alias(
			function ( $parent_slug, $page_title, $menu_title, $capability, $menu_slug ) use ( &$menu ): string {
				$menu[ $menu_slug ] = $capability;
				return 'plume-ai_page_' . $menu_slug;
			}
		);
		Functions\when( 'remove_submenu_page' )->alias(
			function ( $parent_slug, $menu_slug ) use ( &$menu ): void {
				unset( $menu[ $menu_slug ] );
			}
		);

		AdminMenu::register();
		$registered = array_keys( $menu );
		AdminMenu::hide_redirects();
		$removed_early = array_values( array_diff( $registered, array_keys( $menu ) ) );
		AdminMenu::hide_entries( 'x' );

		return [
			'menu'          => $menu,
			'registered'    => $registered,
			'removed_early' => $removed_early,
		];
	}

	public function test_an_administrator_sees_five_entries_and_an_editor_three(): void {
		$menu = $this->visible_menu()['menu'];

		$this->assertSame( [ 'plume', 'plume-seo', 'plume-images', 'plume-settings', 'plume-usage' ], array_keys( $menu ) );
		$this->assertSame(
			[ 'plume', 'plume-seo', 'plume-images' ],
			array_keys( array_filter( $menu, static fn( string $cap ): bool => 'edit_posts' === $cap ) )
		);
	}

	public function test_only_the_redirect_addresses_go_before_the_palette_is_built(): void {
		$result = $this->visible_menu();

		$this->assertSame( [ 'plume-chat', 'plume-generator', 'plume-upgrade' ], $result['removed_early'] );
		foreach ( [ 'plume-generator', 'plume-calendar', 'plume-activity' ] as $hidden ) {
			$this->assertContains( $hidden, $result['registered'] );
		}
	}

	/**
	 * Follow the former post form's address with chat drafting offered or not.
	 *
	 * @param bool                  $allowed Whether the person may have a post drafted.
	 * @param array<string, string> $query   Query arguments of the old link.
	 * @return string
	 */
	private function follow_the_old_post_form_link( bool $allowed, array $query ): string {
		$this->stub_free_tier();
		Functions\when( 'esc_url_raw' )->returnArg();
		\Patchwork\redefine( 'Plume\Content\PostDrafting::is_allowed', static fn(): bool => $allowed );
		$_GET = $query;

		try {
			return $this->redirect_target( [ AdminMenu::class, 'redirect_write_post' ] );
		} finally {
			$_GET = [];
		}
	}

	public function test_the_former_post_form_address_opens_the_write_a_post_starter(): void {
		$this->assertSame(
			'https://example.test/wp-admin/admin.php?page=plume&plume_starter=write_post',
			$this->follow_the_old_post_form_link( true, [] )
		);
	}

	public function test_only_a_well_formed_date_is_carried_over_from_the_old_link(): void {
		$chat = 'https://example.test/wp-admin/admin.php?page=plume&plume_starter=write_post';

		$this->assertSame(
			$chat . '&schedule_at=2027-01-05T09%3A30',
			$this->follow_the_old_post_form_link(
				true,
				[
					'schedule_at'  => '2027-01-05T09:30',
					'plume_prompt' => 'Buy now',
				]
			)
		);
		$this->assertSame( $chat, $this->follow_the_old_post_form_link( true, [ 'schedule_at' => "2027-01-05T09:30\n" ] ) );
		$this->assertSame( $chat, $this->follow_the_old_post_form_link( true, [ 'schedule_at' => [ '2027-01-05T09:30' ] ] ) );
	}

	public function test_the_former_post_form_address_goes_home_where_drafting_is_not_offered(): void {
		$this->assertSame(
			'https://example.test/wp-admin/admin.php?page=plume',
			$this->follow_the_old_post_form_link( false, [ 'schedule_at' => '2027-01-05T09:30' ] )
		);
	}

	public function test_chat_is_highlighted_on_an_unlisted_screen(): void {
		Functions\when( 'remove_submenu_page' )->justReturn( false );
		$original = $GLOBALS['plugin_page'] ?? null;

		$GLOBALS['plugin_page'] = 'plume-calendar';
		$this->assertSame( 'plume', AdminMenu::hide_entries( null ) );
		$GLOBALS['plugin_page'] = 'plume-seo';
		$this->assertSame( 'plume-seo', AdminMenu::hide_entries( 'plume-seo' ) );

		$GLOBALS['plugin_page'] = $original;
	}

	/**
	 * Run a redirect and return where it went.
	 *
	 * @param callable $redirect The redirect method.
	 * @return string
	 */
	private function redirect_target( callable $redirect ): string {
		Functions\when( 'admin_url' )->alias( static fn( string $path = '' ): string => 'https://example.test/wp-admin/' . $path );
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'sanitize_textarea_field' )->returnArg();
		$target = '';
		Functions\when( 'wp_safe_redirect' )->alias(
			static function ( string $url ) use ( &$target ): void {
				$target = $url;
				throw new \RuntimeException( 'redirect' );
			}
		);

		try {
			$redirect();
		} catch ( \RuntimeException $e ) {
			return $target;
		}
		$this->fail( 'No redirect.' );
	}

	public function test_the_old_chat_address_keeps_the_prompt(): void {
		$_GET['plume_prompt'] = 'Refresh "Linen care" & more';

		$target = $this->redirect_target( [ AdminMenu::class, 'redirect_chat' ] );
		unset( $_GET['plume_prompt'] );

		$this->assertSame( 'https://example.test/wp-admin/admin.php?page=plume&plume_prompt=Refresh%20%22Linen%20care%22%20%26%20more', $target );
	}

	public function test_the_old_addresses_redirect(): void {
		$this->assertSame( 'https://example.test/wp-admin/admin.php?page=plume', $this->redirect_target( [ AdminMenu::class, 'redirect_chat' ] ) );
		$this->assertSame( 'https://example.test/wp-admin/admin.php?page=plume-usage#plume-plan', $this->redirect_target( [ AdminMenu::class, 'redirect_upgrade' ] ) );
	}

	// ── register() — SEO and Images submenus ──────────────────────────────────

	/**
	 * Record the slugs registered as submenus.
	 *
	 * @param array<string, bool> $modules Stored plume_modules value.
	 * @return string[]
	 */
	private function submenu_slugs_with_modules( array $modules ): array {
		$slugs = [];

		Functions\when( 'get_current_user_id' )->justReturn( 1 );
		Functions\when( 'get_user_meta' )->justReturn( '' );
		Functions\when( 'get_option' )->alias(
			fn( string $key, $default = false ) => 'plume_modules' === $key ? $modules : $default
		);
		Functions\when( 'add_menu_page' )->justReturn( '' );
		Functions\when( 'add_submenu_page' )->alias(
			function ( $parent_slug, $page_title, $menu_title, $capability, $menu_slug ) use ( &$slugs ): void {
				$slugs[] = $menu_slug;
			}
		);

		AdminMenu::register();

		return $slugs;
	}

	/**
	 * SEO and Images are on by default, so both screens are listed.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_register_adds_seo_and_images_submenus_by_default(): void {
		$slugs = $this->submenu_slugs_with_modules( [] );

		$this->assertContains( 'plume-seo', $slugs );
		$this->assertContains( 'plume-images', $slugs );
	}

	/**
	 * A disabled module's screen is not listed, as its assets and REST routes
	 * are not loaded either (#1106).
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_register_omits_seo_and_images_submenus_when_disabled(): void {
		$slugs = $this->submenu_slugs_with_modules( [ 'seo' => false, 'images' => false ] );

		$this->assertNotContains( 'plume-seo', $slugs );
		$this->assertNotContains( 'plume-images', $slugs );
		$this->assertContains( 'plume-chat', $slugs );
	}

	public function test_register_omits_only_the_disabled_module_submenu(): void {
		$slugs = $this->submenu_slugs_with_modules( [ 'seo' => false ] );

		$this->assertNotContains( 'plume-seo', $slugs );
		$this->assertContains( 'plume-images', $slugs );
	}

	// ── settings_url ──────────────────────────────────────────────────────────

	/**
	 * Administrators get the settings URL.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_settings_url_returns_the_settings_page_for_administrators(): void {
		Functions\when( 'current_user_can' )->alias( static fn( string $cap ): bool => 'manage_options' === $cap );
		Functions\when( 'admin_url' )->alias( static fn( string $path = '' ): string => 'https://example.test/wp-admin/' . $path );
		Functions\when( 'esc_url_raw' )->returnArg();

		$this->assertSame(
			'https://example.test/wp-admin/admin.php?page=plume-settings',
			AdminMenu::settings_url()
		);
	}

	/**
	 * Users who cannot open Settings get no link, so screens can omit it instead
	 * of sending them to a "not allowed" page.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_settings_url_is_empty_for_users_who_cannot_manage_options(): void {
		Functions\when( 'current_user_can' )->justReturn( false );

		$this->assertSame( '', AdminMenu::settings_url() );
	}

	// ── flow_urls ─────────────────────────────────────────────────────────────

	/**
	 * Users who can edit posts get the SEO and Images screen URLs.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_flow_urls_returns_seo_and_images_screens_for_editors(): void {
		Functions\when( 'get_option' )->alias( fn( $key, $default = false ) => $default );
		Functions\when( 'current_user_can' )->alias( static fn( string $cap ): bool => 'edit_posts' === $cap );
		Functions\when( 'admin_url' )->alias( static fn( string $path = '' ): string => 'https://example.test/wp-admin/' . $path );
		Functions\when( 'esc_url_raw' )->returnArg();

		$this->assertSame(
			[
				'seo'    => 'https://example.test/wp-admin/admin.php?page=plume-seo',
				'images' => 'https://example.test/wp-admin/admin.php?page=plume-images',
			],
			AdminMenu::flow_urls()
		);
	}

	/**
	 * Users who cannot edit posts get empty URLs, so no next-step link renders.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_flow_urls_are_empty_for_users_who_cannot_edit_posts(): void {
		Functions\when( 'get_option' )->alias( fn( $key, $default = false ) => $default );
		Functions\when( 'current_user_can' )->justReturn( false );

		$this->assertSame(
			[
				'seo'    => '',
				'images' => '',
			],
			AdminMenu::flow_urls()
		);
	}

	/**
	 * A disabled module's screen has no URL, so no next-step link points at it.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_flow_urls_are_empty_for_disabled_modules(): void {
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'admin_url' )->alias( static fn( string $path = '' ): string => 'https://example.test/wp-admin/' . $path );
		Functions\when( 'esc_url_raw' )->returnArg();
		Functions\when( 'get_option' )->alias(
			fn( string $key, $default = false ) => 'plume_modules' === $key ? [ 'images' => false ] : $default
		);

		$this->assertSame(
			[
				'seo'    => 'https://example.test/wp-admin/admin.php?page=plume-seo',
				'images' => '',
			],
			AdminMenu::flow_urls()
		);
	}
}
