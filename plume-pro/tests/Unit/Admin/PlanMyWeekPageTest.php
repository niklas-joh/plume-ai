<?php
/**
 * Unit tests for the Plan my week page.
 *
 * @package Plume\Pro\Tests\Unit\Admin
 */

declare( strict_types=1 );

namespace Plume\Pro\Tests\Unit\Admin;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use Plume\Extension\Api;
use Plume\Pro\Admin\PlanMyWeekPage;
use Plume\Pro\Skills\PlanMyWeek;
use Plume\Pro\Skills\PlanMyWeekSchedule;
use Plume\Pro\Skills\PlanMyWeekSettings;
use Plume\Pro\Tests\Unit\Skills\FakeSite;

/**
 * Covers who may use the page, what each form changes and what the page shows.
 *
 * @since NEXT_VERSION
 */
class PlanMyWeekPageTest extends TestCase {

	private FakeSite $site;

	/**
	 * Where the page sent the browser.
	 *
	 * @var string
	 */
	private string $redirect = '';

	/**
	 * Nonce actions that were checked.
	 *
	 * @var string[]
	 */
	private array $nonces = [];

	/**
	 * Whether the logged in person may manage the site.
	 *
	 * @var bool
	 */
	private bool $admin = true;

	/**
	 * Cron events by hook.
	 *
	 * @var array<string,int[]>
	 */
	private array $cron = [];

	/**
	 * Runs started, as [ skill, user, budget, delay ].
	 *
	 * @var array<int,array{0:string,1:int,2:int,3:int}>
	 */
	private array $started = [];

