<?php
/**
 * Sends authenticated requests to the Cloudflare Worker AI proxy.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Proxy;

use WP_Error;
use Plume\Providers\HttpTimeout;
use Plume\Providers\ManagedCatalogue;
use Plume\Providers\StreamControl;
use Plume\Providers\Streaming\SseParser;
use Plume\Providers\Streaming\StreamingHttp;
use Plume\Runs\BackgroundScope;
use Plume\Telemetry\Surface;
use Plume\Tiers\TierConfig;
use Plume\Tiers\TierManager;
use Plume\Tiers\UsageTracker;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Sends Bearer-token-authenticated requests to the Cloudflare Worker proxy.
 *
 * Free/Trial/Pro Managed users are routed through this class for all providers
 * (Claude, OpenAI, Gemini). The Pro BYOK tier bypasses this class entirely and
 * calls the provider's own API directly.
 *
 * The Worker may serve a request for a provider it has disabled with Claude (#1020);
 * the response then carries the model that really answered, and the plugin records it.
 *
 * @since 1.2.0
 */
class ProxyClient {

	/**
	 * The refusal codes the Worker's background lane answers with.
	 *
	 * @since NEXT_VERSION
	 * @var string[]
	 */
	private const BACKGROUND_CODES = [
		'background_run_required',
		'background_feature_unsupported',
		'background_bad_request',
		'background_unavailable',
		'background_budget_exhausted',
		'background_run_limit',
		'background_runs_limit',
		'background_busy',
	];

	/**
	 * Option holding whether the site shares usage statistics with the managed service.
	 *
	 * @since 2.3.0
	 */
	public const OPTION_SHARE_USAGE_STATS = 'plume_share_usage_stats';

	/**
	 * Whether the site shares usage statistics with the managed service.
	 *
	 * Defaults to true when the option was never saved, so the option name and the
	 * default-true semantics live in exactly one place for every reader.
	 *
	 * @since 2.3.0
	 * @return bool True when the site shares statistics (the default), false when it has opted out.
	 */
	public static function shares_usage_stats(): bool {
		return (bool) get_option( self::OPTION_SHARE_USAGE_STATS, true );
	}

	/**
	 * Request headers that tell the Worker not to record usage statistics.
	 *
	 * Only the statistics are skipped; the Worker still counts credits.
	 *
	 * @since 2.3.0
	 * @return array<string, string> The opt-out header when the site has opted out, otherwise empty.
	 */
	public static function stats_headers(): array {
		if ( self::shares_usage_stats() ) {
			return [];
		}
		return [ 'X-Plume-No-Stats' => '1' ];
	}

