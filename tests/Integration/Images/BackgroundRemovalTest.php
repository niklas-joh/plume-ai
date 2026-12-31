<?php
/**
 * Integration tests for removing a photo's background.
 *
 * Real WordPress, media library, roles and REST routes. The Plume service is answered by the
 * test, so what the plugin sends it, and when, is checked rather than assumed.
 *
 * @package Plume\Tests\Integration\Images
 */

declare( strict_types=1 );

namespace Plume\Tests\Integration\Images;

use Plume\Core\Connection;
use Plume\Modules\Images\BackgroundRemoval;
use Plume\Proxy\SiteRegistration;
use Plume\Tests\Integration\IntegrationTestCase;

/**
 * Who may use it, what leaves the site, and what is saved.
 *
 * @since NEXT_VERSION
 */
class BackgroundRemovalTest extends IntegrationTestCase {

	private const SECRET_NOTE = 'taken-at-home';

	/** Options these tests write: a REST request commits the test's transaction. */
	private const OPTIONS = [
		Connection::OPTION,
		Connection::OWN_WRITER_OPTION,
		SiteRegistration::OPTION_TOKEN,
		SiteRegistration::OPTION_SECRET,
		SiteRegistration::OPTION_PHOTO_TOKEN,
		'plume_photo_secret',
		'plume_site_tier',
		'plume_reg_backoff',
	];

	/** @var array<int, array{url: string, args: array<string, mixed>}> Requests that left the site. */
	private array $sent = [];

	/** @var array{0: int, 1: string}|null The service's answer to a photo, null for a picture. */
	private ?array $answer = null;

	public function setUp(): void {
		parent::setUp();
		$this->forget();
		$this->sent   = [];
		$this->answer = null;
		update_option( SiteRegistration::OPTION_TOKEN, 'test-site-token' );
		update_option( Connection::OPTION, Connection::MANAGED );
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		add_filter( 'pre_http_request', [ $this, 'service' ], 10, 3 );
	}

	public function tearDown(): void {
		remove_filter( 'pre_http_request', [ $this, 'service' ], 10 );
		$this->remove_added_uploads();
		$this->forget();
		self::commit_transaction();
		parent::tearDown();
	}

	private function forget(): void {
		foreach ( self::OPTIONS as $option ) {
			delete_option( $option );
		}
		delete_transient( 'plume_reg_backoff' );
	}

	/**
	 * The Plume service.
	 *
	 * @param mixed                $result Unused.
	 * @param array<string, mixed> $args   Request arguments.
	 * @param string               $url    Address.
	 * @return array<string, mixed>|\WP_Error
	 */
	public function service( $result, array $args, string $url ) {
		$this->sent[] = [
			'url'  => $url,
			'args' => $args,
		];
		if ( str_ends_with( $url, '/activation-challenge' ) ) {
			return self::reply( 200, '{"challenge":"abc123"}' );
		}
		if ( str_ends_with( $url, '/register' ) ) {
			return self::reply( 200, '{"token":"photo-only-token","tier":"pro_managed","tier_sync_secret":"photo-secret"}' );
		}
		if ( ! str_ends_with( $url, '/v1/images/background' ) ) {
			return new \WP_Error( 'blocked', 'No other request in this test.' );
		}
		return null === $this->answer ? self::reply( 200, self::cut_out() ) : self::reply( ...$this->answer );
	}

	/** @return array<string, mixed> */
	private static function reply( int $status, string $body ): array {
		return [
			'response' => [ 'code' => $status ],
			'headers'  => [],
			'body'     => $body,
			'cookies'  => [],
		];
	}

	/** A small WebP, as the service answers. */
	private static function cut_out(): string {
		$image = imagecreatetruecolor( 40, 30 );
		ob_start();
		imagewebp( $image );
		return (string) ob_get_clean();
	}

	/** A JPEG in the media library that carries a hidden note. */
	private function photo( int $author = 0 ): int {
		$image = imagecreatetruecolor( 40, 30 );
		ob_start();
		imagejpeg( $image );
		$jpeg = (string) ob_get_clean();
		$note = "\xFF\xFE" . pack( 'n', strlen( self::SECRET_NOTE ) + 2 ) . self::SECRET_NOTE;
		$file = get_temp_dir() . 'plume-cup-' . wp_generate_password( 6, false ) . '.jpg';
		file_put_contents( $file, substr( $jpeg, 0, 2 ) . $note . substr( $jpeg, 2 ) );

		$id = self::factory()->attachment->create_upload_object( $file );
		wp_update_post(
			[
				'ID'          => $id,
				'post_title'  => 'Blue cup',
				'post_author' => $author > 0 ? $author : get_current_user_id(),
			]
		);
		update_post_meta( $id, '_wp_attachment_image_alt', 'A blue cup' );

		return $id;
	}

