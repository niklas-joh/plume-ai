<?php
/**
 * A tool registry holding hand-made tools, to test how a run treats tools that forget their labels.
 *
 * @package Plume\Tests\Integration\Runs
 */

declare( strict_types=1 );

namespace Plume\Tests\Integration\Runs;

use Plume\Tools\ToolDefinition;
use Plume\Tools\ToolRegistry;

/**
 * Holds tools built from `meta.plume` arrays, and counts how often each one runs.
 *
 * @since NEXT_VERSION
 */
final class FakeToolRegistry extends ToolRegistry {

	/**
	 * Times each tool's body ran, by tool name.
	 *
	 * @var array<string,int>
	 */
	public array $ran = [];

	/**
	 * Abilities by tool name.
	 *
	 * @var array<string,\WP_Ability>
	 */
	private array $fake_abilities = [];

	/**
	 * Tool definitions by tool name.
	 *
	 * @var array<string,ToolDefinition>
	 */
	private array $fake_tools = [];

	/**
	 * Add a tool that takes no arguments.
	 *
	 * @since NEXT_VERSION
	 * @param string              $tool  Tool name.
	 * @param array<string,mixed> $plume The tool's `meta.plume`, without `tool` and `capability`.
	 * @return self
	 */
	public function with_tool( string $tool, array $plume ): self {
		$this->fake_abilities[ $tool ] = new \WP_Ability(
			'plume/' . str_replace( '_', '-', $tool ),
			[
				'label'               => $tool,
				'description'         => 'Test tool ' . $tool,
				'category'            => 'plume-content',
				'input_schema'        => [
					'type'       => 'object',
					'properties' => new \stdClass(),
				],
				'execute_callback'    => function () use ( $tool ): array {
					$this->ran[ $tool ] = ( $this->ran[ $tool ] ?? 0 ) + 1;
					return [ 'ok' => true ];
				},
				'permission_callback' => static fn(): bool => true,
				'meta'                => [
					'plume' => $plume + [
						'tool'       => $tool,
						'capability' => 'edit_posts',
					],
				],
			]
		);
		$this->fake_tools[ $tool ]     = new ToolDefinition( $tool, 'Test tool ' . $tool, [ 'properties' => new \stdClass() ] );
		return $this;
	}

	/**
	 * The ability behind a tool.
	 *
	 * @since NEXT_VERSION
	 * @param string $name Tool name.
	 * @return \WP_Ability|null
	 */
	public function ability( string $name ): ?\WP_Ability {
		return $this->fake_abilities[ $name ] ?? null;
	}

	/**
	 * A tool definition.
	 *
	 * @since NEXT_VERSION
	 * @param string $name Tool name.
	 * @return ToolDefinition|null
	 */
	public function find( string $name ): ?ToolDefinition {
		return $this->fake_tools[ $name ] ?? null;
	}
}
