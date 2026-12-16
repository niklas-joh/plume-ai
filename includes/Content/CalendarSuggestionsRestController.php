<?php
/**
 * REST route that suggests posts for the empty days on the calendar.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Content;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Plume\Core\ModuleRegistry;
use Plume\Core\RestApi;
use Plume\Modules\Concerns\BuildsRestErrorResponse;
use Plume\Modules\Generator\GeneratorModule;
use Plume\Providers\HttpTimeout;
use Plume\Providers\ProviderException;
use Plume\Providers\ProviderFactory;
use Plume\Settings\ProviderSettings;
use Plume\Tiers\TierManager;
use Plume\Tiers\UsageTracker;
use Plume\Voice\VoiceInjector;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * POST /plume/v1/calendar/suggestions: one topic for each empty day in the next two weeks.
 *
 * Nothing is stored. The route needs the same rights as "Write a post" on the calendar (edit
 * posts, the Generator on, and the right to publish), so nobody spends credits on ideas they
 * could not act on.
 *
 * @since NEXT_VERSION
 */
final class CalendarSuggestionsRestController {

	use BuildsRestErrorResponse;

	/**
	 * Seconds the lock is held while the provider is called. Longer than the provider timeout, so a
	 * slow call cannot let a second paid call through from another tab.
	 *
	 * @since NEXT_VERSION
	 */
	private const LOCK_SECONDS = 60;

	/**
	 * Seconds a second press is refused after a call that worked, so ideas cannot be requested in a loop.
	 * A failed call frees the lock at once, so the person can try again.
	 *
	 * @since NEXT_VERSION
	 */
	private const COOLDOWN_SECONDS = 15;

	/**
	 * Register the route.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function register_routes(): void {
		register_rest_route(
			RestApi::API_NAMESPACE,
			'/calendar/suggestions',
			[
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => [ self::class, 'handle' ],
				'permission_callback' => [ self::class, 'check_permission' ],
				'args'                => [],
			]
		);
	}

	/**
	 * Whether the current user may ask for ideas.
	 *
	 * @since NEXT_VERSION
	 * @return true|\WP_Error
	 */
	public static function check_permission(): bool|\WP_Error {
		if ( self::allowed() ) {
			return true;
		}

		return new \WP_Error(
			'rest_forbidden',
			__( 'You are not allowed to plan posts.', 'plume' ),
			[ 'status' => rest_authorization_required_code() ]
		);
	}

	/**
	 * The test the calendar uses for "Write a post": edit posts, the Generator on, may publish.
	 *
	 * @since NEXT_VERSION
	 * @return bool
	 */
	public static function allowed(): bool {
		return current_user_can( 'edit_posts' )
			&& ( new ModuleRegistry() )->is_enabled( 'generator' )
			&& GeneratorModule::can_schedule();
	}

	/**
	 * What the screen says a press costs, in credits: 0 when it spends none.
	 *
	 * Zero when the site uses its own key, and also when the ideas are written through a provider
	 * connected in WordPress (see connected()). Repeats the inputs CreditStatus uses to decide
	 * whether the default text provider is the metered service, because that helper is private. It
	 * is an estimate: the default provider can fall back to another at call time.
	 *
	 * @since NEXT_VERSION
	 * @return int
	 */
	public static function estimated_credits(): int {
		return 'managed' === self::text_route()
			? CalendarSuggestions::ESTIMATED_CREDITS
			: 0;
	}

	/**
	 * Whether the ideas would be written through a provider connected in WordPress.
	 *
	 * Reads the answer a real request last kept and never asks core, so it is cheap on every
	 * screen load. See ProviderFactory::text_route().
	 *
	 * @since NEXT_VERSION
	 * @return bool
	 */
	public static function connected(): bool {
		return 'connected' === self::text_route();
	}

	/**
	 * Where the default text provider's requests would be paid for.
	 *
	 * @since NEXT_VERSION
	 * @return string 'connected', 'managed' or 'own'.
	 */
	private static function text_route(): string {
		$slug    = (string) get_option( 'plume_default_provider', 'claude' );
		$factory = new ProviderFactory( new ProviderSettings() );

		return $factory->text_route( '' === $slug ? 'claude' : $slug, TierManager::get_user_tier() );
	}

