<?php
/**
 * Integration tests for adjusting a suggestion from another AI app and hearing what became of it.
 *
 * @package Plume\Tests\Integration\Tools
 */

declare( strict_types=1 );

namespace Plume\Tests\Integration\Tools;

use Plume\DB\ConversationStore;
use Plume\DB\Schema;
use Plume\Modules\Chat\ChatPostActions;
use Plume\Modules\Chat\TurnPersister;
use Plume\PageEdit\EditCard;
use Plume\PageEdit\ElementorCopy;
use Plume\PageEdit\ElementorPage;
use Plume\PageEdit\KeptChange;
use Plume\Telemetry\Consent;
use Plume\Telemetry\Telemetry;
use Plume\Tests\Integration\IntegrationTestCase;
use Plume\Tools\OutsideServer;
use Plume\Tools\OutsideSuggestion;
use Plume\Tools\ToolPermissions;

/**
 * Tests OutsideSuggestion and the replaces argument of OutsideServer.
 *
 * @since NEXT_VERSION
 */
class OutsideSuggestionTest extends IntegrationTestCase {

	private const PAGE = "<!-- wp:heading -->\n<h2 class=\"wp-block-heading\">Opening hours</h2>\n<!-- /wp:heading -->\n\n<!-- wp:paragraph -->\n<p>Monday to Friday.</p>\n<!-- /wp:paragraph -->";

	private const POST = [
		'title'   => 'Autumn menu',
		'content' => 'Soup is back.',
	];

	/**
	 * The person whose password the app holds.
	 *
	 * @var int
	 */
	private int $admin;

	/**
	 * Sign in an administrator, as their browser and their app.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		Schema::create_tables();
		$this->admin = self::factory()->user->create( [ 'role' => 'administrator' ] );
		wp_set_current_user( $this->admin );
		ToolPermissions::set( ToolPermissions::CREATE_POST, ToolPermissions::MODE_ASK );
		ToolPermissions::set( ToolPermissions::UPDATE_POST, ToolPermissions::MODE_ASK );
		ToolPermissions::set( ToolPermissions::PUBLISH_POST, ToolPermissions::MODE_ASK );
		$_COOKIE[ LOGGED_IN_COOKIE ] = wp_generate_auth_cookie( $this->admin, time() + HOUR_IN_SECONDS, 'logged_in' );
	}

	/**
	 * Forget the sign-ins these tests set.
	 *
	 * @return void
	 */
	public function tear_down(): void {
		unset( $_COOKIE[ LOGGED_IN_COOKIE ], $GLOBALS['wp_rest_application_password_uuid'] );
		parent::tear_down();
	}

	/**
	 * A newer version lands in the same chat, and the one before it can no longer be approved.
	 *
	 * @return void
	 */
	public function test_an_adjusted_post_stays_in_its_chat_and_the_old_version_is_gone(): void {
		$first  = $this->suggest( 'plan_post', self::POST );
		$second = $this->suggest(
			'plan_post',
			[
				'content'  => 'Soup and bread are back.',
				'replaces' => $first['suggestion'],
			] + self::POST
		);

		$this->assertSame( $first['suggestion'], $second['suggestion'] );
		$this->assertNotSame( $first['version'], $second['version'] );
		$this->assertStringContainsString( 'Soup and bread are back.', $second['content'] );
		$this->assertCount( 1, ( new ConversationStore() )->list_for_user( $this->admin ) );
		$this->assertStringContainsString( 'has adjusted this', ( new ConversationStore() )->get_messages( $second['suggestion'] )[1]['content'] );
		$this->assertSame( $second['version'], get_transient( TurnPersister::conv_pending_plan_key( $this->admin, $second['suggestion'] ) ) );
		$this->assertSame( 404, $this->approve( $first['version'] )->get_status() );
		$this->assertSame( 200, $this->approve( $second['version'] )->get_status() );
	}

