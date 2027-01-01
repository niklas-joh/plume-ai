<?php
/**
 * Pictures of Plume Pro in its plugin details window.
 *
 * @package Plume\Pro
 */

declare( strict_types=1 );

namespace Plume\Pro\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Adds a Screenshots tab to WordPress's details window for Plume Pro.
 *
 * The Freemius SDK fills that window from readme.txt, which holds captions but no picture files, so
 * the pictures ship with the plugin.
 *
 * @since NEXT_VERSION
 */
final class DetailsScreenshots {

	/**
	 * Where the pictures are, from the plugin's folder.
	 */
	public const DIR = 'assets/img/screenshots/';

	/**
	 * Hook into the details window.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function register(): void {
		// After the Freemius SDK, which builds the window's content at priority 10.
		add_filter( 'plugins_api', [ self::class, 'add' ], 20, 3 );
	}

	/**
	 * Add the Screenshots tab, straight after the Description.
	 *
	 * @since NEXT_VERSION
	 * @param mixed  $result The plugin information so far: an object, or false.
	 * @param string $action The plugins_api action.
	 * @param mixed  $args   The plugins_api arguments.
	 * @return mixed The same value, or for Plume Pro a copy with the pictures.
	 */
	public static function add( $result, $action, $args ) {
		if ( 'plugin_information' !== $action || ! is_object( $result ) || 'plume-pro' !== ( $args->slug ?? '' ) ) {
			return $result;
		}

		$items = '';
		foreach ( self::pictures() as $file => $caption ) {
			$url    = plugins_url( self::DIR . $file, PLUME_PRO_FILE );
			$items .= sprintf(
				'<li><a href="%1$s"><img src="%1$s" alt="%2$s" /></a><p>%3$s</p></li>',
				esc_url( $url ),
				esc_attr( $caption ),
				esc_html( $caption )
			);
		}

		$sections = (array) ( $result->sections ?? [] );
		unset( $sections['screenshots'] );
		$index = array_search( 'description', array_keys( $sections ), true );
		$after = ( false === $index ) ? count( $sections ) : $index + 1; // Append after last section if no description.

		$result           = clone $result;
		$result->sections = array_slice( $sections, 0, $after, true )
			+ [ 'screenshots' => '<ol>' . $items . '</ol>' ]
			+ array_slice( $sections, $after, null, true );

		return $result;
	}

	/**
	 * The pictures and what each one shows.
	 *
	 * @since NEXT_VERSION
	 * @return array<string, string> File name to caption.
	 */
	public static function pictures(): array {
		return [
			'calendar.webp'            => __( 'See your month on the Calendar, with the posts Plume has drafted marked To review.', 'plume-pro' ),
			'plan-my-week.webp'        => __( 'Plan your week now or overnight, skip a week or pause the plan.', 'plume-pro' ),
			'set-up-your-site.webp'    => __( 'Set up your site: see your homepage in each ready-made design and choose one.', 'plume-pro' ),
			'site-check.webp'          => __( 'Check your site every month for dead links and missing search descriptions.', 'plume-pro' ),
			'change-your-address.webp' => __( 'Change your address once, and check every place it appears.', 'plume-pro' ),
		];
	}
}
