<?php
/**
 * Integration tests for input validation on POST /plume/v1/settings.
 *
 * The route's `image_provider` argument declares a schema `enum` and no callbacks,
 * so WordPress injects `rest_parse_request_arg` and an unrecognised value is
 * refused with `rest_invalid_param` before the handler runs. These are the first
 * assertions in the suite that the enum actually bites, so they dispatch through a
 * real REST server rather than inspecting the registered arguments.
 *
 * @package Plume\Tests\Integration\Chat
 */

declare( strict_types=1 );

namespace Plume\Tests\Integration\Chat;

use Plume\Tests\Integration\IntegrationTestCase;

/**
 * Integration tests for the settings route's provider allow-list.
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
	 * T41: a value from the allow-list is accepted and stored.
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
	 * T40: 'auto' is accepted and stored verbatim.
	 *
	 * The previous slice could not assert this, because its enum rejected 'auto' and a
	 * test that posted it would have asserted a 400 and then been inverted here. This
	 * is the first end-to-end evidence that choosing Automatic survives a save, which
	 * matters because the option is read back by both resolvers and by GET /settings.
	 *
	 * Note the option is stored as the literal route value, not resolved to a provider.
	 * Resolution happens per request, so a site keeps its choice when a later phase
	 * teaches the factory to reach the WordPress AI Client.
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
	 * T44: GET /settings returns the stored 'auto' verbatim, not the resolved provider.
	 *
	 * Pins the contract that resolution happens per request in the resolvers, not in
	 * get_settings(). A future change that calls resolve_image_slug() inside
	 * get_settings() instead of reading the raw option would break this.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_get_settings_returns_auto_image_provider_verbatim(): void {
		wp_set_current_user( self::$administrator_user_id );
		update_option( 'plume_image_provider', 'auto' );

		$response = $this->rest_do( 'GET', '/plume/v1/settings' );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'auto', $response->get_data()['image_provider'] );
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
