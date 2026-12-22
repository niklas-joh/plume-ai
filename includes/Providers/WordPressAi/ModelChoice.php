<?php
/**
 * Which models Plume asks a WordPress AI provider for.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Providers\WordPressAi;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The balanced models Plume prefers on a connected provider.
 *
 * Without a preference a provider plugin may pick its dearest model. Each id here needs a
 * label in `ManagedDefaults`, which a unit test checks, so the list is looked at with every
 * model change.
 *
 * @since NEXT_VERSION
 */
final class ModelChoice {

	/**
	 * Balanced models per Plume provider slug, newest first.
	 *
	 * @since NEXT_VERSION
	 * @var array<string, string[]>
	 */
	public const MODELS = [
		'claude' => [ 'claude-sonnet-5-6', 'claude-sonnet-5-5' ],
		'openai' => [ 'gpt-6.2-sol', 'gpt-6-sol', 'gpt-5.4-mini' ],
		'gemini' => [ 'gemini-4-hydrogen', 'gemini-3.6-flash', 'gemini-3-flash-preview' ],
	];

	/**
	 * Every preferred model id, the site's default provider first.
	 *
	 * @since NEXT_VERSION
	 * @param string $default_slug The site's default provider slug.
	 * @return string[]
	 */
	public static function preferences( string $default_slug ): array {
		$lists = self::MODELS;
		$first = $lists[ $default_slug ] ?? [];
		unset( $lists[ $default_slug ] );

		return array_merge( $first, ...array_values( $lists ) );
	}
}
