<?php
/**
 * Small local copy of a featured image for AI alt text requests.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Modules\Seo;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Makes a small, safe copy of an image attachment to send to an AI provider.
 *
 * The image is always read from the local uploads folder, never fetched by URL:
 * providers cannot reach local sites or private uploads, and the file on disk is
 * the only source we can check before sending it. Hidden details such as the
 * place a photo was taken are removed from the copy.
 *
 * @since 2.4.0
 */
final class SeoImagePayload {

	/**
	 * Largest copy sent, in raw bytes. About 400 KB after base64, well under the
	 * managed service's 1 MB request limit, leaving room for the prompt.
	 *
	 * @since 2.4.0
	 */
	public const MAX_BYTES = 307200;

	/**
	 * Longest edge of a resized copy, in pixels.
	 *
	 * @since 2.4.0
	 */
	public const MAX_EDGE = 768;

	/**
	 * Formats every supported provider accepts as they are. GIF is not here because
	 * Gemini does not take it, so it is converted like AVIF or HEIC.
	 *
	 * @since 2.4.0
	 */
	private const SEND_AS_IS = [ 'image/jpeg', 'image/png', 'image/webp' ];

	/**
	 * JPEG quality for the first encode, then the one retry when still too large.
	 *
	 * @since 2.4.0
	 */
	private const QUALITIES = [ 80, 60 ];

