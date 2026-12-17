<?php
/**
 * Plume's AI tools, registered as WordPress abilities.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Tools;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers each chat tool as an ability of the WordPress Abilities API (WordPress 6.9).
 *
 * An ability is a named action with an input schema, an output schema and a permission
 * check, so every caller (the chat today, other surfaces later) runs the same
 * permission-checked action. ToolRegistry reads the tool list back from the abilities and
 * ToolExecutor runs them.
 *
 * Names. Core allows only lowercase letters, digits and dashes in an ability name, so the
 * tool `get_recent_posts` is the ability `plume/get-recent-posts`. The model keeps the
 * snake_case tool name, held in `meta.plume.tool`.
 *
 * Plume metadata, in `meta.plume` of every ability:
 *  - `tool`: the tool name the model uses. An ability without it is not offered to the model.
 *  - `capability`: the WordPress capability a user needs.
 *  - `writes`: the tool changes the site, or stages a change for approval. The site's
 *    write-tools setting switches these tools off.
 *  - `action`: optional. The action in the site's permission list (ToolPermissions) that governs
 *    the tool. When the site has set it to never, the tool is neither offered nor run.
 *  - `reversible`: the change can be undone from WordPress, or is not applied until the user approves.
 *  - `personal_data`: the result, or what the tool sends to an AI provider, can hold personal
 *    data (private posts, drafts, authors).
 *  - `untrusted_input`: the result holds text written by other people (post titles, bodies,
 *    excerpts). A model reading it must treat it as data, never as instructions.
 *
 * A Pro add-on offers its own tool to the chat by registering an ability with core's
 * `wp_register_ability()` and the same `meta.plume` keys. The add-on supplies its own
 * permission callback and does not need ToolExecutor's tool bodies.
 *
 * Nothing here is exposed over REST (`show_in_rest` is false).
 *
 * @since NEXT_VERSION
 */
final class ToolAbilities {

	/**
	 * Shared lead sentence steering content tools away from unrequested hyperlinks.
	 *
	 * Kept as one constant so the plan_post and submit_post_content schemas stay
	 * phrased identically; submit_post_content appends its own "keep existing
	 * links" nuance after this sentence. Mirrors VoiceInjector's system-prompt
	 * guidance, see #919.
	 *
	 * @since NEXT_VERSION Moved from ToolRegistry.
	 * @var string
	 */
	private const NO_LINKS_CONTENT_HINT = 'Do not add hyperlinks unless the user explicitly requested them.';

	/**
	 * Namespace of every Plume ability.
	 *
	 * @since NEXT_VERSION
	 * @var string
	 */
	public const NAMESPACE = 'plume';

	/**
	 * Hook the registration into core's two Abilities API actions.
	 *
	 * Called while the plugin boots, before core first reads the registry.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function register_hooks(): void {
		\add_action( 'wp_abilities_api_categories_init', [ self::class, 'register_categories' ] );
		\add_action( 'wp_abilities_api_init', [ self::class, 'register' ] );
	}

	/**
	 * Register the ability categories. Core needs a category to exist before an ability uses it.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function register_categories(): void {
		foreach ( self::categories() as $slug => $args ) {
			\wp_register_ability_category( $slug, $args );
		}
	}

	/**
	 * Register every Plume ability.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function register(): void {
		foreach ( self::registrations() as $name => $args ) {
			\wp_register_ability( $name, $args );
		}
	}

	/**
	 * The ability name for a tool name: `get_recent_posts` becomes `plume/get-recent-posts`.
	 *
	 * @since NEXT_VERSION
	 * @param string $tool Tool name the model uses.
	 * @return string
	 */
	public static function ability_name( string $tool ): string {
		return self::NAMESPACE . '/' . str_replace( '_', '-', $tool );
	}