	/**
	 * Adjustments have a limit of their own and leave the day's suggestions alone.
	 *
	 * @return void
	 */
	public function test_the_hundred_and_first_adjustment_of_a_day_is_refused(): void {
		$first = $this->suggest( 'plan_post', self::POST );
		update_user_meta(
			$this->admin,
			'plume_outside_today',
			[
				'day'      => wp_date( 'Y-m-d' ),
				'made'     => 20,
				'adjusted' => 99,
			]
		);

		$last    = $this->suggest( 'plan_post', [ 'replaces' => $first['suggestion'] ] + self::POST );
		$refused = OutsideServer::call( 'plan_post', [ 'replaces' => $first['suggestion'] ] + self::POST );

		$this->assertStringContainsString( 'No more suggestions can be adjusted', $refused->get_error_message() );
		$this->assertSame( 20, get_user_meta( $this->admin, 'plume_outside_today', true )['made'] );
		$this->assertSame( 200, $this->approve( $last['version'] )->get_status() );
	}

	/**
	 * Only the person's own waiting suggestion, from the same app, tool and post, can be replaced.
	 * A refusal leaves what waits as it was.
	 *
	 * @return void
	 */
	public function test_what_is_not_this_apps_waiting_suggestion_cannot_be_adjusted(): void {
		$first  = $this->suggest( 'plan_post', self::POST );
		$again  = [ 'replaces' => $first['suggestion'] ] + self::POST;
		$reason = fn( string $tool, array $args ): string => OutsideServer::call( $tool, $args )->get_error_message();
		$own    = ( new ConversationStore() )->create( 'Made in Plume' );

		$this->assertStringContainsString( 'no suggestion from this app', $reason( 'plan_post', [ 'replaces' => $own ] + self::POST ) );

		$GLOBALS['wp_rest_application_password_uuid'] = 'another-app';
		$this->assertStringContainsString( 'no suggestion from this app', $reason( 'plan_post', $again ) );
		unset( $GLOBALS['wp_rest_application_password_uuid'] );

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$this->assertStringContainsString( 'no suggestion from this app', $reason( 'plan_post', $again ) );
		$this->assertArrayHasKey( 'error', (array) $this->check_or_error( $first['suggestion'] ) );
		wp_set_current_user( $this->admin );

		$post = self::factory()->post->create(
			[
				'post_author'  => $this->admin,
				'post_content' => 'Old words.',
			]
		);
		$read = OutsideServer::call(
			'get_post_content',
			[
				'post_id'  => $post,
				'for_edit' => true,
			]
		);
		$this->assertStringContainsString(
			'same post or page',
			$reason(
				'plan_update',
				[
					'post_id'      => $post,
					'changes'      => 'New words.',
					'content'      => 'New words.',
					'base_version' => $read['base_version'],
					'replaces'     => $first['suggestion'],
				]
			)
		);

		// A newer version that is refused on its own account leaves the old one waiting.
		$this->assertInstanceOf( \WP_Error::class, OutsideServer::call( 'plan_post', [ 'content' => '<!-- wp:rss {"feedURL":"https://example.com/feed"} /-->' ] + $again ) );
		$this->assertSame( 'waiting', $this->check( $first['suggestion'] )['status'] );

		$this->assertSame( 200, $this->approve( $first['version'] )->get_status() );
		$this->assertStringContainsString( 'approved already', $reason( 'plan_post', $again ) );

		$lapsed = $this->suggest( 'plan_post', self::POST );
		delete_transient( "plume_plan_{$this->admin}_{$lapsed['version']}" );
		$this->assertStringContainsString( 'no longer waits', $reason( 'plan_post', [ 'replaces' => $lapsed['suggestion'] ] + self::POST ) );
	}

	/**
	 * A new post is waiting, then replaced, then approved, with where to find it.
	 *
	 * @return void
	 */
	public function test_a_new_post_says_waiting_replaced_and_approved(): void {
		$first  = $this->suggest( 'plan_post', self::POST );
		$second = $this->suggest( 'plan_post', [ 'replaces' => $first['suggestion'] ] + self::POST );

		$waiting = $this->check( $first['suggestion'] );
		$this->assertSame( 'waiting', $waiting['status'] );
		$this->assertSame( $second['version'], $waiting['version'] );
		$this->assertGreaterThan( 0, $waiting['minutes_left'] );
		$this->assertSame( 'replaced', $this->check( $first['suggestion'], $first['version'] )['status'] );

		$request = new \WP_REST_Request( 'POST', "/plume/v1/plans/{$second['version']}/execute" );
		$request->set_param( 'status', 'publish' );
		$this->assertSame( 200, rest_do_request( $request )->get_status() );

		$approved = $this->check( $first['suggestion'] );
		$this->assertSame( 'approved', $approved['status'] );
		$this->assertSame( 'publish', $approved['post_status'] );
		$this->assertStringStartsWith( home_url(), $approved['url'] );
	}