	/**
	 * Make a small local copy of an image attachment for an AI request.
	 *
	 * @since 2.4.0
	 * @param int $attachment_id Attachment to copy.
	 * @return array{mime:string, base64:string}|null Null when no usable copy can be made.
	 */
	public static function for_attachment( int $attachment_id ): ?array {
		try {
			$uploads = \wp_get_upload_dir();
			$base    = realpath( (string) ( $uploads['basedir'] ?? '' ) );
			if ( false === $base ) {
				return null;
			}

			[ $path, $is_resized_size ] = self::pick_file( $attachment_id, (string) $uploads['basedir'] );
			$real                       = '' !== $path ? realpath( $path ) : false;
			// A tampered _wp_attached_file must not send another local file to a provider.
			if ( false === $real || ! str_starts_with( $real, $base . DIRECTORY_SEPARATOR ) ) {
				return null;
			}

			$mime = \wp_get_image_mime( $real );
			if ( ! is_string( $mime ) || ! str_starts_with( $mime, 'image/' ) || 'image/svg+xml' === $mime ) {
				return null;
			}

			if ( $is_resized_size && in_array( $mime, self::SEND_AS_IS, true ) && (int) filesize( $real ) <= self::MAX_BYTES && ! self::is_turned( $real, $mime ) ) {
				$bytes = file_get_contents( $real ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local file inside uploads, checked above.
				if ( false === $bytes ) {
					return null;
				}
				// A file the parser cannot read is left for the image editor to copy.
				$clean = ImageMetadata::strip( $mime, $bytes );
				if ( null !== $clean ) {
					return self::payload( $mime, $clean );
				}
			}

			foreach ( self::QUALITIES as $quality ) {
				$encoded = self::encode( $real, $quality );
				if ( null === $encoded ) {
					return null;
				}
				if ( strlen( $encoded['bytes'] ) <= self::MAX_BYTES ) {
					return self::payload( $encoded['mime'], $encoded['bytes'] );
				}
			}
		} catch ( \Throwable $e ) {
			// Memory or image library errors fall back to alt text from the post.
			return null;
		}

		return null;
	}

	/**
	 * Pick the file to copy: a size no wider than 768 px, else the original.
	 *
	 * `large` is skipped on purpose: it is 1024 px wide by default.
	 *
	 * @since 2.4.0
	 * @param int    $attachment_id Attachment ID.
	 * @param string $basedir       Uploads folder.
	 * @return array{0: string, 1: bool} Absolute path ('' when none) and whether it is a smaller size.
	 */
	private static function pick_file( int $attachment_id, string $basedir ): array {
		foreach ( [ 'medium_large', 'medium' ] as $size ) {
			$data = \image_get_intermediate_size( $attachment_id, $size );
			if ( is_array( $data ) && ! empty( $data['path'] ) ) {
				return [ rtrim( $basedir, '/\\' ) . '/' . ltrim( (string) $data['path'], '/\\' ), true ];
			}
		}

		$original = \get_attached_file( $attachment_id );
		return [ is_string( $original ) ? $original : '', false ];
	}

	/**
	 * Whether a JPEG is stored sideways or mirrored, with only a tag saying how to show it.
	 *
	 * Removing the tag would leave the picture the wrong way up, so such a file
	 * is rotated by the image editor first.
	 *
	 * @since NEXT_VERSION
	 * @param string $path Absolute path of the image.
	 * @param string $mime MIME type of the image.
	 * @return bool
	 */
	private static function is_turned( string $path, string $mime ): bool {
		if ( 'image/jpeg' !== $mime || ! is_callable( 'exif_read_data' ) ) {
			return false;
		}

		$exif = @exif_read_data( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Damaged EXIF data raises warnings, as core allows for too.
		return is_array( $exif ) && (int) ( $exif['Orientation'] ?? 1 ) > 1;
	}

	/**
	 * Resize (when needed) and encode the image as an upright JPEG through the image editor.
	 *
	 * @since 2.4.0
	 * @param string $path    Absolute path of the source image.
	 * @param int    $quality JPEG quality.
	 * @return array{mime:string, bytes:string}|null Null when the editor fails.
	 */
	private static function encode( string $path, int $quality ): ?array {
		\wp_raise_memory_limit( 'image' );
		$editor = \wp_get_image_editor( $path );
		if ( \is_wp_error( $editor ) ) {
			return null;
		}

		$size = $editor->get_size();
		// The editor refuses to "resize" to a larger box, so only shrink.
		if ( $size['width'] > self::MAX_EDGE || $size['height'] > self::MAX_EDGE ) {
			if ( \is_wp_error( $editor->resize( self::MAX_EDGE, self::MAX_EDGE, false ) ) ) {
				return null;
			}
		}
		if ( \is_wp_error( $editor->maybe_exif_rotate() ) ) {
			return null;
		}
		$editor->set_quality( $quality );

		if ( ! function_exists( 'wp_tempnam' ) ) {
			// Not loaded on REST requests.
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		$tmp   = \wp_tempnam( 'plume-seo-alt' );
		$saved = null;
		// A site can have JPEGs saved as another format. This copy has to stay JPEG.
		$keep_jpeg = static function ( $formats ) {
			unset( $formats['image/jpeg'] );
			return $formats;
		};
		\add_filter( 'image_editor_output_format', $keep_jpeg, PHP_INT_MAX );
		try {
			$saved = $editor->save( $tmp, 'image/jpeg' );
			if ( \is_wp_error( $saved ) || empty( $saved['path'] ) ) {
				return null;
			}
			$bytes = file_get_contents( $saved['path'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Temp file written by the image editor.
			// Null too when the editor saved something other than a JPEG.
			$clean = false === $bytes ? null : ImageMetadata::strip( 'image/jpeg', $bytes );
			if ( null === $clean ) {
				return null;
			}
			return [
				'mime'  => 'image/jpeg',
				'bytes' => $clean,
			];
		} finally {
			\remove_filter( 'image_editor_output_format', $keep_jpeg, PHP_INT_MAX );
			// The editor may change the extension, so the saved file can differ from $tmp.
			foreach ( [ $tmp, is_array( $saved ) ? $saved['path'] : '' ] as $file ) {
				if ( '' !== $file && file_exists( $file ) ) {
					\wp_delete_file( $file );
				}
			}
		}
	}

	/**
	 * Shape the reply.
	 *
	 * @since 2.4.0
	 * @param string $mime  MIME type.
	 * @param string $bytes Raw image bytes.
	 * @return array{mime:string, base64:string}
	 */
	private static function payload( string $mime, string $bytes ): array {
		return [
			'mime'   => $mime,
			'base64' => base64_encode( $bytes ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Providers take images as base64.
		];
	}
}