	/**
	 * A JPEG in the media library that carries an EXIF Orientation=6 tag, so BackgroundRemoval
	 * must rotate it via upright() before stripping metadata and sending.
	 */
	private function sideways_photo(): int {
		$image = imagecreatetruecolor( 40, 30 );
		ob_start();
		imagejpeg( $image );
		$jpeg = (string) ob_get_clean();
		imagedestroy( $image );

		// Minimal APP1/EXIF segment: little-endian TIFF with one IFD entry, Orientation=6 (90° CW).
		$exif_data     = "Exif\x00\x00"
			. 'II'                   // Little-endian byte order.
			. "\x2A\x00"             // TIFF magic: 42.
			. "\x08\x00\x00\x00"    // IFD0 at offset 8 from TIFF start.
			. "\x01\x00"             // One IFD entry.
			. "\x12\x01"             // Tag 0x0112: Orientation.
			. "\x03\x00"             // Type: SHORT.
			. "\x01\x00\x00\x00"    // Count: 1.
			. "\x06\x00\x00\x00"    // Value: 6 (90° clockwise).
			. "\x00\x00\x00\x00";   // Next IFD offset: none.
		$app1          = "\xFF\xE1" . pack( 'n', strlen( $exif_data ) + 2 ) . $exif_data;
		$jpeg_sideways = "\xFF\xD8" . $app1 . substr( $jpeg, 2 );

		$file = get_temp_dir() . 'plume-sideways-' . wp_generate_password( 6, false ) . '.jpg';
		file_put_contents( $file, $jpeg_sideways );

		$id = self::factory()->attachment->create_upload_object( $file );
		wp_update_post(
			[
				'ID'          => $id,
				'post_title'  => 'Sideways photo',
				'post_author' => get_current_user_id(),
			]
		);

		// Restore the orientation tag if WordPress auto-rotated during metadata generation,
		// so the test always exercises the upright() path.
		file_put_contents( (string) get_attached_file( $id ), $jpeg_sideways );

		return $id;
	}

	/** @param array<string, mixed> $params Further parameters. */
	private function ask( int $id, array $params = [] ): \WP_REST_Response {
		return $this->rest_do( 'POST', '/plume/v1/images/background', [ 'attachment_id' => $id ] + $params );
	}

	/** @return string[] Addresses the site contacted. */
	private function contacted(): array {
		return array_map( static fn( $request ) => (string) wp_parse_url( $request['url'], PHP_URL_PATH ), $this->sent );
	}

	private function pictures(): int {
		return (int) wp_count_posts( 'attachment' )->inherit;
	}

	private function button( int $id ): string {
		return (string) ( BackgroundRemoval::add_button( [], get_post( $id ) )['plume_background']['html'] ?? '' );
	}

	public function test_it_saves_a_new_picture_and_leaves_the_photo_as_it_was(): void {
		$id     = $this->photo();
		$before = md5_file( get_attached_file( $id ) );

		$response = $this->ask( $id );

		$this->assertSame( 200, $response->get_status() );
		$new = $response->get_data()['id'];
		$this->assertNotSame( $id, $new );
		$this->assertStringEndsWith( '-no-background.webp', get_attached_file( $new ) );
		$this->assertSame( 'image/webp', get_post_mime_type( $new ) );
		$this->assertSame( 'Blue cup', get_the_title( $new ) );
		$this->assertSame( 'A blue cup', get_post_meta( $new, '_wp_attachment_image_alt', true ) );
		$this->assertSame( $before, md5_file( get_attached_file( $id ) ) );
	}

	public function test_it_sends_the_photo_without_its_hidden_details_and_follows_no_redirect(): void {
		$this->ask( $this->photo() );

		$this->assertSame( [ '/v1/images/background' ], $this->contacted() );
		$args = $this->sent[0]['args'];
		$this->assertStringStartsWith( "\xFF\xD8", $args['body'] );
		$this->assertStringNotContainsString( self::SECRET_NOTE, $args['body'] );
		$this->assertSame( 'Bearer test-site-token', $args['headers']['Authorization'] );
		$this->assertSame( 0, $args['redirection'] );
	}

