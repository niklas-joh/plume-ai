<?php
/**
 * What the managed Worker says this site's plan gets: limits, prices, models and switches.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Tiers;

use Plume\Providers\ProviderFactory;
use Plume\Proxy\SiteRegistration;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The one reader of the Worker's `GET /v1/config`.
 *
 * The Worker is the only place a credit limit, credit price, model list or poll time is written. The
 * plugin asks for them, remembers the last good answer per plan in one option, and ships with
 * worker-config.json (written by the Worker's own tests) for when it has never had an answer.
 *
 * Every answer has this shape, never partial. `credit_limit` is null only for `pro_byok`:
 *
 *     array{
 *         credit_limit: int|null,
 *         prices: array{generator: int, generator_batch: int, seo: int, images: int},
 *         limits: array<string, array{user_bytes: int, system_bytes: int, max_tokens: int}>,
 *         enabled_providers: string[],
 *         models: array<string, string[]>,
 *         background: array{monthly_credits: int, run_credits: int, poll_seconds: int},
 *         switches: array{streaming: bool, background: bool, batch: bool},
 *     }
 *
 * Facts (everything but `switches`) fall back one by one: the fresh answer, the last good one, then the
 * built-in file. A switch is on only while a fresh, successful answer for the plan says the boolean
 * `true`, so it is never taken from the built-in file.
 *
 * @since 2.0.0
 * @since NEXT_VERSION Remembers the answer and validates it. Replaces fetch() with get() and known().
 */
final class WorkerConfig {

	/**
	 * HTTP timeout, in seconds, for the live config fetch.
	 *
	 * Deliberately short: this runs on a cache miss while rendering admin pages or
	 * resolving a usage summary, so a slow or unreachable Worker must not stall the
	 * request.
	 *
	 * @since 2.0.0
	 */
	public const TIMEOUT = 3;

	/**
	 * Regex matching the Worker's `YYYY-MM` month key, delimiters included.
	 *
	 * The Worker keys monthly usage as `YYYY-MM` (UTC calendar month). Both
	 * UsageTracker::record_site_used() and UsageBreakdown::normalise() validate that
	 * shape on untrusted Worker responses; sharing one pattern keeps the accepted
	 * shape from drifting between them.
	 *
	 * @since 2.3.0
	 */
	public const MONTH_KEY_PATTERN = '/^\d{4}-(0[1-9]|1[0-2])$/';

	/**
	 * Option holding the last answer per plan: `facts`, `switches` and `expires`. Not autoloaded.
	 *
	 * An option and not a transient, because the last good answer has to outlive its own expiry.
	 *
	 * @since NEXT_VERSION
	 */
	public const OPTION = 'plume_worker_config';

	/**
	 * Seconds a good answer is used before asking again. Short, so a change at the Worker shows up soon.
	 */
	private const LIVE_TTL = HOUR_IN_SECONDS;

	/**
	 * Seconds before asking again after a failure: one timeout per plan per five minutes, and quick recovery.
	 */
	private const FAILURE_TTL = 5 * MINUTE_IN_SECONDS;

	/**
	 * Largest figure accepted. Anything above can only be corrupt.
	 */
	private const MAX_FIGURE = 10_000_000;

	/**
	 * Longest poll time accepted, in seconds.
	 */
	private const MAX_POLL_SECONDS = 3600;

	/**
	 * Most model ids kept per provider.
	 */
	private const MAX_MODELS_PER_PROVIDER = 20;

	/**
	 * Every switch off.
	 */
	private const OFF = [
		'streaming'  => false,
		'background' => false,
		'batch'      => false,
	];

	/**
	 * This request's answers, keyed by plan.
	 *
	 * @var array<string, array{facts: array<string, mixed>, switches: array<string, bool>, expires: int}>
	 */
	private static array $memo = [];

	/**
	 * The decoded worker-config.json.
	 *
	 * @var array<string, array<string, mixed>>|null
	 */
	private static ?array $built_in = null;

