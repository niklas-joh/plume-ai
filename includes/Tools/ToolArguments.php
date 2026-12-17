<?php
/**
 * Reads tool arguments the model sends.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Tools;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Normalisers for tool arguments whose wire shape differs from the shape Plume stores.
 *
 * @since NEXT_VERSION
 */
final class ToolArguments {

	/**
	 * Post meta from a tool call, as the key to value map a plan stores.
	 *
	 * The tools ask for a list of `{ key, value }` pairs, because a strict schema cannot
	 * describe a map with arbitrary keys. The earlier shape, a map, is still read here for
	 * callers that reach the tool code below the gate (ToolGate validates against the pairs
	 * schema, so a model that sends a map is asked to correct it). A list is told from a map
	 * by every item being an array with a string `key` and a string `value`, so a map whose
	 * own keys happen to be "key" and "value" stays a map. A map keeps only its text and
	 * number values.
	 *
	 * @since NEXT_VERSION
	 * @param mixed $raw The `meta_fields` argument.
	 * @return array<int|string, mixed> A map. Empty when nothing usable was sent. Values are not sanitised here.
	 */
	public static function meta_fields( mixed $raw ): array {
		if ( ! is_array( $raw ) || array() === $raw ) {
			return [];
		}
		if ( ! array_is_list( $raw ) ) {
			return array_filter( $raw, 'is_scalar' );
		}

		$map = [];
		foreach ( $raw as $pair ) {
			if ( is_array( $pair ) && is_string( $pair['key'] ?? null ) && '' !== $pair['key'] && is_string( $pair['value'] ?? null ) ) {
				$map[ $pair['key'] ] = $pair['value'];
			}
		}
		return $map;
	}
}
