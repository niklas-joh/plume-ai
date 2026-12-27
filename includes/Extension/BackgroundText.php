<?php
/**
 * Text written outside a page view, for an add-on.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Extension;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Plume\Background\BackgroundRoute;
use Plume\Background\BackgroundScope;
use Plume\Content\PostDrafting;
use Plume\Content\ProviderFailure;
use Plume\Core\Access;
use Plume\Providers\ClaudeProvider;
use Plume\Providers\CompletionRequest;
use Plume\Providers\ProviderException;
use Plume\Providers\ProviderFactory;
use Plume\Providers\ProviderInterface;
use Plume\Settings\ProviderSettings;
use Plume\Proxy\ProxyClient;
use Plume\Tiers\TierManager;
use Plume\Tiers\WorkerConfig;
use Plume\Voice\SiteVoice;
use Plume\Voice\VoiceInjector;

/**
 * Writes text outside a page view, on the route the site uses: the managed service, an own key, Ollama or
 * Claude connected in WordPress (capability 'background.text').
 *
 * What the caller must check: these methods check that the user may edit posts and that a run id is given,
 * not who is asking. An add-on calls them only from a request that already passed its own permission check,
 * or from its own schedule, with a user id it chose, never one the request supplied. An add-on is trusted
 * code on the site. `$remaining` is a courtesy to the caller's run, because only Plume knows the price; the
 * real limits are the managed service's (per run, per month and one call at a time). A caller of collect()
 * must check that the job belongs to its run.
 *
 * A task is one of:
 *
 *  - `[ 'kind' => 'draft', 'title' => string, 'angle' => string ]`: one post, at the fixed price of a post.
 *  - `[ 'kind' => 'text', 'prompt' => string, 'voice_for' => string ]`: billed as chat. Plume builds the
 *    system text from the site's voice and fixes the model, temperature, timeout and length.
 *
 * Every answer carries `credits` and `managed` (whether those credits came from Plume's allowance), plus one of
 * `text` (with `unexpected_charge`), `job` and `retry_after`, `pending` and `retry_after`, or `error` (a code).
 * `settled` marks the service's final answer for a job, `uncertain` a submit that may have been accepted
 * without an answer, and `use_sync` a submit where nothing was sent and write() may be used.
 *
 * @since 2.6.0
 */
final class BackgroundText {

	/**
	 * Refusals that mean nothing was accepted and nothing was spent, so the skill may use the synchronous method.
	 *
	 * Never a timeout: the Worker may have taken that job, and a second call could pay twice.
	 *
	 * @since 2.6.0
	 * @var string[]
	 */
	private const USE_SYNC_CODES = [ 'background_batch_unavailable', 'background_unbilled_limit' ];

	/**
	 * Longest title and angle sent, in characters, so a caller cannot make one request dear.
	 *
	 * @since 2.5.0
	 */
	private const MAX_TITLE_CHARS = 200;

	/**
	 * Longest angle sent, in characters.
	 *
	 * @since 2.5.0
	 */
	private const MAX_ANGLE_CHARS = 500;

	/**
	 * Longest voice context kept, in characters.
	 *
	 * @since 2.6.0
	 */
	private const MAX_VOICE_CHARS = 800;

	/**
	 * Longest description of what the voice is for, in characters.
	 *
	 * @since 2.6.0
	 */
	private const MAX_VOICE_FOR_CHARS = 200;

	/**
	 * Longest prompt sent, in bytes.
	 *
	 * @since 2.6.0
	 */
	private const MAX_PROMPT_BYTES = 16384;

	/**
	 * Sampling temperature of a text task.
	 *
	 * @since 2.6.0
	 */
	private const TEXT_TEMPERATURE = 0.7;

	/**
	 * Output-token ceiling of a text task.
	 *
	 * @since 2.6.0
	 */
	private const TEXT_MAX_TOKENS = 700;

	/**
	 * Seconds to wait for the provider on a text task.
	 *
	 * @since 2.6.0
	 */
	private const TEXT_TIMEOUT = 45;

