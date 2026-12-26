<?php
/**
 * Router for `php -S`: serve real files, send everything else to WordPress so /wp-json/ works.
 *
 * @package Plume
 */

$path = parse_url( $_SERVER['REQUEST_URI'], PHP_URL_PATH ); // phpcs:ignore
$file = $_SERVER['DOCUMENT_ROOT'] . $path; // phpcs:ignore
if ( is_file( $file ) || is_file( rtrim( $file, '/' ) . '/index.php' ) ) {
	return false;
}
require $_SERVER['DOCUMENT_ROOT'] . '/index.php'; // phpcs:ignore
