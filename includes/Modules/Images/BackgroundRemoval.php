<?php
/**
 * Remove the background of a photo in the media library.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Modules\Images;

use Plume\Admin\ScreenAssets;
use Plume\Core\Access;
use Plume\Core\Connection;
use Plume\Core\RestApi;
use Plume\Modules\Concerns\BuildsRestErrorResponse;
use Plume\Modules\Seo\ImageMetadata;
use Plume\Proxy\ProxyClient;
use Plume\Proxy\SiteRegistration;
use Plume\Telemetry\PrivacyPolicy;
use Plume\Tools\ToolPermissions;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One button on a photo's details in the media library. Plume's service takes the background
 * away, and the result is saved as a new picture: the original is never changed.
 *
 * It is free and uses no Plume credits, whichever AI the site writes with. remove() is the one
 * way in, for the button's REST route and for the ability. Part of the Images module.
 *
 * @since NEXT_VERSION
 */
final class BackgroundRemoval {

	use BuildsRestErrorResponse;

	/** Kinds of picture the service takes. */
	private const TYPES = [ 'image/jpeg', 'image/png', 'image/webp' ];

	/**
	 * Hook up the button, its route and the ability.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function register(): void {
		\add_action( 'rest_api_init', [ self::class, 'register_routes' ] );
		\add_action( 'wp_abilities_api_init', [ self::class, 'register_ability' ] );
		\add_filter( 'attachment_fields_to_edit', [ self::class, 'add_button' ], 10, 2 );
		// Every media window, in the block editor and page builders too.
		\add_action( 'wp_enqueue_media', [ self::class, 'enqueue' ] );
		\add_action( 'admin_enqueue_scripts', [ self::class, 'enqueue_on_edit_screen' ] );
	}

	/**
	 * Register `POST plume/v1/images/background`.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function register_routes(): void {
		RestApi::register(
			'/images/background',
			[ self::class, 'check_permission' ],
			[
				'methods'  => 'POST',
				'callback' => [ self::class, 'handle' ],
				'args'     => [
					'attachment_id' => [
						'required'          => true,
						'type'              => 'integer',
						'sanitize_callback' => 'absint',
					],
					// Set by the button that says it connects the site first.
					'connect'       => [
						'type'    => 'boolean',
						'default' => false,
					],
				],
			]
		);
	}

	/**
	 * Whether the current user may remove this picture's background.
	 *
	 * @since NEXT_VERSION
	 * @param int $attachment_id Picture.
	 * @return bool
	 */
	public static function may_remove( int $attachment_id ): bool {
		return Access::allows( \get_current_user_id() )
			&& \current_user_can( 'upload_files' )
			&& \current_user_can( 'edit_post', $attachment_id );
	}

	/**
	 * Permission check of the route. Connecting the site is an administrator's choice.
	 *
	 * @since NEXT_VERSION
	 * @param \WP_REST_Request $request Incoming request.
	 * @return bool
	 */
	public static function check_permission( \WP_REST_Request $request ): bool {
		return self::may_remove( \absint( $request->get_param( 'attachment_id' ) ) )
			&& ( ! $request->get_param( 'connect' ) || \current_user_can( 'manage_options' ) );
	}

	/**
	 * Answer the button.
	 *
	 * @since NEXT_VERSION
	 * @param \WP_REST_Request $request Incoming request.
	 * @return \WP_REST_Response `{ id, url }` of the new picture, or an error.
	 */
	public static function handle( \WP_REST_Request $request ): \WP_REST_Response {
		if ( $request->get_param( 'connect' ) && '' === SiteRegistration::get_photo_token() && ! Connection::allows_managed() ) {
			$error = SiteRegistration::connect_photos();
			if ( null !== $error ) {
				return self::failure( self::connection_error( $error ) );
			}
		}

		$new_id = self::remove( (int) $request->get_param( 'attachment_id' ) );
		if ( \is_wp_error( $new_id ) ) {
			return self::failure( $new_id );
		}

		return new \WP_REST_Response(
			[
				'id'  => $new_id,
				'url' => (string) \get_edit_post_link( $new_id, 'raw' ),
			]
		);
	}

