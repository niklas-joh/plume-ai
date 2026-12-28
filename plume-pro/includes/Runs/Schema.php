<?php
/**
 * The tables background runs and their proposals are stored in.
 *
 * @package Plume\Pro
 */

declare( strict_types=1 );

namespace Plume\Pro\Runs;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Creates `plume_runs` and `plume_proposals`.
 *
 * The names and columns are the ones Plume AI 2.5 created, so a site keeps its history when the screens move
 * here. A new column needs DB_VERSION raised and the column added to the check in create_tables().
 *
 * @since 2.6.0
 */
final class Schema {

	/**
	 * Version of the tables. Raise it when a column or key changes.
	 *
	 * @since 2.6.0
	 */
	public const DB_VERSION = 1;

	/**
	 * Option that records the version the tables were last brought to.
	 *
	 * @since 2.6.0
	 */
	public const VERSION_OPTION = 'plume_pro_db_version';

	/**
	 * Option that holds the time before which the tables are not looked for again.
	 *
	 * @since NEXT_VERSION
	 */
	public const CHECK_AFTER_OPTION = 'plume_pro_db_check_after';

	/**
	 * Transient set for an hour after the tables could not be created.
	 *
	 * @since NEXT_VERSION
	 */
	private const RETRY_TRANSIENT = 'plume_pro_db_retry';

	/**
	 * The tables, by logical name.
	 *
	 * @since 2.6.0
	 * @var array<string,string>
	 */
	private const TABLES = [
		'runs'      => 'plume_runs',
		'proposals' => 'plume_proposals',
	];

	/**
	 * A table's full name on this site.
	 *
	 * @since 2.6.0
	 * @param string $name `runs` or `proposals`.
	 * @return string
	 * @throws \InvalidArgumentException For any other name.
	 */
	public static function table( string $name ): string {
		global $wpdb;
		if ( ! isset( self::TABLES[ $name ] ) ) {
			throw new \InvalidArgumentException( "Unknown table: {$name}" ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}
		return $wpdb->prefix . self::TABLES[ $name ];
	}

	/**
	 * Whether both tables are there.
	 *
	 * @since 2.6.0
	 * @return bool
	 */
	public static function exists(): bool {
		global $wpdb;
		foreach ( array_keys( self::TABLES ) as $name ) {
			$table = self::table( $name );
			if ( $table !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				return false;
			}
		}
		return true;
	}

	/**
	 * Create or update the tables on admin, cron and REST requests, so a visitor never pays for it.
	 *
	 * Tables at the current version are looked for once an hour, which is enough to bring back ones
	 * that have gone missing, for example after a partial restore. A failed attempt is also left
	 * for an hour.
	 *
	 * @since 2.6.0
	 * @since NEXT_VERSION Looks for the tables once an hour, not on every request.
	 * @return void
	 */
	public static function maybe_upgrade(): void {
		if ( ! is_admin() && ! wp_doing_cron() && ! did_action( 'rest_api_init' ) ) {
			return;
		}
		$current = (int) get_option( self::VERSION_OPTION, 0 ) >= self::DB_VERSION;
		if ( $current && time() < (int) get_option( self::CHECK_AFTER_OPTION, 0 ) ) {
			return;
		}
		if ( get_transient( self::RETRY_TRANSIENT ) ) {
			return;
		}
		if ( ! ( $current && self::exists() ) && ! self::create_tables() ) {
			set_transient( self::RETRY_TRANSIENT, 1, HOUR_IN_SECONDS );
			return;
		}
		update_option( self::CHECK_AFTER_OPTION, time() + HOUR_IN_SECONDS, true );
	}

	/**
	 * Create the tables with dbDelta() and record the version once they are there.
	 *
	 * @since 2.6.0
	 * @return bool Whether they are current.
	 */
	public static function create_tables(): bool {
		global $wpdb;
		$charset = $wpdb->get_charset_collate();
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		// A background run: one execution of a skill for a named user, with a credit budget. Not a
		// chat streaming turn (Plume AI's Rest\RunControl). Statuses are VARCHAR so a new one needs no migration.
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

		// dbDelta reports no failure (e.g. no ALTER privilege). Recording the version without the tables or
		// the later columns would stop every retry.
		if ( ! self::exists() ) {
			return false;
		}
		foreach ( [ 'context', 'result', 'error_code', 'decided_by', 'decided_at' ] as $column ) {
			$found = $wpdb->get_var( $wpdb->prepare( 'SHOW COLUMNS FROM %i LIKE %s', self::table( 'proposals' ), $column ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			if ( null === $found || '' === $found ) {
				return false;
			}
		}
		update_option( self::VERSION_OPTION, self::DB_VERSION );
		return true;
	}
}
