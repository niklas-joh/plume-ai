<?php
/**
 * Generator module — REST routes and asset enqueuing for the post-generation wizard.
 *
 * @package Plume
 */

declare( strict_types=1 );
namespace Plume\Modules\Generator;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Plume\Admin\AdminMenu;
use Plume\Content\ProviderFailure;
use Plume\Modules\Concerns\BuildsRestErrorResponse;
use Plume\Providers\CompletionRequest;
use Plume\Providers\HttpTimeout;
use Plume\Providers\ProviderException;
use Plume\Providers\ProviderFactory;
use Plume\Providers\ProviderInterface;
use Plume\Providers\StreamControl;
use Plume\Providers\StreamEvent;
use Plume\Rest\SseEmitter;
use Plume\Rest\StreamingCapability;
use Plume\Settings\ProviderSettings;
use Plume\Telemetry\Surface;
use Plume\Tiers\CreditStatus;
use Plume\Tiers\TierManager;
use Plume\Tools\PostSaver;
use Plume\Tools\PostTypeCaps;
use Plume\Tools\ScheduleDate;
use Plume\Tools\ToolRegistry;

/**
 * Registers the post-generator admin assets and REST route.
 */
class GeneratorModule {

	use BuildsRestErrorResponse;

	/**
	 * Output-token ceiling for one generated post.
	 *
	 * Sized for the longest option (1200–1800 words, with Markdown and non-English
	 * text needing more tokens per word). The previous 2000 cut long drafts off
	 * mid-sentence. This is a ceiling, not a cost: billing is on tokens actually
	 * produced, and the managed service caps every plan above this value.
	 *
	 * @since 2.2.0
	 * @var int
	 */
	public const MAX_OUTPUT_TOKENS = 4096;

	/**
	 * HTTP timeout in seconds for one generation request.
	 *
	 * A full 4096-token draft takes about 55 s at ~78 tokens/s and 80–100 s on slower
	 * 40–50 tokens/s models, so the 60 s default cut long drafts off. 120 s leaves
	 * headroom. Hosts and CDNs that close connections at 60–100 s are unaffected by this
	 * value; streaming (#1044) is the full fix for those.
	 *
	 * @since 2.2.0
	 * @var int
	 */
	public const REQUEST_TIMEOUT = 120;

	/**
	 * Seconds of grace time kept for content generation before re-validating the schedule.
	 *
	 * Writing a post can take up to two minutes. This shorter lead is used when
	 * re-checking after the provider responds, so a time only just missed does not
	 * silently become an immediate publish.
	 *
	 * @since 2.4.0
	 * @var int
	 */
	private const SCHEDULE_GENERATION_GRACE_PERIOD = 60;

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
	 * Enqueue generator assets on the generator admin page only.
	 *
	 * @since 1.0.0
	 * @param string $hook Current admin page hook suffix (unused; page detection uses $_GET).
	 * @return void
	 */
	public static function enqueue_assets( string $hook ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Required by admin_enqueue_scripts hook signature.
		// Only load on the generator admin page.
		if ( ! isset( $_GET['page'] ) || 'plume-generator' !== $_GET['page'] ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}

		$asset_file = PLUME_DIR . 'assets/generator/index.asset.php';
		$asset      = file_exists( $asset_file )
			? require $asset_file
			: [
				'dependencies' => [],
				'version'      => PLUME_VERSION,
			];

		\wp_enqueue_script(
			'plume-generator',
			PLUME_URL . 'assets/generator/index.js',
			array_merge( $asset['dependencies'], [ 'wp-element', 'wp-api-fetch', 'wp-i18n' ] ),
			$asset['version'],
			true
		);

		\wp_set_script_translations( 'plume-generator', 'plume', PLUME_DIR . 'languages' );

		\wp_localize_script( 'plume-generator', 'plumeData', self::script_data() );
	}

