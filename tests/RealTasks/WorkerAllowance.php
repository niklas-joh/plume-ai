<?php
/**
 * Reads, sets aside and restores the CI test site's monthly credits on the dev Worker.
 *
 * The CI test site's monthly credits are shared with the Real Integration proxy tests,
 * which set them back to zero with set_aside() and do not restore. One pass of the real
 * tasks uses a good part of them. On the dev Worker, and only there, the signed dev route
 * `/dev/set-usage` (the same route the developer tools' "Reset to zero" uses) sets the
 * site's running total. So a real task run reads the total, sets it to 0 for the pass and
 * sets it back afterwards: the shared allowance ends where it started, and the pass's real
 * spend is reported in credits.
 *
 * Safety:
 * - Only the dev Worker host is ever touched this way, and only when an unsigned call to
 *   the dev route answers exactly 401 (production answers 404). Anything else means "not
 *   the dev Worker": nothing is rotated or set, and the budget guard is the only guard.
 * - The dev signing secret comes from `/rotate-secret` at run time. It is masked in the
 *   Actions log before use, as is every signature, and no response body is ever printed.
 * - Restoring is best effort: a cancelled or killed job may skip it. The start line of the
 *   next run prints the allowance, so a missed restore shows.
 *
 * @package Plume\Tests\RealTasks
 */

declare( strict_types=1 );

namespace Plume\Tests\RealTasks;

/**
 * @since NEXT_VERSION
 */
final class WorkerAllowance {

	/**
	 * The only Worker host whose counter a run may set.
	 *
	 * @since NEXT_VERSION
	 */
	public const DEV_HOST = 'plume-proxy-dev.plumewp.workers.dev';

	/**
	 * How long signed calls are retried after a rotation, in seconds (the site record is in KV, which takes time to agree).
	 *
	 * @since NEXT_VERSION
	 */
	private const SIGNED_RETRY_SECONDS = 75;

	/**
	 * The running total before the run, as the Worker stores it.
	 *
	 * @since NEXT_VERSION
	 */
	public ?float $used_before = null;

	/**
	 * The Worker's config answer, once read.
	 *
	 * @var array<string,mixed>|null
	 */
	private ?array $config = null;

	/**
	 * Whether the counter was set aside and still has to be restored.
	 *
	 * @since NEXT_VERSION
	 */
	public bool $set_aside = false;

	/**
	 * The dev signing secret for the test site, '' until rotated.
	 *
	 * @var string
	 */
	private string $secret = '';

	/**
	 * Wire up the Worker URL and the test site's token.
	 *
	 * @since NEXT_VERSION
	 * @param string $base_url Worker base URL, without a trailing slash.
	 * @param string $token    The test site's token.
	 */
	public function __construct(
		private readonly string $base_url,
		private readonly string $token
	) {}

	/**
	 * Whether the URL is the dev Worker with its dev routes switched on.
	 *
	 * @since NEXT_VERSION
	 * @return bool
	 */
	public function is_dev_worker(): bool {
		if ( self::DEV_HOST !== strtolower( (string) wp_parse_url( $this->base_url, PHP_URL_HOST ) ) ) {
			return false;
		}
		$response = wp_remote_post(
			$this->base_url . '/dev/set-usage',
			[
				'headers' => [
					'Authorization' => 'Bearer ' . $this->token,
					'Content-Type'  => 'application/json',
				],
				'body'    => '{}',
				'timeout' => 20,
			]
		);
		return ! is_wp_error( $response ) && 401 === (int) wp_remote_retrieve_response_code( $response );
	}

