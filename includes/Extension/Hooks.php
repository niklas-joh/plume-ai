<?php
/**
 * Names of the hooks that add-ons may rely on.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Extension;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Hook name constants for the Extension API.
 *
 * Every hook listed here is part of the public contract in `manifest.json`. Removing
 * one or changing its arguments needs a new Api::VERSION_MAJOR.
 *
 * @since 2.4.0
 */
final class Hooks {

	/**
	 * Action fired once, after Plume has registered all its modules.
	 *
	 * Add-ons start here. Argument: `string $version`, the Plume version.
	 *
	 * @since 2.4.0
	 */
	public const LOADED = 'plume_loaded';

	/**
	 * Action fired when an administrator has chosen how Plume connects.
	 *
	 * Fired in the REST request that stores the choice, after the site has tried to
	 * register. Argument: `string $route`, currently always 'managed'.
	 * Capability: 'connection.chosen'.
	 *
	 * @since NEXT_VERSION
	 */
	public const CONNECTION_CHOSEN = 'plume_connection_chosen';

	/**
	 * Filter that tells Plume AI where an add-on's own licence page is.
	 *
	 * An add-on that sells a licence returns the full address of its licence or account
	 * page inside wp-admin; Plume AI then shows a button to it on the Plan and usage screen.
	 * Plume AI ignores an address outside the site's admin. Argument: `string $url`, which starts as an empty string.
	 * Capability: 'licence.account'.
	 *
	 * @since 2.5.0
	 */
	public const LICENCE_ACCOUNT_URL = 'plume_licence_account_url';

	/**
	 * Filter that lets an add-on register skills that run in the background.
	 *
	 * Argument: `array<string,StepHandler> $handlers`, skill slug to handler. Add your own slug
	 * and an object that implements `Plume\Runs\StepHandler`; anything else is ignored. Start a run
	 * with `Api::start_background_run()`. Capability: 'background.skills'.
	 *
	 * The contract, kept stable within one Api::VERSION_MAJOR (the classes and their public
	 * methods are listed in `manifest.json` under `contract_classes`):
	 *
	 *  - A run is many short steps. Each step is one request: do a little, return
	 *    `StepResult::next( $state )` with plain data to keep, or `done()` or `fail()`.
	 *  - The budget is the most credits the run may spend. Report what a step spent with
	 *    `RunContext::charge()` and stop when it returns 0. A run that spends none, on the site's
	 *    own key or a connected provider, is bounded only by the step cap. The budget is a limit the
	 *    skill reports against, not a cap Plume measures; only calls sent through the Plume managed
	 *    service's background lane are capped by that service.
	 *  - A skill changes the site only through proposals. `RunContext::call()` runs a read, and saves a
	 *    write as a proposal that a person approves later; anything a tool does not say is a read
	 *    counts as a write. This is the rule skills follow, not a sandbox: an add-on is trusted
	 *    code on the site and may not call WordPress functions that write.
	 *  - A run that has read text written by others (a comment, a web page) can only propose.
	 *    Call `RunContext::taint()` for outside text that no tool already declares.
	 *  - Every call goes through the same tool gate as chat, as the run's user, so a switched-off
	 *    tool or a capability the user has lost is refused on every call.
	 *  - A step may wait for a batch job (capability 'background.batch'). On the Plume managed service,
	 *    `RunContext::submit_ideas()` or `submit_draft()` sends the work as a job at half the credits and
	 *    returns only its id; keep the id in your state and return `StepResult::wait( $state, $retry_after )`.
	 *    Plume runs the same step again later, and `collect_ideas()` or `collect_draft()` gives the result.
	 *    A wait does not count as a step, and a run waits at most 26 hours in a row. Where a job is not
	 *    available the submit says `use_sync`, and the skill uses `ideas()` or `draft()` as before. Check
	 *    `Api::supports( 'background.batch' )` before you call any of these: an older Plume AI has none.
	 *
	 * Not promised: the names and arguments of the tools a skill passes to `RunContext::call()`.
	 * A tool that is gone gives an `error` result, never an exception, so treat an error as a
	 * normal answer.
	 *
	 * @since 2.5.0
	 */
	public const BACKGROUND_SKILLS = 'plume_background_run_handlers';
}
