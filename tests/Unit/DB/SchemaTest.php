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
     * Sites updated without re-activation get the new column, and the version is recorded.
     *
     * @since NEXT_VERSION
     */
    public function test_maybe_upgrade_runs_dbdelta_when_the_tables_are_older(): void {
        global $wpdb;
        $wpdb = \Plume\Tests\Helpers\WpdbStubFactory::create();
        Functions\when( 'get_option' )->justReturn( 1 );
        Functions\expect( 'update_option' )->once()->with( Schema::VERSION_OPTION, Schema::DB_VERSION );

        Schema::maybe_upgrade();
        $this->addToAssertionCount( 1 );
    }

    /**
     * Current sites pay one option read per request and nothing else.
     *
     * @since NEXT_VERSION
     */
    public function test_maybe_upgrade_skips_current_tables(): void {
        Functions\when( 'get_option' )->justReturn( (string) Schema::DB_VERSION );
        Functions\expect( 'update_option' )->never();

        Schema::maybe_upgrade();
        $this->addToAssertionCount( 1 );
    }
}
