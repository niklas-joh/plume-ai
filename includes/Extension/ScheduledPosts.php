<?php
/**
 * A new post with a date, as a named user, for an add-on.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Extension;

use Plume\Admin\ChatPage;
use Plume\Tools\PlanApplier;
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
 * It only creates: it cannot change or delete a post that already existed. create() saves the post scheduled
 * and create_draft() saves it as a draft, whatever status was passed.
 *
 * @since 2.6.0
 */
final class ScheduledPosts {

	/**
	 * Seconds ahead a scheduled time must be.
	 *
	 * @since 2.6.0
	 */
	public const LEAD_SECONDS = ScheduleDate::MIN_LEAD_SECONDS;

	/**
	 * Post status for posts to be published at a future date.
	 *
	 * @since 2.6.0
	 */
	private const STATUS_FUTURE = 'future';

	/**
	 * Check a new post and its date without saving anything.
	 *
	 * @since 2.6.0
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

		if ( ! \in_array( $post_type, $registry->allowed_post_types(), true ) || null === \get_post_type_object( $post_type ) ) {
			return self::refusal( 'post_type_not_allowed', \__( 'Plume is not allowed to write this kind of post.', 'plume' ) );
		}
		if ( ToolPermissions::publishing_is_off( self::STATUS_FUTURE ) ) {
			return self::refusal( 'publishing_off', \__( 'Publishing is switched off in the Plume settings.', 'plume' ) );
		}
		if ( ! ToolPermissions::may_create( $post_type, $user_id ) || ! ToolPermissions::may_publish( $post_type, $user_id ) ) {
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
	 * @since 2.6.0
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
	 * Create the post as a draft that keeps its date, for a person to schedule (capability 'posts.draft').
	 *
	 * Runs check() first, so the person must be able to schedule it. The text is saved as create() saves it and
	 * then filtered with wp_kses_post(), whatever the person may post.
	 *
	 * @since NEXT_VERSION
	 * @param array<string,mixed> $post    As for check().
	 * @param string              $date    As for check().
	 * @param int                 $user_id The person the draft is created by.
	 * @return array{post_id: int, edit_url: string}|array{code: string, message: string} The draft, or why not.
	 */
	public static function create_draft( array $post, string $date, int $user_id ): array {
		$checked = self::check( $post, $date, $user_id );
		if ( isset( $checked['code'] ) ) {
			return $checked;
		}

		$result = ( new PostWriter( new ToolRegistry() ) )->create( [ 'status' => 'draft' ] + $checked['post'], $user_id );
		if ( isset( $result['error'] ) ) {
			return self::refusal( PlanApplier::CODE_FAILED, (string) $result['error'] );
		}

		$post_id   = (int) $result['post_id'];
		$post_date = str_replace( 'T', ' ', $checked['date'] ) . ':00';
		// A second save: a new draft is left undated, and the editor would then offer "Immediately".
		$dated = \wp_update_post(
			\wp_slash(
				[
					'ID'            => $post_id,
					'post_content'  => \wp_kses_post( (string) \get_post_field( 'post_content', $post_id, 'raw' ) ),
					'post_date'     => $post_date,
					'post_date_gmt' => \get_gmt_from_date( $post_date ),
					'edit_date'     => true,
				]
			),
			true
		);
		if ( \is_wp_error( $dated ) ) {
			return self::refusal( PlanApplier::CODE_FAILED, $dated->get_error_message() );
		}

		return [
			'post_id'  => $post_id,
			'edit_url' => (string) $result['edit_url'],
		];
	}

	/**
	 * Read a date a post could be scheduled for.
	 *
	 * @since 2.6.0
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
	 * @since 2.6.0
	 * @param int $user_id The person.
	 * @return bool
	 */
	public static function allowed( int $user_id ): bool {
		return ToolPermissions::may_publish( 'post', $user_id );
	}

	/**
	 * Address of "Write a post" in chat, for the current user.
	 *
	 * Add `schedule_at` with a local `YYYY-MM-DDTHH:mm` to it, and the draft is offered for that date.
	 *
	 * @since 2.6.0
	 * @return string An admin address, or '' when the person cannot have a post drafted or chat is off.
	 */
	public static function write_url(): string {
		return ChatPage::write_url();
	}

	/**
	 * A refusal.
	 *
	 * @since 2.6.0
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
