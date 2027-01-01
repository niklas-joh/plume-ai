<?php
/**
 * Plume Pro's readme.txt as the tabs of its plugin details window.
 *
 * @package Plume\Pro
 */

declare( strict_types=1 );

namespace Plume\Pro\Admin;

use League\CommonMark\CommonMarkConverter;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reads the sections of a WordPress readme file as HTML.
 *
 * @since NEXT_VERSION
 */
final class ReadmeSections {

	/**
	 * The Description, FAQ and Changelog tabs of a readme.
	 *
	 * External services goes at the end of the FAQ, which refers to it.
	 *
	 * @since NEXT_VERSION
	 * @param string $path The readme file.
	 * @return array<string, string> Section name to HTML, empty when the file cannot be read.
	 */
	public static function from_file( string $path ): array {
		// The Markdown library is Plume AI's, which may be missing or inactive.
		// The class_exists() branch is a defensive guard for non-standard installs; class_exists() cannot be mocked in integration tests.
		if ( ! is_readable( $path ) || ! class_exists( CommonMarkConverter::class ) ) {
			return [];
		}

		// Split into [ intro, title, body, title, body, ... ].
		$parts = (array) preg_split( '/^== (.+?) ==\s*$/m', (string) file_get_contents( $path ), -1, PREG_SPLIT_DELIM_CAPTURE ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local file that ships with the plugin.
		$found = [];
		for ( $i = 1; isset( $parts[ $i + 1 ] ); $i += 2 ) {
			$found[ $parts[ $i ] ] = trim( $parts[ $i + 1 ] );
		}

		$faq = $found['Frequently Asked Questions'] ?? '';
		if ( isset( $found['External services'] ) ) {
			$faq .= "\n\n= External services =\n\n" . $found['External services'];
		}

		$converter = new CommonMarkConverter(
			[
				'html_input'         => 'escape',
				'allow_unsafe_links' => false,
			]
		);
		$sections  = [];
		foreach ( array_filter(
			[
				'description' => $found['Description'] ?? '',
				'faq'         => $faq,
				'changelog'   => $found['Changelog'] ?? '',
			]
		) as $name => $text ) {
			$markdown          = (string) preg_replace( '/^= (.+?) =\s*$/m', '#### $1', $text );
			$sections[ $name ] = $converter->convert( $markdown )->getContent();
		}

		return $sections;
	}
}