	/**
	 * Decides where text goes. Built when first needed; a test replaces it.
	 *
	 * @var BackgroundRoute|null
	 */
	private static ?BackgroundRoute $route = null;

	/**
	 * Write text now.
	 *
	 * On the managed service the call is refused, and nothing is sent, when `$remaining` is under the price.
	 *
	 * @since 2.6.0
	 * @param array<string,mixed> $task      A draft or text task, see the class.
	 * @param int                 $user_id   The person the text is for. Must be able to edit posts.
	 * @param int                 $run_id    The add-on's run, above 0.
	 * @param int                 $remaining Credits left in the run.
	 * @return array{text?: string, unexpected_charge?: bool, error?: string, credits: int, managed: bool}
	 */
	public static function write( array $task, int $user_id, int $run_id, int $remaining ): array {
		return self::in_scope(
			$user_id,
			$run_id,
			static function () use ( $task, $user_id, $remaining ): array {
				$kind = self::kind( $task );
				if ( '' === $kind ) {
					return self::failed( 'background_unavailable', 0, false );
				}
				$route = self::route()->resolve();
				if ( null === $route['provider'] ) {
					return self::failed( $route['skip'], 0, false );
				}
				if ( $route['managed'] && $remaining < ( 'draft' === $kind ? self::price( 'generator' ) : 1 ) ) {
					return self::failed( 'background_run_limit', 0, true );
				}

				try {
					$response = $route['provider']->complete( self::request( $task, $user_id, $route['provider'] ) );
				} catch ( ProviderException $e ) {
					return self::failed( ProviderFailure::describe( $e )[1], 0, $route['managed'] );
				}

				$text = trim( $response->content );
				if ( '' === $text ) {
					return self::failed( 'empty_answer', $response->credits_charged, $route['managed'] );
				}

				return [
					'text'              => $text,
					// A charge on a route that should cost Plume nothing is not taken from Plume's allowance. The
					// text is paid for and returned, and the caller decides to stop.
					'unexpected_charge' => $response->credits_charged > 0 && ! $route['managed'],
					'credits'           => $response->credits_charged,
					'managed'           => $route['managed'],
				];
			}
		);
	}

	/**
	 * Send a task as a batch job at half the price, and get back only its id.
	 *
	 * Used only on the managed Claude route while the service says batch is on. Otherwise nothing is sent and
	 * `use_sync` is true, so the caller calls write() instead. Never retried: after a timeout the job may
	 * exist, and the answer says `uncertain`, so the caller must not send the same work by any route.
	 *
	 * @since 2.6.0
	 * @param array<string,mixed> $task      A draft or text task, see the class.
	 * @param int                 $user_id   The person the text is for. Must be able to edit posts.
	 * @param int                 $run_id    The add-on's run, above 0.
	 * @param int                 $remaining Credits left in the run. Refused, with no request, when too few are left.
	 * @return array{job?: string, retry_after?: int, use_sync?: bool, uncertain?: bool, error?: string, credits: int, managed: bool}
	 */
	public static function submit( array $task, int $user_id, int $run_id, int $remaining ): array {
		return self::in_scope(
			$user_id,
			$run_id,
			static function () use ( $task, $user_id, $remaining ): array {
				$kind = self::kind( $task );
				if ( '' === $kind ) {
					return self::failed( 'background_unavailable', 0, false );
				}
				$route    = self::route()->resolve();
				$provider = $route['provider'];
				if ( ! $provider instanceof ClaudeProvider || ! self::route()->batch_available( $route ) ) {
					return self::use_sync();
				}
				if ( $remaining < ( 'draft' === $kind ? self::price( 'generator_batch' ) : 1 ) ) {
					return self::failed( 'background_run_limit', 0, true );
				}

				return self::submitted( $provider, self::request( $task, $user_id, $provider ) );
			}
		);
	}

