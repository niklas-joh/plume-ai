<?php
/**
 * Temporary: one live page per model through Plume credits on the test site. Removed after the run.
 *
 * Every detail in the request is made up. Settings are put back and nothing is left on the site.
 *
 * @package Plume
 */

use Plume\Content\SaveCheck;
use Plume\Core\Connection;
use Plume\PageMake\PageList;
use Plume\PageMake\PageMaker;
use Plume\Proxy\SiteRegistration;
use Plume\Settings\ProviderSettings;

if ( ! defined( 'ABSPATH' ) ) {
	exit( 1 );
}

$admins = get_users(
	[
		'role'    => 'administrator',
		'number'  => 1,
		'orderby' => 'ID',
	]
);
wp_set_current_user( $admins[0]->ID );

$options = [ Connection::OPTION, 'plume_chat_model', 'plume_default_provider' ];
$before  = [];
foreach ( $options as $name ) {
	$before[ $name ] = get_option( $name, null );
}
register_shutdown_function(
	static function () use ( $before ): void {
		foreach ( $before as $name => $value ) {
			null === $value ? delete_option( $name ) : update_option( $name, $value );
		}
		echo "settings put back\n";
	}
);

printf(
	"[live] route before: %s | provider %s | model %s | WordPress %s | theme %s\n",
	Connection::get(),
	get_option( 'plume_default_provider', '' ),
	get_option( 'plume_chat_model', '' ),
	$GLOBALS['wp_version'], // phpcs:ignore
	get_template()
);
if ( ( new ProviderSettings() )->has_key( 'claude' ) ) {
	echo "[live] stopped before any call: the site has its own Claude key\n";
	exit( 1 );
}
Connection::set( Connection::MANAGED );
update_option( 'plume_default_provider', 'claude' );
$refused = SiteRegistration::ensure_registered();
if ( null !== $refused ) {
	echo '[live] stopped before any call: ' . $refused->get_error_code() . ' ' . $refused->get_error_message() . "\n";
	exit( 1 );
}

$call = static function ( string $method, string $route, array $params = [] ) {
	$request = new WP_REST_Request( $method, $route );
	foreach ( $params as $key => $value ) {
		$request->set_param( $key, $value );
	}
	return rest_do_request( $request );
};

$pack = static function ( string $label, array $data ): void {
	$parts = str_split( base64_encode( gzencode( (string) wp_json_encode( $data ), 9 ) ), 3000 ); // phpcs:ignore
	foreach ( $parts as $i => $part ) {
		printf( "[page:%s:%d/%d]%s\n", $label, $i + 1, count( $parts ), $part );
	}
};

$ask = 'Make me a contact page. We are open Monday to Friday from 9 to 17. People can email us at hello@example.test. Add a short introduction, how quickly we reply, and a closing line that invites people to get in touch.';

foreach ( [ 'S55' => 'claude-sonnet-5-5', 'H55' => 'claude-haiku-5-5' ] as $label => $model ) {
	update_option( 'plume_chat_model', $model );
	$conversation = $call( 'POST', '/plume/v1/conversations', [ 'title' => 'Live page check' ] )->get_data();
	$conv_id      = (int) ( $conversation['id'] ?? 0 );
	$card         = null;
	$message      = $ask;
	for ( $turn = 0; $turn < 2 && null === $card; ++$turn ) {
		$started  = microtime( true );
		$response = $call(
			'POST',
			"/plume/v1/conversations/{$conv_id}/messages",
			[
				'content' => $message,
				'model'   => $model,
			]
		);
		$data     = (array) $response->get_data();
		$card     = $data['page_card'] ?? null;
		printf(
			"[live] %s turn %d | http %d %s | model %s | credits %s | tokens %s in, %s out | tools %s | card %s | %.0f s\n",
			$label,
			$turn + 1,
			$response->get_status(),
			(string) ( $data['code'] ?? '' ),
			(string) ( $data['model'] ?? '' ),
			(string) ( $data['credits'] ?? '' ),
			(string) ( $data['prompt_tokens'] ?? '' ),
			(string) ( $data['completion_tokens'] ?? '' ),
			implode( ',', (array) ( $data['tools_called'] ?? [] ) ),
			null === $card ? 'no' : 'yes',
			microtime( true ) - $started
		);
		echo '[live] ' . $label . ' said: ' . str_replace( "\n", ' ', (string) ( $data['content'] ?? $data['message'] ?? '' ) ) . "\n";
		if ( $response->get_status() >= 300 ) {
			break;
		}
		$message = 'Please go ahead with what you have. I can change it later.';
	}

	if ( null !== $card ) {
		$list = PageList::get( (string) $card['id'] );
		$made = ( new PageMaker() )->make( (string) $card['id'], get_current_user_id() );
		if ( is_wp_error( $made ) ) {
			echo '[live] ' . $label . ' not made: ' . $made->get_error_message() . "\n";
			$pack( $label, [ 'list' => $list ] );
		} else {
			$made_list = PageList::get( (string) $card['id'] );
			$page      = get_post( (int) ( $made_list['post_id'] ?? 0 ) );
			printf( "[live] %s made a %s %s, %d characters\n", $label, $page->post_status, $page->post_type, strlen( $page->post_content ) );
			$pack(
				$label,
				[
					'list'    => $list,
					'title'   => $page->post_title,
					'content' => $page->post_content,
				]
			);
			wp_delete_post( $page->ID, true );
		}
	}
	$call( 'DELETE', "/plume/v1/conversations/{$conv_id}" );
}
