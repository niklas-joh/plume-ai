<?php
/**
 * REST controller for sending a chat message.
 *
 * @package Plume
 */

declare( strict_types=1 );
namespace Plume\Modules\Chat;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Plume\PageEdit\PageChangeRequest;
use Plume\PageEdit\PageChangeRestController;
use Plume\PageEdit\PageEditor;
use Plume\Content\PostDrafting;
use Plume\Core\PlainText;
use Plume\Core\RestApi;
use Plume\PageMake\PageCreation;
use Plume\Providers\ProviderFactory;
use Plume\Providers\ProviderException;
use Plume\Providers\ProviderInterface;
use Plume\Providers\WordPressAi\Conversation;
use Plume\Providers\WordPressAi\ModelChoice;
use Plume\Rest\SseEmitter;
use Plume\Rest\StreamingCapability;
use Plume\Telemetry\Surface;
use Plume\Tools\ToolRegistry;
use Plume\Tools\ToolExecutor;
use Plume\Voice\VoiceInjector;
use Plume\Proxy\SiteRegistration;
use Plume\Tiers\UsageTracker;

/**
 * REST controller that runs one chat turn.
 *
 * Route:
 *   POST /plume/v1/conversations/{id}/messages — send message (AI turn)
 *
 * The route requires the edit_posts capability. Conversations themselves are
 * ConversationsRestController's, the provider list and post search ChatLookupsRestController's.
 */
class ChatRestController {

	use ChatRestAccess;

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
	 * Register the route that sends a message.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function register_routes(): void {

		RestApi::register(
			'/conversations/(?P<id>\d+)/messages',
			RestApi::require_cap( 'edit_posts' ),
			[
				[
					'methods'  => \WP_REST_Server::CREATABLE,
					'callback' => [ $this, 'send_message' ],
					'args'     => [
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
						// `type` and `pattern` only: with no default and no callbacks,
						// core validates the id only when one is sent.
						'request_id'      => [
							'type'    => 'string',
							'pattern' => '^[A-Za-z0-9-]{8,64}$',
						],
						// No callbacks, as for `provider`: core then enforces the enum.
						'starter'         => [
							'type'    => 'string',
							'default' => '',
							'enum'    => [ '', StarterRunner::WRITE_POST ],
						],
						// The day a new post was asked for on the Calendar, checked before it is kept.
						'schedule_at'     => [
							'type'              => 'string',
							'default'           => '',
							'sanitize_callback' => 'sanitize_text_field',
						],
						// The post open in the editor, which is the only one a change is written into.
						'open_post_id'    => [
							'type'    => 'integer',
							'default' => 0,
						],
						// The first words of the part picked in the post open beside the chat.
						'quote'           => [
							'type'              => 'string',
							'default'           => '',
							'sanitize_callback' => [ SelectedPart::class, 'clean' ],
						],
						// The message carries the person's own version of the draft that waits.
						'has_own_draft'   => [
							'type'    => 'boolean',
							'default' => false,
						],
					],
				],
			]
		);
	}

	/**
	 * Append a user message and run an AI completion turn, including tool-call loops.
	 *
	 * Handles multi-step tool-call agentic loops up to 5 iterations, and one more when a page is made.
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
	 * @since 2.6.0 With `starter` set to `write_post` the message is drafted into a post that
	 *                     waits for review (see StarterRunner); 422 `post_type_not_allowed` when the person
	 *                     or the site does not allow it, before anything is stored or spent.
	 * @since NEXT_VERSION With a `request_id` this conversation already holds, returns 409
	 *                     `message_already_received` and runs nothing, so a send repeated after
	 *                     a dropped connection is not run or charged twice.
	 * @since NEXT_VERSION A new post draft, or a change to a saved post, waiting for review is sent
	 *                     to the AI with the message (see WaitingDraft), unless `has_own_draft` says
	 *                     the message holds it. Without `has_own_draft`, a note of the page
	 *                     changes not yet applied goes with it.
	 * @throws \Throwable Rethrown after the unanswered message is removed. A ProviderException is
	 *                    caught and mapped to a response instead (see fail_turn()).
	 */
	public function send_message( \WP_REST_Request $request ): \WP_REST_Response {
		$context = $this->prepare_turn( $request );
		if ( $context instanceof \WP_REST_Response ) {
			return $context; // 403 / 422 / 503 exactly as before; the observer is not opened.
		}

		$observer = $this->make_turn_observer( $request );
		$observer->on_run_open( $context );

		try {
			$result = StarterRunner::WRITE_POST === $request->get_param( 'starter' )
				? ( new StarterRunner( $this->tool_executor ) )->run( $context, $observer )
				: ( new TurnRunner( $this->tool_registry, $this->tool_executor ) )->run_turn( $context, $observer );
		} catch ( ProviderException $e ) {
			return $this->fail_turn( $context, $e, $observer );
		} catch ( \Throwable $e ) {
			// No answer will be stored, so the question goes too and can be sent again.
			$context->store->delete_message( $context->conv_id, $context->user_message_id );
			throw $e;
		}

		$payload = TurnPersister::finish_turn( $context, $result );
		$observer->on_done( $payload, $result->turn_status );
		return rest_ensure_response( $payload );
	}

