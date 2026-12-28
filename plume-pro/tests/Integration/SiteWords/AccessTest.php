<?php
/**
 * Integration tests: who may change a detail, the preview, the chat tool and what is kept.
 *
 * @package Plume\Pro\Tests\Integration
 */

declare( strict_types=1 );

namespace Plume\Pro\Tests\Integration\SiteWords;

use Plume\Extension\Content;
use Plume\Pro\SiteWords\ChatTool;
use Plume\Pro\SiteWords\Review;
use Plume\Pro\SiteWords\SiteWords;
use Plume\Pro\SiteWords\WordsPreview;
use Plume\Pro\SiteWords\WordsState;
use Plume\Pro\SiteWords\WordsStore;

/**
 * Against real WordPress.
 *
 * @group integration
 */
class AccessTest extends WordsTestCase {

	private function rest( string $method, string $path, array $params = [] ): \WP_REST_Response {
		$request = new \WP_REST_Request( $method, '/plume-pro/v1/site-words' . $path );
		$request->set_body_params( $params );

		return rest_get_server()->dispatch( $request );
	}

	private function find(): \WP_REST_Response {
		return $this->rest(
			'POST',
			'/find',
			[
				'kind' => 'address',
				'old'  => self::OLD,
				'new'  => self::NEW,
			]
		);
	}