	/**
	 * A discarded suggestion, or one whose chat is gone, is no longer waiting.
	 *
	 * @return void
	 */
	public function test_a_discarded_or_deleted_suggestion_is_no_longer_waiting(): void {
		$first = $this->suggest( 'plan_post', self::POST );

		$this->assertSame( 204, rest_do_request( new \WP_REST_Request( 'DELETE', "/plume/v1/plans/{$first['version']}" ) )->get_status() );
		$this->assertSame( 'not_waiting', $this->check( $first['suggestion'] )['status'] );

		( new ConversationStore() )->delete( $first['suggestion'] );
		$this->assertStringContainsString( 'no suggestion of yours', $this->check_or_error( $first['suggestion'] )['error'] );
	}

	/**
	 * A suggestion the person has had Plume's chat rewrite is theirs to finish there.
	 *
	 * @return void
	 */
	public function test_a_suggestion_changed_in_plume_is_left_to_the_person(): void {
		$first = $this->suggest( 'plan_post', self::POST );
		set_transient(
			"plume_plan_{$this->admin}_0a0a0a0a",
			[
				'id'        => '0a0a0a0a',
				'plan_type' => 'create',
			],
			HOUR_IN_SECONDS
		);
		set_transient( TurnPersister::conv_pending_plan_key( $this->admin, $first['suggestion'] ), '0a0a0a0a', HOUR_IN_SECONDS );

		$this->assertSame( 'replaced', $this->check( $first['suggestion'] )['status'] );
		$this->assertStringContainsString( 'changed that suggestion in Plume', OutsideServer::call( 'plan_post', [ 'replaces' => $first['suggestion'] ] + self::POST )->get_error_message() );
	}

	/**
	 * A change to a post is adjusted the same way, and stops waiting once the post is saved.
	 *
	 * @return void
	 */
	public function test_a_change_to_a_post_is_adjusted_and_lapses_when_the_post_is_saved(): void {
		$post = self::factory()->post->create(
			[
				'post_author'  => $this->admin,
				'post_content' => 'Old words.',
			]
		);
		$read = OutsideServer::call(
			'get_post_content',
			[
				'post_id'  => $post,
				'for_edit' => true,
			]
		);
		$args = [
			'post_id'      => $post,
			'changes'      => 'New words.',
			'content'      => 'New words.',
			'base_version' => $read['base_version'],
		];

		$first  = $this->suggest( 'plan_update', $args );
		$second = $this->suggest(
			'plan_update',
			[
				'content'  => 'Newer words.',
				'replaces' => $first['suggestion'],
			] + $args
		);
		$this->assertSame( 404, $this->approve( $first['version'] )->get_status() );
		$this->assertSame( 'waiting', $this->check( $second['suggestion'] )['status'] );

		wp_update_post(
			[
				'ID'           => $post,
				'post_content' => 'Typed by hand.',
			]
		);
		$this->assertSame( 'not_waiting', $this->check( $second['suggestion'] )['status'] );

		wp_trash_post( $post );
		$this->assertSame( 'not_waiting', $this->check( $second['suggestion'] )['status'] );
	}

