<?php
/**
 * Integration tests for signing an app in through the site.
 *
 * The WordPress MCP plugin is not loaded here, so a route at its address stands in for it,
 * behind the same permission check. Requests go through `serve_request()`, as real ones do.
 *
 * @package Plume\Tests\Integration\Tools
 */

declare( strict_types=1 );

namespace Plume\Tests\Integration\Tools;

use Plume\Tests\Integration\IntegrationTestCase;
use Plume\Tools\OutsideKeys;
use Plume\Tools\OutsideServer;
use Plume\Tools\OutsideSignIn;

/**
 * Tests OutsideSignIn and OutsideKeys.
 *
 * @since NEXT_VERSION
 */
class OutsideSignInTest extends IntegrationTestCase {

	private const MCP = '/plume-mcp/v1';

	private const VERIFIER = 'a-verifier-of-at-least-forty-three-characters-long';

	/**
	 * The person who presses Allow.
	 *
	 * @var int
	 */
	private int $admin;

	/**
	 * A site that can offer sign-in, with the switch on and an administrator at the screen.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		$this->set_permalink_structure( '/%postname%/' );
		add_filter( 'wp_is_application_passwords_available', '__return_true' );
		add_filter( 'application_password_is_api_request', '__return_true' );
		$this->set_ready( true );
		OutsideServer::set( true );

		$this->admin = self::factory()->user->create( [ 'role' => 'administrator' ] );
		wp_set_current_user( $this->admin );
		$_SERVER['REMOTE_ADDR'] = '127.0.0.1';

		$GLOBALS['wp_rest_server'] = new \Spy_REST_Server();
		add_action( 'rest_api_init', [ $this, 'stand_in_for_the_mcp_plugin' ] );
		do_action( 'rest_api_init', $GLOBALS['wp_rest_server'] );
	}

	/**
	 * Leave no request behind.
	 *
	 * @return void
	 */
	public function tear_down(): void {
		unset( $_SERVER['HTTP_AUTHORIZATION'], $_SERVER['CONTENT_TYPE'], $GLOBALS['wp_rest_server'], $GLOBALS['HTTP_RAW_POST_DATA'], $GLOBALS['wp']->query_vars['rest_route'] );
		$_SERVER['REQUEST_METHOD']                  = 'GET';
		$_POST                                      = [];
		$GLOBALS['wp_rest_application_password_status'] = null;
		$GLOBALS['wp_rest_application_password_uuid']   = null;
		$this->set_ready( false );
		parent::tear_down();
	}

	/**
	 * A route at the MCP address that says who is signed in.
	 *
	 * @return void
	 */
	public function stand_in_for_the_mcp_plugin(): void {
		register_rest_route(
			'plume-mcp',
			'/v1',
			[
				'methods'             => 'POST',
				'allow_batch'         => [ 'v1' => true ],
				'permission_callback' => [ OutsideServer::class, 'allowed' ],
				'callback'            => static fn() => [
					'user' => get_current_user_id(),
					'app'  => rest_get_authenticated_app_password(),
				],
			]
		);
	}

	/**
	 * From registration to a call at the MCP address.
	 *
	 * @return void
	 */
	public function test_an_app_registers_is_allowed_and_calls_the_mcp_address(): void {
		$this->assertSame( 201, $this->serve( 'POST', '/plume-mcp/register', '', [], [ 'redirect_uris' => [ OutsideSignIn::REDIRECT ] ] )['status'] );

		$tokens = $this->connect();

		$call = $this->serve( 'POST', self::MCP, $tokens['access_token'] );
		$this->assertSame( 200, $call['status'] );
		$this->assertSame( $this->admin, $call['body']['user'] );

		$passwords = \WP_Application_Passwords::get_user_application_passwords( $this->admin );
		$this->assertSame( 'Claude', $passwords[0]['name'] );
		$this->assertSame( $passwords[0]['uuid'], $call['body']['app'], 'Plume must know which app is asking.' );
	}

