<?php
/**
 * A new post with a date, as a named user, for an add-on.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Extension;

use Plume\Core\ModuleRegistry;
use Plume\Tools\PlanApplier;
use Plume\Tools\PostTypeCaps;
use Plume\Tools\PostWriter;
use Plume\Tools\ScheduleDate;
use Plume\Tools\ToolArguments;
use Plume\Tools\ToolGate;
use Plume\Tools\ToolPermissions;
use Plume\Tools\ToolRegistry;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Schedules a new post on the same path as the chat's review drawer (capability 'posts.schedule').
 *
 * What the caller must check: these methods check what `$user_id` may do, not who is asking. An add-on
 * calls them only from a request that already passed its own permission check, with a user id it chose,
 * never one the request supplied. An add-on is trusted code on the site.
 *
 * It only creates: it cannot change or delete a post. The status is always `future`, whatever was passed.
 *
 * @since NEXT_VERSION
 */
final class ScheduledPosts {

	/**
	 * Seconds ahead a scheduled time must be.
	 *
	 * @since NEXT_VERSION
	 */
	public const LEAD_SECONDS = ScheduleDate::MIN_LEAD_SECONDS;

	/**
	 * Post status for posts to be published at a future date.
	 *
	 * @since NEXT_VERSION
	 */
	private const STATUS_FUTURE = 'future';

	/**
	 * Check a new post and its date without saving anything.
	 *
	 * @since NEXT_VERSION
	 * @param array<string,mixed> $post    `title`, `content`, and optionally `post_type`, `meta_fields`, `analysis` and
	 *                                     `outline`. Anything else is ignored.
	 * @param string              $date    Local date and time in the site's zone, such as `2026-12-24T09:30`.
	 * @param int                 $user_id The person the post would be created by.
	 * @return array{post: array<string,mixed>, date: string}|array{code: string, message: string} The cleaned post
	 *         and date, or why not. Codes: the tool gate's (`tool_unavailable`, `forbidden`, `invalid_arguments`),
	 *         `post_type_not_allowed`, `publishing_off`, `forbidden_publish`, `invalid_date`, `date_passed` and `invalid_post`.
	 */
	public static function check( array $post, string $date, int $user_id ): array {
		$registry = new ToolRegistry();
		$meta     = ToolArguments::meta_fields( $post['meta_fields'] ?? null );
		$args     = [
			'analysis' => (string) ( $post['analysis'] ?? $post['title'] ?? '' ),
			'title'    => (string) ( $post['title'] ?? '' ),
			'content'  => (string) ( $post['content'] ?? '' ),
		];
		foreach ( [ 'outline', 'post_type' ] as $field ) {
			if ( isset( $post[ $field ] ) && '' !== $post[ $field ] ) {
				$args[ $field ] = (string) $post[ $field ];
			}
		}
		if ( [] !== $meta ) {
			// The tool takes meta fields as key and value pairs.
			$args['meta_fields'] = [];
			foreach ( $meta as $key => $value ) {
				$args['meta_fields'][] = [
					'key'   => (string) $key,
					'value' => (string) $value,
				];
			}
		}

		$checked = ( new ToolGate( $registry ) )->check( 'plan_post', $args, $user_id );
		if ( isset( $checked['error'] ) ) {
			return self::refusal( (string) $checked['code'], (string) $checked['error'] );
		}
		$clean = $checked['args'];

		$title     = \sanitize_text_field( (string) ( $clean['title'] ?? '' ) );
		$content   = (string) ( $clean['content'] ?? '' );
		$post_type = \sanitize_key( (string) ( $clean['post_type'] ?? 'post' ) );
		if ( '' === $title || '' === trim( $content ) ) {
			return self::refusal( 'invalid_post', \__( 'A post needs a title and some content.', 'plume' ) );
		}

		$caps = \in_array( $post_type, $registry->allowed_post_types(), true ) ? PostTypeCaps::resolve( $post_type ) : null;
		if ( null === $caps ) {
			return self::refusal( 'post_type_not_allowed', \__( 'Plume is not allowed to write this kind of post.', 'plume' ) );
		}
		if ( ToolPermissions::publishing_is_off( self::STATUS_FUTURE ) ) {
			return self::refusal( 'publishing_off', \__( 'Publishing is switched off in the Plume settings.', 'plume' ) );
		}
		if ( ! \user_can( $user_id, $caps['create'] ) || ! \user_can( $user_id, $caps['publish'] ) ) {
			return self::refusal( 'forbidden_publish', \__( 'You are not allowed to schedule this kind of post.', 'plume' ) );
		}

		$when = self::date( $date );
		if ( isset( $when['error'] ) ) {
			return self::refusal( 'passed' === $when['code'] ? 'date_passed' : 'invalid_date', $when['error'] );
		}

		$cleaned = [
			'title'     => $title,
			'content'   => $content,
			'post_type' => $post_type,
			'status'    => self::STATUS_FUTURE,
		];
		foreach ( [ 'analysis', 'outline' ] as $field ) {
			if ( isset( $clean[ $field ] ) ) {
				$cleaned[ $field ] = (string) $clean[ $field ];
			}
		}
		if ( [] !== $meta ) {
			$cleaned['meta_fields'] = $meta;
		}

		return [
			'post' => $cleaned,
			// Seconds are dropped: the screens and the picker work in whole minutes.
			'date' => str_replace( ' ', 'T', substr( $when['post_date'], 0, 16 ) ),
		];
	}

