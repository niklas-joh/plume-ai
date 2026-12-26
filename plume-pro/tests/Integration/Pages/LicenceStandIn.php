<?php
/**
 * A licence for integration tests.
 *
 * @package Plume\Pro\Tests\Integration
 */

declare( strict_types=1 );

namespace Plume\Pro\Tests\Integration\Pages;

/**
 * Freemius with the answer a test wants, and none of its set up.
 */
class LicenceStandIn extends \Freemius {

	/**
	 * Whether the licence is paid for.
	 *
	 * @var bool
	 */
	public bool $paying = false;

	public function __construct() {}

	public function __destruct() {}

	public function is_paying() {
		return $this->paying;
	}
}
