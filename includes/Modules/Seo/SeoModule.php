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

use Plume\Admin\AdminMenu;
use Plume\Modules\Concerns\BuildsRestErrorResponse;
use Plume\Providers\ProviderFactory;
use Plume\Providers\CompletionRequest;
use Plume\Providers\ProviderException;
use Plume\Settings\ProviderSettings;
use Plume\Telemetry\Surface;
use Plume\Tiers\CreditStatus;
use Plume\Tiers\TierManager;

/**
 * Registers the SEO module admin assets, REST routes, and the plume_seo_status REST field.
 *
 * The plume_seo_status field is registered with context ['edit'] so it only
 * appears when the REST request uses context=edit (e.g. PostListTable).
 */
class SeoModule {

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
		\add_action( 'rest_api_init', [ self::class, 'register_seo_status_field' ] );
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

		$asset_file = PLUME_DIR . 'assets/seo/index.asset.php';
		$asset      = file_exists( $asset_file )
			? require $asset_file
			: [
				'dependencies' => [],
				'version'      => PLUME_VERSION,
			];

		\wp_enqueue_script(
			'plume-seo',
			PLUME_URL . 'assets/seo/index.js',
			array_merge( $asset['dependencies'], [ 'wp-element', 'wp-api-fetch', 'wp-i18n' ] ),
			$asset['version'],
			true
		);

		\wp_set_script_translations( 'plume-seo', 'plume', PLUME_DIR . 'languages' );

		\wp_localize_script(
			'plume-seo',
			'plumeData',
			[
				'nonce'        => \wp_create_nonce( 'wp_rest' ),
				'restUrl'      => \esc_url_raw( \rest_url( 'plume/v1' ) ),
				'isPaid'       => TierManager::is_paid(),
				'adminUrl'     => \esc_url_raw( \admin_url() ),
				'websiteUrl'   => PLUME_WEBSITE_URL,
				'settingsUrl'  => AdminMenu::settings_url(),
				'creditStatus' => CreditStatus::for_user(),
				'flowUrls'     => AdminMenu::flow_urls(),
			]
		);

