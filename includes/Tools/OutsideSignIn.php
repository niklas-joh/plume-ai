<?php
/**
 * Signing an app in through the site, for apps that cannot hold a password.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Tools;

use Plume\Core\RestApi;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The OAuth that Claude on the web and phone asks for, and nothing more: it finds these
 * addresses from a 401, registers, sends the person to the Allow screen, and swaps the code
 * there for tokens. A token signs its person in on Plume's MCP address only.
 *
 * Nothing here exists while the site's switch is off.
 *
 * @since NEXT_VERSION
 */
final class OutsideSignIn {

	/**
	 * The Allow screen's page.
	 *
	 * @since NEXT_VERSION
	 */
	public const PAGE = 'plume-allow';

	/**
	 * The only place a code is ever sent: the address Claude's own apps use.
	 *
	 * @since NEXT_VERSION
	 */
	public const REDIRECT = 'https://claude.ai/api/mcp/auth_callback';

	/**
	 * The one client there is. It is public, and has no secret.
	 *
	 * @since NEXT_VERSION
	 */
	public const CLIENT = 'plume-claude';

	/**
	 * The REST namespace of the sign-in routes, and so the issuer.
	 */
	private const SPACE = 'plume-mcp';

	/**
	 * Why the Allow screen cannot be shown, once the request has been read.
	 *
	 * @var string
	 */
	private static string $problem = '';

	/**
	 * Hook the routes, the Allow screen and the sign-in.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function register_hooks(): void {
		OutsideKeys::register_hooks();
		\add_action( 'rest_api_init', [ self::class, 'register_routes' ] );
		\add_action( 'init', [ self::class, 'serve_well_known' ], 99 );
		\add_action( 'admin_menu', [ self::class, 'add_page' ] );
		\add_filter( 'determine_current_user', [ self::class, 'sign_in' ], 20 );
		\add_filter( 'rest_pre_dispatch', [ self::class, 'overlook_other_tokens' ], 20 );
		\add_filter( 'rest_post_dispatch', [ self::class, 'point_to_sign_in' ], 10, 3 );
	}

	/**
	 * Whether this site can offer sign-in at all. Claude needs HTTPS addresses under `/wp-json/`.
	 *
	 * @since NEXT_VERSION
	 * @return bool
	 */
	public static function supported(): bool {
		return OutsideServer::is_ready()
			&& '' !== (string) \get_option( 'permalink_structure' )
			&& \wp_is_application_passwords_available();
	}

	/**
	 * Whether it is offered now.
	 *
	 * @since NEXT_VERSION
	 * @return bool
	 */
	public static function available(): bool {
		return OutsideServer::is_on() && self::supported();
	}

	/**
	 * Registration, tokens and the two discovery documents.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function register_routes(): void {
		if ( ! self::available() ) {
			return;
		}

		// Open to anyone, as OAuth has it: none of them tells or changes anything of the site's
		// without a code or token.
		$routes = [
			'/oauth-protected-resource'          => [ 'GET', 'resource_metadata' ],
			'/\.well-known/openid-configuration' => [ 'GET', 'server_metadata' ],
			'/keys'                              => [ 'GET', 'key_set' ],
			'/register'                          => [ 'POST', 'register_client' ],
			'/token'                             => [ 'POST', 'token' ],
		];
		foreach ( $routes as $route => [ $method, $callback ] ) {
			RestApi::register(
				$route,
				'__return_true',
				[
					'methods'  => $method,
					'callback' => [ self::class, $callback ],
				],
				self::SPACE
			);
		}
	}

	/**
	 * What the MCP address is, and who signs people in to it (RFC 9728).
	 *
	 * @since NEXT_VERSION
	 * @return array<string, mixed>
	 */
	public static function resource_metadata(): array {
		return [
			'resource'                 => \rest_url( OutsideServer::ROUTE ),
			'authorization_servers'    => [ self::issuer() ],
			'bearer_methods_supported' => [ 'header' ],
			'resource_name'            => 'Plume',
		];
	}

	/**
	 * Where to register, allow and swap codes (RFC 8414).
	 *
	 * @since NEXT_VERSION
	 * @return array<string, mixed>
	 */
	public static function server_metadata(): array {
		return [
			'issuer'                                => self::issuer(),
			'authorization_endpoint'                => \admin_url( 'admin.php?page=' . self::PAGE ),
			'token_endpoint'                        => \rest_url( self::SPACE . '/token' ),
			'registration_endpoint'                 => \rest_url( self::SPACE . '/register' ),
			'response_types_supported'              => [ 'code' ],
			'grant_types_supported'                 => [ 'authorization_code', 'refresh_token' ],
			'code_challenge_methods_supported'      => [ 'S256' ],
			'token_endpoint_auth_methods_supported' => [ 'none' ],
			'authorization_response_iss_parameter_supported' => true,
			// On a subfolder site an app finds this only where OpenID puts it, and then expects
			// OpenID's fields. No ID token is ever issued, so the key set is empty.
			'jwks_uri'                              => \rest_url( self::SPACE . '/keys' ),
			'subject_types_supported'               => [ 'public' ],
			'id_token_signing_alg_values_supported' => [ 'RS256' ],
		];
	}