	/**
	 * The `plumeData` the Generator script reads, for both screens that load it.
	 *
	 * GeneratorPage localises the same script handle after enqueue_assets() and wins, so
	 * both call this, and a new key is added in one place.
	 *
	 * @since NEXT_VERSION
	 * @return array<string, mixed>
	 */
	public static function script_data(): array {
		return [
			'nonce'         => \wp_create_nonce( 'wp_rest' ),
			'restUrl'       => \esc_url_raw( \rest_url( 'plume/v1' ) ),
			'currentPostId' => 0,
			'isPaid'        => TierManager::is_paid(),
			'siteTitle'     => \get_bloginfo( 'name' ),
			'websiteUrl'    => PLUME_WEBSITE_URL,
			'settingsUrl'   => AdminMenu::settings_url(),
			'creditStatus'  => CreditStatus::for_one_shot_text(),
			'flowUrls'      => AdminMenu::flow_urls(),
			// Hides the schedule choice for a user who may not publish; plan and credits play no part.
			'canSchedule'   => self::can_schedule(),
			// The content types this person may write from the form, `post` first.
			'postTypes'     => self::form_post_types(),
			'siteTimezone'  => \wp_timezone_string(),
			// Whether to ask for a streamed draft (see StreamingCapability::for_client()).
			'streaming'     => StreamingCapability::for_client(),
		];
	}

	/**
	 * Whether the current user may publish posts, and so may schedule one.
	 *
	 * Used by both screens that localise the Generator's data. It depends only on
	 * the user's capability, never on plan or credits.
	 *
	 * @since 2.4.0
	 * @since NEXT_VERSION Takes the content type, `post` by default, so a page is judged by its own capability.
	 * @param string $post_type Post type slug.
	 * @return bool
	 */
	public static function can_schedule( string $post_type = 'post' ): bool {
		$caps = PostTypeCaps::resolve( $post_type );
		return null !== $caps && \current_user_can( $caps['publish'] );
	}

	/**
	 * The content types the current person may write from the Generator form.
	 *
	 * Posts are always offered, exactly as before. The other types are the ones the site owner
	 * allows for Plume (the same setting chat reads), narrowed to the types the person may
	 * create. The server checks a request against the same rules (see resolve_post_type()), so
	 * the form and the route cannot disagree. It is not tied to the chat write-tools switch:
	 * that switch guards tools a model chooses to call, and here a person asks for one piece
	 * of content by pressing a button.
	 *
	 * @since NEXT_VERSION
	 * @return list<array{slug: string, label: string, restBase: string, canSchedule: bool}>
	 */
	public static function form_post_types(): array {
		$types = [
			[
				'slug'        => 'post',
				'label'       => __( 'Post', 'plume' ),
				'restBase'    => 'posts',
				'canSchedule' => self::can_schedule(),
			],
		];

		foreach ( self::extra_allowed_types() as $slug ) {
			$object = self::writable_type_object( $slug );
			$caps   = PostTypeCaps::resolve( $slug );
			if ( null === $object || null === $caps || ! \current_user_can( $caps['create'] ) ) {
				continue;
			}

			$types[] = [
				'slug'        => $slug,
				'label'       => (string) $object->labels->singular_name,
				'restBase'    => is_string( $object->rest_base ) && '' !== $object->rest_base ? $object->rest_base : $slug,
				'canSchedule' => \current_user_can( $caps['publish'] ),
			];
		}

		return $types;
	}

	/**
	 * The allowed post types other than `post`, as clean unique slugs.
	 *
	 * @since NEXT_VERSION
	 * @return list<string>
	 */
	private static function extra_allowed_types(): array {
		$slugs   = [];
		$allowed = ( new ToolRegistry() )->allowed_post_types();
		// A developer filter can return anything, so a bad value means no extra types.
		foreach ( is_array( $allowed ) ? $allowed : [] as $slug ) {
			if ( ! is_string( $slug ) ) {
				continue;
			}
			$slug = \sanitize_key( $slug );
			if ( '' !== $slug && 'post' !== $slug ) {
				$slugs[ $slug ] = $slug;
			}
		}

		return array_values( $slugs );
	}

