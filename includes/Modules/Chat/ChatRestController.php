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

use Plume\Core\RestApi;
use Plume\DB\ConversationStore;
use Plume\Providers\ManagedCatalogue;
use Plume\Providers\ModelLabels;
use Plume\Providers\ProviderFactory;
use Plume\Providers\CompletionRequest;
use Plume\Providers\CompletionResponse;
use Plume\Providers\ProviderException;
use Plume\Providers\ProviderInterface;
use Plume\Providers\StreamControl;
use Plume\Providers\StreamEvent;
use Plume\Rest\SseEmitter;
use Plume\Rest\StreamingCapability;
use Plume\Settings\ProviderSettings;
use Plume\Telemetry\Surface;
use Plume\Telemetry\Telemetry;
use Plume\Tools\ToolRegistry;
use Plume\Tools\ToolExecutor;
use Plume\Voice\VoiceInjector;
use Plume\Proxy\SiteRegistration;
use Plume\Tiers\CreditStatus;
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

	private const MAX_TOOL_ITERATIONS = 5;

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

		$pointer_key = self::conv_pending_plan_key( $user_id, $conv_id );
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
	 * Transient key recording the plan a conversation is awaiting approval on.
	 *
	 * @since 1.12.0
	 * @param int $user_id WordPress user ID who owns the conversation.
	 * @param int $conv_id Conversation record ID.
	 * @return string
	 */
	private static function conv_pending_plan_key( int $user_id, int $conv_id ): string {
		return "plume_conv_pending_plan_{$user_id}_{$conv_id}";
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
	 *                           next month UTC) on provider rate-limit; 502 when the provider returns
	 *                           401/403; 503 with code 'not_registered' while registration is still
	 *                           completing; 500 on other provider errors or iteration-limit breach.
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
			$result  = $this->run_turn( $context, $observer );
			$payload = $this->finish_turn( $context, $result );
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

		$factory = $this->make_provider_factory();
		$tier    = $this->current_tier();

		$requested_slug = ! empty( $provider_param ) ? (string) $provider_param : (string) \get_option( 'plume_default_provider', 'claude' );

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
			// TEMPORARY(#1020): a model id of the requested provider means nothing to the
			// substituted one (for example gpt-6-sol sent to Claude), so use its default
			// (CompletionRequest treats an empty model as "provider default").
			// On removal: delete this reset together with the substitution in
			// ProviderFactory::resolve_text_slug().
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
		// text-editor instruction instead of the tool rule, and no post context.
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

		$system = $injector->build_system_prompt(
			$is_text_edit
				? 'You are a text editor inside the WordPress block editor. You only change the text the user gives you. You have no tools and no access to posts, images or settings: never ask which post it is, never mention post IDs, tools or images, and never act as a chat assistant.'
				: 'Tool rule: when the user wants to edit or update a post, call plan_update directly after reading the post — never use chat_response to share your analysis or ask for permission first. Your analysis goes in the plan_update analysis field. When linking to a post, use the exact `permalink` field returned by get_recent_posts/get_post_content verbatim — never construct, guess, or modify a post URL yourself.',
			$user_id,
			$context_post_id,
			$surface
		);

		if ( $context_post instanceof \WP_Post ) {
			$system .= "\n\nCurrent context: You are working on a WordPress post titled '"
				. esc_attr( $context_post->post_title )
				. "' (ID: {$context_post_id}). You MUST call get_post_content with post_id={$context_post_id} to retrieve the full content before answering any question about this post's body, text, or details beyond its title.";
		}

		// Read from the latest user message only, never the history, so an old request cannot trigger a correction.
		$plan_intent = $is_text_edit ? '' : PlanGuard::intent( (string) $content, $context_post_id );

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
			context_post_id: $context_post_id,
		);
	}

	/**
	 * Run the provider and tool loop of a turn, up to MAX_TOOL_ITERATIONS calls.
	 *
	 * Reports each tool and each loop continuation to the observer. When the observer
	 * wants a stream and the provider can stream, each call goes through `stream()`
	 * (see stream_call()); otherwise through `complete()`, exactly as on the JSON path.
	 * should_stop() is polled before every call after the first, and during a streamed
	 * call. A stopped turn ends with TurnResult::STOPPED (spec §6): the reply is the text
	 * the browser was sent, never a tool call from the cut-off response.
	 *
	 * @since 2.4.0
	 * @param TurnContext  $context  What prepare_turn() resolved.
	 * @param TurnObserver $observer Receives the steps of the turn.
	 * @return TurnResult
	 * @throws ProviderException Any provider failure except the graceful mid-loop
	 *                           credit-limit exit; send_message() maps it to a response.
	 */
	private function run_turn( TurnContext $context, TurnObserver $observer ): TurnResult {
		$provider      = $context->provider;
		$provider_slug = $context->provider_slug;
		$model         = $context->model;
		$surface       = $context->surface;
		$system        = $context->system;
		$user_id       = $context->user_id;
		// Extended per iteration; $context->messages is the original history.
		$messages = $context->messages;

		// editor_block gets no tools: no forced tool call, so the provider's text comes
		// back through the bare-text path below in a single call.
		$tools_full = $provider->supports_tools() && Surface::EDITOR_BLOCK !== $surface
			? $this->tool_registry->get_available()
			: [];

		$max_iterations           = self::MAX_TOOL_ITERATIONS;
		$iteration                = 0;
		$final_response           = null;
		$pending_plan             = null;
		$applied_plan             = false;
		$pending_plan_message     = '';
		$tools_called             = [];
		$post_actions             = [];
		$force_submit_content     = false;
		$credits_accumulated      = 0;
		$prompt_tokens_total      = 0;
		$completion_tokens_total  = 0;
		$cache_read_total         = 0;
		$cache_write_total        = 0;
		$last_successful_response = null;
		$turn_status              = TurnResult::COMPLETE;
		// Groups every provider call of this turn in the opt-in usage events ('' while inactive).
		$turn_id = Telemetry::new_turn_id();
		// Stream only when someone watches live and the provider delivers events as they
		// arrive; otherwise the call is today's complete(), so the JSON path is unchanged.
		$streaming = $observer->wants_stream() && $provider->supports_streaming();
		// Reply text sent to the browser since the last text.reset: what a Stop keeps.
		$streamed_reply   = '';
		$stopped          = false;
		$stopped_response = null;
		// plan_update staged a draft that submit_post_content has not consumed yet.
		$draft_staged = false;

		while ( $iteration < $max_iterations ) {
			++$iteration;

			if ( $iteration > 1 && $observer->should_stop() ) {
				$stopped = true;
				break;
			}

			// plan_update stages a draft awaiting its content on the previous iteration —
			// restrict this iteration to submit_post_content only, so the model's full
			// output-token budget goes to the post body instead of being shared with
			// anything else.
			$tools = $force_submit_content
				? $this->restrict_tools_to( $tools_full, [ 'submit_post_content' ] )
				: $this->strip_single_use_tools( $tools_full, $tools_called );

			// Forced tool choice is withdrawn on the newest Claude models, so on a Claude shaped
			// history the tool is named in an instruction instead. null keeps forcing as before.
			$request_messages = $messages;
			$force_tool_use   = ! empty( $tools );
			if ( $force_submit_content && $force_tool_use ) {
				$named_messages = $this->named_tool_messages( $messages, $provider_slug, 'submit_post_content' );
				if ( null !== $named_messages ) {
					$request_messages = $named_messages;
					$force_tool_use   = false;
				}
			}
			$force_submit_content = false;

			$req = new CompletionRequest(
				messages:       $request_messages,
				system:         $system,
				model:          $model,
				metadata:       [
					'feature' => 'chat',
					'post_id' => null,
					'turn_id' => $turn_id,
					'surface' => $surface,
				],
				tools:          $tools,
				force_tool_use: $force_tool_use,
				max_tokens:     8192,
			);

			try {
				$response = $streaming
					? $this->stream_call( $provider, $req, $observer, $iteration, $streamed_reply )
					: $provider->complete( $req );
			} catch ( ProviderException $e ) {
				// The Worker's monthly credit quota was exhausted mid-loop (surfaces as a
				// ProviderException carrying ProxyClient's 'rate_limit_exceeded' WP_Error
				// code — complete()'s return type is CompletionResponse only, so this can
				// never come back as is_wp_error( $response ) instead). If at least one
				// earlier iteration this turn already succeeded (and was billed), don't hard
				// error — finish gracefully with what's already been done, the same way the
				// MAX_TOOL_ITERATIONS-exhaustion fallback below handles running out of steps.
				// The iteration cap already bounds worst-case cost per turn, so this is purely
				// about how the loop exits, not a new spending allowance: no further (billed)
				// call is made. On the very first iteration there's nothing to gracefully wrap
				// up, or for any other exception, rethrow so the existing outer catch block
				// (status mapping, Retry-After, etc.) handles it exactly as before.
				if ( 'rate_limit_exceeded' === $e->get_error_code() && null !== $last_successful_response ) {
					$limit_message  = __( "I've reached this turn's usage limit while working on your request. Here's what I was able to complete before stopping.", 'plume' );
					$final_response = $last_successful_response->with_text( $limit_message );
					$turn_status    = TurnResult::CREDIT_LIMIT;
					break;
				}
				throw $e;
			}

			// Every successful call this turn is billed by the Worker on its own usage
			// (see plume-proxy/src/index.ts::handleChatProxy) — sum across all iterations
			// so the totals logged and returned below match what was actually spent.
			$credits_accumulated     += $response->credits_charged;
			$prompt_tokens_total     += $response->prompt_tokens;
			$completion_tokens_total += $response->completion_tokens;
			$cache_read_total        += $response->cache_read_tokens;
			$cache_write_total       += $response->cache_write_tokens;

			// A partial response was cut off by Stop: its tool calls are never run.
			if ( $response->partial ) {
				$stopped          = true;
				$stopped_response = $response;
				break;
			}
			$last_successful_response = $response;

			// Bare text response — happens when tools are not supported by the provider.
			if ( ! $response->is_tool_call() ) {
				$final_response = $response;
				break;
			}

			// Collect ALL tool calls from the raw response (providers may request multiple in one turn).
			$all_tool_uses = $this->extract_tool_calls( $response, $provider_slug );

			// Detect chat_response tool — the model's exit signal.
			$chat_response_tu = null;
			foreach ( $all_tool_uses as $tu ) {
				if ( 'chat_response' === $tu['name'] ) {
					$chat_response_tu = $tu;
					break;
				}
			}

			// Execute all non-chat_response tools and collect results.
			$tool_results = [];
			foreach ( $all_tool_uses as $tu ) {
				if ( 'chat_response' === $tu['name'] ) {
					continue;
				}
				$tool_name = $tu['name'];
				// One SEO proposal waits on the card at a time. Refuse a second before it runs, so it costs no credits.
				if ( 'generate_seo_meta' === $tool_name && 'seo' === ( $pending_plan['plan_type'] ?? '' ) ) {
					$tool_results[ $tu['id'] ] = [ 'error' => __( 'One SEO proposal is already waiting for approval. Ask for the next post after it has been approved.', 'plume' ) ];
					$tools_called[]            = $tool_name;
					continue;
				}
				$observer->on_step_start( $iteration, $tool_name );
				$result = $this->tool_executor->execute( $tool_name, $tu['input'], $user_id, $surface );
				$observer->on_step_end( $iteration, $tool_name, ! isset( $result['error'] ) );
				$tool_results[ $tu['id'] ] = $result;
				$tools_called[]            = $tool_name;
				$post_action               = ChatPostActions::from_tool_result( $tool_name, $result );
				if ( null !== $post_action ) {
					$post_actions[] = $post_action;
				}

				$status = $result['status'] ?? '';
				if ( 'awaiting_content' === $status ) {
					// plan_update staged a draft — narrow the next iteration to submit_post_content
					// (forced, or named in an instruction) so the model's full budget goes to the
					// post body, not shared reasoning.
					$force_submit_content = true;
					$draft_staged         = true;
				} elseif ( 'pending_approval' === $status ) {
					$pending_plan = $result;
					$draft_staged = false;
				} elseif ( 'applied' === $status ) {
					// The site's permission list let the assistant make this change itself:
					// there is no card, and the change shows as a post action on the reply.
					$applied_plan = true;
					$draft_staged = false;
				}

				// submit_post_content's own input has no `analysis` field — the one captured
				// on plan_update's earlier awaiting_content call is deliberately preserved.
				if ( in_array( $status, [ 'awaiting_content', 'pending_approval', 'applied' ], true ) && ! empty( $tu['input']['analysis'] ) ) {
					$pending_plan_message = \sanitize_textarea_field( $tu['input']['analysis'] );
				}
			}

			// If the model included chat_response, use its message as the final text and exit.
			if ( null !== $chat_response_tu ) {
				$final_response = $response->with_text( $chat_response_tu['input']['message'] ?? '' );
				break;
			}

			// Safety net for models that omit `analysis` on plan_update/plan_post, or for
			// legacy tool-call fixtures/providers that don't send it.
			if ( null !== $pending_plan ) {
				$message        = '' !== $pending_plan_message
					? $pending_plan_message
					: __( "I've prepared the changes for your review.", 'plume' );
				$final_response = $response->with_text( $message );
				break;
			}

			if ( $applied_plan ) {
				$message        = '' !== $pending_plan_message
					? $pending_plan_message
					: __( "I've made the changes.", 'plume' );
				$final_response = $response->with_text( $message );
				break;
			}

			$messages = $this->append_tool_exchange( $messages, $provider_slug, $response, $tool_results );
			// The loop continues, so any text already shown was not the reply.
			$observer->on_text_reset();
			$streamed_reply = '';
		}

		if ( $stopped ) {
			// Stopped before replying, or during plan_update / submit_post_content: no plan
			// is created, and a staged draft would otherwise wait for the next turn.
			if ( $draft_staged ) {
				$this->tool_executor->discard_staged_draft( $user_id );
			}
			$reply = $streamed_reply;
			if ( $draft_staged && '' !== $pending_plan_message ) {
				$reply = $pending_plan_message;
			}
			if ( '' === trim( $reply ) ) {
				$reply = __( 'Stopped before replying.', 'plume' );
			}
			// Set: a poll only stops after a first call, and a partial response is kept.
			$base = $stopped_response ?? $last_successful_response;
			// $pending_plan is still null: a plan from a finished iteration ends the
			// loop in that same iteration, so Stop can only cut off a plan in progress.
			$final_response = $base->with_text( $reply );
			$turn_status    = TurnResult::STOPPED;
		}

		if ( null === $final_response ) {
			// $last_successful_response is guaranteed set here: MAX_TOOL_ITERATIONS > 0
			// means the loop body always runs at least once, and reaching this fallback
			// (final_response still null) means no break fired, so every iteration up to
			// and including the last one received a provider response.
			$limit_message  = \__( 'The assistant reached the maximum number of steps without finishing. Please try rephrasing your request or breaking it into smaller tasks.', 'plume' );
			$final_response = $last_successful_response->with_text( $limit_message );
			$turn_status    = TurnResult::STEP_LIMIT;
		}

		[ $final_response, $pending_plan, $turn_status, $guard_actions ] = $this->guard_terminal_state(
			$context,
			$final_response,
			$pending_plan,
			$applied_plan,
			$draft_staged,
			$tools_called,
			$tools_full,
			$turn_status
		);
		array_push( $post_actions, ...$guard_actions );

		return new TurnResult(
			final_response:     $final_response,
			pending_plan:       $pending_plan,
			tools_called:       $tools_called,
			post_actions:       $post_actions,
			credits:            $credits_accumulated,
			prompt_tokens:      $prompt_tokens_total,
			completion_tokens:  $completion_tokens_total,
			turn_status:        $turn_status,
			cache_read_tokens:  $cache_read_total,
			cache_write_tokens: $cache_write_total,
		);
	}

	/**
	 * Correct a turn that ended in a wrong state, once, after the loop.
	 *
	 * Sits after the loop, not inside it, so every exit (bare text, chat_response, step limit,
	 * credit limit) is covered once and no provider call is added. It discards a draft that never
	 * received its body, replaces a claim that a plan was staged when none was, and stages a post
	 * that arrived as prose so it reaches the review drawer.
	 *
	 * @since NEXT_VERSION
	 * @param TurnContext                      $context        What prepare_turn() resolved.
	 * @param CompletionResponse               $final_response The reply the loop ended with.
	 * @param array<string, mixed>|null        $pending_plan   Plan awaiting approval, if any.
	 * @param bool                             $applied_plan   Whether the loop applied a plan.
	 * @param bool                             $draft_staged   Whether a draft still waits for its content.
	 * @param string[]                         $tools_called   Tool names that ran this turn.
	 * @param array<int, array<string, mixed>> $tools_full     Tools offered this turn.
	 * @param string                           $turn_status    A TurnResult status constant.
	 * @return array{0: CompletionResponse, 1: array<string, mixed>|null, 2: string, 3: array<int, array<string, mixed>>} Reply, pending plan, status and extra post actions.
	 */
	private function guard_terminal_state(
		TurnContext $context,
		CompletionResponse $final_response,
		?array $pending_plan,
		bool $applied_plan,
		bool $draft_staged,
		array $tools_called,
		array $tools_full,
		string $turn_status
	): array {
		$unchanged = [ $final_response, $pending_plan, $turn_status, [] ];

		/**
		 * Filters whether Plume checks how a chat turn ended and corrects it.
		 *
		 * Return false to restore the plain behaviour: the reply and any staged draft are left as the loop produced them.
		 *
		 * @since NEXT_VERSION
		 * @param bool $enabled Whether the terminal state guard runs. Default true.
		 */
		if ( ! \apply_filters( 'plume_chat_terminal_guard', true ) ) {
			return $unchanged;
		}

		$user_id = $context->user_id;

		$offered = array_map( static fn( array $tool ): string => (string) ( $tool['name'] ?? '' ), $tools_full );

		// Only the branches that read it pay for the two transient reads: a completed turn
		// that staged nothing, with a plan tool on offer. Every other turn passes false.
		$live_pending_plan = TurnResult::COMPLETE === $turn_status
			&& ! $draft_staged
			&& null === $pending_plan
			&& ! $applied_plan
			&& [] !== array_intersect( [ 'plan_post', 'plan_update' ], $offered )
			&& $this->has_live_pending_plan( $user_id, $context->conv_id );

		$post_type_hint = PlanGuard::post_type_hint( $this->latest_user_message( $context->messages ) );
		$facts          = TerminalGuard::facts(
			$turn_status,
			$draft_staged,
			$final_response->content,
			$context->plan_intent,
			$tools_called,
			$offered,
			null !== $pending_plan,
			$applied_plan,
			$live_pending_plan,
			$post_type_hint
		);

		$decision = TerminalGuard::decide( $facts );
		$actions  = [];

		switch ( $decision['action'] ) {
			case TerminalGuard::DISCARD_DRAFT:
				$this->tool_executor->discard_staged_draft( $user_id );
				break;

			case TerminalGuard::STAGE_PROSE:
				$parts = ProseDraft::split( $final_response->content );
				$plan  = $this->tool_executor->stage_prose_post( $parts['title'], $parts['body'], $post_type_hint, $user_id );
				// Anything but a plan waiting on the card, including an applied result, is a refusal.
				if ( ! is_array( $plan ) || 'pending_approval' !== ( $plan['status'] ?? '' ) ) {
					return $unchanged;
				}
				$pending_plan = $plan;
				$action       = ChatPostActions::from_tool_result( 'plan_post', $plan );
				if ( null !== $action ) {
					$actions[] = $action;
				}
				break;

			case TerminalGuard::NONE:
				return $unchanged;

			// REWRITE_CLAIM and OFFER_UPDATE need no action here: they change the reply text
			// only, which the tail below applies to every decision.
		}

		if ( $decision['text'] !== $final_response->content ) {
			$final_response = $final_response->with_text( $decision['text'] );
		}

		return [ $final_response, $pending_plan, $turn_status, $actions ];
	}

	/**
	 * The text of the latest user message in a provider history.
	 *
	 * @since NEXT_VERSION
	 * @param array<int, array{role: string, content: string}> $messages Provider history including the new user turn.
	 * @return string
	 */
	private function latest_user_message( array $messages ): string {
		for ( $i = count( $messages ) - 1; $i >= 0; $i-- ) {
			if ( 'user' === ( $messages[ $i ]['role'] ?? '' ) ) {
				return $messages[ $i ]['content'];
			}
		}
		return '';
	}

	/**
	 * Whether the conversation has a plan that is still waiting on the card.
	 *
	 * The pointer lives an hour and is only cleared when get_pending_plan() reads it, so a
	 * bare pointer can be stale after a plan was approved or dismissed. A live plan needs the
	 * pointer and the plan transient. Deletes nothing.
	 *
	 * @since NEXT_VERSION
	 * @param int $user_id WordPress user ID who owns the conversation.
	 * @param int $conv_id Conversation record ID.
	 * @return bool
	 */
	private function has_live_pending_plan( int $user_id, int $conv_id ): bool {
		$plan_id = \get_transient( self::conv_pending_plan_key( $user_id, $conv_id ) );
		if ( ! is_string( $plan_id ) || '' === $plan_id ) {
			return false;
		}
		return false !== \get_transient( ToolExecutor::plan_transient_key( $user_id, $plan_id ) );
	}

	/**
	 * Make one streamed provider call, reporting its events to the observer.
	 *
	 * Reply text, and the text field of chat_response / plan_post / plan_update while its
	 * arguments stream, go to on_text_delta() and are appended to $streamed_reply.
	 * submit_post_content reports its word count through on_step_progress(). The returned
	 * response, never the streamed events, decides what the turn does next: for Gemini and
	 * OpenAI a reply with text next to a tool call streams text that the response does not hold.
	 *
	 * @since 2.4.0
	 * @param ProviderInterface $provider       The provider.
	 * @param CompletionRequest $req            The request.
	 * @param TurnObserver      $observer       Receives the events.
	 * @param int               $step           Loop iteration.
	 * @param string            $streamed_reply Text sent since the last text.reset; appended to.
	 * @return CompletionResponse Marked partial when Stop cut the call off.
	 * @throws ProviderException As stream() does.
	 */
	private function stream_call( ProviderInterface $provider, CompletionRequest $req, TurnObserver $observer, int $step, string &$streamed_reply ): CompletionResponse {
		$tools      = [];
		$extractors = [];
		$on_event   = static function ( StreamEvent $event ) use ( $observer, $step, &$streamed_reply, &$tools, &$extractors ): void {
			switch ( $event->kind ) {
				case StreamEvent::TEXT_DELTA:
					$streamed_reply .= $event->text;
					$observer->on_text_delta( $event->text );
					break;
				case StreamEvent::TOOL_START:
					$tools[ $event->index ] = $event->name;
					$field                  = ToolArgumentTextExtractor::field_for( $event->name );
					if ( null !== $field ) {
						$extractors[ $event->index ] = new ToolArgumentTextExtractor( $field );
					}
					if ( 'chat_response' !== $event->name ) {
						$observer->on_tool_announced( $step, $event->name );
					}
					break;
				case StreamEvent::TOOL_ARGS_DELTA:
					$extractor = $extractors[ $event->index ] ?? null;
					if ( null === $extractor ) {
						break;
					}
					$text = $extractor->feed( $event->text );
					$tool = $tools[ $event->index ] ?? '';
					if ( ToolArgumentTextExtractor::is_display_tool( $tool ) ) {
						if ( '' !== $text ) {
							$streamed_reply .= $text;
							$observer->on_text_delta( $text );
						}
					} else {
						$observer->on_step_progress( $step, $tool, $extractor->words() );
					}
					break;
				default:
					break;
			}
		};

		return $provider->stream(
			$req,
			$on_event,
			new StreamControl(
				static fn(): bool => $observer->should_stop(),
				static function () use ( $observer ): void {
					$observer->on_tick();
				}
			)
		);
	}

	/**
	 * Store the reply and log the turn's usage.
	 *
	 * The returned array is the JSON body of send_message() and, unchanged, the
	 * `done` payload of the streaming mode (spec §4), `post_actions` included.
	 *
	 * @since 2.4.0
	 * @param TurnContext $context What prepare_turn() resolved.
	 * @param TurnResult  $result  What run_turn() produced.
	 * @return array<string, mixed>
	 */
	private function finish_turn( TurnContext $context, TurnResult $result ): array {
		$store                   = $context->store;
		$conv_id                 = $context->conv_id;
		$user_id                 = $context->user_id;
		$final_response          = $result->final_response;
		$pending_plan            = $result->pending_plan;
		$tools_called            = $result->tools_called;
		$post_actions            = $result->post_actions;
		$credits_accumulated     = $result->credits;
		$prompt_tokens_total     = $result->prompt_tokens;
		$completion_tokens_total = $result->completion_tokens;

		// Log the sum of the Worker's per-iteration charges exactly once per user message,
		// after all tool-call iterations are complete. Every iteration was already billed
		// individually by the Worker (see plume-proxy/src/index.ts::handleChatProxy); this
		// keeps WordPress's local dashboard-mirror counter (UsageTracker — purely cosmetic,
		// the Worker's KV ledger remains the sole authoritative source) in sync with the
		// real total. ProxyClient::chat() skips logging for 'chat' so this is the only
		// place that writes it.
		UsageTracker::log_usage( $credits_accumulated, $user_id );

		$post_actions = ChatPostActions::dedupe( $post_actions );
		// Summed over every provider call of the turn, the same basis as the tokens column.
		$usage      = [
			'prompt_tokens'      => $prompt_tokens_total,
			'completion_tokens'  => $completion_tokens_total,
			'cache_read_tokens'  => $result->cache_read_tokens,
			'cache_write_tokens' => $result->cache_write_tokens,
			'credits_charged'    => $credits_accumulated,
		];
		$message_id = $store->add_message( $conv_id, 'assistant', $final_response->content, $final_response->model, $prompt_tokens_total + $completion_tokens_total, ChatPostActions::to_meta( $post_actions ), $usage );

		// Remember which plan this conversation is currently awaiting approval on
		// so a page reload (or another device) can re-open the review drawer. The
		// plan transient remains the source of truth; this pointer just records
		// its id and self-heals in get_pending_plan when the plan is gone.
		if ( null !== $pending_plan && ! empty( $pending_plan['id'] ) ) {
			\set_transient(
				self::conv_pending_plan_key( $user_id, $conv_id ),
				$pending_plan['id'],
				HOUR_IN_SECONDS
			);
			ChatPostActions::remember_plan_message( $user_id, (string) $pending_plan['id'], $conv_id, $message_id );
		}

		return [
			'content'           => $final_response->content,
			'model'             => $final_response->model,
			'model_label'       => ModelLabels::for_id( (string) $final_response->model ),
			'credits'           => $credits_accumulated,
			'prompt_tokens'     => $prompt_tokens_total,
			'completion_tokens' => $completion_tokens_total,
			'pending_plan'      => $pending_plan,
			'tools_called'      => \array_values( \array_unique( $tools_called ) ),
			// Same shape as a reloaded message's post_actions (see get_messages()).
			'post_actions'      => ChatPostActions::hydrate( $post_actions, $user_id ),
			// Read after log_usage() above, so it already counts this turn.
			'credit_status'     => CreditStatus::for_user( $user_id ),
		];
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
		$code        = '' !== $e->get_error_code() ? $e->get_error_code() : 'provider_error';
		$response    = new \WP_REST_Response(
			[
				'message' => $e->getMessage(),
				'code'    => $code,
			],
			$status
		);
		$retry_after = null;
		if ( 429 === $status ) {
			$retry_after = max( 0, UsageTracker::get_reset_at()->getTimestamp() - time() );
			$response->header( 'Retry-After', (string) $retry_after );
		}
		$observer->on_error( $code, $e->getMessage(), $status, $retry_after );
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

	// ── Private helpers ───────────────────────────────────────────────────────

	/**
	 * Removes single-use write tools from the tool list once they've been called.
	 *
	 * Both plan_post and plan_update instruct the model "do not call again" in their
	 * descriptions, and the agentic loop above already breaks via $pending_plan when
	 * either returns a pending_approval result. This is a defensive second layer: if a
	 * call to either tool ever returns a non-pending_approval result (e.g. an error),
	 * the loop does not break, and without this filter the tool would remain available
	 * for the model to call again, risking a duplicate approval card. Data-gathering
	 * tools (get_recent_posts, get_post_content, search_posts, get_pages, get_site_info)
	 * are deliberately never stripped — PR #792 did that and #803 reverted it because it
	 * broke multi-step sequential chains such as get_recent_posts -> get_post_content -> plan_update.
	 *
	 * @since 1.11.0
	 * @param array<int, array<string, mixed>> $tools        Canonical tool list.
	 * @param string[]                         $tools_called Tool names called so far this request.
	 * @return array<int, array<string, mixed>> Filtered tool list.
	 */
	private function strip_single_use_tools( array $tools, array $tools_called ): array {
		$single_use = array_intersect( \Plume\Tools\ToolRegistry::SINGLE_USE_TOOLS, $tools_called );
		if ( empty( $single_use ) || empty( $tools ) ) {
			return $tools;
		}

		return array_values(
			array_filter(
				$tools,
				static fn( array $t ): bool => ! in_array( $t['name'] ?? '', $single_use, true )
			)
		);
	}

	/**
	 * The history for one request that names the tool the model must call, instead of forcing it.
	 *
	 * Returns null when the instruction is switched off or the history is not Claude shaped, and
	 * the caller then forces the tool as it always did. The result is for that one request: it is
	 * never stored, and the loop's own history stays without it, so the instruction is sent once
	 * and never repeated after a later tool result.
	 *
	 * @since NEXT_VERSION
	 * @param array<int, array<string, mixed>> $messages      Message history, ending with a tool exchange.
	 * @param string                           $provider_slug Provider identifier the history is shaped for.
	 * @param string                           $tool_name     Tool the model must call.
	 * @return array<int, array<string, mixed>>|null
	 */
	private function named_tool_messages( array $messages, string $provider_slug, string $tool_name ): ?array {
		// Cheapest test first, so a turn on another provider never reaches the filter.
		$named = ToolInstruction::append( $messages, $provider_slug, ToolInstruction::for_tool( $tool_name ) );
		if ( null === $named ) {
			return null;
		}

		/**
		 * Filters whether Plume names the tool in an instruction instead of forcing it.
		 *
		 * Return false to restore the forced tool choice and send no instruction. Read at most once
		 * per turn, on the request that follows a staged draft.
		 *
		 * @since NEXT_VERSION
		 * @param bool $enabled Whether the instruction replaces forcing. Default true.
		 */
		if ( ! \apply_filters( 'plume_chat_name_tool_instead_of_forcing', true ) ) {
			return null;
		}

		return $named;
	}

	/**
	 * Narrows the tool list down to only the named tools.
	 *
	 * Used to narrow the model to submit_post_content on the iteration immediately
	 * following a plan_update call that staged a draft (status 'awaiting_content'), so the
	 * model spends that iteration's full token budget on the post body instead of
	 * anything else. The call itself is forced where the provider still allows it, and
	 * named in an instruction where it does not (see named_tool_messages()). The inverse
	 * of strip_single_use_tools: an allowlist rather than a denylist.
	 *
	 * @since 1.12.0
	 * @param array<int, array<string, mixed>> $tools      Canonical tool list.
	 * @param string[]                         $keep_names Tool names to keep.
	 * @return array<int, array<string, mixed>> Filtered tool list.
	 */
	private function restrict_tools_to( array $tools, array $keep_names ): array {
		return array_values(
			array_filter(
				$tools,
				static fn( array $t ): bool => in_array( $t['name'] ?? '', $keep_names, true )
			)
		);
	}

	/**
	 * Extract every tool call from a provider response in a normalised shape.
	 *
	 * Claude exposes tool_use blocks in raw['content']; Gemini exposes functionCall
	 * parts in raw['data']. Gemini frequently omits call ids, so the tool name is
	 * used as the result key — append_tool_exchange applies the same id-or-name
	 * rule when matching results back to functionResponse parts.
	 *
	 * @since 1.9.0
	 * @param CompletionResponse $response      Provider response flagged as a tool call.
	 * @param string             $provider_slug Provider identifier.
	 * @return array<int, array{id: string, name: string, input: array, thoughtSignature?: string}> Normalised tool calls.
	 */
	private function extract_tool_calls( CompletionResponse $response, string $provider_slug ): array {
		$tool_uses = [];

		if ( 'gemini' === $provider_slug ) {
			$raw_parts = $response->raw['data']['candidates'][0]['content']['parts'] ?? [];
			foreach ( $raw_parts as $part ) {
				if ( ! isset( $part['functionCall'] ) ) {
					continue;
				}
				$fc          = $part['functionCall'];
				$tool_uses[] = [
					'id'    => $fc['id'] ?? $fc['name'],
					'name'  => $fc['name'],
					'input' => $fc['args'] ?? [],
				];
			}
		} else {
			// Proxy responses set raw['content'] to a string; only iterate when it's an array.
			$raw_content = $response->raw['content'] ?? [];
			foreach ( \is_array( $raw_content ) ? $raw_content : [] as $block ) {
				if ( ( $block['type'] ?? '' ) === 'tool_use' ) {
					$tool_uses[] = [
						'id'    => $block['id'],
						'name'  => $block['name'],
						'input' => $block['input'] ?? [],
					];
				}
			}
		}

		// Fall back to the normalised proxy tool call(s) if raw parsing found nothing.
		// CompletionResponse::first_and_all_tool_calls_from_proxy() handles the tool_calls (plural) /
		// tool_call (singular) contract; older responses expose only the singular tool_call property.
		if ( empty( $tool_uses ) ) {
			[ , $all_tool_calls ] = CompletionResponse::first_and_all_tool_calls_from_proxy( $response->raw );
			if ( empty( $all_tool_calls ) && null !== $response->tool_call ) {
				$all_tool_calls = [ $response->tool_call ];
			}
			foreach ( $all_tool_calls as $tc ) {
				$normalised_call = [
					'id'    => $tc['id'] ?? '',
					'name'  => $tc['name'] ?? '',
					'input' => $tc['arguments'] ?? [],
				];
				// Gemini-only: carried through so append_tool_exchange() can replay it on the
				// functionCall part; Gemini 3.x rejects a replay that omits it.
				if ( ! empty( $tc['thoughtSignature'] ) ) {
					$normalised_call['thoughtSignature'] = $tc['thoughtSignature'];
				}
				$tool_uses[] = $normalised_call;
			}
		}

		return $tool_uses;
	}

	/**
	 * Append a complete tool exchange (assistant tool call + user tool result) to the message history.
	 *
	 * @since 1.0.0
	 * @param array              $messages      Existing message history.
	 * @param string             $provider_slug Provider identifier.
	 * @param CompletionResponse $tool_response The provider response that triggered tool execution.
	 * @param array              $tool_results  Tool results keyed by tool_use/call id.
	 * @return array Updated message history.
	 */
	private function append_tool_exchange(
		array $messages,
		string $provider_slug,
		CompletionResponse $tool_response,
		array $tool_results
	): array {
		$tool_call = $tool_response->tool_call;

		// Full ordered set of executed tool calls — every one must be written back so the
		// model sees all results next turn and does not re-request calls 2..N (#898).
		$all_tool_calls = $this->extract_tool_calls( $tool_response, $provider_slug );

		// Convenience: result for the primary (first) tool call.
		$first_result        = reset( $tool_results );
		$default_result      = $tool_results[ $tool_call['id'] ] ?? ( ! empty( $first_result ) ? $first_result : [] );
		$default_result_json = \wp_json_encode( $default_result );

		switch ( $provider_slug ) {
			case 'claude':
				$raw_content = $tool_response->raw['content'] ?? [];
				// PHP json_decode converts {} to [] for empty objects.
				// Claude requires tool_use.input to be a JSON object (dictionary), not an array.
				if ( is_array( $raw_content ) ) {
					foreach ( $raw_content as &$block ) {
						if ( ( $block['type'] ?? '' ) === 'tool_use' && ( $block['input'] ?? null ) === [] ) {
							$block['input'] = new \stdClass();
						}
					}
					unset( $block );
				}
				// Proxy normalises content to a flat string; reconstruct the tool_use block so Claude
				// receives a valid assistant turn when the next message contains tool_result blocks.
				$has_tool_use_block = is_array( $raw_content ) && ! empty(
					array_filter( $raw_content, fn( $b ) => ( $b['type'] ?? '' ) === 'tool_use' )
				);
				if ( ! $has_tool_use_block ) {
					// Rebuild one tool_use block per executed call so parallel calls 2..N survive (#898).
					$raw_content = [];
					foreach ( $all_tool_calls as $tc ) {
						$tool_input    = ! empty( $tc['input'] ) ? (object) $tc['input'] : new \stdClass();
						$raw_content[] = [
							'type'  => 'tool_use',
							'id'    => $tc['id'],
							'name'  => $tc['name'],
							'input' => $tool_input,
						];
					}
					// Fall back to the primary tool call if extraction yielded nothing.
					if ( empty( $raw_content ) ) {
						$tool_input  = ! empty( $tool_call['arguments'] ) ? (object) $tool_call['arguments'] : new \stdClass();
						$raw_content = [
							[
								'type'  => 'tool_use',
								'id'    => $tool_call['id'],
								'name'  => $tool_call['name'],
								'input' => $tool_input,
							],
						];
					}
				}
				$messages[] = [
					'role'    => 'assistant',
					'content' => $raw_content,
				];
				// Build one tool_result entry for every tool_use block in the assistant turn.
				$result_blocks = [];
				foreach ( $raw_content as $block ) {
					if ( ( $block['type'] ?? '' ) !== 'tool_use' ) {
						continue;
					}
					$tu_id           = $block['id'];
					$tu_result       = $tool_results[ $tu_id ] ?? [];
					$result_blocks[] = [
						'type'        => 'tool_result',
						'tool_use_id' => $tu_id,
						'content'     => \wp_json_encode( $tu_result ),
					];
				}
				// Fall back to the primary result if raw content had no tool_use blocks.
				if ( empty( $result_blocks ) ) {
					$result_blocks[] = [
						'type'        => 'tool_result',
						'tool_use_id' => $tool_call['id'],
						'content'     => $default_result_json,
					];
				}
				$messages[] = [
					'role'    => 'user',
					'content' => $result_blocks,
				];
				break;

			case 'openai':
			case 'grok':
				// Emit one tool_calls[] entry per executed call so calls 2..N are not dropped (#898).
				$tool_calls_payload = [];
				foreach ( $all_tool_calls as $tc ) {
					$tool_calls_payload[] = [
						'id'       => $tc['id'],
						'type'     => 'function',
						'function' => [
							'name'      => $tc['name'],
							'arguments' => \wp_json_encode( $tc['input'] ),
						],
					];
				}
				// Fall back to the primary tool call if extraction yielded nothing.
				if ( empty( $tool_calls_payload ) ) {
					$tool_calls_payload[] = [
						'id'       => $tool_call['id'],
						'type'     => 'function',
						'function' => [
							'name'      => $tool_call['name'],
							'arguments' => \wp_json_encode( $tool_call['arguments'] ),
						],
					];
				}
				$messages[] = [
					'role'       => 'assistant',
					'tool_calls' => $tool_calls_payload,
				];
				// One tool result message per tool_call_id.
				foreach ( $tool_calls_payload as $tc_entry ) {
					$tc_id      = $tc_entry['id'];
					$tc_result  = $tool_results[ $tc_id ] ?? $default_result;
					$messages[] = [
						'role'         => 'tool',
						'tool_call_id' => $tc_id,
						'content'      => \wp_json_encode( $tc_result ),
					];
				}
				break;

			case 'gemini':
				// Collect all functionCall parts from the raw Gemini response.
				$raw_parts      = $tool_response->raw['data']['candidates'][0]['content']['parts'] ?? [];
				$function_calls = array_values( array_filter( $raw_parts, fn( $p ) => isset( $p['functionCall'] ) ) );
				// Proxy responses carry no raw candidates (raw is the Worker's normalised
				// shape) — rebuild one functionCall part per executed call from
				// $all_tool_calls (mirrors the Claude branch's #898 multi-call fix),
				// forwarding thoughtSignature when the Worker captured one; Gemini 3.x
				// rejects a replayed functionCall part that omits it.
				if ( empty( $function_calls ) ) {
					$function_calls = array_map(
						static function ( array $tc ): array {
							$part = [
								'functionCall' => [
									'id'   => $tc['id'],
									'name' => $tc['name'],
									'args' => $tc['input'],
								],
							];
							if ( ! empty( $tc['thoughtSignature'] ) ) {
								$part['thoughtSignature'] = $tc['thoughtSignature'];
							}
							return $part;
						},
						$all_tool_calls
					);
				}
				$messages[]     = [
					'role'  => 'model',
					'parts' => $function_calls,
				];
				$response_parts = [];
				foreach ( $function_calls as $fc_part ) {
					$fc               = $fc_part['functionCall'];
					$fc_id            = $fc['id'] ?? $fc['name'];
					$result           = $tool_results[ $fc_id ] ?? [];
					$response_parts[] = [
						'functionResponse' => [
							'id'       => $fc_id,
							'name'     => $fc['name'],
							// json_encode turns [] into a JSON array; Gemini requires response to be an object.
							'response' => empty( $result ) ? new \stdClass() : $result,
						],
					];
				}
				$messages[] = [
					'role'  => 'user',
					'parts' => $response_parts,
				];
				break;

			default:
				$messages[] = [
					'role'    => 'user',
					'content' => 'Tool result: ' . $default_result_json,
				];
		}

		return $messages;
	}
}
