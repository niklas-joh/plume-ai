<?php
/**
 * A stand-in for the Plume Pro licence, on the throwaway try-out site only.
 *
 * `site.sh start --pro` copies it beside the relay. The site has stand-in Freemius settings, so
 * the features that ask for a paid licence would otherwise always say no.
 *
 * @package Plume
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_action(
	'plugins_loaded',
	static function () {
		if ( class_exists( \Plume\Pro\SiteSetup\SiteSetup::class ) ) {
			\Plume\Pro\SiteSetup\SiteSetup::check_licence_with( static fn(): bool => true );
		}
		if ( class_exists( \Plume\Pro\SiteWords\SiteWords::class ) ) {
			\Plume\Pro\SiteWords\SiteWords::check_licence_with( static fn(): bool => true );
		}
		if ( class_exists( \Plume\Pro\SiteCheck\SiteCheck::class ) ) {
			\Plume\Pro\SiteCheck\SiteCheck::check_licence_with( static fn(): bool => true );
		}
	},
	20
);
