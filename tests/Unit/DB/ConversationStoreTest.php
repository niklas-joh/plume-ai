<?php
namespace Plume\Tests\Unit\DB;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Plume\DB\ConversationStore;
use Plume\DB\Schema;
use PHPUnit\Framework\TestCase;

/**
 * Minimal wpdb stub that supports insert().
 */
class FakeWpdb {
    public string $prefix    = 'wp_';
    public int    $insert_id = 0;

    /** @var array<int, array{0: string, 1: array}> Recorded delete() calls. */
    public array $deleted = [];

    public function delete( string $table, array $where, array $format = [] ): int {
        $this->deleted[] = [ $table, $where ];
        return 1;
    }

    /** @var array<int, array{0: array, 1: array}> Recorded insert() data and formats. */
    public array $inserted = [];

    /** @var array<int, array{0: array, 1: array}> Recorded update() data and where clauses. */
    public array $updated = [];

    /** When true, an insert that writes `meta` fails, as when the column is missing. */
    public bool $meta_column_missing = false;

    /** When true, an insert that writes any usage column fails, as when the upgrade has not run. */
    public bool $usage_columns_missing = false;

    /** Message of the last failed insert, as $wpdb->last_error holds it; empty after a success. */
    public string $last_error = '';

    public function insert( string $table, array $data, array $format = [] ): int|false {
        $this->inserted[]  = [ $data, $format ];
        $this->last_error = '';
        if ( $this->usage_columns_missing && [] !== array_intersect_key( $data, array_flip( Schema::USAGE_COLUMNS ) ) ) {
            $this->last_error = "Unknown column 'prompt_tokens' in 'field list'";
            return false;
        }
        if ( $this->meta_column_missing && isset( $data['meta'] ) ) {
            $this->last_error = "Unknown column 'meta' in 'field list'";
            return false;
        }
        return 1;
    }

    public function update( string $table, array $data, array $where, array $format = [], array $where_format = [] ): int {
        $this->updated[] = [ $data, $where ];
        return 1;
    }

    /** @var array<int, array{0: string, 1: array}> Recorded prepare() queries and args. */
    public array $prepared = [];

    /** @var array<int, array<string, mixed>> Rows returned by get_results(). */
    public array $results = [];

    public function prepare( string $query, ...$args ): string {
        $this->prepared[] = [ $query, $args ];
        return $query;
    }

    public function get_results( string $query, string $output = 'OBJECT' ): array {
        return $this->results;
    }
}

class ConversationStoreTest extends TestCase {

    protected function setUp(): void    { parent::setUp(); Monkey\setUp(); }
    protected function tearDown(): void { Monkey\tearDown(); parent::tearDown(); }

    public function test_create_returns_integer_id(): void {
        global $wpdb;
        $fake            = new FakeWpdb();
        $fake->insert_id = 42;
        $wpdb            = $fake;

        Functions\when( 'get_current_user_id' )->justReturn( 1 );
        Functions\when( 'sanitize_text_field' )->alias( fn( $v ) => $v );

        $store = new ConversationStore();
        $id    = $store->create( 'Test conversation', 5 );
        $this->assertSame( 42, $id );
    }

    public function test_add_message_returns_integer(): void {
        global $wpdb;
        $fake            = new FakeWpdb();
        $fake->insert_id = 99;
        $wpdb            = $fake;

        Functions\when( 'wp_kses_post' )->alias( fn( $v ) => $v );
        Functions\when( 'sanitize_text_field' )->alias( fn( $v ) => $v );

        $store = new ConversationStore();
        $id    = $store->add_message( 42, 'user', 'Hello', 'gpt-4o', 10 );
        $this->assertSame( 99, $id );
    }

    /**
     * A message is deleted only together with its conversation id, so a caller
     * can never remove a message from someone else's conversation by id alone.
     *
     * @since NEXT_VERSION
     */
    public function test_delete_message_scopes_the_delete_to_its_conversation(): void {
        global $wpdb;
        $fake = new FakeWpdb();
        $wpdb = $fake;

        ( new ConversationStore() )->delete_message( 42, 99 );

        $this->assertCount( 1, $fake->deleted );
        $this->assertSame( [ 'id' => 99, 'conversation_id' => 42 ], $fake->deleted[0][1] );
    }

    /**
     * An id of 0 (a failed insert) deletes nothing.
     *
     * @since NEXT_VERSION
     */
    public function test_delete_message_ignores_an_empty_id(): void {
        global $wpdb;
        $fake = new FakeWpdb();
        $wpdb = $fake;

        ( new ConversationStore() )->delete_message( 42, 0 );

        $this->assertCount( 0, $fake->deleted );
    }

