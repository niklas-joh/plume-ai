<?php
/**
 * Real integration test for adding a section to a page by asking.
 *
 * The change tool carries the schema of a whole page section and is sent without strict
 * mode, so only a real request shows that the API takes it and that a model fills it in.
 *
 * Cost: one request on the cheapest model, two when the first answer does not fit.
 *
 * @package Plume\Tests\RealIntegration\Chat
 */

declare( strict_types=1 );

namespace Plume\Tests\RealIntegration\Chat;

use Plume\Tests\RealIntegration\RealIntegrationTestCase;

/**
 * @since NEXT_VERSION
 */
class RealPageChangeTest extends RealIntegrationTestCase {

	/**
	 * Skip the whole class without a key.
	 *
	 * @since NEXT_VERSION
	 */
	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();
		self::skip_without_connected_key();
	}

	/** @since NEXT_VERSION */
	public function setUp(): void {
		parent::setUp();
		$this->activate_connected_claude( self::$editor_user_id );
	}

	/**
	 * Asking for one more section gives a change that fits the page.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_a_section_can_be_added_by_asking(): void {
		wp_set_current_user( self::$editor_user_id );
		update_option( 'plume_chat_model', self::CHEAP_MODEL );
		$sections = [
			"<!-- wp:heading -->\n<h2 class=\"wp-block-heading\">Opening hours</h2>\n<!-- /wp:heading -->",
			"<!-- wp:paragraph -->\n<p>Monday to Friday, 9 to 5.</p>\n<!-- /wp:paragraph -->",
		];
		$page     = self::factory()->post->create(
			[
				'post_type'    => 'page',
				'post_title'   => 'Visit us',
				'post_content' => implode( "\n\n", $sections ),
				'post_author'  => self::$editor_user_id,
			]
		);

		$response = $this->rest_do(
			'POST',
			"/plume/v1/page-changes/{$page}",
			[
				'sections' => $sections,
				'title'    => 'Visit us',
				'request'  => 'Add a new text section at the end saying that parking is free.',
			]
		);
		$data     = $response->get_data();
		wp_delete_post( $page, true );

		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $data ) );
		$this->assertContains( 'add_section', array_column( $data['changes'], 'op' ), (string) wp_json_encode( $data ) );
		$this->assertStringContainsStringIgnoringCase( 'parking', implode( '', array_column( $data['sections'], 'markup' ) ) );
	}
}