	/**
	 * Send a chat request through the Cloudflare proxy.
	 *
	 * The Worker's KV store is the sole source of truth for credit enforcement —
	 * there is no local WordPress-side pre-check; a request that has exhausted
	 * its credits still reaches the Worker and is rejected there with a 429.
	 *
	 * @since 1.2.0
	 * @since 2.3.0 Sends the 'surface' option to the Worker.
	 * @since 2.3.0 Records the Worker's site-wide credits used (#1107).
	 * @param array<array{role: string, content: string}> $messages  Chat message history.
	 * @param string                                      $feature  Feature tag the Worker uses for credit-cost lookup: 'chat', 'generator', or 'seo'. Image generation routes through generate_image() → post() directly and never reaches chat().
	 * @param array<string, mixed>                        $options   Supports 'model', 'max_tokens', 'system', 'tools', 'tool_choice' (only 'any'), 'timeout' (seconds; defaults to PLUME_HTTP_TIMEOUT), 'surface' (plugin screen, Surface::VALUES; statistics only).
	 * @param string                                      $provider  Provider slug: 'claude', 'openai', or 'gemini'. Defaults to 'claude'.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function chat( array $messages, string $feature, array $options = [], string $provider = 'claude' ): array|WP_Error {
		$request = self::build_request( $messages, $feature, $options, $provider, false );
		if ( $request instanceof WP_Error ) {
			return $request;
		}

		$response = wp_remote_post(
			TierConfig::get_proxy_url() . $request['path'],
			[
				'headers' => self::request_headers( $request['token'] ),
				'body'    => $request['body'],
				'timeout' => $request['timeout'],
			]
		);

		if ( is_wp_error( $response ) ) {
			if ( HttpTimeout::is_timeout( $response ) ) {
				return new WP_Error( HttpTimeout::ERROR_CODE, HttpTimeout::message() );
			}
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = json_decode( wp_remote_retrieve_body( $response ), true ) ?? [];

		$failure = self::map_failure( $code, $body, $request['background'] );
		if ( null !== $failure ) {
			return $failure;
		}

		self::record_success( $body, $feature, $request['user_id'], $request['background'] );

		return $body;
	}

	/**
	 * Stream a chat request through the Cloudflare proxy.
	 *
	 * Sends `stream: true`, so call it only when ManagedCatalogue::streaming() is true for the
	 * tier: that is the one place the field is added, and a Worker that does not know it must
	 * never receive it. Worker events reach `$on_event` as they arrive, for display only. The
	 * result is the Worker's `done` body, exactly what chat() returns for the same reply: for
	 * Gemini and OpenAI a reply with text and a tool call streams the text, yet `done.content`
	 * is empty, so the streamed text is never used to build the result.
	 *
	 * Errors map as in chat(): the Worker answers a failure before it starts streaming with the
	 * same JSON and status as always (the transport buffers that body), and an `error` event
	 * after it started maps to the same codes and messages as the matching status. A 200 JSON
	 * reply (a Worker that ignored `stream`, for instance after a rollback) is taken as the
	 * `done` body.
	 *
	 * When `$control` stops the transfer, no `done` ever arrives. The result is then a partial
	 * body built from the streamed events with `partial` true; its tokens and `credits_charged`
	 * are estimates, and nothing is recorded locally (the Worker bills the real figure).
	 *
	 * @since 2.4.0
	 * @param array<array{role: string, content: string}> $messages  Chat message history.
	 * @param string                                      $feature   Feature tag: 'chat' or 'generator' (the Worker answers other features as JSON).
	 * @param array<string, mixed>                        $options   As for chat(); 'timeout' is the seconds without data before the call times out.
	 * @param string                                      $provider  Provider slug: 'claude', 'openai' or 'gemini'.
	 * @param callable                                    $on_event  Receives each StreamEvent.
	 * @param StreamControl|null                          $control   Stop signal and tick hook.
	 * @param callable|null                               $on_commit Called once, when the first Worker event is accepted (a retry is unsafe from then on).
	 * @return array<string, mixed>|WP_Error The `done` body, or a partial body after a stop.
	 */
	public static function chat_stream( array $messages, string $feature, array $options, string $provider, callable $on_event, ?StreamControl $control = null, ?callable $on_commit = null ): array|WP_Error {
		// The background lane never streams.
		if ( BackgroundScope::active() ) {
			return self::background_unavailable();
		}

		$request = self::build_request( $messages, $feature, $options, $provider, true );
		if ( $request instanceof WP_Error ) {
			return $request;
		}

		$reader = new ProxyStreamReader( $on_event, $on_commit );
		$parser = new SseParser();
		$feed   = static function ( array $frames ) use ( $reader ): void {
			foreach ( $frames as $frame ) {
				$reader->consume( $frame );
			}
		};
		$http   = new StreamingHttp(
			static function ( string $bytes ) use ( $parser, $feed ): void {
				$feed( $parser->feed( $bytes ) );
			},
			$control,
			$request['timeout']
		);

		$response = $http->post(
			TierConfig::get_proxy_url() . '/v1/chat',
			[
				'headers' => array_merge( self::request_headers( $request['token'] ), [ 'Accept' => 'text/event-stream' ] ),
				'body'    => $request['body'],
			]
		);
		if ( '' === $http->abort_reason() ) {
			$feed( $parser->finish() );
		}

		if ( $http->idle_timed_out() ) {
			return new WP_Error( HttpTimeout::ERROR_CODE, HttpTimeout::message() );
		}

		$done = $reader->done();
		if ( null === $done && $http->stopped() ) {
			return $reader->partial_body();
		}

		if ( is_wp_error( $response ) ) {
			if ( null !== $done ) {
				return self::finish_stream( $done, $feature, $request['user_id'] );
			}
			if ( HttpTimeout::is_timeout( $response ) ) {
				return new WP_Error( HttpTimeout::ERROR_CODE, HttpTimeout::message() );
			}
			return $response;
		}

		$code      = (int) wp_remote_retrieve_response_code( $response );
		$raw_body  = (string) wp_remote_retrieve_body( $response );
		$non_2xx   = $code < 200 || $code >= 300;
		$json_body = json_decode( $raw_body, true );

		// The transport buffers the body while it streams it, so a failure the Worker answered
		// before it started streaming is still readable here and maps exactly as in chat().
		if ( $non_2xx ) {
			return self::map_failure( $code, is_array( $json_body ) ? $json_body : [] )
				?? new WP_Error( 'service_error', __( 'Something went wrong on our side. Please try again in a moment.', 'plume' ) );
		}

		if ( null !== $done ) {
			return self::finish_stream( $done, $feature, $request['user_id'] );
		}

		$error = $reader->error();
		if ( null !== $error ) {
			// Unbilled by the Worker. The Worker's own text is never shown.
			if ( 'empty_answer' === $error['code'] ) {
				return self::map_failure( 502, [ 'code' => 'empty_answer' ] );
			}
			return self::map_failure( 'provider_unavailable' === $error['code'] ? 503 : 500, [ 'code' => 'provider_unavailable' === $error['code'] ? 'provider_unavailable' : 'internal_error' ] );
		}

		// An old Worker, or a stale capability flag after a rollback, answers a stream request
		// with its normal JSON reply: that is the result.
		if ( ! $reader->has_events() && is_array( $json_body ) && array_key_exists( 'content', $json_body ) ) {
			return self::finish_stream( $json_body, $feature, $request['user_id'] );
		}

		// The connection ended without a terminal event. The Worker may still have billed a
		// completed upstream call, but there is no result to return, and none is invented.
		return new WP_Error( 'service_error', __( 'Something went wrong on our side. Please try again in a moment.', 'plume' ) );
	}

