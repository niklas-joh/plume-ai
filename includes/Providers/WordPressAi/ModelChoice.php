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
 * Without a preference a provider plugin may pick its dearest model.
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
	 * The models a site owner can choose for chat on Claude connected in WordPress, the
	 * recommended one first. Only a model that has passed the connected check belongs here.
	 *
	 * @since NEXT_VERSION
	 * @return array<string, string> Model id => label.
	 */
	public static function offered(): array {
		return [
			'claude-sonnet-5-6' => __( 'Claude Sonnet 5.6 (recommended)', 'plume' ),
			'claude-haiku-5-5'  => __( 'Claude Haiku 5.5 (lowest cost)', 'plume' ),
		];
	}

	/**
	 * Every Claude model Plume asks for by name: those to choose from and the balanced ones.
	 *
	 * @since NEXT_VERSION
	 * @return string[]
	 */
	public static function claude_models(): array {
		return array_values( array_unique( array_merge( array_keys( self::offered() ), self::MODELS['claude'] ) ) );
	}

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
