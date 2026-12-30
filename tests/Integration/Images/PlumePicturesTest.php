<?php
/**
 * Integration tests for pictures made with Plume credits.
 *
 * Real WordPress, options, uploads and REST routes. The Plume service is answered by the test,
 * so what the plugin asks of it, and how often, is counted rather than assumed.
 *
 * @package Plume\Tests\Integration\Images
 */

declare( strict_types=1 );

namespace Plume\Tests\Integration\Images;

use Plume\Admin\ChatPage;
use Plume\Core\Connection;
use Plume\DB\Schema;
use Plume\Modules\Images\ImageDrafts;
use Plume\Modules\Images\ImageLook;
use Plume\Modules\Images\ImagesModule;
use Plume\Providers\ProviderFactory;
use Plume\Proxy\SiteRegistration;
use Plume\Settings\ProviderSettings;
use Plume\Tests\Helpers\TestImages;
use Plume\Tests\Helpers\WorkerAnswers;
use Plume\Tests\Integration\IntegrationTestCase;
use Plume\Tests\Integration\Providers\Fixtures\WordsProvider;
use Plume\Tiers\UsageBreakdown;
use Plume\Tiers\UsageTracker;
use Plume\Tiers\WorkerConfig;
use WordPress\AiClient\AiClient;

/**
 * Who is offered them, what is asked of the service, and what the person reads.
 *
 * @since NEXT_VERSION
 */
class PlumePicturesTest extends IntegrationTestCase {

	/** Options these tests write: a REST request commits the test's transaction. */
	private const OPTIONS = [
		Connection::OPTION,
		Connection::OWN_WRITER_OPTION,
		Connection::UNUSED_KEY_OPTION,
		SiteRegistration::OPTION_TOKEN,
		ImageLook::OPTION,
		'plume_default_provider',
		'plume_image_provider',
		'plume_site_tier',
		'plume_worker_config',
	];

	/** @var bool Whether the service says that it draws pictures. */
	private bool $on = true;

	/** @var array<int, array<string, mixed>> Bodies sent to /v1/images. */
	private array $asked = [];

	/** @var array{0: int, 1: string}|\WP_Error|null The service's answer to a picture, null for a drawn one. */
	private $answer = null;

	public function setUp(): void {
		parent::setUp();
		Schema::create_tables();
		$this->forget();
		$this->on     = true;
		$this->asked  = [];
		$this->answer = null;
		update_option( SiteRegistration::OPTION_TOKEN, 'test-site-token' );
		update_option( Connection::OPTION, 'managed' );
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		add_filter( 'pre_http_request', [ $this, 'service' ], 10, 3 );
	}

	public function tearDown(): void {
		remove_filter( 'pre_http_request', [ $this, 'service' ], 10 );
		foreach ( [ 'CLAUDE_API_KEY', 'OPENAI_API_KEY', 'GEMINI_API_KEY' ] as $name ) {
			putenv( $name );
		}
		$this->forget();
		self::commit_transaction();
		parent::tearDown();
	}

