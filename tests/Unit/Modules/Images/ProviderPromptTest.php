<?php
/**
 * Tests: when the Images and Settings screens offer a link to WordPress's Connectors screen.
 *
 * @package Plume\Tests\Unit\Modules\Images
 */

declare( strict_types=1 );

namespace Plume\Tests\Unit\Modules\Images;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use Plume\Modules\Images\ProviderPrompt;
use Plume\Providers\ProviderFactory;
use Plume\Settings\ProviderSettings;

/**
 * `ProviderFactory` is subclassed rather than the global `wp_ai_client_prompt` defined,
 * so nothing here leaks into a later test. `image_set_up()` and `ai_client_present()`
 * are the two inputs, and both are public.
 *
 * @since NEXT_VERSION
 */
class ProviderPromptTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( 'get_option' )->justReturn( [] );
		Functions\when( 'admin_url' )->alias(
			static fn( string $path = '' ) => 'https://example.test/wp-admin/' . $path
		);
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * A factory that answers the two questions the prompt asks, and counts the second.
	 *
	 * @param bool $present Whether the site has the AI Client.
	 * @param bool   $set_up    Whether the chosen image AI has a key or a connection.
	 * @param string $choice    The chosen image AI, '' for none.
	 * @param bool   $connected Whether a picture AI is connected in WordPress.
	 * @return ProviderFactory
	 */
	private function factory( bool $present, bool $set_up, string $choice = 'gemini', bool $connected = false ): ProviderFactory {
		return new class( new ProviderSettings(), $present, $set_up, $choice, $connected ) extends ProviderFactory {
			public int $asked = 0;

			public function __construct(
				ProviderSettings $settings,
				private readonly bool $present,
				private readonly bool $set_up,
				private readonly string $choice,
				private readonly bool $connected
			) {
				parent::__construct( $settings );
			}

			public function image_choice(): string {
				return $this->choice;
			}

			public function has_connected_picture_ai(): bool {
				return $this->connected;
			}

			public function ai_client_present(): bool {
				return $this->present;
			}

			public function image_set_up(): bool {
				++$this->asked;
				return $this->set_up;
			}
		};
	}

	/**
	 * Without the AI Client (WordPress 6.9) there is nothing to offer, and nothing is asked.
	 */
	public function test_nothing_is_offered_without_the_ai_client(): void {
		Functions\expect( 'current_user_can' )->never();
		$factory = $this->factory( false, false );

		$this->assertSame(
			[
				'show' => false,
				'url'  => '',
			],
			ProviderPrompt::data( $factory )
		);
		$this->assertSame( 0, $factory->asked );
	}

	/**
	 * An administrator whose chosen AI is not set up gets the Connectors link.
	 */
	public function test_an_administrator_is_offered_the_connectors_screen(): void {
		Functions\expect( 'current_user_can' )->once()->with( 'manage_options' )->andReturn( true );

		$this->assertSame(
			[
				'show' => true,
				'url'  => 'https://example.test/wp-admin/options-connectors.php',
			],
			ProviderPrompt::data( $this->factory( true, false ) )
		);
	}

	/**
	 * Once the chosen AI is set up there is nothing left to do.
	 */
	public function test_nothing_is_shown_when_the_chosen_ai_is_set_up(): void {
		Functions\when( 'current_user_can' )->justReturn( true );

		$this->assertSame(
			[
				'show' => false,
				'url'  => '',
			],
			ProviderPrompt::data( $this->factory( true, true ) )
		);
	}

	/**
	 * With nothing chosen and a picture AI connected, there is only a choice to make.
	 */
	public function test_no_link_while_a_connected_ai_only_needs_choosing(): void {
		Functions\when( 'current_user_can' )->justReturn( true );

		$this->assertFalse( ProviderPrompt::data( $this->factory( true, false, '', true ) )['show'] );
		$this->assertTrue( ProviderPrompt::data( $this->factory( true, false, '', false ) )['show'] );
		$this->assertTrue( ProviderPrompt::data( $this->factory( true, false, 'openai', true ) )['show'] );
	}

	/**
	 * A person who cannot open the Connectors screen gets no link.
	 */
	public function test_a_person_without_manage_options_gets_no_link(): void {
		Functions\when( 'current_user_can' )->justReturn( false );

		$this->assertSame(
			[
				'show' => false,
				'url'  => '',
			],
			ProviderPrompt::data( $this->factory( true, false ) )
		);
	}
}