	/**
	 * What an app reads to find its way from a refusal to the sign-in.
	 *
	 * @return void
	 */
	public function test_a_refusal_leads_to_the_discovery_documents(): void {
		$refused = $this->serve( 'POST', self::MCP );
		$this->assertSame( 401, $refused['status'] );
		$this->assertSame(
			'Bearer resource_metadata="' . rest_url( 'plume-mcp/oauth-protected-resource' ) . '"',
			$refused['headers']['WWW-Authenticate']
		);

		$resource = $this->serve( 'GET', '/plume-mcp/oauth-protected-resource' )['body'];
		$this->assertSame( rest_url( 'plume-mcp/v1' ), $resource['resource'] );
		$issuer = $resource['authorization_servers'][0];

		$server = $this->serve( 'GET', '/plume-mcp/.well-known/openid-configuration' )['body'];
		$this->assertSame( $issuer, $server['issuer'] );
		$this->assertSame( [ 'S256' ], $server['code_challenge_methods_supported'] );
		$this->assertArrayNotHasKey( 'client_id_metadata_document_supported', $server );
		// What an app that reads it as OpenID discovery insists on.
		$this->assertSame( rest_url( 'plume-mcp/keys' ), $server['jwks_uri'] );
		$this->assertSame( [], $this->serve( 'GET', '/plume-mcp/keys' )['body']['keys'] );
		$this->assertNotEmpty( $server['subject_types_supported'] );
		$this->assertNotEmpty( $server['id_token_signing_alg_values_supported'] );

		$root = '/.well-known/oauth-authorization-server' . wp_parse_url( $issuer, PHP_URL_PATH );
		$this->assertSame( $server, OutsideSignIn::metadata_at( $root ) );
		$this->assertNull( OutsideSignIn::metadata_at( '/.well-known/oauth-authorization-server/other' ) );
	}

	/**
	 * While the switch is off there is nothing to find, and no token works.
	 *
	 * @return void
	 */
	public function test_switched_off_nothing_is_offered_or_accepted(): void {
		$tokens = $this->connect();

		OutsideServer::set( false );

		$this->assertSame( 401, $this->serve( 'POST', self::MCP, $tokens['access_token'] )['status'] );
		$this->assertNull( OutsideSignIn::metadata_at( '/.well-known/oauth-authorization-server/wp-json/plume-mcp' ) );
		$this->assertNull( OutsideKeys::refresh( $tokens['refresh_token'] ) );
	}

	/**
	 * Only Claude's own address can be registered.
	 *
	 * @return void
	 */
	public function test_another_redirect_address_cannot_register(): void {
		foreach ( [ [ 'http://localhost:3118/callback' ], [ OutsideSignIn::REDIRECT, 'https://example.com/steal' ], [] ] as $uris ) {
			$answer = $this->serve( 'POST', '/plume-mcp/register', '', [], [ 'redirect_uris' => $uris ] );
			$this->assertSame( 400, $answer['status'] );
			$this->assertSame( 'invalid_redirect_uri', $answer['body']['error'] );
		}
	}

	/**
	 * The Allow screen refuses a request it cannot be sure of.
	 *
	 * @return void
	 */
	public function test_the_allow_screen_refuses_what_is_not_exact(): void {
		$this->assertSame( '', OutsideSignIn::problem( $this->asked() ) );

		$wrong = [
			'redirect_uri'          => OutsideSignIn::REDIRECT . '/',
			'client_id'             => 'someone-else',
			'response_type'         => 'token',
			'code_challenge_method' => 'plain',
			'code_challenge'        => '',
			'resource'              => 'https://example.com/wp-json/plume-mcp/v1',
		];
		foreach ( $wrong as $name => $value ) {
			$this->assertNotSame( '', OutsideSignIn::problem( [ $name => $value ] + $this->asked() ), $name );
		}

		wp_set_current_user( self::$subscriber_user_id );
		$this->assertNotSame( '', OutsideSignIn::problem( $this->asked() ), 'A subscriber may not connect.' );
	}

