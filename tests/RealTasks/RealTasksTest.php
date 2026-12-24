<?php
/**
 * One run of the page writing check: ten requests from PageRequests go through the production
 * chat controller, on Claude connected in WordPress, with two extra tools that exist only here:
 * one that builds a page from a list of sections, and one that finds pictures.
 *
 * SpendGuard holds the run inside its budget. Nothing is saved to the site. The log carries what
 * was written, packed, so that the pages can be rebuilt and looked at afterwards. Every business in
 * it is invented.
 *
 * @package Plume\Tests\RealTasks
 */

declare( strict_types=1 );

namespace Plume\Tests\RealTasks;

use Plume\Core\Connection;
use Plume\Modules\Chat\ChatRestController;
use Plume\Modules\Chat\TurnObserver;
use Plume\PageKit\SectionKit;
use Plume\PageKit\SectionList;
use Plume\Providers\ProviderFactory;
use Plume\Settings\ProviderSettings;
use Plume\Tests\RealIntegration\RealIntegrationTestCase;
use Plume\Tools\ToolAbilities;
use Plume\Tools\ToolExecutor;
use Plume\Tools\ToolPermissions;
use Plume\Tools\ToolRegistry;

class RealTasksTest extends RealIntegrationTestCase {

	private static ?SpendGuard $guard = null;

	/** @var array<string,string> */
	private static array $hidden_env = [];

	/** What the page being written has done so far. */
	private static array $page = [];

	private static float $sent_at = 0.0;

	/** Pages written, by request. */
	private static array $written = [];

	/** The first request sent, for its prompt and tools. */
	private static string $first_body = '';

	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();

