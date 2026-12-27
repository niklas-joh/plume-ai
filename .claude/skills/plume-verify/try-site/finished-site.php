<?php
/**
 * A small finished site: a front page, three more pages in a menu and three pictures, with the
 * contact details and links a real one has. Loaded by install.php for `site.sh start --site`.
 *
 * @package Plume
 */

// A command line script of its own process, so its variables cannot collide with a plugin's.
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals, WordPress.WP.GlobalVariablesOverride

require_once ABSPATH . 'wp-admin/includes/image.php';

/**
 * A picture in the media library, drawn here so that nothing is downloaded.
 *
 * @param string $name  File name without ending.
 * @param string $alt   Description.
 * @param int[]  $color Red, green and blue of the background.
 */
$picture = static function ( string $name, string $alt, array $color ): string {
	$image = imagecreatetruecolor( 1200, 800 );
	imagefill( $image, 0, 0, imagecolorallocate( $image, ...$color ) );
	$crust = imagecolorallocate( $image, 214, 158, 92 );
	foreach ( [ 300, 600, 900 ] as $x ) {
		imagefilledellipse( $image, $x, 480, 260, 170, $crust );
	}
	ob_start();
	imagejpeg( $image, null, 80 );
	$file = wp_upload_bits( $name . '.jpg', null, (string) ob_get_clean() );
	$id   = wp_insert_attachment(
		[
			'post_mime_type' => 'image/jpeg',
			'post_title'     => $alt,
			'post_status'    => 'inherit',
		],
		$file['file'],
		0,
		true
	);
	wp_update_attachment_metadata( $id, wp_generate_attachment_metadata( $id, $file['file'] ) );
	update_post_meta( $id, '_wp_attachment_image_alt', $alt );

	return '<!-- wp:image {"id":' . $id . ',"sizeSlug":"large","linkDestination":"none"} -->'
		. '<figure class="wp-block-image size-large"><img src="' . esc_url( (string) wp_get_attachment_image_url( $id, 'large' ) ) . '" alt="' . esc_attr( $alt ) . '" class="wp-image-' . $id . '"/></figure>'
		. '<!-- /wp:image -->';
};

$heading = static fn( string $text ): string => '<!-- wp:heading --><h2 class="wp-block-heading">' . $text . '</h2><!-- /wp:heading -->';
$text    = static fn( string $words ): string => '<!-- wp:paragraph --><p>' . $words . '</p><!-- /wp:paragraph -->';
$items   = static fn( array $lines ): string => '<!-- wp:list --><ul class="wp-block-list">'
	. implode( '', array_map( static fn( string $line ): string => '<!-- wp:list-item --><li>' . $line . '</li><!-- /wp:list-item -->', $lines ) )
	. '</ul><!-- /wp:list -->';

$pages = [
	'Home'      => $heading( 'Bread and cakes from Mill Lane' )
		. $text( 'We are a family bakery in Hopton. Three generations have baked here since 1962, with long, slow dough and a stone oven. The first loaves come out at half past six in the morning.' )
		. $picture( 'loaves', 'Fresh loaves on the counter', [ 92, 62, 44 ] )
		. $text( 'Order a birthday cake from <a href="/our-cakes/">our cakes</a>, or see <a href="/find-us/">where the shop is</a>.' ),
	'Our cakes' => $heading( 'Cakes to order' )
		. $text( 'We bake celebration cakes to order. Please give us three days notice.' )
		. $items( [ 'Birthday cakes from 32 pounds', 'Carrot cake and lemon drizzle', 'Christmas cake in December' ] )
		. $picture( 'cakes', 'Three iced cakes', [ 120, 88, 112 ] )
		. $text( 'Our flour comes from <a href="https://example.org/stoneground-flour">a stoneground mill</a>. Collect your cake at <a href="/find-us/">the shop</a>.' ),
	'Find us'   => $heading( 'Where to find us' )
		. $text( '14 Mill Lane, Hopton ZZ1 4AB' )
		. $text( 'Phone <a href="tel:01632960112">01632 960 112</a> or write to <a href="mailto:hello@hopperanddaughters.example">hello@hopperanddaughters.example</a>.' )
		. $text( 'Open Tuesday to Saturday, 7am to 4pm.' )
		. '<!-- wp:html --><iframe title="Map of Mill Lane" width="600" height="300" src="https://www.openstreetmap.org/export/embed.html?bbox=0.86,51.14,0.89,51.16"></iframe><!-- /wp:html -->',
	'About'     => $heading( 'Three generations of bread' )
		. $text( 'Rose Hopper opened the shop in 1962. Her daughters run it today, and her granddaughter does the early bake. We know most of our customers by name.' )
		. $picture( 'oven', 'The stone oven at the back of the bakery', [ 70, 76, 84 ] ),
];

$menu = '';
foreach ( array_keys( $pages ) as $order => $title ) {
	$id    = wp_insert_post(
		wp_slash(
			[
				'post_type'    => 'page',
				'post_title'   => $title,
				'post_status'  => 'publish',
				'post_content' => $pages[ $title ],
				'menu_order'   => $order,
			]
		),
		true
	);
	$menu .= '<!-- wp:navigation-link ' . wp_json_encode(
		[
			'label' => $title,
			'type'  => 'page',
			'id'    => $id,
			'url'   => get_permalink( $id ),
			'kind'  => 'post-type',
		]
	) . ' /-->';
	if ( 'Home' === $title ) {
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $id );
	}
}
wp_insert_post(
	wp_slash(
		[
			'post_type'    => 'wp_navigation',
			'post_title'   => 'Menu',
			'post_status'  => 'publish',
			'post_content' => $menu,
		]
	)
);
