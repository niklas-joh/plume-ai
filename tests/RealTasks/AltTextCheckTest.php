<?php
/**
 * One live check: alt text written from a picture by Claude connected in WordPress.
 *
 * **It bills the Claude API key of whoever runs it**, so it runs only with
 * PLUME_REAL_TASKS_ROUTE=connected and PLUME_REAL_TASKS_CHECK=alt-text, and SpendGuard holds
 * it to one small request. The picture is drawn here (a red circle on white) and the post
 * it belongs to says nothing about it, so an alt text that names both was written from the
 * picture. See tests/RealTasks/README.md.
 *
 * @package Plume\Tests\RealTasks
 */

declare( strict_types=1 );

namespace Plume\Tests\RealTasks;

use Plume\Core\Connection;
use Plume\Modules\Seo\SeoImagePayload;
use Plume\Modules\Seo\SeoModule;
use Plume\Providers\WordPressAi\ModelChoice;
use Plume\Tests\RealIntegration\RealIntegrationTestCase;

/**
 * @since NEXT_VERSION
 */
class AltTextCheckTest extends RealIntegrationTestCase {

	/**
	 * Units the check may use: one request with a picture under 20 KB.
	 */
	private const BUDGET = 25000;

	/**
	 * The largest picture the budget allows for, in bytes.
	 */
	private const MAX_PICTURE_BYTES = 20480;

	/**
	 * Claude connected in WordPress describes the picture it is sent.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_alt_text_is_written_from_the_picture(): void {
		if ( Connection::CONNECTED !== getenv( 'PLUME_REAL_TASKS_ROUTE' ) || 'alt-text' !== getenv( 'PLUME_REAL_TASKS_CHECK' ) ) {
			$this->markTestSkipped( 'Runs only when asked for (PLUME_REAL_TASKS_CHECK=alt-text).' );
		}

		$guard = new SpendGuard( [ ModelChoice::MODELS['claude'][0] ], self::BUDGET );
		$guard->register();

		try {
			[ $post_id, $picture_id ] = $this->post_with_picture();
			// The test database keeps no key of Plume's own, so this is the connected route or nothing.
			$this->activate_connected_claude( self::$editor_user_id );
			wp_set_current_user( self::$editor_user_id );

			$picture = SeoImagePayload::for_attachment( $picture_id );
			$this->assertNotNull( $picture, 'No copy of the picture could be made.' );
			$this->assertLessThan( self::MAX_PICTURE_BYTES, strlen( (string) base64_decode( $picture['base64'], true ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Measuring our own picture.

			$result = SeoModule::generate_for_post( $post_id, self::$editor_user_id, '', true );

			fwrite( STDOUT, "\n" . $guard->line() . "\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
			$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_code() : '' );
			// The alt text of our own test picture, so a failed run says why without being paid for again.
			$alt = substr( (string) preg_replace( '/[^\x20-\x7E]+/', ' ', $result['alt_text'] ), 0, 150 );
			fwrite( STDOUT, 'alt text from the ' . $result['alt_text_source'] . ': ' . $alt . "\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite

			$this->assertSame( 'image', $result['alt_text_source'], 'The request with the picture was refused.' );
			$this->assertSame( 1, $guard->state()['requests'] );
			$this->assertMatchesRegularExpression( '/\bred\b/i', $alt );
			$this->assertMatchesRegularExpression( '/circle|dot|disc|round/i', $alt );
		} finally {
			$guard->unregister();
		}
	}

	/**
	 * A post with a picture and text that does not mention it.
	 *
	 * @return array{0:int, 1:int} Post id and picture id.
	 */
	private function post_with_picture(): array {
		$post_id = self::factory()->post->create(
			[
				'post_status'  => 'publish',
				'post_title'   => 'Why we fire our kilns at night',
				'post_content' => 'Electricity is cheaper overnight and the street is quiet.',
				'post_author'  => self::$editor_user_id,
			]
		);

		return [ $post_id, $this->give_post_a_picture( $post_id ) ];
	}
}
