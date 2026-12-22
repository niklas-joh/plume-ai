<?php
/**
 * REST controller handling conversation and message endpoints for the chat feature.
 *
 * @package Plume
 */

declare( strict_types=1 );
namespace Plume\Modules\Chat;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Plume\Content\PostDrafting;
use Plume\Core\RestApi;
use Plume\DB\ConversationStore;
use Plume\Providers\ManagedCatalogue;
use Plume\Providers\ModelLabels;
use Plume\Providers\ProviderFactory;
use Plume\Providers\ProviderException;
use Plume\Providers\ProviderInterface;
use Plume\Rest\SseEmitter;
use Plume\Rest\StreamingCapability;
use Plume\Settings\ProviderSettings;
use Plume\Telemetry\Surface;
use Plume\Tools\ToolRegistry;
use Plume\Tools\ToolExecutor;
use Plume\Voice\VoiceInjector;
use Plume\Proxy\SiteRegistration;
use Plume\Tiers\TierManager;
use Plume\Tiers\UsageTracker;

/**
 * REST controller for chat conversations, providers, and post search.
 *
 * Routes:
 *   GET    /plume/v1/conversations               — list conversations
 *   POST   /plume/v1/conversations               — create conversation
 *   GET    /plume/v1/conversations/{id}/messages — get messages
 *   POST   /plume/v1/conversations/{id}/messages — send message (AI turn)
 *   PATCH  /plume/v1/conversations/{id}          — update conversation title
 *   DELETE /plume/v1/conversations/{id}          — delete conversation
 *   GET    /plume/v1/providers                   — list available providers
 *   GET    /plume/v1/search-posts                — search posts
 *
 * All routes require the edit_posts capability except delete, which also
 * allows manage_options to delete any conversation.
 */
class ChatRestController {

	/**
	 * Inject the tool registry and executor used during AI tool-call loops.
	 *
	 * @since 1.0.0
	 * @param ToolRegistry $tool_registry Registry of available tools.
	 * @param ToolExecutor $tool_executor Executor that dispatches tool calls.
	 */
	public function __construct(
		private readonly ToolRegistry $tool_registry,
		private readonly ToolExecutor $tool_executor,
	) {}

	/**
	 * Register all chat REST routes.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function register_routes(): void {

		register_rest_route(
			RestApi::API_NAMESPACE,
			'/conversations',
			[
				[
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => [ $this, 'list_conversations' ],
					'permission_callback' => [ $this, 'check_permission' ],
					// No sanitize_callback: core then validates type and minimum and returns 400 on bad input.
					'args'                => [
						'post_id' => [
							'type'    => 'integer',
							'default' => 0,
							'minimum' => 0,
						],
					],
				],
				[
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => [ $this, 'create_conversation' ],
					'permission_callback' => [ $this, 'check_permission' ],
					'args'                => [
						'title'   => [
							'type'    => 'string',
							'default' => '',
						],
						'post_id' => [
							'type'    => 'integer',
							'default' => 0,
						],
					],
				],
			]
		);

		register_rest_route(
			RestApi::API_NAMESPACE,
			'/conversations/(?P<id>\d+)/messages',
			[
				[
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => [ $this, 'get_messages' ],
					'permission_callback' => [ $this, 'check_permission' ],
				],
				[
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => [ $this, 'send_message' ],
					'permission_callback' => [ $this, 'check_permission' ],
					'args'                => [
						'content'         => [
							'type'              => 'string',
							'required'          => true,
							'sanitize_callback' => [ self::class, 'sanitise_message_content' ],
						],
						'provider'        => [
							'type'    => 'string',
							'default' => '',
							// `type` and `enum` only, and no callbacks on purpose. Core
							// enforces an `enum` through the `rest_parse_request_arg` default
							// that sanitize_params() injects only when `sanitize_callback` is
							// absent, and has_valid_params() runs a `validate_callback` only
							// when one is non-empty, with no fallback. So adding a
							// `sanitize_callback` here would silently disable the enum; if one
							// is ever genuinely needed it must be paired with
							// 'validate_callback' => 'rest_validate_request_arg'.
							// '' is in the set on purpose: the chat screen sends provider: ''
							// until one is picked, send_message() falls back to
							// plume_default_provider for it, and a `default` is validated too,
							// so without '' an omitted parameter would be refused.
							'enum'    => array_merge( [ '' ], ProviderFactory::NATIVE_PROVIDERS ),
						],
						'model'           => [
							'type'    => 'string',
							'default' => '',
						],
						'context_post_id' => [
							'type'    => 'integer',
							'default' => 0,
						],
						'surface'         => Surface::rest_arg(),
						// No callbacks, as for `provider`: core then enforces the enum.
						'starter'         => [
							'type'    => 'string',
							'default' => '',
							'enum'    => [ '', StarterRunner::WRITE_POST ],
						],
					],
				],
			]
		);

		register_rest_route(
			RestApi::API_NAMESPACE,
			'/conversations/(?P<id>\d+)/pending-plan',
			[
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => [ $this, 'get_pending_plan' ],
				'permission_callback' => [ $this, 'check_permission' ],
			]
		);

		register_rest_route(
			RestApi::API_NAMESPACE,
			'/conversations/(?P<id>\d+)',
			[
				[
					'methods'             => 'PATCH',
					'callback'            => [ $this, 'update_conversation' ],
					'permission_callback' => [ $this, 'check_permission' ],
					'args'                => [
						'title' => [
							'type'              => 'string',
							'required'          => true,
							'sanitize_callback' => 'sanitize_text_field',
							'maxLength'         => 100,
						],
					],
				],
				[
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => [ $this, 'delete_conversation' ],
					'permission_callback' => [ $this, 'check_permission' ],
				],
			]
		);

		register_rest_route(
			RestApi::API_NAMESPACE,
			'/providers',
			[
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => [ $this, 'list_providers' ],
				'permission_callback' => [ $this, 'check_permission' ],
			]
		);

		register_rest_route(
			RestApi::API_NAMESPACE,
			'/search-posts',
			[
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => [ $this, 'search_posts' ],
				'permission_callback' => [ $this, 'check_permission' ],
				'args'                => [
					'q' => [
						'type'              => 'string',
						'default'           => '',
						'sanitize_callback' => 'sanitize_text_field',
					],
				],
			]
		);
	}

	/**
	 * Return the current user's conversations, optionally only those for one post.
	 *
	 * @since 1.0.0
	 * @since 2.4.0 Filters by post_id when given.
	 * @param \WP_REST_Request $request Incoming REST request; optional `post_id`.
	 * @return \WP_REST_Response
	 */
	public function list_conversations( \WP_REST_Request $request ): \WP_REST_Response {
		$store         = $this->make_store();
		$conversations = $store->list_for_user( get_current_user_id(), 50, absint( $request->get_param( 'post_id' ) ) );
		$response      = array_map(
			fn( $c ) => [
				'id'         => (int) $c['id'],
				'title'      => $c['title'],
				'updated_at' => $c['updated_at'],
			],
			$conversations
		);
		return rest_ensure_response( $response );
	}

