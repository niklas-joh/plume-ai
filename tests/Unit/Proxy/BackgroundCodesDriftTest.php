<?php
/**
 * Keeps the Worker's background refusal codes and the plugin's list of them in step.
 *
 * @package Plume\Tests\Unit\Proxy
 */

declare( strict_types=1 );

namespace Plume\Tests\Unit\Proxy;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use Plume\Proxy\ProxyClient;

/**
 * A code the Worker can answer with that the plugin does not know would be shown as "not available". The codes
 * come from plume-proxy/test/contract/error-codes.json, which a Worker test writes and guards. Plume Pro words
 * the codes, and its own test checks each has a sentence.
 *
 * @since NEXT_VERSION
 */
class BackgroundCodesDriftTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( '__' )->returnArg();
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * The background lane's codes in the Worker's contract file.
	 *
	 * @return string[]
	 */
	private static function worker_codes(): array {
		$json  = (string) file_get_contents( dirname( __DIR__, 3 ) . '/plume-proxy/test/contract/error-codes.json' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- test fixture.
		$codes = array_filter( (array) json_decode( $json, true ), static fn( $code ) => str_starts_with( (string) $code, 'background_' ) );

		return array_values( $codes );
	}

	public function test_the_worker_has_background_codes_to_check(): void {
		$this->assertContains( 'background_jobs_limit', self::worker_codes(), 'The file held no codes, so the other tests would pass for the wrong reason.' );
	}

	public function test_every_code_the_worker_answers_with_is_one_the_plugin_keeps(): void {
		$kept = ( new \ReflectionClassConstant( ProxyClient::class, 'BACKGROUND_CODES' ) )->getValue();

		foreach ( self::worker_codes() as $code ) {
			$this->assertContains( $code, $kept, "The Worker answers {$code}, but ProxyClient::BACKGROUND_CODES does not keep it." );
		}
	}

	public function test_the_plugin_keeps_no_code_the_worker_has_dropped(): void {
		$kept = ( new \ReflectionClassConstant( ProxyClient::class, 'BACKGROUND_CODES' ) )->getValue();

		$this->assertSame( [], array_values( array_diff( $kept, self::worker_codes() ) ) );
	}
}
