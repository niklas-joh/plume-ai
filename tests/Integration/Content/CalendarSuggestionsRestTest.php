<?php
/**
 * Integration tests for POST /plume/v1/calendar/suggestions.
 *
 * @package Plume\Tests\Integration\Content
 */

declare( strict_types=1 );

namespace Plume\Tests\Integration\Content;

use Plume\Tests\Integration\IntegrationTestCase;

/**
 * Who may ask for ideas, and that a full fortnight asks no provider.
 *
 * The provider call itself is covered by the unit tests, which use a fake provider.
 *
 * @since NEXT_VERSION
 */
class CalendarSuggestionsRestTest extends IntegrationTestCase {

	private const ROUTE = '/plume/v1/calendar/suggestions';

	/**
	 * Start with no posts, so only what a test adds counts as booked.
	 *
	 * @return void
	 */
	public function setUp(): void {
		parent::setUp();

		global $wpdb;
		// Inside the per-test transaction, so the default install content comes back afterwards.
		$wpdb->query( "DELETE FROM {$wpdb->posts} WHERE post_type = 'post'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		delete_transient( 'plume_calendar_suggest_' . self::$editor_user_id );
	}

	/**
	 * Subscribers get 403 and logged-out requests 401.
	 *
	 * @return void
	 */
	public function test_permissions(): void {
		wp_set_current_user( self::$subscriber_user_id );
		$this->assertSame( 403, $this->rest_do( 'POST', self::ROUTE )->get_status() );

		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->rest_do( 'POST', self::ROUTE )->get_status() );
	}

	/**
	 * The route only answers POST.
	 *
	 * @return void
	 */
	public function test_a_get_request_is_refused(): void {
		wp_set_current_user( self::$editor_user_id );

		$this->assertSame( 404, $this->rest_do( 'GET', self::ROUTE )->get_status() );
	}

	/**
	 * A user who may not publish cannot ask, so nobody spends credits on ideas they could not use.
	 *
	 * @return void
	 */
	public function test_a_contributor_is_refused(): void {
		$contributor = self::factory()->user->create( [ 'role' => 'contributor' ] );
		wp_set_current_user( $contributor );

		$this->assertSame( 403, $this->rest_do( 'POST', self::ROUTE )->get_status() );
	}

	/**
	 * With a post on every day of the next two weeks there is nothing to suggest, and no provider is asked.
	 *
	 * @return void
	 */
	public function test_a_full_fortnight_returns_no_ideas_without_calling_a_provider(): void {
		$asked = 0;
		add_filter(
			'pre_http_request',
			static function ( $pre ) use ( &$asked ) {
				++$asked;
				return $pre;
			}
		);

		$tomorrow = ( new \DateTimeImmutable( 'now', wp_timezone() ) )->modify( '+1 day' )->setTime( 12, 0 );
		for ( $i = 0; $i < 14; $i++ ) {
			$when = $tomorrow->modify( "+{$i} days" );
			self::factory()->post->create(
				[
					'post_status'   => 'future',
					'post_date'     => $when->format( 'Y-m-d H:i:s' ),
					'post_date_gmt' => get_gmt_from_date( $when->format( 'Y-m-d H:i:s' ) ),
				]
			);
		}

		wp_set_current_user( self::$editor_user_id );
		$response = $this->rest_do( 'POST', self::ROUTE );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( [ 'suggestions' => [] ], $response->get_data() );
		$this->assertSame( 0, $asked );
	}
}