	/**
	 * Create a new conversation for the current user.
	 *
	 * @since 1.0.0
	 * @param \WP_REST_Request $request Incoming REST request.
	 * @return \WP_REST_Response 201 on success; 500 if the row could not be inserted.
	 */
	public function create_conversation( \WP_REST_Request $request ): \WP_REST_Response {
		$store         = $this->make_store();
		$post_id_param = $request->get_param( 'post_id' );
		$id            = $store->create(
			$request->get_param( 'title' ),
			! empty( $post_id_param ) ? (int) $post_id_param : null
		);
		if ( 0 === $id ) {
			return new \WP_REST_Response( [ 'message' => __( 'Failed to create conversation.', 'plume' ) ], 500 );
		}
		$conversation = $store->get_conversation( $id );
		if ( null === $conversation ) {
			return new \WP_REST_Response( [ 'message' => __( 'Failed to retrieve conversation.', 'plume' ) ], 500 );
		}
		return new \WP_REST_Response(
			[
				'id'         => (int) $conversation['id'],
				'title'      => $conversation['title'],
				'updated_at' => $conversation['updated_at'],
			],
			201
		);
	}

	/**
	 * Return all messages for the given conversation.
	 *
	 * @since 1.0.0
	 * @since 2.3.0 Assistant rows carry post_actions, rebuilt from the stored meta for
	 *                     the current user; the raw meta column is never returned.
	 * @since NEXT_VERSION Assistant rows carry steps (tool calls with labels), rebuilt from the stored meta.
	 * @param \WP_REST_Request $request Incoming REST request; must contain 'id' route parameter.
	 * @return \WP_REST_Response 200 with the conversation's messages; 403 if the conversation
	 *                           is not owned by the caller.
	 */
	public function get_messages( \WP_REST_Request $request ): \WP_REST_Response {
		$conv_id = (int) $request->get_param( 'id' );
		$user_id = \get_current_user_id();
		$store   = $this->make_store();

		$conv = $store->get_conversation( $conv_id );
		if ( ! $conv || $user_id !== (int) $conv['user_id'] ) {
			return new \WP_REST_Response( [ 'message' => __( 'Forbidden.', 'plume' ) ], 403 );
		}

		$messages = array_map(
			static function ( $message ) use ( $user_id ) {
				// Reply rows carry the provider's own model id (possibly a dated snapshot);
				// add a readable name beside it. Kept after the ownership check above.
				if ( is_array( $message ) && isset( $message['model'] ) ) {
					$message['model_label'] = ModelLabels::for_id( (string) $message['model'] );
				}
				if ( is_array( $message ) && array_key_exists( 'meta', $message ) ) {
					// Stored as {action, post_id} only: links and titles are rebuilt for this reader.
					if ( 'assistant' === ( $message['role'] ?? '' ) ) {
						$message['post_actions'] = ChatPostActions::hydrate( ChatPostActions::from_meta( $message['meta'] ), $user_id );
						// Labels are built now, in the reader's language; only tool, outcome and subject are stored.
						$message['steps'] = ChatSteps::hydrate( ChatSteps::from_meta( $message['meta'] ) );
					}
					unset( $message['meta'] );
				}
				return $message;
			},
			$store->get_messages( $conv_id )
		);

		return rest_ensure_response( $messages );
	}

