<?php
/**
 * Runs the "Write a post" starter turn.
 *
 * @package Plume
 */

declare( strict_types=1 );
namespace Plume\Modules\Chat;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Plume\Content\PostDrafting;
use Plume\Providers\CompletionRequest;
use Plume\Providers\CompletionResponse;
use Plume\Providers\ProviderException;
use Plume\Providers\ProviderFactory;
use Plume\Providers\StreamControl;
use Plume\Providers\StreamEvent;
use Plume\Tools\ToolExecutor;

/**
 * Stands in for TurnRunner when the message is the starter: one call that writes the post,
 * then a plan that waits for a yes.
 *
 * No tools, no terminal guard and no second call, so the price is one flat fee. Internal to Plume.
 *
 * @since 2.6.0
 */
final class StarterRunner {

	/**
	 * The `starter` value of a message that asks for a drafted post.
	 *
	 * @since 2.6.0
	 */
	public const WRITE_POST = 'write_post';

	/**
	 * The step shown while the post is written; its label already exists.
	 */
	private const STEP_TOOL = 'plan_post';

	/**
	 * The executor stages the draft the same way as any post that arrived as text.
	 *
	 * @since 2.6.0
	 * @param ToolExecutor $tool_executor Executor that stages the plan.
	 */
	public function __construct( private readonly ToolExecutor $tool_executor ) {}

