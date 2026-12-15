<?php
/**
 * Applies a staged plan to the site.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Tools;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The one place a staged plan becomes a change to a post.
 *
 * A person approving a plan on the card and the assistant applying one the site owner
 * has allowed both come through here, so both get the same rules: the plan is refused if
 * the post changed since it was made, and PostWriter then checks the write setting and
 * the user's capabilities for the post and its status.
 *
 * @since NEXT_VERSION
 */
final class PlanApplier {

	public const CODE_STALE = 'plan_stale';

	public const CODE_POST_GONE = 'plan_post_gone';

	public const CODE_FAILED = 'plan_execution_failed';

	/**
	 * Inject the writer that creates and updates posts.
	 *
	 * @since NEXT_VERSION
	 * @param PostWriter $post_writer Writer that checks capabilities and saves.
	 */
	public function __construct( private PostWriter $post_writer ) {}

	/**
	 * Apply a plan as a user.
	 *
	 * @since NEXT_VERSION
	 * @param array $plan    Stored plan, with any edits the user made already merged in.
	 * @param int   $user_id WordPress user ID the change is made as.
	 * @return array The writer's result ('post_id', 'edit_url', 'status'), or ['error' => string, 'code' => string] with one of the CODE_ constants.
	 */
	public function apply( array $plan, int $user_id ): array {
		if ( 'seo' === ( $plan['plan_type'] ?? '' ) ) {
			return $this->apply_seo( $plan, $user_id );
		}

		$stale = $this->stale_error( $plan );
		if ( null !== $stale ) {
			return $stale;
		}

		$args   = $this->plan_to_tool_args( $plan );
		$result = 'update' === ( $plan['plan_type'] ?? 'create' )
			? $this->post_writer->update( $args, $user_id )
			: $this->post_writer->create( $args, $user_id );

		if ( isset( $result['error'] ) ) {
			return [
				'error' => $result['error'],
				'code'  => self::CODE_FAILED,
			];
		}

		return $result;
	}

	/**
	 * Apply a plan of SEO details to a post.
	 *
	 * The checks live here, not only in the REST route, so every caller gets them: the post
	 * still exists, the user may edit it, writing and the SEO module are on, and the site has
	 * not switched SEO changes off since the plan was made. The post's own content is not
	 * touched, so a change to it since the plan was made is not a conflict.
	 *
	 * @since NEXT_VERSION
	 * @param array $plan    Stored plan with the four SEO fields.
	 * @param int   $user_id WordPress user ID the change is made as.
	 * @return array ['post_id', 'status', 'updated', 'skipped'], or ['error' => string, 'code' => string].
	 */
	private function apply_seo( array $plan, int $user_id ): array {
		$post_id = \absint( $plan['post_id'] ?? 0 );
		$post    = 0 !== $post_id ? \get_post( $post_id ) : null;
		if ( null === $post || 'trash' === $post->post_status ) {
			return [
				'error' => \__( 'This post has been deleted since the proposal was made. Ask the assistant again.', 'plume' ),
				'code'  => self::CODE_POST_GONE,
			];
		}

		if (
			ToolPermissions::MODE_NEVER === ToolPermissions::mode( ToolPermissions::SEO_META )
			|| ! (bool) \get_option( 'plume_enable_write_tools', true )
			|| ! ( new \Plume\Core\ModuleRegistry() )->is_enabled( 'seo' )
		) {
			return [
				'error' => \__( 'Changing SEO details is switched off on this site.', 'plume' ),
				'code'  => self::CODE_FAILED,
			];
		}

		if ( ! \user_can( $user_id, 'edit_post', $post_id ) ) {
			return [
				'error' => \__( 'You are not allowed to edit this post.', 'plume' ),
				'code'  => self::CODE_FAILED,
			];
		}

		$fields = [];
		foreach ( [ 'meta_title', 'og_description', 'excerpt', 'alt_text' ] as $field ) {
			$fields[ $field ] = (string) ( $plan[ $field ] ?? '' );
		}

		$applied = \Plume\Modules\Seo\SeoModule::apply_for_post( $post_id, $fields, $user_id );

		return [
			'post_id' => $post_id,
			'status'  => 'applied',
			'updated' => $applied['updated'],
			'skipped' => $applied['skipped'],
		];
	}

	/**
	 * Refuse an update plan whose post has changed since the plan was made.
	 *
	 * The rewrite replaces the whole body, so approving a plan built on an old version
	 * would silently overwrite whatever was saved in between. The version is a hash of
	 * the title and body, so a change to anything else (an SEO field the assistant just
	 * wrote, for example) does not count. Plans staged before this check existed carry
	 * no marker and are let through.
	 *
	 * @since NEXT_VERSION
	 * @param array $plan Stored plan.
	 * @return array|null ['error' => string, 'code' => string], or null when the plan may be applied.
	 */
	private function stale_error( array $plan ): ?array {
		if ( 'update' !== ( $plan['plan_type'] ?? 'create' ) || ! isset( $plan['base_hash'] ) ) {
			return null;
		}

		$post = \get_post( \absint( $plan['post_id'] ?? 0 ) );
		if ( null === $post || 'trash' === $post->post_status ) {
			return [
				'error' => \__( 'This post has been deleted since the plan was made. Ask the assistant again.', 'plume' ),
				'code'  => self::CODE_POST_GONE,
			];
		}

		if ( ToolExecutor::post_version( $post ) !== (string) $plan['base_hash'] ) {
			return [
				'error' => \__( 'This post changed after the plan was made. Ask again to rebuild it on the latest version.', 'plume' ),
				'code'  => self::CODE_STALE,
			];
		}

		return null;
	}

	/**
	 * Convert a stored plan array into tool-executor arguments.
	 *
	 * @since 1.8.0
	 * @param array $plan Stored plan data from transient.
	 * @return array
	 */
	private function plan_to_tool_args( array $plan ): array {
		if ( 'update' === ( $plan['plan_type'] ?? 'create' ) ) {
			$args = [
				'post_id' => $plan['post_id'],
				'content' => $plan['new_content'] ?? '',
			];
			if ( ! empty( $plan['new_title'] ) ) {
				$args['title'] = $plan['new_title'];
			}
			if ( ! empty( $plan['post_status'] ) ) {
				$args['status'] = $plan['post_status'];
			}
			if ( isset( $plan['post_date'] ) ) {
				$args['post_date'] = $plan['post_date'];
			}
			if ( ! empty( $plan['meta_fields'] ) ) {
				$args['meta_fields'] = $plan['meta_fields'];
			}
			return $args;
		}

		$args = [
			'title'     => $plan['title'],
			// Older pending plans stored before content became required only carry an outline.
			'content'   => ! empty( $plan['content'] ) ? $plan['content'] : ( $plan['outline'] ?? '' ),
			'status'    => $plan['post_status'] ?? 'draft',
			'post_type' => $plan['post_type'] ?? 'post',
		];
		if ( isset( $plan['post_date'] ) ) {
			$args['post_date'] = $plan['post_date'];
		}
		if ( ! empty( $plan['meta_fields'] ) ) {
			$args['meta_fields'] = $plan['meta_fields'];
		}
		return $args;
	}
}
