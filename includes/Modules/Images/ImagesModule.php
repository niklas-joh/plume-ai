<?php
/**
 * Images module — REST routes and asset enqueuing for AI image generation.
 *
 * @package Plume
 */

declare( strict_types=1 );
namespace Plume\Modules\Images;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Plume\Admin\AdminMenu;
use Plume\Modules\Concerns\BuildsRestErrorResponse;
use Plume\Providers\ProviderFactory;
use Plume\Settings\ProviderSettings;
use Plume\Telemetry\ErrorCodes;
use Plume\Telemetry\Surface;
use Plume\Telemetry\Telemetry;
use Plume\Tiers\CreditStatus;
use Plume\Tiers\TierManager;

/**
 * Registers the image-generation admin assets and REST route.
 *
 * Multiple images are generated in a loop; partial failures are reported
 * via a 207 Multi-Status response rather than aborting the entire request.
 */
class ImagesModule {

	use BuildsRestErrorResponse;

	/**
	 * Register WordPress hooks for this module.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public static function register(): void {
		\add_action( 'admin_enqueue_scripts', [ self::class, 'enqueue_assets' ] );
		\add_action( 'rest_api_init', [ self::class, 'register_routes' ] );
	}

	/**
	 * Enqueue image-module assets on the images admin page only.
	 *
	 * @since 1.0.0
	 * @param string $hook Current admin page hook suffix (unused; page detection uses $_GET).
	 * @return void
	 */
	public static function enqueue_assets( string $hook ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Required by admin_enqueue_scripts hook signature.
		// Only load on the images admin page.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only page detection, never output.
		if ( sanitize_key( \wp_unslash( $_GET['page'] ?? '' ) ) !== 'plume-images' ) {
			return;
		}

		$asset_file = PLUME_DIR . 'assets/images/index.asset.php';
		$asset      = file_exists( $asset_file )
			? require $asset_file
			: [
				'dependencies' => [],
				'version'      => PLUME_VERSION,
			];

		\wp_enqueue_script(
			'plume-images',
			PLUME_URL . 'assets/images/index.js',
			array_merge( $asset['dependencies'], [ 'wp-element', 'wp-api-fetch', 'wp-i18n' ] ),
			$asset['version'],
			true
		);

		\wp_set_script_translations( 'plume-images', 'plume', PLUME_DIR . 'languages' );

		\wp_localize_script(
			'plume-images',
			'plumeData',
			[
				'nonce'         => \wp_create_nonce( 'wp_rest' ),
				'restUrl'       => \esc_url_raw( \rest_url( 'plume/v1' ) ),
				'isPaid'        => TierManager::is_paid(),
				'adminUrl'      => \esc_url_raw( \admin_url() ),
				'websiteUrl'    => PLUME_WEBSITE_URL,
				'settingsUrl'   => AdminMenu::settings_url(),
				'creditStatus'  => CreditStatus::for_user(),
				'flowUrls'      => AdminMenu::flow_urls(),
				// Nested so the boolean survives: wp_localize_script() casts top-level
				// scalars to strings.
				'imageProvider' => self::image_provider_status(),
			]
		);

		// wp-components: the screen renders a core Notice, whose styles are not
		// loaded on every admin page in every supported WordPress version.
		\wp_enqueue_style(
			'plume-images',
			PLUME_URL . 'assets/images/index.css',
			[ 'wp-components' ],
			$asset['version']
		);
	}