    /**
     * Plain messages never write the meta column, so they do not depend on it.
     *
     * @since NEXT_VERSION
     */
    public function test_add_message_stores_meta_only_when_given(): void {
        global $wpdb;
        $fake = new FakeWpdb();
        $wpdb = $fake;
        Functions\when( 'wp_kses_post' )->returnArg();
        Functions\when( 'sanitize_text_field' )->returnArg();
        Functions\when( 'wp_json_encode' )->alias( fn( $v ) => json_encode( $v ) );

        $store = new ConversationStore();
        $store->add_message( 42, 'assistant', 'Hi' );
        $store->add_message( 42, 'assistant', 'Done', '', 0, [ 'post_actions' => [ [ 'action' => 'seo_applied', 'post_id' => 7 ] ] ] );

        $this->assertArrayNotHasKey( 'meta', $fake->inserted[0][0] );
        $this->assertCount( 5, $fake->inserted[0][1] );
        $this->assertSame( '{"post_actions":[{"action":"seo_applied","post_id":7}]}', $fake->inserted[1][0]['meta'] );
        $this->assertCount( 6, $fake->inserted[1][1] );
    }

    /**
     * Meta is updated only within the message's own conversation; empty meta clears it.
     *
     * @since NEXT_VERSION
     */
    public function test_update_message_meta_scopes_to_the_conversation(): void {
        global $wpdb;
        $fake = new FakeWpdb();
        $wpdb = $fake;
        Functions\when( 'wp_json_encode' )->alias( fn( $v ) => json_encode( $v ) );

        $store = new ConversationStore();
        $this->assertTrue( $store->update_message_meta( 42, 17, [ 'post_actions' => [] ] ) );
        $store->update_message_meta( 42, 17, [] );

        $this->assertSame( [ 'id' => 17, 'conversation_id' => 42 ], $fake->updated[0][1] );
        $this->assertSame( '{"post_actions":[]}', $fake->updated[0][0]['meta'] );
        $this->assertNull( $fake->updated[1][0]['meta'] );
    }

    /**
     * A reply is never lost because its meta could not be stored.
     *
     * @since NEXT_VERSION
     */
    public function test_add_message_retries_without_meta_when_the_insert_fails(): void {
        global $wpdb;
        $fake                      = new FakeWpdb();
        $fake->insert_id           = 55;
        $fake->meta_column_missing = true;
        $wpdb                      = $fake;
        Functions\when( 'wp_kses_post' )->returnArg();
        Functions\when( 'sanitize_text_field' )->returnArg();
        Functions\when( 'wp_json_encode' )->alias( fn( $v ) => json_encode( $v ) );

        $id = ( new ConversationStore() )->add_message( 42, 'assistant', 'Done', '', 0, [ 'post_actions' => [ [ 'action' => 'seo_applied', 'post_id' => 7 ] ] ] );

        $this->assertSame( 55, $id );
        $this->assertCount( 2, $fake->inserted );
        $this->assertArrayNotHasKey( 'meta', $fake->inserted[1][0] );
        $this->assertCount( 5, $fake->inserted[1][1] );
    }

    /**
     * A failed insert without meta is not retried and reports 0.
     *
     * @since NEXT_VERSION
     */
    public function test_add_message_returns_zero_when_a_plain_insert_fails(): void {
        global $wpdb;
        $wpdb = new class() extends FakeWpdb {
            public function insert( string $table, array $data, array $format = [] ): int|false {
                $this->inserted[] = [ $data, $format ];
                return false;
            }
        };
        Functions\when( 'wp_kses_post' )->returnArg();
        Functions\when( 'sanitize_text_field' )->returnArg();

        $this->assertSame( 0, ( new ConversationStore() )->add_message( 42, 'user', 'Hi' ) );
        $this->assertCount( 1, $wpdb->inserted );
    }

    /**
     * Run a callback while capturing what error_log() writes, without redefining the function.
     *
     * @param callable $callback Code that may log.
     * @return string What was logged.
     */
    private function capture_error_log( callable $callback ): string {
        $file = tempnam( sys_get_temp_dir(), 'plume-log' );
        $prev = ini_set( 'error_log', $file );
        try {
            $callback();
        } finally {
            ini_set( 'error_log', (string) $prev );
        }
        $logged = (string) file_get_contents( $file );
        unlink( $file );
        return $logged;
    }

    /** Sanitising stubs and the recorded DB version every add_message() test with usage needs. */
    private function stub_message_functions( int $db_version = 3 ): void {
        Functions\when( 'wp_kses_post' )->returnArg();
        Functions\when( 'sanitize_text_field' )->returnArg();
        Functions\when( 'wp_json_encode' )->alias( fn( $v ) => json_encode( $v ) );
        Functions\when( 'absint' )->alias( fn( $v ) => abs( (int) $v ) );
        Functions\when( 'get_option' )->justReturn( $db_version );
    }