	/**
	 * Create the post, scheduled. Runs check() again first.
	 *
	 * @since NEXT_VERSION
	 * @param array<string,mixed> $post    As for check().
	 * @param string              $date    As for check().
	 * @param int                 $user_id The person the post is created by.
	 * @return array{post_id: int, edit_url: string}|array{code: string, message: string} The post, or why not.
	 */
	public static function create( array $post, string $date, int $user_id ): array {
		$checked = self::check( $post, $date, $user_id );
		if ( isset( $checked['code'] ) ) {
			return $checked;
		}

		$plan = [
			'plan_type'   => 'create',
			'title'       => $checked['post']['title'],
			'content'     => $checked['post']['content'],
			'post_status' => self::STATUS_FUTURE,
			'post_type'   => $checked['post']['post_type'],
			'post_date'   => $checked['date'],
		];
		if ( isset( $checked['post']['meta_fields'] ) ) {
			$plan['meta_fields'] = $checked['post']['meta_fields'];
		}

		$result = ( new PlanApplier( new PostWriter( new ToolRegistry() ) ) )->apply( $plan, $user_id );
		if ( isset( $result['error'] ) ) {
			return self::refusal( (string) ( $result['code'] ?? PlanApplier::CODE_FAILED ), (string) $result['error'] );
		}

		$post_id = (int) ( $result['post_id'] ?? 0 );

		return [
			'post_id'  => $post_id,
			'edit_url' => (string) ( $result['edit_url'] ?? \get_edit_post_link( $post_id, 'raw' ) ),
		];
	}

	/**
	 * Read a date a post could be scheduled for.
	 *
	 * @since NEXT_VERSION
	 * @param mixed $raw Local date and time in the site's zone, such as `2026-12-24T09:30`.
	 * @return array<string,mixed> `post_date`, `post_date_gmt` and `timestamp` for a date that can be used. Otherwise
	 *         `error` (a sentence) and `code`: `invalid` for a value that is not a date on the site's clock, or `passed`
	 *         for one that is past or closer than LEAD_SECONDS, which also carries the three date fields.
	 */
	public static function date( mixed $raw ): array {
		$parsed = ScheduleDate::parse( $raw );
		if ( ! isset( $parsed['error'] ) ) {
			return $parsed;
		}

		$read = ScheduleDate::read( $raw );

		return isset( $read['error'] )
			? $parsed + [ 'code' => 'invalid' ]
			: $read + $parsed + [ 'code' => 'passed' ];
	}

	/**
	 * Whether a person may schedule posts.
	 *
	 * @since NEXT_VERSION
	 * @param int $user_id The person.
	 * @return bool
	 */
	public static function allowed( int $user_id ): bool {
		$caps = PostTypeCaps::resolve( 'post' );
		return null !== $caps && \user_can( $user_id, $caps['publish'] );
	}

	/**
	 * Where writing a post starts, for the current user.
	 *
	 * @since NEXT_VERSION
	 * @param string $local_date The day or time to schedule for, `YYYY-MM-DD` or `YYYY-MM-DDTHH:mm`, or ''.
	 * @return string An admin address, or '' when the person cannot write posts or the generator is off.
	 */
	public static function write_url( string $local_date = '' ): string {
		if ( ! \current_user_can( 'edit_posts' ) || ! ( new ModuleRegistry() )->is_enabled( 'generator' ) ) {
			return '';
		}
		$url = \admin_url( 'admin.php?page=plume-generator' );
		if ( 1 === preg_match( '/^\d{4}-\d{2}-\d{2}(T\d{2}:\d{2})?$/', $local_date ) ) {
			$url .= '&schedule_at=' . rawurlencode( $local_date );
		}

		return \esc_url_raw( $url );
	}

	/**
	 * A refusal.
	 *
	 * @since NEXT_VERSION
	 * @param string $code    Stable code.
	 * @param string $message Plain sentence.
	 * @return array{code: string, message: string}
	 */
	private static function refusal( string $code, string $message ): array {
		return [
			'code'    => $code,
			'message' => $message,
		];
	}
}
