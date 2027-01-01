<?php
/**
 * Removes hidden details from an image file before it leaves the site.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Modules\Seo;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Lossless removal of EXIF (including GPS), IPTC, XMP and comments from JPEG, PNG and WebP.
 *
 * Image editors differ in what they keep (Imagick keeps these profiles when it
 * resizes), so this works on the file's own structure. Only the parts needed to
 * draw the picture are kept: the pixels are not touched.
 *
 * @since 2.7.0
 */
final class ImageMetadata {

	/**
	 * PNG chunks needed to draw the picture, with its colours, transparency and animation.
	 *
	 * @since 2.7.0
	 */
	private const PNG_CHUNKS = [ 'IHDR', 'PLTE', 'IDAT', 'IEND', 'tRNS', 'cHRM', 'gAMA', 'iCCP', 'sBIT', 'sRGB', 'cICP', 'bKGD', 'pHYs', 'acTL', 'fcTL', 'fdAT' ];

	/**
	 * WebP chunks needed to draw the picture.
	 *
	 * @since 2.7.0
	 */
	private const WEBP_CHUNKS = [ 'VP8 ', 'VP8L', 'VP8X', 'ALPH', 'ANIM', 'ANMF', 'ICCP' ];

	/**
	 * Copy an image without its hidden details.
	 *
	 * @since 2.7.0
	 * @param string $mime  MIME type of the image.
	 * @param string $bytes Raw image bytes.
	 * @return string|null Null when the bytes cannot be read as that type, so nothing unchecked is sent.
	 */
	public static function strip( string $mime, string $bytes ): ?string {
		return match ( $mime ) {
			'image/jpeg' => self::jpeg( $bytes ),
			'image/png'  => self::png( $bytes ),
			'image/webp' => self::webp( $bytes ),
			default      => null,
		};
	}