    /**
     * Once the usage columns exist, a reply carries all five, each written as an integer.
     *
     * @since NEXT_VERSION
     */
    public function test_add_message_writes_the_usage_columns_at_version_three(): void {
        global $wpdb;
        $wpdb = new FakeWpdb();
        $this->stub_message_functions();

        $usage = [
            'prompt_tokens'      => 120,
            'completion_tokens'  => 30,
            'cache_read_tokens'  => 400,
            'cache_write_tokens' => 50,
            'credits_charged'    => 10,
        ];
        ( new ConversationStore() )->add_message( 42, 'assistant', 'Hi', 'claude', 150, [], $usage );

        [ $data, $format ] = $wpdb->inserted[0];
        foreach ( $usage as $column => $value ) {
            $this->assertSame( $value, $data[ $column ] );
        }
        $this->assertSame( 150, $data['tokens'], 'tokens keeps its meaning.' );
        $this->assertSame( [ '%d', '%s', '%s', '%s', '%d', '%d', '%d', '%d', '%d', '%d' ], $format );
        $this->assertCount( 1, $wpdb->inserted );
    }

    /**
     * A site whose upgrade lags saves a plain row: no failed INSERT, no lost reply.
     *
     * @since NEXT_VERSION
     * @dataProvider lagging_versions
     */
    public function test_add_message_skips_the_usage_below_version_three( int $db_version ): void {
        global $wpdb;
        $wpdb = new FakeWpdb();
        $this->stub_message_functions( $db_version );

        ( new ConversationStore() )->add_message( 42, 'assistant', 'Hi', '', 10, [], [ 'prompt_tokens' => 4, 'credits_charged' => 1 ] );

        $this->assertCount( 1, $wpdb->inserted );
        $this->assertSame( [ 'conversation_id', 'role', 'content', 'model', 'tokens' ], array_keys( $wpdb->inserted[0][0] ) );
        $this->assertCount( 5, $wpdb->inserted[0][1] );
    }

    public static function lagging_versions(): array {
        return [
            'version two'    => [ 2 ],
            'option missing' => [ 0 ],
        ];
    }

    /**
     * Only the five known names are written, as absint() integers, and only those present.
     *
     * @since NEXT_VERSION
     */
    public function test_add_message_allowlists_and_coerces_the_usage(): void {
        global $wpdb;
        $wpdb = new FakeWpdb();
        $this->stub_message_functions();

        ( new ConversationStore() )->add_message(
            42,
            'assistant',
            'Hi',
            '',
            0,
            [],
            [
                'prompt_tokens'     => '25',
                'completion_tokens' => -3,
                'cost_usd'          => 0.5,
                'id'                => 999,
            ]
        );

        $data = $wpdb->inserted[0][0];
        $this->assertSame( 25, $data['prompt_tokens'] );
        $this->assertSame( 3, $data['completion_tokens'] );
        $this->assertArrayNotHasKey( 'cost_usd', $data );
        $this->assertArrayNotHasKey( 'id', $data );
        $this->assertArrayNotHasKey( 'cache_read_tokens', $data );
        $this->assertArrayNotHasKey( 'credits_charged', $data );
    }

    /**
     * Zero is a value, not an absence: a BYOK turn stores credits_charged = 0.
     *
     * @since NEXT_VERSION
     */
    public function test_add_message_stores_zero_usage_values(): void {
        global $wpdb;
        $wpdb = new FakeWpdb();
        $this->stub_message_functions();

        ( new ConversationStore() )->add_message( 42, 'assistant', 'Hi', '', 0, [], [ 'credits_charged' => 0, 'cache_read_tokens' => 0 ] );

        $this->assertSame( 0, $wpdb->inserted[0][0]['credits_charged'] );
        $this->assertSame( 0, $wpdb->inserted[0][0]['cache_read_tokens'] );
    }

    /**
     * Backstop: the option says 3 but the table lacks the columns. The reply is kept with its
     * meta, only the usage is lost, and the log line says why.
     *
     * @since NEXT_VERSION
     */
    public function test_add_message_retries_without_usage_and_keeps_meta(): void {
        global $wpdb;
        $fake                        = new FakeWpdb();
        $fake->insert_id             = 61;
        $fake->usage_columns_missing = true;
        $wpdb                        = $fake;
        $this->stub_message_functions();

        $id     = 0;
        $logged = $this->capture_error_log(
            function () use ( &$id ): void {
                $id = ( new ConversationStore() )->add_message( 42, 'assistant', 'Done', '', 9, [ 'post_actions' => [ [ 'action' => 'seo_applied', 'post_id' => 7 ] ] ], [ 'prompt_tokens' => 5, 'credits_charged' => 2 ] );
            }
        );

        $this->assertSame( 61, $id );
        $this->assertCount( 2, $fake->inserted );
        $this->assertArrayHasKey( 'meta', $fake->inserted[1][0] );
        $this->assertArrayNotHasKey( 'prompt_tokens', $fake->inserted[1][0] );
        $this->assertArrayNotHasKey( 'credits_charged', $fake->inserted[1][0] );
        $this->assertSame( 1, substr_count( $logged, '[Plume] Saved a reply without its usage columns: the messages table is out of date.' ) );
    }

