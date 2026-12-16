<?php
declare( strict_types=1 );

namespace Plume\Tests\Unit\DB;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Plume\DB\Schema;
use PHPUnit\Framework\TestCase;

class SchemaTest extends TestCase {

    protected function setUp(): void    { parent::setUp(); Monkey\setUp(); }
    protected function tearDown(): void { Monkey\tearDown(); parent::tearDown(); }

    public function test_get_conversations_table_name(): void {
        global $wpdb;
        $wpdb         = new \stdClass();
        $wpdb->prefix = 'wp_';
        $this->assertSame( 'wp_plume_conversations', Schema::table( 'conversations' ) );
    }

    public function test_table_name_with_custom_prefix(): void {
        global $wpdb;
        $wpdb         = new \stdClass();
        $wpdb->prefix = 'mysite_';
        $this->assertSame( 'mysite_plume_conversations', Schema::table( 'conversations' ) );
    }

    public function test_unknown_table_throws_exception(): void {
        global $wpdb;
        $wpdb         = new \stdClass();
        $wpdb->prefix = 'wp_';
        $this->expectException( \InvalidArgumentException::class );
        Schema::table( 'nonexistent_table' );
    }

    public function test_usage_log_table_no_longer_exists(): void {
        global $wpdb;
        $wpdb         = new \stdClass();
        $wpdb->prefix = 'wp_';
        $this->expectException( \InvalidArgumentException::class );
        Schema::table( 'usage_log' );
    }

    /**
     * A $wpdb stub whose SHOW COLUMNS answers as if the messages columns do (or do not) exist.
     *
     * @param bool     $exists  Whether every column exists.
     * @param string[] $missing Columns that are missing even when $exists is true.
     */
    private function wpdb_with_meta_column( bool $exists, array $missing = [] ): object {
        return new class( $exists, $missing ) {
            public string $prefix = 'wp_';
            /** Runs of create_tables(), i.e. dbDelta attempts: `meta` is always the first column checked. */
            public int $column_checks = 0;
            /** @var string[] Every column looked up, in order. */
            public array $looked_up = [];
            private string $column = '';
            public function __construct( public bool $exists, public array $missing = [] ) {}
            public function prepare( string $sql, ...$args ): string {
                // SHOW COLUMNS FROM %i LIKE %s: the column is the second argument.
                $this->column = (string) ( $args[1] ?? '' );
                return $sql;
            }
            public function get_charset_collate(): string { return ''; }
            public function get_var( string $sql ): ?string {
                $this->looked_up[] = $this->column;
                if ( 'meta' === $this->column ) {
                    ++$this->column_checks;
                }
                return $this->exists && ! in_array( $this->column, $this->missing, true ) ? $this->column : null;
            }
        };
    }

    /**
     * Back get/set/delete_transient with an array, so a test can expire the retry wait.
     *
     * @param array $store Transient values by key.
     */
    private function transients( array &$store ): void {
        Functions\when( 'get_transient' )->alias( static function ( $key ) use ( &$store ) {
            return $store[ $key ] ?? false;
        } );
        Functions\when( 'set_transient' )->alias( static function ( $key, $value ) use ( &$store ) {
            $store[ $key ] = $value;
            return true;
        } );
        Functions\when( 'delete_transient' )->alias( static function ( $key ) use ( &$store ) {
            unset( $store[ $key ] );
            return true;
        } );
    }

    /** Admin context unless a test says otherwise. */
    private function in_context( bool $admin = true, bool $cron = false, bool $rest = false ): void {
        Functions\when( 'is_admin' )->justReturn( $admin );
        Functions\when( 'wp_doing_cron' )->justReturn( $cron );
        Functions\when( 'did_action' )->alias( static fn( $hook ) => $rest && 'rest_api_init' === $hook ? 1 : 0 );
    }