	/**
	 * Save a copy of a photo with its background made transparent. Callers check may_remove().
	 *
	 * @since NEXT_VERSION
	 * @param int $attachment_id Photo.
	 * @return int|WP_Error The new attachment's ID, or an error whose data holds a `status`.
	 */
	public static function remove( int $attachment_id ): int|WP_Error {
		// A site that waits for a choice of connection contacts no service.
		if ( Connection::must_choose() ) {
			return new WP_Error( 'connection_not_chosen', Connection::refusal_message(), [ 'status' => 422 ] );
		}

		// Read before anything is sent, so that a file that cannot be used connects nothing.
		$photo = self::photo( $attachment_id );
		if ( \is_wp_error( $photo ) ) {
			return $photo;
		}

		if ( '' === SiteRegistration::get_photo_token() ) {
			if ( ! Connection::allows_managed() ) {
				return new WP_Error( 'photos_not_connected', \__( 'Background removal runs on Plume\'s service. Connect this site first.', 'plume' ), [ 'status' => 409 ] );
			}
			$error = SiteRegistration::ensure_registered();
			if ( null !== $error ) {
				return self::connection_error( $error );
			}
		}

		$picture = ProxyClient::remove_background( SiteRegistration::get_photo_token(), $photo );
		if ( \is_wp_error( $picture ) ) {
			if ( 'token_refused' === $picture->get_error_code() ) {
				// The site's own token is renewed; the one kept for photos needs connecting again.
				if ( '' === SiteRegistration::get_site_token() ) {
					SiteRegistration::forget_photo_token();
				} else {
					SiteRegistration::forget_token();
				}
			}
			return $picture;
		}

		return self::save( $attachment_id, $picture );
	}

	/**
	 * Register the ability. It cannot connect a site: that is the button's job.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function register_ability(): void {
		$id_schema = [
			'type'       => 'object',
			'properties' => [ 'attachment_id' => [ 'type' => 'integer' ] ],
			'required'   => [ 'attachment_id' ],
		];

		\wp_register_ability(
			'plume/remove-image-background',
			[
				'label'               => \__( 'Remove a photo\'s background', 'plume' ),
				'description'         => \__( 'Save a copy of a photo in the media library with its background made transparent.', 'plume' ),
				'category'            => 'plume-content',
				'input_schema'        => $id_schema,
				'output_schema'       => $id_schema,
				'execute_callback'    => static function ( $input ) {
					$new_id = self::remove( (int) $input['attachment_id'] );
					return \is_wp_error( $new_id ) ? $new_id : [ 'attachment_id' => $new_id ];
				},
				'permission_callback' => static fn( $input = null ): bool => self::may_remove( (int) ( $input['attachment_id'] ?? 0 ) )
					&& null === ToolPermissions::tool_refusal( true, null, 'images' ),
				'meta'                => [
					'annotations'  => [
						'readonly'    => false,
						'destructive' => false,
					],
					'show_in_rest' => false,
				],
			]
		);
	}

	/**
	 * Add the button to a photo's details.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, mixed> $fields Fields of the attachment form.
	 * @param \WP_Post             $post   Attachment.
	 * @return array<string, mixed>
	 */
	public static function add_button( array $fields, \WP_Post $post ): array {
		if ( ! in_array( $post->post_mime_type, self::TYPES, true ) || Connection::must_choose() || ! self::may_remove( $post->ID ) ) {
			return $fields;
		}

		$connected = '' !== SiteRegistration::get_photo_token() || Connection::allows_managed();
		if ( ! $connected && ! \current_user_can( 'manage_options' ) ) {
			$html = \esc_html__( 'Ask an administrator to connect this site to Plume, to remove backgrounds.', 'plume' );
		} else {
			$html = sprintf(
				'<button type="button" class="button plume-remove-background" data-id="%1$d" data-connect="%2$d">%3$s</button>',
				$post->ID,
				$connected ? 0 : 1,
				\esc_html( $connected ? \__( 'Remove background', 'plume' ) : \__( 'Connect and remove background', 'plume' ) )
			);
			if ( ! $connected ) {
				$html .= sprintf(
					'<p class="description">%1$s <a href="%2$s" target="_blank" rel="noopener">%3$s</a>, <a href="%4$s" target="_blank" rel="noopener">%5$s</a></p>',
					\esc_html__( 'Background removal runs on Plume\'s service. Connecting sends this site\'s address.', 'plume' ),
					\esc_url( PLUME_WEBSITE_URL . '/terms-of-service.html' ),
					\esc_html__( 'Terms', 'plume' ),
					\esc_url( PrivacyPolicy::POLICY_URL . '.html' ),
					\esc_html__( 'Privacy policy', 'plume' )
				);
			}
			$html .= '<p class="plume-remove-background__status" role="status"></p>';
		}

		$fields['plume_background'] = [
			'label' => \__( 'Background', 'plume' ),
			'input' => 'html',
			'html'  => $html,
		];

		return $fields;
	}

