<?php
/**
 * A change to a page, asked for from chat.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\PageEdit;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Plume\Providers\ProviderFactory;
use Plume\Settings\ProviderSettings;
use Plume\Tiers\TierManager;
use Plume\Tools\ToolRegistry;

/**
 * Chat says which page. The change is worked out here, by the same request the editor makes,
 * from the person's own words and the saved page. When only words change, the chat's model may
 * send the old and new words instead, which are swapped in here without that request. Either
 * way the change is kept for the person to check and apply in the editor.
 *
 * @since NEXT_VERSION
 */
final class ChatChange {

	/**
	 * Work out the change and keep it.
	 *
	 * @since NEXT_VERSION
	 * @param int    $post_id  Page.
	 * @param array  $messages The chat so far, the person's request last.
	 * @param string $turn_id  Telemetry ID of the chat turn.
	 * @param string $surface  Plugin screen of the chat.
	 * @param array  $words    Pairs of `find` and `replace` for a change of words only. Not used for Elementor.
	 * @param array  $earlier  IDs of this chat's earlier changes of the page, newest first.
	 * @return array{change: string, ready: bool, credits: int, replaces: bool, reply?: string} `change` is empty when
	 *         nothing came back to show. `ready` says it can be applied: without that it is only a reply.
	 *         `replaces` says it stands for a change that was still waiting, which is forgotten.
	 *         For an Elementor page also `reply`, what the chat says beside the card.
	 */
	public static function prepare( int $post_id, array $messages, string $turn_id, string $surface, array $words = [], array $earlier = [] ): array {
		[ $request, $history ]    = self::exchanges( $messages );
		$metadata                 = [
			'feature' => 'chat',
			'turn_id' => $turn_id,
			'surface' => $surface,
		];
		$post                     = \get_post( $post_id );
		[ $waiting_id, $waiting ] = self::waiting( $post_id, $earlier );
		if ( $post && ElementorPage::uses( $post ) ) {
			$prepared = ElementorChange::prepare( $post_id, $request, $history, $metadata, $waiting );
			if ( $prepared['replaces'] ) {
				KeptChange::forget( $waiting_id );
			}

			return $prepared + [ 'reply' => ElementorChange::reply( $prepared, \html_entity_decode( $post->post_title, ENT_QUOTES | ENT_HTML5 ) ) ];
		}
		$requests = self::requests();
		$result   = [] === $words ? null : $requests->propose_words( $post_id, $words, $waiting );
		$result ??= $requests->propose_saved( $post_id, $request, $history, $metadata, $waiting );
		if ( \is_wp_error( $result ) ) {
			$data  = $result->get_error_data();
			$first = WaitingChange::apply_first( $result );

			return [
				'change'   => '',
				'ready'    => false,
				'credits'  => (int) ( \is_array( $data ) ? ( $data['credits'] ?? 0 ) : 0 ),
				'replaces' => false,
			] + ( '' === $first ? [] : [ 'reply' => \__( 'That change could not be prepared, and nothing has been changed.', 'plume' ) . ' ' . $first ] );
		}
		$replaces = ! empty( $result['replaces'] );
		if ( $replaces ) {
			KeptChange::forget( $waiting_id );
		}

		return [
			'change'   => KeptChange::keep(
				\get_current_user_id(),
				$post_id,
				[
					'list'      => $result['list'],
					'shape'     => $result['shape'],
					'to_check'  => $result['to_check'],
					'answer'    => $result['answer'],
					'changes'   => $result['changes'],
					'addresses' => $result['addresses'],
				]
			),
			'ready'    => null !== $result['sections'],
			'credits'  => $result['credits'],
			'replaces' => $replaces,
		];
	}

	/**
	 * Whether a kept change can still be applied to the page as it is saved now.
	 *
	 * @since NEXT_VERSION
	 * @param int   $post_id Page.
	 * @param array $kept    What was kept.
	 * @return bool
	 */
	public static function still_applies( int $post_id, array $kept ): bool {
		// Only an Elementor change has a fingerprint.
		if ( ! isset( $kept['fingerprint'] ) ) {
			return self::requests()->still_applies( $post_id, $kept );
		}

		// Binning a page or losing the right to edit it leaves its fingerprint as it was.
		return 'trash' !== \get_post_status( $post_id )
			&& \current_user_can( 'edit_post', $post_id )
			&& ElementorPage::fingerprint( $post_id ) === $kept['fingerprint'];
	}

	/**
	 * What works out and checks changes of block pages.
	 *
	 * @since NEXT_VERSION
	 * @return PageChangeRequest
	 */
	private static function requests(): PageChangeRequest {
		return new PageChangeRequest( new PageEditor( new ToolRegistry() ), new ProviderFactory( new ProviderSettings() ), TierManager::get_user_tier() );
	}

	/**
	 * The newest of the chat's changes of this page that is still kept and holds
	 * something. A reply that changed nothing is kept too, for its answer.
	 *
	 * @since NEXT_VERSION
	 * @param int   $post_id Page.
	 * @param array $earlier IDs, newest first.
	 * @return array{0: string, 1: array<string, mixed>|null} Its ID and what was kept.
	 */
	public static function waiting( int $post_id, array $earlier ): array {
		foreach ( $earlier as $id ) {
			$kept = KeptChange::find( $id, \get_current_user_id(), $post_id );
			if ( null !== $kept && ! empty( $kept['list'] ?? $kept['lines'] ?? [] ) ) {
				return [ $id, $kept ];
			}
		}

		return [ '', null ];
	}

	/**
	 * The latest request, and up to two exchanges before it.
	 *
	 * @since NEXT_VERSION
	 * @param array<int, array{role: string, content: mixed}> $messages Chat messages.
	 * @return array{0: string, 1: array<int, array{asked: string, answered: string}>}
	 */
	private static function exchanges( array $messages ): array {
		$cut     = static fn( mixed $text ): string => mb_substr( \is_string( $text ) ? $text : '', 0, PageChangeRestController::MAX_REQUEST_LENGTH );
		$request = null;
		$answer  = '';
		$history = [];
		foreach ( array_reverse( $messages ) as $message ) {
			if ( 'user' !== $message['role'] ) {
				$answer = $cut( $message['content'] );
				continue;
			}
			if ( null === $request ) {
				$request = $cut( $message['content'] );
			} elseif ( '' !== $answer ) {
				array_unshift(
					$history,
					[
						'asked'    => $cut( $message['content'] ),
						'answered' => $answer,
					]
				);
				if ( \count( $history ) === PageChangeRestController::MAX_HISTORY ) {
					break;
				}
			}
			$answer = '';
		}

		return [ (string) $request, $history ];
	}
}