	public function test_a_sideways_jpeg_is_straightened_before_sending_and_leaves_no_temp_files(): void {
		$id      = $this->sideways_photo();
		$tmp_dir = get_temp_dir();
		$before  = glob( $tmp_dir . 'plume-photo*' ) ?: [];

		$response = $this->ask( $id );

		$this->assertSame( 200, $response->get_status() );
		$args = $this->sent[0]['args'];
		$this->assertStringStartsWith( "\xFF\xD8", $args['body'] );
		$this->assertStringNotContainsString( "Exif\x00\x00", $args['body'] );
		$after = glob( $tmp_dir . 'plume-photo*' ) ?: [];
		$this->assertSame( $before, $after, 'Temp files from upright() must all be cleaned up.' );
	}

	public function test_only_someone_who_may_upload_and_edit_the_picture_may_use_it(): void {
		$id = $this->photo();

		foreach ( [ 'contributor', 'author', 'subscriber' ] as $role ) {
			wp_set_current_user( self::factory()->user->create( [ 'role' => $role ] ) );

			$this->assertSame( 403, $this->ask( $id )->get_status(), $role );
			$this->assertSame( '', $this->button( $id ), $role );
			if ( function_exists( 'wp_get_ability' ) ) {
				$this->assertNotTrue( wp_get_ability( 'plume/remove-image-background' )->check_permissions( [ 'attachment_id' => $id ] ), $role );
			}
		}
		$this->assertSame( [], $this->sent );
	}

	public function test_the_ability_does_what_the_button_does(): void {
		if ( ! function_exists( 'wp_get_ability' ) ) {
			$this->markTestSkipped( 'WordPress has no abilities.' );
		}
		$ability = wp_get_ability( 'plume/remove-image-background' );

		$result = $ability->execute( [ 'attachment_id' => $this->photo() ] );

		$this->assertSame( 'image/webp', get_post_mime_type( $result['attachment_id'] ) );
		$this->assertFalse( (bool) $ability->get_meta_item( 'show_in_rest' ) );
	}

	/** @return array<string, array{0: string}> */
	public static function not_photos(): array {
		return [
			'a document' => [ 'application/pdf' ],
			'a GIF'      => [ 'image/gif' ],
		];
	}

	/** @dataProvider not_photos */
	public function test_nothing_is_sent_for_a_file_that_is_not_a_photo( string $mime ): void {
		$id = self::factory()->attachment->create( [ 'post_mime_type' => $mime ] );

		$response = $this->ask( $id );

		$this->assertSame( [ 422, 'photo_unusable' ], [ $response->get_status(), $response->get_data()['code'] ] );
		$this->assertSame( '', $this->button( $id ) );
		$this->assertSame( [], $this->sent );
	}

	public function test_nothing_outside_the_uploads_folder_is_sent(): void {
		$id      = $this->photo();
		$outside = get_temp_dir() . 'plume-outside.jpg';
		copy( get_attached_file( $id ), $outside );
		update_post_meta( $id, '_wp_attached_file', $outside );

		$this->assertSame( 'photo_unusable', $this->ask( $id )->get_data()['code'] );
		$this->assertSame( [], $this->sent );
		wp_delete_file( $outside );
	}

	public function test_a_limit_leaves_the_library_as_it_was_and_says_when_to_try_again(): void {
		$id           = $this->photo();
		$this->answer = [ 403, '{"code":"cutout_limit_site","error":"Worker words"}' ];
		$before       = $this->pictures();

		$response = $this->ask( $id );

		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( 'This month\'s background removals are used. Try again from the 1st of next month.', $response->get_data()['message'] );
		$this->assertSame( $before, $this->pictures() );
	}

	public function test_an_answer_that_is_not_a_picture_is_not_saved(): void {
		$id           = $this->photo();
		$this->answer = [ 200, '<?php echo 1;' ];
		$before       = $this->pictures();

		$response = $this->ask( $id );

		$this->assertSame( 'media_save_failed', $response->get_data()['code'] );
		$this->assertSame( $before, $this->pictures() );
	}

	public function test_a_site_with_its_own_ai_is_offered_to_connect_and_nothing_is_sent_before(): void {
		update_option( Connection::OPTION, Connection::CONNECTED );
		delete_option( SiteRegistration::OPTION_TOKEN );
		$id = $this->photo();

		$response = $this->ask( $id );

		$this->assertSame( 'photos_not_connected', $response->get_data()['code'] );
		$this->assertSame( [], $this->sent );
		$this->assertStringContainsString( 'Connect and remove background', $this->button( $id ) );
		$this->assertStringContainsString( 'sends this site', $this->button( $id ) );
	}

