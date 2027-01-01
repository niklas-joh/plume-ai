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

use Plume\Core\Connection;
use Plume\Admin\ScreenAssets;
use Plume\Admin\ScreenData;
use Plume\Content\ModelJson;
use Plume\Content\ProviderFailure;
use Plume\Core\RestApi;
use Plume\Modules\Concerns\BuildsRestErrorResponse;
use Plume\Providers\CompletionRequest;
use Plume\Providers\ProviderException;
use Plume\Providers\ProviderFactory;
use Plume\Providers\ProviderInterface;
use Plume\Providers\WordPressAi\Connectors;
use Plume\Providers\WordPressAiProvider;
use Plume\Settings\ProviderSettings;
use Plume\Telemetry\ErrorCodes;
use Plume\Telemetry\Surface;
use Plume\Telemetry\Telemetry;
use Plume\Tiers\TierManager;
use Plume\Tiers\WorkerConfig;
use Plume\Voice\ContentLanguage;
use Plume\Voice\SiteVoice;

/**
 * Registers the image-generation admin assets and REST routes.
 *
 * Generated images are drafts (see ImageDrafts) until the user picks one; only
 * that one reaches the media library. Multiple images in one request are reported
 * with a 207 Multi-Status response when some fail.
 */
class ImagesModule {

	use BuildsRestErrorResponse;

	/**
	 * Post meta holding the alt text SEO wrote for a post that has no featured image yet.
	 *
	 * @since 2.4.0
	 */
	public const ALT_BRIEF_META = '_plume_image_alt_brief';

	/**
	 * Maximum number of draft images a single generate request may produce.
	 *
	 * @since 2.4.0
	 */
	public const MAX_IMAGE_COUNT = 3;

	/**
	 * Maximum alt-text length accepted by the REST route.
	 *
	 * @since 2.4.0
	 */
	public const ALT_TEXT_MAX_LENGTH = 250;

	/**
	 * Longest image prompt the REST route accepts, in characters.
	 *
	 * The site Look appends up to ImageLook::MAX_LOOK_SUFFIX_LENGTH characters, so with this
	 * limit the composed prompt stays under 4,000 characters, well within what the current
	 * image models accept.
	 *
	 * @since 2.4.0
	 */
	public const PROMPT_MAX_LENGTH = 3400;

	/**
	 * Characters of post content sent to the prompt writer.
	 *
	 * @since 2.4.0
	 */
	private const PROMPT_CONTENT_LIMIT = 2000;

	/**
	 * Token cap for the prompt-writing completion.
	 *
	 * @since 2.4.0
	 */
	private const PROMPT_MAX_TOKENS = 400;

	/**
	 * ProviderException codes from the provider seam whose message is shown to the owner.
	 *
	 * An allow-list rather than "surface whatever the seam raised". Every message
	 * listed here is translated text written for a site owner to read and act on. A
	 * code that is not listed gets the generic sentence instead, so a future provider
	 * that wraps an upstream API's words cannot pass them to a REST caller by default.
	 * Adding a code is therefore a deliberate, reviewable step.
	 *
	 * The list keys on the code, not on who wrote the message, so **reusing a listed
	 * code for a message that wraps an upstream API's text is the one way back to the
	 * problem this prevents.** Raise a new code for such a message instead.
	 *
	 * @since 2.4.0
	 * @var string[]
	 */
	private const OWNER_READABLE_PROVIDER_ERRORS = [ 'ai_client_unavailable', 'image_ai_not_chosen', 'pictures_off' ];

	/**
	 * Images one user may generate per hour through the WordPress AI Client.
	 *
	 * Deliberately generous: it is a backstop against a loop, not a quota. Filterable
	 * through `plume_ai_client_hourly_image_limit`.
	 *
	 * @since 2.4.0
	 * @var int
	 */
	private const AI_CLIENT_HOURLY_IMAGES = 30;

	/**
	 * Transient prefix for the AI Client hourly image counter, one per user.
	 *
	 * @since 2.4.0
	 * @var string
	 */
	private const AI_CLIENT_RATE_PREFIX = 'plume_wp_ai_images_';

	/**
	 * Images the whole site may generate per hour through the WordPress AI Client.
	 *
	 * The connected credentials belong to core and are shared with every plugin, and the
	 * per-user ceiling alone grows with the number of people who can upload. A safety
	 * backstop, the same on every plan: never sold, raised by Plume Pro or used as an
	 * upsell. Filterable through `plume_ai_client_site_hourly_image_limit`.
	 *
	 * @since NEXT_VERSION
	 * @var int
	 */
	private const AI_CLIENT_SITE_HOURLY_IMAGES = 100;

	/**
	 * Transient for the site-wide hourly image counter.
	 *
	 * Starts with AI_CLIENT_RATE_PREFIX so `uninstall.php` removes it with the others.
	 *
	 * @since NEXT_VERSION
	 * @var string
	 */
	private const AI_CLIENT_SITE_RATE_KEY = 'plume_wp_ai_images_site';

	/**
	 * Lock that lets one request at a time read and write the hourly image counters.
	 *
	 * Core stores it as an option under the key `plume_wp_ai_images.lock`, which `uninstall.php` removes with the
	 * other `plume_` options.
	 *
	 * @since NEXT_VERSION
	 * @var string
	 */
	private const AI_CLIENT_RATE_LOCK = 'plume_wp_ai_images';

