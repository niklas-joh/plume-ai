<?php
/**
 * Immutable value object describing a single AI tool definition.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Tools;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Immutable value object describing a single AI tool.
 */
final class ToolDefinition {

	/**
	 * Create a tool definition.
	 *
	 * @since 1.0.0
	 * @since NEXT_VERSION Accepts `$action`.
	 * @param string      $name                 Tool name used by the AI provider (snake_case).
	 * @param string      $description          Human-readable description sent to the provider.
	 * @param array       $parameters           JSON Schema object describing the tool's parameters.
	 * @param string      $capability           WordPress capability required to call this tool.
	 * @param bool        $requires_write_tools Whether the tool requires the write-tools setting to be enabled.
	 * @param string|null $action               Entry of the site's permission list this tool belongs to (ToolPermissions), or null for a tool that only reads.
	 */
	public function __construct(
		public readonly string $name,
		public readonly string $description,
		public readonly array $parameters,
		public readonly string $capability = 'edit_posts',
		public readonly bool $requires_write_tools = false,
		public readonly ?string $action = null,
	) {}
}
