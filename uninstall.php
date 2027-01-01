<?php
/**
 * Runs when the plugin is deleted via the WordPress admin to remove all plugin data.
 *
 * @package Plume
 */

declare( strict_types=1 );

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

global $wpdb;

/*
 * Removes Plume AI's data from the current site. A closure, so no global function is declared.
 */
$plume_uninstall_site = static function (): void {
	global $wpdb;

	// Drop custom tables — table identifiers cannot be bound via prepare(); $wpdb->prefix is trusted.
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}plume_conversations" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.NotPrepared
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}plume_messages" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.NotPrepared
	// The background run tables are shared with Plume's add-on, which keeps using them. They go only when
	// the add-on has no setting on this site (the same prefix expression as the option delete below).
	$plume_addon_options = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'plume_pro_' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	if ( 0 === $plume_addon_options ) {
		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}plume_runs" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.NotPrepared
		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}plume_proposals" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.NotPrepared
	}
	// Action Scheduler's own tables stay: other plugins may share them.

	// Stop the background run housekeeping job (literal hook: the plugin autoloader is not loaded here).
	wp_clear_scheduled_hook( 'plume_runs_housekeeping' );

	// Stop the opt-in usage send job. Literal hook name: the plugin autoloader is not loaded here.
	// Nothing is sent at uninstall.
	wp_clear_scheduled_hook( 'plume_telemetry_send' );

	// Image drafts (literal hook, prefix and directory: the plugin autoloader is not loaded here).
	// The plume_% LIKE delete below does not match _transient_plume_* rows.
	wp_clear_scheduled_hook( 'plume_purge_image_drafts' );
	delete_post_meta_by_key( '_plume_image_alt_brief' );
	// The record of descriptions Plume may take away again. The descriptions themselves are content, and stay.
	delete_post_meta_by_key( '_plume_seo_added' );

	// Kept pages made from chat (literal names: the plugin autoloader is not loaded here). Their
	// options go with the plume_% delete below.
	wp_unschedule_hook( 'plume_page_list_expired' );
	delete_post_meta_by_key( '_plume_page_check' );
	// The website a page's words came from.
	delete_post_meta_by_key( '_plume_page_from_site' );

	// What each made page was built from (literal name, as above). The design a person chose is
	// user meta, which goes with the plume_ user meta delete below.
	delete_post_meta_by_key( '_plume_page_sections' );

	// Pages as they were before Plume was asked to change them (literal name, as above).
	delete_post_meta_by_key( '_plume_page_before' );

	// Which pages Plume took offline for an add-on (literal name, as above).
	delete_post_meta_by_key( '_plume_page_aside' );
	// What a page was before an add-on wrote a new version over it, as hashes.
	delete_post_meta_by_key( '_plume_page_replaced' );
	// Elementor pages: which unpublished copies are Plume's, and the pages from before each publish.
	delete_post_meta_by_key( '_plume_elementor_copy' );
	delete_post_meta_by_key( '_plume_elementor_before' );
	wp_unschedule_hook( 'plume_elementor_copy_cleanup' );
	// Drafts waiting for review, which can hold a whole post for a week. The plume_% delete
	// below does not match _transient_plume_* rows.
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s", $wpdb->esc_like( '_transient_plume_plan_' ) . '%', $wpdb->esc_like( '_transient_timeout_plume_plan_' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s", $wpdb->esc_like( '_transient_plume_img_draft_' ) . '%', $wpdb->esc_like( '_transient_timeout_plume_img_draft_' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$plume_uploads = wp_upload_dir( null, false );
	if ( empty( $plume_uploads['error'] ) ) {
		$plume_drafts_dir = trailingslashit( $plume_uploads['basedir'] ) . 'plume-drafts';
		foreach ( (array) glob( $plume_drafts_dir . '/*' ) as $plume_draft_file ) {
			if ( is_string( $plume_draft_file ) && is_file( $plume_draft_file ) ) {
				wp_delete_file( $plume_draft_file );
			}
		}
		if ( is_dir( $plume_drafts_dir ) ) {
			rmdir( $plume_drafts_dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Removing the plugin's own, now empty, uploads subdirectory.
		}
	}

	// WordPress AI Client route (literal prefixes: the plugin autoloader is not loaded here): the
	// availability answer and the per-user hourly image counters. The plume_% LIKE delete below does
	// not match _transient_plume_* rows.
	delete_transient( 'plume_wp_ai_image_available' );
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s", $wpdb->esc_like( '_transient_plume_wp_ai_images_' ) . '%', $wpdb->esc_like( '_transient_timeout_plume_wp_ai_images_' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

	// Content gap and usage breakdown caches. The plume_% LIKE delete below does not match _transient_plume_*.
	delete_transient( 'plume_content_gaps' );
	delete_transient( 'plume_usage_breakdown' );
	delete_transient( 'plume_usage_breakdown_last' );

	// Schema::RETRY_TRANSIENT (literal: the plugin autoloader is not loaded here), set while a
	// failed messages.meta upgrade waits to retry.
	delete_transient( 'plume_db_upgrade_retry' );

	// Codes waiting to be swapped for a sign-in (literal prefix: the plugin autoloader is not loaded here).
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s", $wpdb->esc_like( '_transient_plume_oauth_code_' ) . '%', $wpdb->esc_like( '_transient_timeout_plume_oauth_code_' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

	// RegionRefusal::TRANSIENT (literal: the plugin autoloader is not loaded here), set while the
	// managed service has refused the site's region.
	delete_transient( 'plume_region_unsupported' );

	// The plume_% delete below also removes plume_telemetry_consent, plume_install_id,
	// the plume_telemetry_state queue and plume_activated_at.
	// Plume Pro's rows stay: they are its own, and it has its own clean-up. Both patterns are
	// escaped, so plume_provider_keys and the like are still deleted. The WordPress.org zip guard
	// (bin/check-wporg-zip.sh) allows Pro's prefix only in exactly this expression.
	// Delete options — no WP helper exists for bulk LIKE-pattern option removal; values are escaped via esc_like().
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s AND option_name NOT LIKE %s", $wpdb->esc_like( 'plume_' ) . '%', $wpdb->esc_like( 'plume_pro_' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
};

if ( is_multisite() ) {
	// Deleting a plugin removes its files for the whole install, so every site on every network is cleaned.
	$plume_site_ids = get_sites(
		[
			'fields' => 'ids',
			'number' => 0,
		]
	);
	foreach ( $plume_site_ids as $plume_site_id ) {
		switch_to_blog( (int) $plume_site_id );
		$plume_uninstall_site();
		restore_current_blog();
	}
} else {
	$plume_uninstall_site();
}

/*
 * The application passwords made when Claude signed in through the site, which nobody else can use
 * without Plume. Passwords a person made themselves stay. The value is OutsideKeys::APP_ID.
 */
$plume_app_id  = '3f0b7c9e-6a52-4d8b-9c1f-2e7a5b4d8c63';
$plume_holders = $wpdb->get_col( $wpdb->prepare( "SELECT user_id FROM {$wpdb->usermeta} WHERE meta_key = '_application_passwords' AND meta_value LIKE %s", '%' . $wpdb->esc_like( $plume_app_id ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
foreach ( $plume_holders as $plume_holder ) {
	foreach ( WP_Application_Passwords::get_user_application_passwords( (int) $plume_holder ) as $plume_password ) {
		if ( $plume_password['app_id'] === $plume_app_id ) {
			WP_Application_Passwords::delete_application_password( (int) $plume_holder, $plume_password['uuid'] );
		}
	}
}

// User meta is one table for the whole install, so it is cleaned once.
// Delete user meta — no WP helper exists for bulk LIKE-pattern meta removal; values are escaped via esc_like().
$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->usermeta} WHERE meta_key LIKE %s AND meta_key NOT LIKE %s", $wpdb->esc_like( 'plume_' ) . '%', $wpdb->esc_like( 'plume_pro_' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