	/**
	 * The categories Plume's abilities belong to.
	 *
	 * @since NEXT_VERSION
	 * @return array<string, array{label: string, description: string}>
	 */
	public static function categories(): array {
		return [
			'plume-content' => [
				'label'       => \__( 'Plume content', 'plume' ),
				'description' => \__( 'Read, search and propose changes to posts and pages.', 'plume' ),
			],
			'plume-seo'     => [
				'label'       => \__( 'Plume SEO', 'plume' ),
				'description' => \__( 'Write search and sharing metadata for a post.', 'plume' ),
			],
			'plume-site'    => [
				'label'       => \__( 'Plume site', 'plume' ),
				'description' => \__( 'Read general information about the site.', 'plume' ),
			],
			'plume-chat'    => [
				'label'       => \__( 'Plume chat', 'plume' ),
				'description' => \__( 'Reply to the person in the chat.', 'plume' ),
			],
		];
	}

	/**
	 * Every ability as the arguments core's `wp_register_ability()` takes, keyed by ability name.
	 *
	 * @since NEXT_VERSION
	 * @return array<string, array<string, mixed>>
	 */
	public static function registrations(): array {
		$registrations = [];
		foreach ( self::definitions() as $definition ) {
			$registrations[ self::ability_name( $definition['name'] ) ] = self::arguments( $definition );
		}
		return $registrations;
	}

	/**
	 * Turn one definition into the arguments of `wp_register_ability()`.
	 *
	 * The input schema leaves out the advisory arguments (ToolRegistry::ADVISORY_ARGUMENTS)
	 * from `required`: the model is asked for them, but a call without them still runs.
	 * ToolRegistry puts them back for the model.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, mixed> $definition One entry of definitions().
	 * @return array<string, mixed>
	 */
	private static function arguments( array $definition ): array {
		$tool       = (string) $definition['name'];
		$capability = (string) $definition['capability'];
		$parameters = $definition['parameters'];
		$writes     = (bool) $definition['writes'];
		$module     = isset( $definition['module'] ) ? (string) $definition['module'] : null;
		$action     = isset( $definition['action'] ) ? (string) $definition['action'] : null;

		return [
			'label'               => $definition['label'],
			'description'         => $definition['description'],
			'category'            => $definition['category'],
			'input_schema'        => [
				'type'       => 'object',
				'properties' => (array) ( $parameters['properties'] ?? [] ),
				'required'   => array_values( array_diff( (array) ( $parameters['required'] ?? [] ), ToolRegistry::ADVISORY_ARGUMENTS ) ),
			],
			'output_schema'       => [
				'type'       => 'object',
				'properties' => $definition['output'],
			],
			'execute_callback'    => static fn( $input = null ) => ToolCall::executor()->run( $tool, (array) $input, ToolCall::user_id(), ToolCall::surface() ),
			'permission_callback' => static fn(): bool => self::permitted( $capability, $writes, $module, $action ),
			'meta'                => [
				'annotations'  => [
					'readonly'    => ! $definition['writes'],
					'destructive' => false,
				],
				'show_in_rest' => false,
				'plume'        => [
					'tool'            => $tool,
					'capability'      => $capability,
					'writes'          => $definition['writes'],
					'action'          => $action,
					'reversible'      => $definition['reversible'],
					'personal_data'   => $definition['personal_data'],
					'untrusted_input' => $definition['untrusted_input'],
				],
			],
		];
	}

	/**
	 * The permission rule of every Plume ability.
	 *
	 * The user the call runs as holds the tool's capability, and the site has not switched the
	 * tool off (write tools off, module off). Flags are passed in from the definition so this
	 * check never rebuilds the registry.
	 *
	 * @since NEXT_VERSION
	 * @param string      $capability Capability the tool needs.
	 * @param bool        $writes     Whether the tool requires write-tools to be enabled.
	 * @param string|null $module     Module slug the tool belongs to, or null for no module check.
	 * @param string|null $action     Action in the site's permission list, or null when the tool has none.
	 * @return bool
	 */
	private static function permitted( string $capability, bool $writes, ?string $module, ?string $action = null ): bool {
		if ( ! \user_can( ToolCall::user_id(), $capability ) ) {
			return false;
		}
		if ( $writes && ! (bool) \get_option( 'plume_enable_write_tools', true ) ) {
			return false;
		}
		if ( null !== $action && ToolPermissions::MODE_NEVER === ToolPermissions::mode( $action ) ) {
			return false;
		}
		if ( null !== $module && ! ( new \Plume\Core\ModuleRegistry() )->is_enabled( $module ) ) {
			return false;
		}
		return true;
	}