	/**
	 * The signing keys OpenID discovery has to name. There are none.
	 *
	 * @since NEXT_VERSION
	 * @return array{keys: array{}}
	 */
	public static function key_set(): array {
		return [ 'keys' => [] ];
	}

	/**
	 * The server metadata for the address RFC 8414 puts at the root of the domain.
	 *
	 * @since NEXT_VERSION
	 * @param string $path The path asked for.
	 * @return array<string, mixed>|null Null for any other path.
	 */
	public static function metadata_at( string $path ): ?array {
		$wanted = '/.well-known/oauth-authorization-server' . (string) \wp_parse_url( self::issuer(), PHP_URL_PATH );

		return \untrailingslashit( $path ) === $wanted && self::available() ? self::server_metadata() : null;
	}

	/**
	 * Answer that address, which is outside the REST API.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function serve_well_known(): void {
		$uri  = isset( $_SERVER['REQUEST_URI'] ) ? \esc_url_raw( \wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
		$data = \str_starts_with( $uri, '/.well-known/' ) ? self::metadata_at( (string) \wp_parse_url( $uri, PHP_URL_PATH ) ) : null;
		if ( null !== $data ) {
			\wp_send_json( $data );
		}
	}

	/**
	 * Register the app (RFC 7591). There is nothing to keep: every registration is the same
	 * public client, and only Claude's address is accepted.
	 *
	 * @since NEXT_VERSION
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public static function register_client( \WP_REST_Request $request ): \WP_REST_Response {
		$asked = (array) ( $request->get_json_params()['redirect_uris'] ?? [] );
		if ( [ self::REDIRECT ] !== \array_values( $asked ) ) {
			return self::error( 'invalid_redirect_uri', \__( 'Only Claude on the web, desktop and phone can sign in this way. Apps on your computer connect with an application password.', 'plume' ) );
		}

		return new \WP_REST_Response(
			[
				'client_id'                  => self::CLIENT,
				'client_name'                => 'Claude',
				'redirect_uris'              => [ self::REDIRECT ],
				'grant_types'                => [ 'authorization_code', 'refresh_token' ],
				'response_types'             => [ 'code' ],
				'token_endpoint_auth_method' => 'none',
			],
			201
		);
	}

	/**
	 * Swap a code or a refresh token for tokens. The fields are read from the body only.
	 *
	 * @since NEXT_VERSION
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public static function token( \WP_REST_Request $request ): \WP_REST_Response {
		$body  = $request->get_body_params();
		$field = static function ( string $name ) use ( $body ): string {
			return \is_string( $body[ $name ] ?? null ) ? $body[ $name ] : '';
		};

		if ( self::CLIENT !== $field( 'client_id' ) ) {
			return self::error( 'invalid_client' );
		}
		if ( ! self::is_this_server( $field( 'resource' ) ) ) {
			return self::error( 'invalid_target' );
		}

		switch ( $field( 'grant_type' ) ) {
			case 'authorization_code':
				$tokens = OutsideKeys::exchange( $field( 'code' ), $field( 'code_verifier' ), $field( 'redirect_uri' ) );
				break;
			case 'refresh_token':
				$tokens = OutsideKeys::refresh( $field( 'refresh_token' ) );
				break;
			default:
				return self::error( 'unsupported_grant_type' );
		}

		if ( null === $tokens ) {
			return self::error( 'invalid_grant' );
		}

		$response = new \WP_REST_Response( $tokens );
		$response->header( 'Cache-Control', 'no-store' );

		return $response;
	}

	/**
	 * Sign in the person behind a token, on Plume's MCP address and nowhere else.
	 *
	 * The address is the one the whole request came in on, not a route inside it: a batch can
	 * hold a request for this one followed by one for any other.
	 *
	 * @since NEXT_VERSION
	 * @param int|false $user_id Who is signed in so far.
	 * @return int|false
	 */
	public static function sign_in( $user_id ) {
		if ( ! empty( $user_id ) ) {
			return $user_id;
		}

		$token = self::bearer();
		if ( '' === $token ) {
			return $user_id;
		}

		// As WordPress decides it for application passwords.
		$is_api = ( \defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) || ( \defined( 'REST_REQUEST' ) && REST_REQUEST );
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress's own filter.
		if ( ! \apply_filters( 'application_password_is_api_request', $is_api ) ) {
			return $user_id;
		}

		if ( ! self::asked_for_mcp() ) {
			return $user_id;
		}

		$found = OutsideKeys::user_for( $token );

		return $found ? $found : $user_id;
	}

