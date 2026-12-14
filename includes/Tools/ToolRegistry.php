<?php
/**
 * Registers all available AI tools and formats them for each provider's wire format.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Tools;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers all available tools and formats them for each AI provider's wire format.
 */
class ToolRegistry {

	/**
	 * Write tools that may only be invoked once per conversation turn.
	 *
	 * Consumed by ChatRestController's strip guard; defined here beside the tool
	 * definitions so a plan-tool rename cannot silently desync the guard from the
	 * tools it removes after first use.
	 *
	 * @since 1.11.0
	 * @var string[]
	 */
	public const SINGLE_USE_TOOLS = [ 'plan_post', 'plan_update', 'submit_post_content' ];

	/**
	 * Reason code: the tool writes and the site has switched writing off.
	 *
	 * @since NEXT_VERSION
	 * @var string
	 */
	public const UNAVAILABLE_WRITE_TOOLS_OFF = 'write_tools_off';

	/**
	 * Reason code: the tool belongs to a module the site has switched off.
	 *
	 * @since NEXT_VERSION
	 * @var string
	 */
	public const UNAVAILABLE_MODULE_OFF = 'module_off';

	/**
	 * Reason code: the site's permission list says the assistant may never do what the tool does.
	 *
	 * @since NEXT_VERSION
	 * @var string
	 */
	public const UNAVAILABLE_PERMISSION_NEVER = 'permission_never';

	/**
	 * Shared lead sentence steering content tools away from unrequested hyperlinks.
	 *
	 * Kept as one constant so the plan_post and submit_post_content schemas stay
	 * phrased identically; submit_post_content appends its own "keep existing
	 * links" nuance after this sentence. Mirrors VoiceInjector's system-prompt
	 * guidance, see #919.
	 *
	 * @since 1.13.1
	 * @var string
	 */
	private const NO_LINKS_CONTENT_HINT = 'Do not add hyperlinks unless the user explicitly requested them.';

	/**
	 * Tools that belong to a module, keyed by tool name. A tool is offered only
	 * while its module is enabled.
	 *
	 * @since 2.3.0
	 * @var array<string, string>
	 */
	private const TOOL_MODULES = [ 'generate_seo_meta' => 'seo' ];

	/**
	 * All registered tool definitions.
	 *
	 * @var ToolDefinition[]
	 */
	private array $tools = [];

	/**
	 * Register all built-in tool definitions on construction.
	 *
	 * @since 1.0.0
	 */
	public function __construct() {
		$this->register_tools();
	}

	// -------------------------------------------------------------------------
	// Public API
	// -------------------------------------------------------------------------

	/**
	 * Return tools formatted for the given provider slug.
	 *
	 * Write tools are omitted when the plume_enable_write_tools option is falsy,
	 * and module tools (TOOL_MODULES) when their module is disabled.
	 *
	 * @since 2.3.0 Omits module tools whose module is disabled.
	 * @param string $provider_slug One of: claude, openai, gemini, ollama.
	 * @return array
	 */
	public function get_for_provider( string $provider_slug ): array {
		// Read per call, not on construction, so a settings change applies to the next turn.
		$write_enabled = $this->write_tools_enabled();
		$modules       = new \Plume\Core\ModuleRegistry();

		$tools = array_filter(
			$this->tools,
			fn( ToolDefinition $tool ): bool => null === $this->unavailable_reason( $tool, $write_enabled, $modules )
		);

		return match ( $provider_slug ) {
			'claude' => $this->format_claude( array_values( $tools ) ),
			'openai' => $this->format_openai( array_values( $tools ) ),
			'gemini' => $this->format_gemini( array_values( $tools ) ),
			'proxy'  => $this->format_proxy( array_values( $tools ) ),
			default  => [],  // ollama and unknown providers.
		};
	}

	/**
	 * Return all registered tool definitions.
	 *
	 * @since NEXT_VERSION
	 * @return ToolDefinition[]
	 */
	public function get_all(): array {
		return $this->tools;
	}

	/**
	 * Find a registered tool by name.
	 *
	 * @since NEXT_VERSION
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
	 * @since NEXT_VERSION
	 * @return bool
	 */
	public function write_tools_enabled(): bool {
		return (bool) \get_option( 'plume_enable_write_tools', true );
	}

