<?php
/**
 * Stand-in for the Plume service on the throwaway try-out site.
 *
 * Every outgoing request is stopped here. AI requests are written to a folder and wait for an
 * answer from the thread doing the try (`site.sh next` and `site.sh reply`), so the plugin only
 * gets what a model could work out from the request itself. Nothing leaves the machine.
 *
 * @package Plume
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_filter(
	'pre_http_request',
	static function ( $pre, $args, $url ) {
		$respond = static fn( int $code, array $body ) => [
			'headers'  => [],
			'body'     => wp_json_encode( $body ),
			'response' => [
				'code'    => $code,
				'message' => '',
			],
			'cookies'  => [],
			'filename' => null,
		];

		if ( ! str_starts_with( $url, PLUME_PROXY_URL ) ) {
			return new WP_Error( 'plume_try_offline', 'The try-out site makes no outside requests.' );
		}

		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		// An answer the plugin does not recognise leaves its built-in limits and models in force, with streaming off.
		if ( '/v1/config' === $path ) {
			return $respond( 200, [] );
		}

		$id   = str_replace( '.', '', sprintf( '%.4f', microtime( true ) ) ) . wp_rand( 100, 999 );
		$base = PLUME_TRY_RELAY . '/' . $id;
		file_put_contents( // phpcs:ignore WordPress.WP.AlternativeFunctions
			$base . '.tmp',
			wp_json_encode(
				[
					'path' => $path,
					'body' => json_decode( (string) ( $args['body'] ?? '' ), true ),
				]
			)
		);
		rename( $base . '.tmp', $base . '.request.json' ); // phpcs:ignore WordPress.WP.AlternativeFunctions

		set_time_limit( 0 );
		for ( $waited = 0; $waited < 600; $waited++ ) {
			if ( is_readable( $base . '.reply.json' ) ) {
				$reply = json_decode( (string) file_get_contents( $base . '.reply.json' ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions
				return $respond( (int) $reply['status'], (array) $reply['body'] );
			}
			sleep( 1 );
		}
		return new WP_Error( 'plume_try_no_answer', 'Nobody answered the stand-in in time.' );
	},
	10,
	3
);
