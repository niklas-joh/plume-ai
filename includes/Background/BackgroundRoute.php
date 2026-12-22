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

use Plume\Providers\ClaudeProvider;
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
 * @since 2.5.0
 */
class BackgroundRoute {

	/**
	 * Inject the collaborators. Built when first needed, so constructing the route costs nothing.
	 *
	 * @since 2.5.0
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
	 * @since 2.5.0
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
	 * Whether a request may go to the Worker as a batch job.
	 *
	 * True only on the managed Claude route, and only when `/v1/config` says batch is on (and the lane too,
	 * which ManagedCatalogue::batch() requires). The route decides where text goes and drafting decides what
	 * it says, so this is the one place the two meet. Own key, Ollama and a provider connected in WordPress
	 * are never batched.
	 *
	 * @since NEXT_VERSION
	 * @param array{provider: ?ProviderInterface, managed: bool, skip: string}|null $route A route resolve() has just returned, to avoid building the provider twice. Resolved here when omitted.
	 * @return bool
	 */
	public function batch_available( ?array $route = null ): bool {
		$route ??= $this->resolve();

		return $route['managed']
			&& $route['provider'] instanceof ClaudeProvider
			&& ManagedCatalogue::batch( TierManager::get_user_tier() );
	}

	/**
	 * The managed Claude provider, to collect a job that was already submitted.
	 *
	 * Built through the factory as resolve() does, but it never asks for the site's default provider and
	 * checks neither the lane nor the batch flag: a job is reserved at the Worker once submitted, so it is
	 * collected whatever the flags or the default provider say now. It returns null only when the site no
	 * longer has a managed Claude route at all (the tier moved to its own keys, or the site now holds a key
	 * of its own), and then nothing is sent.
	 *
	 * @since NEXT_VERSION
	 * @return ClaudeProvider|null
	 */
	public function managed_claude(): ?ClaudeProvider {
		$settings = $this->settings ??= new ProviderSettings();
		$this->factory ??= new ProviderFactory( $settings );

		if ( ! $this->factory->is_managed_route( 'claude', TierManager::get_user_tier() ) ) {
			return null;
		}
		$provider = $this->factory->make( 'claude' );

		return $provider instanceof ClaudeProvider ? $provider : null;
	}

	/**
	 * The sentence for a site that has no provider background work can use.
	 *
	 * @since 2.5.0
	 * @return string
	 */
	public static function no_provider_message(): string {
		return \__( 'Background work needs an AI key of your own for the provider this site uses, Ollama, or a provider connected in WordPress.', 'plume' );
	}

	/**
	 * The sentence for a site that would use Plume's included service, when that cannot be used for background work.
	 *
	 * @since 2.5.0
	 * @return string
	 */
	public static function lane_unavailable_message(): string {
		return \__( 'Plume\'s included service is not available for background work on this site right now. You can also add an AI key of your own or connect a provider in WordPress.', 'plume' );
	}

	/**
	 * A route that cannot be used.
	 *
	 * @since 2.5.0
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