	/**
	 * Why a tool cannot be used on this site right now, or null when it can.
	 *
	 * The single rule behind both halves of the same question: which tools the
	 * model is offered (get_for_provider) and which a call may run (ToolGate). A
	 * model can name a tool it was never offered, for example from an earlier
	 * turn, so running must apply the same rule as offering.
	 *
	 * @since NEXT_VERSION
	 * @param ToolDefinition                  $tool          Tool to check.
	 * @param bool|null                       $write_enabled Write setting, read when null. Callers that check many tools pass it so it is read once.
	 * @param \Plume\Core\ModuleRegistry|null $modules       Module registry, created when null. Passed for the same reason.
	 * @return string|null UNAVAILABLE_WRITE_TOOLS_OFF, UNAVAILABLE_MODULE_OFF, UNAVAILABLE_PERMISSION_NEVER, or null when available.
	 */
	public function unavailable_reason( ToolDefinition $tool, ?bool $write_enabled = null, ?\Plume\Core\ModuleRegistry $modules = null ): ?string {
		$write_enabled ??= $this->write_tools_enabled();
		if ( $tool->requires_write_tools && ! $write_enabled ) {
			return self::UNAVAILABLE_WRITE_TOOLS_OFF;
		}

		if ( isset( self::TOOL_MODULES[ $tool->name ] ) ) {
			$modules ??= new \Plume\Core\ModuleRegistry();
			if ( ! $modules->is_enabled( self::TOOL_MODULES[ $tool->name ] ) ) {
				return self::UNAVAILABLE_MODULE_OFF;
			}
		}

		if ( null !== $tool->action && ToolPermissions::MODE_NEVER === ToolPermissions::mode( $tool->action ) ) {
			return self::UNAVAILABLE_PERMISSION_NEVER;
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
	 * Instantiate and register all built-in tool definitions.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	private function register_tools(): void {
		$this->tools[] = new ToolDefinition(
			name:                'chat_response',
			description:         'Send a conversational reply to the user. Call this for every text response — acknowledgements, explanations, answers, summaries, and follow-ups. Do NOT call this when proposing a post update or creation via plan_update or plan_post — those tools have an analysis field that is shown to the user as your message instead.',
			parameters:          [
				'type'       => 'object',
				'properties' => [
					'message' => [
						'type'        => 'string',
						'description' => 'The reply to display to the user.',
					],
				],
				'required'   => [ 'message' ],
			],
			capability:          'read',
			requires_write_tools: false,
		);

		$this->tools[] = new ToolDefinition(
			name: 'get_recent_posts',
			description: 'Get a list of recent posts from the WordPress site. Each post includes its real `permalink` — use that verbatim when linking to a post; never construct or guess the URL.',
			parameters: [
				'properties' => [
					'post_type' => [
						'type'        => 'string',
						'description' => 'The post type to retrieve.',
						'default'     => 'post',
					],
					'count'     => [
						'type'        => 'integer',
						'description' => 'Number of posts to return (1–20).',
						'minimum'     => 1,
						'maximum'     => 20,
						'default'     => 5,
					],
					'status'    => [
						'type'        => 'string',
						'description' => 'Post status filter.',
						'default'     => 'publish',
					],
				],
				'required'   => [],
			],
			capability: 'edit_posts',
			requires_write_tools: false,
		);

		$this->tools[] = new ToolDefinition(
			name: 'get_post_content',
			description: 'Get the full content of a specific WordPress post or page by ID. The response includes the real `permalink` — use that verbatim when linking to the post; never construct or guess the URL.',
			parameters: [
				'properties' => [
					'post_id' => [
						'type'        => 'integer',
						'description' => 'The ID of the post to retrieve.',
					],
				],
				'required'   => [ 'post_id' ],
			],
			capability: 'edit_posts',
			requires_write_tools: false,
		);

		$this->tools[] = new ToolDefinition(
			name: 'search_posts',
			description: 'Search for posts or pages matching a keyword query. Each result includes its real `permalink` — use that verbatim when linking to it; never construct or guess the URL.',
			parameters: [
				'properties' => [
					'query'     => [
						'type'        => 'string',
						'description' => 'The search query string.',
					],
					'post_type' => [
						'type'        => 'string',
						'description' => 'Post type to search within.',
						'default'     => 'post',
					],
					'count'     => [
						'type'        => 'integer',
						'description' => 'Number of results to return.',
						'default'     => 5,
					],
				],
				'required'   => [ 'query' ],
			],
			capability: 'edit_posts',
			requires_write_tools: false,
		);

		$this->tools[] = new ToolDefinition(
			name:                'plan_post',
			description:         'Propose a new WordPress blog post or page for user approval. Call this tool whenever the user asks you to write, create, draft, or generate a post or page. Do NOT send a chat_response before or instead of this tool call. In a single call provide: analysis (a short explanation of what you\'re proposing — shown to the user as your reply), title, outline (brief summary for the approval card), and content (the complete post body in Markdown). Do not call chat_response for this flow. Do not call plan_post again.',
			parameters:          [
				'type'       => 'object',
				'properties' => [
					'analysis'    => [
						'type'        => 'string',
						'description' => '1–2 sentences explaining what you\'re creating and why — shown to the user as your reply; keep it concise.',
					],
					'title'       => [
						'type'        => 'string',
						'description' => 'The post title.',
					],
					'status'      => [
						'type'        => 'string',
						'enum'        => [ 'draft', 'publish', 'pending' ],
						'description' => 'Publication status.',
					],
					'outline'     => [
						'type'        => 'string',
						'description' => 'A brief summary of the post shown to the user on the approval card: key sections, topics, and angle. 1–3 sentences.',
					],
					'content'     => [
						'type'        => 'string',
						'description' => 'The complete post body to publish when the user approves. Must be the full content, not an outline or summary. Write it in Markdown; it is converted to WordPress blocks automatically when applied. ' . self::NO_LINKS_CONTENT_HINT,
					],
					'post_type'   => [
						'type'        => 'string',
						'description' => 'Post type (e.g. post, page, product). Must be in the site\'s allowed post types.',
					],
					'meta_fields' => [
						'type'                 => 'object',
						'description'          => 'Optional post meta key/value pairs to set (e.g. {"_price":"9.99","_sku":"ABC"}). String values only.',
						'additionalProperties' => [ 'type' => 'string' ],
					],
				],
				'required'   => [ 'analysis', 'title', 'content' ],
			],
			capability:          'edit_posts',
			requires_write_tools: true,
			action:              ToolPermissions::CREATE_POST,
		);

		$this->tools[] = new ToolDefinition(
			name:                'plan_update',
			description:         'Propose an update to an existing WordPress post for user approval. Call this tool whenever the user asks you to edit, update, revise, improve, or change a post. Workflow: (1) call get_post_content to read the post, (2) call plan_update immediately — do NOT send a chat_response first to ask permission or share your review, and do NOT include the rewritten post body here. In a single call provide: analysis (your conversational review of the post — this IS your message to the user), post_id, and changes (a human-readable summary for the approval card). Immediately after this call returns, you MUST call submit_post_content with the complete rewritten post body — it is the only tool available to you on that next turn. Do not call chat_response for this flow.',
			parameters:          [
				'type'       => 'object',
				'properties' => [
					'analysis'    => [
						'type'        => 'string',
						'description' => '2–3 sentences summarising what you found and what you\'re changing — shown to the user as your message; keep it concise.',
					],
					'post_id'     => [
						'type'        => 'integer',
						'description' => 'The ID of the post to update.',
					],
					'changes'     => [
						'type'        => 'string',
						'description' => 'Human-readable summary of what is being changed. Shown to the user on the approval card (e.g. "Made the intro punchier and tightened the conclusion").',
					],
					'new_title'   => [
						'type'        => 'string',
						'description' => 'The updated post title, if it is also changing. Omit if the title stays the same.',
					],
					'status'      => [
						'type'        => 'string',
						'enum'        => [ 'draft', 'publish', 'pending' ],
						'description' => 'New publication status, if changing.',
					],
					'meta_fields' => [
						'type'                 => 'object',
						'description'          => 'Optional post meta key/value pairs to update (e.g. {"_price":"9.99"}). String values only.',
						'additionalProperties' => [ 'type' => 'string' ],
					],
				],
				'required'   => [ 'analysis', 'post_id', 'changes' ],
			],
			capability:          'edit_posts',
			requires_write_tools: true,
			action:              ToolPermissions::UPDATE_POST,
		);

		$this->tools[] = new ToolDefinition(
			name:                'submit_post_content',
			description:         'Submit the complete rewritten post body for the update you just proposed via plan_update. Call this immediately after plan_update returns — it is the only tool you can call on this turn. Write the full post content in Markdown, not a diff or partial snippet; the entire response budget for this turn is reserved for it, so do not add commentary — the analysis you already gave in plan_update is shown to the user as your message.',
			parameters:          [
				'type'       => 'object',
				'properties' => [
					'post_id' => [
						'type'        => 'integer',
						'description' => 'The ID of the post being updated — must match the post_id given to plan_update.',
					],
					'content' => [
						'type'        => 'string',
						'description' => 'The complete updated post content. Must be the full post body, not a diff or partial snippet. Write it in Markdown; it is converted to WordPress blocks automatically when applied. ' . self::NO_LINKS_CONTENT_HINT . ' If links already exist in the post, keep them unless asked to remove or change them.',
					],
				],
				'required'   => [ 'post_id', 'content' ],
			],
			capability:          'edit_posts',
			requires_write_tools: true,
			action:              ToolPermissions::UPDATE_POST,
		);

		$this->tools[] = new ToolDefinition(
			name: 'get_pages',
			description: 'Get a list of pages on the WordPress site. Each page includes its real `permalink` — use that verbatim when linking to it; never construct or guess the URL.',
			parameters: [
				'properties' => [
					'count' => [
						'type'        => 'integer',
						'description' => 'Number of pages to return.',
						'default'     => 10,
					],
				],
				'required'   => [],
			],
			capability: 'edit_posts',
			requires_write_tools: false,
		);

		$this->tools[] = new ToolDefinition(
			name: 'get_site_info',
			description: 'Get general information about the WordPress site',
			parameters: [
				'properties' => new \stdClass(),
				'required'   => [],
			],
			capability: 'read',
			requires_write_tools: false,
		);

		$this->tools[] = new ToolDefinition(
			name:                 'generate_seo_meta',
			description:          'Generate and apply SEO metadata (meta title, OG description, excerpt, featured-image alt text) for a WordPress post. On the Pro plan the metadata is generated by AI and applied to the post automatically. On the free tier, returns the post data so you can draft SEO suggestions manually and inform the user that automatic application is available on the Pro plan.',
			parameters:           [
				'type'       => 'object',
				'properties' => [
					'post_id'        => [
						'type'        => 'integer',
						'description' => 'The ID of the post to optimise.',
					],
					'describe_image' => [
						'type'        => 'boolean',
						'description' => "Set to true only when the user asks to write or update the featured image's alt text. Sends the image to the AI provider.",
					],
				],
				'required'   => [ 'post_id' ],
			],
			capability:           'edit_posts',
			requires_write_tools: true,
		);
	}

	// -------------------------------------------------------------------------
	// Wire-format formatters
	// -------------------------------------------------------------------------

	/**
	 * Format tools for the Anthropic Claude API.
	 *
	 * @since 1.0.0
	 * @param ToolDefinition[] $tools Tool definitions to format.
	 * @return array
	 */
	private function format_claude( array $tools ): array {
		return array_map(
			static function ( ToolDefinition $tool ): array {
				return [
					'name'         => $tool->name,
					'description'  => $tool->description,
					'input_schema' => [
						'type'       => 'object',
						'properties' => ! empty( $tool->parameters['properties'] ) ? $tool->parameters['properties'] : new \stdClass(),
						'required'   => $tool->parameters['required'] ?? [],
					],
				];
			},
			$tools
		);
	}

	/**
	 * Format tools for the OpenAI API.
	 *
	 * @since 1.0.0
	 * @param ToolDefinition[] $tools Tool definitions to format.
	 * @return array
	 */
	private function format_openai( array $tools ): array {
		return array_map(
			static function ( ToolDefinition $tool ): array {
				return [
					'type'     => 'function',
					'function' => [
						'name'        => $tool->name,
						'description' => $tool->description,
						'parameters'  => [
							'type'       => 'object',
							'properties' => ! empty( $tool->parameters['properties'] ) ? $tool->parameters['properties'] : new \stdClass(),
							'required'   => $tool->parameters['required'] ?? [],
						],
					],
				];
			},
			$tools
		);
	}

	/**
	 * Format tools for the Google Gemini API.
	 *
	 * @since 1.0.0
	 * @param ToolDefinition[] $tools Tool definitions to format.
	 * @return array
	 */
	private function format_gemini( array $tools ): array {
		$declarations = array_map(
			static function ( ToolDefinition $tool ): array {
				return [
					'name'        => $tool->name,
					'description' => $tool->description,
					'parameters'  => [
						'type'       => 'OBJECT',
						'properties' => ! empty( $tool->parameters['properties'] ) ? $tool->parameters['properties'] : new \stdClass(),
						'required'   => $tool->parameters['required'] ?? [],
					],
				];
			},
			$tools
		);

		return [ [ 'functionDeclarations' => $declarations ] ];
	}

	/**
	 * Format tools in the canonical provider-neutral format for the proxy.
	 *
	 * The Worker (plume-proxy) receives this format and translates it to the
	 * wire format required by the target provider. Using a single canonical shape
	 * here keeps the PHP side decoupled from provider-specific schema conventions.
	 *
	 * @since 1.0.0
	 * @param ToolDefinition[] $tools Tool definitions to format.
	 * @return array<int, array<string, mixed>> Canonical tool definitions.
	 */
	private function format_proxy( array $tools ): array {
		return array_map(
			static function ( ToolDefinition $tool ): array {
				return [
					'name'        => $tool->name,
					'description' => $tool->description,
					'parameters'  => [
						'type'       => 'object',
						'properties' => ! empty( $tool->parameters['properties'] ) ? $tool->parameters['properties'] : new \stdClass(),
						'required'   => $tool->parameters['required'] ?? [],
					],
				];
			},
			$tools
		);
	}
}