	/**
	 * The post type object for a type the Generator can write, or null when it cannot.
	 *
	 * Shared by the form list and the route so they agree. A type must be registered, appear in
	 * the REST API (the editor, the delete button and the previews need that) and support the
	 * editor, because a type with no editor cannot hold a written body. Public types such as
	 * media fail the last test.
	 *
	 * @since NEXT_VERSION
	 * @param string $slug Post type slug.
	 * @return \WP_Post_Type|null
	 */
	private static function writable_type_object( string $slug ): ?object {
		$object = \get_post_type_object( $slug );
		if ( null === $object || empty( $object->show_in_rest ) || ! \post_type_supports( $slug, 'editor' ) ) {
			return null;
		}

		return $object;
	}

	/**
	 * Check a requested content type for the Generator.
	 *
	 * `post` needs nothing more than the route's own capability check. Any other type must be in
	 * the allowed list and be writable (400 otherwise), and the person must be allowed to create it (403).
	 *
	 * @since NEXT_VERSION
	 * @param string $post_type Requested post type slug, never 'post'.
	 * @return \WP_REST_Response|null The rejection to return, or null when the type is fine.
	 */
	private static function resolve_post_type( string $post_type ): ?\WP_REST_Response {
		if ( ! in_array( $post_type, self::extra_allowed_types(), true ) || null === self::writable_type_object( $post_type ) ) {
			return self::error_response( __( 'This content type cannot be written with the Generator.', 'plume' ), 'rest_invalid_param', 400 );
		}

		$caps = PostTypeCaps::resolve( $post_type );
		if ( null === $caps || ! \current_user_can( $caps['create'] ) ) {
			return self::error_response( __( 'You are not allowed to create this type of content.', 'plume' ), 'rest_cannot_create', 403 );
		}

		return null;
	}

	/**
	 * Decide the status a generated post is saved with, once the provider has answered.
	 *
	 * The schedule was checked before the provider was called, but writing can take
	 * two minutes. If the time is by now too close, the post is saved as a draft and
	 * the caller says so, because core would publish a past `future` post at once.
	 *
	 * @since 2.4.0
	 * @param string   $wanted Requested local date and time, or '' when none was asked for.
	 * @param int|null $now    Unix time to measure from; defaults to the current time.
	 * @return array{status: string, post_dates: array<string, string>, missed: bool, timestamp: int}
	 */
	public static function status_for_schedule( string $wanted, ?int $now = null ): array {
		$draft = [
			'status'     => 'draft',
			'post_dates' => [],
			'missed'     => false,
			'timestamp'  => 0,
		];

		if ( '' === $wanted ) {
			return $draft;
		}

		$again = ScheduleDate::parse( $wanted, $now, self::SCHEDULE_GENERATION_GRACE_PERIOD );
		if ( isset( $again['error'] ) ) {
			return [ 'missed' => true ] + $draft;
		}

		return [
			'status'     => 'future',
			'post_dates' => [
				'post_date'     => $again['post_date'],
				'post_date_gmt' => $again['post_date_gmt'],
			],
			'missed'     => false,
			'timestamp'  => $again['timestamp'],
		];
	}