	public function test_only_an_administrator_can_connect(): void {
		update_option( Connection::OPTION, Connection::CONNECTED );
		delete_option( SiteRegistration::OPTION_TOKEN );
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );
		$id = $this->photo();

		$response = $this->ask( $id, [ 'connect' => true ] );

		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( [], $this->sent );
		$this->assertStringNotContainsString( '<button', $this->button( $id ) );
	}

	public function test_connecting_for_photos_changes_nothing_about_how_the_site_writes(): void {
		update_option( Connection::OPTION, Connection::CONNECTED );
		delete_option( SiteRegistration::OPTION_TOKEN );
		update_option( 'plume_site_tier', 'free' );
		$id = $this->photo();

		$response = $this->ask( $id, [ 'connect' => true ] );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( [ '/activation-challenge', '/register', '/v1/images/background' ], $this->contacted() );
		$this->assertSame( 'Bearer photo-only-token', $this->sent[2]['args']['headers']['Authorization'] );
		$this->assertSame( Connection::CONNECTED, get_option( Connection::OPTION ) );
		$this->assertFalse( get_option( SiteRegistration::OPTION_TOKEN ) );
		$this->assertFalse( get_option( SiteRegistration::OPTION_SECRET ) );
		$this->assertSame( 'free', get_option( 'plume_site_tier' ) );
		$this->assertSame( '', SiteRegistration::get_site_token() );
		$this->assertStringNotContainsString( 'photo-only-token', (string) wp_json_encode( $response->get_data() ) . $this->button( $id ) );

		// A site with nothing chosen is not taken to be on Plume credits because of it.
		delete_option( Connection::OPTION );
		Connection::catch_up();
		$this->assertSame( '', Connection::get() );
	}

	public function test_a_rejected_photo_token_is_the_only_thing_dropped(): void {
		update_option( Connection::OPTION, Connection::CONNECTED );
		update_option( SiteRegistration::OPTION_PHOTO_TOKEN, 'old-photo-token' );
		$this->answer = [ 401, '{"code":"unauthorised"}' ];

		$response = $this->ask( $this->photo() );

		$this->assertSame( 'token_refused', $response->get_data()['code'] );
		$this->assertFalse( get_option( SiteRegistration::OPTION_PHOTO_TOKEN ) );
		$this->assertSame( 'test-site-token', get_option( SiteRegistration::OPTION_TOKEN ) );
	}

	public function test_a_site_waiting_for_a_choice_of_connection_contacts_nothing(): void {
		update_option( Connection::OWN_WRITER_OPTION, 1 );
		delete_option( Connection::OPTION );
		$id = $this->photo();

		$response = $this->ask( $id, [ 'connect' => true ] );

		$this->assertSame( 'connection_not_chosen', $response->get_data()['code'] );
		$this->assertSame( [], $this->sent );
		$this->assertStringNotContainsString( 'plume-remove-background', $this->button( $id ) );
	}

	public function test_a_file_that_cannot_be_used_connects_nothing(): void {
		update_option( Connection::OPTION, Connection::CONNECTED );
		delete_option( SiteRegistration::OPTION_TOKEN );
		$id = self::factory()->attachment->create( [ 'post_mime_type' => 'application/pdf' ] );

		$response = $this->ask( $id, [ 'connect' => true ] );

		$this->assertSame( 'photo_unusable', $response->get_data()['code'] );
		$this->assertSame( [], $this->sent );
	}

	public function test_a_later_move_to_plume_credits_keeps_the_secret_the_service_sent_once(): void {
		update_option( SiteRegistration::OPTION_PHOTO_TOKEN, 't' );
		update_option( 'plume_photo_secret', 'photo-secret' );
		delete_option( SiteRegistration::OPTION_TOKEN );
		remove_filter( 'pre_http_request', [ $this, 'service' ], 10 );
		$without_secret = static fn( $result, $args, $url ) => self::reply( 200, str_ends_with( $url, '/register' ) ? '{"token":"t","tier":"free"}' : '{"challenge":"abc123"}' );
		add_filter( 'pre_http_request', $without_secret, 10, 3 );

		SiteRegistration::register();

		remove_filter( 'pre_http_request', $without_secret, 10 );
		$this->assertSame( 'photo-secret', get_option( SiteRegistration::OPTION_SECRET ) );
	}
}
