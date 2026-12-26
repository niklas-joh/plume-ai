<?php
/**
 * Throwaway: show what a connected AI sends back to one Generate SEO. Saves nothing.
 *
 * @package Plume
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$plume_admin = get_users( [ 'role' => 'administrator', 'number' => 1 ] )[0];
wp_set_current_user( $plume_admin->ID );

$plume_post = get_page_by_path( 'about' ) ?: get_page_by_path( 'about-us' );
if ( ! $plume_post ) {
	$plume_post = get_posts( [ 'post_type' => [ 'page', 'post' ], 'post_status' => 'publish', 'numberposts' => 1 ] )[0];
}

echo 'WordPress ' . get_bloginfo( 'version' ) . "\n";
require_once ABSPATH . 'wp-admin/includes/plugin.php';
foreach ( get_plugins() as $plume_file => $plume_data ) {
	if ( is_plugin_active( $plume_file ) ) {
		echo 'Active: ' . $plume_file . ' ' . $plume_data['Version'] . "\n";
	}
}
echo 'Post ' . $plume_post->ID . ' (' . $plume_post->post_type . "), featured image: " . ( has_post_thumbnail( $plume_post ) ? 'yes' : 'no' ) . "\n";
echo 'Plume writes with: ' . ( new \Plume\Providers\ProviderFactory( new \Plume\Settings\ProviderSettings() ) )->make_default()->get_slug() . "\n";

add_action(
	'http_api_debug',
	static function ( $response, $context, $transport, $args, $url ) {
		$host = (string) wp_parse_url( $url, PHP_URL_HOST );
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		if ( is_wp_error( $response ) ) {
			echo "\nHTTP {$host}{$path}: " . $response->get_error_message() . "\n";
			return;
		}
		echo "\nHTTP {$host}{$path}: " . wp_remote_retrieve_response_code( $response ) . "\n";
		if ( str_contains( $host, 'workers.dev' ) || str_contains( $host, 'wordpress.org' ) ) {
			return;
		}
		$sent = json_decode( is_string( $args['body'] ?? null ) ? $args['body'] : '', true );
		if ( is_array( $sent ) ) {
			// Settings only: never the prompt, the image or a header.
			unset( $sent['messages'], $sent['contents'], $sent['input'], $sent['system'], $sent['systemInstruction'], $sent['instructions'] );
			echo 'Sent: ' . substr( (string) wp_json_encode( $sent ), 0, 800 ) . "\n";
		}
		$body = (string) wp_remote_retrieve_body( $response );
		$body = preg_replace( '/"(thoughtSignature|signature|encrypted_content)"\s*:\s*"[^"]{40,}"/', '"$1":"(cut)"', $body );
		$body = preg_replace( '/\b(sk-|AIza)[A-Za-z0-9_\-\*]{6,}/', '(key)', $body );
		echo 'Reply (' . strlen( $body ) . " bytes): " . substr( $body, 0, 6000 ) . "\n";
	},
	10,
	5
);

$plume_result = \Plume\Modules\Seo\SeoModule::generate_for_post( $plume_post->ID, $plume_admin->ID, 'admin_seo', true );

echo "\nResult: ";
echo is_wp_error( $plume_result )
	? $plume_result->get_error_code() . ' | ' . $plume_result->get_error_message() . "\n"
	: wp_json_encode( $plume_result ) . "\n";