	/**
	 * Return the plan this conversation is currently awaiting approval on, if any.
	 *
	 * Lets a reloaded page (or another device) re-open the review drawer. Reads
	 * the conversation→plan pointer set in send_message, then the plan transient
	 * itself; returns null and clears a stale pointer when the plan has been
	 * executed, dismissed, or has expired.
	 *
	 * @since 1.12.0
	 * @param \WP_REST_Request $request Incoming REST request with conversation 'id'.
	 * @return \WP_REST_Response Body is `{ pending_plan: object|null }`.
	 */
	public function get_pending_plan( \WP_REST_Request $request ): \WP_REST_Response {
		$conv_id = (int) $request->get_param( 'id' );
		$user_id = \get_current_user_id();

		$conv = $this->make_store()->get_conversation( $conv_id );
		if ( ! $conv || $user_id !== (int) $conv['user_id'] ) {
			return new \WP_REST_Response( [ 'pending_plan' => null ], 403 );
		}

		$pointer_key = TurnPersister::conv_pending_plan_key( $user_id, $conv_id );
		$plan_id     = \get_transient( $pointer_key );
		if ( false === $plan_id ) {
			return rest_ensure_response( [ 'pending_plan' => null ] );
		}

		$plan = \get_transient( \Plume\Tools\ToolExecutor::plan_transient_key( $user_id, (string) $plan_id ) );
		if ( false === $plan ) {
			// Plan executed, dismissed, or expired — drop the stale pointer.
			\delete_transient( $pointer_key );
			return rest_ensure_response( [ 'pending_plan' => null ] );
		}

		return rest_ensure_response( [ 'pending_plan' => $plan ] );
	}

	/**
	 * Append a user message and run an AI completion turn, including tool-call loops.
	 *
	 * Handles multi-step tool-call agentic loops up to 5 iterations.
	 * Provider 401/403 errors are mapped to 502 so the client cannot distinguish
	 * a plugin auth failure from a provider auth failure.
	 *
	 * @since 1.0.0
	 * @since 1.13.3 Returns 422 with code 'site_unreachable' instead of the generic
	 *                      503 'not_registered' when a permanent site-verification failure
	 *                      is on record (see SiteRegistration::get_unavailable_error()).
	 * @since 2.1.0 Returns 422 with code 'provider_key_missing' when the site has its own
	 *                      key for some provider but none for the requested one, which the managed
	 *                      service does not serve; otherwise a disabled managed provider is
	 *                      resolved to Claude at runtime (see ProviderFactory::resolve_text_slug()).
	 * @since 2.2.0 Removes the stored user message again when the provider fails, so a
	 *                      failed turn leaves no unanswered message behind.
	 * @since 2.3.0 Accepts `surface` (the plugin screen) and passes it to the provider
	 *                      metadata and to tool calls, for usage statistics only.
	 * @since 2.3.0 Response includes credit_status.
	 * @since 2.3.0 Response includes post_actions (see ChatPostActions::hydrate()), which
	 *                      are also stored with the reply so they survive a reload.
	 * @since 2.4.0 Split into prepare_turn(), run_turn() and finish_turn(); behaviour unchanged.
	 * @since 2.4.0 With `Accept: text/event-stream` (see wants_event_stream()) the reply is
	 *                     streamed as server-sent events once the user message is stored; every
	 *                     rejection before that point keeps its JSON status. Without the header
	 *                     the response is unchanged.
	 * @param \WP_REST_Request $request Incoming REST request.
	 * @return \WP_REST_Response 201 on success, with credit_status (see CreditStatus::for_user(),
	 *                           null when the site has no credit limit); 403 if the conversation is not owned by the caller;
	 *                           422 with code 'provider_key_missing' when the requested provider has no
	 *                           key and is not served by the managed service; 422 with code 'site_unreachable' when a permanent site-verification
	 *                           failure is on record; 429 with a `Retry-After` header (seconds until
	 *                           next month UTC) on a rate limit, except from a provider connected in WordPress; 502 when the provider returns
	 *                           401/403; 503 with code 'not_registered' while registration is still
	 *                           completing; 500 on other provider errors or iteration-limit breach.
	 * @since NEXT_VERSION With `starter` set to `write_post` the message is drafted into a post that
	 *                     waits for review (see StarterRunner), by the provider connected in WordPress
	 *                     when the site's one-shot text goes there; 422 `post_type_not_allowed` when the person
	 *                     or the site does not allow it, before anything is stored or spent.
	 * @throws ProviderException Caught here and mapped to a response (see fail_turn()); it never escapes.
	 */
	public function send_message( \WP_REST_Request $request ): \WP_REST_Response {
		$context = $this->prepare_turn( $request );
		if ( $context instanceof \WP_REST_Response ) {
			return $context; // 403 / 422 / 503 exactly as before; the observer is not opened.
		}

		$observer = $this->make_turn_observer( $request );
		$observer->on_run_open( $context );

		try {
			$result  = StarterRunner::WRITE_POST === $request->get_param( 'starter' )
				? ( new StarterRunner( $this->tool_executor ) )->run( $context, $observer )
				: ( new TurnRunner( $this->tool_registry, $this->tool_executor ) )->run_turn( $context, $observer );
			$payload = TurnPersister::finish_turn( $context, $result );
			$observer->on_done( $payload, $result->turn_status );
			return rest_ensure_response( $payload );
		} catch ( ProviderException $e ) {
			return $this->fail_turn( $context, $e, $observer );
		}
	}