	/**
	 * Record a finished stream and return its body.
	 *
	 * @param array<string, mixed> $body    The `done` body.
	 * @param string               $feature Feature tag.
	 * @param int                  $user_id User the call is for.
	 * @return array<string, mixed>
	 */
	private static function finish_stream( array $body, string $feature, int $user_id ): array {
		self::record_success( $body, $feature, $user_id );
		return $body;
	}

	/**
	 * Build the request: token guard, JSON body and timeout.
	 *
	 * @param array<array{role: string, content: string}> $messages Chat message history.
	 * @param string                                      $feature  Feature tag.
	 * @param array<string, mixed>                        $options  See chat().
	 * @param string                                      $provider Provider slug.
	 * @param bool                                        $stream   Whether to add the `stream` field. Only chat_stream() passes true.
	 * @return array{token: string, user_id: int, body: string, timeout: int, path: string, background: bool}|WP_Error
	 */
	private static function build_request( array $messages, string $feature, array $options, string $provider, bool $stream ): array|WP_Error {
		$token = SiteRegistration::get_site_token();
		if ( empty( $token ) ) {
			// Inline registration risks a loopback deadlock on single-worker setups because
			// the Worker's challenge callback is a fresh HTTP request that would queue behind
			// the in-flight request.
			if ( ! has_action( 'shutdown', [ SiteRegistration::class, 'maybe_register' ] ) ) {
				add_action( 'shutdown', [ SiteRegistration::class, 'maybe_register' ] );
			}
			// Routed through SiteRegistration so a permanent verification failure on
			// record (site_unreachable) takes precedence over the generic "still
			// connecting" not_registered message — the two call sites can't drift.
			// This code (or 'not_registered') is one of REGISTRATION_RETRY_CODES in
			// src/admin/components/Chat/ChatApp.jsx; site_unreachable is deliberately
			// NOT in that set, so it surfaces immediately instead of being retried.
			return SiteRegistration::get_unavailable_error();
		}

		// Inside a background run the call goes to the lane's own address, never to /v1/chat. That is the
		// flag: an old Worker has no such address and answers 404, which spends nothing. And nothing is sent
		// at all unless the Worker has said the lane is on.
		$background = BackgroundScope::active();
		if ( $background && ! ManagedCatalogue::background( TierManager::get_user_tier() ) ) {
			return self::background_unavailable();
		}

		$payload = [
			'messages' => $messages,
			'provider' => $provider,
			'feature'  => $feature,
		];

		if ( isset( $options['model'] ) ) {
			$payload['model'] = $options['model'];
		}
		if ( isset( $options['max_tokens'] ) ) {
			$payload['max_tokens'] = $options['max_tokens'];
		}
		if ( isset( $options['system'] ) ) {
			$payload['system'] = $options['system'];
		}
		if ( ! empty( $options['tools'] ) ) {
			$payload['tools'] = $options['tools'];
		}
		// Only the exact string the Worker understands is forwarded.
		if ( 'any' === ( $options['tool_choice'] ?? null ) ) {
			$payload['tool_choice'] = 'any';
		}
		// Used only for statistics, so it is left out when the site does not share them.
		$surface = Surface::normalise( $options['surface'] ?? '' );
		if ( '' !== $surface && self::shares_usage_stats() ) {
			$payload['surface'] = $surface;
		}
		if ( $background ) {
			// The Worker takes the run as text and never reads a "background" field.
			$payload['run_id'] = (string) BackgroundScope::run_id();
		}
		if ( $stream && ! $background ) {
			$payload['stream'] = true;
		}

		$body_json = wp_json_encode( $payload );
		if ( false === $body_json ) {
			return new WP_Error( 'json_encode_failed', __( 'Failed to encode request payload.', 'plume' ) );
		}

		return [
			'token'      => (string) $token,
			'user_id'    => get_current_user_id(),
			'body'       => $body_json,
			// A client-side setting: deliberately not part of the payload sent to the Worker.
			'timeout'    => HttpTimeout::resolve( (int) ( $options['timeout'] ?? 0 ), PLUME_HTTP_TIMEOUT ),
			'path'       => $background ? '/v1/chat/background' : '/v1/chat',
			'background' => $background,
		];
	}