	/**
	 * Suggest a post for each empty day.
	 *
	 * @since NEXT_VERSION
	 * @param WP_REST_Request $request Incoming request (no parameters).
	 * @return WP_REST_Response `{ suggestions: [ { date, title, category, reason } ] }`, empty when no day is free.
	 */
	public static function handle( WP_REST_Request $request ): WP_REST_Response { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Required by the REST callback signature.
		$user_id = get_current_user_id();
		$lock    = 'plume_calendar_suggest_' . $user_id;

		if ( false !== get_transient( $lock ) ) {
			// 409, not 429: the screen reads 429 as "out of credits".
			return self::error_response( __( 'Ideas are already on their way. Please wait a moment.', 'plume' ), 'plume_suggestions_busy', 409 );
		}

		$tomorrow = ( new \DateTimeImmutable( 'now', wp_timezone() ) )->modify( '+1 day' )->format( 'Y-m-d' );
		$days     = CalendarSuggestions::empty_days( self::occupied_days( $user_id, $tomorrow ), $tomorrow );
		if ( ! $days ) {
			return new WP_REST_Response( [ 'suggestions' => [] ], 200 );
		}

		set_transient( $lock, 1, self::LOCK_SECONDS );
		try {
			$provider = ( new ProviderFactory( new ProviderSettings() ) )->make_default();
			$voice    = ( new VoiceInjector() )->build_system_prompt( 'Post ideas for a publishing calendar', $user_id );

			$result = CalendarSuggestions::suggest(
				$provider,
				CalendarSuggestions::clip( $voice, CalendarSuggestions::MAX_VOICE_CHARS, false ),
				self::categories(),
				self::recent_titles(),
				$days,
				get_locale()
			);

			// ProxyClient leaves the per-user count to the caller for the `chat` feature. On an own key the credits are 0 and this does nothing.
			UsageTracker::log_usage( $result['credits'], $user_id );

			// The call is over and may have cost credits, so keep a short cooldown rather than freeing the lock.
			set_transient( $lock, 1, self::COOLDOWN_SECONDS );

			if ( ! $result['ideas'] ) {
				return self::error_response( __( 'Plume could not read the ideas that came back. This may have used some credits. Please try again in a moment.', 'plume' ), 'plume_suggestions_unreadable', 502 );
			}

			return new WP_REST_Response( [ 'suggestions' => $result['ideas'] ], 200 );
		} catch ( \Throwable $e ) {
			// A failed call frees the lock so the person can try again.
			delete_transient( $lock );
			[ $message, $code, $status ] = self::failure_for( $e );
			return self::error_response( $message, $code, $status );
		}
	}

	/**
	 * Civil dates from `$from` onwards that already have a post the calendar shows.
	 *
	 * A draft with no date of its own sits in the drafts tray, not on a day, so it does not
	 * count. Someone who may not edit others' posts sees only their own, as on the grid.
	 *
	 * @since NEXT_VERSION
	 * @param int    $user_id Current user.
	 * @param string $from    First day of the window (`Y-m-d`).
	 * @return string[]
	 */
	private static function occupied_days( int $user_id, string $from ): array {
		$to   = ( new \DateTimeImmutable( $from, new \DateTimeZone( 'UTC' ) ) )->modify( '+' . ( CalendarSuggestions::WINDOW_DAYS - 1 ) . ' days' )->format( 'Y-m-d' );
		$args = [
			'post_type'              => 'post',
			'post_status'            => [ 'publish', 'future', 'private', 'draft', 'pending' ],
			'posts_per_page'         => 200, // phpcs:ignore WordPress.WP.PostsPerPage.posts_per_page_posts_per_page -- bounded two-week window, not unbounded pagination.
			'no_found_rows'          => true,
			'orderby'                => 'date',
			'update_post_meta_cache' => false,
			'update_post_term_cache' => false,
			'date_query'             => [
				[
					'after'     => $from . ' 00:00:00',
					'before'    => $to . ' 23:59:59',
					'inclusive' => true,
				],
			],
		];
		if ( ! current_user_can( 'edit_others_posts' ) ) {
			$args['author'] = $user_id;
		}

		$days = [];
		foreach ( ( new \WP_Query( $args ) )->posts as $post ) {
			if ( self::is_undated( $post ) ) {
				continue;
			}
			$days[] = substr( (string) $post->post_date, 0, 10 );
		}

		return $days;
	}

