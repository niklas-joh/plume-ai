<?php
/**
 * A MySQL function some plugins use that the SQLite test sites lack: All in One SEO cannot save
 * its own record without it. Copied into each site the compatibility checks use, beside the
 * try-out site's own stand-ins.
 *
 * @package Plume
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_action(
	'muplugins_loaded',
	static function () {
		global $wpdb;
		$dbh = $wpdb->dbh;
		if ( ! is_object( $dbh ) || ! method_exists( $dbh, 'get_connection' ) ) {
			return;
		}
		$pdo = $dbh->get_connection()->get_pdo();
		// PHP 8.4 and later name the method createFunction.
		$register = method_exists( $pdo, 'createFunction' ) ? 'createFunction' : 'sqliteCreateFunction';
		// With an argument, MySQL's LAST_INSERT_ID() gives the argument back.
		$pdo->$register( 'LAST_INSERT_ID', static fn( $id ) => $id, 1 );
	}
);
