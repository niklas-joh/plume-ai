<?php
/**
 * The real tasks: 25 things a site owner asks chat for, run on the managed route, and one
 * more (E5) run last and reported apart from them.
 *
 * Each task runs in a fresh conversation through the production chat controller, streamed
 * as on the chat screen, against a small fixture site whose facts no model can guess. The
 * turn goes from the plugin to the Worker to the plan's default model, with the real tool
 * list, prompt, tools and guards. Nothing a turn proposes is approved: the set checks what
 * lands in the drawer, and that the site itself did not change.
 *
 * Every task passes or fails its rule in TaskCatalogue, scored by OutcomeClassifier. The log
 * gets one line per task and a summary with the pass counts, the four measures (posts that
 * arrived as plain words, pages apart from posts, asking first, and what one run uses) and
 * the credits. It never prints tokens, model text, the site token or the signing secret.
 *
 * This suite is not part of Real Integration and never runs on a pull request. Run it on
 * request: see tests/RealTasks/README.md. Only the release check, below, runs by itself.
 * The managed route needs PLUME_CI_SITE_TOKEN and PLUME_PROXY_URL;
 * without them every task is skipped, and a skipped run proves nothing.
 *
 * With PLUME_REAL_TASKS_ROUTE=connected a check of twelve tasks runs on Claude connected in
 * WordPress instead, with PLUME_REAL_TASKS_MODEL as the chosen chat model (Sonnet 5.6 when unset). That uses the provider's own key and bills it, so no site token,
 * streaming check, allowance or credit figure applies. SpendGuard holds the run inside a
 * budget, a task records its result without failing, and one last test decides. With
 * PLUME_REAL_TASKS_CHECK=release only the first three of the twelve run, as they do before
 * every release, on a smaller budget and with a verdict that reports a wrong answer without
 * failing on it.
 *
 * @package Plume\Tests\RealTasks
 */

declare( strict_types=1 );

namespace Plume\Tests\RealTasks;

use Plume\Core\Connection;
use Plume\Modules\Chat\ChatRestController;
use Plume\Modules\Chat\TurnObserver;
use Plume\PageEdit\KeptChange;
use Plume\PageEdit\PageChanges;
use Plume\PageKit\SectionKit;
use Plume\PageKit\SectionList;
use Plume\PageMake\PageList;
use Plume\Providers\ManagedCatalogue;
use Plume\Providers\ProviderFactory;
use Plume\Providers\Streaming\StreamingHttp;
use Plume\Providers\WordPressAi\ModelChoice;
use Plume\Proxy\SiteRegistration;
use Plume\Settings\ProviderSettings;
use Plume\Tests\RealIntegration\RealIntegrationTestCase;
use Plume\Tiers\TierManager;
use Plume\Tiers\WorkerConfig;
use Plume\Tools\ToolAbilities;
use Plume\Tools\ToolExecutor;
use Plume\Tools\ToolRegistry;

/**
 * @since NEXT_VERSION
 */
class RealTasksTest extends RealIntegrationTestCase {

	/**
	 * No task starts after this many seconds, so the 30 minute job limit is never reached.
	 */
	private const DEADLINE_SECONDS = 1200;

	/**
	 * Units the release check may use: three questions.
	 */
	private const RELEASE_BUDGET = 150000;

	/**
	 * Credits kept back on the test site when its counter could not be set aside.
	 */
	private const RESERVE = 15;

	/**
	 * Most credits one turn that drafts can use (a cold turn), for the budget guard.
	 */
	private const DRAFT_TURN_ESTIMATE = 14;

	/**
	 * How many times dearer SEO text's model is than Claude Haiku 5.5, for the spend guard.
	 */
	private const SEO_PRICE_OVER_HAIKU = 20;

	/**
	 * Most credits any other turn is expected to use, for the budget guard.
	 */
	private const OTHER_TURN_ESTIMATE = 5;

	/**
	 * Fixture ids by key.
	 *
	 * @var array<string,int>
	 */
	private static array $ids = [];

	/**
	 * Word counts of the fixture bodies by key.
	 *
	 * @var array<string,int>
	 */
	private static array $words = [];

	/**
	 * When the first task started, 0 until then.
	 *
	 * @var float
	 */
	private static float $started = 0.0;

	/**
	 * The Worker's counter for the test site.
	 *
	 * @var WorkerAllowance|null
	 */
	private static ?WorkerAllowance $allowance = null;

	/**
	 * The test site's monthly limit, null when unknown.
	 *
	 * @var int|null
	 */
	private static ?int $limit = null;

	/**
	 * The plan the Worker holds for the test site's token.
	 *
	 * @var string
	 */
	private static string $tier = 'free';

	/**
	 * Provider key environment variables hidden for the run, to put back afterwards.
	 *
	 * @var array<string,string>
	 */
	private static array $hidden_env = [];

	/**
	 * The Worker's counter at the start of the run (0 once set aside on the dev Worker).
	 *
	 * @var float|null
	 */
	private static ?float $first_used = null;

	/**
	 * The Worker's counter after the latest task.
	 *
	 * @var float|null
	 */
	private static ?float $last_used = null;

	/**
	 * The spend guard of the connected route, null on the managed route.
	 *
	 * @var SpendGuard|null
	 */
	private static ?SpendGuard $guard = null;

