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
 * @since 2.5.0
 */
final class ToolWireFormat {

	/**
	 * Tools that are made strict first when a request is near Anthropic's limits.
	 *
	 * Plume's own plan tools, as ClaudeProvider::EAGER_INPUT_TOOLS. A flag on the ability would
	 * let another plugin's tool push a plan tool out of strict mode; this method prevents that.
	 * The Worker's list deliberately keeps `chat_response` as well, because released plugin
	 * versions still send that tool.
	 *
	 * Derived from ToolRegistry::SINGLE_USE_TOOLS excluding `plan_page`: plan_page is large,
	 * so it takes a strict place only when every other tool has had its turn.
	 *
	 * @since 2.5.0
	 * @return string[]
	 */
	private static function priority_tools(): array {
		return array_values( array_diff( ToolRegistry::SINGLE_USE_TOOLS, [ 'plan_page' ] ) );
	}

	/**
	 * The JSON schema object for a tool's parameters.
	 *
	 * An empty `properties` list becomes an empty object so it encodes as `{}`, never `[]`.
	 *
	 * @since 2.5.0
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
	 * Each tool whose schema fits the strict subset is sent with `strict: true` and the strict
	 * form of its schema (see StrictSchema), so the API guarantees the arguments match. A tool
	 * outside the subset, or one that would break Anthropic's per request limits, is sent as
	 * before. The filter `plume_strict_tools` turns this off for every tool.
	 *
	 * @since 2.5.0
	 * @param array<int, array<string, mixed>> $tools Canonical tools.
	 * @return array<int, array<string, mixed>>
	 */
	public static function claude( array $tools ): array {
		$tools  = array_values( $tools );
		$strict = self::strict_forms( $tools );

		$wire = [];
		foreach ( $tools as $i => $tool ) {
			$entry = [
				'name'         => $tool['name'],
				'description'  => $tool['description'] ?? '',
				'input_schema' => self::schema( $tool['parameters'] ?? [] ),
			];
			if ( isset( $strict[ $i ] ) ) {
				$entry['input_schema'] = $strict[ $i ];
				$entry['strict']       = true;
			}
			$wire[] = $entry;
		}
		return $wire;
	}

	/**
	 * The strict schema for each tool that gets one, keyed by its position in the list.
	 *
	 * Tools are taken in priority order, so a Pro or third party tool can never push a chat
	 * tool out of strict mode when a limit is reached. The order of the sent list is unchanged.
	 *
	 * @since 2.5.0
	 * @param array<int, array<string, mixed>> $tools Canonical tools.
	 * @return array<int, array<string, mixed>>
	 */
	private static function strict_forms( array $tools ): array {
		/**
		 * Filters whether Claude tool definitions are sent with `strict: true`.
		 *
		 * On by default. Return false to send the tools as plain definitions, which is the
		 * kill switch if a provider change makes strict schemas fail.
		 *
		 * @since 2.5.0
		 * @param bool $enabled Whether to send strict tool definitions.
		 */
		if ( true !== \apply_filters( 'plume_strict_tools', true ) ) {
			return [];
		}

		$priority = [];
		$rest     = [];
		foreach ( $tools as $i => $tool ) {
			if ( in_array( $tool['name'] ?? '', self::priority_tools(), true ) ) {
				$priority[] = $i;
			} else {
				$rest[] = $i;
			}
		}

		$forms    = [];
		$optional = 0;
		foreach ( array_merge( $priority, $rest ) as $i ) {
			if ( count( $forms ) >= StrictSchema::MAX_TOOLS ) {
				break;
			}
			$derived = StrictSchema::derive( self::schema( $tools[ $i ]['parameters'] ?? [] ) );
			if ( null === $derived || $optional + $derived['optional'] > StrictSchema::MAX_OPTIONAL ) {
				continue;
			}
			$optional   += $derived['optional'];
			$forms[ $i ] = $derived['schema'];
		}
		return $forms;
	}

	/**
	 * Format tools for the OpenAI API.
	 *
	 * @since 2.5.0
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
	 * @since 2.5.0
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
	 * @since 2.5.0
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
