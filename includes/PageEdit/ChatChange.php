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
	 * @return array{change: string, ready: bool, credits: int, reply?: string} `change` is empty when nothing came
	 *         back to show. `ready` says it can be applied: without that it is only a reply.
	 *         For an Elementor page also `reply`, what the chat says beside the card.
	 */
	public static function prepare( int $post_id, array $messages, string $turn_id, string $surface, array $words = [] ): array {
		[ $request, $history ] = self::exchanges( $messages );
		$metadata              = [
			'feature' => 'chat',
			'turn_id' => $turn_id,
			'surface' => $surface,
		];
		$post                  = \get_post( $post_id );
		if ( $post && ElementorPage::uses( $post ) ) {
			$prepared = ElementorChange::prepare( $post_id, $request, $history, $metadata );

			return $prepared + [ 'reply' => ElementorChange::reply( $prepared, \html_entity_decode( $post->post_title, ENT_QUOTES | ENT_HTML5 ) ) ];
		}
		$requests = new PageChangeRequest( new PageEditor( new ToolRegistry() ), new ProviderFactory( new ProviderSettings() ), TierManager::get_user_tier() );
		$result   = [] === $words ? null : $requests->propose_words( $post_id, $words );
		$result ??= $requests->propose_saved( $post_id, $request, $history, $metadata );
		if ( \is_wp_error( $result ) ) {
			$data = $result->get_error_data();

			return [
				'change'  => '',
				'ready'   => false,
				'credits' => (int) ( \is_array( $data ) ? ( $data['credits'] ?? 0 ) : 0 ),
			];
		}

		return [
			'change'  => KeptChange::keep(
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
			'ready'   => null !== $result['sections'],
			'credits' => $result['credits'],
		];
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