	/**
	 * A change to a WordPress page is adjusted in the same chat. A later change the person asks
	 * Plume for, or saving the page, ends it for the app.
	 *
	 * @return void
	 */
	public function test_a_page_change_is_adjusted_and_followed(): void {
		$page  = self::factory()->post->create(
			[
				'post_type'    => 'page',
				'post_title'   => 'Visit',
				'post_author'  => $this->admin,
				'post_content' => self::PAGE,
			]
		);
		$parts = OutsideServer::call( 'get_page_parts', [ 'post_id' => $page ] );
		$args  = static fn( string $text ): array => [
			'post_id' => $page,
			'version' => $parts['version'],
			'changes' => [
				[
					'op'   => 'text',
					'part' => 2,
					'text' => $text,
				],
			],
		];

		$first  = $this->suggest( 'propose_page_changes', $args( 'Every day.' ) );
		$second = $this->suggest( 'propose_page_changes', [ 'replaces' => $first['suggestion'] ] + $args( 'Every weekday.' ) );

		$this->assertSame( $first['suggestion'], $second['suggestion'] );
		$this->assertNull( KeptChange::find( $first['version'], $this->admin, $page ) );
		$this->assertSame( 'waiting', $this->check( $second['suggestion'] )['status'] );

		$chats = new ConversationStore();
		$chats->add_message( $second['suggestion'], 'assistant', 'Done.', '', 0, [ EditCard::META_KEY => EditCard::make( $page, 'Visit', '' ) + [ 'change' => 'made-in-plume' ] ] );
		$this->assertSame( 'replaced', $this->check( $second['suggestion'] )['status'] );

		$third = $this->suggest( 'propose_page_changes', $args( 'Weekends too.' ) );
		wp_update_post(
			[
				'ID'           => $page,
				'post_content' => str_replace( 'Friday', 'Saturday', self::PAGE ),
			]
		);
		$this->assertSame( 'not_waiting', $this->check( $third['suggestion'] )['status'] );
	}

	/**
	 * Saving what Plume's chat proposed later in the same chat is not an approval of the app's version.
	 *
	 * @return void
	 */
	public function test_a_post_saved_from_a_later_reply_is_not_the_apps_suggestion(): void {
		$first = $this->suggest( 'plan_post', self::POST );
		$post  = self::factory()->post->create( [ 'post_author' => $this->admin ] );
		( new ConversationStore() )->add_message(
			$first['suggestion'],
			'assistant',
			'Done.',
			'',
			0,
			[ 'post_actions' => [ [ 'action' => ChatPostActions::POST_CREATED, 'post_id' => $post ] ] ]
		);

		$this->assertSame( 'replaced', $this->check( $first['suggestion'] )['status'] );
	}

	/**
	 * A change to an Elementor page is followed by what Plume keeps for it and what it published.
	 *
	 * @return void
	 */
	public function test_an_elementor_change_says_waiting_then_approved_and_can_be_forgotten(): void {
		$page = self::factory()->post->create(
			[
				'post_type'   => 'page',
				'post_author' => $this->admin,
			]
		);
		update_post_meta( $page, '_elementor_edit_mode', 'builder' );
		update_post_meta( $page, '_elementor_data', wp_slash( '[{"id":"a","settings":{"title":"Saved"}}]' ) );
		$change = KeptChange::keep( $this->admin, $page, [ 'fingerprint' => ElementorPage::fingerprint( $page ) ] );
		$chats  = new ConversationStore();
		$chat   = $chats->create( 'Another app: Home' );
		$chats->add_message(
			$chat,
			'assistant',
			'Suggested.',
			'',
			0,
			[
				OutsideSuggestion::META_KEY => [
					'version' => $change,
					'kind'    => 'page',
					'post'    => $page,
					'until'   => time() + HOUR_IN_SECONDS,
					'app'     => '',
				],
			]
		);

		$this->assertSame( 'waiting', $this->check( $chat )['status'] );
		OutsideSuggestion::forget( OutsideSuggestion::find( $chat, $this->admin ), $this->admin );
		$this->assertSame( 'not_waiting', $this->check( $chat )['status'] );

		// As ElementorCopy::publish() leaves it.
		add_post_meta(
			$page,
			ElementorCopy::BEFORE_META,
			[
				'post_id' => $page,
				'change'  => $change,
				'data'    => '[]',
				'hash'    => ElementorPage::fingerprint( $page ),
			]
		);
		$this->assertSame( 'approved', $this->check( $chat )['status'] );
	}