	/**
	 * Sanitise the `content` of a message, depending on where it comes from.
	 *
	 * Ask Plume (`editor_block`) sends a prompt that carries the block's own inline HTML
	 * (links, bold) and `[plume-rewrite]` / `[plume-source]` markers. Tag-stripping
	 * (`sanitize_textarea_field`) would remove the formatting from the text the model
	 * rewrites, so that surface gets `wp_kses_post`. Every other surface is typed text,
	 * which gets `PlainText::multiline()`.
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

		return PlainText::multiline( $value );
	}

	/**
	 * The id the browser sent a stored message with, or '' for a message without one.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, mixed> $message Message row.
	 * @return string
	 */
	public static function request_id_of( array $message ): string {
		$meta = json_decode( (string) ( $message['meta'] ?? '' ), true );
		return is_array( $meta ) && is_string( $meta['request_id'] ?? null ) ? $meta['request_id'] : '';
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

		// A send repeated after a dropped connection: the first one is running or done.
		$request_id = (string) $request->get_param( 'request_id' );
		if ( '' !== $request_id && in_array( $request_id, array_map( [ self::class, 'request_id_of' ], $store->get_messages( $conv_id ) ), true ) ) {
			return new \WP_REST_Response(
				[
					'message' => __( 'Plume already has this message. Open this conversation again shortly to see the reply.', 'plume' ),
					'code'    => 'message_already_received',
				],
				409
			);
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

		// A site that cannot take a page says so here, so asking for one costs nothing.
		$no_page = Surface::EDITOR_BLOCK !== $surface && PageCreation::asks_for_a_page( (string) $content )
			? PageCreation::refusal( $user_id )
			: null;
		if ( PageCreation::SWITCHED_OFF === $no_page || PageCreation::NO_BLOCK_EDITOR === $no_page ) {
			return new \WP_REST_Response(
				[
					'message' => PageCreation::message( $no_page ),
					'code'    => $no_page,
				],
				422
			);
		}

		$answering = $this->chat_provider( (string) $provider_param, (string) $model );
		if ( $answering instanceof \WP_REST_Response ) {
			return $answering;
		}
		[ $provider, $provider_slug, $model ] = $answering;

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
		// Words from a post are taken only from the chat beside one the person may edit.
		$quote = 'editor_chat' === $surface && $context_post && \current_user_can( 'edit_post', $context_post_id )
			? SelectedPart::clean( $request->get_param( 'quote' ) )
			: '';
		$meta  = '' === $request_id ? [] : [ 'request_id' => $request_id ];
		if ( '' !== $quote ) {
			$meta[ SelectedPart::META_KEY ] = $quote;
		}
		$user_message_id = $store->add_message( $conv_id, 'user', $content, '', 0, $meta );
		$history         = $store->get_messages( $conv_id );
		$stored          = $history;
		// Read before the history is shortened below, so an old reply still counts.
		$read_others = TurnPersister::has_read_others( $history );
		if ( ProviderFactory::AI_CLIENT_SLUG === $provider_slug ) {
			// A chat that has started keeps its model.
			$kept    = self::claude_model_of( $history );
			$model   = '' !== $kept ? $kept : $model;
			$history = Conversation::recent( $history );
		}

		// A chat started by another AI app's suggestion opens with Plume's own line, and an AI
		// may refuse a conversation that opens with an answer. WaitingDraft tells it what waits.
		while ( 'assistant' === ( $history[0]['role'] ?? '' ) ) {
			array_shift( $history );
		}

		$messages = array_map(
			fn( $m ) => [
				'role'    => $m['role'],
				'content' => $m['content'],
			],
			$history
		);
		$quotes   = array_filter( array_map( [ SelectedPart::class, 'of' ], array_values( $history ) ) );

		$injector = $this->make_voice_injector();
		// Decided here, once, so the model is told the same thing wherever it is told.
		// An attached post that is not the open one cannot be written into.
		$changes_post = 'editor_chat' === $surface && $context_post
			&& absint( $request->get_param( 'open_post_id' ) ) === $context_post_id
			// A longer message about a post goes to the rewrite. A page has none, so the editor says it is too long.
			&& ( 'page' === $context_post->post_type || mb_strlen( (string) $content ) <= PageChangeRestController::MAX_REQUEST_LENGTH )
			&& StarterRunner::WRITE_POST !== $request->get_param( 'starter' )
			&& $this->changes_in_post( $context_post_id, '' !== $quote )
			? $context_post_id : 0;
		$this->tool_executor->start_turn( $context_post, $user_id, $read_others, $changes_post );

		$system = ( new ChatSystemPrompt(
			$injector,
			fn(): string => $this->site_brief( $provider->supports_tools() )
		) )->build( $user_id, $surface, $context_post_id, $context_post, $changes_post > 0 );

		$plan_intent   = TerminalStateGuard::plan_intent( (string) $content, $context_post_id, $surface );
		$waiting_draft = $is_text_edit || $request->get_param( 'has_own_draft' ) ? '' : WaitingDraft::of( $user_id, $conv_id, $stored );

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
			waiting_draft:   $waiting_draft,
			schedule_at:     (string) $request->get_param( 'schedule_at' ),
			context_post_id: $context_post_id,
			quotes:          $quotes,
		);
	}

