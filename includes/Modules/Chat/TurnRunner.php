<?php
/**
 * Runs the provider and tool loop of a chat turn.
 *
 * @package Plume
 */

declare( strict_types=1 );
namespace Plume\Modules\Chat;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Plume\Extension\Content;
use Plume\PageEdit\ChatChange;
use Plume\PageEdit\EditCard;
use Plume\PageEdit\ElementorPage;
use Plume\PageEdit\WaitingChange;
use Plume\Providers\CompletionRequest;
use Plume\Providers\CompletionResponse;
use Plume\Providers\ProviderException;
use Plume\Providers\ProviderInterface;
use Plume\Providers\StreamControl;
use Plume\Providers\StreamEvent;
use Plume\Telemetry\Surface;
use Plume\Telemetry\Telemetry;
use Plume\Tools\ToolExecutor;
use Plume\Tools\ToolRegistry;

/**
 * Calls the provider until the turn has a reply, running the tools it asks for.
 *
 * Internal to Plume.
 *
 * @since 2.6.0
 */
final class TurnRunner {

	private const MAX_TOOL_ITERATIONS = 5;

	/**
	 * Rounds of refused plan calls after which the plan tools are no longer offered.
	 */
	private const MAX_PLAN_ATTEMPTS = 2;

	/**
	 * Inject the tool registry and executor the loop uses.
	 *
	 * @since 2.6.0
	 * @param ToolRegistry $tool_registry Registry of available tools.
	 * @param ToolExecutor $tool_executor Executor that dispatches tool calls.
	 */
	public function __construct(
		private readonly ToolRegistry $tool_registry,
		private readonly ToolExecutor $tool_executor,
	) {}

