<?php
/**
 * Registers Plume Pro's background skills.
 *
 * @package Plume\Pro
 */

declare( strict_types=1 );

namespace Plume\Pro\Skills;

use Plume\Extension\Api;
use Plume\Pro\Runs\Setup;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The one place Plume Pro's background skills are switched on.
 *
 * A skill starts only when the installed Plume AI promises everything it uses. This is checked
 * here, with `Api::supports()`, and not by adding the capability to `Compat::REQUIRED_CAPABILITIES`:
 * a failed compatibility check stops all of Plume Pro, including licence linking, so a site on an
 * older Plume AI would lose its larger allowance. With the check here, an older Plume AI simply
 * has no Plan my week yet.
 *
 * @since 2.5.0
 */
final class Skills {

	/**
	 * The capabilities Plan my week needs: background text, post scheduling and dated drafts.
	 *
	 * @since 2.5.0
	 * @var string[]
	 */
	public const PLAN_MY_WEEK_CAPABILITIES = [ ...Setup::REQUIRED_CAPABILITIES, 'posts.draft' ];

	/**
	 * Register every skill the installed Plume AI can run. Call once Plume AI has loaded and the compatibility check passed.
	 *
	 * @since 2.5.0
	 * @return void
	 */
	public static function register(): void {
		if ( self::plan_my_week_available() ) {
			PlanMyWeek::register();
			PlanMyWeekSchedule::register();
			\Plume\Pro\Admin\PlanMyWeekPage::register();
			\Plume\Pro\Admin\PlanMyWeekNotice::register();
		}
	}

	/**
	 * Whether the installed Plume AI offers what Plan my week uses.
	 *
	 * @since 2.5.0
	 * @return bool
	 */
	public static function plan_my_week_available(): bool {
		foreach ( self::PLAN_MY_WEEK_CAPABILITIES as $capability ) {
			if ( ! Api::supports( $capability ) ) {
				return false;
			}
		}

		return true;
	}
}