    /**
     * Sites updated without re-activation get the new column, and the version is recorded.
     *
     * @since NEXT_VERSION
     */
    public function test_maybe_upgrade_runs_dbdelta_when_the_tables_are_older(): void {
        global $wpdb;
        $wpdb = $this->wpdb_with_meta_column( true );
        $this->in_context();
        Functions\when( 'get_option' )->justReturn( 1 );
        Functions\when( 'get_transient' )->justReturn( false );
        Functions\expect( 'update_option' )->once()->with( Schema::VERSION_OPTION, Schema::DB_VERSION );
        // A successful upgrade clears any retry wait left by an earlier failure.
        Functions\expect( 'delete_transient' )->once()->with( Schema::RETRY_TRANSIENT );
        Functions\expect( 'set_transient' )->never();

        Schema::maybe_upgrade();
        $this->addToAssertionCount( 1 );
    }

    /**
     * If dbDelta could not add the column, the version is not recorded, so the next
     * request tries again instead of every reply with meta failing for good.
     *
     * @since NEXT_VERSION
     */
    public function test_the_version_is_not_recorded_when_the_column_is_missing(): void {
        global $wpdb;
        $wpdb = $this->wpdb_with_meta_column( false );
        $this->in_context();
        Functions\when( 'get_option' )->justReturn( 1 );
        Functions\when( 'get_transient' )->justReturn( false );
        Functions\expect( 'update_option' )->never();
        Functions\expect( 'set_transient' )->once()->with( Schema::RETRY_TRANSIENT, 1, HOUR_IN_SECONDS );

        Schema::maybe_upgrade();
        $this->addToAssertionCount( 1 );
    }

    /**
     * Current sites pay one option read per request and nothing else.
     *
     * @since NEXT_VERSION
     */
    public function test_maybe_upgrade_skips_current_tables(): void {
        $this->in_context();
        Functions\when( 'get_option' )->justReturn( (string) Schema::DB_VERSION );
        // Still a single option read: the retry transient is never looked at.
        Functions\expect( 'get_transient' )->never();
        Functions\expect( 'update_option' )->never();

        Schema::maybe_upgrade();
        $this->addToAssertionCount( 1 );
    }

    /**
     * A front-end visitor's request never runs the ALTER, nor even reads the option.
     *
     * @since NEXT_VERSION
     */
    public function test_maybe_upgrade_does_nothing_on_the_front_end(): void {
        $this->in_context( false );
        Functions\expect( 'get_option' )->never();
        Functions\expect( 'update_option' )->never();

        Schema::maybe_upgrade();
        $this->addToAssertionCount( 1 );
    }

    /**
     * REST and cron requests upgrade too (REST from the rest_api_init hook).
     *
     * @since NEXT_VERSION
     * @dataProvider upgrade_contexts
     */
    public function test_maybe_upgrade_runs_for_rest_and_cron( bool $cron, bool $rest ): void {
        global $wpdb;
        $wpdb = $this->wpdb_with_meta_column( true );
        $this->in_context( false, $cron, $rest );
        Functions\when( 'get_option' )->justReturn( 0 );
        Functions\when( 'get_transient' )->justReturn( false );
        Functions\when( 'delete_transient' )->justReturn( true );
        Functions\expect( 'update_option' )->once();

        Schema::maybe_upgrade();
        $this->addToAssertionCount( 1 );
    }

    /**
     * After a failed attempt, a second call in the same hour does not run dbDelta again;
     * once the wait expires it retries, and success clears the wait.
     *
     * @since NEXT_VERSION
     */
    public function test_a_failed_upgrade_waits_an_hour_before_retrying(): void {
        global $wpdb;
        $wpdb  = $this->wpdb_with_meta_column( false );
        $store = [];
        $this->transients( $store );
        $this->in_context();
        Functions\when( 'get_option' )->justReturn( 1 );
        Functions\when( 'update_option' )->justReturn( true );

        Schema::maybe_upgrade();
        $this->assertSame( 1, $wpdb->column_checks, 'The first attempt runs dbDelta.' );
        $this->assertArrayHasKey( Schema::RETRY_TRANSIENT, $store );

        Schema::maybe_upgrade();
        $this->assertSame( 1, $wpdb->column_checks, 'No second attempt within the hour.' );

        // The hour passes; meanwhile the privilege problem was fixed.
        unset( $store[ Schema::RETRY_TRANSIENT ] );
        $wpdb->exists = true;

        Schema::maybe_upgrade();
        $this->assertSame( 2, $wpdb->column_checks, 'It retries after the wait expires.' );
        $this->assertArrayNotHasKey( Schema::RETRY_TRANSIENT, $store, 'Success clears the wait.' );
    }

