<?php
/**
 * Integration test for the DB version 3 upgrade (messages usage columns).
 *
 * This class holds DDL tests only. ALTER TABLE commits implicitly in MySQL, even on the
 * temporary tables the WordPress test suite uses, so the test transaction cannot roll
 * anything back. tearDown() therefore cleans up explicitly and restores the columns, so no
 * later test class sees a table in the version 2 shape.
 *
 * @package Plume\Tests\Integration\DB
 */

declare( strict_types=1 );

namespace Plume\Tests\Integration\DB;

use Plume\DB\Schema;

/**
 * Upgrading a version 2 messages table adds the usage columns and nothing else.
 *
 * @since NEXT_VERSION
 */
class SchemaUpgradeTest extends \WP_UnitTestCase {

	/**
	 * Conversation row the test inserted.
	 *
	 * @var int
	 */
	private int $conversation_id = 0;

	/**
	 * Legacy assistant row (saved before the usage columns existed).
	 *
	 * @var int
	 */
	private int $legacy_message_id = 0;

	/**
	 * Build the version 2 shape: the tables exist, the usage columns do not.
	 *
	 * @return void
	 */
	public function setUp(): void {
		parent::setUp();
		global $wpdb;

		// The tables are created lazily, so they may not exist yet.
		Schema::create_tables();

		$messages = Schema::table( 'messages' );
		$drops    = implode( ', ', array_map( static fn( string $column ): string => "DROP COLUMN {$column}", Schema::USAGE_COLUMNS ) );
		$wpdb->query( "ALTER TABLE {$messages} {$drops}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$wpdb->insert( Schema::table( 'conversations' ), [ 'user_id' => 1, 'title' => 'Legacy' ], [ '%d', '%s' ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$this->conversation_id = (int) $wpdb->insert_id;
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$messages,
			[
				'conversation_id' => $this->conversation_id,
				'role'            => 'assistant',
				'content'         => 'Saved before the upgrade',
				'model'           => 'claude-3-5-sonnet',
				'tokens'          => 15,
			],
			[ '%d', '%s', '%s', '%s', '%d' ]
		);
		$this->legacy_message_id = (int) $wpdb->insert_id;

		update_option( Schema::VERSION_OPTION, 2 );
		delete_transient( Schema::RETRY_TRANSIENT );
	}

	/**
	 * Clean up explicitly, in order, then restore the columns for later test classes.
	 *
	 * @return void
	 */
	public function tearDown(): void {
		global $wpdb;

		$wpdb->delete( Schema::table( 'messages' ), [ 'id' => $this->legacy_message_id ], [ '%d' ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->delete( Schema::table( 'conversations' ), [ 'id' => $this->conversation_id ], [ '%d' ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		delete_option( Schema::VERSION_OPTION );
		delete_transient( Schema::RETRY_TRANSIENT );
		Schema::create_tables();
		set_current_screen( 'front' );

		parent::tearDown();
	}

	/**
	 * The first admin request after the update adds the five columns and records the current version.
	 * Existing rows are not rewritten and read NULL in every new column.
	 *
	 * @return void
	 */
	public function test_the_upgrade_adds_nullable_usage_columns_and_leaves_old_rows_alone(): void {
		set_current_screen( 'dashboard' );

		Schema::maybe_upgrade();

		foreach ( Schema::USAGE_COLUMNS as $column ) {
			$definition = $this->column_definition( $column );
			$this->assertNotNull( $definition, "Column {$column} must exist after the upgrade." );
			$this->assertStringContainsString( 'int', strtolower( $definition['Type'] ), "{$column} is an integer." );
			$this->assertStringContainsString( 'unsigned', strtolower( $definition['Type'] ), "{$column} is unsigned." );
			$this->assertSame( 'YES', $definition['Null'], "{$column} is nullable." );
			$this->assertNull( $definition['Default'], "{$column} defaults to NULL." );
		}

		$row = $this->legacy_row();
		foreach ( Schema::USAGE_COLUMNS as $column ) {
			$this->assertNull( $row[ $column ], "The legacy row reads NULL in {$column}: no backfill." );
		}
		$this->assertSame( 'assistant', $row['role'] );
		$this->assertSame( 'Saved before the upgrade', $row['content'] );
		$this->assertSame( 'claude-3-5-sonnet', $row['model'] );
		$this->assertSame( '15', (string) $row['tokens'] );
		$this->assertNull( $row['meta'] );

		$this->assertSame( Schema::DB_VERSION, (int) get_option( Schema::VERSION_OPTION ) );
	}

	/**
	 * Running the upgrade again, or re-activating, changes nothing and does not fail.
	 *
	 * @return void
	 */
	public function test_the_upgrade_is_idempotent(): void {
		set_current_screen( 'dashboard' );

		Schema::maybe_upgrade();
		Schema::maybe_upgrade();
		$this->assertTrue( Schema::create_tables() );
		$this->assertTrue( Schema::create_tables() );

		foreach ( Schema::USAGE_COLUMNS as $column ) {
			$this->assertNotNull( $this->column_definition( $column ), "Column {$column} is still there." );
		}
		$this->assertSame( Schema::DB_VERSION, (int) get_option( Schema::VERSION_OPTION ) );
	}

	/**
	 * SHOW COLUMNS output for one messages column.
	 *
	 * @param string $column Column name.
	 * @return array<string, mixed>|null Field, Type, Null, Key, Default, Extra; null if absent.
	 */
	private function column_definition( string $column ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SHOW COLUMNS FROM %i LIKE %s', Schema::table( 'messages' ), $column ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return is_array( $row ) ? $row : null;
	}

	/**
	 * The legacy message row as stored.
	 *
	 * @return array<string, mixed>
	 */
	private function legacy_row(): array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', Schema::table( 'messages' ), $this->legacy_message_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$this->assertIsArray( $row );
		return $row;
	}
}
