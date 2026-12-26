<?php
/**
 * Integration tests for input validation on POST /plume/v1/settings.
 *
 * The route's `image_provider` argument is checked by `ProviderFactory::is_image_choice()`,
 * so a value that is not a choice is refused with `rest_invalid_param` before the handler
 * runs. These dispatch through a real REST server rather than inspecting the registered
 * arguments.
 *
 * @package Plume\Tests\Integration\Chat
 */

declare( strict_types=1 );

namespace Plume\Tests\Integration\Chat;

use Plume\Tests\Integration\IntegrationTestCase;

/**
 * Integration tests for the values the settings route accepts as an image provider.
 *
 * @since NEXT_VERSION
 */
class SettingsRestValidationTest extends IntegrationTestCase {

	/**
	 * User ID for an administrator, the only role the settings route admits.
	 *
	 * IntegrationTestCase creates an editor and a subscriber only, neither of
	 * which has manage_options, so this class creates its own.
	 *
	 * @since NEXT_VERSION
	 * @var int
	 */
	protected static int $administrator_user_id;

	/**
	 * Create the shared administrator once per class.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();

		self::$administrator_user_id = self::factory()->user->create( [ 'role' => 'administrator' ] );
	}

	/**
	 * Remove the options these tests write, so none can reach a later test class.
	 *
	 * A stored image provider changes which API key the images route asks for, so
	 * a leftover value would turn another class's request into a missing key error.
	 * The deletes are committed on purpose. A request handled mid-test can end the
	 * test case's open transaction early, which makes the writes before it permanent,
	 * and the deletes would then be rolled back along with the rest of tearDown().
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function tearDown(): void {
		delete_option( 'plume_image_provider' );
		delete_option( 'plume_site_voice' );
		self::commit_transaction();
		parent::tearDown();
	}

	/**
	 * T39: an unrecognised provider is refused and the stored option is untouched.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_unknown_image_provider_is_rejected_and_option_unchanged(): void {
		wp_set_current_user( self::$administrator_user_id );
		update_option( 'plume_image_provider', 'gemini' );

		$response = $this->rest_do( 'POST', '/plume/v1/settings', [ 'image_provider' => 'banana' ] );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'rest_invalid_param', $response->get_data()['code'] ?? null );
		$this->assertSame(
			'gemini',
			get_option( 'plume_image_provider' ),
			'A refused request must not reach update_option().'
		);
	}

	/**
	 * T41: a named choice is accepted and stored.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_valid_image_provider_is_accepted_and_stored(): void {
		wp_set_current_user( self::$administrator_user_id );
		update_option( 'plume_image_provider', 'openai' );

		$response = $this->rest_do( 'POST', '/plume/v1/settings', [ 'image_provider' => 'gemini' ] );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'gemini', get_option( 'plume_image_provider' ) );
	}

	/**
	 * T40: a saved 'auto' from an earlier version can be saved again.
	 *
	 * Settings no longer offers it, but a screen holding the old value must not fail to
	 * save the rest of its fields.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_auto_image_provider_is_accepted_and_stored(): void {
		wp_set_current_user( self::$administrator_user_id );
		update_option( 'plume_image_provider', 'openai' );

		$response = $this->rest_do( 'POST', '/plume/v1/settings', [ 'image_provider' => 'auto' ] );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'auto', get_option( 'plume_image_provider' ) );
	}

	/**
	 * T42: a save that does not mention image_provider leaves the option alone.
	 *
	 * This pins the absence of a `default` on the argument. With one, the parameter
	 * would always be present and every unrelated save would rewrite the option.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_a_save_without_image_provider_leaves_the_option_untouched(): void {
		wp_set_current_user( self::$administrator_user_id );
		update_option( 'plume_image_provider', 'openai' );

		$response = $this->rest_do( 'POST', '/plume/v1/settings', [ 'site_voice' => 'Friendly and brief.' ] );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'openai', get_option( 'plume_image_provider' ) );
	}

	/**
	 * The AIs Plume talks to itself are not offered a second time through WordPress.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_an_ai_plume_handles_itself_cannot_be_chosen_through_wordpress(): void {
		wp_set_current_user( self::$administrator_user_id );
		update_option( 'plume_image_provider', 'openai' );

		$response = $this->rest_do( 'POST', '/plume/v1/settings', [ 'image_provider' => 'wp:google' ] );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'openai', get_option( 'plume_image_provider' ) );
	}

	/**
	 * T43: an editor is refused by the permission callback.
	 *
	 * The posted value is deliberately valid. Core validates and sanitises the
	 * arguments before it calls the permission callback (match_request_to_handler()
	 * runs has_valid_params() and sanitize_params(), then dispatch() checks the
	 * permission), so an invalid value would return 400 and never prove the 403.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_editor_cannot_save_settings(): void {
		wp_set_current_user( self::$editor_user_id );

		$response = $this->rest_do( 'POST', '/plume/v1/settings', [ 'image_provider' => 'gemini' ] );

		$this->assertSame( 403, $response->get_status() );
	}
}
