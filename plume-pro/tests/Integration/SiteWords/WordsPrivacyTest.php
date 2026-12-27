<?php
/**
 * Integration tests: exported, erased and gone when the user goes.
 *
 * @package Plume\Pro\Tests\Integration
 */

declare( strict_types=1 );

namespace Plume\Pro\Tests\Integration\SiteWords;

use Plume\Pro\SiteWords\WordsPrivacy;
use Plume\Pro\SiteWords\WordsStore;

/**
 * Through WordPress's own personal data tools and the delete_user hook.
 *
 * @group integration
 */
class WordsPrivacyTest extends WordsTestCase {

	public function set_up(): void {
		parent::set_up();
		WordsPrivacy::register();
	}

	public function tear_down(): void {
		remove_filter( 'wp_privacy_personal_data_exporters', [ WordsPrivacy::class, 'add_exporter' ] );
		remove_filter( 'wp_privacy_personal_data_erasers', [ WordsPrivacy::class, 'add_eraser' ] );
		remove_action( 'delete_user', [ WordsPrivacy::class, 'on_delete_user' ] );
		parent::tear_down();
	}

	private static function run_tool( string $tool, string $email ): array {
		$key   = 'export' === $tool ? 'wp_privacy_personal_data_exporters' : 'wp_privacy_personal_data_erasers';
		$found = apply_filters( $key, [] )['plume-pro-site-words'];

		return call_user_func( $found['callback'], $email, 1 );
	}

	public function test_export_returns_detail_and_timestamp_for_matching_user_and_for_a_typed_address(): void {
		$user = self::factory()->user->create( [ 'user_email' => 'owner@example.org' ] );
		$from = self::OLD;
		$to   = self::NEW;
		WordsStore::locked(
			function () use ( $user, $from, $to ): void {
				// Record owned by the user.
				WordsStore::save_record( [ 'id' => 'r1', 'user' => $user, 'from' => $from, 'to' => $to, 'created' => time() ] );
				// Record whose 'from' field IS the email.
				WordsStore::save_record( [ 'id' => 'r2', 'user' => 0, 'from' => 'owner@example.org', 'to' => $to, 'created' => time() ] );
			}
		);

		$result = self::run_tool( 'export', 'owner@example.org' );
		$this->assertTrue( $result['done'] );
		$this->assertCount( 2, $result['data'] );
		$values = array_merge( ...array_map( static fn( array $item ): array => array_column( $item['data'], 'value' ), $result['data'] ) );
		$this->assertContains( $from, $values );
		$this->assertContains( $to, $values );
		$this->assertNotEmpty(
			array_filter( $values, static fn( $v ) => (bool) preg_match( '/\d{4}-\d{2}-\d{2}/', (string) $v ) ),
			'A timestamp is included in the export.'
		);

		$this->assertSame( [], self::run_tool( 'export', 'nobody@example.net' )['data'] );
	}

	public function test_erase_removes_records_holding_the_email_and_leaves_the_site_words_unchanged(): void {
		$user = self::factory()->user->create( [ 'user_email' => 'owner@example.org' ] );
		$from = self::OLD;
		$to   = self::NEW;
		update_option( 'blogname', 'Hopper and Daughters' );
		WordsStore::locked(
			function () use ( $user, $from, $to ): void {
				// Record whose 'to' field holds the email: deleted on erase.
				WordsStore::save_record( [ 'id' => 'r1', 'user' => 0, 'from' => $from, 'to' => 'owner@example.org', 'created' => time() ] );
				// Record owned by the user with neutral addresses: user nulled, record kept.
				WordsStore::save_record( [ 'id' => 'r2', 'user' => $user, 'from' => $from, 'to' => $to, 'created' => time() ] );
			}
		);

		$this->assertFalse( self::run_tool( 'erase', 'nobody@example.net' )['items_removed'] );

		$result = self::run_tool( 'erase', 'owner@example.org' );
		$this->assertTrue( $result['items_removed'] );
		$this->assertTrue( $result['done'] );

		$records = WordsStore::records();
		$this->assertCount( 1, $records );
		$this->assertSame( 0, (int) $records[0]['user'] );
		$this->assertSame( 'Hopper and Daughters', get_option( 'blogname' ) );
	}

	public function test_on_delete_user_removes_their_open_review_and_nulls_their_id_on_kept_records(): void {
		$user1 = self::factory()->user->create();
		$user2 = self::factory()->user->create();
		$from  = self::OLD;
		$to    = self::NEW;
		WordsStore::locked(
			function () use ( $user1, $user2, $from, $to ): void {
				WordsStore::save_review( [ 'user' => $user1, 'from' => $from, 'to' => $to, 'created' => time(), 'version' => 1, 'kind' => 'address', 'places' => [], 'items' => [] ] );
				WordsStore::save_record( [ 'id' => 'r1', 'user' => $user1, 'from' => $from, 'to' => $to, 'created' => time() ] );
				WordsStore::save_record( [ 'id' => 'r2', 'user' => $user2, 'from' => $from, 'to' => $to, 'created' => time() ] );
			}
		);

		// Deleting a different user changes nothing.
		wp_delete_user( self::factory()->user->create() );
		$this->assertNotNull( WordsStore::review() );
		$this->assertCount( 2, WordsStore::records() );

		wp_delete_user( $user1 );

		$this->assertNull( WordsStore::review() );
		$records = WordsStore::records();
		$this->assertCount( 2, $records );
		$by_id = array_column( $records, null, 'id' );
		$this->assertSame( 0, (int) $by_id['r1']['user'] );
		$this->assertSame( $user2, (int) $by_id['r2']['user'] );
	}

	public function test_erase_returns_no_items_removed_without_taking_the_lock_when_nothing_is_stored(): void {
		$this->assertNull( WordsStore::review() );
		$this->assertSame( [], WordsStore::records() );

		$result = self::run_tool( 'erase', 'owner@example.org' );
		$this->assertFalse( $result['items_removed'] );
		$this->assertTrue( $result['done'] );
	}
}
