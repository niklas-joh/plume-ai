<?php
/**
 * SEO module — REST routes and asset enqueuing for the AI SEO admin page.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Modules\Seo;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Plume\Admin\ProLine;
use Plume\Admin\ScreenAssets;
use Plume\Admin\ScreenData;
use Plume\Content\ModelJson;
use Plume\Content\ProviderFailure;
use Plume\Content\SeoPlugins;
use Plume\Core\RestApi;
use Plume\Modules\Concerns\BuildsRestErrorResponse;
use Plume\Providers\ManagedCatalogue;
use Plume\Providers\ProviderFactory;
use Plume\Providers\CompletionRequest;
use Plume\Providers\ProviderException;
use Plume\Providers\ProviderInterface;
use Plume\Settings\ProviderSettings;
use Plume\Telemetry\Surface;
use Plume\Telemetry\Telemetry;
use Plume\Tiers\TierManager;
use Plume\Modules\Images\ImagesModule;
use Plume\Tools\MetaAccess;
use Plume\Voice\ContentLanguage;
use Plume\Voice\SiteVoice;

/**
 * Registers the SEO module admin assets, REST routes, and the plume_seo_status REST field.
 *
 * The plume_seo_status field is registered with context ['edit'] so it only
 * appears when the REST request uses context=edit (e.g. PostList.jsx).
 */
class SeoModule {

	use BuildsRestErrorResponse;

	/**
	 * Longest SEO title, in characters, that search results show in full.
	 *
	 * @since 2.6.0
	 */
	private const META_TITLE_MAX = 60;

	/**
	 * Longest description, in characters, that search results show in full.
	 *
	 * @since 2.6.0
	 */
	private const DESCRIPTION_MAX = 160;

	/**
	 * User meta saying that this person has closed the line about Plume Pro's site check.
	 *
	 * @since NEXT_VERSION
	 */
	private const CHECK_HINT_CLOSED = 'plume_seo_site_check_hint';

	/**
	 * What the prompt asks for under each SEO field's key. The alt text line
	 * depends on whether the image is sent, so the caller fills it in.
	 *
	 * @since NEXT_VERSION
	 */
	private const VALUE_LINES = [
		'meta_title'     => 'SEO title, maximum ' . self::META_TITLE_MAX . ' characters, compelling and keyword-rich',
		'og_description' => 'Open Graph description, maximum ' . self::DESCRIPTION_MAX . ' characters, engaging summary',
		'excerpt'        => '1-3 sentence post summary for internal WordPress excerpt field',
		'alt_text'       => 'descriptive alt text for the featured image based on the post topic',
	];

	/**
	 * Register WordPress hooks for this module.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public static function register(): void {
		\add_action( 'admin_enqueue_scripts', [ self::class, 'enqueue_assets' ] );
		\add_action( 'rest_api_init', [ self::class, 'register_routes' ] );
		\add_action( 'rest_api_init', [ self::class, 'register_seo_status_field' ] );
		SeoTags::register();
	}

	/**
	 * Enqueue SEO module assets on the SEO admin page only.
	 *
	 * @since 1.0.0
	 * @param string $hook Current admin page hook suffix (unused; page detection uses $_GET).
	 * @return void
	 */
	public static function enqueue_assets( string $hook ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Required by admin_enqueue_scripts hook signature.
		// Only load on the SEO admin page.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only page detection, never output.
		if ( sanitize_key( \wp_unslash( $_GET['page'] ?? '' ) ) !== 'plume-seo' ) {
			return;
		}

		ScreenAssets::enqueue_script( 'seo' );

		\wp_localize_script( 'plume-seo', 'plumeData', array_merge( ScreenData::for_lists(), [ 'siteCheckHint' => self::site_check_hint() ] ) );

		// wp-components: the list and work areas are core parts, whose styles are
		// not loaded on every admin page.
		ScreenAssets::enqueue_style( 'seo', [ 'wp-components' ] );
	}

	/**
	 * Where the line about Plume Pro's site check leads. Not shown where that check would list no
	 * page: a site hidden from search engines, or one whose only SEO plugin Plume cannot write to.
	 *
	 * @since NEXT_VERSION
	 * @return string '' when the line is not shown.
	 */
	public static function site_check_hint(): string {
		$url = ProLine::url( self::CHECK_HINT_CLOSED );

		$hide = '' === $url
			|| '0' === (string) \get_option( 'blog_public' )
			|| [ SeoPlugins::OTHER ] === SeoPlugins::active();
		return $hide ? '' : $url;
	}

