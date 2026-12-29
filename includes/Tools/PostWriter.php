<?php
/**
 * Performs direct post create/update operations on behalf of approved plans.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Tools;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Plume\Content\ChangeRevisions;
use Plume\Content\ContactDetails;
use Plume\Content\ContentNormaliser;
use Plume\Content\LayoutGuard;

/**
 * Performs direct post create/update operations on behalf of approved plans.
 *
 * Intentionally not AI-callable — tools the AI sees use plan_post/plan_update,
 * which store transients for user approval. PlansRestController calls this class
 * after the user approves.
 *
 * @since 1.9.0
 */
class PostWriter {

	/**
	 * Refusal for a post type that may not be read or written.
	 *
	 * @since 2.6.0
	 */
	public const ERROR_POST_TYPE_NOT_PERMITTED = 'Post type not permitted. It can be allowed in Plume Settings, under What Plume can work on.';

	/**
	 * Saves the post once the gates in this class have passed.
	 *
	 * @since 2.5.0
	 * @var PostSaver
	 */
	private PostSaver $saver;

	/**
	 * Inject the tool registry needed to validate allowed post types.
	 *
	 * @since 1.9.0
	 * @param ToolRegistry      $registry   Used for post-type validation.
	 * @param ContentNormaliser $normaliser Converts AI markdown to block markup before save.
	 */
	public function __construct(
		private ToolRegistry $registry,
		ContentNormaliser $normaliser = new ContentNormaliser(),
	) {
		$this->saver = new PostSaver( $normaliser );
	}

	/**
	 * Create a new post or page.
	 *
	 * @since 1.9.0
	 * @since 1.13.2 Capabilities are resolved from the target post type
	 *                     (create_posts/publish_posts) instead of a flat edit_posts
	 *                     check, and protected meta keys are rejected by default.
	 * @since 2.4.0 Status `future` schedules the post for `post_date`, a local
	 *                     date and time in the site's time zone; it needs the post type's
	 *                     publish capability, like `publish`.
	 * @since 2.6.0 Each meta key is checked against the user; the result adds
	 *                     `skipped_fields` (meta key => reason, see resolve_meta()).
	 * @param array $args    Keyed: title (string), content (string), status (string), post_date (string, with status future), post_type (string), meta_fields (array).
	 * @param int   $user_id WordPress user ID performing the action.
	 * @return array Post data on success; ['error' => string] on failure.
	 */
	public function create( array $args, int $user_id ): array {
		if ( ! ToolPermissions::writes_are_on() ) {
			return [ 'error' => 'Write tools are disabled.' ];
		}

		$post_type = \sanitize_key( $args['post_type'] ?? 'post' );
		if ( ! \in_array( $post_type, $this->registry->allowed_post_types(), true ) ) {
			return [ 'error' => self::ERROR_POST_TYPE_NOT_PERMITTED ];
		}

		if ( null === \get_post_type_object( $post_type ) ) {
			return [ 'error' => self::ERROR_POST_TYPE_NOT_PERMITTED ];
		}

		// 'edit_posts' is the capability of the 'post' post type alone — a user who may
		// write posts is not thereby allowed to create pages or any custom post type.
		if ( ! ToolPermissions::may_create( $post_type, $user_id ) ) {
			return [ 'error' => 'Insufficient permissions.' ];
		}

		$title = \sanitize_text_field( $args['title'] ?? '' );
		if ( '' === $title ) {
			return [ 'error' => 'A post title is required.' ];
		}

		$given   = (string) ( $args['content'] ?? '' );
		$content = $this->saver->content( $given );
		if ( self::lost_text( $given, $content ) ) {
			return [ 'error' => self::lost_text_message() ];
		}

		$status = \in_array( $args['status'] ?? 'draft', [ 'draft', 'publish', 'pending', 'future' ], true )
			? ( $args['status'] ?? 'draft' )
			: 'draft';

		// Checked against the resolved status, not the raw argument, so an unknown
		// status that falls back to 'draft' is never treated as a publish attempt.
		// Scheduling makes the post public later, so it needs the same capability.
		if ( \in_array( $status, [ 'publish', 'future' ], true ) && ! ToolPermissions::may_publish( $post_type, $user_id ) ) {
			return [ 'error' => 'You are not allowed to publish this content.' ];
		}

		$post_dates = [];
		if ( 'future' === $status ) {
			$parsed = ScheduleDate::parse( $args['post_date'] ?? null );
			if ( isset( $parsed['error'] ) ) {
				return [ 'error' => $parsed['error'] ];
			}
			$post_dates = [
				'post_date'     => $parsed['post_date'],
				'post_date_gmt' => $parsed['post_date_gmt'],
			];
		}

		$post_id = $this->saver->insert( $title, $content, $status, $post_type, $user_id, $post_dates );

		if ( \is_wp_error( $post_id ) ) {
			return [ 'error' => $post_id->get_error_message() ];
		}

		// Resolved after the insert, because field permissions are asked about a post.
		$meta = $this->resolve_meta( $args, $post_type, $user_id, (int) $post_id );
		foreach ( $meta['write'] as $key => $value ) {
			\update_post_meta( $post_id, $key, \wp_slash( $value ) );
		}

		return [
			'post_id'        => $post_id,
			'edit_url'       => \get_edit_post_link( $post_id, 'raw' ),
			'title'          => $title,
			'status'         => $status,
			'skipped_fields' => $meta['skipped'],
		];
	}

