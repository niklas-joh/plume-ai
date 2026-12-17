<?php
/**
 * Where a background skill's text request goes.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Runs;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Plume\Providers\ManagedCatalogue;
use Plume\Providers\ProviderException;
use Plume\Providers\ProviderFactory;
use Plume\Providers\ProviderInterface;
use Plume\Providers\WordPressAiProvider;
use Plume\Settings\ProviderSettings;
use Plume\Tiers\TierManager;

/**
 * Decides the route for one background text request, every time, so a change of route between two
 * steps is noticed.
 *
 * - Own route: a provider connected in WordPress, Ollama, or a provider the site has a key for.
 *   Plume is not paid.
 * - Managed route: Claude through the Plume service, which needs the Worker's background lane to be on.
 * - Anything else is skipped with a sentence: no provider, a site with its own keys and none for this
 *   provider (the Worker refuses it), or the lane is off.
 *
 * Builds the provider the way a real request does, which can ask the WordPress AI Client whether it can
 * write text. So it belongs in a background step, never on a page load.
 *
 * @since NEXT_VERSION
 */
class BackgroundRoute {

	/**
	 * Inject the collaborators. Built when first needed, so constructing the route costs nothing.
	 *
	 * @since NEXT_VERSION
	 * @param ProviderFactory|null  $factory  Builds the text provider.
	 * @param ProviderSettings|null $settings Reads which providers have a key.
	 */
	public function __construct(
		private ?ProviderFactory $factory = null,
		private ?ProviderSettings $settings = null,
	) {}

	/**
	 * Decide where text would go.
	 *
	 * @since NEXT_VERSION
	 * @return array{provider: ?ProviderInterface, managed: bool, skip: string} The provider and the route, or the sentence for a site that cannot do background text.
	 */
	public function resolve(): array {
		$settings      = $this->settings ??= new ProviderSettings();
		$this->factory ??= new ProviderFactory( $settings );

		try {
			$provider = $this->factory->make_default();
		} catch ( ProviderException ) {
			return $this->skip( self::no_provider_message() );
		}

		$slug = $provider->get_slug();
		$tier = TierManager::get_user_tier();
		if ( $this->factory->is_managed_route( $slug, $tier ) ) {
			// The lane serves Claude only, and only when the Worker has said it is on. Nothing is sent otherwise.
			if ( 'claude' !== $slug || ! ManagedCatalogue::background( $tier ) ) {
				return $this->skip( self::lane_unavailable_message() );
			}
			return [
				'provider' => $provider,
				'managed'  => true,
				'skip'     => '',
			];
		}

		if ( $provider instanceof WordPressAiProvider || 'ollama' === $slug || $settings->has_key( $slug ) ) {
			return [
				'provider' => $provider,
				'managed'  => false,
				'skip'     => '',
			];
		}

		return $this->skip( self::no_provider_message() );
	}

	/**
	 * The sentence for a site that has no provider background work can use.
	 *
	 * @since NEXT_VERSION
	 * @return string
	 */
	public static function no_provider_message(): string {
		return \__( 'Background work needs an AI key of your own for the provider this site uses, Ollama, or a provider connected in WordPress.', 'plume' );
	}

	/**
	 * The sentence for a site that would use Plume's included service, when that cannot be used for background work.
	 *
	 * @since NEXT_VERSION
	 * @return string
	 */
	public static function lane_unavailable_message(): string {
		return \__( 'Plume\'s included service is not available for background work on this site right now. You can also add an AI key of your own or connect a provider in WordPress.', 'plume' );
	}

	/**
	 * A route that cannot be used.
	 *
	 * @since NEXT_VERSION
	 * @param string $reason The sentence for the person.
	 * @return array{provider: null, managed: false, skip: string}
	 */
	private function skip( string $reason ): array {
		return [
			'provider' => null,
			'managed'  => false,
			'skip'     => $reason,
		];
	}
}
