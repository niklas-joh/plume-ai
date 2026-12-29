<?php
/**
 * Integration tests for per-field permissions on the fields Plume writes.
 *
 * @package Plume\Tests\Integration\Tools
 */

declare( strict_types=1 );

namespace Plume\Tests\Integration\Tools;

use Plume\Tests\Integration\IntegrationTestCase;
use Plume\Tools\ToolExecutor;
use Plume\Tools\ToolPermissions;
use Plume\Tools\ToolRegistry;

/**
 * Runs the real capability checks: registered meta rules, protected keys and the plan routes.
 *
 * @since NEXT_VERSION
 */
class FieldPermissionTest extends IntegrationTestCase {

	/**
	 * Meta keys registered by the current test, as [ key, post type or '' ].
	 *
	 * @var array<int, array{0: string, 1: string}>
	 */
	private array $registered = [];

	/**
	 * Unregister what the test registered. Filters are restored by WP_UnitTestCase.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function tearDown(): void {
		foreach ( $this->registered as [ $key, $subtype ] ) {
			unregister_meta_key( 'post', $key, $subtype );
		}
		$this->registered = [];

		parent::tearDown();
	}

	/**
	 * Register a meta key for this test only.
	 *
	 * @since NEXT_VERSION
	 * @param string        $key           Meta key.
	 * @param string        $subtype       Post type, or '' for every post type.
	 * @param callable|null $auth_callback Rule, or null for the WordPress default.
	 * @return void
	 */
	private function register_key( string $key, string $subtype = '', ?callable $auth_callback = null ): void {
		$args = [
			'object_subtype' => $subtype,
			'single'         => true,
			'type'           => 'string',
		];
		if ( null !== $auth_callback ) {
			$args['auth_callback'] = $auth_callback;
		}
		register_meta( 'post', $key, $args );
		$this->registered[] = [ $key, $subtype ];
	}

	/**
	 * A draft post owned by nobody in particular.
	 *
	 * @since NEXT_VERSION
	 * @param string $post_type Post type.
	 * @return int Post ID.
	 */
	private function create_draft( string $post_type = 'post' ): int {
		return self::factory()->post->create(
			[
				'post_type'   => $post_type,
				'post_status' => 'draft',
				'post_title'  => 'Draft',
			]
		);
	}

	/**
	 * Stage a plan as a user.
	 *
	 * @since NEXT_VERSION
	 * @param string                $tool    plan_post or plan_update.
	 * @param array<string, string> $meta    Meta key => value.
	 * @param int                   $user_id User the plan is for.
	 * @param int                   $post_id Post an update rewrites.
	 * @return array Result of the tool.
	 */
	private function stage( string $tool, array $meta, int $user_id, int $post_id = 0 ): array {
		$args = 'plan_update' === $tool
			? [
				'post_id'      => $post_id,
				'changes'      => 'Fields filled in.',
				'base_version' => $this->read_version( $post_id ),
				'content'      => 'Rewritten body.',
			]
			: [
				'title'   => 'New post',
				'content' => 'Body.',
			];

		$args['meta_fields'] = [];
		foreach ( $meta as $key => $value ) {
			$args['meta_fields'][] = [
				'key'   => $key,
				'value' => $value,
			];
		}

		wp_set_current_user( $user_id );
		$result = ( new ToolExecutor( new ToolRegistry() ) )->execute( $tool, $args, $user_id );
		$this->assertArrayHasKey( 'id', $result, $result['error'] ?? 'The plan was not staged.' );

		return $result;
	}

	/**
	 * The version a read for an edit would give for a post.
	 *
	 * @since NEXT_VERSION
	 * @param int $post_id Post ID.
	 * @return string
	 */
	private function read_version( int $post_id ): string {
		return substr( ToolExecutor::post_version( get_post( $post_id ) ), 0, ToolExecutor::READ_VERSION_LENGTH );
	}

	/**
	 * Preview or execute a stored plan over REST as the current user.
	 *
	 * @since NEXT_VERSION
	 * @param array  $plan   Stored plan.
	 * @param string $action preview or execute.
	 * @return array Response data.
	 */
	private function plan_request( array $plan, string $action ): array {
		$method   = 'preview' === $action ? 'GET' : 'POST';
		$response = $this->rest_do( $method, '/plume/v1/plans/' . $plan['id'] . '/' . $action );
		$this->assertSame( 200, $response->get_status() );

		return (array) $response->get_data();
	}

