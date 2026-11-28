<?php
/**
 * Immutable value object holding one generated image.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Providers;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Raw bytes and the MIME type detected from them.
 *
 * Providers return images inline as base64; the MIME type is read from the bytes
 * rather than trusted from the response, so the file saved later always matches
 * its extension.
 *
 * @since NEXT_VERSION
 */
final class GeneratedImage {

	/**
	 * Image types accepted from a provider, mapped to their file extension.
	 *
	 * @since NEXT_VERSION
	 * @var array<string, string>
	 */
	public const EXTENSIONS = [
		'image/png'  => 'png',
		'image/jpeg' => 'jpg',
		'image/webp' => 'webp',
	];

	/**
	 * Constructor.
	 *
	 * @since NEXT_VERSION
	 * @param string $bytes Raw image bytes.
	 * @param string $mime  MIME type detected from the bytes; a key of EXTENSIONS.
	 */
	private function __construct(
		public readonly string $bytes,
		public readonly string $mime,
	) {}

	/**
	 * Build an image from a provider's base64 data.
	 *
	 * @since NEXT_VERSION
	 * @param string $b64      Base64-encoded image bytes.
	 * @param string $provider Provider slug, for the exception.
	 * @return self
	 * @throws ProviderException When the data is not valid base64 or not a PNG, JPEG or WebP image.
	 */
	public static function from_base64( string $b64, string $provider ): self {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Decoding AI-generated image data returned by the provider API.
		$bytes = base64_decode( $b64, true );
		if ( false === $bytes || '' === $bytes ) {
			throw new ProviderException( 'Image data in the response could not be decoded', $provider, 0, [], null, 'invalid_response' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}

		$info = @getimagesizefromstring( $bytes ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Returns false with a warning for non-image data; false is handled below.
		$mime = is_array( $info ) ? $info['mime'] : '';
		if ( ! isset( self::EXTENSIONS[ $mime ] ) ) {
			throw new ProviderException( 'The response did not contain a PNG, JPEG or WebP image', $provider, 0, [], null, 'invalid_response' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}

		return new self( $bytes, $mime );
	}

	/**
	 * File extension for this image, without the dot.
	 *
	 * @since NEXT_VERSION
	 * @return string
	 */
	public function extension(): string {
		return self::EXTENSIONS[ $this->mime ];
	}
}
