<?php
/**
 * Tests for WordPressAiProvider::is_available() when the core function is absent.
 *
 * Lives in its own file so PHPUnit can discover it independently and so
 * Functions\when('wp_ai_client_prompt') is never called in this process — once
 * Brain\Monkey defines that function via eval, function_exists() returns true
 * for the rest of the process and the guard cannot be tested.
 *
 * @package Plume\Tests\Unit\Providers
 */

declare( strict_types=1 );

namespace Plume\Tests\Unit\Providers;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use Plume\Providers\WordPressAiProvider;

/**
 * Verifies is_available() returns false when wp_ai_client_prompt does not exist.
 *
 * @runTestsInSeparateProcesses
 */
final class WordPressAiProviderAvailabilityTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( '__' )->returnArg();
		// Intentionally does NOT mock wp_ai_client_prompt so function_exists() returns false.
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_it_is_unavailable_when_core_function_absent(): void {
		$this->assertFalse( ( new WordPressAiProvider() )->is_available() );
	}
}