	private function forget(): void {
		foreach ( self::OPTIONS as $option ) {
			delete_option( $option );
		}
		delete_transient( UsageBreakdown::TRANSIENT );
		WorkerConfig::reset_memo();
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
		if ( str_ends_with( $url, '/v1/config' ) ) {
			return self::reply( 200, (string) wp_json_encode( [ 'pictures' => $this->on ] + WorkerAnswers::contract() ) );
		}
		if ( ! str_ends_with( $url, '/v1/images' ) ) {
			return new \WP_Error( 'blocked', 'No other request in this test.' );
		}
		$this->asked[] = json_decode( $args['body'], true );
		if ( null === $this->answer ) {
			return self::picture( TestImages::jpeg_b64() );
		}
		return is_array( $this->answer ) ? self::reply( ...$this->answer ) : $this->answer;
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

	/**
	 * @param mixed $image What the service puts where the picture belongs.
	 * @return array<string, mixed>
	 */
	private static function picture( $image ): array {
		return self::reply(
			200,
			(string) wp_json_encode(
				[
					'image'           => $image,
					'credits_charged' => 2,
					'credits_used'    => 42,
					'credits_month'   => gmdate( 'Y-m' ),
				]
			)
		);
	}

	private function choice(): string {
		return ( new ProviderFactory( new ProviderSettings() ) )->image_choice();
	}

	/** @return array<string, mixed> */
	private static function screen(): array {
		return ( new \ReflectionMethod( ImagesModule::class, 'image_provider_status' ) )->invoke( null );
	}

	/** @param array<string, mixed> $params Parameters to change. */
	private function generate( array $params = [] ): \WP_REST_Response {
		return $this->rest_do(
			'POST',
			'/plume/v1/images/generate',
			$params + [
				'prompt'       => 'A red bicycle',
				'aspect_ratio' => '16:9',
				'credits'      => 2,
			]
		);
	}

	private function assert_refused( \WP_REST_Response $response, int $status, string $code, string $message ): void {
		$this->assertSame( [ $status, $code, $message ], [ $response->get_status(), $response->get_data()['code'], $response->get_data()['message'] ] );
	}

	// ── Who is offered them ────────────────────────────────────────────────────

	public function test_a_site_on_plume_credits_makes_a_picture_without_choosing_an_ai(): void {
		$screen = self::screen();
		$this->assertSame( [ 'Plume credits (FLUX)', true, true, 2, '' ], [ $screen['label'], $screen['ready'], $screen['recommended'], $screen['credits'], $screen['off'] ] );

		$response = $this->generate();

		$this->assertSame( 201, $response->get_status() );
		$this->assertSame( [ [ 'prompt' => 'A red bicycle', 'aspect_ratio' => '16:9' ] ], $this->asked );
		$draft = ImageDrafts::get( $response->get_data()['images'][0]['draft_id'], get_current_user_id() );
		$this->assertSame( 'jpg', $draft['ext'] );
		$this->assertSame( 42, UsageTracker::get_usage()['used'] );
		$this->assertFalse( get_option( 'plume_image_provider' ), 'The choice is worked out, never stored.' );
	}

	public function test_nothing_changes_while_the_service_says_no(): void {
		$this->on = false;

		$this->assertSame( '', $this->choice() );
		$this->assertSame( [ 0, false ], [ self::screen()['credits'], self::screen()['plumeOffered'] ] );
		$this->assertFalse( ChatPage::connection_data()['drawsPictures'] );
		$this->assert_refused( $this->generate(), 422, 'image_ai_not_chosen', 'No AI is chosen for pictures yet. Choose one in Plume AI → Settings.' );
		$this->assertSame( [], $this->asked );
	}

	/** @return array<string, array{0: array<string, string>, 1: string, 2: string}> */
	public static function other_sites(): array {
		return [
			'Claude in WordPress'     => [ [ Connection::OPTION => 'connected' ], '', '' ],
			'no connection chosen'    => [ [ Connection::OPTION => '', SiteRegistration::OPTION_TOKEN => '' ], '', '' ],
			'its own writing key'     => [ [], 'CLAUDE_API_KEY', '' ],
			'the old own key plan'    => [ [ 'plume_site_tier' => 'pro_byok' ], '', '' ],
			'its own OpenAI key'      => [ [], 'OPENAI_API_KEY', '' ],
			'its own Gemini key'      => [ [], 'GEMINI_API_KEY', 'gemini' ],
			'an AI it chose'          => [ [ 'plume_image_provider' => 'openai' ], '', 'openai' ],
			'a connected AI it chose' => [ [ 'plume_image_provider' => 'wp:google' ], '', 'wp:google' ],
			'the former automatic AI' => [ [ 'plume_image_provider' => 'auto' ], '', '' ],
		];
	}

	/**
	 * @dataProvider other_sites
	 * @param array<string, string> $options Options of the site.
	 * @param string                $key     Environment variable of its own key, '' for none.
	 * @param string                $choice  The image AI it has.
	 */
	public function test_other_sites_keep_the_image_ai_they_have( array $options, string $key, string $choice ): void {
		foreach ( $options as $name => $value ) {
			update_option( $name, $value );
		}
		if ( '' !== $key ) {
			putenv( "{$key}=not-a-real-key" );
		}

		$this->assertSame( $choice, $this->choice() );
		$this->assertSame( 0, self::screen()['credits'] );
	}

	public function test_a_site_with_another_ai_in_wordpress_is_asked_to_choose(): void {
		if ( ! class_exists( \WP_Connector_Registry::class ) ) {
			$this->markTestSkipped( 'WordPress has no connectors.' );
		}
		require_once dirname( __DIR__ ) . '/Providers/fixtures/fake-image-providers.php';
		if ( ! AiClient::defaultRegistry()->hasProvider( WordsProvider::class ) ) {
			AiClient::defaultRegistry()->registerProvider( WordsProvider::class );
		}
		$connectors = \WP_Connector_Registry::get_instance();
		$connectors->register(
			'plume-test-words',
			[
				'name'           => 'Words',
				'type'           => 'ai_provider',
				'authentication' => [ 'method' => 'none' ],
			]
		);

		try {
			$this->assertSame( '', $this->choice() );
			$this->assertSame( [ 0, true ], [ self::screen()['credits'], self::screen()['plumeOffered'] ] );
			update_option( 'plume_image_provider', 'plume' );
			$this->assertSame( [ 2, false ], [ self::screen()['credits'], self::screen()['plumeOffered'] ], 'They can still be chosen.' );
		} finally {
			$connectors->unregister( 'plume-test-words' );
		}
	}

	/** @return array<string, array{0: array<string, string>, 1: string, 2: string}> */
	public static function sites_without_them(): array {
		return array_slice( self::other_sites(), 0, 4 );
	}

	/**
	 * @dataProvider sites_without_them
	 * @param array<string, string> $options Options of the site.
	 * @param string                $key     Environment variable of its own key, '' for none.
	 */
	public function test_a_site_that_writes_another_way_cannot_choose_or_use_them( array $options, string $key ): void {
		foreach ( $options as $name => $value ) {
			update_option( $name, $value );
		}
		if ( '' !== $key ) {
			putenv( "{$key}=not-a-real-key" );
		}

		$this->assertSame( 400, $this->rest_do( 'POST', '/plume/v1/settings', [ 'image_provider' => 'plume' ] )->get_status() );
		update_option( 'plume_image_provider', 'plume' );
		$this->assertGreaterThanOrEqual( 400, $this->generate()->get_status() );
		$this->assertSame( [], $this->asked );
	}

	public function test_they_can_be_chosen_where_offered(): void {
		$this->assertSame( 200, $this->rest_do( 'POST', '/plume/v1/settings', [ 'image_provider' => 'plume' ] )->get_status() );
		$this->assertSame( 'plume', get_option( 'plume_image_provider' ) );
		$this->assertTrue( ChatPage::connection_data()['drawsPictures'] );
	}

	public function test_a_saved_choice_says_what_to_do_once_the_service_stops(): void {
		update_option( 'plume_image_provider', 'plume' );
		$this->on = false;

		$off = 'Pictures can\'t be made with Plume credits right now. Try again later, or choose another AI.';
		$this->assertSame( [ false, $off, 0 ], [ self::screen()['ready'], self::screen()['off'], self::screen()['credits'] ] );
		$this->assert_refused( $this->generate(), 422, 'pictures_off', $off );

		update_option( Connection::OPTION, 'connected' );
		$this->assertSame( 'Choose another AI for pictures.', self::screen()['off'] );
	}

	public function test_they_only_make_pictures(): void {
		update_option( 'plume_image_provider', 'plume' );
		$factory = new ProviderFactory( new ProviderSettings() );

		$this->assertSame( 'gemini', $factory->resolve_vision_slug(), 'Alt text is still read by an AI that can see.' );
		$this->expectException( \InvalidArgumentException::class );
		$factory->make( 'plume' );
	}

	public function test_duotone_is_offered_only_to_an_ai_that_can_draw_it(): void {
		$slugs = static fn( bool $plume ): array => array_column( ImageLook::for_screen( true, $plume )['presets'], 'slug' );

		$this->assertSame( [ 'duotone' ], array_values( array_diff( $slugs( false ), $slugs( true ) ) ) );
		ImageLook::save( 'duotone', false );
		$this->assertSame( $slugs( false ), $slugs( true ), 'A saved Look stays in the list.' );
	}

	// ── What it costs ──────────────────────────────────────────────────────────

	/** @return array<string, array{0: array<string, int>}> */
	public static function unpriced_requests(): array {
		return [
			'a page from before' => [ [ 'credits' => 0 ] ],
			'another price'      => [ [ 'credits' => 1 ] ],
			'two for one price'  => [ [ 'count' => 2 ] ],
		];
	}

	/**
	 * @dataProvider unpriced_requests
	 * @param array<string, int> $params Request parameters.
	 */
	public function test_nothing_is_asked_for_at_a_price_that_was_not_shown( array $params ): void {
		$this->assert_refused( $this->generate( $params ), 409, 'picture_price_changed', 'The price has changed. Reload this page.' );
		$this->assertSame( [], $this->asked );
	}

	public function test_another_ai_is_not_asked_by_a_page_that_showed_a_price_in_credits(): void {
		putenv( 'GEMINI_API_KEY=not-a-real-key' );

		$this->assertSame( 'picture_price_changed', $this->generate()->get_data()['code'] );
	}

	public function test_nothing_is_asked_for_when_the_picture_could_not_be_kept(): void {
		add_filter( 'upload_dir', static fn( array $dir ): array => [ 'error' => 'read only' ] + $dir );

		$this->assertSame( 'image_not_stored', $this->generate()->get_data()['code'] );
		$this->assertSame( [], $this->asked );
	}

	public function test_a_picture_lost_on_the_way_to_the_disk_says_its_credits_were_used(): void {
		add_filter( 'upload_dir', fn( array $dir ): array => [ 'error' => [] === $this->asked ? false : 'full' ] + $dir );

		$this->assert_refused( $this->generate(), 500, 'image_not_stored', 'The picture could not be saved, but its credits were used.' );
	}

	// ── What goes wrong at the service ─────────────────────────────────────────

	/** @return array<string, array{0: mixed, 1: int, 2: string, 3: string}> */
	public static function failures(): array {
		$body   = static fn( string $code ): string => (string) json_encode( [ 'code' => $code, 'error' => 'WORDS OF THE SERVICE' ] );
		$no     = 'Pictures can\'t be made right now. Nothing was charged.';
		$lost   = 'The picture did not arrive. Check your credits before you try again.';
		$svg    = base64_encode( '<svg xmlns="http://www.w3.org/2000/svg"/>' );
		$answer = static fn( $image ): array => [ 200, (string) json_encode( [ 'image' => $image ] ) ];

		return [
			'daily limit'       => [ [ 403, $body( 'picture_daily_limit' ) ], 403, 'picture_daily_limit', 'No more pictures today. Try again tomorrow.' ],
			'refused words'     => [ [ 422, $body( 'picture_refused' ) ], 422, 'picture_refused', 'Plume can\'t make this picture. Try describing it differently.' ],
			'switched off'      => [ [ 403, $body( 'pictures_off' ) ], 503, 'pictures_off', $no ],
			'busy'              => [ [ 403, $body( 'requests_busy' ) ], 503, 'requests_busy', $no ],
			'an older service'  => [ [ 404, 'Not found' ], 503, 'pictures_off', $no ],
			'the AI is down'    => [ [ 503, $body( 'provider_unavailable' ) ], 503, 'provider_unavailable', $no ],
			'another 503'       => [ [ 503, 'Service Unavailable' ], 502, 'picture_lost', $lost ],
			'another 403'       => [ [ 403, $body( 'direct_key_only' ) ], 502, 'picture_lost', $lost ],
			'a server error'    => [ [ 500, $body( 'internal' ) ], 502, 'picture_lost', $lost ],
			'a timeout'         => [ new \WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' ), 502, 'picture_lost', $lost ],
			'out of credits'    => [ [ 429, $body( 'rate_limit_exceeded' ) ], 429, 'rate_limit_exceeded', 'Monthly usage limit reached.' ],
			'a limit not ours'  => [ [ 429, 'Too many requests' ], 502, 'picture_lost', $lost ],
			'an unknown token'  => [ [ 401, $body( 'x' ) ], 503, 'not_registered', 'Reconnecting this site to Plume AI. Please try again in a moment.' ],
			'no picture'        => [ $answer( null ), 502, 'picture_lost', $lost ],
			'a number'          => [ $answer( 5 ), 502, 'picture_lost', $lost ],
			'broken base64'     => [ $answer( '%%%' ), 502, 'picture_lost', $lost ],
			'a drawing in code' => [ $answer( $svg ), 502, 'picture_lost', $lost ],
			'another file type' => [ $answer( TestImages::PNG_B64 ), 502, 'picture_lost', $lost ],
			'a cut off answer'  => [ [ 200, '{"image":"' ], 502, 'picture_lost', $lost ],
		];
	}

	/**
	 * @dataProvider failures
	 * @param mixed  $answer  The service's answer.
	 * @param int    $status  Status for the screen.
	 * @param string $code    Code for the screen.
	 * @param string $message What the person reads.
	 */
	public function test_a_failure_has_words_of_its_own_and_is_never_tried_twice( $answer, int $status, string $code, string $message ): void {
		$this->answer = $answer;
		set_transient( UsageBreakdown::TRANSIENT, [ 'kept' ] );

		$response = $this->generate();

		$this->assert_refused( $response, $status, $code, $message );
		$this->assertStringNotContainsString( 'WORDS OF THE SERVICE', (string) wp_json_encode( $response->get_data() ) );
		$this->assertCount( 1, $this->asked );
		$this->assertSame( 'picture_lost' !== $code, false !== get_transient( UsageBreakdown::TRANSIENT ), 'A picture that may have been charged drops the kept figures.' );
	}

	public function test_a_site_without_a_token_waits_and_asks_for_nothing(): void {
		$this->choice();
		delete_option( SiteRegistration::OPTION_TOKEN );
		update_option( 'plume_image_provider', 'plume' );

		$this->assertGreaterThanOrEqual( 400, $this->generate()->get_status() );
		$this->assertSame( [], $this->asked );
	}
}