	/**
	 * Sanitise the `content` of a message, depending on where it comes from.
	 *
	 * Ask Plume (`editor_block`) sends a prompt that carries the block's own inline HTML
	 * (links, bold) and `[plume-rewrite]` / `[plume-source]` markers. Tag-stripping
	 * (`sanitize_textarea_field`) would remove the formatting from the text the model
	 * rewrites, so that surface gets `wp_kses_post`, the same filter the conversation store
	 * applies to every message anyway. Every other surface keeps `sanitize_textarea_field`
	 * on the value exactly as it arrives.
	 *
	 * @since 2.4.0
	 * @param mixed            $value   Raw `content` param.
	 * @param \WP_REST_Request $request The request; its raw `surface` param selects the filter.
	 * @return string Sanitised content.
	 */
	public static function sanitise_message_content( mixed $value, \WP_REST_Request $request ): string {
		if ( Surface::EDITOR_BLOCK === $request->get_param( 'surface' ) ) {
			return is_string( $value ) ? wp_kses_post( $value ) : '';
		}

		return sanitize_textarea_field( $value );
	}

	/**
	 * Check the request and resolve everything the turn needs before the provider is called.
	 *
	 * Rejects with the same 403 / 422 / 503 responses as before. On success the user
	 * message is already stored, so a caller that does not complete the turn must
	 * delete it (see fail_turn()). Never calls the provider.
	 *
	 * @since 2.4.0
	 * @param \WP_REST_Request $request Incoming REST request.
	 * @return TurnContext|\WP_REST_Response The resolved turn, or the rejection to return as is.
	 */
	private function prepare_turn( \WP_REST_Request $request ): TurnContext|\WP_REST_Response {
		$conv_id        = (int) $request->get_param( 'id' );
		$content        = $request->get_param( 'content' );
		$provider_param = $request->get_param( 'provider' );
		$model          = $request->get_param( 'model' );

		// Already allow-listed by the REST arg's sanitize_callback.
		$surface_param = $request->get_param( 'surface' );
		$surface       = is_string( $surface_param ) ? $surface_param : '';

		$user_id = \get_current_user_id();
		$store   = $this->make_store();

		// Ownership guard.
		$conv = $store->get_conversation( $conv_id );
		if ( ! $conv || $user_id !== (int) $conv['user_id'] ) {
			return new \WP_REST_Response( [ 'message' => __( 'Forbidden.', 'plume' ) ], 403 );
		}

		// Before anything is stored or spent.
		if ( StarterRunner::WRITE_POST === $request->get_param( 'starter' ) && ! PostDrafting::is_allowed( $this->tool_registry ) ) {
			return new \WP_REST_Response(
				[
					'message' => __( 'Plume cannot draft a post for you on this site. Check your permissions and that Posts are allowed in Plume settings.', 'plume' ),
					'code'    => 'post_type_not_allowed',
				],
				422
			);
		}

		// The starter is one call for one piece of text, so a provider connected in WordPress writes
		// it, as it does the site's other one-shot text. Chat's own provider plays no part then.
		$connected = StarterRunner::WRITE_POST === $request->get_param( 'starter' )
			? $this->make_provider_factory()->connected_text_provider()
			: null;

		$answering = null === $connected
			? $this->chat_provider( (string) $provider_param, (string) $model )
			: [ $connected, $connected->get_slug(), '' ];
		if ( $answering instanceof \WP_REST_Response ) {
			return $answering;
		}
		[ $provider, $provider_slug, $model ] = $answering;

		$user_message_id = $store->add_message( $conv_id, 'user', $content );
		$history         = $store->get_messages( $conv_id );

		$messages = array_map(
			fn( $m ) => [
				'role'    => $m['role'],
				'content' => $m['content'],
			],
			$history
		);

		$injector = $this->make_voice_injector();
		// Ask Plume (editor_block) is a text edit, not the chat assistant: it gets a
		// text-editor instruction and no post context. Chat adds no instruction of
		// its own: each tool's description says how to use it.
		$is_text_edit    = Surface::EDITOR_BLOCK === $surface;
		$context_post_id = $is_text_edit ? 0 : absint( $request->get_param( 'context_post_id' ) );

		// Checked before the prompt is built, not after: the post ID reaches the
		// plume_content_locale filter, so a post the caller may not read must not be
		// named to a third-party callback either.
		$context_post = $context_post_id > 0 ? get_post( $context_post_id ) : null;
		if ( ! ( $context_post instanceof \WP_Post && \current_user_can( 'read_post', $context_post_id ) ) ) {
			$context_post    = null;
			$context_post_id = 0;
		}

		$system = ( new ChatSystemPrompt(
			$injector,
			fn(): string => $this->site_brief( $provider->supports_tools() )
		) )->build( $user_id, $surface, $context_post_id, $context_post );

		$plan_intent = TerminalStateGuard::plan_intent( (string) $content, $context_post_id, $surface );

		return new TurnContext(
			conv_id:         $conv_id,
			user_id:         $user_id,
			user_message_id: $user_message_id,
			store:           $store,
			provider:        $provider,
			provider_slug:   $provider_slug,
			model:           $model,
			surface:         $surface,
			system:          $system,
			messages:        $messages,
			plan_intent:     $plan_intent,
		);
	}