	/**
	 * The site's running total this month, or null when it cannot be read.
	 *
	 * @since NEXT_VERSION
	 * @return float|null
	 */
	public function used(): ?float {
		$response = wp_remote_get(
			$this->base_url . '/v1/usage-breakdown',
			[
				'headers' => [ 'Authorization' => 'Bearer ' . $this->token ],
				'timeout' => 20,
			]
		);
		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return null;
		}
		$body = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		$used = $body['months'][0]['used'] ?? null;
		return is_numeric( $used ) ? (float) $used : null;
	}

	/**
	 * The site's monthly credit limit, or null when it cannot be read.
	 *
	 * @since NEXT_VERSION
	 * @return int|null
	 */
	public function limit(): ?int {
		$limit = $this->config()['credit_limit'] ?? null;
		return is_numeric( $limit ) ? (int) $limit : null;
	}

	/**
	 * The plan the Worker holds for the token (free or pro_managed), or null when it cannot be read.
	 *
	 * The plugin only accepts the Worker's catalogue (models, streaming) when its own plan matches
	 * this one, so the run puts the site on the same plan.
	 *
	 * @since NEXT_VERSION
	 * @return string|null
	 */
	public function tier(): ?string {
		$tier = $this->config()['tier'] ?? null;
		return is_string( $tier ) && in_array( $tier, [ 'free', 'pro_managed' ], true ) ? $tier : null;
	}

	/**
	 * The Worker's `/v1/config` answer for the token, read once.
	 *
	 * @since NEXT_VERSION
	 * @return array<string,mixed>
	 */
	private function config(): array {
		if ( null !== $this->config ) {
			return $this->config;
		}
		$response     = wp_remote_get(
			$this->base_url . '/v1/config',
			[
				'headers' => [ 'Authorization' => 'Bearer ' . $this->token ],
				'timeout' => 20,
			]
		);
		$body         = ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) )
			? null
			: json_decode( (string) wp_remote_retrieve_body( $response ), true );
		$this->config = is_array( $body ) ? $body : [];
		return $this->config;
	}

	/**
	 * Set the counter to 0 for the run, remembering where it was. Dev Worker only.
	 *
	 * @since NEXT_VERSION
	 * @return string '' on success, or a short reason (status codes only) why it was not set aside.
	 */
	public function set_aside(): string {
		if ( ! $this->is_dev_worker() ) {
			return 'not the dev Worker';
		}
		$this->used_before = $this->used();
		if ( null === $this->used_before ) {
			return 'running total unreadable';
		}
		$rotated = $this->rotate();
		if ( '' !== $rotated ) {
			return $rotated;
		}
		$status = $this->signed_set( 0.0 );
		if ( 200 !== $status ) {
			return 'set-usage answered ' . $status;
		}
		$this->set_aside = true;
		return '';
	}

	/**
	 * Put the counter back where it was before the run.
	 *
	 * @since NEXT_VERSION
	 * @return string '' on success or when nothing was set aside, else a short reason.
	 */
	public function restore(): string {
		if ( ! $this->set_aside || null === $this->used_before ) {
			return '';
		}
		$status = $this->signed_set( $this->used_before );
		if ( 401 === $status && '' === $this->rotate() ) {
			// Another run rotated the secret meanwhile: rotate once more and try again.
			$status = $this->signed_set( $this->used_before );
		}
		if ( 200 !== $status ) {
			return 'set-usage answered ' . $status;
		}
		$this->set_aside = false;
		return '';
	}

	/**
	 * Ask the Worker for a fresh dev signing secret for the test site.
	 *
	 * @return string '' on success, else a short reason.
	 */
	private function rotate(): string {
		$response = wp_remote_post(
			$this->base_url . '/rotate-secret',
			[
				'headers' => [ 'Authorization' => 'Bearer ' . $this->token ],
				'timeout' => 20,
			]
		);
		if ( is_wp_error( $response ) ) {
			return 'rotate failed to connect';
		}
		$status = (int) wp_remote_retrieve_response_code( $response );
		$body   = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		$secret = is_array( $body ) ? (string) ( $body['tier_sync_secret'] ?? '' ) : '';
		if ( 200 !== $status || '' === $secret ) {
			return 'rotate answered ' . $status;
		}
		self::mask( $secret );
		$this->secret = $secret;
		return '';
	}

	/**
	 * Signed `POST /dev/set-usage`, retried while KV catches up with a fresh secret.
	 *
	 * @param float $usage Running total to set.
	 * @return int The last HTTP status, 0 when the Worker could not be reached.
	 */
	private function signed_set( float $usage ): int {
		$body     = (string) wp_json_encode( [ 'usage' => $usage ] );
		$deadline = microtime( true ) + self::SIGNED_RETRY_SECONDS;
		do {
			// A fresh timestamp every attempt: the Worker accepts one minute either side.
			$timestamp = (string) time();
			$signature = hash_hmac( 'sha256', $timestamp . '.' . $body, $this->secret );
			self::mask( $signature );
			$response = wp_remote_post(
				$this->base_url . '/dev/set-usage',
				[
					'headers' => [
						'Authorization'   => 'Bearer ' . $this->token,
						'Content-Type'    => 'application/json',
						'X-Dev-Timestamp' => $timestamp,
						'X-Dev-Signature' => $signature,
					],
					'body'    => $body,
					'timeout' => 20,
				]
			);
			$status = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
			if ( 200 === $status ) {
				return $status;
			}
			sleep( 5 );
		} while ( microtime( true ) < $deadline );

		return $status;
	}

	/**
	 * Tell GitHub Actions to hide a value in the job log from here on.
	 *
	 * The value is generated at run time, so GitHub's own secret masking does not know it.
	 * The command goes to standard output, where the runner reads workflow commands.
	 *
	 * @param string $value Value to hide.
	 * @return void
	 */
	private static function mask( string $value ): void {
		if ( '' !== $value && false !== getenv( 'GITHUB_ACTIONS' ) ) {
			// The newline puts the command at the start of a line, the only place the runner reads it.
			fwrite( STDOUT, "\n::add-mask::" . str_replace( [ "\n", "\r" ], '', $value ) . "\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- CLI test output.
		}
	}
}