	/**
	 * Register the /plume/v1/seo/generate and /plume/v1/seo/apply REST routes.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public static function register_routes(): void {
		RestApi::register(
			'/seo/site-check-hint',
			RestApi::require_cap( 'manage_options' ),
			[
				'methods'  => \WP_REST_Server::CREATABLE,
				'callback' => static fn(): \WP_REST_Response => ProLine::close( self::CHECK_HINT_CLOSED ),
			]
		);

		RestApi::register(
			'/seo/generate',
			[ self::class, 'check_post_permission' ],
			[
				'methods'  => \WP_REST_Server::CREATABLE,
				'callback' => [ self::class, 'handle_generate' ],
				'args'     => [
					'post_id' => [
						'required'          => true,
						'type'              => 'integer',
						'sanitize_callback' => 'absint',
					],
					'surface' => Surface::rest_arg(),
					// No sanitize_callback, so core checks the type and the enum itself.
					'field'   => [
						'required' => false,
						'type'     => 'string',
						'enum'     => array_keys( self::VALUE_LINES ),
					],
				],
			]
		);

		RestApi::register(
			'/seo/apply',
			[ self::class, 'check_post_permission' ],
			[
				'methods'  => \WP_REST_Server::CREATABLE,
				'callback' => [ self::class, 'handle_apply' ],
				'args'     => [
					'post_id'        => [
						'required'          => true,
						'type'              => 'integer',
						'sanitize_callback' => 'absint',
					],
					'meta_title'     => [
						'required'          => false,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					],
					'og_description' => [
						'required'          => false,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					],
					'excerpt'        => [
						'required'          => false,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_textarea_field',
					],
					'alt_text'       => [
						'required'          => false,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					],
				],
			]
		);
	}

	/**
	 * Authorise an SEO request against the specific post it targets.
	 *
	 * Both routes read and write post data, so a generic `edit_posts` check is not
	 * enough — it would let any contributor act on another author's post. The
	 * capability is resolved against the requested post ID instead. Requests for a
	 * post that does not exist are allowed through so the handlers can return their
	 * existing 404 rather than a misleading 403.
	 *
	 * @since 1.13.2
	 * @param \WP_REST_Request $request Incoming REST request carrying post_id.
	 * @return bool|\WP_Error True when permitted; WP_Error with 403 status otherwise.
	 */
	public static function check_post_permission( \WP_REST_Request $request ): bool|\WP_Error {
		$post_id = \absint( $request->get_param( 'post_id' ) );

		if ( 0 !== $post_id && null === \get_post( $post_id ) ) {
			return true;
		}

		if ( ! \current_user_can( 'edit_post', $post_id ) ) {
			return new \WP_Error(
				'rest_forbidden',
				\__( 'Sorry, you are not allowed to edit this content.', 'plume' ),
				[ 'status' => 403 ]
			);
		}

		return true;
	}

