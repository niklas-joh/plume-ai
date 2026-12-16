<?php
/**
 * Turns the canonical tool list into each provider's own wire format.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Tools;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Wire formats for the canonical tool list.
 *
 * The canonical shape is ToolRegistry::get_available(): a list of
 * `name`, `description` and `parameters` (a JSON schema object). It is what the
 * chat controller trims and what the managed proxy receives. A provider calls one
 * of these methods at the moment it sends, so no other code needs to know a wire shape.
 *
 * @since NEXT_VERSION
 */
final class ToolWireFormat {

	/**
	 * The JSON schema object for a tool's parameters.
	 *
	 * An empty `properties` list becomes an empty object so it encodes as `{}`, never `[]`.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, mixed> $parameters Tool parameters: `properties` and `required`.
	 * @return array<string, mixed>
	 */
	public static function schema( array $parameters ): array {
		return [
			'type'       => 'object',
			'properties' => ! empty( $parameters['properties'] ) ? $parameters['properties'] : new \stdClass(),
			'required'   => $parameters['required'] ?? [],
		];
	}

	/**
	 * Format tools for the Anthropic Claude API.
	 *
	 * @since NEXT_VERSION
	 * @param array<int, array<string, mixed>> $tools Canonical tools.
	 * @return array<int, array<string, mixed>>
	 */
	public static function claude( array $tools ): array {
		return array_map(
			static fn( array $tool ): array => [
				'name'         => $tool['name'],
				'description'  => $tool['description'] ?? '',
				'input_schema' => self::schema( $tool['parameters'] ?? [] ),
			],
			array_values( $tools )
		);
	}

	/**
	 * Format tools for the OpenAI API.
	 *
	 * @since NEXT_VERSION
	 * @param array<int, array<string, mixed>> $tools Canonical tools.
	 * @return array<int, array<string, mixed>>
	 */
	public static function openai( array $tools ): array {
		return array_map(
			static fn( array $tool ): array => [
				'type'     => 'function',
				'function' => [
					'name'        => $tool['name'],
					'description' => $tool['description'] ?? '',
					'parameters'  => self::schema( $tool['parameters'] ?? [] ),
				],
			],
			array_values( $tools )
		);
	}

	/**
	 * Format tools for the Google Gemini API.
	 *
	 * Gemini answers 400 to the whole request when a schema holds `additionalProperties`, so it
	 * is removed here, as the managed Worker does. Arguments are still checked against the full
	 * schema before a tool runs.
	 *
	 * @since NEXT_VERSION
	 * @param array<int, array<string, mixed>> $tools Canonical tools.
	 * @return array<int, array<string, mixed>>
	 */
	public static function gemini( array $tools ): array {
		$declarations = array_map(
			static fn( array $tool ): array => [
				'name'        => $tool['name'],
				'description' => $tool['description'] ?? '',
				'parameters'  => [ 'type' => 'OBJECT' ] + self::without_additional_properties( self::schema( $tool['parameters'] ?? [] ) ),
			],
			array_values( $tools )
		);

		return [ [ 'functionDeclarations' => $declarations ] ];
	}

	/**
	 * A schema without `additionalProperties` at any depth.
	 *
	 * @since NEXT_VERSION
	 * @param array<int|string, mixed> $schema A schema or part of one.
	 * @return array<int|string, mixed>
	 */
	private static function without_additional_properties( array $schema ): array {
		unset( $schema['additionalProperties'] );

		return array_map(
			static fn( $value ) => is_array( $value ) ? self::without_additional_properties( $value ) : $value,
			$schema
		);
	}
}