	/**
	 * Whether a draft or pending post has no date of its own: the rule the calendar's tray uses.
	 *
	 * @since NEXT_VERSION
	 * @param \WP_Post $post Post from the query.
	 * @return bool
	 */
	private static function is_undated( \WP_Post $post ): bool {
		if ( ! in_array( $post->post_status, [ 'draft', 'pending' ], true ) ) {
			return false;
		}

		return '0000-00-00 00:00:00' === $post->post_date_gmt
			|| abs( strtotime( $post->post_date ) - strtotime( $post->post_modified ) ) <= 2;
	}

	/**
	 * The site's busiest categories with their post counts.
	 *
	 * @since NEXT_VERSION
	 * @return array<int, array{name: string, count: int}>
	 */
	private static function categories(): array {
		$terms = get_terms(
			[
				'taxonomy'   => 'category',
				'hide_empty' => true,
				'orderby'    => 'count',
				'order'      => 'DESC',
				'number'     => CalendarSuggestions::MAX_CATEGORIES,
			]
		);
		if ( ! is_array( $terms ) ) {
			return [];
		}

		$out = [];
		foreach ( $terms as $term ) {
			$out[] = [
				'name'  => wp_strip_all_tags( $term->name ),
				'count' => (int) $term->count,
			];
		}

		return $out;
	}

	/**
	 * Titles of the latest published posts. Public content only, never drafts or private posts.
	 *
	 * @since NEXT_VERSION
	 * @return string[]
	 */
	private static function recent_titles(): array {
		$titles = [];
		foreach (
			get_posts(
				[
					'post_type'              => 'post',
					'post_status'            => 'publish',
					'posts_per_page'         => CalendarSuggestions::MAX_TITLES,
					'orderby'                => 'date',
					'order'                  => 'DESC',
					'no_found_rows'          => true,
					'update_post_meta_cache' => false,
					'update_post_term_cache' => false,
				]
			) as $post
		) {
			$title = trim( wp_strip_all_tags( $post->post_title ) );
			if ( '' !== $title ) {
				$titles[] = $title;
			}
		}

		return $titles;
	}

	/**
	 * Describe a failure for the person, as the Generator does.
	 *
	 * The Generator's own method is private, so this repeats its three outcomes: out of credits
	 * (429, so the screen shows the out-of-credits notice), a timeout, and any other provider
	 * error. A provider's own status, such as a missing key, is passed on.
	 *
	 * @since NEXT_VERSION
	 * @param \Throwable $e What went wrong.
	 * @return array{0: string, 1: string, 2: int} Message, error code and HTTP status.
	 */
	public static function failure_for( \Throwable $e ): array {
		if ( $e instanceof ProviderException ) {
			if ( HttpTimeout::ERROR_CODE === $e->get_error_code() ) {
				return [ HttpTimeout::message(), HttpTimeout::ERROR_CODE, 502 ];
			}

			$message = '' !== $e->getMessage() ? $e->getMessage() : __( 'Provider error. Please try again later.', 'plume' );
			if ( 'rate_limit_exceeded' === $e->get_error_code() ) {
				return [ $message, 'rate_limit_exceeded', 429 ];
			}
			if ( 'provider_key_missing' === $e->get_error_code() ) {
				return [ $message, 'provider_key_missing', 422 ];
			}

			return [ $message, 'provider_error', 502 ];
		}

		return [ __( 'An unexpected error occurred. Please try again later.', 'plume' ), 'unexpected_error', 500 ];
	}
}
