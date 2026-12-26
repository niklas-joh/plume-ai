<?php
declare( strict_types=1 );

namespace Plume\Tests\Unit\Admin;

use Brain\Monkey;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use Plume\Admin\LicencePanel;

/**
 * The "Already bought Plume Pro?" card on the Plan & Usage screen.
 *
 * @since NEXT_VERSION
 */
class LicencePanelTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( 'esc_html' )->returnArg();
		Functions\when( 'esc_url' )->returnArg();
		Functions\when( '__' )->returnArg();
		Functions\when( 'esc_html__' )->returnArg();
		Functions\when( 'esc_html_e' )->echoArg();
		Functions\when( 'admin_url' )->alias( fn( $path = '' ) => 'https://example.test/wp-admin/' . ltrim( (string) $path, '/' ) );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Render the card with the add-on answering the filter with $url.
	 *
	 * @param mixed $url What the filter returns.
	 */
	private function render_with( $url ): string {
		Filters\expectApplied( 'plume_licence_account_url' )->once()->with( '' )->andReturn( $url );
		ob_start();
		LicencePanel::render();
		return (string) ob_get_clean();
	}

	public function test_without_plume_pro_it_shows_the_three_steps_and_both_links(): void {
		$html = $this->render_with( '' );

		$this->assertStringContainsString( 'Already bought Plume Pro?', $html );
		$this->assertStringContainsString( '<ol>', $html );
		$this->assertStringContainsString( 'https://dashboard.freemius.com/license-recovery/47394/plume-pro/', $html );
		$this->assertStringContainsString( 'https://customers.freemius.com/store/23302/', $html );
		$this->assertStringNotContainsString( 'class="button"', $html );
		$this->assertStringNotContainsString( 'button-primary', $html, 'The card must stay quieter than "Get Plume Pro".' );
	}

	public function test_external_links_open_safely_and_say_so(): void {
		$html = $this->render_with( '' );

		$this->assertSame( 2, substr_count( $html, 'target="_blank" rel="noopener noreferrer"' ) );
		$this->assertSame( 2, substr_count( $html, '(opens in a new tab)' ) );
	}

	public function test_with_plume_pro_it_offers_the_licence_page_inside_the_admin(): void {
		$html = $this->render_with( 'https://example.test/wp-admin/admin.php?page=plume-pro-account' );

		$this->assertStringContainsString( 'Your Plume Pro licence', $html );
		$this->assertStringContainsString( 'href="https://example.test/wp-admin/admin.php?page=plume-pro-account"', $html );
		$this->assertStringContainsString( 'Manage your licence and renewal', $html );
		$this->assertStringNotContainsString( '<ol>', $html );
		$this->assertStringContainsString( 'https://customers.freemius.com/store/23302/', $html );
		$this->assertStringNotContainsString( 'license-recovery', $html );
	}

	public function test_before_the_licence_is_entered_the_button_asks_for_the_key(): void {
		$html = $this->render_with( 'https://example.test/wp-admin/plugins.php?fs_action=activate' );

		$this->assertStringContainsString( 'Enter your licence key', $html );
		$this->assertStringNotContainsString( 'renewal', $html );
	}

	/**
	 * @dataProvider provide_addresses_that_are_not_this_sites_admin
	 * @param mixed $url Value a filter callback might return.
	 */
	public function test_an_address_outside_this_sites_admin_is_ignored( $url ): void {
		$html = $this->render_with( $url );

		$this->assertStringContainsString( 'Already bought Plume Pro?', $html );
		$this->assertStringNotContainsString( 'evil.test', $html );
		$this->assertStringNotContainsString( 'class="button"', $html );
	}

	/** @return array<string, array{mixed}> */
	public static function provide_addresses_that_are_not_this_sites_admin(): array {
		return [
			'another site'        => [ 'https://evil.test/wp-admin/' ],
			'a lookalike prefix'  => [ 'https://example.test.evil.test/wp-admin/' ],
			'a front end address' => [ 'https://example.test/pricing/' ],
			'not a string'        => [ [ 'https://example.test/wp-admin/x' ] ],
			'null'                => [ null ],
		];
	}
}
