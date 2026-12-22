<?php
/**
 * Offers the AI tools, read from the abilities Plume registers, in one canonical shape.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Tools;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers all available tools; ToolWireFormat turns them into a provider's wire format.
 */
class ToolRegistry {

	/**
	 * The plan tools: write tools that stage or apply a change to a post.
	 *
	 * A turn ends once one of them succeeds, and TurnRunner stops offering them after
	 * repeated refusals. Defined here beside the tool definitions so a plan-tool rename
	 * cannot silently desync the runner from them.
	 *
	 * @since 1.11.0
	 * @var string[]
	 */
	public const SINGLE_USE_TOOLS = [ 'plan_post', 'plan_update', 'submit_post_content' ];

	/**
	 * Tools the chat never offers the model, though they stay registered and runnable.
	 *
	 * `submit_post_content` is a WordPress ability that stored review inbox proposals and
	 * other software use. Chat edits carry the post body in `plan_update`, so offering
	 * a second way to write the same body would only invite two calls.
	 *
	 * @since 2.5.0
	 * @var string[]
	 */
	public const NOT_OFFERED_IN_CHAT = [ 'submit_post_content' ];

	/**
	 * Reason code: the tool writes and the site has switched writing off.
	 *
	 * @since 2.4.0
	 * @var string
	 */
	public const UNAVAILABLE_WRITE_TOOLS_OFF = 'write_tools_off';

	/**
	 * Reason code: the tool belongs to a module the site has switched off.
	 *
	 * @since 2.4.0
	 * @var string
	 */
	public const UNAVAILABLE_MODULE_OFF = 'module_off';

	/**
	 * Reason code: the site's permission list says the assistant may never do what the tool does.
	 *
	 * @since 2.5.0
	 * @var string
	 */
	public const UNAVAILABLE_PERMISSION_NEVER = 'permission_never';

	/**
	 * Tools that belong to a module, keyed by tool name. A tool is offered only
	 * while its module is enabled.
	 *
	 * @since 2.3.0
	 * @var array<string, string>
	 */
	private const TOOL_MODULES = [ 'generate_seo_meta' => 'seo' ];

	/**
	 * Arguments that are asked of the model but never required of it.
	 *
	 * `analysis` is the sentence shown in the chat bubble. The chat loop already covers
	 * a call that leaves it out with a standard message, so refusing the call would
	 * discard a plan that is otherwise complete. `for_edit` chooses how a post is read, and
	 * a call without it reads the plain text, as callers of the ability always have; the
	 * model must say which it wants. The abilities do not require these, and the schema the
	 * model reads still lists them as required.
	 *
	 * @since 2.5.0 Moved from ToolGate.
	 * @since NEXT_VERSION Adds `for_edit`.
	 * @var string[]
	 */
	public const ADVISORY_ARGUMENTS = [ 'analysis', 'for_edit' ];

	/**
	 * All registered tool definitions, built from the abilities.
	 *
	 * @var ToolDefinition[]
	 */
	private array $tools = [];

	/**
	 * The ability behind each tool, keyed by tool name.
	 *
	 * @var array<string, \WP_Ability>
	 */
	private array $abilities = [];

	/**
	 * Read the tools from the registered abilities on construction.
	 *
	 * An ability is a tool when it carries `meta.plume.tool` (see ToolAbilities). Abilities
	 * that other plugins register without it are left alone.
	 *
	 * @since 1.0.0
	 * @since 2.5.0 Reads the abilities instead of holding the definitions itself.
	 */
	public function __construct() {
		$this->load_abilities();
	}

	// -------------------------------------------------------------------------
	// Public API
	// -------------------------------------------------------------------------

	/**
	 * Return the tools the model may be offered, in the canonical shape.
	 *
	 * Each tool is `name`, `description` and `parameters` (a JSON schema object). A
	 * provider turns the list into its own wire format when it sends (ToolWireFormat).
	 * Write tools are omitted when the plume_enable_write_tools option is falsy,
	 * and module tools (TOOL_MODULES) when their module is disabled. Tools in
	 * NOT_OFFERED_IN_CHAT are never offered, though they stay registered and runnable.
	 *
	 * @since 2.5.0 Replaces get_for_provider(); one shape for every provider.
	 * @since 2.5.0 Leaves out NOT_OFFERED_IN_CHAT.
	 * @return array<int, array<string, mixed>>
	 */
	public function get_available(): array {
		// Read per call, not on construction, so a settings change applies to the next turn.
		$write_enabled = $this->write_tools_enabled();
		$modules       = new \Plume\Core\ModuleRegistry();

		$tools = array_filter(
			$this->tools,
			fn( ToolDefinition $tool ): bool => ! in_array( $tool->name, self::NOT_OFFERED_IN_CHAT, true )
				&& null === $this->unavailable_reason( $tool, $write_enabled, $modules )
		);

		return array_map(
			static fn( ToolDefinition $tool ): array => [
				'name'        => $tool->name,
				'description' => $tool->description,
				'parameters'  => ToolWireFormat::schema( $tool->parameters ),
			],
			array_values( $tools )
		);
	}