	/**
	 * The error for a background call that cannot be made, with the plugin's own words.
	 *
	 * @param string $code Error code, one of the Worker's `background_*` codes.
	 * @return WP_Error
	 */
	private static function background_unavailable( string $code = 'background_unavailable' ): WP_Error {
		return new WP_Error( $code, __( 'Plume\'s background allowance could not be used just now.', 'plume' ) );
	}

	/**
	 * Request headers for /v1/chat.
	 *
	 * @param string $token Site token.
	 * @return array<string, string>
	 */
	private static function request_headers( string $token ): array {
		return array_merge(
			[
				'Content-Type'  => 'application/json',
				'Authorization' => 'Bearer ' . $token,
			],
			self::stats_headers()
		);
	}

	/**
	 * Map a Worker failure status to the error the caller sees.
	 *
	 * Shared by chat() and chat_stream() so the two cannot drift.
	 *
	 * @param int                  $code       HTTP status code.
	 * @param array<string, mixed> $body       Decoded JSON body ([] when it was not JSON).
	 * @param bool                 $background Whether the call was made to the background lane.
	 * @return WP_Error|null Null for a 2xx status.
	 */
	private static function map_failure( int $code, array $body, bool $background = false ): ?WP_Error {
		if ( $background ) {
			$refusal = self::map_background_refusal( $code, $body );
			if ( null !== $refusal ) {
				return $refusal;
			}
		}

		if ( 429 === $code ) {
			// The Worker's site-wide total (#1107): a limit reached by another author shows here too.
			// Never from the background lane, whose figures are not the credits a person spends.
			if ( ! $background ) {
				UsageTracker::record_site_used( $body['used'] ?? null, $body['credits_month'] ?? null );
			}
			return new WP_Error( 'rate_limit_exceeded', __( 'Monthly usage limit reached.', 'plume' ) );
		}

		if ( 401 === $code ) {
			// Token may be stale — clear it so maybe_register() re-issues on the next proxy call.
			// Re-registration is async; the current request cannot be retried transparently.
			// TODO #326: inline register() + retry once to avoid user-visible auth errors.
			delete_option( SiteRegistration::OPTION_TOKEN );
			if ( ! has_action( 'shutdown', [ SiteRegistration::class, 'maybe_register' ] ) ) {
				add_action( 'shutdown', [ SiteRegistration::class, 'maybe_register' ] );
			}
			// This code is one of REGISTRATION_RETRY_CODES in src/admin/components/Chat/ChatApp.jsx,
			// which silently retries the request instead of surfacing this to the user immediately.
			return new WP_Error( 'auth_failed', __( 'Reconnecting this site to Plume AI - Write and Design. Please try sending your message again in a moment.', 'plume' ) );
		}

		// A provider refused the call because of where the site is hosted. The Worker charged
		// nothing. The status of the exception built from this error is 0, so it is never
		// retried. The Worker's text is not shown: the plugin's own copy points at an own key.
		if ( 403 === $code && RegionRefusal::CODE === ( $body['code'] ?? '' ) ) {
			RegionRefusal::flag();
			return new WP_Error( RegionRefusal::CODE, RegionRefusal::message() );
		}

		// The Worker reports upstream provider failures (retired model, depleted provider
		// credit, overload) with a neutral code. A code-less 500 + 'Internal proxy error' pair
		// is what Workers deployed before that code existed return, so both are treated the
		// same. Current Workers tag their own faults with `internal_error`; those fall through
		// to service_error so a Worker bug is not misreported as a provider outage.
		if (
			( 503 === $code && 'provider_unavailable' === ( $body['code'] ?? '' ) )
			|| ( 500 === $code && 'Internal proxy error' === ( $body['error'] ?? '' ) && ! isset( $body['code'] ) )
		) {
			return new WP_Error( 'provider_unavailable', __( 'This AI model is temporarily unavailable. Please try again later or choose another model.', 'plume' ) );
		}

		// The model returned no text. The Worker charged nothing, and the wording stays neutral
		// because SEO shares this guard with the Generator.
		if ( 502 === $code && 'empty_answer' === ( $body['code'] ?? '' ) ) {
			return new WP_Error( 'empty_answer', __( 'The AI model returned no text, so nothing was charged. Please try again.', 'plume' ) );
		}

		// A fault in the Worker itself: keep the generic service_error code but never show the
		// Worker's non-localised, developer-facing text.
		if ( 500 === $code && 'internal_error' === ( $body['code'] ?? '' ) ) {
			return new WP_Error( 'service_error', __( 'Something went wrong on our side. Please try again in a moment.', 'plume' ) );
		}

		if ( $code < 200 || $code >= 300 ) {
			// translators: %d is the HTTP status code returned by the service.
			return new WP_Error( 'service_error', $body['error'] ?? sprintf( __( 'Plume AI - Write and Design returned HTTP %d', 'plume' ), $code ) );
		}

		return null;
	}