	/**
	 * Generate SEO metadata for a post using the default AI provider.
	 *
	 * Returns an associative array with keys meta_title, og_description, excerpt,
	 * alt_text, alt_text_source ('image' when the alt text was written from the
	 * featured image, else 'post'), has_featured_image and tokens_used. Returns
	 * WP_Error on provider or parsing failure.
	 *
	 * With $describe_image, a small copy of the featured image is sent so the alt
	 * text describes the picture: with the one SEO request when the default provider
	 * can see images (retried once without the image if the provider rejects it), or
	 * as a second, small request to the image provider otherwise. That second request
	 * is a normal SEO call (one managed credit), and its failure never fails Generate.
	 *
	 * With $field, only that value is written and returned. The image is then sent for
	 * alt text alone, and when it has to go to the image provider that is the only
	 * request made unless it returns nothing.
	 *
	 * **Authorization:** This method performs a post-level capability check.
	 * It verifies that $user_id holds 'edit_post' for $post_id and returns a
	 * 'forbidden' WP_Error if not. The REST path enforces the same post-level
	 * capability up front via check_post_permission(); any future caller should
	 * supply its own guard at minimum.
	 *
	 * **Side effects:** On success this method fires a live AI provider request.
	 * On Plume credits the service counts and limits the spend, and it is not
	 * reversible if the result is discarded.
	 *
	 * @since 1.0.0
	 * @since 2.2.0 Returns the 'rate_limit_exceeded' error code (instead of
	 *                      'provider_error') when the managed service's monthly credits
	 *                      are exhausted.
	 * @since 2.3.0 Accepts $surface.
	 * @since 2.4.0 Accepts $describe_image; returns alt_text_source and has_featured_image,
	 *                     and tokens_used covers both calls when the image provider was asked.
	 * @since 2.5.0 All four values are written in the resolved content language
	 *                     (see ContentLanguage), on every path rather than the alt text alone.
	 * @since 2.6.0 meta_title and og_description are cut to the search result limits.
	 * @since NEXT_VERSION Accepts $field.
	 * @param int    $post_id        Post ID to generate metadata for.
	 * @param int    $user_id        WordPress user ID on whose behalf generation is performed; must hold edit_post for $post_id.
	 * @param string $surface        Plugin screen the request came from (Surface::VALUES), for usage
	 *                               statistics only; anything else is reported as ''.
	 * @param bool   $describe_image Send the featured image so the alt text describes it. Only
	 *                               when $user_id may also edit the image.
	 * @param string $field          One of meta_title, og_description, excerpt or alt_text to
	 *                               write only that value, or '' for all four.
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function generate_for_post( int $post_id, int $user_id, string $surface = '', bool $describe_image = false, string $field = '' ): array|\WP_Error {
		$post = \get_post( $post_id );

		if ( ! $post ) {
			return new \WP_Error( 'not_found', __( 'Post not found.', 'plume' ) );
		}

		if ( ! \user_can( $user_id, 'edit_post', $post_id ) ) {
			return new \WP_Error( 'forbidden', __( 'Forbidden.', 'plume' ) );
		}

		if ( '' !== $field && ! array_key_exists( $field, self::VALUE_LINES ) ) {
			return new \WP_Error( 'invalid_field', __( 'Unknown field.', 'plume' ) );
		}

		$title   = $post->post_title;
		$excerpt = $post->post_excerpt;
		$content = \wp_strip_all_tags( $post->post_content );
		$content = mb_substr( $content, 0, 2000 );

		$thumb_id           = (int) \get_post_thumbnail_id( $post_id );
		$has_featured_image = $thumb_id > 0 && 'attachment' === \get_post_type( $thumb_id );

		// Sending an image the user can never save alt text for would spend a credit for nothing.
		$wants_image = $describe_image && $has_featured_image && \user_can( $user_id, 'edit_post', $thumb_id )
			&& ( '' === $field || 'alt_text' === $field );

		// One ID for every call of this Generate, so usage statistics group them.
		$turn_id  = Telemetry::new_turn_id();
		$metadata = [
			'feature' => 'seo',
			'post_id' => $post_id,
			'surface' => Surface::normalise( $surface ),
		];
		if ( '' !== $turn_id ) {
			$metadata['turn_id'] = $turn_id;
		}

		try {
			// Resolved inside the try, because a third-party callback on
			// plume_seo_post_locale that throws must not turn a handled REST error
			// into a fatal. Resolved once, so the filter fires once per Generate.
			$language = ContentLanguage::resolve( $post_id, 'seo', (string) ( SiteVoice::get()['language'] ?? '' ) );
			// phrase() always names something, falling back to the locale code, so there
			// is no empty case to guard against here.
			$lines       = '' === $field ? self::VALUE_LINES : [ $field => self::VALUE_LINES[ $field ] ];
			$in_language = ( '' === $field ? 'Write all four values in ' : 'Write the value in ' ) . $language->phrase() . '.';
			$text_msg    = [
				'role'    => 'user',
				'content' => self::seo_prompt( $title, $excerpt, $content, $lines, $in_language ),
			];

			$factory  = new ProviderFactory( new ProviderSettings() );
			$provider = $factory->make_default();

			// Pick where the image goes first, so it is not read or resized for nothing.
			$combined = $wants_image && null !== $provider->image_message( '', 'image/jpeg', '' );
			// A post written through the WordPress AI Client stays there: its image is not sent
			// to the vision provider, which on a keyless site is the managed service and would
			// spend credits and name a second destination. Alt text then comes from the post.
			$on_ai_client = ProviderFactory::AI_CLIENT_SLUG === $provider->get_slug();
			$vision       = $combined ? $provider : ( $wants_image && ! $on_ai_client ? self::fallback_image_provider( $factory ) : null );
			$image        = null !== $vision ? SeoImagePayload::for_attachment( $thumb_id ) : null;

			$image_msg = null;
			if ( null !== $image && $combined ) {
				$lines['alt_text'] = 'alt text for the attached image. ' . self::alt_instructions( '', $language->instruction() );
				$image_msg         = $provider->image_message(
					self::seo_prompt( $title, $excerpt, $content, $lines, $in_language ),
					$image['mime'],
					$image['base64']
				);
			}

			// Alt text on its own needs no SEO request when the image provider can write it.
			if ( 'alt_text' === $field && null !== $image && ! $combined ) {
				$alt     = self::generate_alt_from_image( $vision, $image, $title, $language->instruction(), $metadata );
				$written = null !== $alt ? \sanitize_text_field( $alt['alt_text'] ) : '';
				if ( '' !== $written ) {
					return [
						'alt_text'           => $written,
						'alt_text_source'    => 'image',
						'has_featured_image' => true,
						'tokens_used'        => $alt['tokens_used'],
					];
				}
				// It gave nothing, so write it from the post and do not ask it again.
				$image = null;
			}

			[ $response, $alt_text_source ] = self::complete_seo( $provider, $factory, $image_msg, $text_msg, $metadata );
		} catch ( \Throwable $e ) {
			[ $message, $code, $status ] = ProviderFailure::describe( $e );
			return new \WP_Error( $code, $message, [ 'status' => $status ] );
		}

		$data = ModelJson::decode( $response->content );

		if ( null === $data ) {
			$message = $response->is_cut_off()
				? __( 'The AI reply was cut short. Please try again.', 'plume' )
				: __( 'AI returned invalid JSON.', 'plume' );
			return new \WP_Error( 'invalid_json', $message );
		}

		$alt_text    = self::trim_alt_text( (string) ( $data['alt_text'] ?? '' ) );
		$tokens_used = $response->total_tokens;

		if ( null !== $image && ! $combined ) {
			$alt = self::generate_alt_from_image( $vision, $image, $title, $language->instruction(), $metadata );
			if ( null !== $alt ) {
				$alt_text        = $alt['alt_text'];
				$alt_text_source = 'image';
				$tokens_used    += $alt['tokens_used'];
			}
		}

		$values    = [
			'meta_title'     => self::fit_length( \sanitize_text_field( $data['meta_title'] ?? '' ), self::META_TITLE_MAX ),
			'og_description' => self::fit_length( \sanitize_text_field( $data['og_description'] ?? '' ), self::DESCRIPTION_MAX ),
			'excerpt'        => \sanitize_textarea_field( $data['excerpt'] ?? '' ),
			'alt_text'       => \sanitize_text_field( $alt_text ),
		];
		$about_alt = [
			'alt_text_source'    => $alt_text_source,
			'has_featured_image' => $has_featured_image,
		];

		if ( '' === $field ) {
			return $values + $about_alt + [ 'tokens_used' => $tokens_used ];
		}

		// An empty value would blank what the person has in the field.
		if ( '' === $values[ $field ] ) {
			return new \WP_Error( 'empty_suggestion', __( 'The AI did not write this field. Please try again.', 'plume' ) );
		}

		return [ $field => $values[ $field ] ]
			+ ( 'alt_text' === $field ? $about_alt : [] )
			+ [ 'tokens_used' => $tokens_used ];
	}

	/**
	 * Build the SEO prompt for the wanted keys.
	 *
	 * @since 2.4.0
	 * @since 2.5.0 Accepts $language_sentence, so all four values are written in
	 *                     the resolved language on every path, image or no image.
	 * @since NEXT_VERSION Takes the wanted keys, so one field can be asked for.
	 * @param string               $title             Post title.
	 * @param string               $excerpt           Current excerpt.
	 * @param string               $content           Post text, already cut to 2000 characters.
	 * @param array<string,string> $lines             What each wanted value should be, keyed by field.
	 * @param string               $language_sentence Sentence naming the language to write in.
	 * @return string
	 */
	private static function seo_prompt( string $title, string $excerpt, string $content, array $lines, string $language_sentence ): string {
		$keys = 1 === count( $lines ) ? 'this one key' : 'these four keys';

		$prompt = "You are an SEO specialist. Analyse this blog post and return a JSON object with exactly {$keys}:\n";
		foreach ( $lines as $key => $line ) {
			$prompt .= "- \"{$key}\": {$line}\n";
		}

		return $prompt
			. $language_sentence . "\n"
			. "Post title: {$title}\n"
			. "Current excerpt: {$excerpt}\n"
			. "Post content (first 2000 chars): {$content}\n\n"
			. 'Return only valid JSON. No markdown fences, no commentary.';
	}