	/**
	 * The config for a plan, asking the Worker when the remembered answer has expired.
	 *
	 * A site with no token is never asked and nothing is written for it, so it gets the live answer
	 * as soon as it registers.
	 *
	 * @since NEXT_VERSION
	 * @param string $tier Tier slug. Anything but `pro_managed` and `pro_byok` is read as `free`.
	 * @return array<string, mixed> See the class description.
	 */
	public static function get( string $tier ): array {
		$tier = self::plan( $tier );
		if ( 'pro_byok' === $tier || '' === SiteRegistration::get_site_token() ) {
			return self::known( $tier );
		}

		// Checked against the clock, because a queue run can outlive an answer.
		if ( ( self::$memo[ $tier ]['expires'] ?? 0 ) <= time() ) {
			self::$memo[ $tier ] = self::refresh( $tier );
		}

		return self::$memo[ $tier ]['facts'] + [ 'switches' => self::$memo[ $tier ]['switches'] ];
	}

	/**
	 * What is already known about a plan, without ever making a request. Every switch is off.
	 *
	 * @since NEXT_VERSION
	 * @param string $tier Tier slug.
	 * @return array<string, mixed> See the class description.
	 */
	public static function known( string $tier ): array {
		$tier = self::plan( $tier );
		if ( 'pro_byok' === $tier ) {
			// The Worker refuses these sites, so nothing is limited, filtered or switched on.
			$facts = [
				'credit_limit'      => null,
				'enabled_providers' => ProviderFactory::PROXY_CAPABLE,
				'models'            => [],
			] + self::built_in( 'free' );
		} else {
			$facts = self::remembered( $tier )['facts'];
		}

		return $facts + [ 'switches' => self::OFF ];
	}

	/**
	 * Most credits one collected background job can have charged: Pro's monthly background pool.
	 *
	 * Never 0, or a real charge would be recorded as nothing.
	 *
	 * @since NEXT_VERSION
	 * @return int
	 */
	public static function job_credit_ceiling(): int {
		$pool = self::known( 'pro_managed' )['background']['monthly_credits'];

		return $pool > 0 ? $pool : self::built_in( 'pro_managed' )['background']['monthly_credits'];
	}

	/**
	 * Ask the Worker now, for whichever plan it holds for this site.
	 *
	 * Not memoised: tier sync reads this to find out whether the plan differs from the local one,
	 * which can change within one request.
	 *
	 * @since 2.4.0
	 * @since NEXT_VERSION No longer memoised.
	 * @return array<string, mixed>|null Decoded response body, or null when the site is
	 *                                   unregistered, the request fails or the body is not
	 *                                   a JSON array.
	 */
	public static function fetch_current(): ?array {
		$token = SiteRegistration::get_site_token();
		if ( '' === $token ) {
			return null;
		}

		$response = wp_remote_get(
			TierConfig::get_proxy_url() . '/v1/config',
			[
				'headers' => [ 'Authorization' => 'Bearer ' . $token ],
				'timeout' => self::TIMEOUT,
			]
		);

		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return null;
		}

		$body = json_decode( wp_remote_retrieve_body( $response ), true );