	/**
	 * JWT sign-in plugins take every Bearer header for one of theirs and refuse the request
	 * when it is not. On the MCP address a Plume token is Plume's to judge: one that counts
	 * has signed its person in, and any other meets the ordinary 401.
	 *
	 * @since NEXT_VERSION
	 * @param mixed $result What answers the request instead of its route, if anything.
	 * @return mixed
	 */
	public static function overlook_other_tokens( $result ) {
		$theirs = \is_wp_error( $result ) && \str_starts_with( (string) $result->get_error_code(), 'jwt_auth_' );

		return $theirs && '' !== self::bearer() && self::asked_for_mcp() && self::available() ? null : $result;
	}

	/**
	 * Tell an app that was refused where to sign in.
	 *
	 * @since NEXT_VERSION
	 * @param \WP_HTTP_Response $response The response.
	 * @param \WP_REST_Server   $server   The server.
	 * @param \WP_REST_Request  $request  The request.
	 * @return \WP_HTTP_Response
	 */
	public static function point_to_sign_in( $response, $server, $request ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- Fixed signature of the filter.
		if ( 401 === $response->get_status() && self::is_mcp_route( (string) $request->get_route() ) && self::available() ) {
			$response->header( 'WWW-Authenticate', 'Bearer resource_metadata="' . \esc_url_raw( \rest_url( self::SPACE . '/oauth-protected-resource' ) ) . '"' );
			$response->header( 'Cache-Control', 'no-store' );
		}

		return $response;
	}

	/**
	 * The Allow screen, a page with no menu item.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function add_page(): void {
		$hook = \add_submenu_page( '', \__( 'Connect Claude', 'plume' ), '', 'edit_posts', self::PAGE, [ self::class, 'render' ] );
		if ( $hook ) {
			\add_action( 'load-' . $hook, [ self::class, 'read_request' ] );
		}
	}

	/**
	 * Check what the app asked and, once the person has answered, send them back to it.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function read_request(): void {
		// A page with no menu item has no title of its own.
		$GLOBALS['title'] = \__( 'Connect Claude', 'plume' ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

		$answered = isset( $_SERVER['REQUEST_METHOD'] ) && 'POST' === $_SERVER['REQUEST_METHOD'];
		if ( $answered ) {
			\check_admin_referer( self::PAGE );
		}

		$asked         = self::asked();
		self::$problem = self::problem( $asked );
		if ( $answered && '' === self::$problem ) {
			// To Claude's own address, which `problem()` has matched exactly.
			\wp_redirect( self::answer( $asked, isset( $_POST['allow'] ) ) ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect
			exit;
		}
	}

	/**
	 * Show the question.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function render(): void {
		$site = \wp_specialchars_decode( (string) \get_bloginfo( 'name' ), ENT_QUOTES );
		?>
		<div class="wrap">
		<?php if ( '' !== self::$problem ) : ?>
			<h1><?php \esc_html_e( 'Connect Claude', 'plume' ); ?></h1>
			<p><?php echo \esc_html( self::$problem ); ?></p>
		<?php else : ?>
			<?php /* translators: %s: the site's name. */ ?>
			<h1><?php echo \esc_html( \sprintf( \__( 'Connect Claude to %s', 'plume' ), $site ) ); ?></h1>
			<p>
				<?php
				/* translators: %s: the person's name. */
				echo \esc_html( \sprintf( \__( 'Claude will read this site and suggest changes as %s. What it reads, including drafts you can see, goes to Anthropic.', 'plume' ), \wp_get_current_user()->display_name ) );
				?>
			</p>
			<p><strong><?php \esc_html_e( 'Only allow this if you just started it in Claude.', 'plume' ); ?></strong></p>
			<form method="post">
				<?php
				\wp_nonce_field( self::PAGE );
				foreach ( self::asked() as $name => $value ) {
					// esc_textarea() also encodes what looks encoded already, so `state` comes back as it went.
					\printf( '<input type="hidden" name="%s" value="%s">', \esc_attr( $name ), \esc_textarea( $value ) );
				}
				\submit_button( \__( 'Allow', 'plume' ), 'primary', 'allow', false );
				echo ' ';
				\submit_button( \__( 'Cancel', 'plume' ), 'secondary', 'cancel', false );
				?>
			</form>
			<?php /* translators: %s: a web address, such as claude.ai. */ ?>
			<p class="description"><?php echo \esc_html( \sprintf( \__( 'You will go back to %s.', 'plume' ), (string) \wp_parse_url( self::REDIRECT, PHP_URL_HOST ) ) ); ?></p>
		<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Why a request cannot be allowed, or '' when it can.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, string> $asked What the app asked.
	 * @return string
	 */
	public static function problem( array $asked ): string {
		if ( ! OutsideServer::is_on() ) {
			return \__( 'This site does not let Claude sign in. An administrator can switch it on under Plume AI, Settings, Features.', 'plume' );
		}
		if ( ! self::supported() ) {
			return \__( 'This site cannot let Claude sign in. It needs HTTPS, application passwords, permalinks not set to Plain and WordPress’s MCP plugin.', 'plume' );
		}
		if ( ! OutsideKeys::may_connect( \get_current_user_id() ) ) {
			return \__( 'Your account may not connect apps to Plume on this site.', 'plume' );
		}
		if ( self::REDIRECT !== $asked['redirect_uri'] || self::CLIENT !== $asked['client_id']
			|| 'code' !== $asked['response_type'] || 'S256' !== $asked['code_challenge_method']
			|| ! \preg_match( '/^[A-Za-z0-9_-]{43}$/D', $asked['code_challenge'] )
			|| ! \preg_match( '/^[\x20-\x7E]{0,2000}$/D', $asked['state'] )
			|| ! self::is_this_server( $asked['resource'] ) ) {
			return \__( 'This link is not complete. Start again from Claude.', 'plume' );
		}

		return '';
	}

