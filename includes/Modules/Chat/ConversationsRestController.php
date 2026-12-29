<?php
/**
 * REST controller for stored chat conversations.
 *
 * @package Plume
 */

declare( strict_types=1 );
namespace Plume\Modules\Chat;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Plume\Admin\ChatPage;
use Plume\Content\PostState;
use Plume\PageEdit\EditCard;
use Plume\PageMake\PageList;
use Plume\PageMake\PageMaker;
use Plume\Core\PlainText;
use Plume\Core\RestApi;
use Plume\Providers\ModelLabels;

/**
 * REST controller for stored conversations and what waits for review in them.
 *
 * Routes:
 *   GET    /plume/v1/chat-screen                     : what a chat screen starts from
 *   GET    /plume/v1/conversations                   — list conversations
 *   POST   /plume/v1/conversations                   — create conversation
 *   GET    /plume/v1/conversations/{id}/messages     — get messages
 *   GET    /plume/v1/conversations/{id}/pending-plan — the plan awaiting approval
 *   PATCH  /plume/v1/conversations/{id}              — update conversation title
 *   DELETE /plume/v1/conversations/{id}              — delete conversation
 *
 * Sending a message is ChatRestController's route. All routes require the edit_posts
 * capability except delete, which also allows manage_options to delete any conversation.
 *
 * @since 2.7.0
 */
class ConversationsRestController {

	use ChatRestAccess;

	/**
	 * Register the conversation REST routes.
	 *
	 * @since 2.7.0
	 * @return void
	 */
	public function register_routes(): void {
		$can_write = RestApi::require_cap( 'edit_posts' );

		// What the chat in the editor starts from: the data printed on Plume's own screen.
		RestApi::register(
			'/chat-screen',
			$can_write,
			[
				'methods'  => \WP_REST_Server::READABLE,
				'callback' => [ $this, 'get_chat_screen' ],
			]
		);

		RestApi::register(
			'/conversations',
			$can_write,
			[
				[
					'methods'  => \WP_REST_Server::READABLE,
					'callback' => [ $this, 'list_conversations' ],
					// No sanitize_callback: core then validates type and minimum and returns 400 on bad input.
					'args'     => [
						'post_id' => [
							'type'    => 'integer',
							'default' => 0,
							'minimum' => 0,
						],
					],
				],
				[
					'methods'  => \WP_REST_Server::CREATABLE,
					'callback' => [ $this, 'create_conversation' ],
					'args'     => [
						'title'   => [
							'type'    => 'string',
							'default' => '',
						],
						'post_id' => [
							'type'    => 'integer',
							'default' => 0,
						],
					],
				],
			]
		);

		RestApi::register(
			'/conversations/(?P<id>\d+)/messages',
			$can_write,
			[
				[
					'methods'  => \WP_REST_Server::READABLE,
					'callback' => [ $this, 'get_messages' ],
				],
			]
		);

		RestApi::register(
			'/conversations/(?P<id>\d+)/pending-plan',
			$can_write,
			[
				'methods'  => \WP_REST_Server::READABLE,
				'callback' => [ $this, 'get_pending_plan' ],
			]
		);

		RestApi::register(
			'/conversations/(?P<id>\d+)',
			$can_write,
			[
				[
					'methods'  => 'PATCH',
					'callback' => [ $this, 'update_conversation' ],
					'args'     => [
						'title' => [
							'type'              => 'string',
							'required'          => true,
							'sanitize_callback' => [ PlainText::class, 'line' ],
							'maxLength'         => 100,
						],
					],
				],
				[
					'methods'  => \WP_REST_Server::DELETABLE,
					'callback' => [ $this, 'delete_conversation' ],
				],
			]
		);
	}

	/**
	 * Return what a chat screen starts from, for a chat drawn outside Plume's own screen.
	 *
	 * The editor asks only once its chat is on screen, in a request of its own, because working
	 * out who answers can wait on a remote service and the post must not.
	 *
	 * @since NEXT_VERSION
	 * @return \WP_REST_Response
	 */
	public function get_chat_screen(): \WP_REST_Response {
		return rest_ensure_response( ChatPage::chat_data() );
	}

	/**
	 * Return the current user's conversations, optionally only those for one post.
	 *
	 * @since 1.0.0
	 * @since 2.4.0 Filters by post_id when given.
	 * @since NEXT_VERSION Each row carries the post it is about.
	 * @param \WP_REST_Request $request Incoming REST request; optional `post_id`.
	 * @return \WP_REST_Response
	 */
	public function list_conversations( \WP_REST_Request $request ): \WP_REST_Response {
		$store         = $this->make_store();
		$conversations = $store->list_for_user( get_current_user_id(), 50, absint( $request->get_param( 'post_id' ) ) );
		$response      = array_map(
			fn( $c ) => [
				'id'         => (int) $c['id'],
				'title'      => $c['title'],
				'updated_at' => $c['updated_at'],
				'post_id'    => (int) ( $c['post_id'] ?? 0 ),
			],
			$conversations
		);
		return rest_ensure_response( $response );
	}