	/**
	 * Cancel sends the person back with no code.
	 *
	 * @return void
	 */
	public function test_cancel_gives_no_code(): void {
		$back = OutsideSignIn::answer( $this->asked(), false );

		$this->assertStringStartsWith( OutsideSignIn::REDIRECT . '?', $back );
		$this->assertStringContainsString( 'error=access_denied', $back );
		$this->assertStringNotContainsString( 'code=', $back );
	}

	/**
	 * The state goes back exactly as it came, with the issuer beside the code.
	 *
	 * @return void
	 */
	public function test_allow_returns_the_state_as_it_came(): void {
		$state = 'a b+c%20=&<d>';
		$query = [];
		wp_parse_str( (string) wp_parse_url( OutsideSignIn::answer( [ 'state' => $state ] + $this->asked(), true ), PHP_URL_QUERY ), $query );

		$this->assertSame( $state, $query['state'] );
		$this->assertSame( untrailingslashit( rest_url( 'plume-mcp' ) ), $query['iss'] );
		$this->assertNotEmpty( $query['code'] );
	}

	/**
	 * A code counts once, even when the first try was wrong, and only with its own verifier.
	 *
	 * @return void
	 */
	public function test_a_code_counts_once(): void {
		$code = $this->code();
		$this->assertSame( 'invalid_grant', $this->swap( $code, [ 'code_verifier' => str_repeat( 'b', 50 ) ] )['body']['error'] );
		$this->assertSame( 'invalid_grant', $this->swap( $code )['body']['error'], 'A failed try uses the code up.' );

		$this->assertSame( 'invalid_grant', $this->swap( $this->code(), [ 'redirect_uri' => 'https://example.com/' ] )['body']['error'] );
		$this->assertSame( 'invalid_target', $this->swap( $this->code(), [ 'resource' => 'https://example.com/mcp' ] )['body']['error'] );
		$this->assertSame( 'invalid_client', $this->swap( $this->code(), [ 'client_id' => 'x' ] )['body']['error'] );

		$code = $this->code();
		$ok   = $this->swap( $code );
		$this->assertSame( 200, $ok['status'] );
		$this->assertSame( 'no-store', $ok['headers']['Cache-Control'] );
		$this->assertSame( 400, $this->swap( $code )['status'] );
	}

	/**
	 * Token fields in the address are not read.
	 *
	 * @return void
	 */
	public function test_the_token_route_reads_the_body_only(): void {
		$_GET = [
			'grant_type'    => 'authorization_code',
			'client_id'     => OutsideSignIn::CLIENT,
			'code'          => $this->code(),
			'code_verifier' => self::VERIFIER,
			'redirect_uri'  => OutsideSignIn::REDIRECT,
		];

		$answer = $this->serve( 'POST', '/plume-mcp/token' );
		$_GET   = [];

		$this->assertSame( 400, $answer['status'] );
		$this->assertSame( [], \WP_Application_Passwords::get_user_application_passwords( $this->admin ) );
	}

	/**
	 * Access taken away after Allow stops the exchange.
	 *
	 * @return void
	 */
	public function test_access_lost_after_allow_stops_the_exchange(): void {
		$code = $this->code();
		( new \WP_User( $this->admin ) )->set_role( 'subscriber' );

		$this->assertSame( 'invalid_grant', $this->swap( $code )['body']['error'] );
		$this->assertSame( [], \WP_Application_Passwords::get_user_application_passwords( $this->admin ) );
	}

	/**
	 * Access taken away later stops the next refresh and the MCP address.
	 *
	 * @return void
	 */
	public function test_access_lost_later_stops_the_refresh_and_the_call(): void {
		$tokens = $this->connect();
		( new \WP_User( $this->admin ) )->set_role( 'subscriber' );

		$this->assertSame( 403, $this->serve( 'POST', self::MCP, $tokens['access_token'] )['status'] );
		$this->assertSame( 'invalid_grant', $this->refresh( $tokens['refresh_token'] )['body']['error'] );
	}