	/**
	 * The alt text instructions shared by both ways of sending the image.
	 *
	 * @since 2.4.0
	 * @since 2.5.0 Takes the finished language sentence instead of a locale code.
	 * @param string $title    Post title to name for context, or '' when the prompt already has it.
	 * @param string $sentence Sentence naming the language to write in, or '' to say nothing.
	 * @return string
	 */
	private static function alt_instructions( string $title, string $sentence ): string {
		// Trimmed, so an empty sentence leaves no trailing space behind.
		return trim(
			"About 125 characters, one sentence. Do not start with 'Image of' or 'Picture of'. Describe what is visible. "
			. ( '' !== $title ? "Use the post title only for context: {$title}. " : 'Use the post title only for context. ' )
			. $sentence
		);
	}

	/**
	 * Build the SEO completion request around one user message.
	 *
	 * @since 2.4.0
	 * @param array<string,mixed> $message  User message (text only, or text and image).
	 * @param array<string,mixed> $metadata Request metadata.
	 * @return CompletionRequest
	 */
	private static function seo_request( array $message, array $metadata ): CompletionRequest {
		return new CompletionRequest(
			messages:   [ $message ],
			system:     'You are an expert SEO specialist for WordPress blogs.',
			max_tokens: 512,
			metadata:   $metadata,
		);
	}

	/**
	 * Send the SEO request, with the image when there is an image message.
	 *
	 * A request the provider rejects because of the image is retried once without it,
	 * so Generate still works with alt text from the post.
	 *
	 * @since 2.4.0
	 * @param ProviderInterface        $provider  Default provider.
	 * @param ProviderFactory          $factory   Factory, to tell the route.
	 * @param array<string,mixed>|null $image_msg Text and image message, or null to send text only.
	 * @param array<string,mixed>      $text_msg  Text-only message.
	 * @param array<string,mixed>      $metadata  Request metadata.
	 * @return array{0: \Plume\Providers\CompletionResponse, 1: string} Response and alt_text_source.
	 * @throws ProviderException When the request fails for any other reason, or the retry fails.
	 */
	private static function complete_seo( ProviderInterface $provider, ProviderFactory $factory, ?array $image_msg, array $text_msg, array $metadata ): array {
		if ( null === $image_msg ) {
			return [ $provider->complete( self::seo_request( $text_msg, $metadata ) ), 'post' ];
		}
		try {
			return [ $provider->complete( self::seo_request( $image_msg, $metadata ) ), 'image' ];
		} catch ( ProviderException $e ) {
			if ( ! self::is_image_rejection( $e, $factory, $provider->get_slug() ) ) {
				throw $e;
			}
		}
		return [ $provider->complete( self::seo_request( $text_msg, $metadata ) ), 'post' ];
	}

	/**
	 * Whether a failed request with the image should be retried once without it.
	 *
	 * The managed service hides the provider's own status: any provider failure,
	 * a rejected image included, comes back as provider_unavailable. A direct call
	 * shows the provider's HTTP 400. Credits, auth, registration and timeouts are
	 * never retried. The tier is the current user's, as in ProviderFactory::make_default().
	 *
	 * @since 2.4.0
	 * @param ProviderException $e       The failure.
	 * @param ProviderFactory   $factory Factory, to tell the route.
	 * @param string            $slug    Provider slug.
	 * @return bool
	 */
	private static function is_image_rejection( ProviderException $e, ProviderFactory $factory, string $slug ): bool {
		if ( $factory->is_managed_route( $slug, TierManager::get_user_tier() ) ) {
			return 'provider_unavailable' === $e->get_error_code();
		}
		return 400 === $e->get_http_status();
	}

