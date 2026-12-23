<?php
/**
 * Reading the JSON a model was asked to reply with.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Content;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Decodes a model's reply that should be a JSON object.
 *
 * @since NEXT_VERSION
 */
final class ModelJson {

	/**
	 * Decode the reply. Models often wrap JSON in a Markdown code fence even when told not to.
	 *
	 * @since NEXT_VERSION
	 * @param string $reply Text the model returned.
	 * @return array<mixed>|null The decoded value, or null when the reply is not a JSON object or array.
	 */
	public static function decode( string $reply ): ?array {
		$json = (string) preg_replace( [ '/^```(?:json)?\s*/i', '/\s*```$/' ], '', trim( $reply ) );
		$data = json_decode( $json, true );

		return is_array( $data ) ? $data : null;
	}
}