	/**
	 * A field with a refusing rule is named before approval, left alone on approval, and the rest saved.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_a_refused_field_is_named_in_the_preview_and_left_alone_on_approval(): void {
		$this->register_key( 'plume_locked', 'post', static fn(): bool => false );
		$post_id = $this->create_draft();
		update_post_meta( $post_id, 'plume_locked', 'As it was' );
		$plan = $this->stage(
			'plan_update',
			[
				'plume_locked' => 'Changed',
				'subtitle'     => 'New subtitle',
			],
			self::$editor_user_id,
			$post_id
		);

		$preview = $this->plan_request( $plan, 'preview' );

		$this->assertSame( [ 'subtitle' ], array_column( $preview['changes'], 'key' ) );
		$this->assertSame(
			[
				[
					'key'    => 'plume_locked',
					'label'  => '',
					'reason' => 'cannot_edit_field',
				],
			],
			$preview['skipped']
		);

		$applied = $this->plan_request( $plan, 'execute' );

		$this->assertSame( 'Not saved, because you are not allowed to edit them: plume_locked.', $applied['not_saved'] );
		$this->assertSame( 'As it was', get_post_meta( $post_id, 'plume_locked', true ) );
		$this->assertSame( 'New subtitle', get_post_meta( $post_id, 'subtitle', true ) );
	}

	/**
	 * A new post is created first, then each field is asked about that post.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_a_refused_field_of_a_new_post_is_not_stored_and_is_reported(): void {
		add_filter( 'plume_allowed_protected_meta', static fn(): array => [ '_plume_open' ] );
		$this->register_key( 'plume_locked', 'post', static fn(): bool => false );
		$this->register_key( '_plume_open', 'post', '__return_true' );
		$plan = $this->stage(
			'plan_post',
			[
				'plume_locked' => 'Changed',
				'_plume_open'  => 'Stored',
			],
			self::$editor_user_id
		);

		$applied = $this->plan_request( $plan, 'execute' );

		$this->assertSame( 'Not saved, because you are not allowed to edit them: plume_locked.', $applied['not_saved'] );
		$this->assertSame( '', get_post_meta( $applied['post_id'], 'plume_locked', true ) );
		$this->assertSame( 'Stored', get_post_meta( $applied['post_id'], '_plume_open', true ) );
	}

	/**
	 * Yoast SEO registers its keys once without a rule, and again for posts with one.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_seo_details_save_with_keys_registered_the_way_yoast_registers_them(): void {
		foreach ( [ '_yoast_wpseo_title', '_yoast_wpseo_metadesc' ] as $key ) {
			$this->register_key( $key );
			$this->register_key(
				$key,
				'post',
				static fn( $allowed, $meta_key, $object_id ): bool => current_user_can( 'edit_post', $object_id )
			);
		}
		$admin_id = self::factory()->user->create( [ 'role' => 'administrator' ] );
		// The setting this test relies on: WordPress alone refuses the key on a page, to anyone.
		$this->assertFalse( user_can( $admin_id, 'edit_post_meta', $this->create_draft( 'page' ), '_yoast_wpseo_title' ) );

		foreach ( [ self::$editor_user_id, $admin_id ] as $user_id ) {
			foreach ( [ 'post', 'page' ] as $post_type ) {
				$post_id = $this->create_draft( $post_type );
				wp_set_current_user( $user_id );

				$data = (array) $this->rest_do(
					'POST',
					'/plume/v1/seo/apply',
					[
						'post_id'        => $post_id,
						'meta_title'     => 'SEO title',
						'og_description' => 'SEO description',
					]
				)->get_data();

				$this->assertSame( [ 'meta_title', 'og_description' ], $data['updated'], $post_type );
				$this->assertSame( 'SEO title', get_post_meta( $post_id, '_yoast_wpseo_title', true ) );
				$this->assertSame( 'SEO description', get_post_meta( $post_id, '_yoast_wpseo_metadesc', true ) );
			}
		}
	}

	/**
	 * Rank Math marks its keys as protected and registers no rule for them.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_seo_details_save_when_the_keys_are_protected_by_a_filter(): void {
		add_filter(
			'is_protected_meta',
			static fn( $is_protected, $meta_key ) => str_starts_with( (string) $meta_key, 'rank_math_' ) ? true : $is_protected,
			10,
			2
		);
		$post_id = $this->create_draft();
		$this->assertFalse( user_can( self::$editor_user_id, 'edit_post_meta', $post_id, 'rank_math_title' ) );
		wp_set_current_user( self::$editor_user_id );

		$data = (array) $this->rest_do(
			'POST',
			'/plume/v1/seo/apply',
			[
				'post_id'        => $post_id,
				'meta_title'     => 'SEO title',
				'og_description' => 'SEO description',
			]
		)->get_data();

		$this->assertSame( [ 'meta_title', 'og_description' ], $data['updated'] );
		$this->assertSame( 'SEO title', get_post_meta( $post_id, 'rank_math_title', true ) );
		$this->assertSame( 'SEO description', get_post_meta( $post_id, 'rank_math_description', true ) );
	}

	/**
	 * A refusing rule on the filter WordPress applies skips that field and no other.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_a_refusing_rule_skips_the_seo_title_and_saves_the_description(): void {
		add_filter( 'auth_post_meta__yoast_wpseo_title', static fn(): bool => false );
		$post_id = $this->create_draft();
		wp_set_current_user( self::$editor_user_id );

		$data = (array) $this->rest_do(
			'POST',
			'/plume/v1/seo/apply',
			[
				'post_id'        => $post_id,
				'meta_title'     => 'SEO title',
				'og_description' => 'SEO description',
			]
		)->get_data();

		$this->assertSame( [ 'og_description' ], $data['updated'] );
		$this->assertSame( [ 'meta_title' => 'cannot_edit_field' ], (array) $data['skipped'] );
		$this->assertSame( '', get_post_meta( $post_id, '_yoast_wpseo_title', true ) );
		$this->assertSame( '', get_post_meta( $post_id, 'rank_math_title', true ) );
		$this->assertSame( 'SEO description', get_post_meta( $post_id, '_yoast_wpseo_metadesc', true ) );
	}

	/**
	 * A change the assistant applies itself still says which field was refused.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_a_change_applied_without_asking_names_the_refused_field(): void {
		ToolPermissions::set( ToolPermissions::UPDATE_POST, ToolPermissions::MODE_ALLOW );
		$this->register_key( 'plume_locked', 'post', static fn(): bool => false );
		$post_id = $this->create_draft();

		$result = $this->stage(
			'plan_update',
			[
				'plume_locked' => 'Changed',
				'subtitle'     => 'New subtitle',
			],
			self::$editor_user_id,
			$post_id
		);

		$this->assertSame( 'applied', $result['status'] );
		$this->assertSame( 'Not saved, because you are not allowed to edit them: plume_locked.', $result['not_saved'] );
		$this->assertSame( '', get_post_meta( $post_id, 'plume_locked', true ) );
		$this->assertSame( 'New subtitle', get_post_meta( $post_id, 'subtitle', true ) );
	}

	/**
	 * Publishing permission still refuses the whole change, fields included.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_a_person_who_may_not_publish_is_refused_as_a_whole(): void {
		$contributor = self::factory()->user->create( [ 'role' => 'contributor' ] );
		$plan        = $this->stage( 'plan_post', [ 'subtitle' => 'Kept back' ], $contributor );

		$response = $this->rest_do( 'POST', '/plume/v1/plans/' . $plan['id'] . '/execute', [ 'status' => 'publish' ] );

		$this->assertSame( 403, $response->get_status() );
		$this->assertSame(
			[],
			get_posts(
				[
					'author'      => $contributor,
					'post_status' => 'any',
				]
			)
		);
	}

	/**
	 * A revision would be judged by the rules of the revision type, while WordPress
	 * writes its meta to the parent, so it is refused.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_a_revision_cannot_be_used_to_reach_a_refused_field(): void {
		$this->register_key( 'plume_locked', 'post', static fn(): bool => false );
		$post_id     = $this->create_draft();
		$revision_id = wp_save_post_revision( $post_id );
		if ( ! is_int( $revision_id ) || $revision_id <= 0 ) {
			$revision_id = _wp_put_post_revision( $post_id );
		}

		$this->assertFalse( \Plume\Tools\MetaAccess::may_edit( self::$editor_user_id, $revision_id, 'plume_locked' ) );

		// Run directly: stage() expects a plan, and this one must be refused.
		wp_set_current_user( self::$editor_user_id );
		$result = ( new ToolExecutor( new ToolRegistry() ) )->execute(
			'plan_update',
			[
				'post_id'      => $revision_id,
				'changes'      => 'Fields filled in.',
				'base_version' => $this->read_version( $revision_id ),
				'content'      => 'Rewritten body.',
				'meta_fields'  => [
					[
						'key'   => 'plume_locked',
						'value' => 'Changed',
					],
				],
			],
			self::$editor_user_id
		);

		$this->assertSame( 'Post not found.', $result['error'] ?? '' );
		$this->assertSame( '', get_post_meta( $post_id, 'plume_locked', true ) );
	}

	/**
	 * A lock a site puts on a protected key by hand is a rule, not the default.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_a_manual_lock_on_a_registered_key_is_honoured(): void {
		add_filter( 'plume_allowed_protected_meta', static fn(): array => [ '_plume_manual' ] );
		$this->register_key( '_plume_manual' );
		// Takes the place of the default WordPress added, with a different argument count.
		add_filter( 'auth_post_meta__plume_manual', '__return_false' );
		$post_id = $this->create_draft();
		$plan    = $this->stage( 'plan_update', [ '_plume_manual' => 'Changed' ], self::$editor_user_id, $post_id );

		$preview = $this->plan_request( $plan, 'preview' );
		$this->plan_request( $plan, 'execute' );

		$this->assertSame( [ '_plume_manual' ], array_column( $preview['skipped'], 'key' ) );
		$this->assertSame( '', get_post_meta( $post_id, '_plume_manual', true ) );
	}
}