	/**
	 * Register the /plume/v1/generate REST route.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public static function register_routes(): void {
		\register_rest_route(
			'plume/v1',
			'/generate',
			[
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => [ self::class, 'handle_generate' ],
				'permission_callback' => function () {
					return \current_user_can( 'edit_posts' );
				},
				'args'                => [
					'title'       => [
						'type'              => 'string',
						'required'          => true,
						'sanitize_callback' => 'sanitize_text_field',
					],
					'keywords'    => [
						'type'              => 'string',
						'required'          => false,
						'sanitize_callback' => 'sanitize_text_field',
						'default'           => '',
					],
					'tone'        => [
						'type'              => 'string',
						'required'          => false,
						'sanitize_callback' => 'sanitize_text_field',
						'default'           => 'professional',
					],
					'length'      => [
						'type'              => 'string',
						'required'          => false,
						'sanitize_callback' => 'sanitize_text_field',
						'default'           => 'medium',
						'enum'              => [ 'short', 'medium', 'long' ],
					],
					// The content type to write. Checked in build_request() against the allowed types and the person's capabilities.
					'post_type'   => [
						'type'              => 'string',
						'required'          => false,
						'sanitize_callback' => 'sanitize_key',
						'default'           => 'post',
					],
					'surface'     => Surface::rest_arg(),
					// Local date and time in the site's time zone, such as 2026-12-24T09:30.
					'schedule_at' => [
						'type'              => 'string',
						'required'          => false,
						'sanitize_callback' => 'sanitize_text_field',
						'default'           => '',
					],
				],
			]
		);
	}

	/**
	 * Generate a draft post from the request parameters using the default AI provider.
	 *
	 * @since 1.0.0
	 * @since 2.2.0 Error bodies carry `message` and `code` alongside `error`;
	 *                      credit exhaustion is returned as 429 'rate_limit_exceeded' and
	 *                      other provider failures as 502 'provider_error'; a request that
	 *                      times out is 502 'request_timeout'.
	 * @since 2.3.0 Accepts `surface` (the plugin screen) for usage statistics.
	 * @since 2.3.0 Response includes credit_status.
	 * @since 2.4.0 Accepts `schedule_at` to schedule the post instead of saving a draft;
	 *                     the response then carries `status` and `scheduled_for`, and `schedule_missed`
	 *                     when the time passed while the post was being written.
	 * @since NEXT_VERSION With `Accept: text/event-stream` the draft is streamed as server-sent
	 *                     events (see stream_generate()); the schedule checks above keep their JSON
	 *                     status. Without the header the response is unchanged.
	 * @since NEXT_VERSION Accepts `post_type` (default `post`) to write another allowed type, such as a
	 *                     page; the response then carries `post_type`. A type that is not allowed is 400
	 *                     'rest_invalid_param', and one the person may not create is 403 'rest_cannot_create'.
	 * @param \WP_REST_Request $request Incoming REST request.
	 * @return \WP_REST_Response 201 on success with post_id, edit_url, content, credits_used and
	 *                           credit_status (see CreditStatus::for_one_shot_text());
	 *                           429 when the managed service's credits are exhausted; 502 on
	 *                           other provider errors (code 'provider_error', or
	 *                           'request_timeout' when the provider took too long; 'empty_answer'
	 *                           when it returned no text, in which case no post is created);
	 *                           500 on unexpected errors.
	 */
	public static function handle_generate( \WP_REST_Request $request ): \WP_REST_Response {
		try {
			$job = self::build_request( $request );
			if ( $job instanceof \WP_REST_Response ) {
				return $job;
			}

			if ( StreamingCapability::requested( $request ) && $job['provider']->supports_streaming() ) {
				$streamed = self::stream_generate( $job, new GeneratorStreamRun( new SseEmitter(), \wp_generate_uuid4() ) );
				if ( null !== $streamed ) {
					return $streamed;
				}
				// Headers are already out, so no stream is possible: answer as on the JSON path.
			}

			$response = $job['provider']->complete( $job['request'] );
			// Usage logged by the provider layer: proxy for pro_managed, AbstractProvider::maybe_log() for pro_byok.
			$body = self::finalise( $response->content, $job['title'], $job['wanted'], $response->credits_charged, false, $job['post_type'] );
			if ( $body instanceof \WP_Error ) {
				[ $message, $code, $status ] = self::finalise_failure( $body );
				return self::error_response( $message, $code, $status );
			}

			return new \WP_REST_Response( $body, 201 );

		} catch ( \Throwable $e ) {
			[ $message, $code, $status ] = self::failure_for( $e );
			return self::error_response( $message, $code, $status );
		}
	}