	/**
	 * Register the /plume/v1/images/generate REST route.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public static function register_routes(): void {
		\register_rest_route(
			'plume/v1',
			'/images/generate',
			[
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => [ self::class, 'handle_generate' ],
				'permission_callback' => function () {
					return \current_user_can( 'upload_files' );
				},
				'args'                => [
					'prompt'       => [
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_textarea_field',
					],
					'aspect_ratio' => [
						'required' => false,
						'type'     => 'string',
						// No sanitize_callback: sanitize_key() stripped the colon ('16:9' → '169'),
						// and a custom callback also skips the enum check. The default
						// rest_parse_request_arg() validates against the enum instead.
						'default'  => '1:1',
						'enum'     => [ '1:1', '16:9', '4:3', '9:16' ],
					],
					'count'        => [
						'required'          => false,
						'type'              => 'integer',
						'sanitize_callback' => 'absint',
						'default'           => 3,
					],
					'surface'      => Surface::rest_arg(),
				],
			]
		);
	}

	/**
	 * Generate one or more images and save them to the WordPress media library.
	 *
	 * Returns 201 when all images succeed, 207 when at least one fails but at
	 * least one succeeds, and 500 when all fail.
	 *
	 * @since 1.0.0
	 * @since NEXT_VERSION Accepts `surface` (the plugin screen) for usage statistics.
	 * @param \WP_REST_Request $request Incoming REST request.
	 * @return \WP_REST_Response
	 */
	public static function handle_generate( \WP_REST_Request $request ): \WP_REST_Response {
		$prompt       = $request->get_param( 'prompt' );
		$aspect_ratio = $request->get_param( 'aspect_ratio' );
		$count        = min( (int) $request->get_param( 'count' ), 3 );

		// OpenAI only takes square, 3:2 and 2:3 sizes, so wide ratios map to the closest
		// one; Gemini uses aspect_ratio directly and ignores size.
		$size_map = [
			'1:1'  => '1024x1024',
			'16:9' => '1536x1024',
			'4:3'  => '1536x1024',
			'9:16' => '1024x1536',
		];
		$options  = [
			'aspect_ratio' => $aspect_ratio,
			'size'         => $size_map[ $aspect_ratio ] ?? '1024x1024',
		];

		$settings = new ProviderSettings();
		$factory  = new ProviderFactory( $settings );
		$provider = $factory->make_image_provider();
		$details  = self::image_provider_details( $settings, $factory, $provider->get_slug() );

		// Images never go through the managed service, so without the site's own key
		// the provider call can only fail. Say what is missing instead.
		if ( ! $details['hasKey'] ) {
			return self::error_response(
				sprintf(
					/* translators: %s: AI provider name, e.g. "OpenAI". */
					__( 'AI images use your own API key. Add a %s API key in Plume AI → Settings, then try again.', 'plume' ),
					$details['label']
				),
				'image_key_missing',
				422
			);
		}

		$images = [];
		$errors = [];
		// Indexes of $errors that already read as a complete sentence for the user.
		$policy_errors = [];
		// Groups the images of this request in the opt-in usage events ('' while inactive).
		$options['turn_id'] = Telemetry::new_turn_id();
		$options['surface'] = Surface::normalise( $request->get_param( 'surface' ) );

		for ( $i = 0; $i < $count; $i++ ) {
			try {
				$attachment_id = $provider->generate_image( $prompt, $options );
				$full          = \wp_get_attachment_image_src( $attachment_id, 'full' );
				$thumb         = \wp_get_attachment_image_src( $attachment_id, 'thumbnail' );
				$images[]      = [
					'attachment_id' => $attachment_id,
					'url'           => $full ? \esc_url_raw( $full[0] ) : '',
					'thumbnail_url' => $thumb ? \esc_url_raw( $thumb[0] ) : '',
					'prompt'        => $prompt,
				];
			} catch ( \Exception $e ) {
				$message = self::content_policy_message( $e, $details['label'] );
				if ( '' !== $message ) {
					$policy_errors[ count( $errors ) ] = true;
				}
				$errors[] = '' !== $message ? $message : $e->getMessage();
			}
		}

		if ( empty( $images ) ) {
			// `error` and `details` are kept as they were; `message` adds the first
			// provider error so the screen can say why (content policy, billing, bad key).
			$first_error = (string) ( $errors[0] ?? '' );
			return new \WP_REST_Response(
				[
					'error'   => __( 'All image generation requests failed.', 'plume' ),
					'message' => isset( $policy_errors[0] )
						? $first_error
						: ( '' !== $first_error
							/* translators: %s: error message returned by the image provider. */
							? sprintf( __( 'Image generation failed: %s', 'plume' ), $first_error )
							: __( 'All image generation requests failed.', 'plume' ) ),
					'code'    => 'image_generation_failed',
					'details' => $errors,
				],
				500
			);
		}

		// No usage is logged here: images are generated with the user's own API key and never
		// pass through the managed proxy, so no managed credits are consumed. If a managed image
		// route is added, take the charge from the Worker's credits_charged, as chat does.
		$status = empty( $errors ) ? 201 : 207;

		return new \WP_REST_Response(
			[
				'images'   => $images,
				'errors'   => $errors,
				'provider' => $provider->get_slug(),
				'count'    => count( $images ),
			],
			$status
		);
	}

