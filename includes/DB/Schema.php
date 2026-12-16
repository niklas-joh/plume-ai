<?php
/**
 * Manages the plugin's custom database tables via dbDelta.
 *
 * @package Plume
 */

declare( strict_types=1 );
namespace Plume\DB;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Manages the plugin's custom database tables.
 *
 * All table names are prefixed with $wpdb->prefix and the plugin-specific
 * 'plume_' prefix to avoid collisions with other plugins.
 */
class Schema {

	private const PREFIX = 'plume_';

	/**
	 * Version of the table definitions below. Bump it whenever create_tables() changes,
	 * so maybe_upgrade() re-runs dbDelta on sites that updated without re-activating.
	 *
	 * 2: messages.meta (JSON, e.g. the post actions a reply carries).
	 * 3: messages usage columns (prompt_tokens, completion_tokens, cache_read_tokens, cache_write_tokens, credits_charged).
	 * 4: the background run tables, plume_runs and plume_proposals.
	 * 5: proposals record who decided and what came of it (context, result, decided_by, decided_at, error_code), plus the keys retention reads.
	 *
	 * @since 2.3.0
	 * @since 2.4.0 Version 3 adds the messages usage columns.
	 * @since NEXT_VERSION Version 4 adds the background run tables.
	 * @since NEXT_VERSION Version 5 adds the proposal decision columns and the retention keys.
	 */
	public const DB_VERSION = 5;

	/**
	 * First DB_VERSION whose messages table has the usage columns.
	 *
	 * @since 2.4.0
	 */
	public const USAGE_COLUMNS_VERSION = 3;

	/**
	 * Usage columns on the messages table, in definition order.
	 *
	 * Counts only, never content. NULL on user rows and on rows saved before DB_VERSION 3.
	 * Each value is summed over every provider call of a turn. On the managed route the Worker
	 * normalises every provider, so prompt_tokens is uncached input for all of them and
	 * cache_read_tokens can be non-zero for OpenAI and Gemini as well as Claude. On BYOK,
	 * Claude behaves the same; OpenAI, Gemini and Ollama store the provider's raw prompt figure
	 * and 0 for both cache columns. credits_charged is the Worker's charge and 0 on BYOK.
	 * A reply stopped mid-stream stores estimated figures, so these columns are a record for
	 * diagnosis and never a billing ledger.
	 *
	 * @since 2.4.0
	 */
	public const USAGE_COLUMNS = [ 'prompt_tokens', 'completion_tokens', 'cache_read_tokens', 'cache_write_tokens', 'credits_charged' ];

	/**
	 * Text (string) columns on the messages table; all others are integers.
	 *
	 * Used by ConversationStore to derive $wpdb format specifiers so the list
	 * cannot drift from the schema definition above.
	 *
	 * @since 2.4.0
	 */
	public const MESSAGE_TEXT_COLUMNS = [ 'role', 'content', 'model', 'meta' ];

	/**
	 * Option holding the DB_VERSION the tables were last created or upgraded with.
	 *
	 * @since 2.3.0
	 */
	public const VERSION_OPTION = 'plume_db_version';

	/**
	 * Transient set while a failed upgrade waits before maybe_upgrade() tries again.
	 *
	 * @since 2.3.0
	 */
	public const RETRY_TRANSIENT = 'plume_db_upgrade_retry';

	private const TABLES = [
		'conversations' => 'conversations',
		'messages'      => 'messages',
		'runs'          => 'runs',
		'proposals'     => 'proposals',
	];

	/**
	 * Resolve a logical table name to its fully-qualified database table name.
	 *
	 * @since 1.0.0
	 * @param string $name Logical name: 'conversations', 'messages', 'runs' or 'proposals'.
	 * @throws \InvalidArgumentException If $name is not a known table identifier.
	 * @return string Fully-qualified table name including WordPress and plugin prefixes.
	 */
	public static function table( string $name ): string {
		global $wpdb;
		if ( ! isset( self::TABLES[ $name ] ) ) {
			throw new \InvalidArgumentException( "Unknown table: {$name}" ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}
		return $wpdb->prefix . self::PREFIX . self::TABLES[ $name ];
	}

	/**
	 * Run on plugin activation via dbDelta(), and by maybe_upgrade().
	 *
	 * @since 1.0.0
	 * @since 2.3.0 Adds messages.meta and records DB_VERSION; returns whether the tables are current.
	 * @since 2.4.0 Adds the messages usage columns.
	 * @since NEXT_VERSION Adds the background run tables.
	 * @return bool True when the tables match DB_VERSION (and it was recorded).
	 */
	public static function create_tables(): bool {
		global $wpdb;
		$charset = $wpdb->get_charset_collate();
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$conversations = self::table( 'conversations' );
		dbDelta(
			"CREATE TABLE {$conversations} (
            id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            created_at DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            user_id    BIGINT UNSIGNED NOT NULL,
            title      VARCHAR(255)             DEFAULT NULL,
            post_id    BIGINT UNSIGNED          DEFAULT NULL,
            PRIMARY KEY (id),
            KEY user_id (user_id)
        ) {$charset};"
		);

		$messages = self::table( 'messages' );
		dbDelta(
			"CREATE TABLE {$messages} (
            id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            conversation_id BIGINT UNSIGNED NOT NULL,
            created_at      DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
            role            ENUM('user','assistant') NOT NULL,
            content         LONGTEXT        NOT NULL,
            model           VARCHAR(100)             DEFAULT NULL,
            tokens          INT UNSIGNED             DEFAULT NULL,
            meta            LONGTEXT                 NULL,
            prompt_tokens      INT UNSIGNED             DEFAULT NULL,
            completion_tokens  INT UNSIGNED             DEFAULT NULL,
            cache_read_tokens  INT UNSIGNED             DEFAULT NULL,
            cache_write_tokens INT UNSIGNED             DEFAULT NULL,
            credits_charged    INT UNSIGNED             DEFAULT NULL,
            PRIMARY KEY (id),
            KEY conversation_id (conversation_id)
        ) {$charset};"
		);