	/**
	 * Write the post and stage it.
	 *
	 * @since 2.6.0
	 * @param TurnContext  $context  What prepare_turn() resolved.
	 * @param TurnObserver $observer Receives the step of the turn.
	 * @return TurnResult
	 * @throws ProviderException When the call fails or the answer is empty.
	 */
	public function run( TurnContext $context, TurnObserver $observer ): TurnResult {
		$brief   = $this->brief( $context->messages );
		$starter = PostDrafting::starter_prompt( $brief );
		$prompt  = $starter['prompt'];
		$cut     = $starter['cut'];

		$observer->on_step_start( 1, self::STEP_TOOL );

		$streaming = $observer->wants_stream() && $context->provider->supports_streaming();
		// On a connected Claude account a new chat uses the chosen model, however it is started.
		$model    = ProviderFactory::AI_CLIENT_SLUG === $context->provider_slug ? $context->model : '';
		$request  = PostDrafting::request( $prompt, $context->user_id, $context->provider, '', $context->surface, $model );
		$response = $streaming ? $this->stream( $context, $request, $observer ) : $context->provider->complete( $request );

		// A call that could not be streamed cannot be cut off, so Stop is read once it returns.
		if ( $response->partial || ( ! $streaming && $observer->should_stop() ) ) {
			$observer->on_step_end( 1, self::STEP_TOOL, false, ChatSteps::label( self::STEP_TOOL ) );
			return $this->result( $response, __( 'Stopped before the draft was ready.', 'plume' ), TurnResult::STOPPED );
		}

		if ( '' === trim( $response->content ) ) {
			throw $this->empty_answer( $response->credits_charged, $context->provider_slug ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}

		$read = PostDrafting::read( $response->content );
		$plan = $this->tool_executor->stage_prose_post( $read['title'], $read['body'], 'post', $context->user_id );
		if ( ! is_array( $plan ) || 'pending_approval' !== ( $plan['status'] ?? '' ) ) {
			$plan = null;
		}

		$step = ChatSteps::entry( self::STEP_TOOL, [ 'title' => $plan['title'] ?? '' ], null === $plan ? [ 'error' => 'not staged' ] : $plan );
		$observer->on_step_end( 1, self::STEP_TOOL, $step['ok'], ChatSteps::label( self::STEP_TOOL, $step['subject'] ) );

		// Text that could not become a draft was paid for, so it is shown rather than lost.
		$reply = null === $plan
			? $response->content
			/* translators: %s: title of the drafted post. */
			: sprintf( __( 'I have drafted “%s”. Review it, then choose Create post to save it.', 'plume' ), $plan['title'] );
		if ( $cut ) {
			$reply .= "\n\n" . __( 'Your notes were long, so I used the first part.', 'plume' );
		}
		if ( $response->is_cut_off() ) {
			$reply .= "\n\n" . ( null === $plan
				? __( 'This reply reached the length limit and stops early.', 'plume' )
				: __( 'The draft reached the length limit and stops early, so check the ending before you create the post.', 'plume' ) );
		}

		$action = null === $plan ? null : ChatPostActions::from_tool_result( self::STEP_TOOL, $plan );

		return $this->result( $response, $reply, TurnResult::COMPLETE, $plan, [ $step ], null === $action ? [] : [ $action ] );
	}

	/**
	 * Make the call as a stream, so Stop and keep-alive work. Its text is never shown as a reply.
	 *
	 * @param TurnContext       $context  The turn.
	 * @param CompletionRequest $request  The request.
	 * @param TurnObserver      $observer Receives the progress.
	 * @return CompletionResponse Marked partial when Stop cut the call off.
	 * @throws ProviderException As stream() does.
	 */
	private function stream( TurnContext $context, CompletionRequest $request, TurnObserver $observer ): CompletionResponse {
		$words = 0;
		$last  = ' ';

		return $context->provider->stream(
			$request,
			static function ( StreamEvent $event ) use ( $observer, &$words, &$last ): void {
				if ( StreamEvent::TEXT_DELTA !== $event->kind || '' === $event->text ) {
					return;
				}
				// A word starts where a space ends, also across two pieces.
				$words += (int) preg_match_all( '/\s+\S/', $last . $event->text );
				$last   = substr( $event->text, -1 );
				$observer->on_step_progress( 1, self::STEP_TOOL, $words );
			},
			new StreamControl(
				static fn(): bool => $observer->should_stop(),
				static function () use ( $observer ): void {
					$observer->on_tick();
				}
			)
		);
	}

	/**
	 * The person's words: the latest user message.
	 *
	 * @param array<int, array{role: string, content: string}> $messages Provider history including the new turn.
	 * @return string
	 */
	private function brief( array $messages ): string {
		for ( $i = count( $messages ) - 1; $i >= 0; $i-- ) {
			if ( 'user' === ( $messages[ $i ]['role'] ?? '' ) ) {
				return $messages[ $i ]['content'];
			}
		}
		return '';
	}

	/**
	 * The failure for an answer with no text, naming any credits it used.
	 *
	 * @param int    $credits Credits charged.
	 * @param string $slug    Provider slug.
	 * @return ProviderException
	 */
	private function empty_answer( int $credits, string $slug ): ProviderException {
		$message = $credits > 0
			? sprintf(
				/* translators: %d: number of credits the empty call used. */
				_n(
					'The AI model returned no text, so no draft was made. %d credit was used for this attempt. Please try again.',
					'The AI model returned no text, so no draft was made. %d credits were used for this attempt. Please try again.',
					$credits,
					'plume'
				),
				$credits
			)
			: __( 'The AI model returned no text, so no draft was made. Please try again.', 'plume' );

		return new ProviderException( $message, $slug, 502, [], null, 'empty_answer' );
	}

	/**
	 * The turn's outcome, with the usage of the one call.
	 *
	 * @param CompletionResponse               $response     The call's answer.
	 * @param string                           $reply        What the person reads.
	 * @param string                           $status       A TurnResult status constant.
	 * @param array<string, mixed>|null        $plan         Plan awaiting approval.
	 * @param array<int, array<string, mixed>> $steps        Steps to store.
	 * @param array<int, array<string, mixed>> $post_actions Post actions.
	 * @return TurnResult
	 */
	private function result( CompletionResponse $response, string $reply, string $status, ?array $plan = null, array $steps = [], array $post_actions = [] ): TurnResult {
		return new TurnResult(
			final_response:     $response->with_text( $reply ),
			pending_plan:       $plan,
			tools_called:       null === $plan ? [] : [ self::STEP_TOOL ],
			post_actions:       $post_actions,
			credits:            $response->credits_charged,
			prompt_tokens:      $response->prompt_tokens,
			completion_tokens:  $response->completion_tokens,
			turn_status:        $status,
			cache_read_tokens:  $response->cache_read_tokens,
			cache_write_tokens: $response->cache_write_tokens,
			steps:              $steps,
		);
	}
}
