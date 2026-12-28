<?php
/**
 * The rules every line about Plume Pro in chat shares.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A line is for somebody who may manage the site, without Plume Pro, until they close it for good.
 *
 * @since NEXT_VERSION
 */
final class ProLine {

	/**
	 * Where a line leads.
	 *
	 * @since NEXT_VERSION
	 * @param string $closed_meta User meta saying that this person has closed this line.
	 * @return string '' when the line is not shown.
	 */
	public static function url( string $closed_meta ): string {
		if ( ! \current_user_can( 'manage_options' ) || LicencePanel::pro_is_active() || \get_user_meta( \get_current_user_id(), $closed_meta, true ) ) {
			return '';
		}

		return AdminMenu::plan_url() . '#plume-plan';
	}

	/**
	 * Close a line for this person, for good.
	 *
	 * @since NEXT_VERSION
	 * @param string $closed_meta The line's user meta.
	 * @return \WP_REST_Response
	 */
	public static function close( string $closed_meta ): \WP_REST_Response {
		\update_user_meta( \get_current_user_id(), $closed_meta, '1' );

		return new \WP_REST_Response( [ 'closed' => true ] );
	}
}
