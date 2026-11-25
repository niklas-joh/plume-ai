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
     * A $wpdb stub whose SHOW COLUMNS answers as if `meta` does (or does not) exist.
     */
    private function wpdb_with_meta_column( bool $exists ): object {
        return new class( $exists ) {
            public string $prefix = 'wp_';
            public function __construct( private bool $exists ) {}
            public function prepare( string $sql, ...$args ): string { return $sql; }
            public function get_charset_collate(): string { return ''; }
            public function get_var( string $sql ): ?string { return $this->exists ? 'meta' : null; }
        };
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
        Functions\expect( 'update_option' )->once()->with( Schema::VERSION_OPTION, Schema::DB_VERSION );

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
        Functions\expect( 'update_option' )->never();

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
        Functions\expect( 'update_option' )->once();

        Schema::maybe_upgrade();
        $this->addToAssertionCount( 1 );
    }

    public static function upgrade_contexts(): array {
        return [
            'cron' => [ true, false ],
            'rest' => [ false, true ],
        ];
    }
}
