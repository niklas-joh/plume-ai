<?php
declare( strict_types=1 );

namespace Plume\Tests\Unit\Tools;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Plume\Tools\PostWriter;
use Plume\Tools\ToolRegistry;
use PHPUnit\Framework\TestCase;

if ( ! defined( 'HOUR_IN_SECONDS' ) ) {
	define( 'HOUR_IN_SECONDS', 3600 );
}

class PostWriterTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( 'get_option' )->alias( fn( $key, $default = false ) => $default );
		Functions\when( 'get_post_type_object' )->alias(
			static fn( string $post_type ): ?object => self::post_type_object( $post_type )
		);
		Functions\when( 'get_post' )->alias(
			static fn( int $id ): object => (object) [ 'ID' => $id, 'post_type' => 'post', 'post_content' => '' ]
		);
		Functions\when( 'get_post_type' )->justReturn( 'post' );
		Functions\when( 'get_post_field' )->justReturn( '' );
		// No revisions here: finding a change again is covered with real ones in tests/Integration.
		Functions\when( 'wp_get_post_revisions' )->justReturn( [] );
		// Mirrors core: keys prefixed with an underscore are protected. The second
		// argument is a meta *object* type ('post', 'term', ...), never a post-type
		// slug — asserted here so a regression on that argument fails loudly.
		Functions\when( 'is_protected_meta' )->alias(
			static function ( string $key, string $meta_type = '' ): bool {
				self::assertSame( 'post', $meta_type, 'is_protected_meta() must receive a meta object type.' );
				return str_starts_with( $key, '_' );
			}
		);
	}

	/**
	 * Stand-in for get_post_type_object(), carrying only the caps the writer reads.
	 */
	private static function post_type_object( string $post_type ): ?object {
		$caps = [
			'post' => [ 'create_posts' => 'edit_posts', 'publish_posts' => 'publish_posts' ],
			'page' => [ 'create_posts' => 'edit_pages', 'publish_posts' => 'publish_pages' ],
		];

		return isset( $caps[ $post_type ] ) ? (object) [ 'cap' => (object) $caps[ $post_type ] ] : null;
	}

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

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	private function make_writer( array $allowed_post_types = [ 'post', 'page' ] ): PostWriter {
		$registry = $this->createMock( ToolRegistry::class );
		$registry->method( 'allowed_post_types' )->willReturn( $allowed_post_types );
		return new PostWriter( $registry );
	}

	// -------------------------------------------------------------------------
	// Text that turns into nothing
	// -------------------------------------------------------------------------

	/**
	 * Stubs for a write whose text converts to nothing: a lone comment stands for any
	 * reason the conversion could lose everything, such as a faulty library on the server.
	 */
	private function stub_text_that_converts_to_nothing(): void {
		$this->grant_capabilities( [ 'edit_posts', 'edit_post' ] );
		Functions\when( 'has_blocks' )->justReturn( false );
		Functions\when( 'apply_filters' )->alias( static fn( $hook, $value ) => $value );
		Functions\when( 'wp_kses_post' )->returnArg();
		Functions\when( 'sanitize_key' )->returnArg();
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( '__' )->returnArg();
		Functions\expect( 'wp_insert_post' )->never();
		Functions\expect( 'wp_update_post' )->never();
		Functions\expect( 'wp_save_post_revision' )->never();
		Functions\expect( 'update_post_meta' )->never();
	}

	public function test_create_saves_nothing_when_the_text_would_be_lost(): void {
		$this->stub_text_that_converts_to_nothing();

		$result = $this->make_writer()->create( [ 'title' => 'Contact Us', 'content' => '<!-- note -->' ], 5 );

		$this->assertStringContainsString( 'Nothing was saved', $result['error'] );
	}

	public function test_update_keeps_the_post_as_it_was_when_the_new_text_would_be_lost(): void {
		$this->stub_text_that_converts_to_nothing();

		$result = $this->make_writer()->update( [ 'post_id' => 7, 'title' => 'New title', 'content' => '<!-- note -->' ], 5 );

		$this->assertStringContainsString( 'Nothing was saved', $result['error'] );
	}

	// -------------------------------------------------------------------------
	// create()
	// -------------------------------------------------------------------------

	public function test_create_sanitises_the_content_once_and_sends_exactly_these_fields(): void {
		$this->grant_capabilities( [ 'edit_posts' ] );
		$kses_calls = 0;
		Functions\when( 'wp_kses_post' )->alias(
			static function ( $html ) use ( &$kses_calls ) {
				++$kses_calls;
				return $html;
			}
		);
		Functions\when( 'has_blocks' )->justReturn( true );
		Functions\when( 'apply_filters' )->alias( static fn( $hook, $value ) => $value );
		Functions\when( 'sanitize_key' )->returnArg();
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'get_edit_post_link' )->justReturn( 'https://example.test/edit' );
		Functions\when( 'is_wp_error' )->justReturn( false );
		$sent = [];
		Functions\when( 'wp_insert_post' )->alias(
			static function ( array $data, bool $wp_error = false ) use ( &$sent ) {
				$sent = $data;
				\PHPUnit\Framework\Assert::assertTrue( $wp_error, 'wp_insert_post() must be called with $wp_error = true.' );
				return 123;
			}
		);

		$result = $this->make_writer()->create( [ 'title' => 'T', 'content' => "<!-- wp:paragraph -->\n<p>Body.</p>\n<!-- /wp:paragraph -->" ], 5 );

		$this->assertSame( 123, $result['post_id'] );
		ksort( $sent );
		$this->assertSame( [ 'post_author', 'post_content', 'post_status', 'post_title', 'post_type' ], array_keys( $sent ), 'A draft sends no date.' );
		$this->assertSame( 5, $sent['post_author'] );
		$this->assertSame( 'draft', $sent['post_status'] );
		$this->assertSame( 'post', $sent['post_type'] );
		$this->assertSame( 1, $kses_calls, 'The content is sanitised exactly once.' );
	}

	public function test_create_returns_error_when_write_tools_disabled(): void {
		Functions\when( 'get_option' )->alias( static fn( $key, $default = null ) =>
			'plume_enable_write_tools' === $key ? false : $default
		);

		$result = $this->make_writer()->create( [ 'title' => 'Test' ], 1 );

		$this->assertArrayHasKey( 'error', $result );
		$this->assertStringContainsString( 'disabled', strtolower( $result['error'] ) );
	}

	public function test_create_returns_error_when_post_type_not_allowed(): void {
		Functions\when( 'get_option' )->alias( static fn( $key, $default = false ) =>
			'plume_enable_write_tools' === $key ? true : $default
		);
		Functions\when( 'user_can' )->justReturn( true );
		Functions\when( 'sanitize_key' )->alias( static fn( $v ) => $v );

		$result = $this->make_writer()->create( [ 'title' => 'Test', 'post_type' => 'product' ], 1 );

		$this->assertArrayHasKey( 'error', $result );
		$this->assertStringContainsString( 'not permitted', $result['error'] );
	}

	public function test_create_returns_error_when_insufficient_permissions(): void {
		Functions\when( 'get_option' )->alias( static fn( $key, $default = false ) =>
			'plume_enable_write_tools' === $key ? true : $default
		);
		Functions\when( 'user_can' )->justReturn( false );
		Functions\when( 'sanitize_key' )->alias( static fn( $v ) => $v );

		$result = $this->make_writer()->create( [ 'title' => 'Test' ], 99 );

		$this->assertArrayHasKey( 'error', $result );
		$this->assertStringContainsString( 'permissions', strtolower( $result['error'] ) );
	}

	public function test_create_returns_error_when_title_empty(): void {
		Functions\when( 'get_option' )->alias( static fn( $key, $default = false ) =>
			'plume_enable_write_tools' === $key ? true : $default
		);
		Functions\when( 'user_can' )->justReturn( true );
		Functions\when( 'sanitize_key' )->alias( static fn( $v ) => $v );
		Functions\when( 'sanitize_text_field' )->justReturn( '' );

		$result = $this->make_writer()->create( [ 'title' => '' ], 1 );

		$this->assertArrayHasKey( 'error', $result );
		$this->assertStringContainsString( 'title', strtolower( $result['error'] ) );
	}

	public function test_create_inserts_post_and_returns_data(): void {
		Functions\when( 'get_option' )->alias( static fn( $key, $default = false ) =>
			'plume_enable_write_tools' === $key ? true : $default
		);
		Functions\when( 'user_can' )->justReturn( true );
		Functions\when( 'sanitize_key' )->alias( static fn( $v ) => $v );
		Functions\when( 'sanitize_text_field' )->alias( static fn( $v ) => $v );
		Functions\when( 'wp_kses_post' )->alias( static fn( $v ) => $v );
		Functions\when( 'wp_insert_post' )->justReturn( 42 );
		Functions\when( 'is_wp_error' )->justReturn( false );
		Functions\when( 'get_edit_post_link' )->justReturn( 'http://example.com/edit/42' );

		$result = $this->make_writer()->create( [ 'title' => 'My Post', 'post_type' => 'post' ], 1 );

		$this->assertSame( 42, $result['post_id'] );
		$this->assertSame( 'My Post', $result['title'] );
		$this->assertSame( 'draft', $result['status'] );
	}

	public function test_create_applies_meta_fields(): void {
		Functions\when( 'get_option' )->alias( static fn( $key, $default = false ) =>
			'plume_enable_write_tools' === $key ? true : $default
		);
		Functions\when( 'user_can' )->justReturn( true );
		Functions\when( 'sanitize_key' )->alias( static fn( $v ) => $v );
		Functions\when( 'sanitize_text_field' )->alias( static fn( $v ) => $v );
		Functions\when( 'wp_kses_post' )->alias( static fn( $v ) => $v );
		Functions\when( 'wp_insert_post' )->justReturn( 42 );
		Functions\when( 'is_wp_error' )->justReturn( false );
		Functions\when( 'get_edit_post_link' )->justReturn( 'http://example.com/edit/42' );

		$updated_meta = [];
		Functions\when( 'update_post_meta' )->alias(
			static function ( int $post_id, string $key, string $value ) use ( &$updated_meta ): void {
				$updated_meta[ $key ] = $value;
			}
		);

		$result = $this->make_writer()->create(
			[ 'title' => 'Product', 'post_type' => 'post', 'meta_fields' => [ 'subtitle' => 'A subtitle' ] ],
			1
		);

		$this->assertSame( 42, $result['post_id'] );
		$this->assertSame( 'A subtitle', $updated_meta['subtitle'] );
	}

	public function test_create_skips_protected_meta_by_default(): void {
		Functions\when( 'get_option' )->alias( static fn( $key, $default = false ) =>
			'plume_enable_write_tools' === $key ? true : $default
		);
		Functions\when( 'user_can' )->justReturn( true );
		Functions\when( 'sanitize_key' )->alias( static fn( $v ) => $v );
		Functions\when( 'sanitize_text_field' )->alias( static fn( $v ) => $v );
		Functions\when( 'wp_kses_post' )->alias( static fn( $v ) => $v );
		Functions\when( 'wp_insert_post' )->justReturn( 42 );
		Functions\when( 'is_wp_error' )->justReturn( false );
		Functions\when( 'get_edit_post_link' )->justReturn( 'http://example.com/edit/42' );

		$updated_meta = [];
		Functions\when( 'update_post_meta' )->alias(
			static function ( int $post_id, string $key, string $value ) use ( &$updated_meta ): void {
				$updated_meta[ $key ] = $value;
			}
		);

		$this->make_writer()->create(
			[
				'title'       => 'Product',
				'post_type'   => 'post',
				'meta_fields' => [ '_wp_page_template' => 'evil.php', 'subtitle' => 'Kept' ],
			],
			1
		);

		$this->assertArrayNotHasKey( '_wp_page_template', $updated_meta );
		$this->assertSame( 'Kept', $updated_meta['subtitle'] );
	}

	public function test_create_writes_protected_meta_when_allowlisted(): void {
		Functions\when( 'get_option' )->alias( static fn( $key, $default = false ) =>
			'plume_enable_write_tools' === $key ? true : $default
		);
		Functions\when( 'user_can' )->justReturn( true );
		Functions\when( 'sanitize_key' )->alias( static fn( $v ) => $v );
		Functions\when( 'sanitize_text_field' )->alias( static fn( $v ) => $v );
		Functions\when( 'wp_kses_post' )->alias( static fn( $v ) => $v );
		Functions\when( 'wp_insert_post' )->justReturn( 42 );
		Functions\when( 'is_wp_error' )->justReturn( false );
		Functions\when( 'get_edit_post_link' )->justReturn( 'http://example.com/edit/42' );
		Functions\when( 'apply_filters' )->alias(
			static fn( string $hook, $value ) =>
				'plume_allowed_protected_meta' === $hook ? [ '_price' ] : $value
		);

		$updated_meta = [];
		Functions\when( 'update_post_meta' )->alias(
			static function ( int $post_id, string $key, string $value ) use ( &$updated_meta ): void {
				$updated_meta[ $key ] = $value;
			}
		);

		$this->make_writer()->create(
			[
				'title'       => 'Product',
				'post_type'   => 'post',
				'meta_fields' => [ '_price' => '9.99', '_sku' => 'TEST-1' ],
			],
			1
		);

		$this->assertSame( '9.99', $updated_meta['_price'] );
		$this->assertArrayNotHasKey( '_sku', $updated_meta );
	}

	// -------------------------------------------------------------------------
	// Post-type and publish capabilities
	// -------------------------------------------------------------------------

	public function test_create_refuses_publish_without_publish_capability(): void {
		Functions\when( 'get_option' )->alias( static fn( $key, $default = false ) =>
			'plume_enable_write_tools' === $key ? true : $default
		);
		// A Contributor: may write posts, may not publish them.
		$this->grant_capabilities( [ 'edit_posts' ] );
		Functions\when( 'sanitize_key' )->alias( static fn( $v ) => $v );
		Functions\when( 'sanitize_text_field' )->alias( static fn( $v ) => $v );
		Functions\when( 'wp_kses_post' )->alias( static fn( $v ) => $v );
		Functions\expect( 'wp_insert_post' )->never();

		$result = $this->make_writer()->create(
			[ 'title' => 'Test', 'post_type' => 'post', 'status' => 'publish' ],
			1
		);

		$this->assertArrayHasKey( 'error', $result );
		$this->assertStringContainsString( 'publish', strtolower( $result['error'] ) );
	}

	public function test_create_allows_publish_with_publish_capability(): void {
		Functions\when( 'get_option' )->alias( static fn( $key, $default = false ) =>
			'plume_enable_write_tools' === $key ? true : $default
		);
		$this->grant_capabilities( [ 'edit_posts', 'publish_posts' ] );
		Functions\when( 'sanitize_key' )->alias( static fn( $v ) => $v );
		Functions\when( 'sanitize_text_field' )->alias( static fn( $v ) => $v );
		Functions\when( 'wp_kses_post' )->alias( static fn( $v ) => $v );
		Functions\when( 'wp_insert_post' )->justReturn( 42 );
		Functions\when( 'is_wp_error' )->justReturn( false );
		Functions\when( 'get_edit_post_link' )->justReturn( 'http://example.com/edit/42' );

		$result = $this->make_writer()->create(
			[ 'title' => 'Test', 'post_type' => 'post', 'status' => 'publish' ],
			1
		);

		$this->assertSame( 'publish', $result['status'] );
	}

	public function test_create_refuses_page_without_page_capability(): void {
		Functions\when( 'get_option' )->alias( static fn( $key, $default = false ) =>
			'plume_enable_write_tools' === $key ? true : $default
		);
		// edit_posts is the 'post' capability — it must not unlock pages.
		$this->grant_capabilities( [ 'edit_posts', 'publish_posts' ] );
		Functions\when( 'sanitize_key' )->alias( static fn( $v ) => $v );
		Functions\when( 'sanitize_text_field' )->alias( static fn( $v ) => $v );
		Functions\when( 'wp_kses_post' )->alias( static fn( $v ) => $v );
		Functions\expect( 'wp_insert_post' )->never();

		$result = $this->make_writer()->create(
			[ 'title' => 'Test', 'post_type' => 'page', 'status' => 'draft' ],
			1
		);

		$this->assertArrayHasKey( 'error', $result );
		$this->assertStringContainsString( 'permissions', strtolower( $result['error'] ) );
	}

	public function test_update_refuses_publish_transition_without_publish_capability(): void {
		Functions\when( 'get_option' )->alias( static fn( $key, $default = false ) =>
			'plume_enable_write_tools' === $key ? true : $default
		);
		Functions\when( 'absint' )->alias( static fn( $v ) => (int) abs( $v ) );
		// May edit this post, but may not make it public.
		$this->grant_capabilities( [ 'edit_posts', 'edit_post' ] );
		Functions\when( 'sanitize_text_field' )->alias( static fn( $v ) => $v );
		Functions\expect( 'wp_update_post' )->never();

		$result = $this->make_writer()->update(
			[ 'post_id' => 5, 'title' => 'New Title', 'status' => 'publish' ],
			1
		);

		$this->assertArrayHasKey( 'error', $result );
		$this->assertStringContainsString( 'publish', strtolower( $result['error'] ) );
	}

	public function test_update_refuses_trash_without_delete_capability(): void {
		Functions\when( 'get_option' )->alias( static fn( $key, $default = false ) =>
			'plume_enable_write_tools' === $key ? true : $default
		);
		Functions\when( 'absint' )->alias( static fn( $v ) => (int) abs( $v ) );
		$this->grant_capabilities( [ 'edit_posts', 'edit_post', 'publish_posts' ] );
		Functions\when( 'sanitize_text_field' )->alias( static fn( $v ) => $v );
		Functions\expect( 'wp_update_post' )->never();

		$result = $this->make_writer()->update(
			[ 'post_id' => 5, 'title' => 'New Title', 'status' => 'trash' ],
			1
		);

		$this->assertArrayHasKey( 'error', $result );
		$this->assertStringContainsString( 'trash', strtolower( $result['error'] ) );
	}

	// -------------------------------------------------------------------------
	// update()
	// -------------------------------------------------------------------------

	public function test_update_never_writes_to_a_revision(): void {
		Functions\when( 'get_option' )->justReturn( true );
		Functions\when( 'absint' )->alias( static fn( $value ): int => abs( (int) $value ) );
		Functions\when( 'get_post' )->justReturn( (object) [ 'ID' => 9, 'post_type' => 'revision' ] );
		Functions\expect( 'wp_update_post' )->never();
		Functions\expect( 'update_post_meta' )->never();

		$result = $this->make_writer()->update( [ 'post_id' => 9, 'meta_fields' => [ 'subtitle' => 'New' ] ], 1 );

		$this->assertSame( 'Post type not permitted. It can be allowed in Plume Settings, under What Plume can work on.', $result['error'] );
	}

	public function test_update_returns_error_when_write_tools_disabled(): void {
		Functions\when( 'get_option' )->alias( static fn( $key, $default = null ) =>
			'plume_enable_write_tools' === $key ? false : $default
		);

		$result = $this->make_writer()->update( [ 'post_id' => 5, 'title' => 'New' ], 1 );

		$this->assertArrayHasKey( 'error', $result );
		$this->assertStringContainsString( 'disabled', strtolower( $result['error'] ) );
	}

	public function test_update_returns_error_when_post_id_zero(): void {
		Functions\when( 'get_option' )->alias( static fn( $key, $default = false ) =>
			'plume_enable_write_tools' === $key ? true : $default
		);
		Functions\when( 'absint' )->justReturn( 0 );

		$result = $this->make_writer()->update( [ 'post_id' => 0, 'title' => 'New' ], 1 );

		$this->assertArrayHasKey( 'error', $result );
		$this->assertStringContainsString( 'post_id', strtolower( $result['error'] ) );
	}

	public function test_update_returns_error_when_insufficient_permissions(): void {
		Functions\when( 'get_option' )->alias( static fn( $key, $default = false ) =>
			'plume_enable_write_tools' === $key ? true : $default
		);
		Functions\when( 'absint' )->alias( static fn( $v ) => (int) abs( $v ) );
		Functions\when( 'user_can' )->justReturn( false );

		$result = $this->make_writer()->update( [ 'post_id' => 5, 'title' => 'New' ], 99 );

		$this->assertArrayHasKey( 'error', $result );
		$this->assertStringContainsString( 'permissions', strtolower( $result['error'] ) );
	}

	public function test_update_returns_error_when_no_fields_provided(): void {
		Functions\when( 'get_option' )->alias( static fn( $key, $default = false ) =>
			'plume_enable_write_tools' === $key ? true : $default
		);
		Functions\when( 'absint' )->alias( static fn( $v ) => (int) abs( $v ) );
		Functions\when( 'user_can' )->justReturn( true );

		$result = $this->make_writer()->update( [ 'post_id' => 5 ], 1 );

		$this->assertArrayHasKey( 'error', $result );
		$this->assertStringContainsString( 'No fields', $result['error'] );
	}

	public function test_update_applies_meta_fields(): void {
		Functions\when( 'get_option' )->alias( static fn( $key, $default = false ) =>
			'plume_enable_write_tools' === $key ? true : $default
		);
		Functions\when( 'absint' )->alias( static fn( $v ) => (int) abs( $v ) );
		Functions\when( 'user_can' )->justReturn( true );
		Functions\when( 'sanitize_key' )->alias( static fn( $v ) => $v );
		Functions\when( 'sanitize_text_field' )->alias( static fn( $v ) => $v );
		Functions\when( 'wp_update_post' )->justReturn( 5 );
		Functions\when( 'is_wp_error' )->justReturn( false );

		$updated_meta = [];
		Functions\when( 'update_post_meta' )->alias(
			static function ( int $post_id, string $key, string $value ) use ( &$updated_meta ): void {
				$updated_meta[ $key ] = $value;
			}
		);

		$result = $this->make_writer()->update(
			[ 'post_id' => 5, 'title' => 'New Title', 'meta_fields' => [ 'subtitle' => 'Updated' ] ],
			1
		);

		$this->assertTrue( $result['updated'] );
		$this->assertSame( 'Updated', $updated_meta['subtitle'] );
	}

	public function test_update_skips_protected_meta_by_default(): void {
		Functions\when( 'get_option' )->alias( static fn( $key, $default = false ) =>
			'plume_enable_write_tools' === $key ? true : $default
		);
		Functions\when( 'absint' )->alias( static fn( $v ) => (int) abs( $v ) );
		Functions\when( 'user_can' )->justReturn( true );
		Functions\when( 'sanitize_key' )->alias( static fn( $v ) => $v );
		Functions\when( 'sanitize_text_field' )->alias( static fn( $v ) => $v );
		Functions\when( 'wp_update_post' )->justReturn( 5 );
		Functions\when( 'is_wp_error' )->justReturn( false );

		$updated_meta = [];
		Functions\when( 'update_post_meta' )->alias(
			static function ( int $post_id, string $key, string $value ) use ( &$updated_meta ): void {
				$updated_meta[ $key ] = $value;
			}
		);

		$this->make_writer()->update(
			[ 'post_id' => 5, 'title' => 'New Title', 'meta_fields' => [ '_wp_page_template' => 'evil.php' ] ],
			1
		);

		$this->assertSame( [], $updated_meta );
	}

	public function test_update_hands_wp_update_post_slashed_data(): void {
		Functions\when( 'get_option' )->alias( static fn( $key, $default = false ) =>
			'plume_enable_write_tools' === $key ? true : $default
		);
		Functions\when( 'absint' )->alias( static fn( $v ) => (int) abs( $v ) );
		Functions\when( 'user_can' )->justReturn( true );
		Functions\when( 'sanitize_text_field' )->alias( static fn( $v ) => $v );
		Functions\when( 'is_wp_error' )->justReturn( false );

		$sent = [];
		Functions\when( 'wp_update_post' )->alias(
			static function ( array $data ) use ( &$sent ): int {
				$sent = $data;
				return 5;
			}
		);

		$this->make_writer()->update( [ 'post_id' => 5, 'title' => 'A \\ backslash' ], 1 );

		// wp_update_post() unslashes what it is given, so one backslash must arrive as two.
		$this->assertSame( 'A \\\\ backslash', $sent['post_title'] );
	}

	// -------------------------------------------------------------------------
	// WP_Error paths
	// -------------------------------------------------------------------------

	public function test_create_returns_error_when_wp_insert_post_fails(): void {
		Functions\when( 'get_option' )->alias( static fn( $key, $default = false ) =>
			'plume_enable_write_tools' === $key ? true : $default
		);
		Functions\when( 'user_can' )->justReturn( true );
		Functions\when( 'sanitize_key' )->alias( static fn( $v ) => $v );
		Functions\when( 'sanitize_text_field' )->alias( static fn( $v ) => $v );
		Functions\when( 'wp_kses_post' )->alias( static fn( $v ) => $v );
		Functions\when( 'wp_insert_post' )->justReturn(
			new \WP_Error( 'db_insert_error', 'Could not insert post into the database.' )
		);
		Functions\when( 'is_wp_error' )->alias( static fn( $v ) => $v instanceof \WP_Error );

		$result = $this->make_writer()->create( [ 'title' => 'Doomed Post' ], 1 );

		$this->assertArrayHasKey( 'error', $result );
		$this->assertSame( 'Could not insert post into the database.', $result['error'] );
	}

	public function test_update_returns_error_when_wp_update_post_fails(): void {
		Functions\when( 'get_option' )->alias( static fn( $key, $default = false ) =>
			'plume_enable_write_tools' === $key ? true : $default
		);
		Functions\when( 'absint' )->alias( static fn( $v ) => (int) abs( $v ) );
		Functions\when( 'user_can' )->justReturn( true );
		Functions\when( 'sanitize_text_field' )->alias( static fn( $v ) => $v );
		Functions\when( 'wp_update_post' )->justReturn(
			new \WP_Error( 'db_update_error', 'Could not update post in the database.' )
		);
		Functions\when( 'is_wp_error' )->alias( static fn( $v ) => $v instanceof \WP_Error );
		Functions\expect( 'update_post_meta' )->never();

		$result = $this->make_writer()->update( [ 'post_id' => 5, 'title' => 'New Title' ], 1 );

		$this->assertArrayHasKey( 'error', $result );
		$this->assertSame( 'Could not update post in the database.', $result['error'] );
	}

	// -------------------------------------------------------------------------
	// Markdown normalisation
	// -------------------------------------------------------------------------

	public function test_create_normalises_markdown_content(): void {
		Functions\when( 'get_option' )->alias( static fn( $key, $default = false ) =>
			'plume_enable_write_tools' === $key ? true : $default
		);
		Functions\when( 'user_can' )->justReturn( true );
		Functions\when( 'sanitize_key' )->alias( static fn( $v ) => $v );
		Functions\when( 'sanitize_text_field' )->alias( static fn( $v ) => $v );
		Functions\when( 'wp_kses_post' )->alias( static fn( $v ) => $v );
		Functions\when( 'has_blocks' )->alias( static fn( $c ) => str_contains( (string) $c, '<!-- wp:' ) );
		Functions\when( 'apply_filters' )->returnArg( 2 );
		Functions\when( 'get_edit_post_link' )->justReturn( 'http://example.test/edit' );
		Functions\when( 'is_wp_error' )->justReturn( false );

		$captured = null;
		Functions\when( 'wp_insert_post' )->alias(
			static function ( array $data ) use ( &$captured ) {
				$captured = $data;
				return 123;
			}
		);

		$result = $this->make_writer()->create(
			[
				'title'   => 'T',
				'content' => "## Heading\n\nBody text.",
			],
			1
		);

		$this->assertSame( 123, $result['post_id'] );
		$this->assertNotNull( $captured );
		$this->assertStringContainsString( '<!-- wp:heading -->', $captured['post_content'] );
		$this->assertStringContainsString( '<!-- wp:paragraph -->', $captured['post_content'] );
	}

	public function test_update_normalises_markdown_content(): void {
		Functions\when( 'get_option' )->alias( static fn( $key, $default = false ) =>
			'plume_enable_write_tools' === $key ? true : $default
		);
		Functions\when( 'absint' )->alias( static fn( $v ) => (int) abs( $v ) );
		Functions\when( 'user_can' )->justReturn( true );
		Functions\when( 'wp_kses_post' )->alias( static fn( $v ) => $v );
		Functions\when( 'has_blocks' )->alias( static fn( $c ) => str_contains( (string) $c, '<!-- wp:' ) );
		Functions\when( 'apply_filters' )->returnArg( 2 );
		Functions\when( 'is_wp_error' )->justReturn( false );

		$captured = null;
		Functions\when( 'wp_update_post' )->alias(
			static function ( array $data ) use ( &$captured ) {
				$captured = $data;
				return 42;
			}
		);

		$result = $this->make_writer()->update( [ 'post_id' => 42, 'content' => '*emphasis* text' ], 1 );

		$this->assertTrue( $result['updated'] );
		$this->assertNotNull( $captured );
		$this->assertStringContainsString( '<!-- wp:paragraph -->', $captured['post_content'] );
		$this->assertStringContainsString( '<em>emphasis</em>', $captured['post_content'] );
	}

	// -------------------------------------------------------------------------
	// Scheduling (status future)
	// -------------------------------------------------------------------------

	/**
	 * Stub everything create() and update() need, with a clock and zone for dates.
	 *
	 * @param string[] $capabilities Capabilities the test user holds.
	 */
	private function stub_scheduling( array $capabilities ): void {
		Functions\when( 'get_option' )->alias( static fn( $key, $default = false ) =>
			'plume_enable_write_tools' === $key ? true : $default
		);
		$this->grant_capabilities( $capabilities );
		Functions\when( 'sanitize_key' )->alias( static fn( $v ) => $v );
		Functions\when( 'sanitize_text_field' )->alias( static fn( $v ) => $v );
		Functions\when( 'wp_kses_post' )->alias( static fn( $v ) => $v );
		Functions\when( 'is_wp_error' )->justReturn( false );
		Functions\when( 'get_edit_post_link' )->justReturn( 'http://example.com/edit/42' );
		Functions\when( '__' )->alias( static fn( string $text ) => $text );
		Functions\when( '_n' )->alias( static fn( string $single, string $plural, int $number ) => 1 === $number ? $single : $plural );
		Functions\when( 'wp_timezone' )->alias( static fn(): \DateTimeZone => new \DateTimeZone( 'UTC' ) );
	}

	private static function in_two_days(): string {
		return ( new \DateTimeImmutable( '+2 days', new \DateTimeZone( 'UTC' ) ) )->format( 'Y-m-d\TH:i' );
	}

	public function test_create_schedules_a_post_with_the_chosen_date(): void {
		$this->stub_scheduling( [ 'edit_posts', 'publish_posts' ] );
		$when     = self::in_two_days();
		$inserted = null;
		Functions\when( 'wp_insert_post' )->alias(
			static function ( array $data ) use ( &$inserted ) {
				$inserted = $data;
				return 42;
			}
		);

		$result = $this->make_writer()->create(
			[ 'title' => 'Later', 'status' => 'future', 'post_date' => $when ],
			1
		);

		$this->assertSame( 'future', $result['status'] );
		$this->assertSame( 'future', $inserted['post_status'] );
		$this->assertSame( str_replace( 'T', ' ', $when ) . ':00', $inserted['post_date'] );
		$this->assertSame( $inserted['post_date'], $inserted['post_date_gmt'] );
	}

	public function test_create_refuses_to_schedule_without_the_publish_capability(): void {
		$this->stub_scheduling( [ 'edit_posts' ] );
		Functions\expect( 'wp_insert_post' )->never();

		$result = $this->make_writer()->create(
			[ 'title' => 'Later', 'status' => 'future', 'post_date' => self::in_two_days() ],
			1
		);

		$this->assertStringContainsString( 'not allowed to publish', $result['error'] );
	}

	public function test_create_refuses_a_schedule_with_no_or_a_past_date_instead_of_publishing(): void {
		$this->stub_scheduling( [ 'edit_posts', 'publish_posts' ] );
		Functions\expect( 'wp_insert_post' )->never();

		$missing = $this->make_writer()->create( [ 'title' => 'Later', 'status' => 'future' ], 1 );
		$past    = $this->make_writer()->create(
			[ 'title' => 'Later', 'status' => 'future', 'post_date' => '2020-01-01T09:00' ],
			1
		);

		$this->assertArrayHasKey( 'error', $missing );
		$this->assertArrayHasKey( 'error', $past );
	}

	public function test_create_ignores_a_date_on_a_draft(): void {
		$this->stub_scheduling( [ 'edit_posts', 'publish_posts' ] );
		$inserted = null;
		Functions\when( 'wp_insert_post' )->alias(
			static function ( array $data ) use ( &$inserted ) {
				$inserted = $data;
				return 42;
			}
		);

		$this->make_writer()->create( [ 'title' => 'Now', 'post_date' => self::in_two_days() ], 1 );

		$this->assertSame( 'draft', $inserted['post_status'] );
		$this->assertArrayNotHasKey( 'post_date', $inserted );
	}

	public function test_update_schedules_a_draft_and_keeps_the_date(): void {
		$this->stub_scheduling( [ 'edit_post', 'publish_posts' ] );
		Functions\when( 'get_post' )->alias(
			static fn( int $id ): object => (object) [ 'ID' => $id, 'post_type' => 'post', 'post_status' => 'draft' ]
		);
		$updated = null;
		Functions\when( 'wp_update_post' )->alias(
			static function ( array $data ) use ( &$updated ) {
				$updated = $data;
				return 7;
			}
		);

		$result = $this->make_writer()->update(
			[ 'post_id' => 7, 'status' => 'future', 'post_date' => self::in_two_days() ],
			1
		);

		$this->assertTrue( $result['updated'] );
		$this->assertSame( 'future', $updated['post_status'] );
		$this->assertTrue( $updated['edit_date'] );
		$this->assertArrayHasKey( 'post_date_gmt', $updated );
	}

	public function test_update_refuses_to_schedule_a_post_that_is_already_live(): void {
		$this->stub_scheduling( [ 'edit_post', 'publish_posts' ] );
		Functions\when( 'get_post' )->alias(
			static fn( int $id ): object => (object) [ 'ID' => $id, 'post_type' => 'post', 'post_status' => 'publish' ]
		);
		Functions\expect( 'wp_update_post' )->never();

		$result = $this->make_writer()->update(
			[ 'post_id' => 7, 'status' => 'future', 'post_date' => self::in_two_days() ],
			1
		);

		$this->assertStringContainsString( 'already published', $result['error'] );
	}

	public function test_update_refuses_to_schedule_without_the_publish_capability(): void {
		$this->stub_scheduling( [ 'edit_post' ] );
		Functions\when( 'get_post' )->alias(
			static fn( int $id ): object => (object) [ 'ID' => $id, 'post_type' => 'post', 'post_status' => 'draft' ]
		);
		Functions\expect( 'wp_update_post' )->never();

		$result = $this->make_writer()->update(
			[ 'post_id' => 7, 'status' => 'future', 'post_date' => self::in_two_days() ],
			1
		);

		$this->assertStringContainsString( 'not allowed to publish', $result['error'] );
	}

	// -------------------------------------------------------------------------
	// resolve_post_fields() and resolve_meta(): the decisions shared with the preview
	// -------------------------------------------------------------------------

	public function test_resolve_post_fields_sanitises_the_title_and_maps_an_unknown_status_to_draft(): void {
		Functions\when( 'sanitize_text_field' )->alias( static fn( $v ) => trim( strip_tags( $v ) ) );

		$this->assertSame(
			[
				'post_title'  => 'New title',
				'post_status' => 'draft',
			],
			$this->make_writer()->resolve_post_fields( [ 'title' => ' <b>New title</b> ', 'status' => 'nonsense' ] )
		);
	}

	public function test_resolve_post_fields_leaves_out_what_the_arguments_do_not_name(): void {
		$this->assertSame( [], $this->make_writer()->resolve_post_fields( [ 'content' => 'Body.' ] ) );
		$this->assertSame( [ 'post_status' => 'private' ], $this->make_writer()->resolve_post_fields( [ 'status' => 'private' ] ) );
	}

	public function test_resolve_meta_separates_what_is_written_from_what_is_skipped(): void {
		Functions\when( 'sanitize_key' )->returnArg();
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'apply_filters' )->alias(
			static fn( string $hook, $value ) => 'plume_allowed_protected_meta' === $hook ? [ '_price' ] : $value
		);

		$resolved = $this->make_writer()->resolve_meta(
			[
				'meta_fields' => [
					'subtitle'           => 'A subtitle',
					'_price'             => '10',
					'_yoast_wpseo_title' => 'SEO title',
				],
			],
			'post'
		);

		$this->assertSame( [ 'subtitle' => 'A subtitle', '_price' => '10' ], $resolved['write'] );
		$this->assertSame( [ '_yoast_wpseo_title' => 'site' ], $resolved['skipped'] );
	}

	/**
	 * Let a user write posts, but not the listed meta keys.
	 *
	 * @param string[] $refused Keys edit_post_meta is refused for.
	 * @param array[]  $checks  Filled with the arguments of every edit_post_meta check.
	 */
	private function refuse_meta_keys( array $refused, array &$checks = [] ): void {
		Functions\when( 'user_can' )->alias(
			static function ( int $user_id, string $capability, ...$args ) use ( $refused, &$checks ): bool {
				if ( 'edit_post_meta' !== $capability ) {
					return true;
				}
				$checks[] = [ $user_id, $capability, ...$args ];
				return ! in_array( $args[1], $refused, true );
			}
		);
	}

	/** Stubs shared by the tests that save meta with a create or an update. */
	private function stub_meta_write( array &$written ): void {
		Functions\when( 'absint' )->alias( static fn( $v ) => (int) abs( (int) $v ) );
		Functions\when( 'sanitize_key' )->returnArg();
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'wp_kses_post' )->returnArg();
		Functions\when( 'has_blocks' )->justReturn( true );
		Functions\when( 'is_wp_error' )->justReturn( false );
		Functions\when( 'get_edit_post_link' )->justReturn( '' );
		Functions\when( 'update_post_meta' )->alias(
			static function ( int $post_id, string $key, string $value ) use ( &$written ): void {
				$written[ $post_id ][ $key ] = $value;
			}
		);
	}

	public function test_update_writes_the_other_fields_and_names_the_one_that_was_refused(): void {
		$written = [];
		$this->stub_meta_write( $written );
		$this->refuse_meta_keys( [ 'locked' ] );
		Functions\when( 'wp_update_post' )->justReturn( 5 );

		$result = $this->make_writer()->update(
			[
				'post_id'     => 5,
				'title'       => 'New',
				'meta_fields' => [
					'locked'   => 'No',
					'subtitle' => 'Yes',
					'_sku'     => 'X',
				],
			],
			3
		);

		$this->assertTrue( $result['updated'] );
		$this->assertSame(
			[
				'_sku'   => 'site',
				'locked' => 'cannot_edit_field',
			],
			$result['skipped_fields']
		);
		$this->assertSame( [ 5 => [ 'subtitle' => 'Yes' ] ], $written );
	}

	public function test_create_checks_the_fields_against_the_new_post(): void {
		$written = [];
		$checks  = [];
		$this->stub_meta_write( $written );
		$this->refuse_meta_keys( [ 'locked' ], $checks );
		Functions\when( 'wp_insert_post' )->justReturn( 123 );

		$result = $this->make_writer()->create(
			[
				'title'       => 'T',
				'meta_fields' => [
					'locked'   => 'No',
					'subtitle' => 'Yes',
				],
			],
			3
		);

		$this->assertSame( [ 'locked' => 'cannot_edit_field' ], $result['skipped_fields'] );
		$this->assertSame( [ 123 => [ 'subtitle' => 'Yes' ] ], $written );
		$this->assertSame(
			[
				[ 3, 'edit_post_meta', 123, 'locked' ],
				[ 3, 'edit_post_meta', 123, 'subtitle' ],
			],
			$checks
		);
	}

	public function test_resolve_meta_makes_no_permission_check_without_a_post(): void {
		Functions\when( 'sanitize_key' )->returnArg();
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'apply_filters' )->alias( static fn( $hook, $value ) => $value );
		Functions\expect( 'user_can' )->never();

		$resolved = $this->make_writer()->resolve_meta( [ 'meta_fields' => [ 'subtitle' => 'New' ] ], 'post', 3 );

		$this->assertSame(
			[
				'write'   => [ 'subtitle' => 'New' ],
				'skipped' => [],
			],
			$resolved
		);
	}

	public function test_resolve_meta_keeps_the_site_reason_for_a_key_that_is_not_allowed(): void {
		Functions\when( 'sanitize_key' )->returnArg();
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'apply_filters' )->alias( static fn( $hook, $value ) => $value );
		$checks = [];
		$this->refuse_meta_keys( [ '_sku' ], $checks );

		$resolved = $this->make_writer()->resolve_meta( [ 'meta_fields' => [ '_sku' => 'X' ] ], 'post', 3, 5 );

		$this->assertSame( [ '_sku' => 'site' ], $resolved['skipped'] );
		$this->assertSame( [], $checks, 'The allow list is checked first.' );
	}

	public function test_resolve_meta_without_meta_fields_is_empty(): void {
		Functions\when( 'apply_filters' )->alias( static fn( $hook, $value ) => $value );

		$this->assertSame( [ 'write' => [], 'skipped' => [] ], $this->make_writer()->resolve_meta( [], 'post' ) );
	}

	/**
	 * A create keeps its own narrower status list, so it can never produce a private or trashed post.
	 *
	 * @dataProvider create_statuses_that_fall_back_to_draft
	 * @param string $status Status an update would accept but a create must not.
	 */
	public function test_create_saves_a_draft_for_a_status_only_an_update_accepts( string $status ): void {
		$this->grant_capabilities( [ 'edit_posts', 'publish_posts' ] );
		Functions\when( 'sanitize_key' )->returnArg();
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'wp_kses_post' )->returnArg();
		Functions\when( 'has_blocks' )->justReturn( true );
		Functions\when( 'apply_filters' )->alias( static fn( $hook, $value ) => $value );
		Functions\when( 'is_wp_error' )->justReturn( false );
		Functions\when( 'get_edit_post_link' )->justReturn( '' );
		$sent = [];
		Functions\when( 'wp_insert_post' )->alias(
			static function ( array $data ) use ( &$sent ) {
				$sent = $data;
				return 9;
			}
		);

		$result = $this->make_writer()->create( [ 'title' => 'T', 'content' => '<p>Body.</p>', 'status' => $status ], 1 );

		$this->assertSame( 'draft', $result['status'] );
		$this->assertSame( 'draft', $sent['post_status'] );
	}

	/**
	 * Statuses an update accepts and a create does not.
	 *
	 * @return array<string, string[]>
	 */
	public static function create_statuses_that_fall_back_to_draft(): array {
		return [
			'private' => [ 'private' ],
			'trash'   => [ 'trash' ],
		];
	}

	// -------------------------------------------------------------------------
	// Allowed post types and backslashes
	// -------------------------------------------------------------------------

	public function test_update_refuses_a_post_type_that_is_not_allowed_and_writes_nothing(): void {
		$this->grant_capabilities( [ 'edit_post' ] );
		Functions\when( 'absint' )->alias( static fn( $v ) => (int) abs( $v ) );
		Functions\expect( 'wp_update_post' )->never();
		Functions\expect( 'update_post_meta' )->never();

		$result = $this->make_writer( [ 'page' ] )->update(
			[ 'post_id' => 9, 'title' => 'New', 'meta_fields' => [ 'sku' => 'A' ] ],
			5
		);

		$this->assertSame( [ 'error' => 'Post type not permitted. It can be allowed in Plume Settings, under What Plume can work on.' ], $result );
	}

	public function test_update_passes_slashed_data_to_core_functions(): void {
		$this->grant_capabilities( [ 'edit_post', 'edit_post_meta' ] );
		Functions\when( 'absint' )->alias( static fn( $v ) => (int) abs( $v ) );
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'sanitize_key' )->returnArg();
		Functions\when( 'apply_filters' )->alias( static fn( $hook, $value ) => $value );
		Functions\when( 'is_wp_error' )->justReturn( false );
		$sent = [];
		$meta = [];
		Functions\when( 'wp_update_post' )->alias(
			static function ( array $data ) use ( &$sent ): int {
				$sent = $data;
				return 9;
			}
		);
		Functions\when( 'update_post_meta' )->alias(
			static function ( int $id, string $key, $value ) use ( &$meta ): bool {
				$meta[ $key ] = $value;
				return true;
			}
		);

		$this->make_writer()->update( [ 'post_id' => 9, 'title' => 'C:\new', 'meta_fields' => [ 'sku' => 'C:\new' ] ], 5 );

		$this->assertSame( addslashes( 'C:\new' ), $sent['post_title'] );
		$this->assertSame( addslashes( 'C:\new' ), $meta['sku'] );
	}
}