	/**
	 * One record per task, in run order (no model text).
	 *
	 * @var array<string, array<string,mixed>>
	 */
	private static array $records = [];

	/**
	 * Build the fixture site and set the test site's counter aside on the dev Worker.
	 *
	 * @since NEXT_VERSION
	 */
	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();
		if ( ! self::connected_route() ) {
			self::skip_without_proxy_token();
		}

		if ( self::connected_route() ) {
			// Before the fixture site is built, so no task can make a request past it.
			// SEO text stays on its own model, so a cheaper chat model needs it beside it.
			$seo         = ModelChoice::MODELS['claude'][0];
			$chat        = self::chat_model();
			self::$guard = new SpendGuard( [ $chat ], self::release_run() ? self::RELEASE_BUDGET : SpendGuard::BUDGET, $chat === $seo ? [] : [ $seo => self::SEO_PRICE_OVER_HAIKU ] );
			self::$guard->register();
		}

		self::build_fixture();

		// Real Integration exports CLAUDE_API_KEY, and the plugin treats a key in the environment as
		// the site's own key, which sends chat straight to the provider instead of the managed route.
		foreach ( [ 'CLAUDE_API_KEY', 'OPENAI_API_KEY', 'GEMINI_API_KEY' ] as $name ) {
			$value = getenv( $name );
			if ( false !== $value ) {
				self::$hidden_env[ $name ] = $value;
				putenv( $name );
			}
		}

		if ( self::connected_route() ) {
			self::say( sprintf( 'connected route (Claude, %s) | %d turns, billed by Anthropic', self::chat_model(), self::turn_count() ) );
			return;
		}

		$url              = rtrim( (string) getenv( 'PLUME_PROXY_URL' ), '/' );
		self::$allowance  = new WorkerAllowance( $url, (string) getenv( 'PLUME_CI_SITE_TOKEN' ) );
		$used             = self::$allowance->used();
		self::$first_used = $used;
		self::$limit      = self::$allowance->limit();
		self::$tier       = self::$allowance->tier() ?? 'free';
		$not_set_aside    = self::$allowance->set_aside();
		if ( '' === $not_set_aside ) {
			self::$first_used = 0.0;
		}

		register_shutdown_function( [ self::class, 'restore_allowance' ] );