	/**
	 * Removing the password on the profile screen ends the connection at once.
	 *
	 * @return void
	 */
	public function test_deleting_the_password_ends_the_connection(): void {
		$tokens = $this->connect();
		$uuid   = \WP_Application_Passwords::get_user_application_passwords( $this->admin )[0]['uuid'];

		\WP_Application_Passwords::delete_application_password( $this->admin, $uuid );

		$this->assertSame( 401, $this->serve( 'POST', self::MCP, $tokens['access_token'] )['status'] );
		$this->assertSame( 400, $this->refresh( $tokens['refresh_token'] )['status'] );
		$this->assertSame( '', get_user_meta( $this->admin, 'plume_key_' . $uuid, true ) );
	}

	/**
	 * Connecting again replaces the earlier connection and leaves other passwords alone.
	 *
	 * @return void
	 */
	public function test_connecting_again_replaces_the_earlier_connection(): void {
		\WP_Application_Passwords::create_new_application_password( $this->admin, [ 'name' => 'Cursor' ] );
		$first  = $this->connect();
		$second = $this->connect();

		$this->assertSame(
			[ 'Cursor', 'Claude' ],
			array_column( \WP_Application_Passwords::get_user_application_passwords( $this->admin ), 'name' )
		);
		$this->assertSame( 401, $this->serve( 'POST', self::MCP, $first['access_token'] )['status'] );
		$this->assertSame( 200, $this->serve( 'POST', self::MCP, $second['access_token'] )['status'] );
	}

	/**
	 * A refresh gives a new pair, and the same pair to a second ask a moment later.
	 *
	 * @return void
	 */
	public function test_a_refresh_rotates_without_forking(): void {
		$first  = $this->connect();
		$second = $this->refresh( $first['refresh_token'] )['body'];
		$again  = $this->refresh( $first['refresh_token'] )['body'];

		$this->assertNotSame( $first['refresh_token'], $second['refresh_token'] );
		$this->assertSame( $second['access_token'], $again['access_token'] );
		$this->assertSame( $second['refresh_token'], $again['refresh_token'] );
		$this->assertSame( 401, $this->serve( 'POST', self::MCP, $first['access_token'] )['status'] );
		$this->assertSame( 200, $this->serve( 'POST', self::MCP, $second['access_token'] )['status'] );
	}

	/**
	 * A refresh token used again after the grace time, or an older one, ends the connection.
	 *
	 * @return void
	 */
	public function test_a_reused_refresh_token_ends_the_connection(): void {
		$first  = $this->connect();
		$second = OutsideKeys::refresh( $first['refresh_token'] );
		$this->age( 61 );

		$this->assertNull( OutsideKeys::refresh( $first['refresh_token'] ) );
		$this->assertNull( OutsideKeys::refresh( $second['refresh_token'] ) );
		$this->assertSame( [], \WP_Application_Passwords::get_user_application_passwords( $this->admin ) );

		$one   = $this->connect();
		$two   = OutsideKeys::refresh( $one['refresh_token'] );
		$three = OutsideKeys::refresh( $two['refresh_token'] );
		$this->assertNull( OutsideKeys::refresh( $one['refresh_token'] ), 'Two turns old, even at once.' );
		$this->assertNull( OutsideKeys::refresh( $three['refresh_token'] ) );
	}

	/**
	 * A made-up token ends nothing.
	 *
	 * @return void
	 */
	public function test_a_made_up_refresh_token_ends_nothing(): void {
		$tokens = $this->connect();
		$parts  = explode( '.', $tokens['refresh_token'] );
		$parts[3] = str_repeat( 'x', 43 );

		$this->assertNull( OutsideKeys::refresh( implode( '.', $parts ) ) );
		$this->assertIsArray( OutsideKeys::refresh( $tokens['refresh_token'] ) );
	}

	/**
	 * Of two refreshes at once, one writes and the other gets the same pair.
	 *
	 * @return void
	 */
	public function test_two_refreshes_at_once_get_one_pair(): void {
		$tokens = $this->connect();
		$first  = null;

		// A second refresh runs after the first has read the row, and before it writes.
		$between = function ( $error ) use ( &$first, &$between, $tokens ) {
			remove_action( 'wp_authenticate_application_password_errors', $between );
			$first = OutsideKeys::refresh( $tokens['refresh_token'] );
		};
		add_action( 'wp_authenticate_application_password_errors', $between );
		$second = OutsideKeys::refresh( $tokens['refresh_token'] );

		$this->assertIsArray( $first );
		$this->assertSame( $first['refresh_token'], $second['refresh_token'] );
		$this->assertIsArray( OutsideKeys::refresh( $second['refresh_token'] ) );
	}

