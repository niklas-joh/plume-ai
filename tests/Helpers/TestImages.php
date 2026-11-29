<?php
/**
 * Tiny real images for tests that need a GeneratedImage.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Tests\Helpers;

use Plume\Providers\GeneratedImage;

/**
 * Minimal valid image data; GeneratedImage reads the MIME type from the bytes.
 */
final class TestImages {

	/** A 1×1 PNG, base64-encoded. */
	public const PNG_B64 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAADElEQVR4nGP4DwAAAQEABRjYTgAAAABJRU5ErkJggg==';

	/**
	 * A 1×1 PNG as a GeneratedImage.
	 *
	 * @return GeneratedImage
	 */
	public static function png(): GeneratedImage {
		return GeneratedImage::from_base64( self::PNG_B64, 'test' );
	}

	/**
	 * A 1×1 JPEG, base64-encoded, built with GD.
	 *
	 * @return string
	 */
	public static function jpeg_b64(): string {
		$img = imagecreatetruecolor( 1, 1 );
		ob_start();
		imagejpeg( $img );
		return base64_encode( (string) ob_get_clean() );
	}
}
