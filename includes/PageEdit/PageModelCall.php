<?php
/**
 * One request to a model that answers with a tool, about a page.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\PageEdit;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Plume\Content\ProviderFailure;
use Plume\Modules\Chat\AnsweringProvider;
use Plume\Modules\Chat\ToolExchange;
use Plume\Providers\CompletionRequest;
use Plume\Providers\ProviderException;
use Plume\Providers\ProviderFactory;
use Plume\Providers\ProviderInterface;
use Plume\Tiers\CreditStatus;

/**
 * The calls behind a change to a page, whether it is asked for in the editor or in chat.
 *
 * The model is offered only the tools it is given here, none of which can write. It may use
 * each look-up once, must answer with the answer tool, and gets one more try when that
 * answer cannot be taken. Every failure says what it cost.
 *
 * @since NEXT_VERSION
 */
final class PageModelCall {

	/**
	 * Most calls to the model for one request.
	 *
	 * @since NEXT_VERSION
	 */
	public const MAX_CALLS = 3;

	/**
	 * The provider and model that chat would use, when it can run tools.
	 *
	 * @since NEXT_VERSION
	 * @param ProviderFactory $factory Provider factory.
	 * @param string          $tier    Current site tier slug.
	 * @param bool            $default_model Whether to use the usual model, not the one chat is set to.
	 * @return array{0: ProviderInterface, 1: string, 2: string}|\WP_Error Provider, slug and model.
	 */
	public static function choose( ProviderFactory $factory, string $tier, bool $default_model = false ): array|\WP_Error {
		$choice = AnsweringProvider::choose( $factory, $tier, '', '' );
		if ( \is_wp_error( $choice ) ) {
			return $choice;
		}
		[ $provider, $slug, $model ] = $choice;
		if ( ! $provider->supports_tools() ) {
			return new \WP_Error( 'plume_page_no_tools', \__( 'The AI service in use cannot change a page. Choose another one in Plume → Settings.', 'plume' ), [ 'status' => 422 ] );
		}
		// The connected provider takes the saved model itself.
		if ( ProviderFactory::AI_CLIENT_SLUG !== $slug ) {
			$saved = $default_model ? '' : (string) \get_option( 'plume_chat_model', '' );
			$model = isset( AnsweringProvider::offered_models( $slug, $factory, $tier )[ $saved ] ) ? $saved : '';
		}

		return [ $provider, $slug, $model ];
	}

	/**
	 * Ask, run the look-ups, and check the answer.
	 *
	 * @since NEXT_VERSION
	 * @param array    $choice   From choose().
	 * @param array    $request  `system`, `message`, `tools`, `answer` (the answer tool's name), `metadata`,
	 *                           and optionally `lookups` (tool name => callable of its arguments),
	 *                           `max_tokens` and `timeout`.
	 * @param callable $check    Takes the answer tool's arguments and the credits so far. Returns the
	 *                           result, or a WP_Error the model is told so that it can try again.
	 * @return array{result: mixed, credits: int}|array{text: string, credits: int}|\WP_Error
	 *         `text` when the model answered in words instead.
	 */
	public static function run( array $choice, array $request, callable $check ): array|\WP_Error {
		[ $provider, $slug, $model ] = $choice;

		$answer   = $request['answer'];
		$lookups  = $request['lookups'] ?? [];
		$messages = [
			[
				'role'    => 'user',
				'content' => $request['message'],
			],
		];
		$credits  = 0;
		$retried  = false;

		for ( $call = 1; $call <= self::MAX_CALLS; $call++ ) {
			try {
				$response = $provider->complete(
					new CompletionRequest(
						messages: $messages,
						system: $request['system'],
						model: $model,
						max_tokens: $request['max_tokens'] ?? 4000,
						metadata: $request['metadata'],
						tools: $request['tools'],
						timeout: $request['timeout'] ?? 0,
					)
				);
			} catch ( \Throwable $e ) {
				[ $message, $code, $status ] = ProviderFailure::describe( $e );

				$fault = $e instanceof ProviderException && ( 'service_error' === $e->get_error_code() || $e->get_http_status() >= 500 );

				return self::failed( $code, $message, $status, $credits, $fault );
			}
			$credits += $response->credits_charged;

			// A cut-off answer could hold half a change.
			if ( $response->is_cut_off() ) {
				return self::failed( 'plume_page_cut_off', \__( 'That answer was too long to finish, so nothing was changed. Ask for a smaller change.', 'plume' ), 502, $credits );
			}
			if ( ! $response->is_tool_call() ) {
				return [
					'text'    => $response->content,
					'credits' => $credits,
				];
			}

			$results  = [];
			$proposal = null;
			foreach ( ToolExchange::extract_tool_calls( $response, $slug ) as $tool ) {
				if ( $answer === $tool['name'] && null === $proposal ) {
					$proposal = $tool;
				} elseif ( isset( $lookups[ $tool['name'] ] ) ) {
					$results[ $tool['id'] ] = $lookups[ $tool['name'] ]( $tool['input'] );
					unset( $lookups[ $tool['name'] ] );
				} else {
					$results[ $tool['id'] ] = [ 'error' => 'That is not available. Call ' . $answer . ' now.' ];
				}
			}

			if ( null !== $proposal ) {
				$checked = $check( $proposal['input'], $credits );
				if ( ! \is_wp_error( $checked ) ) {
					return [
						'result'  => $checked,
						'credits' => $credits,
					];
				}
				if ( $retried || PageChanges::REFUSED_WRITING === $checked->get_error_code() ) {
					/* translators: %s: why a change could not be made. */
					return self::failed( 'plume_page_bad_change', \sprintf( \__( 'Plume could not make that change. %s', 'plume' ), $checked->get_error_message() ), 409, $credits );
				}
				$retried                    = true;
				$results[ $proposal['id'] ] = [ 'error' => $checked->get_error_message() ];
			}

			$messages = ToolExchange::append_tool_exchange( $messages, $slug, $response, $results );
		}

		return self::failed( 'plume_page_unfinished', \__( 'Plume could not finish that change. Try asking for less at once.', 'plume' ), 502, $credits );
	}

	/**
	 * A failure after the model was asked, with what it cost.
	 *
	 * @since NEXT_VERSION
	 * @param string $code    Error code.
	 * @param string $message Message for the person.
	 * @param int    $status  HTTP status.
	 * @param int    $credits Credits used.
	 * @param bool   $fault   Whether the AI service failed by itself, so that its message helps nobody.
	 * @return \WP_Error
	 */
	private static function failed( string $code, string $message, int $status, int $credits, bool $fault = false ): \WP_Error {
		return new \WP_Error(
			$code,
			$message,
			[
				'status'        => $status,
				'credits'       => $credits,
				'credit_status' => CreditStatus::for_user(),
				'fault'         => $fault,
			]
		);
	}
}
