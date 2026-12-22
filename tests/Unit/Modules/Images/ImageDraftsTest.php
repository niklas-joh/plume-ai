<?php
/**
 * Tests for the image draft store.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Tests\Unit\Modules\Images;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use Plume\Modules\Images\ImageDrafts;
use Plume\Tests\Helpers\TestImages;

/**
 * Drafts live outside the media library until promoted, and belong to one user.
 */
class ImageDraftsTest extends TestCase {

	/** @var string Throwaway uploads base directory. */
	private string $uploads = '';

	/** @var array<string, mixed> In-memory transients. */
	private array $transients = [];

	/** @var string[] Placeholder wp-admin include files created for this test. */
	private array $created = [];

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();

		$this->uploads = sys_get_temp_dir() . '/plume-drafts-test-' . uniqid();
		$uploads       = $this->uploads;
		Functions\when( 'wp_upload_dir' )->alias(
			static fn() => [
				'basedir' => $uploads,
				'baseurl' => 'https://example.test/uploads',
				'error'   => false,
			]
		);
		Functions\when( 'wp_mkdir_p' )->alias( static fn( string $d ): bool => is_dir( $d ) || mkdir( $d, 0777, true ) );
		Functions\when( 'wp_generate_password' )->alias( static fn(): string => bin2hex( random_bytes( 16 ) ) );
		Functions\when( 'untrailingslashit' )->alias( static fn( string $v ): string => rtrim( $v, '/' ) );
		Functions\when( 'set_transient' )->alias(
			function ( string $k, $v ): bool {
				$this->transients[ $k ] = $v;
				return true;
			}
		);
		Functions\when( 'get_transient' )->alias( fn( string $k ) => $this->transients[ $k ] ?? false );
		Functions\when( 'delete_transient' )->alias(
			function ( string $k ): bool {
				unset( $this->transients[ $k ] );
				return true;
			}
		);
		Functions\when( 'wp_delete_file' )->alias( static fn( string $f ) => is_file( $f ) && unlink( $f ) );
		Functions\when( 'wp_next_scheduled' )->justReturn( false );
		Functions\when( 'sanitize_file_name' )->returnArg();
		Functions\when( 'sanitize_textarea_field' )->returnArg();
		Functions\when( 'sanitize_title' )->alias(
			static fn( string $v ): string => trim( (string) preg_replace( '/[^a-z0-9]+/', '-', strtolower( $v ) ), '-' )
		);
		Functions\when( '__' )->returnArg();
	}

	protected function tearDown(): void {
		foreach ( (array) glob( $this->uploads . '/plume-drafts/*' ) as $file ) {
			unlink( (string) $file );
		}
		foreach ( [ $this->uploads . '/plume-drafts', $this->uploads ] as $d ) {
			if ( is_dir( $d ) ) {
				rmdir( $d );
			}
		}
		foreach ( array_reverse( $this->created ) as $path ) {
			is_dir( $path ) ? rmdir( $path ) : unlink( $path );
		}
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_create_writes_file_transient_index_and_schedules_purge(): void {
		Functions\expect( 'wp_schedule_event' )->once()->with( \Mockery::type( 'int' ), 'daily', ImageDrafts::CRON_HOOK );

		$draft = ImageDrafts::create( TestImages::png(), 7, 12, 'a lake' );

		$this->assertTrue( ImageDrafts::is_valid_id( $draft['draft_id'] ) );
		$this->assertSame( "https://example.test/uploads/plume-drafts/{$draft['draft_id']}.png", $draft['url'] );
		$this->assertFileExists( $this->uploads . "/plume-drafts/{$draft['draft_id']}.png" );
		$this->assertFileExists( $this->uploads . '/plume-drafts/index.php' );
		$stored = $this->transients[ ImageDrafts::TRANSIENT_PREFIX . $draft['draft_id'] ];
		$this->assertSame( 7, $stored['user_id'] );
		$this->assertSame( 12, $stored['post_id'] );
		$this->assertSame( "{$draft['draft_id']}.png", $stored['file'] );
	}

	public function test_get_returns_the_draft_only_to_its_owner(): void {
		Functions\when( 'wp_schedule_event' )->justReturn( true );
		$draft = ImageDrafts::create( TestImages::png(), 7, 12, 'a lake' );

		$own = ImageDrafts::get( $draft['draft_id'], 7 );
		$this->assertNotNull( $own );
		$this->assertSame( 'png', $own['ext'] );
		$this->assertSame( 12, $own['post_id'] );
		$this->assertSame( 'a lake', $own['prompt'] );

		$this->assertNull( ImageDrafts::get( $draft['draft_id'], 8 ) );
		$this->assertNull( ImageDrafts::get( $draft['draft_id'], 0 ) );
	}

	public function test_get_rejects_malformed_ids_before_touching_storage(): void {
		Functions\expect( 'get_transient' )->never();

		foreach ( [ '../../wp-config', 'ABCDEFabcdef0123456789abcdef0123', str_repeat( 'a', 31 ), '' ] as $id ) {
			$this->assertNull( ImageDrafts::get( $id, 7 ) );
		}
	}

	public function test_get_ignores_a_tampered_file_name_in_the_transient(): void {
		Functions\when( 'wp_schedule_event' )->justReturn( true );
		$draft = ImageDrafts::create( TestImages::png(), 7, 0, 'p' );
		$this->transients[ ImageDrafts::TRANSIENT_PREFIX . $draft['draft_id'] ]['file'] = '../../evil.php';

		$found = ImageDrafts::get( $draft['draft_id'], 7 );

		$this->assertNotNull( $found );
		$this->assertSame( $this->uploads . "/plume-drafts/{$draft['draft_id']}.png", $found['path'] );
	}

	public function test_discard_deletes_only_the_owners_drafts(): void {
		Functions\when( 'wp_schedule_event' )->justReturn( true );
		$mine   = ImageDrafts::create( TestImages::png(), 7, 0, 'p' );
		$theirs = ImageDrafts::create( TestImages::png(), 8, 0, 'p' );

		$deleted = ImageDrafts::discard( [ $mine['draft_id'], $theirs['draft_id'], 'nonsense', 42 ], 7 );

		$this->assertSame( 1, $deleted );
		$this->assertFileDoesNotExist( $this->uploads . "/plume-drafts/{$mine['draft_id']}.png" );
		$this->assertFileExists( $this->uploads . "/plume-drafts/{$theirs['draft_id']}.png" );
		$this->assertArrayNotHasKey( ImageDrafts::TRANSIENT_PREFIX . $mine['draft_id'], $this->transients );
	}

	public function test_promote_sideloads_a_copy_with_metadata_and_removes_the_draft(): void {
		$this->stub_admin_includes();
		Functions\when( 'wp_schedule_event' )->justReturn( true );
		Functions\when( 'is_wp_error' )->justReturn( false );
		Functions\when( 'wp_tempnam' )->alias( static fn(): string => (string) tempnam( sys_get_temp_dir(), 'plume_test_' ) );
		$draft = ImageDrafts::get( ImageDrafts::create( TestImages::png(), 7, 12, 'a lake at dawn \o/' )['draft_id'], 7 );

		$sideload = [];
		Functions\when( 'media_handle_sideload' )->alias(
			static function ( array $file, int $post_id, string $title, array $data ) use ( &$sideload ): int {
				$sideload = [
					'name'    => $file['name'],
					'bytes'   => (string) file_get_contents( $file['tmp_name'] ),
					'post_id' => $post_id,
					'title'   => $title,
					'data'    => $data,
				];
				return 99;
			}
		);
		$meta = [];
		Functions\when( 'update_post_meta' )->alias(
			static function ( int $id, string $key, $value ) use ( &$meta ): bool {
				$meta[ $key ] = [ $id, $value ];
				return true;
			}
		);

		$id = ImageDrafts::promote( $draft, 12, 'lake-at-dawn', 'Lake at dawn \o/', 'A calm lake at dawn \o/', 'a lake at dawn \o/' );

		$this->assertSame( 99, $id );
		$this->assertSame( 'lake-at-dawn.png', $sideload['name'] );
		$this->assertSame( base64_decode( TestImages::PNG_B64 ), $sideload['bytes'] );
		$this->assertSame( 12, $sideload['post_id'] );
		$this->assertSame( addslashes( 'Lake at dawn \o/' ), $sideload['title'] );
		$this->assertSame( [ 'post_content' => addslashes( 'a lake at dawn \o/' ) ], $sideload['data'] );
		$this->assertSame( [ 99, addslashes( 'A calm lake at dawn \o/' ) ], $meta['_wp_attachment_image_alt'], 'Slashed, because core unslashes it.' );
		$this->assertSame( [ 99, addslashes( 'a lake at dawn \o/' ) ], $meta['_plume_prompt'] );
		$this->assertFileDoesNotExist( $draft['path'] );
	}

	public function test_promote_keeps_the_draft_when_saving_fails(): void {
		$this->stub_admin_includes();
		Functions\when( 'wp_schedule_event' )->justReturn( true );
		Functions\when( 'is_wp_error' )->alias( static fn( $v ): bool => $v instanceof \WP_Error );
		Functions\when( 'wp_tempnam' )->alias( static fn(): string => (string) tempnam( sys_get_temp_dir(), 'plume_test_' ) );
		Functions\when( 'media_handle_sideload' )->justReturn( new \WP_Error( 'upload_error', 'disk full' ) );
		Functions\expect( 'update_post_meta' )->never();
		$draft = ImageDrafts::get( ImageDrafts::create( TestImages::png(), 7, 12, 'p' )['draft_id'], 7 );

		$result = ImageDrafts::promote( $draft, 12, 'x', 'x', 'x', 'p' );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertFileExists( $draft['path'] );
	}

	public function test_filename_is_built_from_alt_text_then_post_title(): void {
		$this->assertSame( 'calm-lake-at-dawn-with-a-wooden-cabin', ImageDrafts::filename_for( 'Calm lake at dawn, with a wooden cabin!', 'Post' ) );
		$this->assertSame( 'my-post-title', ImageDrafts::filename_for( '', 'My post title' ) );
		$this->assertSame( 'featured-image', ImageDrafts::filename_for( '', '' ) );

		$long = ImageDrafts::filename_for( str_repeat( 'mountain lake ', 10 ), '' );
		$this->assertLessThanOrEqual( 60, strlen( $long ) );
		$this->assertStringEndsNotWith( '-', $long );
		$this->assertMatchesRegularExpression( '/(mountain|lake)$/', $long );
	}

	public function test_purge_deletes_only_drafts_older_than_a_day(): void {
		Functions\when( 'wp_schedule_event' )->justReturn( true );
		$old   = ImageDrafts::create( TestImages::png(), 7, 0, 'p' );
		$fresh = ImageDrafts::create( TestImages::png(), 7, 0, 'p' );
		touch( $this->uploads . "/plume-drafts/{$old['draft_id']}.png", time() - DAY_IN_SECONDS - 60 );

		ImageDrafts::purge_expired();

		$this->assertFileDoesNotExist( $this->uploads . "/plume-drafts/{$old['draft_id']}.png" );
		$this->assertFileExists( $this->uploads . "/plume-drafts/{$fresh['draft_id']}.png" );
		$this->assertFileExists( $this->uploads . '/plume-drafts/index.php' );
	}

	/**
	 * Empty placeholders for the wp-admin files promote() requires.
	 */
	private function stub_admin_includes(): void {
		$dir = ABSPATH . 'wp-admin/includes';
		foreach ( [ ABSPATH . 'wp-admin', $dir ] as $d ) {
			if ( ! is_dir( $d ) ) {
				mkdir( $d );
				$this->created[] = $d;
			}
		}
		foreach ( [ 'media', 'file', 'image' ] as $name ) {
			$file = "{$dir}/{$name}.php";
			if ( ! file_exists( $file ) ) {
				file_put_contents( $file, "<?php\n" );
				$this->created[] = $file;
			}
		}
	}
}