	/**
	 * Explain a provider's safety rejection without its raw API text.
	 *
	 * The raw OpenAI message carries a request ID and a support URL that mean nothing
	 * to a site editor, and it reads as if Plume had refused. This names the provider
	 * and, when the provider lists them, the flagged categories.
	 *
	 * @since NEXT_VERSION
	 * @param \Throwable $e              Error thrown while generating an image.
	 * @param string     $provider_label Brand name of the image provider, e.g. "OpenAI".
	 * @return string The message, or '' when the error is not a safety rejection.
	 */
	private static function content_policy_message( \Throwable $e, string $provider_label ): string {
		if ( 'content_policy' !== ErrorCodes::normalise( $e ) ) {
			return '';
		}

		$categories = [];
		if ( preg_match( '/safety_violations=\[([^\]]*)\]/', $e->getMessage(), $matches ) ) {
			// Keep the slash in categories such as 'sexual/minors'; drop anything else unexpected.
			$categories = array_values(
				array_filter(
					array_map(
						static fn( string $c ): string => (string) preg_replace( '/[^a-z0-9_\/-]/', '', strtolower( trim( $c ) ) ),
						explode( ',', $matches[1] )
					)
				)
			);
		}

		if ( empty( $categories ) ) {
			return sprintf(
				/* translators: %s: AI provider name, e.g. "OpenAI". */
				__( '%s declined to create this image under its safety rules. Try rewording the prompt.', 'plume' ),
				$provider_label
			);
		}

		return sprintf(
			/* translators: 1: AI provider name, e.g. "OpenAI". 2: comma-separated safety categories the provider flagged, e.g. "violence". */
			__( '%1$s declined to create this image: its safety system flagged the prompt for %2$s. Try rewording the prompt.', 'plume' ),
			$provider_label,
			implode( ', ', $categories )
		);
	}

	/**
	 * Describe the configured image provider for the Images screen.
	 *
	 * @since 2.2.0
	 * @return array{label: string, hasKey: bool} Brand name of the image provider and
	 *                                            whether the site has its own key for it.
	 */
	private static function image_provider_status(): array {
		$settings = new ProviderSettings();
		$factory  = new ProviderFactory( $settings );
		$slug     = $factory->make_image_provider()->get_slug();
		$details  = self::image_provider_details( $settings, $factory, $slug );

		return [
			'label'  => $details['label'],
			'hasKey' => $details['hasKey'],
		];
	}

	/**
	 * Resolve the image provider's slug, brand label and key presence in one place.
	 *
	 * Both the enqueue-time status and the generate-time key check need the same
	 * slug → label → has_key derivation; sharing it keeps the two in step.
	 *
	 * @since 2.2.0
	 * @param ProviderSettings $settings Provider settings used to check for a saved key.
	 * @param ProviderFactory  $factory  Factory used to resolve the provider brand label.
	 * @param string           $slug     Image provider slug.
	 * @return array{slug: string, label: string, hasKey: bool}
	 */
	private static function image_provider_details( ProviderSettings $settings, ProviderFactory $factory, string $slug ): array {
		return [
			'slug'   => $slug,
			'label'  => $factory->label( $slug ),
			'hasKey' => $settings->has_key( $slug ),
		];
	}
}
