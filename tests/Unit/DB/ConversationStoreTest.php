<?php
namespace Plume\Tests\Unit\DB;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Plume\DB\ConversationStore;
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

    public function insert( string $table, array $data, array $format = [] ): int|false {
        $this->inserted[] = [ $data, $format ];
        return $this->meta_column_missing && isset( $data['meta'] ) ? false : 1;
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