	/**
	 * Register WordPress hooks for this module.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public static function register(): void {
		\add_action( 'admin_enqueue_scripts', [ self::class, 'enqueue_assets' ] );
		\add_action( 'rest_api_init', [ self::class, 'register_routes' ] );
		\add_action( ImageDrafts::CRON_HOOK, [ ImageDrafts::class, 'purge_expired' ] );
		BackgroundRemoval::register();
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

		ScreenAssets::enqueue_script( 'images' );
		$image_provider = self::image_provider_status();

		\wp_localize_script(
			'plume-images',
			'plumeData',
			ScreenData::for_lists() + [
				// Nested so the boolean survives: wp_localize_script() casts top-level
				// scalars to strings.
				'imageProvider'   => $image_provider,
				// Nested arrays for the same reason; the Look carries booleans.
				'imageLook'       => ImageLook::for_screen( \current_user_can( 'manage_options' ), $image_provider['credits'] > 0 ),
				'imageSizes'      => self::theme_registered_crops(),
				'promptMaxLength' => self::PROMPT_MAX_LENGTH,
			]
		);

		// wp-components: the list is built from core parts, whose styles are not
		// loaded on every admin page.
		ScreenAssets::enqueue_style( 'images', [ 'wp-components' ] );
	}

	/**
	 * Register the Images REST routes and the post list's alt-brief field.
	 *
	 * @since 1.0.0
	 * @since 2.4.0 Adds /images/prompt, /images/apply, /images/discard and the
	 *                     plume_has_alt_brief field; /images/generate takes post_id and turn_id;
	 *                     also adds /images/look.
	 * @return void
	 */
	public static function register_routes(): void {
		RestApi::register(
			'/images/generate',
			[ self::class, 'check_permission' ],
			[
				'methods'  => 'POST',
				'callback' => [ self::class, 'handle_generate' ],
				'args'     => [
					'prompt'       => [
						'required'          => true,
						'type'              => 'string',
						'maxLength'         => self::PROMPT_MAX_LENGTH,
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
						'default'           => 1,
					],
					// The price the screen showed for one picture, 0 for none.
					'credits'      => [
						'required'          => false,
						'type'              => 'integer',
						'sanitize_callback' => 'absint',
						'default'           => 0,
					],
					'post_id'      => self::post_id_arg( false ),
					'turn_id'      => [
						'required'          => false,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
						'default'           => '',
					],
					'surface'      => Surface::rest_arg(),
				],
			]
		);

		RestApi::register(
			'/images/look',
			[ self::class, 'check_manage_permission' ],
			[
				'methods'  => 'POST',
				'callback' => [ self::class, 'handle_look' ],
				'args'     => [
					'preset'      => [
						'required' => true,
						'type'     => 'string',
						'enum'     => array_merge( [ '' ], ImageLook::slugs() ),
					],
					'use_palette' => [
						'required' => true,
						'type'     => 'boolean',
					],
				],
			]
		);

		RestApi::register(
			'/images/prompt',
			[ self::class, 'check_permission' ],
			[
				'methods'  => 'POST',
				'callback' => [ self::class, 'handle_prompt' ],
				'args'     => [
					'post_id' => self::post_id_arg( true ),
					'source'  => [
						'required' => true,
						'type'     => 'string',
						'enum'     => [ 'post', 'alt' ],
					],
					'surface' => Surface::rest_arg(),
				],
			]
		);

		RestApi::register(
			'/images/apply',
			[ self::class, 'check_permission' ],
			[
				'methods'  => 'POST',
				'callback' => [ self::class, 'handle_apply' ],
				'args'     => [
					'post_id'  => self::post_id_arg( true ),
					'draft_id' => [
						'required' => true,
						'type'     => 'string',
						'pattern'  => '^[a-z0-9]{32}$',
					],
					'alt_text' => [
						'required'          => false,
						'type'              => 'string',
						'maxLength'         => self::ALT_TEXT_MAX_LENGTH,
						'sanitize_callback' => 'sanitize_text_field',
						'default'           => '',
					],
					'discard'  => self::draft_ids_arg(),
				],
			]
		);

		RestApi::register(
			'/images/discard',
			[ self::class, 'check_permission' ],
			[
				'methods'  => 'POST',
				'callback' => [ self::class, 'handle_discard' ],
				'args'     => [
					'draft_ids' => self::draft_ids_arg(),
				],
			]
		);

		$post_types = (array) \apply_filters( 'plume_seo_post_types', [ 'post', 'page' ] );
		foreach ( $post_types as $post_type ) {
			\register_rest_field(
				$post_type,
				'plume_has_alt_brief',
				[
					'get_callback'    => [ self::class, 'get_has_alt_brief' ],
					'update_callback' => null,
					'schema'          => [
						'type'     => 'boolean',
						'context'  => [ 'edit' ],
						'readonly' => true,
					],
				]
			);
		}
	}

	/**
	 * Permission check shared by the Images routes.
	 *
	 * Uploading is required for every route; a request naming a post also needs
	 * edit rights on that post, because apply changes its featured image.
	 *
	 * @since 2.4.0
	 * @param \WP_REST_Request $request Incoming REST request.
	 * @return bool
	 */
	public static function check_permission( \WP_REST_Request $request ): bool {
		if ( ! \current_user_can( 'upload_files' ) ) {
			return false;
		}
		$post_id = (int) $request->get_param( 'post_id' );
		return 0 === $post_id || \current_user_can( 'edit_post', $post_id );
	}

	/**
	 * Permission check for changing the site Look, which affects every author.
	 *
	 * @since 2.4.0
	 * @return bool
	 */
	public static function check_manage_permission(): bool {
		return \current_user_can( 'manage_options' );
	}

	/**
	 * Save the site Look.
	 *
	 * @since 2.4.0
	 * @param \WP_REST_Request $request Incoming REST request.
	 * @return \WP_REST_Response The saved Look: {preset, use_palette}.
	 */
	public static function handle_look( \WP_REST_Request $request ): \WP_REST_Response {
		return new \WP_REST_Response(
			ImageLook::save( (string) $request->get_param( 'preset' ), (bool) $request->get_param( 'use_palette' ) ),
			200
		);
	}

	/**
	 * Registered image sizes that crop, for the crop previews.
	 *
	 * Picks `post-thumbnail`, then `thumbnail`, then the largest remaining cropped size,
	 * at most three.
	 *
	 * @since 2.4.0
	 * @return list<array{name: string, width: int, height: int, position: array{0: string, 1: string}}>
	 */
	public static function theme_registered_crops(): array {
		$cropped = [];
		foreach ( (array) \wp_get_registered_image_subsizes() as $name => $size ) {
			$width  = (int) ( $size['width'] ?? 0 );
			$height = (int) ( $size['height'] ?? 0 );
			if ( empty( $size['crop'] ) || $width <= 0 || $height <= 0 ) {
				continue;
			}
			$cropped[ (string) $name ] = [
				'name'     => (string) $name,
				'width'    => $width,
				'height'   => $height,
				'position' => self::crop_position( $size['crop'] ),
			];
		}

		$picked = [];
		foreach ( [ 'post-thumbnail', 'thumbnail' ] as $name ) {
			if ( isset( $cropped[ $name ] ) ) {
				$picked[] = $cropped[ $name ];
				unset( $cropped[ $name ] );
			}
		}

		$largest = null;
		foreach ( $cropped as $size ) {
			if ( null === $largest || $size['width'] * $size['height'] > $largest['width'] * $largest['height'] ) {
				$largest = $size;
			}
		}
		if ( null !== $largest ) {
			$picked[] = $largest;
		}

		return array_slice( $picked, 0, 3 );
	}

