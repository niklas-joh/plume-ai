<?php
declare( strict_types=1 );

namespace Plume\Tests\Unit\Payments;

use Brain\Monkey;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use Plume\Payments\ProCheckout;

class ProCheckoutTest extends TestCase {

	private const USD = 'https://checkout.freemius.com/plugin/47394/plan/83414/licenses/1/';

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_the_link_is_on_by_default(): void {
		$this->assertTrue( ProCheckout::is_enabled() );
	}

	public function test_the_filter_can_switch_the_link_off(): void {
		Filters\expectApplied( 'plume_checkout_pro_enabled' )->with( true )->andReturn( false );
		$this->assertFalse( ProCheckout::is_enabled() );
	}

	public function test_an_english_us_site_gets_the_dollar_checkout_verbatim(): void {
		Functions\when( 'get_locale' )->justReturn( 'en_US' );
		$this->assertSame( self::USD, ProCheckout::url() );
	}

	/**
	 * @dataProvider euro_locales
	 */
	public function test_a_euro_area_site_gets_the_euro_checkout( string $locale ): void {
		Functions\when( 'get_locale' )->justReturn( $locale );
		$this->assertSame( self::USD . 'currency/eur/', ProCheckout::url() );
	}

	public static function euro_locales(): array {
		return [
			'German'          => [ 'de_DE' ],
			'Belgian French'  => [ 'fr_BE' ],
			'Spanish'         => [ 'es_ES' ],
			'Irish English'   => [ 'en_IE' ],
			'Croatian'        => [ 'hr_HR' ],
			'Bulgarian'       => [ 'bg_BG' ],
			'with a variant'  => [ 'de_DE_formal' ],
		];
	}

	/**
	 * @dataProvider dollar_locales
	 */
	public function test_other_locales_get_the_dollar_checkout( string $locale ): void {
		Functions\when( 'get_locale' )->justReturn( $locale );
		$this->assertSame( self::USD, ProCheckout::url() );
	}

	public static function dollar_locales(): array {
		return [
			'Swedish'        => [ 'sv_SE' ],
			'British'        => [ 'en_GB' ],
			'language only'  => [ 'de' ],
			'empty'          => [ '' ],
			'lower case'     => [ 'de_de' ],
		];
	}

	public function test_the_sandbox_filter_adds_the_test_flag_after_the_currency(): void {
		Functions\when( 'get_locale' )->justReturn( 'fr_FR' );
		Filters\expectApplied( 'plume_checkout_pro_sandbox' )->with( false )->andReturn( true );
		$this->assertSame( self::USD . 'currency/eur/?sandbox=true', ProCheckout::url() );
	}

	public function test_the_link_carries_nothing_about_the_site(): void {
		Functions\when( 'get_locale' )->justReturn( 'en_US' );
		$url = ProCheckout::url();
		$this->assertStringNotContainsString( 'site_token', $url );
		$this->assertSame( 'checkout.freemius.com', parse_url( $url, PHP_URL_HOST ) );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_constant_can_disable_the_link(): void {
		define( 'PLUME_PRO_CHECKOUT', false );
		$this->assertFalse( ProCheckout::is_enabled() );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_sandbox_constant_enables_the_test_checkout(): void {
		define( 'PLUME_PRO_CHECKOUT_SANDBOX', true );
		Functions\when( 'get_locale' )->justReturn( 'en_US' );
		$this->assertSame( self::USD . '?sandbox=true', ProCheckout::url() );
	}
}
