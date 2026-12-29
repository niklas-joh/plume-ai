<?php
/**
 * Unit tests for Plume Pro's privacy policy text.
 *
 * @package Plume\Pro\Tests\Unit\Licensing
 */

declare( strict_types=1 );

namespace Plume\Pro\Tests\Unit\Licensing;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use Plume\Pro\Licensing\PrivacyPolicy;

/**
 * Covers the disclosure from plan section 8.2.
 *
 * @since NEXT_VERSION
 */
class PrivacyPolicyTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( '__' )->returnArg();
		Functions\when( 'esc_html__' )->returnArg();
		Functions\when( 'esc_url' )->returnArg();
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_register_hooks_admin_init(): void {
		PrivacyPolicy::register();
		$this->assertNotFalse( has_action( 'admin_init', [ PrivacyPolicy::class, 'add_content' ] ) );
	}

	public function test_text_names_everything_sent_to_freemius(): void {
		$text = PrivacyPolicy::text();

		foreach ( [
			'first name, last name and email address',
			'random site identifier',
			'site address',
			'local or staging site',
			'Plume Pro and Freemius software versions',
			'active, deactivated or uninstalled',
			'off by default',
			'newsletters',
			'install and licence numbers',
			'https://freemius.com/privacy/',
		] as $needle ) {
			$this->assertStringContainsString( $needle, $text );
		}
	}

	public function test_text_names_the_weekly_drafting_and_what_it_sends(): void {
		$text = PrivacyPolicy::text();

		foreach ( [
			'Plan my week',
			'once a week',
			'category names, recent post titles and writing voice settings',
			'the text provider the site already uses',
			'which user switched it on',
			'nothing is published until a person schedules or publishes it',
		] as $needle ) {
			$this->assertStringContainsString( $needle, $text );
		}
	}

	public function test_text_names_what_is_stored_and_for_how_long(): void {
		$text = PrivacyPolicy::text();

		foreach ( [
			'Planned posts are ordinary drafts',
			'own export and erase do not cover them',
			'each background run, including the user it acted as',
			'deleted after 90 days',
			'removed when that user is deleted',
			'personal data export and erase tools',
		] as $needle ) {
			$this->assertStringContainsString( $needle, $text );
		}
	}

	public function test_text_has_no_en_or_em_dashes(): void {
		$this->assertDoesNotMatchRegularExpression( '/[\x{2013}\x{2014}]/u', PrivacyPolicy::text() );
	}

	public function test_add_content_registers_the_policy(): void {
		Functions\when( 'wp_kses_post' )->returnArg();
		Functions\when( 'wpautop' )->returnArg();
		Functions\expect( 'wp_add_privacy_policy_content' )->once()->with( 'Plume Pro', \Mockery::type( 'string' ) );

		PrivacyPolicy::add_content();
		$this->addToAssertionCount( 1 );
	}
}
