<?php
declare( strict_types=1 );

namespace Plume\Tests\Unit\Modules\Seo;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Plume\Modules\Seo\SeoImagePayload;
use PHPUnit\Framework\TestCase;

/**
 * Tests for the small local image copy sent with alt text requests (#1155).
 */
class SeoImagePayloadTest extends TestCase {

	/**
	 * Temporary uploads folder for the test.
	 *
	 * @var string
	 */
	private string $uploads;

	/**
	 * Files written by the fake image editor.
	 *
	 * @var string[]
	 */
	private array $editor_files = [];

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		$this->uploads = sys_get_temp_dir() . '/plume-seo-uploads-' . uniqid();
		mkdir( $this->uploads . '/2026/11', 0777, true );

		Functions\when( 'wp_get_upload_dir' )->justReturn( [ 'basedir' => $this->uploads ] );
		Functions\when( 'image_get_intermediate_size' )->justReturn( false );
		Functions\when( 'get_attached_file' )->justReturn( false );
		Functions\when( 'is_wp_error' )->alias( fn( $v ) => $v instanceof \WP_Error );
		Functions\when( 'wp_raise_memory_limit' )->justReturn( '256M' );
		Functions\when( 'wp_tempnam' )->alias(
			function () {
				$tmp                  = tempnam( sys_get_temp_dir(), 'plume-tmp' );
				$this->editor_files[] = $tmp;
				return $tmp;
			}
		);
		Functions\when( 'wp_delete_file' )->alias(
			static function ( $file ) {
				if ( file_exists( $file ) ) {
					unlink( $file );
				}
			}
		);
		Functions\expect( 'wp_remote_get' )->never();
	}

	protected function tearDown(): void {
		foreach ( $this->editor_files as $file ) {
			if ( file_exists( $file ) ) {
				unlink( $file );
			}
		}
		$this->remove_dir( $this->uploads );
		Monkey\tearDown();
		parent::tearDown();
	}

	private function remove_dir( string $dir ): void {
		if ( ! is_dir( $dir ) ) {
			return;
		}
		foreach ( scandir( $dir ) as $entry ) {
			if ( '.' === $entry || '..' === $entry ) {
				continue;
			}
			$path = $dir . '/' . $entry;
			is_dir( $path ) ? $this->remove_dir( $path ) : unlink( $path );
		}
		rmdir( $dir );
	}

	/**
	 * A smallest JPEG around some picture data, with optional segments before the scan.
	 */
	private static function jpeg( string $data, string $segments = '' ): string {
		return "\xFF\xD8" . $segments . "\xFF\xDA\x00\x02" . $data . "\xFF\xD9";
	}

	/**
	 * An EXIF segment that says which way up to show the picture, with a text to look for.
	 */
	private static function exif( int $orientation ): string {
		// One tag (0x0112, a short) in a big endian TIFF block.
		$tiff = "MM\x00\x2A\x00\x00\x00\x08\x00\x01\x01\x12\x00\x03\x00\x00\x00\x01" . pack( 'n', $orientation ) . "\x00\x00\x00\x00\x00\x00SECRETPLACE";
		$body = "Exif\0\0" . $tiff;
		return "\xFF\xE1" . pack( 'n', strlen( $body ) + 2 ) . $body;
	}

	/**
	 * A smallest PNG around some picture data.
	 */
	private static function png( string $data ): string {
		return "\x89PNG\r\n\x1a\n" . pack( 'N', strlen( $data ) ) . 'IDAT' . $data . 'CRC1' . pack( 'N', 0 ) . 'IENDCRC2';
	}

	/**
	 * Point the medium_large size at an uploaded file of the given type.
	 */
	private function medium_large( string $relative, string $bytes, string $mime ): void {
		$path = $this->upload( $relative, $bytes );
		Functions\when( 'image_get_intermediate_size' )->alias(
			fn( $id, $size ) => 'medium_large' === $size ? [ 'path' => $relative ] : false
		);
		$this->stub_mime( [ realpath( $path ) => $mime ] );
	}

	/**
	 * Write a file into the uploads folder and return its absolute path.
	 */
	private function upload( string $relative, string $bytes ): string {
		$path = $this->uploads . '/' . $relative;
		file_put_contents( $path, $bytes );
		return $path;
	}

	/**
	 * Report a MIME type for each path, as wp_get_image_mime() would from the bytes.
	 *
	 * @param array<string, string|false> $by_path Absolute path => MIME type.
	 */
	private function stub_mime( array $by_path ): void {
		Functions\when( 'wp_get_image_mime' )->alias( fn( $file ) => $by_path[ $file ] ?? false );
	}

	/**
	 * Install a fake image editor that writes $outputs in turn, one per save().
	 *
	 * @param string[]            $outputs Bytes written by each save().
	 * @param array<string, int>  $size    Size reported by get_size().
	 * @param array<int, mixed>   $calls   Receives the calls made on the editor.
	 */
	private function stub_editor( array $outputs, array $size, ?array &$calls ): void {
		$calls  = [];
		$editor = new class( $outputs, $size, $calls, $this->editor_files ) {
			public function __construct( private array $outputs, private array $size, private array &$calls, private array &$files ) {}
			public function get_size(): array {
				return $this->size;
			}
			public function resize( $w, $h, $crop ) {
				$this->calls[] = [ 'resize', $w, $h, $crop ];
				return true;
			}
			public function maybe_exif_rotate() {
				$this->calls[] = [ 'rotate' ];
				return false;
			}
			public function set_quality( $q ) {
				$this->calls[] = [ 'quality', $q ];
				return true;
			}
			public function save( $file, $mime ) {
				$this->calls[] = [ 'save', $mime ];
				$path          = $file . '.jpg';
				file_put_contents( $path, array_shift( $this->outputs ) );
				$this->files[] = $path;
				return [
					'path'      => $path,
					'mime-type' => 'image/jpeg',
				];
			}
		};
		Functions\when( 'wp_get_image_editor' )->justReturn( $editor );
	}

	private function assert_no_temp_files_left(): void {
		foreach ( $this->editor_files as $file ) {
			$this->assertFileDoesNotExist( $file );
		}
	}

	public function test_returns_null_when_the_attachment_has_no_file(): void {
		$this->stub_mime( [] );

		$this->assertNull( SeoImagePayload::for_attachment( 5 ) );
	}

	public function test_uses_medium_large_as_is_when_it_is_a_small_jpeg(): void {
		$path = $this->upload( '2026/11/heron-768x512.jpg', self::jpeg( 'JPEGBYTES' ) );
		Functions\when( 'image_get_intermediate_size' )->alias(
			fn( $id, $size ) => 'medium_large' === $size ? [ 'path' => '2026/11/heron-768x512.jpg' ] : false
		);
		$this->stub_mime( [ realpath( $path ) => 'image/jpeg' ] );
		Functions\expect( 'wp_get_image_editor' )->never();

		$this->assertSame(
			[
				'mime'   => 'image/jpeg',
				'base64' => base64_encode( self::jpeg( 'JPEGBYTES' ) ),
			],
			SeoImagePayload::for_attachment( 5 )
		);
	}

	public function test_falls_back_to_medium_and_never_asks_for_large(): void {
		$path  = $this->upload( '2026/11/heron-300x200.png', self::png( 'PNGBYTES' ) );
		$asked = [];
		Functions\when( 'image_get_intermediate_size' )->alias(
			function ( $id, $size ) use ( &$asked ) {
				$asked[] = $size;
				return 'medium' === $size ? [ 'path' => '2026/11/heron-300x200.png' ] : false;
			}
		);
		$this->stub_mime( [ realpath( $path ) => 'image/png' ] );

		$result = SeoImagePayload::for_attachment( 5 );

		$this->assertSame( 'image/png', $result['mime'] ?? null );
		$this->assertSame( [ 'medium_large', 'medium' ], $asked );
	}

	public function test_resizes_the_original_to_768_pixels_when_no_smaller_size_exists(): void {
		$path = $this->upload( '2026/11/heron.jpg', 'BIGJPEG' );
		Functions\when( 'get_attached_file' )->justReturn( $path );
		$this->stub_mime( [ realpath( $path ) => 'image/jpeg' ] );
		$this->stub_editor( [ self::jpeg( 'SMALLJPEG' ) ], [ 'width' => 4000, 'height' => 3000 ], $calls );

		$result = SeoImagePayload::for_attachment( 5 );

		$this->assertSame( base64_encode( self::jpeg( 'SMALLJPEG' ) ), $result['base64'] ?? null );
		$this->assertSame( 'image/jpeg', $result['mime'] );
		$this->assertContains( [ 'resize', 768, 768, false ], $calls );
		$this->assertContains( [ 'quality', 80 ], $calls );
		$this->assert_no_temp_files_left();
	}

	public function test_converts_avif_to_jpeg(): void {
		$path = $this->upload( '2026/11/heron-768x512.avif', 'AVIFBYTES' );
		Functions\when( 'image_get_intermediate_size' )->alias(
			fn( $id, $size ) => 'medium_large' === $size ? [ 'path' => '2026/11/heron-768x512.avif' ] : false
		);
		$this->stub_mime( [ realpath( $path ) => 'image/avif' ] );
		$this->stub_editor( [ self::jpeg( 'JPEGFROMAVIF' ) ], [ 'width' => 768, 'height' => 512 ], $calls );

		$result = SeoImagePayload::for_attachment( 5 );

		$this->assertSame(
			[
				'mime'   => 'image/jpeg',
				'base64' => base64_encode( self::jpeg( 'JPEGFROMAVIF' ) ),
			],
			$result
		);
		$this->assertContains( [ 'save', 'image/jpeg' ], $calls );
		$this->assertNotContains( [ 'resize', 768, 768, false ], $calls, 'An image that already fits is not resized.' );
	}

	public function test_converts_gif_to_jpeg_because_gemini_does_not_take_gif(): void {
		$path = $this->upload( '2026/11/heron.gif', 'GIFBYTES' );
		Functions\when( 'get_attached_file' )->justReturn( $path );
		$this->stub_mime( [ realpath( $path ) => 'image/gif' ] );
		$this->stub_editor( [ self::jpeg( 'JPEGFROMGIF' ) ], [ 'width' => 400, 'height' => 300 ], $calls );

		$this->assertSame( 'image/jpeg', SeoImagePayload::for_attachment( 5 )['mime'] ?? null );
	}

	public function test_returns_null_for_svg(): void {
		$path = $this->upload( '2026/11/logo.svg', '<svg xmlns="http://www.w3.org/2000/svg"/>' );
		Functions\when( 'get_attached_file' )->justReturn( $path );
		$this->stub_mime( [ realpath( $path ) => 'image/svg+xml' ] );
		Functions\expect( 'wp_get_image_editor' )->never();

		$this->assertNull( SeoImagePayload::for_attachment( 5 ) );
	}

	public function test_returns_null_when_the_bytes_are_not_an_image(): void {
		$path = $this->upload( '2026/11/notes.jpg', 'just some text' );
		Functions\when( 'get_attached_file' )->justReturn( $path );
		$this->stub_mime( [ realpath( $path ) => false ] );
		Functions\expect( 'wp_get_image_editor' )->never();

		$this->assertNull( SeoImagePayload::for_attachment( 5 ) );
	}

	public function test_returns_null_when_the_file_is_outside_the_uploads_folder(): void {
		$outside = tempnam( sys_get_temp_dir(), 'plume-outside' );
		file_put_contents( $outside, self::jpeg( 'JPEGBYTES' ) );
		$this->editor_files[] = $outside;
		Functions\when( 'get_attached_file' )->justReturn( $this->uploads . '/../' . basename( $outside ) );
		$this->stub_mime( [ realpath( $outside ) => 'image/jpeg' ] );

		$this->assertNull( SeoImagePayload::for_attachment( 5 ) );
	}

	public function test_returns_null_for_a_sibling_folder_that_shares_the_uploads_prefix(): void {
		$sibling = $this->uploads . '-private';
		mkdir( $sibling );
		file_put_contents( $sibling . '/secret.jpg', self::jpeg( 'JPEGBYTES' ) );
		Functions\when( 'get_attached_file' )->justReturn( $sibling . '/secret.jpg' );
		$this->stub_mime( [ realpath( $sibling . '/secret.jpg' ) => 'image/jpeg' ] );

		$result = SeoImagePayload::for_attachment( 5 );
		$this->remove_dir( $sibling );

		$this->assertNull( $result );
	}

	public function test_returns_null_when_the_image_editor_fails(): void {
		$path = $this->upload( '2026/11/heron.jpg', 'BIGJPEG' );
		Functions\when( 'get_attached_file' )->justReturn( $path );
		$this->stub_mime( [ realpath( $path ) => 'image/jpeg' ] );
		Functions\when( 'wp_get_image_editor' )->justReturn( new \WP_Error( 'image_no_editor', 'No editor' ) );

		$this->assertNull( SeoImagePayload::for_attachment( 5 ) );
	}

	public function test_re_encodes_at_lower_quality_when_over_the_byte_cap(): void {
		$path = $this->upload( '2026/11/heron-768x2000.jpg', str_repeat( 'x', SeoImagePayload::MAX_BYTES + 1 ) );
		Functions\when( 'image_get_intermediate_size' )->alias(
			fn( $id, $size ) => 'medium_large' === $size ? [ 'path' => '2026/11/heron-768x2000.jpg' ] : false
		);
		$this->stub_mime( [ realpath( $path ) => 'image/jpeg' ] );
		$this->stub_editor( [ self::jpeg( str_repeat( 'y', SeoImagePayload::MAX_BYTES + 1 ) ), self::jpeg( 'SMALLER' ) ], [ 'width' => 768, 'height' => 2000 ], $calls );

		$result = SeoImagePayload::for_attachment( 5 );

		$this->assertSame( base64_encode( self::jpeg( 'SMALLER' ) ), $result['base64'] ?? null );
		$this->assertContains( [ 'quality', 60 ], $calls );
		$this->assert_no_temp_files_left();
	}

	public function test_returns_null_when_still_over_the_byte_cap_after_the_second_encode(): void {
		$path = $this->upload( '2026/11/heron.jpg', 'BIGJPEG' );
		Functions\when( 'get_attached_file' )->justReturn( $path );
		$this->stub_mime( [ realpath( $path ) => 'image/jpeg' ] );
		$too_big = self::jpeg( str_repeat( 'z', SeoImagePayload::MAX_BYTES + 1 ) );
		$this->stub_editor( [ $too_big, $too_big ], [ 'width' => 4000, 'height' => 3000 ], $calls );

		$this->assertNull( SeoImagePayload::for_attachment( 5 ) );
		$this->assert_no_temp_files_left();
	}

	public function test_deletes_temp_files_when_the_editor_throws_while_saving(): void {
		$path = $this->upload( '2026/11/heron.jpg', 'BIGJPEG' );
		Functions\when( 'get_attached_file' )->justReturn( $path );
		$this->stub_mime( [ realpath( $path ) => 'image/jpeg' ] );
		$editor = new class() {
			public function get_size(): array {
				return [ 'width' => 4000, 'height' => 3000 ];
			}
			public function resize( $w, $h, $crop ) {
				return true;
			}
			public function maybe_exif_rotate() {
				return false;
			}
			public function set_quality( $q ) {
				return true;
			}
			public function save( $file, $mime ) {
				throw new \RuntimeException( 'Out of memory' );
			}
		};
		Functions\when( 'wp_get_image_editor' )->justReturn( $editor );

		$this->assertNull( SeoImagePayload::for_attachment( 5 ) );
		$this->assert_no_temp_files_left();
	}

	public function test_sends_a_smaller_size_without_its_hidden_details(): void {
		$this->medium_large( '2026/11/heron-768x512.jpg', self::jpeg( 'PIXELS', self::exif( 1 ) ), 'image/jpeg' );
		Functions\expect( 'wp_get_image_editor' )->never();

		$this->assertSame( base64_encode( self::jpeg( 'PIXELS' ) ), SeoImagePayload::for_attachment( 5 )['base64'] ?? null );
	}

	public function test_has_the_editor_turn_a_sideways_jpeg_before_its_tag_is_removed(): void {
		$this->medium_large( '2026/11/heron-768x512.jpg', self::jpeg( 'SIDEWAYS', self::exif( 6 ) ), 'image/jpeg' );
		// The editor's copy still carries the profile, as Imagick's does.
		$this->stub_editor( [ self::jpeg( 'UPRIGHT', self::exif( 1 ) ) ], [ 'width' => 768, 'height' => 512 ], $calls );

		$result = SeoImagePayload::for_attachment( 5 );

		$this->assertSame( base64_encode( self::jpeg( 'UPRIGHT' ) ), $result['base64'] ?? null );
		$this->assertContains( [ 'rotate' ], $calls );
	}

	public function test_makes_a_fresh_copy_of_a_smaller_size_it_cannot_read(): void {
		$this->medium_large( '2026/11/heron-768x512.jpg', 'NOT A JPEG AFTER ALL', 'image/jpeg' );
		$this->stub_editor( [ self::jpeg( 'FRESH' ) ], [ 'width' => 768, 'height' => 512 ], $calls );

		$this->assertSame( base64_encode( self::jpeg( 'FRESH' ) ), SeoImagePayload::for_attachment( 5 )['base64'] ?? null );
	}

	public function test_sends_no_picture_when_the_editor_copy_cannot_be_read(): void {
		$path = $this->upload( '2026/11/heron.jpg', 'BIGJPEG' );
		Functions\when( 'get_attached_file' )->justReturn( $path );
		$this->stub_mime( [ realpath( $path ) => 'image/jpeg' ] );
		$this->stub_editor( [ 'RIFF....WEBP' ], [ 'width' => 400, 'height' => 300 ], $calls );

		$this->assertNull( SeoImagePayload::for_attachment( 5 ) );
		$this->assert_no_temp_files_left();
	}

	public function test_sends_no_picture_when_it_cannot_be_turned_upright(): void {
		$this->medium_large( '2026/11/heron-768x512.jpg', self::jpeg( 'SIDEWAYS', self::exif( 6 ) ), 'image/jpeg' );
		$editor = new class() {
			public function get_size(): array {
				return [ 'width' => 768, 'height' => 512 ];
			}
			public function maybe_exif_rotate() {
				return new \WP_Error( 'image_rotate_error', 'No rotate' );
			}
		};
		Functions\when( 'wp_get_image_editor' )->justReturn( $editor );

		$this->assertNull( SeoImagePayload::for_attachment( 5 ) );
	}
}