	/**
	 * A connection removed while it is being refreshed stays removed.
	 *
	 * @return void
	 */
	public function test_a_connection_removed_during_a_refresh_stays_removed(): void {
		$tokens = $this->connect();
		$uuid   = \WP_Application_Passwords::get_user_application_passwords( $this->admin )[0]['uuid'];

		// The person removes the connection after the refresh has checked it, and before it writes.
		$between = function () use ( &$between, $uuid ) {
			remove_action( 'wp_authenticate_application_password_errors', $between );
			\WP_Application_Passwords::delete_application_password( $this->admin, $uuid );
		};
		add_action( 'wp_authenticate_application_password_errors', $between );

		$this->assertNull( OutsideKeys::refresh( $tokens['refresh_token'] ) );
		$this->assertSame( '', get_user_meta( $this->admin, 'plume_key_' . $uuid, true ) );
	}

	/**
	 * An access token stops after its hour, and a connection left for 30 days ends.
	 *
	 * @return void
	 */
	public function test_tokens_expire(): void {
		$tokens = $this->connect();

		$this->age( 3601 );
		$this->assertSame( 401, $this->serve( 'POST', self::MCP, $tokens['access_token'] )['status'] );

		$this->age( 30 * DAY_IN_SECONDS );
		$this->assertNull( OutsideKeys::refresh( $tokens['refresh_token'] ) );
		$this->assertSame( [], \WP_Application_Passwords::get_user_application_passwords( $this->admin ) );
	}

	/**
	 * A token made on one site of a network does not work on another.
	 *
	 * @return void
	 */
	public function test_a_token_from_another_site_is_refused(): void {
		$tokens = $this->connect();
		$key    = 'plume_key_' . \WP_Application_Passwords::get_user_application_passwords( $this->admin )[0]['uuid'];
		update_user_meta( $this->admin, $key, [ 'site' => get_current_blog_id() + 1 ] + get_user_meta( $this->admin, $key, true ) );

		$this->assertSame( 401, $this->serve( 'POST', self::MCP, $tokens['access_token'] )['status'] );
		$this->assertNull( OutsideKeys::refresh( $tokens['refresh_token'] ) );
	}

	/**
	 * The token signs in on the MCP address only, never a route beside or behind it.
	 *
	 * @return void
	 */
	public function test_the_token_works_on_the_mcp_address_only(): void {
		$tokens = $this->connect();

		$this->assertSame( 401, $this->serve( 'POST', '/wp/v2/posts', $tokens['access_token'], [ 'title' => 'From outside' ] )['status'] );

		$batch = $this->serve(
			'POST',
			'/batch/v1',
			$tokens['access_token'],
			[],
			[
				'requests' => [
					[
						'path'    => '/plume-mcp/v1',
						'method'  => 'POST',
						'headers' => [ 'Authorization' => 'Bearer ' . $tokens['access_token'] ],
					],
					[
						'path'   => '/wp/v2/posts',
						'method' => 'POST',
						'body'   => [ 'title' => 'From outside' ],
					],
				],
			]
		);

		$this->assertSame( [ 401, 401 ], array_column( $batch['body']['responses'], 'status' ) );
		$this->assertSame( [], get_posts( [ 'title' => 'From outside', 'post_status' => 'any' ] ) );
	}

	/**
	 * A security plugin that refuses the password also refuses the token and the refresh.
	 *
	 * @return void
	 */
	public function test_a_security_plugin_can_refuse(): void {
		$code   = $this->code();
		$tokens = $this->connect();
		add_action( 'wp_authenticate_application_password_errors', static fn( \WP_Error $error ) => $error->add( 'blocked', 'Blocked.' ) );

		$this->assertSame( 401, $this->serve( 'POST', self::MCP, $tokens['access_token'] )['status'] );
		$this->assertSame( 400, $this->refresh( $tokens['refresh_token'] )['status'] );
		$this->assertSame( 400, $this->swap( $code )['status'] );
		$this->assertSame( [], \WP_Application_Passwords::get_user_application_passwords( $this->admin ) );
	}

