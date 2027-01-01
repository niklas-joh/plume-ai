<?php
declare( strict_types=1 );

namespace Plume\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;

/**
 * uninstall.php cleans every site and leaves Plume Pro's data alone.
 *
 * @since NEXT_VERSION
 */
class UninstallTest extends TestCase {

	/**
	 * The stand-in database, which records every query with the site it ran on.
	 *
	 * @var object
	 */
	private object $db;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();

		if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
			define( 'WP_UNINSTALL_PLUGIN', 'plume/plume.php' );
		}

		$this->db        = new class() {
			public string $prefix   = 'wp_';
			public string $options  = 'wp_options';
			public string $usermeta = 'wp_usermeta';

			/** @var string[] */
			public array $queries = [];

			/** Settings Plume Pro has on the site. */
			public int $addon_options = 0;

			public function get_var( string $query ): string {
				return (string) $this->addon_options;
			}

			public function esc_like( string $text ): string {
				return addcslashes( $text, '_%\\' );
			}

			public function prepare( string $query, string ...$args ): string {
				return vsprintf( str_replace( '%s', "'%s'", $query ), $args );
			}

			public function query( string $query ): int {
				$this->queries[] = $query;
				return 1;
			}

			/** Nobody holds an application password here: the integration test covers those. */
			public function get_col(): array {
				return [];
			}

			public function use_site( int $id ): void {
				$this->prefix  = 1 === $id ? 'wp_' : "wp_{$id}_";
				$this->options = $this->prefix . 'options';
			}
		};
		$GLOBALS['wpdb'] = $this->db;

		Functions\when( 'wp_clear_scheduled_hook' )->justReturn( 0 );
		Functions\when( 'wp_unschedule_hook' )->justReturn( 0 );
		Functions\when( 'delete_post_meta_by_key' )->justReturn( true );
		Functions\when( 'delete_transient' )->justReturn( true );
		// An error skips the image draft folder, so no file is touched.
		Functions\when( 'wp_upload_dir' )->justReturn( [ 'error' => 'none in a unit test' ] );
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'] );
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_a_single_site_keeps_plume_pro_options_and_user_meta(): void {
		Functions\when( 'is_multisite' )->justReturn( false );
		Functions\expect( 'get_sites' )->never();
		Functions\expect( 'switch_to_blog' )->never();

		$this->uninstall();

		$this->assertSame(
			[ "DELETE FROM wp_options WHERE option_name LIKE 'plume\\_%' AND option_name NOT LIKE 'plume\\_pro\\_%'" ],
			$this->queries_matching( "LIKE 'plume\\_%'", 'wp_options' )
		);
		$this->assertSame(
			[ "DELETE FROM wp_usermeta WHERE meta_key LIKE 'plume\\_%' AND meta_key NOT LIKE 'plume\\_pro\\_%'" ],
			$this->queries_matching( 'wp_usermeta' )
		);
	}

	public function test_multisite_cleans_every_site_and_the_shared_user_meta_once(): void {
		Functions\when( 'is_multisite' )->justReturn( true );
		Functions\expect( 'get_sites' )->once()->with(
			[
				'fields' => 'ids',
				'number' => 0,
			]
		)->andReturn( [ 1, 2, 7 ] );
		Functions\expect( 'switch_to_blog' )->times( 3 )->andReturnUsing(
			function ( int $id ): bool {
				$this->db->use_site( $id );
				return true;
			}
		);
		Functions\expect( 'restore_current_blog' )->times( 3 )->andReturnUsing(
			function (): bool {
				$this->db->use_site( 1 );
				return true;
			}
		);

		$this->uninstall();

		foreach ( [ 'wp_', 'wp_2_', 'wp_7_' ] as $prefix ) {
			foreach ( [ 'conversations', 'messages', 'runs', 'proposals' ] as $table ) {
				$this->assertContains( "DROP TABLE IF EXISTS {$prefix}plume_{$table}", $this->db->queries );
			}
			$this->assertCount( 1, $this->queries_matching( "LIKE 'plume\\_%'", "{$prefix}options " ) );
		}
		$this->assertCount( 1, $this->queries_matching( 'wp_usermeta' ) );
	}

	public function test_the_run_tables_go_when_plume_pro_has_no_setting_on_the_site(): void {
		Functions\when( 'is_multisite' )->justReturn( false );

		$this->uninstall();

		$this->assertContains( 'DROP TABLE IF EXISTS wp_plume_runs', $this->db->queries );
		$this->assertContains( 'DROP TABLE IF EXISTS wp_plume_proposals', $this->db->queries );
	}

	public function test_the_run_tables_stay_while_plume_pro_uses_them(): void {
		Functions\when( 'is_multisite' )->justReturn( false );
		$this->db->addon_options = 2;

		$this->uninstall();

		$this->assertContains( 'DROP TABLE IF EXISTS wp_plume_conversations', $this->db->queries );
		$this->assertSame( [], $this->queries_matching( 'plume_runs' ) );
		$this->assertSame( [], $this->queries_matching( 'plume_proposals' ) );
	}

	private function uninstall(): void {
		require dirname( __DIR__, 2 ) . '/uninstall.php';
	}

	/**
	 * Recorded queries that contain every given piece.
	 *
	 * @return string[]
	 */
	private function queries_matching( string ...$pieces ): array {
		return array_values(
			array_filter(
				$this->db->queries,
				static function ( string $query ) use ( $pieces ): bool {
					foreach ( $pieces as $piece ) {
						if ( ! str_contains( $query, $piece ) ) {
							return false;
						}
					}
					return true;
				}
			)
		);
	}
}