	/**
	 * A look at the review keeps the plan another hour, so a late approval is still seen.
	 *
	 * @return void
	 */
	public function test_an_approval_after_a_look_at_the_review_is_seen(): void {
		$post = self::factory()->post->create(
			[
				'post_author'  => $this->admin,
				'post_content' => 'Old words.',
			]
		);
		$read = OutsideServer::call(
			'get_post_content',
			[
				'post_id'  => $post,
				'for_edit' => true,
			]
		);
		$sent = $this->suggest(
			'plan_update',
			[
				'post_id'      => $post,
				'changes'      => 'New words.',
				'content'      => 'New words.',
				'base_version' => $read['base_version'],
			]
		);
		// Nearly run out.
		$link = "plume_plan_message_{$this->admin}_{$sent['version']}";
		set_transient( $link, get_transient( $link ), 1 );

		$this->assertSame( 200, rest_do_request( new \WP_REST_Request( 'POST', "/plume/v1/plans/{$sent['version']}/preview" ) )->get_status() );

		$this->assertGreaterThan( time() + 1, (int) get_option( "_transient_timeout_{$link}" ) );
	}

	/**
	 * An approval, a discard and an adjustment take turns, and each sees what the one before did.
	 *
	 * @return void
	 */
	public function test_what_waits_changes_one_request_at_a_time(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		$first = $this->suggest( 'plan_post', self::POST );
		$lock  = "plume_page_change_review_{$this->admin}";
		\WP_Upgrader::create_lock( $lock, 60 );

		$this->assertSame( 'plume_page_busy', $this->approve( $first['version'] )->get_data()['code'] );
		$this->assertSame( 'plume_page_busy', OutsideServer::call( 'plan_post', [ 'replaces' => $first['suggestion'] ] + self::POST )->get_error_code() );
		\WP_Upgrader::release_lock( $lock );

		// Another request takes the plan after this one has read it.
		$key = "plume_plan_{$this->admin}_{$first['version']}";
		$this->assertIsArray( get_transient( $key ) );
		$wpdb->delete( $wpdb->options, [ 'option_name' => "_transient_{$key}" ] );

		$this->assertSame( 404, $this->approve( $first['version'] )->get_status() );
	}