	/**
	 * Whether a change to this post is made in the post itself (see PageChangeRequest::takes()).
	 *
	 * @since NEXT_VERSION
	 * @param int  $post_id  Post open in the editor.
	 * @param bool $selected Whether one part of it is picked.
	 * @return bool
	 */
	private function changes_in_post( int $post_id, bool $selected ): bool {
		$requests = new PageChangeRequest( new PageEditor( $this->tool_registry ), $this->make_provider_factory(), $this->current_tier() );

		return $requests->takes( $post_id, $selected );
	}

	/**
	 * The Claude model that wrote the latest answer of a chat, or '' for a new chat.
	 *
	 * @since 2.7.0
	 * @param array<int, array<string, mixed>> $history Stored messages, oldest first.
	 * @return string
	 */
	private static function claude_model_of( array $history ): string {
		$known = ModelChoice::claude_models();

		foreach ( array_reverse( $history ) as $message ) {
			if ( 'assistant' !== ( $message['role'] ?? '' ) ) {
				continue;
			}
			// Claude may answer with a dated form of the model asked for.
			$model = (string) preg_replace( '/-\d{8}$/', '', (string) ( $message['model'] ?? '' ) );
			if ( in_array( $model, $known, true ) ) {
				return $model;
			}
		}

		return '';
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
		$answering = AnsweringProvider::choose( $this->make_provider_factory(), $this->current_tier(), $provider_param, $model );
		if ( ! \is_wp_error( $answering ) ) {
			return $answering;
		}

		$code = (string) $answering->get_error_code();
		$body = [ 'message' => $answering->get_error_message() ];
		if ( AnsweringProvider::NO_KEY !== $code ) {
			$body['code'] = $code;
		}

		return new \WP_REST_Response( $body, (int) ( $answering->get_error_data()['status'] ?? 500 ) );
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
		// A 429 means "out of Plume credits" to the screen; a connected provider's rate limit is not that.
		if ( 429 === $provider_status && ProviderFactory::AI_CLIENT_SLUG === $context->provider_slug ) {
			$provider_status = 503;
		}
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

	// ── Overridable factory methods (for testing) ─────────────────────────────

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
	 * @since 2.6.0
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
		return Surface::EDITOR_BLOCK !== $request->get_param( 'surface' )
			&& StreamingCapability::requested( $request );
	}
}