	/**
	 * A refusal from the background lane, mapped on the Worker's `code` and never on its text.
	 *
	 * A 404 is a Worker that has no lane (an older one, after a rollback). A body code starting
	 * `background_` is the lane's own refusal. Anything else returns null and takes the ordinary
	 * mapping, so a plain outage keeps its usual wording.
	 *
	 * @param int                  $code HTTP status code.
	 * @param array<string, mixed> $body Decoded JSON body.
	 * @return WP_Error|null Null when the ordinary mapping should decide.
	 */
	private static function map_background_refusal( int $code, array $body ): ?WP_Error {
		$worker_code = is_string( $body['code'] ?? null ) ? $body['code'] : '';
		if ( 0 === strpos( $worker_code, 'background_' ) ) {
			// Only the codes the Worker documents are kept. Anything else that merely looks like one is the
			// generic "not available", so no unchecked text is ever stored as a run's error code.
			return self::background_unavailable( in_array( $worker_code, self::BACKGROUND_CODES, true ) ? $worker_code : 'background_unavailable' );
		}
		if ( 404 === $code ) {
			return self::background_unavailable();
		}
		return null;
	}

	/**
	 * Record what a successful reply cost.
	 *
	 * @param array<string, mixed> $body       The reply body (JSON, or a stream's `done`).
	 * @param string               $feature    Feature tag.
	 * @param int                  $user_id    User the call is for.
	 * @param bool                 $background Whether the call was made to the background lane.
	 * @return void
	 */
	private static function record_success( array $body, string $feature, int $user_id, bool $background = false ): void {
		// A call went through, so whatever refused the region before no longer does. One read
		// on the usual path; a write only after a refusal.
		RegionRefusal::clear_if_flagged();

		// A background call spends from its own pool. Neither the per-user log nor the site-wide
		// figure may ever see it, whatever the reply carries, or the credit meters would be wrong.
		// The run counts `credits_charged` itself.
		if ( $background ) {
			return;
		}

		// Chat credits are logged once, as an accumulated sum across all agentic-loop
		// iterations, by ChatRestController::send_message() after the loop completes
		// (each iteration is billed individually by the Worker; PHP sums what it reports).
		// The per-iteration ProxyClient call must not additionally log them here.
		if ( isset( $body['credits_charged'] ) && 'chat' !== $feature ) {
			UsageTracker::log_usage( (int) $body['credits_charged'], $user_id );
		}

		// Every managed feature goes through here, so this one call keeps the site-wide
		// figure current for all of them (#1107). Unlike log_usage() above it is a
		// running total, so recording it on every agentic-loop iteration is correct.
		if ( isset( $body['credits_used'] ) ) {
			UsageTracker::record_site_used( $body['credits_used'], $body['credits_month'] ?? null );
		}
	}
}