		\wp_enqueue_style(
			'plume-seo',
			PLUME_URL . 'assets/seo/index.css',
			[],
			$asset['version']
		);
	}

	/**
	 * Register the /plume/v1/seo/generate and /plume/v1/seo/apply REST routes.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public static function register_routes(): void {
		\register_rest_route(
			'plume/v1',
			'/seo/generate',
			[
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => [ self::class, 'handle_generate' ],
				'permission_callback' => [ self::class, 'check_post_permission' ],
				'args'                => [
					'post_id' => [
						'required'          => true,
						'type'              => 'integer',
						'sanitize_callback' => 'absint',
					],
					'surface' => Surface::rest_arg(),
				],
			]
		);

		\register_rest_route(
			'plume/v1',
			'/seo/apply',
			[
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => [ self::class, 'handle_apply' ],
				'permission_callback' => [ self::class, 'check_post_permission' ],
				'args'                => [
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
	 * alt_text, and tokens_used. Returns WP_Error on provider or parsing failure.
	 *
	 * **Authorization:** This method performs a post-level capability check.
	 * It verifies that $user_id holds 'edit_post' for $post_id and returns a
	 * 'forbidden' WP_Error if not. The REST path enforces the same post-level
	 * capability up front via check_post_permission(); any future caller should
	 * supply its own guard at minimum.
	 *
	 * **Side effects:** On success this method fires a live AI provider request.
	 * Credit usage is logged by the proxy layer for the pro_managed tier; BYOK
	 * (pro_byok) tiers are unlimited and credit usage is not tracked locally.
	 * Callers MUST NOT call UsageTracker::log_usage() after this method; doing
	 * so double-counts credits. Callers are responsible for checking usage limits
	 * before invoking this method; the credit spend is not reversible if the
	 * result is discarded.
	 *
	 * @since 1.0.0
	 * @since 2.2.0 Returns the 'rate_limit_exceeded' error code (instead of
	 *                      'provider_error') when the managed service's monthly credits
	 *                      are exhausted.
	 * @since 2.3.0 Accepts $surface.
	 * @param int    $post_id Post ID to generate metadata for.
	 * @param int    $user_id WordPress user ID on whose behalf generation is performed; must hold edit_post for $post_id.
	 * @param string $surface Plugin screen the request came from (Surface::VALUES), for usage
	 *                        statistics only; anything else is reported as ''.
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function generate_for_post( int $post_id, int $user_id, string $surface = '' ): array|\WP_Error {
		$post = \get_post( $post_id );

		if ( ! $post ) {
			return new \WP_Error( 'not_found', __( 'Post not found.', 'plume' ) );
		}

		if ( ! \user_can( $user_id, 'edit_post', $post_id ) ) {
			return new \WP_Error( 'forbidden', __( 'Forbidden.', 'plume' ) );
		}

		$title   = $post->post_title;
		$excerpt = $post->post_excerpt;
		$content = \wp_strip_all_tags( $post->post_content );
		$content = mb_substr( $content, 0, 2000 );

		$alt_text_current = '';
		$thumb_id         = \get_post_thumbnail_id( $post_id );
		if ( $thumb_id ) {
			$alt_text_current = \get_post_meta( $thumb_id, '_wp_attachment_image_alt', true );
		}

		$prompt = "You are an SEO specialist. Analyse this blog post and return a JSON object with exactly these four keys:\n"
			. "- \"meta_title\": SEO title, maximum 60 characters, compelling and keyword-rich\n"
			. "- \"og_description\": Open Graph description, maximum 160 characters, engaging summary\n"
			. "- \"excerpt\": 1-3 sentence post summary for internal WordPress excerpt field\n"
			. "- \"alt_text\": descriptive alt text for the featured image based on the post topic\n\n"
			. "Post title: {$title}\n"
			. "Current excerpt: {$excerpt}\n"
			. "Post content (first 2000 chars): {$content}\n\n"
			. 'Return only valid JSON. No markdown fences, no commentary.';

		$req = new CompletionRequest(
			messages:   [
				[
					'role'    => 'user',
					'content' => $prompt,
				],
			],
			system:     'You are an expert SEO specialist for WordPress blogs.',
			max_tokens: 512,
			metadata:   [
				'feature' => 'seo',
				'post_id' => $post_id,
				'surface' => Surface::normalise( $surface ),
			],
		);

		try {
			$factory  = new ProviderFactory( new ProviderSettings() );
			$provider = $factory->make_default();
			$response = $provider->complete( $req );
		} catch ( ProviderException $e ) {
			// Surface the provider message when it is user-actionable (e.g. proxy auth, not registered).
			$raw_msg = $e->getMessage();
			$msg     = '' !== $raw_msg ? $raw_msg : __( 'Provider error. Please try again later.', 'plume' );
			// Credit exhaustion keeps its own code: the SEO screen shows the
			// out-of-credits notice for it instead of a plain error line.
			$code = 'rate_limit_exceeded' === $e->get_error_code() ? 'rate_limit_exceeded' : 'provider_error';
			return new \WP_Error( $code, $msg );
		} catch ( \Throwable $e ) {
			return new \WP_Error( 'unexpected_error', __( 'An unexpected error occurred. Please try again later.', 'plume' ) );
		}

		$raw  = trim( $response->content );
		$raw  = preg_replace( '/^```(?:json)?\s*/i', '', $raw );
		$raw  = preg_replace( '/\s*```$/i', '', $raw );
		$data = json_decode( $raw, true );

		if ( ! is_array( $data ) ) {
			return new \WP_Error( 'invalid_json', __( 'AI returned invalid JSON.', 'plume' ) );
		}

		return [
			'meta_title'     => \sanitize_text_field( $data['meta_title'] ?? '' ),
			'og_description' => \sanitize_text_field( $data['og_description'] ?? '' ),
			'excerpt'        => \sanitize_textarea_field( $data['excerpt'] ?? '' ),
			'alt_text'       => \sanitize_text_field( $data['alt_text'] ?? '' ),
			'tokens_used'    => $response->total_tokens,
		];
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

		$result = self::generate_for_post( $post_id, $user_id, is_string( $surface ) ? $surface : '' );
		if ( \is_wp_error( $result ) ) {
			$code_map = [
				'not_found'           => 404,
				'forbidden'           => 403,
				'provider_error'      => 502,
				'rate_limit_exceeded' => 429,
				// 'invalid_json' and 'unexpected_error' intentionally fall through to 500.
			];
			$code = (string) $result->get_error_code();
			return self::error_response( $result->get_error_message(), $code, $code_map[ $code ] ?? 500 );
		}

		// Usage logged by the provider layer — do not call log_usage() here (see generate_for_post() docblock).
		return new \WP_REST_Response( array_merge( [ 'post_id' => $post_id ], $result ), 200 );
	}

	/**
	 * Apply SEO metadata fields to a post and its featured image.
	 *
	 * Expects $fields with optional keys: 'excerpt', 'meta_title', 'og_description', 'alt_text'.
	 * Returns an array with 'post_id', 'updated' (list of applied field names) and
	 * 'skipped' (field name => reason code, always a JSON object, '{}' when empty).
	 *
	 * Alt text reason codes: 'no_featured_image', 'image_missing' (the thumbnail is not
	 * an attachment), 'cannot_edit_image' and 'save_failed' (the value read back after
	 * saving differs, for example because another plugin changed it in a hook).
	 *
	 * @since 1.0.0
	 * @since 1.14.0 Added $user_id; alt text requires edit_post on the attachment.
	 * @since NEXT_VERSION Returns a 'skipped' map of field => reason code; alt text is read back after saving.
	 * @param int                  $post_id Post ID to apply metadata to.
	 * @param array<string,string> $fields  Associative array of SEO field values. Callers are responsible
	 *                                      for sanitising values before passing them in — this method writes
	 *                                      values directly to post meta and wp_update_post() without additional
	 *                                      sanitisation. The REST path sanitises via register_rest_route() args;
	 *                                      any future direct caller must apply sanitize_text_field() /
	 *                                      sanitize_textarea_field() itself.
	 * @param int                  $user_id Optional. User performing the change; defaults to the current user.
	 *                                      Alt text is only written when this user may edit the attachment.
	 * @return array{post_id: int, updated: string[], skipped: object}
	 */
	public static function apply_for_post( int $post_id, array $fields, int $user_id = 0 ): array {
		$updated = [];
		$skipped = [];

		$excerpt = $fields['excerpt'] ?? null;
		if ( null !== $excerpt && '' !== $excerpt ) {
			\wp_update_post(
				[
					'ID'           => $post_id,
					'post_excerpt' => $excerpt,
				]
			);
			$updated[] = 'excerpt';
		}

		$meta_title = $fields['meta_title'] ?? null;
		if ( null !== $meta_title && '' !== $meta_title ) {
			\update_post_meta( $post_id, '_yoast_wpseo_title', $meta_title );
			\update_post_meta( $post_id, 'rank_math_title', $meta_title );
			$updated[] = 'meta_title';
		}

		$og_description = $fields['og_description'] ?? null;
		if ( null !== $og_description && '' !== $og_description ) {
			\update_post_meta( $post_id, '_yoast_wpseo_metadesc', $og_description );
			\update_post_meta( $post_id, 'rank_math_description', $og_description );
			$updated[] = 'og_description';
		}

		$alt_text = $fields['alt_text'] ?? null;
		if ( null !== $alt_text && '' !== $alt_text ) {
			$thumb_id = (int) \get_post_thumbnail_id( $post_id );
			$user_id  = 0 !== $user_id ? $user_id : \get_current_user_id();
			if ( ! $thumb_id ) {
				$skipped['alt_text'] = 'no_featured_image';
			} elseif ( 'attachment' !== \get_post_type( $thumb_id ) ) {
				$skipped['alt_text'] = 'image_missing';
			} elseif ( ! \user_can( $user_id, 'edit_post', $thumb_id ) ) {
				// edit_post on the parent post does not grant rights over the attachment.
				$skipped['alt_text'] = 'cannot_edit_image';
			} else {
				\update_post_meta( $thumb_id, '_wp_attachment_image_alt', $alt_text );
				// Always read back: update_post_meta() is also false for an unchanged value,
				// and a plugin hook can overwrite the value after a successful write (#1155).
				\wp_cache_delete( $thumb_id, 'post_meta' );
				$stored = (string) \get_post_meta( $thumb_id, '_wp_attachment_image_alt', true );
				if ( \wp_unslash( $alt_text ) === $stored ) {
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
	 * @since NEXT_VERSION The reply carries apply_for_post()'s 'skipped' map of field => reason code.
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
									'status' => [
										'type' => 'string',
										'enum' => [ 'filled', 'empty' ],
									],
									'value'  => [ 'type' => 'string' ],
								],
							],
							'og_description' => [
								'type'       => 'object',
								'properties' => [
									'status' => [
										'type' => 'string',
										'enum' => [ 'filled', 'empty' ],
									],
									'value'  => [ 'type' => 'string' ],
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
	 *
	 * Returning the value alongside the status allows JS consumers to pre-populate
	 * edit fields on row expand without triggering an additional REST request.
	 *
	 * @since 1.0.0
	 * @param array<string, mixed> $post_data Associative REST post data array.
	 * @return array<string, array{status: string, value: string}> Map of field names to status/value pairs.
	 */
	public static function get_seo_status( array $post_data ): array {
		$post_id = $post_data['id'];

		if ( ! \current_user_can( 'edit_post', $post_id ) ) {
			return [];
		}

		// Read meta directly: core's post_meta object cache already caches these values,
		// primes them for REST collections and invalidates them on every meta add/update/delete.
		// A separate plugin cache only served stale values under persistent object caches (#1105).
		$meta_title     = self::first_meta( $post_id, '_yoast_wpseo_title', 'rank_math_title' );
		$og_description = self::first_meta( $post_id, '_yoast_wpseo_metadesc', 'rank_math_description' );

		$thumb_id = \get_post_thumbnail_id( $post_id );
		$alt_text = (string) ( $thumb_id
			? \get_post_meta( $thumb_id, '_wp_attachment_image_alt', true )
			: '' );

		$excerpt = $post_data['excerpt']['raw'] ?? '';

		return [
			'meta_title'     => [
				'status' => $meta_title ? 'filled' : 'empty',
				'value'  => $meta_title,
			],
			'og_description' => [
				'status' => $og_description ? 'filled' : 'empty',
				'value'  => $og_description,
			],
			'excerpt'        => [
				'status' => $excerpt ? 'filled' : 'empty',
				'value'  => (string) $excerpt,
			],
			'alt_text'       => [
				'status' => $alt_text ? 'filled' : 'empty',
				'value'  => $alt_text,
			],
		];
	}

	/**
	 * Return the first non-empty meta value from the Yoast key, falling back to Rank Math.
	 *
	 * Keeps the two-provider fallback in one place so title and description stay in sync.
	 *
	 * @since 2.3.0
	 * @param int    $post_id       Post whose meta is read.
	 * @param string $yoast_key     Yoast SEO meta key, tried first.
	 * @param string $rank_math_key Rank Math meta key, used when the Yoast value is empty.
	 * @return string The resolved meta value, or an empty string when neither is set.
	 */
	private static function first_meta( int $post_id, string $yoast_key, string $rank_math_key ): string {
		$yoast = \get_post_meta( $post_id, $yoast_key, true );

		return (string) ( $yoast ? $yoast : \get_post_meta( $post_id, $rank_math_key, true ) );
	}
}
