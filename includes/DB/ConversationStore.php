<?php
/**
 * Data-access layer for conversations and their messages.
 *
 * @package Plume
 */

declare( strict_types=1 );
namespace Plume\DB;

use Plume\Core\PlainText;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Data-access layer for conversations and their messages.
 *
 * Authentication is not enforced here — callers (REST controllers) are
 * responsible for ownership and permission checks before invoking these methods.
 */
class ConversationStore {

	/**
	 * Create a new conversation owned by the current logged-in user.
	 *
	 * @since 1.0.0
	 * @param string   $title   Optional conversation title; sanitised before storage.
	 * @param int|null $post_id Optional WordPress post ID to associate the conversation with.
	 * @return int Inserted conversation row ID, or 0 on failure.
	 */
	public function create( string $title = '', ?int $post_id = null ): int {
		global $wpdb;
		// $wpdb->insert handles its own preparation via format specifiers; no direct SQL involved.
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			Schema::table( 'conversations' ),
			[
				'user_id' => get_current_user_id(),
				'title'   => PlainText::line( $title ),
				'post_id' => $post_id,
			],
			[ '%d', '%s', '%d' ]
		);
		return (int) $wpdb->insert_id;
	}

	/**
	 * Append a message to an existing conversation.
	 *
	 * $role must be 'user' or 'assistant'. $model is empty for user turns.
	 *
	 * The content is stored as given. It is text or Markdown, not HTML, and an HTML filter
	 * here shows up on screen as "&amp;" in place of "&". The messages route sanitises what
	 * a person types, and the chat screens escape or sanitise everything they show.
	 *
	 * @since 1.0.0
	 * @since 2.3.0 Accepts `$meta`; retries without it when that insert fails.
	 * @since 2.4.0 Accepts `$usage`, written only once the usage columns exist.
	 * @since 2.7.0 The content is no longer passed through wp_kses_post().
	 * @param int    $conversation_id The conversation record ID.
	 * @param string $role            Message author: 'user' or 'assistant'.
	 * @param string $content         Message text, already sanitised where a person typed it.
	 * @param string $model           Model slug (e.g. 'claude-opus-4-6'); empty for user turns.
	 * @param int    $tokens          Token count for usage tracking; 0 if unknown.
	 * @param array  $meta            Optional JSON-serialisable data stored with the message
	 *                                (e.g. `post_actions`); nothing is stored when empty.
	 * @param array  $usage           Usage of the turn that produced this reply, summed over its provider
	 *                                calls (so prompt_tokens counts a growing history once per call); empty
	 *                                for user messages. Keys outside Schema::USAGE_COLUMNS are ignored.
	 * @phpstan-param array{prompt_tokens?: int, completion_tokens?: int, cache_read_tokens?: int, cache_write_tokens?: int, credits_charged?: int} $usage
	 * @return int Inserted message row ID, or 0 on failure.
	 */
	public function add_message( int $conversation_id, string $role, string $content, string $model = '', int $tokens = 0, array $meta = [], array $usage = [] ): int {
		global $wpdb;
		$row = [
			'conversation_id' => $conversation_id,
			'role'            => $role,
			'content'         => $content,
			'model'           => sanitize_text_field( $model ),
			'tokens'          => $tokens,
		];
		// Only written when there is something to store, so a plain message never depends on the column.
		if ( ! empty( $meta ) ) {
			$row['meta'] = (string) wp_json_encode( $meta );
		}
		// The recorded version is the primary guard: a site whose upgrade lags or failed
		// saves a plain row instead of attempting an INSERT that is bound to fail.
		if ( ! empty( $usage ) && (int) get_option( Schema::VERSION_OPTION, 0 ) >= Schema::USAGE_COLUMNS_VERSION ) {
			foreach ( Schema::USAGE_COLUMNS as $column ) {
				if ( isset( $usage[ $column ] ) ) {
					$row[ $column ] = absint( $usage[ $column ] );
				}
			}
		}

		$inserted = $this->insert_message_row( $row );
		// Backstop only: the option can run ahead of the table (e.g. an old database restored
		// over a newer plugin). Each pass drops the column group the error names, so the reply
		// is kept and only its usage or its meta is lost. Any other failure is not retried.
		while ( false === $inserted ) {
			$error = (string) $wpdb->last_error;
			if ( false === strpos( $error, 'Unknown column' ) ) {
				return 0;
			}
			$has_usage   = [] !== array_intersect_key( $row, array_flip( Schema::USAGE_COLUMNS ) );
			$names_usage = $has_usage && $this->error_names_column( $error, Schema::USAGE_COLUMNS );
			$names_meta  = isset( $row['meta'] ) && $this->error_names_column( $error, [ 'meta' ] );

			if ( $names_usage || ( $has_usage && ! $names_meta ) ) {
				$row = array_diff_key( $row, array_flip( Schema::USAGE_COLUMNS ) );
				if ( $names_usage ) {
					// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
					\error_log( '[Plume] Saved a reply without its usage columns: the messages table is out of date.' );
				}
			} elseif ( isset( $row['meta'] ) ) {
				// The meta column may be missing too: keep the message (and its usage), lose only the meta.
				unset( $row['meta'] );
			} else {
				return 0;
			}
			$inserted = $this->insert_message_row( $row );
		}
		return (int) $wpdb->insert_id;
	}

	/**
	 * Insert one row into the messages table.
	 *
	 * The format of each column comes from its name, so the row and its formats cannot drift apart.
	 *
	 * @since 2.4.0
	 * @param array<string, int|string> $row Column => value.
	 * @return int|false Rows inserted, or false on failure.
	 */
	private function insert_message_row( array $row ): int|false {
		global $wpdb;
		$format = [];
		foreach ( array_keys( $row ) as $column ) {
			$format[] = in_array( $column, Schema::MESSAGE_TEXT_COLUMNS, true ) ? '%s' : '%d';
		}
		// $wpdb->insert handles its own preparation via format specifiers; no direct SQL involved.
		return $wpdb->insert( Schema::table( 'messages' ), $row, $format ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	}

	/**
	 * Whether a database error is an unknown-column error for one of the given columns.
	 *
	 * Assumes the English MySQL/MariaDB message; on another error language the backstop does
	 * not fire, and the version guard in add_message() is the protection that matters.
	 *
	 * @since 2.4.0
	 * @param string   $error   Value of $wpdb->last_error.
	 * @param string[] $columns Column names to look for.
	 * @return bool
	 */
	private function error_names_column( string $error, array $columns ): bool {
		foreach ( $columns as $column ) {
			if ( 1 === preg_match( "/Unknown column '(?:[^']*\.)?" . preg_quote( $column, '/' ) . "'/", $error ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Fetch one message of a conversation.
	 *
	 * Both ids are in the WHERE clause, so a message is only found in its own conversation.
	 *
	 * @since 2.3.0
	 * @param int $conversation_id Conversation the message belongs to.
	 * @param int $message_id      Message row ID.
	 * @return array<string, mixed>|null Message row, or null if not found.
	 */
	public function get_message( int $conversation_id, int $message_id ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare(
				'SELECT * FROM %i WHERE id = %d AND conversation_id = %d',
				Schema::table( 'messages' ),
				$message_id,
				$conversation_id
			),
			ARRAY_A
		);
		return ! empty( $row ) ? $row : null;
	}

	/**
	 * Replace the meta stored with one message of a conversation.
	 *
	 * @since 2.3.0
	 * @param int   $conversation_id Conversation the message belongs to.
	 * @param int   $message_id      Message row ID.
	 * @param array $meta            JSON-serialisable data; an empty array clears it.
	 * @return bool True on success, false if the DB update failed.
	 */
	public function update_message_meta( int $conversation_id, int $message_id, array $meta ): bool {
		global $wpdb;
		// $wpdb->update handles its own preparation via format specifiers.
		$result = $wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			Schema::table( 'messages' ),
			[ 'meta' => ! empty( $meta ) ? wp_json_encode( $meta ) : null ],
			[
				'id'              => $message_id,
				'conversation_id' => $conversation_id,
			],
			[ '%s' ],
			[ '%d', '%d' ]
		);
		return false !== $result;
	}

	/**
	 * Delete one message from a conversation.
	 *
	 * Both ids are in the WHERE clause, so a message can only be removed from the
	 * conversation it belongs to. An id of 0 (a failed insert) is ignored.
	 *
	 * @since 2.2.0
	 * @param int $conversation_id Conversation the message belongs to.
	 * @param int $message_id      Message row ID, as returned by add_message().
	 * @return void
	 */
	public function delete_message( int $conversation_id, int $message_id ): void {
		if ( $message_id <= 0 ) {
			return;
		}
		global $wpdb;
		// $wpdb->delete handles its own preparation; no direct SQL string involved.
		$wpdb->delete( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			Schema::table( 'messages' ),
			[
				'id'              => $message_id,
				'conversation_id' => $conversation_id,
			],
			[ '%d', '%d' ]
		);
	}

	/**
	 * Retrieve all messages for a conversation in ascending ID order.
	 *
	 * @since 1.0.0
	 * @param int $conversation_id The conversation record ID.
	 * @return array<int, array<string, mixed>> Rows from the messages table; empty array if none.
	 */
	public function get_messages( int $conversation_id ): array {
		global $wpdb;
		$results = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare( 'SELECT * FROM %i WHERE conversation_id = %d ORDER BY id ASC', Schema::table( 'messages' ), $conversation_id ),
			ARRAY_A
		);
		return ! empty( $results ) ? $results : [];
	}

	/**
	 * Record that a chat was just used, and which post it is about.
	 *
	 * A chat belongs to the first post it was about, so a later post never moves it. The
	 * user id is in the WHERE clause, so someone else's chat is never linked or moved.
	 *
	 * @since NEXT_VERSION
	 * @param int $conversation_id The conversation record ID.
	 * @param int $user_id         The person whose chat it is.
	 * @param int $post_id         A post they may read, or one Plume wrote for them; 0 for none.
	 * @return void
	 */
	public function note_activity( int $conversation_id, int $user_id, int $post_id = 0 ): void {
		global $wpdb;
		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare(
				'UPDATE %i SET updated_at = CURRENT_TIMESTAMP, post_id = COALESCE( post_id, NULLIF( %d, 0 ) ) WHERE id = %d AND user_id = %d',
				Schema::table( 'conversations' ),
				$post_id,
				$conversation_id,
				$user_id
			)
		);
	}

	/**
	 * List conversations belonging to a user, newest first.
	 *
	 * @since 1.0.0
	 * @since 2.4.0 Accepts $post_id to list only that post's conversations.
	 * @since NEXT_VERSION Newest means last used, see note_activity().
	 * @param int $user_id WordPress user ID.
	 * @param int $limit   Maximum rows to return; defaults to 50.
	 * @param int $post_id Only conversations about this post; 0 lists all.
	 * @return array<int, array<string, mixed>> Conversation rows; empty array if none.
	 */
	public function list_for_user( int $user_id, int $limit = 50, int $post_id = 0 ): array {
		global $wpdb;
		if ( $post_id > 0 ) {
			// Rows written in the same second need id as a stable tie-break.
			$sql = $wpdb->prepare(
				'SELECT * FROM %i WHERE user_id = %d AND post_id = %d ORDER BY updated_at DESC, id DESC LIMIT %d',
				Schema::table( 'conversations' ),
				$user_id,
				$post_id,
				$limit
			);
		} else {
			$sql = $wpdb->prepare(
				'SELECT * FROM %i WHERE user_id = %d ORDER BY updated_at DESC, id DESC LIMIT %d',
				Schema::table( 'conversations' ),
				$user_id,
				$limit
			);
		}
		$results = $wpdb->get_results( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- $sql is prepared above.
		return ! empty( $results ) ? $results : [];
	}

	/**
	 * One page of the ids of every conversation a user owns, oldest first.
	 *
	 * @since NEXT_VERSION
	 * @param int $user_id WordPress user ID.
	 * @param int $limit   Maximum ids to return.
	 * @param int $offset  Rows to skip.
	 * @return int[]
	 */
	public function ids_for_user( int $user_id, int $limit, int $offset = 0 ): array {
		global $wpdb;
		$ids = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare(
				'SELECT id FROM %i WHERE user_id = %d ORDER BY id ASC LIMIT %d OFFSET %d',
				Schema::table( 'conversations' ),
				$user_id,
				$limit,
				$offset
			)
		);
		return array_map( 'intval', $ids );
	}

	/**
	 * Fetch a single conversation row by ID.
	 *
	 * @since 1.0.0
	 * @param int $conversation_id The conversation record ID.
	 * @return array<string, mixed>|null Conversation row, or null if not found.
	 */
	public function get_conversation( int $conversation_id ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', Schema::table( 'conversations' ), $conversation_id ),
			ARRAY_A
		);
		return ! empty( $row ) ? $row : null;
	}

	/**
	 * Delete a conversation and all its messages.
	 *
	 * Messages are deleted before the conversation row to respect the logical
	 * foreign-key relationship (no DB constraint enforces this ordering).
	 *
	 * @since 1.0.0
	 * @since NEXT_VERSION Returns whether it worked.
	 * @param int $conversation_id The conversation record ID.
	 * @return bool False when the database refused.
	 */
	public function delete( int $conversation_id ): bool {
		global $wpdb;
		// $wpdb->delete handles its own preparation; no direct SQL string involved.
		$wpdb->delete( Schema::table( 'messages' ), [ 'conversation_id' => $conversation_id ], [ '%d' ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return false !== $wpdb->delete( Schema::table( 'conversations' ), [ 'id' => $conversation_id ], [ '%d' ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	}

	/**
	 * Update the title of an existing conversation.
	 *
	 * @since 1.0.0
	 * @param int    $conversation_id The conversation record ID.
	 * @param string $title           New title text; sanitised before storage.
	 * @return bool True on success, false if the DB update failed.
	 */
	public function update_title( int $conversation_id, string $title ): bool {
		global $wpdb;
		// $wpdb->update handles its own preparation via format specifiers.
		$result = $wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			Schema::table( 'conversations' ),
			[ 'title' => PlainText::line( $title ) ],
			[ 'id' => $conversation_id ],
			[ '%s' ],
			[ '%d' ]
		);
		return false !== $result;
	}
}
