<?php
/**
 * The routes the Site check screen uses.
 *
 * @package Plume\Pro
 */

declare( strict_types=1 );

namespace Plume\Pro\SiteCheck;

use Plume\Extension\Content;
use Plume\Pro\Core\OptionLock;
use Plume\Pro\Runs\RunEngine;
use Plume\Pro\SiteWords\Changes;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * `plume-pro/v1/site-check`. Every route answers only somebody who may use the check, and every item is
 * checked again for that person before it is shown or changed.
 *
 * @since NEXT_VERSION
 */
final class CheckRestController {

	private const NAMESPACE = 'plume-pro/v1';

	private const BASE = '/site-check';

	/**
	 * Seconds between two checks of one site.
	 */
	private const APART = 600;

	private const ADDRESSES_A_MINUTE = 30;

	/**
	 * How long one request to write a description holds its page.
	 */
	private const CLAIM = 300;

	/**
	 * Rounds of ten items one save or put back may take.
	 */
	private const ROUNDS = 50;

	private const CHANGE_LOCK = 'plume_pro_site_check_change_lock';

	/**
	 * Register the routes.
	 *
	 * @since NEXT_VERSION
	 */
	public static function register_routes(): void {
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
			'start'    => [ 'may_begin', [] ],
			'address'  => [
				'may_begin',
				[
					'address' => [
						'type'      => 'string',
						'maxLength' => Fixes::MAX_ADDRESS,
						'required'  => true,
					],
				],
			],
			'save'     => [
				'may_begin',
				[
					'choices'      => [
						'type'    => 'object',
						'default' => [],
					],
					'descriptions' => [
						'type'    => 'object',
						'default' => [],
					],
				],
			],
			'put-back' => [ 'may_look', [] ],
			'leave'    => [
				'may_look',
				[
					'key' => [
						'type'     => 'string',
						'pattern'  => '^([0-9a-f]{32}|d_[0-9]+)$',
						'required' => true,
					],
				],
			],
			'write'    => [
				'may_begin',
				[
					'id'    => [
						'type'     => 'integer',
						'required' => true,
					],
					'again' => [
						'type'    => 'boolean',
						'default' => false,
					],
				],
			],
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
	 * Whether the person may see the check, put changes back and leave findings.
	 *
	 * @since NEXT_VERSION
	 */
	public static function may_look(): bool {
		return SiteCheck::may_use();
	}

	/**
	 * Whether the person may start something new: not once the licence has ended or the check is off.
	 *
	 * @since NEXT_VERSION
	 *
	 * @return bool|WP_Error
	 */
	public static function may_begin() {
		if ( ! SiteCheck::may_use() ) {
			return false;
		}
		$blocked = SiteCheck::blocked();

		return null === $blocked ? true : new WP_Error( $blocked['code'], $blocked['message'], [ 'status' => 403 ] );
	}

	/**
	 * The screen as it stands.
	 *
	 * @since NEXT_VERSION
	 */
	public static function current(): WP_REST_Response {
		return self::answer();
	}

	/**
	 * Start a check: one at a time, and not more than one in ten minutes.
	 *
	 * @since NEXT_VERSION
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public static function start() {
		$saved = CheckStore::update(
			static function ( array $check ) {
				if ( CheckView::running( $check ) ) {
					return new WP_Error( 'running', \__( 'A check is already running.', 'plume-pro' ), [ 'status' => 409 ] );
				}
				$ready = null !== $check['result'] && (int) $check['result']['checked'] >= $check['started'];
				if ( $ready && $check['started'] > time() - self::APART ) {
					return new WP_Error( 'too_soon', \__( 'This site was checked a few minutes ago. Try again shortly.', 'plume-pro' ), [ 'status' => 429 ] );
				}
				CheckStore::save_work( null );
				// Kept before the run exists, since its first step may start at once.
				$last           = $check['token'];
				$check['token'] = \wp_generate_uuid4();
				CheckStore::write( $check );
				$run = ( new RunEngine() )->start( CheckRun::SKILL, \get_current_user_id(), 0, 'now', $check['token'] );
				if ( \is_wp_error( $run ) ) {
					// What was changed from the last check is still known as its own.
					$check['token'] = $last;
					CheckStore::write( $check );
					return $run;
				}
				$check['run']      = $run;
				$check['started']  = time();
				$check['user']     = \get_current_user_id();
				$check['progress'] = [];

				return $check;
			}
		);

		return \is_wp_error( $saved ) ? $saved : self::answer();
	}

	/**
	 * Whether a pasted address answers.
	 *
	 * @since NEXT_VERSION
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function address( WP_REST_Request $request ) {
		$address = Fixes::address( (string) $request['address'] );
		if ( null === $address ) {
			return new WP_Error( 'address', \__( 'Type a web address that starts with https://, or a page path that starts with /.', 'plume-pro' ), [ 'status' => 400 ] );
		}
		$key   = 'plume_pro_address_checks_' . \get_current_user_id();
		$asked = (int) \get_transient( $key );
		if ( $asked >= self::ADDRESSES_A_MINUTE ) {
			return new WP_Error( 'too_many', \__( 'Too many addresses at once. Wait a minute.', 'plume-pro' ), [ 'status' => 429 ] );
		}
		\set_transient( $key, $asked + 1, MINUTE_IN_SECONDS );

		$url = Address::resolve( $address );

		return new WP_REST_Response(
			[
				'address' => $address,
				// A private address answers like any other that cannot be checked.
				'works'   => '' !== $url && LinkChecker::WORKS === LinkChecker::check( $url )['verdict'],
			]
		);
	}

	/**
	 * Make the chosen changes.
	 *
	 * @since NEXT_VERSION
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function save( WP_REST_Request $request ) {
		$check = CheckStore::get();
		if ( null === $check['result'] ) {
			return new WP_Error( 'no_check', \__( 'Run a check first.', 'plume-pro' ), [ 'status' => 409 ] );
		}
		$open    = CheckView::open( $check );
		$choices = array_filter( (array) $request['choices'], 'is_array' );
		$texts   = [];
		foreach ( (array) $request['descriptions'] as $post_id => $text ) {
			if ( isset( $open['pages'][ (int) $post_id ] ) && is_string( $text ) ) {
				$texts[ (int) $post_id ] = $text;
			}
		}

		$made = Fixes::record( $open['rows'], $choices, $texts, $check['token'] );
		if ( null !== $made['record'] ) {
			$record = $made['record'];
			$done   = self::under_lock(
				static function () use ( &$record ): bool {
					if ( ! CheckStore::save_record( $record ) ) {
						return false;
					}
					$round = 0;
					while ( $round++ < self::ROUNDS && Changes::half_done( $record ) ) {
						if ( ! Changes::step( $record, [ CheckStore::class, 'save_record' ] ) ) {
							return false;
						}
					}

					return true;
				}
			);
			if ( \is_wp_error( $done ) ) {
				return $done;
			}
		}

		return self::answer( [ 'refused' => (object) $made['refused'] ] );
	}

	/**
	 * Put everything changed from a check back as it was, newest first.
	 *
	 * @since NEXT_VERSION
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public static function put_back() {
		$done = self::under_lock(
			static function (): bool {
				foreach ( array_reverse( CheckView::records() ) as $record ) {
					for ( $round = 0; $round < self::ROUNDS; $round++ ) {
						if ( ! Changes::step_back( $record, [ CheckStore::class, 'save_record' ] ) ) {
							return false;
						}
						if ( ! Changes::half_done( $record ) ) {
							break;
						}
					}
				}

				return true;
			}
		);

		return \is_wp_error( $done ) ? $done : self::answer();
	}

	/**
	 * Leave one finding as it is, for this check and the next ones.
	 *
	 * @since NEXT_VERSION
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function leave( WP_REST_Request $request ) {
		$key  = (string) $request['key'];
		$open = CheckView::open( CheckStore::get() );
		$mine = str_starts_with( $key, 'd_' ) ? isset( $open['pages'][ (int) substr( $key, 2 ) ] ) : in_array( $key, array_column( $open['rows'], 'key' ), true );
		if ( $mine ) {
			$saved = CheckStore::leave( $key );
			if ( \is_wp_error( $saved ) ) {
				return $saved;
			}
		}

		return self::answer();
	}

	/**
	 * Write one page's description. The text is kept before it is answered, so asking twice, after a
	 * reload or from a second tab, never pays twice.
	 *
	 * @since NEXT_VERSION
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function write( WP_REST_Request $request ) {
		$post_id = (int) $request['id'];
		$again   = (bool) $request['again'];
		$open    = CheckView::open( CheckStore::get() );
		$page    = $open['pages'][ $post_id ] ?? null;
		if ( null === $page || empty( $page['readable'] ) || '' !== SiteCheck::description_status()['off'] ) {
			return new WP_Error( 'not_offered', \__( 'Plume cannot write this one. Type it in the box instead.', 'plume-pro' ), [ 'status' => 403 ] );
		}
		// Somebody wrote one since the check looked, so there is nothing to pay for.
		if ( '' !== (string) ( Content::seo( $post_id )['og_description'] ?? '' ) ) {
			return new WP_Error( 'changed', \__( 'This page has a description now.', 'plume-pro' ), [ 'status' => 409 ] );
		}

		$kept    = '';
		$claimed = CheckStore::update(
			static function ( array $check ) use ( $post_id, $again, &$kept ) {
				$entry = $check['result']['pages'][ $post_id ] ?? null;
				if ( null === $entry ) {
					return new WP_Error( 'gone', \__( 'The check has changed. Reload the page.', 'plume-pro' ), [ 'status' => 409 ] );
				}
				if ( ! $again && '' !== $entry['draft'] ) {
					$kept = $entry['draft'];
					return $check;
				}
				if ( (int) $entry['claim'] > time() - self::CLAIM ) {
					return new WP_Error( 'writing', \__( 'This one is being written. Give it a moment.', 'plume-pro' ), [ 'status' => 409 ] );
				}
				$check['result']['pages'][ $post_id ]['claim'] = time();

				return $check;
			}
		);
		if ( \is_wp_error( $claimed ) ) {
			return $claimed;
		}
		if ( '' !== $kept ) {
			return new WP_REST_Response( [ 'text' => $kept ] );
		}

		$post    = \get_post( $post_id );
		$hash    = $post instanceof \WP_Post ? CheckRun::hash( $post ) : '';
		$written = Content::write_description( $post_id );
		$text    = (string) ( $written['text'] ?? '' );
		CheckStore::update(
			static function ( array $check ) use ( $post_id, $text, $hash ): array {
				if ( isset( $check['result']['pages'][ $post_id ] ) ) {
					$check['result']['pages'][ $post_id ]['claim'] = 0;
					if ( '' !== $text ) {
						$check['result']['pages'][ $post_id ]['draft'] = $text;
						$check['result']['pages'][ $post_id ]['hash']  = $hash;
					}
				}

				return $check;
			}
		);
		if ( '' === $text ) {
			return new WP_Error( (string) ( $written['code'] ?? 'no_answer' ), (string) ( $written['message'] ?? \__( 'Nothing was written. Try again.', 'plume-pro' ) ), [ 'status' => 400 ] );
		}

		return new WP_REST_Response( [ 'text' => $text ] );
	}

	/**
	 * Run a change to the site with no other running beside it.
	 *
	 * @param callable $work Returns whether everything could be written down.
	 * @return true|WP_Error
	 */
	private static function under_lock( callable $work ) {
		$done = OptionLock::run( self::CHANGE_LOCK, $work, false, CheckStore::busy() );
		if ( false === $done ) {
			return new WP_Error( 'not_saved', \__( 'WordPress could not keep a note of the changes, so nothing further was changed.', 'plume-pro' ), [ 'status' => 500 ] );
		}

		return $done;
	}

	/**
	 * The screen's state, never cached.
	 *
	 * @param array<string,mixed> $more Added to it.
	 */
	private static function answer( array $more = [] ): WP_REST_Response {
		$response = new WP_REST_Response( CheckView::state() + $more );
		$response->header( 'Cache-Control', 'no-store' );

		return $response;
	}
}