	/**
	 * Run the provider and tool loop of a turn, up to MAX_TOOL_ITERATIONS calls, and one more when a page's rules are fetched.
	 *
	 * Reports each tool and each loop continuation to the observer. When the observer
	 * wants a stream and the provider can stream, each call goes through `stream()`
	 * (see stream_call()); otherwise through `complete()`, exactly as on the JSON path.
	 * should_stop() is polled before every call after the first, and during a streamed
	 * call. A stopped turn ends with TurnResult::STOPPED (spec §6): the reply is the text
	 * the browser was sent, never a tool call from the cut-off response.
	 *
	 * A turn ends when Stop was pressed, when a response carries no tool call (its text is
	 * the reply), when a tool staged or applied a change (the reply is its analysis, or a
	 * fixed line), at the step or credit limit, when a reply reached the output limit
	 * (TurnResult::CUT_OFF, none of its tools are run), or when the AI service fails after a
	 * change was saved (TurnResult::INTERRUPTED). No tool exists only to end a turn.
	 * A refused plan does not end it: the model gets one correction (see offered_tools()).
	 * One plan waits for approval per turn: once one does, further changes are not run.
	 *
	 * @since 2.4.0
	 * @param TurnContext  $context  What prepare_turn() resolved.
	 * @param TurnObserver $observer Receives the steps of the turn.
	 * @return TurnResult
	 * @throws ProviderException A provider failure that neither graceful exit covers: the
	 *                           mid-loop credit limit, or any failure after a saved
	 *                           change. send_message() maps it to a response.
	 */
	public function run_turn( TurnContext $context, TurnObserver $observer ): TurnResult {
		$provider      = $context->provider;
		$provider_slug = $context->provider_slug;
		$model         = $context->model;
		$surface       = $context->surface;
		$system        = $context->system;
		$user_id       = $context->user_id;
		// The provider's copy, extended per iteration; $context->messages stays as the person typed it.
		$messages = WaitingDraft::ahead_of_request( SelectedPart::ahead_of( $context->messages, $context->quotes ), $context->waiting_draft );

		// editor_block gets no tools, so the provider's text comes
		// back through the bare-text path below in a single call.
		$tools_full = $provider->supports_tools() && Surface::EDITOR_BLOCK !== $surface
			? $this->tool_registry->get_available()
			: [];

		$max_iterations = self::MAX_TOOL_ITERATIONS;
		$iteration      = 0;
		$final_response = null;
		$pending_plan   = null;
		$applied_plan   = false;
		// A new page, or a change made on the page itself, waiting behind its card. Nothing is saved yet.
		$page_card = null;
		$edit_card = null;
		// The old and new words the model sent with that page, when only words change.
		$edit_words = [];
		// A card that leads to a Plume screen. The tool that answered with it changed nothing.
		$link_card     = null;
		$pictures_read = false;
		$version_tried = false;
		// The rules for writing a page answered an earlier response, so sections may now be built.
		$page_rules_read          = false;
		$synced_left_out          = false;
		$shortcodes_left_out      = false;
		$first_part_read          = false;
		$not_saved                = [];
		$pending_plan_message     = '';
		$refused_plan_rounds      = 0;
		$plan_held_back           = false;
		$tools_called             = [];
		$steps                    = [];
		$post_actions             = [];
		$post_reads               = []; // Apart from the changes, which other paths report as saved.
		$credits_accumulated      = 0;
		$prompt_tokens_total      = 0;
		$completion_tokens_total  = 0;
		$cache_read_total         = 0;
		$cache_write_total        = 0;
		$last_successful_response = null;
		$turn_status              = TurnResult::COMPLETE;
		// Groups every provider call of this turn in the opt-in usage events ('' while inactive).
		$turn_id = Telemetry::new_turn_id();
		// Stream only when someone watches live and the provider delivers events as they
		// arrive; otherwise the call is today's complete(), so the JSON path is unchanged.
		$streaming = $observer->wants_stream() && $provider->supports_streaming();
		// Reply text sent to the browser since the last text.reset: what a Stop keeps.
		$streamed_reply   = '';
		$stopped          = false;
		$stopped_response = null;

		while ( $iteration < $max_iterations ) {
			++$iteration;

			if ( $iteration > 1 && $observer->should_stop() ) {
				$stopped = true;
				break;
			}

			$tools = $this->offered_tools( $tools_full, $refused_plan_rounds );

			$req = new CompletionRequest(
				messages:   $messages,
				system:     $system,
				model:      $model,
				metadata:   [
					'feature' => 'chat',
					'post_id' => null,
					'turn_id' => $turn_id,
					'surface' => $surface,
				],
				tools:      $tools,
				max_tokens: 8192,
			);

			try {
				$response = $streaming
					? $this->stream_call( $provider, $req, $observer, $iteration, $streamed_reply )
					: $provider->complete( $req );
			} catch ( ProviderException $e ) {
				// The Worker's monthly credit quota was exhausted mid-loop (surfaces as a
				// ProviderException carrying ProxyClient's 'rate_limit_exceeded' WP_Error
				// code — complete()'s return type is CompletionResponse only, so this can
				// never come back as is_wp_error( $response ) instead). If at least one
				// earlier iteration this turn already succeeded (and was billed), don't hard
				// error — finish gracefully with what's already been done, the same way the
				// MAX_TOOL_ITERATIONS-exhaustion fallback below handles running out of steps.
				// The iteration cap already bounds worst-case cost per turn, so this is purely
				// about how the loop exits, not a new spending allowance: no further (billed)
				// call is made. On the very first iteration there's nothing to gracefully wrap
				// up.
				if ( 'rate_limit_exceeded' === $e->get_error_code() && null !== $last_successful_response ) {
					$limit_message  = __( "I've reached this turn's usage limit while working on your request. Here's what I was able to complete before stopping.", 'plume' );
					$final_response = $last_successful_response->with_text( $limit_message );
					$turn_status    = TurnResult::CREDIT_LIMIT;
					break;
				}
				// Post actions exist only for changes really saved. Failing the turn would delete the
				// question and offer Retry, which pays for those changes a second time.
				if ( [] !== $post_actions ) {
					$observer->on_text_reset();
					$final_response = $last_successful_response->with_text( ChatPostActions::saved_line( $post_actions ) );
					$turn_status    = TurnResult::INTERRUPTED;
					break;
				}
				// Otherwise the outer catch handles it (status mapping, Retry-After, etc.).
				throw $e;
			}

			// Every successful call this turn is billed by the Worker on its own usage
			// (see plume-proxy/src/index.ts::handleChatProxy) — sum across all iterations
			// so the totals logged and returned below match what was actually spent.
			$credits_accumulated     += $response->credits_charged;
			$prompt_tokens_total     += $response->prompt_tokens;
			$completion_tokens_total += $response->completion_tokens;
			$cache_read_total        += $response->cache_read_tokens;
			$cache_write_total       += $response->cache_write_tokens;

			// A partial response was cut off by Stop: its tool calls are never run.
			if ( $response->partial ) {
				$stopped          = true;
				$stopped_response = $response;
				break;
			}
			$last_successful_response = $response;

			// Checked before the tools: a call cut off mid way holds only part of its arguments, so none
			// of this reply's calls are run. Not COMPLETE, so the guard never stages unfinished text.
			if ( $response->is_cut_off() ) {
				if ( $response->is_tool_call() || '' === trim( $response->content ) ) {
					$observer->on_text_reset();
					$final_response = $response->with_text( __( 'That answer was too long to finish, so nothing more was done. Try asking for a shorter piece.', 'plume' ) );
				} else {
					$final_response = $response->with_text( rtrim( $response->content ) . "\n\n" . __( 'This reply reached the length limit and stops early. Ask me to continue.', 'plume' ) );
				}
				$turn_status = TurnResult::CUT_OFF;
				break;
			}

			// A plain reply ends the turn. Providers without tool support always land here.
			if ( ! $response->is_tool_call() ) {
				$final_response = $response;
				break;
			}

			// Collect ALL tool calls from the raw response (providers may request multiple in one turn).
			$all_tool_uses = ToolExchange::extract_tool_calls( $response, $provider_slug );

			// SEO last (the sort is stable), so a cheap SEO proposal listed first cannot push out a
			// rewrite that is already paid for. Results are matched by call id, not by order.
			usort(
				$all_tool_uses,
				static fn( array $a, array $b ): int => ( 'generate_seo_meta' === $a['name'] ) <=> ( 'generate_seo_meta' === $b['name'] )
			);

			$tool_results = [];
			$plan_refused = false;
			$rules_given  = false;
			// A change that failed, so a turn that ends on another change does not leave it unmentioned.
			$change_failed = false;
			foreach ( $all_tool_uses as $tu ) {
				$tool_name = $tu['name'];
				// The turn ends at a card, so nothing asked for beside it is run, or paid for.
				if ( null !== $link_card ) {
					$plan_held_back            = $plan_held_back || 'generate_seo_meta' === $tool_name || in_array( $tool_name, ToolRegistry::SINGLE_USE_TOOLS, true );
					$refusal                   = [ 'error' => __( 'The person has another screen to go to first, so this was not run.', 'plume' ) ];
					$steps[]                   = $this->refused_step( $observer, $iteration, $tool_name, $tu['input'], $refusal );
					$tool_results[ $tu['id'] ] = $refusal;
					$tools_called[]            = $tool_name;
					continue;
				}
				// One change waits for approval at a time. Refuse another before it runs, so it costs no credits.
				// A page whose rules were just fetched is still to come, so a paid SEO proposal does not take its place.
				if ( ( null !== $pending_plan || null !== $page_card || null !== $edit_card || ( $rules_given && 'generate_seo_meta' === $tool_name ) ) && ( 'generate_seo_meta' === $tool_name || in_array( $tool_name, ToolRegistry::SINGLE_USE_TOOLS, true ) ) ) {
					$plan_held_back            = true;
					$refusal                   = null !== $pending_plan || null !== $page_card || null !== $edit_card
						? [ 'error' => __( 'Another change is already waiting for approval, so this one was not made. Ask for it again after that one is approved or dismissed.', 'plume' ) ]
						: [ 'error' => __( 'The page is being written first, so this was not made. Ask for it again after the page.', 'plume' ) ];
					$steps[]                   = $this->refused_step( $observer, $iteration, $tool_name, $tu['input'], $refusal );
					$tool_results[ $tu['id'] ] = $refusal;
					$tools_called[]            = $tool_name;
					continue;
				}
				// Picture names are other people's words: once read, they may only lead to a new page, or to
				// opening a change that is worked out from the person's own words and waits for them.
				$refusal = null;
				if ( 'find_pictures' === $tool_name && $pictures_read ) {
					$refusal = [ 'error' => __( 'Pictures were already looked up for this message. Use what was found.', 'plume' ) ];
				} elseif ( $pictures_read && 'plan_page' !== $tool_name && $this->writes( $tool_name )
					&& ! ( 'plan_update' === $tool_name && $this->tool_executor->opens_page( $tu['input'], $user_id ) ) ) {
					$change_failed = true;
					$refusal       = [ 'error' => __( 'Pictures are only looked up for pages, so after looking for them only a page can be written in the same message. Ask for other changes on their own.', 'plume' ) ];
				}
				if ( null !== $refusal ) {
					$steps[]                   = $this->refused_step( $observer, $iteration, $tool_name, $tu['input'], $refusal );
					$tool_results[ $tu['id'] ] = $refusal;
					$tools_called[]            = $tool_name;
					continue;
				}
				// A page written from another page or a website is a paid request of its own.
				$versioning = 'plan_page' === $tool_name
					&& ( (int) ( $tu['input']['from_page'] ?? 0 ) > 0 || ! empty( $tu['input']['from_address'] ) );
				$input      = $tu['input'];
				// A page is only built from sections written with the rules in front of the model.
				if ( 'plan_page' === $tool_name && ! $versioning && ! $page_rules_read ) {
					unset( $input['sections'] );
				}
				// The live list pairs a start with its end by tool name, which a streamed call announced already.
				$observer->on_step_start( $iteration, $tool_name );
				if ( $versioning && $version_tried ) {
					// So a failed one is not run again.
					$result = [ 'error' => __( 'Only one page can be written from another page or website for each message.', 'plume' ) ];
				} else {
					$version_tried = $version_tried || $versioning;
					$result        = $this->tool_executor->execute( $tool_name, $input, $user_id, $surface, self::latest_request( $context->messages ) );
				}
				if ( 'page_rules' === ( $result['status'] ?? '' ) ) {
					if ( $page_rules_read ) {
						$result = [ 'error' => __( 'The rules for this page were already given. Send its sections.', 'plume' ) ];
					} else {
						$rules_given = true;
					}
				}
				if ( isset( $result['credits_used'] ) ) {
					$credits_accumulated += (int) $result['credits_used'];
					unset( $result['credits_used'] );
				}
				$is_card_status = Content::CARD === ( $result['status'] ?? '' );
				$card           = $is_card_status ? ChatCard::clean( $result['card'] ?? null ) : null;
				if ( null === $card && $is_card_status ) {
					// A card that cannot be shown is a failed call, so the model is told that nothing changed.
					$result = [ 'error' => __( 'The next step could not be shown. Nothing was changed.', 'plume' ) ];
				}
				$step = ChatSteps::entry( $tool_name, $tu['input'], $result );
				$observer->on_step_end( $iteration, $tool_name, $step['ok'], ChatSteps::label( $step['tool'], $step['subject'] ) );
				$steps[] = $step;
				// Refused plans are listed too: the terminal guard must see that a plan tool was called.
				// Fetching the rules is not an attempt at a change.
				if ( 'page_rules' !== ( $result['status'] ?? '' ) ) {
					$tools_called[] = $tool_name;
				}
				$post_action = ChatPostActions::from_tool_result( $tool_name, $result );
				if ( null !== $post_action ) {
					$post_actions[] = $post_action;
				}
				$post_read = ChatPostActions::read_from_tool_result( $tool_name, $result );
				if ( null !== $post_read ) {
					$post_reads[] = $post_read;
				}

				$status        = $result['status'] ?? '';
				$pictures_read = $pictures_read || ( 'find_pictures' === $tool_name && ! isset( $result['error'] ) );
				// A page asked of the post tool is sent on to the page tool, which is not a failed attempt.
				if ( in_array( $tool_name, ToolRegistry::SINGLE_USE_TOOLS, true ) && empty( $result['use_page_tool'] ) && ! in_array( $status, [ 'pending_approval', 'applied', 'page_ready', 'open_page', 'page_rules' ], true ) ) {
					$plan_refused  = true;
					$change_failed = true;
					if ( 0 === $refused_plan_rounds && ! $versioning ) {
						// For the model only: the tool descriptions otherwise tell it not to call again.
						$result['error'] = trim( ( $result['error'] ?? '' ) . ' This change was not staged. If the reason can be corrected, correct it and call the tool once more. Otherwise tell the user why.' );
					}
				}
				if ( 'generate_seo_meta' === $tool_name && isset( $result['error'] ) ) {
					$change_failed = true;
				}
				$tool_results[ $tu['id'] ] = $result;

				if ( null !== $card ) {
					$link_card = $card;
				} elseif ( 'open_page' === $status ) {
					$edit_card  = EditCard::make( (int) $result['post_id'], (string) $result['title'], self::latest_request( $context->messages ) );
					$edit_words = \is_array( $tu['input']['word_changes'] ?? null ) ? $tu['input']['word_changes'] : [];
				} elseif ( 'page_ready' === $status ) {
					$page_card = [
						'id'       => (string) $result['id'],
						'title'    => (string) $result['title'],
						'sections' => (int) $result['sections'],
					];
					if ( isset( $result['from'] ) ) {
						$page_card['from'] = (string) $result['from'];
						$synced_left_out   = 'synced_left_out' === ( $result['note'] ?? '' );

						$shortcodes_left_out = ! empty( $result['shortcodes_left_out'] );
					}
					if ( isset( $result['from_site'] ) ) {
						$page_card['from_site'] = (string) $result['from_site'];
						$first_part_read        = 'first_part_read' === ( $result['note'] ?? '' );
					}
				} elseif ( 'pending_approval' === $status ) {
					$pending_plan = $result;
				} elseif ( 'applied' === $status ) {
					// The site's permission list let the assistant make this change itself:
					// there is no card, and the change shows as a post action on the reply.
					$applied_plan = true;
					if ( ! empty( $result['not_saved'] ) ) {
						$not_saved[] = (string) $result['not_saved'];
					}
				}

				if ( in_array( $status, [ 'pending_approval', 'applied', 'page_ready' ], true ) && ! empty( $tu['input']['analysis'] ) ) {
					$pending_plan_message = \sanitize_textarea_field( $tu['input']['analysis'] );
				}
			}

			if ( $rules_given ) {
				$page_rules_read = true;
				// Fetching the rules takes a step of its own, on top of the usual ones.
				++$max_iterations;
			}

			// The rules were fetched and no page has come of them. A turn that ends on another change
			// now leaves it unwritten, so the person is told.
			$page_owed      = $page_rules_read && null === $page_card;
			$plan_held_back = $plan_held_back || ( $page_owed && ( null !== $pending_plan || null !== $edit_card || null !== $link_card ) );

			// The model never reads a failure from a response that ends the turn, so the person is told.
			$failed_line = $change_failed
				? "\n\n" . __( 'Not every change could be made. Ask for anything missing on its own and I will tell you why.', 'plume' )
				: '';

			// A staged or applied change, or a written page, ends the turn. Its analysis is the reply,
			// with a fixed line for a call that carried none.
			if ( null !== $edit_card ) {
				// Whatever was said while asking for the change is dropped for the fixed line.
				$observer->on_text_reset();
				$edit_post = get_post( $edit_card['id'] );
				$is_open   = $this->tool_executor->is_open_document( (int) $edit_card['id'] );
				$message   = $edit_post && ElementorPage::uses( $edit_post )
					// Stopped before it was prepared.
					? __( 'Nothing has been changed.', 'plume' )
					: __( 'That page is changed in the page editor. Open it below, where your request will be waiting in the box for you to send.', 'plume' );
				if ( $is_open ) {
					// The open post or page: the editor asks for the change itself, with what is on screen.
					$edit_card['post'] = true;
					$message           = $edit_post && 'page' === $edit_post->post_type
						? __( 'You asked for a change to this page. Plume makes it in the editor.', 'plume' )
						: __( 'You asked for a change to this post. Plume makes it in the editor.', 'plume' );
				}
				// Once, for the page the card leads to. Not run again if it fails: the card still works.
				if ( ! $is_open && ! $observer->should_stop() ) {
					$subject = ChatSteps::entry( 'page_change', [], [ 'title' => $edit_card['title'] ] )['subject'];
					$observer->on_step_start( $iteration, 'page_change' );
					$earlier              = EditCard::changes( $context->store->get_messages( $context->conv_id ), $edit_card['id'] );
					$prepared             = ChatChange::prepare( $edit_card['id'], $context->messages, $turn_id, $surface, $edit_words, $earlier );
					$credits_accumulated += $prepared['credits'];
					$observer->on_step_end( $iteration, 'page_change', $prepared['ready'], ChatSteps::label( 'page_change', $subject ) );
					$steps[] = [
						'tool'    => 'page_change',
						'ok'      => $prepared['ready'],
						'subject' => $subject,
					];
					if ( '' !== $prepared['change'] ) {
						$edit_card['change'] = $prepared['change'];
					}
					if ( isset( $prepared['reply'] ) ) {
						$message = $prepared['reply'];
					} elseif ( $prepared['ready'] ) {
						$message = $prepared['replaces']
							? __( 'Here is the change for that page, together with the one you had not applied yet.', 'plume' )
							: __( 'Here is the change for that page.', 'plume' );
					} elseif ( $prepared['replaces'] ) {
						$message = WaitingChange::dropped_message();
					} elseif ( '' !== $prepared['change'] ) {
						// The model's own words stay on the card: they never become part of the chat.
						$message = __( 'That page is changed in the page editor, and nothing has been changed yet. Open the page below to ask again, which uses credits.', 'plume' );
					} elseif ( $prepared['credits'] > 0 ) {
						$message = __( 'That change could not be prepared here. Open the page below, where your request will be waiting in the box. Sending it uses credits again.', 'plume' );
					}
				}
				if ( $plan_held_back ) {
					$message .= "\n\n" . __( 'Only one change can be prepared at a time. Ask me for the rest once you have made this one.', 'plume' );
				}
				$final_response = $response->with_text( $message . $failed_line );
				break;
			}

			if ( null !== $page_card ) {
				$message = '' !== $pending_plan_message
					? $pending_plan_message
					: __( 'Your page is ready. Open it to see it in the WordPress editor.', 'plume' );
				if ( isset( $page_card['from'] ) ) {
					// The chat's model never saw the new words, so what it says about them is not shown.
					/* translators: %s: name of a page. */
					$message = sprintf( __( 'I have written a new version of “%s”. Open it to see it in the editor. The original page stays as it is.', 'plume' ), $page_card['from'] );
					if ( $synced_left_out ) {
						$message .= ' ' . __( 'Its synced sections were not copied.', 'plume' );
					}
					if ( $shortcodes_left_out ) {
						$message .= ' ' . __( 'Text inside shortcodes was not copied.', 'plume' );
					}
				}
				if ( isset( $page_card['from_site'] ) ) {
					// As with a new version: the chat's model never saw the words.
					/* translators: %s: a website's host, such as example.com. */
					$message = sprintf( __( 'I have written a new page from the words on %s. Open it to check it in the editor. Its links and pictures were not copied.', 'plume' ), $page_card['from_site'] );
					if ( $first_part_read ) {
						$message .= ' ' . __( 'That page is long, so only the first part of it was read.', 'plume' );
					}
				}
				if ( $plan_held_back ) {
					$message .= "\n\n" . __( 'Only the page was prepared. Ask me for the rest once you have opened it.', 'plume' );
				}
				$final_response = $response->with_text( $message . $failed_line );
				break;
			}

			if ( null !== $pending_plan ) {
				$message = '' !== $pending_plan_message
					? $pending_plan_message
					: __( "I've prepared the changes for your review.", 'plume' );
				if ( $plan_held_back ) {
					// The turn ends here, so the model never reads the refusal: tell the person, and it reads this next turn.
					$message .= "\n\n" . __( 'Only one change can wait for your review at a time. Once you have approved or dismissed this one, ask me for the rest.', 'plume' );
				}
				$final_response = $response->with_text( $message . $failed_line );
				break;
			}

			if ( $applied_plan ) {
				$message = '' !== $pending_plan_message
					? $pending_plan_message
					: __( "I've made the changes.", 'plume' );
				if ( $page_owed ) {
					$message .= "\n\n" . __( 'The page was not written. Ask me for it on its own.', 'plume' );
				}
				$final_response = $response->with_text( $message . $failed_line );
				break;
			}

			// The card's title is the reply. What the model said while asking is dropped.
			if ( null !== $link_card ) {
				$observer->on_text_reset();
				$message = $link_card['title'];
				if ( $plan_held_back ) {
					$message .= "\n\n" . __( 'Nothing else was prepared. Ask me for the rest once you have finished there.', 'plume' );
				}
				$final_response = $response->with_text( $message . $failed_line );
				break;
			}

			// Counted per response, so two bad calls at once still leave one correction.
			if ( $plan_refused ) {
				++$refused_plan_rounds;
			}

			$messages = ToolExchange::append_tool_exchange( $messages, $provider_slug, $response, $tool_results );
			// The loop continues, so any text already shown was not the reply.
			$observer->on_text_reset();
			$streamed_reply = '';
		}

		if ( $stopped ) {
			// Stopped before replying, or while a plan was being written: no plan is created.
			$reply = $streamed_reply;
			if ( '' === trim( $reply ) ) {
				$reply = __( 'Stopped before replying.', 'plume' );
			}
			// Set: a poll only stops after a first call, and a partial response is kept.
			$base = $stopped_response ?? $last_successful_response;
			// $pending_plan is still null: a plan from a finished iteration ends the
			// loop in that same iteration, so Stop can only cut off a plan in progress.
			$final_response = $base->with_text( $reply );
			$turn_status    = TurnResult::STOPPED;
		}

		if ( null === $final_response ) {
			// $last_successful_response is guaranteed set here: MAX_TOOL_ITERATIONS > 0
			// means the loop body always runs at least once, and reaching this fallback
			// (final_response still null) means no break fired, so every iteration up to
			// and including the last one received a provider response.
			$limit_message  = \__( 'The assistant reached the maximum number of steps without finishing. Please try rephrasing your request or breaking it into smaller tasks.', 'plume' );
			$final_response = $last_successful_response->with_text( $limit_message );
			$turn_status    = TurnResult::STEP_LIMIT;
		}

		[ $final_response, $pending_plan, $turn_status, $guard_actions ] = ( new TerminalStateGuard( $this->tool_executor ) )->guard_terminal_state(
			$context,
			$final_response,
			$pending_plan,
			// A card is something done too, so the guard must not stage a post beside it.
			$applied_plan || null !== $page_card || null !== $edit_card || null !== $link_card,
			$tools_called,
			$tools_full,
			$turn_status
		);
		array_push( $post_actions, ...$guard_actions );
		// A card waiting for the person is the next step, and a turn that stopped short has none.
		if ( TurnResult::COMPLETE === $turn_status && null === $pending_plan && null === $page_card && null === $edit_card && null === $link_card ) {
			array_push( $post_actions, ...$post_reads );
		}

		// A model can end a turn with no words after a tool result. A fixed line that claims
		// nothing replaces the empty bubble, without another paid call.
		if ( TurnResult::COMPLETE === $turn_status && null === $pending_plan && ! $applied_plan && null === $page_card && null === $edit_card && null === $link_card && '' === trim( $final_response->content ) ) {
			$final_response = $final_response->with_text(
				[] === $steps
					? __( 'I had no answer for that. Please try asking in another way.', 'plume' )
					: __( 'I have no more to add after those steps.', 'plume' )
			);
		}

		// Added last, so neither a proposal waiting from the same turn nor the guard can drop it.
		if ( [] !== $not_saved ) {
			$final_response = $final_response->with_text(
				implode( "\n\n", [ rtrim( $final_response->content ), ...array_unique( $not_saved ) ] )
			);
		}

		return new TurnResult(
			final_response:     $final_response,
			pending_plan:       $pending_plan,
			tools_called:       $tools_called,
			post_actions:       $post_actions,
			credits:            $credits_accumulated,
			prompt_tokens:      $prompt_tokens_total,
			completion_tokens:  $completion_tokens_total,
			turn_status:        $turn_status,
			cache_read_tokens:  $cache_read_total,
			cache_write_tokens: $cache_write_total,
			steps:              $steps,
			page_card:          $page_card,
			edit_card:          $edit_card,
			link_card:          $link_card,
			read_others:        $this->tool_executor->has_read_others(),
		);
	}