	/**
	 * Ask the image provider for alt text when the default provider cannot see images.
	 *
	 * Any failure returns null so the post-based alt text is kept and Generate still
	 * succeeds.
	 *
	 * @since 2.4.0
	 * @param ProviderInterface                 $provider Image provider from fallback_image_provider().
	 * @param array{mime:string, base64:string} $image    Image copy.
	 * @param string                            $title             Post title, for context.
	 * @param string                            $language_sentence Sentence naming the language to write in.
	 * @param array<string,mixed>               $metadata          Metadata shared with the main call.
	 * @return array{alt_text:string, tokens_used:int}|null
	 */
	private static function generate_alt_from_image( ProviderInterface $provider, array $image, string $title, string $language_sentence, array $metadata ): ?array {
		try {
			$message = $provider->image_message(
				'Write alt text for this image. ' . self::alt_instructions( $title, $language_sentence ),
				$image['mime'],
				$image['base64']
			);
			if ( null === $message ) {
				return null;
			}
			$response = $provider->complete(
				new CompletionRequest(
					messages:    [ $message ],
					system:      'You write alt text for images on WordPress sites.',
					temperature: 0.2,
					max_tokens:  100,
					metadata:    $metadata,
				)
			);
		} catch ( \Throwable $e ) {
			return null;
		}

		$alt_text = self::trim_alt_text( $response->content );
		if ( '' === $alt_text ) {
			return null;
		}
		return [
			'alt_text'    => $alt_text,
			'tokens_used' => $response->total_tokens,
		];
	}

	/**
	 * The image provider, when it can describe images for this site.
	 *
	 * Resolved through make_vision_provider(), the route for *reading* an image, which is
	 * always native; make_image_provider() resolves the route for *generating* one.
	 *
	 * The make_vision_provider() result does not go through resolve_text_slug(), so a provider
	 * the managed service does not serve is checked here: the Worker would refuse the
	 * request.
	 *
	 * The tier is the current user's, as in ProviderFactory::make_default(), so this
	 * assumes generate_for_post() runs for the current user (true for REST and Chat).
	 *
	 * Any failure, an unknown image provider setting included, returns null: the
	 * fallback must never fail the whole Generate.
	 *
	 * @since 2.4.0
	 * @param ProviderFactory $factory Provider factory.
	 * @return ProviderInterface|null Null when no image provider can take the image.
	 */
	private static function fallback_image_provider( ProviderFactory $factory ): ?ProviderInterface {
		try {
			$provider = $factory->make_vision_provider();
			if ( ! $provider->is_available() || null === $provider->image_message( '', 'image/jpeg', '' ) ) {
				return null;
			}
			$tier = TierManager::get_user_tier();
			$slug = $provider->get_slug();
			if ( $factory->is_managed_route( $slug, $tier ) && ! ManagedCatalogue::is_enabled( $slug, $tier ) ) {
				return null;
			}
			return $provider;
		} catch ( \Throwable $e ) {
			return null;
		}
	}

	/**
	 * Cut text to a character limit at the most natural point, without an ellipsis.
	 *
	 * In order of preference: the last sentence end, the last word boundary, a hard
	 * cut. The first two are used only when they keep at least half of the limit.
	 *
	 * @since 2.6.0
	 * @param string $text Sanitised text.
	 * @param int    $max  Longest length allowed, in characters.
	 * @return string The text, unchanged when it already fits.
	 */
	private static function fit_length( string $text, int $max ): string {
		if ( mb_strlen( $text ) <= $max ) {
			return $text;
		}

		$cut  = mb_substr( $text, 0, $max );
		$half = $max / 2;
		$tail = '/[\s,;:|&(\-\x{2013}\x{2014}]+$/u';

		// One character past the cut, to see what follows a mark that ends it. Three letters
		// before a full stop keep abbreviations and ordinals from counting as sentence ends.
		if ( preg_match( '/^.*(?:(?<=\p{L}{3})\.|[!?])(?=\s)/su', mb_substr( $text, 0, $max + 1 ), $sentence )
			&& mb_strlen( $sentence[0] ) >= $half
		) {
			return $sentence[0];
		}

		$words = $cut;
		if ( ! preg_match( '/^\s/u', mb_substr( $text, $max, 1 ) ) ) {
			// The cut falls inside a word, so step back to the whitespace before it.
			$words = preg_match( '/^(.*)\s/su', $cut, $before ) ? $before[1] : '';
		}
		$words = (string) preg_replace( $tail, '', $words );
		if ( '' !== $words && mb_strlen( $words ) >= $half ) {
			return $words;
		}

		$hard = (string) preg_replace( $tail, '', $cut );
		return '' !== $hard ? $hard : $cut;
	}

	/**
	 * Clean up alt text from a model: fences, wrapping quotes, a leading "Image of", length.
	 *
	 * A closing full stop is kept: it is normal in alt text and helps screen readers pause.
	 *
	 * @since 2.4.0
	 * @param string $text Raw alt text.
	 * @param int    $max  Length to cut to when the text is far too long.
	 * @return string
	 */
	private static function trim_alt_text( string $text, int $max = 125 ): string {
		$text       = trim( $text );
		$text       = (string) preg_replace( '/^```[a-z]*\s*|\s*```$/i', '', $text );
		$text       = trim( $text, " \t\n\r\0\x0B\"'\u{201C}\u{201D}\u{2018}\u{2019}" );
		$unprefixed = (string) preg_replace( '/^(?:image|picture|photo)\s+of\s+/i', '', $text );
		if ( $unprefixed !== $text && '' !== $unprefixed ) {
			// "Image of a heron" becomes "A heron", still a sentence.
			$unprefixed = mb_strtoupper( mb_substr( $unprefixed, 0, 1 ) ) . mb_substr( $unprefixed, 1 );
		}
		$text = $unprefixed;

		// A little over the target is fine; only clearly long text is cut.
		if ( mb_strlen( $text ) > 150 ) {
			$cut   = mb_substr( $text, 0, $max );
			$space = mb_strrpos( $cut, ' ' );
			$text  = rtrim( false !== $space ? mb_substr( $cut, 0, $space ) : $cut, ' ,;:-' );
		}

		return $text;
	}

