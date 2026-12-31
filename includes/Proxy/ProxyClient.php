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
use Plume\Background\BackgroundScope;
use Plume\Telemetry\Surface;
use Plume\Tiers\TierConfig;
use Plume\Tiers\TierManager;
use Plume\Tiers\UsageBreakdown;
use Plume\Tiers\UsageTracker;
use Plume\Tiers\WorkerConfig;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Sends Bearer-token-authenticated requests to the Cloudflare Worker proxy.
 *
 * Free/Trial/Pro Managed users without their own key are routed through this class.
 * The Pro BYOK tier bypasses this class entirely and calls the provider's own API
 * directly.
 *
 * Managed credits run on Claude only: the Worker refuses a request that names OpenAI
 * or Gemini, and ProviderFactory::resolve_text_slug() asks it for Claude instead.
 *
 * @since 1.2.0
 */
class ProxyClient {

	/**
	 * The refusal codes the Worker's background lane answers with.
	 *
	 * @since 2.5.0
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
		'background_jobs_limit',
		'background_unbilled_limit',
		'background_batch_unavailable',
		'background_job_not_found',
	];

	/**
	 * What a job id looks like: a lower case UUID, nothing before or after it.
	 *
	 * The Worker issues the id, so it is checked on receipt and again before every request, and it is
	 * never taken from model output or a web request.
	 *
	 * @since 2.6.0
	 * @var string
	 */
	public const JOB_ID_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/D';

	/**
	 * Most seconds the Worker's `retry_after` is taken to mean.
	 *
	 * @since 2.6.0
	 * @var int
	 */
	public const RETRY_MAX_SECONDS = 3600;

	/**
	 * The `code` values a finished job can carry that Plume keeps. Anything else reads `job_failed`.
	 *
	 * @since 2.6.0
	 * @var string[]
	 */
	private const JOB_CODES = [
		'job_refused',
		'job_expired',
		'job_failed',
		'job_no_result',
		'job_not_submitted',
		'job_errored',
		'job_canceled',
		'empty_answer',
	];

	/**
	 * Seconds to wait for a picture. The Worker gives up after 20, so the plugin never does so first.
	 *
	 * @since NEXT_VERSION
	 */
	private const PICTURE_TIMEOUT = 45;

	/**
	 * Most bytes read of a picture answer. A picture is well under 1 MB.
	 *
	 * @since NEXT_VERSION
	 */
	private const PICTURE_MAX_BYTES = 4 * MB_IN_BYTES;

	/**
	 * Largest photo sent to have its background removed, and largest answer accepted. The
	 * Worker's own limit (CUTOUT_MAX_BYTES).
	 *
	 * @since NEXT_VERSION
	 */
	public const CUTOUT_MAX_BYTES = 10 * MB_IN_BYTES;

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
	 * @param array<string, mixed>                        $options   Supports 'model', 'max_tokens', 'system', 'tools', 'timeout' (seconds; defaults to PLUME_HTTP_TIMEOUT), 'surface' (plugin screen, Surface::VALUES; statistics only).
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

