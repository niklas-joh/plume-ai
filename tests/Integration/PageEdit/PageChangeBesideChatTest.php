<?php
/**
 * A change to a page seen beside the chat, and applied from there.
 *
 * @package Plume\Tests\Integration
 */

declare( strict_types=1 );

namespace Plume\Tests\Integration\PageEdit;

use Plume\DB\Schema;
use Plume\Modules\Chat\DraftPage;
use Plume\PageEdit\EditCard;
use Plume\PageEdit\KeptChange;
use Plume\PageEdit\PageChangeRequest;
use Plume\Telemetry\Consent;
use Plume\Telemetry\Telemetry;
use Plume\Tests\Integration\IntegrationTestCase;
use Plume\Tools\ToolExecutor;
use Plume\Tools\ToolPermissions;

/**
 * The person sees their page with the change in place, and nothing is saved until they apply it.
 *
 * @group integration
 */
class PageChangeBesideChatTest extends IntegrationTestCase {

	private const HEADING = "<!-- wp:heading -->\n<h2 class=\"wp-block-heading\">Celebration cakes</h2>\n<!-- /wp:heading -->";

	private const NOTICE = "<!-- wp:paragraph -->\n<p>Two days notice.</p>\n<!-- /wp:paragraph -->";

	private const FORM = "<!-- wp:shortcode -->\n[plume_test_form]\n<!-- /wp:shortcode -->";

	private const CHANGE = [
		'op'   => 'text',
		'part' => 2,
		'text' => 'One week notice.',
	];

	/**
	 * Posts to delete afterwards.
	 *
	 * @var int[]
	 */
	private array $made = [];

	/**
	 * Addresses asked for over the network.
	 *
	 * @var string[]
	 */
	private array $asked = [];