		self::$guard = new SpendGuard( [ self::chat_model() ], PageRequests::BUDGET );
		self::register_tools();
		foreach ( [ 'CLAUDE_API_KEY', 'OPENAI_API_KEY', 'GEMINI_API_KEY' ] as $name ) {
			$value = getenv( $name );
			if ( false !== $value ) {
				self::$hidden_env[ $name ] = $value;
				putenv( $name );
			}
		}
		self::say( ( PageRequests::DRY ? 'DRY, faked answers' : 'LIVE' ) . ' | ' . self::chat_model() . ' | WordPress ' . $GLOBALS['wp_version'] );
	}

	public static function tearDownAfterClass(): void {
		foreach ( self::$hidden_env as $name => $value ) {
			putenv( $name . '=' . $value );
		}
		self::pack( 'FIRST', [ 'body' => self::$first_body ] );
		self::say( count( array_filter( self::$written ) ) . ' of ' . count( PageRequests::requests() ) . ' pages written' );
		self::say( self::$guard->line() );
		parent::tearDownAfterClass();
	}

	public function setUp(): void {
		parent::setUp();
		// WordPress restores its hooks after each test.
		self::$guard->register();
		add_filter( 'http_response', [ self::class, 'record' ], 20, 3 );
		add_filter( 'http_request_args', [ self::class, 'allow_time' ], 20, 2 );
		if ( PageRequests::DRY ) {
			add_filter( 'pre_http_request', [ self::class, 'fake' ], 20, 3 );
		}
		update_option( 'plume_enable_write_tools', true );
		$this->activate_free_tier( self::$editor_user_id );
		wp_set_current_user( self::$editor_user_id );
		foreach ( [ 'claude', 'openai', 'gemini' ] as $provider ) {
			( new ProviderSettings() )->set_api_key( $provider, '' );
		}
		update_option( 'plume_default_provider', 'claude' );
		update_option( 'plume_chat_model', self::chat_model() );
		Connection::set( Connection::CONNECTED );
		$factory = new ProviderFactory( new ProviderSettings() );
		$this->assertTrue( $factory->uses_connected_provider() && $factory->check_connected_provider(), 'Claude is not connected.' );
	}

	/** @return array<string, array{0:string}> */
	public static function requests(): array {
		return array_map( static fn( string $id ): array => [ $id ], array_combine( array_keys( PageRequests::requests() ), array_keys( PageRequests::requests() ) ) );
	}

	/**
	 * @dataProvider requests
	 */
	public function test_page( string $id ): void {
		$state = self::$guard->state();
		if ( '' !== $state['stopped'] || ( count( self::$written ) >= 3 && [] === array_filter( self::$written ) ) ) {
			self::say( $id . ' | not run: ' . ( '' !== $state['stopped'] ? $state['stopped'] : 'the first three wrote no page' ) );
			$this->markTestSkipped( 'Not run.' );
		}

		[ $site_id, $text ] = PageRequests::requests()[ $id ];
		$site               = PageRequests::sites()[ $site_id ];
		$pictures           = $this->build_site( $site );
		add_filter( 'locale', static fn(): string => $site['locale'] ?? 'en_GB' );

		self::$page = [
			'id'        => $id,
			'site'      => $site_id,
			'pictures'  => $pictures,
			'attempts'  => [],
			'responses' => [],
			'turns'     => [],
			'done'      => null,
		];

		$started = microtime( true );
		try {
			$conversation = $this->rest_do( 'POST', '/plume/v1/conversations', [ 'title' => $id ] );
			$conv_id      = (int) ( $conversation->get_data()['id'] ?? 0 );
			$ask          = $text;
			for ( $turn = 0; $turn < 2 && null === self::$page['done']; ++$turn ) {
				self::$page['turns'][] = $this->run_turn( $conv_id, $ask );
				if ( '' !== end( self::$page['turns'] )['error'] ) {
					break;
				}
				$ask = 'de_DE' === ( $site['locale'] ?? '' ) ? PageRequests::FOLLOW_UP_DE : PageRequests::FOLLOW_UP;
			}
		} catch ( \Throwable $e ) {
			self::say( $id . ' | exception ' . get_class( $e ) );
		}
		self::$page['seconds'] = (int) round( microtime( true ) - $started );
		self::$written[ $id ]  = null !== self::$page['done'];

		self::say(
			sprintf(
				'%s | %s | %d turn(s) | %d refused | tools %s | errors %s | %d s | %d units so far',
				$id,
				self::$written[ $id ] ? 'page' : 'NO PAGE',
				count( self::$page['turns'] ),
				count( array_filter( self::$page['attempts'], static fn( array $a ): bool => '' !== $a['error'] ) ),
				implode( '+', array_merge( ...array_map( static fn( array $t ): array => array_column( $t['steps'], 'tool' ), self::$page['turns'] ) ) ),
				implode( ',', array_filter( array_column( self::$page['turns'], 'error' ) ) ) ?: 'none',
				self::$page['seconds'],
				(int) self::$guard->state()['used']
			)
		);
		self::pack( $id, self::$page );
		$this->addToAssertionCount( 1 );
	}

	private static function chat_model(): string {
		return (string) getenv( 'PLUME_REAL_TASKS_MODEL' ) ?: 'claude-sonnet-5-6';
	}

	/**
	 * The site a request comes from: its name, pages and pictures.
	 *
	 * @return array<string,int> Attachment IDs by picture key.
	 */
	private function build_site( array $site ): array {
		$this->set_permalink_structure( '/%postname%/' );
		update_option( 'blogname', $site['name'] );
		update_option( 'blogdescription', $site['tagline'] );
		foreach ( $site['pages'] as $title => $paragraphs ) {
			self::factory()->post->create(
				[
					'post_type'    => 'page',
					'post_status'  => 'publish',
					'post_title'   => $title,
					'post_content' => implode( "\n\n", array_map( static fn( string $p ): string => "<!-- wp:paragraph -->\n<p>" . $p . "</p>\n<!-- /wp:paragraph -->", $paragraphs ) ),
					'post_author'  => self::$editor_user_id,
				]
			);
		}
		$ids = [];
		foreach ( $site['pictures'] as $key => [ $title, $alt, $width, $height ] ) {
			$file = '2026/12/' . $key . '.jpg';
			$id   = wp_insert_attachment(
				[
					'post_title'     => $title,
					'post_mime_type' => 'image/jpeg',
					'post_status'    => 'inherit',
					'post_author'    => self::$editor_user_id,
				],
				$file
			);
			update_post_meta( $id, '_wp_attachment_image_alt', $alt );
			wp_update_attachment_metadata( $id, [ 'width' => $width, 'height' => $height, 'file' => $file ] );
			$ids[ $key ] = $id;
		}
		return $ids;
	}

	/**
	 * One message through the production controller.
	 *
	 * @return array<string,mixed>
	 */
	private function run_turn( int $conv_id, string $text ): array {
		$observer   = new RecordingTurnObserver();
		$registry   = new ToolRegistry();
		$controller = new class( $registry, new ToolExecutor( $registry ), $observer ) extends ChatRestController {

			public function __construct( ToolRegistry $registry, ToolExecutor $executor, private readonly RecordingTurnObserver $observer ) {
				parent::__construct( $registry, $executor );
			}

			protected function make_turn_observer( \WP_REST_Request $request ): TurnObserver {
				return $this->observer;
			}
		};

		$request = new \WP_REST_Request( 'POST', '/plume/v1/conversations/' . $conv_id . '/messages' );
		$request->set_url_params( [ 'id' => (string) $conv_id ] );
		$request->set_body_params(
			[
				'content'         => $text,
				'provider'        => 'claude',
				'model'           => '',
				'context_post_id' => 0,
				'surface'         => 'admin_chat',
			]
		);
		$request->set_header( 'accept', 'text/event-stream' );
		$response = $controller->send_message( $request );
		$data     = (array) $response->get_data();
		$status   = $response->get_status();

		return [
			'asked' => $text,
			'reply' => (string) ( $data['content'] ?? '' ),
			'plan'  => $data['pending_plan']['plan_type'] ?? null,
			'steps' => $observer->steps,
			'error' => $status >= 400 ? (string) ( $data['code'] ?? $status ) : $observer->error_code,
		];
	}

	/**
	 * The two tools of this check, and plan_post told to leave pages to one of them.
	 */
	private static function register_tools(): void {
		wp_get_abilities();
		$abilities = \WP_Abilities_Registry::get_instance();

		$post                = ToolAbilities::registrations()['plume/plan-post'];
		$post['description'] = str_replace( [ 'a new WordPress blog post or page', 'generate a post or page' ], [ 'a new WordPress blog post', 'generate a blog post' ], $post['description'] ) . ' For a new page call plan_page instead.';
		$abilities->unregister( 'plume/plan-post' );
		$abilities->register( 'plume/plan-post', $post );

		$tool = static fn( string $name, bool $writes ): array => [
			'annotations'  => [ 'readonly' => ! $writes, 'destructive' => false ],
			'show_in_rest' => false,
			'plume'        => [
				'tool'            => $name,
				'capability'      => 'edit_pages',
				'writes'          => $writes,
				'action'          => $writes ? ToolPermissions::CREATE_POST : null,
				'module'          => null,
				'reversible'      => true,
				'personal_data'   => false,
				'untrusted_input' => ! $writes,
			],
		];

		$abilities->register(
			'plume/find-pictures',
			[
				'label'               => 'Find pictures',
				'category'            => 'plume-content',
				'description'         => 'List pictures from the media library, newest first, with their ID, title, description and shape. Call it before plan_page when the page could use pictures.',
				'input_schema'        => [
					'type'       => 'object',
					'properties' => [ 'query' => [ 'type' => 'string', 'description' => 'Words to look for. Leave out to list the newest.' ] ],
					'required'   => [],
				],
				'output_schema'       => [ 'type' => 'object', 'properties' => [ 'pictures' => [ 'type' => 'array' ] ] ],
				'permission_callback' => static fn(): bool => current_user_can( 'upload_files' ),
				'execute_callback'    => [ self::class, 'find_pictures' ],
				'meta'                => $tool( 'find_pictures', false ),
			]
		);

		$abilities->register(
			'plume/plan-page',
			[
				'label'               => 'Propose a new page',
				'category'            => 'plume-content',
				'description'         => "Propose a new designed page for the user to review. It is saved as a draft when they approve it, and no existing page changes. Call this whenever the user asks for a new page or a new version of a page. Never write the page in your reply instead. Read the pages it should build on first.\n\n" . SectionList::guide(),
				'input_schema'        => [
					'type'       => 'object',
					'properties' => [
						'analysis' => [ 'type' => 'string', 'description' => 'Shown to the user as your reply: one or two sentences on the page, then anything they asked for that you left out and anything they need to add.' ],
						'title'    => [ 'type' => 'string', 'description' => 'Name of the page in the page list and menus.' ],
						'sections' => SectionList::schema()['properties']['sections'],
					],
					'required'   => [ 'title', 'sections' ],
				],
				'output_schema'       => [ 'type' => 'object', 'properties' => [ 'status' => [ 'type' => 'string' ], 'error' => [ 'type' => 'string' ] ] ],
				'permission_callback' => static fn(): bool => current_user_can( 'edit_pages' ),
				'execute_callback'    => [ self::class, 'plan_page' ],
				'meta'                => $tool( 'plan_page', true ),
			]
		);
	}

	public static function find_pictures( $input = null ): array {
		$query = new \WP_Query(
			[
				'post_type'      => 'attachment',
				'post_status'    => 'inherit',
				'post_mime_type' => 'image',
				'posts_per_page' => 20,
				's'              => (string) ( $input['query'] ?? '' ),
			]
		);
		$out   = [];
		foreach ( $query->posts as $post ) {
			$meta  = (array) wp_get_attachment_metadata( $post->ID );
			$out[] = [
				'id'          => $post->ID,
				'title'       => $post->post_title,
				'description' => (string) get_post_meta( $post->ID, '_wp_attachment_image_alt', true ),
				'shape'       => $meta['width'] > $meta['height'] ? 'landscape' : 'portrait',
			];
		}
		return [ 'pictures' => $out ];
	}

	public static function plan_page( $input = null ): array {
		$input  = (array) $input;
		$result = ( new SectionKit() )->page( [ 'sections' => $input['sections'] ?? null ], false );
		$error  = is_wp_error( $result ) ? $result->get_error_message() : '';

		self::$page['attempts'][] = [ 'input' => $input, 'error' => $error ];
		if ( '' !== $error ) {
			return [ 'error' => $error . ' Correct it and call plan_page again.' ];
		}
		self::$page['done'] = count( self::$page['attempts'] ) - 1;
		return [ 'status' => 'pending_approval', 'plan_type' => 'create_page', 'post_type' => 'page', 'title' => (string) $input['title'] ];
	}

	/** Wait longer than the plugin does, and time each answer, so a slow one is seen and not lost. */
	public static function allow_time( $args, $url ) {
		if ( str_ends_with( (string) $url, '/v1/messages' ) ) {
			$args['timeout'] = 170;
			self::$sent_at   = microtime( true );
		}
		return $args;
	}

	/** Keep what the model answered. */
	public static function record( $response, $args, $url ) {
		if ( is_array( $response ) && str_ends_with( (string) $url, '/v1/messages' ) ) {
			$body = is_array( $args['body'] ?? '' ) ? (string) wp_json_encode( $args['body'] ) : (string) ( $args['body'] ?? '' );
			if ( '' === self::$first_body ) {
				self::$first_body = $body;
			}
			$data                      = (array) json_decode( (string) $response['body'], true );
			self::$page['responses'][] = [
				'status'  => $response['response']['code'] ?? 0,
				'content' => $data['content'] ?? null,
				'stop'    => $data['stop_reason'] ?? null,
				'usage'   => $data['usage'] ?? null,
				'sent'    => strlen( $body ),
				'seconds' => round( microtime( true ) - self::$sent_at, 1 ),
			];
		}
		return $response;
	}

	/** Answers for a dry run: pictures, then a list with a fault, then a good one. */
	public static function fake( $pre, $args, $url ) {
		if ( false !== $pre || ! str_ends_with( (string) $url, '/v1/messages' ) ) {
			return $pre;
		}
		$body    = is_array( $args['body'] ) ? (string) wp_json_encode( $args['body'] ) : (string) $args['body'];
		$data    = json_decode( $body, true );
		$step    = count( array_filter( $data['messages'], static fn( array $m ): bool => 'assistant' === $m['role'] ) );
		$picture = array_values( self::$page['pictures'] )[0] ?? 0;
		$hero    = [ 'type' => 'hero', 'tone' => 'soft', 'title' => 'Prøve “title” ' . self::$page['id'], 'text' => 'Some **words**.', 'detail' => '', 'items' => [], 'buttons' => [ [ 'label' => 'Go', 'link' => 0 === $step % 2 ? '/go' : 'go' ] ] ];
		if ( $picture ) {
			$hero['picture'] = [ 'id' => $picture, 'alt' => 'A picture' ];
		}
		$text    = [ 'type' => 'text', 'tone' => 'plain', 'title' => 'More', 'text' => "One.\n\nTwo.", 'detail' => '', 'items' => [], 'buttons' => [] ];
		$content = 0 === $step
			? [ 'type' => 'tool_use', 'id' => 'toolu_' . $step, 'name' => 'find_pictures', 'input' => new \stdClass() ]
			: [ 'type' => 'tool_use', 'id' => 'toolu_' . $step, 'name' => 'plan_page', 'input' => [ 'analysis' => 'A page.', 'title' => 'Page ' . self::$page['id'], 'sections' => [ $hero, $text ] ] ];
		$answer  = [
			'headers'  => [ 'content-type' => 'application/json' ],
			'body'     => (string) wp_json_encode(
				[
					'id'          => 'msg_dry',
					'type'        => 'message',
					'role'        => 'assistant',
					'model'       => $data['model'],
					'content'     => [ $content ],
					'stop_reason' => 'tool_use',
					'usage'       => [ 'input_tokens' => 100, 'output_tokens' => 50, 'cache_read_input_tokens' => 0, 'cache_creation_input_tokens' => 0 ],
				]
			),
			'response' => [ 'code' => 200, 'message' => 'OK' ],
			'cookies'  => [],
			'filename' => null,
		];
		self::$guard->on_response( $answer, $args, $url );
		return self::record( $answer, $args, $url );
	}

	/** Print a record in pieces a log can carry. */
	private static function pack( string $id, array $record ): void {
		$pieces = str_split( base64_encode( gzencode( (string) wp_json_encode( $record, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ), 9 ) ), 3000 );
		foreach ( $pieces as $i => $piece ) {
			fwrite( STDERR, sprintf( "\n[page:%s:%d/%d]%s\n", $id, $i + 1, count( $pieces ), $piece ) );
		}
	}

	private static function say( string $line ): void {
		fwrite( STDERR, "\n[pages] " . $line . "\n" );
	}
}