	protected function setUp(): void {
		parent::setUp();
		FakeSite::skip_unless_contract();
		Monkey\setUp();
		defined( 'HOUR_IN_SECONDS' ) || define( 'HOUR_IN_SECONDS', 3600 );
		Functions\stubTranslationFunctions();
		Functions\stubEscapeFunctions();
		$this->site = new FakeSite();
		$self       = $this;

		Functions\when( 'current_user_can' )->alias( static fn( string $cap ) => 'manage_options' === $cap && $self->admin );
		Functions\when( 'user_can' )->alias( static fn( int $user, string $cap ) => in_array( $cap, [ 'publish_posts', 'manage_options' ], true ) && 5 === $user );
		Functions\when( 'get_current_user_id' )->justReturn( 5 );
		Functions\when( 'check_admin_referer' )->alias(
			static function ( string $action ) use ( $self ) {
				$self->nonces[] = $action;
				return 1;
			}
		);
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'sanitize_key' )->alias( static fn( string $key ) => strtolower( preg_replace( '/[^a-z0-9_\-]/i', '', $key ) ) );
		Functions\when( 'absint' )->alias( static fn( $value ) => abs( (int) $value ) );
		Functions\when( 'admin_url' )->alias( static fn( string $path = '' ) => 'https://example.test/wp-admin/' . $path );
		Functions\when( 'add_query_arg' )->alias( static fn( string $key, string $value, string $url ) => $url . '&' . $key . '=' . $value );
		Functions\when( 'wp_safe_redirect' )->alias(
			static function ( string $url ) use ( $self ) {
				$self->redirect = $url;
				throw new \RuntimeException( 'redirected' );
			}
		);
		Functions\when( 'wp_die' )->alias(
			static function () {
				throw new \RuntimeException( 'died' );
			}
		);
		Functions\when( 'wp_timezone' )->alias( static fn() => new \DateTimeZone( 'UTC' ) );
		Functions\when( 'wp_schedule_single_event' )->alias(
			static function ( int $when, string $hook ) use ( $self ) {
				$self->cron[ $hook ][] = $when;
				return true;
			}
		);
		Functions\when( 'wp_clear_scheduled_hook' )->alias(
			static function ( string $hook ) use ( $self ) {
				unset( $self->cron[ $hook ] );
				return 1;
			}
		);
		\Patchwork\redefine( Api::class . '::supports', static fn() => true );
		\Patchwork\redefine(
			Api::class . '::start_background_run',
			static function ( string $skill, int $user, int $budget, int $delay = 0 ) use ( $self ) {
				$self->started[] = [ $skill, $user, $budget, $delay ];
				return 9;
			}
		);
	}

	protected function tearDown(): void {
		$_POST = [];
		$_GET  = [];
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Run a handler and return where it redirected to.
	 *
	 * @param callable $handler The handler.
	 * @return string
	 */
	private function submit( callable $handler ): string {
		try {
			$handler();
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'redirected', $e->getMessage() );
		}
		return $this->redirect;
	}

	public function test_it_sits_under_the_plume_menu_for_administrators(): void {
		$added = [];
		Functions\when( 'add_submenu_page' )->alias(
			static function ( ...$args ) use ( &$added ) {
				$added = $args;
				return 'hook';
			}
		);

		PlanMyWeekPage::add_menu();

		$this->assertSame( 'plume', $added[0] );
		$this->assertSame( 'manage_options', $added[3] );
		$this->assertSame( 'plume-plan-week', $added[4] );
	}

	public function test_saving_switches_it_on_as_the_logged_in_person_and_arms_the_schedule(): void {
		$_POST = [ 'enabled' => '1', 'per_week' => '2', 'user' => '999' ];

		$url = $this->submit( [ PlanMyWeekPage::class, 'handle_save' ] );

		$this->assertSame( [ PlanMyWeekPage::ACTION_SAVE ], $this->nonces );
		$this->assertTrue( PlanMyWeekSettings::enabled() );
		$this->assertSame( 2, PlanMyWeekSettings::per_week() );
		$this->assertSame( 5, PlanMyWeekSettings::user_id(), 'The person is never read from the form.' );
		$this->assertCount( 1, $this->cron[ PlanMyWeekSchedule::HOOK ] );
		$this->assertStringContainsString( 'page=plume-plan-week', $url );
		$this->assertStringEndsWith( 'plan_week=saved', $url );
	}

	public function test_saving_cleans_the_number_of_posts(): void {
		$_POST = [ 'enabled' => '1', 'per_week' => '-9' ];
		$this->submit( [ PlanMyWeekPage::class, 'handle_save' ] );
		$this->assertSame( 4, PlanMyWeekSettings::per_week(), 'absint turns -9 into 9, which is capped at 4.' );

		$_POST = [ 'enabled' => '1', 'per_week' => 'many' ];
		$this->submit( [ PlanMyWeekPage::class, 'handle_save' ] );
		$this->assertSame( 1, PlanMyWeekSettings::per_week() );

		$_POST = [ 'enabled' => '1' ];
		$this->submit( [ PlanMyWeekPage::class, 'handle_save' ] );
		$this->assertSame( 3, PlanMyWeekSettings::per_week(), 'The default when the field is missing.' );
	}

	public function test_saving_with_the_box_unticked_switches_it_off_and_clears_the_schedule(): void {
		PlanMyWeekSettings::set_enabled( true, 5 );
		$this->cron[ PlanMyWeekSchedule::HOOK ] = [ 1 ];
		$_POST                                  = [ 'per_week' => '3' ];

		$this->submit( [ PlanMyWeekPage::class, 'handle_save' ] );

		$this->assertFalse( PlanMyWeekSettings::enabled() );
		$this->assertArrayNotHasKey( PlanMyWeekSchedule::HOOK, $this->cron );
	}

	public function test_saving_again_keeps_the_person_who_switched_it_on(): void {
		PlanMyWeekSettings::set_enabled( true, 3 );
		$_POST = [ 'enabled' => '1', 'per_week' => '4' ];

		$this->submit( [ PlanMyWeekPage::class, 'handle_save' ] );

		$this->assertSame( 3, PlanMyWeekSettings::user_id() );
		$this->assertSame( 4, PlanMyWeekSettings::per_week() );
	}

	public function test_someone_who_cannot_publish_cannot_switch_it_on(): void {
		Functions\when( 'get_current_user_id' )->justReturn( 6 );
		$_POST = [ 'enabled' => '1', 'per_week' => '3' ];

		$url = $this->submit( [ PlanMyWeekPage::class, 'handle_save' ] );

		$this->assertFalse( PlanMyWeekSettings::enabled() );
		$this->assertStringEndsWith( 'plan_week=forbidden', $url );

		$_POST = [ 'enabled' => [ 'x' ], 'per_week' => '3' ];
		$this->submit( [ PlanMyWeekPage::class, 'handle_save' ] );
		$this->assertFalse( PlanMyWeekSettings::enabled(), 'A list is never a yes.' );
	}

	public function test_a_person_without_the_capability_is_refused_before_the_nonce_is_read(): void {
		$this->admin = false;
		$_POST       = [ 'enabled' => '1' ];

		try {
			PlanMyWeekPage::handle_save();
			$this->fail( 'Expected the request to be refused.' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'died', $e->getMessage() );
		}

		$this->assertSame( [], $this->nonces );
		$this->assertFalse( PlanMyWeekSettings::enabled() );
	}

	public function test_plan_now_starts_a_run_as_the_person_who_pressed_it(): void {
		PlanMyWeekSettings::set_enabled( true, 3 );

		$url = $this->submit( [ PlanMyWeekPage::class, 'handle_now' ] );

		$this->assertSame( [ PlanMyWeekPage::ACTION_NOW ], $this->nonces );
		$this->assertSame( [ [ 'plan-my-week', 5, 60, 0 ] ], $this->started );
		$this->assertStringEndsWith( 'plan_week=started_overnight', $url );
		$this->assertSame( '1', $this->site->transients[ PlanMyWeek::MANUAL ], 'Overnight is the default.' );
	}

	public function test_plan_now_asks_for_every_answer_straight_away_only_when_chosen(): void {
		PlanMyWeekSettings::set_enabled( true, 3 );
		$_POST = [ 'when' => 'now' ];

		$url = $this->submit( [ PlanMyWeekPage::class, 'handle_now' ] );

		$this->assertSame( 'now', $this->site->transients[ PlanMyWeek::MANUAL ] );
		$this->assertStringEndsWith( 'plan_week=started', $url );
	}

	/**
	 * @dataProvider unknown_choices
	 *
	 * @param mixed $choice What the request sent.
	 */
	public function test_anything_but_now_means_overnight( $choice ): void {
		PlanMyWeekSettings::set_enabled( true, 3 );
		$_POST = [ 'when' => $choice ];

		$url = $this->submit( [ PlanMyWeekPage::class, 'handle_now' ] );

		$this->assertSame( '1', $this->site->transients[ PlanMyWeek::MANUAL ] );
		$this->assertStringEndsWith( 'plan_week=started_overnight', $url );
	}

	/**
	 * @return array<string,array{0:mixed}>
	 */
	public static function unknown_choices(): array {
		return [
			'empty'     => [ '' ],
			'unknown'   => [ 'tonight' ],
			'a list'    => [ [ 'now' ] ],
			'overnight' => [ 'overnight' ],
		];
	}

	public function test_plan_now_is_refused_on_the_server_while_a_plan_is_under_way(): void {
		PlanMyWeekSettings::set_enabled( true, 3 );
		$this->site->options[ PlanMyWeek::LOCK ] = 'other:' . time();

		$url = $this->submit( [ PlanMyWeekPage::class, 'handle_now' ] );

		$this->assertSame( [], $this->started );
		$this->assertStringEndsWith( 'plan_week=busy', $url );
	}

	public function test_a_site_without_batch_gets_one_button_and_the_old_message(): void {
		PlanMyWeekSettings::set_enabled( true, 3 );
		\Patchwork\redefine( Api::class . '::supports', static fn( string $capability ) => 'background.batch' !== $capability );

		$html = $this->page();
		$this->assertStringNotContainsString( 'value="overnight"', $html );
		$this->assertSame( 1, substr_count( $html, 'name="when"' ) );

		$url = $this->submit( [ PlanMyWeekPage::class, 'handle_now' ] );
		$this->assertStringEndsWith( 'plan_week=started', $url );
	}

	public function test_a_site_with_batch_gets_both_buttons_and_both_are_disabled_while_planning(): void {
		PlanMyWeekSettings::set_enabled( true, 3 );

		$html = $this->page();
		$this->assertStringContainsString( 'name="when" value="overnight"', $html );
		$this->assertStringContainsString( 'name="when" value="now"', $html );
		$this->assertStringContainsString( 'Plan overnight (recommended)', $html );
		$this->assertStringNotContainsString( 'disabled', $html );

		$this->site->options[ PlanMyWeek::LOCK ] = 'other:' . time();
		$busy                                    = $this->page();
		$this->assertSame( 2, substr_count( $busy, 'disabled="disabled"' ) );
		$this->assertStringContainsString( 'may already be under way', $busy );
	}

	public function test_plan_now_when_switched_off_starts_nothing_and_says_so(): void {
		$url = $this->submit( [ PlanMyWeekPage::class, 'handle_now' ] );

		$this->assertSame( [], $this->started );
		$this->assertStringEndsWith( 'plan_week=refused', $url );
	}

	public function test_plan_now_is_refused_for_someone_who_cannot_manage_the_site(): void {
		$this->admin = false;
		PlanMyWeekSettings::set_enabled( true, 5 );

		try {
			PlanMyWeekPage::handle_now();
			$this->fail( 'Expected the request to be refused.' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'died', $e->getMessage() );
		}

		$this->assertSame( [], $this->started );
	}

	/**
	 * Draw the page and return what it printed.
	 *
	 * @return string
	 */
	private function page(): string {
		Functions\when( 'wp_nonce_field' )->alias(
			static function ( string $action ) {
				echo '<input type="hidden" name="_wpnonce" value="nonce-for-' . $action . '" />';
			}
		);
		Functions\when( 'checked' )->alias(
			static function ( $checked ) {
				echo $checked ? 'checked="checked"' : '';
			}
		);
		Functions\when( 'submit_button' )->alias(
			static function ( string $text, string $type = 'primary', string $name = 'submit', bool $wrap = true, array $attrs = [] ) {
				echo '<button data-text="' . $text . '"' . ( isset( $attrs['disabled'] ) ? ' disabled' : '' ) . '></button>';
			}
		);
		ob_start();
		PlanMyWeekPage::render();
		return (string) ob_get_clean();
	}

	public function test_the_page_shows_the_switch_the_number_and_a_link_to_activity(): void {
		PlanMyWeekSettings::set_enabled( true, 5 );
		PlanMyWeekSettings::set_per_week( 2 );

		$html = $this->page();

		$this->assertStringContainsString( 'name="enabled"', $html );
		$this->assertStringContainsString( 'checked="checked"', $html );
		$this->assertStringContainsString( 'name="per_week"', $html );
		$this->assertStringContainsString( 'value="2"', $html );
		$this->assertStringContainsString( 'max="4"', $html );
		$this->assertStringContainsString( 'nonce-for-' . PlanMyWeekPage::ACTION_SAVE, $html );
		$this->assertStringContainsString( 'nonce-for-' . PlanMyWeekPage::ACTION_NOW, $html );
		$this->assertStringContainsString( 'admin.php?page=plume-activity', $html );
		$this->assertStringNotContainsString( 'disabled', $html );
		$this->assertStringNotContainsStringIgnoringCase( 'briefing', $html, 'The free briefing no longer exists.' );
	}

	public function test_the_page_shows_why_planning_is_paused_and_disables_plan_now_while_off(): void {
		PlanMyWeekSettings::set_paused( 'Planning is paused until you press Plan now.' );

		$html = $this->page();

		$this->assertStringContainsString( 'Planning is paused until you press Plan now.', $html );
		$this->assertStringContainsString( ' disabled', $html );
		$this->assertStringContainsString( 'Switch Plan my week on first.', $html );
	}

	public function test_the_page_draws_nothing_for_someone_who_cannot_manage_the_site(): void {
		$this->admin = false;

		$this->assertSame( '', $this->page() );
	}

	public function test_the_notice_is_chosen_from_a_fixed_list_and_never_echoes_the_request(): void {
		$_GET = [ 'plan_week' => '<script>alert(1)</script>' ];
		$this->assertStringNotContainsString( 'alert(1)', $this->page() );

		$_GET = [ 'plan_week' => 'started' ];
		$this->assertStringContainsString( 'Planning has started. See Activity', $this->page() );

		$_GET = [ 'plan_week' => 'started_overnight' ];
		$this->assertStringContainsString( 'You will see a notice here when it is done', $this->page() );
	}
}