	/**
	 * REST handler for POST /plume/v1/seo/generate.
	 *
	 * Validates the request, checks post-level edit capability, then delegates
	 * to generate_for_post() and maps any WP_Error to the appropriate HTTP status.
	 *
	 * @since 1.0.0
	 * @since 2.2.0 Error bodies carry `message` and `code` alongside `error`;
	 *                      credit exhaustion is returned as 429 'rate_limit_exceeded'.
	 * @since 2.3.0 Accepts `surface` (the plugin screen) for usage statistics.
	 * @since 2.4.0 Sends the featured image for alt text; the reply adds
	 *                     `alt_text_source` and `has_featured_image`.
	 * @since 2.7.0 A timeout is reported as 'request_timeout', and a missing own key
	 *                     as 422 'provider_key_missing'.
	 * @since NEXT_VERSION Accepts `field`, to write one value only.
	 * @param \WP_REST_Request $request Incoming REST request.
	 * @return \WP_REST_Response
	 */
	public static function handle_generate( \WP_REST_Request $request ): \WP_REST_Response {
		$post_id = $request->get_param( 'post_id' );
		$user_id = \get_current_user_id();
		$surface = $request->get_param( 'surface' );

		$post = \get_post( $post_id );
		if ( ! $post ) {
			return self::error_response( __( 'Post not found.', 'plume' ), 'not_found', 404 );
		}

		// The SEO screen always asks for alt text that describes the featured image.
		$field  = (string) $request->get_param( 'field' );
		$result = self::generate_for_post( $post_id, $user_id, is_string( $surface ) ? $surface : '', true, $field );
		if ( \is_wp_error( $result ) ) {
			$code     = (string) $result->get_error_code();
			$code_map = [
				'not_found' => 404,
				'forbidden' => 403,
				// 'invalid_json' falls through to 500.
			];
			// A failed provider call carries its own status.
			$status = (int) ( $result->get_error_data()['status'] ?? $code_map[ $code ] ?? 500 );
			return self::error_response( $result->get_error_message(), $code, $status );
		}

		return new \WP_REST_Response( array_merge( [ 'post_id' => $post_id ], $result ), 200 );
	}

