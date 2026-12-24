<?php
declare( strict_types=1 );

namespace Plume\Tests\Unit\Modules\Seo;

use Plume\Modules\Seo\ImageMetadata;
use PHPUnit\Framework\TestCase;

/**
 * Tests for the removal of hidden details from an image before it leaves the site.
 */
class ImageMetadataTest extends TestCase {

	private static function segment( int $marker, string $body ): string {
		return "\xFF" . chr( $marker ) . pack( 'n', strlen( $body ) + 2 ) . $body;
	}

	private static function chunk( string $type, string $data ): string {
		return pack( 'N', strlen( $data ) ) . $type . $data . 'CRC!';
	}

	private static function riff_chunk( string $type, string $data ): string {
		return $type . pack( 'V', strlen( $data ) ) . $data . ( strlen( $data ) % 2 ? "\0" : '' );
	}

	private static function webp_file( string $body ): string {
		return 'RIFF' . pack( 'V', 4 + strlen( $body ) ) . 'WEBP' . $body;
	}

	public function test_jpeg_keeps_only_what_draws_the_picture(): void {
		$jfif  = self::segment( 0xE0, "JFIF\0\x01\x02\x01\x00\x48\x00\x48\x00\x00" );
		$icc   = self::segment( 0xE2, "ICC_PROFILE\0colours" );
		$adobe = self::segment( 0xEE, 'Adobe-transform' );
		$table = self::segment( 0xDB, 'quantisation' );
		// Compressed data with a stuffed FF byte and a restart marker in it.
		$scan = self::segment( 0xDA, 'head' ) . "pix\xFF\x00els\xFF\xD0more";

		$source = "\xFF\xD8" . $jfif
			. self::segment( 0xE0, "JFXX\0thumbnail SECRET" )
			. self::segment( 0xE1, "Exif\0\0GPS SECRET" )
			. self::segment( 0xE1, "http://ns.adobe.com/xap/1.0/\0XMP SECRET" )
			. self::segment( 0xE2, "MPF\0SECRET" )
			. $icc
			. self::segment( 0xED, "Photoshop 3.0\0IPTC SECRET" )
			. $adobe
			. self::segment( 0xFE, 'comment SECRET' )
			. $table . "\xFF" . $scan . "\xFF\xD9";

		$this->assertSame( "\xFF\xD8" . $jfif . $icc . $adobe . $table . $scan . "\xFF\xD9", ImageMetadata::strip( 'image/jpeg', $source ) );
	}

	public function test_jpeg_drops_the_preview_in_the_jfif_header(): void {
		$header = "JFIF\0\x01\x02\x01\x00\x48\x00\x48";
		$rest   = self::segment( 0xDA, 'head' ) . "pixels\xFF\xD9";

		$this->assertSame(
			"\xFF\xD8" . self::segment( 0xE0, $header . "\0\0" ) . $rest,
			ImageMetadata::strip( 'image/jpeg', "\xFF\xD8" . self::segment( 0xE0, $header . "\x01\x01SEC" ) . $rest )
		);
	}

	public function test_jpeg_drops_details_between_scans_and_after_the_picture(): void {
		$first  = self::segment( 0xDA, 'one' ) . 'aaaa';
		$second = self::segment( 0xDA, 'two' ) . 'bbbb';
		$source = "\xFF\xD8" . $first . self::segment( 0xFE, 'SECRET' ) . $second . "\xFF\xD9"
			. "\xFF\xD8" . self::segment( 0xE1, 'SECRET' ) . "\xFF\xD9 trailer SECRET";

		$this->assertSame( "\xFF\xD8" . $first . $second . "\xFF\xD9", ImageMetadata::strip( 'image/jpeg', $source ) );
	}

	public function test_png_drops_text_exif_and_time_but_keeps_transparency(): void {
		$signature = "\x89PNG\r\n\x1a\n";
		$picture   = self::chunk( 'IHDR', 'header' ) . self::chunk( 'tRNS', 'clear' );
		$data      = self::chunk( 'IDAT', 'pixels' ) . self::chunk( 'IEND', '' );
		$source    = $signature . $picture
			. self::chunk( 'eXIf', 'SECRET' ) . self::chunk( 'tEXt', 'SECRET' ) . self::chunk( 'zTXt', 'SECRET' )
			. self::chunk( 'iTXt', 'XML:com.adobe.xmp SECRET' ) . self::chunk( 'tIME', 'SECRET' )
			. $data . 'trailing SECRET';

		$this->assertSame( $signature . $picture . $data, ImageMetadata::strip( 'image/png', $source ) );
	}

	public function test_webp_drops_exif_and_xmp_and_says_so_in_its_header(): void {
		$pixels = self::riff_chunk( 'ALPH', 'alpha' ) . self::riff_chunk( 'VP8 ', 'pixels!' );
		// Flags: colour profile 0x20, transparency 0x10, EXIF 0x08, XMP 0x04, animation 0x02.
		$source = self::webp_file(
			self::riff_chunk( 'VP8X', "\x3E\0\0\0sizes!" ) . $pixels
			. self::riff_chunk( 'EXIF', 'SECRET1' ) . self::riff_chunk( 'XMP ', 'SECRET2' )
		) . 'trailing SECRET';

		$this->assertSame(
			self::webp_file( self::riff_chunk( 'VP8X', "\x32\0\0\0sizes!" ) . $pixels ),
			ImageMetadata::strip( 'image/webp', $source )
		);
	}

	/**
	 * @dataProvider unreadable
	 */
	public function test_gives_nothing_back_when_the_bytes_cannot_be_read( string $mime, string $bytes ): void {
		$this->assertNull( ImageMetadata::strip( $mime, $bytes ) );
	}

	public static function unreadable(): array {
		return [
			'another type'                  => [ 'image/gif', 'GIF89a' ],
			'not a JPEG'                    => [ 'image/jpeg', 'PNGBYTES' ],
			'JPEG without an end'           => [ 'image/jpeg', "\xFF\xD8" . self::segment( 0xDA, 'head' ) . 'pixels' ],
			'JPEG segment past the end'     => [ 'image/jpeg', "\xFF\xD8\xFF\xE1\xFF\xFFshort" ],
			'JPEG junk between segments'    => [ 'image/jpeg', "\xFF\xD8junk\xFF\xD9" ],
			'PNG without an end'            => [ 'image/png', "\x89PNG\r\n\x1a\n" . self::chunk( 'IDAT', 'pixels' ) ],
			'PNG chunk past the end'        => [ 'image/png', "\x89PNG\r\n\x1a\n\xFF\xFF\xFF\xFFIDATshort" ],
			'WebP shorter than it says'     => [ 'image/webp', 'RIFF' . pack( 'V', 500 ) . 'WEBPVP8 ' ],
			'WebP chunk past the end'       => [ 'image/webp', self::webp_file( 'VP8 ' . pack( 'V', 500 ) . 'short' ) ],
			'WebP with no picture in it'    => [ 'image/webp', self::webp_file( self::riff_chunk( 'EXIF', 'SECRET' ) ) ],
		];
	}
}
