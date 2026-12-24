<?php
/**
 * The monthly credit bar for screens rendered in PHP.
 *
 * @package Plume
 */

declare( strict_types=1 );
namespace Plume\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The same bar as on the usage screen (UsageDashboard.jsx): one colour, red at the limit.
 *
 * @since NEXT_VERSION
 */
final class CreditMeter {

	/**
	 * Print the bar.
	 *
	 * @since NEXT_VERSION
	 * @param int $used  Credits used this month.
	 * @param int $limit Monthly credit limit.
	 * @return void
	 */
	public static function render( int $used, int $limit ): void {
		$used = max( 0, $used );
		// A limit of nothing is used up, and must not divide by zero.
		$percent = $limit > 0 ? min( 100, $used * 100 / $limit ) : 100;

		printf(
			'<progress class="%1$s" max="100" value="%2$s" aria-label="%3$s">%4$s%%</progress>',
			esc_attr( $used >= $limit ? 'plume-progress plume-progress--exhausted' : 'plume-progress' ),
			esc_attr( (string) $percent ),
			esc_attr__( 'Monthly credit usage', 'plume' ),
			esc_html( (string) round( $percent ) )
		);
	}
}