	/**
	 * The provider an ordinary chat message goes to, or why none can take it.
	 *
	 * @param string $provider_param Requested provider slug, or '' for the site's default.
	 * @param string $model          Requested model id, or ''.
	 * @return array{0: ProviderInterface, 1: string, 2: string}|\WP_REST_Response The provider, its slug
	 *         and the model to ask for, or the rejection to return as is.
	 */
	private function chat_provider( string $provider_param, string $model ): array|\WP_REST_Response {
		$factory = $this->make_provider_factory();
		$tier    = $this->current_tier();

		$requested_slug = '' !== $provider_param ? $provider_param : (string) \get_option( 'plume_default_provider', 'claude' );

		// Checked before persisting the user turn, like the availability check below:
		// an own-key site asking for a provider it has no key for (and the managed
		// service no longer serves) is told so instead of being switched silently.
		if ( $factory->missing_key_for( $requested_slug, $tier ) ) {
			return new \WP_REST_Response(
				[
					'message' => $factory->missing_key_message( $requested_slug ),
					'code'    => 'provider_key_missing',
				],
				422
			);
		}

		$provider_slug = $factory->resolve_text_slug( $requested_slug, $tier );
		if ( $provider_slug !== $requested_slug ) {
			// A model id of the requested provider means nothing to the one that answers
			// (for example gpt-6-sol sent to Claude), so use its default
			// (CompletionRequest treats an empty model as "provider default").
			$model = '';
		}

		$provider = $factory->make( $provider_slug );

		// Checked before persisting the user turn: a client-side retry (e.g. while site
		// registration is still completing in the background) re-sends the same content,
		// and persisting unconditionally here would duplicate the user message on every
		// such retry rather than only once the provider actually completes it.
		if ( ! $provider->is_available() ) {
			// Proxy-capable providers are only unavailable when the site has
			// neither an API key nor a proxy registration, so scheduling a
			// registration is the fix; Ollama has no proxy path and needs a URL.
			$proxy_capable = in_array( $provider_slug, ProviderFactory::PROXY_CAPABLE, true );

			if ( $proxy_capable ) {
				// Site token absent — schedule re-registration so the next page load succeeds.
				// Guard against double-scheduling: add_action does not deduplicate identical callbacks on the same hook.
				if ( ! has_action( 'shutdown', [ SiteRegistration::class, 'maybe_register' ] ) ) {
					add_action( 'shutdown', [ SiteRegistration::class, 'maybe_register' ] );
				}

				// Routed through SiteRegistration so a permanent verification failure on
				// record wins over the generic "still connecting" message. 422 (not 503)
				// for site_unreachable: 503 conventionally implies "temporary, retry
				// later" — the opposite of what a permanent failure represents. 'code' is
				// load-bearing: ChatApp.jsx's REGISTRATION_RETRY_CODES matches on it, and
				// deliberately excludes 'site_unreachable' so it surfaces immediately
				// instead of being silently retried.
				$error = SiteRegistration::get_unavailable_error();
				if ( 'site_unreachable' === $error->get_error_code() ) {
					return new \WP_REST_Response(
						[
							'message' => $error->get_error_message(),
							'code'    => 'site_unreachable',
						],
						422
					);
				}

				return new \WP_REST_Response(
					[
						'message' => $error->get_error_message(),
						'code'    => 'not_registered',
					],
					503
				);
			}

			return new \WP_REST_Response(
				[
					'message' => sprintf(
						/* translators: %s: provider slug */
						__( 'No API key configured for "%s". Please add one in Plume → Settings.', 'plume' ),
						$provider_slug
					),
				],
				422
			);
		}

		return [ $provider, $provider_slug, $model ];
	}

