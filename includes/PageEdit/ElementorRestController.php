<?php
/**
 * The routes behind the Elementor change beside the chat.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\PageEdit;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Plume\Core\RestApi;
use Plume\Telemetry\Telemetry;

/**
 * `POST /elementor-changes/{id}/show`, `/publish`, `/discard`, `/put-back` and `/leave`.
 *
 * The browser only ever names the page, the kept change and the lines switched off. No route
 * takes page content, and none of them asks the model.
 *
 * @since NEXT_VERSION
 */
final class ElementorRestController {

	/**
	 * Register the routes.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function register_routes(): void {
		$permission = static fn( \WP_REST_Request $request ): bool => \current_user_can( 'edit_post', (int) $request['post_id'] );
		$change     = [
			'change' => [
				'type'     => 'string',
				'required' => true,
			],
		];
		$ticks      = $change + [
			'off' => [
				'type'     => 'array',
				'default'  => [],
				'maxItems' => PageChanges::MAX_CHANGES,
				'items'    => [
					'type'    => 'integer',
					'minimum' => 0,
				],
			],
		];
		$routes     = [
			'show'     => $ticks,
			'publish'  => $ticks,
			'discard'  => $change,
			'put-back' => $change,
			'leave'    => [
				'copy' => [
					'type'     => 'integer',
					'required' => true,
				],
				'hash' => [
					'type'     => 'string',
					'required' => true,
				],
			],
		];

		foreach ( $routes as $name => $args ) {
			RestApi::register(
				'/elementor-changes/(?P<post_id>\d+)/' . $name,
				$permission,
				[
					'methods'  => \WP_REST_Server::CREATABLE,
					'callback' => [ self::class, str_replace( '-', '_', $name ) ],
					'args'     => $args,
				]
			);
		}
	}

	/**
	 * Write the ticked changes to the unpublished copy and give its preview address.
	 *
	 * @since NEXT_VERSION
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function show( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		return self::with_change(
			$request,
			static function ( \WP_Post $page, array $kept ): array|\WP_Error {
				if ( ElementorPage::fingerprint( $page->ID ) !== $kept['fingerprint'] ) {
					return ElementorPage::refuse( 'plume_page_moved_on', \__( 'The page has changed since this was prepared. Ask for the change again.', 'plume' ) );
				}
				$url = ElementorCopy::write( $page, ElementorChange::elements( $page->ID, $kept ) );

				return \is_wp_error( $url ) ? $url : [ 'url' => $url ];
			}
		);
	}

	/**
	 * Publish what the person has been shown. On a draft this saves the draft.
	 *
	 * @since NEXT_VERSION
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function publish( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		return self::with_change(
			$request,
			static function ( \WP_Post $page, array $kept, string $id ): array|\WP_Error {
				$published = self::one_at_a_time( $page, static fn(): bool|\WP_Error => ElementorCopy::publish( $page, $id, $kept['fingerprint'], ElementorChange::elements( $page->ID, $kept ) ) );
				if ( \is_wp_error( $published ) ) {
					return $published;
				}
				KeptChange::forget( $id );
				if ( ! empty( $kept['outside'] ) ) {
					Telemetry::record( 'suggestion_approved', [ 'where' => 'plume' ] );
				}
				$state = ElementorChange::state( $page, $id );
				self::count( $state['draft'] ? 'saved_draft' : 'published', $kept );

				return $state;
			}
		);
	}

	/**
	 * Drop a change and Plume's copy of it.
	 *
	 * @since NEXT_VERSION
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function discard( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		return self::run(
			$request,
			static function ( \WP_Post $page ) use ( $request ): array {
				$id   = (string) $request->get_param( 'change' );
				$kept = KeptChange::find( $id, \get_current_user_id(), $page->ID );
				if ( null !== $kept ) {
					self::count( 'discarded', $kept );
					KeptChange::forget( $id );
					ElementorCopy::remove( $page->ID );
				}

				return ElementorChange::state( $page, $id );
			}
		);
	}

	/**
	 * Put the page back to how it was before Plume published to it.
	 *
	 * @since NEXT_VERSION
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function put_back( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		return self::run(
			$request,
			static function ( \WP_Post $page ) use ( $request ): array|\WP_Error {
				$change = (string) $request->get_param( 'change' );
				$done   = self::one_at_a_time( $page, static fn(): bool|\WP_Error => ElementorCopy::put_back( $page, $change ) );

				return \is_wp_error( $done ) ? $done : [ 'state' => 'restored' ];
			}
		);
	}

	/**
	 * Leave older unsaved work behind, after the person has said so.
	 *
	 * @since NEXT_VERSION
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function leave( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		return self::run(
			$request,
			static function ( \WP_Post $page ) use ( $request ): array {
				ElementorCopy::leave( $page, (int) $request->get_param( 'copy' ), (string) $request->get_param( 'hash' ) );

				return [ 'state' => 'left' ];
			}
		);
	}

	/**
	 * Save to a page while nobody else is saving to it through Plume.
	 *
	 * @param \WP_Post $page Page.
	 * @param callable $save Saves it, giving true or why not.
	 * @return bool|\WP_Error
	 */
	private static function one_at_a_time( \WP_Post $page, callable $save ): bool|\WP_Error {
		$done = PageChangeRequest::alone( static fn(): array => [ 'done' => $save() ], 'page_' . $page->ID );

		return \is_wp_error( $done ) ? $done : $done['done'];
	}

