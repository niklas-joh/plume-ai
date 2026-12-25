<?php
/**
 * The one gate every AI tool call passes through before it runs.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Tools;

use Plume\PageMake\PageCreation;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Decides whether a tool call the model asked for may run, and with which arguments.
 *
 * The model proposes, the site decides. Whatever tool and arguments a model names,
 * this gate applies the same rules in the same order:
 *
 *  1. The tool exists.
 *  2. The tool is available on this site now (write tools on, module on). This is the
 *     same rule that decides which tools are offered, see ToolRegistry::unavailable_reason().
 *     Tools in ToolRegistry::NOT_OFFERED_IN_CHAT are the one difference: chat does not offer
 *     them, but a run or another plugin may still have them run.
 *  3. The tool's ability allows the user: Plume's abilities check the capability they declare.
 *  4. The arguments fit the tool's own schema. Core's REST validator checks types, enums
 *     and required fields; numbers outside a declared minimum or maximum are brought back
 *     into range, which is what the tools always did.
 *
 * Checks that depend on the object (may this user edit this post) stay in the tool,
 * because only the tool knows which post it will touch.
 *
 * @since 2.4.0
 */
class ToolGate {

	/**
	 * Error code returned when the named tool is not in the registry.
	 *
	 * @since 2.4.0
	 * @var string
	 */
	public const CODE_UNKNOWN_TOOL = 'unknown_tool';

	/**
	 * Error code returned when the tool exists but is currently unavailable on this site.
	 *
	 * @since 2.4.0
	 * @var string
	 */
	public const CODE_TOOL_UNAVAILABLE = 'tool_unavailable';

	/**
	 * Error code returned when the user lacks the required capability.
	 *
	 * @since 2.4.0
	 * @var string
	 */
	public const CODE_FORBIDDEN = 'forbidden';

	/**
	 * Error code returned when the arguments do not pass schema validation.
	 *
	 * @since 2.4.0
	 * @var string
	 */
	public const CODE_INVALID_ARGUMENTS = 'invalid_arguments';

	/**
	 * Inject the registry that holds the tools' abilities and the availability rule.
	 *
	 * @since 2.4.0
	 * @param ToolRegistry $registry The tool registry.
	 */
	public function __construct( private ToolRegistry $registry ) {}

	/**
	 * Check a tool call.
	 *
	 * @since 2.4.0
	 * @param string              $tool_name Tool name as sent by the AI provider.
	 * @param array<string,mixed> $args      Arguments as sent by the AI provider.
	 * @param int                 $user_id   WordPress user the call runs as.
	 * @return array{args: array<string,mixed>}|array{error: string, code: string}
	 *         Cleaned arguments to run the tool with, or an error the model can read and correct.
	 *         The error codes are: unknown_tool, tool_unavailable, forbidden, invalid_arguments.
	 * @throws \UnexpectedValueException When unavailable_reason() returns a code not covered by a match arm.
	 */
	public function check( string $tool_name, array $args, int $user_id ): array {
		$ability = $this->registry->ability( $tool_name );
		if ( null === $ability ) {
			return $this->refuse(
				self::CODE_UNKNOWN_TOOL,
				\sprintf(
					/* translators: %s: AI tool name, for example "delete_everything". */
					\__( 'Unknown tool: %s', 'plume' ),
					$tool_name
				)
			);
		}

		$unavailable = $this->registry->unavailable_reason( $ability, $user_id );
		// Someone who may not make pages is refused as for any other tool, not told the site cannot.
		if ( ToolRegistry::UNAVAILABLE_PAGES === $unavailable && PageCreation::NOT_PERMITTED === PageCreation::refusal( $user_id ) ) {
			return $this->refuse( self::CODE_FORBIDDEN, \__( 'Insufficient permissions.', 'plume' ) );
		}
		if ( null !== $unavailable ) {
			return $this->refuse(
				self::CODE_TOOL_UNAVAILABLE,
				match ( $unavailable ) {
					ToolRegistry::UNAVAILABLE_WRITE_TOOLS_OFF  => \__( 'Writing is switched off on this site, so this tool is not available.', 'plume' ),
					ToolRegistry::UNAVAILABLE_MODULE_OFF       => \__( 'This tool is switched off on this site.', 'plume' ),
					ToolRegistry::UNAVAILABLE_PERMISSION_NEVER => \__( 'The site owner has switched this action off in the Plume settings, so it is not available. Tell the user and do not try again.', 'plume' ),
					ToolRegistry::UNAVAILABLE_PAGES            => \__( 'Pages cannot be made from chat here, so this tool is not available. Tell the user and do not try again.', 'plume' ),
					default                                    => throw new \UnexpectedValueException( 'Unknown unavailable reason: ' . \esc_html( $unavailable ) ),
				}
			);
		}

		// The ability owns the permission rule, so the chat and any other caller are held to the same one.
		if ( true !== ToolCall::as_user( $user_id, static fn() => $ability->check_permissions( $args ) ) ) {
			return $this->refuse( self::CODE_FORBIDDEN, \__( 'Insufficient permissions.', 'plume' ) );
		}

		return $this->validate_arguments( $ability, $args );
	}