	/**
	 * Whether the post has an alt text brief waiting for an image (REST field).
	 *
	 * @since 2.4.0
	 * @param array $post Post data from the REST controller.
	 * @return bool
	 */
	public static function get_has_alt_brief( array $post ): bool {
		$post_id = (int) ( $post['id'] ?? 0 );
		return $post_id > 0
			&& \current_user_can( 'edit_post', $post_id )
			&& ! \get_post_thumbnail_id( $post_id )
			&& '' !== self::alt_brief( $post_id );
	}

	/**
	 * Generate one or more draft images (not saved to the media library).
	 *
	 * Returns 201 when all images succeed, 207 when at least one fails but at
	 * least one succeeds, and 500 when all fail.
	 *
	 * @since 1.0.0
	 * @since 2.3.0 Accepts `surface` (the plugin screen) for usage statistics.
	 * @since 2.4.0 Returns drafts ({draft_id, url}); accepts post_id and turn_id.
	 * @since 2.4.0 Applies the site Look (ImageLook) to the prompt sent.
	 * @param \WP_REST_Request $request Incoming REST request.
	 * @return \WP_REST_Response
	 */
	public static function handle_generate( \WP_REST_Request $request ): \WP_REST_Response {
		$prompt       = $request->get_param( 'prompt' );
		$aspect_ratio = $request->get_param( 'aspect_ratio' );
		$count        = max( 1, min( (int) $request->get_param( 'count' ), self::MAX_IMAGE_COUNT ) );
		$post_id      = (int) $request->get_param( 'post_id' );
		$user_id      = \get_current_user_id();

		// OpenAI takes a pixel size, so each shape maps to one with exactly its ratio. None has
		// more pixels than 1536x1024, and 4:3 is kept small because a squarer picture is estimated
		// to use more output tokens per pixel. Gemini uses aspect_ratio directly and ignores size.
		// Every size here must also be in OpenAIProvider::ALLOWED_IMAGE_SIZES.
		$size_map = [
			'1:1'  => '1024x1024',
			'16:9' => '1536x864',
			'4:3'  => '1216x912',
			'9:16' => '864x1536',
		];
		$options  = [
			'aspect_ratio' => $aspect_ratio,
			'size'         => $size_map[ $aspect_ratio ] ?? '1024x1024',
		];

		// A site that waits for a choice of connection contacts no AI service, its image one included.
		if ( Connection::must_choose() ) {
			return self::error_response( Connection::refusal_message(), 'connection_not_chosen', 422 );
		}

		$settings = new ProviderSettings();
		$factory  = new ProviderFactory( $settings );

		// make_image_provider() can refuse to build a provider, and this call sits
		// above the key gate below and outside the try that wraps the provider calls,
		// so an uncaught refusal here is a 500 on a route whose honest answer is
		// "that AI is not usable on this site". That covers no choice yet, a connected
		// AI that cannot make pictures, and a stored slug make() does not recognise.
		try {
			$provider = $factory->make_image_provider();
		} catch ( ProviderException $e ) {
			return self::provider_seam_error( $e );
		} catch ( \InvalidArgumentException $e ) {
			// make()'s own throw for an unrecognised slug. Its message is a developer
			// string naming the slug, so the owner gets the generic sentence instead.
			return self::error_response( self::provider_unavailable_message(), 'image_provider_unknown', 422 );
		} catch ( \Throwable $e ) {
			// Mirrors the catch around the completion call below: a clean JSON 500
			// rather than a PHP fatal in a REST response.
			return self::error_response( __( 'An unexpected error occurred. Please try again later.', 'plume' ), 'unexpected_error', 500 );
		}

		$slug  = $provider->get_slug();
		$label = $factory->image_label();

		// Without the site's own key, a WordPress connection or Plume credits the provider
		// call can only fail. Say what is missing.
		if ( ! in_array( $slug, [ ProviderFactory::AI_CLIENT_SLUG, ProviderFactory::PLUME_PICTURES ], true ) && ! $settings->has_key( $slug ) ) {
			return self::error_response(
				sprintf(
					$factory->ai_client_present()
						/* translators: %s: AI provider name, e.g. "OpenAI". */
						? __( '%s is not set up for pictures yet. Add its API key in Plume AI → Settings, or connect it in WordPress under Settings → Connectors.', 'plume' )
						/* translators: %s: AI provider name, e.g. "OpenAI". */
						: __( '%s is not set up for pictures yet. Add its API key in Plume AI → Settings.', 'plume' ),
					$label
				),
				'image_key_missing',
				422
			);
		}

		// Nothing is spent at a price the screen did not show, 0 for an AI that uses no credits.
		// The price is for one picture, so a request for more was not priced.
		$price = ProviderFactory::PLUME_PICTURES === $slug ? self::picture_price() : 0;
		if ( (int) $request->get_param( 'credits' ) !== $price || ( $price > 0 && $count > 1 ) ) {
			return self::error_response( __( 'The price has changed. Reload this page.', 'plume' ), 'picture_price_changed', 409 );
		}

		// On the AI Client route the credentials are core's, shared with every other
		// plugin on the site, and this module writes no usage record of its own, so
		// nothing here meters what the route spends. Hourly ceilings, per user and for
		// the site, stop a loop quietly spending the owner's allowance. Only this route:
		// the native providers run on a key the owner pasted into Plume for this
		// purpose, and enforce their own limits against it.
		if ( ProviderFactory::AI_CLIENT_SLUG === $slug ) {
			$refusal = self::reserve_ai_client_images( $user_id, $count );

			if ( null !== $refusal ) {
				return self::throttled_response( $refusal['retry_after'], $refusal['scope'] );
			}
		}

		// Composed once: the provider gets the Look, the draft keeps the user's own words.
		$composed = ImageLook::compose_for_site( $prompt );

		$images = [];
		$errors = [];
		// Whether the first error already reads as a complete sentence for the user.
		$first_is_policy = false;
		// Groups the images of one batch in the opt-in usage events ('' while inactive). The
		// screen sends one image per request in parallel and passes a shared turn_id.
		$client_turn_id     = (string) $request->get_param( 'turn_id' );
		$options['turn_id'] = Telemetry::is_active() && \wp_is_uuid( $client_turn_id, 4 )
			? $client_turn_id
			: Telemetry::new_turn_id();
		$options['surface'] = Surface::normalise( $request->get_param( 'surface' ) );

		if ( ProviderFactory::PLUME_PICTURES === $slug ) {
			return self::draw_on_credits( $request, $provider, $composed, $options );
		}

		for ( $i = 0; $i < $count; $i++ ) {
			try {
				$draft    = ImageDrafts::create( $provider->generate_image( $composed, $options ), $user_id, $post_id, $prompt );
				$images[] = [
					'draft_id' => $draft['draft_id'],
					'url'      => \esc_url_raw( $draft['url'] ),
				];
			} catch ( \Exception $e ) {
				$message = self::friendly_provider_message( $e, $label, ProviderFactory::AI_CLIENT_SLUG === $slug );
				if ( '' !== $message && empty( $errors ) ) {
					$first_is_policy = true;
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
					'message' => $first_is_policy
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

		$status = empty( $errors ) ? 201 : 207;

		$body = [
			'images'   => $images,
			'errors'   => $errors,
			'provider' => $provider->get_slug(),
			'count'    => count( $images ),
		];

		$notice = self::aspect_ratio_notice( $provider, $label, (string) $aspect_ratio );
		if ( null !== $notice ) {
			$body['notice'] = $notice;
		}

		return new \WP_REST_Response( $body, $status );
	}

	/**
	 * Draw one picture with Plume credits and keep it as a draft.
	 *
	 * Nothing is asked for unless the picture can be stored.
	 * Every failure has a sentence of its own from ProxyClient::picture(), never an AI's words.
	 *
	 * @since NEXT_VERSION
	 * @param \WP_REST_Request  $request  Incoming REST request.
	 * @param ProviderInterface $provider The provider that draws with Plume credits.
	 * @param string            $composed The prompt with the site Look.
	 * @param array             $options  Image generation options.
	 * @return \WP_REST_Response
	 */
	private static function draw_on_credits( \WP_REST_Request $request, ProviderInterface $provider, string $composed, array $options ): \WP_REST_Response {
		if ( ! ImageDrafts::can_store() ) {
			return self::error_response( __( 'WordPress can\'t save files to its uploads folder, so no picture was made.', 'plume' ), 'image_not_stored', 500 );
		}

		try {
			$image = $provider->generate_image( $composed, $options );
		} catch ( ProviderException $e ) {
			return self::error_response( $e->getMessage(), $e->get_error_code(), $e->get_http_status() );
		}

		try {
			$draft = ImageDrafts::create( $image, \get_current_user_id(), (int) $request->get_param( 'post_id' ), (string) $request->get_param( 'prompt' ) );
		} catch ( \RuntimeException $e ) {
			return self::error_response( __( 'The picture could not be saved, but its credits were used.', 'plume' ), 'image_not_stored', 500 );
		}

		return new \WP_REST_Response(
			[
				'images'   => [
					[
						'draft_id' => $draft['draft_id'],
						'url'      => \esc_url_raw( $draft['url'] ),
					],
				],
				'errors'   => [],
				'provider' => $provider->get_slug(),
				'count'    => 1,
			],
			201
		);
	}

	/**
	 * Credits for one picture made with Plume credits.
	 *
	 * @since NEXT_VERSION
	 * @return int
	 */
	private static function picture_price(): int {
		return WorkerConfig::get( TierManager::get_user_tier() )['prices']['picture'];
	}

	/**
	 * A note for the owner when a connected AI was not asked for the shape they chose.
	 *
	 * @since 2.4.0
	 * @since NEXT_VERSION Says which shape was asked for.
	 * @param ProviderInterface $provider     Provider that made the images.
	 * @param string            $label        Name of the AI.
	 * @param string            $aspect_ratio Ratio the request asked for, for example "16:9".
	 * @return string|null The note, or null when there is nothing to say.
	 */
	private static function aspect_ratio_notice( ProviderInterface $provider, string $label, string $aspect_ratio ): ?string {
		if ( ! $provider instanceof WordPressAiProvider ) {
			return null;
		}

		$sent = $provider->sent_image_ratio();
		if ( $sent === $aspect_ratio ) {
			return null;
		}

		if ( '' === $sent ) {
			return sprintf(
				/* translators: 1: AI provider name. 2: the image shape the owner asked for, for example "16:9". */
				__( '%1$s chooses its own image shape, so this image may not be %2$s.', 'plume' ),
				$label,
				$aspect_ratio
			);
		}

		return sprintf(
			/* translators: 1: AI provider name. 2: the shape the owner asked for. 3: the shape asked of the AI. */
			__( '%1$s cannot make %2$s pictures through WordPress, so Plume asked it for %3$s.', 'plume' ),
			$label,
			$aspect_ratio,
			$sent
		);
	}

	/**
	 * The answer for a request over the AI Client hourly ceiling.
	 *
	 * The code is deliberately not 'rate_limit_exceeded': `isOutOfCreditsError()` in
	 * src/shared/credits.js reads that code as credit exhaustion and the Images screen
	 * would then send the owner to buy credits that have nothing to do with this. That
	 * helper also treats a top-level `error.status` of 429 as exhaustion, which apiFetch
	 * does not set (it rejects with the REST body only), so this code alone decides, and
	 * a test pins it.
	 *
	 * `retry_after` is in the body as well as the `Retry-After` header because apiFetch
	 * cannot read headers on a rejection, and the screen needs the minutes left.
	 *
	 * @since 2.4.0
	 * @since NEXT_VERSION Says whether the person's or the site's ceiling refused.
	 * @param int    $retry_after Seconds until the window resets.
	 * @param string $scope       'user' or 'site'.
	 * @return \WP_REST_Response
	 */
	private static function throttled_response( int $retry_after, string $scope ): \WP_REST_Response {
		$response = self::error_response(
			'site' === $scope
				? __( 'This site has reached its hourly limit for AI images. Please try again later.', 'plume' )
				: __( 'You have reached your hourly limit for AI images. Please try again later.', 'plume' ),
			'ai_client_images_throttled',
			429
		);
		$response->set_data(
			$response->get_data() + [
				'retry_after' => $retry_after,
				'scope'       => $scope,
			]
		);
		$response->header( 'Retry-After', (string) $retry_after );

		return $response;
	}

	/**
	 * Write an image prompt for a post, or return its alt text brief.
	 *
	 * `alt` makes no AI call. `post` makes one text call through the site's default
	 * provider (managed credits on the free tier, as SEO does) that returns a visual
	 * prompt plus alt text for the image.
	 *
	 * @since 2.4.0
	 * @since 2.5.0 The alt text is asked for in the resolved content language
	 *                     (see ContentLanguage); the image prompt stays in English.
	 * @since 2.7.0 A timeout is reported as 'request_timeout', and a missing own key
	 *                     as 422 'provider_key_missing'.
	 * @param \WP_REST_Request $request Incoming REST request.
	 * @return \WP_REST_Response {prompt, alt_text}, or an error body.
	 */
	public static function handle_prompt( \WP_REST_Request $request ): \WP_REST_Response {
		$post_id = (int) $request->get_param( 'post_id' );
		$post    = \get_post( $post_id );
		if ( ! $post ) {
			return self::error_response( __( 'Post not found.', 'plume' ), 'not_found', 404 );
		}

		if ( 'alt' === $request->get_param( 'source' ) ) {
			$brief = self::alt_brief( $post_id );
			if ( '' === $brief ) {
				return self::error_response( __( 'This post has no alt text yet. Generate it on the SEO screen, or write the prompt from the post.', 'plume' ), 'no_alt_brief', 404 );
			}
			return new \WP_REST_Response(
				[
					'prompt'   => $brief,
					'alt_text' => $brief,
				],
				200
			);
		}

		$content = mb_substr( \wp_strip_all_tags( $post->post_content ), 0, self::PROMPT_CONTENT_LIMIT );
		// With a site Look the style comes from ImageLook, so the writer must not add its own.
		$no_style = '' !== ImageLook::get()['preset']
			? "Describe only what the image shows. Do not name an art style, medium or colour palette: the site's Look adds those.\n"
			: '';

		try {
			// Resolved inside the try, so a third-party callback on plume_content_locale
			// that throws is caught below rather than becoming a fatal.
			// The alt text is read by people, so it follows the site language; the prompt
			// itself is machine input for an image model trained mostly on English, so
			// translating it would make the pictures worse. It stays editable on screen.
			// phrase() always names something, falling back to the locale code, so there
			// is no empty case to guard against here.
			$phrase        = ContentLanguage::resolve( $post_id, '', (string) ( SiteVoice::get()['language'] ?? '' ) )->phrase();
			$language_line = "The alt text is written in {$phrase}. Keep the prompt itself in English, whatever the alt text language.\n";

			$ask = "Write a prompt for an AI image generator that creates the featured image for this blog post, and alt text for that image.\n"
				. "The prompt describes one concrete visual scene: subject, setting, lighting and mood, in 2-4 sentences. No text, letters, logos or watermarks in the image.\n"
				. $no_style
				. "The alt text describes what the image shows in at most 125 characters.\n"
				. $language_line
				. "Return a JSON object with exactly two keys, \"prompt\" and \"alt_text\". Only valid JSON, no markdown fences or commentary.\n\n"
				. "Post title: {$post->post_title}\n"
				. "Excerpt: {$post->post_excerpt}\n"
				. 'Content (first ' . self::PROMPT_CONTENT_LIMIT . " chars): {$content}";

			$req = new CompletionRequest(
				messages:   [
					[
						'role'    => 'user',
						'content' => $ask,
					],
				],
				system:     'You are an art director who writes precise prompts for image generators.',
				max_tokens: self::PROMPT_MAX_TOKENS,
				metadata:   [
					'feature' => 'images',
					'post_id' => $post_id,
					'surface' => Surface::normalise( $request->get_param( 'surface' ) ),
				],
			);

			$response = ( new ProviderFactory( new ProviderSettings() ) )->make_default()->complete( $req );
		} catch ( \Throwable $e ) {
			return self::error_response( ...ProviderFailure::describe( $e ) );
		}

		$data = ModelJson::decode( $response->content );
		$text = is_string( $data['prompt'] ?? null ) ? \sanitize_textarea_field( $data['prompt'] ) : '';
		if ( '' === $text ) {
			return self::error_response( __( 'The AI did not return a usable prompt. Please try again.', 'plume' ), 'invalid_json', 502 );
		}

		return new \WP_REST_Response(
			[
				'prompt'   => $text,
				'alt_text' => is_string( $data['alt_text'] ?? null ) ? \sanitize_text_field( $data['alt_text'] ) : '',
			],
			200
		);
	}

	/**
	 * Save a chosen draft to the media library and make it the post's featured image.
	 *
	 * The attachment gets a filename and title built from the alt text, the alt
	 * text itself and the prompt as its description. The post's alt text brief is
	 * used up, and the other drafts named in `discard` are deleted.
	 *
	 * @since 2.4.0
	 * @param \WP_REST_Request $request Incoming REST request.
	 * @return \WP_REST_Response {attachment_id, url, thumbnail_url, alt_text}, or an error body.
	 */
	public static function handle_apply( \WP_REST_Request $request ): \WP_REST_Response {
		$post_id = (int) $request->get_param( 'post_id' );
		$user_id = \get_current_user_id();
		$post    = \get_post( $post_id );
		if ( ! $post ) {
			return self::error_response( __( 'Post not found.', 'plume' ), 'not_found', 404 );
		}

		$draft = ImageDrafts::get( (string) $request->get_param( 'draft_id' ), $user_id );
		// A draft made for one post is not applied to another.
		if ( null === $draft || ( 0 !== $draft['post_id'] && $post_id !== $draft['post_id'] ) ) {
			return self::error_response( __( 'This image is no longer available. Generate it again.', 'plume' ), 'draft_not_found', 404 );
		}

		$alt_text = (string) $request->get_param( 'alt_text' );
		if ( '' === $alt_text ) {
			$alt_text = self::alt_brief( $post_id );
		}
		if ( '' === $alt_text ) {
			$alt_text = \sanitize_text_field( $post->post_title );
		}

		$attachment_id = ImageDrafts::promote(
			$draft,
			$post_id,
			ImageDrafts::filename_for( $alt_text, $post->post_title ),
			self::short_title( $alt_text ),
			$alt_text,
			$draft['prompt']
		);
		if ( \is_wp_error( $attachment_id ) ) {
			return self::error_response( $attachment_id->get_error_message(), 'media_save_failed', 500 );
		}

		\set_post_thumbnail( $post_id, $attachment_id );
		\delete_post_meta( $post_id, self::ALT_BRIEF_META );
		ImageDrafts::discard( (array) $request->get_param( 'discard' ), $user_id );

		$full  = \wp_get_attachment_image_src( $attachment_id, 'full' );
		$thumb = \wp_get_attachment_image_src( $attachment_id, 'thumbnail' );
		return new \WP_REST_Response(
			[
				'attachment_id' => $attachment_id,
				'url'           => $full ? \esc_url_raw( $full[0] ) : '',
				'thumbnail_url' => $thumb ? \esc_url_raw( $thumb[0] ) : '',
				'alt_text'      => $alt_text,
			],
			200
		);
	}

	/**
	 * Delete the current user's drafts.
	 *
	 * @since 2.4.0
	 * @param \WP_REST_Request $request Incoming REST request.
	 * @return \WP_REST_Response {deleted}
	 */
	public static function handle_discard( \WP_REST_Request $request ): \WP_REST_Response {
		$deleted = ImageDrafts::discard( (array) $request->get_param( 'draft_ids' ), \get_current_user_id() );
		return new \WP_REST_Response( [ 'deleted' => $deleted ], 200 );
	}

	/**
	 * Explain a provider rejection in plain words, without request IDs or support links.
	 *
	 * Raw provider messages read as if Plume had refused and carry request IDs and
	 * URLs that mean nothing to a site editor. Safety, quota and key rejections get
	 * a sentence that names the provider; anything else is returned as ''.
	 *
	 * @since 2.4.0
	 * @param \Throwable $e              Error thrown while generating an image.
	 * @param string     $provider_label Brand name of the image provider, e.g. "OpenAI".
	 * @param bool       $connected      Whether the request went through WordPress.
	 * @return string The message, or '' when the raw message should be shown.
	 */
	private static function friendly_provider_message( \Throwable $e, string $provider_label, bool $connected = false ): string {
		$code = ErrorCodes::normalise( $e );

		if ( 'quota_exceeded' === $code || 'rate_limited' === $code ) {
			$detail = self::strip_links( $e->getMessage() );
			return '' === $detail
				? sprintf(
					/* translators: %s: AI provider name, e.g. "OpenAI". */
					__( '%s rejected the request: this API key has reached its usage limit or quota. Check your plan and billing with the provider.', 'plume' ),
					$provider_label
				)
				: sprintf(
					/* translators: 1: AI provider name, e.g. "OpenAI". 2: the provider's own explanation, e.g. "Rate limit exceeded (limit: 0 requests per day on Free Tier)". */
					__( '%1$s rejected the request: this API key has reached its usage limit or quota. Check your plan and billing with the provider. (%2$s)', 'plume' ),
					$provider_label,
					$detail
				);
		}

		if ( 'auth_invalid' === $code ) {
			return sprintf(
				$connected
					/* translators: %s: AI provider name, e.g. "OpenAI". */
					? __( '%s rejected the API key. Check it in WordPress under Settings → Connectors.', 'plume' )
					/* translators: %s: AI provider name, e.g. "OpenAI". */
					: __( '%s rejected the API key. Check it in Plume AI → Settings.', 'plume' ),
				$provider_label
			);
		}

		if ( 'content_policy' !== $code ) {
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
	 * Drop the sentences of a provider message that carry links or request IDs.
	 *
	 * @since 2.4.0
	 * @param string $message Raw provider message.
	 * @return string
	 */
	private static function strip_links( string $message ): string {
		$sentences = (array) preg_split( '/(?<=[.!?])\s+/', trim( $message ) );
		$kept      = array_filter(
			$sentences,
			static fn( $sentence ): bool => is_string( $sentence ) && '' !== $sentence
				&& ! preg_match( '#https?://|\b[\w-]+\.(?:com|dev|ai|io)\b|\breq_[A-Za-z0-9]+#i', $sentence )
		);
		return \sanitize_text_field( implode( ' ', $kept ) );
	}

	/**
	 * The alt text brief SEO stored for a post that has no featured image yet.
	 *
	 * @since 2.4.0
	 * @param int $post_id Post ID.
	 * @return string '' when there is none.
	 */
	private static function alt_brief( int $post_id ): string {
		return (string) \get_post_meta( $post_id, self::ALT_BRIEF_META, true );
	}

	/**
	 * Attachment title from alt text: at most 60 characters, cut on a word boundary.
	 *
	 * @since 2.4.0
	 * @param string $alt_text Alt text.
	 * @return string
	 */
	private static function short_title( string $alt_text ): string {
		if ( mb_strlen( $alt_text ) <= ImageDrafts::TITLE_MAX_LENGTH ) {
			return $alt_text;
		}
		return rtrim( ImageDrafts::truncate_on_boundary( $alt_text, ' ' ), ' ,.;:-' );
	}

	/**
	 * Horizontal and vertical crop position of an image size.
	 *
	 * @since 2.4.0
	 * @param mixed $crop The size's `crop` value: true, or [ x, y ].
	 * @return array{0: string, 1: string}
	 */
	private static function crop_position( $crop ): array {
		$x = is_array( $crop ) ? (string) ( $crop[0] ?? '' ) : '';
		$y = is_array( $crop ) ? (string) ( $crop[1] ?? '' ) : '';
		return [
			in_array( $x, [ 'left', 'center', 'right' ], true ) ? $x : 'center',
			in_array( $y, [ 'top', 'center', 'bottom' ], true ) ? $y : 'center',
		];
	}

	/**
	 * REST arg definition for post_id.
	 *
	 * @since 2.4.0
	 * @param bool $required Whether the route needs a post.
	 * @return array<string, mixed>
	 */
	private static function post_id_arg( bool $required ): array {
		$arg = [
			'required'          => $required,
			'type'              => 'integer',
			'minimum'           => $required ? 1 : 0,
			'sanitize_callback' => 'absint',
		];
		if ( ! $required ) {
			$arg['default'] = 0;
		}
		return $arg;
	}

	/**
	 * REST arg definition for a list of draft IDs.
	 *
	 * @since 2.4.0
	 * @return array<string, mixed>
	 */
	private static function draft_ids_arg(): array {
		return [
			'required' => false,
			'type'     => 'array',
			'maxItems' => 10,
			'items'    => [
				'type'    => 'string',
				'pattern' => '^[a-z0-9]{32}$',
			],
			'default'  => [],
		];
	}

	/**
	 * Describe the chosen image AI for the Images screen.
	 *
	 * @since 2.2.0
	 * @since 2.4.0 Adds `providerPrompt`, what the screen needs to offer a link to
	 *                     WordPress's Connectors screen.
	 * @since NEXT_VERSION `hasKey` became `ready`; adds `viaWordPress`, `recommended`, `others`, `plumeOffered`, `credits` and `off`.
	 * @return array{label: string, ready: bool, viaWordPress: bool, recommended: bool, credits: int, off: string, others: string[], plumeOffered: bool, providerPrompt: array{show: bool, url: string}}
	 *         Name of the chosen AI ('' for none), whether it can make pictures now, whether it
	 *         does so through WordPress, whether its shapes and styles are known to work, the Plume
	 *         credits for one picture (0 for any other AI), why Plume credits cannot be used for one
	 *         ('' for any other AI), the connected AIs that could be chosen while it cannot,
	 *         whether none is chosen and Plume credits could be, and whether to offer setting one up.
	 */
	private static function image_provider_status(): array {
		$factory = new ProviderFactory( new ProviderSettings() );
		$choice  = $factory->image_choice();
		$ready   = $factory->image_ready();
		$plume   = ProviderFactory::PLUME_PICTURES === $choice;

		// Only someone who can choose one is told which are connected.
		$others = $ready || Connection::must_choose() || ! current_user_can( 'manage_options' ) ? [] : ( new Connectors( $factory ) )->picture_ais();
		// Google and OpenAI go by the names Settings gives them, not their connector's.
		foreach ( [ 'gemini', 'openai' ] as $slug ) {
			$id = Connectors::PROVIDERS[ $slug ];
			if ( isset( $others[ $id ] ) ) {
				$others[ $id ] = $factory->label( $slug );
			}
		}

		return [
			'label'          => $factory->image_label(),
			'ready'          => $ready,
			'viaWordPress'   => ProviderFactory::AI_CLIENT_SLUG === $factory->resolve_image_slug(),
			'recommended'    => $plume || 'gemini' === $choice,
			'credits'        => $plume && $ready ? self::picture_price() : 0,
			'off'            => $plume && ! $ready ? ProviderFactory::plume_pictures_off_message() : '',
			'others'         => array_values( $others ),
			'plumeOffered'   => '' === $choice && ProviderFactory::offers_plume_pictures(),
			'providerPrompt' => ProviderPrompt::data( $factory ),
		];
	}

	/**
	 * The sentence shown when the configured image provider cannot be built.
	 *
	 * One place for it, because three paths end here and they must not drift apart.
	 *
	 * @since 2.4.0
	 * @return string
	 */
	private static function provider_unavailable_message(): string {
		return __( 'The image provider set for this site is not available. Choose another in Plume AI → Settings.', 'plume' );
	}

	/**
	 * Turn a ProviderException from the provider seam into a REST error.
	 *
	 * Extracted from handle_generate() so the allow-list can be tested directly. The
	 * codes it does not list are unreachable today, because the seam has one throw;
	 * the slice that adds the adapter is where a second one arrives, and this is the
	 * line it has to come past.
	 *
	 * @since 2.4.0
	 * @param ProviderException $e Exception raised while building the image provider.
	 * @return \WP_REST_Response
	 */
	private static function provider_seam_error( ProviderException $e ): \WP_REST_Response {
		$code   = $e->get_error_code();
		$status = $e->get_http_status();

		// Only a message this seam is known to write for the owner is surfaced, so a
		// future provider that wraps an upstream API's words cannot pass them to a REST
		// caller by default. The status is clamped because ProviderException's
		// constructor defaults it to 0, which is not a valid response code, and 422
		// matches the key gate in handle_generate().
		$owner_readable = '' !== $e->getMessage()
			&& in_array( $code, self::OWNER_READABLE_PROVIDER_ERRORS, true );

		return self::error_response(
			$owner_readable ? $e->getMessage() : self::provider_unavailable_message(),
			'' !== $code ? $code : 'image_provider_unavailable',
			$status >= 400 && $status <= 599 ? $status : 422
		);
	}

	/**
	 * Count images against the AI Client's hourly ceilings: the person's and the site's.
	 *
	 * Reserves up front, before the images are generated, rather than recording
	 * afterwards. A batch that fails part-way therefore still counts, which is the
	 * safe direction for a spend control: recording afterwards would leave a provider
	 * error costing nothing here when it may well have cost the owner. Both ceilings
	 * are checked before either is written, so a refused request counts against neither.
	 *
	 * **One request at a time.** The Images screen sends the drafts of a batch as
	 * separate requests at once, which would all read the same count, so reading and
	 * writing happen under core's lock. A request that cannot get the lock in about a
	 * second counts without it: these are backstops against a runaway loop, so a stuck
	 * lock must not stop picture making.
	 *
	 * **A transient, so not durable.** On a site with a persistent object cache an
	 * eviction or a flush resets a counter silently. Fine for a backstop; the
	 * reason this must not be read as a quota.
	 *
	 * Local to this module on purpose. The managed-credit meter in Tiers is monthly,
	 * database-backed and tied to the proxy, and the AI Client route never reaches the
	 * proxy, so a counter there would mean two unrelated meanings for one number.
	 *
	 * @since 2.4.0
	 * @since NEXT_VERSION Adds the site ceiling and says which one refused.
	 * @param int $user_id Current user. 0 shares one counter between every
	 *                     unauthenticated caller, which is the stricter reading.
	 * @param int $count   Images this request would generate.
	 * @return array{retry_after: int, scope: string}|null Seconds until the refusing window
	 *                     resets and whose ceiling it is ('user' or 'site'), or null when
	 *                     the request fits.
	 */
	private static function reserve_ai_client_images( int $user_id, int $count ): ?array {
		/**
		 * Filters how many images one user may generate per hour through the
		 * WordPress AI Client. A numeric value below 1 switches off this per-person
		 * ceiling; the site ceiling still applies.
		 *
		 * Typed `mixed` rather than `int` because that is what a filter can really
		 * answer with, and the guard below depends on it: `phpstan-wordpress` reads
		 * this tag to type the `apply_filters()` return, so declaring `int` here
		 * would make the numeric check look redundant to static analysis while
		 * doing real work at runtime.
		 *
		 * @since 2.4.0
		 * @param mixed $limit   Images per hour. An integer is expected; anything
		 *                       else is ignored in favour of the default.
		 * @param int   $user_id User the ceiling applies to.
		 */
		$user_limit = self::image_limit(
			\apply_filters( 'plume_ai_client_hourly_image_limit', self::AI_CLIENT_HOURLY_IMAGES, $user_id ),
			self::AI_CLIENT_HOURLY_IMAGES
		);

		// A site that raised the per-person ceiling past the site default is not cut back by it.
		$site_default = max( self::AI_CLIENT_SITE_HOURLY_IMAGES, $user_limit );

		/**
		 * Filters how many images the whole site may generate per hour through the
		 * WordPress AI Client. A numeric value below 1 switches the site ceiling off.
		 *
		 * The default is 100, or the requesting person's own ceiling when that is higher,
		 * so where the per-person filter differs between people, so does this default.
		 *
		 * @since NEXT_VERSION
		 * @param mixed $limit Images per hour. An integer is expected; anything else is
		 *                     ignored in favour of the default.
		 */
		$site_limit = self::image_limit(
			\apply_filters( 'plume_ai_client_site_hourly_image_limit', $site_default ),
			$site_default
		);

		if ( $user_limit < 1 && $site_limit < 1 ) {
			return null;
		}

		if ( ! class_exists( '\WP_Upgrader' ) ) {
			require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		}

		$locked = false;
		for ( $try = 0; $try < 20 && ! $locked; $try++ ) {
			if ( $try > 0 ) {
				usleep( 50000 );
			}
			// Ten seconds, so a request that died holding the lock does not keep it for long.
			$locked = \WP_Upgrader::create_lock( self::AI_CLIENT_RATE_LOCK, 10 );
		}

		try {
			return self::count_images(
				[
					'user' => [ self::AI_CLIENT_RATE_PREFIX . $user_id, $user_limit ],
					'site' => [ self::AI_CLIENT_SITE_RATE_KEY, $site_limit ],
				],
				$count
			);
		} finally {
			if ( $locked ) {
				\WP_Upgrader::release_lock( self::AI_CLIENT_RATE_LOCK );
			}
		}
	}

	/**
	 * Add images to every counter, unless one of the ceilings has no room for them.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, array{0: string, 1: int}> $ceilings Scope => transient name and ceiling.
	 * @param int                                     $count    Images this request would generate.
	 * @return array{retry_after: int, scope: string}|null The refusal, or null when the request fits.
	 */
	private static function count_images( array $ceilings, int $count ): ?array {
		$now     = time();
		$windows = [];
		$refusal = null;

		foreach ( $ceilings as $scope => [ $key, $limit ] ) {
			if ( $limit < 1 ) {
				continue;
			}

			$window = self::read_image_window( $key, $now );

			if ( $window['used'] + $count > $limit ) {
				// At least a second, so a client honouring Retry-After never retries at once.
				$wait = max( 1, $window['reset'] - $now );

				// The longer wait, so "try again in N minutes" holds for both ceilings.
				if ( null === $refusal || $wait > $refusal['retry_after'] ) {
					$refusal = [
						'retry_after' => $wait,
						'scope'       => $scope,
					];
				}
				continue;
			}

			$windows[ $key ] = $window;
		}

		if ( null !== $refusal ) {
			return $refusal;
		}

		foreach ( $windows as $key => $window ) {
			\set_transient(
				$key,
				[
					'used'  => $window['used'] + $count,
					'reset' => $window['reset'],
				],
				// What is left of this window, not a fresh hour: expiring with the window
				// keeps the stored 'reset' and the transient's own lifetime in step, so a
				// steady trickle of requests cannot keep one window alive indefinitely.
				max( 1, $window['reset'] - $now )
			);
		}

		return null;
	}

	/**
	 * A filtered hourly ceiling, or the default when the answer is not a number.
	 *
	 * `null`, `''`, `false` and a non-numeric string all cast to 0, which would read as
	 * "switch the ceiling off" and leave a buggy callback silently removing a spend
	 * control. A deliberate 0 or less is still an opt-out, because the owner's own code
	 * chose it and the spend is theirs.
	 *
	 * @since NEXT_VERSION
	 * @param mixed $filtered What the filter answered.
	 * @param int   $fallback The default ceiling.
	 * @return int
	 */
	private static function image_limit( $filtered, int $fallback ): int {
		return is_numeric( $filtered ) ? (int) $filtered : $fallback;
	}

	/**
	 * The current hourly window stored under a counter.
	 *
	 * @since NEXT_VERSION
	 * @param string $key Transient name.
	 * @param int    $now Current Unix time.
	 * @return array{used: int, reset: int} A fresh window when none is running.
	 */
	private static function read_image_window( string $key, int $now ): array {
		$state = \get_transient( $key );

		// get_transient() returns false both for an absent key and for a stored false,
		// and a window whose end has passed is treated as absent, so all three start a
		// fresh window here rather than being told apart.
		if ( is_array( $state ) && isset( $state['used'], $state['reset'] ) && (int) $state['reset'] > $now ) {
			return [
				'used'  => (int) $state['used'],
				'reset' => (int) $state['reset'],
			];
		}

		return [
			'used'  => 0,
			'reset' => $now + HOUR_IN_SECONDS,
		];
	}
}
