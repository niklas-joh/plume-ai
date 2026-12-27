<?php
/**
 * Integration tests: the set-up leaves with the person, and with Plume Pro.
 *
 * @package Plume\Pro\Tests\Integration
 */

declare( strict_types=1 );

namespace Plume\Pro\Tests\Integration\SiteSetup;

use Plume\Pro\Core\Plugin;
use Plume\Pro\SiteSetup\PageWriter;
use Plume\Pro\SiteSetup\SetupStore;

/**
 * Through WordPress's own personal data tools and the uninstall sweep.
 *
 * @group integration
 */
class SetupPrivacyTest extends SetupTestCase {

	private function setup_with_an_address(): array {
		return $this->stored(
			[
				'answers' => [
					'reach' => [
						'value' => [ 'email' => 'shop@example.org' ],
						'typed' => true,
					],
				],
			]
		);
	}

	private static function run_tool( string $tool, string $email ): array {
		$key   = 'export' === $tool ? 'wp_privacy_personal_data_exporters' : 'wp_privacy_personal_data_erasers';
		$found = apply_filters( $key, [] )['plume-pro-site-setup'];

		return call_user_func( $found['callback'], $email, 1 );
	}

	public function test_the_owner_and_an_address_typed_into_it_can_export_and_erase_it(): void {
		$this->setup_with_an_address();
		$owner = get_userdata( $this->editor )->user_email;

		foreach ( [ $owner, 'shop@example.org' ] as $email ) {
			$data = self::run_tool( 'export', $email )['data'];
			$this->assertContains( 'A bakery in town.', array_column( $data[0]['data'], 'value' ) );
			$this->assertContains( 'shop@example.org', array_column( $data[0]['data'], 'value' ) );
		}
		$this->assertSame( [], self::run_tool( 'export', 'someone@example.net' )['data'] );
		$this->assertSame( [], self::run_tool( 'export', 'hop@example.org' )['data'], 'Part of a typed address is another person.' );
		$this->assertFalse( self::run_tool( 'erase', 'someone@example.net' )['items_removed'] );
		$this->assertNotNull( SetupStore::read() );

		$this->assertTrue( self::run_tool( 'erase', $owner )['items_removed'] );
		$this->assertNull( SetupStore::read() );
	}

	public function test_it_goes_with_its_owners_account_and_not_with_anothers(): void {
		PageWriter::book( $this->setup_with_an_address()['id'] );

		wp_delete_user( self::factory()->user->create() );
		$this->assertNotNull( SetupStore::read() );

		wp_delete_user( $this->editor );
		$this->assertNull( SetupStore::read() );
		$this->assertFalse( as_next_scheduled_action( PageWriter::HOOK ) );
	}

	public function test_deactivating_cancels_the_writing_and_keeps_the_set_up(): void {
		PageWriter::book( $this->stored()['id'] );

		Plugin::deactivate();

		$this->assertFalse( as_next_scheduled_action( PageWriter::HOOK ) );
		$this->assertNotNull( SetupStore::read() );
	}

	public function test_uninstalling_removes_the_set_up_and_its_lock_and_keeps_the_pages(): void {
		$page = self::factory()->post->create(
			[
				'post_type'   => 'page',
				'post_status' => 'draft',
			]
		);
		PageWriter::book( $this->stored()['id'] );
		update_option( SetupStore::LOCK . '.lock', time(), false );

		Plugin::uninstall();

		$this->assertNull( SetupStore::read() );
		$this->assertFalse( get_option( SetupStore::LOCK . '.lock' ) );
		$this->assertFalse( as_next_scheduled_action( PageWriter::HOOK ) );
		$this->assertSame( 'draft', get_post_status( $page ) );
	}
}
