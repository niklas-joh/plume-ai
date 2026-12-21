<?php
/**
 * Turns a tool's parameter schema into the form Anthropic's `strict: true` accepts.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Tools;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The strict form of a tool schema.
 *
 * `strict: true` makes the API guarantee that a tool call's arguments match the
 * schema and that the tool name is real. It accepts only a subset of JSON Schema and
 * needs `additionalProperties: false` on every object, so the canonical schema (which
 * ToolGate reads, and which holds the `minimum` and `maximum` that drive its clamping)
 * is left alone and this form is derived when a request is sent.
 *
 * A schema that uses anything outside the subset is not made strict at all: the tool is
 * then sent exactly as before, so a Pro or third party ability can never turn a request
 * into a 400.
 *
 * The managed Worker keeps a mirror of this class in `plume-proxy/src/strictSchema.ts`.
 * Both are tested against `tests/fixtures/strict-tools.json`, so change them together.
 * One difference is deliberate: the plugin has three priority tools, while the Worker's
 * lists also keep `chat_response`, which released plugin versions still send.
 *
 * @since 2.5.0
 */
final class StrictSchema {

	/**
	 * Most strict tools one request may carry (Anthropic's limit).
	 *
	 * @since 2.5.0
	 * @var int
	 */
	public const MAX_TOOLS = 20;

	/**
	 * Most optional parameters, counted across every strict tool in one request (Anthropic's limit).
	 *
	 * @since 2.5.0
	 * @var int
	 */
	public const MAX_OPTIONAL = 24;

	/**
	 * Deepest nesting of objects and arrays made strict. Deeper schemas are sent plain.
	 *
	 * @since 2.5.0
	 * @var int
	 */
	public const MAX_DEPTH = 8;

	/**
	 * Keywords the strict form keeps.
	 *
	 * @since 2.5.0
	 * @var string[]
	 */
	private const ALLOWED = [ 'type', 'properties', 'required', 'items', 'enum', 'description', 'additionalProperties' ];

	/**
	 * Keywords that strict does not enforce. They are dropped from the strict form.
	 * ToolGate still enforces the numeric ones from the canonical schema.
	 *
	 * @since 2.5.0
	 * @var string[]
	 */
	private const STRIPPED = [
		'minimum',
		'maximum',
		'exclusiveMinimum',
		'exclusiveMaximum',
		'multipleOf',
		'minLength',
		'maxLength',
		'minItems',
		'maxItems',
		'default',
	];

	/**
	 * Types a property may have.
	 *
	 * @since 2.5.0
	 * @var string[]
	 */
	private const TYPES = [ 'object', 'array', 'string', 'integer', 'number', 'boolean' ];

	/**
	 * The strict form of a tool's parameter schema.
	 *
	 * @since 2.5.0
	 * @param array<string, mixed> $schema Object schema, as ToolWireFormat::schema() builds it.
	 * @return array{schema: array<string, mixed>, optional: int}|null Null when the schema is outside the strict subset.
	 */
	public static function derive( array $schema ): ?array {
		$optional = 0;
		$strict   = self::node( $schema, $optional, 0 );
		if ( null === $strict || 'object' !== ( $strict['type'] ?? '' ) ) {
			return null;
		}
		return [
			'schema'   => $strict,
			'optional' => $optional,
		];
	}

	/**
	 * Convert one schema node, counting optional parameters.
	 *
	 * @since 2.5.0
	 * @param mixed $node     A schema node.
	 * @param int   $optional Running count of optional parameters.
	 * @param int   $depth    Nesting level of this node, 0 for the top.
	 * @return array<string, mixed>|null Null when the node is outside the subset.
	 */
	private static function node( mixed $node, int &$optional, int $depth ): ?array {
		if (
			$depth > self::MAX_DEPTH ||
			! is_array( $node ) ||
			! is_string( $node['type'] ?? null ) ||
			! in_array( $node['type'], self::TYPES, true )
		) {
			return null;
		}
		foreach ( array_keys( $node ) as $keyword ) {
			if ( ! in_array( $keyword, self::ALLOWED, true ) && ! in_array( $keyword, self::STRIPPED, true ) ) {
				return null;
			}
		}

		$out = [];
		foreach ( self::ALLOWED as $keyword ) {
			if ( array_key_exists( $keyword, $node ) ) {
				$out[ $keyword ] = $node[ $keyword ];
			}
		}
		unset( $out['properties'], $out['items'], $out['additionalProperties'] );

		if ( array_key_exists( 'default', $node ) && is_scalar( $node['default'] ) ) {
			$shown              = is_bool( $node['default'] ) ? ( $node['default'] ? 'true' : 'false' ) : (string) $node['default'];
			$out['description'] = trim( ( $out['description'] ?? '' ) . ' Defaults to ' . $shown . '.' );
		}

		if ( 'array' === $node['type'] ) {
			$items = self::node( $node['items'] ?? null, $optional, $depth + 1 );
			if ( null === $items ) {
				return null;
			}
			$out['items'] = $items;
		}

		if ( 'object' === $node['type'] ) {
			if ( array_key_exists( 'additionalProperties', $node ) && false !== $node['additionalProperties'] ) {
				return null;
			}
			$properties = [];
			foreach ( (array) ( $node['properties'] ?? [] ) as $name => $property ) {
				$converted = self::node( $property, $optional, $depth + 1 );
				if ( null === $converted ) {
					return null;
				}
				$properties[ $name ] = $converted;
			}
			$required = array_values( array_intersect( array_map( 'strval', (array) ( $node['required'] ?? [] ) ), array_map( 'strval', array_keys( $properties ) ) ) );

			$optional += count( $properties ) - count( $required );

			$out['properties']           = $properties ? $properties : new \stdClass();
			$out['required']             = $required;
			$out['additionalProperties'] = false;
		}

		return $out;
	}
}