	/**
	 * Apply SEO metadata fields to a post and its featured image.
	 *
	 * Expects $fields with optional keys: 'excerpt', 'meta_title', 'og_description', 'alt_text'.
	 * Returns an array with 'post_id', 'updated' (list of applied field names) and
	 * 'skipped' (field name => reason code, always a JSON object, '{}' when empty).
	 *
	 * Without a featured image, alt text is stored as the post's image alt brief and
	 * counts as updated. Alt text reason codes: 'image_missing' (the thumbnail is not
	 * an attachment), 'cannot_edit_image' and 'save_failed' (the value read back after
	 * saving differs, for example because another plugin changed it in a hook).
	 *
	 * The meta title and description are each saved to every key SeoPlugins::write_keys()
	 * names, and to the active SEO plugin's own record, or to none: when the user may not edit
	 * one of them, the field is skipped as 'cannot_edit_field', and when Squirrly refuses it,
	 * as 'save_failed'.
	 *
	 * @since 1.0.0
	 * @since 1.14.0 Added $user_id; alt text requires edit_post on the attachment.
	 * @since 2.4.0 Without a featured image, alt text is kept as the post's image alt brief.
	 * @since 2.4.0 Returns a 'skipped' map of field => reason code; alt text is read back after saving.
	 * @since 2.6.0 Each meta key is checked against the user before it is written.
	 * @since 2.6.0 Takes unslashed values and keeps their backslashes.
	 * @since NEXT_VERSION The title and description also reach All in One SEO, SEOPress,
	 *                     The SEO Framework and sites with no SEO plugin.
	 * @since NEXT_VERSION The same for Slim SEO, SmartCrawl, Squirrly and Jetpack SEO tools.
	 * @param int                  $post_id Post ID to apply metadata to.
	 * @param array<string,string> $fields  Associative array of SEO field values. Callers are responsible
	 *                                      for sanitising values before passing them in — this method writes
	 *                                      values directly to post meta and wp_update_post() without additional
	 *                                      sanitisation. The REST path sanitises via register_rest_route() args;
	 *                                      any future direct caller must apply sanitize_text_field() /
	 *                                      sanitize_textarea_field() itself.
	 * @param int                  $user_id Optional. User performing the change; defaults to the current user.
	 *                                      Meta is only written where this user may edit the field, and alt
	 *                                      text only when they may also edit the attachment.
	 * @return array{post_id: int, updated: string[], skipped: object}
	 */
	public static function apply_for_post( int $post_id, array $fields, int $user_id = 0 ): array {
		$updated = [];
		$skipped = [];
		$user_id = 0 !== $user_id ? $user_id : \get_current_user_id();

		$excerpt = $fields['excerpt'] ?? null;
		if ( null !== $excerpt && '' !== $excerpt ) {
			// wp_update_post() would otherwise save only the new excerpt as a revision; this captures the original first.
			\wp_save_post_revision( $post_id );
			\wp_update_post(
				[
					'ID'           => $post_id,
					'post_excerpt' => \wp_slash( $excerpt ),
				]
			);
			$updated[] = 'excerpt';
		}

		$allowed = [];
		foreach ( array_keys( SeoPlugins::OWN_KEYS ) as $field ) {
			$value = $fields[ $field ] ?? null;
			if ( null === $value || '' === $value ) {
				continue;
			}
			if ( ! SeoPlugins::aioseo_allows() ) {
				$skipped[ $field ] = 'cannot_edit_field';
				continue;
			}
			// All are checked before any is written, so the plugins never disagree.
			foreach ( SeoPlugins::guarded_keys( $field ) as $key ) {
				if ( ! MetaAccess::may_edit( $user_id, $post_id, $key ) ) {
					$skipped[ $field ] = 'cannot_edit_field';
					continue 2;
				}
			}
			$allowed[ $field ] = $value;
		}

		// Squirrly can refuse, so it goes first: what it refuses is not saved anywhere.
		foreach ( SeoPlugins::save_to_squirrly( $post_id, $allowed ) as $field ) {
			$skipped[ $field ] = 'save_failed';
			unset( $allowed[ $field ] );
		}
		foreach ( $allowed as $field => $value ) {
			foreach ( SeoPlugins::write_keys( $field ) as $key ) {
				\update_post_meta( $post_id, $key, \wp_slash( $value ) );
			}
			$updated[] = $field;
		}
		SeoPlugins::save_to_slim_seo( $post_id, $allowed );
		SeoPlugins::save_to_aioseo( $post_id, $allowed );

		$alt_text = $fields['alt_text'] ?? null;
		if ( null !== $alt_text && '' !== $alt_text ) {
			$thumb_id = (int) \get_post_thumbnail_id( $post_id );
			if ( ! $thumb_id ) {
				// No image yet: keep the alt text on the post so the Images screen can use it
				// as a prompt and as the alt text of the image it creates.
				\update_post_meta( $post_id, ImagesModule::ALT_BRIEF_META, \wp_slash( $alt_text ) );
				$updated[] = 'alt_text';
			} elseif ( 'attachment' !== \get_post_type( $thumb_id ) ) {
				$skipped['alt_text'] = 'image_missing';
			} elseif ( ! \user_can( $user_id, 'edit_post', $thumb_id ) || ! MetaAccess::may_edit( $user_id, $thumb_id, '_wp_attachment_image_alt' ) ) {
				// edit_post on the parent post does not grant rights over the attachment.
				$skipped['alt_text'] = 'cannot_edit_image';
			} else {
				\update_post_meta( $thumb_id, '_wp_attachment_image_alt', \wp_slash( $alt_text ) );
				// Always read back: update_post_meta() is also false for an unchanged value,
				// and a plugin hook can overwrite the value after a successful write (#1155).
				\wp_cache_delete( $thumb_id, 'post_meta' );
				$stored = (string) \get_post_meta( $thumb_id, '_wp_attachment_image_alt', true );
				if ( $alt_text === $stored ) {
					$updated[] = 'alt_text';
				} else {
					$skipped['alt_text'] = 'save_failed';
				}
			}
		}

		return [
			'post_id' => $post_id,
			'updated' => $updated,
			// An empty PHP array would encode as JSON [], so keep the reply an object.
			'skipped' => (object) $skipped,
		];
	}

	/**
	 * REST handler for POST /plume/v1/seo/apply.
	 *
	 * Validates the request, checks post-level edit capability, then delegates
	 * to apply_for_post() and returns the list of applied fields.
	 *
	 * @since 1.0.0
	 * @since 2.4.0 The reply carries apply_for_post()'s 'skipped' map of field => reason code.
	 * @since NEXT_VERSION The reply carries 'values', each saved field as it was cleaned.
	 * @param \WP_REST_Request $request Incoming REST request.
	 * @return \WP_REST_Response
	 */
	public static function handle_apply( \WP_REST_Request $request ): \WP_REST_Response {
		$post_id = $request->get_param( 'post_id' );
		$post    = \get_post( $post_id );

		if ( ! $post ) {
			return self::error_response( __( 'Post not found.', 'plume' ), 'not_found', 404 );
		}

		if ( ! \current_user_can( 'edit_post', $post_id ) ) {
			return self::error_response( __( 'Forbidden.', 'plume' ), 'forbidden', 403 );
		}

		$fields = [
			'excerpt'        => $request->get_param( 'excerpt' ),
			'meta_title'     => $request->get_param( 'meta_title' ),
			'og_description' => $request->get_param( 'og_description' ),
			'alt_text'       => $request->get_param( 'alt_text' ),
		];

		$result = self::apply_for_post( $post_id, $fields );

		// What was saved after cleaning, so the screen can show it rather than what was typed.
		$result['values'] = (object) array_intersect_key( $fields, array_flip( $result['updated'] ) );

		return new \WP_REST_Response( $result, 200 );
	}