	private int $editor;

	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();
		Schema::create_tables();
	}

	public function set_up(): void {
		parent::set_up();
		delete_option( ToolPermissions::OPTION );
		$this->editor = self::factory()->user->create( [ 'role' => 'editor' ] );
		wp_set_current_user( $this->editor );
		$this->made  = [];
		$this->asked = [];
		add_filter( 'pre_http_request', [ $this, 'no_network' ], 10, 3 );
		add_shortcode( 'plume_test_form', static fn(): string => '<form class="test-form"></form>' );
	}

	public function tear_down(): void {
		remove_filter( 'pre_http_request', [ $this, 'no_network' ], 10 );
		remove_shortcode( 'plume_test_form' );
		// Drawing a page turns this on for the rest of the request.
		wp_suspend_cache_addition( false );
		foreach ( $this->made as $id ) {
			wp_delete_post( $id, true );
		}
		self::commit_transaction();
		parent::tear_down();
	}

	public function no_network( $preempt, array $args, string $url ): \WP_Error {
		$this->asked[] = $url;

		return new \WP_Error( 'no_network', 'No request is expected.' );
	}

	public function test_the_page_is_drawn_with_the_change_marked_and_nothing_is_written(): void {
		$id     = $this->page();
		$before = get_post( $id )->post_content;
		$change = $this->keep( $id );

		$shown = $this->shown( DraftPage::page_url( $id, $change ) );

		$this->assertStringContainsString( 'data-plume-part="0">One week notice.', $shown );
		// The page's own form is seen where it is.
		$this->assertStringContainsString( 'class="test-form"', $shown );
		clean_post_cache( $id );
		$this->assertSame( $before, get_post( $id )->post_content );
		$this->assertSame( [], $this->asked, 'Looking asks no model.' );
	}

	public function test_the_marks_stay_on_the_changed_section_when_another_is_removed(): void {
		$id     = $this->page();
		$change = $this->keep(
			$id,
			[
				[
					'op'   => 'remove',
					'part' => 1,
				],
				self::CHANGE,
			]
		);

		$shown = $this->shown( DraftPage::page_url( $id, $change ) );

		$this->assertStringNotContainsString( 'Celebration cakes</h2>', $shown );
		$this->assertStringContainsString( 'data-plume-part="0">One week notice.', $shown );
		$this->assertSame( 1, substr_count( $shown, 'data-plume-part' ) );
	}

	public function test_only_the_person_asking_sees_it_and_only_while_it_can_be_applied(): void {
		$id     = $this->page();
		$change = $this->keep( $id );
		$other  = self::factory()->user->create( [ 'role' => 'editor' ] );

		wp_set_current_user( $other );
		$this->assertSame( '', $this->shown( DraftPage::page_url( $id, $change ) ) );

		wp_set_current_user( self::$subscriber_user_id );
		$this->assertSame( '', $this->shown( DraftPage::page_url( $id, $change ) ) );

		wp_set_current_user( $this->editor );
		update_post_meta( $id, '_edit_lock', time() . ':' . $other );
		$this->assertSame( '', $this->shown( DraftPage::page_url( $id, $change ) ) );
		delete_post_meta( $id, '_edit_lock' );

		wp_update_post(
			[
				'ID'           => $id,
				'post_content' => wp_slash( self::HEADING ),
			]
		);
		$this->assertSame( '', $this->shown( DraftPage::page_url( $id, $change ) ) );
	}

	public function test_the_card_gives_the_address_of_the_drawing(): void {
		$id   = $this->page();
		$card = EditCard::make( $id, 'Cakes', 'A week of notice.' ) + [ 'change' => $this->keep( $id ) ];

		$shown = EditCard::for_reader( $card );

		$this->assertSame( 1, $shown['page_view']['parts'] );
		$this->assertStringContainsString( 'plume_page=' . $id, $shown['page_view']['url'] );

		add_filter( 'plume_draft_view_enabled', '__return_false' );
		$this->assertArrayNotHasKey( 'page_view', EditCard::for_reader( $card ) );
		remove_filter( 'plume_draft_view_enabled', '__return_false' );
	}

	public function test_apply_update_saves_the_page_once_with_a_revision(): void {
		$id     = $this->page( [ 'post_date' => '2026-01-05 09:00:00' ] );
		$before = get_post( $id );
		$change = $this->keep( $id );

		$response = $this->rest_do( 'POST', "/plume/v1/page-changes/{$id}/save", [ 'change' => $change ] );

		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$this->assertSame( 'applied', $response->get_data()['state'] );
		$this->assertSame( get_permalink( $id ), $response->get_data()['view_url'] );
		clean_post_cache( $id );
		$after = get_post( $id );
		$this->assertStringContainsString( '<p>One week notice.</p>', $after->post_content );
		$this->assertStringContainsString( '[plume_test_form]', $after->post_content );
		$this->assertSame( $before->post_status, $after->post_status );
		$this->assertSame( $before->post_date, $after->post_date );
		$this->assertNotEmpty( wp_get_post_revisions( $id ) );

		$again = $this->rest_do( 'POST', "/plume/v1/page-changes/{$id}/save", [ 'change' => $change ] );
		$this->assertSame( 410, $again->get_status() );
		$this->assertSame( [], $this->asked, 'Applying asks no model.' );
	}

	/**
	 * @dataProvider refusals
	 */
	public function test_apply_update_refuses_and_saves_nothing( string $case, string $code, int $status ): void {
		$id = $this->page();
		if ( 'filtered saves' === $case ) {
			// Code an administrator saved, which this person's save would strip.
			kses_remove_filters();
			wp_update_post(
				[
					'ID'           => $id,
					'post_content' => wp_slash( get_post( $id )->post_content . "\n\n<!-- wp:html -->\n<iframe src=\"https://example.com/map\"></iframe>\n<!-- /wp:html -->" ),
				]
			);
			kses_init();
		}
		$change = $this->keep( $id );
		match ( $case ) {
			'saved elsewhere' => wp_update_post(
				[
					'ID'           => $id,
					'post_content' => wp_slash( self::HEADING ),
				]
			),
			'locked'          => update_post_meta( $id, '_edit_lock', time() . ':' . self::$editor_user_id ),
			'unsaved work'    => wp_create_post_autosave(
				[
					'post_ID'      => $id,
					'post_type'    => 'page',
					'post_title'   => 'Cakes',
					'post_content' => wp_slash( self::NOTICE ),
					'post_excerpt' => '',
				]
			),
			'never'           => ToolPermissions::set( ToolPermissions::PUBLISH_POST, ToolPermissions::MODE_NEVER ),
			'no publishing'   => ( new \WP_User( $this->editor ) )->add_cap( 'publish_pages', false ),
			'filtered saves'  => ( new \WP_User( $this->editor ) )->add_cap( 'unfiltered_html', false ),
		};
		if ( 'unsaved work' === $case ) {
			// Newer than the page, as an autosave from an open editor is.
			global $wpdb;
			$wpdb->update( $wpdb->posts, [ 'post_modified_gmt' => '2020-01-01 00:00:00' ], [ 'ID' => $id ] );
			clean_post_cache( $id );
		}
		// The capabilities are read afresh.
		wp_set_current_user( 0 );
		wp_set_current_user( $this->editor );
		clean_post_cache( $id );
		$before = get_post( $id )->post_content;

		$response = $this->rest_do( 'POST', "/plume/v1/page-changes/{$id}/save", [ 'change' => $change ] );

		$this->assertSame( $status, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$this->assertSame( $code, $response->get_data()['code'] );
		clean_post_cache( $id );
		$this->assertSame( $before, get_post( $id )->post_content );
	}

	public static function refusals(): array {
		return [
			'saved elsewhere since'    => [ 'saved elsewhere', 'plume_page_moved_on', 409 ],
			'open by someone else'     => [ 'locked', 'plume_page_locked', 409 ],
			'unsaved work in editor'   => [ 'unsaved work', 'plume_page_unsaved', 409 ],
			'changing pages is never'  => [ 'never', 'plume_page_switched_off', 409 ],
			'no right to publish'      => [ 'no publishing', 'plume_page_forbidden', 403 ],
			'saving would change more' => [ 'filtered saves', 'plume_page_would_alter', 409 ],
		];
	}

	public function test_discard_forgets_the_change(): void {
		$id     = $this->page();
		$change = $this->keep( $id );
		$other  = self::factory()->user->create( [ 'role' => 'editor' ] );

		wp_set_current_user( $other );
		$this->assertSame( 410, $this->rest_do( 'POST', "/plume/v1/page-changes/{$id}/discard", [ 'change' => $change ] )->get_status() );

		wp_set_current_user( $this->editor );
		$response = $this->rest_do( 'POST', "/plume/v1/page-changes/{$id}/discard", [ 'change' => $change ] );
		$this->assertSame( 'discarded', $response->get_data()['state'] );
		$this->assertSame( 410, $this->rest_do( 'POST', "/plume/v1/page-changes/{$id}/save", [ 'change' => $change ] )->get_status() );
		$this->assertStringContainsString( 'Two days notice.', get_post( $id )->post_content );
	}

	public function test_nothing_is_saved_while_another_request_holds_the_change(): void {
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		$id     = $this->page();
		$before = get_post( $id )->post_content;
		$change = $this->keep( $id );

		// Another approval of this person's, then another save of this page.
		foreach ( [ "plume_page_change_review_{$this->editor}", "plume_page_change_page_{$id}" ] as $lock ) {
			$this->assertTrue( \WP_Upgrader::create_lock( $lock, MINUTE_IN_SECONDS ) );
			$response = $this->rest_do( 'POST', "/plume/v1/page-changes/{$id}/save", [ 'change' => $change ] );
			\WP_Upgrader::release_lock( $lock );

			$this->assertSame( 'plume_page_busy', $response->get_data()['code'] );
		}
		clean_post_cache( $id );
		$this->assertSame( $before, get_post( $id )->post_content );
	}

	public function test_saving_another_apps_suggestion_counts_it_as_approved(): void {
		add_filter( 'plume_telemetry_enabled', '__return_true' );
		update_option( Telemetry::OPTION_CONSENT, Consent::YES );
		delete_option( Telemetry::OPTION_STATE );
		Telemetry::refresh();
		$id     = $this->page();
		$change = $this->keep( $id );
		KeptChange::update( $change, [ 'outside' => true ] + KeptChange::find( $change, $this->editor, $id ) );

		$this->rest_do( 'POST', "/plume/v1/page-changes/{$id}/save", [ 'change' => $change ] );
		Telemetry::persist();
		$counted = array_values(
			array_filter(
				get_option( Telemetry::OPTION_STATE )['queue'],
				static fn( array $event ): bool => 'suggestion_approved' === $event['name']
			)
		);

		remove_filter( 'plume_telemetry_enabled', '__return_true' );
		delete_option( Telemetry::OPTION_CONSENT );
		Telemetry::refresh();
		$this->assertCount( 1, $counted );
		$this->assertSame( 'plume', $counted[0]['where'] );
	}

	/**
	 * A published page with a heading, a paragraph and a contact form.
	 *
	 * @param array<string, mixed> $args Overrides.
	 */
	private function page( array $args = [] ): int {
		$id           = self::factory()->post->create(
			$args + [
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_title'   => 'Cakes',
				'post_author'  => $this->editor,
				'post_content' => wp_slash( self::HEADING . "\n\n" . self::NOTICE . "\n\n" . self::FORM ),
			]
		);
		$this->made[] = $id;

		return $id;
	}

	/**
	 * Keep a change to the page's paragraph, as a chat does.
	 *
	 * @param int                              $id      Page.
	 * @param array<int, array<string, mixed>> $changes The list.
	 * @return string Its ID.
	 */
	private function keep( int $id, array $changes = [ self::CHANGE ] ): string {
		$kept = PageChangeRequest::for_current_user()->propose_list(
			$id,
			ToolExecutor::post_version( get_post( $id ) ),
			[
				'changes' => $changes,
				'answer'  => 'Done.',
			]
		);
		$this->assertIsArray( $kept, is_wp_error( $kept ) ? $kept->get_error_message() : '' );

		return $kept['change'];
	}

	/**
	 * What the front end draws at an address, or '' when it draws the site as usual.
	 *
	 * @param string $url Address.
	 */
	private function shown( string $url ): string {
		$this->go_to( $url );
		if ( ! is_page() ) {
			return '';
		}
		ob_start();
		the_content();

		return (string) ob_get_clean();
	}
}