	/**
	 * Collect the text of a job from submit().
	 *
	 * Does not look at the route again: a job is reserved at the service once submitted, so it is collected
	 * whatever the site's route is now. Credits the service charged are reported with every answer that
	 * settles the job. The caller must check the job belongs to its run.
	 *
	 * @since 2.6.0
	 * @param string $job     The job id submit() returned.
	 * @param int    $user_id The person the text is for. Must be able to edit posts.
	 * @param int    $run_id  The add-on's run, above 0.
	 * @return array{pending?: bool, retry_after?: int, text?: string, settled?: bool, error?: string, credits: int, managed: bool}
	 */
	public static function collect( string $job, int $user_id, int $run_id ): array {
		return self::in_scope(
			$user_id,
			$run_id,
			static function () use ( $job ): array {
				if ( ! self::is_job( $job ) ) {
					return self::failed( 'background_job_not_found', 0, false );
				}
				$polled = self::poll( $job );
				if ( isset( $polled['result'] ) ) {
					return $polled['result'];
				}
				$answer = $polled['answer'];
				if ( 'pending' === $answer['state'] ) {
					return self::waiting( $answer );
				}
				if ( 'succeeded' !== $answer['state'] ) {
					return self::ended( $answer );
				}

				$text = trim( $answer['response']->content );
				if ( '' === $text ) {
					return self::settled( self::failed( 'empty_answer', $answer['credits'], true ) );
				}

				return self::settled(
					[
						'text'    => $text,
						'credits' => $answer['credits'],
						'managed' => true,
					]
				);
			}
		);
	}

	/**
	 * Whether text written here would use the allowance that comes with Plume, rather than the site's own AI
	 * account. A display read that sends nothing.
	 *
	 * Capability: 'background.allowance'.
	 *
	 * @since NEXT_VERSION
	 * @return bool
	 */
	public static function uses_allowance(): bool {
		return 'managed' === ( new ProviderFactory( new ProviderSettings() ) )->default_text_route( TierManager::get_user_tier() );
	}

	/**
	 * Whether a value has the form of a job id.
	 *
	 * @since 2.6.0
	 * @param mixed $id Value to check.
	 * @return bool
	 */
	public static function is_job( mixed $id ): bool {
		return ProxyClient::is_job_id( $id );
	}

	/**
	 * Run a call inside the background scope of its run, after the checks every call makes.
	 *
	 * Every managed request made inside the scope goes to the service's background lane, so unattended work
	 * can never spend the credits a person spends by hand.
	 *
	 * @since 2.6.0
	 * @param int      $user_id The person the text is for.
	 * @param int      $run_id  The run.
	 * @param \Closure $call    Does the work and returns the answer.
	 * @return array<string,mixed>
	 */
	private static function in_scope( int $user_id, int $run_id, \Closure $call ): array {
		if ( $run_id <= 0 || ! Access::allows( $user_id ) || ! \user_can( $user_id, 'edit_posts' ) ) {
			return self::failed( 'background_unavailable', 0, false );
		}
		BackgroundScope::enter( $run_id );
		try {
			return $call();
		} finally {
			BackgroundScope::leave();
		}
	}

	/**
	 * The kind of a task, or '' when it is not one this class writes.
	 *
	 * @since 2.6.0
	 * @param array<string,mixed> $task Task.
	 * @return string draft, text or ''.
	 */
	private static function kind( array $task ): string {
		$kind = $task['kind'] ?? '';
		if ( 'draft' === $kind ) {
			return 'draft';
		}

		return 'text' === $kind && '' !== trim( (string) ( $task['prompt'] ?? '' ) ) ? 'text' : '';
	}