	/**
	 * A plugin that refuses every Bearer token it did not make does not refuse Plume's.
	 *
	 * @return void
	 */
	public function test_another_token_plugins_refusal_is_overlooked_on_the_mcp_address_only(): void {
		$tokens = $this->connect();
		add_filter(
			'rest_pre_dispatch',
			static fn() => new \WP_Error( 'jwt_auth_invalid_token', 'Wrong number of segments', [ 'status' => 403 ] )
		);

		$this->assertSame( 200, $this->serve( 'POST', self::MCP, $tokens['access_token'] )['status'] );
		$this->assertSame( 403, $this->serve( 'POST', '/wp/v2/posts', $tokens['access_token'] )['status'] );

		$this->age( 3601 );
		$this->assertSame( 401, $this->serve( 'POST', self::MCP, $tokens['access_token'] )['status'], 'So the app knows to refresh.' );
	}

	/**
	 * Allow counts only with the screen's own nonce.
	 *
	 * @return void
	 */
	public function test_allow_without_the_screens_nonce_gives_no_code(): void {
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST                     = $this->asked() + [ 'allow' => 'Allow' ];
		$sent                      = $this->catch_redirect();

		try {
			OutsideSignIn::read_request();
			$this->fail( 'The request should have been refused.' );
		} catch ( \WPDieException $refused ) {
			$this->assertSame( '', $sent->to );
		}
	}

	/**
	 * Allow on the screen sends the code to Claude's address.
	 *
	 * @return void
	 */
	public function test_allow_on_the_screen_sends_a_code_back(): void {
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST                     = $this->asked() + [
			'allow'    => 'Allow',
			'_wpnonce' => wp_create_nonce( OutsideSignIn::PAGE ),
		];
		$_REQUEST['_wpnonce']      = $_POST['_wpnonce'];
		$sent                      = $this->catch_redirect();

		try {
			OutsideSignIn::read_request();
		} catch ( \RuntimeException $left ) {
			unset( $_REQUEST['_wpnonce'] );
		}

		$this->assertStringStartsWith( OutsideSignIn::REDIRECT . '?code=', $sent->to );
	}

	/**
	 * With plain permalinks there is nothing an app could find, and the screen says why.
	 *
	 * @return void
	 */
	public function test_plain_permalinks_offer_nothing(): void {
		$this->set_permalink_structure( '' );

		$this->assertFalse( OutsideSignIn::available() );
		$this->assertNull( OutsideSignIn::metadata_at( '/.well-known/oauth-authorization-server' ) );
		$this->assertStringContainsString( 'HTTPS', OutsideSignIn::problem( $this->asked() ) );
	}

	/**
	 * Hold a redirect where it would leave the request.
	 *
	 * @return object{to: string}
	 */
	private function catch_redirect(): object {
		$sent = (object) [ 'to' => '' ];
		add_filter(
			'wp_redirect',
			static function ( string $location ) use ( $sent ) {
				$sent->to = $location;
				throw new \RuntimeException( 'redirected' );
			}
		);

		return $sent;
	}

	/**
	 * Say whether WordPress's MCP plugin is there.
	 *
	 * @param bool $ready Whether it is.
	 * @return void
	 */
	private function set_ready( bool $ready ): void {
		( new \ReflectionProperty( OutsideServer::class, 'ready' ) )->setValue( null, $ready );
	}