	/**
	 * Register the plume_seo_status REST field on all configured post types.
	 *
	 * Each field property is an object with a 'status' (filled|empty) key and a
	 * 'value' key containing the actual stored string, so JS consumers can
	 * pre-populate edit fields on row expand without a separate fetch.
	 *
	 * @since 1.0.0
	 * @since 1.9.0 Each field sub-schema now includes a 'value' property alongside 'status'.
	 * @return void
	 */
	public static function register_seo_status_field(): void {
		$post_types = (array) \apply_filters( 'plume_seo_post_types', [ 'post', 'page' ] );
		foreach ( $post_types as $post_type ) {
			\register_rest_field(
				$post_type,
				'plume_seo_status',
				[
					'get_callback'    => [ self::class, 'get_seo_status' ],
					'update_callback' => null,
					'schema'          => [
						'type'       => 'object',
						'context'    => [ 'edit' ],
						'properties' => [
							'meta_title'     => [
								'type'       => 'object',
								'properties' => [
									'status'  => [
										'type' => 'string',
										'enum' => [ 'filled', 'empty' ],
									],
									'value'   => [ 'type' => 'string' ],
									'earlier' => [ 'type' => 'string' ],
								],
							],
							'og_description' => [
								'type'       => 'object',
								'properties' => [
									'status'  => [
										'type' => 'string',
										'enum' => [ 'filled', 'empty' ],
									],
									'value'   => [ 'type' => 'string' ],
									'earlier' => [ 'type' => 'string' ],
								],
							],
							'excerpt'        => [
								'type'       => 'object',
								'properties' => [
									'status' => [
										'type' => 'string',
										'enum' => [ 'filled', 'empty' ],
									],
									'value'  => [ 'type' => 'string' ],
								],
							],
							'alt_text'       => [
								'type'       => 'object',
								'properties' => [
									'status' => [
										'type' => 'string',
										'enum' => [ 'filled', 'empty' ],
									],
									'value'  => [ 'type' => 'string' ],
								],
							],
						],
					],
				]
			);
		}
	}

	/**
	 * REST field callback: return the SEO fill status and actual value for each tracked field.
	 *
	 * Each entry in the returned array is an associative array with:
	 * - 'status' (string): 'filled' when a non-empty value exists, 'empty' otherwise.
	 * - 'value'  (string): the raw stored value (empty string when none is saved).
	 * - 'earlier' (string): title and description only, and only while empty: text saved
	 *   before that the page does not show, offered for saving again.
	 *
	 * Returning the value alongside the status allows JS consumers to pre-populate
	 * edit fields on row expand without triggering an additional REST request.
	 *
	 * @since 1.0.0
	 * @since 2.6.0 Reads the excerpt from the post, so it is right whatever fields were requested.
	 * @param array<string, mixed> $post_data Associative REST post data array.
	 * @return array<string, array{status: string, value: string, earlier?: string}> Map of field names to status/value pairs.
	 */
	public static function get_seo_status( array $post_data ): array {
		$post_id = $post_data['id'];

		if ( ! \current_user_can( 'edit_post', $post_id ) ) {
			return [];
		}

		// Read meta directly: core's post_meta object cache already caches these values,
		// primes them for REST collections and invalidates them on every meta add/update/delete.
		// A separate plugin cache only served stale values under persistent object caches (#1105).
		$meta_title     = SeoPlugins::value( $post_id, 'meta_title' );
		$og_description = SeoPlugins::value( $post_id, 'og_description' );

		$thumb_id = \get_post_thumbnail_id( $post_id );
		$alt_text = (string) ( $thumb_id
			? \get_post_meta( $thumb_id, '_wp_attachment_image_alt', true )
			: \get_post_meta( $post_id, ImagesModule::ALT_BRIEF_META, true ) );

		// Read from the post, not from $post_data: that only holds the fields the request asked for,
		// and the list screens leave the excerpt out so WordPress does not render it for every row.
		$excerpt = (string) \get_post_field( 'post_excerpt', $post_id, 'raw' );

		return [
			'meta_title'     => self::text_status( $post_id, 'meta_title', $meta_title ),
			'og_description' => self::text_status( $post_id, 'og_description', $og_description ),
			'excerpt'        => [
				'status' => $excerpt ? 'filled' : 'empty',
				'value'  => $excerpt,
			],
			'alt_text'       => [
				'status' => $alt_text ? 'filled' : 'empty',
				'value'  => $alt_text,
			],
		];
	}

	/**
	 * The status of the SEO title or description.
	 *
	 * @since NEXT_VERSION
	 * @param int    $post_id Post ID.
	 * @param string $field   'meta_title' or 'og_description'.
	 * @param string $value   What the page shows, empty when nothing.
	 * @return array{status: string, value: string, earlier?: string}
	 */
	private static function text_status( int $post_id, string $field, string $value ): array {
		$status = [
			'status' => $value ? 'filled' : 'empty',
			'value'  => $value,
		];

		$earlier = $value ? '' : SeoPlugins::first_meta( $post_id, SeoPlugins::earlier_keys( $field ) );
		// Another plugin's placeholders (%title%, %%sitename%%) would be printed as they stand.
		if ( '' !== $earlier && ! preg_match( '/%%?[a-z][a-z0-9_()-]*%%?/i', $earlier ) ) {
			$status['earlier'] = $earlier;
		}

		return $status;
	}
}