    /**
     * When only meta is missing, the usage is kept and nothing is logged about usage columns.
     *
     * @since NEXT_VERSION
     */
    public function test_add_message_drops_only_meta_when_only_meta_is_missing(): void {
        global $wpdb;
        $fake                      = new FakeWpdb();
        $fake->insert_id           = 62;
        $fake->meta_column_missing = true;
        $wpdb                      = $fake;
        $this->stub_message_functions();

        $id     = 0;
        $logged = $this->capture_error_log(
            function () use ( &$id ): void {
                $id = ( new ConversationStore() )->add_message( 42, 'assistant', 'Done', '', 9, [ 'post_actions' => [ [ 'action' => 'seo_applied', 'post_id' => 7 ] ] ], [ 'prompt_tokens' => 5 ] );
            }
        );

        $this->assertSame( 62, $id );
        $this->assertCount( 2, $fake->inserted );
        $this->assertArrayNotHasKey( 'meta', $fake->inserted[1][0] );
        $this->assertSame( 5, $fake->inserted[1][0]['prompt_tokens'] );
        $this->assertStringNotContainsString( 'usage columns', $logged );
    }

    /**
     * Usage and meta both missing: the third attempt is the plain row, and the reply survives.
     *
     * @since NEXT_VERSION
     */
    public function test_add_message_falls_back_to_a_plain_row_when_usage_and_meta_are_missing(): void {
        global $wpdb;
        $fake                        = new FakeWpdb();
        $fake->insert_id             = 63;
        $fake->usage_columns_missing = true;
        $fake->meta_column_missing   = true;
        $wpdb                        = $fake;
        $this->stub_message_functions();

        $id = 0;
        $this->capture_error_log(
            function () use ( &$id ): void {
                $id = ( new ConversationStore() )->add_message( 42, 'assistant', 'Done', '', 9, [ 'post_actions' => [ [ 'action' => 'seo_applied', 'post_id' => 7 ] ] ], [ 'prompt_tokens' => 5 ] );
            }
        );

        $this->assertSame( 63, $id );
        $this->assertCount( 3, $fake->inserted );
        $this->assertSame( [ 'conversation_id', 'role', 'content', 'model', 'tokens' ], array_keys( $fake->inserted[2][0] ) );
    }

    /**
     * Only an unknown-column error is retried: a deadlock or a full disk is reported as it is.
     *
     * @since NEXT_VERSION
     */
    public function test_add_message_does_not_retry_other_failures(): void {
        global $wpdb;
        $wpdb = new class() extends FakeWpdb {
            public function insert( string $table, array $data, array $format = [] ): int|false {
                $this->inserted[]  = [ $data, $format ];
                $this->last_error = 'Deadlock found when trying to get lock; try restarting transaction';
                return false;
            }
        };
        $this->stub_message_functions();

        $id = ( new ConversationStore() )->add_message( 42, 'assistant', 'Done', '', 9, [ 'post_actions' => [ [ 'action' => 'seo_applied', 'post_id' => 7 ] ] ], [ 'prompt_tokens' => 5 ] );

        $this->assertSame( 0, $id );
        $this->assertCount( 1, $wpdb->inserted );
    }

    /**
     * The editor sidebar lists only the current post's conversations, so it
     * never resumes a thread started on another post or in the Chat screen.
     */
    public function test_list_for_user_filters_by_post_when_given(): void {
        global $wpdb;
        $fake          = new FakeWpdb();
        $fake->results = [ [ 'id' => '9' ] ];
        $wpdb          = $fake;

        $rows = ( new ConversationStore() )->list_for_user( 1, 50, 12 );

        $this->assertSame( [ [ 'id' => '9' ] ], $rows );
        [ $query, $args ] = $fake->prepared[0];
        $this->assertStringContainsString( 'AND post_id = %d', $query );
        $this->assertStringContainsString( 'id DESC', $query );
        $this->assertSame( [ 'wp_plume_conversations', 1, 12, 50 ], $args );
    }

    /**
     * Without a post the Chat screen's query and order stay as they were.
     */
    public function test_list_for_user_without_post_keeps_the_unfiltered_query(): void {
        global $wpdb;
        $fake = new FakeWpdb();
        $wpdb = $fake;

        $this->assertSame( [], ( new ConversationStore() )->list_for_user( 1 ) );
        [ $query, $args ] = $fake->prepared[0];
        $this->assertStringNotContainsString( 'post_id', $query );
        $this->assertSame( [ 'wp_plume_conversations', 1, 50 ], $args );
    }
}
