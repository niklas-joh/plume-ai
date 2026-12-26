<?php
/**
 * Choosing and pinning an image AI, against the real WordPress AI Client registry.
 *
 * The unit tests stand in for the registry, so this is what proves the calls exist and
 * answer for one provider at a time.
 *
 * @package Plume\Tests\Integration
 */

declare( strict_types=1 );

namespace Plume\Tests\Integration\Providers;

use Plume\Providers\ProviderFactory;
use Plume\Providers\WordPressAi\Client;
use Plume\Tests\Integration\IntegrationTestCase;
use Plume\Tests\Integration\Providers\Fixtures\FakeProvider;
use Plume\Tests\Integration\Providers\Fixtures\FirstPictureProvider;
use Plume\Tests\Integration\Providers\Fixtures\NarrowPictureProvider;
use Plume\Tests\Integration\Providers\Fixtures\WordsProvider;
use WordPress\AiClient\AiClient;

/**
 * Picture support is asked, and pictures are made, by one named provider.
 */
class ImageAiRegistryTest extends IntegrationTestCase {

	public function setUp(): void {
		parent::setUp();
		if ( ! function_exists( 'wp_ai_client_prompt' ) ) {
			$this->markTestSkipped( 'The WordPress AI Client is not available.' );
		}

		require_once __DIR__ . '/fixtures/fake-image-providers.php';
		foreach ( [ WordsProvider::class, FirstPictureProvider::class, NarrowPictureProvider::class ] as $provider ) {
			if ( ! AiClient::defaultRegistry()->hasProvider( $provider ) ) {
				AiClient::defaultRegistry()->registerProvider( $provider );
			}
		}
		FakeProvider::$on    = true;
		FakeProvider::$asked = [];
	}

	public function tearDown(): void {
		if ( class_exists( FakeProvider::class, false ) ) {
			FakeProvider::$on = false;
		}
		parent::tearDown();
	}

	public function test_an_ai_that_only_writes_text_is_not_a_picture_ai(): void {
		$this->assertNull( Client::image_ratio( 'plume-test-words', [] ) );
		$this->assertNull( Client::image_ratio( 'plume-test-words', [ '1:1' ] ) );
		$this->assertNull( Client::image_ratio( 'plume-test-not-there', [] ) );
	}

	public function test_the_first_shape_the_ai_takes_is_the_one_asked(): void {
		$this->assertSame( '3:2', Client::image_ratio( 'plume-test-narrow', [ '16:9', '3:2' ] ) );
		$this->assertSame( '1:1', Client::image_ratio( 'plume-test-narrow', [ '1:1' ] ) );
		$this->assertSame( '', Client::image_ratio( 'plume-test-narrow', [ '9:16', '2:3' ] ) );
	}

	public function test_a_picture_is_made_by_the_chosen_ai_in_the_shape_asked(): void {
		Client::generate_image( 'A lighthouse at dusk', '', 'plume-test-narrow', '3:2' );

		$this->assertSame(
			[
				[
					'provider' => 'plume-test-narrow',
					'ratio'    => '3:2',
				],
			],
			FakeProvider::$asked
		);
	}

	public function test_a_registered_ai_can_be_saved_as_the_image_provider(): void {
		$this->assertTrue( ProviderFactory::is_image_choice( 'wp:plume-test-narrow' ) );
		$this->assertFalse( ProviderFactory::is_image_choice( 'wp:plume-test-not-there' ) );
	}
}