		self::record_success( $body, $request['background'] );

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
				return self::finish_stream( $done );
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
			return self::finish_stream( $done );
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
			return self::finish_stream( $json_body );
		}

		// The connection ended without a terminal event. The Worker may still have billed a
		// completed upstream call, but there is no result to return, and none is invented.
		return new WP_Error( 'service_error', __( 'Something went wrong on our side. Please try again in a moment.', 'plume' ) );
	}

	/**
	 * Hand a request to the Worker as a batch job, at half the credits, and get back only its id.
	 *
	 * Used from inside a background run only, and only when `/v1/config` said batch is on (ManagedCatalogue::batch()).
	 * The body is the one chat() would send for the same input, so the job is priced and checked as the
	 * synchronous call is; only the address differs. Nothing here records a credit meter and nothing is retried:
	 * a retry after a timeout could create a second job.
	 *
	 * The answer is mapped on the Worker's `code` and never on its text. A plain 404 is a Worker without the jobs
	 * address (after a rollback) and reads `background_batch_unavailable`, so the caller can use the synchronous
	 * route, as it can for any answer that says nothing was accepted. An error whose data holds `uncertain` means
	 * the request may have reached the Worker and been accepted, so the caller must never send it again by
	 * another route.
	 *
	 * @since 2.6.0
	 * @param array<array{role: string, content: string}> $messages Chat message history.
	 * @param string                                      $feature  'chat' or 'generator', the features the lane serves.
	 * @param array<string, mixed>                        $options  As for chat(). 'timeout' is ignored: a job's call is never held open for long.
	 * @param string                                      $provider Provider slug. The lane serves Claude only.
	 * @return array{job_id: string, retry_after: int}|WP_Error The job id with the seconds to wait before asking, or an error.
	 */
	public static function submit_job( array $messages, string $feature, array $options = [], string $provider = 'claude' ): array|WP_Error {
		if ( ! BackgroundScope::active() ) {
			return self::background_unavailable();
		}
		if ( ! ManagedCatalogue::batch( TierManager::get_user_tier() ) ) {
			return self::background_unavailable( 'background_batch_unavailable' );
		}

		$request = self::build_request( $messages, $feature, $options, $provider, false );
		if ( $request instanceof WP_Error ) {
			return $request;
		}

		$response = wp_remote_post(
			TierConfig::get_proxy_url() . '/v1/chat/background/jobs',
			[
				'headers' => self::request_headers( $request['token'] ),
				'body'    => $request['body'],
				// Longer than the Worker's own 30 seconds for Anthropic's create call, so the plugin never gives up first.
				'timeout' => PLUME_HTTP_TIMEOUT,
			]
		);

		if ( is_wp_error( $response ) ) {
			// No answer: the Worker may have taken the job all the same.
			return HttpTimeout::is_timeout( $response )
				? new WP_Error( HttpTimeout::ERROR_CODE, HttpTimeout::message(), [ 'uncertain' => true ] )
				: self::job_service_error( true );
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		$body   = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		$body   = is_array( $body ) ? $body : [];

		// A Worker without the jobs address answers a bare 404, which spends nothing.
		if ( 404 === $status && ! isset( $body['code'] ) ) {
			return self::background_unavailable( 'background_batch_unavailable' );
		}

		if ( $status < 200 || $status >= 300 ) {
			$failure = self::map_failure( $status, $body, true );
			// The last branch of map_failure() would carry the Worker's own text, which is never shown here.
			if ( null === $failure || 'service_error' === $failure->get_error_code() ) {
				// Any server fault may come after the job was taken, whatever code the Worker put on it.
				return self::job_service_error( $status >= 500 );
			}
			return $failure;
		}

		if ( ! self::is_job_id( $body['job_id'] ?? null ) ) {
			// Accepted, with nothing to collect it by.
			return self::job_service_error( true );
		}

		return [
			'job_id'      => (string) $body['job_id'],
			'retry_after' => self::clamp_retry( $body['retry_after'] ?? null ),
		];
	}

	/**
	 * Ask the Worker how a batch job is getting on, and collect it when it has finished.
	 *
	 * Used from inside a background run only. It does not check the lane or batch flags: the Worker keeps
	 * answering polls for jobs already submitted when a kill switch is on, and a job already reserved should
	 * be collected. Nothing here writes a credit meter. The job id is checked against JOB_ID_PATTERN before
	 * anything is sent and is encoded in the address.
	 *
	 * What the Worker answered, and what comes back:
	 *
	 * | Worker | Result |
	 * |---|---|
	 * | `pending`, or `succeeded` with no `content` key (a settled job polled inside the Worker's gap) | `state` pending with `retry_after`. The credits are only ever taken from the one answer that carries `content`, so a job is never counted twice |
	 * | `succeeded` with `content` (an empty string too) | The body, with `credits_charged` clamped to 0 to WorkerConfig::job_credit_ceiling() |
	 * | `refused`, `failed`, `expired` | `state`, a `code` from JOB_CODES (else `job_failed`) and `credits_charged`, which is normally 0 but is the stored charge for an `expired` job that had settled before |
	 * | 404, or a job id that is not one | WP_Error `background_job_not_found`: the job is lost, so the wait ends |
	 * | another 4xx | `failed` with `job_failed`, ending the wait |
	 * | timeout, transport error, 429, 5xx, 3xx, a body that cannot be read, an unknown `state` | `pending` with the Worker's poll time. The 26 hour limit of the engine bounds this, so a dead Worker cannot keep a run alive for ever |
	 * | 401 | The token is cleared and registration is scheduled, as everywhere, then `pending`, so the next check uses the new token. A new token may belong to a different site record at the Worker, after which jobs submitted under the old one read 404 and are lost: terminal, and at most three jobs |
	 *
	 * @since 2.6.0
	 * @param string $job_id Job id, as submit_job() returned it.
	 * @return array<string, mixed>|WP_Error A `state` of pending, succeeded, refused, failed or expired with the fields above, or an error.
	 */
	public static function poll_job( string $job_id ): array|WP_Error {
		if ( ! BackgroundScope::active() ) {
			return self::background_unavailable();
		}
		if ( ! self::is_job_id( $job_id ) ) {
			return self::job_not_found();
		}
		$token = self::site_token_or_error();
		if ( $token instanceof WP_Error ) {
			// A job already taken is still waiting for its result: with no token to ask now, try again later.
			return self::pending_job();
		}

		$response = wp_remote_get(
			TierConfig::get_proxy_url() . '/v1/chat/background/jobs/' . rawurlencode( $job_id ),
			[
				'headers'             => self::request_headers( $token ),
				'timeout'             => PLUME_HTTP_TIMEOUT,
				// A reply is a few thousand words at most.
				'limit_response_size' => 262144,
			]
		);

		if ( is_wp_error( $response ) ) {
			return self::pending_job();
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		$body   = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		$body   = is_array( $body ) ? $body : [];

		if ( 404 === $status ) {
			return self::job_not_found();
		}
		if ( 401 === $status ) {
			// Only for what it does: clear the stale token and schedule registration.
			self::map_failure( 401, [], true );
			return self::pending_job();
		}
		if ( 408 === $status || 425 === $status || 429 === $status || $status >= 500 ) {
			return self::pending_job();
		}
		if ( $status >= 400 ) {
			return [
				'state'           => 'failed',
				'code'            => 'job_failed',
				'credits_charged' => 0,
			];
		}
		if ( $status < 200 || $status >= 300 ) {
			return self::pending_job();
		}

		$state = is_string( $body['state'] ?? null ) ? $body['state'] : '';
		if ( 'succeeded' === $state ) {
			// A settled job polled inside the Worker's gap has no `content` key: that is a wait, not an empty answer.
			if ( ! array_key_exists( 'content', $body ) ) {
				return self::pending_job( $body['retry_after'] ?? null );
			}
			$body['credits_charged'] = self::clamp_credits( $body['credits_charged'] ?? 0 );
			self::record_success( $body, true );
			return $body;
		}
		if ( in_array( $state, [ 'refused', 'failed', 'expired' ], true ) ) {
			$code = is_string( $body['code'] ?? null ) && in_array( $body['code'], self::JOB_CODES, true ) ? $body['code'] : 'job_failed';
			return [
				'state'           => $state,
				'code'            => $code,
				'credits_charged' => self::clamp_credits( $body['credits_charged'] ?? 0 ),
			];
		}

		return self::pending_job( 'pending' === $state ? ( $body['retry_after'] ?? null ) : null );
	}

	/**
	 * Ask the Worker to draw one picture. A delivered picture costs credits.
	 *
	 * Never sent twice, because a second try could charge twice. Every failure has the plugin's own words,
	 * never the Worker's, and says that nothing was charged only when that is certain.
	 *
	 * @since NEXT_VERSION
	 * @param string $prompt       What to draw, look included.
	 * @param string $aspect_ratio Shape, for example '16:9'.
	 * @return string|WP_Error The picture in base64, unchecked, or an error whose data holds a `status`.
	 */
	public static function picture( string $prompt, string $aspect_ratio ): string|WP_Error {
		$token = self::site_token_or_error();
		if ( $token instanceof WP_Error ) {
			return 'not_registered' === $token->get_error_code() ? self::picture_reconnecting() : $token;
		}

		$response = wp_remote_post(
			TierConfig::get_proxy_url() . '/v1/images',
			[
				'headers'             => self::request_headers( $token ),
				'body'                => (string) wp_json_encode(
					[
						'prompt'       => $prompt,
						'aspect_ratio' => $aspect_ratio,
					]
				),
				'timeout'             => self::PICTURE_TIMEOUT,
				'limit_response_size' => self::PICTURE_MAX_BYTES,
			]
		);

		$status = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
		$body   = json_decode( wp_remote_retrieve_body( $response ), true );
		$body   = is_array( $body ) ? $body : [];
		if ( 200 === $status ) {
			self::record_success( $body );

			return is_string( $body['image'] ?? null ) ? $body['image'] : self::picture_lost();
		}

		return self::map_picture_failure( $status, is_string( $body['code'] ?? null ) ? $body['code'] : '', $body );
	}

	/**
	 * Have the Worker make the background of a photo transparent. Free: no credits are used.
	 *
	 * The token is the caller's, because it can be the one kept for photos only. Every failure has
	 * the plugin's own words, never the Worker's.
	 *
	 * @since NEXT_VERSION
	 * @param string $token Site token.
	 * @param string $photo Bytes of a JPEG, PNG or WebP.
	 * @return string|WP_Error Bytes of the new picture, unchecked, or an error whose data holds a `status`.
	 *                         `token_refused` means the service no longer accepts the token.
	 */
	public static function remove_background( string $token, string $photo ): string|WP_Error {
		$response = wp_remote_post(
			TierConfig::get_proxy_url() . '/v1/images/background',
			[
				'headers'             => array_merge( self::request_headers( $token ), [ 'Content-Type' => 'application/octet-stream' ] ),
				'body'                => $photo,
				'timeout'             => self::PICTURE_TIMEOUT,
				// The token and the photo go to this address and nowhere it points on to.
				'redirection'         => 0,
				// One more than is accepted, so that a cut answer is told apart from a full one.
				'limit_response_size' => self::CUTOUT_MAX_BYTES + 1,
			]
		);

		$status = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
		if ( 200 === $status ) {
			$picture = wp_remote_retrieve_body( $response );
			if ( '' !== $picture && strlen( $picture ) <= self::CUTOUT_MAX_BYTES ) {
				return $picture;
			}
			return self::cutout_failed();
		}

		if ( 401 === $status ) {
			return new WP_Error( 'token_refused', __( 'Plume\'s service did not recognise this site. Please try again in a moment.', 'plume' ), [ 'status' => 503 ] );
		}

		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		$code = is_array( $body ) && is_string( $body['code'] ?? null ) ? $body['code'] : '';

		$messages = [
			'cutout_limit_site'  => __( 'This month\'s background removals are used. Try again from the 1st of next month.', 'plume' ),
			'cutout_limit_day'   => __( 'No more backgrounds can be removed today. Try again tomorrow.', 'plume' ),
			'cutout_limit_month' => __( 'No more backgrounds can be removed this month. Try again from the 1st of next month.', 'plume' ),
			'cutout_paused'      => __( 'Background removal is not working for this site just now. Try again tomorrow.', 'plume' ),
			'request_too_large'  => self::too_large_message(),
		];
		if ( isset( $messages[ $code ] ) ) {
			return new WP_Error( $code, $messages[ $code ], [ 'status' => 'request_too_large' === $code ? 413 : 403 ] );
		}

		// A Worker without the address answers 404.
		if ( 'cutouts_off' === $code || 404 === $status ) {
			return new WP_Error( 'cutouts_off', __( 'Background removal is not available right now.', 'plume' ), [ 'status' => 503 ] );
		}

		return self::cutout_failed();
	}

	/**
	 * The user-facing message when a photo is too large to send to the background-removal service.
	 *
	 * Shared by the proxy's server-side `request_too_large` response and the local size guard in
	 * BackgroundRemoval so the two cannot drift.
	 *
	 * @since NEXT_VERSION
	 * @return string
	 */
	public static function too_large_message(): string {
		return __( 'This photo is too large to send.', 'plume' );
	}

	/**
	 * The error for a photo that did not come back without its background.
	 *
	 * @return WP_Error
	 */
	private static function cutout_failed(): WP_Error {
		return new WP_Error( 'cutout_failed', __( 'The background could not be removed. Please try again later.', 'plume' ), [ 'status' => 502 ] );
	}

	/**
	 * The error for a picture that may have been charged but cannot be shown.
	 *
	 * The kept usage figures are dropped, so the next look at the credits is a fresh one.
	 *
	 * @since NEXT_VERSION
	 * @return WP_Error
	 */
	public static function picture_lost(): WP_Error {
		delete_transient( UsageBreakdown::TRANSIENT );

		return new WP_Error( 'picture_lost', __( 'The picture did not arrive. Check your credits before you try again.', 'plume' ), [ 'status' => 502 ] );
	}

	/**
	 * The error while the site has no working token, for a picture instead of a message.
	 *
	 * @return WP_Error
	 */
	private static function picture_reconnecting(): WP_Error {
		return new WP_Error( 'not_registered', __( 'Reconnecting this site to Plume AI. Please try again in a moment.', 'plume' ), [ 'status' => 503 ] );
	}

	/**
	 * The error for a picture request the Worker did not answer with a picture.
	 *
	 * @param int                  $status HTTP status code, 0 for no answer.
	 * @param string               $code   The Worker's code, '' for none.
	 * @param array<string, mixed> $body   Decoded JSON body.
	 * @return WP_Error
	 */
	private static function map_picture_failure( int $status, string $code, array $body ): WP_Error {
		if ( 429 === $status && 'rate_limit_exceeded' === $code ) {
			UsageTracker::record_site_used( $body['used'] ?? null, $body['credits_month'] ?? null );
			return new WP_Error( $code, __( 'Monthly usage limit reached.', 'plume' ), [ 'status' => 429 ] );
		}
		if ( 401 === $status ) {
			SiteRegistration::forget_token();
			return self::picture_reconnecting();
		}
		if ( 403 === $status && 'picture_daily_limit' === $code ) {
			return new WP_Error( $code, __( 'No more pictures today. Try again tomorrow.', 'plume' ), [ 'status' => 403 ] );
		}
		if ( 422 === $status && 'picture_refused' === $code ) {
			return new WP_Error( $code, __( 'Plume can\'t make this picture. Try describing it differently.', 'plume' ), [ 'status' => 422 ] );
		}

		// A Worker without the address answers 404.
		$code = 404 === $status ? 'pictures_off' : $code;
		if ( in_array( $status . ' ' . $code, [ '403 pictures_off', '404 pictures_off', '403 requests_busy', '503 provider_unavailable' ], true ) ) {
			return new WP_Error( $code, __( 'Pictures can\'t be made right now. Nothing was charged.', 'plume' ), [ 'status' => 503 ] );
		}

		// Anything else, no answer included: it may have been drawn and charged.
		return self::picture_lost();
	}

	/**
	 * Whether a value is a job id the Worker could have issued.
	 *
	 * @since 2.6.0
	 * @param mixed $value Candidate id.
	 * @return bool
	 */
	public static function is_job_id( mixed $value ): bool {
		return is_string( $value ) && 1 === preg_match( self::JOB_ID_PATTERN, $value );
	}

	/**
	 * A "not finished yet" answer.
	 *
	 * @param mixed $retry_after The Worker's figure, or null for the shortest wait.
	 * @return array{state: string, retry_after: int}
	 */
	private static function pending_job( mixed $retry_after = null ): array {
		return [
			'state'       => 'pending',
			'retry_after' => self::clamp_retry( $retry_after ),
		];
	}

	/**
	 * The error for a job the Worker does not know, with the plugin's own words.
	 *
	 * @return WP_Error
	 */
	private static function job_not_found(): WP_Error {
		return self::background_unavailable( 'background_job_not_found' );
	}

	/**
	 * A fault in the Worker's answer to a submit, with the plugin's own words.
	 *
	 * @param bool $uncertain Whether the job may exist all the same.
	 * @return WP_Error
	 */
	private static function job_service_error( bool $uncertain ): WP_Error {
		return new WP_Error(
			'service_error',
			__( 'Something went wrong on our side. Please try again in a moment.', 'plume' ),
			$uncertain ? [ 'uncertain' => true ] : null
		);
	}

	/**
	 * A wait the Worker asked for, kept between the limits Plume allows.
	 *
	 * @param mixed $value Seconds, as the Worker sent them.
	 * @return int
	 */
	private static function clamp_retry( mixed $value ): int {
		$shortest = WorkerConfig::known( 'pro_managed' )['background']['poll_seconds'];
		if ( ! is_numeric( $value ) ) {
			return $shortest;
		}
		return (int) max( (float) $shortest, min( (float) self::RETRY_MAX_SECONDS, (float) $value ) );
	}

	/**
	 * A job's credits, kept in the range a job can really cost.
	 *
	 * Clamped before the cast so a huge or negative figure cannot wrap around.
	 *
	 * @param mixed $value Credits, as the Worker sent them.
	 * @return int
	 */
	private static function clamp_credits( mixed $value ): int {
		if ( ! is_numeric( $value ) ) {
			return 0;
		}
		return (int) max( 0.0, min( (float) WorkerConfig::job_credit_ceiling(), (float) $value ) );
	}

	/**
	 * Record a finished stream and return its body.
	 *
	 * @param array<string, mixed> $body The `done` body.
	 * @return array<string, mixed>
	 */
	private static function finish_stream( array $body ): array {
		self::record_success( $body );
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
	 * @return array{token: string, body: string, timeout: int, path: string, background: bool}|WP_Error
	 */
	private static function build_request( array $messages, string $feature, array $options, string $provider, bool $stream ): array|WP_Error {
		$token = self::site_token_or_error();
		if ( $token instanceof WP_Error ) {
			return $token;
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
			'body'       => $body_json,
			// A client-side setting: deliberately not part of the payload sent to the Worker.
			'timeout'    => HttpTimeout::resolve( (int) ( $options['timeout'] ?? 0 ), PLUME_HTTP_TIMEOUT ),
			'path'       => $background ? '/v1/chat/background' : '/v1/chat',
			'background' => $background,
		];
	}

	/**
	 * The site token, or the error that says why there is none.
	 *
	 * @since 2.6.0
	 * @return string|WP_Error The token, or the not registered error.
	 */
	private static function site_token_or_error(): string|WP_Error {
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
			// connecting" not_registered message, so the two call sites can't drift.
			// This code (or 'not_registered') is one of REGISTRATION_RETRY_CODES in
			// src/admin/components/Chat/ChatApp.jsx; site_unreachable is deliberately
			// NOT in that set, so it surfaces immediately instead of being retried.
			return SiteRegistration::get_unavailable_error();
		}
		return (string) $token;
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
			// Re-registration is async; the current request cannot be retried transparently.
			// TODO #326: inline register() + retry once to avoid user-visible auth errors.
			SiteRegistration::forget_token();
			// This code is one of REGISTRATION_RETRY_CODES in src/admin/components/Chat/ChatApp.jsx,
			// which silently retries the request instead of surfacing this to the user immediately.
			return new WP_Error( 'auth_failed', __( 'Reconnecting this site to Plume AI. Please try sending your message again in a moment.', 'plume' ) );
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
			return new WP_Error( 'provider_unavailable', __( 'This AI model is temporarily unavailable. Please try again later or choose another model in Settings.', 'plume' ) );
		}

		// The model returned no text. The Worker charged nothing, and the wording stays neutral
		// because SEO shares this guard with post drafts.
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
			return new WP_Error( 'service_error', $body['error'] ?? sprintf( __( 'Plume AI returned HTTP %d', 'plume' ), $code ) );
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
	 * Keep the site's credit figure up to date from a successful reply.
	 *
	 * @param array<string, mixed> $body       The reply body (JSON, or a stream's `done`).
	 * @param bool                 $background Whether the call was made to the background lane.
	 * @return void
	 */
	private static function record_success( array $body, bool $background = false ): void {
		// A call went through, so whatever refused the region before no longer does. One read
		// on the usual path; a write only after a refusal.
		RegionRefusal::clear_if_flagged();

		// A background call spends from its own pool. Its figures must never become the
		// site-wide one, whatever the reply carries, or the credit meters would be wrong.
		// The run counts `credits_charged` itself.
		if ( $background ) {
			return;
		}

		// Every managed feature goes through here, so this one call keeps the site-wide
		// figure current for all of them (#1107). It is a running total, so recording it
		// on every agentic-loop iteration is correct.
		if ( isset( $body['credits_used'] ) ) {
			UsageTracker::record_site_used( $body['credits_used'], $body['credits_month'] ?? null );
		}
	}
}
