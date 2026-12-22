<?php
/**
 * Which providers and models the managed Worker serves, as reported by the Worker.
 *
 * @package Plume
 */

declare( strict_types=1 );
namespace Plume\Providers;

use Plume\Tiers\WorkerConfig;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Which providers and models the managed Worker serves, and which of its switches are on.
 *
 * A view of WorkerConfig, which owns the fetch, what is remembered and every fallback. The
 * Worker is the source of truth (#1006, #998): which models are offered is decided there, so
 * the chat dropdown and the settings screen follow a KV change without a plugin release.
 *
 * @since 2.1.0
 */
final class ManagedCatalogue {

	/**
	 * The catalogue for a tier.
	 *
	 * @since 2.1.0
	 * @since 2.4.0 Carries `streaming`.
	 * @since 2.5.0 Carries `background`.
	 * @since NEXT_VERSION Carries `batch` and no longer carries `default_models`.
	 * @param string $tier Tier slug.
	 * @return array{enabled_providers: string[], models: array<string, string[]>, streaming: bool, background: bool, batch: bool}
	 */
	public static function get( string $tier ): array {
		$config = WorkerConfig::get( $tier );

		return [
			'enabled_providers' => $config['enabled_providers'],
			'models'            => $config['models'],
		] + $config['switches'];
	}

	/**
	 * Whether the Worker streams `/v1/chat` replies for a tier.
	 *
	 * Fails closed (see WorkerConfig). This is the one gate for sending the `stream` field,
	 * so an older Worker never receives it.
	 *
	 * @since 2.4.0
	 * @param string $tier Tier slug.
	 * @return bool
	 */
	public static function streaming( string $tier ): bool {
		return self::get( $tier )['streaming'];
	}

	/**
	 * Whether the Worker's background lane is on for a tier.
	 *
	 * Fails closed like streaming(). It is the first of two protections for a new plugin on an old
	 * Worker: nothing is sent unless it is true, and the lane has its own address, which an old
	 * Worker answers with a 404.
	 *
	 * @since 2.5.0
	 * @param string $tier Tier slug.
	 * @return bool
	 */
	public static function background( string $tier ): bool {
		return self::get( $tier )['background'];
	}

	/**
	 * Whether the Worker's background lane takes batch jobs for a tier.
	 *
	 * Fails closed like background(), and is off while the lane is. Nothing is submitted as a job
	 * unless it is true.
	 *
	 * @since NEXT_VERSION
	 * @param string $tier Tier slug.
	 * @return bool
	 */
	public static function batch( string $tier ): bool {
		return self::get( $tier )['batch'];
	}

	/**
	 * Whether the Worker serves a provider on a tier.
	 *
	 * @since 2.1.0
	 * @param string $provider Provider slug.
	 * @param string $tier     Tier slug.
	 * @return bool
	 */
	public static function is_enabled( string $provider, string $tier ): bool {
		return in_array( $provider, self::get( $tier )['enabled_providers'], true );
	}

	/**
	 * Model ids the Worker allows for a provider on a tier.
	 *
	 * @since 2.1.0
	 * @param string $provider Provider slug.
	 * @param string $tier     Tier slug.
	 * @return string[]|null Null when the Worker gave no list, so callers use the
	 *                       provider's own get_models().
	 */
	public static function models( string $provider, string $tier ): ?array {
		return self::get( $tier )['models'][ $provider ] ?? null;
	}

	/**
	 * Build the id => label map of managed models for a provider.
	 *
	 * Label precedence: the provider's own label, then a readable name from ModelLabels
	 * (the Worker sends no display names).
	 *
	 * @since 2.1.0
	 * @param string                $provider        Provider slug.
	 * @param string                $tier            Tier slug.
	 * @param array<string, string> $provider_models The provider's own id => label map.
	 * @return array<string, string> Model id => label; the provider's own map when the
	 *                               Worker gave no list.
	 */
	public static function labelled_models( string $provider, string $tier, array $provider_models ): array {
		$ids = self::models( $provider, $tier );
		if ( null === $ids ) {
			return $provider_models;
		}

		$labelled = [];
		foreach ( $ids as $id ) {
			$labelled[ $id ] = $provider_models[ $id ] ?? ModelLabels::for_id( $id );
		}
		return $labelled;
	}
}