	/**
	 * What a body would be once saved, so a review can show exactly that.
	 *
	 * @since NEXT_VERSION
	 * @param string      $given   Body as written by the model.
	 * @param string|null $current What the post holds now, for a change to a post; null for a new one.
	 * @return string Content as create() or update() would store it.
	 */
	public function saved_content( string $given, ?string $current = null ): string {
		return null === $current ? $this->saver->content( $given ) : $this->saver->content_for_update( $given, $current );
	}

	/**
	 * Update an existing post or page.
	 *
	 * @since 1.9.0
	 * @since 1.13.2 Status transitions to publish/private require the post type's
	 *                     publish_posts capability, trashing requires delete_post, and
	 *                     protected meta keys are rejected by default.
	 * @since 2.4.0 Status `future` schedules the post for `post_date`; it needs the
	 *                     publish capability and is refused for a post that is already live.
	 * @since NEXT_VERSION Parts of the body the post already holds are stored as they are.
	 * @since 2.6.0 Each meta key is checked against the user; the result adds
	 *                     `skipped_fields` (meta key => reason, see resolve_meta()).
	 * @since 2.6.0 Refuses a post whose type the site does not allow.
	 * @since 2.7.0 Saves a revision first, and refuses a new body for a designed page.
	 * @since NEXT_VERSION The result carries `revisions` when WordPress kept both sides of the change.
	 * @param array $args    Keyed: post_id (int), title (string?), content (string?), status (string?), post_date (string?, with status future), meta_fields (array?).
	 * @param int   $user_id WordPress user ID performing the action.
	 * @return array ['post_id', 'updated' => true, 'skipped_fields', 'revisions'?] on success; ['error' => string] on failure.
	 *               `revisions` is ['before' => int, 'after' => int], see ChangeRevisions.
	 */
	public function update( array $args, int $user_id ): array {
		if ( ! ToolPermissions::writes_are_on() ) {
			return [ 'error' => 'Write tools are disabled.' ];
		}

		$post_id = \absint( $args['post_id'] ?? 0 );
		if ( 0 === $post_id ) {
			return [ 'error' => 'A valid post_id is required.' ];
		}

		$post = \get_post( $post_id );
		if ( null === $post ) {
			return [ 'error' => 'Post not found.' ];
		}

		// A revision shares its parent's meta, so it is never written to on its own.
		if ( 'revision' === $post->post_type || ! \in_array( $post->post_type, $this->registry->allowed_post_types(), true ) ) {
			return [ 'error' => self::ERROR_POST_TYPE_NOT_PERMITTED ];
		}

		if ( ! \user_can( $user_id, 'edit_post', $post_id ) ) {
			return [ 'error' => 'Insufficient permissions.' ];
		}

		if ( null === \get_post_type_object( $post->post_type ) ) {
			return [ 'error' => self::ERROR_POST_TYPE_NOT_PERMITTED ];
		}

		$update_data = [ 'ID' => $post_id ];
		$fields      = $this->resolve_post_fields( $args );

		if ( isset( $fields['post_title'] ) ) {
			$update_data['post_title'] = $fields['post_title'];
		}

		if ( isset( $args['content'] ) ) {
			// Asked again here: the page may have gained its design since the plan was made.
			$layout_refusal = LayoutGuard::refusal( $post );
			if ( null !== $layout_refusal ) {
				return [ 'error' => $layout_refusal ];
			}

			$update_data['post_content'] = $this->saver->content_for_update( (string) $args['content'], (string) $post->post_content );
			// The whole save is refused, so a title or status never changes without its text.
			if ( self::lost_text( (string) $args['content'], $update_data['post_content'] ) ) {
				return [ 'error' => self::lost_text_message() ];
			}
		}

		if ( isset( $fields['post_status'] ) ) {
			$status = $fields['post_status'];

			// 'edit_post' authorises editing the post, not making it publicly visible.
			if ( \in_array( $status, [ 'publish', 'private', 'future' ], true )
				&& ! ToolPermissions::may_publish( $post->post_type, $user_id ) ) {
				return [ 'error' => 'You are not allowed to publish this content.' ];
			}

			if ( 'future' === $status ) {
				// Moving a live post to 'future' would take it offline until then.
				if ( 'publish' === $post->post_status ) {
					return [ 'error' => 'This post is already published, so it cannot be scheduled.' ];
				}

				$parsed = ScheduleDate::parse( $args['post_date'] ?? null );
				if ( isset( $parsed['error'] ) ) {
					return [ 'error' => $parsed['error'] ];
				}

				$update_data['post_date']     = $parsed['post_date'];
				$update_data['post_date_gmt'] = $parsed['post_date_gmt'];
				$update_data['edit_date']     = true;
			}

			if ( 'trash' === $status && ! \user_can( $user_id, 'delete_post', $post_id ) ) {
				return [ 'error' => 'You are not allowed to trash this content.' ];
			}

			$update_data['post_status'] = $status;
		}

		// Asked before the post is saved, so a change of status does not move the answer.
		$meta        = $this->resolve_meta( $args, $post->post_type, $user_id, $post_id );
		$meta_fields = $meta['write'];

		if ( 1 === count( $update_data ) && empty( $meta_fields ) ) {
			return [ 'error' => 'No fields to update were provided.' ];
		}

		$revisions = null;
		if ( count( $update_data ) > 1 ) {
			// A post with no revision yet would lose its original: core only saves one after the change.
			\wp_save_post_revision( $post_id );
			$before = ChangeRevisions::latest( $post_id );

			// wp_update_post() unslashes its input, which would eat the escapes in block settings.
			$result = \wp_update_post( \wp_slash( $update_data ), true );

			if ( \is_wp_error( $result ) ) {
				return [ 'error' => $result->get_error_message() ];
			}
			$revisions = ChangeRevisions::pair( $post_id, $before );
		}

		foreach ( $meta_fields as $key => $value ) {
			\update_post_meta( $post_id, $key, \wp_slash( $value ) );
		}

		// The words as saved, since WordPress may have filtered what was sent. $post still holds the old ones.
		$contact_changed = isset( $update_data['post_content'] )
			&& \in_array( $post->post_type, [ 'post', 'page' ], true )
			&& ContactDetails::swapped( $post->post_content, (string) \get_post_field( 'post_content', $post_id, 'raw' ) );

		return [
			'post_id'        => $post_id,
			'updated'        => true,
			'skipped_fields' => $meta['skipped'],
		] + ( null === $revisions ? [] : [ 'revisions' => $revisions ] )
			+ ( $contact_changed ? [ 'contact_changed' => true ] : [] );
	}