		// A background run: one execution of a skill for a named user, with a credit budget. Not a
		// chat streaming turn (Rest\RunControl). Statuses are VARCHAR so a new one needs no migration.
		$runs = self::table( 'runs' );
		dbDelta(
			"CREATE TABLE {$runs} (
            id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            skill        VARCHAR(64)     NOT NULL,
            trigger_type VARCHAR(20)     NOT NULL DEFAULT 'now',
            trigger_ref  VARCHAR(100)    NOT NULL DEFAULT '',
            user_id      BIGINT UNSIGNED NOT NULL,
            status       VARCHAR(20)     NOT NULL DEFAULT 'queued',
            tainted      TINYINT(1)      NOT NULL DEFAULT 0,
            budget       INT UNSIGNED    NOT NULL DEFAULT 0,
            spent        INT UNSIGNED    NOT NULL DEFAULT 0,
            steps        INT UNSIGNED    NOT NULL DEFAULT 0,
            state        LONGTEXT                 NULL,
            error_code   VARCHAR(40)     NOT NULL DEFAULT '',
            summary      TEXT                     NULL,
            created_at   DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
            started_at   DATETIME                 NULL DEFAULT NULL,
            finished_at  DATETIME                 NULL DEFAULT NULL,
            PRIMARY KEY  (id),
            KEY status (status),
            KEY user_id (user_id),
            KEY finished_at (finished_at)
        ) {$charset};"
		);

		// A change a run wants to make. It waits here until a person decides; nothing in this
		// table has been applied to the site.
		$proposals = self::table( 'proposals' );
		dbDelta(
			"CREATE TABLE {$proposals} (
            id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            run_id     BIGINT UNSIGNED NOT NULL,
            tool       VARCHAR(64)     NOT NULL,
            args       LONGTEXT        NOT NULL,
            summary    TEXT                     NULL,
            context    LONGTEXT                 NULL,
            status     VARCHAR(20)     NOT NULL DEFAULT 'waiting',
            result     TEXT                     NULL,
            error_code VARCHAR(40)     NOT NULL DEFAULT '',
            decided_by BIGINT UNSIGNED NOT NULL DEFAULT 0,
            decided_at DATETIME                 NULL DEFAULT NULL,
            created_at DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY  (id),
            KEY run_id (run_id),
            KEY status_created (status, created_at),
            KEY decided_at (decided_at)
        ) {$charset};"
		);

		// dbDelta reports no failure (e.g. no ALTER privilege). Recording the version without
		// the columns would stop every retry, so maybe_upgrade() tries again next time.
		foreach ( [ 'meta', ...self::USAGE_COLUMNS ] as $column ) {
			if ( ! self::has_column( 'messages', $column ) ) {
				return false;
			}
		}
		// The same for the run tables: one column each shows the table was created.
		foreach ( [ 'runs', 'proposals' ] as $table ) {
			if ( ! self::has_column( $table, 'status' ) ) {
				return false;
			}
		}
		// Version 5 adds columns to a table that already exists, which dbDelta can fail to alter.
		foreach ( [ 'context', 'result', 'error_code', 'decided_by', 'decided_at' ] as $column ) {
			if ( ! self::has_column( 'proposals', $column ) ) {
				return false;
			}
		}
		update_option( self::VERSION_OPTION, self::DB_VERSION );
		return true;
	}

	/**
	 * Whether a plugin table has the given column.
	 *
	 * @since 2.3.0
	 * @param string $name   Logical table name, see table().
	 * @param string $column Column name.
	 * @return bool
	 */
	private static function has_column( string $name, string $column ): bool {
		global $wpdb;
		// Schema introspection right after dbDelta: caching would defeat the check.
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW COLUMNS FROM %i LIKE %s', self::table( $name ), $column ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return null !== $found && '' !== $found;
	}

	/**
	 * Bring the tables up to DB_VERSION on sites updated without re-activation.
	 *
	 * Plugin updates do not fire the activation hook, so new columns would otherwise
	 * never be added. Hooked on init (admin and cron requests) and on rest_api_init
	 * (REST_REQUEST is not defined yet on init), so a front-end visitor's request never
	 * runs the ALTER. When current it costs one autoloaded option read. After a failed
	 * attempt (the column is still missing) it waits an hour before trying again, so a
	 * site without the ALTER privilege does not run dbDelta on every admin request.
	 *
	 * @since 2.3.0
	 * @return void
	 */
	public static function maybe_upgrade(): void {
		if ( ! is_admin() && ! wp_doing_cron() && ! did_action( 'rest_api_init' ) ) {
			return;
		}
		if ( (int) get_option( self::VERSION_OPTION, 0 ) >= self::DB_VERSION ) {
			return;
		}
		if ( false !== get_transient( self::RETRY_TRANSIENT ) ) {
			return;
		}
		if ( self::create_tables() ) {
			delete_transient( self::RETRY_TRANSIENT );
			return;
		}
		set_transient( self::RETRY_TRANSIENT, 1, HOUR_IN_SECONDS );
	}

	/**
	 * Drop all plugin tables.
	 *
	 * Called on plugin uninstall from uninstall.php.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public static function drop_tables(): void {
		global $wpdb;
		foreach ( array_keys( self::TABLES ) as $name ) {
			$table = self::table( $name );
			// Table identifiers cannot be bound via prepare(); $table is from the TABLES whitelist above.
			$wpdb->query( "DROP TABLE IF EXISTS {$table}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		}
	}
}