	public function test_an_author_reaches_nothing(): void {
		$this->planted( 'Orders', [ 'Collect from 14 Mill Lane.' ] );
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'author' ] ) );

		$this->assertSame( 403, $this->rest( 'GET', '' )->get_status() );
		$this->assertSame( 403, $this->find()->get_status() );
		$this->assertNull( WordsStore::review() );
	}

	public function test_an_editor_may_look_and_change(): void {
		$this->planted( 'Orders', [ 'Collect from 14 Mill Lane.' ] );
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );

		$found = $this->find();

		$this->assertSame( 200, $found->get_status() );
		$this->assertSame( 'review', $found->get_data()['step'] );
		$this->assertSame( 'no-store', $found->get_headers()['Cache-Control'] );
	}

	public function test_without_a_licence_nothing_new_is_looked_for_but_a_change_can_be_put_back(): void {
		$id = $this->planted( 'Orders', [ 'Collect from 14 Mill Lane.' ] );
		$this->change( $this->reviewed() );
		SiteWords::check_licence_with( static fn(): bool => false );

		$this->assertSame( 403, $this->find()->get_status() );
		$view = $this->rest( 'GET', '' )->get_data();
		$this->assertSame( 'licence', $view['blocked']['code'] );
		$back = $this->rest( 'POST', '/put-back', [ 'id' => $view['record']['id'] ] );

		$this->assertSame( 200, $back->get_status() );
		$this->assertStringContainsString( '14 Mill Lane', get_post( $id )->post_content );
	}

	public function test_another_persons_review_shows_who_has_it_and_no_words(): void {
		$this->planted( 'Orders', [ 'Collect from 14 Mill Lane.' ] );
		$this->reviewed();
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );

		$view = WordsState::view();

		$this->assertSame( 'other', $view['step'] );
		$this->assertArrayNotHasKey( 'rows', $view );
		$this->assertArrayNotHasKey( 'from', $view );
		$this->assertStringNotContainsString( 'Mill Lane', (string) wp_json_encode( $view ) );
		$found = $this->find();
		$this->assertSame( 403, $found->get_status() );
		$this->assertSame( 'plume_words_other', $found->get_data()['code'] );
	}

	public function test_the_preview_shows_the_new_words_and_saves_nothing(): void {
		$id = $this->planted( 'Orders', [ 'Collect from 14 Mill Lane.' ] );
		update_option( 'blogdescription', 'Bakery at 14 Mill Lane' );
		$view   = $this->reviewed();
		$review = WordsStore::review();
		$row    = array_values( array_filter( $view['rows'], static fn( array $row ): bool => 'Orders' === $row['title'] ) )[0];
		$query  = [];
		wp_parse_str( (string) wp_parse_url( WordsPreview::url( $review['id'] ), PHP_URL_QUERY ), $query );
		$_GET = $query + [
			WordsPreview::QUERY => $row['item'],
			'plume_on'          => implode( ',', self::ticked( $view ) ),
		];

		WordsPreview::serve( new \WP() );
		$_GET  = [];
		$query = new \WP_Query( [ 'p' => $id ] );

		$this->assertSame( 'Bakery at 3 Station Road', get_option( 'blogdescription' ) );
		$this->assertStringContainsString( '3 Station Road', $query->posts[0]->post_content );
		global $wpdb;
		$this->assertStringContainsString( '14 Mill Lane', $wpdb->get_var( $wpdb->prepare( "SELECT post_content FROM {$wpdb->posts} WHERE ID = %d", $id ) ) );
		$this->assertStringContainsString( '14 Mill Lane', $wpdb->get_var( "SELECT option_value FROM {$wpdb->options} WHERE option_name = 'blogdescription'" ) );
	}

	public function test_the_preview_is_not_served_to_somebody_else(): void {
		$this->planted( 'Orders', [ 'Collect from 14 Mill Lane.' ] );
		update_option( 'blogdescription', 'Bakery at 14 Mill Lane' );
		$view   = $this->reviewed();
		$review = WordsStore::review();
		$query  = [];
		wp_parse_str( (string) wp_parse_url( WordsPreview::url( $review['id'] ), PHP_URL_QUERY ), $query );
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$_GET = $query + [
			WordsPreview::QUERY => $view['rows'][0]['item'],
			'plume_on'          => implode( ',', self::ticked( $view ) ),
		];

		WordsPreview::serve( new \WP() );
		$_GET = [];

		$this->assertSame( 'Bakery at 14 Mill Lane', get_option( 'blogdescription' ) );
	}

	public function test_saying_it_in_chat_shows_a_card_and_changes_nothing(): void {
		$id = $this->planted( 'Orders', [ 'Collect from 14 Mill Lane.' ] );
		add_filter( 'plume_streaming_enabled', '__return_false' );
		$this->say( 'We have moved from 14 Mill Lane to 3 Station Road.', [
			'kind' => 'address',
			'old'  => '14 Mill Lane',
			'new'  => '3 Station Road',
		] );

		$review = WordsStore::review();
		$this->assertSame( '3 Station Road', $review['to'] );
		$this->assertStringContainsString( '14 Mill Lane', get_post( $id )->post_content );
	}

	public function test_a_new_detail_the_person_never_typed_is_asked_for(): void {
		$this->planted( 'Orders', [ 'Collect from 14 Mill Lane.' ] );
		add_filter( 'plume_streaming_enabled', '__return_false' );

		$this->say( 'We have moved.', [
			'kind' => 'address',
			'old'  => '14 Mill Lane',
			'new'  => '9 Elsewhere Street',
		] );

		$review = WordsStore::review();
		$this->assertSame( '', $review['to'] );
		$this->assertSame( 'ask', $review['step'] );
	}

	/**
	 * One chat message, with the AI asking for the tool.
	 *
	 * @param array<string, string> $arguments What the AI passes to the tool.
	 */
	private function say( string $message, array $arguments ): void {
		// Abilities are registered once a process, and an earlier test may have done that unlicensed.
		if ( ! wp_has_ability( 'plume-pro/change-contact-detail' ) ) {
			global $wp_current_filter;
			$wp_current_filter[] = 'wp_abilities_api_init';
			ChatTool::register();
			array_pop( $wp_current_filter );
		}
		$calls = 0;
		add_filter(
			'pre_http_request',
			static function ( $preempt, array $args, string $url ) use ( &$calls, $arguments ) {
				if ( ! str_ends_with( $url, '/v1/chat' ) ) {
					return $preempt;
				}
				$reply = 1 === ++$calls
					? [
						'tool_calls' => [
							[
								'id'        => 'call_1',
								'name'      => ChatTool::TOOL,
								'arguments' => $arguments,
							],
						],
					]
					: [ 'content' => 'Done.' ];

				return [
					'headers'  => [ 'content-type' => 'application/json' ],
					'body'     => (string) wp_json_encode( $reply ),
					'response' => [
						'code'    => 200,
						'message' => 'OK',
					],
					'cookies'  => [],
				];
			},
			20,
			3
		);
		$create = new \WP_REST_Request( 'POST', '/plume/v1/conversations' );
		$create->set_body_params( [ 'title' => 'Moved' ] );
		$conversation = (int) rest_get_server()->dispatch( $create )->get_data()['id'];
		$send         = new \WP_REST_Request( 'POST', "/plume/v1/conversations/{$conversation}/messages" );
		$send->set_body_params( [ 'content' => $message ] );
		$reply = rest_get_server()->dispatch( $send );

		$this->assertSame( 200, $reply->get_status(), (string) wp_json_encode( $reply->get_data() ) );
		$this->assertSame( SiteWords::url(), $reply->get_data()['link_card']['url'] ?? null, (string) wp_json_encode( $reply->get_data() ) );
		$this->assertSame( 1, $calls );
	}

	public function test_what_is_too_old_is_removed_and_the_daily_job_stops(): void {
		$this->planted( 'Orders', [ 'Collect from 14 Mill Lane.' ] );
		$this->change( $this->reviewed() );
		$this->assertNotFalse( wp_next_scheduled( WordsStore::PRUNE_HOOK ) );
		foreach ( [ WordsStore::REVIEW, WordsStore::RECORDS ] as $option ) {
			$value = get_option( $option );
			if ( WordsStore::REVIEW === $option && is_array( $value ) ) {
				$value['created'] = time() - 91 * DAY_IN_SECONDS;
			} else {
				foreach ( $value as &$record ) {
					$record['created'] = time() - 91 * DAY_IN_SECONDS;
				}
				unset( $record );
			}
			update_option( $option, $value, false );
		}

		WordsStore::prune();

		$this->assertFalse( get_option( WordsStore::REVIEW ) );
		$this->assertEmpty( get_option( WordsStore::RECORDS ) );
		$this->assertFalse( wp_next_scheduled( WordsStore::PRUNE_HOOK ) );
	}
}
