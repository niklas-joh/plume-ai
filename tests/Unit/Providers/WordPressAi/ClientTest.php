<?php
/**
 * Tests for Plume's one point of contact with the WordPress AI Client.
 *
 * @package Plume\Tests\Unit\Providers\WordPressAi
 */

declare( strict_types=1 );

namespace Plume\Tests\Unit\Providers\WordPressAi;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use Plume\Providers\WordPressAi\Client;

/**
 * The builder core's `wp_ai_client_prompt()` hands back.
 *
 * Static state rather than instance state, because the production code asks for a
 * fresh builder each time and the test still needs to steer the one it gets.
 *
 * phpcs:disable WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid
 * phpcs:disable Squiz.Commenting.FunctionComment.Missing
 *
 * @since NEXT_VERSION
 */
final class BuilderDouble {

	/** @var mixed True, false, or a Throwable the support check should raise. */
	public static $supported = true;

	public static function reset(): void {
		self::$supported = true;
	}

	public function is_supported_for_image_generation(): bool {
		if ( self::$supported instanceof \Throwable ) {
			throw self::$supported;
		}
		return (bool) self::$supported;
	}

}

// phpcs:enable WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid
// phpcs:enable Squiz.Commenting.FunctionComment.Missing

/**
 * The Client decides whether Plume talks to core's AI Client at all, so what makes
 * it say yes, and what must never make it raise, are pinned here.
 *
 * One branch is not covered, deliberately: the `function_exists()` guard that every
 * pre-7.0 site takes. Brain Monkey defines `wp_ai_client_prompt()` as a real global
 * function for the rest of the PHPUnit process, so once any test in the run has
 * stubbed it, `function_exists()` cannot be made false again without a separate
 * process. The guard is one line with no branching inside it.
 *
 * @since NEXT_VERSION
 */
class ClientTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();

		BuilderDouble::reset();

		Functions\when( 'wp_ai_client_prompt' )->alias( static fn( $prompt = null ) => new BuilderDouble() );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Availability follows the builder's own support check.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_availability_follows_the_support_check(): void {
		$this->assertTrue( Client::is_available() );

		BuilderDouble::$supported = false;

		$this->assertFalse( Client::is_available() );
	}

	/**
	 * A support check that raises answers false rather than propagating.
	 *
	 * The SDK's own check catches only InvalidArgumentException, so anything else
	 * escapes it. An availability check that can throw is not an availability check.
	 *
	 * Both an Exception and an Error are covered on purpose. Narrowing the catch to
	 * `\Exception` would still pass the first case, so only the second pins the
	 * `\Throwable` the production code is written against.
	 *
	 * @since NEXT_VERSION
	 * @dataProvider provide_throwables
	 * @param \Throwable $raised What the support check raises.
	 */
	public function test_a_raising_support_check_is_not_available( \Throwable $raised ): void {
		BuilderDouble::$supported = $raised;

		$this->assertFalse( Client::is_available() );
	}

	/**
	 * Throwables the support check might raise.
	 *
	 * @since NEXT_VERSION
	 * @return array<string, array{0: \Throwable}>
	 */
	public static function provide_throwables(): array {
		return [
			'an exception' => [ new \RuntimeException( 'boom' ) ],
			'an error'     => [ new \TypeError( 'boom' ) ],
		];
	}

}