	/**
	 * Validate and clean arguments against the tool's declared schema.
	 *
	 * @since 2.4.0
	 * @since NEXT_VERSION Takes the tool's ability.
	 * @param \WP_Ability         $ability The tool's ability.
	 * @param array<string,mixed> $args    Arguments as sent by the AI provider.
	 * @return array{args: array<string,mixed>}|array{error: string, code: string}
	 */
	private function validate_arguments( \WP_Ability $ability, array $args ): array {
		$schema = $this->argument_schema( $ability->get_input_schema() );
		$args   = $this->prepare_arguments( $schema, $args );

		$valid = \rest_validate_value_from_schema( $args, $schema, 'arguments' );
		if ( \is_wp_error( $valid ) ) {
			return $this->refuse(
				self::CODE_INVALID_ARGUMENTS,
				\sprintf(
					/* translators: %s: what is wrong with the tool call, for example "arguments[post_id] is a required property." */
					\__( 'The tool call was not valid: %s Correct it and call the tool again.', 'plume' ),
					$valid->get_error_message()
				)
			);
		}

		$clean = \rest_sanitize_value_from_schema( $args, $schema, 'arguments' );
		if ( \is_wp_error( $clean ) || ! \is_array( $clean ) ) {
			return $this->refuse( 'invalid_arguments', \__( 'The tool call was not valid. Correct it and call the tool again.', 'plume' ) );
		}

		return [ 'args' => $clean ];
	}

	/**
	 * The part of an ability's input schema the gate checks, safe to hand to core's validator.
	 *
	 * Only `properties` and `required` are taken. Some schemas leave out `type`, and one uses
	 * an empty stdClass for `properties` (core reads `properties` as an array and would fail on
	 * the object). `required` is always an array, or core would read each property's own flag.
	 *
	 * @since 2.4.0
	 * @since NEXT_VERSION Takes the ability's input schema.
	 * @param array<string,mixed> $input The ability's input schema.
	 * @return array{type: string, properties: array<string,mixed>, required: array<int,string>}
	 */
	private function argument_schema( array $input ): array {
		return [
			'type'       => 'object',
			'properties' => (array) ( $input['properties'] ?? [] ),
			'required'   => \array_values( (array) ( $input['required'] ?? [] ) ),
		];
	}

	/**
	 * Tidy arguments the way a forgiving tool always did, before the strict check.
	 *
	 * - An optional argument sent as null or an empty string counts as not sent. Some
	 *   providers fill every optional field that way. No tool has an argument whose
	 *   meaning is "clear this field", so nothing is lost; add one deliberately if that changes.
	 * - A number outside its declared minimum or maximum is brought into range, so a
	 *   request for 50 posts still returns 20 instead of failing.
	 *
	 * @since 2.4.0
	 * @param array<string,mixed> $schema Normalised parameter schema.
	 * @param array<string,mixed> $args   Arguments as sent by the AI provider.
	 * @return array<string,mixed>
	 */
	private function prepare_arguments( array $schema, array $args ): array {
		$required = $schema['required'];

		foreach ( $args as $name => $value ) {
			if ( \in_array( $name, $required, true ) ) {
				continue;
			}
			if ( null === $value || '' === $value ) {
				unset( $args[ $name ] );
			}
		}

		foreach ( $schema['properties'] as $name => $property ) {
			if ( ! isset( $args[ $name ] ) || ! \is_numeric( $args[ $name ] ) || ! \is_array( $property ) ) {
				continue;
			}
			if ( ! \in_array( $property['type'] ?? '', [ 'integer', 'number' ], true ) ) {
				continue;
			}
			$number = $args[ $name ] + 0;
			if ( isset( $property['minimum'] ) && $number < $property['minimum'] ) {
				$number = $property['minimum'];
			}
			if ( isset( $property['maximum'] ) && $number > $property['maximum'] ) {
				$number = $property['maximum'];
			}
			$args[ $name ] = $number;
		}

		return $args;
	}

	/**
	 * Build a refusal.
	 *
	 * @since 2.4.0
	 * @param string $code    Stable code for tests and logs.
	 * @param string $message Message the model reads.
	 * @return array{error: string, code: string}
	 */
	private function refuse( string $code, string $message ): array {
		return [
			'error' => $message,
			'code'  => $code,
		];
	}
}