	/**
	 * The title and status an update would write, sanitised.
	 *
	 * Only update() uses these rules: create() keeps its own narrower status list, so a
	 * new post can never be private or trashed. Shared with the preview of a plan, so
	 * what is shown before approval is what gets saved.
	 *
	 * @since 2.6.0
	 * @param array $args Keyed: title (string?), status (string?).
	 * @return array{post_title?: string, post_status?: string} Only the keys present in $args.
	 */
	public function resolve_post_fields( array $args ): array {
		$fields = [];

		if ( isset( $args['title'] ) ) {
			$fields['post_title'] = \sanitize_text_field( $args['title'] );
		}

		if ( isset( $args['status'] ) ) {
			$fields['post_status'] = \in_array( $args['status'], [ 'draft', 'publish', 'pending', 'private', 'trash', 'future' ], true )
				? $args['status']
				: 'draft';
		}

		return $fields;
	}

	/**
	 * The meta a write would save, and the keys it would drop with the reason for each.
	 *
	 * Used by create(), update() and the preview of a plan. A key the site does not let
	 * Plume write is dropped as `site`. The rest are then checked against the user, and
	 * one they may not edit is dropped as `cannot_edit_field`. Without a post there is
	 * nothing to check them against (the preview of a new post).
	 *
	 * @since 2.6.0
	 * @param array  $args      Keyed: meta_fields (array?).
	 * @param string $post_type Post type the meta would be written to.
	 * @param int    $user_id   WordPress user ID making the change.
	 * @param int    $post_id   Post the meta would be written to, or 0 when there is none yet.
	 * @return array{write: array<string, string>, skipped: array<string, string>} Pairs to save, and meta key => reason for those left out.
	 */
	public function resolve_meta( array $args, string $post_type, int $user_id = 0, int $post_id = 0 ): array {
		$clean   = $this->sanitize_meta_fields( $args['meta_fields'] ?? [] );
		$allowed = $this->filter_protected_meta( $clean, $post_type );
		$skipped = array_fill_keys( array_keys( array_diff_key( $clean, $allowed ) ), 'site' );
		$write   = [];

		foreach ( $allowed as $key => $value ) {
			// PHP turns a numeric key into an integer, so cast back to text.
			if ( 0 !== $post_id && ! MetaAccess::may_edit( $user_id, $post_id, (string) $key ) ) {
				$skipped[ $key ] = 'cannot_edit_field';
				continue;
			}
			$write[ $key ] = $value;
		}

		return [
			'write'   => $write,
			'skipped' => $skipped,
		];
	}

