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

	/**
	 * A press during the lock or its cooldown is refused with 409, and no provider is asked.
	 *
	 * @return void
	 */
	public function test_a_second_press_inside_the_cooldown_is_refused(): void {
		set_transient( 'plume_calendar_suggest_' . self::$editor_user_id, 1, 60 );
		wp_set_current_user( self::$editor_user_id );

		$response = $this->rest_do( 'POST', self::ROUTE );

		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'plume_suggestions_busy', $response->get_data()['code'] ?? '' );
	}

	/**
	 * Call the private day finder, so the booking rules are tested without a provider.
	 *
	 * @param string $from First day of the window.
	 * @return string[]
	 */
	private function occupied( string $from ): array {
		$method = new \ReflectionMethod( \Plume\Content\CalendarSuggestionsRestController::class, 'occupied_days' );
		return $method->invoke( null, self::$editor_user_id, $from );
	}

	/**
	 * Add a post on a local date and time.
	 *
	 * Core saves a new post with its modified time equal to its date, which the calendar reads as a draft
	 * with no date of its own. So the modified time is moved an hour on, as it would be after any later edit,
	 * unless `$undated` is true.
	 *
	 * @param string               $local   Local `Y-m-d H:i:s`.
	 * @param array<string, mixed> $args    More post arguments.
	 * @param bool                 $undated Keep modified equal to the date.
	 * @return int
	 */
	private function post_at( string $local, array $args = [], bool $undated = false ): int {
		$id = self::factory()->post->create(
			array_merge(
				[
					'post_date'     => $local,
					'post_date_gmt' => get_gmt_from_date( $local ),
				],
				$args
			)
		);

		global $wpdb;
		$modified = $undated ? $local : gmdate( 'Y-m-d H:i:s', strtotime( $local ) + HOUR_IN_SECONDS );
		$wpdb->update( $wpdb->posts, [ 'post_modified' => $modified ], [ 'ID' => $id ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		clean_post_cache( $id );

		return $id;
	}

	/**
	 * Scheduled, published, draft, pending and private posts all book their day.
	 *
	 * @return void
	 */
	public function test_every_kind_of_dated_post_books_its_day(): void {
		wp_set_current_user( self::$editor_user_id );
		$day = static fn( int $n ): string => gmdate( 'Y-m-d', strtotime( "+{$n} days" ) );
		$this->post_at( $day( 2 ) . ' 10:00:00', [ 'post_status' => 'future' ] );
		$this->post_at( $day( 3 ) . ' 10:00:00', [ 'post_status' => 'draft' ] );
		$this->post_at( $day( 4 ) . ' 10:00:00', [ 'post_status' => 'pending' ] );
		$this->post_at( $day( 5 ) . ' 10:00:00', [ 'post_status' => 'private' ] );

		$taken = $this->occupied( $day( 1 ) );

		foreach ( [ 2, 3, 4, 5 ] as $n ) {
			$this->assertContains( $day( $n ), $taken );
		}
		$this->assertNotContains( $day( 6 ), $taken );
	}

	/**
	 * A draft with no date of its own sits in the drafts tray, so it does not book a day.
	 *
	 * @return void
	 */
	public function test_an_undated_draft_does_not_book_its_day(): void {
		wp_set_current_user( self::$editor_user_id );
		$date = gmdate( 'Y-m-d', strtotime( '+3 days' ) );
		$from = gmdate( 'Y-m-d', strtotime( '+1 day' ) );
		$this->post_at( $date . ' 10:00:00', [ 'post_status' => 'draft' ], true );

		$this->assertNotContains( $date, $this->occupied( $from ) );

		// The same draft once it has been edited later is a dated one, and books its day.
		$other = gmdate( 'Y-m-d', strtotime( '+4 days' ) );
		$this->post_at( $other . ' 10:00:00', [ 'post_status' => 'draft' ] );

		$this->assertContains( $other, $this->occupied( $from ) );
	}

	/**
	 * Late evening on a site far from UTC still counts for the site's own day.
	 *
	 * @return void
	 */
	public function test_a_late_evening_post_books_the_sites_local_day(): void {
		update_option( 'timezone_string', 'Pacific/Auckland' );
		wp_set_current_user( self::$editor_user_id );
		$local = ( new \DateTimeImmutable( 'now', wp_timezone() ) )->modify( '+3 days' )->format( 'Y-m-d' );
		$this->post_at( $local . ' 23:30:00', [ 'post_status' => 'future' ] );

		$this->assertContains( $local, $this->occupied( ( new \DateTimeImmutable( 'now', wp_timezone() ) )->modify( '+1 day' )->format( 'Y-m-d' ) ) );
	}

	/**
	 * Someone who may not edit others' posts only sees their own posts as booked.
	 *
	 * @return void
	 */
	public function test_an_author_only_counts_their_own_posts(): void {
		$author = self::factory()->user->create( [ 'role' => 'author' ] );
		$date   = gmdate( 'Y-m-d', strtotime( '+3 days' ) );
		$own    = gmdate( 'Y-m-d', strtotime( '+5 days' ) );
		$this->post_at( $date . ' 10:00:00', [ 'post_status' => 'future', 'post_author' => self::$editor_user_id ] );
		$this->post_at( $own . ' 10:00:00', [ 'post_status' => 'future', 'post_author' => $author ] );

		wp_set_current_user( $author );
		$method = new \ReflectionMethod( \Plume\Content\CalendarSuggestionsRestController::class, 'occupied_days' );
		$taken  = $method->invoke( null, $author, gmdate( 'Y-m-d', strtotime( '+1 day' ) ) );

		$this->assertNotContains( $date, $taken );
		$this->assertContains( $own, $taken );
	}
}