	/**
	 * What the person typed to start this turn.
	 *
	 * @since NEXT_VERSION
	 * @param array<int, array{role: string, content: string}> $messages History, the new message last.
	 * @return string
	 */
	private static function latest_request( array $messages ): string {
		foreach ( array_reverse( $messages ) as $message ) {
			if ( 'user' === $message['role'] ) {
				return (string) $message['content'];
			}
		}
		return '';
	}

	/**
	 * Show a call that was not run, so its announced row ends and the kept list matches tools_called.
	 *
	 * @since NEXT_VERSION
	 * @param TurnObserver         $observer  Receives the step.
	 * @param int                  $iteration Loop iteration.
	 * @param string               $tool_name Tool.
	 * @param array<string, mixed> $input     Arguments the model sent.
	 * @param array<string, mixed> $refusal   Result given to the model.
	 * @return array{tool: string, ok: bool, subject: string}
	 */
	private function refused_step( TurnObserver $observer, int $iteration, string $tool_name, array $input, array $refusal ): array {
		$step = ChatSteps::entry( $tool_name, $input, $refusal );
		$observer->on_step_start( $iteration, $tool_name );
		$observer->on_step_end( $iteration, $tool_name, false, ChatSteps::label( $tool_name, $step['subject'] ) );

		return $step;
	}

