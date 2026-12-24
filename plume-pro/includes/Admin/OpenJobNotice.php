<?php
/**
 * The warning about a background job that is still open on Plume's service.
 *
 * @package Plume\Pro
 */

declare( strict_types=1 );

namespace Plume\Pro\Admin;

use Plume\Pro\Runs\RunStore;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Tells an administrator, before they change how Plume connects, that an open job would be lost.
 *
 * @since NEXT_VERSION
 */
final class OpenJobNotice {

	/**
	 * Print the warning. Plume AI calls this where the connection can be changed, for administrators only.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function render(): void {
		if ( ! current_user_can( 'manage_options' ) || ! ( new RunStore() )->has_open_job() ) {
			return;
		}

		wp_admin_notice(
			esc_html__( 'A background task is still waiting on Plume\'s service. If Plume uses Claude through WordPress, it cannot collect the result, and the task ends at its normal time limit.', 'plume-pro' ),
			[ 'type' => 'warning' ]
		);
	}
}