	/**
	 * Whether a JPEG is stored sideways or mirrored, with only a tag saying how to show it.
	 *
	 * Removing the tag would leave the picture the wrong way up, so such a file
	 * is rotated by the image editor first.
	 *
	 * @since 2.7.0
	 * @since NEXT_VERSION Moved from SeoImagePayload, for BackgroundRemoval too.
	 * @param string $path Absolute path of the image.
	 * @param string $mime MIME type of the image.
	 * @return bool
	 */
	public static function is_turned( string $path, string $mime ): bool {
		if ( 'image/jpeg' !== $mime || ! function_exists( 'exif_read_data' ) ) {
			return false;
		}

		$exif = @exif_read_data( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Damaged EXIF data raises warnings, as core allows for too.
		return is_array( $exif ) && (int) ( $exif['Orientation'] ?? 1 ) > 1;
	}

	/**
	 * Keep a JPEG's picture segments up to the first end of image marker.
	 *
	 * Anything after that marker (extra pictures, vendor trailers) is dropped.
	 *
	 * @since 2.7.0
	 * @param string $bytes Raw JPEG bytes.
	 * @return string|null
	 */
	private static function jpeg( string $bytes ): ?string {
		if ( ! str_starts_with( $bytes, "\xFF\xD8" ) ) {
			return null;
		}

		$length = strlen( $bytes );
		$out    = "\xFF\xD8";
		$at     = 2;

		while ( $at + 1 < $length && "\xFF" === $bytes[ $at ] ) {
			$marker = ord( $bytes[ $at + 1 ] );

			if ( 0xD9 === $marker ) {
				return $out . "\xFF\xD9";
			}
			if ( 0xFF === $marker ) { // Fill byte before a marker.
				++$at;
				continue;
			}
			if ( $at + 4 > $length ) {
				return null;
			}

			$size = ( ord( $bytes[ $at + 2 ] ) << 8 ) + ord( $bytes[ $at + 3 ] );
			if ( $size < 2 || $at + 2 + $size > $length ) {
				return null;
			}

			$segment = substr( $bytes, $at, 2 + $size );
			$at     += 2 + $size;
			if ( self::is_picture_segment( $marker, $segment ) ) {
				$out .= 0xE0 === $marker ? self::without_thumbnail( $segment ) : $segment;
			}

			// A scan is followed by compressed data, which runs to the next real marker.
			if ( 0xDA === $marker ) {
				if ( 1 !== preg_match( '/\xFF[^\x00\xD0-\xD7\xFF]/', $bytes, $next, PREG_OFFSET_CAPTURE, $at ) ) {
					return null;
				}
				$out .= substr( $bytes, $at, $next[0][1] - $at );
				$at   = $next[0][1];
			}
		}

		return null;
	}

	/**
	 * Whether a JPEG segment is needed to draw the picture.
	 *
	 * Of the application segments only the JFIF header, the colour profile and
	 * Adobe's colour transform are needed. Comments are never needed.
	 *
	 * @since 2.7.0
	 * @param int    $marker  Marker byte.
	 * @param string $segment Whole segment, marker included.
	 * @return bool
	 */
	private static function is_picture_segment( int $marker, string $segment ): bool {
		if ( $marker >= 0xE0 && $marker <= 0xEF ) {
			return ( 0xE0 === $marker && "JFIF\0" === substr( $segment, 4, 5 ) )
				|| ( 0xE2 === $marker && "ICC_PROFILE\0" === substr( $segment, 4, 12 ) )
				|| ( 0xEE === $marker && 'Adobe' === substr( $segment, 4, 5 ) );
		}

		return 0xFE !== $marker;
	}

	/**
	 * A JFIF header can hold a small preview, which may show what was since cropped out.
	 *
	 * @since 2.7.0
	 * @param string $segment Whole JFIF segment, marker included.
	 * @return string The same header with an empty preview.
	 */
	private static function without_thumbnail( string $segment ): string {
		// Marker, length of 16, then name, version and pixel density, then a preview of 0 by 0.
		return "\xFF\xE0\x00\x10" . str_pad( substr( $segment, 4, 12 ), 14, "\0" );
	}

	/**
	 * Keep a PNG's picture chunks.
	 *
	 * @since 2.7.0
	 * @param string $bytes Raw PNG bytes.
	 * @return string|null
	 */
	private static function png( string $bytes ): ?string {
		if ( ! str_starts_with( $bytes, "\x89PNG\r\n\x1a\n" ) ) {
			return null;
		}

		$length = strlen( $bytes );
		$out    = substr( $bytes, 0, 8 );
		$at     = 8;

		// A chunk is its data length, type, data and checksum.
		while ( $at + 12 <= $length ) {
			$size = (int) hexdec( bin2hex( substr( $bytes, $at, 4 ) ) );
			$type = substr( $bytes, $at + 4, 4 );
			if ( $size < 0 || $at + 12 + $size > $length ) { // Negative: over 2 GB on 32-bit PHP.
				return null;
			}
			if ( in_array( $type, self::PNG_CHUNKS, true ) ) {
				$out .= substr( $bytes, $at, 12 + $size );
			}
			if ( 'IEND' === $type ) {
				return $out;
			}
			$at += 12 + $size;
		}

		return null;
	}

	/**
	 * Keep a WebP's picture chunks and rewrite the container around them.
	 *
	 * @since 2.7.0
	 * @param string $bytes Raw WebP bytes.
	 * @return string|null
	 */
	private static function webp( string $bytes ): ?string {
		if ( 'RIFF' !== substr( $bytes, 0, 4 ) || 'WEBP' !== substr( $bytes, 8, 4 ) ) {
			return null;
		}

		// Sizes are little endian. Bytes past the declared size are not part of the picture.
		$end = 8 + (int) hexdec( bin2hex( strrev( substr( $bytes, 4, 4 ) ) ) );
		if ( $end > strlen( $bytes ) ) {
			return null;
		}

		$body = '';
		$at   = 12;
		while ( $at + 8 <= $end ) {
			$type = substr( $bytes, $at, 4 );
			$size = (int) hexdec( bin2hex( strrev( substr( $bytes, $at + 4, 4 ) ) ) );
			if ( $size < 0 || $at + 8 + $size > $end ) {
				return null;
			}
			$padded = 8 + $size + ( $size % 2 );
			if ( in_array( $type, self::WEBP_CHUNKS, true ) ) {
				$chunk = substr( $bytes, $at, $padded );
				if ( 'VP8X' === $type && $size > 0 ) {
					// Clear "has EXIF" (0x08) and "has XMP" (0x04). The values are those in libwebp's mux_types.h:
					// 0x10 is transparency and 0x02 animation, which must stay.
					$chunk[8] = chr( ord( $chunk[8] ) & ~0x0C );
				}
				$body .= $chunk;
			}
			$at += $padded;
		}

		return '' === $body ? null : 'RIFF' . pack( 'V', 4 + strlen( $body ) ) . 'WEBP' . $body;
	}
}