		return is_array( $body ) ? $body : null;
	}

	/**
	 * Drop everything remembered, for example when the site's plan changes.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function forget(): void {
		delete_option( self::OPTION );
		self::reset_memo();
	}

	/**
	 * Clear the per-request memo.
	 *
	 * Tests share one PHP process, so they use this to start each case with a cold memo.
	 *
	 * @internal
	 * @since 2.1.0
	 */
	public static function reset_memo(): void {
		self::$memo = [];
	}

	/**
	 * The plan a tier slug is read as.
	 *
	 * @param string $tier Tier slug.
	 * @return string `free`, `pro_managed` or `pro_byok`.
	 */
	private static function plan( string $tier ): string {
		return in_array( $tier, [ 'pro_managed', 'pro_byok' ], true ) ? $tier : 'free';
	}

	/**
	 * The remembered answer while fresh, else a new one, which is then remembered.
	 *
	 * @param string $tier A metered plan.
	 * @return array{facts: array<string, mixed>, switches: array<string, bool>, expires: int}
	 */
	private static function refresh( string $tier ): array {
		$entry = self::remembered( $tier );

		if ( 0 === $entry['expires'] ) {
			$body = self::fetch_current();
			// An answer for another plan is discarded: a local downgrade can disagree with the Worker.
			$live  = null !== $body && ( $body['tier'] ?? null ) === $tier;
			$entry = [
				'facts'    => $live ? self::facts( $body, $entry['facts'] ) : $entry['facts'],
				'switches' => $live
					? self::switches( $body['streaming'] ?? null, $body['background']['lane'] ?? null, $body['background']['batch'] ?? null )
					: self::OFF,
				'expires'  => time() + ( $live ? self::LIVE_TTL : self::FAILURE_TTL ),
			];

			$stored          = get_option( self::OPTION, [] );
			$stored          = is_array( $stored ) ? $stored : [];
			$stored[ $tier ] = $entry;
			update_option( self::OPTION, $stored, false );
		}

		return $entry;
	}

	/**
	 * The stored answer for a plan, checked as strictly as a live one.
	 *
	 * @param string $tier A metered plan.
	 * @return array{facts: array<string, mixed>, switches: array<string, bool>, expires: int} With `expires`
	 *         0 and every switch off when there is no fresh entry.
	 */
	private static function remembered( string $tier ): array {
		$stored  = get_option( self::OPTION, [] );
		$entry   = is_array( $stored ) && is_array( $stored[ $tier ] ?? null ) ? $stored[ $tier ] : [];
		$facts   = self::facts( is_array( $entry['facts'] ?? null ) ? $entry['facts'] : [], self::built_in( $tier ) );
		$expires = $entry['expires'] ?? null;

		// An expiry further off than a good answer gets was not written by this class.
		if ( ! is_int( $expires ) || $expires <= time() || $expires > time() + self::LIVE_TTL ) {
			return [
				'facts'    => $facts,
				'switches' => self::OFF,
				'expires'  => 0,
			];
		}

		return [
			'facts'    => $facts,
			'switches' => self::switches( $entry['switches']['streaming'] ?? null, $entry['switches']['background'] ?? null, $entry['switches']['batch'] ?? null ),
			'expires'  => $expires,
		];
	}

	/**
	 * The facts shipped with the plugin for a plan.
	 *
	 * @param string $tier A metered plan.
	 * @return array<string, mixed>
	 */
	private static function built_in( string $tier ): array {
		// A file in the plugin, not a remote address.
		self::$built_in ??= json_decode( (string) file_get_contents( __DIR__ . '/worker-config.json' ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

		if ( ! is_array( self::$built_in ) || ! isset( self::$built_in[ $tier ] ) ) {
			return [
				'credit_limit'      => 0,
				'prices'            => [],
				'limits'            => [],
				'enabled_providers' => [],
				'models'            => [],
				'background'        => [
					'monthly_credits' => 0,
					'run_credits'     => 0,
					'poll_seconds'    => 180,
				],
			];
		}

		$facts = array_intersect_key(
			self::$built_in[ $tier ],
			array_flip( [ 'credit_limit', 'prices', 'limits', 'enabled_providers', 'models', 'background' ] )
		);
		// The file shows the lane as on, being the Worker's real answer. A switch never comes from it.
		unset( $facts['background']['lane'], $facts['background']['batch'] );

		return $facts;
	}

	/**
	 * Merge untrusted facts over a base, taking each one only if it is well formed.
	 *
	 * @param array<string, mixed> $raw  A Worker answer or a stored entry.
	 * @param array<string, mixed> $base Facts to keep where $raw is missing or wrong.
	 * @return array<string, mixed>
	 */
	private static function facts( array $raw, array $base ): array {
		$facts                 = $base;
		$facts['credit_limit'] = self::whole( $raw['credit_limit'] ?? null, $base['credit_limit'] );

		foreach ( $base['prices'] as $name => $price ) {
			$facts['prices'][ $name ] = self::whole( $raw['prices'][ $name ] ?? null, $price );
		}
		foreach ( $base['limits'] as $feature => $limits ) {
			foreach ( $limits as $name => $limit ) {
				$facts['limits'][ $feature ][ $name ] = self::whole( $raw['limits'][ $feature ][ $name ] ?? null, $limit, 1 );
			}
		}
		foreach ( [ 'monthly_credits', 'run_credits' ] as $name ) {
			$facts['background'][ $name ] = self::whole( $raw['background'][ $name ] ?? null, $base['background'][ $name ] );
		}
		$facts['background']['poll_seconds'] = self::whole( $raw['background']['poll_seconds'] ?? null, $base['background']['poll_seconds'], 1, self::MAX_POLL_SECONDS );

		$providers = $raw['enabled_providers'] ?? null;
		if ( is_array( $providers ) && array_is_list( $providers ) ) {
			// Claude is what managed credits run on, so it is offered whatever the list says.
			$facts['enabled_providers'] = array_values(
				array_filter(
					ProviderFactory::PROXY_CAPABLE,
					static fn( string $provider ): bool => 'claude' === $provider || in_array( $provider, $providers, true )
				)
			);
		}

		$models = $raw['models'] ?? null;
		if ( is_array( $models ) ) {
			$kept = self::sanitise_models( $models, $facts['enabled_providers'] );
			// An empty map is an answer (use the provider's own list); one with nothing usable in it is not.
			if ( [] !== $kept || [] === $models ) {
				$facts['models'] = $kept;
			}
		}

		return $facts;
	}

	/**
	 * The three switches: only the boolean true counts, and batch only while the lane is on.
	 *
	 * @param mixed $streaming Whether `/v1/chat` streams.
	 * @param mixed $lane      Whether the background lane is on.
	 * @param mixed $batch     Whether the lane takes batch jobs.
	 * @return array{streaming: bool, background: bool, batch: bool}
	 */
	private static function switches( mixed $streaming, mixed $lane, mixed $batch ): array {
		return [
			'streaming'  => true === $streaming,
			'background' => true === $lane,
			'batch'      => true === $lane && true === $batch,
		];
	}

	/**
	 * A whole number within bounds, else the fallback.
	 *
	 * @param mixed $value    Untrusted value.
	 * @param int   $fallback Used when the value is not acceptable.
	 * @param int   $min      Lowest accepted.
	 * @param int   $max      Highest accepted.
	 * @return int
	 */
	private static function whole( mixed $value, int $fallback, int $min = 0, int $max = self::MAX_FIGURE ): int {
		$options = [
			'min_range' => $min,
			'max_range' => $max,
		];
		// filter_var() would read true as 1.
		$number = is_bool( $value ) ? false : filter_var( $value, FILTER_VALIDATE_INT, [ 'options' => $options ] );

		return false === $number ? $fallback : $number;
	}

	/**
	 * Keep only id-shaped model ids, for enabled providers, capped per provider.
	 *
	 * @param array<mixed> $models  Untrusted `models` map.
	 * @param string[]     $enabled Enabled provider slugs.
	 * @return array<string, string[]> Non-empty valid lists only.
	 */
	private static function sanitise_models( array $models, array $enabled ): array {
		$valid = [];
		foreach ( $enabled as $provider ) {
			$ids = $models[ $provider ] ?? null;
			if ( ! is_array( $ids ) ) {
				continue;
			}
			$kept = array_filter( $ids, static fn( $id ): bool => is_string( $id ) && 1 === preg_match( '/^[A-Za-z0-9._:-]+$/', $id ) );
			if ( [] !== $kept ) {
				$valid[ $provider ] = array_slice( array_values( array_unique( $kept ) ), 0, self::MAX_MODELS_PER_PROVIDER );
			}
		}
		return $valid;
	}
}
