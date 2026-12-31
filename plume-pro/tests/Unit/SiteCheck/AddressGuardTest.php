<?php
/**
 * Which hosts and addresses are asked at all.
 *
 * @package Plume\Pro\Tests
 */

declare( strict_types=1 );

namespace Plume\Pro\Tests\Unit\SiteCheck;

use Brain\Monkey;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Plume\Pro\SiteCheck\AddressGuard;

/**
 * A check never reaches inside a network.
 */
final class AddressGuardTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * @return array<string,array{string}>
	 */
	public static function inside(): array {
		return [
			'loopback'            => [ '127.0.0.1' ],
			'private ten'         => [ '10.1.2.3' ],
			'private 172'         => [ '172.20.0.1' ],
			'private 192'         => [ '192.168.1.1' ],
			'link local'          => [ '169.254.169.254' ],
			'carrier grade'       => [ '100.64.0.1' ],
			'this network'        => [ '0.0.0.0' ],
			'multicast'           => [ '224.0.0.1' ],
			'azure platform'      => [ '168.63.129.16' ],
			'ibm infrastructure'  => [ '161.26.0.10' ],
			'ibm services'        => [ '166.9.0.1' ],
			'six loopback'        => [ '::1' ],
			'six unique local'    => [ 'fd00::1' ],
			'six link local'      => [ 'fe80::1' ],
			'mapped four'         => [ '::ffff:127.0.0.1' ],
			'translated four'     => [ '64:ff9b::7f00:1' ],
			'tunnelled four'      => [ '2002:7f00:1::' ],
			'not an address'      => [ 'example.com' ],
		];
	}

	#[DataProvider( 'inside' )]
	public function test_an_address_inside_a_network_is_not_public( string $ip ): void {
		$this->assertFalse( AddressGuard::is_public( $ip ) );
	}

	public function test_an_address_on_the_internet_is_public(): void {
		$this->assertTrue( AddressGuard::is_public( '93.184.215.14' ) );
		$this->assertTrue( AddressGuard::is_public( '2606:2800:220:1::1' ) );
		// One step past each new provider range: a prefix-length typo would catch these.
		$this->assertTrue( AddressGuard::is_public( '168.63.129.17' ) ); // one past Azure /32
		$this->assertTrue( AddressGuard::is_public( '161.27.0.0' ) );    // one past IBM infrastructure /16
		$this->assertTrue( AddressGuard::is_public( '166.12.0.0' ) );    // one past IBM services /14
	}

	public function test_a_number_dressed_as_a_host_name_is_not_asked(): void {
		$this->assertSame( '', AddressGuard::normalise( '2130706433' ) );
		$this->assertSame( '', AddressGuard::normalise( '0x7f.1' ) );
		$this->assertSame( 'example.com', AddressGuard::normalise( 'Example.COM.' ) );
	}
}
