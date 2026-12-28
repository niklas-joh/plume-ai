<?php
declare( strict_types=1 );

namespace Plume\Tests\Unit\Modules\Seo;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Plume\Modules\Seo\SeoModule;
use Plume\Tests\Helpers\WpdbStubFactory;
use Plume\Tests\Helpers\WorkerAnswers;
use PHPUnit\Framework\TestCase;

class SeoModuleTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		// These tests are about a site running Yoast SEO and Rank Math.
		\Patchwork\redefine( 'Plume\Content\SeoPlugins::active', static fn() => [ 'yoast', 'rank-math' ] );
		\Plume\Tiers\WorkerConfig::reset_memo();
		WorkerAnswers::unreachable();
		Functions\when( 'get_option' )->alias( fn( $key, $default = false ) => $default );
		// apply_for_post() resolves the person and checks each field they would change.
		Functions\when( 'get_current_user_id' )->justReturn( 5 );
		Functions\when( 'get_post_type' )->justReturn( 'post' );
		Functions\when( 'is_protected_meta' )->alias( static fn( $key ) => str_starts_with( (string) $key, '_' ) );
	}

	protected function tearDown(): void {
		// Restore a valid $wpdb baseline for later test classes.
		global $wpdb;
		$wpdb = WpdbStubFactory::create(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Intentional test stub.
		Monkey\tearDown();
		parent::tearDown();
	}

	// ── generate_for_post ─────────────────────────────────────────────────────

	public function test_generate_for_post_returns_error_when_post_not_found(): void {
		Functions\when( 'get_post' )->justReturn( null );
		Functions\when( 'user_can' )->justReturn( true );
		Functions\when( '__' )->alias( fn( $s ) => $s );

		$result = SeoModule::generate_for_post( 999, 1 );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'not_found', $result->get_error_code() );
	}

	public function test_generate_for_post_returns_error_on_provider_failure(): void {
		$post               = new \stdClass();
		$post->ID           = 1;
		$post->post_title   = 'Test';
		$post->post_excerpt = '';
		$post->post_content = 'Content';

		Functions\when( 'get_post' )->justReturn( $post );
		Functions\when( 'get_post_thumbnail_id' )->justReturn( 0 );
		Functions\when( 'wp_strip_all_tags' )->alias( fn( $s ) => $s );
		Functions\when( '__' )->alias( fn( $s ) => $s );
		Functions\when( 'get_option' )->alias(
			static function ( string $key, $default = null ) {
				if ( 'plume_default_provider' === $key ) {
					return 'claude';
				}
				if ( 'plume_provider_settings' === $key ) {
					return [];
				}
				// pro_byok is now site-level — routes ClaudeProvider::do_complete() direct.
				if ( 'plume_site_tier' === $key ) {
					return 'pro_byok';
				}
				return $default;
			}
		);
		Functions\when( 'get_current_user_id' )->justReturn( 1 );
		Functions\when( 'user_can' )->justReturn( true );
		Functions\when( 'get_user_meta' )->justReturn( 'pro_byok' );
		Functions\when( 'sanitize_key' )->alias( fn( $v ) => $v );
		Functions\when( 'sanitize_text_field' )->alias( fn( $v ) => $v );
		Functions\when( 'wp_json_encode' )->alias( fn( $v ) => json_encode( $v ) );
		Functions\when( 'is_wp_error' )->justReturn( false );
		Functions\when( 'wp_remote_post' )->justReturn( [
			'response' => [ 'code' => 500 ],
			'body'     => json_encode( [ 'error' => [ 'message' => 'Server error' ] ] ),
		] );
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( 500 );
		Functions\when( 'wp_remote_retrieve_body' )->alias( fn( $r ) => $r['body'] );

		putenv( 'CLAUDE_API_KEY=sk-ant-test' );
		$result = SeoModule::generate_for_post( 1, 1 );
		putenv( 'CLAUDE_API_KEY=' );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'provider_error', $result->get_error_code() );
	}

	/**
	 * Verify that a non-empty ProviderException message is surfaced in the WP_Error.
	 *
	 * The catch block in generate_for_post must return the provider's own message
	 * (e.g. "Site not registered.") so the caller can surface it to the user.
	 *
	 * @since 1.5.0
	 * @return void
	 */
	public function test_generate_for_post_surfaces_non_empty_provider_exception_message(): void {
		$post               = new \stdClass();
		$post->ID           = 1;
		$post->post_title   = 'Test';
		$post->post_excerpt = '';
		$post->post_content = 'Content';

		Functions\when( 'get_post' )->justReturn( $post );
		Functions\when( 'get_post_thumbnail_id' )->justReturn( 0 );
		Functions\when( 'wp_strip_all_tags' )->alias( fn( $s ) => $s );
		Functions\when( '__' )->alias( fn( $s ) => $s );
		Functions\when( 'get_option' )->alias(
			static function ( string $key, $default = null ) {
				if ( 'plume_default_provider' === $key ) {
					return 'claude';
				}
				if ( 'plume_provider_settings' === $key ) {
					return [];
				}
				if ( 'plume_site_tier' === $key ) {
					return 'pro_byok';
				}
				return $default;
			}
		);
		Functions\when( 'get_current_user_id' )->justReturn( 1 );
		Functions\when( 'user_can' )->justReturn( true );
		Functions\when( 'get_user_meta' )->justReturn( 'pro_byok' );
		Functions\when( 'sanitize_key' )->alias( fn( $v ) => $v );
		Functions\when( 'sanitize_text_field' )->alias( fn( $v ) => $v );
		Functions\when( 'wp_json_encode' )->alias( fn( $v ) => json_encode( $v ) );
		Functions\when( 'is_wp_error' )->justReturn( false );
		Functions\when( 'wp_remote_post' )->justReturn( [
			'response' => [ 'code' => 503 ],
			'body'     => json_encode( [ 'error' => [ 'message' => 'Site not registered.' ] ] ),
		] );
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( 503 );
		Functions\when( 'wp_remote_retrieve_body' )->alias( fn( $r ) => $r['body'] );

		putenv( 'CLAUDE_API_KEY=sk-ant-test' );
		$result = SeoModule::generate_for_post( 1, 1 );
		putenv( 'CLAUDE_API_KEY=' );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'provider_error', $result->get_error_code() );
		$this->assertSame( 'Site not registered.', $result->get_error_message() );
	}

	/**
	 * Verify that an empty ProviderException message falls back to the generic string.
	 *
	 * When the provider returns an empty error message (e.g. a malformed error body),
	 * generate_for_post must substitute the translatable fallback phrase instead of
	 * returning an empty message to the user.
	 *
	 * @since 1.5.0
	 * @return void
	 */
	public function test_generate_for_post_falls_back_to_generic_message_when_provider_message_is_empty(): void {
		$post               = new \stdClass();
		$post->ID           = 1;
		$post->post_title   = 'Test';
		$post->post_excerpt = '';
		$post->post_content = 'Content';

		Functions\when( 'get_post' )->justReturn( $post );
		Functions\when( 'get_post_thumbnail_id' )->justReturn( 0 );
		Functions\when( 'wp_strip_all_tags' )->alias( fn( $s ) => $s );
		Functions\when( '__' )->alias( fn( $s ) => $s );
		Functions\when( 'get_option' )->alias(
			static function ( string $key, $default = null ) {
				if ( 'plume_default_provider' === $key ) {
					return 'claude';
				}
				if ( 'plume_provider_settings' === $key ) {
					return [];
				}
				if ( 'plume_site_tier' === $key ) {
					return 'pro_byok';
				}
				return $default;
			}
		);
		Functions\when( 'get_current_user_id' )->justReturn( 1 );
		Functions\when( 'user_can' )->justReturn( true );
		Functions\when( 'get_user_meta' )->justReturn( 'pro_byok' );
		Functions\when( 'sanitize_key' )->alias( fn( $v ) => $v );
		Functions\when( 'sanitize_text_field' )->alias( fn( $v ) => $v );
		Functions\when( 'wp_json_encode' )->alias( fn( $v ) => json_encode( $v ) );
		Functions\when( 'is_wp_error' )->justReturn( false );
		// An empty error message key forces the ?? fallback to '' which triggers the generic string.
		Functions\when( 'wp_remote_post' )->justReturn( [
			'response' => [ 'code' => 500 ],
			'body'     => json_encode( [ 'error' => [ 'message' => '' ] ] ),
		] );
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( 500 );
		Functions\when( 'wp_remote_retrieve_body' )->alias( fn( $r ) => $r['body'] );

		putenv( 'CLAUDE_API_KEY=sk-ant-test' );
		$result = SeoModule::generate_for_post( 1, 1 );
		putenv( 'CLAUDE_API_KEY=' );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'provider_error', $result->get_error_code() );
		$this->assertSame( 'Provider error. Please try again later.', $result->get_error_message() );
	}

	public function test_generate_for_post_returns_error_on_invalid_json_response(): void {
		$post               = new \stdClass();
		$post->ID           = 1;
		$post->post_title   = 'Test';
		$post->post_excerpt = '';
		$post->post_content = 'Content';

		Functions\when( 'get_post' )->justReturn( $post );
		Functions\when( 'get_post_thumbnail_id' )->justReturn( 0 );
		Functions\when( 'wp_strip_all_tags' )->alias( fn( $s ) => $s );
		Functions\when( '__' )->alias( fn( $s ) => $s );
		Functions\when( 'get_option' )->alias(
			static function ( string $key, $default = null ) {
				if ( 'plume_default_provider' === $key ) {
					return 'claude';
				}
				if ( 'plume_provider_settings' === $key ) {
					return [];
				}
				// pro_byok is now site-level — routes ClaudeProvider::do_complete() direct.
				if ( 'plume_site_tier' === $key ) {
					return 'pro_byok';
				}
				return $default;
			}
		);
		Functions\when( 'get_current_user_id' )->justReturn( 1 );
		Functions\when( 'user_can' )->justReturn( true );
		Functions\when( 'get_user_meta' )->justReturn( 'pro_byok' );
		Functions\when( 'sanitize_key' )->alias( fn( $v ) => $v );
		Functions\when( 'sanitize_text_field' )->alias( fn( $v ) => $v );
		Functions\when( 'wp_json_encode' )->alias( fn( $v ) => json_encode( $v ) );
		Functions\when( 'is_wp_error' )->justReturn( false );
		// The AI returns a non-JSON string inside the content field.
		Functions\when( 'wp_remote_post' )->justReturn( [
			'response' => [ 'code' => 200 ],
			'body'     => json_encode( [
				'content' => [ [ 'type' => 'text', 'text' => 'not valid json at all' ] ],
				'model'   => 'claude-sonnet-4-6',
				'usage'   => [ 'input_tokens' => 10, 'output_tokens' => 5 ],
			] ),
		] );
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( 200 );
		Functions\when( 'wp_remote_retrieve_body' )->alias( fn( $r ) => $r['body'] );

		putenv( 'CLAUDE_API_KEY=sk-ant-test' );
		$result = SeoModule::generate_for_post( 1, 1 );
		putenv( 'CLAUDE_API_KEY=' );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'invalid_json', $result->get_error_code() );
	}

	public function test_generate_for_post_returns_sanitised_array_on_success(): void {
		$post               = new \stdClass();
		$post->ID           = 1;
		$post->post_title   = 'Great Post';
		$post->post_excerpt = '';
		$post->post_content = 'Some content here.';

		Functions\when( 'get_post' )->justReturn( $post );
		Functions\when( 'get_post_thumbnail_id' )->justReturn( 0 );
		Functions\when( 'wp_strip_all_tags' )->alias( fn( $s ) => $s );
		Functions\when( '__' )->alias( fn( $s ) => $s );
		Functions\when( 'get_option' )->alias(
			static function ( string $key, $default = null ) {
				if ( 'plume_default_provider' === $key ) {
					return 'claude';
				}
				if ( 'plume_provider_settings' === $key ) {
					return [];
				}
				// pro_byok is now site-level — routes ClaudeProvider::do_complete() direct.
				if ( 'plume_site_tier' === $key ) {
					return 'pro_byok';
				}
				return $default;
			}
		);
		Functions\when( 'get_current_user_id' )->justReturn( 1 );
		Functions\when( 'user_can' )->justReturn( true );
		Functions\when( 'get_user_meta' )->justReturn( 'pro_byok' );
		Functions\when( 'sanitize_key' )->alias( fn( $v ) => $v );
		Functions\when( 'sanitize_text_field' )->alias( fn( $v ) => $v );
		Functions\when( 'sanitize_textarea_field' )->alias( fn( $v ) => $v );
		Functions\when( 'wp_json_encode' )->alias( fn( $v ) => json_encode( $v ) );
		Functions\when( 'is_wp_error' )->justReturn( false );
		$seo_json = json_encode( [
			'meta_title'     => 'SEO Title',
			'og_description' => 'OG Description',
			'excerpt'        => 'Short excerpt.',
			'alt_text'       => 'Alt text for image',
		] );
		Functions\when( 'wp_remote_post' )->justReturn( [
			'response' => [ 'code' => 200 ],
			'body'     => json_encode( [
				'content' => [ [ 'type' => 'text', 'text' => $seo_json ] ],
				'model'   => 'claude-sonnet-4-6',
				'usage'   => [ 'input_tokens' => 100, 'output_tokens' => 50 ],
			] ),
		] );
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( 200 );
		Functions\when( 'wp_remote_retrieve_body' )->alias( fn( $r ) => $r['body'] );

		putenv( 'CLAUDE_API_KEY=sk-ant-test' );
		$result = SeoModule::generate_for_post( 1, 1 );
		putenv( 'CLAUDE_API_KEY=' );

		$this->assertIsArray( $result );
		$this->assertSame( 'SEO Title', $result['meta_title'] );
		$this->assertSame( 'OG Description', $result['og_description'] );
		$this->assertSame( 'Short excerpt.', $result['excerpt'] );
		$this->assertSame( 'Alt text for image', $result['alt_text'] );
		$this->assertSame( 150, $result['tokens_used'] );
	}

	// ── apply_for_post ────────────────────────────────────────────────────────

	/**
	 * Stub a featured image whose alt text is stored and read back as written.
	 *
	 * @param int $thumb_id Featured image ID.
	 * @return void
	 */
	private function stub_alt_text_round_trip( int $thumb_id = 42 ): void {
		$stored = [];
		Functions\when( 'get_post_thumbnail_id' )->justReturn( $thumb_id );
		Functions\when( 'get_post_type' )->justReturn( 'attachment' );
		Functions\when( 'wp_unslash' )->alias( fn( $v ) => is_string( $v ) ? stripslashes( $v ) : $v );
		Functions\when( 'wp_cache_delete' )->justReturn( true );
		Functions\when( 'update_post_meta' )->alias(
			static function ( $id, $key, $value ) use ( &$stored ) {
				$value = stripslashes( (string) $value );
				if ( ( $stored[ $id ][ $key ] ?? null ) === $value ) {
					return false;
				}
				$stored[ $id ][ $key ] = $value;
				return true;
			}
		);
		Functions\when( 'get_post_meta' )->alias(
			static function ( $id, $key ) use ( &$stored ) {
				return $stored[ $id ][ $key ] ?? '';
			}
		);
	}

	public function test_apply_for_post_applies_all_fields_and_returns_updated_list(): void {
		Functions\when( 'wp_update_post' )->justReturn( 1 );
		$this->stub_alt_text_round_trip();
		Functions\when( 'get_current_user_id' )->justReturn( 5 );
		Functions\when( 'user_can' )->justReturn( true );

		$fields = [
			'meta_title'     => 'SEO Title',
			'og_description' => 'OG Description',
			'excerpt'        => 'Short excerpt.',
			'alt_text'       => 'Featured image alt text',
		];

		$result = SeoModule::apply_for_post( 1, $fields );

		$this->assertSame( 1, $result['post_id'] );
		$this->assertContains( 'meta_title', $result['updated'] );
		$this->assertContains( 'og_description', $result['updated'] );
		$this->assertContains( 'excerpt', $result['updated'] );
		$this->assertContains( 'alt_text', $result['updated'] );
	}

	public function test_apply_for_post_skips_alt_text_when_user_cannot_edit_the_attachment(): void {
		Functions\when( 'get_post_thumbnail_id' )->justReturn( 42 );
		Functions\when( 'get_post_type' )->justReturn( 'attachment' );
		$checked = [];
		Functions\when( 'user_can' )->alias(
			static function ( int $user_id, string $capability, int $object_id ) use ( &$checked ): bool {
				$checked[] = [ $user_id, $capability, $object_id ];
				return false;
			}
		);
		Functions\expect( 'update_post_meta' )->never();

		$result = SeoModule::apply_for_post( 1, [ 'alt_text' => 'Alt' ], 9 );

		$this->assertSame( [ [ 9, 'edit_post', 42 ] ], $checked );
		$this->assertSame( [], $result['updated'] );
		$this->assertSame( [ 'alt_text' => 'cannot_edit_image' ], (array) $result['skipped'] );
	}

	public function test_apply_for_post_reports_image_missing_when_thumbnail_is_not_an_attachment(): void {
		Functions\when( 'get_post_thumbnail_id' )->justReturn( 42 );
		Functions\when( 'get_post_type' )->justReturn( false );
		Functions\when( 'get_current_user_id' )->justReturn( 5 );
		Functions\when( 'user_can' )->justReturn( true );
		Functions\expect( 'update_post_meta' )->never();

		$result = SeoModule::apply_for_post( 1, [ 'alt_text' => 'Alt' ] );

		$this->assertSame( [], $result['updated'] );
		$this->assertSame( [ 'alt_text' => 'image_missing' ], (array) $result['skipped'] );
	}

	public function test_apply_for_post_reports_save_failed_when_value_does_not_stick(): void {
		Functions\when( 'get_post_thumbnail_id' )->justReturn( 42 );
		Functions\when( 'get_post_type' )->justReturn( 'attachment' );
		Functions\when( 'get_current_user_id' )->justReturn( 5 );
		Functions\when( 'user_can' )->justReturn( true );
		Functions\when( 'wp_unslash' )->alias( fn( $v ) => $v );
		Functions\when( 'update_post_meta' )->justReturn( true );
		Functions\expect( 'wp_cache_delete' )->once()->with( 42, 'post_meta' )->andReturn( true );
		// Another plugin blanked the value in a hook after it was written.
		Functions\when( 'get_post_meta' )->justReturn( '' );

		$result = SeoModule::apply_for_post( 1, [ 'alt_text' => 'Alt' ] );

		$this->assertSame( [], $result['updated'] );
		$this->assertSame( [ 'alt_text' => 'save_failed' ], (array) $result['skipped'] );
	}

	public function test_apply_for_post_does_not_report_save_failed_when_value_was_already_equal(): void {
		$this->stub_alt_text_round_trip();
		Functions\when( 'get_current_user_id' )->justReturn( 5 );
		Functions\when( 'user_can' )->justReturn( true );

		SeoModule::apply_for_post( 1, [ 'alt_text' => 'Same alt' ] );
		// update_post_meta() returns false the second time because nothing changed.
		$result = SeoModule::apply_for_post( 1, [ 'alt_text' => 'Same alt' ] );

		$this->assertSame( [ 'alt_text' ], $result['updated'] );
		$this->assertSame( [], (array) $result['skipped'] );
	}

	public function test_apply_for_post_keeps_backslashes_in_alt_text(): void {
		$this->stub_alt_text_round_trip();
		Functions\when( 'get_current_user_id' )->justReturn( 5 );
		Functions\when( 'user_can' )->justReturn( true );

		$result = SeoModule::apply_for_post( 1, [ 'alt_text' => 'C:\\\\photos\\\\heron' ] );

		$this->assertSame( [ 'alt_text' ], $result['updated'] );
		$this->assertSame( [], (array) $result['skipped'] );
	}

	public function test_apply_for_post_returns_skipped_as_json_object_when_empty(): void {
		$this->stub_alt_text_round_trip();
		Functions\when( 'get_current_user_id' )->justReturn( 5 );
		Functions\when( 'user_can' )->justReturn( true );

		$result = SeoModule::apply_for_post( 1, [ 'alt_text' => 'Alt' ] );

		$this->assertSame( '{}', json_encode( $result['skipped'] ) );
	}

	public function test_apply_for_post_keeps_updated_list_shape(): void {
		Functions\when( 'wp_update_post' )->justReturn( 1 );
		$this->stub_alt_text_round_trip();
		Functions\when( 'get_current_user_id' )->justReturn( 5 );
		Functions\when( 'user_can' )->justReturn( true );

		$result = SeoModule::apply_for_post(
			7,
			[
				'excerpt'        => 'E',
				'meta_title'     => 'T',
				'og_description' => 'D',
				'alt_text'       => 'A',
			]
		);

		$this->assertSame( 7, $result['post_id'] );
		$this->assertSame( [ 'excerpt', 'meta_title', 'og_description', 'alt_text' ], $result['updated'] );
	}

	public function test_apply_for_post_passes_slashed_values_to_core_functions(): void {
		Functions\when( 'get_post_thumbnail_id' )->justReturn( 0 );
		Functions\when( 'get_current_user_id' )->justReturn( 5 );
		Functions\when( 'user_can' )->justReturn( true );
		$excerpt = '';
		$meta    = [];
		Functions\when( 'wp_update_post' )->alias(
			static function ( array $data ) use ( &$excerpt ): int {
				$excerpt = $data['post_excerpt'];
				return 1;
			}
		);
		Functions\when( 'update_post_meta' )->alias(
			static function ( $id, $key, $value ) use ( &$meta ): bool {
				$meta[ $key ] = $value;
				return true;
			}
		);

		SeoModule::apply_for_post( 1, [ 'excerpt' => 'C:\new', 'meta_title' => 'C:\new', 'alt_text' => 'C:\new' ] );

		$this->assertSame( addslashes( 'C:\new' ), $excerpt );
		$this->assertSame( addslashes( 'C:\new' ), $meta['rank_math_title'] );
		$this->assertSame( addslashes( 'C:\new' ), $meta['_plume_image_alt_brief'] );
	}

	public function test_apply_for_post_keeps_alt_text_on_the_post_when_there_is_no_image(): void {
		Functions\when( 'get_post_thumbnail_id' )->justReturn( 0 );
		Functions\when( 'get_current_user_id' )->justReturn( 5 );
		Functions\expect( 'update_post_meta' )->once()->with( 1, '_plume_image_alt_brief', 'A lake at dawn' );

		$result = SeoModule::apply_for_post( 1, [ 'alt_text' => 'A lake at dawn' ] );

		$this->assertSame( [ 'alt_text' ], $result['updated'] );
	}

	public function test_apply_for_post_skips_null_and_empty_fields(): void {
		$fields = [
			'meta_title'     => null,
			'og_description' => '',
			'excerpt'        => null,
			'alt_text'       => '',
		];

		$result = SeoModule::apply_for_post( 1, $fields );

		$this->assertSame( 1, $result['post_id'] );
		$this->assertSame( [], $result['updated'] );
	}

	/**
	 * Let a person edit the post and its image, but not the listed meta keys.
	 *
	 * @param string[] $refused Keys edit_post_meta is refused for.
	 * @param array[]  $checks  Filled with the user, object and key of every meta check.
	 * @param array    $written Filled with the meta keys that were written.
	 */
	private function stub_field_permissions( array $refused, array &$checks, array &$written ): void {
		Functions\when( 'user_can' )->alias(
			static function ( int $user_id, string $capability, ...$args ) use ( $refused, &$checks ): bool {
				if ( 'edit_post_meta' !== $capability ) {
					return true;
				}
				$checks[] = [ $user_id, $args[0], $args[1] ];
				return ! in_array( $args[1], $refused, true );
			}
		);
		Functions\when( 'update_post_meta' )->alias(
			static function ( $id, $key ) use ( &$written ) {
				$written[] = $key;
				return true;
			}
		);
	}

	/**
	 * @dataProvider seo_keys
	 * @param string   $refused Key the person may not edit.
	 * @param string   $skipped Field that is left out because of it.
	 * @param string[] $written Keys that are still written.
	 */
	public function test_apply_for_post_writes_no_key_of_a_field_when_one_is_refused( string $refused, string $skipped, array $written ): void {
		$checks = [];
		$saved  = [];
		$this->stub_field_permissions( [ $refused ], $checks, $saved );

		$result = SeoModule::apply_for_post(
			1,
			[
				'meta_title'     => 'T',
				'og_description' => 'D',
			],
			9
		);

		$this->assertSame( [ $skipped => 'cannot_edit_field' ], (array) $result['skipped'] );
		$this->assertSame( $written, $saved );
		$this->assertNotContains( $skipped, $result['updated'] );
		$this->assertCount( 1, $result['updated'] );
	}

	public static function seo_keys(): array {
		$title       = [ '_yoast_wpseo_title', 'rank_math_title', '_plume_seo_title' ];
		$description = [ '_yoast_wpseo_metadesc', 'rank_math_description', '_plume_seo_description' ];
		return [
			'Yoast title'           => [ '_yoast_wpseo_title', 'meta_title', $description ],
			'Rank Math title'       => [ 'rank_math_title', 'meta_title', $description ],
			'Yoast description'     => [ '_yoast_wpseo_metadesc', 'og_description', $title ],
			'Rank Math description' => [ 'rank_math_description', 'og_description', $title ],
		];
	}

	public function test_apply_for_post_saves_nowhere_what_the_seo_plugin_refuses(): void {
		$checks = [];
		$saved  = [];
		$slim   = null;
		$this->stub_field_permissions( [], $checks, $saved );
		\Patchwork\redefine( 'Plume\Content\SeoPlugins::save_to_squirrly', static fn() => [ 'meta_title' ] );
		\Patchwork\redefine(
			'Plume\Content\SeoPlugins::save_to_slim_seo',
			static function ( int $post_id, array $fields ) use ( &$slim ): void {
				$slim = $fields;
			}
		);

		$result = SeoModule::apply_for_post(
			1,
			[
				'meta_title'     => 'T',
				'og_description' => 'D',
			],
			9
		);

		$this->assertSame( [ 'meta_title' => 'save_failed' ], (array) $result['skipped'] );
		$this->assertSame( [ 'og_description' ], $result['updated'] );
		$this->assertNotContains( '_plume_seo_title', $saved );
		$this->assertContains( '_plume_seo_description', $saved );
		$this->assertSame( [ 'og_description' => 'D' ], $slim );
	}

	public function test_apply_for_post_checks_fields_against_the_current_user_when_none_is_named(): void {
		$checks = [];
		$saved  = [];
		$this->stub_field_permissions( [], $checks, $saved );

		SeoModule::apply_for_post( 1, [ 'meta_title' => 'T' ] );

		$this->assertSame(
			[
				[ 5, 1, '_yoast_wpseo_title' ],
				[ 5, 1, 'rank_math_title' ],
				[ 5, 1, '_plume_seo_title' ],
			],
			$checks
		);
	}

	public function test_apply_for_post_skips_alt_text_when_the_image_field_is_refused(): void {
		$checks = [];
		$saved  = [];
		$this->stub_field_permissions( [ '_wp_attachment_image_alt' ], $checks, $saved );
		Functions\when( 'get_post_thumbnail_id' )->justReturn( 42 );
		Functions\when( 'get_post_type' )->justReturn( 'attachment' );

		$result = SeoModule::apply_for_post( 1, [ 'alt_text' => 'Alt' ], 9 );

		$this->assertSame( [ 'alt_text' => 'cannot_edit_image' ], (array) $result['skipped'] );
		$this->assertSame( [ [ 9, 42, '_wp_attachment_image_alt' ] ], $checks );
		$this->assertSame( [], $saved );
	}

	public function test_handle_apply_reports_a_refused_field_and_saves_the_rest(): void {
		$checks = [];
		$saved  = [];
		$this->stub_field_permissions( [ 'rank_math_title' ], $checks, $saved );
		Functions\when( 'get_post' )->justReturn( (object) [ 'ID' => 1, 'post_type' => 'post' ] );
		Functions\when( 'current_user_can' )->justReturn( true );

		$request = new \WP_REST_Request( 'POST' );
		$request->set_param( 'post_id', 1 );
		$request->set_param( 'meta_title', 'T' );
		$request->set_param( 'og_description', 'D' );

		$response = SeoModule::handle_apply( $request );

		$this->assertSame( [ 'og_description' ], $response->data['updated'] );
		$this->assertSame( [ 'meta_title' => 'cannot_edit_field' ], (array) $response->data['skipped'] );
		$this->assertSame( [ '_yoast_wpseo_metadesc', 'rank_math_description', '_plume_seo_description' ], $saved );
	}

	// ── credit exhaustion ─────────────────────────────────────────────────────

	/**
	 * Stub WordPress so a keyless, registered site reaches the managed proxy and
	 * the proxy answers 429 (monthly credits exhausted).
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	private function stub_managed_proxy_out_of_credits(): void {
		$post               = new \stdClass();
		$post->ID           = 1;
		$post->post_title   = 'Test';
		$post->post_excerpt = '';
		$post->post_content = 'Content';

		Functions\when( 'get_post' )->justReturn( $post );
		Functions\when( 'get_post_thumbnail_id' )->justReturn( 0 );
		Functions\when( 'wp_strip_all_tags' )->alias( fn( $s ) => $s );
		Functions\when( '__' )->alias( fn( $s ) => $s );
		Functions\when( 'get_option' )->alias(
			static function ( string $key, $default = null ) {
				if ( 'plume_default_provider' === $key ) {
					return 'claude';
				}
				if ( 'plume_provider_settings' === $key ) {
					return [];
				}
				if ( 'plume_site_token' === $key ) {
					return 'site-token';
				}
				return $default;
			}
		);
		Functions\when( 'get_current_user_id' )->justReturn( 1 );
		Functions\when( 'user_can' )->justReturn( true );
		Functions\when( 'get_user_meta' )->justReturn( 'free' );
		Functions\when( 'sanitize_key' )->alias( fn( $v ) => $v );
		Functions\when( 'sanitize_text_field' )->alias( fn( $v ) => $v );
		Functions\when( 'wp_json_encode' )->alias( fn( $v ) => json_encode( $v ) );
		Functions\when( 'is_wp_error' )->alias( fn( $v ) => $v instanceof \WP_Error );
		Functions\when( 'wp_remote_post' )->justReturn(
			[
				'response' => [ 'code' => 429 ],
				'body'     => json_encode( [ 'error' => 'Monthly limit reached' ] ),
			]
		);
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( 429 );
		Functions\when( 'wp_remote_retrieve_body' )->alias( fn( $r ) => $r['body'] );
		// The managed model catalogue and Worker config are cached in transients and
		// fetched over HTTP; an unreachable Worker makes both fall back to constants.
		Functions\when( 'get_transient' )->justReturn( false );
		Functions\when( 'set_transient' )->justReturn( true );
		Functions\when( 'wp_remote_get' )->justReturn( new \WP_Error( 'http_request_failed', 'unreachable' ) );
	}

	/**
	 * Credit exhaustion must keep its own error code so callers can tell it apart
	 * from a generic provider failure.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_generate_for_post_keeps_rate_limit_code_when_credits_are_exhausted(): void {
		$this->stub_managed_proxy_out_of_credits();

		$result = SeoModule::generate_for_post( 1, 1 );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'rate_limit_exceeded', $result->get_error_code() );
	}

	/**
	 * Stub the out-of-credits managed proxy and capture the bodies sent to the Worker.
	 *
	 * @param array<int, array<string, mixed>> $bodies Receives each decoded request body.
	 * @return void
	 */
	private function capture_managed_proxy_bodies( ?array &$bodies ): void {
		$this->stub_managed_proxy_out_of_credits();
		$bodies = [];
		Functions\when( 'wp_remote_post' )->alias(
			function ( $url, $args ) use ( &$bodies ) {
				$bodies[] = json_decode( $args['body'], true );
				return [
					'response' => [ 'code' => 429 ],
					'body'     => json_encode( [ 'error' => 'Monthly limit reached' ] ),
				];
			}
		);
	}

	public function test_generate_for_post_sends_the_surface_with_the_seo_request(): void {
		$this->capture_managed_proxy_bodies( $bodies );

		SeoModule::generate_for_post( 1, 1, 'editor_chat' );
		SeoModule::generate_for_post( 1, 1 );
		SeoModule::generate_for_post( 1, 1, 'bogus' );

		$this->assertCount( 3, $bodies );
		$this->assertSame( 'seo', $bodies[0]['feature'] );
		$this->assertSame( 'editor_chat', $bodies[0]['surface'] ?? null );
		$this->assertArrayNotHasKey( 'surface', $bodies[1], 'The default parameter reports no surface.' );
		$this->assertArrayNotHasKey( 'surface', $bodies[2], 'An unknown value is never sent.' );
	}

	public function test_handle_generate_passes_the_surface_param_on(): void {
		$this->capture_managed_proxy_bodies( $bodies );

		$request = new \WP_REST_Request( 'POST' );
		$request->set_param( 'post_id', 1 );
		$request->set_param( 'surface', 'admin_seo' );
		SeoModule::handle_generate( $request );

		$request = new \WP_REST_Request( 'POST' );
		$request->set_param( 'post_id', 1 );
		$request->set_param( 'surface', [ 'admin_seo' ] );
		SeoModule::handle_generate( $request );

		$this->assertSame( 'admin_seo', $bodies[0]['surface'] ?? null );
		$this->assertArrayNotHasKey( 'surface', $bodies[1] );
	}

	public function test_seo_generate_route_accepts_a_coerced_surface_arg(): void {
		$routes = [];
		Functions\when( 'register_rest_route' )->alias(
			function ( $ns, $route, $options ) use ( &$routes ) {
				$routes[ $route ] = $options;
			}
		);
		Functions\when( '__' )->returnArg();

		SeoModule::register_routes();

		$this->assertSame( \Plume\Telemetry\Surface::rest_arg(), $routes['/seo/generate']['args']['surface'] ?? null );
		$this->assertArrayNotHasKey( 'surface', $routes['/seo/apply']['args'] ?? [] );
	}

	/**
	 * The REST body must carry `code` and `message`: apiFetch rejects with the
	 * parsed body only, so the client cannot see the HTTP status.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_handle_generate_reports_credit_exhaustion_with_code_and_message(): void {
		$this->stub_managed_proxy_out_of_credits();

		$request = new \WP_REST_Request( 'POST' );
		$request->set_param( 'post_id', 1 );

		$response = SeoModule::handle_generate( $request );
		$data     = $response->data;

		$this->assertSame( 429, $response->get_status() );
		$this->assertSame( 'rate_limit_exceeded', $data['code'] );
		$this->assertSame( 'Monthly usage limit reached.', $data['message'] );
		$this->assertSame( $data['message'], $data['error'], 'The legacy `error` key must be kept.' );
	}

	/**
	 * Every error body carries `message` and `code` alongside the legacy `error` key.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_handle_generate_error_body_carries_message_and_code(): void {
		Functions\when( 'get_current_user_id' )->justReturn( 0 );
		Functions\when( 'get_post' )->justReturn( null );
		Functions\when( '__' )->alias( fn( $s ) => $s );

		$request = new \WP_REST_Request( 'POST' );
		$request->set_param( 'post_id', 999 );

		$data = SeoModule::handle_generate( $request )->data;

		$this->assertSame( 'Post not found.', $data['error'] );
		$this->assertSame( 'Post not found.', $data['message'] );
		$this->assertSame( 'not_found', $data['code'] );
	}

	// ── handle_generate error paths ────────────────────────────────────────────

	public function test_handle_generate_returns_404_for_invalid_post_id(): void {
		Functions\when( 'get_current_user_id' )->justReturn( 0 );
		Functions\when( 'get_post' )->justReturn( null );
		Functions\when( '__' )->alias( fn( $s ) => $s );

		$request = new \WP_REST_Request( 'POST' );
		$request->set_param( 'post_id', 999 );

		$response = SeoModule::handle_generate( $request );

		$this->assertInstanceOf( \WP_REST_Response::class, $response );
		$this->assertSame( 404, $response->get_status() );
	}

	public function test_handle_generate_returns_403_when_user_cannot_edit_post(): void {
		$post               = new \stdClass();
		$post->ID           = 1;
		$post->post_title   = 'Test Post';
		$post->post_excerpt = '';
		$post->post_content = 'Content here.';

		Functions\when( 'get_current_user_id' )->justReturn( 1 );
		Functions\when( 'get_post' )->justReturn( $post );
		Functions\when( 'user_can' )->justReturn( false );
		// is_wp_error must recognise the WP_Error returned by generate_for_post.
		Functions\when( 'is_wp_error' )->alias( fn( $v ) => $v instanceof \WP_Error );
		Functions\when( '__' )->alias( fn( $s ) => $s );

		$request = new \WP_REST_Request( 'POST' );
		$request->set_param( 'post_id', 1 );

		$response = SeoModule::handle_generate( $request );

		$this->assertInstanceOf( \WP_REST_Response::class, $response );
		$this->assertSame( 403, $response->get_status() );
	}

	/**
	 * A successful request answers 200. The service counts the credits, so
	 * nothing is counted here.
	 *
	 * @since 1.5.0
	 * @return void
	 */
	public function test_handle_generate_returns_200(): void {
		$post               = new \stdClass();
		$post->ID           = 1;
		$post->post_title   = 'Great Post';
		$post->post_excerpt = '';
		$post->post_content = 'Some content here.';

		Functions\when( 'get_post' )->justReturn( $post );
		Functions\when( 'get_post_thumbnail_id' )->justReturn( 0 );
		Functions\when( 'wp_strip_all_tags' )->alias( fn( $s ) => $s );
		Functions\when( '__' )->alias( fn( $s ) => $s );
		Functions\when( 'get_option' )->alias(
			static function ( string $key, $default = null ) {
				if ( 'plume_default_provider' === $key ) {
					return 'claude';
				}
				if ( 'plume_provider_settings' === $key ) {
					return [];
				}
				// pro_byok is now site-level — routes ClaudeProvider::do_complete() direct.
				if ( 'plume_site_tier' === $key ) {
					return 'pro_byok';
				}
				return $default;
			}
		);
		Functions\when( 'get_current_user_id' )->justReturn( 1 );
		Functions\when( 'user_can' )->justReturn( true );
		Functions\when( 'get_user_meta' )->justReturn( 'pro_byok' );
		Functions\when( 'sanitize_key' )->alias( fn( $v ) => $v );
		Functions\when( 'sanitize_text_field' )->alias( fn( $v ) => $v );
		Functions\when( 'sanitize_textarea_field' )->alias( fn( $v ) => $v );
		Functions\when( 'wp_json_encode' )->alias( fn( $v ) => json_encode( $v ) );
		Functions\when( 'is_wp_error' )->alias( fn( $v ) => $v instanceof \WP_Error );
		$seo_json = json_encode( [
			'meta_title'     => 'SEO Title',
			'og_description' => 'OG Description',
			'excerpt'        => 'Short excerpt.',
			'alt_text'       => 'Alt text for image',
		] );
		Functions\when( 'wp_remote_post' )->justReturn( [
			'response' => [ 'code' => 200 ],
			'body'     => json_encode( [
				'content' => [ [ 'type' => 'text', 'text' => $seo_json ] ],
				'model'   => 'claude-sonnet-4-6',
				'usage'   => [ 'input_tokens' => 100, 'output_tokens' => 50 ],
			] ),
		] );
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( 200 );
		Functions\when( 'wp_remote_retrieve_body' )->alias( fn( $r ) => $r['body'] );

		putenv( 'CLAUDE_API_KEY=sk-ant-test' );

		$request = new \WP_REST_Request( 'POST' );
		$request->set_param( 'post_id', 1 );

		$response = SeoModule::handle_generate( $request );

		putenv( 'CLAUDE_API_KEY=' );

		$this->assertInstanceOf( \WP_REST_Response::class, $response );
		$this->assertSame( 200, $response->get_status() );
		$this->assertArrayHasKey( 'post_id', $response->data );
		$this->assertArrayHasKey( 'tokens_used', $response->data );
		// 100 input + 50 output — logged once by the provider layer only.
		$this->assertSame( 150, $response->data['tokens_used'] );
	}

	// ── handle_apply happy path ────────────────────────────────────────────────

	public function test_handle_apply_saves_meta_fields_and_returns_updated_list(): void {
		$post               = new \stdClass();
		$post->ID           = 1;
		$post->post_title   = 'Test Post';
		$post->post_excerpt = '';
		$post->post_content = 'Content here.';

		Functions\when( 'get_post' )->justReturn( $post );
		Functions\when( 'current_user_can' )->alias( fn( ...$args ) => true );
		Functions\when( 'wp_update_post' )->justReturn( 1 );
		$this->stub_alt_text_round_trip();
		Functions\when( 'get_current_user_id' )->justReturn( 1 );
		Functions\when( 'user_can' )->justReturn( true );
		Functions\when( 'sanitize_text_field' )->alias( fn( $s ) => $s );
		Functions\when( 'sanitize_textarea_field' )->alias( fn( $s ) => $s );
		Functions\when( '__' )->alias( fn( $s ) => $s );

		$request = new \WP_REST_Request( 'POST' );
		$request->set_param( 'post_id', 1 );
		$request->set_param( 'meta_title', 'My SEO Title' );
		$request->set_param( 'og_description', 'An open graph description.' );
		$request->set_param( 'excerpt', 'A short excerpt.' );
		$request->set_param( 'alt_text', 'Descriptive alt text.' );

		$response = SeoModule::handle_apply( $request );

		$this->assertInstanceOf( \WP_REST_Response::class, $response );
		$this->assertSame( 200, $response->get_status() );
		$this->assertContains( 'meta_title', $response->data['updated'] );
		$this->assertContains( 'og_description', $response->data['updated'] );
		$this->assertContains( 'excerpt', $response->data['updated'] );
		$this->assertContains( 'alt_text', $response->data['updated'] );
	}

	public function test_handle_apply_skips_empty_params(): void {
		$post               = new \stdClass();
		$post->ID           = 1;
		$post->post_title   = 'Test Post';
		$post->post_excerpt = '';
		$post->post_content = '';

		Functions\when( 'get_post' )->justReturn( $post );
		Functions\when( 'current_user_can' )->alias( fn( ...$args ) => true );
		Functions\when( '__' )->alias( fn( $s ) => $s );

		$request = new \WP_REST_Request( 'POST' );
		$request->set_param( 'post_id', 1 );
		// No meta_title, og_description, excerpt, or alt_text params set.

		$response = SeoModule::handle_apply( $request );

		$this->assertInstanceOf( \WP_REST_Response::class, $response );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( [], $response->data['updated'] );
	}

	// Note: the SEO route permission_callback no longer checks tier or quota —
	// see Tests\Unit\Modules\Seo\SeoTierGatingTest for the uniform-access coverage.

	// ── register_seo_status_field ──────────────────────────────────────────────

	public function test_register_seo_status_field_registers_field_for_default_post_types(): void {
		// Brain Monkey uses Patchwork to patch functions, but once a class is loaded by the
		// autoloader (which happens during prior tests in the suite), apply_filters() calls
		// from that class can no longer be intercepted at the bytecode level. We therefore
		// test the observable side-effect: register_rest_field() must be called for each
		// post type returned by the filter (default: 'post' and 'page').
		$registered_for = [];

		Functions\when( 'register_rest_field' )->alias(
			function ( $post_type ) use ( &$registered_for ) {
				$registered_for[] = $post_type;
			}
		);

		SeoModule::register_seo_status_field();

		$this->assertContains( 'post', $registered_for );
		$this->assertContains( 'page', $registered_for );
	}
}
