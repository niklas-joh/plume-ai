<?php
/**
 * When a site's stored connection is brought up to date.
 *
 * @package Plume\Tests\Integration
 */

declare( strict_types=1 );

namespace Plume\Tests\Integration\Core;

use Plume\Core\Connection;
use Plume\Proxy\SiteRegistration;
use Plume\Tests\Integration\IntegrationTestCase;

/**
 * A REST request is not an admin screen, so it has its own way in.
 */
class ConnectionCatchUpTest extends IntegrationTestCase {

	public function test_a_rest_request_keeps_a_registered_site_connected(): void {
		global $wp_rest_server;
		delete_option( Connection::OPTION );
		update_option( SiteRegistration::OPTION_TOKEN, 'test-site-token' );
		$wp_rest_server = null;

		rest_get_server();

		$this->assertSame( Connection::MANAGED, Connection::get() );
	}
}