	/**
	 * Create a new conversation for the current user.
	 *
	 * @since 1.0.0
	 * @param \WP_REST_Request $request Incoming REST request.
	 * @return \WP_REST_Response 201 on success; 500 if the row could not be inserted.
	 */
	public function create_conversation( \WP_REST_Request $request ): \WP_REST_Response {
		$store         = $this->make_store();
		$post_id_param = $request->get_param( 'post_id' );
		$id            = $store->create(
			$request->get_param( 'title' ),
			! empty( $post_id_param ) ? (int) $post_id_param : null
		);
		if ( 0 === $id ) {
			return new \WP_REST_Response( [ 'message' => __( 'Failed to create conversation.', 'plume' ) ], 500 );
		}
		$conversation = $store->get_conversation( $id );
		if ( null === $conversation ) {
			return new \WP_REST_Response( [ 'message' => __( 'Failed to retrieve conversation.', 'plume' ) ], 500 );
		}
		return new \WP_REST_Response(
			[
				'id'         => (int) $conversation['id'],
				'title'      => $conversation['title'],
				'updated_at' => $conversation['updated_at'],
			],
			201
		);
	}

	/**
	 * Return all messages for the given conversation.
	 *
	 * @since 1.0.0
	 * @since 2.3.0 Assistant rows carry post_actions, rebuilt from the stored meta for
	 *                     the current user; the raw meta column is never returned.
	 * @since 2.6.0 Assistant rows carry steps (tool calls with labels), rebuilt from the stored meta.
	 * @since NEXT_VERSION User rows carry the request_id they were sent with, if any.
	 * @param \WP_REST_Request $request Incoming REST request; must contain 'id' route parameter.
	 * @return \WP_REST_Response 200 with the conversation's messages; 403 if the conversation
	 *                           is not owned by the caller.
	 */
	public function get_messages( \WP_REST_Request $request ): \WP_REST_Response {
		$conv_id = (int) $request->get_param( 'id' );
		$user_id = \get_current_user_id();
		$store   = $this->make_store();

		$conv = $store->get_conversation( $conv_id );
		if ( ! $conv || $user_id !== (int) $conv['user_id'] ) {
			return new \WP_REST_Response( [ 'message' => __( 'Forbidden.', 'plume' ) ], 403 );
		}

		$state = new PostState( $user_id );
		$rows  = $store->get_messages( $conv_id );
		// One query for the revisions the "See what changed" links point at.
		\_prime_post_caches( ChatPostActions::revision_ids( $rows ), false, false );
		$messages = array_map(
			static function ( $message ) use ( $user_id, $state ) {
				// Reply rows carry the provider's own model id (possibly a dated snapshot);
				// add a readable name beside it. Kept after the ownership check above.
				if ( isset( $message['model'] ) ) {
					$message['model_label'] = ModelLabels::for_id( (string) $message['model'] );
				}
				if ( array_key_exists( 'meta', $message ) ) {
					// Lets a browser that lost its connection find what it sent.
					$request_id = ChatRestController::request_id_of( $message );
					if ( 'user' === ( $message['role'] ?? '' ) && '' !== $request_id ) {
						$message['request_id'] = $request_id;
					}
					$quote = SelectedPart::of( $message );
					if ( 'user' === ( $message['role'] ?? '' ) && '' !== $quote ) {
						$message['quote'] = $quote;
					}
					// Stored as {action, post_id} only: links and titles are rebuilt for this reader.
					if ( 'assistant' === ( $message['role'] ?? '' ) ) {
						$message['post_actions'] = ChatPostActions::hydrate( ChatPostActions::from_meta( $message['meta'] ), $user_id, $state );
						// Labels are built now, in the reader's language; only tool, outcome and subject are stored.
						$message['steps'] = ChatSteps::hydrate( ChatSteps::from_meta( $message['meta'] ) );
						if ( TurnPersister::is_unfinished( $message['meta'] ) ) {
							$message[ TurnPersister::UNFINISHED_KEY ] = true;
						}
						$page_card = PageMaker::card_from_meta( $message['meta'] );
						if ( null !== $page_card ) {
							$message['page_card'] = $page_card;
						}
						$edit_card = EditCard::from_meta( $message['meta'] );
						if ( null !== $edit_card ) {
							$message['edit_card'] = $edit_card;
						}
						$link_card = ChatCard::from_meta( $message['meta'] );
						if ( null !== $link_card ) {
							$message[ ChatCard::META_KEY ] = $link_card;
						}
					}
					unset( $message['meta'] );
				}
				return $message;
			},
			$rows
		);

		return rest_ensure_response( $messages );
	}