	/**
	 * Turn a provider failure into the JSON error response and report it to the observer.
	 *
	 * Removes the user message prepare_turn() stored, so a failed turn leaves no
	 * unanswered message behind.
	 *
	 * @since 2.4.0
	 * @param TurnContext       $context  What prepare_turn() resolved.
	 * @param ProviderException $e        The provider failure.
	 * @param TurnObserver      $observer Receives the error.
	 * @return \WP_REST_Response
	 */
	private function fail_turn( TurnContext $context, ProviderException $e, TurnObserver $observer ): \WP_REST_Response {
		$store           = $context->store;
		$conv_id         = $context->conv_id;
		$user_message_id = $context->user_message_id;

		// The turn produced no answer, so drop the question it stored: the client
		// offers Retry, which would otherwise store it twice, and a reload would
		// show a question with no reply.
		$store->delete_message( $conv_id, $user_message_id );

		$provider_status = $e->get_http_status();
		// Never forward a provider 401/403 as-is — it would look like a WP auth failure to the client.
		// Map those (and anything outside 4xx/5xx) to 502.
		if ( in_array( $provider_status, [ 401, 403 ], true ) || $provider_status < 400 || $provider_status >= 600 ) {
			$status = 502;
		} else {
			$status = $provider_status;
		}
		$code         = '' !== $e->get_error_code() ? $e->get_error_code() : 'provider_error';
		$message      = $e->getMessage();
		$is_connected = ProviderFactory::AI_CLIENT_SLUG === $context->provider_slug;

		// A connection that has gone clears the kept "it works" answer (see WordPressAiProvider), so
		// trying again can go to the managed service. The person is told what that costs first.
		if ( $is_connected && ( in_array( $code, [ 'ai_client_unavailable', 'http_request_failed' ], true ) || in_array( $provider_status, [ 401, 403 ], true ) ) ) {
			$message .= ' ' . sprintf(
				/* translators: %d: number of credits a drafted post costs. */
				_n(
					'If WordPress still has no working provider, trying again uses %d Plume credit.',
					'If WordPress still has no working provider, trying again uses %d Plume credits.',
					UsageTracker::POST_DRAFT_CREDITS,
					'plume'
				),
				UsageTracker::POST_DRAFT_CREDITS
			);
		}

		$response    = new \WP_REST_Response(
			[
				'message' => $message,
				'code'    => $code,
			],
			$status
		);
		$retry_after = null;
		// The header counts down to the next month's Plume credits, which a connected provider's limit is not.
		if ( 429 === $status && ! $is_connected ) {
			$retry_after = max( 0, UsageTracker::get_reset_at()->getTimestamp() - time() );
			$response->header( 'Retry-After', (string) $retry_after );
		}
		$observer->on_error( $code, $message, $status, $retry_after );
		return $response;
	}

	/**
	 * Update the title of a conversation owned by the current user.
	 *
	 * @since 1.0.0
	 * @param \WP_REST_Request $request Incoming REST request; must contain 'id' and 'title' parameters.
	 * @return \WP_REST_Response|\WP_Error 200 on success; 404 if not found; 403 if forbidden; 500 on DB failure.
	 */
	public function update_conversation( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$store   = $this->make_store();
		$conv_id = (int) $request->get_param( 'id' );
		$conv    = $store->get_conversation( $conv_id );

		if ( ! $conv ) {
			return new \WP_Error( 'not_found', __( 'Not found.', 'plume' ), [ 'status' => 404 ] );
		}
		if ( get_current_user_id() !== (int) $conv['user_id'] ) {
			return new \WP_Error( 'forbidden', __( 'You cannot update this conversation.', 'plume' ), [ 'status' => 403 ] );
		}

		// Sanitise explicitly: the route schema runs sanitize_callback in production,
		// but unit tests bypass the schema, so a second call here ensures correctness.
		$updated = $store->update_title( $conv_id, sanitize_text_field( $request->get_param( 'title' ) ) );
		if ( ! $updated ) {
			return new \WP_Error( 'db_error', __( 'Failed to update conversation.', 'plume' ), [ 'status' => 500 ] );
		}
		return rest_ensure_response( [ 'updated' => true ] );
	}