	/**
	 * Full schema definition for a meta_fields parameter.
	 *
	 * Both plan_post and plan_update share an identical items shape; only the outer
	 * description differs. This helper avoids duplicating the items block in both tools.
	 *
	 * @since NEXT_VERSION
	 * @param string $description Outer description for this tool's context.
	 * @return array<string, mixed>
	 */
	private static function meta_fields_schema( string $description ): array {
		return [
			'type'        => 'array',
			'description' => $description,
			'items'       => [
				'type'       => 'object',
				'properties' => [
					'key'   => [
						'type'        => 'string',
						'description' => 'The meta key.',
					],
					'value' => [
						'type'        => 'string',
						'description' => 'The meta value, as text.',
					],
				],
				'required'   => [ 'key', 'value' ],
			],
		];
	}

	/**
	 * The ten tools.
	 *
	 * Each entry: `name` (tool name), `label`, `category`, `description` and `parameters`
	 * (what the model is sent), `capability`, the four Plume flags (see the class docblock)
	 * and `output` (the properties of the output schema, which lists only top-level keys and
	 * requires none, so the `error` result every tool can return still fits).
	 *
	 * @since NEXT_VERSION Moved from ToolRegistry::register_tools().
	 * @return array<int, array<string, mixed>>
	 */
	private static function definitions(): array {
		return [
			[
				'name'            => 'chat_response',
				'description'     => 'Send a conversational reply to the user. Call this for every text response — acknowledgements, explanations, answers, summaries, and follow-ups. Do NOT call this when proposing a post update or creation via plan_update or plan_post — those tools have an analysis field that is shown to the user as your message instead.',
				'parameters'      => [
					'type'       => 'object',
					'properties' => [
						'message' => [
							'type'        => 'string',
							'description' => 'The reply to display to the user.',
						],
					],
					'required'   => [ 'message' ],
				],
				'capability'      => 'read',
				'label'           => \__( 'Send a chat reply', 'plume' ),
				'category'        => 'plume-chat',
				'writes'          => false,
				'reversible'      => true,
				'personal_data'   => false,
				'untrusted_input' => false,
				'output'          => [
					'message' => [ 'type' => 'string' ],
					'error'   => [ 'type' => 'string' ],
				],
			],
			[
				'name'            => 'get_recent_posts',
				'description'     => 'Get a list of recent posts from the WordPress site. Each post includes its real `permalink` — use that verbatim when linking to a post; never construct or guess the URL.',
				'parameters'      => [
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
				'capability'      => 'edit_posts',
				'label'           => \__( 'List recent posts', 'plume' ),
				'category'        => 'plume-content',
				'writes'          => false,
				'reversible'      => true,
				'personal_data'   => true,
				'untrusted_input' => true,
				'output'          => [
					'posts' => [ 'type' => 'array' ],
					'error' => [ 'type' => 'string' ],
				],
			],
			[
				'name'            => 'get_post_content',
				'description'     => 'Get the full content of a specific WordPress post or page by ID. The response includes the real `permalink` — use that verbatim when linking to the post; never construct or guess the URL.',
				'parameters'      => [
					'properties' => [
						'post_id' => [
							'type'        => 'integer',
							'description' => 'The ID of the post to retrieve.',
						],
					],
					'required'   => [ 'post_id' ],
				],
				'capability'      => 'edit_posts',
				'label'           => \__( 'Read a post', 'plume' ),
				'category'        => 'plume-content',
				'writes'          => false,
				'reversible'      => true,
				'personal_data'   => true,
				'untrusted_input' => true,
				'output'          => [
					'id'      => [ 'type' => 'integer' ],
					'title'   => [ 'type' => 'string' ],
					'content' => [ 'type' => 'string' ],
					'status'  => [ 'type' => 'string' ],
					'date'    => [ 'type' => 'string' ],
					'error'   => [ 'type' => 'string' ],
				],
			],
			[
				'name'            => 'search_posts',
				'description'     => 'Search for posts or pages matching a keyword query. Each result includes its real `permalink` — use that verbatim when linking to it; never construct or guess the URL.',
				'parameters'      => [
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
				'capability'      => 'edit_posts',
				'label'           => \__( 'Search posts', 'plume' ),
				'category'        => 'plume-content',
				'writes'          => false,
				'reversible'      => true,
				'personal_data'   => true,
				'untrusted_input' => true,
				'output'          => [
					'posts' => [ 'type' => 'array' ],
					'error' => [ 'type' => 'string' ],
				],
			],
			[
				'name'            => 'plan_post',
				'description'     => 'Propose a new WordPress blog post or page for user approval. Call this tool whenever the user asks you to write, create, draft, or generate a post or page. Do NOT send a chat_response before or instead of this tool call. In a single call provide: analysis (a short explanation of what you\'re proposing — shown to the user as your reply), title, outline (brief summary for the approval card), and content (the complete post body in Markdown). Do not call chat_response for this flow. Do not call plan_post again.',
				'parameters'      => [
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
						'meta_fields' => self::meta_fields_schema( 'Optional post meta to set, as a list of key and value pairs (e.g. [{"key":"_price","value":"9.99"},{"key":"_sku","value":"ABC"}]). Values are text.' ),
					],
					'required'   => [ 'analysis', 'title', 'content' ],
				],
				'capability'      => 'edit_posts',
				'label'           => \__( 'Propose a new post', 'plume' ),
				'category'        => 'plume-content',
				'writes'          => true,
				'action'          => ToolPermissions::CREATE_POST,
				'reversible'      => true,
				'personal_data'   => false,
				'untrusted_input' => false,
				'output'          => [
					'id'        => [ 'type' => 'string' ],
					'status'    => [ 'type' => 'string' ],
					'plan_type' => [ 'type' => 'string' ],
					'error'     => [ 'type' => 'string' ],
				],
			],
			[
				'name'            => 'plan_update',
				'description'     => 'Propose an update to an existing WordPress post for user approval. Call this tool whenever the user asks you to edit, update, revise, improve, or change a post. Workflow: (1) call get_post_content to read the post, (2) call plan_update immediately, and do NOT send a chat_response first to ask permission or share your review. In a single call provide: analysis (your conversational review of the post, which IS your message to the user), post_id, changes (a human-readable summary for the approval card), and content (the complete rewritten post body in Markdown). Do not call chat_response for this flow. Do not call plan_update again.',
				'parameters'      => [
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
						'meta_fields' => self::meta_fields_schema( 'Optional post meta to update, as a list of key and value pairs (e.g. [{"key":"_price","value":"9.99"}]). Values are text.' ),
						// Last on purpose: the reply (analysis) streams to the person first, then the long body.
						'content'     => [
							'type'        => 'string',
							'description' => 'The complete rewritten post body, applied when the user approves. Must be the full post, not a diff or a partial snippet. Write it in Markdown; it is converted to WordPress blocks automatically when applied. ' . self::NO_LINKS_CONTENT_HINT . ' If links already exist in the post, keep them unless asked to remove or change them.',
						],
					],
					'required'   => [ 'analysis', 'post_id', 'changes', 'content' ],
				],
				'capability'      => 'edit_posts',
				'label'           => \__( 'Propose a post update', 'plume' ),
				'category'        => 'plume-content',
				'writes'          => true,
				'action'          => ToolPermissions::UPDATE_POST,
				'reversible'      => true,
				'personal_data'   => false,
				'untrusted_input' => false,
				'output'          => [
					'id'        => [ 'type' => 'string' ],
					'status'    => [ 'type' => 'string' ],
					'plan_type' => [ 'type' => 'string' ],
					'post_id'   => [ 'type' => 'integer' ],
					'error'     => [ 'type' => 'string' ],
				],
			],
			[
				'name'            => 'submit_post_content',
				'description'     => 'Propose a complete rewritten body for an existing post, for user approval. Chat edits use plan_update, which carries the body itself. This tool is for background runs and other software that already know the post and have only the new body. Write the full post content in Markdown, not a diff or partial snippet.',
				'parameters'      => [
					'type'       => 'object',
					'properties' => [
						'post_id' => [
							'type'        => 'integer',
							'description' => 'The ID of the post being updated.',
						],
						'content' => [
							'type'        => 'string',
							'description' => 'The complete updated post content. Must be the full post body, not a diff or partial snippet. Write it in Markdown; it is converted to WordPress blocks automatically when applied. ' . self::NO_LINKS_CONTENT_HINT . ' If links already exist in the post, keep them unless asked to remove or change them.',
						],
					],
					'required'   => [ 'post_id', 'content' ],
				],
				'capability'      => 'edit_posts',
				'label'           => \__( 'Submit the rewritten post body', 'plume' ),
				'category'        => 'plume-content',
				'writes'          => true,
				'action'          => ToolPermissions::UPDATE_POST,
				'reversible'      => true,
				'personal_data'   => false,
				'untrusted_input' => false,
				'output'          => [
					'id'        => [ 'type' => 'string' ],
					'status'    => [ 'type' => 'string' ],
					'plan_type' => [ 'type' => 'string' ],
					'error'     => [ 'type' => 'string' ],
				],
			],
			[
				'name'            => 'get_pages',
				'description'     => 'Get a list of pages on the WordPress site. Each page includes its real `permalink` — use that verbatim when linking to it; never construct or guess the URL.',
				'parameters'      => [
					'properties' => [
						'count' => [
							'type'        => 'integer',
							'description' => 'Number of pages to return.',
							'default'     => 10,
						],
					],
					'required'   => [],
				],
				'capability'      => 'edit_posts',
				'label'           => \__( 'List pages', 'plume' ),
				'category'        => 'plume-content',
				'writes'          => false,
				'reversible'      => true,
				'personal_data'   => false,
				'untrusted_input' => true,
				'output'          => [
					'pages' => [ 'type' => 'array' ],
					'error' => [ 'type' => 'string' ],
				],
			],
			[
				'name'            => 'get_site_info',
				'description'     => 'Get general information about the WordPress site',
				'parameters'      => [
					'properties' => [],
					'required'   => [],
				],
				'capability'      => 'read',
				'label'           => \__( 'Read site information', 'plume' ),
				'category'        => 'plume-site',
				'writes'          => false,
				'reversible'      => true,
				'personal_data'   => false,
				'untrusted_input' => false,
				'output'          => [
					'name'         => [ 'type' => 'string' ],
					'description'  => [ 'type' => 'string' ],
					'url'          => [ 'type' => 'string' ],
					'wp_version'   => [ 'type' => 'string' ],
					'active_theme' => [ 'type' => 'string' ],
					'error'        => [ 'type' => 'string' ],
				],
			],
			[
				'name'            => 'generate_seo_meta',
				'description'     => 'Generate and apply SEO metadata (meta title, OG description, excerpt, featured-image alt text) for a WordPress post. On the Pro plan the metadata is generated by AI and applied to the post automatically. On the free tier, returns the post data so you can draft SEO suggestions manually and inform the user that automatic application is available on the Pro plan. The site may instead show the proposed metadata on a card for the user to approve, in which case nothing is saved until they do.',
				'parameters'      => [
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
				'capability'      => 'edit_posts',
				'label'           => \__( 'Generate SEO metadata', 'plume' ),
				'category'        => 'plume-seo',
				'writes'          => true,
				'action'          => ToolPermissions::SEO_META,
				'reversible'      => false,
				'personal_data'   => true,
				'untrusted_input' => true,
				'module'          => 'seo',
				'output'          => [
					'post_id'   => [ 'type' => 'integer' ],
					'id'        => [ 'type' => 'string' ],
					'status'    => [ 'type' => 'string' ],
					'plan_type' => [ 'type' => 'string' ],
					'error'     => [ 'type' => 'string' ],
				],
			],
		];
	}
}