	/**
	 * Return the plan this conversation is currently awaiting approval on, if any.
	 *
	 * Lets a reloaded page (or another device) re-open the review drawer. Reads
	 * the conversation→plan pointer set in send_message, then the plan transient
	 * itself; returns null and clears a stale pointer when the plan has been
	 * executed, dismissed, or has expired.
	 *
	 * @since 1.12.0
	 * @param \WP_REST_Request $request Incoming REST request with conversation 'id'.
	 * @return \WP_REST_Response Body is `{ pending_plan: object|null }`.
	 */
	public function get_pending_plan( \WP_REST_Request $request ): \WP_REST_Response {
		$conv_id = (int) $request->get_param( 'id' );
		$user_id = \get_current_user_id();

		$conv = $this->make_store()->get_conversation( $conv_id );
		if ( ! $conv || $user_id !== (int) $conv['user_id'] ) {
			return new \WP_REST_Response( [ 'pending_plan' => null ], 403 );
		}

		$pointer_key = TurnPersister::conv_pending_plan_key( $user_id, $conv_id );
		$plan_id     = \get_transient( $pointer_key );
		if ( false === $plan_id ) {
			return rest_ensure_response( [ 'pending_plan' => null ] );
		}

		$plan = \get_transient( \Plume\Tools\ToolExecutor::plan_transient_key( $user_id, (string) $plan_id ) );
		if ( false === $plan ) {
			// Plan executed, dismissed, or expired — drop the stale pointer.
			\delete_transient( $pointer_key );
			return rest_ensure_response( [ 'pending_plan' => null ] );
		}

		return rest_ensure_response( [ 'pending_plan' => $plan ] );
	}

	/**
	 * Update the title of a conversation owned by the current user.
	 *
	 * @since 1.0.0
	 * @param \WP_REST_Request $request Incoming REST request; must contain 'id' and 'title' parameters.
	 * @return \WP_REST_Response|\WP_Error 200 on success; 404 if not found; 403 if forbidden; 500 on DB failure.
	 */
	public function update_conversation( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$store   = $this->make_store();
		$conv_id = (int) $request->get_param( 'id' );
		$conv    = $store->get_conversation( $conv_id );

		if ( ! $conv ) {
			return new \WP_Error( 'not_found', __( 'Not found.', 'plume' ), [ 'status' => 404 ] );
		}
		if ( get_current_user_id() !== (int) $conv['user_id'] ) {
			return new \WP_Error( 'forbidden', __( 'You cannot update this conversation.', 'plume' ), [ 'status' => 403 ] );
		}

		// Sanitise explicitly: the route schema runs sanitize_callback in production,
		// but unit tests bypass the schema, so a second call here ensures correctness.
		$updated = $store->update_title( $conv_id, PlainText::line( $request->get_param( 'title' ) ) );
		if ( ! $updated ) {
			return new \WP_Error( 'db_error', __( 'Failed to update conversation.', 'plume' ), [ 'status' => 500 ] );
		}
		return rest_ensure_response( [ 'updated' => true ] );
	}

	/**
	 * Delete a conversation owned by the current user (or any conversation for admins).
	 *
	 * @since 1.0.0
	 * @param \WP_REST_Request $request Incoming REST request; must contain 'id' route parameter.
	 * @return \WP_REST_Response|\WP_Error 200 on success; 404 if not found; 403 if forbidden.
	 */
	public function delete_conversation( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$store   = $this->make_store();
		$conv_id = (int) $request->get_param( 'id' );
		$conv    = $store->get_conversation( $conv_id );

		if ( ! $conv ) {
			return new \WP_Error( 'not_found', __( 'Not found.', 'plume' ), [ 'status' => 404 ] );
		}
		if ( get_current_user_id() !== (int) $conv['user_id'] && ! current_user_can( 'manage_options' ) ) {
			return new \WP_Error( 'forbidden', __( 'You cannot delete this conversation.', 'plume' ), [ 'status' => 403 ] );
		}

		$store->delete( $conv_id );

		// Whatever was waiting for review in this chat goes with it.
		$owner   = (int) $conv['user_id'];
		$pointer = TurnPersister::conv_pending_plan_key( $owner, $conv_id );
		$plan_id = \get_transient( $pointer );
		if ( is_string( $plan_id ) && '' !== $plan_id ) {
			\delete_transient( \Plume\Tools\ToolExecutor::plan_transient_key( $owner, $plan_id ) );
			\delete_transient( $pointer );
		}

		PageList::drop_conversation( (int) $conv['user_id'], $conv_id );
		return rest_ensure_response( [ 'deleted' => true ] );
	}
}