	/**
	 * Sanitise an arbitrary meta_fields map from AI input.
	 *
	 * Only string keys and string values are accepted; empty keys are discarded.
	 * Leading underscores are preserved so WooCommerce private meta (e.g. _price)
	 * passes through correctly.
	 *
	 * @since 1.9.0
	 * @param mixed $raw Raw meta_fields value from AI arguments.
	 * @return array<string, string> Sanitised key/value pairs.
	 */
	private function sanitize_meta_fields( mixed $raw ): array {
		if ( ! is_array( $raw ) ) {
			return [];
		}

		$clean = [];
		foreach ( $raw as $key => $value ) {
			// sanitize_key strips leading underscores — preserve them for WooCommerce private meta.
			$prefix = str_starts_with( (string) $key, '_' ) ? '_' : '';
			$skey   = $prefix . \sanitize_key( ltrim( (string) $key, '_' ) );
			if ( '' !== $skey && '_' !== $skey ) {
				$clean[ $skey ] = \sanitize_text_field( (string) $value );
			}
		}

		return $clean;
	}

	/**
	 * Drop protected meta keys the AI is not explicitly permitted to write.
	 *
	 * `sanitize_meta_fields()` preserves leading underscores so that private meta
	 * such as WooCommerce's `_price` survives sanitisation, which would otherwise
	 * let AI-supplied arguments overwrite protected keys (`_wp_page_template`, another
	 * plugin's private state) on the strength of `edit_post` alone. Protected keys are
	 * therefore opt-in: add them to the `plume_allowed_protected_meta` filter.
	 *
	 * @since 1.13.2
	 * @param array<string, string> $meta      Sanitised meta key/value pairs.
	 * @param string                $post_type Post type the meta will be written to.
	 * @return array<string, string> Meta pairs the current write is allowed to persist.
	 */
	private function filter_protected_meta( array $meta, string $post_type ): array {
		/**
		 * Filters the protected meta keys AI-proposed plans may write.
		 *
		 * Protected keys (those WordPress reports via is_protected_meta(), conventionally
		 * prefixed with an underscore) are rejected by default. Return the keys your site
		 * wants Plume to be able to set, for example WooCommerce's `_price`.
		 *
		 * @since 1.13.2
		 * @param string[] $allowed   Protected meta keys Plume may write. Default empty.
		 * @param string   $post_type Post type the meta will be written to.
		 */
		$allowed = (array) \apply_filters( 'plume_allowed_protected_meta', [], $post_type );

		$permitted = [];
		foreach ( $meta as $key => $value ) {
			// is_protected_meta() expects a meta object type ('post', 'term', ...), not a
			// post-type slug; every writable type here is a post object, so pass 'post'.
			if ( \is_protected_meta( $key, 'post' ) && ! \in_array( $key, $allowed, true ) ) {
				continue;
			}
			$permitted[ $key ] = $value;
		}

		return $permitted;
	}

	/**
	 * Whether turning the text into post content lost all of it.
	 *
	 * Checked before anything is written, because saving the empty result would create an
	 * empty post or wipe the body of an existing one.
	 *
	 * @since 2.7.0
	 * @param string $given  Text the caller asked to save.
	 * @param string $stored Content about to be stored.
	 * @return bool
	 */
	private static function lost_text( string $given, string $stored ): bool {
		return '' !== trim( $given ) && '' === trim( $stored );
	}

	/**
	 * The refusal shown when lost_text() is true.
	 *
	 * @since 2.7.0
	 * @return string
	 */
	private static function lost_text_message(): string {
		return \__( 'Nothing was saved, because Plume could not turn the text into WordPress content. Please try again, or copy the text into the WordPress editor yourself.', 'plume' );
	}
}