	/**
	 * The request for a task. write() and submit() send the same one.
	 *
	 * Only the fields named for each kind are read: no system text, model, tool or token setting is accepted.
	 *
	 * @since 2.6.0
	 * @param array<string,mixed> $task     A task kind() has accepted.
	 * @param int                 $user_id  The person.
	 * @param ProviderInterface   $provider The provider the request is for.
	 * @return CompletionRequest
	 */
	private static function request( array $task, int $user_id, ProviderInterface $provider ): CompletionRequest {
		if ( 'draft' === $task['kind'] ) {
			return self::draft_request( $user_id, (string) ( $task['title'] ?? '' ), (string) ( $task['angle'] ?? '' ), $provider );
		}

		$prompt = (string) $task['prompt'];
		$prompt = function_exists( 'mb_strcut' ) ? mb_strcut( $prompt, 0, self::MAX_PROMPT_BYTES, 'UTF-8' ) : substr( $prompt, 0, self::MAX_PROMPT_BYTES );
		$for    = self::clip( (string) ( $task['voice_for'] ?? '' ), self::MAX_VOICE_FOR_CHARS );
		$voice  = ( new VoiceInjector() )->build_system_prompt( $for, $user_id );

		return new CompletionRequest(
			messages:    [
				[
					'role'    => 'user',
					'content' => $prompt,
				],
			],
			system:      self::clip( $voice, self::MAX_VOICE_CHARS, false ),
			model:       $provider->get_default_model(),
			temperature: self::TEXT_TEMPERATURE,
			max_tokens:  self::TEXT_MAX_TOKENS,
			timeout:     self::TEXT_TIMEOUT,
			// Token weighted on the managed service, like chat. A flat fee would need a Worker change.
			metadata:    [ 'feature' => 'chat' ]
		);
	}

	/**
	 * What the managed service charges this site's plan for a fixed price call.
	 *
	 * @since 2.6.0
	 * @param string $name Price name, as `/v1/config` sends it.
	 * @return int Credits.
	 */
	private static function price( string $name ): int {
		return WorkerConfig::get( TierManager::get_user_tier() )['prices'][ $name ];
	}

	/**
	 * Cut a string to a length in characters, without splitting a multibyte character.
	 *
	 * @since 2.6.0
	 * @param string $text        Text to cut.
	 * @param int    $limit       Most characters to keep.
	 * @param bool   $single_line Whether to put the text on one line first. Off for the voice text.
	 * @return string
	 */
	private static function clip( string $text, int $limit, bool $single_line = true ): string {
		$text = $single_line ? (string) preg_replace( '/\s+/u', ' ', $text ) : $text;
		$text = trim( $text );
		return function_exists( 'mb_substr' ) ? mb_substr( $text, 0, $limit ) : substr( $text, 0, $limit );
	}

	/**
	 * The request that asks for a post. The synchronous and the batch route send the same one.
	 *
	 * @since 2.6.0
	 * @param int               $user_id  The person the run acts as.
	 * @param string            $title    Post title.
	 * @param string            $angle    What the post should cover, or ''.
	 * @param ProviderInterface $provider The provider the request is for.
	 * @return CompletionRequest
	 */
	private static function draft_request( int $user_id, string $title, string $angle, ProviderInterface $provider ): CompletionRequest {
		$title = self::clip( $title, self::MAX_TITLE_CHARS );
		$angle = self::clip( $angle, self::MAX_ANGLE_CHARS );
		$voice = SiteVoice::get();
		$tone  = '' !== ( $voice['tone'] ?? '' ) ? $voice['tone'] : 'professional';

		return PostDrafting::request( PostDrafting::build_prompt( $title, $angle, $tone, 'medium' ), $user_id, $provider, $title, '' );
	}

	/**
	 * Send a request as a job and word the outcome.
	 *
	 * @since 2.6.0
	 * @param ClaudeProvider    $provider The managed Claude provider.
	 * @param CompletionRequest $request  What to send.
	 * @return array{job?: string, retry_after?: int, use_sync?: bool, uncertain?: bool, error?: string, credits: int, managed: bool}
	 */
	private static function submitted( ClaudeProvider $provider, CompletionRequest $request ): array {
		try {
			$job = $provider->submit_job( $request );
		} catch ( ProviderException $e ) {
			$code   = ProviderFailure::describe( $e )[1];
			$result = self::failed( $code, 0, true );
			if ( in_array( $code, self::USE_SYNC_CODES, true ) ) {
				$result['use_sync'] = true;
			}
			// The job may exist at the Worker, so the run must not send this work again by any route.
			if ( ! empty( $e->get_raw_response()['uncertain'] ) ) {
				$result['uncertain'] = true;
			}
			return $result;
		}

		return [
			'job'         => $job['job_id'],
			'retry_after' => $job['retry_after'],
			'credits'     => 0,
			'managed'     => true,
		];
	}

