<?php
/**
 * The parts of WordPress's MCP plugin that Plume calls, for static analysis and tests, where
 * the plugin itself is not installed.
 *
 * @package Plume
 */

// phpcs:ignoreFile

declare( strict_types=1 );

namespace WP\MCP\Domain\Tools;

class McpTool {

	/**
	 * A tool from its parts.
	 *
	 * @param array<string, mixed> $config Name, handler and the rest.
	 * @return self|\WP_Error
	 */
	public static function fromArray( array $config ) {
		return (object) $config;
	}
}

namespace WP\MCP\Domain\Resources;

class McpResource {

	/**
	 * A resource from its parts.
	 *
	 * @param array<string, mixed> $config Address, handler and the rest.
	 * @return self|\WP_Error
	 */
	public static function fromArray( array $config ) {
		return (object) $config;
	}
}
