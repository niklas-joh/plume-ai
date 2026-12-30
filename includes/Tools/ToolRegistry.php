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

use Plume\PageMake\PageCreation;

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
	public const SINGLE_USE_TOOLS = [ 'plan_post', 'plan_update', 'submit_post_content', 'plan_page' ];

	/**
	 * Tools the chat never offers the model, though they stay registered and runnable.
	 *
	 * `submit_post_content` is a WordPress ability that other software uses. Chat edits
	 * carry the post body in `plan_update`, so offering a second way to write the same
	 * body would only invite two calls.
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
	 * Reason code: a page tool, where this person cannot make pages from chat.
	 *
	 * @since NEXT_VERSION
	 * @var string
	 */
	public const UNAVAILABLE_PAGES = 'pages_unavailable';

	/**
	 * Arguments that are asked of the model but never required of it.
	 *
	 * `analysis` is the sentence shown in the chat bubble. The chat loop already covers
	 * a call that leaves it out with a standard message, so refusing the call would
	 * discard a plan that is otherwise complete. `for_edit` chooses how a post is read, and
	 * a call without it reads the plain text, as callers of the ability always have; the
	 * model must say which it wants. `base_version` is checked by the tool itself, after it
	 * has refused a page that chat does not rewrite, so that refusal is the one a caller
	 * with no version gets. A model that may leave `new_title` out renames nothing while
	 * saying it has, so it must send it, empty to keep the title. The abilities do not
	 * require these, and the schema the model reads still lists them as required.
	 *
	 * @since 2.5.0 Moved from ToolGate.
	 * @since NEXT_VERSION Adds `for_edit`, `base_version` and `new_title`.
	 * @var string[]
	 */
	public const ADVISORY_ARGUMENTS = [ 'analysis', 'for_edit', 'base_version', 'new_title' ];

	/**
	 * The ability behind each tool, keyed by tool name, in the order core returns them.
	 *
	 * @var array<string, \WP_Ability>
	 */
	private array $abilities = [];

	/**
	 * Read the tools from the registered abilities on construction.
	 *
	 * An ability is a tool when it carries `meta.plume.tool` (see ToolAbilities). Abilities
	 * that other plugins register without it are left alone. A tool name belongs to one
	 * ability: Plume's own one for Plume's tool names, however early another plugin
	 * registered, and otherwise the first one registered.
	 *
	 * @since 1.0.0
	 * @since 2.5.0 Reads the abilities instead of holding the definitions itself.
	 * @since 2.7.0 Keeps the abilities alone, one for each tool name.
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
	 * and module tools when their module is disabled. Tools in NOT_OFFERED_IN_CHAT are
	 * never offered, though they stay registered and runnable.
	 *
	 * @since 2.5.0 Replaces get_for_provider(); one shape for every provider.
	 * @since 2.5.0 Leaves out NOT_OFFERED_IN_CHAT.
	 * @return array<int, array<string, mixed>>
	 */
	public function get_available(): array {
		$tools = [];
		foreach ( $this->abilities as $name => $ability ) {
			// The settings are read per call, not on construction, so a change applies to the next turn.
			if ( in_array( $name, self::NOT_OFFERED_IN_CHAT, true ) || null !== $this->unavailable_reason( $ability ) ) {
				continue;
			}

			// A tool may show the model a fuller schema than the one its ability checks, so that
			// detailed checking is left to the tool, which can say what to correct.
			$input      = $ability->get_meta_item( 'plume' )['model_schema'] ?? $ability->get_input_schema();
			$properties = (array) ( $input['properties'] ?? [] );
			// The model is asked for the advisory arguments the ability does not require. Not for a page,
			// whose first call is only its title: the summary goes with the sections.
			$advisory = 'plan_page' === $name ? [] : array_values( array_intersect( self::ADVISORY_ARGUMENTS, array_keys( $properties ) ) );

			$tools[] = [
				'name'        => (string) $name,
				'description' => $ability->get_description(),
				'parameters'  => ToolWireFormat::schema(
					[
						'properties' => $properties,
						'required'   => array_values( array_unique( array_merge( $advisory, (array) ( $input['required'] ?? [] ) ) ) ),
					]
				),
			];
		}

		return $tools;
	}

	/**
	 * The ability that describes and runs a tool.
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
		$ability = $this->ability( $name );
		return null !== $ability && null === $this->unavailable_reason( $ability );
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
	 * @since 2.7.0 Takes the tool's ability; the rule is ToolPermissions::tool_refusal().
	 * @param \WP_Ability $ability The tool's ability.
	 * @param int|null    $user_id Who would use it, or null for the person making the request.
	 * @return string|null UNAVAILABLE_WRITE_TOOLS_OFF, UNAVAILABLE_PERMISSION_NEVER, UNAVAILABLE_MODULE_OFF,
	 *                     UNAVAILABLE_PAGES, or null when available.
	 */
	public function unavailable_reason( \WP_Ability $ability, ?int $user_id = null ): ?string {
		$plume = (array) $ability->get_meta_item( 'plume' );

		$reason = ToolPermissions::tool_refusal(
			(bool) ( $plume['writes'] ?? false ),
			\is_string( $plume['action'] ?? null ) ? $plume['action'] : null,
			\is_string( $plume['module'] ?? null ) ? $plume['module'] : null
		);
		if ( null === $reason && ! empty( $plume['pages'] ) && null !== PageCreation::refusal( $user_id ?? \get_current_user_id() ) ) {
			return self::UNAVAILABLE_PAGES;
		}

		return $reason;
	}

	/**
	 * Return the list of allowed post types, honouring developer filter overrides.
	 *
	 * @return array
	 */
	public function allowed_post_types(): array {
		return self::site_post_types();
	}

	/**
	 * The same list, for code that has no registry: the site brief, the post picker and the chat prompt.
	 *
	 * @since 2.7.0
	 * @return array
	 */
	public static function site_post_types(): array {
		return (array) \apply_filters(
			'plume_allowed_post_types',
			\get_option( 'plume_allowed_post_types', [ 'post', 'page' ] )
		);
	}

	/**
	 * Find the ability behind each tool name.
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

			$tool = $plume['tool'];
			// A plugin that registers before Plume must not take over one of Plume's tool names.
			if ( isset( $this->abilities[ $tool ] ) && ToolAbilities::ability_name( $tool ) !== $ability->get_name() ) {
				continue;
			}

			$this->abilities[ $tool ] = $ability;
		}
	}
}
