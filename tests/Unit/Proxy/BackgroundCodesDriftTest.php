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
use Plume\Runs\RunErrors;

/**
 * A code the Worker can answer with that the plugin does not know would be shown as "not available", and a
 * code with no sentence would be shown as the general one. This fails when the Worker gains one of either.
 *
 * @since NEXT_VERSION
 */
class BackgroundCodesDriftTest extends TestCase {

	/**
	 * Names that start with `background_` in the Worker but are not refusal codes.
	 *
	 * @var string[]
	 */
	private const INTERNAL = [ 'background_counter_missing', 'background_job', 'background_batch' ];

	/**
	 * Codes the Worker answers with when a request is malformed, which only a bug in the plugin can cause.
	 * They are kept as codes and read with the general sentence.
	 *
	 * @var string[]
	 */
	private const PLUGIN_BUG_CODES = [ 'background_run_required', 'background_feature_unsupported', 'background_bad_request' ];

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
	 * Every `'background_...'` string literal in the Worker's source, without the tests.
	 *
	 * @return string[]
	 */
	private static function worker_codes(): array {
		$codes = [];
		foreach ( (array) glob( dirname( __DIR__, 3 ) . '/plume-proxy/src/*.ts' ) as $file ) {
			if ( str_ends_with( (string) $file, '.test.ts' ) ) {
				continue;
			}
			preg_match_all( "/'(background_[a-z_]+)'/", (string) file_get_contents( (string) $file ), $found );
			$codes = array_merge( $codes, $found[1] );
		}

		return array_values( array_diff( array_unique( $codes ), self::INTERNAL ) );
	}

	public function test_the_worker_has_background_codes_to_check(): void {
		$this->assertContains( 'background_jobs_limit', self::worker_codes(), 'The scan found nothing, so it would pass for the wrong reason.' );
	}

	public function test_every_code_the_worker_answers_with_is_one_the_plugin_keeps(): void {
		$kept = ( new \ReflectionClassConstant( ProxyClient::class, 'BACKGROUND_CODES' ) )->getValue();

		foreach ( self::worker_codes() as $code ) {
			$this->assertContains( $code, $kept, "The Worker answers {$code}, but ProxyClient::BACKGROUND_CODES does not keep it." );
		}
	}

	public function test_every_kept_code_has_its_own_sentence_except_the_ones_only_a_plugin_bug_can_cause(): void {
		$general = RunErrors::describe( 'a_code_nobody_wrote_a_sentence_for' );
		$kept    = ( new \ReflectionClassConstant( ProxyClient::class, 'BACKGROUND_CODES' ) )->getValue();

		foreach ( array_diff( self::worker_codes(), self::PLUGIN_BUG_CODES ) as $code ) {
			$this->assertContains( $code, $kept );
			$this->assertNotSame( $general, RunErrors::describe( $code ), "{$code} reads as the general sentence." );
		}
	}

	public function test_the_plugin_keeps_no_code_the_worker_has_dropped(): void {
		$kept = ( new \ReflectionClassConstant( ProxyClient::class, 'BACKGROUND_CODES' ) )->getValue();

		$this->assertSame( [], array_values( array_diff( $kept, self::worker_codes() ) ) );
	}
}
