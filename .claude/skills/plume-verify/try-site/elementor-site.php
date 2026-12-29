<?php
/**
 * Make the finished site's front page one built with Elementor, using its pictures. Loaded by
 * install.php for `site.sh start --elementor`, after finished-site.php.
 *
 * @package Plume
 */

// A command line script of its own process, so its variables cannot collide with a plugin's.
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals, WordPress.WP.GlobalVariablesOverride

$result = activate_plugin( 'elementor/elementor.php' );
if ( is_wp_error( $result ) ) {
	fwrite( STDERR, 'Elementor: ' . $result->get_error_message() . "\n" ); // phpcs:ignore
	exit( 1 );
}
// No welcome screen or notices in the way.
delete_transient( 'elementor_activation_redirect' );
update_option( 'elementor_onboarded', true );
update_option( 'elementor_tracker_notice', '1' );
update_option( 'elementor_experiment-container', 'active' );

$loaves = get_posts(
	[
		'post_type' => 'attachment',
		'title'     => 'Fresh loaves on the counter',
	]
)[0];

$widget  = static fn( string $id, string $type, array $settings ): array => [
	'id'         => $id,
	'elType'     => 'widget',
	'widgetType' => $type,
	'settings'   => $settings,
	'elements'   => [],
];
$section = static fn( string $id, array $widgets ): array => [
	'id'       => $id,
	'elType'   => 'container',
	'settings' => [],
	'elements' => $widgets,
];
$data    = [
	$section(
		'f100001',
		[
			$widget(
				'f200001',
				'heading',
				[
					'title'       => 'Bread and cakes from Mill Lane',
					'header_size' => 'h1',
				]
			),
			$widget( 'f200002', 'text-editor', [ 'editor' => '<p>We are a family bakery in Hopton. Three generations have baked here since 1962, with long, slow dough and a stone oven.</p>' ] ),
			$widget(
				'f200003',
				'image',
				[
					'image'      => [
						'id'  => $loaves->ID,
						'url' => wp_get_attachment_url( $loaves->ID ),
					],
					'image_size' => 'large',
				]
			),
			$widget(
				'f200004',
				'button',
				[
					'text' => 'See our cakes',
					'link' => [ 'url' => '/our-cakes/' ],
				]
			),
		]
	),
	$section(
		'f100002',
		[
			$widget( 'f200005', 'heading', [ 'title' => 'Come and see us' ] ),
			$widget(
				'f200006',
				'icon-list',
				[
					'icon_list' => [
						[
							'_id'  => 'f300001',
							'text' => 'Open Tuesday to Saturday, 7am to 4pm',
						],
						[
							'_id'  => 'f300002',
							'text' => '14 Mill Lane, Hopton ZZ1 4AB',
						],
					],
				]
			),
		]
	),
	// Code, which the chat leaves alone and has to say so.
	$section(
		'f100003',
		[ $widget( 'f200007', 'html', [ 'html' => '<form><p>Order form</p><input type="text" aria-label="Your name"></form>' ] ) ]
	),
];

$front = (int) get_option( 'page_on_front' );
// Elementor keeps the page's words here too, which is what the chat reads.
wp_update_post(
	[
		'ID'           => $front,
		'post_content' => '<h1>Bread and cakes from Mill Lane</h1><p>We are a family bakery in Hopton. Three generations have baked here since 1962, with long, slow dough and a stone oven.</p><p><a href="/our-cakes/">See our cakes</a></p><h2>Come and see us</h2><ul><li>Open Tuesday to Saturday, 7am to 4pm</li><li>14 Mill Lane, Hopton ZZ1 4AB</li></ul>',
	]
);
update_post_meta( $front, '_elementor_edit_mode', 'builder' );
update_post_meta( $front, '_elementor_template_type', 'wp-page' );
update_post_meta( $front, '_elementor_version', ELEMENTOR_VERSION );
update_post_meta( $front, '_elementor_data', wp_slash( (string) wp_json_encode( $data ) ) );