    /**
     * The usage column list is the single source of truth: five names, credits last, and
     * no cost_usd (nothing can fill it, and dbDelta cannot drop a column later).
     *
     * @since NEXT_VERSION
     */
    public function test_the_usage_columns_are_defined_once_and_the_version_is_five(): void {
        $this->assertSame( 5, Schema::DB_VERSION );
        $this->assertSame( 3, Schema::USAGE_COLUMNS_VERSION );
        $this->assertSame(
            [ 'prompt_tokens', 'completion_tokens', 'cache_read_tokens', 'cache_write_tokens', 'credits_charged' ],
            Schema::USAGE_COLUMNS
        );
    }

    /**
     * A site at version 2 is upgraded and the version recorded once every column is present.
     *
     * @since NEXT_VERSION
     */
    public function test_maybe_upgrade_from_version_two_checks_every_usage_column(): void {
        global $wpdb;
        $wpdb = $this->wpdb_with_meta_column( true );
        $this->in_context();
        Functions\when( 'get_option' )->justReturn( 2 );
        Functions\when( 'get_transient' )->justReturn( false );
        Functions\when( 'delete_transient' )->justReturn( true );
        Functions\expect( 'update_option' )->once()->with( Schema::VERSION_OPTION, 5 );

        Schema::maybe_upgrade();

        $this->assertSame(
            // Then one column of each run table, which shows dbDelta created it, then the proposal columns version 5 adds.
            [ 'meta', 'prompt_tokens', 'completion_tokens', 'cache_read_tokens', 'cache_write_tokens', 'credits_charged', 'status', 'status', 'context', 'result', 'error_code', 'decided_by', 'decided_at' ],
            $wpdb->looked_up
        );
    }

    /**
     * If any one usage column is missing after dbDelta, the version is not recorded and
     * the hourly retry is set, so the version guard in ConversationStore keeps holding.
     *
     * @since NEXT_VERSION
     * @dataProvider usage_columns
     */
    public function test_the_version_is_not_recorded_when_one_usage_column_is_missing( string $missing ): void {
        global $wpdb;
        $wpdb = $this->wpdb_with_meta_column( true, [ $missing ] );
        $this->in_context();
        Functions\when( 'get_option' )->justReturn( 2 );
        Functions\when( 'get_transient' )->justReturn( false );
        Functions\expect( 'update_option' )->never();
        Functions\expect( 'set_transient' )->once()->with( Schema::RETRY_TRANSIENT, 1, HOUR_IN_SECONDS );

        Schema::maybe_upgrade();
        $this->assertContains( $missing, $wpdb->looked_up );
    }

    /**
     * The run tables are named once, so uninstall and drop_tables() cannot miss them, and a
     * missing run table stops the version being recorded.
     *
     * @since NEXT_VERSION
     */
    public function test_the_run_tables_are_known_and_their_absence_blocks_the_version(): void {
        global $wpdb;
        $wpdb = $this->wpdb_with_meta_column( true, [ 'status' ] );
        $this->in_context();
        Functions\when( 'get_option' )->justReturn( 3 );
        Functions\when( 'get_transient' )->justReturn( false );
        Functions\expect( 'update_option' )->never();
        Functions\expect( 'set_transient' )->once()->with( Schema::RETRY_TRANSIENT, 1, HOUR_IN_SECONDS );

        $this->assertSame( 'wp_plume_runs', Schema::table( 'runs' ) );
        $this->assertSame( 'wp_plume_proposals', Schema::table( 'proposals' ) );

        Schema::maybe_upgrade();
    }

    public static function usage_columns(): array {
        return array_combine(
            Schema::USAGE_COLUMNS,
            array_map( static fn( string $column ): array => [ $column ], Schema::USAGE_COLUMNS )
        );
    }

    public static function upgrade_contexts(): array {
        return [
            'cron' => [ true, false ],
            'rest' => [ false, true ],
        ];
    }
}
