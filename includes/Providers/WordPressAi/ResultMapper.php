<?php
/**
 * Turns a WordPress AI Client result into Plume's own image value object.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Providers\WordPressAi;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Plume\Providers\GeneratedImage;
use Plume\Providers\ProviderException;
use Plume\Providers\ProviderFactory;

/**
 * The one place that reads the AI Client's own types.
 *
 * Kept apart from the provider and the client so the mapping can be tested without
 * the SDK installed: every object it reads is taken duck-typed, through
 * `method_exists()`, rather than by class name. That is deliberate. Plume runs on
 * WordPress 6.9 as well, where none of these classes exist, and a type declaration
 * naming one would turn a mapping bug into a fatal the moment the method is called
 * on the wrong object.
 *
 * @since NEXT_VERSION
 */
final class ResultMapper {

	// Messages below are plain text in a JSON body, never HTML, so escaping them would
	// put entities in the response. Suppressed as at GeneratedImage.php:64.
	// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

	/**
	 * Largest base64 payload accepted from the AI Client, in bytes.
	 *
	 * Checked before `base64_decode()`, not after, because decoding is what allocates,
	 * so an oversized response would be a fatal rather than an error the owner can
	 * read. 16 MB encoded is about 12 MB of image, well above what a model returns.
	 *
	 * @since NEXT_VERSION
	 * @var int
	 */
	public const MAX_ENCODED_BYTES = 16 * 1024 * 1024;

	/**
	 * Provider slug used in the exceptions raised here.
	 *
	 * Taken from the factory rather than written out again, because the factory is
	 * what resolves the slug a request is routed by. A second copy of the literal is
	 * how a renamed provider ends up reported under its old name.
	 *
	 * @since NEXT_VERSION
	 * @var string
	 */
	private const SLUG = ProviderFactory::AI_CLIENT_SLUG;

	/**
	 * Map the first image in a result to a GeneratedImage.
	 *
	 * @since NEXT_VERSION
	 * @param object $result A GenerativeAiResult from the AI Client.
	 * @return GeneratedImage
	 * @throws ProviderException When the result carries no usable inline image.
	 */
	public static function first_image( object $result ): GeneratedImage {
		if ( ! method_exists( $result, 'toFiles' ) ) {
			// Not translated: no site owner can act on it, and it means Plume is
			// calling an SDK whose shape it does not recognise.
			throw self::invalid_response( 'The WordPress AI Client returned a result Plume does not recognise' );
		}

		$files = $result->toFiles();

		if ( ! is_array( $files ) || [] === $files ) {
			throw self::invalid_response( __( 'The AI did not return an image. Please try again.', 'plume' ) );
		}

		return self::to_generated_image( reset( $files ) );
	}

	/**
	 * Read the id of the model that actually produced a result.
	 *
	 * `using_model_preference()` substitutes another model silently when the one asked
	 * for is not served, so the id requested says nothing about what ran or what was
	 * billed. Read duck-typed, like everything here, and answers '' rather than raising
	 * when the result does not carry one, because a missing model id must never fail an
	 * image that was generated and paid for.
	 *
	 * @since NEXT_VERSION
	 * @param object $result A GenerativeAiResult from the AI Client.
	 * @return string The model id, or '' when it cannot be read.
	 */
	public static function model_id( object $result ): string {
		try {
			if ( ! method_exists( $result, 'getModelMetadata' ) ) {
				return '';
			}

			$metadata = $result->getModelMetadata();

			if ( ! is_object( $metadata ) || ! method_exists( $metadata, 'getId' ) ) {
				return '';
			}

			$id = $metadata->getId();

			return is_string( $id ) ? $id : '';
		} catch ( \Throwable ) {
			return '';
		}
	}

	/**
	 * Map one AI Client file to a GeneratedImage.
	 *
	 * @since NEXT_VERSION
	 * @param mixed $file A File from the AI Client.
	 * @return GeneratedImage
	 * @throws ProviderException When the file is not an inline image Plume can read.
	 */
	public static function to_generated_image( $file ): GeneratedImage {
		if ( ! is_object( $file ) || ! method_exists( $file, 'getBase64Data' ) ) {
			throw self::invalid_response( 'The WordPress AI Client returned a file Plume does not recognise' );
		}

		$b64 = $file->getBase64Data();

		// getBase64Data() returns null for a remote file, where the SDK gives a URL
		// instead. Plume does not fetch it: that would be an outbound request to a
		// host the provider chose, which needs its own size limit, timeout and host
		// policy, and nothing in the current providers does it. A provider that
		// answers with a URL is therefore refused rather than half-supported, and the
		// message says what the owner can do about it.
		if ( ! is_string( $b64 ) || '' === $b64 ) {
			throw self::invalid_response( __( 'The AI returned a link to an image rather than the image itself, which Plume cannot yet save. Choose a different image provider in Plume AI → Settings.', 'plume' ) );
		}

		if ( strlen( $b64 ) > self::MAX_ENCODED_BYTES ) {
			throw self::invalid_response( __( 'The image the AI returned is too large to save. Please try again.', 'plume' ) );
		}

		// The MIME type is read from the decoded bytes by GeneratedImage, not taken
		// from the file's own getMimeType(), which is the provider's claim about data
		// Plume is about to write into the media library.
		return GeneratedImage::from_base64( $b64, self::SLUG );
	}

	/**
	 * Build a non-retryable ProviderException for a structural response failure.
	 *
	 * @since NEXT_VERSION
	 * @param string $message Human-readable description of the failure.
	 * @return ProviderException
	 */
	private static function invalid_response( string $message ): ProviderException {
		return new ProviderException( $message, self::SLUG, 0, [], null, 'invalid_response' );
	}

	// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
}