	/**
	 * What the app asks the Allow screen.
	 *
	 * @return array<string, string>
	 */
	private function asked(): array {
		return [
			'response_type'         => 'code',
			'client_id'             => OutsideSignIn::CLIENT,
			'redirect_uri'          => OutsideSignIn::REDIRECT,
			'code_challenge'        => rtrim( strtr( base64_encode( hash( 'sha256', self::VERIFIER, true ) ), '+/', '-_' ), '=' ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
			'code_challenge_method' => 'S256',
			'state'                 => 'xyz',
			'resource'              => rest_url( 'plume-mcp/v1' ),
		];
	}

	/**
	 * Press Allow and take the code from where the browser is sent.
	 *
	 * @return string
	 */
	private function code(): string {
		wp_set_current_user( $this->admin );
		$query = [];
		wp_parse_str( (string) wp_parse_url( OutsideSignIn::answer( $this->asked(), true ), PHP_URL_QUERY ), $query );

		return $query['code'];
	}

	/**
	 * Swap a code at the token route, signed out as the app is.
	 *
	 * @param string                $code  The code.
	 * @param array<string, string> $other Fields to change.
	 * @return array{status: int, body: array, headers: array}
	 */
	private function swap( string $code, array $other = [] ): array {
		return $this->serve(
			'POST',
			'/plume-mcp/token',
			'',
			$other + [
				'grant_type'    => 'authorization_code',
				'client_id'     => OutsideSignIn::CLIENT,
				'code'          => $code,
				'code_verifier' => self::VERIFIER,
				'redirect_uri'  => OutsideSignIn::REDIRECT,
				'resource'      => rest_url( 'plume-mcp/v1' ),
			]
		);
	}

	/**
	 * Refresh at the token route.
	 *
	 * @param string $token The refresh token.
	 * @return array{status: int, body: array, headers: array}
	 */
	private function refresh( string $token ): array {
		return $this->serve(
			'POST',
			'/plume-mcp/token',
			'',
			[
				'grant_type'    => 'refresh_token',
				'client_id'     => OutsideSignIn::CLIENT,
				'refresh_token' => $token,
			]
		);
	}

	/**
	 * Allow, and swap the code for tokens.
	 *
	 * @return array<string, mixed>
	 */
	private function connect(): array {
		$answer = $this->swap( $this->code() );
		$this->assertSame( 200, $answer['status'] );

		return $answer['body'];
	}

	/**
	 * Move the one connection into the past.
	 *
	 * @param int $seconds How far.
	 * @return void
	 */
	private function age( int $seconds ): void {
		$key             = 'plume_key_' . \WP_Application_Passwords::get_user_application_passwords( $this->admin )[0]['uuid'];
		$row             = get_user_meta( $this->admin, $key, true );
		$row['used']    -= $seconds;
		$row['expires'] -= $seconds;
		update_user_meta( $this->admin, $key, $row );
	}

	/**
	 * Serve one request from an app with no cookie, as WordPress would.
	 *
	 * @param string     $method The method.
	 * @param string     $route  The REST route.
	 * @param string     $token  A Bearer token, or ''.
	 * @param array      $form   Form fields.
	 * @param array|null $json   A JSON body instead.
	 * @return array{status: int, body: array, headers: array}
	 */
	private function serve( string $method, string $route, string $token = '', array $form = [], ?array $json = null ): array {
		$_SERVER['REQUEST_METHOD']    = $method;
		$_SERVER['CONTENT_TYPE']      = null === $json ? 'application/x-www-form-urlencoded' : 'application/json';
		$_SERVER['HTTP_AUTHORIZATION'] = '' === $token ? '' : 'Bearer ' . $token;
		$_POST                        = wp_slash( $form );
		$GLOBALS['HTTP_RAW_POST_DATA'] = null === $json ? http_build_query( $form ) : wp_json_encode( $json );
		$GLOBALS['wp']->query_vars['rest_route']        = $route;
		$GLOBALS['wp_rest_application_password_status'] = null;
		$GLOBALS['wp_rest_application_password_uuid']   = null;

		// As at the start of a real request: nobody yet.
		$GLOBALS['current_user'] = null;

		$server               = rest_get_server();
		$server->sent_headers = [];
		$server->serve_request( $route );
		$answer = [
			'status'  => $server->status,
			'body'    => (array) json_decode( $server->sent_body, true ),
			'headers' => $server->sent_headers,
		];

		$_SERVER['HTTP_AUTHORIZATION'] = '';
		wp_set_current_user( $this->admin );

		return $answer;
	}
}
