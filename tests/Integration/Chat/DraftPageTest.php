<?php
/**
 * A new post draft seen through the site's own front end.
 *
 * @package Plume\Tests\Integration
 */

declare( strict_types=1 );

namespace Plume\Tests\Integration\Chat;

use Plume\Core\Access;
use Plume\Modules\Chat\DraftPage;
use Plume\Tests\Integration\IntegrationTestCase;
use Plume\Tools\ToolExecutor;
use Plume\Tools\ToolPermissions;
use Plume\Tools\ToolRegistry;

/**
 * The person whose draft it is sees it in the theme, and seeing it writes nothing.
 *
 * @since NEXT_VERSION
 */
class DraftPageTest extends IntegrationTestCase {

	private const CONTENT = "First part with a [link](https://example.com/more) and [gallery].\n\n## Second part\n\n- third part";

	public function setUp(): void {
		parent::setUp();
		// A chat message sent by an earlier class commits its transaction, so choices can stay.
		delete_option( ToolPermissions::OPTION );
		wp_set_current_user( self::$editor_user_id );
	}

	/**
	 * Stage a new post as the chat does.
	 *
	 * @param array<string, mixed> $args Overrides for plan_post.
	 * @return string Plan ID.
	 */
	private function stage( array $args = [] ): string {
		$plan = ( new ToolExecutor( new ToolRegistry() ) )->execute(
			'plan_post',
			$args + [
				'title'   => 'Fresh <b>bread</b> & "crust"',
				'content' => self::CONTENT,
			],
			get_current_user_id()
		);
		$this->assertArrayHasKey( 'id', $plan, (string) wp_json_encode( $plan ) );

		return $plan['id'];
	}

	/**
	 * @param string               $plan_id Plan.
	 * @param array<string, mixed> $params  Request parameters.
	 * @return array<string, mixed>
	 */
	private function preview( string $plan_id, array $params = [] ): array {
		$response = $this->rest_do( $params ? 'POST' : 'GET', "/plume/v1/plans/{$plan_id}/preview", $params );
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );

