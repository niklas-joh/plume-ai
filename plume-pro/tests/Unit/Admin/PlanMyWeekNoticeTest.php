<?php
/**
 * Unit tests for the Plan my week notice.
 *
 * @package Plume\Pro\Tests\Unit\Admin
 */

declare( strict_types=1 );

namespace Plume\Pro\Tests\Unit\Admin;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use Plume\Pro\Admin\PlanMyWeekNotice;
use Plume\Pro\Tests\Unit\Skills\FakeSite;

/**
 * Covers what is kept, who sees it, where, and how it is dismissed.
 *
 * @since NEXT_VERSION
 */
class PlanMyWeekNoticeTest extends TestCase {

	private FakeSite $site;

	private bool $admin = true;

	private string $screen = 'dashboard';

	/**
	 * Autoload flags passed to update_option, by option name.
	 *
	 * @var array<string,mixed>
	 */
	private array $autoload = [];

	private string $redirect = '';

	/**
	 * @var string[]
	 */
	private array $nonces = [];

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\stubTranslationFunctions();
		Functions\stubEscapeFunctions();
		$this->site = new FakeSite();
		$self       = $this;
		Functions\when( 'update_option' )->alias(
			static function ( $name, $value, $autoload = null ) use ( $self ) {
				$self->site->options[ $name ] = $value;
				$self->autoload[ $name ]      = $autoload;
				return true;
			}
		);
		Functions\when( 'current_user_can' )->alias( static fn( string $cap ) => 'manage_options' === $cap && $self->admin );
		Functions\when( 'get_current_screen' )->alias( static fn() => (object) [ 'id' => $self->screen ] );
		Functions\when( 'admin_url' )->alias( static fn( string $path = '' ) => 'https://example.test/wp-admin/' . $path );
		Functions\when( 'add_query_arg' )->alias( static fn( array $args, string $url ) => $url . '?' . http_build_query( $args ) );
		Functions\when( 'wp_nonce_url' )->alias( static fn( string $url, string $action ) => $url . '&_wpnonce=nonce-for-' . $action );
		Functions\when( 'check_admin_referer' )->alias(
			static function ( string $action ) use ( $self ) {
				$self->nonces[] = $action;
				return 1;
			}
		);
		Functions\when( 'absint' )->alias( static fn( $value ) => abs( (int) $value ) );
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'wp_get_referer' )->justReturn( 'https://example.test/wp-admin/index.php' );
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
	}

	protected function tearDown(): void {
		$_GET = [];
		Monkey\tearDown();
		parent::tearDown();
	}

	private function html(): string {
		ob_start();
		PlanMyWeekNotice::render();
		return (string) ob_get_clean();
	}

	public function test_a_note_is_plain_text_cut_short_and_not_autoloaded(): void {
		PlanMyWeekNotice::record( '<b>Proposed</b> 3 posts. <script>alert(1)</script>' . str_repeat( 'x', 400 ) );

		$note = $this->site->options[ PlanMyWeekNotice::OPTION ];
		$this->assertStringNotContainsString( '<', $note['text'] );
		$this->assertSame( PlanMyWeekNotice::MAX_LENGTH, mb_strlen( $note['text'] ) );
		$this->assertFalse( $this->autoload[ PlanMyWeekNotice::OPTION ] );
		$this->assertLessThanOrEqual( 2, abs( time() - $note['time'] ) );
	}

	public function test_an_empty_note_is_not_kept_and_the_last_one_stays(): void {
		PlanMyWeekNotice::record( 'First.' );
		PlanMyWeekNotice::record( '   ' );

		$this->assertSame( 'First.', $this->site->options[ PlanMyWeekNotice::OPTION ]['text'] );
	}

	public function test_an_old_or_malformed_note_is_not_shown(): void {
		$this->site->options[ PlanMyWeekNotice::OPTION ] = [ 'text' => 'Old.', 'time' => time() - PlanMyWeekNotice::LIFETIME - 5 ];
		$this->assertNull( PlanMyWeekNotice::current() );
		$this->assertSame( '', $this->html() );

		foreach ( [ 'text', [ 'text' => 5, 'time' => time() ], [ 'text' => 'x' ], [ 'text' => 'x', 'time' => '12' ] ] as $bad ) {
			$this->site->options[ PlanMyWeekNotice::OPTION ] = $bad;
			$this->assertNull( PlanMyWeekNotice::current() );
		}
	}

	public function test_the_note_is_shown_escaped_on_the_dashboard_with_a_dismiss_link(): void {
		$time                                            = time() - 100;
		$this->site->options[ PlanMyWeekNotice::OPTION ] = [ 'text' => 'Proposed 3 posts for the coming week.', 'time' => $time ];

		$html = $this->html();

		$this->assertStringContainsString( 'Proposed 3 posts for the coming week.', $html );
		$this->assertStringContainsString( 'admin.php?page=plume-activity', $html );
		$this->assertStringContainsString( 'action=' . PlanMyWeekNotice::ACTION_DISMISS, $html );
		$this->assertStringContainsString( 't=' . $time, $html );
		$this->assertStringContainsString( 'nonce-for-' . PlanMyWeekNotice::ACTION_DISMISS, $html );
	}

	public function test_a_stored_script_is_printed_as_text(): void {
		Functions\when( 'esc_html' )->alias( static fn( string $text ) => htmlspecialchars( $text, ENT_QUOTES ) );
		$this->site->options[ PlanMyWeekNotice::OPTION ] = [ 'text' => '<script>alert(1)</script>', 'time' => time() ];

		$html = $this->html();

		$this->assertStringNotContainsString( '<script>', $html );
		$this->assertStringContainsString( '&lt;script&gt;', $html );
	}

	public function test_nobody_but_a_site_manager_sees_it_and_only_on_the_right_screens(): void {
		$this->site->options[ PlanMyWeekNotice::OPTION ] = [ 'text' => 'Proposed 1 post.', 'time' => time() ];

		$this->admin = false;
		$this->assertSame( '', $this->html() );

		$this->admin = true;
		foreach ( [ 'plugins', 'edit-post', 'options-general' ] as $other ) {
			$this->screen = $other;
			$this->assertSame( '', $this->html(), $other );
		}
		foreach ( [ 'dashboard', 'plume_page_plume-plan-week', 'toplevel_page_plume' ] as $mine ) {
			$this->screen = $mine;
			$this->assertStringContainsString( 'Proposed 1 post.', $this->html(), $mine );
		}
	}

	public function test_dismissing_needs_the_capability_then_the_nonce(): void {
		$this->admin = false;
		$this->site->options[ PlanMyWeekNotice::OPTION ] = [ 'text' => 'Done.', 'time' => time() ];

		try {
			PlanMyWeekNotice::handle_dismiss();
			$this->fail( 'Expected a refusal.' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'died', $e->getMessage() );
		}

		$this->assertSame( [], $this->nonces );
		$this->assertArrayHasKey( PlanMyWeekNotice::OPTION, $this->site->options );
	}

	public function test_dismissing_removes_only_the_note_the_link_was_made_for(): void {
		$time                                            = time();
		$this->site->options[ PlanMyWeekNotice::OPTION ] = [ 'text' => 'Newer.', 'time' => $time ];

		$_GET = [ 't' => (string) ( $time - 100 ) ];
		try {
			PlanMyWeekNotice::handle_dismiss();
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'redirected', $e->getMessage() );
		}
		$this->assertArrayHasKey( PlanMyWeekNotice::OPTION, $this->site->options, 'A stale page cannot dismiss a newer note.' );

		$_GET = [ 't' => (string) $time ];
		try {
			PlanMyWeekNotice::handle_dismiss();
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'redirected', $e->getMessage() );
		}
		$this->assertArrayNotHasKey( PlanMyWeekNotice::OPTION, $this->site->options );
		$this->assertSame( [ PlanMyWeekNotice::ACTION_DISMISS, PlanMyWeekNotice::ACTION_DISMISS ], $this->nonces );
		$this->assertSame( 'https://example.test/wp-admin/index.php', $this->redirect );
	}

	public function test_register_hooks_the_notice_and_the_handler(): void {
		$added = [];
		Functions\when( 'add_action' )->alias(
			static function ( string $hook ) use ( &$added ) {
				$added[] = $hook;
				return true;
			}
		);

		PlanMyWeekNotice::register();

		$this->assertSame( [ 'admin_notices', 'admin_post_' . PlanMyWeekNotice::ACTION_DISMISS ], $added );
	}
}
