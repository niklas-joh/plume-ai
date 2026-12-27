<?php
/**
 * Integration tests: who is offered the set-up of a new site, and when.
 *
 * @package Plume\Pro\Tests\Integration
 */

declare( strict_types=1 );

namespace Plume\Pro\Tests\Integration\SiteSetup;

use Plume\Core\Connection;
use Plume\Tools\ToolPermissions;
use Plume\Pro\SiteSetup\SetupStore;
use Plume\Pro\SiteSetup\SiteSetup;
use Plume\Proxy\SiteRegistration;

/**
 * On real pages, roles and options.
 *
 * @group integration
 */
class SiteSetupTest extends \WP_UnitTestCase {

	private int $editor = 0;

	public function set_up(): void {
		parent::set_up();
		update_option( Connection::OPTION, Connection::MANAGED );
		update_option( SiteRegistration::OPTION_TOKEN, 'test-site-token' );
		SiteSetup::check_licence_with( static fn(): bool => true );
		// The service would answer the made up token with a refusal, and Plume then drops it.
		add_filter( 'pre_http_request', static fn(): \WP_Error => new \WP_Error( 'offline' ) );
		$this->editor = self::factory()->user->create( [ 'role' => 'editor' ] );
		wp_set_current_user( $this->editor );
		foreach ( get_posts(
			[
				'post_type'   => 'page',
				'post_status' => 'any',
				'numberposts' => -1,
			]
		) as $page ) {
			wp_delete_post( $page->ID, true );
		}
	}

	public function tear_down(): void {
		SiteSetup::check_licence_with( null );
		parent::tear_down();
	}

	private static function page( array $post = [] ): int {
		return self::factory()->post->create(
			$post + [
				'post_type'   => 'page',
				'post_status' => 'publish',
			]
		);
	}

	public function test_a_site_with_only_wordpress_own_pages_is_empty(): void {
		$this->assertTrue( SiteSetup::site_is_empty() );

		$sample = self::page(
			[
				'post_title' => 'Sample Page',
				'post_name'  => 'sample-page',
			]
		);
		update_option( 'wp_page_for_privacy_policy', self::page() );
		update_option( 'woocommerce_cart_page_id', self::page() );
		self::page( [ 'post_status' => 'draft' ] );

		$this->assertSame( $sample, SiteSetup::sample_page_id() );
		$this->assertTrue( SiteSetup::site_is_empty() );
	}

	public function test_a_page_of_the_persons_own_or_a_chosen_front_page_is_not_empty(): void {
		$own = self::page();
		$this->assertFalse( SiteSetup::site_is_empty() );
		$this->assertSame( 'not_empty', SiteSetup::start_refusal()['code'] );
		wp_delete_post( $own, true );

		$sample = self::page( [ 'post_name' => 'sample-page' ] );
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $sample );
		$this->assertFalse( SiteSetup::site_is_empty() );
	}

	public function test_a_sample_page_somebody_changed_is_theirs(): void {
		$sample = self::page(
			[
				'post_name' => 'sample-page',
				'post_date' => '2020-01-01 10:00:00',
			]
		);
		wp_update_post(
			[
				'ID'           => $sample,
				'post_content' => 'Mine now.',
			]
		);

		$this->assertSame( 0, SiteSetup::sample_page_id() );
		$this->assertFalse( SiteSetup::site_is_empty() );
	}

	public function test_page_two_counts_as_sample_page_only_with_a_link_to_the_admin(): void {
		$own = self::page(
			[
				'import_id'    => 2,
				'post_name'    => 'our-story',
				'post_content' => 'How we began.',
			]
		);
		$this->assertSame( 2, $own );
		$this->assertSame( 0, SiteSetup::sample_page_id() );
		$this->assertFalse( SiteSetup::site_is_empty() );

		// WordPress's own words, in every language, send the reader to the dashboard.
		wp_delete_post( $own, true );
		self::page(
			[
				'import_id'    => 2,
				'post_name'    => 'exempelsida',
				'post_content' => '<a href="' . admin_url() . '">Panel</a>',
			]
		);
		$this->assertSame( 2, SiteSetup::sample_page_id() );
	}

	public function test_the_card_offers_the_set_up_to_those_who_may_on_an_empty_site(): void {
		$this->assertSame( 'Set up my new site', SiteSetup::card()['title'] );
		$this->assertSame( '', SiteSetup::card()['text'] );

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'author' ] ) );
		$this->assertNull( SiteSetup::card() );
		wp_set_current_user( $this->editor );

		SiteSetup::check_licence_with( static fn(): bool => false );
		$this->assertNull( SiteSetup::card() );
		$this->assertSame( 'licence', SiteSetup::blocked()['code'] );
		SiteSetup::check_licence_with( static fn(): bool => true );

		add_filter( 'plume_pro_site_setup_enabled', '__return_false' );
		$this->assertNull( SiteSetup::card() );
		remove_filter( 'plume_pro_site_setup_enabled', '__return_false' );

		add_filter( 'plume_page_creation_enabled', '__return_false' );
		$this->assertNull( SiteSetup::card() );
		remove_filter( 'plume_page_creation_enabled', '__return_false' );

		delete_option( SiteRegistration::OPTION_TOKEN );
		update_option( 'plume_connection_route', 'none' );
		self::page();
		$this->assertNull( SiteSetup::card() );
	}

	public function test_a_set_up_under_way_stays_reachable_by_its_owner_whatever_has_changed(): void {
		SetupStore::save( SetupStore::blank( $this->editor ) );
		SiteSetup::check_licence_with( static fn(): bool => false );
		add_filter( 'plume_pro_site_setup_enabled', '__return_false' );
		self::page();

		$this->assertSame( 'Finish setting up your site', SiteSetup::card()['title'] );
		$this->assertSame( '', SiteSetup::card()['text'] );

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );
		$this->assertNull( SiteSetup::card() );
	}

	public function test_no_new_set_up_is_offered_where_publishing_is_switched_off(): void {
		SiteSetup::check_licence_with( static fn(): bool => true );
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		ToolPermissions::set( ToolPermissions::PUBLISH_POST, ToolPermissions::MODE_NEVER );

		$refusal = SiteSetup::start_refusal();
		$card    = SiteSetup::card();
		ToolPermissions::set( ToolPermissions::PUBLISH_POST, ToolPermissions::default_mode( ToolPermissions::PUBLISH_POST ) );

		$this->assertSame( 'writes_off', $refusal['code'] );
		$this->assertStringContainsString( 'page=plume-settings', $refusal['url'] );
		$this->assertNull( $card );
	}
}
