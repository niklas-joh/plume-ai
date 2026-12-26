<?php
/**
 * A provider factory that hands a test its own provider.
 *
 * @package Plume\Pro\Tests\Integration\Runs
 */

declare( strict_types=1 );

namespace Plume\Pro\Tests\Integration\Runs;

use Plume\Providers\ProviderException;
use Plume\Providers\ProviderFactory;
use Plume\Providers\ProviderInterface;

/**
 * Returns the provider the test set, or throws the missing key error.
 *
 * @since NEXT_VERSION
 */
final class FakeTextFactory extends ProviderFactory {

	/**
	 * The provider to hand out.
	 *
	 * @var ProviderInterface|null
	 */
	public ?ProviderInterface $provider = null;

	/**
	 * Whether to behave like a site with a key for another provider only.
	 *
	 * @var bool
	 */
	public bool $key_missing = false;

	/**
	 * The text provider.
	 *
	 * @since NEXT_VERSION
	 * @return ProviderInterface
	 * @throws ProviderException When key_missing is set.
	 */
	public function make_default(): ProviderInterface {
		if ( $this->key_missing ) {
			throw new ProviderException( 'No key', 'claude', 422, [], null, 'provider_key_missing' );
		}

		return $this->provider ?? new FakeTextProvider();
	}
}