	/**
	 * Delete a conversation owned by the current user (or any conversation for admins).
	 *
	 * @since 1.0.0
	 * @param \WP_REST_Request $request Incoming REST request; must contain 'id' route parameter.
	 * @return \WP_REST_Response|\WP_Error 200 on success; 404 if not found; 403 if forbidden.
	 */
	public function delete_conversation( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$store   = $this->make_store();
		$conv_id = (int) $request->get_param( 'id' );
		$conv    = $store->get_conversation( $conv_id );

		if ( ! $conv ) {
			return new \WP_Error( 'not_found', __( 'Not found.', 'plume' ), [ 'status' => 404 ] );
		}
		if ( get_current_user_id() !== (int) $conv['user_id'] && ! current_user_can( 'manage_options' ) ) {
			return new \WP_Error( 'forbidden', __( 'You cannot delete this conversation.', 'plume' ), [ 'status' => 403 ] );
		}

		$store->delete( $conv_id );
		return rest_ensure_response( [ 'deleted' => true ] );
	}

	/**
	 * Return the providers the user can chat with, with their models and availability.
	 *
	 * Managed providers the Worker does not serve are left out, and the models of a
	 * managed provider come from the Worker's allow-list. Providers with the site's own
	 * key and Ollama are always listed with their own models.
	 *
	 * @since 1.0.0
	 * @since 2.1.0 Filtered by the Worker's managed catalogue.
	 * @param \WP_REST_Request $request Incoming REST request (unused).
	 * @return \WP_REST_Response
	 */
	public function list_providers( \WP_REST_Request $request ): \WP_REST_Response { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Required by WP_REST_Server callback signature.
		$factory = $this->make_provider_factory();
		$tier    = $this->current_tier();
		$data    = [];
		foreach ( $factory->get_all() as $provider ) {
			$slug       = $provider->get_slug();
			$is_managed = $factory->is_managed_route( $slug, $tier );

			// A provider the managed service does not serve is hidden unless the site
			// has its own key for it (or it is Ollama); the Worker would not answer it.
			if ( $is_managed && ! ManagedCatalogue::is_enabled( $slug, $tier ) ) {
				continue;
			}

			$data[] = [
				'slug'         => $slug,
				// Managed requests may only use the models the Worker allows; own-key
				// requests go straight to the provider and keep its full list.
				'models'       => $is_managed
					? ManagedCatalogue::labelled_models( $slug, $tier, $provider->get_models() )
					: $this->humanise_model_labels( $provider->get_models() ),
				'is_available' => $provider->is_available(),
			];
		}
		return rest_ensure_response( $data );
	}

	/**
	 * Replace labels that are just the raw model id with a readable name.
	 *
	 * Ollama lists each installed model under its own tag, so the dropdown would
	 * otherwise show a value such as "llama3.2:latest".
	 *
	 * @since 2.2.0
	 * @param array<string, string> $models Model id => label.
	 * @return array<string, string>
	 */
	private function humanise_model_labels( array $models ): array {
		foreach ( $models as $id => $label ) {
			if ( (string) $id === $label ) {
				$models[ $id ] = ModelLabels::for_id( (string) $id );
			}
		}
		return $models;
	}

	/**
	 * Search published posts and pages by keyword.
	 *
	 * @since 1.0.0
	 * @param \WP_REST_Request $request Incoming REST request; accepts 'q' parameter.
	 * @return \WP_REST_Response
	 */
	public function search_posts( \WP_REST_Request $request ): \WP_REST_Response {
		$q            = trim( (string) $request->get_param( 'q' ) );
		$post_types   = array_values(
			array_filter(
				get_post_types( [ 'public' => true ], 'names' ),
				fn( $pt ) => 'attachment' !== $pt
			)
		);
		$post_types[] = 'attachment';

		$posts = $this->run_post_query(
			[
				'post_type'      => $post_types,
				'post_status'    => 'publish',
				's'              => $q,
				'posts_per_page' => 10,
				'orderby'        => 'relevance',
			]
		);
		$data  = [];
		foreach ( $posts as $post ) {
			$type_obj   = get_post_type_object( $post->post_type );
			$type_label = $type_obj ? $type_obj->labels->singular_name : $post->post_type;
			$data[]     = [
				'id'         => $post->ID,
				'title'      => get_the_title( $post ),
				'type'       => $post->post_type,
				'type_label' => $type_label,
				'edit_link'  => get_edit_post_link( $post->ID, 'raw' ) ?? '',
			];
		}
		return rest_ensure_response( $data );
	}