	/**
	 * Check the request and build the provider call, without calling the provider.
	 *
	 * The content type and the schedule are checked here, before any provider call, so a request
	 * that cannot be written or scheduled never spends credits (and never opens a stream).
	 *
	 * @since NEXT_VERSION
	 * @param \WP_REST_Request $request Incoming REST request.
	 * @return array{title: string, wanted: string, post_type: string, provider: ProviderInterface, request: CompletionRequest}|\WP_REST_Response
	 *         The call to make, or the rejection to return as is.
	 * @throws ProviderException When no provider can be built.
	 */
	private static function build_request( \WP_REST_Request $request ): array|\WP_REST_Response {
		$title    = $request->get_param( 'title' );
		$keywords = $request->get_param( 'keywords' );
		$tone     = $request->get_param( 'tone' );
		$length   = $request->get_param( 'length' );
		$surface  = $request->get_param( 'surface' );

		// A missing value means a post. The route's own check (edit_posts) covers posts.
		$post_type = (string) $request->get_param( 'post_type' );
		if ( '' === $post_type ) {
			$post_type = 'post';
		}
		if ( 'post' !== $post_type ) {
			$rejection = self::resolve_post_type( $post_type );
			if ( null !== $rejection ) {
				return $rejection;
			}
		}

		$wanted = trim( (string) $request->get_param( 'schedule_at' ) );
		if ( '' !== $wanted ) {
			if ( ! self::can_schedule( $post_type ) ) {
				return self::error_response( __( 'You are not allowed to publish this content.', 'plume' ), 'rest_cannot_publish', 403 );
			}

			$schedule = ScheduleDate::parse( $wanted );
			if ( isset( $schedule['error'] ) ) {
				return self::error_response( $schedule['error'], 'rest_invalid_param', 400 );
			}
		}

		$prompt = self::build_prompt( (string) $title, (string) $keywords, (string) $tone, (string) $length, $post_type );

		$factory  = new ProviderFactory( new ProviderSettings() );
		$provider = $factory->make_default();
		$voice    = new \Plume\Voice\VoiceInjector();

		$req = new CompletionRequest(
			messages:    [
				[
					'role'    => 'user',
					'content' => $prompt,
				],
			],
			system:      $voice->build_system_prompt( 'Post generation', \get_current_user_id() ),
			model:       $provider->get_default_model(),
			temperature: 0.7,
			max_tokens:  self::MAX_OUTPUT_TOKENS,
			timeout:     self::REQUEST_TIMEOUT,
			metadata:    [
				'feature'    => 'generator',
				'post_title' => $title,
				// Already allow-listed by the REST arg's sanitize_callback.
				'surface'    => is_string( $surface ) ? $surface : '',
			]
		);

		return [
			'title'     => (string) $title,
			'wanted'    => $wanted,
			'post_type' => $post_type,
			'provider'  => $provider,
			'request'   => $req,
		];
	}

	/**
	 * The instruction that asks the provider to write a post.
	 *
	 * Public so a background skill writes its post with the same words the Generator uses.
	 *
	 * @since NEXT_VERSION
	 * @param string $title     Post title.
	 * @param string $keywords  Keywords to include, or ''.
	 * @param string $tone      Tone of voice.
	 * @param string $length    short, medium or long. Anything else is medium.
	 * @param string $post_type Content type: `page` is written as a standing page, any other
	 *                          type except `post` as a piece of site content. The wording for a
	 *                          post is unchanged.
	 * @return string
	 */
	public static function build_prompt( string $title, string $keywords, string $tone, string $length, string $post_type = 'post' ): string {
		$length_map = [
			'short'  => '300–500',
			'medium' => '600–900',
			'long'   => '1200–1800',
		];
		$word_count = $length_map[ $length ] ?? '600–900';

		if ( 'post' !== $post_type ) {
			$is_page = 'page' === $post_type;
			$range   = str_replace( '–', ' to ', $word_count );

			return 'Write a complete ' . ( $is_page ? 'web page' : 'piece of website content' ) . " for a website, with the following specifications:\n\n"
				. "Title: {$title}\n"
				. ( '' !== $keywords ? "Keywords to include: {$keywords}\n" : '' )
				. "Tone: {$tone}\n"
				. "Length: approximately {$range} words\n\n"
				. 'Write it in Markdown. Use ## for main section headings and ### for sub-headings. '
				. ( $is_page ? 'This is a standing page of the website, not a dated blog entry. ' : '' )
				. 'Return only the body, with no title, no preamble and no code fence around it.';
		}

		return "Write a complete blog post with the following specifications:\n\n"
			. "Title: {$title}\n"
			. ( '' !== $keywords ? "Keywords to include: {$keywords}\n" : '' )
			. "Tone: {$tone}\n"
			. "Length: approximately {$word_count} words\n\n"
			. 'Write the post in Markdown. Use ## for main section headings and ### for sub-headings. '
			. 'Return only the post body — no title, no preamble, no code fence around the post.';
	}