	/**
	 * Whether a tool changes something.
	 *
	 * @since NEXT_VERSION
	 * @param string $tool_name Tool.
	 * @return bool
	 */
	private function writes( string $tool_name ): bool {
		$ability = $this->tool_registry->ability( $tool_name );

		return null !== $ability && ! empty( $ability->get_meta_item( 'plume' )['writes'] );
	}

	/**
	 * Make one streamed provider call, reporting its events to the observer.
	 *
	 * Reply text, and the analysis of plan_post / plan_update while its arguments
	 * stream, go to on_text_delta() and are appended to $streamed_reply. A plan's analysis
	 * replaces any words already shown, as it does in the stored reply.
	 * Any other tool argument is never shown. The returned
	 * response, never the streamed events, decides what the turn does next: for Gemini and
	 * OpenAI a reply with text next to a tool call streams text that the response does not hold.
	 *
	 * @since 2.4.0
	 * @param ProviderInterface $provider       The provider.
	 * @param CompletionRequest $req            The request.
	 * @param TurnObserver      $observer       Receives the events.
	 * @param int               $step           Loop iteration.
	 * @param string            $streamed_reply Text sent since the last text.reset; appended to.
	 * @return CompletionResponse Marked partial when Stop cut the call off.
	 * @throws ProviderException As stream() does.
	 */
	private function stream_call( ProviderInterface $provider, CompletionRequest $req, TurnObserver $observer, int $step, string &$streamed_reply ): CompletionResponse {
		$extractors = [];
		$on_event   = static function ( StreamEvent $event ) use ( $observer, $step, &$streamed_reply, &$extractors ): void {
			switch ( $event->kind ) {
				case StreamEvent::TEXT_DELTA:
					$streamed_reply .= $event->text;
					$observer->on_text_delta( $event->text );
					break;
				case StreamEvent::TOOL_START:
					$field = ToolArgumentTextExtractor::field_for( $event->name );
					if ( null !== $field ) {
						// A plan's analysis becomes the reply, so words shown before it are cleared.
						if ( '' !== $streamed_reply ) {
							$observer->on_text_reset();
							$streamed_reply = '';
						}
						$extractors[ $event->index ] = new ToolArgumentTextExtractor( $field );
					}
					// A call whose name has not arrived yet is announced by on_step_start() once it runs.
					if ( '' !== $event->name ) {
						$observer->on_tool_announced( $step, $event->name );
					}
					break;
				case StreamEvent::TOOL_ARGS_DELTA:
					$extractor = $extractors[ $event->index ] ?? null;
					if ( null === $extractor ) {
						break;
					}
					$text = $extractor->feed( $event->text );
					if ( '' !== $text ) {
						$streamed_reply .= $text;
						$observer->on_text_delta( $text );
					}
					break;
				default:
					break;
			}
		};

		return $provider->stream(
			$req,
			$on_event,
			new StreamControl(
				static fn(): bool => $observer->should_stop(),
				static function () use ( $observer ): void {
					$observer->on_tick();
				}
			)
		);
	}

	/**
	 * The tools to offer on the next call of the turn.
	 *
	 * The full list, until MAX_PLAN_ATTEMPTS responses have held a refused plan call; from
	 * then on without the plan tools, which bounds what a plan that keeps failing can cost.
	 * Data-gathering tools (get_recent_posts, get_post_content, search_posts, get_pages,
	 * get_site_info) are never removed: PR #792 did that and #803 reverted it because it
	 * broke multi-step chains such as get_recent_posts -> get_post_content -> plan_update.
	 *
	 * @since 2.6.0
	 * @param array<int, array<string, mixed>> $tools               Canonical tool list.
	 * @param int                              $refused_plan_rounds Responses so far with a refused plan call.
	 * @return array<int, array<string, mixed>> Filtered tool list.
	 */
	private function offered_tools( array $tools, int $refused_plan_rounds ): array {
		if ( $refused_plan_rounds < self::MAX_PLAN_ATTEMPTS ) {
			return $tools;
		}

		return array_values(
			array_filter(
				$tools,
				static fn( array $t ): bool => ! in_array( $t['name'] ?? '', ToolRegistry::SINGLE_USE_TOOLS, true )
			)
		);
	}
}
