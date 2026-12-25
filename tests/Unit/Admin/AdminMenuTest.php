<?php
declare( strict_types=1 );

namespace Plume\Tests\Unit\Admin;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use Plume\Admin\AdminMenu;
use Plume\Admin\UsagePage;

class AdminMenuTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( '__' )->returnArg();
		Functions\when( 'current_user_can' )->justReturn( false );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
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
	 * Register the menu and apply the hiding step to a stand-in for $submenu.
	 *
	 * @return array{menu: array<string, string>, removed_early: string[]} Slug => capability of what is left.
	 */
	private function visible_menu(): array {
		$menu = [];
		$this->stub_free_tier();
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

		return [
			'menu'          => $menu,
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

	public function test_only_the_screens_reached_by_a_link_go_before_the_palette_is_built(): void {
		$result = $this->visible_menu();

		$this->assertSame( [ 'plume-chat', 'plume-generator', 'plume-upgrade', 'plume-page-view' ], $result['removed_early'] );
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

	// ── home_links ────────────────────────────────────────────────────────────

	/**
	 * The chat home's links as an administrator sees them, with the given answer from the add-on filter.
	 *
	 * @param mixed $added What the plume_home_links filter returns, or null to leave it alone.
	 * @return array<string,mixed>
	 */
	private function home_links( mixed $added = null ): array {
		Functions\when( 'get_option' )->alias( static fn( $key, $default = false ) => $default );
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'admin_url' )->alias( static fn( string $path = '' ): string => 'https://example.test/wp-admin/' . $path );
		Functions\when( 'esc_url_raw' )->returnArg();
		Functions\when( 'sanitize_text_field' )->alias( static fn( string $text ): string => trim( strip_tags( $text ) ) );
		Functions\when( 'wp_parse_url' )->alias( static fn( string $url ) => parse_url( $url ) );
		Functions\when( 'apply_filters' )->alias(
			static fn( string $hook, $value ) => 'plume_home_links' === $hook && null !== $added ? $added : $value
		);

		return AdminMenu::home_links();
	}

	public function test_the_home_links_to_plumes_own_screens_only_when_no_add_on_offers_more(): void {
		$this->assertSame(
			[
				'usage'  => 'https://example.test/wp-admin/admin.php?page=plume-usage',
				'extra'  => [],
				'notice' => null,
			],
			$this->home_links()
		);
	}

	public function test_an_add_on_adds_at_most_four_links_and_one_notice(): void {
		$link  = [
			'label' => '<b>Calendar</b>',
			'url'   => 'https://example.test/wp-admin/admin.php?page=plume-calendar',
		];
		$links = $this->home_links(
			[
				'links'  => array_fill( 0, 6, $link ),
				'notice' => [
					'text' => '2 changes waiting for your review',
					'url'  => 'https://example.test/wp-admin/admin.php?page=plume-activity',
				],
			]
		);

		$this->assertCount( 4, $links['extra'] );
		$this->assertSame( 'Calendar', $links['extra'][0]['label'] );
		$this->assertSame( $link['url'], $links['extra'][0]['url'] );
		$this->assertSame( '2 changes waiting for your review', $links['notice']['text'] );
	}

	/**
	 * @return array<string,array{0: mixed}>
	 */
	public static function unusable_links(): array {
		return [
			'another site'            => [ [ 'label' => 'Out', 'url' => 'https://evil.test/wp-admin/admin.php' ] ],
			'a lookalike host'        => [ [ 'label' => 'Out', 'url' => 'https://example.test.evil.test/wp-admin/' ] ],
			'outside the admin'       => [ [ 'label' => 'Front', 'url' => 'https://example.test/shop/' ] ],
			'climbing out of admin'   => [ [ 'label' => 'Up', 'url' => 'https://example.test/wp-admin/../shop/' ] ],
			'climbing out, encoded'   => [ [ 'label' => 'Up', 'url' => 'https://example.test/wp-admin/%2e%2e/shop/' ] ],
			'a script address'        => [ [ 'label' => 'Run', 'url' => 'javascript:alert(1)' ] ],
			'no label'                => [ [ 'url' => 'https://example.test/wp-admin/index.php' ] ],
			'a label that is a list'  => [ [ 'label' => [ 'x' ], 'url' => 'https://example.test/wp-admin/index.php' ] ],
			'not a link at all'       => [ 'Calendar' ],
		];
	}

	/**
	 * @dataProvider unusable_links
	 * @param mixed $link One offered link.
	 */
	public function test_a_link_that_does_not_lead_into_the_admin_is_left_out( mixed $link ): void {
		$this->assertSame( [], $this->home_links( [ 'links' => [ $link ] ] )['extra'] );
	}

	public function test_a_valid_admin_link_whose_query_contains_dots_is_accepted(): void {
		$links = $this->home_links(
			[
				'links' => [
					[
						'label' => 'Range',
						'url'   => 'https://example.test/wp-admin/admin.php?page=plume-x&range=2026..2027',
					],
				],
			]
		);

		$this->assertCount( 1, $links['extra'] );
		$this->assertSame( 'Range', $links['extra'][0]['label'] );
	}

	public function test_a_filter_that_returns_nonsense_adds_nothing(): void {
		$links = $this->home_links( 'nonsense' );

		$this->assertSame( [], $links['extra'] );
		$this->assertNull( $links['notice'] );
	}
}
