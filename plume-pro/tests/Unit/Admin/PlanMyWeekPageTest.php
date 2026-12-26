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
use Plume\Pro\Licensing\Freemius;
use Plume\Pro\Runs\Inbox;
use Plume\Pro\Runs\RunEngine;
use Plume\Pro\Runs\RunStore;
use Plume\Pro\Skills\PlanMyWeek;
use Plume\Pro\Skills\PlanMyWeekControls;
use Plume\Pro\Skills\PlanMyWeekSchedule;
use Plume\Pro\Skills\PlanMyWeekSettings;
use Plume\Pro\Tests\Unit\Skills\FakeSite;

require_once dirname( __DIR__, 2 ) . '/Helpers/action-scheduler-stub.php';

/**
 * Covers who may use the page, what the form changes and starts, and what the page shows.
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
	 * Runs started, as [ skill, user, note left on the run ].
	 *
	 * @var array<int,array{0:string,1:int,2:string}>
	 */
	private array $started = [];

	/**
	 * Whether the licence is paid and active.
	 *
	 * @var bool
	 */
	private bool $licensed = true;

	/**
	 * Whether a run is queued or working.
	 *
	 * @var bool
	 */
	private bool $live_run = false;

	/**
	 * What Plume AI says about its allowance, or null for a copy that cannot say.
	 *
	 * @var bool|null
	 */
	private ?bool $uses_allowance = true;

	protected function setUp(): void {
		parent::setUp();
		FakeSite::skip_unless_contract();
		Monkey\setUp();
		defined( 'HOUR_IN_SECONDS' ) || define( 'HOUR_IN_SECONDS', 3600 );
		defined( 'DAY_IN_SECONDS' ) || define( 'DAY_IN_SECONDS', 86400 );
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
		\ActionScheduler::$ready = true;
		Functions\when( 'as_schedule_single_action' )->alias(
			static function ( int $when, string $hook ) use ( $self ) {
				$self->cron[ $hook ][] = $when;
				return 1;
			}
		);
		Functions\when( 'as_unschedule_all_actions' )->alias(
			static function ( string $hook ) use ( $self ) {
				unset( $self->cron[ $hook ] );
			}
		);
		Functions\when( 'as_has_scheduled_action' )->alias( static fn( string $hook ) => isset( $self->cron[ $hook ] ) );
		Functions\when( 'as_next_scheduled_action' )->alias( static fn( string $hook ) => $self->cron[ $hook ][0] ?? false );
		Functions\when( 'wp_timezone_string' )->justReturn( 'Europe/Luxembourg' );
		Functions\when( 'selected' )->alias(
			static function ( $current, $value ) {
				echo (string) $current === (string) $value ? 'selected="selected"' : '';
			}
		);
		Functions\when( 'wp_date' )->alias(
			static function ( string $format, ?int $timestamp = null, ?\DateTimeZone $zone = null ) {
				return ( new \DateTimeImmutable( '@' . (int) $timestamp ) )->setTimezone( $zone ?? new \DateTimeZone( 'UTC' ) )->format( $format );
			}
		);
		$this->site->options['time_format'] = 'H:i';
		$this->site->options['date_format'] = 'j F Y';
		// By reference: the replacement is bound to the engine, so it cannot read this test's private list.
		$started = &$this->started;
		\Patchwork\redefine(
			RunEngine::class . '::start',
			function ( string $skill, int $user, int $budget, string $trigger = 'now', string $ref = '', int $delay = 0 ) use ( &$started ) {
				$started[] = [ $skill, $user, $ref ];
				return 9;
			}
		);
		$licensed = &$this->licensed;
		$live_run = &$this->live_run;
		$uses     = &$this->uses_allowance;
		\Patchwork\redefine( PlanMyWeek::class . '::has_licence', static function () use ( &$licensed ) { return $licensed; } );
		\Patchwork\redefine( RunStore::class . '::has_live_run', function () use ( &$live_run ) { return $live_run; } );
		\Patchwork\redefine(
			Api::class . '::supports',
			static function ( string $capability ) use ( &$uses ) {
				return 'background.allowance' !== $capability || null !== $uses;
			}
		);
		// Set on the controls, because the released Plume AI this suite also runs against may not have the method yet.
		\Patchwork\redefine( PlanMyWeekControls::class . '::uses_allowance', static function () use ( &$uses ) { return $uses ?? \Patchwork\relay(); } );
	}

	protected function tearDown(): void {
		$_POST = [];
		$_GET  = [];
		\ActionScheduler::$ready = false;
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Send the form and return where the browser was sent.
	 *
	 * @param array<string,mixed> $fields What was posted.
	 * @return string
	 */
	private function submit( array $fields ): string {
		$_POST = $fields;
		try {
			PlanMyWeekPage::handle_save();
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
		$url = $this->submit( [ 'enabled' => '1', 'per_week' => '2', 'user' => '999' ] );

		$this->assertSame( [ PlanMyWeekPage::ACTION_SAVE ], $this->nonces );
		$this->assertTrue( PlanMyWeekSettings::enabled() );
		$this->assertSame( 2, PlanMyWeekSettings::per_week() );
		$this->assertSame( 5, PlanMyWeekSettings::user_id(), 'The person is never read from the form.' );
		$this->assertCount( 1, $this->cron[ PlanMyWeekSchedule::HOOK ] );
		$this->assertStringContainsString( 'page=plume-plan-week', $url );
		$this->assertStringEndsWith( 'plan_week=saved', $url );
	}

	public function test_saving_cleans_the_number_of_posts(): void {
		$this->submit( [ 'enabled' => '1', 'per_week' => '9' ] );
		$this->assertSame( 4, PlanMyWeekSettings::per_week() );

		$this->submit( [ 'enabled' => '1', 'per_week' => 'many' ] );
		$this->assertSame( 4, PlanMyWeekSettings::per_week(), 'What is not a number leaves it as it was.' );
	}

	public function test_saving_stores_the_day_and_time_and_moves_the_pending_run(): void {
		PlanMyWeekSettings::set_enabled( true, 5 );
		$this->cron[ PlanMyWeekSchedule::HOOK ] = [ 1 ];
		$this->submit( [ 'enabled' => '1', 'per_week' => '3', 'day' => '3', 'hour' => '7' ] );

		$this->assertSame( 3, PlanMyWeekSettings::day() );
		$this->assertSame( 7, PlanMyWeekSettings::hour() );
		$this->assertCount( 1, $this->cron[ PlanMyWeekSchedule::HOOK ] );
		$local = ( new \DateTimeImmutable( '@' . $this->cron[ PlanMyWeekSchedule::HOOK ][0] ) )->setTimezone( new \DateTimeZone( 'UTC' ) );
		$this->assertSame( 'Wed 07:00', $local->format( 'D H:i' ), 'The pending run was replaced by one on the new day and hour.' );
	}

	public function test_saving_brings_the_day_and_time_into_range(): void {
		$this->submit( [ 'enabled' => '1', 'day' => '9', 'hour' => '99' ] );
		$this->assertSame( 6, PlanMyWeekSettings::day() );
		$this->assertSame( 23, PlanMyWeekSettings::hour() );

	}

	public function test_a_missing_or_unusable_day_and_time_keep_what_was_saved(): void {
		PlanMyWeekSettings::set_day( 4 );
		PlanMyWeekSettings::set_hour( 9 );

		foreach ( [ [], [ 'day' => '', 'hour' => '' ], [ 'day' => 'monday', 'hour' => '6.5' ], [ 'day' => [ '1' ], 'hour' => [ '2' ] ], [ 'day' => '1234567', 'hour' => ' ' ], [ 'day' => '-3', 'hour' => '-3' ] ] as $post ) {
			$this->submit( [ 'enabled' => '1' ] + $post );
			$this->assertSame( 4, PlanMyWeekSettings::day(), var_export( $post, true ) );
			$this->assertSame( 9, PlanMyWeekSettings::hour(), var_export( $post, true ) );
		}
	}

	public function test_saving_with_the_box_unticked_switches_it_off_and_clears_the_schedule(): void {
		PlanMyWeekSettings::set_enabled( true, 5 );
		$this->cron[ PlanMyWeekSchedule::HOOK ] = [ 1 ];
		$this->submit( [ 'per_week' => '3' ] );

		$this->assertFalse( PlanMyWeekSettings::enabled() );
		$this->assertArrayNotHasKey( PlanMyWeekSchedule::HOOK, $this->cron );
	}

	public function test_saving_again_keeps_the_person_who_switched_it_on(): void {
		PlanMyWeekSettings::set_enabled( true, 3 );
		$this->submit( [ 'enabled' => '1', 'per_week' => '4' ] );

		$this->assertSame( 3, PlanMyWeekSettings::user_id() );
		$this->assertSame( 4, PlanMyWeekSettings::per_week() );
	}

	public function test_someone_who_cannot_publish_cannot_switch_it_on(): void {
		Functions\when( 'get_current_user_id' )->justReturn( 6 );
		$url = $this->submit( [ 'enabled' => '1', 'per_week' => '3' ] );

		$this->assertFalse( PlanMyWeekSettings::enabled() );
		$this->assertStringEndsWith( 'plan_week=forbidden', $url );

		$this->submit( [ 'enabled' => [ 'x' ], 'per_week' => '3' ] );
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

	public function test_a_plan_can_be_started_on_the_first_visit_with_the_weekly_plan_off(): void {
		$url = $this->submit( [ 'per_week' => '2', 'when' => 'overnight' ] );

		$this->assertSame( [ PlanMyWeekPage::ACTION_SAVE ], $this->nonces );
		$this->assertSame( [ [ 'plan-my-week', 5, PlanMyWeek::STARTED_BY_HAND ] ], $this->started );
		$this->assertSame( 2, PlanMyWeekSettings::per_week(), 'The number on screen is the number planned.' );
		$this->assertFalse( PlanMyWeekSettings::enabled() );
		$this->assertStringEndsWith( 'plan_week=started_overnight', $url );
	}

	public function test_plan_now_asks_for_every_answer_straight_away(): void {
		$url = $this->submit( [ 'when' => 'now' ] );

		$this->assertSame( PlanMyWeek::STARTED_NOW, $this->started[0][2] );
		$this->assertStringEndsWith( 'plan_week=started', $url );
	}

	/**
	 * @dataProvider unknown_choices
	 *
	 * @param array<string,mixed> $fields What was posted.
	 */
	public function test_anything_but_a_plan_button_only_saves( array $fields ): void {
		$url = $this->submit( $fields );

		$this->assertSame( [], $this->started );
		$this->assertStringEndsWith( 'plan_week=saved', $url );
	}

	/**
	 * @return array<string,array{0:array<string,mixed>}>
	 */
	public static function unknown_choices(): array {
		return [
			'no button' => [ [] ],
			'empty'     => [ [ 'when' => '' ] ],
			'unknown'   => [ [ 'when' => 'tonight' ] ],
			'a list'    => [ [ 'when' => [ 'now' ] ] ],
		];
	}

	public function test_a_second_plan_is_refused_on_the_server_while_one_is_under_way(): void {
		$this->live_run = true;
		$this->assertStringEndsWith( 'plan_week=busy', $this->submit( [ 'when' => 'now' ] ), 'A queued run holds no lock yet.' );

		$this->live_run                          = false;
		$this->site->options[ PlanMyWeek::LOCK ] = 'other:' . time();
		$this->assertStringEndsWith( 'plan_week=busy', $this->submit( [ 'when' => 'now' ] ) );
		$this->assertSame( [], $this->started );
	}

	public function test_without_a_licence_nothing_starts_and_nothing_is_switched_on(): void {
		$this->licensed = false;

		$this->assertStringEndsWith( 'plan_week=unlicensed', $this->submit( [ 'when' => 'now' ] ) );
		$this->assertStringEndsWith( 'plan_week=unlicensed', $this->submit( [ 'enabled' => '1' ] ) );
		$this->assertSame( [], $this->started );
		$this->assertFalse( PlanMyWeekSettings::enabled() );

		PlanMyWeekSettings::set_enabled( true, 5 );
		$this->assertStringEndsWith( 'plan_week=saved', $this->submit( [] ) );
		$this->assertFalse( PlanMyWeekSettings::enabled(), 'It can always be switched off.' );
	}

	public function test_a_person_who_has_not_seen_the_charge_warning_starts_nothing(): void {
		PlanMyWeekSettings::set_charged( true );

		foreach ( [ [ 'when' => 'now' ], [ 'enabled' => '1' ] ] as $fields ) {
			$this->assertStringEndsWith( 'page=plume-plan-week', $this->submit( $fields ) );
		}
		$this->assertSame( [], $this->started );
		$this->assertFalse( PlanMyWeekSettings::enabled() );
		$this->assertTrue( PlanMyWeekSettings::charged() );

		$this->submit( [ 'when' => 'now', 'seen_charge' => '1' ] );
		$this->assertCount( 1, $this->started );
		$this->assertFalse( PlanMyWeekSettings::charged() );
	}

	public function test_only_saving_keeps_the_charge_warning(): void {
		PlanMyWeekSettings::set_charged( true );

		$this->submit( [ 'per_week' => '2', 'seen_charge' => '1' ] );

		$this->assertTrue( PlanMyWeekSettings::charged() );
	}

	public function test_a_plan_is_refused_for_someone_who_cannot_manage_the_site(): void {
		$this->admin = false;
		$_POST       = [ 'when' => 'now' ];

		try {
			PlanMyWeekPage::handle_save();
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
		Functions\when( 'wp_enqueue_style' )->justReturn( true );
		Functions\when( 'wp_style_add_data' )->justReturn( true );
		Functions\when( 'plugins_url' )->returnArg();
		\Patchwork\redefine( Inbox::class . '::listed', static fn() => true );
		ob_start();
		PlanMyWeekPage::render();
		return (string) ob_get_clean();
	}

	public function test_the_first_visit_offers_working_buttons_above_the_weekly_switch(): void {
		$html = $this->page();

		$this->assertStringContainsString( 'name="when" value="overnight"', $html );
		$this->assertStringContainsString( 'name="when" value="now"', $html );
		$this->assertStringContainsString( 'uses less of your included allowance', $html );
		$this->assertStringNotContainsString( 'disabled', $html );
		$this->assertStringNotContainsString( 'checked="checked"', $html );
		$this->assertLessThan( strpos( $html, 'name="enabled"' ), strpos( $html, 'name="when"' ) );
		$this->assertSame( 1, substr_count( $html, '<form' ), 'One form, so a button acts on what is on screen.' );
	}

	public function test_pressing_enter_in_a_field_only_saves(): void {
		preg_match( '/<button[^>]*>/', $this->page(), $first );

		$this->assertStringNotContainsString( 'name="when"', $first[0], 'Enter presses the first submit button.' );
	}

	public function test_the_page_shows_what_is_saved(): void {
		PlanMyWeekSettings::set_enabled( true, 5 );
		PlanMyWeekSettings::set_per_week( 2 );

		$html = $this->page();

		$this->assertStringContainsString( 'checked="checked"', $html );
		$this->assertMatchesRegularExpression( '/name="per_week"[^>]* max="4"[^>]* value="2"/', $html );
		$this->assertStringContainsString( 'nonce-for-' . PlanMyWeekPage::ACTION_SAVE, $html );
	}

	public function test_a_site_on_its_own_ai_account_gets_one_button_and_no_word_about_the_allowance(): void {
		$this->uses_allowance = false;

		$html = $this->page();

		$this->assertSame( 1, substr_count( $html, 'name="when"' ) );
		$this->assertStringContainsString( '>Plan now<', $html );
		$this->assertStringNotContainsString( 'allowance', $html );
		$this->assertStringEndsWith( 'plan_week=started', $this->submit( [ 'when' => 'overnight' ] ) );
	}

	public function test_an_older_plume_that_cannot_say_gets_both_buttons_and_no_word_about_the_allowance(): void {
		$this->uses_allowance = null;

		$html = $this->page();

		$this->assertSame( 2, substr_count( $html, 'name="when"' ) );
		$this->assertStringNotContainsString( 'allowance', $html );
	}

	public function test_a_plan_under_way_is_said_in_words_in_place_of_the_buttons(): void {
		$this->live_run = true;

		$html = $this->page();

		$this->assertStringContainsString( 'A plan is under way', $html );
		$this->assertStringNotContainsString( 'name="when"', $html );
	}

	public function test_without_a_licence_the_page_links_to_it_in_place_of_the_buttons(): void {
		$this->licensed = false;
		\Patchwork\redefine( Freemius::class . '::licence_page_url', static fn() => 'https://example.test/licence' );

		$html = $this->page();
		$this->assertStringContainsString( 'needs an active Plume Pro licence', $html );
		$this->assertStringContainsString( 'href="https://example.test/licence"', $html );
		$this->assertStringNotContainsString( 'name="when"', $html );
		$this->assertStringNotContainsString( 'name="enabled"', $html );

		PlanMyWeekSettings::set_enabled( true, 5 );
		$this->assertStringContainsString( 'name="enabled"', $this->page(), 'A weekly plan that is on can be switched off.' );
	}

	public function test_a_charge_warning_is_shown_and_marked_as_seen(): void {
		PlanMyWeekSettings::set_charged( true );

		$html = $this->page();

		$this->assertStringContainsString( 'reported a cost Plume did not expect', $html );
		$this->assertStringContainsString( 'name="seen_charge" value="1"', $html );
	}

	public function test_the_page_offers_every_day_and_hour_with_the_saved_ones_chosen(): void {
		PlanMyWeekSettings::set_day( 3 );
		PlanMyWeekSettings::set_hour( 7 );

		$html = $this->page();

		$this->assertStringContainsString( 'name="day"', $html );
		$this->assertStringContainsString( 'name="hour"', $html );
		$this->assertSame( 1, preg_match( '/for="plume-pro-plan-week-day"/', $html ) );
		$this->assertSame( 1, preg_match( '/for="plume-pro-plan-week-hour"/', $html ) );
		$this->assertSame( 7, preg_match_all( '/<option value="[0-6]" [^>]*>(Sunday|Monday|Tuesday|Wednesday|Thursday|Friday|Saturday)</', $html ) );
		$this->assertSame( 24, preg_match_all( '/<option value="\d+" [^>]*>\d\d:00</', $html ) );
		$this->assertStringContainsString( '<option value="3" selected="selected">Wednesday<', $html );
		$this->assertStringContainsString( '<option value="7" selected="selected">07:00<', $html );
		$this->assertSame( 2, substr_count( $html, 'selected="selected"' ) );
	}

	public function test_the_hours_are_written_the_way_the_site_writes_times(): void {
		$this->site->options['time_format'] = 'g:i a';
		PlanMyWeekSettings::set_hour( 18 );

		$html = $this->page();

		$this->assertStringContainsString( '<option value="18" selected="selected">6:00 pm<', $html );
		$this->assertStringContainsString( '>12:00 am<', $html );
	}

	public function test_the_page_names_the_next_plan_only_while_it_is_on_and_scheduled(): void {
		$this->assertStringNotContainsString( 'Next plan', $this->page(), 'Off.' );

		PlanMyWeekSettings::set_enabled( true, 5 );
		$this->assertStringNotContainsString( 'Next plan', $this->page(), 'On, but nothing is scheduled.' );

		$this->cron[ PlanMyWeekSchedule::HOOK ] = [ ( new \DateTimeImmutable( '2026-12-23 07:00', new \DateTimeZone( 'UTC' ) ) )->getTimestamp() ];
		$this->assertStringContainsString( 'Next plan: 23 December 2026 07:00', $this->page() );

		PlanMyWeekSettings::set_enabled( false, 0 );
		$this->assertStringNotContainsString( 'Next plan', $this->page(), 'A leftover event is not shown once it is off.' );
	}

	public function test_the_page_shows_why_planning_is_paused(): void {
		PlanMyWeekSettings::set_paused( 'Planning is paused until you plan again.' );

		$this->assertStringContainsString( 'Planning is paused until you plan again.', $this->page() );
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
