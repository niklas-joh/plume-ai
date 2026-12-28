<?php
/**
 * The screen's routes.
 *
 * @package Plume\Pro
 */

declare( strict_types=1 );

namespace Plume\Pro\SiteWords;

use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Routes under `plume-pro/v1/site-words`. Each answers with the whole view as it is afterwards.
 * Only `find` takes words from the screen. The others take place keys, ticks and the version the
 * person saw, never positions or text.
 *
 * @since NEXT_VERSION
 */
final class WordsRestController {

	private const NAMESPACE = 'plume-pro/v1';

	private const BASE = '/site-words';

	/**
	 * Add the routes.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function register_routes(): void {
		$version = [
			'type'     => 'integer',
			'required' => true,
		];
		$words   = [
			'type'              => 'string',
			'default'           => '',
			'maxLength'         => Fact::MAX * 2,
			'sanitize_callback' => 'sanitize_text_field',
		];
		\register_rest_route(
			self::NAMESPACE,
			self::BASE,
			[
				'methods'             => 'GET',
				'callback'            => [ self::class, 'current' ],
				'permission_callback' => [ self::class, 'may_look' ],
			]
		);
		$routes = [
			'find'     => [
				'may_begin',
				[
					'kind'  => [
						'type'     => 'string',
						'enum'     => Fact::KINDS,
						'required' => true,
					],
					'old'   => $words,
					'new'   => $words,
					'final' => [
						'type'    => 'boolean',
						'default' => false,
					],
				],
			],
			'judge'    => [
				'may_begin',
				[
					'version' => $version,
					'skip'    => [
						'type'    => 'boolean',
						'default' => false,
					],
				],
			],
			'change'   => [
				'may_begin',
				[
					'version' => $version,
					'ticks'   => [
						'type'     => 'array',
						'items'    => [ 'type' => 'string' ],
						'maxItems' => Finder::MAX_PLACES,
						'default'  => [],
					],
				],
			],
			'done'     => [
				'may_look',
				[
					'version' => $version,
					'key'     => [
						'type'     => 'string',
						'pattern'  => '^n[0-9]+$',
						'required' => true,
					],
					'done'    => [
						'type'    => 'boolean',
						'default' => true,
					],
				],
			],
			'put-back' => [
				'may_look',
				[
					'id' => [
						'type'     => 'string',
						'format'   => 'uuid',
						'required' => true,
					],
				],
			],
			'forget'   => [ 'may_look', [] ],
		];
		foreach ( $routes as $route => [ $permission, $args ] ) {
			\register_rest_route(
				self::NAMESPACE,
				self::BASE . '/' . $route,
				[
					'methods'             => 'POST',
					'callback'            => [ self::class, str_replace( '-', '_', $route ) ],
					'permission_callback' => [ self::class, $permission ],
					'args'                => $args,
				]
			);
		}
	}

	/**
	 * Whether this person may see and put back.
	 *
	 * @since NEXT_VERSION
	 * @return bool
	 */
	public static function may_look(): bool {
		return SiteWords::may_use();
	}

	/**
	 * Whether this person may look for and change something new.
	 *
	 * @since NEXT_VERSION
	 * @return bool|WP_Error
	 */
	public static function may_begin(): bool|WP_Error {
		if ( ! SiteWords::may_use() ) {
			return false;
		}
		$blocked = SiteWords::blocked();

		return null === $blocked ? true : new WP_Error( 'plume_words_blocked', $blocked['message'], [ 'status' => 403 ] );
	}

	/**
	 * GET: the view.
	 *
	 * @since NEXT_VERSION
	 * @return WP_REST_Response
	 */
	public static function current(): WP_REST_Response {
		return self::answer();
	}

	/**
	 * Look for a detail.
	 *
	 * @since NEXT_VERSION
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function find( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		return self::answer( Review::start( (string) $request['kind'], (string) $request['old'], (string) $request['new'], (bool) $request['final'] ) );
	}

	/**
	 * Check the next sentences.
	 *
	 * @since NEXT_VERSION
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function judge( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		return self::answer( Review::judge( (int) $request['version'], (bool) $request['skip'] ) );
	}

	/**
	 * Change the ticked places.
	 *
	 * @since NEXT_VERSION
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function change( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		return self::answer( Review::change( (int) $request['version'], array_map( 'strval', (array) $request['ticks'] ) ) );
	}

	/**
	 * Tick a place the person changed.
	 *
	 * @since NEXT_VERSION
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function done( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		return self::answer( Review::mark( (int) $request['version'], (string) $request['key'], (bool) $request['done'] ) );
	}

	/**
	 * Put a change back.
	 *
	 * @since NEXT_VERSION
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function put_back( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		return self::answer( Review::put_back( (string) $request['id'] ) );
	}

	/**
	 * Drop the open review.
	 *
	 * @since NEXT_VERSION
	 * @return WP_REST_Response|WP_Error
	 */
	public static function forget(): WP_REST_Response|WP_Error {
		return self::answer( Review::forget() );
	}

	/**
	 * The view, or the error of what was asked.
	 *
	 * @param mixed $done What the step returned.
	 * @return WP_REST_Response|WP_Error
	 */
	private static function answer( mixed $done = null ): WP_REST_Response|WP_Error {
		if ( \is_wp_error( $done ) ) {
			return $done;
		}
		$response = \rest_ensure_response( WordsState::view() );
		$response->header( 'Cache-Control', 'no-store' );

		return $response;
	}
}