	/**
	 * Return all registered tool definitions.
	 *
	 * @since 2.4.0
	 * @return ToolDefinition[]
	 */
	public function get_all(): array {
		return $this->tools;
	}

	/**
	 * The ability that runs a tool.
	 *
	 * @since 2.5.0
	 * @param string $name Tool name as sent by the AI provider.
	 * @return \WP_Ability|null Null when no such tool is registered.
	 */
	public function ability( string $name ): ?\WP_Ability {
		return $this->abilities[ $name ] ?? null;
	}

	/**
	 * Whether a tool exists and the site allows it now.
	 *
	 * @since 2.5.0
	 * @param string $name Tool name.
	 * @return bool
	 */
	public function is_available( string $name ): bool {
		$tool = $this->find( $name );
		return null !== $tool && null === $this->unavailable_reason( $tool );
	}

	/**
	 * Find a registered tool by name.
	 *
	 * @since 2.4.0
	 * @param string $name Tool name as sent by the AI provider.
	 * @return ToolDefinition|null Null when no such tool is registered.
	 */
	public function find( string $name ): ?ToolDefinition {
		foreach ( $this->tools as $tool ) {
			if ( $tool->name === $name ) {
				return $tool;
			}
		}
		return null;
	}

	/**
	 * Whether the site allows Plume's tools to write.
	 *
	 * @since 2.4.0
	 * @return bool
	 */
	public function write_tools_enabled(): bool {
		return (bool) \get_option( 'plume_enable_write_tools', true );
	}

	/**
	 * Why a tool cannot be used on this site right now, or null when it can.
	 *
	 * The single rule behind both halves of the same question: which tools the
	 * model is offered (get_available) and which a call may run (ToolGate). A
	 * model can name a tool it was never offered, for example from an earlier
	 * turn, so running must apply the same rule as offering. The one deliberate
	 * difference is NOT_OFFERED_IN_CHAT: those tools can run (a background run or
	 * another plugin may call them) but chat never offers them.
	 *
	 * @since 2.4.0
	 * @param ToolDefinition                  $tool          Tool to check.
	 * @param bool|null                       $write_enabled Write setting, read when null. Callers that check many tools pass it so it is read once.
	 * @param \Plume\Core\ModuleRegistry|null $modules       Module registry, created when null. Passed for the same reason.
	 * @return string|null UNAVAILABLE_WRITE_TOOLS_OFF, UNAVAILABLE_PERMISSION_NEVER, UNAVAILABLE_MODULE_OFF, or null when available.
	 */
	public function unavailable_reason( ToolDefinition $tool, ?bool $write_enabled = null, ?\Plume\Core\ModuleRegistry $modules = null ): ?string {
		$write_enabled ??= $this->write_tools_enabled();
		if ( $tool->requires_write_tools && ! $write_enabled ) {
			return self::UNAVAILABLE_WRITE_TOOLS_OFF;
		}

		if ( null !== $tool->action && ToolPermissions::MODE_NEVER === ToolPermissions::mode( $tool->action ) ) {
			return self::UNAVAILABLE_PERMISSION_NEVER;
		}

		if ( isset( self::TOOL_MODULES[ $tool->name ] ) ) {
			$modules ??= new \Plume\Core\ModuleRegistry();
			if ( ! $modules->is_enabled( self::TOOL_MODULES[ $tool->name ] ) ) {
				return self::UNAVAILABLE_MODULE_OFF;
			}
		}

		return null;
	}

	/**
	 * Return the list of allowed post types, honouring developer filter overrides.
	 *
	 * @return array
	 */
	public function allowed_post_types(): array {
		return \apply_filters(
			'plume_allowed_post_types',
			\get_option( 'plume_allowed_post_types', [ 'post', 'page' ] )
		);
	}

	/**
	 * Build the tool definitions from the registered abilities.
	 *
	 * @since 2.5.0
	 * @return void
	 */
	private function load_abilities(): void {
		foreach ( \wp_get_abilities() as $ability ) {
			$plume = $ability->get_meta_item( 'plume' );
			if ( ! \is_array( $plume ) || ! \is_string( $plume['tool'] ?? null ) || '' === $plume['tool'] ) {
				continue;
			}

			$input      = $ability->get_input_schema();
			$properties = (array) ( $input['properties'] ?? [] );
			// The model is asked for the advisory arguments the ability does not require.
			$advisory = array_values( array_intersect( self::ADVISORY_ARGUMENTS, array_keys( $properties ) ) );

			$this->abilities[ $plume['tool'] ] = $ability;
			$this->tools[]                     = new ToolDefinition(
				name: $plume['tool'],
				description: $ability->get_description(),
				parameters: [
					'properties' => $properties,
					'required'   => array_values( array_unique( array_merge( $advisory, (array) ( $input['required'] ?? [] ) ) ) ),
				],
				capability: (string) ( $plume['capability'] ?? 'edit_posts' ),
				requires_write_tools: (bool) ( $plume['writes'] ?? false ),
				action: \is_string( $plume['action'] ?? null ) ? $plume['action'] : null,
			);
		}
	}
}
