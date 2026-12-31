<?php
/**
 * Test pages for page-kit.spec.js, built from the example section lists.
 *
 * Run with `wp eval-file`. Prints the ids of the pages on one line. With the argument
 * `clean` it only removes the pages and picture made before.
 *
 * @package Plume\Tests
 */

$admins = get_users( [ 'role' => 'administrator' ] );
if ( ! $admins ) {
	WP_CLI::error( 'This site has no administrator.' );
}
wp_set_current_user( $admins[0]->ID );

foreach ( get_posts(
	[
		'post_type'   => [ 'page', 'attachment' ],
		'post_status' => 'any',
		'numberposts' => -1,
		'meta_key'    => '_plume_page_kit_test',
	]
) as $old ) {
	wp_delete_post( $old->ID, true );
}

if ( 'clean' === ( $args[0] ?? '' ) ) {
	return;
}

// A flat grey picture is enough: the checks are about the words and the layout.
$file    = wp_upload_bits( 'page-kit.png', null, base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkaGBgAAAAhwCBAY2RRwAAAABJRU5ErkJggg==' ) );
$picture = wp_insert_attachment(
	[
		'post_mime_type' => 'image/png',
		'post_title'     => 'Page kit test picture',
		'post_status'    => 'inherit',
	],
	$file['file']
);
update_post_meta( $picture, '_plume_page_kit_test', 1 );

$lists = json_decode( file_get_contents( dirname( __DIR__, 3 ) . '/fixtures/page-kit/every-section.json' ), true );
array_walk_recursive(
	$lists,
	static function ( &$value, $key ) use ( $picture ) {
		$value = 'id' === $key ? $picture : $value;
	}
);

$ids = [];
foreach ( Plume\PageKit\SectionKit::LOOKS as $look ) {
	foreach ( $lists as $name => $list ) {
		$markup = Plume\PageKit\SectionKit::for_look( $look )->page( $list, true );
		if ( is_wp_error( $markup ) ) {
			WP_CLI::error( "{$look} {$name}: " . $markup->get_error_message() );
		}
		$id = wp_insert_post(
			wp_slash(
				[
					'post_type'    => 'page',
					'post_status'  => 'publish',
					'post_title'   => "Page kit {$look} {$name}",
					'post_content' => $markup,
				]
			)
		);
		update_post_meta( $id, '_plume_page_kit_test', 1 );
		$ids[ "{$look} {$name}" ] = $id;
	}
}

echo 'PAGE_KIT_IDS=' . wp_json_encode( $ids ) . "\n";