	/**
	 * Where to send the person with their answer. Call only when `problem()` found none.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, string> $asked What the app asked.
	 * @param bool                  $allow Whether they pressed Allow.
	 * @return string
	 */
	public static function answer( array $asked, bool $allow ): string {
		$back = $allow
			? [ 'code' => OutsideKeys::code( \get_current_user_id(), $asked['code_challenge'] ) ]
			: [ 'error' => 'access_denied' ];
		if ( '' !== $asked['state'] ) {
			$back['state'] = $asked['state'];
		}
		$back['iss'] = self::issuer();

		return \add_query_arg( \array_map( 'rawurlencode', $back ), self::REDIRECT );
	}

	/**
	 * What the app asked, from the address or the form.
	 *
	 * The values are compared exactly, and `state` goes back exactly as it came, so they are
	 * not rewritten here: `problem()` checks each and the screen escapes them.
	 *
	 * @return array<string, string>
	 */
	private static function asked(): array {
		$asked = [];
		// phpcs:disable WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		foreach ( [ 'response_type', 'client_id', 'redirect_uri', 'code_challenge', 'code_challenge_method', 'state', 'resource' ] as $name ) {
			$value          = $_POST[ $name ] ?? $_GET[ $name ] ?? '';
			$asked[ $name ] = \is_string( $value ) ? \wp_unslash( $value ) : '';
		}
		// phpcs:enable

		return $asked;
	}

	/**
	 * Whether a `resource` value means this site's MCP address, or was left out.
	 *
	 * @param string $resource_url The value.
	 * @return bool
	 */
	private static function is_this_server( string $resource_url ): bool {
		return '' === $resource_url || 0 === \strcasecmp( \untrailingslashit( $resource_url ), \rest_url( OutsideServer::ROUTE ) );
	}

	/**
	 * Whether a REST route is the MCP address. WordPress matches routes without regard to case.
	 *
	 * @param string $route The route.
	 * @return bool
	 */
	private static function is_mcp_route( string $route ): bool {
		return '/' . OutsideServer::ROUTE === \strtolower( \untrailingslashit( $route ) );
	}

	/**
	 * Whether the address the whole request came in on is the MCP address.
	 *
	 * @return bool
	 */
	private static function asked_for_mcp(): bool {
		$route = $GLOBALS['wp']->query_vars['rest_route'] ?? null;

		return \is_string( $route ) && self::is_mcp_route( $route );
	}

	/**
	 * The name the sign-in goes by.
	 *
	 * @return string
	 */
	private static function issuer(): string {
		return \untrailingslashit( \rest_url( self::SPACE ) );
	}

	/**
	 * The Bearer token sent with this request, or ''.
	 *
	 * @return string
	 */
	private static function bearer(): string {
		foreach ( [ 'HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION' ] as $key ) {
			$header = isset( $_SERVER[ $key ] ) ? \sanitize_text_field( \wp_unslash( $_SERVER[ $key ] ) ) : '';
			if ( \preg_match( '/^Bearer\s+(pa\.\S+)$/i', $header, $match ) ) {
				return $match[1];
			}
		}

		return '';
	}

	/**
	 * An error as OAuth words it.
	 *
	 * @param string $code        The OAuth error code.
	 * @param string $description What a person needs to know, if anything.
	 * @return \WP_REST_Response
	 */
	private static function error( string $code, string $description = '' ): \WP_REST_Response {
		$data = [ 'error' => $code ];
		if ( '' !== $description ) {
			$data['error_description'] = $description;
		}
		$response = new \WP_REST_Response( $data, 400 );
		$response->header( 'Cache-Control', 'no-store' );

		return $response;
	}
}