		return $response->get_data();
	}

	/**
	 * The address the front end would answer, built without asking whether it would.
	 *
	 * @param string $plan_id Plan.
	 * @return string
	 */
	private function address( string $plan_id ): string {
		return add_query_arg(
			[
				DraftPage::QUERY => $plan_id,
				'_wpnonce'       => wp_create_nonce( DraftPage::QUERY . '_' . $plan_id ),
			],
			home_url( '/' )
		);
	}

	private function assertDrawn( string $url ): void {
		$this->go_to( $url );
		$this->assertTrue( is_single() );
		$this->assertSame( 'plume-draft', get_post()->post_name );
	}

	private function assertNotDrawn( string $url ): void {
		$this->go_to( $url );
		$this->assertTrue( is_home() );
	}

	public function test_the_draft_is_drawn_as_a_single_post_and_nothing_is_written(): void {
		$view = $this->preview( $this->stage() );
		// WordPress notes things of its own on a theme's first view.
		$this->go_to( home_url( '/' ) );
		ob_start();
		do_action( 'wp_head' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hook.
		ob_end_clean();
		$writes = [];
		$record = static function ( string $query ) use ( &$writes ): string {
			if ( preg_match( '/^\s*(INSERT|UPDATE|DELETE|REPLACE)/i', $query ) ) {
				$writes[] = $query;
			}
			return $query;
		};
		add_filter( 'query', $record );

		$this->assertDrawn( $view['draft_url'] );
		$post = get_post();
		ob_start();
		the_content();
		$shown      = ob_get_clean();
		$title      = get_the_title();
		$categories = wp_list_pluck( get_the_category(), 'term_id' );
		ob_start();
		do_action( 'wp_head' );
		$head = ob_get_clean();
		remove_filter( 'query', $record );

		$this->assertSame( [], $writes );
		$this->assertStringContainsString( 'bread', $title );
		$this->assertStringNotContainsString( '<b>', $title );
		$this->assertStringContainsString( '<meta name="plume-draft" content="1">', $head );
		$this->assertSame( [ (int) get_option( 'default_category' ) ], $categories );
		$this->assertStringContainsString( '[gallery]', html_entity_decode( $shown ) );
		$this->assertCount( 3, $view['parts'] );
		foreach ( array_keys( $view['parts'] ) as $number ) {
			$this->assertStringContainsString( 'data-plume-part="' . $number . '"', $shown );
		}
		$this->assertSame(
			[
				[
					'text' => 'link',
					'url'  => 'https://example.com/more',
				],
			],
			$view['links']
		);
		$this->assertSame( [], $view['pictures'] );
		global $wpdb;
		$this->assertNull( $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE ID = %d", $post->ID ) ) );
	}

	public function test_the_review_names_every_address_and_picture(): void {
		$id      = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
		$picture = wp_get_attachment_url( $id );
		$view    = $this->preview( $this->stage( [ 'content' => "[![A field]({$picture})](https://example.com/field)" ] ) );

		$this->assertNotSame( '', $view['draft_url'] );
		$this->assertSame(
			[
				[
					'url' => $picture,
					'alt' => 'A field',
				],
			],
			$view['pictures']
		);
		$this->assertSame( 'https://example.com/field', $view['links'][0]['url'] );

		$video = $this->preview( $this->stage( [ 'content' => '<video poster="https://elsewhere.example/p.png"></video>' ] ) );
		$this->assertSame( '', $video['draft_url'] );
		$this->assertContains( 'https://elsewhere.example/p.png', wp_list_pluck( $video['links'], 'url' ) );
	}

	public function test_a_title_that_reads_as_hidden_characters_is_not_drawn(): void {
		$this->assertSame( '', $this->preview( $this->stage( [ 'title' => 'Bread &#8238;daerb' ] ) )['draft_url'] );
		$this->assertNotSame( '', $this->preview( $this->stage( [ 'title' => 'Bread &amp; butter' ] ) )['draft_url'] );
	}

	public function test_the_draft_carries_the_day_it_was_asked_for(): void {
		$plan_id = $this->stage();
		$url     = $this->preview( $plan_id )['draft_url'];
		$key     = ToolExecutor::plan_transient_key( get_current_user_id(), $plan_id );
		$day     = gmdate( 'Y-m-d', time() + WEEK_IN_SECONDS );
		set_transient( $key, [ 'suggested_date' => $day . 'T09:00' ] + get_transient( $key ), HOUR_IN_SECONDS );

		$this->assertDrawn( $url );

		$this->assertSame( $day . ' 09:00', get_the_date( 'Y-m-d H:i' ) );
	}

	public function test_comments_show_as_they_would_on_the_saved_post(): void {
		$url = $this->preview( $this->stage() )['draft_url'];

		foreach ( [ 'open', 'closed' ] as $status ) {
			update_option( 'default_comment_status', $status );
			$this->assertDrawn( $url );
			$this->assertSame( 'open' === $status, comments_open( get_post() ) );
		}
	}

	public function test_only_the_owner_of_the_plan_sees_it(): void {
		$plan_id = $this->stage();
		$url     = $this->preview( $plan_id )['draft_url'];

		$this->assertNotDrawn( add_query_arg( '_wpnonce', 'wrong', $url ) );

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$this->assertNotDrawn( $url );
		// Even with a link made for themselves.
		$this->assertNotDrawn( $this->address( $plan_id ) );

		wp_set_current_user( 0 );
		$this->assertNotDrawn( $url );
	}

	public function test_a_draft_that_is_not_plain_writing_has_no_address_and_is_not_drawn(): void {
		$plan_id = $this->stage( [ 'content' => 'Seen <span style="display:none">and not</span> <a href="https://example.com/x">x</a>.' ] );
		$view    = $this->preview( $plan_id );

		$this->assertSame( '', $view['draft_url'] );
		$this->assertSame( 'https://example.com/x', $view['links'][0]['url'] );
		$this->assertNotDrawn( $this->address( $plan_id ) );
	}

	public function test_the_off_switch_covers_the_address_and_the_page(): void {
		$plan_id = $this->stage();
		add_filter( 'plume_draft_view_enabled', '__return_false' );

		$this->assertSame( '', $this->preview( $plan_id )['draft_url'] );
		$this->assertNotDrawn( $this->address( $plan_id ) );
	}

	public function test_a_person_shut_out_of_plume_does_not_see_their_waiting_draft(): void {
		$plan_id = $this->stage();
		Access::set( 'administrator' );

		$this->assertNotDrawn( $this->address( $plan_id ) );
	}

	public function test_a_draft_that_may_no_longer_be_published_is_not_drawn(): void {
		$plan_id = $this->stage( [ 'status' => 'publish' ] );
		$this->assertDrawn( $this->address( $plan_id ) );

		ToolPermissions::set( ToolPermissions::PUBLISH_POST, ToolPermissions::MODE_NEVER );
		$this->assertNotDrawn( $this->address( $plan_id ) );
	}

	public function test_a_change_to_a_saved_post_is_never_drawn(): void {
		$post_id = self::factory()->post->create( [ 'post_author' => self::$editor_user_id ] );
		$plan    = ( new ToolExecutor( new ToolRegistry() ) )->execute(
			'plan_update',
			[
				'post_id'      => $post_id,
				'changes'      => 'Rewritten.',
				'base_version' => ToolExecutor::read_version( get_post( $post_id ) ),
				'content'      => 'New body.',
			],
			self::$editor_user_id
		);

		$this->assertArrayNotHasKey( 'draft_url', $this->preview( $plan['id'] ) );
		$this->assertNotDrawn( $this->address( $plan['id'] ) );
	}

	public function test_an_edited_text_has_no_theme_address(): void {
		$view = $this->preview( $this->stage(), [ 'content' => 'My own words.' ] );

		$this->assertSame( '', $view['draft_url'] );
		$this->assertStringContainsString( 'My own words.', $view['parts'][0] );
	}

	public function test_the_page_is_not_sent_without_its_headers(): void {
		if ( ! headers_sent() ) {
			$this->markTestSkipped( 'Needs headers_sent() to return true: only runs when output buffering is off and output has already been flushed.' );
		}

		$this->assertSame( '', DraftPage::send_headers( 'single.php' ) );
	}
}