	/**
	 * Ask the Worker about a job, always through the managed Claude route and never through the default provider.
	 *
	 * @since 2.6.0
	 * @param string $job The job id.
	 * @return array{answer?: array{state: string, retry_after?: int, response?: \Plume\Providers\CompletionResponse, code?: string, credits: int}, result?: array<string,mixed>} The Worker's answer, or the finished result when the job cannot be asked about.
	 */
	private static function poll( string $job ): array {
		$provider = self::route()->managed_claude();
		if ( null === $provider ) {
			// No managed Claude route any more: nothing is sent and the job is lost to this site.
			return [ 'result' => self::settled( self::failed( 'background_job_not_found', 0, true ) ) ];
		}

		try {
			return [ 'answer' => $provider->collect_job( $job ) ];
		} catch ( ProviderException $e ) {
			$code   = ProviderFailure::describe( $e )[1];
			$result = self::failed( $code, 0, true );
			// A lost job is an answer. Any other trouble leaves the job outstanding.
			return [ 'result' => 'background_job_not_found' === $code ? self::settled( $result ) : $result ];
		}
	}

	/**
	 * A job that is still being worked on.
	 *
	 * @since 2.6.0
	 * @param array<string,mixed> $answer What collect_job() returned.
	 * @return array{pending: bool, retry_after: int, credits: int, managed: bool}
	 */
	private static function waiting( array $answer ): array {
		return [
			'pending'     => true,
			'retry_after' => (int) ( $answer['retry_after'] ?? WorkerConfig::known( 'pro_managed' )['background']['poll_seconds'] ),
			'credits'     => 0,
			'managed'     => true,
		];
	}

	/**
	 * A job the Worker ended without a reply: refused, failed or expired. Any credits it charged still count.
	 *
	 * @since 2.6.0
	 * @param array<string,mixed> $answer What collect_job() returned.
	 * @return array<string,mixed>
	 */
	private static function ended( array $answer ): array {
		$credits = (int) ( $answer['credits'] ?? 0 );
		$code    = match ( true ) {
			'refused' === $answer['state']                                                => 'background_job_refused',
			'expired' === $answer['state']                                                => 'background_job_expired',
			'failed' === $answer['state'] && 'empty_answer' === ( $answer['code'] ?? '' ) => 'empty_answer',
			default                                                                       => 'background_job_failed',
		};

		return self::settled( self::failed( $code, $credits, true ) );
	}

	/**
	 * Mark a result as the Worker's final answer for a job, so the run stops holding the job id.
	 *
	 * @since 2.6.0
	 * @param array<string,mixed> $result A result.
	 * @return array<string,mixed>
	 */
	private static function settled( array $result ): array {
		$result['settled'] = true;

		return $result;
	}

	/**
	 * Nothing was submitted and nothing was spent: the caller may use write().
	 *
	 * @since 2.6.0
	 * @return array{error: string, use_sync: bool, credits: int, managed: bool}
	 */
	private static function use_sync(): array {
		return self::failed( 'background_batch_unavailable', 0, false ) + [ 'use_sync' => true ];
	}

	/**
	 * A failure, as a code. The caller words it for the person.
	 *
	 * @since 2.6.0
	 * @param string $code    Error code.
	 * @param int    $credits Credits charged before it failed.
	 * @param bool   $managed Whether those credits came from Plume's allowance.
	 * @return array{error: string, credits: int, managed: bool}
	 */
	private static function failed( string $code, int $credits, bool $managed ): array {
		return [
			'error'   => $code,
			'credits' => $credits,
			'managed' => $managed,
		];
	}

	/**
	 * The route, built when first used.
	 *
	 * @since 2.6.0
	 * @return BackgroundRoute
	 */
	private static function route(): BackgroundRoute {
		return self::$route ??= new BackgroundRoute();
	}
}