	/**
	 * Executes a WP_Query and returns the matching posts array.
	 *
	 * Extracted to allow unit tests to stub query results without instantiating
	 * WP_Query, which requires a full WordPress bootstrap.
	 *
	 * @since 1.10.0
	 * @param array $args WP_Query argument array.
	 * @return object[] Array of WP_Post objects (or compatible stubs in tests).
	 */
	protected function run_post_query( array $args ): array {
		return ( new \WP_Query( $args ) )->posts;
	}

	/**
	 * Checks that the current user may access chat REST endpoints.
	 *
	 * Tier and quota are no longer checked here — the Worker's credit ledger is
	 * the sole enforcement point now. This collapses to a single capability
	 * check, identical across every tier.
	 *
	 * @since 1.0.0
	 * @since 1.11.0 Removed the tier and quota checks (and the user_can_chat()/
	 *                      user_within_quota() helper methods entirely) as part of the
	 *                      credits-based redesign.
	 * @return bool|\WP_Error True on success; WP_Error with 403 status on failure.
	 */
	public function check_permission(): bool|\WP_Error {
		if ( ! current_user_can( 'edit_posts' ) ) {
			return new \WP_Error(
				'rest_forbidden',
				__( 'Insufficient permissions.', 'plume' ),
				[ 'status' => 403 ]
			);
		}

		return true;
	}

	// ── Overridable factory methods (for testing) ─────────────────────────────

	/**
	 * Factory method for ConversationStore — overridable in tests.
	 *
	 * @since 1.0.0
	 * @return ConversationStore
	 */
	protected function make_store(): ConversationStore {
		return new ConversationStore();
	}

	/**
	 * Factory method for ProviderFactory — overridable in tests.
	 *
	 * @since 1.0.0
	 * @return ProviderFactory
	 */
	protected function make_provider_factory(): ProviderFactory {
		return new ProviderFactory( new ProviderSettings() );
	}

	/**
	 * Current site tier slug — overridable in tests.
	 *
	 * @since 2.1.0
	 * @return string
	 */
	protected function current_tier(): string {
		return TierManager::get_user_tier();
	}

	/**
	 * Factory method for VoiceInjector — overridable in tests.
	 *
	 * @since 1.0.0
	 * @return VoiceInjector
	 */
	protected function make_voice_injector(): VoiceInjector {
		return new VoiceInjector();
	}

	/**
	 * The site brief and its rule for the chat prompt — overridable in tests.
	 *
	 * Built once per user message. SiteBrief catches its own failures, so a site that
	 * cannot be read gives an empty brief and the turn runs as before.
	 *
	 * @since NEXT_VERSION
	 * @param bool $tools_offered Whether the provider takes tools this turn.
	 * @return string Empty when there is nothing to add.
	 */
	protected function site_brief( bool $tools_offered ): string {
		return SiteBrief::prompt_block( $tools_offered );
	}

	/**
	 * Observer of one turn — overridable in tests.
	 *
	 * Streams (SseTurnObserver) only when the request sends `Accept: text/event-stream`,
	 * streaming is enabled on this site (StreamingCapability::enabled()), and the request
	 * is not Ask Plume (`editor_block`), which stays on the JSON path. Everything else gets
	 * NullTurnObserver, so its response is byte-identical to before.
	 *
	 * @since 2.4.0
	 * @param \WP_REST_Request $request Incoming REST request.
	 * @return TurnObserver
	 */
	protected function make_turn_observer( \WP_REST_Request $request ): TurnObserver {
		if ( ! self::wants_event_stream( $request ) ) {
			return new NullTurnObserver();
		}
		// A buffered site only asks for a stream as its weekly probe.
		StreamingCapability::note_probe();
		return new SseTurnObserver( new SseEmitter(), \wp_generate_uuid4() );
	}

	/**
	 * Whether a message request asks for, and may get, a streamed response.
	 *
	 * The client decides whether to ask (it knows the site's remembered verdict); the
	 * server honours any explicit ask unless streaming is switched off.
	 *
	 * @since 2.4.0
	 * @param \WP_REST_Request $request Incoming REST request.
	 * @return bool
	 */
	public static function wants_event_stream( \WP_REST_Request $request ): bool {
		$accept = (string) $request->get_header( 'accept' );
		if ( false === stripos( $accept, 'text/event-stream' ) ) {
			return false;
		}
		if ( Surface::EDITOR_BLOCK === $request->get_param( 'surface' ) ) {
			return false;
		}
		return StreamingCapability::enabled();
	}
}
