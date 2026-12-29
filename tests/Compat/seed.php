<?php
/**
 * Puts the same content on a try-out site before the compatibility checks look at it.
 *
 * Run by run.mjs, one step per process so that the theme and plugins of the step before are
 * loaded: `php seed.php <wp dir> <site url> setup|theme|pages|activate|content [slugs...]`.
 * The answer is one line of JSON, the last line of the output.
 *
 * @package Plume
 */

// A command line script of its own process, so its variables cannot collide with a plugin's.
// phpcs:disable

[ , $wp_dir, $url, $step ] = $argv;
$slugs                     = array_slice( $argv, 4 );

$_SERVER['HTTP_HOST'] = parse_url( $url, PHP_URL_HOST ) . ':' . parse_url( $url, PHP_URL_PORT );
require $wp_dir . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/plugin.php';
require_once ABSPATH . 'wp-admin/includes/image.php';
wp_set_current_user( 1 );

$out = [];

/**
 * A page or post, published.
 */
$publish = static function ( string $type, string $title, string $content ): int {
	$id = wp_insert_post(
		wp_slash(
			[
				'post_type'    => $type,
				'post_status'  => 'publish',
				'post_title'   => $title,
				'post_content' => $content,
			]
		),
		true
	);
	// A page that was not made must stop the case, not be looked at as some other page.
	if ( is_wp_error( $id ) ) {
		fwrite( STDERR, "Could not publish $title: " . $id->get_error_code() . "\n" );
		exit( 1 );
	}
	return $id;
};

/**
 * The first Contact Form 7 form, or 0.
 */
$first_form = static function (): int {
	$forms = get_posts( [ 'post_type' => 'wpcf7_contact_form', 'numberposts' => 1, 'orderby' => 'ID', 'order' => 'ASC' ] );
	return $forms ? (int) $forms[0]->ID : 0;
};

/**
 * Activate plugins by folder name, noting each version and every refusal.
 */
$activate = static function ( array $slugs ) use ( &$out ): void {
	foreach ( $slugs as $slug ) {
		$found = get_plugins( '/' . $slug );
		if ( ! $found ) {
			$out['errors'][] = "$slug is not there";
			continue;
		}
		$file   = array_key_first( $found );
		$result = activate_plugin( $slug . '/' . $file );
		if ( is_wp_error( $result ) ) {
			$out['errors'][] = $slug . ': ' . $result->get_error_code();
		}
		$out['versions'][ $slug ] = $found[ $file ]['Version'];
	}
};