	/**
	 * With usage sharing on, approving an app's suggestion is counted once.
	 *
	 * @return void
	 */
	public function test_an_approved_suggestion_is_counted(): void {
		add_filter( 'plume_telemetry_enabled', '__return_true' );
		update_option( Telemetry::OPTION_CONSENT, Consent::YES );
		Telemetry::refresh();
		$first = $this->suggest( 'plan_post', self::POST );

		$this->approve( $first['version'] );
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
	 * Saving from Plume's chat is on record, so later edits of the page do not take it back.
	 *
	 * @return void
	 */
	public function test_a_page_change_saved_from_the_chat_is_approved(): void {
		[ $page, $first ] = $this->suggest_hours();

		$saved = $this->act_on_change( $page, 'save', [ 'change' => $first['version'] ] );

		$this->assertSame( 200, $saved->get_status() );
		$told = $this->check( $first['suggestion'] );
		$this->assertSame( 'approved', $told['status'] );
		$this->assertSame( 'publish', $told['post_status'] );

		$this->save_page( $page, self::PAGE );
		$this->assertSame( 'approved', $this->check( $first['suggestion'] )['status'] );
	}

	/**
	 * Opening a change in the editor saves nothing. The saved page says what happened next,
	 * whatever else the person edited along with it.
	 *
	 * @return void
	 */
	public function test_a_page_change_opened_in_the_editor_is_approved_once_saved(): void {
		[ $page, $first ] = $this->suggest_hours();

		$applied = $this->act_on_change(
			$page,
			'apply',
			[
				'change'   => $first['version'],
				'sections' => [
					"<!-- wp:heading -->\n<h2 class=\"wp-block-heading\">Opening hours</h2>\n<!-- /wp:heading -->",
					"<!-- wp:paragraph -->\n<p>Monday to Friday.</p>\n<!-- /wp:paragraph -->",
				],
				'title'    => 'Visit',
			]
		);

		$this->assertSame( 200, $applied->get_status() );
		$told = $this->check( $first['suggestion'] );
		$this->assertSame( 'not_waiting', $told['status'] );
		$this->assertStringContainsString( 'in the editor', $told['note'] );

		// Saved with something else changed, but not the suggested words.
		$this->save_page( $page, str_replace( 'Opening hours', 'When we open', self::PAGE ) );
		$this->assertSame( 'not_waiting', $this->check( $first['suggestion'] )['status'] );

		$this->save_page( $page, str_replace( [ 'Opening hours', 'Monday to Friday.' ], [ 'When we open', 'Every day.' ], self::PAGE ) );
		$this->assertSame( 'approved', $this->check( $first['suggestion'] )['status'] );
	}

	/**
	 * A change that reads the same before and after does not read as approved once the page is saved.
	 *
	 * @return void
	 */
	public function test_a_change_nobody_can_see_is_not_approved_by_a_page_save(): void {
		[ $page, $first ] = $this->suggest_hours();

		$kept = KeptChange::find( $first['version'], $this->admin, $page );
		$this->assertNotNull( $kept );
		// Identical before and after: there is nothing a saved page could show.
		OutsideSuggestion::note_opened( $kept, self::PAGE, self::PAGE );

		$this->save_page( $page, self::PAGE );
		$this->assertNotSame( 'approved', $this->check( $first['suggestion'] )['status'] );
	}

	/**
	 * Opening a post change in the editor saves nothing. The saved post says what happened
	 * next, whatever else the person edited along with it.
	 *
	 * @dataProvider posts_as_written
	 * @param string $content The post before the change.
	 * @return void
	 */
	public function test_a_post_change_opened_in_the_editor_is_approved_once_saved( string $content ): void {
		[ $post, $first ] = $this->suggest_words( $content, 'New words.' );

		$this->open_in_editor( $first['version'] );
		$this->assertSame( 'waiting', $this->check( $first['suggestion'] )['status'] );

		// Saved with something else changed, but not the suggested words.
		$this->save_page( $post, "<!-- wp:paragraph -->\n<p>Typed by hand.</p>\n<!-- /wp:paragraph -->" );
		$told = $this->check( $first['suggestion'] );
		$this->assertSame( 'not_waiting', $told['status'] );
		$this->assertStringContainsString( 'in the editor', $told['note'] );

		$this->save_page( $post, "<!-- wp:paragraph -->\n<p>New words.</p>\n<!-- /wp:paragraph -->\n\n<!-- wp:paragraph -->\n<p>And more.</p>\n<!-- /wp:paragraph -->" );
		$this->assertSame( 'approved', $this->check( $first['suggestion'] )['status'] );
	}

	/**
	 * A post written with blocks, and one from the classic editor.
	 *
	 * @return array<string, string[]>
	 */
	public static function posts_as_written(): array {
		return [
			'blocks'  => [ "<!-- wp:paragraph -->\n<p>Old words.</p>\n<!-- /wp:paragraph -->" ],
			'classic' => [ 'Old words.' ],
		];
	}

	/**
	 * The editor writes lists and quotes its own way when it saves, which still counts.
	 *
	 * @return void
	 */
	public function test_a_post_change_counts_however_the_editor_writes_its_blocks(): void {
		[ $post, $first ] = $this->suggest_words( 'Old words.', "- Leek & thyme\n\n> Quoted words" );

		$this->open_in_editor( $first['version'] );
		$this->save_page(
			$post,
			"<!-- wp:list -->\n<ul class=\"wp-block-list\"><!-- wp:list-item -->\n<li>Leek &amp; thyme</li>\n<!-- /wp:list-item --></ul>\n<!-- /wp:list -->\n\n<!-- wp:quote -->\n<blockquote class=\"wp-block-quote\"><!-- wp:paragraph -->\n<p>Quoted words</p>\n<!-- /wp:paragraph --></blockquote>\n<!-- /wp:quote -->"
		);

		$this->assertSame( 'approved', $this->check( $first['suggestion'] )['status'] );
	}

	/**
	 * A link is part of what was suggested, so the same words without it are not it.
	 *
	 * @return void
	 */
	public function test_a_suggested_link_counts_as_part_of_the_change(): void {
		[ $post, $first ] = $this->suggest_words( 'Book a table.', '[Book a table](https://example.test/book).' );

		$this->open_in_editor( $first['version'] );
		$this->save_page( $post, "<!-- wp:paragraph -->\n<p>Book a table.</p>\n<!-- /wp:paragraph -->\n\n<!-- wp:paragraph -->\n<p>Soon.</p>\n<!-- /wp:paragraph -->" );
		$this->assertSame( 'not_waiting', $this->check( $first['suggestion'] )['status'] );

		$this->save_page( $post, "<!-- wp:paragraph -->\n<p><a href=\"https://example.test/book\">Book a table</a>.</p>\n<!-- /wp:paragraph -->" );
		$this->assertSame( 'approved', $this->check( $first['suggestion'] )['status'] );
	}

	/**
	 * The classic editor saves paragraphs as blank lines, without their tags.
	 *
	 * @return void
	 */
	public function test_a_post_change_saved_by_the_classic_editor_is_approved(): void {
		[ $post, $first ] = $this->suggest_words( 'Old words.', "New words.\n\nMore words." );

		$this->open_in_editor( $first['version'] );
		$this->save_page( $post, "New words.\n\nMore words.\n\nOne of my own." );

		$this->assertSame( 'approved', $this->check( $first['suggestion'] )['status'] );
	}

	/**
	 * A change to the title and the words is not approved by the title alone.
	 *
	 * @return void
	 */
	public function test_saving_only_the_new_title_does_not_approve_new_words(): void {
		[ $post, $first ] = $this->suggest_words( 'Old words.', 'New words.', 'Fish & chips' );

		$this->open_in_editor( $first['version'] );
		wp_update_post(
			[
				'ID'         => $post,
				'post_title' => 'Fish & chips',
			]
		);

		$this->assertSame( 'not_waiting', $this->check( $first['suggestion'] )['status'] );
	}

	/**
	 * A new title alone is approved once the post is saved with it, whatever its words became.
	 *
	 * @return void
	 */
	public function test_a_new_title_opened_in_the_editor_is_approved_once_saved(): void {
		$content          = "<!-- wp:paragraph -->\n<p>Old words.</p>\n<!-- /wp:paragraph -->";
		[ $post, $first ] = $this->suggest_words( $content, 'Old words.', 'Fish & chips' );

		$this->open_in_editor( $first['version'] );
		$this->assertSame( 'waiting', $this->check( $first['suggestion'] )['status'] );

		wp_update_post(
			[
				'ID'         => $post,
				'post_title' => 'Another title',
			]
		);
		$this->assertSame( 'not_waiting', $this->check( $first['suggestion'] )['status'] );

		wp_update_post(
			[
				'ID'           => $post,
				'post_title'   => 'Fish &amp; chips',
				'post_content' => 'Typed by hand.',
			]
		);
		$this->assertSame( 'approved', $this->check( $first['suggestion'] )['status'] );
	}

	/**
	 * The current title sent back in another spelling is no change, so it says nothing
	 * about whether anything was saved.
	 *
	 * @return void
	 */
	public function test_the_same_title_written_another_way_is_not_approved_on_opening(): void {
		$content      = "<!-- wp:paragraph -->\n<p>Old words.</p>\n<!-- /wp:paragraph -->";
		[ , $first ]  = $this->suggest_words( $content, 'Old words.', 'Fish &amp; chips', [ 'post_title' => 'Fish & chips' ] );

		$this->open_in_editor( $first['version'] );

		$this->assertSame( 'waiting', $this->check( $first['suggestion'] )['status'] );
	}

	/**
	 * Looking at the review beside the chat hands nothing to the editor.
	 *
	 * @return void
	 */
	public function test_a_post_change_only_looked_at_is_not_approved_by_a_later_save(): void {
		[ $post, $first ] = $this->suggest_words( 'Old words.', 'New words.' );

		$looked = rest_do_request( new \WP_REST_Request( 'POST', "/plume/v1/plans/{$first['version']}/preview" ) );
		$this->assertSame( 200, $looked->get_status() );

		$this->save_page( $post, "<!-- wp:paragraph -->\n<p>New words.</p>\n<!-- /wp:paragraph -->" );
		$this->assertSame( 'not_waiting', $this->check( $first['suggestion'] )['status'] );
	}

	/**
	 * Suggest a change to a published post.
	 *
	 * @param string      $content The post before the change.
	 * @param string      $words   What the change gives as the whole body.
	 * @param string|null $title   A new title, if any.
	 * @param array       $fields  Anything else the post starts with.
	 * @return array{0: int, 1: array<string, mixed>} The post and what the app was told.
	 */
	private function suggest_words( string $content, string $words, ?string $title = null, array $fields = [] ): array {
		$post = self::factory()->post->create(
			$fields + [
				'post_author'  => $this->admin,
				'post_content' => $content,
			]
		);
		$read = OutsideServer::call(
			'get_post_content',
			[
				'post_id'  => $post,
				'for_edit' => true,
			]
		);

		return [
			$post,
			$this->suggest(
				'plan_update',
				[
					'post_id'      => $post,
					'changes'      => 'New words.',
					'content'      => $words,
					'base_version' => $read['base_version'],
				] + ( null === $title ? [] : [ 'new_title' => $title ] )
			),
		];
	}

	/**
	 * Hand a waiting post change to the editor, as "Open in editor" does.
	 *
	 * @param string $version The plan.
	 * @return void
	 */
	private function open_in_editor( string $version ): void {
		$request = new \WP_REST_Request( 'POST', "/plume/v1/plans/{$version}/preview" );
		$request->set_param( 'keep', true );
		$this->assertSame( 200, rest_do_request( $request )->get_status() );
	}

	/**
	 * Suggest new opening days for a published page.
	 *
	 * @return array{0: int, 1: array<string, mixed>} The page and what the app was told.
	 */
	private function suggest_hours(): array {
		$page  = self::factory()->post->create(
			[
				'post_type'    => 'page',
				'post_title'   => 'Visit',
				'post_author'  => $this->admin,
				'post_content' => self::PAGE,
			]
		);
		$parts = OutsideServer::call( 'get_page_parts', [ 'post_id' => $page ] );

		return [
			$page,
			$this->suggest(
				'propose_page_changes',
				[
					'post_id' => $page,
					'version' => $parts['version'],
					'changes' => [
						[
							'op'   => 'text',
							'part' => 2,
							'text' => 'Every day.',
						],
					],
				]
			),
		];
	}

	/**
	 * Act on a waiting page change as Plume's screens do.
	 *
	 * @param int                  $page Page.
	 * @param string               $act  `save` from the chat, or `apply` in the editor.
	 * @param array<string, mixed> $args Arguments.
	 * @return \WP_REST_Response
	 */
	private function act_on_change( int $page, string $act, array $args ): \WP_REST_Response {
		$request = new \WP_REST_Request( 'POST', "/plume/v1/page-changes/{$page}/{$act}" );
		$request->set_body_params( $args );

		return rest_do_request( $request );
	}

	/**
	 * Save a page as its editor would.
	 *
	 * @param int    $page    Page.
	 * @param string $content Its new content.
	 * @return void
	 */
	private function save_page( int $page, string $content ): void {
		wp_update_post(
			[
				'ID'           => $page,
				'post_content' => wp_slash( $content ),
			]
		);
	}

	/**
	 * Make a suggestion that is expected to be accepted.
	 *
	 * @param string               $tool Tool.
	 * @param array<string, mixed> $args Arguments.
	 * @return array<string, mixed>
	 */
	private function suggest( string $tool, array $args ): array {
		$result = OutsideServer::call( $tool, $args );
		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );

		return $result;
	}

	/**
	 * Ask what became of a suggestion.
	 *
	 * @param int    $number  The suggestion.
	 * @param string $version The version asked about, or '' for the newest.
	 * @return array<string, mixed>
	 */
	private function check( int $number, string $version = '' ): array {
		$result = $this->check_or_error( $number, $version );
		$this->assertArrayNotHasKey( 'error', $result );

		return $result;
	}

	/**
	 * As check(), and the reason when there is nothing to tell.
	 *
	 * @param int    $number  The suggestion.
	 * @param string $version The version asked about.
	 * @return array<string, mixed>
	 */
	private function check_or_error( int $number, string $version = '' ): array {
		$result = OutsideServer::call(
			'check_suggestion',
			[
				'suggestion' => $number,
				'version'    => $version,
			]
		);

		return is_wp_error( $result ) ? [ 'error' => $result->get_error_message() ] : $result;
	}

	/**
	 * Approve a waiting plan as the chat screen does.
	 *
	 * @param string $version The plan.
	 * @return \WP_REST_Response
	 */
	private function approve( string $version ): \WP_REST_Response {
		return rest_do_request( new \WP_REST_Request( 'POST', "/plume/v1/plans/{$version}/execute" ) );
	}
}
