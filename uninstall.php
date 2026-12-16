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

// Drop custom tables — table identifiers cannot be bound via prepare(); $wpdb->prefix is trusted.
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}plume_conversations" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.NotPrepared
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}plume_messages" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.NotPrepared
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}plume_runs" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.NotPrepared
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}plume_proposals" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.NotPrepared
// Action Scheduler's own tables stay: other plugins may share them, and a step still queued for
// Plume has no listener once Plume is gone, so Action Scheduler completes it without doing anything.

// Stop the background run housekeeping job (literal hook: the plugin autoloader is not loaded here).
wp_clear_scheduled_hook( 'plume_runs_housekeeping' );

// Stop the opt-in usage send job. Literal hook name: the plugin autoloader is not loaded here.
// Nothing is sent at uninstall.
wp_clear_scheduled_hook( 'plume_telemetry_send' );

// Image drafts (literal hook, prefix and directory: the plugin autoloader is not loaded here).
// The plume_% LIKE delete below does not match _transient_plume_* rows.
wp_clear_scheduled_hook( 'plume_purge_image_drafts' );
delete_post_meta_by_key( '_plume_image_alt_brief' );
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

// RegionRefusal::TRANSIENT (literal: the plugin autoloader is not loaded here), set while the
// managed service has refused the site's region.
delete_transient( 'plume_region_unsupported' );

// The plume_% delete below also removes plume_telemetry_consent, plume_install_id,
// the plume_telemetry_state queue and plume_activated_at.
// Delete options — no WP helper exists for bulk LIKE-pattern option removal; value is escaped via esc_like().
$plume_option_like = $wpdb->esc_like( 'plume_' ) . '%';
$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $plume_option_like ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

// Delete user meta — no WP helper exists for bulk LIKE-pattern meta removal; value is escaped via esc_like().
$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->usermeta} WHERE meta_key LIKE %s", $plume_option_like ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