switch ( $step ) {
	// Once per site, before its database is kept as the starting point of every case.
	case 'setup':
		switch_theme( 'twentytwentyfive' );
		$picture = imagecreatetruecolor( 1200, 900 );
		imagefill( $picture, 0, 0, imagecolorallocate( $picture, 120, 140, 130 ) );
		$file = wp_upload_dir()['path'] . '/compat.png';
		imagepng( $picture, $file );
		$id = wp_insert_attachment( [ 'post_mime_type' => 'image/png', 'post_title' => 'Meadow', 'post_status' => 'inherit' ], $file );
		wp_update_attachment_metadata( $id, wp_generate_attachment_metadata( $id, $file ) );
		update_option( 'compat_picture', $id );
		$activate( $slugs );
		break;

	case 'theme':
		if ( ! wp_get_theme( $slugs[0] )->exists() ) {
			$out['errors'][] = $slugs[0] . ' is not there';
			break;
		}
		switch_theme( $slugs[0] );
		$out['versions'][ $slugs[0] ] = wp_get_theme( $slugs[0] )->get( 'Version' );
		break;

	// One made page per design, and an ordinary page with the same form to tell whose fault it is.
	case 'pages':
		$picture = (int) get_option( 'compat_picture' );
		$lists   = json_decode( file_get_contents( dirname( __DIR__ ) . '/fixtures/page-kit/every-section.json' ), true );
		array_walk_recursive(
			$lists,
			static function ( &$value, $key ) use ( $picture ) {
				if ( 'id' === $key ) {
					$value = $picture;
				}
			}
		);
		$tones    = [ 'soft', 'plain', 'soft', 'plain', 'strong', 'plain', 'soft', 'plain', 'soft', 'plain', 'accent' ];
		$sections = [];
		foreach ( $lists['all-plain']['sections'] as $i => $plain ) {
			$sections[] = $lists[ 'all-' . $tones[ $i % count( $tones ) ] ]['sections'][ $i ] ?? $plain;
		}
		$form = $first_form();
		if ( $form ) {
			array_splice( $sections, 9, 0, [ [ 'type' => 'form', 'tone' => 'soft', 'title' => 'Write to us', 'text' => 'We answer within a day.', 'form' => $form ] ] );
		}
		$out['hero']     = $sections[0]['title'];
		$out['sections'] = array_values( array_unique( array_filter( array_column( $sections, 'title' ) ) ) );
		$out['form']     = (bool) $form;
		$out['pages']    = [];
		foreach ( \Plume\PageMake\PageLooks::ids() as $look ) {
			$title = "Compat $look";
			$list  = \Plume\PageMake\PageList::add( 1, $title, $sections, [] );
			$made  = ( new \Plume\PageMake\PageMaker() )->make( $list, 1, $look );
			if ( is_wp_error( $made ) ) {
				$out['refused'][ $look ] = $made->get_error_code();
				continue;
			}
			parse_str( (string) parse_url( $made['edit_url'], PHP_URL_QUERY ), $query );
			wp_publish_post( (int) $query['post'] );
			$out['pages'][ $look ] = [ 'id' => (int) $query['post'], 'title' => $title ];
		}
		// With a link in its words, as the made pages have, so the theme's own link style shows here too.
		$content = '<!-- wp:paragraph --><p>Ordinary page. See <a href="/visit">our visit page</a> for more.</p><!-- /wp:paragraph -->';
		if ( $form ) {
			$content .= "<!-- wp:shortcode -->[contact-form-7 id=\"$form\"]<!-- /wp:shortcode -->";
		}
		$out['control'] = [ 'id' => $publish( 'page', 'Control', $content ), 'title' => 'Control' ];
		break;

	case 'activate':
		$activate( $slugs );
		break;

	// Content that needs the activated plugins loaded.
	case 'content':
		if ( defined( 'RANK_MATH_VERSION' ) ) {
			// Rank Math prints nothing until its set-up is done.
			update_option( 'rank_math_is_configured', 1 );
			update_option( 'rank_math_registration_skip', 1 );
		}
		$seo = [ 'meta_title' => 'PlumeSeoTitle here', 'og_description' => 'PlumeSeoDescription here' ];

		$out['post'] = $publish( 'post', 'Plain title', 'Body text.' );
		\Plume\Modules\Seo\SeoModule::apply_for_post( $out['post'], $seo, 1 );

		$form = $first_form();
		if ( defined( 'WPCF7_VERSION' ) && $form ) {
			$out['form_page'] = $publish( 'page', 'Form page', "<!-- wp:shortcode -->[contact-form-7 id=\"$form\"]<!-- /wp:shortcode -->" );
		}

		if ( defined( 'ELEMENTOR_VERSION' ) ) {
			$id   = $publish( 'page', 'Built page', '<p>Fallback words</p>' );
			$data = '[{"id":"c0a1","elType":"container","settings":{},"elements":[{"id":"c0a2","elType":"widget","widgetType":"heading","settings":{"title":"Words from Elementor"},"elements":[]}]}]';
			update_post_meta( $id, '_elementor_edit_mode', 'builder' );
			update_post_meta( $id, '_elementor_template_type', 'wp-page' );
			update_post_meta( $id, '_elementor_version', ELEMENTOR_VERSION );
			update_post_meta( $id, '_elementor_data', wp_slash( $data ) );
			$before = [ get_post_field( 'post_content', $id ), get_post_meta( $id, '_elementor_data', true ) ];
			\Plume\Modules\Seo\SeoModule::apply_for_post( $id, $seo, 1 );
			clean_post_cache( $id );
			$out['built_page']    = $id;
			$out['built_changed'] = [ get_post_field( 'post_content', $id ), get_post_meta( $id, '_elementor_data', true ) ] !== $before;

			// A second page with a change from chat waiting on it, which the browser then shows,
			// publishes and puts back. A released version without the classes is not asked to.
			if ( class_exists( '\Plume\PageEdit\ElementorCopy' ) ) {
				$id = $publish( 'page', 'Changed page', '' );
				update_post_meta( $id, '_elementor_edit_mode', 'builder' );
				update_post_meta( $id, '_elementor_template_type', 'wp-page' );
				update_post_meta( $id, '_elementor_version', ELEMENTOR_VERSION );
				update_post_meta( $id, '_elementor_page_settings', [ 'hide_title' => 'yes' ] );
				update_post_meta( $id, '_elementor_data', wp_slash( $data ) );
				$out['change_page'] = $id;
				$out['change']      = \Plume\PageEdit\KeptChange::keep(
					1,
					$id,
					[
						'fingerprint' => \Plume\PageEdit\ElementorPage::fingerprint( $id ),
						'answer'      => '',
						'lines'       => [
							[
								'id'      => 'c0a2',
								'field'   => 'title',
								'new'     => 'Words changed by Plume',
								'label'   => 'Heading',
								'after'   => 'Words changed by Plume',
								'added'   => [],
								'removed' => [],
								'off'     => false,
							],
						],
					],
					DAY_IN_SECONDS
				);
			}
		}
		break;

	default:
		fwrite( STDERR, "Unknown step: $step\n" );
		exit( 2 );
}

echo "\n" . wp_json_encode( $out );