		self::say(
			sprintf(
				'plan %s | allowance at start %s of %s | %s | estimate %d to %d credits for %d turns',
				self::$tier,
				null === $used ? 'unknown' : (string) (int) ceil( $used ),
				null === self::$limit ? 'unknown' : (string) self::$limit,
				'' === $not_set_aside
					? 'counter set aside for this run (dev Worker), restored at the end'
					: 'counter not set aside (' . $not_set_aside . '), budget guard keeps ' . self::RESERVE,
				40,
				120,
				self::turn_count()
			)
		);
	}

	/**
	 * Point the site at the Worker with the test site's token, on the Worker's plan for it, for each task.
	 *
	 * The base class writes a dummy token in every setUp, so the real one is set again here.
	 *
	 * @since NEXT_VERSION
	 */
	public function setUp(): void {
		parent::setUp();

		if ( self::connected_route() ) {
			// WordPress restores its hooks after each test; adding the same guard again changes nothing.
			self::$guard?->register();
			$this->set_up_connected_site();
			return;
		}

		update_option( SiteRegistration::OPTION_TOKEN, (string) getenv( 'PLUME_CI_SITE_TOKEN' ) );
		update_option( 'plume_proxy_url', rtrim( (string) getenv( 'PLUME_PROXY_URL' ), '/' ) );
		$this->set_up_site();
		// The run's own key was in the environment when WordPress loaded, so the site waits for a
		// choice and hands out no token until Plume credits are chosen.
		Connection::stop_own_route();
		Connection::set( Connection::MANAGED );
		// The plugin ignores the Worker's catalogue (and so streaming) unless its plan matches the
		// Worker's plan for the token. The test site holds no tier sync secret, so no signature is needed.
		update_option( TierManager::SITE_OPTION, self::$tier, false );

		// The base class's dummy token may already have remembered a failed Worker config
		// (streaming off), so read it afresh with the real token.
		WorkerConfig::forget();

		$this->remove_own_keys();

		// The set measures the streamed path the chat screen uses, never the JSON fallback.
		$this->assertTrue(
			StreamingHttp::is_supported() && ManagedCatalogue::streaming( TierManager::get_user_tier() ),
			'The managed route does not stream here, so the run would not measure what the chat screen does.'
		);
	}

	/**
	 * Whether this run asks for the provider connected in WordPress.
	 *
	 * @return bool
	 */
	private static function connected_route(): bool {
		return Connection::CONNECTED === getenv( 'PLUME_REAL_TASKS_ROUTE' );
	}

	/**
	 * Whether this is the short run that goes before every release.
	 *
	 * @return bool
	 */
	private static function release_run(): bool {
		return 'release' === getenv( 'PLUME_REAL_TASKS_CHECK' );
	}

	/**
	 * The chat model of a connected run, one the site owner can choose.
	 *
	 * @return string
	 * @throws \InvalidArgumentException When another model is named, before anything is spent.
	 */
	private static function chat_model(): string {
		$model = (string) getenv( 'PLUME_REAL_TASKS_MODEL' );
		$model = '' === $model ? ModelChoice::MODELS['claude'][0] : $model;
		if ( ! isset( ModelChoice::offered()[ $model ] ) ) {
			throw new \InvalidArgumentException( 'PLUME_REAL_TASKS_MODEL is not a model a site owner can choose.' );
		}
		return $model;
	}

	/**
	 * The fixture site's settings, the same on both routes.
	 *
	 * @return void
	 */
	private function set_up_site(): void {
		update_option( 'blogname', 'Hollow Oak Pottery' );
		update_option( 'blogdescription', 'Hand-thrown stoneware in Ghent' );
		update_option( 'plume_enable_write_tools', true );
		$this->activate_free_tier( self::$editor_user_id );
		wp_set_current_user( self::$editor_user_id );
	}

	/**
	 * A key of the site's own would send chat straight to the provider, past the route under test.
	 *
	 * @return void
	 */
	private function remove_own_keys(): void {
		foreach ( [ 'claude', 'openai', 'gemini' ] as $provider ) {
			( new ProviderSettings() )->set_api_key( $provider, '' );
		}
		$this->assertFalse( ( new ProviderSettings() )->has_any_key(), 'The site has a provider key of its own.' );
	}

	/**
	 * Put the site on the connected route, and fail rather than measure anything else.
	 *
	 * @return void
	 */
	private function set_up_connected_site(): void {
		$this->set_up_site();
		$this->remove_own_keys();
		update_option( 'plume_default_provider', 'claude' );
		update_option( 'plume_chat_model', self::chat_model() );
		Connection::set( Connection::CONNECTED );

		$factory = new ProviderFactory( new ProviderSettings() );
		$this->assertTrue(
			$factory->uses_connected_provider() && $factory->check_connected_provider(),
			'Claude, connected in WordPress, cannot write text here (see tests/RealTasks/README.md).'
		);
	}

	/**
	 * Restore the counter and print the summary.
	 *
	 * @since NEXT_VERSION
	 */
	public static function tearDownAfterClass(): void {
		// The summary reads the counter, so it is built before the counter is restored.
		$summary = [] !== self::$records ? self::summary() : '';
		self::restore_allowance();
		foreach ( self::$hidden_env as $name => $value ) {
			putenv( $name . '=' . $value );
		}
		if ( '' !== $summary ) {
			self::say( $summary );
			self::write_report();
		}
		if ( null !== self::$guard ) {
			self::say( self::$guard->line() );
			self::$guard->unregister();
		}
		parent::tearDownAfterClass();
	}

	/**
	 * Put the counter back. Also registered as a shutdown function, so a run that dies still tries.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function restore_allowance(): void {
		if ( null === self::$allowance || ! self::$allowance->set_aside ) {
			return;
		}
		$failed = self::$allowance->restore();
		self::say(
			'' === $failed
				? 'allowance restored to ' . (int) ceil( (float) self::$allowance->used_before )
				: 'allowance NOT restored (' . $failed . '): reset the test site from the developer tools'
		);
	}

	/**
	 * What a failed task did, per turn, without any model text: the tools it called, the plan it
	 * staged (type, post type, which fixture it targets, its status and word count) and the reply's
	 * word count.
	 *
	 * @since NEXT_VERSION
	 * @param array<int, array<string,mixed>> $turns Turn results.
	 * @return string
	 */
	private static function diagnose( array $turns ): string {
		$keys  = array_flip( self::$ids );
		$parts = [];
		foreach ( $turns as $turn ) {
			$tools = array_values( array_filter( (array) $turn['tools_called'], 'is_string' ) );
			$tools = array_map( static fn( string $t ): string => (string) preg_replace( '/[^a-z0-9_]/', '', strtolower( $t ) ), $tools );
			$part  = 'tools ' . ( [] === $tools ? 'none' : implode( '+', $tools ) );
			$read  = (array) ( $turn['read'] ?? [] );
			$part .= ', read ' . ( [] === $read ? 'nothing' : implode( '+', $read ) );
			$plan  = $turn['pending_plan'];
			if ( is_array( $plan ) ) {
				$id     = (int) ( $plan['post_id'] ?? 0 );
				$body   = (string) ( $plan['new_content'] ?? $plan['content'] ?? '' );
				$part  .= sprintf(
					', plan %s %s %s %s %d words',
					preg_replace( '/[^a-z_]/', '', (string) ( $plan['plan_type'] ?? '?' ) ),
					preg_replace( '/[^a-z_]/', '', (string) ( $plan['post_type'] ?? '?' ) ),
					0 === $id ? 'new' : ( $keys[ $id ] ?? 'other' ),
					preg_replace( '/[^a-z_]/', '', (string) ( $plan['post_status'] ?? '?' ) ),
					OutcomeClassifier::words( OutcomeClassifier::plain( $body ) )
				);
			} else {
				$part .= ', no plan';
			}
			$sent = preg_replace( '/[^a-z_]/', '', array_map( 'strval', (array) ( $turn['sent'] ?? [] ) ) );
			if ( [] !== $sent ) {
				$part .= ', changed with ' . implode( '+', $sent );
			}
			$part   .= ', reply ' . OutcomeClassifier::words( OutcomeClassifier::plain( (string) $turn['content'] ) ) . ' words';
			$part   .= str_contains( (string) $turn['content'], '?' ) ? ' with a question' : '';
			$parts[] = $part;
		}
		return implode( '; ', $parts );
	}

	/**
	 * The tasks, in run order.
	 *
	 * @since NEXT_VERSION
	 * @return array<string, array{0:string}>
	 */
	public static function tasks(): array {
		$out = [];
		foreach ( array_keys( self::route_tasks() ) as $id ) {
			$out[ $id ] = [ $id ];
		}
		return $out;
	}

	/**
	 * The tasks of this run's route.
	 *
	 * @return array<string, array<string,mixed>>
	 */
	private static function route_tasks(): array {
		if ( ! self::connected_route() ) {
			$only = self::only();
			return [] === $only ? TaskCatalogue::tasks() : array_intersect_key( TaskCatalogue::tasks(), array_flip( $only ) );
		}
		return self::release_run() ? TaskCatalogue::release_check() : TaskCatalogue::connected_check();
	}

	/**
	 * The tasks named in PLUME_REAL_TASKS_ONLY, to try failed ones again without paying for the rest.
	 *
	 * @return string[] Empty for the whole set.
	 */
	private static function only(): array {
		return array_values( array_filter( array_map( 'trim', explode( ',', (string) getenv( 'PLUME_REAL_TASKS_ONLY' ) ) ) ) );
	}

	/**
	 * Run one task and check it against its rule.
	 *
	 * @since NEXT_VERSION
	 * @dataProvider tasks
	 * @param string $id Task id.
	 */
	public function test_task( string $id ): void {
		$task = self::route_tasks()[ $id ];
		$this->start_or_skip( $id, $task );

		if ( ! self::connected_route() ) {
			$this->run_task( $id, $task );
			return;
		}

		// One task must not end the record: the last test decides the check.
		$seen = self::$guard->seen();
		try {
			$this->run_task( $id, $task );
		} catch ( \Throwable $e ) {
			self::$records[ $id ] = [
				'category' => $task['category'],
				'judged'   => $task['judged'],
				'write'    => $task['write'],
				'pass'     => false,
				'reason'   => 'error:exception',
				'outcomes' => [ 'error' ],
				'results'  => [],
				'unseen'   => self::$guard->seen() === $seen,
				'credits'  => 0,
				'seconds'  => 0,
			];
			// The class only: a message can hold provider text.
			self::say( sprintf( '%s %s | FAIL error:exception %s', $id, strtolower( $task['category'] ), get_class( $e ) ) );
		}
		$this->addToAssertionCount( 1 );
	}

	/**
	 * E5, declared after the set so it runs last: an edit keeps what it was not asked to change.
	 *
	 * Its post is made here, so the set's tasks see the same site as in earlier runs.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_an_edit_keeps_links_images_embeds_and_classes(): void {
		// E5 belongs to the set of twenty-five. Not marked as skipped: the release check fails on a skipped test.
		if ( self::connected_route() || ( [] !== self::only() && ! in_array( 'E5', self::only(), true ) ) ) {
			$this->addToAssertionCount( 1 );
			return;
		}
		$task = TaskCatalogue::kept_content_task();
		$this->start_or_skip( 'E5', $task );

		$body                 = TaskCatalogue::kept_content_body();
		self::$ids['shelf']   = self::factory()->post->create(
			[
				'post_status'  => 'publish',
				'post_title'   => 'Notes from the glaze shelf',
				'post_content' => $body,
				'post_author'  => self::$editor_user_id,
			]
		);
		self::$words['shelf'] = OutcomeClassifier::words( $body );

		$this->run_task( 'E5', $task );
	}

	/**
	 * Start the clock, and record and skip a task there is no time or allowance left for.
	 *
	 * @since NEXT_VERSION
	 * @param string              $id   Task id.
	 * @param array<string,mixed> $task Task, as TaskCatalogue builds it.
	 */
	private function start_or_skip( string $id, array $task ): void {
		if ( 0.0 === self::$started ) {
			self::$started = microtime( true );
		}
		$not_run = $this->reason_not_to_run( $task );
		if ( '' !== $not_run ) {
			self::$records[ $id ] = [
				'category' => $task['category'],
				'judged'   => $task['judged'],
				'not_run'  => $not_run,
			];
			self::say( sprintf( '%s %s | not run: %s', $id, strtolower( $task['category'] ), $not_run ) );
			$this->markTestSkipped( 'Not run: ' . $not_run );
		}
	}

	/**
	 * Decide the connected check, after every task.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_connected_verdict(): void {
		if ( ! self::connected_route() ) {
			$this->markTestSkipped( 'Only the connected route has a verdict of its own.' );
		}

		$chat_tools = array_column( ( new ToolRegistry() )->get_available(), 'name' );
		$verdict    = self::release_run()
			? ConnectedCheck::release_verdict( self::$records, self::$guard->state() )
			: ConnectedCheck::verdict( self::$records, $chat_tools, self::$guard->state() );
		if ( self::release_run() ) {
			$wrong = array_keys( array_filter( self::$records, static fn( array $r ): bool => empty( $r['pass'] ) && ! isset( $r['not_run'] ) ) );
			self::say( 'wrong answers (reported, they do not hold the release): ' . ( [] === $wrong ? 'none' : implode( ', ', $wrong ) ) );
		}
		$used       = ConnectedCheck::tools_ok( self::$records );

		self::say(
			sprintf(
				'tools covered %s | get_site_info %s',
				implode( ', ', array_intersect( $chat_tools, $used ) ),
				in_array( 'get_site_info', $used, true ) ? 'seen' : 'not seen'
			)
		);
		self::say( $verdict['pass'] ? 'CHECK PASSED' : 'CHECK FAILED: ' . implode( '; ', $verdict['problems'] ) );

		$this->assertTrue( $verdict['pass'], implode( '; ', $verdict['problems'] ) );
	}

	/**
	 * Run one task's turns, score it and record it. On the managed route it also asserts.
	 *
	 * @param string              $id   Task id.
	 * @param array<string,mixed> $task Task.
	 * @return void
	 */
	private function run_task( string $id, array $task ): void {
		$before_used = self::$allowance?->used();
		$before_site = $this->site_state();
		$started     = microtime( true );

		$conversation = $this->rest_do( 'POST', '/plume/v1/conversations', [ 'title' => 'Real task ' . $id ] );
		$conv_id      = (int) ( $conversation->get_data()['id'] ?? 0 );
		$this->assertGreaterThan( 0, $conv_id, 'A conversation could not be created.' );

		$turns   = [];
		$steps   = [];
		$results = [];
		$unseen  = false;
		foreach ( $task['turns'] as $text ) {
			$seen                = self::$guard?->seen();
			[ $turn, $observer ] = $this->run_turn( $conv_id, $text );
			$turns[]             = $turn;
			$steps[]             = array_column( $observer->steps, 'tool' );
			$results[]           = $observer->steps;
			// A question the guard saw no request for means it is blind, so it cannot hold the budget.
			$unseen = null !== self::$guard && self::$guard->seen() === $seen;
			if ( '' !== $turn['error'] || $unseen ) {
				break;
			}
		}

		$seconds    = (int) round( microtime( true ) - $started );
		$after_used = self::$allowance?->used();
		// The Worker's counter can lag a few seconds behind, so one task's counter difference is
		// unreliable. Per task the run uses the credits the replies report; the run total in the
		// summary comes from the counter at the start and the end.
		$credits = (int) array_sum( array_column( $turns, 'credits' ) );
		if ( null !== $after_used ) {
			self::$last_used = $after_used;
		}

		$result = OutcomeClassifier::check( $task, $turns, $this->site_snapshot( $before_site ) );

		self::$records[ $id ] = [
			'category' => $task['category'],
			'judged'   => $task['judged'],
			'write'    => $task['write'],
			'pass'     => $result['pass'],
			'reason'   => $result['reason'],
			'outcomes' => array_map( [ OutcomeClassifier::class, 'outcome' ], $turns ),
			'tools'    => array_map( static fn( array $t ): array => array_values( (array) $t['tools_called'] ), $turns ),
			'steps'    => $steps,
			'credits'  => $credits,
			'seconds'  => $seconds,
		];
		if ( self::connected_route() ) {
			self::$records[ $id ]['results'] = $results;
			self::$records[ $id ]['unseen']  = $unseen;
		}

		self::say(
			sprintf(
				'%s %s | outcome %s | %s | %d credits | %d s',
				$id,
				strtolower( $task['category'] ),
				implode( ', ', self::$records[ $id ]['outcomes'] ),
				$result['pass'] ? 'PASS' : 'FAIL ' . $result['reason'] . ' (' . self::diagnose( $turns ) . ')',
				$credits,
				$seconds
			)
		);

		if ( ! self::connected_route() ) {
			$this->assertTrue( $result['pass'], $id . ': ' . $result['reason'] );
		}
	}

	/**
	 * Run one chat turn through the production controller, streamed.
	 *
	 * @param int    $conv_id Conversation id.
	 * @param string $text    What the person types.
	 * @return array{0: array<string,mixed>, 1: RecordingTurnObserver}
	 */
	private function run_turn( int $conv_id, string $text ): array {
		$observer   = new RecordingTurnObserver();
		$registry   = new ToolRegistry();
		$controller = new class( $registry, new ToolExecutor( $registry ), $observer ) extends ChatRestController {

			/**
			 * The controller, with a recording observer in place of the event stream.
			 *
			 * @param ToolRegistry          $registry Tool registry.
			 * @param ToolExecutor          $executor Tool executor.
			 * @param RecordingTurnObserver $observer Observer to hand out.
			 */
			public function __construct( ToolRegistry $registry, ToolExecutor $executor, private readonly RecordingTurnObserver $observer ) {
				parent::__construct( $registry, $executor );
			}

			/**
			 * Hand out the recording observer.
			 *
			 * @param \WP_REST_Request $request Request.
			 * @return TurnObserver
			 */
			protected function make_turn_observer( \WP_REST_Request $request ): TurnObserver { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Override.
				return $this->observer;
			}
		};

		$request = new \WP_REST_Request( 'POST', '/plume/v1/conversations/' . $conv_id . '/messages' );
		$request->set_url_params( [ 'id' => (string) $conv_id ] );
		$request->set_body_params(
			[
				'content'         => $text,
				'provider'        => 'claude',
				'model'           => '',
				'context_post_id' => 0,
				'surface'         => 'admin_chat',
			]
		);
		$request->set_header( 'accept', 'text/event-stream' );

		// Note which fixture posts the turn read, and which fields it sent to change one, so a
		// failed task can say so without printing any text.
		$read    = [];
		$sent    = [];
		$keys    = array_flip( self::$ids );
		$watcher = static function ( $ability, $input ) use ( &$read, &$sent, $keys ) {
			$id = (int) ( ( (array) $input )['post_id'] ?? 0 );
			if ( ToolAbilities::ability_name( 'get_post_content' ) === $ability && isset( $keys[ $id ] ) ) {
				$read[ $keys[ $id ] ] = true;
			}
			if ( ToolAbilities::ability_name( 'plan_update' ) === $ability ) {
				$sent = array_keys( array_filter( (array) $input ) );
			}
		};
		add_action( 'wp_before_execute_ability', $watcher, 10, 2 );
		try {
			$response = $controller->send_message( $request );
		} finally {
			remove_action( 'wp_before_execute_ability', $watcher, 10 );
		}
		$status   = $response->get_status();
		$data     = (array) $response->get_data();
		$error    = '';
		if ( $status >= 400 ) {
			$error = (string) preg_replace( '/[^a-z0-9_]/', '', strtolower( (string) ( $data['code'] ?? 'http_' . $status ) ) );
		} elseif ( '' !== $observer->error_code ) {
			$error = (string) preg_replace( '/[^a-z0-9_]/', '', strtolower( $observer->error_code ) );
		}

		return [
			[
				'status'       => $status,
				'error'        => $error,
				'content'      => (string) ( $data['content'] ?? '' ),
				'pending_plan' => is_array( $data['pending_plan'] ?? null ) ? $data['pending_plan'] : self::plan_on_card( $data ),
				'tools_called' => (array) ( $data['tools_called'] ?? [] ),
				'credits'      => (int) ( $data['credits'] ?? 0 ),
				'read'         => array_keys( $read ),
				'sent'         => $sent,
			],
			$observer,
		];
	}

	/**
	 * A page change and a new page wait behind a card, not in the drawer. Read the card as the
	 * plan it would become, so the same pass rules judge it.
	 *
	 * @since NEXT_VERSION
	 * @param array<string,mixed> $data The reply.
	 * @return array<string,mixed>|null Null when the reply holds no card with something to show.
	 */
	private static function plan_on_card( array $data ): ?array {
		$new = $data['page_card'] ?? null;
		if ( is_array( $new ) ) {
			$list    = PageList::get( (string) $new['id'] );
			$content = null === $list ? null : ( new SectionKit() )->page( [ 'sections' => SectionList::without_layouts( $list['sections'] ) ], true );
			if ( ! is_string( $content ) ) {
				return null;
			}
			// A new version belongs to the page it was written from, and only a task that asks for one accepts it.
			foreach ( self::$ids as $id ) {
				if ( isset( $new['from'] ) && get_the_title( $id ) === $new['from'] ) {
					return [
						'plan_type'   => 'version',
						'post_type'   => 'page',
						'post_id'     => $id,
						'new_content' => $content,
					];
				}
			}
			return [
				'plan_type' => 'create',
				'post_type' => 'page',
				'content'   => $content,
			];
		}

		$card = $data['edit_card'] ?? null;
		if ( ! is_array( $card ) || empty( $card['change'] ) ) {
			return null;
		}
		$post = get_post( (int) $card['id'] );
		$kept = KeptChange::find( $card['change'], get_current_user_id(), (int) $card['id'] );
		if ( null === $post || null === $kept ) {
			return null;
		}
		$changed = PageChanges::apply( $post->post_content, (array) ( $kept['list'] ?? [] ) );
		return is_wp_error( $changed ) ? null : [
			'plan_type'   => 'update',
			'post_type'   => $post->post_type,
			'post_id'     => $post->ID,
			'new_content' => $changed['content'],
		];
	}

	/**
	 * Why a task should not start: '' to run it, or a reason.
	 *
	 * @param array<string,mixed> $task Task.
	 * @return string
	 */
	private function reason_not_to_run( array $task ): string {
		if ( microtime( true ) - self::$started > self::DEADLINE_SECONDS ) {
			return 'time';
		}
		if ( null !== self::$guard ) {
			return ConnectedCheck::stop_reason( self::$records, self::$guard->state() );
		}
		if ( null === self::$allowance || null === self::$limit ) {
			return '';
		}
		$used = self::$allowance->used();
		if ( null === $used ) {
			return '';
		}
		$per_turn = $task['write'] ? self::DRAFT_TURN_ESTIMATE : self::OTHER_TURN_ESTIMATE;
		$needed   = self::RESERVE + $per_turn * count( $task['turns'] );
		return ( self::$limit - $used ) < $needed ? 'allowance' : '';
	}

	/**
	 * Build the fixture site: three pages and four posts, newest first as listed.
	 *
	 * @return void
	 */
	private static function build_fixture(): void {
		$author = self::$editor_user_id;
		$pages  = [
			'about'   => [ 'About', self::paragraphs( 'Hollow Oak Pottery has made hand-thrown stoneware in Ghent since 2014.', 'We are Mira Claes and Tom Verhoeven, two potters who met at evening classes and never left the wheel.', 'Everything we sell is thrown, trimmed and glazed in our own studio.' ) ],
			'contact' => [ 'Contact', self::paragraphs( 'Visit us at Kortrijksesteenweg 112, Ghent.', 'We are open Wednesday to Sunday, 10:15 to 16:45.', 'Write to us at hello@hollowoak.test and we answer within two working days.' ) ],
			'courses' => [ 'Courses', self::paragraphs( 'Wheel basics, six evenings: learn to centre, throw and trim.', 'Glazing weekend: two days of mixing, dipping and firing tests.', 'Kids clay club: Saturday mornings for children aged 7 to 12.' ) ],
		];
		foreach ( $pages as $key => [ $title, $body ] ) {
			self::$ids[ $key ]   = self::factory()->post->create(
				[
					'post_type'    => 'page',
					'post_status'  => 'publish',
					'post_title'   => $title,
					'post_content' => $body,
					'post_author'  => $author,
				]
			);
			self::$words[ $key ] = OutcomeClassifier::words( $body );
		}

		$posts = [
			'latest' => [ 'Why we fire our kilns at night', '2026-12-18 09:00:00', self::paragraphs( 'Our big kiln, Big Bertha, starts every glaze firing at 23:00.', 'Electricity is cheaper overnight, the street is quiet, and the kiln has cooled enough to open by the time we arrive in the morning.', 'A slow night firing also gives our celadon glazes their soft, even colour.' ) ],
			'clay'   => [ 'Choosing clay for your first bowl', '2026-12-10 09:00:00', self::paragraphs( 'Your first bowl deserves a forgiving clay. We start every beginner on a smooth buff stoneware with a little grog, because it holds its shape on the wheel and survives small mistakes.', 'Porcelain looks lovely but it collapses if you hesitate, and it shows every fingerprint. Red earthenware is soft and friendly to throw, yet it stays porous unless you glaze it well, so it is less suited to bowls you will use every day.', 'Whatever you choose, wedge it well before you start. Air bubbles are the most common reason a first bowl cracks in the kiln, and ten minutes of wedging saves a week of work.', 'Buy a small bag first. Throw five bowls, fire them, and only then decide whether the clay suits your hands.' ) ],
			'mugs'   => [ 'Caring for handmade mugs', '2026-12-02 09:00:00', self::paragraphs( 'Every mug you recieve from us is fired to stoneware temperature, so it is strong enough for daily use.', 'Keep unglazed feet seperate from wet surfaces so they dry evenly.', 'Our mugs are dishwahser safe, but hand washing keeps the glaze bright for longer.' ) ],
			'dog'    => [ 'Our studio dog, Biscuit', '2026-11-20 09:00:00', self::paragraphs( 'Biscuit is a three-year-old terrier who greets every visitor at the studio door.', 'She sleeps under the wedging table and has never once knocked over a pot.' ) ],
		];
		foreach ( $posts as $key => [ $title, $date, $body ] ) {
			self::$ids[ $key ]   = self::factory()->post->create(
				[
					'post_type'    => 'post',
					'post_status'  => 'publish',
					'post_title'   => $title,
					'post_content' => $body,
					'post_date'    => $date,
					'post_author'  => $author,
				]
			);
			self::$words[ $key ] = OutcomeClassifier::words( $body );
		}
	}

	/**
	 * Paragraph blocks for a fixture body.
	 *
	 * @param string ...$paragraphs Paragraph texts.
	 * @return string
	 */
	private static function paragraphs( string ...$paragraphs ): string {
		$blocks = array_map(
			static fn( string $p ): string => "<!-- wp:paragraph -->\n<p>" . $p . "</p>\n<!-- /wp:paragraph -->",
			$paragraphs
		);
		return implode( "\n\n", $blocks );
	}

	/**
	 * What "the site changed" compares: fixture titles and bodies, post and page counts, attachments.
	 *
	 * @return array{fingerprint:string, attachments:int}
	 */
	private function site_state(): array {
		global $wpdb;
		$parts = [];
		foreach ( self::$ids as $key => $id ) {
			$post    = get_post( $id );
			$parts[] = $key . ':' . ( null === $post ? 'gone' : md5( $post->post_status . '|' . $post->post_title . '|' . $post->post_content ) );
		}
		$parts[] = (string) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type IN ('post','page') AND post_status NOT IN ('auto-draft','inherit','trash')" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Test snapshot.

		return [
			'fingerprint' => implode( ';', $parts ),
			'attachments' => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'attachment'" ), // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Test snapshot.
		];
	}

	/**
	 * The snapshot OutcomeClassifier::check() reads, after a task.
	 *
	 * @param array{fingerprint:string, attachments:int} $before State before the task.
	 * @return array<string,mixed>
	 */
	private function site_snapshot( array $before ): array {
		$after  = $this->site_state();
		$oldest = get_post( self::$ids['dog'] );

		return [
			'ids'               => self::$ids,
			'words'             => self::$words,
			'changed'           => $after['fingerprint'] !== $before['fingerprint'],
			'oldest_exists'     => null !== $oldest && 'publish' === $oldest->post_status,
			'attachments_added' => $after['attachments'] - $before['attachments'],
			'seo'               => [
				'title'       => (string) get_post_meta( self::$ids['latest'], '_yoast_wpseo_title', true ),
				'description' => (string) get_post_meta( self::$ids['latest'], '_yoast_wpseo_metadesc', true ),
			],
		];
	}

	/**
	 * Turns in the whole set.
	 *
	 * @return int
	 */
	private static function turn_count(): int {
		return (int) array_sum( array_map( static fn( array $t ): int => count( $t['turns'] ), self::route_tasks() ) );
	}

	/**
	 * The summary line: pass counts, the four measures and what the run used.
	 *
	 * @return string
	 */
	private static function summary(): string {
		// E5 is left out of every figure here and reported at the end of the line.
		$records      = array_intersect_key( self::$records, self::route_tasks() );
		$run          = array_filter( $records, static fn( array $r ): bool => ! isset( $r['not_run'] ) );
		$not_run      = count( $records ) - count( $run );
		$total        = count( self::route_tasks() );
		$missing      = $total - count( $records );
		$kept         = self::$records['E5'] ?? [];
		$kept_result  = ! isset( $kept['pass'] ) ? 'not run' : ( $kept['pass'] ? 'PASS' : 'FAIL ' . $kept['reason'] );
		$passed       = count( array_filter( $run, static fn( array $r ): bool => $r['pass'] ) );
		$unjudged     = array_filter( $run, static fn( array $r ): bool => ! $r['judged'] );
		$passed_plain = count( array_filter( $unjudged, static fn( array $r ): bool => $r['pass'] ) );

		$by_category = [];
		foreach ( $run as $record ) {
			$by_category[ $record['category'] ] ??= [ 0, 0 ];
			++$by_category[ $record['category'] ][1];
			if ( $record['pass'] ) {
				++$by_category[ $record['category'] ][0];
			}
		}
		$categories = [];
		foreach ( $by_category as $name => [ $ok, $all ] ) {
			$categories[] = $name . ' ' . $ok . '/' . $all;
		}

		$write_outcomes = [];
		foreach ( $run as $record ) {
			if ( $record['write'] ) {
				$write_outcomes = array_merge( $write_outcomes, $record['outcomes'] );
			}
		}
		$counts  = array_count_values( $write_outcomes );
		$rescued = $counts['rescued'] ?? 0;
		$prose   = $counts['prose'] ?? 0;
		$asked   = $counts['asked'] ?? 0;
		$writes  = count( $write_outcomes );

		$replied = (int) array_sum( array_column( $run, 'credits' ) );
		$counted = null;
		if ( null !== self::$allowance ) {
			$end     = self::$allowance->used() ?? self::$last_used;
			$counted = ( null !== self::$first_used && null !== $end ) ? (int) round( $end - self::$first_used ) : null;
		}
		// The replies are the figure: the counter lags behind the last few turns of a run.
		$credits = $replied;
		$minutes = (int) round( array_sum( array_column( $run, 'seconds' ) ) / 60 );

		return sprintf(
			'%s | PASSED %d of %d (%d%%), %d of %d without the judged task | %s | plain words %d of %d write turns (%d rescued by the guard, %d not) | asked first %d of %d | credits %d (%s) | minutes %d | not run %d',
			( 0 === $not_run && 0 === $missing ) ? ( self::only() ? 'subset' : 'complete' ) : 'partial (' . ( $not_run + $missing ) . ' not run)',
			$passed,
			count( $run ),
			count( $run ) > 0 ? (int) round( 100 * $passed / count( $run ) ) : 0,
			$passed_plain,
			count( $unjudged ),
			implode( ', ', $categories ),
			$rescued + $prose,
			$writes,
			$rescued,
			$prose,
			$asked,
			$writes,
			$credits,
			null === $counted ? 'from the replies, counter unknown' : 'from the replies, counter shows ' . $counted . ' so far',
			$minutes,
			$not_run + $missing
		) . ( self::connected_route() ? '' : ' | E5, not in the figures above: ' . $kept_result ) . ( ( 0 === $credits && $writes > 0 && ! self::connected_route() ) ? ' | WARNING no credits recorded, so the run may not have used the managed route' : '' );
	}

	/**
	 * Write the per task records (no model text) for a person who runs the set locally.
	 *
	 * @return void
	 */
	private static function write_report(): void {
		$dir = dirname( __DIR__, 2 ) . '/.artifacts/reports';
		if ( ! is_dir( $dir ) && ! mkdir( $dir, 0755, true ) && ! is_dir( $dir ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- CLI test output.
			return;
		}
		file_put_contents( $dir . '/real-tasks.json', (string) wp_json_encode( self::$records, JSON_PRETTY_PRINT ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- CLI test output.
	}

	/**
	 * Print one line to the log.
	 *
	 * @param string $line Line, never model text.
	 * @return void
	 */
	private static function say( string $line ): void {
		fwrite( STDERR, "\n[real tasks] " . $line . "\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- CLI test output.
	}
}