	/**
	 * Run the provider call as a stream and answer with the draft as server-sent events.
	 *
	 * Text reaches the browser as the provider writes it. When the run ends, the post is
	 * saved and `done` carries the same body as the JSON path plus `run_status`. Stop saves
	 * what was written as a draft (never scheduled); if nothing was written yet, no post
	 * is made. Credits are whatever the provider reports for the call: for the managed
	 * service the Worker has already billed a stopped call by tokens, capped at the flat fee.
	 *
	 * Public so a test can hand it a run that does not exit; the route calls it from handle_generate().
	 *
	 * @since NEXT_VERSION
	 * @phpstan-param array{title: string, wanted: string, post_type?: string, provider: ProviderInterface, request: CompletionRequest} $job
	 * @param array<string, mixed> $job Result of build_request().
	 * @param GeneratorStreamRun   $run The run presenting the events.
	 * @return \WP_REST_Response|null The response (never reached in production, where the stream
	 *                                ends the request), or null when the response cannot become a stream.
	 */
	public static function stream_generate( array $job, GeneratorStreamRun $run ): ?\WP_REST_Response {
		if ( ! $run->open( \get_current_user_id() ) ) {
			return null;
		}
		// A buffered site only asks for a stream as its weekly probe.
		StreamingCapability::note_probe();

		try {
			$response = $job['provider']->stream(
				$job['request'],
				static function ( StreamEvent $event ) use ( $run ): void {
					if ( StreamEvent::TEXT_DELTA === $event->kind ) {
						$run->text_delta( $event->text );
					}
				},
				new StreamControl(
					static fn(): bool => $run->should_stop(),
					static function () use ( $run ): void {
						$run->tick();
					}
				)
			);

			// The response, not the streamed events, is authoritative. It is partial only
			// when Stop cut the call off, so a Stop that arrived too late is a complete run.
			$partial = $response->partial;
			$body    = self::finalise( $response->content, $job['title'], $job['wanted'], $response->credits_charged, $partial, $job['post_type'] ?? 'post' );
			if ( $body instanceof \WP_Error ) {
				[ $message, $code, $status ] = self::finalise_failure( $body );
				$run->error( $code, $message, $status );
				return self::error_response( $message, $code, $status );
			}
		} catch ( \Throwable $e ) {
			[ $message, $code, $status ] = self::failure_for( $e );
			$run->error( $code, $message, $status );
			return self::error_response( $message, $code, $status );
		}

		$run->done( $body, $partial ? GeneratorStreamRun::STOPPED : GeneratorStreamRun::COMPLETE );
		return new \WP_REST_Response( $body, 201 );
	}

