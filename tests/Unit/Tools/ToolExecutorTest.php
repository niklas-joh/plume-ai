<?php
declare( strict_types=1 );

namespace Plume\Tests\Unit\Tools;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Plume\Tools\PlanApplier;
use Plume\Tools\PostWriter;
use Plume\Tools\ToolExecutor;
use Plume\Tools\ToolGate;
use Plume\Tools\ToolPermissions;
use Plume\Tools\ToolRegistry;
use PHPUnit\Framework\TestCase;

if ( ! defined( 'HOUR_IN_SECONDS' ) ) {
	define( 'HOUR_IN_SECONDS', 3600 );
}

if ( ! defined( 'MINUTE_IN_SECONDS' ) ) {
	define( 'MINUTE_IN_SECONDS', 60 );
}

class ToolExecutorTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( 'get_option' )->alias( fn( $key, $default = false ) => $default );
		Functions\when( 'get_post_type_object' )->alias(
			static fn( string $post_type ): ?object => in_array( $post_type, [ 'post', 'page' ], true )
				? (object) [
					'cap' => (object) [
						'create_posts'  => 'post' === $post_type ? 'edit_posts' : 'edit_pages',
						'publish_posts' => 'post' === $post_type ? 'publish_posts' : 'publish_pages',
					],
				]
				: null
		);
		Functions\when( 'get_post' )->alias(
			static fn( int $id ): object => (object) [ 'ID' => $id, 'post_type' => 'post', 'post_content' => '', 'post_author' => 1 ]
		);
	}

	protected function tearDown(): void {
		\WP_Query::$stub_posts = [];
		Monkey\tearDown();
		parent::tearDown();
	}

	// -------------------------------------------------------------------------
	// Helpers
	// -------------------------------------------------------------------------

	private function make_executor( array $allowed_post_types = [ 'post', 'page' ], ?array $gate_answer = null, bool $plan_post_available = true, ?PlanApplier $applier = null ): ToolExecutor {
		$registry = $this->createMock( ToolRegistry::class );
		$registry->method( 'allowed_post_types' )->willReturn( $allowed_post_types );
		$registry->method( 'is_available' )->willReturn( $plan_post_available );
		// The abilities are real (see tests/Helpers/wp-abilities-stubs.php); only the post types are set here.
		$registry->method( 'ability' )->willReturnCallback( static fn( string $name ) => ( new ToolRegistry() )->ability( $name ) );

		// These tests exercise what each tool does once it runs. The real gate needs core's
		// schema validator, so it has its own tests on a real WordPress (tests/Integration/Tools).
		// Without an answer the stand-in lets every call through unchanged.
		$gate = new class( $registry, $gate_answer ) extends ToolGate {
			public function __construct( ToolRegistry $registry, private ?array $answer ) {
				parent::__construct( $registry );
			}

			public function check( string $tool_name, array $args, int $user_id ): array {
				return $this->answer ?? [ 'args' => $args ];
			}
		};

		return new ToolExecutor( $registry, $gate, $applier );
	}

	// -------------------------------------------------------------------------
	// Dispatch
	// -------------------------------------------------------------------------

	public function test_execute_unknown_tool_returns_error(): void {
		$executor = $this->make_executor();
		$result   = $executor->execute( 'nonexistent_tool', [], 1 );

		$this->assertArrayHasKey( 'error', $result );
		$this->assertStringContainsString( 'Unknown tool', $result['error'] );
		$this->assertStringContainsString( 'nonexistent_tool', $result['error'] );
	}

	public function test_execute_turns_an_ability_error_into_the_error_shape(): void {
		$ability = new \WP_Ability(
			'plume/get-site-info',
			[
				'execute_callback' => static fn() => new \WP_Error( 'ability_invalid_output', 'Bad output.' ),
			]
		);
		$registry = $this->createMock( ToolRegistry::class );
		$registry->method( 'ability' )->willReturn( $ability );
		Functions\when( 'is_wp_error' )->alias( static fn( $thing ): bool => $thing instanceof \WP_Error );
		$gate = new class( $registry ) extends ToolGate {
			public function check( string $tool_name, array $args, int $user_id ): array {
				return [ 'args' => $args ];
			}
		};

		$result = ( new ToolExecutor( $registry, $gate ) )->execute( 'get_site_info', [], 1 );

		$this->assertSame( [ 'error' => 'Bad output.' ], $result );
	}

	public function test_execute_runs_the_tool_as_the_given_user_and_surface(): void {
		$seen    = [];
		$ability = new \WP_Ability(
			'plume/get-site-info',
			[
				'execute_callback' => static function () use ( &$seen ): array {
					$seen = [ \Plume\Tools\ToolCall::user_id(), \Plume\Tools\ToolCall::surface() ];
					return [ 'ok' => true ];
				},
			]
		);
		$registry = $this->createMock( ToolRegistry::class );
		$registry->method( 'ability' )->willReturn( $ability );
		Functions\when( 'is_wp_error' )->justReturn( false );
		$gate = new class( $registry ) extends ToolGate {
			public function check( string $tool_name, array $args, int $user_id ): array {
				return [ 'args' => $args ];
			}
		};

		( new ToolExecutor( $registry, $gate ) )->execute( 'get_site_info', [], 42, 'chat' );

		$this->assertSame( [ 42, 'chat' ], $seen );
	}

	public function test_execute_returns_only_the_gate_error_when_the_gate_refuses(): void {
		// A refused call must never reach the tool: no user_can or query is stubbed here,
		// so reaching the tool method would fail the test.
		$executor = $this->make_executor( [ 'post', 'page' ], [ 'error' => 'No.', 'code' => 'forbidden' ] );

		$this->assertSame( [ 'error' => 'No.' ], $executor->execute( 'get_site_info', [], 1 ) );
	}

	public function test_execute_runs_the_tool_with_the_arguments_the_gate_cleaned(): void {
		Functions\when( 'user_can' )->justReturn( false );
		Functions\when( 'absint' )->alias( static fn( $v ) => (int) abs( $v ) );

		// The caller sent 7; the gate stub returned 0. The tool must see 0 and so reject it.
		$executor = $this->make_executor( [ 'post', 'page' ], [ 'args' => [ 'post_id' => 0 ] ] );
		$result   = $executor->execute( 'get_post_content', [ 'post_id' => 7 ], 1 );

		$this->assertSame( 'A valid post_id is required.', $result['error'] );
	}

	// -------------------------------------------------------------------------
	// plan_post: meta_fields in either shape
	// -------------------------------------------------------------------------

	/**
	 * Run plan_post and return the plan it stored.
	 *
	 * @param mixed $meta_fields The `meta_fields` argument.
	 * @return array<string,mixed> The stored plan.
	 */
	private function stored_plan_for( mixed $meta_fields ): array {
		$stored = [];
		Functions\when( 'user_can' )->justReturn( true );
		Functions\when( 'sanitize_key' )->alias( static fn( $v ) => strtolower( (string) $v ) );
		Functions\when( 'sanitize_textarea_field' )->alias( static fn( $v ) => (string) $v );
		Functions\when( 'wp_kses_post' )->alias( static fn( $v ) => (string) $v );
		Functions\when( 'wp_generate_uuid4' )->justReturn( 'abcdef12-0000-0000-0000-000000000000' );
		Functions\when( 'set_transient' )->alias(
			static function ( string $key, $value ) use ( &$stored ): bool {
				$stored = $value;
				return true;
			}
		);

		$args = [ 'title' => 'Tea', 'content' => '# Body' ];
		if ( null !== $meta_fields ) {
			$args['meta_fields'] = $meta_fields;
		}
		$this->make_executor()->execute( 'plan_post', $args, 1 );

		return $stored;
	}

	public function test_plan_post_stores_meta_sent_as_key_and_value_pairs_as_a_map(): void {
		$plan = $this->stored_plan_for( [ [ 'key' => '_price', 'value' => '9.99' ], [ 'key' => 'sku', 'value' => 'ABC' ] ] );

		$this->assertSame( [ '_price' => '9.99', 'sku' => 'ABC' ], $plan['meta_fields'] );
	}

	public function test_plan_post_still_stores_meta_sent_as_the_earlier_map(): void {
		$plan = $this->stored_plan_for( [ '_price' => '9.99' ] );

		$this->assertSame( [ '_price' => '9.99' ], $plan['meta_fields'] );
	}

	public function test_plan_post_stores_no_meta_when_none_is_usable(): void {
		$this->assertArrayNotHasKey( 'meta_fields', $this->stored_plan_for( null ) );
		$this->assertArrayNotHasKey( 'meta_fields', $this->stored_plan_for( [] ) );
		$this->assertArrayNotHasKey( 'meta_fields', $this->stored_plan_for( [ [ 'key' => '', 'value' => 'x' ] ] ) );
	}

	// -------------------------------------------------------------------------
	// get_recent_posts
	// -------------------------------------------------------------------------

	public function test_get_recent_posts_rejects_disallowed_post_type(): void {
		Functions\when( 'user_can' )->justReturn( true );
		Functions\when( 'sanitize_key' )->alias( static fn( $v ) => $v );

		// Registry allows only 'post', but we pass 'product'.
		$executor = $this->make_executor( [ 'post' ] );
		$result   = $executor->execute( 'get_recent_posts', [ 'post_type' => 'product' ], 1 );

		$this->assertArrayHasKey( 'error', $result );
		$this->assertStringContainsString( 'not permitted', $result['error'] );
	}

	/**
	 * Build a minimal WP_Post-like object.
	 */
	private function make_post( int $id, string $status, int $author, string $password = '' ): \WP_Post {
		$post                = new \WP_Post();
		$post->ID            = $id;
		$post->post_title    = "Post {$id}";
		$post->post_content  = "Body of post {$id}.";
		$post->post_excerpt  = '';
		$post->post_status   = $status;
		$post->post_author   = (string) $author;
		$post->post_date     = '2026-01-01 12:00:00';
		$post->post_password = $password;
		return $post;
	}

	/**
	 * Stub the WordPress helpers the list tools call while building results.
	 */
	private function stub_list_helpers(): void {
		Functions\when( 'sanitize_key' )->alias( static fn( $v ) => $v );
		Functions\when( 'sanitize_text_field' )->alias( static fn( $v ) => $v );
		Functions\when( 'wp_strip_all_tags' )->alias( static fn( $v ) => $v );
		Functions\when( 'wp_trim_words' )->alias( static fn( $v ) => $v );
		Functions\when( 'get_permalink' )->justReturn( 'https://example.com/p' );
		Functions\when( 'wp_reset_postdata' )->justReturn( null );
	}

	/**
	 * Stub user_can() as a Contributor (user 7): read_post/edit_post only on their own posts.
	 *
	 * @param object[] $posts Posts the capability check may be asked about.
	 */
	private function act_as_contributor( array $posts ): void {
		$authors = [];
		foreach ( $posts as $post ) {
			$authors[ $post->ID ] = (int) $post->post_author;
		}
		Functions\when( 'user_can' )->alias(
			static function ( int $user_id, string $capability, ...$args ) use ( $authors ): bool {
				if ( 'edit_posts' === $capability ) {
					return true;
				}
				if ( in_array( $capability, [ 'read_post', 'edit_post' ], true ) ) {
					$post_id = (int) ( $args[0] ?? 0 );
					return ( $authors[ $post_id ] ?? 0 ) === $user_id;
				}
				return false;
			}
		);
	}

	public function test_get_recent_posts_hides_other_users_drafts_and_private_posts(): void {
		$this->stub_list_helpers();
		$own_draft     = $this->make_post( 1, 'draft', 7 );
		$other_draft   = $this->make_post( 2, 'draft', 3 );
		$other_private = $this->make_post( 3, 'private', 3 );
		\WP_Query::$stub_posts = [ $own_draft, $other_draft, $other_private ];
		$this->act_as_contributor( \WP_Query::$stub_posts );

		$result = $this->make_executor()->execute( 'get_recent_posts', [ 'status' => 'any' ], 7 );

		$this->assertSame( [ 1 ], array_column( $result['posts'], 'id' ) );
	}

	public function test_get_recent_posts_hides_password_protected_posts_the_user_cannot_edit(): void {
		$this->stub_list_helpers();
		$protected = $this->make_post( 4, 'publish', 3, 'secret' );
		\WP_Query::$stub_posts = [ $protected ];
		Functions\when( 'user_can' )->alias(
			static fn( int $user_id, string $capability ): bool => 'edit_post' !== $capability
		);

		$result = $this->make_executor()->execute( 'get_recent_posts', [], 7 );

		$this->assertSame( [], $result['posts'] );
	}

	public function test_search_posts_hides_posts_the_user_cannot_read(): void {
		$this->stub_list_helpers();
		$own   = $this->make_post( 1, 'publish', 7 );
		$other = $this->make_post( 2, 'private', 3 );
		\WP_Query::$stub_posts = [ $own, $other ];
		$this->act_as_contributor( \WP_Query::$stub_posts );

		$result = $this->make_executor()->execute( 'search_posts', [ 'query' => 'post' ], 7 );

		$this->assertSame( [ 1 ], array_column( $result['posts'], 'id' ) );
	}

	// -------------------------------------------------------------------------
	// get_post_content
	// -------------------------------------------------------------------------

	public function test_get_post_content_blocks_private_post_for_other_user(): void {
		Functions\when( 'absint' )->alias( static fn( $v ) => (int) abs( $v ) );

		// A draft by user 10.
		Functions\when( 'get_post' )->justReturn( $this->make_post( 42, 'draft', 10 ) );

		// user_can: return false for any capability check (not author, not editor).
		Functions\when( 'user_can' )->justReturn( false );

		$executor = $this->make_executor();
		// User 99 is neither the author (10) nor has edit_others_posts.
		$result = $executor->execute( 'get_post_content', [ 'post_id' => 42 ], 99 );

		$this->assertArrayHasKey( 'error', $result );
		$this->assertStringContainsString( 'authorised', strtolower( $result['error'] ) );
	}

	public function test_get_post_content_refuses_a_post_type_the_site_has_not_allowed(): void {
		$post            = new \WP_Post();
		$post->ID        = 5;
		$post->post_type = 'product';

		Functions\when( 'absint' )->alias( fn( $v ) => abs( (int) $v ) );
		Functions\when( 'get_post' )->justReturn( $post );
		Functions\when( 'user_can' )->justReturn( true );

		$result = $this->make_executor()->execute( 'get_post_content', [ 'post_id' => 5 ], 1 );

		$this->assertSame( [ 'error' => 'Post type not permitted. It can be allowed in Plume Settings, under What Plume can work on.' ], $result );
	}

	public function test_get_pages_refuses_when_pages_are_not_allowed(): void {
		$result = $this->make_executor( [ 'post' ] )->execute( 'get_pages', [], 1 );

		$this->assertSame( [ 'error' => 'Post type not permitted. It can be allowed in Plume Settings, under What Plume can work on.' ], $result );
	}

	public function test_get_post_content_delegates_to_read_post(): void {
		Functions\when( 'absint' )->alias( static fn( $v ) => (int) abs( $v ) );
		Functions\when( 'apply_filters' )->alias( static fn( $hook, $v ) => $v );
		Functions\when( 'wp_strip_all_tags' )->alias( static fn( $v ) => $v );
		Functions\when( 'get_permalink' )->justReturn( 'https://example.com/p' );
		Functions\when( 'get_post' )->justReturn( $this->make_post( 42, 'private', 3 ) );
		Functions\when( 'has_block' )->justReturn( false );

		$checked = [];
		Functions\when( 'user_can' )->alias(
			static function ( int $user_id, string $capability, ...$args ) use ( &$checked ): bool {
				$checked[] = [ $capability, $args[0] ?? null ];
				return true;
			}
		);

		$result = $this->make_executor()->execute( 'get_post_content', [ 'post_id' => 42 ], 99 );

		$this->assertContains( [ 'read_post', 42 ], $checked );
		$this->assertSame( 42, $result['id'] );
	}

	public function test_get_post_content_is_the_same_whether_for_edit_is_false_or_absent(): void {
		Functions\when( 'absint' )->alias( static fn( $v ) => (int) abs( $v ) );
		Functions\when( 'apply_filters' )->alias( static fn( $hook, $v ) => $v );
		Functions\when( 'wp_strip_all_tags' )->alias( static fn( $v ) => strip_tags( $v ) );
		Functions\when( 'get_permalink' )->justReturn( 'https://example.com/p' );
		Functions\when( 'user_can' )->justReturn( true );
		Functions\when( 'has_block' )->justReturn( false );
		$post               = $this->make_post( 42, 'publish', 3 );
		$post->post_content = '<!-- wp:paragraph --><p>Body.</p><!-- /wp:paragraph -->';
		Functions\when( 'get_post' )->justReturn( $post );

		$absent = $this->make_executor()->execute( 'get_post_content', [ 'post_id' => 42 ], 99 );
		$false  = $this->make_executor()->execute( 'get_post_content', [ 'post_id' => 42, 'for_edit' => false ], 99 );

		$this->assertSame( $absent, $false );
		$this->assertSame( [ 'id', 'title', 'content', 'status', 'date', 'permalink' ], array_keys( $absent ) );
		$this->assertSame( 'Body.', $absent['content'] );
	}

	public function test_get_post_content_blocks_password_protected_post_without_edit_post(): void {
		Functions\when( 'absint' )->alias( static fn( $v ) => (int) abs( $v ) );
		Functions\when( 'get_post' )->justReturn( $this->make_post( 42, 'publish', 3, 'secret' ) );
		Functions\when( 'user_can' )->alias(
			static fn( int $user_id, string $capability ): bool => 'edit_post' !== $capability
		);

		$result = $this->make_executor()->execute( 'get_post_content', [ 'post_id' => 42 ], 99 );

		$this->assertArrayHasKey( 'error', $result );
		$this->assertStringContainsString( 'authorised', strtolower( $result['error'] ) );
	}

	// -------------------------------------------------------------------------
	// generate_seo_meta
	// -------------------------------------------------------------------------

	public function test_generate_seo_meta_returns_error_for_invalid_post_id(): void {
		Functions\when( 'absint' )->justReturn( 0 );
		Functions\when( '__' )->alias( fn( $s ) => $s );

		$executor = $this->make_executor();
		$result   = $executor->execute( 'generate_seo_meta', [ 'post_id' => 0 ], 1 );

		$this->assertArrayHasKey( 'error', $result );
		$this->assertStringContainsString( 'post_id', $result['error'] );
	}

	/**
	 * The executor, not only the tool list, refuses SEO while the module is off (#1106).
	 *
	 * @since NEXT_VERSION
	 */
	public function test_generate_seo_meta_returns_error_when_seo_module_is_disabled(): void {
		Functions\when( 'get_option' )->alias(
			static fn( $key, $default = false ) => 'plume_modules' === $key ? [ 'seo' => false ] : $default
		);
		Functions\when( '__' )->alias( fn( $s ) => $s );
		Functions\expect( 'get_post' )->never();

		$result = $this->make_executor()->execute( 'generate_seo_meta', [ 'post_id' => 5 ], 1 );

		$this->assertArrayHasKey( 'error', $result );
		$this->assertStringContainsString( 'SEO module', $result['error'] );
	}

	public function test_execute_accepts_a_surface_without_changing_tool_results(): void {
		Functions\when( 'absint' )->justReturn( 0 );
		Functions\when( '__' )->alias( fn( $s ) => $s );
		Functions\when( 'user_can' )->justReturn( false );

		$executor = $this->make_executor();

		$this->assertSame(
			$executor->execute( 'generate_seo_meta', [ 'post_id' => 0 ], 1 ),
			$executor->execute( 'generate_seo_meta', [ 'post_id' => 0 ], 1, 'editor_chat' )
		);
		$this->assertSame(
			$executor->execute( 'get_post_content', [ 'post_id' => 0 ], 1 ),
			$executor->execute( 'get_post_content', [ 'post_id' => 0 ], 1, 'editor_chat' )
		);
	}

	public function test_generate_seo_meta_returns_error_when_post_not_found(): void {
		Functions\when( 'absint' )->alias( static fn( $v ) => (int) abs( $v ) );
		Functions\when( 'get_post' )->justReturn( null );
		Functions\when( '__' )->alias( fn( $s ) => $s );

		$executor = $this->make_executor();
		$result   = $executor->execute( 'generate_seo_meta', [ 'post_id' => 5 ], 1 );

		$this->assertArrayHasKey( 'error', $result );
		$this->assertStringContainsString( 'not found', strtolower( $result['error'] ) );
	}

	public function test_generate_seo_meta_returns_error_without_edit_post_cap(): void {
		Functions\when( 'absint' )->alias( static fn( $v ) => (int) abs( $v ) );

		$post               = new \stdClass();
		$post->ID           = 5;
		$post->post_author  = 1;
		$post->post_title   = 'Test Post';
		$post->post_content = 'Content';

		Functions\when( 'get_post' )->justReturn( $post );
		Functions\when( 'user_can' )->justReturn( false );
		Functions\when( '__' )->alias( fn( $s ) => $s );

		$executor = $this->make_executor();
		$result   = $executor->execute( 'generate_seo_meta', [ 'post_id' => 5 ], 1 );

		$this->assertArrayHasKey( 'error', $result );
		$this->assertStringContainsString( 'permissions', strtolower( $result['error'] ) );
	}

	/**
	 * Free-tier users are no longer short-circuited to a manual-suggestion
	 * snippet — every tier reaches SeoModule::generate_for_post(); the Worker's
	 * credit ledger is the only enforcement point now. ToolExecutor has no DI
	 * seam for SeoModule, so generate_for_post() runs for real and fails on its
	 * own unmocked dependencies (e.g. ProviderFactory) — the test asserts the
	 * tier-gate's distinguishing shape (`seo_access`/manual-suggestion note) is
	 * gone, not that the call fully succeeds end-to-end.
	 */
	public function test_generate_seo_meta_reaches_generator_for_free_tier(): void {
		Functions\when( 'absint' )->alias( static fn( $v ) => (int) abs( $v ) );

		$post               = new \stdClass();
		$post->ID           = 5;
		$post->post_author  = 1;
		$post->post_title   = 'Great Post';
		$post->post_content = 'The post body content here.';
		$post->post_excerpt = '';

		Functions\when( 'get_post' )->justReturn( $post );
		Functions\when( 'user_can' )->justReturn( true );
		// Free tier (site option default) — must no longer short-circuit.
		Functions\when( 'get_current_user_id' )->justReturn( 1 );
		Functions\when( 'wp_strip_all_tags' )->alias( fn( $s ) => $s );
		Functions\when( '__' )->alias( fn( $s ) => $s );
		Functions\when( 'get_post_thumbnail_id' )->justReturn( 0 );

		$executor = $this->make_executor();
		$result   = $executor->execute( 'generate_seo_meta', [ 'post_id' => 5 ], 1 );

		$this->assertArrayNotHasKey( 'seo_access', $result, 'The tier gate must be gone — every tier reaches the generator.' );
		if ( isset( $result['error'] ) ) {
			$this->assertStringNotContainsString( 'Pro plan', $result['error'] );
		}
	}

	/**
	 * A simulated zero-quota free-tier user must still reach
	 * SeoModule::generate_for_post() — the local WordPress-side quota
	 * pre-check was deleted; the Worker's KV ledger is the only enforcer.
	 */
	public function test_generate_seo_meta_reaches_generator_when_local_usage_meta_is_exhausted(): void {
		Functions\when( 'absint' )->alias( static fn( $v ) => (int) abs( $v ) );

		$post               = new \stdClass();
		$post->ID           = 5;
		$post->post_author  = 1;
		$post->post_title   = 'Great Post';
		$post->post_content = 'The post body content here.';
		$post->post_excerpt = '';

		Functions\when( 'get_post' )->justReturn( $post );
		Functions\when( 'user_can' )->justReturn( true );
		Functions\when( 'get_current_user_id' )->justReturn( 1 );
		Functions\when( '__' )->alias( fn( $s ) => $s );
		Functions\when( 'wp_strip_all_tags' )->alias( fn( $s ) => $s );
		Functions\when( 'get_post_thumbnail_id' )->justReturn( 0 );

		$month_key = 'plume_usage_' . gmdate( 'Y_m' );
		// pro_managed is site-level now; usage meta still per-user. Usage is set
		// far above any historical limit to simulate "exhausted" — must no longer matter.
		Functions\when( 'get_option' )->alias(
			fn( $key, $default = false ) =>
				'plume_site_tier' === $key ? 'pro_managed' : $default
		);
		Functions\when( 'get_user_meta' )->alias(
			function ( int $user_id, string $key, bool $single ) use ( $month_key ): mixed {
				if ( $month_key === $key ) {
					return '3000000';
				}
				return '';
			}
		);

		$executor = $this->make_executor();
		$result   = $executor->execute( 'generate_seo_meta', [ 'post_id' => 5 ], 1 );

		if ( isset( $result['error'] ) ) {
			$this->assertStringNotContainsString( 'limit', strtolower( $result['error'] ), 'The local quota pre-check must be gone — only the Worker enforces credits now.' );
		}
	}

	/**
	 * Stub a post with a featured image the user cannot edit, and a BYOK Claude site
	 * whose SEO reply succeeds, capturing the provider request bodies.
	 *
	 * @param array<int, array<string, mixed>> $bodies Receives each decoded request body.
	 */
	private function stub_successful_seo_with_image( ?array &$bodies, bool $can_edit_image ): void {
		global $wpdb;
		$wpdb = \Plume\Tests\Helpers\WpdbStubFactory::create(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Intentional test stub.

		$post               = new \stdClass();
		$post->ID           = 5;
		$post->post_author  = 1;
		$post->post_title   = 'Great Post';
		$post->post_content = 'The post body content here.';
		$post->post_excerpt = '';
		$post->post_type    = 'post';

		Functions\when( 'absint' )->alias( static fn( $v ) => (int) abs( $v ) );
		Functions\when( 'get_post' )->justReturn( $post );
		Functions\when( 'get_post_thumbnail_id' )->justReturn( 42 );
		Functions\when( 'get_post_type' )->justReturn( 'attachment' );
		Functions\when( 'is_protected_meta' )->justReturn( false );
		Functions\when( 'user_can' )->alias( fn( $u, $cap, $id = null ) => 42 === (int) $id ? $can_edit_image : true );
		Functions\when( 'get_current_user_id' )->justReturn( 1 );
		Functions\when( 'get_locale' )->justReturn( 'en_GB' );
		Functions\when( 'wp_strip_all_tags' )->alias( fn( $s ) => $s );
		Functions\when( '__' )->alias( fn( $s ) => $s );
		Functions\when( 'get_user_meta' )->justReturn( '' );
		Functions\when( 'sanitize_key' )->alias( fn( $v ) => $v );
		Functions\when( 'sanitize_text_field' )->alias( fn( $v ) => $v );
		Functions\when( 'sanitize_textarea_field' )->alias( fn( $v ) => $v );
		Functions\when( 'wp_json_encode' )->alias( fn( $v ) => json_encode( $v ) );
		Functions\when( 'is_wp_error' )->alias( fn( $v ) => $v instanceof \WP_Error );
		Functions\when( 'get_option' )->alias(
			static fn( $key, $default = false ) => match ( $key ) {
				'plume_default_provider' => 'claude',
				'plume_site_tier'        => 'pro_byok',
				default                  => $default,
			}
		);
		// No usable image file: the request stays text-only even when an image is asked for.
		Functions\when( 'wp_get_upload_dir' )->justReturn( [ 'basedir' => sys_get_temp_dir() ] );
		Functions\when( 'image_get_intermediate_size' )->justReturn( false );
		Functions\when( 'get_attached_file' )->justReturn( false );
		Functions\when( 'get_post_meta' )->justReturn( '' );
		Functions\when( 'update_post_meta' )->justReturn( true );
		Functions\when( 'wp_update_post' )->justReturn( 5 );
		Functions\when( 'wp_cache_delete' )->justReturn( true );
		Functions\when( 'wp_unslash' )->alias( fn( $v ) => $v );

		$bodies = [];
		Functions\when( 'wp_remote_post' )->alias(
			function ( $url, $args ) use ( &$bodies ) {
				$bodies[] = json_decode( $args['body'], true );
				return [
					'response' => [ 'code' => 200 ],
					'body'     => json_encode(
						[
							'content' => [
								[
									'type' => 'text',
									'text' => json_encode(
										[
											'meta_title'     => 'T',
											'og_description' => 'D',
											'excerpt'        => 'E',
											'alt_text'       => 'A guess',
										]
									),
								],
							],
							'usage'   => [ 'input_tokens' => 10, 'output_tokens' => 5 ],
						]
					),
				];
			}
		);
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( 200 );
		Functions\when( 'wp_remote_retrieve_body' )->alias( fn( $r ) => $r['body'] );
		putenv( 'CLAUDE_API_KEY=sk-ant-test' );
	}

	public function test_generate_seo_meta_tells_the_model_why_the_alt_text_was_not_saved(): void {
		$this->stub_successful_seo_with_image( $bodies, false );

		$result = $this->make_executor()->execute( 'generate_seo_meta', [ 'post_id' => 5 ], 1 );
		putenv( 'CLAUDE_API_KEY=' );

		$this->assertArrayNotHasKey( 'error', $result );
		$this->assertNotContains( 'alt_text', $result['applied'] );
		$this->assertSame( [ 'alt_text' => 'cannot_edit_image' ], (array) $result['skipped'] );
		$this->assertSame( 'post', $result['alt_text_source'] );
	}

	public function test_generate_seo_meta_stages_a_plan_instead_of_writing_when_the_site_asks_first(): void {
		$this->stub_successful_seo_with_image( $bodies, true );
		$post               = new \stdClass();
		$post->ID           = 5;
		$post->post_author  = 1;
		$post->post_type    = 'page';
		$post->post_title   = 'Great Post';
		$post->post_content = 'The post body content here.';
		$post->post_excerpt = '';
		Functions\when( 'get_post' )->justReturn( $post );
		Functions\when( 'get_post_meta' )->justReturn( [] );
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		Functions\when( 'get_option' )->alias(
			static fn( $key, $default = false ) => match ( $key ) {
				'plume_default_provider' => 'claude',
				'plume_site_tier'        => 'pro_byok',
				'plume_tool_permissions' => [ 'seo_meta' => 'ask' ],
				default                  => $default,
			}
		);
		Functions\when( 'wp_generate_uuid4' )->justReturn( 'abcd1234-0000-0000-0000-000000000000' );
		$stored = [];
		Functions\when( 'set_transient' )->alias(
			function ( $key, $value ) use ( &$stored ) {
				$stored[ $key ] = $value;
				return true;
			}
		);
		$writes = [];
		Functions\when( 'update_post_meta' )->alias(
			function ( $id, $key ) use ( &$writes ) {
				$writes[] = $key;
				return true;
			}
		);
		Functions\when( 'wp_update_post' )->alias(
			function () use ( &$writes ) {
				$writes[] = 'post';
				return 5;
			}
		);

		$result = $this->make_executor()->execute( 'generate_seo_meta', [ 'post_id' => 5 ], 1 );
		putenv( 'CLAUDE_API_KEY=' );

		$this->assertArrayNotHasKey( 'error', $result );
		$this->assertSame( 'pending_approval', $result['status'] );
		$this->assertSame( 'seo', $result['plan_type'] );
		$this->assertSame( 'abcd1234', $result['id'] );
		$this->assertSame( [ 'T', 'D', 'E', 'A guess' ], [ $result['meta_title'], $result['og_description'], $result['excerpt'], $result['alt_text'] ] );
		$this->assertArrayNotHasKey( 'applied', $result, 'Nothing was applied, so the chat must not record a change.' );
		$this->assertSame( [], $writes, 'Nothing is written before a person approves.' );
		$kept = $stored[ ToolExecutor::plan_transient_key( 1, 'abcd1234' ) ];
		$this->assertNotEmpty( $kept['seen_state'] );
		$this->assertArrayNotHasKey( 'seen_state', $result, 'The result goes back to the model.' );
		unset( $kept['seen_state'] );
		$this->assertSame( $result, $kept );
	}

	public function test_generate_seo_meta_does_not_count_tokens_as_credits(): void {
		$this->stub_successful_seo_with_image( $bodies, true );
		global $wpdb;
		$wpdb = new class() extends \stdClass { // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Intentional test stub.
			public string $usermeta      = 'wp_usermeta';
			public string $prefix        = 'wp_';
			public int $rows_affected    = 1;
			public array $queries        = [];
			public function prepare( string $sql, ...$args ): string { return $sql; }
			public function query( string $sql ): int { $this->queries[] = $sql; return 1; }
			public function get_var( string $sql ): ?string { return null; }
			public function insert(): int { return 1; }
			public function get_charset_collate(): string { return ''; }
		};
		Functions\expect( 'add_user_meta' )->never();

		$result = $this->make_executor()->execute( 'generate_seo_meta', [ 'post_id' => 5 ], 1 );
		putenv( 'CLAUDE_API_KEY=' );

		$this->assertArrayNotHasKey( 'error', $result );
		$this->assertSame( 15, $result['tokens_used'] );
		// Credits are counted by ProxyClient from the Worker's credits_charged, never from tokens.
		$this->assertSame( [], array_filter( $wpdb->queries, fn( $q ) => str_contains( $q, 'usermeta' ) ) );
	}

	public function test_generate_seo_meta_sends_no_image_unless_describe_image_is_set(): void {
		$this->stub_successful_seo_with_image( $bodies, true );
		$asked = [];
		Functions\when( 'image_get_intermediate_size' )->alias(
			function ( $id, $size ) use ( &$asked ) {
				$asked[] = $size;
				return false;
			}
		);

		$this->make_executor()->execute( 'generate_seo_meta', [ 'post_id' => 5 ], 1 );
		$without = $asked;
		$asked   = [];
		$this->make_executor()->execute( 'generate_seo_meta', [ 'post_id' => 5, 'describe_image' => true ], 1 );
		putenv( 'CLAUDE_API_KEY=' );

		$this->assertSame( [], $without, 'Without describe_image the image is not even read.' );
		$this->assertNotSame( [], $asked, 'With describe_image the featured image is read.' );
	}

	// -------------------------------------------------------------------------
	// plan_update
	// -------------------------------------------------------------------------

	public function test_plan_update_returns_error_when_changes_missing(): void {
		Functions\when( 'user_can' )->justReturn( true );
		Functions\when( 'absint' )->alias( static fn( $v ) => (int) abs( $v ) );
		Functions\when( 'sanitize_textarea_field' )->alias( static fn( $v ) => $v );

		$executor = $this->make_executor();
		$result   = $executor->execute( 'plan_update', [ 'post_id' => 5 ], 1 );

		$this->assertArrayHasKey( 'error', $result );
		$this->assertStringContainsString( 'changes', strtolower( $result['error'] ) );
	}

	/**
	 * Stub what a post update plan reads from WordPress, and record every transient written.
	 *
	 * @param array<string,mixed> $stored Receives each transient written, by key.
	 */
	private function stub_update_plan( array &$stored ): void {
		Functions\when( 'user_can' )->justReturn( true );
		Functions\when( 'absint' )->alias( static fn( $v ) => (int) abs( $v ) );
		Functions\when( 'sanitize_textarea_field' )->alias( static fn( $v ) => (string) $v );
		Functions\when( 'sanitize_text_field' )->alias( static fn( $v ) => (string) $v );
		Functions\when( 'wp_kses_post' )->alias( static fn( $v ) => (string) $v );
		Functions\when( 'wp_generate_uuid4' )->justReturn( 'abcd1234-5678-90ab-cdef-000000000000' );
		Functions\when( 'get_post' )->alias(
			static fn( int $id ): object => (object) [
				'ID'           => $id,
				'post_type'    => 'post',
				'post_status'  => 'draft',
				'post_title'   => 'Title',
				'post_content' => 'Body',
			]
		);
		Functions\when( 'set_transient' )->alias(
			static function ( string $key, $value ) use ( &$stored ): bool {
				$stored[ $key ] = $value;
				return true;
			}
		);
	}

	/**
	 * The base_version of the post stub_update_plan() returns.
	 *
	 * @return string
	 */
	private static function base_version(): string {
		return substr( md5( "Title\0Body" ), 0, ToolExecutor::READ_VERSION_LENGTH );
	}

	public function test_plan_update_without_the_version_it_read_is_refused(): void {
		$stored = [];
		$this->stub_update_plan( $stored );
		Functions\when( '__' )->returnArg();

		foreach ( [ [], [ 'base_version' => '' ], [ 'base_version' => 'made-up1' ] ] as $version ) {
			$result = $this->make_executor()->execute( 'plan_update', [ 'post_id' => 5, 'changes' => 'x', 'content' => 'New body' ] + $version, 1 );

			$this->assertStringContainsString( 'for_edit true', $result['error'] ?? '' );
		}
		$this->assertSame( [], $stored, 'Nothing is staged on a version the model has not seen.' );
	}

	public function test_plan_update_returns_error_when_content_missing(): void {
		$stored = [];
		$this->stub_update_plan( $stored );

		$result = $this->make_executor()->execute( 'plan_update', [ 'post_id' => 5, 'changes' => 'Made the intro punchier', 'base_version' => self::base_version() ], 1 );

		$this->assertArrayHasKey( 'error', $result );
		$this->assertStringContainsString( 'content', strtolower( $result['error'] ) );
		$this->assertSame( [], $stored, 'Nothing is staged without a body.' );
	}

	public function test_plan_update_stages_the_whole_plan_in_one_call(): void {
		$stored = [];
		$this->stub_update_plan( $stored );

		$result = $this->make_executor()->execute(
			'plan_update',
			[
				'post_id'   => 5,
				'changes'   => 'Made the intro punchier',
				'new_title'    => 'Improved Title',
				'base_version' => self::base_version(),
				'content'      => 'Full updated post body',
			],
			1
		);

		$this->assertSame( 'pending_approval', $result['status'] );
		$this->assertSame( 'abcd1234', $result['id'] );
		$this->assertSame( 'update', $result['plan_type'] );
		$this->assertSame( 5, $result['post_id'] );
		$this->assertSame( 'Full updated post body', $result['new_content'] );
		$this->assertSame( 'Made the intro punchier', $result['changes'] );
		$this->assertSame( 'Improved Title', $result['new_title'] );
		// The version of the post the plan was built on, checked again on approval.
		$this->assertSame( md5( "Title\0Body" ), $result['base_hash'] );
		$this->assertSame( [ ToolExecutor::plan_transient_key( 1, 'abcd1234' ) ], array_keys( $stored ), 'One plan transient, and no draft.' );
	}

	public function test_the_title_the_post_already_has_is_not_a_new_title(): void {
		$stored = [];
		$this->stub_update_plan( $stored );

		$result = $this->make_executor()->execute(
			'plan_update',
			[
				'post_id'      => 5,
				'changes'      => 'Made the intro punchier',
				'new_title'    => 'Title',
				'base_version' => self::base_version(),
				'content'      => 'Full updated post body',
			],
			1
		);

		$this->assertSame( 'pending_approval', $result['status'] );
		$this->assertArrayNotHasKey( 'new_title', $result );
	}

	public function test_a_title_the_clean_up_changes_still_counts_as_the_same_title(): void {
		$stored = [];
		$this->stub_update_plan( $stored );
		// WordPress collapses double spaces, on the given title and so on the stored one too.
		Functions\when( 'sanitize_text_field' )->alias( static fn( $v ) => (string) preg_replace( '/ {2,}/', ' ', (string) $v ) );
		Functions\when( 'get_post' )->justReturn(
			(object) [
				'ID'           => 5,
				'post_type'    => 'post',
				'post_status'  => 'draft',
				'post_title'   => 'My  title',
				'post_content' => 'Body',
			]
		);

		$result = $this->make_executor()->execute(
			'plan_update',
			[
				'post_id'      => 5,
				'changes'      => 'Made the intro punchier',
				'new_title'    => 'My  title',
				'base_version' => substr( md5( "My  title\0Body" ), 0, ToolExecutor::READ_VERSION_LENGTH ),
				'content'      => 'Full updated post body',
			],
			1
		);

		$this->assertSame( 'pending_approval', $result['status'] );
		$this->assertArrayNotHasKey( 'new_title', $result );
	}

	/**
	 * Run plan_update and return the plan it stored.
	 *
	 * @param mixed $meta_fields The `meta_fields` argument.
	 * @return array<string,mixed> The stored plan.
	 */
	private function stored_plan_update_for( mixed $meta_fields ): array {
		$stored = [];
		$this->stub_update_plan( $stored );

		$args = [ 'post_id' => 5, 'changes' => 'Updated', 'base_version' => self::base_version(), 'content' => 'New body' ];
		if ( null !== $meta_fields ) {
			$args['meta_fields'] = $meta_fields;
		}
		$this->make_executor()->execute( 'plan_update', $args, 1 );

		return (array) end( $stored );
	}

	public function test_plan_update_stores_meta_sent_as_key_and_value_pairs_as_a_map(): void {
		$plan = $this->stored_plan_update_for( [ [ 'key' => '_price', 'value' => '9.99' ], [ 'key' => 'sku', 'value' => 'ABC' ] ] );

		$this->assertSame( [ '_price' => '9.99', 'sku' => 'ABC' ], $plan['meta_fields'] );
	}

	// -------------------------------------------------------------------------
	// submit_post_content: stands alone, for background runs and other software
	// -------------------------------------------------------------------------

	public function test_submit_post_content_returns_error_when_content_missing(): void {
		$stored = [];
		$this->stub_update_plan( $stored );

		$result = $this->make_executor()->execute( 'submit_post_content', [ 'post_id' => 5 ], 1 );

		$this->assertArrayHasKey( 'error', $result );
		$this->assertStringContainsString( 'content', strtolower( $result['error'] ) );
	}

	public function test_submit_post_content_stages_an_update_plan_without_a_prior_plan_update(): void {
		$stored = [];
		$this->stub_update_plan( $stored );
		Functions\when( '__' )->returnArg();

		$result = $this->make_executor()->execute( 'submit_post_content', [ 'post_id' => 5, 'content' => 'Full updated post body' ], 1 );

		$this->assertSame( 'pending_approval', $result['status'] );
		$this->assertSame( 'update', $result['plan_type'] );
		$this->assertSame( 'Full updated post body', $result['new_content'] );
		$this->assertSame( 'Updated the post content.', $result['changes'], 'A summary is optional here and gets a plain default.' );
	}

	public function test_submit_post_content_needs_no_version_and_leaves_keep_lines_alone(): void {
		$stored = [];
		$this->stub_update_plan( $stored );
		Functions\when( '__' )->returnArg();

		$result = $this->make_executor()->execute( 'submit_post_content', [ 'post_id' => 5, 'content' => "[[keep 1]]\nMore." ], 1 );

		$this->assertSame( "[[keep 1]]\nMore.", $result['new_content'] );
	}

	public function test_plan_post_ignores_analysis_field_in_stored_plan(): void {
		Functions\when( 'user_can' )->justReturn( true );
		Functions\when( 'sanitize_text_field' )->alias( static fn( $v ) => $v );
		Functions\when( 'sanitize_key' )->alias( static fn( $v ) => $v );
		Functions\when( 'sanitize_textarea_field' )->alias( static fn( $v ) => $v );
		Functions\when( 'wp_kses_post' )->alias( static fn( $v ) => $v );
		Functions\when( 'wp_generate_uuid4' )->justReturn( 'abcd1234-5678-90ab-cdef-000000000000' );
		Functions\when( 'set_transient' )->justReturn( true );

		$executor = $this->make_executor();
		$result   = $executor->execute(
			'plan_post',
			[
				'title'    => 'Widgets',
				'analysis' => 'The user asked for a launch post; drafting an announcement.',
				'content'  => 'Full body.',
			],
			1
		);

		$this->assertArrayNotHasKey( 'analysis', $result );
		$this->assertSame( 'pending_approval', $result['status'] );
	}

	// -------------------------------------------------------------------------
	// Capability-aware planning
	// -------------------------------------------------------------------------

	/**
	 * Stub user_can() so only the listed capabilities are granted.
	 *
	 * @param string[] $capabilities Capabilities the test user holds.
	 */
	private function grant_capabilities( array $capabilities ): void {
		Functions\when( 'user_can' )->alias(
			static fn( int $user_id, string $capability ): bool => in_array( $capability, $capabilities, true )
		);
	}

	public function test_plan_post_downgrades_publish_to_pending_without_publish_capability(): void {
		// A Contributor: edit_posts but no publish_posts. Proposing 'publish' would only
		// be refused on confirmation, so the plan is staged as 'pending' instead.
		$this->grant_capabilities( [ 'edit_posts' ] );
		Functions\when( 'sanitize_text_field' )->alias( static fn( $v ) => $v );
		Functions\when( 'sanitize_key' )->alias( static fn( $v ) => $v );
		Functions\when( 'sanitize_textarea_field' )->alias( static fn( $v ) => $v );
		Functions\when( 'wp_kses_post' )->alias( static fn( $v ) => $v );
		Functions\when( 'wp_generate_uuid4' )->justReturn( 'abcd1234-5678-90ab-cdef-000000000000' );

		$stored = null;
		Functions\when( 'set_transient' )->alias(
			static function ( string $key, $value ) use ( &$stored ): bool {
				$stored = $value;
				return true;
			}
		);

		$this->make_executor()->execute(
			'plan_post',
			[ 'title' => 'Widgets', 'content' => 'Full body.', 'status' => 'publish' ],
			1
		);

		$this->assertSame( 'pending', $stored['post_status'] );
	}

	public function test_plan_post_keeps_publish_with_publish_capability(): void {
		$this->grant_capabilities( [ 'edit_posts', 'publish_posts' ] );
		Functions\when( 'sanitize_text_field' )->alias( static fn( $v ) => $v );
		Functions\when( 'sanitize_key' )->alias( static fn( $v ) => $v );
		Functions\when( 'sanitize_textarea_field' )->alias( static fn( $v ) => $v );
		Functions\when( 'wp_kses_post' )->alias( static fn( $v ) => $v );
		Functions\when( 'wp_generate_uuid4' )->justReturn( 'abcd1234-5678-90ab-cdef-000000000000' );

		$stored = null;
		Functions\when( 'set_transient' )->alias(
			static function ( string $key, $value ) use ( &$stored ): bool {
				$stored = $value;
				return true;
			}
		);

		$this->make_executor()->execute(
			'plan_post',
			[ 'title' => 'Widgets', 'content' => 'Full body.', 'status' => 'publish' ],
			1
		);

		$this->assertSame( 'publish', $stored['post_status'] );
	}

	public function test_plan_post_never_makes_a_page(): void {
		$this->stub_plan_helpers();
		Functions\when( 'apply_filters' )->alias( static fn( string $hook, $value ) => $value );
		Functions\when( 'use_block_editor_for_post_type' )->justReturn( false );
		Functions\expect( 'set_transient' )->never();

		$result = $this->make_executor()->execute(
			'plan_post',
			[ 'title' => 'About', 'content' => 'Full body.', 'post_type' => 'page' ],
			1
		);

		$this->assertTrue( $result['use_page_tool'] );
		$this->assertStringContainsString( 'block editor', $result['error'] );
		$this->assertNull( $this->make_executor()->stage_prose_post( 'About', 'Full body.', 'page', 1 ) );
	}

	// -------------------------------------------------------------------------
	// Staging a post that arrived as prose (the chat terminal state guard)
	// -------------------------------------------------------------------------

	/** Stub the WordPress helpers every plan path calls. */
	private function stub_plan_helpers( array $capabilities = [ 'edit_posts', 'edit_pages' ] ): void {
		$this->grant_capabilities( $capabilities );
		Functions\when( 'sanitize_text_field' )->alias( static fn( $v ) => $v );
		Functions\when( 'sanitize_key' )->alias( static fn( $v ) => $v );
		Functions\when( 'sanitize_textarea_field' )->alias( static fn( $v ) => $v );
		Functions\when( 'wp_kses_post' )->alias( static fn( $v ) => $v );
		Functions\when( 'wp_generate_uuid4' )->justReturn( 'abcd1234-5678-90ab-cdef-000000000000' );
	}

	public function test_stage_prose_post_stores_a_pending_draft_plan(): void {
		$this->stub_plan_helpers();
		$stored = [];
		Functions\when( 'set_transient' )->alias(
			static function ( string $key, $value ) use ( &$stored ) {
				$stored[ $key ] = $value;
				return true;
			}
		);

		$plan = $this->make_executor()->stage_prose_post( 'Why speed matters', "Body.\n\nMore.", 'post', 7 );

		$this->assertIsArray( $plan );
		$this->assertSame( 'pending_approval', $plan['status'] );
		$this->assertSame( 'create', $plan['plan_type'] );
		$this->assertSame( 'draft', $plan['post_status'] );
		$this->assertSame( 'abcd1234', $plan['id'] );
		$this->assertCount( 1, $stored );
		$this->assertArrayHasKey( 'plume_plan_7_abcd1234', $stored );
	}

	public function test_stage_prose_post_never_auto_applies_even_when_the_permission_list_allows(): void {
		$this->stub_plan_helpers();
		Functions\when( 'set_transient' )->justReturn( true );
		$options = [];
		Functions\when( 'get_option' )->alias(
			static function ( $key, $default = false ) use ( &$options ) {
				$options[] = $key;
				return ToolPermissions::OPTION === $key ? [ 'create_post' => 'allow' ] : $default;
			}
		);
		// PlanApplier is final, so it is built for real around a writer that must never be reached.
		$writer = $this->createMock( PostWriter::class );
		$writer->expects( $this->never() )->method( 'create' );
		$applier = new PlanApplier( $writer );

		$plan = $this->make_executor( [ 'post', 'page' ], null, true, $applier )->stage_prose_post( 'Title', 'Body text.', 'post', 1 );

		$this->assertSame( 'pending_approval', $plan['status'] );
		$this->assertNotContains( ToolPermissions::OPTION, $options, 'The permission list is never consulted.' );
	}

	/** @return array<string, array{0: string, 1: string[], 2: bool}> */
	public static function create_capability_provider(): array {
		return [
			'post with edit_posts only'  => [ 'post', [ 'edit_posts' ], true ],
			'post with edit_pages only'  => [ 'post', [ 'edit_pages' ], false ],
		];
	}

	/**
	 * @dataProvider create_capability_provider
	 * @param string[] $capabilities Capabilities the user holds.
	 */
	public function test_stage_prose_post_checks_the_create_capability_for_each_post_type( string $post_type, array $capabilities, bool $staged ): void {
		$this->stub_plan_helpers( $capabilities );
		Functions\when( 'set_transient' )->justReturn( true );

		$plan = $this->make_executor()->stage_prose_post( 'Title', 'Body text.', $post_type, 1 );

		$staged ? $this->assertIsArray( $plan ) : $this->assertNull( $plan );
	}

	public function test_stage_prose_post_refuses_a_user_who_cannot_create(): void {
		$this->stub_plan_helpers( [] );
		Functions\expect( 'set_transient' )->never();

		$this->assertNull( $this->make_executor()->stage_prose_post( 'Title', 'Body text.', 'post', 1 ) );
	}

	public function test_stage_prose_post_refuses_a_post_type_not_in_the_allow_list(): void {
		$this->stub_plan_helpers();
		Functions\expect( 'set_transient' )->never();

		$this->assertNull( $this->make_executor( [ 'post' ] )->stage_prose_post( 'Title', 'Body text.', 'page', 1 ) );
	}

	public function test_stage_prose_post_returns_null_when_plan_post_is_unavailable(): void {
		$this->stub_plan_helpers();
		Functions\expect( 'set_transient' )->never();

		$this->assertNull( $this->make_executor( [ 'post', 'page' ], null, false )->stage_prose_post( 'Title', 'Body text.', 'post', 1 ) );
	}

	public function test_stage_prose_post_returns_null_for_empty_content_or_title(): void {
		$this->stub_plan_helpers();
		Functions\expect( 'set_transient' )->never();
		$executor = $this->make_executor();

		$this->assertNull( $executor->stage_prose_post( '', 'Body text.', 'post', 1 ) );
		$this->assertNull( $executor->stage_prose_post( 'Title', '', 'post', 1 ) );
	}

	public function test_store_plan_still_auto_applies_when_the_permission_list_allows(): void {
		$this->stub_plan_helpers();
		Functions\when( 'set_transient' )->justReturn( true );
		Functions\when( 'delete_transient' )->justReturn( true );
		Functions\when( 'get_option' )->alias(
			static fn( $key, $default = false ) => ToolPermissions::OPTION === $key ? [ 'create_post' => 'allow' ] : $default
		);
		$writer = $this->createMock( PostWriter::class );
		$writer->expects( $this->once() )->method( 'create' )->willReturn( [ 'post_id' => 55 ] );
		$applier = new PlanApplier( $writer );

		$result = $this->make_executor( [ 'post', 'page' ], null, true, $applier )->execute(
			'plan_post',
			[ 'title' => 'Widgets', 'content' => 'Full body.' ],
			1
		);

		$this->assertSame( 'applied', $result['status'] );
		$this->assertSame( 55, $result['post_id'] );
	}

	/**
	 * Let the assistant create posts itself, with a writer that reports the given fields as left out.
	 *
	 * @param array<string, string> $skipped Meta key => reason.
	 */
	private function apply_directly_with_skipped_fields( array $skipped ): array {
		$this->stub_plan_helpers();
		Functions\when( '__' )->returnArg();
		Functions\when( 'set_transient' )->justReturn( true );
		Functions\when( 'delete_transient' )->justReturn( true );
		Functions\when( 'get_option' )->alias(
			static fn( $key, $default = false ) => ToolPermissions::OPTION === $key ? [ 'create_post' => 'allow' ] : $default
		);
		$writer = $this->createMock( PostWriter::class );
		$writer->method( 'create' )->willReturn(
			[
				'post_id'        => 55,
				'skipped_fields' => $skipped,
			]
		);

		return $this->make_executor( [ 'post', 'page' ], null, true, new PlanApplier( $writer ) )->execute(
			'plan_post',
			[ 'title' => 'Widgets', 'content' => 'Full body.' ],
			1
		);
	}

	public function test_a_change_applied_without_asking_names_the_fields_that_were_not_saved(): void {
		$result = $this->apply_directly_with_skipped_fields( [ '_sku' => 'site' ] );

		$this->assertSame( 'applied', $result['status'] );
		$this->assertSame( 'Not saved, because this site does not allow it: SKU.', $result['not_saved'] );
	}

	public function test_a_change_applied_without_asking_has_no_note_when_every_field_was_saved(): void {
		$this->assertArrayNotHasKey( 'not_saved', $this->apply_directly_with_skipped_fields( [] ) );
	}

	public function test_generate_seo_meta_applies_the_other_fields_when_one_is_refused(): void {
		$this->stub_successful_seo_with_image( $bodies, true );
		Functions\when( 'user_can' )->alias(
			static fn( $user_id, $capability, $id = null, $key = null ) => 'rank_math_title' !== $key
		);
		// The alt text is read back after saving, so let it read what was written.
		Functions\when( 'get_post_meta' )->alias( static fn( $id, $key = '' ) => '_plume_page_from_site' === $key ? '' : 'A guess' );

		$result = $this->make_executor()->execute( 'generate_seo_meta', [ 'post_id' => 5 ], 1 );
		putenv( 'CLAUDE_API_KEY=' );

		$this->assertSame( [ 'meta_title' => 'cannot_edit_field' ], (array) $result['skipped'] );
		$this->assertSame( [ 'excerpt', 'og_description', 'alt_text' ], $result['applied'] );
	}

	/** A page made from a website holds that website's words, so a change to it waits for the person. */
	public function test_seo_details_for_a_page_from_a_website_wait_for_the_person(): void {
		$this->stub_successful_seo_with_image( $bodies, true );
		Functions\when( 'get_post_meta' )->alias( static fn( $id, $key = '' ) => '_plume_page_from_site' === $key ? 'hilltop.example.com' : 'A guess' );
		Functions\when( 'set_transient' )->justReturn( true );
		Functions\when( 'wp_generate_uuid4' )->justReturn( 'plan-1' );

		$result = $this->make_executor()->execute( 'generate_seo_meta', [ 'post_id' => 5 ], 1 );
		putenv( 'CLAUDE_API_KEY=' );

		$this->assertSame( 'pending_approval', $result['status'] );
	}

	public function test_plan_post_errors_and_plan_data_are_unchanged_by_the_shared_helper(): void {
		$this->stub_plan_helpers( [ 'edit_posts' ] );
		Functions\when( 'set_transient' )->justReturn( true );
		$executor = $this->make_executor( [ 'post' ] );

		$this->assertSame( [ 'error' => 'A post title is required.' ], $executor->execute( 'plan_post', [ 'content' => 'x' ], 1 ) );
		$this->assertSame( [ 'error' => 'Post type not permitted. It can be allowed in Plume Settings, under What Plume can work on.' ], $executor->execute( 'plan_post', [ 'title' => 'T', 'content' => 'x', 'post_type' => 'page' ], 1 ) );
		$this->assertSame( [ 'error' => 'The full post content (content) is required.' ], $executor->execute( 'plan_post', [ 'title' => 'T', 'content' => '' ], 1 ) );

		$result = $executor->execute( 'plan_post', [ 'title' => 'T', 'content' => 'Body', 'outline' => 'Out' ], 1 );
		$this->assertSame(
			[ 'plan_type', 'title', 'outline', 'content', 'post_type', 'post_status', 'id', 'status', 'can_always_allow' ],
			array_keys( $result )
		);
	}

	// -------------------------------------------------------------------------
	// Allowed post types
	// -------------------------------------------------------------------------

	public function test_an_update_of_a_post_type_that_is_not_allowed_stages_nothing(): void {
		$stored = [];
		$this->stub_update_plan( $stored );
		$executor = $this->make_executor( [ 'page' ] );

		foreach ( [ 'plan_update', 'submit_post_content' ] as $tool ) {
			$result = $executor->execute( $tool, [ 'post_id' => 5, 'changes' => 'x', 'content' => 'New body' ], 1 );

			$this->assertSame( [ 'error' => 'Post type not permitted. It can be allowed in Plume Settings, under What Plume can work on.' ], $result, $tool );
		}
		$this->assertSame( [], $stored );
	}

	public function test_seo_details_of_a_post_type_that_is_not_allowed_are_not_generated(): void {
		$this->stub_successful_seo_with_image( $bodies, true );

		$result = $this->make_executor( [ 'page' ] )->execute( 'generate_seo_meta', [ 'post_id' => 5 ], 1 );
		putenv( 'CLAUDE_API_KEY=' );

		$this->assertSame( [ 'error' => 'Post type not permitted. It can be allowed in Plume Settings, under What Plume can work on.' ], $result );
		$this->assertSame( [], $bodies, 'No paid AI request is made.' );
	}
}
