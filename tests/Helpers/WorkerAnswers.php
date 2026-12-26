<?php
/**
 * What the Worker says, for tests.
 *
 * @package Plume\Tests\Helpers
 */

declare( strict_types=1 );

namespace Plume\Tests\Helpers;

use Brain\Monkey\Functions;

/**
 * Replies and remembered answers for tests of code that reads WorkerConfig.
 *
 * @since NEXT_VERSION
 */
final class WorkerAnswers {

	/**
	 * The Worker's real answer for a plan, from the file its own tests write.
	 *
	 * @since NEXT_VERSION
	 * @param string $tier Tier slug.
	 * @return array<string, mixed>
	 */
	public static function contract( string $tier = 'free' ): array {
		return json_decode( (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/Tiers/worker-config.json' ), true )[ $tier ];
	}

	/**
	 * A value for the plume_worker_config option holding one fresh entry.
	 *
	 * @since NEXT_VERSION
	 * @param string              $tier     Tier slug.
	 * @param array<string,mixed> $switches Switches to remember, for example `[ 'background' => true ]`.
	 * @param array<string,mixed> $facts    Facts to remember; anything left out comes from the built-in file.
	 * @return array<string, array<string, mixed>>
	 */
	public static function remembered( string $tier = 'free', array $switches = [], array $facts = [] ): array {
		return [
			$tier => [
				'facts'    => $facts,
				'switches' => $switches,
				'expires'  => time() + 3600,
			],
		];
	}

	/**
	 * A Worker that cannot be reached, for a test whose site has a token but which is not about its config.
	 * WorkerConfig then answers with the built-in figures and every switch off.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function unreachable(): void {
		Functions\when( 'is_wp_error' )->alias( static fn( $value ) => $value instanceof \WP_Error );
		Functions\when( 'wp_remote_get' )->justReturn( new \WP_Error( 'http_request_failed', 'unreachable' ) );
		Functions\when( 'update_option' )->justReturn( true );
	}
}