	/**
	 * Load the button's script.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function enqueue(): void {
		ScreenAssets::enqueue_script( 'background' );
	}

	/**
	 * Load it on the edit screen of a picture, which has the same fields and no media window.
	 *
	 * @since NEXT_VERSION
	 * @param string $hook Current admin page.
	 * @return void
	 */
	public static function enqueue_on_edit_screen( string $hook ): void {
		if ( 'post.php' === $hook && 'attachment' === \get_post_type() ) {
			self::enqueue();
		}
	}

	/**
	 * The bytes to send: the picture's 2048 px size where WordPress made one, else the file
	 * itself, always from the uploads folder and without its hidden details.
	 *
	 * @param int $attachment_id Attachment.
	 * @return string|WP_Error
	 */
	private static function photo( int $attachment_id ): string|WP_Error {
		$unusable = new WP_Error( 'photo_unusable', \__( 'This picture cannot be used. Choose a JPEG, PNG or WebP photo from this site\'s uploads.', 'plume' ), [ 'status' => 422 ] );
		if ( ! in_array( \get_post_mime_type( $attachment_id ), self::TYPES, true ) ) {
			return $unusable;
		}

		$uploads = \wp_get_upload_dir();
		$base    = realpath( (string) $uploads['basedir'] );
		$size    = \image_get_intermediate_size( $attachment_id, '2048x2048' );
		$path    = is_array( $size ) && ! empty( $size['path'] )
			? rtrim( (string) $uploads['basedir'], '/\\' ) . '/' . ltrim( (string) $size['path'], '/\\' )
			: (string) \get_attached_file( $attachment_id );
		$real    = '' !== $path ? realpath( $path ) : false;
		// A tampered _wp_attached_file must not send another local file anywhere.
		if ( false === $base || false === $real || ! str_starts_with( $real, $base . DIRECTORY_SEPARATOR ) ) {
			return $unusable;
		}

		$mime = \wp_get_image_mime( $real );
		if ( ! in_array( $mime, self::TYPES, true ) ) {
			return $unusable;
		}
		$too_large = new WP_Error( 'photo_too_large', \__( 'This photo is too large to send.', 'plume' ), [ 'status' => 413 ] );
		if ( (int) filesize( $real ) > ProxyClient::CUTOUT_MAX_BYTES ) {
			return $too_large;
		}

		// Removing the tag of a sideways JPEG would leave it sideways, so it is turned first.
		$bytes = ImageMetadata::is_turned( $real, $mime )
			? self::upright( $real )
			: file_get_contents( $real ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local file inside uploads, checked above.
		$clean = is_string( $bytes ) ? ImageMetadata::strip( $mime, $bytes ) : null;
		if ( null === $clean ) {
			return $unusable;
		}

		return strlen( $clean ) > ProxyClient::CUTOUT_MAX_BYTES ? $too_large : $clean;
	}

	/**
	 * A sideways JPEG, turned the right way up by the image editor.
	 *
	 * @param string $path JPEG inside uploads.
	 * @return string|null Its bytes, or null when the editor cannot turn it.
	 */
	private static function upright( string $path ): ?string {
		require_once ABSPATH . 'wp-admin/includes/file.php';

		\wp_raise_memory_limit( 'image' );
		$editor = \wp_get_image_editor( $path );
		if ( \is_wp_error( $editor ) || \is_wp_error( $editor->maybe_exif_rotate() ) ) {
			return null;
		}

		$tmp = \wp_tempnam( 'plume-photo' );
		// A site can have JPEGs saved as another format. This copy has to stay JPEG.
		$keep_jpeg = static function ( $formats ) {
			unset( $formats['image/jpeg'] );
			return $formats;
		};
		\add_filter( 'image_editor_output_format', $keep_jpeg, PHP_INT_MAX );
		$saved = null;
		try {
			$saved = $editor->save( $tmp, 'image/jpeg' );
			if ( \is_wp_error( $saved ) ) {
				return null;
			}
			$bytes = file_get_contents( $saved['path'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Temp file written by the image editor.
			return false === $bytes ? null : $bytes;
		} finally {
			\remove_filter( 'image_editor_output_format', $keep_jpeg, PHP_INT_MAX );
			\wp_delete_file( $tmp );
			if ( is_array( $saved ) && $saved['path'] !== $tmp ) {
				\wp_delete_file( $saved['path'] );
			}
		}
	}

	/**
	 * Save the answer as a new picture next to the original.
	 *
	 * @param int    $attachment_id The original.
	 * @param string $picture       Bytes of the answer.
	 * @return int|WP_Error
	 */
	private static function save( int $attachment_id, string $picture ): int|WP_Error {
		$original = \get_post( $attachment_id );
		$file     = (string) \get_attached_file( $attachment_id );
		// WordPress's own suffixes would be carried into the new name.
		$name   = (string) preg_replace( '/-(scaled|rotated)$/', '', pathinfo( $file, PATHINFO_FILENAME ) );
		$parent = (int) ( $original->post_parent ?? 0 );

		$new_id = ImageDrafts::add_to_library(
			\sanitize_file_name( $name . '-no-background.webp' ),
			static fn( string $tmp ): bool => false !== file_put_contents( $tmp, $picture ) // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- A temporary file from wp_tempnam().
				&& 'image/webp' === \wp_get_image_mime( $tmp ),
			$parent > 0 && \current_user_can( 'edit_post', $parent ) ? $parent : 0,
			(string) ( $original->post_title ?? '' ),
			[
				'post_content' => (string) ( $original->post_content ?? '' ),
				'post_excerpt' => (string) ( $original->post_excerpt ?? '' ),
			],
			(string) \get_post_meta( $attachment_id, '_wp_attachment_image_alt', true )
		);

		if ( \is_wp_error( $new_id ) ) {
			return new WP_Error( 'media_save_failed', \__( 'The new picture could not be saved to the media library.', 'plume' ), [ 'status' => 500 ] );
		}

		return $new_id;
	}

	/**
	 * What to say when the site could not be connected. The other messages speak of chat.
	 *
	 * @param WP_Error $error From SiteRegistration.
	 * @return WP_Error
	 */
	private static function connection_error( WP_Error $error ): WP_Error {
		$message = in_array( $error->get_error_code(), [ 'site_unreachable', 'connection_not_chosen' ], true )
			? $error->get_error_message()
			: \__( 'Could not connect to Plume\'s service. Please try again in a few minutes.', 'plume' );

		return new WP_Error( $error->get_error_code(), $message, [ 'status' => 503 ] );
	}

	/**
	 * The REST answer for an error.
	 *
	 * @param WP_Error $error Error whose data holds a `status`.
	 * @return \WP_REST_Response
	 */
	private static function failure( WP_Error $error ): \WP_REST_Response {
		$data = $error->get_error_data();

		return self::error_response( $error->get_error_message(), (string) $error->get_error_code(), (int) ( $data['status'] ?? 500 ) );
	}
}