	/**
	 * Turn the written Markdown into a post and build the response body.
	 *
	 * A stopped (partial) draft is always saved as a draft, never scheduled, because a
	 * half-written post must not go live on its own. A partial run that wrote nothing makes
	 * no post: `post_id` and `edit_url` are null.
	 *
	 * @since NEXT_VERSION
	 * @param string $markdown  Markdown the provider wrote.
	 * @param string $title     Post title from the brief.
	 * @param string $wanted    Requested local schedule time, or '' when none was asked for.
	 * @param int    $credits   Credits the call was charged.
	 * @param bool   $partial   Whether the run was stopped before the provider finished.
	 * @param string $post_type Post type to save, already checked in build_request(). Defaults to `post`.
	 * @return array<string, mixed>|\WP_Error The response body, or the failure: `empty_answer` when
	 *                                        the provider wrote no text, else the failure to insert the post.
	 */
	private static function finalise( string $markdown, string $title, string $wanted, int $credits, bool $partial, string $post_type = 'post' ): array|\WP_Error {
		// Sanitised once, so the preview the browser shows is exactly what is stored.
		$saver   = new PostSaver();
		$content = $saver->content( $markdown );

		if ( $partial ) {
			$wanted = '';
		}

		// Writing can take two minutes, so check the time again: a post whose
		// time has passed would be published at once, which nobody asked for.
		$outcome      = self::status_for_schedule( $wanted );
		$status       = $outcome['status'];
		$missed       = $outcome['missed'];
		$scheduled_at = $outcome['timestamp'];

		if ( $partial && '' === trim( $content ) ) {
			return [
				'post_id'       => null,
				'edit_url'      => null,
				'content'       => '',
				'credits_used'  => $credits,
				'credit_status' => CreditStatus::for_one_shot_text(),
				'status'        => 'draft',
				'post_type'     => $post_type,
			];
		}

		// A finished run with no text is a failed call, not an empty post. This also covers an
		// own key and a Worker that still charges for it, so the check cannot live only there.
		if ( '' === trim( $content ) ) {
			if ( $credits > 0 ) {
				$message = sprintf(
					// translators: %d is the number of credits the empty call used.
					_n(
						'The AI model returned no text, so no post was created. %d credit was used for this attempt. Please try again.',
						'The AI model returned no text, so no post was created. %d credits were used for this attempt. Please try again.',
						$credits,
						'plume'
					),
					$credits
				);
			} else {
				$message = self::no_text_message();
			}
			return new \WP_Error( 'empty_answer', $message );
		}

		// Create the post, as a draft unless it is scheduled. The type was allowed in build_request().
		$post_id = $saver->insert( \sanitize_text_field( $title ), $content, $status, $post_type, \get_current_user_id(), $outcome['post_dates'] );

		if ( \is_wp_error( $post_id ) ) {
			return $post_id;
		}

		$body = [
			'post_id'       => $post_id,
			'edit_url'      => \get_edit_post_link( $post_id, 'raw' ),
			'content'       => $content,
			'credits_used'  => $credits,
			// The provider layer has already logged this request's credits.
			'credit_status' => CreditStatus::for_one_shot_text(),
			'status'        => $status,
			'post_type'     => $post_type,
		];
		if ( 'future' === $status ) {
			$body['scheduled_for'] = \wp_date(
				\get_option( 'date_format' ) . ' ' . \get_option( 'time_format' ),
				$scheduled_at
			);
		}
		if ( $missed ) {
			// The chosen time passed while the post was written; it is saved as a draft.
			$body['schedule_missed'] = true;
		}

		return $body;
	}

	/**
	 * User-facing message when the provider returned no text and charged no credits.
	 *
	 * Extracted so the identical string in finalise() and failure_for() cannot drift.
	 *
	 * @since NEXT_VERSION
	 * @return string Translated message.
	 */
	private static function no_text_message(): string {
		return __( 'The AI model returned no text, so no post was created. Please try again.', 'plume' );
	}

	/**
	 * Describe a failure of finalise() for the user, the same way on the JSON path and in a stream.
	 *
	 * @since NEXT_VERSION
	 * @param \WP_Error $error What finalise() returned.
	 * @return array{0: string, 1: string, 2: int} Message, error code and HTTP status.
	 */
	private static function finalise_failure( \WP_Error $error ): array {
		// 502, as for any other failure of the model's answer; a failed insert stays a 500.
		if ( 'empty_answer' === $error->get_error_code() ) {
			return [ $error->get_error_message(), 'empty_answer', 502 ];
		}

		return [ $error->get_error_message(), 'post_insert_failed', 500 ];
	}

	/**
	 * Describe a failure for the user, the same way on the JSON path and in a stream.
	 *
	 * @since NEXT_VERSION
	 * @param \Throwable $e What went wrong.
	 * @return array{0: string, 1: string, 2: int} Message, error code and HTTP status.
	 */
	private static function failure_for( \Throwable $e ): array {
		// Generator-specific: the managed service answered with no text and charged nothing.
		// Its message is already worded for that, so it is passed on with its own code.
		if ( $e instanceof ProviderException && 'empty_answer' === $e->get_error_code() ) {
			$message = '' !== $e->getMessage() ? $e->getMessage() : self::no_text_message();
			return [ $message, 'empty_answer', 502 ];
		}

		if ( ! ( $e instanceof ProviderException ) && defined( 'WP_DEBUG_LOG' ) && WP_DEBUG_LOG ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			\error_log( '[Plume][Generator] ' . get_class( $e ) . ': ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine() );
		}

		return ProviderFailure::describe( $e );
	}
}
