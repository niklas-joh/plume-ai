<?php
/**
 * Reads a date and time chosen for scheduling a post.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Tools;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Turns a "when should this go live" value into the fields WordPress stores.
 *
 * The value is a local date and time as a browser date field sends it
 * (`2026-12-24T09:30`), read in the site's time zone, which is how WordPress
 * shows scheduled posts. Core publishes a `future` post whose date has passed
 * straight away, so a date that is too close is refused here rather than being
 * allowed to turn a "schedule" into an immediate publish.
 *
 * @since 2.4.0
 */
final class ScheduleDate {

	/**
	 * How far ahead, in seconds, a scheduled time must be.
	 *
	 * @since 2.4.0
	 */
	public const MIN_LEAD_SECONDS = 300;

	/**
	 * Read a local date and time and return the date fields core stores.
	 *
	 * @since 2.4.0
	 * @param mixed    $raw Value such as `2026-12-24T09:30`, optionally with seconds.
	 * @param int|null $now Unix time to measure from; defaults to the current time.
	 * @param int|null $lead Smallest distance ahead, in seconds; defaults to MIN_LEAD_SECONDS.
	 * @return array{post_date: string, post_date_gmt: string, timestamp: int}|array{error: string}
	 */
	public static function parse( mixed $raw, ?int $now = null, ?int $lead = null ): array {
		$now  = $now ?? time();
		$lead = $lead ?? self::MIN_LEAD_SECONDS;

		$read = self::read( $raw );
		if ( isset( $read['error'] ) ) {
			return $read;
		}

		if ( $read['timestamp'] < $now + $lead ) {
			$minutes = (int) ceil( $lead / 60 );
			return [
				'error' => \sprintf(
					/* translators: %d: minimum number of minutes in the future */
					\_n(
						'Choose a date and time at least %d minute in the future.',
						'Choose a date and time at least %d minutes in the future.',
						$minutes,
						'plume'
					),
					$minutes
				),
			];
		}

		return $read;
	}

	/**
	 * Read a local date and time without asking that it be ahead, so a date that has passed can be told apart from one that does not exist.
	 *
	 * @since NEXT_VERSION
	 * @param mixed $raw Value such as `2026-12-24T09:30`, optionally with seconds.
	 * @return array{post_date: string, post_date_gmt: string, timestamp: int}|array{error: string}
	 */
	public static function read( mixed $raw ): array {
		if ( ! is_string( $raw ) ) {
			return [ 'error' => \__( 'A date and time are required to schedule a post.', 'plume' ) ];
		}

		$value = trim( $raw );
		if ( 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}(:\d{2})?\z/', $value ) ) {
			return [ 'error' => \__( 'The schedule must be a date and time such as 2026-12-24T09:30.', 'plume' ) ];
		}

		$value  = str_replace( ' ', 'T', $value );
		$format = 9 === strlen( substr( $value, 10 ) ) ? 'Y-m-d\TH:i:s' : 'Y-m-d\TH:i';
		$local  = \DateTimeImmutable::createFromFormat( $format, $value, \wp_timezone() );

		// A round trip rejects dates PHP would roll over (31 February) and local
		// times that do not exist (the hour skipped when the clocks go forward).
		if ( false === $local || $local->format( $format ) !== $value ) {
			return [ 'error' => \__( 'That date and time do not exist.', 'plume' ) ];
		}

		return [
			'post_date'     => $local->format( 'Y-m-d H:i:s' ),
			'post_date_gmt' => $local->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' ),
			'timestamp'     => $local->getTimestamp(),
		];
	}
}
