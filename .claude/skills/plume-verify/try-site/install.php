<?php
/**
 * Install the try-out site and give it the kind of content a real site has.
 *
 * Run by `site.sh start`. Arguments: the WordPress folder, the site address, "pro" or "free",
 * "real" for a site on Claude connected in WordPress, and "empty" for a new site with no pages of
 * its own, only what WordPress itself adds, or "site" for a small finished site instead of the
 * seeded pages, or "elementor" for that finished site with its front page made with Elementor.
 *
 * @package Plume
 */

// A command line script of its own process, so its variables cannot collide with a plugin's.
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals, WordPress.WP.GlobalVariablesOverride

[ , $wp_dir, $url, $edition, $real, $content_kind ] = $argv;

define( 'WP_INSTALLING', true );
$_SERVER['HTTP_HOST'] = (string) parse_url( $url, PHP_URL_HOST ) . ':' . parse_url( $url, PHP_URL_PORT ); // phpcs:ignore
require $wp_dir . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/upgrade.php';
require_once ABSPATH . 'wp-admin/includes/plugin.php';

if ( is_blog_installed() ) {
	exit( 0 );
}

wp_install( 'Hopper and Daughters Bakery', 'admin', 'admin@example.com', false, '', 'password' );
update_option( 'permalink_structure', '/%postname%/' );
update_option( 'show_avatars', 0 ); // The avatar host is unreachable and stalls screenshots.
wp_set_current_user( 1 );

$plugins = 'pro' === $edition ? [ 'plume/plume.php', 'plume-pro/plume-pro.php' ] : [ 'plume/plume.php' ];
foreach ( $plugins as $plugin ) {
	$result = activate_plugin( $plugin );
	if ( is_wp_error( $result ) ) {
		fwrite( STDERR, $plugin . ': ' . $result->get_error_message() . "\n" ); // phpcs:ignore
		exit( 1 );
	}
}

// Past the first-run card, on Plume credits, with a token the stand-in never checks.
update_option( 'plume_connection', 'managed' );
update_option( 'plume_site_token', 'try-site-token' );
update_option( \Plume\Proxy\SiteRegistration::OPTION_SECRET, 'try-site-secret' );
// Signed, or a paid plan reads as free.
\Plume\Tiers\TierManager::set_site_tier( 'pro' === $edition ? 'pro_managed' : 'free' );
delete_transient( '_plume_activation_redirect' );

// The real AI is Claude connected in WordPress, so no Plume service or credits are involved.
if ( 'real' === $real ) {
	update_option( 'plume_default_provider', 'claude' );
	update_option( 'plume_chat_model', \Plume\Providers\WordPressAi\ModelChoice::MODELS['claude'][0] );
	\Plume\Core\Connection::set( \Plume\Core\Connection::CONNECTED );
}

// Keep the editor's welcome window out of the screenshots.
global $wpdb;
update_user_meta(
	1,
	$wpdb->prefix . 'persisted_preferences',
	[
		'core/edit-post' => [ 'welcomeGuide' => false ],
		'core'           => [ 'welcomeGuide' => false ],
		'_modified'      => gmdate( 'c' ),
	]
);

// The set-up of a new site only offers itself where there is nothing to overwrite.
if ( 'empty' === $content_kind ) {
	exit( 0 );
}

// A finished site, for the set-up that gives one a new look. It replaces the seeded pages.
if ( 'site' === $content_kind || 'elementor' === $content_kind ) {
	require __DIR__ . '/finished-site.php';
	if ( 'elementor' === $content_kind ) {
		require __DIR__ . '/elementor-site.php';
	}
	exit( 0 );
}

/**
 * One full-width section, with a background on every other one, as real pages often have.
 *
 * @param string $heading Section heading.
 * @param string $text    Section text.
 * @param bool   $tinted  Whether the section has its own background.
 */
$section = static function ( string $heading, string $text, bool $tinted ): string {
	$colour = $tinted ? ',"backgroundColor":"accent-5"' : '';
	$class  = $tinted ? ' has-accent-5-background-color has-background' : '';
	return '<!-- wp:group {"align":"full"' . $colour . ',"style":{"spacing":{"padding":{"top":"var:preset|spacing|50","bottom":"var:preset|spacing|50"}}},"layout":{"type":"constrained"}} -->'
		. '<div class="wp-block-group alignfull' . $class . '" style="padding-top:var(--wp--preset--spacing--50);padding-bottom:var(--wp--preset--spacing--50)">'
		. '<!-- wp:heading --><h2 class="wp-block-heading">' . $heading . '</h2><!-- /wp:heading -->'
		. '<!-- wp:paragraph --><p>' . $text . '</p><!-- /wp:paragraph --></div><!-- /wp:group -->';
};

$about = $section( 'Three generations of bread', 'We have baked on Mill Lane since 1962. Call us on 01632 960 112.', false )
	. $section( 'How we bake', 'Long, slow dough and a stone oven. The first loaves come out at 6.30.', true )
	. $section( 'Where to find us', 'Open Tuesday to Saturday. <a href="/contact/">Get in touch</a>.', false );

$pages = [
	[ 'About us', 'publish', $about ],
	[ 'Our cakes', 'publish', $section( 'Cakes to order', 'Birthday cakes from 32 pounds, three days notice.', false ) ],
	[ 'Christmas orders', 'draft', $section( 'Order by 18 December', 'Panettone, stollen and mince pies.', true ) ],
];
foreach ( $pages as [ $title, $status, $content ] ) {
	wp_insert_post(
		wp_slash(
			[
				'post_type'    => 'page',
				'post_title'   => $title,
				'post_status'  => $status,
				'post_content' => $content,
			]
		)
	);
}