	/**
	 * Run something for a page the person may change, one thing at a time.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @param callable         $work    Given the page.
	 * @return \WP_REST_Response|\WP_Error
	 */
	private static function run( \WP_REST_Request $request, callable $work ): \WP_REST_Response|\WP_Error {
		$result = PageChangeRequest::alone(
			// Another AI app may be adjusting the very change this is about.
			static fn(): array|\WP_Error => PageChangeRequest::reviewing(
				static function () use ( $request, $work ): array|\WP_Error {
					$page = ElementorPage::access( (int) $request['post_id'] );

					return \is_wp_error( $page ) ? $page : $work( $page );
				}
			)
		);

		if ( \is_wp_error( $result ) ) {
			Telemetry::record(
				'page_change',
				[
					'outcome' => 'refused',
					'reason'  => (string) $result->get_error_code(),
				]
			);

			return $result;
		}

		return new \WP_REST_Response( $result );
	}

	/**
	 * Note what became of a change, where the person shares usage statistics.
	 *
	 * @param string $outcome One of the event's outcomes.
	 * @param array  $kept    The kept change.
	 * @return void
	 */
	private static function count( string $outcome, array $kept ): void {
		Telemetry::record(
			'page_change',
			[
				'outcome'    => $outcome,
				'left_alone' => empty( $kept['left_alone'] ) ? 'no' : 'yes',
			]
		);
	}

	/**
	 * Run something for a kept change, with the lines the person has switched off.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @param callable         $work    Given the page, the change and its ID.
	 * @return \WP_REST_Response|\WP_Error
	 */
	private static function with_change( \WP_REST_Request $request, callable $work ): \WP_REST_Response|\WP_Error {
		return self::run(
			$request,
			static function ( \WP_Post $page ) use ( $request, $work ): array|\WP_Error {
				$id   = (string) $request->get_param( 'change' );
				$kept = KeptChange::find( $id, \get_current_user_id(), $page->ID );
				if ( null === $kept || ! isset( $kept['fingerprint'] ) ) {
					return ElementorPage::refuse( 'plume_page_change_gone', \__( 'That change can no longer be applied. Use the newest card in the chat, or ask for it again.', 'plume' ), 410 );
				}
				$off = array_map( 'intval', (array) $request->get_param( 'off' ) );
				foreach ( array_keys( $kept['lines'] ) as $index ) {
					$kept['lines'][ $index ]['off'] = \in_array( $index, $off, true );
				}
				KeptChange::update( $id, $kept );

				return $work( $page, $kept, $id );
			}
		);
	}
}
